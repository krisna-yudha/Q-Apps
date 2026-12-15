<?php

namespace App\Services\Sampling;

use App\Models\Agent;
use App\Models\EvaluatorSampling;
use App\Models\SamplingAssignment;
use App\Models\SamplingPeriod;
use App\Models\SamplingTarget;
use App\Models\SamplingTargetCso;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Sampling\NakerVerificationService;
use Illuminate\Support\Facades\DB;

class SamplingTargetEngineService
{
    public const DEFAULT_TARGET_PER_QA = 290; // ~145 Under-Team CSO (2W Awal tgl 1-15) + ~145 Under-Team CSO (2W Akhir tgl 16-akhir)
    public const DEFAULT_UNDER_TEAM_PER_2W = 145; // Digilive + Inbound + DM/Sosmed (+ Email kondisional), diluar BO & OB
    public const EXTERNAL_TARGET_PER_QA = 32; // Estimasi BO & OB (kondisional luar Under-Team 145)
    public const FULL_SITE_TARGET_PER_QA = 322; // ~161 CSO x 2 (2W Awal + 2W Akhir)
    public const DAILY_BASE_BUCKET = 14; // 10 Digilive + 3 Inbound = 13 + 1 DM/Sosmed = 14 (+ kondisional Email/BO/OB max 1/hr)
    public const WORKING_DAYS_PER_HALF = 11; // 11 Hari Kerja efektif di 2W Awal & 11 HK di 2W Akhir
    public const DEFAULT_MANDATORY_PER_CSO = 1; // 1x wajib per CSO Under-Team per periode 2-Week
    public const OPTIONAL_MAX_PER_CSO = 2;      // Max 2x sebulan (1x di 2W Awal + 1x di 2W Akhir), 3x dilarang

    /**
     * Determine 2-week half-period key ('2w_awal' for day 1-15, '2w_akhir' for day 16-end).
     */
    public static function getHalfPeriodKey(\Carbon\Carbon $date): string
    {
        return ((int)$date->day <= 15) ? '2w_awal' : '2w_akhir';
    }

    /**
     * Resolve start & end Carbon dates + label for a 2-week half-period key inside YYYY-MM.
     */
    public static function getHalfPeriodDateBounds(string $periodCode, string $halfKey): array
    {
        $parts = explode('-', $periodCode);
        $year = (int)($parts[0] ?? now()->year);
        $month = (int)($parts[1] ?? now()->month);
        $first = \Carbon\Carbon::createFromDate($year, $month, 1)->startOfDay();
        $lastDay = (int)$first->daysInMonth;

        if ($halfKey === '2w_akhir') {
            return [
                $first->copy()->day(min(16, $lastDay))->startOfDay(),
                $first->copy()->endOfMonth()->endOfDay(),
                "2 Week Akhir (Tgl 16–{$lastDay})",
            ];
        }

        return [
            $first->copy()->startOfDay(),
            $first->copy()->day(min(15, $lastDay))->endOfDay(),
            '2 Week Awal (Tgl 1–15)',
        ];
    }

    /**
     * Count remaining Mon-Fri working days from $date (inclusive) until end of active 2-week window.
     */
    public static function getRemainingWorkDaysInHalf(\Carbon\Carbon $date): int
    {
        $halfKey = self::getHalfPeriodKey($date);
        [, $halfEnd] = self::getHalfPeriodDateBounds($date->format('Y-m'), $halfKey);

        $cur = $date->copy()->startOfDay();
        $end = $halfEnd->copy()->startOfDay();
        if ($cur->gt($end)) {
            return 1;
        }

        $workDays = 0;
        while ($cur->lte($end)) {
            if ($cur->dayOfWeek !== \Carbon\Carbon::SATURDAY && $cur->dayOfWeek !== \Carbon\Carbon::SUNDAY) {
                $workDays++;
            }
            $cur->addDay();
        }
        return max(1, $workDays);
    }

    /**
     * Classify an Agent channel/sub_channel into canonical operational group or null if Non-CSO.
     */
    public static function classifyAgentServiceGroup(?string $channel, ?string $subChannel = null): ?string
    {
        $ch = strtoupper(trim((string)$channel));
        $sub = strtoupper(trim((string)$subChannel));
        $combined = trim("{$ch} {$sub}");

        if ($combined === '' || str_contains($combined, 'PENDUKUNG') || str_contains($combined, 'NON CSO')
            || str_contains($combined, 'KOORDINATOR') || str_contains($combined, 'TEAM LEADER')
            || str_contains($combined, 'TRAINER') || str_contains($combined, 'QUALITY ASSURANCE')
            || str_contains($combined, 'SUPERVISOR')) {
            return null;
        }
        if (str_contains($combined, 'BACK OFFICE') || str_contains($combined, 'BACKOFFICE')) {
            return 'BACK OFFICE';
        }
        if (str_contains($combined, 'OUTBOUND CALL') || str_contains($combined, 'OUTBOND CALL') || $ch === 'OUTBOUND CALL' || $ch === 'OUTBOND') {
            return 'OUTBOND';
        }
        if (str_contains($combined, 'EMAIL')) {
            return 'EMAIL';
        }
        if (str_contains($combined, 'SOCMED') || str_contains($combined, 'SOSMED') || str_contains($combined, 'SOCIAL MEDIA')) {
            return 'DM_SOSMED';
        }
        if (str_contains($combined, 'DIGILIVE') || str_contains($combined, 'MY ICON') || str_contains($combined, 'MYICON')) {
            return 'DIGILIVE';
        }
        if (str_contains($combined, 'INBOUND')) {
            return 'INBOUND';
        }
        return null;
    }

    /**
     * Fetch active Semarang operational CSOs split into Q-Apps Under-Team (~145) vs External (BO & OB).
     */
    public static function getUnderTeamRoster(): array
    {
        $smgSiteId = NakerVerificationService::getSemarangSiteId();
        $activeAgents = Agent::where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function ($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)->orWhereNull('site_id');
                } else {
                    $q->where('site_id', 1)->orWhereNull('site_id');
                }
            })
            ->where(function ($q) {
                $q->where('name', 'not like', '%.01%')
                  ->where('name', 'not like', '%CSO.01%')
                  ->where('name', 'not like', '%OB.01%')
                  ->where('name', 'not like', '%BO.01%')
                  ->where('name', 'not like', '%AS.01%');
            })
            ->orderBy('channel', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::orderBy('channel', 'asc')->orderBy('name', 'asc')->get();
        }

        $underTeam = collect();
        $externalBoOb = collect();
        $breakdown = [
            'DIGILIVE'    => 0,
            'INBOUND'     => 0,
            'DM_SOSMED'   => 0,
            'EMAIL'       => 0,
            'BACK OFFICE' => 0,
            'OUTBOND'     => 0,
        ];

        foreach ($activeAgents as $ag) {
            $group = self::classifyAgentServiceGroup($ag->channel, $ag->sub_channel);
            if ($group === null) {
                continue;
            }
            $ag->service_group = $group;
            $breakdown[$group] = ($breakdown[$group] ?? 0) + 1;
            if (in_array($group, ['BACK OFFICE', 'OUTBOND'], true)) {
                $externalBoOb->push($ag);
            } else {
                $underTeam->push($ag);
            }
        }

        return [
            'under_team_agents'   => $underTeam->values(),
            'external_agents'     => $externalBoOb->values(),
            'all_operational'     => $underTeam->concat($externalBoOb)->values(),
            'under_team_count'    => $underTeam->count(),
            'external_count'      => $externalBoOb->count(),
            'total_cso_count'     => $underTeam->count() + $externalBoOb->count(),
            'breakdown'           => $breakdown,
        ];
    }

    /**
     * Get default required sub-category targets (Kategori Wajib Sampling min 5 per QA).
     */
    public static function getDefaultRequiredSubCategoryTargets(): array
    {
        return [
            ['key' => 'INFORMASI_UBAH_DATA',      'label' => 'Informasi Ubah Data',      'category' => 'INFORMASI', 'min_target' => 5, 'keywords' => ['UBAH DATA'], 'enabled' => true],
            ['key' => 'INFORMASI_UPGRADE',        'label' => 'Informasi Upgrade',        'category' => 'INFORMASI', 'min_target' => 5, 'keywords' => ['UPGRADE'], 'enabled' => true],
            ['key' => 'INFORMASI_DOWNGRADE',      'label' => 'Informasi Downgrade',      'category' => 'INFORMASI', 'min_target' => 5, 'keywords' => ['DOWNGRADE'], 'enabled' => true],
            ['key' => 'INFORMASI_GANTI_PASSWORD', 'label' => 'Informasi Ganti Password', 'category' => 'INFORMASI', 'min_target' => 5, 'keywords' => ['GANTI PASSWORD', 'PASSWORD'], 'enabled' => true],
            ['key' => 'INFORMASI_GANTI_SSID',     'label' => 'Informasi Ganti Nama SSID','category' => 'INFORMASI', 'min_target' => 5, 'keywords' => ['GANTI NAMA SSID', 'NAMA SSID', 'SSID'], 'enabled' => true],
            ['key' => 'KELUHAN_BILLING',          'label' => 'Keluhan Billing',          'category' => 'KELUHAN',   'min_target' => 5, 'keywords' => ['BILLING', 'TAGIHAN'], 'enabled' => true],
            ['key' => 'KELUHAN_ISOLIR',           'label' => 'Keluhan Isolir',           'category' => 'KELUHAN',   'min_target' => 5, 'keywords' => ['ISOLIR'], 'enabled' => true],
            ['key' => 'KELUHAN_LAIN_LAIN',        'label' => 'Keluhan Lain-lain',        'category' => 'KELUHAN',   'min_target' => 5, 'keywords' => ['KELUHAN - LAIN', 'KELUHAN LAIN'], 'enabled' => true],
        ];
    }

    /**
     * Get active week key (w1..w5) for a given date.
     */
    public static function getActiveWeekKey(\Carbon\Carbon $date): string
    {
        $day = (int)$date->day;
        if ($day <= 7) return 'w1';
        if ($day <= 14) return 'w2';
        if ($day <= 21) return 'w3';
        if ($day <= 28) return 'w4';
        return 'w5';
    }

    /**
     * Get or build proportional Kluster A, B, C, D from Master NAKER CSOs and weekly rotation for QAs.
     */
    public static function getOrBuildCsoClusters(SamplingPeriod $period, bool $forceRebuild = false): array
    {
        $existing = $period->cso_clusters;
        if (!$forceRebuild && is_array($existing) && !empty($existing['clusters']) && !empty($existing['rotation'])) {
            return $existing;
        }

        $roster = self::getUnderTeamRoster();
        $operationalAgents = $roster['all_operational'];
        $underTeamAgents = $roster['under_team_agents'];

        // Distribute CSOs proportionally (round-robin across sorted operational list) into Clusters A, B, C, D for legacy UI compatibility
        $clusterNames = ['A', 'B', 'C', 'D'];
        $clusters = [
            'A' => [],
            'B' => [],
            'C' => [],
            'D' => [],
        ];
        $agentClusterMap = [];

        $clusterSource = $underTeamAgents->isNotEmpty() ? $underTeamAgents : $operationalAgents;
        foreach ($clusterSource->values() as $idx => $ag) {
            $cName = $clusterNames[$idx % 4];
            $clusters[$cName][] = [
                'agent_id' => (int)$ag->id,
                'name' => $ag->name,
                'nik' => $ag->nik,
                'channel' => $ag->channel ?: 'Inbound',
                'sub_channel' => $ag->sub_channel ?: '-',
                'service_group' => $ag->service_group ?? 'INBOUND',
            ];
            $agentClusterMap[(int)$ag->id] = $cName;
        }

        $qaUsers = User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->orderBy('id', 'asc')
            ->pluck('name')
            ->toArray();

        if (empty($qaUsers)) {
            $qaUsers = SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->pluck('evaluator_name')
                ->toArray();
        }

        // Default Under-Team Model: setiap QA memegang penuh ~145 Under-Team CSO (2W Awal & 2W Akhir),
        // sedangkan rotation A-D dipertahankan sebagai fallback kompatibilitas tampilan lama.
        $rotation = [
            'w1' => [],
            'w2' => [],
            'w3' => [],
            'w4' => [],
            'w5' => [],
        ];

        $totalQas = max(1, count($qaUsers));
        $groupSize = max(1, (int)ceil($totalQas / 4));
        foreach ($qaUsers as $qaIdx => $qaName) {
            $baseGroup = intdiv($qaIdx, $groupSize) % 4;
            $rotation['w1'][$qaName] = $clusterNames[$baseGroup];
            $rotation['w2'][$qaName] = $clusterNames[($baseGroup + 1) % 4];
            $rotation['w3'][$qaName] = $clusterNames[($baseGroup + 2) % 4];
            $rotation['w4'][$qaName] = $clusterNames[($baseGroup + 3) % 4];
            $rotation['w5'][$qaName] = $clusterNames[$baseGroup];
        }

        $clusterPayload = [
            'mode' => 'UNDER_TEAM_145_2W',
            'total_cso' => $roster['total_cso_count'],
            'under_team_count' => $roster['under_team_count'],
            'external_count' => $roster['external_count'],
            'service_breakdown' => $roster['breakdown'],
            'clusters' => $clusters,
            'agent_cluster_map' => $agentClusterMap,
            'rotation' => $rotation,
            'generated_at' => now()->toIso8601String(),
        ];

        $period->update(['cso_clusters' => $clusterPayload]);

        return $clusterPayload;
    }

    /**
     * Compute Under-Team Q-Apps (~145 CSO) and External (BO/OB) progress per QA per 2-Week period ('2w_awal' vs '2w_akhir').
     */
    public static function getUnderTeamProgress(SamplingPeriod $period, ?string $halfKey = null): array
    {
        $roster = self::getUnderTeamRoster();
        $activeHalf = $halfKey ?: self::getHalfPeriodKey(now());

        $qaUsers = User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->orderBy('id', 'asc')
            ->pluck('name')
            ->toArray();

        if (empty($qaUsers)) {
            $qaUsers = SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->pluck('evaluator_name')
                ->toArray();
        }

        $assignments = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->select('evaluator_name', 'agent_id', 'assigned_at', 'status')
            ->get();

        // Build normalized QA lookup so dot/space differences map to canonical QA names
        $qaCanonicalLookup = [];
        foreach ($qaUsers as $qn) {
            $upper = strtoupper(trim((string)$qn));
            $qaCanonicalLookup[$upper] = $qn;
            $qaCanonicalLookup[str_replace('.', ' ', $upper)] = $qn;
            $qaCanonicalLookup[str_replace(' ', '.', $upper)] = $qn;
        }

        $countsByHalf = [
            '2w_awal'  => [],
            '2w_akhir' => [],
        ];
        foreach ($qaUsers as $qn) {
            $countsByHalf['2w_awal'][$qn] = [];
            $countsByHalf['2w_akhir'][$qn] = [];
        }

        foreach ($assignments as $a) {
            $rawQa = strtoupper(trim((string)$a->evaluator_name));
            $canonQa = $qaCanonicalLookup[$rawQa]
                ?? ($qaCanonicalLookup[str_replace('.', ' ', $rawQa)] ?? $a->evaluator_name);
            if (!$canonQa) continue;

            $aHalf = $a->assigned_at ? self::getHalfPeriodKey(\Carbon\Carbon::parse($a->assigned_at)) : '2w_awal';
            $agId = (int)$a->agent_id;
            if (!isset($countsByHalf[$aHalf][$canonQa])) {
                $countsByHalf[$aHalf][$canonQa] = [];
            }
            $countsByHalf[$aHalf][$canonQa][$agId] = ($countsByHalf[$aHalf][$canonQa][$agId] ?? 0) + 1;
        }

        $underTeamAgents = $roster['under_team_agents'];
        $externalAgents = $roster['external_agents'];
        $underTeamCount = $underTeamAgents->count();

        $perQaSummary = [];
        foreach ($qaUsers as $qn) {
            $qaSummary = ['evaluator_name' => $qn];
            foreach (['2w_awal', '2w_akhir'] as $hk) {
                $map = $countsByHalf[$hk][$qn] ?? [];
                $sampled = 0;
                $svcStats = [
                    'DIGILIVE'  => ['total' => 0, 'sampled' => 0],
                    'INBOUND'   => ['total' => 0, 'sampled' => 0],
                    'DM_SOSMED' => ['total' => 0, 'sampled' => 0],
                    'EMAIL'     => ['total' => 0, 'sampled' => 0],
                ];
                foreach ($underTeamAgents as $ag) {
                    $g = $ag->service_group ?? 'INBOUND';
                    if (!isset($svcStats[$g])) $svcStats[$g] = ['total' => 0, 'sampled' => 0];
                    $svcStats[$g]['total']++;
                    if (($map[(int)$ag->id] ?? 0) >= 1) {
                        $sampled++;
                        $svcStats[$g]['sampled']++;
                    }
                }
                $extSampled = 0;
                foreach ($externalAgents as $ag) {
                    if (($map[(int)$ag->id] ?? 0) >= 1) {
                        $extSampled++;
                    }
                }
                $qaSummary[$hk] = [
                    'under_team_total'   => $underTeamCount,
                    'sampled_count'      => $sampled,
                    'unsampled_count'    => max(0, $underTeamCount - $sampled),
                    'completion_pct'     => $underTeamCount > 0 ? round(($sampled / $underTeamCount) * 100, 1) : 0.0,
                    'external_total'     => $externalAgents->count(),
                    'external_sampled'   => $extSampled,
                    'by_service'         => $svcStats,
                ];
            }
            $perQaSummary[] = $qaSummary;
        }

        return [
            'active_half'         => $activeHalf,
            'total_all_cso'       => $roster['total_cso_count'],
            'total_under_team'    => $underTeamCount,
            'total_external_bo_ob'=> $externalAgents->count(),
            'service_breakdown'   => $roster['breakdown'],
            'under_team_agents'   => $underTeamAgents->map(fn($ag) => [
                'agent_id'      => (int)$ag->id,
                'name'          => $ag->name,
                'nik'           => $ag->nik,
                'channel'       => $ag->channel ?: 'Inbound',
                'sub_channel'   => $ag->sub_channel ?: '-',
                'service_group' => $ag->service_group ?? 'INBOUND',
                'is_under_team' => true,
            ])->values(),
            'external_agents'     => $externalAgents->map(fn($ag) => [
                'agent_id'      => (int)$ag->id,
                'name'          => $ag->name,
                'nik'           => $ag->nik,
                'channel'       => $ag->channel ?: 'Back Office',
                'sub_channel'   => $ag->sub_channel ?: '-',
                'service_group' => $ag->service_group ?? 'BACK OFFICE',
                'is_under_team' => false,
            ])->values(),
            'per_qa_half_counts'  => $countsByHalf,
            'per_qa_summary'      => $perQaSummary,
        ];
    }

    /**
     * Get or create a sampling period record.
     */
    public static function getOrCreatePeriod(string $periodCode = '2026-08'): SamplingPeriod
    {
        $parts = explode('-', $periodCode);
        $year = isset($parts[0]) ? (int)$parts[0] : 2026;
        $month = isset($parts[1]) ? (int)$parts[1] : 8;

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        $monthName = ($monthNames[$month] ?? "Bulan $month") . " $year";

        return SamplingPeriod::firstOrCreate(
            ['period_code' => $periodCode],
            [
                'year' => $year,
                'month' => $month,
                'name' => $monthName,
                'target_ca' => 85.00,
                'target_fcr' => 100.00,
                'status' => 'OPEN',
                'daily_category_composition' => [
                    'INFORMASI' => 6,
                    'GANGGUAN' => 2,
                    'KELUHAN' => 6,
                    'PERMOHONAN' => 0,
                ],
                'daily_service_composition' => [
                    'INBOUND' => 3,
                    'EMAIL' => 0,
                    'DIGI DM' => 1,
                    'SOSMED' => 0,
                    'MYICON' => 10,
                    'OUTBOND' => 0,
                    'BACK OFFICE' => 0,
                ],
                'weekly_quota_targets' => [
                    'w1' => 75,
                    'w2' => 70,
                    'w3' => 75,
                    'w4' => 70,
                    'w5' => 0,
                    'total' => 290,
                    'cso_modes' => ['w1' => 1, 'w2' => 1, 'w3' => 1, 'w4' => 1, 'w5' => 1],
                ],
                'cso_sampling_policy' => [
                    'target_per_qa' => self::DEFAULT_TARGET_PER_QA,
                    'under_team_per_2w' => self::DEFAULT_UNDER_TEAM_PER_2W,
                    'mandatory_per_cso' => self::DEFAULT_MANDATORY_PER_CSO,
                    'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
                    'forbid_third' => true,
                    'schema_mode' => 'DEFAULT_145_2W',
                ],
                'required_sub_category_targets' => self::getDefaultRequiredSubCategoryTargets(),
            ]
        );
    }

    /**
     * Generate hierarchical targets for all QAs and Trainers for a given period.
     * Target: Dynamic (default 280 per evaluator: ~170 mandatory 1x CSO + ~110 remaining thematic/optional 2x).
     */
    public static function generatePeriodTargets(string $periodCode = '2026-08'): array
    {
        $period = self::getOrCreatePeriod($periodCode);
        
        $roster = self::getUnderTeamRoster();
        $activeAgents = $roster['under_team_agents'];
        if ($activeAgents->isEmpty()) {
            $activeAgents = $roster['all_operational'];
        }
        $csoCount = $activeAgents->count();

        $csoPolicy = $period->cso_sampling_policy ?: [];
        $weeklyTargets = $period->weekly_quota_targets ?: [];

        $mandatoryPerCso = max(1, min(2, (int)($csoPolicy['mandatory_per_cso'] ?? self::DEFAULT_MANDATORY_PER_CSO)));
        $targetTotal = (int)($weeklyTargets['total'] ?? ($csoPolicy['target_per_qa'] ?? self::DEFAULT_TARGET_PER_QA));
        if ($targetTotal <= 0) $targetTotal = self::DEFAULT_TARGET_PER_QA;

        $mandatoryTotal = $csoCount * $mandatoryPerCso;
        $additionalTarget = max(0, $targetTotal - $mandatoryTotal);

        // 1. QA Evaluators (from User table where role = quality_assurance)
        $qaUsers = User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->orderBy('id', 'asc')
            ->get();
        $qaEvaluators = $qaUsers->pluck('name')->toArray();

        // 2. Trainer QA (from trainers table)
        $trainers = Trainer::where('is_active', true)->where('name', '!=', 'TRN Umum')->get();
        $trainerNames = $trainers->pluck('name')->toArray();

        $generatedTargets = [];

        DB::beginTransaction();
        try {
            // Delete any obsolete QA targets not in active QA list
            if (empty($qaEvaluators)) {
                SamplingTarget::where('sampling_period_id', $period->id)
                    ->where('type', 'QA')
                    ->delete();
            } else {
                SamplingTarget::where('sampling_period_id', $period->id)
                    ->where('type', 'QA')
                    ->whereNotIn('evaluator_name', $qaEvaluators)
                    ->delete();
            }

            if (empty($trainerNames)) {
                SamplingTarget::where('sampling_period_id', $period->id)
                    ->where('type', 'Trainer')
                    ->delete();
            } else {
                SamplingTarget::where('sampling_period_id', $period->id)
                    ->where('type', 'Trainer')
                    ->whereNotIn('evaluator_name', $trainerNames)
                    ->delete();
            }

            $qaTarget = $targetTotal; // Dynamic Standard (Default: 280 Sessions per QA Evaluator per month)

            // Process QAs
            foreach ($qaEvaluators as $index => $qaName) {
                $target = SamplingTarget::updateOrCreate(
                    [
                        'sampling_period_id' => $period->id,
                        'evaluator_name' => $qaName,
                        'type' => 'QA',
                    ],
                    [
                        'target_total' => $qaTarget,
                        'mandatory_per_cso' => $mandatoryPerCso,
                        'cso_count' => $csoCount,
                        'mandatory_total' => min($qaTarget, $mandatoryTotal),
                        'additional_target' => max(0, $qaTarget - min($qaTarget, $mandatoryTotal)),
                    ]
                );

                // Ensure Target Matrix per CSO reflects mandatory_per_cso (1x wajib, 2x opsional, 3x dilarang)
                if ($target->wasRecentlyCreated || SamplingTargetCso::where('sampling_target_id', $target->id)->count() === 0) {
                    foreach ($activeAgents as $ag) {
                        SamplingTargetCso::updateOrCreate(
                            [
                                'sampling_target_id' => $target->id,
                                'agent_id' => $ag->id,
                            ],
                            [
                                'target_sampling' => $mandatoryPerCso,
                            ]
                        );
                    }
                } else {
                    SamplingTargetCso::where('sampling_target_id', $target->id)
                        ->update(['target_sampling' => $mandatoryPerCso]);
                }

                $generatedTargets[] = $target;
            }

            // Ensure clusters are initialized from Master NAKER
            self::getOrBuildCsoClusters($period);

            // Process Trainers
            foreach ($trainerNames as $trnName) {
                $target = SamplingTarget::updateOrCreate(
                    [
                        'sampling_period_id' => $period->id,
                        'evaluator_name' => $trnName,
                        'type' => 'Trainer',
                    ],
                    [
                        'target_total' => $targetTotal,
                        'mandatory_per_cso' => $mandatoryPerCso,
                        'cso_count' => $csoCount,
                        'mandatory_total' => min($targetTotal, $mandatoryTotal),
                        'additional_target' => max(0, $targetTotal - min($targetTotal, $mandatoryTotal)),
                    ]
                );
                $generatedTargets[] = $target;
            }

            // Sync actuals from assessments and evaluator_samplings
            self::syncActuals($periodCode);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'period' => $periodCode,
            'cso_count' => $csoCount,
            'target_total_per_evaluator' => $targetTotal,
            'mandatory_per_cso' => $mandatoryPerCso,
            'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
            'mandatory_total' => min($targetTotal, $mandatoryTotal),
            'additional_total' => max(0, $targetTotal - min($targetTotal, $mandatoryTotal)),
            'total_evaluators' => count($generatedTargets),
            'site_total_quota' => count($generatedTargets) * $targetTotal,
        ];
    }

    /**
     * Sync actual completed samplings and calculate achievement.
     */
    public static function syncActuals(string $periodCode = '2026-08'): void
    {
        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        if (!$period) return;

        $targets = SamplingTarget::where('sampling_period_id', $period->id)->get();

        foreach ($targets as $t) {
            // Count completed real assignments from database
            $assignmentCount = SamplingAssignment::where('sampling_period_id', $period->id)
                ->where('evaluator_name', $t->evaluator_name)
                ->where('status', 'COMPLETED')
                ->count();

            $avgScore = SamplingAssignment::where('sampling_period_id', $period->id)
                ->where('evaluator_name', $t->evaluator_name)
                ->where('status', 'COMPLETED')
                ->whereNotNull('score_ca')
                ->avg('score_ca');

            if ($assignmentCount === 0) {
                $evalSampling = EvaluatorSampling::where('period_month', $periodCode)
                    ->where('evaluator_name', $t->evaluator_name)
                    ->first();
                $actual = $evalSampling ? (int)$evalSampling->actual : 0;
                $avgScore = $evalSampling ? (float)$evalSampling->avg_score : 0.0;
            } else {
                $actual = $assignmentCount;
                $avgScore = $avgScore ? round((float)$avgScore, 2) : 0.0;
            }

            $achPct = $t->target_total > 0 ? round(($actual / $t->target_total) * 100, 2) : 0.0;
            $onTrackThreshold = max(1, (int)round($t->target_total * 0.8));
            $status = ($actual >= $t->target_total) ? 'Achieved' : (($actual >= $onTrackThreshold) ? 'On Track' : 'In Progress');

            $t->update([
                'actual_completed' => $actual,
                'achievement_pct' => $achPct,
                'avg_score' => round($avgScore, 2),
                'status' => $status,
            ]);

            // Sync CSO matrix actuals
            $csoTargets = SamplingTargetCso::where('sampling_target_id', $t->id)->get();
            foreach ($csoTargets as $csoT) {
                $csoCompleted = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->where('evaluator_name', $t->evaluator_name)
                    ->where('agent_id', $csoT->agent_id)
                    ->where('status', 'COMPLETED')
                    ->count();

                $csoT->update([
                    'actual_sampling' => $csoCompleted,
                ]);
            }
        }
    }

    /**
     * Get macro site summary metrics (Segment 2-D Site Overview).
     */
    public static function getSiteSummary(string $periodCode = '2026-08'): array
    {
        $period = self::getOrCreatePeriod($periodCode);
        self::syncActuals($periodCode);

        $targets = SamplingTarget::where('sampling_period_id', $period->id)->get();
        if ($targets->isEmpty()) {
            self::generatePeriodTargets($periodCode);
            $targets = SamplingTarget::where('sampling_period_id', $period->id)->get();
        }

        $qaTargets = $targets->where('type', 'QA');
        $trainerTargets = $targets->where('type', 'Trainer');

        $rosterSummary = self::getUnderTeamRoster();
        $csoCount = $rosterSummary['total_cso_count'] ?: Agent::count();
        $underTeamCsoCount = $rosterSummary['under_team_count'];

        $qaCount = $qaTargets->count();
        $trainerCount = $trainerTargets->count();
        $totalEvaluators = $qaCount + $trainerCount;

        $csoPolicy = $period->cso_sampling_policy ?: [];
        $weeklyTargets = $period->weekly_quota_targets ?: [];

        $targetPerEvaluator = (int)($qaTargets->first()?->target_total ?? ($weeklyTargets['total'] ?? ($csoPolicy['target_per_qa'] ?? self::DEFAULT_TARGET_PER_QA)));
        if ($targetPerEvaluator <= 0) $targetPerEvaluator = self::DEFAULT_TARGET_PER_QA;

        $mandatoryPerCso = (int)($qaTargets->first()?->mandatory_per_cso ?? ($csoPolicy['mandatory_per_cso'] ?? self::DEFAULT_MANDATORY_PER_CSO));
        if ($mandatoryPerCso <= 0) $mandatoryPerCso = self::DEFAULT_MANDATORY_PER_CSO;

        $mandatoryPerQa = min($targetPerEvaluator, $csoCount * $mandatoryPerCso);
        $additionalPerQa = max(0, $targetPerEvaluator - $mandatoryPerQa);

        $totalSiteQuota = $totalEvaluators * $targetPerEvaluator;
        $totalQaQuota = $qaCount * $targetPerEvaluator;
        $totalQaMandatory = $qaCount * $mandatoryPerQa;
        $totalQaAdditional = max(0, $totalQaQuota - $totalQaMandatory);

        $actualQaCompleted = (int)$qaTargets->sum('actual_completed');
        $actualSiteCompleted = (int)$targets->sum('actual_completed');

        $siteAchievement = $totalSiteQuota > 0 ? round(($actualSiteCompleted / $totalSiteQuota) * 100, 2) : 0.0;

        $clusterData = self::getOrBuildCsoClusters($period);
        $underTeamProgress = self::getUnderTeamProgress($period);

        return [
            'period' => $periodCode,
            'period_name' => $period->name,
            'site_name' => 'SEMARANG (SMG)',
            'target_ca' => (float)$period->target_ca,
            'target_fcr' => (float)$period->target_fcr,
            'total_qa' => $qaCount,
            'total_trainer' => $trainerCount,
            'total_evaluators' => $totalEvaluators,
            'total_cso' => $csoCount,
            'under_team_cso_count' => $underTeamCsoCount,
            'external_bo_ob_count' => $rosterSummary['external_count'],
            'target_per_evaluator' => $targetPerEvaluator,
            'mandatory_per_cso' => $mandatoryPerCso,
            'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
            'forbid_third' => true,
            'sampling_density_per_cso' => $qaCount * $mandatoryPerCso,
            'mandatory_per_qa' => $mandatoryPerQa,
            'additional_per_qa' => $additionalPerQa,
            'total_site_quota' => $totalSiteQuota,
            'total_qa_quota' => $totalQaQuota,
            'total_qa_mandatory' => $totalQaMandatory,
            'total_qa_additional' => $totalQaAdditional,
            'actual_qa_completed' => $actualQaCompleted,
            'actual_site_completed' => $actualSiteCompleted,
            'site_achievement_pct' => $siteAchievement,
            'qa_evaluators' => $qaTargets->values(),
            'trainer_evaluators' => $trainerTargets->values(),
            'cso_sampling_policy' => [
                'target_per_qa' => $targetPerEvaluator,
                'under_team_per_2w' => $underTeamCsoCount,
                'external_target_per_qa' => max(0, ($rosterSummary['external_count'] ?? 16) * 2),
                'full_target_per_qa' => $csoCount * 2,
                'mandatory_per_cso' => $mandatoryPerCso,
                'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
                'forbid_third' => true,
                'schema_mode' => 'DEFAULT_145_2W',
            ],
            'scheme_145_2w_breakdown' => [
                'schema_mode' => 'DEFAULT_145_2W',
                'total_all_cso' => $csoCount,
                'qapps_under_team_per_2w' => $underTeamCsoCount,
                'monthly_under_team_target' => $underTeamCsoCount * 2,
                'working_days_per_half' => self::WORKING_DAYS_PER_HALF,
                'daily_base_bucket' => 13,
                'daily_dm_sosmed_bucket' => 1,
                'daily_total_bucket' => 14,
                'active_half' => $underTeamProgress['active_half'] ?? '2w_awal',
                'in_apps_services' => [
                    'MYICON'    => ['cso' => $rosterSummary['breakdown']['DIGILIVE'] ?? 104, 'daily' => 10, 'rule' => '10/hari nama berbeda (1x/2-Week)'],
                    'INBOUND'   => ['cso' => $rosterSummary['breakdown']['INBOUND'] ?? 28, 'daily' => 3, 'rule' => '3/hari nama berbeda (1x/2-Week)'],
                    'DIGI DM'   => ['cso' => $rosterSummary['breakdown']['DM_SOSMED'] ?? 11, 'daily' => 1, 'rule' => '2 Week Awal (Tgl 1–15) Full DM, 1/hari nama berbeda'],
                    'SOSMED'    => ['cso' => $rosterSummary['breakdown']['DM_SOSMED'] ?? 11, 'daily' => 1, 'rule' => '2 Week Akhir (Tgl 16–Akhir) Full Sosmed, 1/hari nama berbeda'],
                    'EMAIL'     => ['cso' => $rosterSummary['breakdown']['EMAIL'] ?? 4, 'daily' => 'Kondisional', 'rule' => 'Masuk Under-Team, max 1/hari (dibagi hari, tuntas <= tgl 15 & akhir bulan)'],
                ],
                'external_conditional_services' => [
                    'BACK OFFICE' => ['cso' => $rosterSummary['breakdown']['BACK OFFICE'] ?? 8, 'rule' => 'Luar Under-Team 145, kondisional max 1/hari jika diupload'],
                    'OUTBOND'     => ['cso' => $rosterSummary['breakdown']['OUTBOND'] ?? 9, 'rule' => 'Luar Under-Team 145, kondisional max 1/hari jika diupload'],
                ],
                'daily_themes' => ['KELUHAN' => 6, 'INFORMASI' => 6, 'GANGGUAN' => 2, 'PERMOHONAN' => 0],
            ],
            'under_team_progress' => $underTeamProgress['per_qa_summary'] ?? [],
            'weekly_quota_targets' => $weeklyTargets,
            'selected_sub_categories' => AutoDistributionEngineService::normalizeSubCategorySelections($period->selected_sub_categories ?: []),
            'required_sub_category_targets' => $period->required_sub_category_targets ?: self::getDefaultRequiredSubCategoryTargets(),
            'qa_custom_category_rules' => $period->qa_custom_category_rules ?: [],
            'cluster_summary' => [
                'A' => count($clusterData['clusters']['A'] ?? []),
                'B' => count($clusterData['clusters']['B'] ?? []),
                'C' => count($clusterData['clusters']['C'] ?? []),
                'D' => count($clusterData['clusters']['D'] ?? []),
            ],
        ];
    }
}
