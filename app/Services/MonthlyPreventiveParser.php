<?php

namespace App\Services;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Baca file Excel "SCHEDULE PREVENTIVE MAINTENANCE DIES" bulanan
 * (01. JANUARI- 2026.xlsx, 02. FEBRUARI- 2026.xlsx, ...).
 *
 * Tiap baris: DELIVERY PART CODE (kode dies), QTY PREVENTIVE (berapa kali setahun)
 * dan tanggal plan di bulan itu. Layout kolom beda-beda tiap bulan, jadi kolom dicari
 * dari header. Dua bentuk tanggal yang didukung:
 *   - 1 kolom angka tanggal (setelah QTY PREVENTIVE / PLAN), mis. Feb-Jul
 *   - grid kalender (header baris ke-2 = angka tanggal, sel plan ditandai "A"), mis. Agu-Sep
 * File tanpa header (Januari): B = kode, N = qty, O = tanggal.
 */
class MonthlyPreventiveParser
{
    public const MONTHS = [
        'JANUARI' => 1, 'FEBRUARI' => 2, 'MARET' => 3, 'APRIL' => 4, 'MEI' => 5, 'JUNI' => 6,
        'JULI' => 7, 'AGUSTUS' => 8, 'SEPTEMBER' => 9, 'OKTOBER' => 10, 'NOVEMBER' => 11, 'DESEMBER' => 12,
    ];

    /**
     * Bulan & tahun dari nama file, mis. "02.   FEBRUARI- 2026.xlsx" -> [2, 2026].
     * Null kalau nama file tidak mengandung nama bulan (mis. file "(Autosaved)").
     */
    public static function monthFromFilename(string $path): ?array
    {
        $name = strtoupper(basename($path));
        if (str_contains($name, 'AUTOSAVED') || str_starts_with($name, '~$')) {
            return null;
        }

        foreach (self::MONTHS as $label => $month) {
            if (preg_match('/\b' . $label . '\b/', $name)) {
                $year = preg_match('/(20\d{2})/', $name, $m) ? (int) $m[1] : (int) now()->year;
                return [$month, $year];
            }
        }

        return null;
    }

    /**
     * @return array<int, array{kode: string, qty: int, tanggal: string, row: int}>  1 entri per baris plan
     */
    public function parse(string $path, int $month, int $year): array
    {
        $spreadsheet = IOFactory::createReaderForFile($path)->load($path);
        $sheet = $this->pickSheet($spreadsheet->getAllSheets());

        $layout = $this->detectLayout($sheet);
        $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
        $rows = [];

        for ($r = $layout['start']; $r <= $sheet->getHighestRow(); $r++) {
            $kode = trim((string) $this->value($sheet, $layout['code'], $r));
            if ($kode === '' || strcasecmp($kode, 'DELIVERY PART CODE') === 0) {
                continue;
            }

            // Baris ACT (aktual) dilewati, yang dipakai baris PLAN
            if ($layout['plan'] && strtoupper(trim((string) $this->value($sheet, $layout['plan'], $r))) === 'ACT') {
                continue;
            }

            $qty = $this->value($sheet, $layout['qty'], $r);
            if (!is_numeric($qty) || (int) $qty < 1) {
                continue;
            }

            $day = $this->dayOfRow($sheet, $layout, $r);
            if ($day === null || $day < 1 || $day > $daysInMonth) {
                continue;
            }

            $rows[] = [
                'kode'    => $kode,
                'qty'     => (int) $qty,
                'tanggal' => Carbon::create($year, $month, $day)->toDateString(),
                'row'     => $r,
            ];
        }

        return $rows;
    }

    /** Sheet dengan data terbanyak (file Agustus/September punya sheet coretan "xx", "(2)", "Sheet1") */
    protected function pickSheet(array $sheets): Worksheet
    {
        $best = null;
        foreach ($sheets as $sheet) {
            if (preg_match('/^(sheet\d*|xx)$/i', trim($sheet->getTitle())) || str_contains($sheet->getTitle(), '(2)')) {
                continue;
            }
            if (!$best || $sheet->getHighestRow() > $best->getHighestRow()) {
                $best = $sheet;
            }
        }

        if (!$best) {
            throw new RuntimeException('Tidak ada sheet data di file ini.');
        }

        return $best;
    }

    protected function detectLayout(Worksheet $sheet): array
    {
        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($r = 1; $r <= 10; $r++) {
            if (strcasecmp(trim((string) $this->value($sheet, 2, $r)), 'DELIVERY PART CODE') !== 0) {
                continue;
            }

            $qty = $plan = null;
            for ($c = 3; $c <= $maxCol; $c++) {
                $h = strtoupper(trim((string) $this->value($sheet, $c, $r)));
                if ($h === 'QTY PREVENTIVE') $qty = $c;
                if ($h === 'PLAN' && $qty) $plan = $c;
            }
            if (!$qty) {
                throw new RuntimeException("Kolom 'QTY PREVENTIVE' tidak ditemukan.");
            }

            $firstDateCol = max($qty, $plan ?? 0) + 1;

            // Grid kalender: baris di bawah header berisi angka tanggal berurutan
            $grid = [];
            for ($c = $firstDateCol; $c <= $maxCol; $c++) {
                $label = $this->value($sheet, $c, $r + 1);
                if (is_numeric($label) && (int) $label >= 1 && (int) $label <= 31) {
                    $grid[$c] = (int) $label;
                } else {
                    break;
                }
            }

            return [
                'start' => $r + 2,
                'code'  => 2,
                'qty'   => $qty,
                'plan'  => $plan,
                'day'   => $firstDateCol,
                'grid'  => count($grid) >= 3 ? $grid : null,
            ];
        }

        // Tanpa header (file Januari)
        return ['start' => 1, 'code' => 2, 'qty' => 14, 'plan' => null, 'day' => 15, 'grid' => null];
    }

    protected function dayOfRow(Worksheet $sheet, array $layout, int $r): ?int
    {
        if ($layout['grid']) {
            foreach ($layout['grid'] as $col => $day) {
                $mark = $this->value($sheet, $col, $r);
                if ($mark !== null && trim((string) $mark) !== '') {
                    return $day;
                }
            }
            return null;
        }

        $v = $this->value($sheet, $layout['day'], $r);
        return is_numeric($v) && (float) $v == (int) $v ? (int) $v : null;
    }

    protected function value(Worksheet $sheet, int $col, int $row)
    {
        $cell = $sheet->getCell([$col, $row]);
        $v = $cell->getValue();
        if (is_string($v) && str_starts_with($v, '=')) {
            try {
                return $cell->getCalculatedValue();
            } catch (\Throwable $e) {
                return $cell->getOldCalculatedValue();
            }
        }
        return $v;
    }

    /**
     * QTY per tahun -> [periode, interval_value].
     * 1x = 12 bulan, 2x = 6 bulan, 3x = 4 bulan, 4x = 3 bulan, 6x = 2 bulan, 12x = 1 bulan;
     * 13x/26x/52x = 4/2/1 minggu; sisanya dibulatkan ke hari (365 / qty), disimpan sebagai 'harian' N hari.
     */
    public static function periodFromQty(int $qty): array
    {
        if (12 % $qty === 0) {
            return ['bulanan', intdiv(12, $qty)];
        }
        if (52 % $qty === 0) {
            return ['mingguan', intdiv(52, $qty)];
        }
        // 'harian' + jumlah hari (sama dengan custom, tapi ada di semua versi kolom periode & bisa dipilih di form Edit)
        return ['harian', max(1, (int) round(365 / $qty))];
    }
}
