<?php

namespace App\Console\Commands;

use App\Models\Barang;
use App\Models\GeneralCheckup;
use App\Models\Schedule;
use App\Services\MonthlyPreventiveParser;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Isi / perbarui tabel schedule dari file Excel preventive bulanan.
 *
 *   php artisan schedule:import-preventive "/path/ke/folder" --dry-run   (lihat dulu, tidak menyimpan)
 *   php artisan schedule:import-preventive "/path/ke/folder"             (simpan)
 *   php artisan schedule:import-preventive "/path/ke/folder" --hapus-pending
 *
 * Aturan:
 *  - Per dies dipakai jadwal PALING AKHIR di file-file itu (bulan + tanggal plan).
 *  - Periode dari QTY PREVENTIVE per tahun: 1x = 12 bulan, 2x = 6 bulan, dst.
 *  - Service berikutnya = tanggal plan terakhir + periode, diulang sampai tidak lewat hari ini
 *    (tidak ada yang "terlambat").
 *  - Schedule lain yang tidak ada di Excel tapi sudah terlambat juga dimajukan ke periode berikutnya.
 */
class ImportPreventiveSchedule extends Command
{
    protected $signature = 'schedule:import-preventive
                            {folder : Folder berisi file Excel bulanan (01. JANUARI- 2026.xlsx, dst.)}
                            {--dry-run : Tampilkan hasil saja, tidak menyimpan apa pun}
                            {--hapus-pending : Hapus preventive PENDING (belum dikerjakan) dari jadwal lama yang terlambat}
                            {--force : Tanpa konfirmasi}';

    protected $description = 'Import schedule preventive dari file Excel bulanan, tanpa jadwal terlambat';

    public function handle(MonthlyPreventiveParser $parser): int
    {
        ini_set('memory_limit', '1024M');
        $folder = rtrim($this->argument('folder'), '/\\');
        if (!is_dir($folder)) {
            $this->error("Folder tidak ditemukan: {$folder}");
            return self::FAILURE;
        }

        $today = Carbon::today();

        // ── 1. Baca semua file bulanan ─────────────────────────────
        $latest = $this->readFiles($parser, $folder);
        if ($latest === null) {
            return self::FAILURE;
        }

        // ── 2. Cocokkan ke master barang + hitung jadwal ───────────
        $barangs = Barang::get(['id', 'kode_barang', 'nama', 'gambar'])
            ->groupBy(fn ($b) => $this->normalize($b->kode_barang));

        $existing = Schedule::get()->keyBy('barang_id');
        $plans = [];
        $notFound = [];

        foreach ($latest as $key => $item) {
            // Kode gabungan LH/RH (mis. "57183/4-BZ010/20") -> dipecah jadi kode per dies
            $matches = collect($this->expandCode($item['kode']))
                ->map(fn ($kode) => $barangs->get($this->normalize($kode))?->first())
                ->filter();

            if ($matches->isEmpty()) {
                $notFound[] = $item['kode'];
                continue;
            }

            foreach ($matches as $barang) {
                $this->planFor($plans, $existing, $barang, $item, $today);
            }
        }

        $others = $existing->reject(fn ($s) => isset($plans[$s->barang_id]));

        // Schedule lain yang periodenya 1 hari (sisa bug import lama) -> 1x setahun (12 bulan),
        // jatuh tempo dihitung dari mulai service
        $daily = $others
            ->filter(fn ($s) => $s->periode === 'harian' && (int) $s->interval_value === 1)
            ->each(function ($s) use ($today) {
                $s->periode = 'bulanan';
                $s->interval_value = 12;
                $s->service_berikutnya = $this->nextNotLate($s, $s->mulai_service, $today);
            });

        // Schedule lain (tidak ada di Excel) yang terlambat -> maju ke periode berikutnya
        $rolled = $others
            ->reject(fn ($s) => $daily->has($s->barang_id))
            ->filter(fn ($s) => $s->service_berikutnya && $s->service_berikutnya->lt($today))
            ->each(function ($s) use ($today) {
                $s->service_berikutnya = $this->nextNotLate($s, $s->service_berikutnya, $today);
            })
            ->merge($daily);

        // ── 3. Ringkasan ────────────────────────────────────────────
        $new = collect($plans)->filter(fn ($p) => !$p['schedule']->exists);
        $this->newLine();
        $this->info('Ringkasan');
        $this->line('  Dies di Excel                 : ' . count($latest));
        $this->line('  Cocok dengan master dies      : ' . count($plans) . ' (baru ' . $new->count() . ', update ' . (count($plans) - $new->count()) . ')');
        $this->line('  Tidak ada di master (dilewati): ' . count($notFound));
        $this->line('  Schedule lain yang terlambat  : ' . ($rolled->count() - $daily->count()) . ' (dimajukan ke periode berikutnya)');
        $this->line('  Schedule lain periode 1 hari  : ' . $daily->count() . ' (diubah jadi 12 bulan)'
            . ($daily->isNotEmpty() ? ': ' . $daily->pluck('kode_barang')->implode(', ') : ''));

        $byPeriod = collect($plans)->groupBy(fn ($p) => "QTY {$p['qty']}x -> " . $p['schedule']->periode_display)
            ->map->count()->sortKeys();
        $this->table(['QTY / tahun -> Periode', 'Jumlah dies'], $byPeriod->map(fn ($c, $k) => [$k, $c])->values());

        $this->table(
            ['Contoh dies', 'QTY', 'Plan terakhir', 'Periode', 'Service berikutnya'],
            collect($plans)->take(10)->map(fn ($p) => [
                $p['kode'], $p['qty'] . 'x', $p['schedule']->mulai_service->format('d/m/Y'),
                $p['schedule']->periode_display, $p['schedule']->service_berikutnya->format('d/m/Y'),
            ])->values()
        );

        if ($notFound) {
            $this->warn('Kode dies tidak ditemukan di master Dies (tidak diimport): ' . implode(', ', $notFound));
        }

        $pending = $this->stalePendingCheckups(collect($plans)->pluck('schedule')->merge($rolled), $today);
        if ($pending->isNotEmpty()) {
            $this->line('  Preventive PENDING dari jadwal lama yang terlambat: ' . $pending->count()
                . ($this->option('hapus-pending') ? ' (akan dihapus)' : ' (tidak diubah, pakai --hapus-pending untuk menghapus)'));
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->comment('Dry run: tidak ada yang disimpan.');
            return self::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Simpan perubahan ke database?', true)) {
            $this->comment('Dibatalkan.');
            return self::SUCCESS;
        }

        // ── 4. Simpan ──────────────────────────────────────────────
        DB::transaction(function () use ($plans, $rolled, $pending) {
            foreach (collect($plans)->pluck('schedule')->merge($rolled) as $schedule) {
                $schedule->keepServiceBerikutnya = true; // jangan dihitung ulang dari mulai_service
                $schedule->save();
            }

            // Status tersimpan banyak yang basi (mis. "Segera" padahal jatuh tempo tahun depan) -> hitung ulang semua
            Schedule::query()->each(function (Schedule $s) {
                $s->refreshStatus();
                if ($s->isDirty('status')) {
                    $s->saveQuietly();
                }
            });

            if ($this->option('hapus-pending')) {
                foreach ($pending as $checkup) {
                    $checkup->details()->delete();
                    $checkup->partReplacements()->delete();
                    $checkup->delete();
                }
            }
        });

        $this->info('Selesai. ' . count($plans) . ' schedule dari Excel disimpan, ' . $rolled->count() . ' schedule lain dimajukan'
            . ($this->option('hapus-pending') ? ', ' . $pending->count() . ' preventive pending dihapus.' : '.'));

        return self::SUCCESS;
    }

    /** @return array<string, array{kode: string, tanggal: string, qtys: array<int,int>}>|null */
    private function readFiles(MonthlyPreventiveParser $parser, string $folder): ?array
    {
        $files = collect(glob($folder . '/*.xlsx'))
            ->map(fn ($f) => ['path' => $f, 'month' => MonthlyPreventiveParser::monthFromFilename($f)])
            ->filter(fn ($f) => $f['month'] !== null)
            ->sortBy(fn ($f) => $f['month'][1] * 100 + $f['month'][0])
            ->values();

        if ($files->isEmpty()) {
            $this->error('Tidak ada file bulanan (nama file harus mengandung nama bulan, mis. "02. FEBRUARI- 2026.xlsx").');
            return null;
        }

        $this->info('Membaca file:');
        $latest = [];
        foreach ($files as $file) {
            [$month, $year] = $file['month'];
            try {
                $rows = $parser->parse($file['path'], $month, $year);
            } catch (\Throwable $e) {
                $this->warn('  Lewati ' . basename($file['path']) . ': ' . $e->getMessage());
                continue;
            }
            $this->line(sprintf('  %-34s %4d baris plan', basename($file['path']), count($rows)));

            foreach ($rows as $row) {
                $key = $this->normalize($row['kode']);
                $cur = $latest[$key] ?? null;
                if (!$cur || $row['tanggal'] > $cur['tanggal']) {
                    $latest[$key] = ['kode' => $row['kode'], 'tanggal' => $row['tanggal'], 'qtys' => [$row['qty'] => 1]];
                } elseif ($row['tanggal'] === $cur['tanggal']) {
                    $latest[$key]['qtys'][$row['qty']] = ($cur['qtys'][$row['qty']] ?? 0) + 1;
                }
            }
        }

        return $latest;
    }

    /** Siapkan schedule 1 dies dari data Excel (kalau dies muncul 2x, yang plan-nya paling akhir menang) */
    private function planFor(array &$plans, $existing, Barang $barang, array $item, Carbon $today): void
    {
        if (isset($plans[$barang->id]) && $plans[$barang->id]['schedule']->mulai_service->toDateString() >= $item['tanggal']) {
            return;
        }

        $qtys = $item['qtys'];
        arsort($qtys);
        $qty = (int) array_key_first($qtys); // qty yang paling sering di baris dies itu
        [$periode, $interval] = MonthlyPreventiveParser::periodFromQty($qty);

        $schedule = $existing->get($barang->id) ?? new Schedule(['barang_id' => $barang->id]);
        $schedule->fill([
            'kode_barang'    => $barang->kode_barang,
            'nama'           => $barang->nama,
            'gambar'         => $barang->gambar,
            'mulai_service'  => $item['tanggal'],
            'periode'        => $periode,
            'interval_value' => $interval,
        ]);
        $schedule->service_berikutnya = $this->nextNotLate($schedule, $item['tanggal'], $today);

        $plans[$barang->id] = ['schedule' => $schedule, 'qty' => $qty, 'kode' => $barang->kode_barang];
    }

    /**
     * "57183/4-BZ010/20" -> ["57183-BZ010", "57184-BZ020"]; "89667-0K300/310" -> ["89667-0K300", "89667-0K310"].
     * Bagian setelah "/" mengganti ujung bagian sebelumnya. Kode biasa dikembalikan apa adanya.
     */
    private function expandCode(string $kode): array
    {
        if (!str_contains($kode, '/')) {
            return [$kode];
        }

        $segments = array_map(function ($seg) {
            $parts = explode('/', trim($seg));
            $base = array_shift($parts);
            $variants = [$base];
            foreach ($parts as $alt) {
                $variants[] = strlen($alt) < strlen($base) ? substr($base, 0, strlen($base) - strlen($alt)) . $alt : $alt;
            }
            return $variants;
        }, explode('-', $kode));

        $count = max(array_map('count', $segments));
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            // Bagian yang cuma 1 varian dipakai untuk semua (mis. "BZ010" di "57183/4-BZ010")
            $codes[] = implode('-', array_map(fn ($v) => $v[$i] ?? $v[0], $segments));
        }

        return array_values(array_unique(array_merge([$kode], $codes)));
    }

    /** Tanggal + periode berulang sampai >= hari ini */
    private function nextNotLate(Schedule $schedule, $from, Carbon $today): Carbon
    {
        $date = Carbon::parse($from)->startOfDay();
        $guard = 0;
        do {
            $date = $schedule->addPeriod($date);
        } while ($date->lt($today) && ++$guard < 5000);

        return $date;
    }

    /** Checkup PENDING (belum dimulai) yang dibuat dari jadwal lama sebelum hari ini */
    private function stalePendingCheckups($schedules, Carbon $today)
    {
        $ids = $schedules->filter->exists->pluck('id');
        if ($ids->isEmpty()) {
            return collect();
        }

        return GeneralCheckup::where('status', 'pending')
            ->whereIn('schedule_id', $ids)
            ->whereDate('tanggal_terjadwal', '<', $today)
            ->get();
    }

    private function normalize(?string $kode): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $kode));
    }
}
