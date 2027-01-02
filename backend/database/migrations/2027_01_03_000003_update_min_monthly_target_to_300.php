<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turunkan lantai/default kuota target bulanan minimum dari 370 menjadi 300 Sesi/QA.
     * Periode dengan 2x Under-Team CSO > 300 tetap dipertahankan atau disesuaikan otomatis oleh SamplingTargetEngineService.
     */
    public function up(): void
    {
        if (Schema::hasTable('evaluator_samplings')) {
            DB::table('evaluator_samplings')
                ->whereIn('type', ['QA', 'Trainer'])
                ->where(function ($q) {
                    $q->where('quota', 370)
                      ->orWhere('quota', '<', 300);
                })
                ->update(['quota' => 300, 'updated_at' => now()]);
        }

        if (Schema::hasTable('sampling_targets')) {
            DB::table('sampling_targets')
                ->whereIn('type', ['QA', 'Trainer'])
                ->where('target_total', 370)
                ->update(['target_total' => 300, 'updated_at' => now()]);

            DB::table('sampling_targets')
                ->whereIn('type', ['QA', 'Trainer'])
                ->where('target_total', '<', 300)
                ->update(['target_total' => 300, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Reversible only as no-op because target quotas are dynamically reconciled by SamplingTargetEngineService
    }
};
