<?php

use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $periods = DB::table('sampling_periods')->orderBy('period_code', 'asc')->get(['id', 'period_code']);
        foreach ($periods as $p) {
            if (!empty($p->period_code)) {
                SamplingTargetEngineService::ensurePeriodTargetsSynced((string)$p->period_code);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive target sync; intentionally left empty.
    }
};
