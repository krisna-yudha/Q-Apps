<?php

use App\Services\Sampling\AutoDistributionEngineService;
use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $periods = DB::table('sampling_periods')->get();
        $defaultSvc = AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        $defaultCat = AutoDistributionEngineService::DAILY_CATEGORY_TARGETS_BAKU;
        $defaultWeekly = [
            'w1' => 75,
            'w2' => 70,
            'w3' => 75,
            'w4' => 70,
            'w5' => 0,
            'total' => SamplingTargetEngineService::DEFAULT_TARGET_PER_QA,
            'cso_modes' => ['w1' => 1, 'w2' => 1, 'w3' => 1, 'w4' => 1, 'w5' => 1],
        ];
        $defaultPolicy = [
            'target_per_qa' => SamplingTargetEngineService::DEFAULT_TARGET_PER_QA,
            'under_team_per_2w' => SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W,
            'mandatory_per_cso' => 1,
            'optional_max_per_cso' => 2,
            'forbid_third' => true,
            'schema_mode' => 'DEFAULT_145_2W',
        ];

        foreach ($periods as $p) {
            $svc = json_decode((string)$p->daily_service_composition, true);
            $cat = json_decode((string)$p->daily_category_composition, true);
            $weekly = json_decode((string)$p->weekly_quota_targets, true);

            $updates = [];
            if (!is_array($svc) || empty($svc) || AutoDistributionEngineService::isDefaultOrLegacyServicePreset($svc)) {
                $updates['daily_service_composition'] = json_encode($defaultSvc);
            }

            $catSum = is_array($cat) ? array_sum(array_map('intval', $cat)) : 0;
            if (!is_array($cat) || empty($cat) || in_array($catSum, [3, 10, 11, 15], true)) {
                $updates['daily_category_composition'] = json_encode($defaultCat);
            }

            $weeklyTotal = (int)($weekly['total'] ?? 0);
            if (!is_array($weekly) || empty($weekly) || $weeklyTotal === 197) {
                $updates['weekly_quota_targets'] = json_encode($defaultWeekly);
                $updates['cso_sampling_policy'] = json_encode($defaultPolicy);
            }

            // Force clean rebuild of Under-Team / CSO cluster cache excluding non-CSO support staff
            $updates['cso_clusters'] = null;

            if (!empty($updates)) {
                DB::table('sampling_periods')->where('id', $p->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive data default update; intentionally left empty.
    }
};
