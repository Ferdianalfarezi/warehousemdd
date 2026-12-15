<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel schedules tidak dibuat lewat migration, jadi di beberapa server kolom enum-nya
 * belum punya semua pilihan (mis. periode 'custom' -> "Data truncated for column 'periode'").
 * Migration ini menambahkan pilihan yang kurang tanpa menghapus yang sudah ada.
 * Aman dijalankan berkali-kali.
 */
return new class extends Migration
{
    private array $required = [
        'periode' => ['harian', 'mingguan', 'bulanan', 'tahunan', 'custom'],
        'status'  => ['terjadwal', 'segera', 'hari_ini', 'terlambat'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('schedules')) {
            return;
        }

        foreach ($this->required as $column => $values) {
            $info = DB::selectOne(
                'SELECT COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS def
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['schedules', $column]
            );

            if (!$info || !str_starts_with(strtolower($info->type), 'enum(')) {
                continue; // kolom tidak ada / bukan enum (mis. varchar) -> tidak perlu diubah
            }

            preg_match_all("/'((?:[^']|'')*)'/", $info->type, $m);
            $current = array_map(fn ($v) => str_replace("''", "'", $v), $m[1]);
            $missing = array_diff($values, $current);
            if (!$missing) {
                continue;
            }

            $all = array_merge($current, array_values($missing));
            $enum = implode(',', array_map(fn ($v) => DB::getPdo()->quote($v), $all));
            $null = $info->nullable === 'YES' ? 'NULL' : 'NOT NULL';
            $default = $info->def !== null ? ' DEFAULT ' . DB::getPdo()->quote(trim($info->def, "'")) : '';

            DB::statement("ALTER TABLE `schedules` MODIFY `{$column}` ENUM({$enum}) {$null}{$default}");
        }
    }

    public function down(): void
    {
        // Tidak dikembalikan: data yang sudah memakai pilihan baru akan rusak
    }
};
