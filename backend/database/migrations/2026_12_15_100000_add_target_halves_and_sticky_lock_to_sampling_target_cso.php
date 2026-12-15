<?php

use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sampling_target_cso', function (Blueprint $table) {
            if (!Schema::hasColumn('sampling_target_cso', 'is_under_team')) {
                $table->boolean('is_under_team')->default(true)->after('agent_id');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'service_group')) {
                $table->string('service_group', 32)->nullable()->after('is_under_team');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_1_quota')) {
                $table->unsignedTinyInteger('target_1_quota')->default(1)->after('actual_sampling');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_1_slot')) {
                $table->unsignedTinyInteger('target_1_slot')->default(0)->after('target_1_quota');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_1_actual')) {
                $table->unsignedTinyInteger('target_1_actual')->default(0)->after('target_1_slot');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_1_locked')) {
                $table->boolean('target_1_locked')->default(false)->after('target_1_actual');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_1_locked_at')) {
                $table->timestamp('target_1_locked_at')->nullable()->after('target_1_locked');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_2_quota')) {
                $table->unsignedTinyInteger('target_2_quota')->default(1)->after('target_1_locked_at');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_2_slot')) {
                $table->unsignedTinyInteger('target_2_slot')->default(0)->after('target_2_quota');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_2_actual')) {
                $table->unsignedTinyInteger('target_2_actual')->default(0)->after('target_2_slot');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_2_locked')) {
                $table->boolean('target_2_locked')->default(false)->after('target_2_actual');
            }
            if (!Schema::hasColumn('sampling_target_cso', 'target_2_locked_at')) {
                $table->timestamp('target_2_locked_at')->nullable()->after('target_2_locked');
            }
        });

        // 1. Operational CSO Roster (147 Under-Team + 17 External BO/OB; exclude Pendukung Operasional & Koordinator QA)
        $roster = SamplingTargetEngineService::getUnderTeamRoster();
        $operationalById = [];
        foreach (($roster['all_operational'] ?? []) as $op) {
            $svcGroup = (string)($op->service_group ?? 'INBOUND');
            $operationalById[(int)$op->id] = [
                'is_under_team' => !in_array($svcGroup, ['BACK OFFICE', 'OUTBOND'], true),
                'service_group' => $svcGroup,
            ];
        }
        $operationalIds = array_keys($operationalById);
        $underTeamCount = (int)($roster['under_team_count'] ?? SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W);

        // Prune stale non-CSO rows from sampling_target_cso
        if (!empty($operationalIds)) {
            DB::table('sampling_target_cso')
                ->whereNotIn('agent_id', $operationalIds)
                ->delete();
        }

        // 2. Sync stale sampling_targets (e.g. 197 -> 290) and seed missing operational CSOs
        $periods = DB::table('sampling_periods')->get()->keyBy('id');
        $targets = DB::table('sampling_targets')->get();
        $now = now();

        foreach ($targets as $t) {
            $period = $periods->get($t->sampling_period_id);
            $weekly = $period ? json_decode((string)$period->weekly_quota_targets, true) : null;
            $policy = $period ? json_decode((string)$period->cso_sampling_policy, true) : null;

            $desiredTotal = (int)($weekly['total'] ?? ($policy['target_per_qa'] ?? SamplingTargetEngineService::DEFAULT_TARGET_PER_QA));
            if ($desiredTotal <= 0 || $desiredTotal === 197) {
                $desiredTotal = SamplingTargetEngineService::DEFAULT_TARGET_PER_QA;
            }

            $updates = [];
            if ((int)$t->target_total === 197 || (int)$t->target_total !== $desiredTotal) {
                $updates['target_total'] = $desiredTotal;
            }
            if ((int)$t->cso_count !== $underTeamCount) {
                $updates['cso_count'] = $underTeamCount;
            }
            $mandatoryTotal = min($desiredTotal, $underTeamCount * 2);
            $updates['mandatory_total'] = $mandatoryTotal;
            $updates['additional_target'] = max(0, $desiredTotal - $mandatoryTotal);
            $updates['mandatory_per_cso'] = 1;
            $updates['updated_at'] = $now;
            DB::table('sampling_targets')->where('id', $t->id)->update($updates);

            if ($t->type === 'QA' && !empty($operationalIds)) {
                $existingAgentIds = DB::table('sampling_target_cso')
                    ->where('sampling_target_id', $t->id)
                    ->pluck('agent_id')
                    ->map(fn($v) => (int)$v)
                    ->all();
                $existingSet = array_flip($existingAgentIds);

                foreach ($operationalById as $agId => $meta) {
                    if (isset($existingSet[$agId])) {
                        DB::table('sampling_target_cso')
                            ->where('sampling_target_id', $t->id)
                            ->where('agent_id', $agId)
                            ->update([
                                'is_under_team'   => $meta['is_under_team'],
                                'service_group'   => $meta['service_group'],
                                'target_sampling' => 2,
                                'target_1_quota'  => 1,
                                'target_2_quota'  => 1,
                                'updated_at'      => $now,
                            ]);
                    } else {
                        DB::table('sampling_target_cso')->insert([
                            'sampling_target_id' => $t->id,
                            'agent_id'           => $agId,
                            'is_under_team'      => $meta['is_under_team'],
                            'service_group'      => $meta['service_group'],
                            'target_sampling'    => 2,
                            'actual_sampling'    => 0,
                            'target_1_quota'     => 1,
                            'target_1_slot'      => 0,
                            'target_1_actual'    => 0,
                            'target_1_locked'    => false,
                            'target_2_quota'     => 1,
                            'target_2_slot'      => 0,
                            'target_2_actual'    => 0,
                            'target_2_locked'    => false,
                            'created_at'         => $now,
                            'updated_at'         => $now,
                        ]);
                    }
                }
            }
        }

        // 3. Backfill Target 1 / Target 2 slots, actuals, and sticky locks ONLY from active/completed non-cancelled assignments
        $qaTargets = DB::table('sampling_targets')->where('type', 'QA')->get();
        foreach ($qaTargets as $t) {
            $rows = DB::table('sampling_assignments')
                ->where('sampling_period_id', $t->sampling_period_id)
                ->where('evaluator_name', $t->evaluator_name)
                ->where('status', '!=', 'CANCELLED')
                ->where(function ($q) {
                    $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
                })
                ->get(['agent_id', 'status', 'assigned_at', 'created_at']);

            $stats = [];
            foreach ($rows as $r) {
                $agId = (int)$r->agent_id;
                $day = (int)date('j', strtotime((string)($r->assigned_at ?: $r->created_at ?: $now)));
                $half = ($day <= 15) ? 't1' : 't2';
                if (!isset($stats[$agId])) {
                    $stats[$agId] = ['t1_active' => 0, 't1_done' => 0, 't2_active' => 0, 't2_done' => 0];
                }
                $stats[$agId][$half . '_active']++;
                if ($r->status === 'COMPLETED') {
                    $stats[$agId][$half . '_done']++;
                }
            }

            foreach ($stats as $agId => $st) {
                $t1Locked = $st['t1_active'] > 0;
                $t2Locked = $st['t2_active'] > 0;
                $t1Actual = min(1, $st['t1_done']);
                $t2Actual = min(1, $st['t2_done']);
                DB::table('sampling_target_cso')
                    ->where('sampling_target_id', $t->id)
                    ->where('agent_id', $agId)
                    ->update([
                        'target_1_slot'      => $t1Locked ? 1 : 0,
                        'target_1_actual'    => $t1Actual,
                        'target_1_locked'    => $t1Locked,
                        'target_1_locked_at' => $t1Locked ? $now : null,
                        'target_2_slot'      => $t2Locked ? 1 : 0,
                        'target_2_actual'    => $t2Actual,
                        'target_2_locked'    => $t2Locked,
                        'target_2_locked_at' => $t2Locked ? $now : null,
                        'actual_sampling'    => $st['t1_done'] + $st['t2_done'],
                        'updated_at'         => $now,
                    ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sampling_target_cso', function (Blueprint $table) {
            $cols = [
                'is_under_team',
                'service_group',
                'target_1_quota',
                'target_1_slot',
                'target_1_actual',
                'target_1_locked',
                'target_1_locked_at',
                'target_2_quota',
                'target_2_slot',
                'target_2_actual',
                'target_2_locked',
                'target_2_locked_at',
            ];
            foreach ($cols as $c) {
                if (Schema::hasColumn('sampling_target_cso', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
