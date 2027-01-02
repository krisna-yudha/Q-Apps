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
    public const MIN_MONTHLY_TARGET_PER_QA = 300; // Minimum kuota bulanan QA Evaluator (lantai minimal 300 sesi/bulan)
    public const DEFAULT_TARGET_PER_QA = 300; // Fallback minimal 300 atau 2x active Under-Team CSO bila > 300
    public const DEFAULT_UNDER_TEAM_PER_2W = 150; // Digilive All (iChat) + Inbound + Email + Outbound Call (Tanpa Back Office)
    public const EXTERNAL_TARGET_PER_QA = 0; // Seluruh CSO operasional disamaratakan 2x/bulan pada Under-Team
    public const FULL_SITE_TARGET_PER_QA = 300;
    public const DAILY_BASE_BUCKET = 14; // Komposisi default harian iChat + Non-Digilive (Tanpa Back Office)
    public const WORKING_DAYS_PER_HALF = 11; // 11 Hari Kerja efektif di 2W Awal & 11 HK di 2W Akhir
    public const DEFAULT_MANDATORY_PER_CSO = 1; // 1x wajib per CSO per periode 2-Week (Tgl 1-15 & Tgl 16-31)
    public const OPTIONAL_MAX_PER_CSO = 2;      // Max 2x sebulan (1x di 2W Awal + 1x di 2W Akhir), 3x dilarang
    public const MAX_SITE_SLOTS_PER_CSO_PER_HALF = 7; // Opsi B: Setiap CSO cukup disampling maks 7x oleh 7 QA berbeda per 2-Week (0/7 T1 + 0/7 T2 = 0/14 sebulan)

    public const ICHAT_LOCK_OPTIONS = [
        'ALL',
        'I-Chat',
        'Layanan DM',
        'Comment Instagram',
        'Google Play',
    ];

    /**
     * Normalisasi pilihan kunci layanan iChat SPV (S.1 / S.2) menjadi label kanonik 2027 atau null (= Semua iChat).
     */
    public static function normalizeDigiliveLockService(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = strtoupper(trim((string)$raw));
        if ($clean === '' || $clean === 'ALL' || $clean === 'SEMUA' || str_contains($clean, 'SEMUA ICHAT') || str_contains($clean, 'BEBAS')) {
            return null;
        }
        if (str_contains($clean, 'COMMENT') || str_contains($clean, 'KOMENTAR')) {
            return 'Comment Instagram';
        }
        if (str_contains($clean, 'INSTAGRAM') || str_contains($clean, 'LAYANAN DM') || $clean === 'DM' || $clean === 'DIGI DM' || $clean === 'SOSMED' || $clean === 'SOCMED') {
            return 'Layanan DM';
        }
        if (str_contains($clean, 'PLAY') || str_contains($clean, 'GOOGLE')) {
            return 'Google Play';
        }
        if (str_contains($clean, 'I-CHAT') || str_contains($clean, 'ICHAT') || str_contains($clean, 'MYICON') || str_contains($clean, 'MY ICON') || str_contains($clean, 'LIVE CHAT') || str_contains($clean, 'DIGILIVE')) {
            return 'I-Chat';
        }
        return null;
    }

    /**
     * Cek apakah group/channel termasuk kategori Digilive All (menggunakan iChat).
     */
    public static function isDigiliveGroup(?string $group, ?string $channel = null): bool
    {
        $g = strtoupper(trim((string)$group));
        if (in_array($g, ['DIGILIVE', 'DM_SOSMED'], true)) {
            return true;
        }
        $ch = strtoupper(trim((string)$channel));
        return str_contains($ch, 'DIGILIVE')
            || str_contains($ch, 'SOCMED')
            || str_contains($ch, 'SOSMED')
            || str_contains($ch, 'MY ICON')
            || str_contains($ch, 'MYICON')
            || str_contains($ch, 'ICHAT');
    }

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
     * Classify an Agent channel/sub_channel into canonical operational group or null if Non-CSO / Excluded (Back Office removed in 2027).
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
        // Formula 2027 Point 10: Hapus Back Office dari sampling Non-Digilive
        if (str_contains($combined, 'BACK OFFICE') || str_contains($combined, 'BACKOFFICE') || str_contains($combined, 'ESKALASI BO')) {
            return null;
        }
        if (str_contains($combined, 'OUTBOUND') || str_contains($combined, 'OUTBOND') || $ch === 'OUTBOUND CALL' || $ch === 'OUTBOND' || $ch === 'OBC') {
            return str_contains($combined, 'EMAIL') ? 'EMAIL' : 'OUTBOND';
        }
        if (str_contains($combined, 'EMAIL')) {
            return 'EMAIL';
        }
        // Formula 2027 Point 3 & 5: Seluruh Socmed & Digilive disatukan menjadi Digilive All (tarikan iChat).
        // Gunakan $ch terlebih dahulu bila channel NAKER eksplisit Non-Digilive agar CSO mutasi tidak nyangkut.
        $isExplicitNonDigilive = in_array($ch, ['INBOUND', 'EMAIL', 'EMAIL INBOUND', 'EMAIL OUTBOUND', 'OUTBOUND CALL', 'OUTBOND', 'OUTBOUND'], true);
        if (!$isExplicitNonDigilive && (
            str_contains($combined, 'SOCMED') || str_contains($combined, 'SOSMED') || str_contains($combined, 'SOCIAL MEDIA')
            || str_contains($combined, 'DIGILIVE') || str_contains($combined, 'MY ICON') || str_contains($combined, 'MYICON')
            || str_contains($combined, 'ICHAT')
        )) {
            return 'DIGILIVE';
        }
        if (str_contains($combined, 'INBOUND')) {
            return 'INBOUND';
        }
        return null;
    }

    /**
     * Fetch active Semarang operational CSOs (equal 2x/bulan across all active services, mengacu plotting Master NAKER terbaru, tanpa Back Office).
     */
    public static function getUnderTeamRoster(): array
    {
        $smgSiteId = NakerVerificationService::getSemarangSiteId();

        // Overlay latest active NAKER plotting (employee_assignments status=1) so name/service/sub_service stay strictly synced
        $latestAssignments = \App\Models\EmployeeAssignment::with(['employee', 'service'])
            ->where('status', true)
            ->orderByDesc('id')
            ->get()
            ->unique('employee_id');
        $latestAssignmentsByEmp = $latestAssignments->keyBy('employee_id');
        $latestAssignmentsBySip = [];
        $latestAssignmentsByNormName = [];
        foreach ($latestAssignments as $la) {
            if ($la->employee?->sip_id) {
                $latestAssignmentsBySip[strtolower(trim((string)$la->employee->sip_id))] = $la;
            }
            if ($la->employee?->name) {
                $normClean = preg_replace('/[^a-z0-9]/', '', strtolower(NakerVerificationService::cleanCsoName((string)$la->employee->name)));
                if ($normClean !== '') {
                    $latestAssignmentsByNormName[$normClean] = $la;
                }
            }
        }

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
            ->orderByDesc('id')
            ->get();

        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::orderByDesc('id')->get();
        }

        // Deduplicate by resolved employee/NIK/Name & overlay latest active EmployeeAssignment plotting
        $dedupedAgents = collect();
        $seenKeys = [];
        foreach ($activeAgents as $ag) {
            $ea = null;
            if ($latestAssignmentsByEmp->isNotEmpty()) {
                if (!empty($ag->employee_id)) {
                    $ea = $latestAssignmentsByEmp->get((int)$ag->employee_id);
                }
                if (!$ea && !empty($ag->nik)) {
                    $ea = $latestAssignmentsBySip[strtolower(trim((string)$ag->nik))] ?? null;
                }
                if (!$ea && !empty($ag->name)) {
                    $agNorm = preg_replace('/[^a-z0-9]/', '', strtolower(NakerVerificationService::cleanCsoName((string)$ag->name)));
                    $ea = $latestAssignmentsByNormName[$agNorm] ?? null;
                }

                if ($ea) {
                    $ag->employee_id = (int)$ea->employee_id;
                    if ($ea->service?->name) {
                        $ag->channel = $ea->service->name;
                    }
                    $resolvedEaSub = trim((string)($ea->sub_service ?: ($ea->employee?->sub_service ?? '')));
                    $ag->sub_channel = $resolvedEaSub !== '' ? $resolvedEaSub : null;
                    if ($ea->employee?->name) {
                        $ag->name = $ea->employee->name;
                    }
                    if ($ea->employee?->sip_id) {
                        $ag->nik = $ea->employee->sip_id;
                    }
                } else {
                    // Master NAKER aktif tersedia tetapi CSO tidak ada di plotting aktif terbaru
                    continue;
                }
            }

            $key = !empty($ag->employee_id)
                ? 'EMP:' . $ag->employee_id
                : 'NAME:' . NakerVerificationService::cleanCsoName((string)$ag->name);
            if ($key === 'NAME:' || isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;
            $dedupedAgents->push($ag);
        }

        $activeAgents = $dedupedAgents->sortBy([
            fn($a, $b) => strcmp((string)$a->channel, (string)$b->channel),
            fn($a, $b) => strcmp((string)$a->name, (string)$b->name),
        ])->values();

        $underTeam = collect();
        $externalBoOb = collect();
        $breakdown = [
            'DIGILIVE' => 0,
            'INBOUND'  => 0,
            'EMAIL'    => 0,
            'OUTBOND'  => 0,
        ];

        foreach ($activeAgents as $ag) {
            $group = self::classifyAgentServiceGroup($ag->channel, $ag->sub_channel);
            if ($group === null) {
                continue;
            }
            $ag->service_group = $group;
            $breakdown[$group] = ($breakdown[$group] ?? 0) + 1;
            $underTeam->push($ag);
        }

        return [
            'under_team_agents' => $underTeam->values(),
            'external_agents'   => $externalBoOb->values(),
            'all_operational'   => $underTeam->values(),
            'under_team_count'  => $underTeam->count(),
            'external_count'    => 0,
            'total_cso_count'   => $underTeam->count(),
            'breakdown'         => $breakdown,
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
        if ($day <= 15) return 'w2'; // Target 1 / 2W Awal: Tgl 1–15
        if ($day <= 22) return 'w3';
        if ($day <= 28) return 'w4';
        return 'w5'; // Target 2 / 2W Akhir: Tgl 16–Akhir Bulan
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
     * Build canonical QA name lookup so minor dot/space formatting differences resolve consistently.
     */
    public static function buildQaCanonicalLookup(array $qaNames): array
    {
        $lookup = [];
        foreach ($qaNames as $qn) {
            $upper = strtoupper(trim((string)$qn));
            if ($upper === '') continue;
            $lookup[$upper] = $qn;
            $lookup[str_replace('.', ' ', $upper)] = $qn;
            $lookup[str_replace(' ', '.', $upper)] = $qn;
        }
        return $lookup;
    }

    /**
     * Resolve a raw QA evaluator name against a canonical lookup.
     */
    public static function resolveCanonicalQaName(?string $rawName, array $qaCanonicalLookup): string
    {
        $rawUpper = strtoupper(trim((string)$rawName));
        if ($rawUpper === '') return '';
        return $qaCanonicalLookup[$rawUpper]
            ?? ($qaCanonicalLookup[str_replace('.', ' ', $rawUpper)]
                ?? ($qaCanonicalLookup[str_replace(' ', '.', $rawUpper)] ?? trim((string)$rawName)));
    }

    /**
     * Persist sticky locks on sampling_target_cso for Target 1 (Tgl 1–15) and Target 2 (Tgl 16–Akhir)
     * whenever assignments are distributed/active/completed so recalling tickets does not reset Target 1/2 to 0.
     */
    public static function lockCsoTargetsFromAssignments(SamplingPeriod $period, iterable $assignments): void
    {
        $qaTargets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->get();

        if ($qaTargets->isEmpty()) {
            return;
        }

        $qaTargetByName = $qaTargets->keyBy('evaluator_name');
        $qaLookup = self::buildQaCanonicalLookup($qaTargetByName->keys()->all());
        $roster = self::getUnderTeamRoster();
        $opMetaById = [];
        foreach (($roster['all_operational'] ?? []) as $op) {
            $g = (string)($op->service_group ?? 'INBOUND');
            $opMetaById[(int)$op->id] = [
                'is_under_team' => !in_array($g, ['BACK OFFICE', 'OUTBOND'], true),
                'service_group' => $g,
            ];
        }

        $lockPairs = [];
        foreach ($assignments as $a) {
            $evName = is_array($a) ? ($a['evaluator_name'] ?? '') : ($a->evaluator_name ?? '');
            $agId = (int)(is_array($a) ? ($a['agent_id'] ?? 0) : ($a->agent_id ?? 0));
            $assignedAtRaw = is_array($a) ? ($a['assigned_at'] ?? null) : ($a->assigned_at ?? null);
            $status = is_array($a) ? ($a['status'] ?? 'ASSIGNED') : ($a->status ?? 'ASSIGNED');

            if ($status === 'CANCELLED' || $agId <= 0 || $evName === '') {
                continue;
            }

            $canonQa = self::resolveCanonicalQaName($evName, $qaLookup);
            $target = $qaTargetByName->get($canonQa);
            if (!$target) {
                continue;
            }

            $assignedCarbon = $assignedAtRaw ? \Carbon\Carbon::parse($assignedAtRaw) : now();
            $halfKey = self::getHalfPeriodKey($assignedCarbon);

            if (!isset($lockPairs[$target->id][$agId])) {
                $lockPairs[$target->id][$agId] = ['t1' => false, 't2' => false];
            }
            if ($halfKey === '2w_awal') {
                $lockPairs[$target->id][$agId]['t1'] = true;
            } else {
                $lockPairs[$target->id][$agId]['t2'] = true;
            }
        }

        if (empty($lockPairs)) {
            return;
        }

        $now = now();
        foreach ($lockPairs as $targetId => $agentsMap) {
            $agIds = array_keys($agentsMap);
            $existingRows = SamplingTargetCso::where('sampling_target_id', $targetId)
                ->whereIn('agent_id', $agIds)
                ->get()
                ->keyBy('agent_id');

            foreach ($agentsMap as $agId => $flags) {
                $row = $existingRows->get($agId);
                $meta = $opMetaById[$agId] ?? ['is_under_team' => true, 'service_group' => null];
                if (!$row) {
                    SamplingTargetCso::create([
                        'sampling_target_id' => $targetId,
                        'agent_id'           => $agId,
                        'is_under_team'      => $meta['is_under_team'],
                        'service_group'      => $meta['service_group'],
                        'target_sampling'    => 2,
                        'actual_sampling'    => 0,
                        'target_1_quota'     => 1,
                        'target_1_slot'      => $flags['t1'] ? 1 : 0,
                        'target_1_actual'    => 0,
                        'target_1_locked'    => $flags['t1'],
                        'target_1_locked_at' => $flags['t1'] ? $now : null,
                        'target_2_quota'     => 1,
                        'target_2_slot'      => $flags['t2'] ? 1 : 0,
                        'target_2_actual'    => 0,
                        'target_2_locked'    => $flags['t2'],
                        'target_2_locked_at' => $flags['t2'] ? $now : null,
                    ]);
                } else {
                    $upd = [];
                    if ($flags['t1'] && (!$row->target_1_locked || (int)$row->target_1_slot < 1)) {
                        $upd['target_1_locked'] = true;
                        $upd['target_1_locked_at'] = $row->target_1_locked_at ?: $now;
                        $upd['target_1_slot'] = 1;
                    }
                    if ($flags['t2'] && (!$row->target_2_locked || (int)$row->target_2_slot < 1)) {
                        $upd['target_2_locked'] = true;
                        $upd['target_2_locked_at'] = $row->target_2_locked_at ?: $now;
                        $upd['target_2_slot'] = 1;
                    }
                    if (!empty($upd)) {
                        $row->update($upd);
                    }
                }
            }
        }
    }

    /**
     * Controlled unlock of Target 1 / Target 2 sticky slots (Admin Option 2 on recall/reset or manual unlock).
     * Never unlocks slots that still have COMPLETED (or when $onlyNonCompleted=true, active non-cancelled) assignments.
     */
    public static function unlockCsoSlots(
        string $periodCode,
        ?string $halfKey = null,
        ?string $evaluatorName = null,
        ?array $agentIds = null,
        bool $onlyNonCompleted = true,
        ?array $qaAgentHalfPairs = null
    ): int {
        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        if (!$period) {
            return 0;
        }

        $targetQuery = SamplingTarget::where('sampling_period_id', $period->id)->where('type', 'QA');
        $allQaTargets = (clone $targetQuery)->get();
        if ($allQaTargets->isEmpty()) {
            return 0;
        }

        $qaLookup = self::buildQaCanonicalLookup($allQaTargets->pluck('evaluator_name')->all());
        if ($evaluatorName && strtolower($evaluatorName) !== 'all') {
            $canonEval = self::resolveCanonicalQaName($evaluatorName, $qaLookup);
            $targetQuery->where('evaluator_name', $canonEval);
        }
        $selectedTargets = $targetQuery->get();
        if ($selectedTargets->isEmpty()) {
            return 0;
        }
        $targetById = $selectedTargets->keyBy('id');
        $targetIdByQa = $selectedTargets->pluck('id', 'evaluator_name')->all();

        $protectedStatuses = $onlyNonCompleted
            ? ['COMPLETED', 'IN_PROGRESS', 'PENDING', 'HOLD', 'ASSIGNED', 'ABANDONED', 'SKIPPED']
            : ['COMPLETED'];

        $activeOrCompleted = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->whereIn('status', $protectedStatuses)
            ->get(['evaluator_name', 'agent_id', 'assigned_at', 'created_at']);

        $protectedMap = [];
        foreach ($activeOrCompleted as $a) {
            $canonQa = self::resolveCanonicalQaName($a->evaluator_name, $qaLookup);
            $tId = $targetIdByQa[$canonQa] ?? null;
            if (!$tId) continue;
            $agId = (int)$a->agent_id;
            $aHalf = self::getHalfPeriodKey(\Carbon\Carbon::parse($a->assigned_at ?: $a->created_at ?: now()));
            $protectedMap[$tId][$agId][$aHalf] = true;
        }

        $unlockedCount = 0;

        if (is_array($qaAgentHalfPairs) && !empty($qaAgentHalfPairs)) {
            foreach ($qaAgentHalfPairs as $pair) {
                $evName = $pair['evaluator_name'] ?? '';
                $agId = (int)($pair['agent_id'] ?? 0);
                $pairHalf = $pair['half'] ?? $halfKey;
                if ($agId <= 0 || $evName === '') continue;

                $canonQa = self::resolveCanonicalQaName($evName, $qaLookup);
                $tId = $targetIdByQa[$canonQa] ?? null;
                if (!$tId) continue;

                $row = SamplingTargetCso::where('sampling_target_id', $tId)->where('agent_id', $agId)->first();
                if (!$row) continue;

                $upd = [];
                if ((!$pairHalf || $pairHalf === '2w_awal') && $row->target_1_locked && empty($protectedMap[$tId][$agId]['2w_awal'])) {
                    $upd['target_1_locked'] = false;
                    $upd['target_1_locked_at'] = null;
                    $upd['target_1_slot'] = 0;
                    $unlockedCount++;
                }
                if ((!$pairHalf || $pairHalf === '2w_akhir') && $row->target_2_locked && empty($protectedMap[$tId][$agId]['2w_akhir'])) {
                    $upd['target_2_locked'] = false;
                    $upd['target_2_locked_at'] = null;
                    $upd['target_2_slot'] = 0;
                    $unlockedCount++;
                }
                if (!empty($upd)) {
                    $row->update($upd);
                }
            }
        } else {
            $csoQuery = SamplingTargetCso::whereIn('sampling_target_id', $targetById->keys()->all())
                ->where(function ($q) {
                    $q->where('target_1_locked', true)->orWhere('target_2_locked', true);
                });
            if (is_array($agentIds) && !empty($agentIds)) {
                $csoQuery->whereIn('agent_id', array_map('intval', $agentIds));
            }
            $rows = $csoQuery->get();
            foreach ($rows as $row) {
                $tId = (int)$row->sampling_target_id;
                $agId = (int)$row->agent_id;
                $upd = [];
                if ((!$halfKey || $halfKey === '2w_awal') && $row->target_1_locked && empty($protectedMap[$tId][$agId]['2w_awal'])) {
                    $upd['target_1_locked'] = false;
                    $upd['target_1_locked_at'] = null;
                    $upd['target_1_slot'] = 0;
                    $unlockedCount++;
                }
                if ((!$halfKey || $halfKey === '2w_akhir') && $row->target_2_locked && empty($protectedMap[$tId][$agId]['2w_akhir'])) {
                    $upd['target_2_locked'] = false;
                    $upd['target_2_locked_at'] = null;
                    $upd['target_2_slot'] = 0;
                    $unlockedCount++;
                }
                if (!empty($upd)) {
                    $row->update($upd);
                }
            }
        }

        self::syncActuals($periodCode);
        return $unlockedCount;
    }

    /**
     * Load sticky-locked Target 1 (2w_awal) & Target 2 (2w_akhir) lookup keyed by canonical QA and CSO identity keys.
     */
    public static function getStickyLockedMap(SamplingPeriod $period): array
    {
        $targets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->get()
            ->keyBy('id');

        if ($targets->isEmpty()) {
            return [
                'per_qa'         => [],
                'per_qa_agents'  => [],
                'overall_agents' => ['2w_awal' => [], '2w_akhir' => []],
            ];
        }

        $lockedRows = SamplingTargetCso::with('agent:id,name,nik')
            ->whereIn('sampling_target_id', $targets->keys()->all())
            ->where(function ($q) {
                $q->where('target_1_locked', true)->orWhere('target_2_locked', true);
            })
            ->get();

        $perQa = [];
        $perQaAgents = [];
        $overallAgents = ['2w_awal' => [], '2w_akhir' => []];

        foreach ($lockedRows as $row) {
            $target = $targets->get($row->sampling_target_id);
            if (!$target || !$row->agent) continue;
            $qaName = $target->evaluator_name;
            $agId = (int)$row->agent_id;
            $csoKeys = AutoDistributionEngineService::getCsoIdentityKeys($row->agent->nik, $row->agent->name, $agId);

            if ($row->target_1_locked) {
                $perQaAgents[$qaName]['2w_awal'][$agId] = true;
                $overallAgents['2w_awal'][$agId] = ($overallAgents['2w_awal'][$agId] ?? 0) + 1;
                foreach ($csoKeys as $ck) {
                    $perQa[$qaName]['2w_awal'][$ck] = true;
                }
            }
            if ($row->target_2_locked) {
                $perQaAgents[$qaName]['2w_akhir'][$agId] = true;
                $overallAgents['2w_akhir'][$agId] = ($overallAgents['2w_akhir'][$agId] ?? 0) + 1;
                foreach ($csoKeys as $ck) {
                    $perQa[$qaName]['2w_akhir'][$ck] = true;
                }
            }
        }

        return [
            'per_qa'         => $perQa,
            'per_qa_agents'  => $perQaAgents,
            'overall_agents' => $overallAgents,
        ];
    }

    /**
     * Compute Under-Team Q-Apps (~145 CSO) and External (BO/OB) progress per QA per 2-Week period ('2w_awal' vs '2w_akhir').
     * Merges active assignments AND sticky locks on sampling_target_cso so recalled/locked slots never reset to 0.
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
        $qaCanonicalLookup = self::buildQaCanonicalLookup($qaUsers);

        $countsByHalf = [
            '2w_awal'  => [],
            '2w_akhir' => [],
        ];
        foreach ($qaUsers as $qn) {
            $countsByHalf['2w_awal'][$qn] = [];
            $countsByHalf['2w_akhir'][$qn] = [];
        }

        foreach ($assignments as $a) {
            $canonQa = self::resolveCanonicalQaName($a->evaluator_name, $qaCanonicalLookup);
            if (!$canonQa) continue;

            $aHalf = $a->assigned_at ? self::getHalfPeriodKey(\Carbon\Carbon::parse($a->assigned_at)) : '2w_awal';
            $agId = (int)$a->agent_id;
            if (!isset($countsByHalf[$aHalf][$canonQa])) {
                $countsByHalf[$aHalf][$canonQa] = [];
            }
            $countsByHalf[$aHalf][$canonQa][$agId] = ($countsByHalf[$aHalf][$canonQa][$agId] ?? 0) + 1;
        }

        // Merge persistent sticky locks from sampling_target_cso so recalled/locked slots never reset to 0
        $stickyMap = self::getStickyLockedMap($period);
        foreach (($stickyMap['per_qa_agents'] ?? []) as $rawQa => $halves) {
            $canonQa = self::resolveCanonicalQaName($rawQa, $qaCanonicalLookup);
            if (!$canonQa) continue;
            foreach (['2w_awal', '2w_akhir'] as $hk) {
                foreach (($halves[$hk] ?? []) as $agId => $locked) {
                    if ($locked && ($countsByHalf[$hk][$canonQa][$agId] ?? 0) < 1) {
                        $countsByHalf[$hk][$canonQa][$agId] = 1;
                    }
                }
            }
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
                'daily_service_composition' => AutoDistributionEngineService::getDefaultServiceTargetsForDate(now()),
                'weekly_quota_targets' => self::buildDefaultWeeklyTargetsForCount(self::DEFAULT_UNDER_TEAM_PER_2W),
                'cso_sampling_policy' => [
                    'target_per_qa' => self::DEFAULT_TARGET_PER_QA,
                    'under_team_per_2w' => self::DEFAULT_UNDER_TEAM_PER_2W,
                    'mandatory_per_cso' => self::DEFAULT_MANDATORY_PER_CSO,
                    'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
                    'forbid_third' => true,
                    'schema_mode' => 'EQUAL_2X_2027',
                    'is_custom_target' => false,
                ],
                'required_sub_category_targets' => self::getDefaultRequiredSubCategoryTargets(),
            ]
        );
    }

    /**
     * Build balanced Target 1 (W1-W2) + Target 2 (W3-W4) weekly quota defaults for a given Under-Team CSO count.
     * Enforces minimum monthly target floor of MIN_MONTHLY_TARGET_PER_QA (300); follows 2x Under-Team CSO when > 300.
     */
    public static function buildDefaultWeeklyTargetsForCount(int $underTeamCount): array
    {
        $perHalf = $underTeamCount > 0 ? $underTeamCount : self::DEFAULT_UNDER_TEAM_PER_2W;
        $monthlyTotal = max(self::MIN_MONTHLY_TARGET_PER_QA, $perHalf * 2);
        $firstHalf = (int)ceil($monthlyTotal / 2);
        $secondHalf = max(0, $monthlyTotal - $firstHalf);

        $w1 = (int)ceil($firstHalf / 2);
        $w2 = max(0, $firstHalf - $w1);
        $w3 = (int)ceil($secondHalf / 2);
        $w4 = max(0, $secondHalf - $w3);

        return [
            'w1' => $w1,
            'w2' => $w2,
            'w3' => $w3,
            'w4' => $w4,
            'w5' => 0,
            'total' => $monthlyTotal,
            'cso_modes' => ['w1' => 1, 'w2' => 1, 'w3' => 1, 'w4' => 1, 'w5' => 1],
        ];
    }

    /**
     * Resolve effective monthly target per evaluator from Under-Team 2-Week roster (T1 + T2),
     * enforcing MIN_MONTHLY_TARGET_PER_QA (300) floor while scaling to 2x Under-Team CSO when > 300.
     */
    public static function resolveEffectiveTargetPolicy(SamplingPeriod $period, int $underTeamCount, bool $persist = true): array
    {
        $effectiveUnderTeam = $underTeamCount > 0 ? $underTeamCount : self::DEFAULT_UNDER_TEAM_PER_2W;
        $csoPolicy = is_array($period->cso_sampling_policy) ? $period->cso_sampling_policy : [];
        $weekly = is_array($period->weekly_quota_targets) ? $period->weekly_quota_targets : [];
        $weeklyTotal = (int)($weekly['total'] ?? ($csoPolicy['target_per_qa'] ?? 0));
        $policyTarget = (int)($csoPolicy['target_per_qa'] ?? 0);
        $policyUnderTeam = (int)($csoPolicy['under_team_per_2w'] ?? 0);

        $hasExplicitCustomFlag = !empty($csoPolicy['is_custom_target']);
        $isLegacyPreset = in_array($weeklyTotal, [197, 280, 312, 370], true) || in_array($policyTarget, [197, 280, 312, 370], true);
        $isBelowMinFloor = $weeklyTotal < self::MIN_MONTHLY_TARGET_PER_QA || ($policyTarget > 0 && $policyTarget < self::MIN_MONTHLY_TARGET_PER_QA);
        $isLegacySchemaUpgrade = ($csoPolicy['schema_mode'] ?? '') !== 'EQUAL_2X_2027';
        $isDefaultUnedited = !$hasExplicitCustomFlag && (
            empty($weekly)
            || $weeklyTotal <= 0
            || $isLegacyPreset
            || $isBelowMinFloor
            || $weeklyTotal === 290
            || ($policyUnderTeam > 0 && $weeklyTotal === ($policyUnderTeam * 2))
            || ($policyUnderTeam > 0 && $weeklyTotal === max(self::MIN_MONTHLY_TARGET_PER_QA, $policyUnderTeam * 2))
            || $weeklyTotal === max(self::MIN_MONTHLY_TARGET_PER_QA, $effectiveUnderTeam * 2)
            || $isLegacySchemaUpgrade
        );

        if ($isLegacyPreset || $isBelowMinFloor || $isDefaultUnedited) {
            $newWeekly = self::buildDefaultWeeklyTargetsForCount($effectiveUnderTeam);
            $targetTotal = (int)$newWeekly['total'];
            $newPolicy = array_merge($csoPolicy, [
                'target_per_qa' => $targetTotal,
                'under_team_per_2w' => $effectiveUnderTeam,
                'mandatory_per_cso' => self::DEFAULT_MANDATORY_PER_CSO,
                'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
                'forbid_third' => true,
                'schema_mode' => 'EQUAL_2X_2027',
                'is_custom_target' => false,
            ]);

            if ($persist && (
                ($weekly['total'] ?? null) !== $newWeekly['total']
                || ($weekly['w1'] ?? null) !== $newWeekly['w1']
                || ($weekly['w2'] ?? null) !== $newWeekly['w2']
                || ($weekly['w3'] ?? null) !== $newWeekly['w3']
                || ($weekly['w4'] ?? null) !== $newWeekly['w4']
                || ($csoPolicy['target_per_qa'] ?? null) !== $newPolicy['target_per_qa']
                || ($csoPolicy['under_team_per_2w'] ?? null) !== $newPolicy['under_team_per_2w']
                || ($csoPolicy['schema_mode'] ?? null) !== 'EQUAL_2X_2027'
            )) {
                $period->update([
                    'weekly_quota_targets' => $newWeekly,
                    'cso_sampling_policy' => $newPolicy,
                ]);
            }

            return [
                'target_total' => $targetTotal,
                'under_team_count' => $effectiveUnderTeam,
                'weekly_quota_targets' => $newWeekly,
                'cso_sampling_policy' => $newPolicy,
                'is_custom' => false,
            ];
        }

        if (empty($weekly['cso_modes'])) {
            $weekly['cso_modes'] = ['w1' => 1, 'w2' => 1, 'w3' => 1, 'w4' => 1, 'w5' => 1];
        }

        return [
            'target_total' => max(self::MIN_MONTHLY_TARGET_PER_QA, $weeklyTotal),
            'under_team_count' => $effectiveUnderTeam,
            'weekly_quota_targets' => $weekly,
            'cso_sampling_policy' => array_merge($csoPolicy, [
                'under_team_per_2w' => $effectiveUnderTeam,
                'forbid_third' => true,
                'schema_mode' => 'DEFAULT_145_2W',
            ]),
            'is_custom' => true,
        ];
    }

    /**
     * Automatically ensure SamplingPeriod, SamplingTarget, and SamplingTargetCso rows match live NAKER & policy
     * without requiring any manual "Generate Snapshot" button click.
     */
    public static function ensurePeriodTargetsSynced(string $periodCode = '2026-08'): SamplingPeriod
    {
        $period = self::getOrCreatePeriod($periodCode);
        $roster = self::getUnderTeamRoster();
        $underTeamCount = (int)($roster['under_team_count'] ?? 0);
        $operationalCount = (int)($roster['all_operational']?->count() ?? 0);
        $expectedCsoCount = $underTeamCount > 0 ? $underTeamCount : (int)($roster['total_cso_count'] ?? 0);

        $resolved = self::resolveEffectiveTargetPolicy($period, $underTeamCount, true);
        $expectedTargetTotal = (int)$resolved['target_total'];

        $targets = SamplingTarget::where('sampling_period_id', $period->id)
            ->get(['id', 'evaluator_name', 'type', 'target_total', 'cso_count']);

        $needsRegen = $targets->isEmpty();

        if (!$needsRegen) {
            foreach ($targets as $t) {
                if ((int)$t->target_total !== $expectedTargetTotal || (int)$t->cso_count !== $expectedCsoCount) {
                    $needsRegen = true;
                    break;
                }
            }
        }

        if (!$needsRegen) {
            $qaEvaluators = User::where('role', 'quality_assurance')
                ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
                ->orderBy('id', 'asc')
                ->pluck('name')
                ->all();
            $trainerNames = Trainer::where('is_active', true)
                ->where('name', '!=', 'TRN Umum')
                ->pluck('name')
                ->all();

            $existingQas = $targets->where('type', 'QA')->pluck('evaluator_name')->values()->all();
            $existingTrainers = $targets->where('type', 'Trainer')->pluck('evaluator_name')->values()->all();
            sort($qaEvaluators);
            sort($existingQas);
            sort($trainerNames);
            sort($existingTrainers);

            if ($qaEvaluators !== $existingQas || $trainerNames !== $existingTrainers) {
                $needsRegen = true;
            } elseif ($operationalCount > 0 && $targets->where('type', 'QA')->isNotEmpty()) {
                $firstQaId = (int)$targets->where('type', 'QA')->first()->id;
                $matrixCount = SamplingTargetCso::where('sampling_target_id', $firstQaId)->count();
                if ($matrixCount !== $operationalCount) {
                    $needsRegen = true;
                }
            }
        }

        if ($needsRegen) {
            self::generatePeriodTargets($periodCode);
            $period->refresh();
        } else {
            self::syncActuals($periodCode);
        }

        return $period;
    }

    /**
     * Generate hierarchical targets for all QAs and Trainers for a given period.
     * Target: Dynamic from Under-Team 2-Week roster (Target 1 Tgl 1-15 + Target 2 Tgl 16-Akhir = 2x Under-Team CSO).
     */
    public static function generatePeriodTargets(string $periodCode = '2026-08'): array
    {
        $period = self::getOrCreatePeriod($periodCode);
        
        $roster = self::getUnderTeamRoster();
        $underTeamAgents = $roster['under_team_agents'];
        $operationalAgents = $roster['all_operational'];
        if ($operationalAgents->isEmpty()) {
            $operationalAgents = $underTeamAgents;
        }
        $csoCount = $underTeamAgents->isNotEmpty() ? $underTeamAgents->count() : $operationalAgents->count();
        $operationalMetaById = [];
        foreach ($operationalAgents as $op) {
            $svcGroup = (string)($op->service_group ?? 'INBOUND');
            $operationalMetaById[(int)$op->id] = [
                'is_under_team' => true,
                'service_group' => $svcGroup,
            ];
        }
        $operationalIds = array_keys($operationalMetaById);

        $resolvedPolicy = self::resolveEffectiveTargetPolicy($period, $csoCount, true);
        $mandatoryPerCso = self::DEFAULT_MANDATORY_PER_CSO;
        $targetTotal = (int)$resolvedPolicy['target_total'];

        $mandatoryTotal = $csoCount * 2;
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

            $qaTarget = $targetTotal; // Dynamic 2W Under-Team Target (Target 1 + Target 2) per Evaluator per month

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

                // Seed ONLY operational CSOs (147 Under-Team + 17 BO/OB), prune non-CSO support staff without sticky lock,
                // and NEVER overwrite existing Target 1 / Target 2 sticky lock flags.
                if (!empty($operationalIds)) {
                    SamplingTargetCso::where('sampling_target_id', $target->id)
                        ->whereNotIn('agent_id', $operationalIds)
                        ->where('target_1_locked', false)
                        ->where('target_2_locked', false)
                        ->delete();
                }

                $existingCsoRows = SamplingTargetCso::where('sampling_target_id', $target->id)
                    ->get()
                    ->keyBy('agent_id');

                $now = now();
                $toInsert = [];
                foreach ($operationalAgents as $ag) {
                    $agId = (int)$ag->id;
                    $meta = $operationalMetaById[$agId] ?? ['is_under_team' => true, 'service_group' => 'INBOUND'];
                    $existingRow = $existingCsoRows->get($agId);
                    if ($existingRow) {
                        if (
                            (bool)$existingRow->is_under_team !== $meta['is_under_team']
                            || $existingRow->service_group !== $meta['service_group']
                            || (int)$existingRow->target_sampling !== 2
                            || (int)$existingRow->target_1_quota !== 1
                            || (int)$existingRow->target_2_quota !== 1
                        ) {
                            $existingRow->update([
                                'is_under_team'   => $meta['is_under_team'],
                                'service_group'   => $meta['service_group'],
                                'target_sampling' => 2,
                                'target_1_quota'  => 1,
                                'target_2_quota'  => 1,
                            ]);
                        }
                    } else {
                        $toInsert[] = [
                            'sampling_target_id' => $target->id,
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
                        ];
                    }
                }
                foreach (array_chunk($toInsert, 200) as $chunk) {
                    SamplingTargetCso::insertOrIgnore($chunk);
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
     * Sync actual completed samplings, Target 1 / Target 2 slots, and sticky locks in batched queries.
     */
    public static function syncActuals(string $periodCode = '2026-08'): void
    {
        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        if (!$period) return;

        $targets = SamplingTarget::where('sampling_period_id', $period->id)->get();
        if ($targets->isEmpty()) return;

        $qaLookup = self::buildQaCanonicalLookup($targets->pluck('evaluator_name')->all());

        // Single batched scan of non-cancelled assignments for this period
        $assignments = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->get(['evaluator_name', 'agent_id', 'status', 'score_ca', 'assigned_at', 'created_at']);

        $qaStats = [];
        $csoStats = [];
        $now = now();

        foreach ($assignments as $a) {
            $canonQa = self::resolveCanonicalQaName($a->evaluator_name, $qaLookup);
            if ($canonQa === '') continue;

            if (!isset($qaStats[$canonQa])) {
                $qaStats[$canonQa] = ['completed' => 0, 'score_sum' => 0.0, 'score_cnt' => 0];
            }
            if ($a->status === 'COMPLETED') {
                $qaStats[$canonQa]['completed']++;
                if ($a->score_ca !== null) {
                    $qaStats[$canonQa]['score_sum'] += (float)$a->score_ca;
                    $qaStats[$canonQa]['score_cnt']++;
                }
            }

            $agId = (int)$a->agent_id;
            if ($agId <= 0) continue;

            $assignedCarbon = \Carbon\Carbon::parse($a->assigned_at ?: $a->created_at ?: $now);
            $halfPrefix = (self::getHalfPeriodKey($assignedCarbon) === '2w_awal') ? 't1' : 't2';

            if (!isset($csoStats[$canonQa][$agId])) {
                $csoStats[$canonQa][$agId] = ['t1_active' => 0, 't1_done' => 0, 't2_active' => 0, 't2_done' => 0];
            }
            $csoStats[$canonQa][$agId][$halfPrefix . '_active']++;
            if ($a->status === 'COMPLETED') {
                $csoStats[$canonQa][$agId][$halfPrefix . '_done']++;
            }
        }

        foreach ($targets as $t) {
            $qSt = $qaStats[$t->evaluator_name] ?? ['completed' => 0, 'score_sum' => 0.0, 'score_cnt' => 0];
            $assignmentCount = $qSt['completed'];

            if ($assignmentCount === 0) {
                $evalSampling = EvaluatorSampling::where('period_month', $periodCode)
                    ->where('evaluator_name', $t->evaluator_name)
                    ->first();
                $actual = $evalSampling ? (int)$evalSampling->actual : 0;
                $avgScore = $evalSampling ? (float)$evalSampling->avg_score : 0.0;
            } else {
                $actual = $assignmentCount;
                $avgScore = $qSt['score_cnt'] > 0 ? round($qSt['score_sum'] / $qSt['score_cnt'], 2) : 0.0;
            }

            $achPct = $t->target_total > 0 ? round(($actual / $t->target_total) * 100, 2) : 0.0;
            $onTrackThreshold = max(1, (int)round($t->target_total * 0.8));
            $status = ($actual >= $t->target_total) ? 'Achieved' : (($actual >= $onTrackThreshold) ? 'On Track' : 'In Progress');

            if (
                (int)$t->actual_completed !== $actual
                || (float)$t->achievement_pct !== (float)$achPct
                || (float)$t->avg_score !== (float)round($avgScore, 2)
                || $t->status !== $status
            ) {
                $t->update([
                    'actual_completed' => $actual,
                    'achievement_pct' => $achPct,
                    'avg_score' => round($avgScore, 2),
                    'status' => $status,
                ]);
            }

            if ($t->type !== 'QA') continue;

            // Sync CSO matrix Target 1 & Target 2 while strictly preserving sticky locks
            $qaCsoMap = $csoStats[$t->evaluator_name] ?? [];
            $csoTargets = SamplingTargetCso::where('sampling_target_id', $t->id)->get();
            foreach ($csoTargets as $csoT) {
                $st = $qaCsoMap[(int)$csoT->agent_id] ?? ['t1_active' => 0, 't1_done' => 0, 't2_active' => 0, 't2_done' => 0];
                $t1Locked = (bool)$csoT->target_1_locked || ($st['t1_active'] > 0);
                $t2Locked = (bool)$csoT->target_2_locked || ($st['t2_active'] > 0);
                $t1Slot = $t1Locked ? 1 : 0;
                $t2Slot = $t2Locked ? 1 : 0;
                $t1Actual = min(1, $st['t1_done']);
                $t2Actual = min(1, $st['t2_done']);
                $totalActual = $st['t1_done'] + $st['t2_done'];

                if (
                    (bool)$csoT->target_1_locked !== $t1Locked
                    || (int)$csoT->target_1_slot !== $t1Slot
                    || (int)$csoT->target_1_actual !== $t1Actual
                    || (bool)$csoT->target_2_locked !== $t2Locked
                    || (int)$csoT->target_2_slot !== $t2Slot
                    || (int)$csoT->target_2_actual !== $t2Actual
                    || (int)$csoT->actual_sampling !== $totalActual
                ) {
                    $csoT->update([
                        'target_1_locked'    => $t1Locked,
                        'target_1_locked_at' => $t1Locked ? ($csoT->target_1_locked_at ?: $now) : null,
                        'target_1_slot'      => $t1Slot,
                        'target_1_actual'    => $t1Actual,
                        'target_2_locked'    => $t2Locked,
                        'target_2_locked_at' => $t2Locked ? ($csoT->target_2_locked_at ?: $now) : null,
                        'target_2_slot'      => $t2Slot,
                        'target_2_actual'    => $t2Actual,
                        'actual_sampling'    => $totalActual,
                    ]);
                }
            }
        }
    }

    /**
     * Get macro site summary metrics (Segment 2-D Site Overview).
     */
    public static function getSiteSummary(string $periodCode = '2026-08'): array
    {
        $period = self::ensurePeriodTargetsSynced($periodCode);

        $targets = SamplingTarget::where('sampling_period_id', $period->id)->get();

        $qaTargets = $targets->where('type', 'QA');
        $trainerTargets = $targets->where('type', 'Trainer');

        $rosterSummary = self::getUnderTeamRoster();
        $csoCount = $rosterSummary['total_cso_count'] ?: Agent::count();
        $underTeamCsoCount = (int)($rosterSummary['under_team_count'] ?? 0);

        $qaCount = $qaTargets->count();
        $trainerCount = $trainerTargets->count();
        $totalEvaluators = $qaCount + $trainerCount;

        $resolvedPolicy = self::resolveEffectiveTargetPolicy($period, $underTeamCsoCount, false);
        $csoPolicy = $resolvedPolicy['cso_sampling_policy'];
        $weeklyTargets = $resolvedPolicy['weekly_quota_targets'];

        $targetPerEvaluator = (int)($qaTargets->first()?->target_total ?? $resolvedPolicy['target_total']);
        if (
            $targetPerEvaluator < self::MIN_MONTHLY_TARGET_PER_QA
            || in_array($targetPerEvaluator, [197, 280, 370], true)
        ) {
            $targetPerEvaluator = (int)$resolvedPolicy['target_total'];
        }
        $targetPerEvaluator = max(self::MIN_MONTHLY_TARGET_PER_QA, $targetPerEvaluator);

        $mandatoryPerCso = (int)($qaTargets->first()?->mandatory_per_cso ?? ($csoPolicy['mandatory_per_cso'] ?? self::DEFAULT_MANDATORY_PER_CSO));
        if ($mandatoryPerCso <= 0) $mandatoryPerCso = self::DEFAULT_MANDATORY_PER_CSO;

        $mandatoryPerQa = min($targetPerEvaluator, max($underTeamCsoCount, 0) * 2);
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
            'site_half_slots_per_cso' => self::MAX_SITE_SLOTS_PER_CSO_PER_HALF,
            'sampling_density_per_cso' => ($qaCount > 0 ? min($qaCount, self::MAX_SITE_SLOTS_PER_CSO_PER_HALF) : self::MAX_SITE_SLOTS_PER_CSO_PER_HALF) * $mandatoryPerCso,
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
                'external_target_per_qa' => 0,
                'full_target_per_qa' => $csoCount * 2,
                'mandatory_per_cso' => $mandatoryPerCso,
                'optional_max_per_cso' => self::OPTIONAL_MAX_PER_CSO,
                'forbid_third' => true,
                'schema_mode' => 'EQUAL_2X_2027',
                'is_custom_target' => $resolvedPolicy['is_custom'],
            ],
            'scheme_145_2w_breakdown' => [
                'schema_mode' => 'EQUAL_2X_2027',
                'total_all_cso' => $csoCount,
                'qapps_under_team_per_2w' => $underTeamCsoCount,
                'monthly_under_team_target' => $underTeamCsoCount * 2,
                'working_days_per_half' => self::WORKING_DAYS_PER_HALF,
                'daily_base_bucket' => 14,
                'daily_dm_sosmed_bucket' => 2,
                'daily_total_bucket' => 14,
                'active_half' => $underTeamProgress['active_half'] ?? '2w_awal',
                'in_apps_services' => [
                    'DIGILIVE'  => ['cso' => $rosterSummary['breakdown']['DIGILIVE'] ?? 0, 'daily' => 10, 'rule' => 'Digilive All (iChat: I-Chat, Layanan DM, Comment Instagram, Google Play) sesuai penguncian SPV S.1/S.2'],
                    'INBOUND'   => ['cso' => $rosterSummary['breakdown']['INBOUND'] ?? 0, 'daily' => 3, 'rule' => 'iCRM Inbound Call (1x/Tgl 1-15 + 1x/Tgl 16-31)'],
                    'EMAIL'     => ['cso' => $rosterSummary['breakdown']['EMAIL'] ?? 0, 'daily' => 1, 'rule' => 'iCRM Email Inbound & Outbound (1x/Tgl 1-15 + 1x/Tgl 16-31)'],
                    'OUTBOND'   => ['cso' => $rosterSummary['breakdown']['OUTBOND'] ?? 0, 'daily' => 1, 'rule' => 'iCRM Outbound Call (Disamaratakan 2x/bulan: 1x/2-Week)'],
                ],
                'external_conditional_services' => [],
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

    /**
     * Ambil daftar CSO Digilive All + status penguncian SPV S.1 (Tgl 1-15) & S.2 (Tgl 16-Akhir) untuk periode tertentu.
     */
    public static function getDigiliveLocksForPeriod(string $periodCode): array
    {
        $period = self::ensurePeriodTargetsSynced($periodCode);
        $qaTargetIds = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->pluck('id')
            ->all();

        $roster = self::getUnderTeamRoster();
        $digiliveAgents = ($roster['all_operational'] ?? collect())
            ->filter(fn($ag) => self::isDigiliveGroup($ag->service_group ?? null, $ag->channel ?? null))
            ->values();

        $agentIds = $digiliveAgents->pluck('id')->map(fn($id) => (int)$id)->all();
        $rowsByAgent = collect();
        if (!empty($qaTargetIds) && !empty($agentIds)) {
            $rowsByAgent = SamplingTargetCso::whereIn('sampling_target_id', $qaTargetIds)
                ->whereIn('agent_id', $agentIds)
                ->get()
                ->groupBy('agent_id');
        }

        $items = [];
        $summaryS1 = ['ALL' => 0, 'I-Chat' => 0, 'Layanan DM' => 0, 'Comment Instagram' => 0, 'Google Play' => 0];
        $summaryS2 = ['ALL' => 0, 'I-Chat' => 0, 'Layanan DM' => 0, 'Comment Instagram' => 0, 'Google Play' => 0];

        foreach ($digiliveAgents as $ag) {
            $agRows = $rowsByAgent->get((int)$ag->id, collect());
            $s1Service = $agRows->pluck('s1_locked_service')->filter()->first();
            $s2Service = $agRows->pluck('s2_locked_service')->filter()->first();
            $s1Meta = $agRows->first(fn($r) => !empty($r->s1_locked_service)) ?: $agRows->first();
            $s2Meta = $agRows->first(fn($r) => !empty($r->s2_locked_service)) ?: $agRows->first();

            $s1Key = $s1Service ?: 'ALL';
            $s2Key = $s2Service ?: 'ALL';
            $summaryS1[$s1Key] = ($summaryS1[$s1Key] ?? 0) + 1;
            $summaryS2[$s2Key] = ($summaryS2[$s2Key] ?? 0) + 1;

            $siteHalfCap = self::MAX_SITE_SLOTS_PER_CSO_PER_HALF;
            $t1Quota = $siteHalfCap;
            $t1Slot = (int)$agRows->sum(fn($r) => (int)($r->target_1_slot ?? 0));
            $t1Actual = (int)$agRows->sum(fn($r) => (int)($r->target_1_actual ?? 0));
            $t2Quota = $siteHalfCap;
            $t2Slot = (int)$agRows->sum(fn($r) => (int)($r->target_2_slot ?? 0));
            $t2Actual = (int)$agRows->sum(fn($r) => (int)($r->target_2_actual ?? 0));

            $items[] = [
                'agent_id'              => (int)$ag->id,
                'employee_id'           => $ag->employee_id ? (int)$ag->employee_id : null,
                'agent_name'            => $ag->name,
                'nik'                   => $ag->nik,
                'channel'               => $ag->channel ?: 'Digilive',
                'sub_channel'           => $ag->sub_channel ?: '-',
                'service_group'         => $ag->service_group ?: 'DIGILIVE',
                's1_locked_service'     => $s1Service ?: null,
                's1_service_locked_by'  => $s1Meta?->s1_service_locked_by,
                's1_service_locked_at'  => $s1Meta?->s1_service_locked_at?->toIso8601String(),
                's2_locked_service'     => $s2Service ?: null,
                's2_service_locked_by'  => $s2Meta?->s2_service_locked_by,
                's2_service_locked_at'  => $s2Meta?->s2_service_locked_at?->toIso8601String(),
                'target_1_quota'        => $t1Quota,
                'target_1_slot'         => $t1Slot,
                'target_1_actual'       => $t1Actual,
                'target_2_quota'        => $t2Quota,
                'target_2_slot'         => $t2Slot,
                'target_2_actual'       => $t2Actual,
            ];
        }

        return [
            'period'          => $periodCode,
            'total_digilive'  => count($items),
            'options'         => self::ICHAT_LOCK_OPTIONS,
            'summary_s1'      => $summaryS1,
            'summary_s2'      => $summaryS2,
            'data'            => $items,
        ];
    }

    /**
     * Simpan penguncian layanan iChat SPV (S.1 & S.2) untuk satu atau banyak CSO Digilive secara konsisten.
     */
    public static function saveDigiliveLocks(string $periodCode, array $items, string $lockedBy = 'Supervisor QA'): int
    {
        $period = self::ensurePeriodTargetsSynced($periodCode);
        $qaTargetIds = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->pluck('id')
            ->all();

        if (empty($qaTargetIds) || empty($items)) {
            return 0;
        }

        $now = now();
        $updatedAgents = 0;

        DB::transaction(function () use ($qaTargetIds, $items, $lockedBy, $now, &$updatedAgents) {
            foreach ($items as $item) {
                $agentId = (int)($item['agent_id'] ?? 0);
                if ($agentId <= 0) {
                    continue;
                }

                $updates = [];
                if (array_key_exists('s1_locked_service', $item)) {
                    $normS1 = self::normalizeDigiliveLockService($item['s1_locked_service']);
                    $updates['s1_locked_service'] = $normS1;
                    $updates['s1_service_locked_by'] = $normS1 !== null ? $lockedBy : null;
                    $updates['s1_service_locked_at'] = $normS1 !== null ? $now : null;
                }
                if (array_key_exists('s2_locked_service', $item)) {
                    $normS2 = self::normalizeDigiliveLockService($item['s2_locked_service']);
                    $updates['s2_locked_service'] = $normS2;
                    $updates['s2_service_locked_by'] = $normS2 !== null ? $lockedBy : null;
                    $updates['s2_service_locked_at'] = $normS2 !== null ? $now : null;
                }

                if (empty($updates)) {
                    continue;
                }

                $affected = SamplingTargetCso::whereIn('sampling_target_id', $qaTargetIds)
                    ->where('agent_id', $agentId)
                    ->update($updates);
                if ($affected > 0) {
                    $updatedAgents++;
                }
            }
        });

        return $updatedAgents;
    }

    /**
     * Ambil peta kunci S.1 / S.2 per agent_id untuk Engine Auto Distribution:
     * Returns [ agent_id => ['s1' => ?string, 's2' => ?string] ].
     */
    public static function getDigiliveServiceLockMap(int $samplingPeriodId): array
    {
        $qaTargetIds = SamplingTarget::where('sampling_period_id', $samplingPeriodId)
            ->where('type', 'QA')
            ->pluck('id')
            ->all();
        if (empty($qaTargetIds)) {
            return [];
        }

        $rows = SamplingTargetCso::whereIn('sampling_target_id', $qaTargetIds)
            ->where(function ($q) {
                $q->whereNotNull('s1_locked_service')
                  ->orWhereNotNull('s2_locked_service');
            })
            ->get(['agent_id', 's1_locked_service', 's2_locked_service']);

        $map = [];
        foreach ($rows as $r) {
            $agId = (int)$r->agent_id;
            if (!isset($map[$agId])) {
                $map[$agId] = ['s1' => null, 's2' => null];
            }
            if (!empty($r->s1_locked_service) && $map[$agId]['s1'] === null) {
                $map[$agId]['s1'] = self::normalizeDigiliveLockService($r->s1_locked_service);
            }
            if (!empty($r->s2_locked_service) && $map[$agId]['s2'] === null) {
                $map[$agId]['s2'] = self::normalizeDigiliveLockService($r->s2_locked_service);
            }
        }
        return $map;
    }
}
