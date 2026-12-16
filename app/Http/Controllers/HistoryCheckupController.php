<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\GeneralCheckup;
use App\Models\HistoryCheckup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class HistoryCheckupController extends Controller
{
    /**
     * Halaman index (data di-load via AJAX)
     */
    public function index()
    {
        // Pilihan filter customer (history checkup tidak punya kolom customer -> ambil dari master barang)
        $customers = Barang::whereIn('id', HistoryCheckup::whereNotNull('barang_id')->select('barang_id'))
            ->whereNotNull('cust')
            ->where('cust', '!=', '')
            ->distinct()
            ->orderBy('cust')
            ->pluck('cust');

        return view('history-checkups.index', compact('customers'));
    }

    /**
     * Data table (AJAX) + periode ke-
     * Paginate dulu, periode_ke dihitung hanya untuk baris di halaman ini
     */
    public function data(Request $request)
    {
        try {
            $perPage = $request->per_page === 'all' ? 'all' : max(1, (int) ($request->per_page ?: 20));
            $page    = max(1, (int) ($request->page ?: 1));

            $base = HistoryCheckup::query();
            $this->applyFilters($base, $request);

            $total = (clone $base)->count();

            // Hanya kolom yang dipakai di tabel
            $query = (clone $base)
                ->select([
                    'history_checkups.id',
                    'history_checkups.barang_id',
                    'history_checkups.gambar',
                    'history_checkups.kode_barang',
                    'history_checkups.nama',
                    'history_checkups.tanggal_checkup',
                    'history_checkups.mulai_perbaikan',
                    'history_checkups.waktu_selesai',
                    'history_checkups.durasi_perbaikan',
                    'history_checkups.total_part_used',
                ])
                ->orderByDesc('history_checkups.tanggal_checkup')
                ->orderByDesc('history_checkups.id');

            if ($perPage === 'all') {
                $items      = $query->get();
                $offset     = 0;
                $page       = 1;
                $totalPages = 1;
            } else {
                $totalPages = max(1, (int) ceil($total / $perPage));
                $page       = min($page, $totalPages);
                $offset     = ($page - 1) * $perPage;
                $items      = $query->skip($offset)->take($perPage)->get();
            }

            // Hitung periode_ke hanya untuk id di halaman ini (1 query)
            $periodeMap = $this->getPeriodeMap($items->pluck('id')->all());

            $data = $items->values()->map(function ($h, $i) use ($offset, $periodeMap) {
                return [
                    'id'              => $h->id,
                    'row_number'      => $offset + $i + 1,
                    'barang_id'       => $h->barang_id,
                    'gambar'          => $h->gambar,
                    'kode_barang'     => $h->kode_barang,
                    'nama'            => $h->nama,
                    'tanggal_checkup' => optional($h->tanggal_checkup)->format('d/m/Y'),
                    'mulai'           => optional($h->mulai_perbaikan)->format('H:i'),
                    'selesai'         => optional($h->waktu_selesai)->format('H:i'),
                    'durasi'          => $h->durasi_display,
                    'total_part_used' => $h->total_part_used,
                    'periode_ke'      => (int) ($periodeMap[$h->id] ?? 0),
                ];
            });

            return response()->json([
                'success'    => true,
                'data'       => $data,
                'pagination' => [
                    'total'        => $total,
                    'current_page' => $page,
                    'total_pages'  => $totalPages,
                    'from'         => $total > 0 ? $offset + 1 : 0,
                    'to'           => $offset + $items->count(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('History Data Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memuat data: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Stats + data grafik Pareto (ikut filter yang sama dengan tabel)
     */
    public function summary(Request $request)
    {
        $base = HistoryCheckup::query();
        $this->applyFilters($base, $request);

        // Gabung semua agregat jadi 1 query
        $agg = (clone $base)
            ->selectRaw('
                COUNT(*) as total,
                COALESCE(SUM(total_ok), 0) as total_ok,
                COALESCE(SUM(total_ng), 0) as total_ng,
                COALESCE(AVG(durasi_perbaikan), 0) as avg_duration,
                COALESCE(SUM(total_part_used), 0) as total_parts_used
            ')
            ->first();

        $totalOk    = (int) $agg->total_ok;
        $totalNg    = (int) $agg->total_ng;
        $totalCheck = $totalOk + $totalNg;

        $stats = [
            'total'            => (int) $agg->total,
            'this_month'       => (clone $base)->thisMonth()->count(),
            'avg_duration'     => (int) round($agg->avg_duration),
            'total_parts_used' => (int) $agg->total_parts_used,
            'success_rate'     => $totalCheck > 0 ? round(($totalOk / $totalCheck) * 100, 2) : 0,
        ];

        // Pareto Top 10 per dies. Total keseluruhan dikirim terpisah (total & total_ng)
        // supaya % kumulatif dihitung dari semua data, bukan cuma Top 10.
        $byPreventive = (clone $base)
            ->whereNotNull('barang_id')
            ->select(
                'barang_id',
                DB::raw('MAX(kode_barang) as kode_barang'),
                DB::raw('MAX(nama) as nama'),
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('barang_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return response()->json([
            'success'       => true,
            'stats'         => $stats,
            'total_ng'      => $totalNg,
            'by_preventive' => $byPreventive,
            'by_customer'   => $this->customerProgress($base, $request),
        ]);
    }

    /**
     * Per customer: jumlah dies yang SUDAH preventive (ada di history, ikut filter)
     * vs yang BELUM (masih di daftar Preventive: pending / on process, filter tanggal
     * pakai tgl terjadwal). Top 10 customer dengan dies terbanyak.
     */
    private function customerProgress($historyBase, Request $request): array
    {
        $sudah = (clone $historyBase)
            ->join('barangs', 'barangs.id', '=', 'history_checkups.barang_id')
            ->whereNotNull('barangs.cust')->where('barangs.cust', '!=', '')
            ->groupBy('barangs.cust')
            ->selectRaw('barangs.cust as cust, COUNT(DISTINCT history_checkups.barang_id) as total')
            ->pluck('total', 'cust');

        $customers = array_filter((array) $request->input('customers', []), fn ($c) => $c !== null && $c !== '');
        $belum = GeneralCheckup::query()
            ->join('barangs', 'barangs.id', '=', 'general_checkups.barang_id')
            ->whereNotNull('barangs.cust')->where('barangs.cust', '!=', '')
            ->when($request->filled('search'), function ($q) use ($request) {
                $q->where(fn ($w) => $w->where('general_checkups.kode_barang', 'like', "%{$request->search}%")
                    ->orWhere('general_checkups.nama', 'like', "%{$request->search}%"));
            })
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('general_checkups.tanggal_terjadwal', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('general_checkups.tanggal_terjadwal', '<=', $request->date_to))
            ->when($customers, fn ($q) => $q->whereIn('barangs.cust', $customers))
            ->groupBy('barangs.cust')
            ->selectRaw('barangs.cust as cust, COUNT(DISTINCT general_checkups.barang_id) as total')
            ->pluck('total', 'cust');

        return collect($sudah->keys())->merge($belum->keys())->unique()
            ->map(fn ($cust) => [
                'customer' => $cust,
                'belum'    => (int) ($belum[$cust] ?? 0),
                'sudah'    => (int) ($sudah[$cust] ?? 0),
            ])
            ->sortByDesc(fn ($r) => $r['belum'] + $r['sudah'])
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * Semua periode preventive untuk 1 barang (untuk modal detail)
     */
    public function byBarang(Request $request)
    {
        $barangId = $request->barang_id;

        if (!$barangId) {
            return response()->json([
                'success' => false,
                'message' => 'barang_id wajib diisi',
            ], 422);
        }

        $histories = HistoryCheckup::with([
            'details.partReplacements',
            'details.checkIndicatorStandard:id,poin,standar',
            'partReplacements',
        ])
            ->where('barang_id', $barangId)
            ->orderBy('id')
            ->get();

        // Sertakan teks item pengecekan (standar) per poin, urut per proses lalu nomor poin
        $histories->each(function ($h) {
            $h->setRelation('details', $this->sortDetails($h->details)->each(function ($d) {
                $d->setAttribute('standar', optional($d->checkIndicatorStandard)->standar);
                $d->unsetRelation('checkIndicatorStandard');
            }));
        });

        // inhouse_request / outhouse_request di detail itu accessor (dari ng_action_data), bukan relasi,
        // jadi tidak bisa di-eager-load. Ikutkan ke JSON lewat append() untuk dipakai modal detail.
        $histories->each(fn ($h) => $h->details->each->append(['inhouse_request', 'outhouse_request']));

        if ($histories->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'History tidak ditemukan',
            ], 404);
        }

        $prevDate = null;

        $records = $histories->values()->map(function ($h, $i) use (&$prevDate) {
            // Jarak hari dari periode sebelumnya
            $jarakHari = ($prevDate && $h->tanggal_checkup)
                ? (int) abs(round($prevDate->diffInDays($h->tanggal_checkup, false)))
                : null;
            $prevDate = $h->tanggal_checkup;

            // Selisih jadwal: + = telat, - = lebih awal, 0 = tepat
            $selisihJadwal = ($h->tanggal_terjadwal && $h->tanggal_checkup)
                ? (int) round($h->tanggal_terjadwal->diffInDays($h->tanggal_checkup, false))
                : null;

            return array_merge($h->toArray(), [
                'periode_ke'            => $i + 1,
                'tanggal_terjadwal_fmt' => optional($h->tanggal_terjadwal)->format('d/m/Y'),
                'tanggal_checkup_fmt'   => optional($h->tanggal_checkup)->format('d/m/Y'),
                'mulai_fmt'             => optional($h->mulai_perbaikan)->format('d/m/Y H:i'),
                'selesai_fmt'           => optional($h->waktu_selesai)->format('d/m/Y H:i'),
                'durasi_display'        => $h->durasi_display,
                'jarak_hari'            => $jarakHari,
                'selisih_jadwal'        => $selisihJadwal,
            ]);
        });

        $latest = $histories->last();

        $summary = [
            'kode_barang'   => $latest->kode_barang,
            'nama'          => $latest->nama,
            'gambar'        => $latest->gambar,
            'total_periode' => $histories->count(),
            'total_ok'      => (int) $histories->sum('total_ok'),
            'total_ng'      => (int) $histories->sum('total_ng'),
            'total_parts'   => (int) $histories->sum('total_part_used'),
            'avg_durasi'    => $this->formatMinutes((int) round($histories->avg('durasi_perbaikan') ?? 0)),
        ];

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'records' => $records->reverse()->values(), // terbaru di atas
        ]);
    }

    /**
     * Urutkan detail: per proses (urutan muncul / check_indicator_id), lalu nomor poin.
     */
    private function sortDetails($details)
    {
        return $details->sortBy([
            fn ($a, $b) => ($a->check_indicator_id ?? 0) <=> ($b->check_indicator_id ?? 0),
            fn ($a, $b) => ((int) $a->poin) <=> ((int) $b->poin),
            fn ($a, $b) => $a->id <=> $b->id,
        ])->values();
    }

    /**
     * Pecah teks standar: baris pertama = nama item, sisanya = sub item (a, b, c ...) yang terisi.
     */
    private function splitStandar(?string $standar, $poin): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim((string) $standar));
        $title = trim(array_shift($lines) ?? '');
        $subs  = array_values(array_filter(array_map('trim', $lines), function ($l) {
            // buang sub item kosong seperti "c." / "d."
            return $l !== '' && !preg_match('/^[a-zA-Z][\.\)]?\s*$/', $l);
        }));

        return ['title' => $title !== '' ? $title : (is_numeric($poin) ? 'Poin ' . $poin : (string) $poin), 'subs' => $subs];
    }

    /**
     * Print form Preventive Maintenance Dies (1 form per proses)
     */
    public function print($id)
    {
        $history = HistoryCheckup::with([
            'details.partReplacements',
            'details.checkIndicatorStandard:id,poin,standar',
            'partReplacements',
            'barang:id,kode_barang,nama,cust,model',
        ])->findOrFail($id);

        $forms = $this->sortDetails($history->details)
            ->groupBy(fn ($d) => $d->check_indicator_id ?: $d->nama_bagian)
            ->map(function ($details) {
                $items = $details->map(function ($d) {
                    $split = $this->splitStandar(optional($d->checkIndicatorStandard)->standar, $d->poin);
                    $data  = (array) ($d->ng_action_data ?? []);
                    return [
                        'poin'    => $d->poin,
                        'title'   => $split['title'],
                        'subs'    => $split['subs'],
                        'status'  => $d->status,
                        'catatan' => $d->catatan,
                        'problem' => $data['problem'] ?? null,
                        'action'  => match ($d->ng_action_type) {
                            'part'     => 'Ganti part',
                            'inhouse'  => 'Inhouse repair',
                            'outhouse' => 'Outhouse repair' . (!empty($data['supplier']) ? ' (' . $data['supplier'] . ')' : ''),
                            default    => null,
                        },
                    ];
                });

                return [
                    'proses' => $details->first()->nama_bagian,
                    'items'  => $items,
                    'parts'  => $details->flatMap->partReplacements,
                    'ok'     => $details->where('status', 'ok')->count(),
                    'ng'     => $details->where('status', 'ng')->count(),
                ];
            })
            ->values();

        $standaloneParts = $history->partReplacements->whereNull('history_checkup_detail_id')->values();

        return view('history-checkups.print', compact('history', 'forms', 'standaloneParts'));
    }

    /**
     * Data 1 history untuk form edit (superadmin)
     */
    public function editData($id)
    {
        $h = HistoryCheckup::findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                => $h->id,
                'kode_barang'       => $h->kode_barang,
                'nama'              => $h->nama,
                'tanggal_terjadwal' => optional($h->tanggal_terjadwal)->format('Y-m-d'),
                'tanggal_checkup'   => optional($h->tanggal_checkup)->format('Y-m-d'),
                'mulai_perbaikan'   => optional($h->mulai_perbaikan)->format('Y-m-d\TH:i'),
                'waktu_selesai'     => optional($h->waktu_selesai)->format('Y-m-d\TH:i'),
                'durasi_perbaikan'  => $h->durasi_perbaikan,
                'line'              => $h->line,
                'catatan_umum'      => $h->catatan_umum,
            ],
        ]);
    }

    /**
     * Update history (superadmin): tanggal & waktu, durasi, line & catatan
     */
    public function update(Request $request, $id)
    {
        $history = HistoryCheckup::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'tanggal_terjadwal' => 'nullable|date',
            'tanggal_checkup'   => 'required|date',
            'mulai_perbaikan'   => 'nullable|date',
            'waktu_selesai'     => 'nullable|date|after_or_equal:mulai_perbaikan',
            'durasi_otomatis'   => 'nullable|boolean',
            'durasi_perbaikan'  => 'nullable|required_unless:durasi_otomatis,true,1|integer|min:0',
            'line'              => 'nullable|string|max:255',
            'catatan_umum'      => 'nullable|string',
        ], [
            'tanggal_checkup.required'         => 'Tanggal checkup wajib diisi.',
            'waktu_selesai.after_or_equal'     => 'Waktu selesai tidak boleh sebelum mulai perbaikan.',
            'durasi_perbaikan.required_unless' => 'Durasi wajib diisi kalau tidak dihitung otomatis.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $history->fill($request->only(['tanggal_terjadwal', 'tanggal_checkup', 'mulai_perbaikan', 'waktu_selesai', 'line', 'catatan_umum']));

        // Durasi: otomatis dari mulai -> selesai, atau angka manual (menit)
        if ($request->boolean('durasi_otomatis')) {
            $history->durasi_perbaikan = ($history->mulai_perbaikan && $history->waktu_selesai)
                ? (int) $history->mulai_perbaikan->diffInMinutes($history->waktu_selesai)
                : null;
        } else {
            $history->durasi_perbaikan = (int) $request->durasi_perbaikan;
        }

        $history->save();

        return response()->json(['success' => true, 'message' => 'History berhasil diupdate!']);
    }

    /**
     * Hapus history
     */
    public function destroy($id)
    {
        $history = HistoryCheckup::find($id);

        if (!$history) {
            return response()->json([
                'success' => false,
                'message' => 'History tidak ditemukan',
            ], 404);
        }

        try {
            $history->delete();

            return response()->json([
                'success' => true,
                'message' => 'History berhasil dihapus',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus history: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * periode_ke untuk sekumpulan id: [id => periode_ke]
     * periode_ke = jumlah history dengan barang_id sama dan id <= id ini
     */
    private function getPeriodeMap(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return DB::table('history_checkups as h')
            ->join('history_checkups as h2', function ($join) {
                $join->on('h2.barang_id', '=', 'h.barang_id')
                     ->on('h2.id', '<=', 'h.id');
            })
            ->whereIn('h.id', $ids)
            ->selectRaw('h.id as id, COUNT(h2.id) as periode_ke')
            ->groupBy('h.id')
            ->pluck('periode_ke', 'id')
            ->all();
    }

    /**
     * Filter search + tanggal checkup
     */
    private function applyFilters($query, Request $request)
    {
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('history_checkups.kode_barang', 'like', "%{$search}%")
                  ->orWhere('history_checkups.nama', 'like', "%{$search}%");
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('history_checkups.tanggal_checkup', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('history_checkups.tanggal_checkup', '<=', $request->date_to);
        }

        // Customer (bisa lebih dari 1) via master barang
        $customers = array_filter((array) $request->input('customers', []), fn ($c) => $c !== null && $c !== '');
        if ($customers) {
            $query->whereIn('history_checkups.barang_id', Barang::whereIn('cust', $customers)->select('id'));
        }
    }

    private function formatMinutes(int $minutes): string
    {
        if ($minutes <= 0) {
            return '-';
        }

        $hours = intdiv($minutes, 60);
        $mins  = $minutes % 60;

        return $hours > 0 ? "{$hours} jam {$mins} menit" : "{$mins} menit";
    }
}