<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data lama: poin yang pernah NG (ada tindakan ganti part / inhouse / outhouse, atau ada part terpasang)
 * tapi tersimpan OK di history -> dikembalikan jadi NG, lalu total OK/NG per history dihitung ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('history_checkup_details')
            ->where('status', 'ok')
            ->where(function ($q) {
                $q->whereNotNull('ng_action_type')
                  ->orWhereIn('id', DB::table('history_checkup_part_replacements')
                      ->whereNotNull('history_checkup_detail_id')
                      ->select('history_checkup_detail_id'));
            })
            ->update(['status' => 'ng']);

        DB::statement("
            UPDATE history_checkups h
            JOIN (
                SELECT history_checkup_id,
                       SUM(status = 'ok') AS ok_count,
                       SUM(status = 'ng') AS ng_count
                FROM history_checkup_details
                GROUP BY history_checkup_id
            ) d ON d.history_checkup_id = h.id
            SET h.total_ok = d.ok_count, h.total_ng = d.ng_count
        ");
    }

    public function down(): void
    {
        // Tidak bisa dikembalikan (status OK lama tidak disimpan).
    }
};
