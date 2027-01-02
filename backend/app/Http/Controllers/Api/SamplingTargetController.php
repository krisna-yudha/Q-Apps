<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesRoles;
use App\Models\Agent;
use App\Models\SamplingPeriod;
use App\Models\SamplingTarget;
use App\Models\SamplingTargetCso;
use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Http\Request;

class SamplingTargetController extends Controller
{
    use AuthorizesRoles;

    /**
     * List all sampling periods.
     * GET /api/sampling/periods
     */
    public function periods(Request $request)
    {
        if ($err = $this->requireAuthenticated($request)) {
            return $err;
        }
        $periods = SamplingPeriod::orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->get();

        if ($periods->isEmpty()) {
            SamplingTargetEngineService::getOrCreatePeriod('2026-08');
            $periods = SamplingPeriod::orderBy('year', 'desc')
                ->orderBy('month', 'desc')
                ->get();
        }

        return response()->json([
            'success' => true,
            'data' => $periods,
        ]);
    }

    /**
     * Create a new sampling period.
     * POST /api/sampling/periods
     */
    public function storePeriod(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'period_code' => 'required|string|regex:/^\d{4}-\d{2}$/',
            'name' => 'nullable|string',
            'target_ca' => 'nullable|numeric|min:0|max:100',
            'target_fcr' => 'nullable|numeric|min:0|max:100',
        ]);

        $periodCode = $request->period_code;
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        if ($request->has('target_ca')) {
            $period->target_ca = (float)$request->target_ca;
        }
        if ($request->has('target_fcr')) {
            $period->target_fcr = (float)$request->target_fcr;
        }
        if ($request->has('name')) {
            $period->name = $request->name;
        }
        $period->save();

        return response()->json([
            'success' => true,
            'message' => "Periode sampling {$period->period_code} berhasil dibuat/diperbarui.",
            'data' => $period,
        ]);
    }

    /**
     * Generate snapshot targets for a period.
     * POST /api/sampling/periods/{period}/generate-target
     */
    public function generateTarget(Request $request, string $period)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $result = SamplingTargetEngineService::generatePeriodTargets($period);

        return response()->json([
            'success' => true,
            'message' => "Target sampling untuk periode {$period} berhasil di-generate.",
            'data' => $result,
        ]);
    }

    /**
     * Get macro site target overview (Segment 2-D).
     * GET /api/sampling/targets/site?period=2026-08
     */
    public function siteSummary(Request $request)
    {
        if ($err = $this->requireAuthenticated($request)) {
            return $err;
        }
        $period = $request->query('period', now()->format('Y-m'));
        $summary = SamplingTargetEngineService::getSiteSummary($period);

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    /**
     * Get evaluator target breakdown.
     * GET /api/sampling/targets/evaluators?period=2026-08&type=all
     */
    public function evaluators(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request, 'Akses ditolak. Data evaluator QA dilindungi kebijakan Blind Audit.')) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $type = $request->query('type', 'all');

        SamplingTargetEngineService::ensurePeriodTargetsSynced($periodCode);
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $query = SamplingTarget::where('sampling_period_id', $period->id);
        if ($type !== 'all') {
            $query->where('type', strtoupper($type) === 'QA' ? 'QA' : 'Trainer');
        }

        $targets = $query->get();

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'data' => $targets,
        ]);
    }

    /**
     * Get CSO sampling matrix (173 CSO target breakdown).
     * GET /api/sampling/targets/cso?period=2026-08&qa=QA.INBOUND
     */
    /**
     * Get CSO sampling matrix with Target 1 (Tgl 1–15), Target 2 (Tgl 16–Akhir), and Sticky Lock tracking.
     * GET /api/sampling/targets/cso?period=2026-08&qa=all&scope=under_team
     */
    public function csoTargets(Request $request)
    {
        if ($err = $this->requireAuthenticated($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlind = $this->isBlindToQaRole($authUser);
        $periodCode = $request->query('period', now()->format('Y-m'));
        $qaName = $isBlind ? null : $request->query('qa');
        $scope = $request->query('scope', 'under_team'); // 'under_team' | 'external' | 'all'

        $period = SamplingTargetEngineService::ensurePeriodTargetsSynced($periodCode);

        $qaTargets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->orderBy('id', 'asc')
            ->get();

        $targetIds = $qaTargets->pluck('id')->all();
        $qaNameByTargetId = $qaTargets->pluck('evaluator_name', 'id')->all();
        $qaLookup = SamplingTargetEngineService::buildQaCanonicalLookup($qaTargets->pluck('evaluator_name')->all());

        $roster = SamplingTargetEngineService::getUnderTeamRoster();
        $opMetaById = [];
        foreach (($roster['all_operational'] ?? []) as $op) {
            $g = (string)($op->service_group ?? 'INBOUND');
            $opMetaById[(int)$op->id] = [
                'is_under_team' => true,
                'service_group' => $g,
            ];
        }
        $operationalIds = array_keys($opMetaById);

        // Compute Average CA score per [agent_id][canonQa] and overall per [agent_id] from COMPLETED assignments
        $completedCa = \App\Models\SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', 'COMPLETED')
            ->whereNotNull('score_ca')
            ->get(['agent_id', 'evaluator_name', 'score_ca']);

        $caByAgentQa = [];
        $caByAgentAll = [];
        foreach ($completedCa as $ca) {
            $agId = (int)$ca->agent_id;
            $cQa = SamplingTargetEngineService::resolveCanonicalQaName($ca->evaluator_name, $qaLookup);
            $caByAgentQa[$agId][$cQa]['sum'] = ($caByAgentQa[$agId][$cQa]['sum'] ?? 0) + (float)$ca->score_ca;
            $caByAgentQa[$agId][$cQa]['cnt'] = ($caByAgentQa[$agId][$cQa]['cnt'] ?? 0) + 1;
            $caByAgentAll[$agId]['sum'] = ($caByAgentAll[$agId]['sum'] ?? 0) + (float)$ca->score_ca;
            $caByAgentAll[$agId]['cnt'] = ($caByAgentAll[$agId]['cnt'] ?? 0) + 1;
        }

        $allMatrixRows = SamplingTargetCso::with('agent')
            ->whereIn('sampling_target_id', $targetIds)
            ->when(!empty($operationalIds), fn($q) => $q->whereIn('agent_id', $operationalIds))
            ->get();

        $underTeamTotal = (int)($roster['under_team_count'] ?? 0);
        $externalTotal = (int)($roster['external_count'] ?? 0);

        // Per-QA summary strip (Target 1 & Target 2 progress across Under-Team 145 Q-Apps)
        $qaSummaryList = [];
        foreach ($qaTargets as $qt) {
            $qtRows = $allMatrixRows->where('sampling_target_id', $qt->id)->filter(function ($r) use ($opMetaById) {
                $meta = $opMetaById[(int)$r->agent_id] ?? null;
                return $meta ? $meta['is_under_team'] : (bool)$r->is_under_team;
            });
            $t1Slot = $qtRows->where('target_1_slot', '>=', 1)->count();
            $t1Done = $qtRows->where('target_1_actual', '>=', 1)->count();
            $t1Locked = $qtRows->where('target_1_locked', true)->count();
            $t2Slot = $qtRows->where('target_2_slot', '>=', 1)->count();
            $t2Done = $qtRows->where('target_2_actual', '>=', 1)->count();
            $t2Locked = $qtRows->where('target_2_locked', true)->count();
            $utDenom = $underTeamTotal > 0 ? $underTeamTotal : $qtRows->count();
            $qaSummaryList[] = [
                'evaluator_name' => $qt->evaluator_name,
                'under_team_total' => $utDenom,
                't1_slot_count' => $t1Slot,
                't1_done_count' => $t1Done,
                't1_locked_count' => $t1Locked,
                't1_empty_count' => max(0, $utDenom - $t1Slot),
                't2_slot_count' => $t2Slot,
                't2_done_count' => $t2Done,
                't2_locked_count' => $t2Locked,
                't2_empty_count' => max(0, $utDenom - $t2Slot),
            ];
        }

        $isSpecificQa = $qaName && $qaName !== 'all';
        $resolvedQaName = $isSpecificQa ? SamplingTargetEngineService::resolveCanonicalQaName($qaName, $qaLookup) : null;
        $selectedTargetId = $resolvedQaName ? ($qaTargets->firstWhere('evaluator_name', $resolvedQaName)?->id) : null;

        $applyScope = function (bool $isUnderTeam) use ($scope): bool {
            if ($scope === 'under_team') return $isUnderTeam;
            if ($scope === 'external') return !$isUnderTeam;
            return true;
        };

        $qaCount = max(1, $qaTargets->count());

        if ($isSpecificQa) {
            $csoMatrix = $allMatrixRows
                ->filter(fn($row) => !$selectedTargetId || (int)$row->sampling_target_id === (int)$selectedTargetId)
                ->filter(function ($row) use ($opMetaById, $applyScope) {
                    if (!$row->agent) return false;
                    $meta = $opMetaById[(int)$row->agent_id] ?? ['is_under_team' => (bool)$row->is_under_team];
                    return $applyScope($meta['is_under_team']);
                })
                ->map(function ($row) use ($opMetaById, $caByAgentQa, $resolvedQaName) {
                    $agId = (int)$row->agent_id;
                    $meta = $opMetaById[$agId] ?? ['is_under_team' => (bool)$row->is_under_team, 'service_group' => $row->service_group ?: 'INBOUND'];
                    $t1Quota = max(1, (int)($row->target_1_quota ?? 1));
                    $t1Slot = (int)($row->target_1_slot ?? 0);
                    $t1Actual = (int)($row->target_1_actual ?? 0);
                    $t1Locked = (bool)($row->target_1_locked ?? false);
                    $t2Quota = max(1, (int)($row->target_2_quota ?? 1));
                    $t2Slot = (int)($row->target_2_slot ?? 0);
                    $t2Actual = (int)($row->target_2_actual ?? 0);
                    $t2Locked = (bool)($row->target_2_locked ?? false);
                    $tgt = $t1Quota + $t2Quota;
                    $act = $t1Actual + $t2Actual;
                    $slotTotal = $t1Slot + $t2Slot;
                    $caStat = $caByAgentQa[$agId][$resolvedQaName] ?? null;

                    return [
                        'id' => $row->id,
                        'agent_id' => $agId,
                        'agent_name' => $row->agent->name,
                        'nik' => $row->agent->nik,
                        'channel' => $row->agent->channel ?: '-',
                        'service_group' => $meta['service_group'],
                        'is_under_team' => $meta['is_under_team'],
                        'is_per_qa' => true,
                        'evaluator_name' => $resolvedQaName,
                        'target_1_quota' => $t1Quota,
                        'target_1_slot' => $t1Slot,
                        'target_1_actual' => $t1Actual,
                        'target_1_locked' => $t1Locked,
                        's1_locked_service' => $row->s1_locked_service,
                        's1_service_locked_by' => $row->s1_service_locked_by,
                        's1_service_locked_at' => $row->s1_service_locked_at?->toIso8601String(),
                        'target_2_quota' => $t2Quota,
                        'target_2_slot' => $t2Slot,
                        'target_2_actual' => $t2Actual,
                        'target_2_locked' => $t2Locked,
                        's2_locked_service' => $row->s2_locked_service,
                        's2_service_locked_by' => $row->s2_service_locked_by,
                        's2_service_locked_at' => $row->s2_service_locked_at?->toIso8601String(),
                        'target_sampling' => $tgt,
                        'slot_sampling' => $slotTotal,
                        'actual_sampling' => $act,
                        'gap' => max(0, $tgt - $slotTotal),
                        'achievement_pct' => $tgt > 0 ? round(($slotTotal / $tgt) * 100, 1) : 0.0,
                        'completed_pct' => $tgt > 0 ? round(($act / $tgt) * 100, 1) : 0.0,
                        'avg_ca' => ($caStat && $caStat['cnt'] > 0) ? round($caStat['sum'] / $caStat['cnt'], 1) : null,
                        'status' => ($act >= $tgt) ? 'COMPLETED' : (($slotTotal >= $tgt) ? 'TERISI PENUH' : ($slotTotal > 0 ? 'PARSIAL' : 'BELUM (0)')),
                    ];
                })
                ->sortBy('agent_name')
                ->values();
        } else {
            $grouped = $allMatrixRows->groupBy('agent_id');
            $csoMatrix = collect();
            foreach ($grouped as $agId => $rows) {
                $firstRow = $rows->first();
                if (!$firstRow || !$firstRow->agent) continue;
                $agIdInt = (int)$agId;
                $meta = $opMetaById[$agIdInt] ?? ['is_under_team' => (bool)$firstRow->is_under_team, 'service_group' => $firstRow->service_group ?: 'INBOUND'];
                if (!$applyScope($meta['is_under_team'])) continue;

                $t1Quota = 0; $t1Slot = 0; $t1Actual = 0; $t1LockedCnt = 0;
                $t2Quota = 0; $t2Slot = 0; $t2Actual = 0; $t2LockedCnt = 0;
                $perQaSlots = [];
                foreach ($rows as $r) {
                    $qName = $qaNameByTargetId[$r->sampling_target_id] ?? 'QA';
                    $t1Q = max(1, (int)($r->target_1_quota ?? 1));
                    $t1S = (int)($r->target_1_slot ?? 0);
                    $t1A = (int)($r->target_1_actual ?? 0);
                    $t1L = (bool)($r->target_1_locked ?? false);
                    $t2Q = max(1, (int)($r->target_2_quota ?? 1));
                    $t2S = (int)($r->target_2_slot ?? 0);
                    $t2A = (int)($r->target_2_actual ?? 0);
                    $t2L = (bool)($r->target_2_locked ?? false);

                    $t1Quota += $t1Q; $t1Slot += $t1S; $t1Actual += $t1A; if ($t1L) $t1LockedCnt++;
                    $t2Quota += $t2Q; $t2Slot += $t2S; $t2Actual += $t2A; if ($t2L) $t2LockedCnt++;
                    $perQaSlots[] = [
                        'qa' => $isBlind ? 'QA Evaluator (Terproteksi)' : $qName,
                        't1_slot' => $t1S,
                        't1_actual' => $t1A,
                        't1_locked' => $t1L,
                        't2_slot' => $t2S,
                        't2_actual' => $t2A,
                        't2_locked' => $t2L,
                    ];
                }
                $siteHalfCap = SamplingTargetEngineService::MAX_SITE_SLOTS_PER_CSO_PER_HALF;
                $t1Quota = $siteHalfCap;
                $t2Quota = $siteHalfCap;
                $tgt = $t1Quota + $t2Quota;
                $slotTotal = $t1Slot + $t2Slot;
                $act = $t1Actual + $t2Actual;
                $caStat = $caByAgentAll[$agIdInt] ?? null;
                $s1LockedSvc = $rows->pluck('s1_locked_service')->filter()->first();
                $s2LockedSvc = $rows->pluck('s2_locked_service')->filter()->first();
                $s1MetaRow = $rows->first(fn($r) => !empty($r->s1_locked_service)) ?: $firstRow;
                $s2MetaRow = $rows->first(fn($r) => !empty($r->s2_locked_service)) ?: $firstRow;

                $csoMatrix->push([
                    'id' => $agIdInt,
                    'agent_id' => $agIdInt,
                    'agent_name' => $firstRow->agent->name,
                    'nik' => $firstRow->agent->nik,
                    'channel' => $firstRow->agent->channel ?: '-',
                    'service_group' => $meta['service_group'],
                    'is_under_team' => $meta['is_under_team'],
                    'is_per_qa' => false,
                    'qa_count' => $rows->count(),
                    'target_1_quota' => $t1Quota,
                    'target_1_slot' => $t1Slot,
                    'target_1_actual' => $t1Actual,
                    'target_1_locked' => $t1LockedCnt > 0,
                    'target_1_locked_qas' => $t1LockedCnt,
                    's1_locked_service' => $s1LockedSvc ?: null,
                    's1_service_locked_by' => $s1MetaRow?->s1_service_locked_by,
                    's1_service_locked_at' => $s1MetaRow?->s1_service_locked_at?->toIso8601String(),
                    'target_2_quota' => $t2Quota,
                    'target_2_slot' => $t2Slot,
                    'target_2_actual' => $t2Actual,
                    'target_2_locked' => $t2LockedCnt > 0,
                    'target_2_locked_qas' => $t2LockedCnt,
                    's2_locked_service' => $s2LockedSvc ?: null,
                    's2_service_locked_by' => $s2MetaRow?->s2_service_locked_by,
                    's2_service_locked_at' => $s2MetaRow?->s2_service_locked_at?->toIso8601String(),
                    'target_sampling' => $tgt,
                    'slot_sampling' => $slotTotal,
                    'actual_sampling' => $act,
                    'gap' => max(0, $tgt - $slotTotal),
                    'achievement_pct' => $tgt > 0 ? round(($slotTotal / $tgt) * 100, 1) : 0.0,
                    'completed_pct' => $tgt > 0 ? round(($act / $tgt) * 100, 1) : 0.0,
                    'avg_ca' => ($caStat && $caStat['cnt'] > 0) ? round($caStat['sum'] / $caStat['cnt'], 1) : null,
                    'per_qa_slots' => $perQaSlots,
                    'status' => ($act >= $tgt && $tgt > 0) ? 'COMPLETED' : (($slotTotal >= $tgt && $tgt > 0) ? 'TERISI PENUH' : ($slotTotal > 0 ? 'IN PROGRESS' : 'BELUM (0)')),
                ]);
            }
            $csoMatrix = $csoMatrix->sortBy('agent_name')->values();
        }

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'scope' => $scope,
            'total_cso' => $csoMatrix->count(),
            'summary' => [
                'qa_count' => $qaTargets->count(),
                'site_half_cso_quota' => SamplingTargetEngineService::MAX_SITE_SLOTS_PER_CSO_PER_HALF,
                'under_team_count' => $underTeamTotal,
                'external_count' => $externalTotal,
                'total_operational_count' => $underTeamTotal + $externalTotal,
                'active_half' => SamplingTargetEngineService::getHalfPeriodKey(now()),
                't1_full_count' => $csoMatrix->filter(fn($c) => $c['target_1_slot'] >= $c['target_1_quota'])->count(),
                't1_empty_count' => $csoMatrix->filter(fn($c) => $c['target_1_slot'] === 0)->count(),
                't2_full_count' => $csoMatrix->filter(fn($c) => $c['target_2_slot'] >= $c['target_2_quota'])->count(),
                't2_empty_count' => $csoMatrix->filter(fn($c) => $c['target_2_slot'] === 0)->count(),
                'qa_progress' => $isBlind ? [] : $qaSummaryList,
            ],
            'data' => $csoMatrix,
        ]);
    }

    /**
     * Daftar CSO Digilive All beserta pilihan kunci layanan S.1 & S.2 oleh SPV.
     * GET /api/sampling/targets/digilive-locks?period=2027-01
     */
    public function digiliveLocks(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $result = SamplingTargetEngineService::getDigiliveLocksForPeriod($periodCode);

        return response()->json(array_merge(['success' => true], $result));
    }

    /**
     * Simpan kunci layanan S.1 / S.2 untuk 1 CSO Digilive oleh Supervisor.
     * POST /api/sampling/targets/digilive-locks
     */
    public function saveDigiliveLocks(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $allowed = 'ALL,Semua iChat,I-Chat,Layanan DM,Comment Instagram,Google Play';
        $request->validate([
            'period'            => 'nullable|string|regex:/^\d{4}-\d{2}$/',
            'agent_id'          => 'required|integer|min:1',
            's1_locked_service' => "nullable|string|in:{$allowed}",
            's2_locked_service' => "nullable|string|in:{$allowed}",
        ]);

        $periodCode = $request->input('period', now()->format('Y-m'));
        $user = $this->resolveAuthenticatedUser($request);
        $payload = ['agent_id' => (int)$request->input('agent_id')];
        if ($request->has('s1_locked_service')) {
            $payload['s1_locked_service'] = $request->input('s1_locked_service');
        }
        if ($request->has('s2_locked_service')) {
            $payload['s2_locked_service'] = $request->input('s2_locked_service');
        }

        $updated = SamplingTargetEngineService::saveDigiliveLocks(
            $periodCode,
            [$payload],
            $user?->name ?: 'Supervisor QA'
        );

        return response()->json([
            'success' => true,
            'message' => 'Penguncian layanan S.1 / S.2 CSO Digilive berhasil disimpan.',
            'updated_count' => $updated,
            'data' => SamplingTargetEngineService::getDigiliveLocksForPeriod($periodCode),
        ]);
    }

    /**
     * Simpan batch penguncian S.1 / S.2 untuk banyak CSO Digilive sekaligus.
     * POST /api/sampling/targets/digilive-locks/bulk
     */
    public function bulkSaveDigiliveLocks(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $allowed = 'ALL,Semua iChat,I-Chat,Layanan DM,Comment Instagram,Google Play';
        $request->validate([
            'period'                      => 'nullable|string|regex:/^\d{4}-\d{2}$/',
            'locks'                       => 'required|array|min:1',
            'locks.*.agent_id'            => 'required|integer|min:1',
            'locks.*.s1_locked_service'   => "nullable|string|in:{$allowed}",
            'locks.*.s2_locked_service'   => "nullable|string|in:{$allowed}",
        ]);

        $periodCode = $request->input('period', now()->format('Y-m'));
        $user = $this->resolveAuthenticatedUser($request);

        $updated = SamplingTargetEngineService::saveDigiliveLocks(
            $periodCode,
            (array)$request->input('locks', []),
            $user?->name ?: 'Supervisor QA'
        );

        return response()->json([
            'success' => true,
            'message' => "{$updated} penguncian S.1 / S.2 CSO Digilive berhasil disimpan.",
            'updated_count' => $updated,
            'data' => SamplingTargetEngineService::getDigiliveLocksForPeriod($periodCode),
        ]);
    }

    /**
     * Controlled SPV endpoint to unlock non-completed sticky CSO slots on Target 1 / Target 2.
     * POST /api/sampling/targets/cso/unlock
     */
    public function unlockCsoTargets(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'period' => 'nullable|string',
            'half' => 'nullable|in:2w_awal,2w_akhir',
            'evaluator_name' => 'nullable|string',
            'agent_ids' => 'nullable|array',
            'only_non_completed' => 'nullable|boolean',
        ]);

        $periodCode = $request->input('period', now()->format('Y-m'));
        $half = $request->input('half');
        $evaluator = $request->input('evaluator_name');
        $agentIds = $request->input('agent_ids');
        $onlyNonCompleted = $request->boolean('only_non_completed', true);

        $unlocked = SamplingTargetEngineService::unlockCsoSlots(
            $periodCode,
            $half,
            $evaluator,
            $agentIds,
            $onlyNonCompleted
        );

        return response()->json([
            'success' => true,
            'message' => $unlocked > 0
                ? "Berhasil membuka kunci {$unlocked} slot Target CSO belum selesai pada periode {$periodCode}."
                : "Tidak ada slot non-COMPLETED yang perlu dibuka kuncinya (slot aktif/COMPLETED tetap melekat aman).",
            'unlocked_count' => $unlocked,
        ]);
    }
}
