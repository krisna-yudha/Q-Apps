<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesRoles;
use App\Models\CaAssessment;
use App\Models\SamplingAssignment;
use App\Models\SamplingPeriod;
use App\Models\SamplingReassignmentLog;
use App\Models\SamplingTarget;
use App\Models\SamplingQaAttendance;
use App\Services\Sampling\AutoDistributionEngineService;
use App\Services\Sampling\SamplingTargetEngineService;
use App\Services\Sampling\SamplingWorkflowService;
use App\Services\Sampling\SamplingQaAttendanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SamplingDistributionController extends Controller
{
    use AuthorizesRoles;

    /**
     * Pastikan tiket sampling hanya dapat diakses/diubah oleh Supervisor atau QA pemilik antrean tiket tersebut (Anti-IDOR).
     */
    protected function assertAssignmentOwnedOrSupervisor(Request $request, int $id): ?\Illuminate\Http\JsonResponse
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $user = $this->resolveAuthenticatedUser($request);
        if ($this->isSupervisorRole($user)) {
            return null;
        }
        $assignment = SamplingAssignment::find($id);
        if (!$assignment) {
            return response()->json(['success' => false, 'message' => 'Tiket sampling tidak ditemukan.'], 404);
        }
        $norm = static fn($v) => strtolower(preg_replace('/[\s.]+/', '', trim((string)$v)));
        if ($norm($assignment->evaluator_name) !== $norm($user?->name) && $norm($assignment->evaluator_name) !== $norm($user?->username)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Tiket ini ditugaskan ke evaluator QA lain.',
            ], 403);
        }
        return null;
    }

    /**
     * Run Auto Distribution Engine for a period.
     * POST /api/sampling/periods/{period}/distribute
     */
    public function distribute(Request $request, string $period)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $result = AutoDistributionEngineService::runDistribution($period);

        \App\Services\NotificationService::send([
            'title'      => "Distribusi Selesai",
            'message'    => "Tiket sampling periode {$period} berhasil dibagikan.",
            'type'       => 'sampling',
            'action_url' => '/lembar-sampling-qa',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Distribusi sampling periode {$period} berhasil.",
            'data' => $result,
        ]);
    }

    /**
     * Run Daily Auto Distribution Engine for a period (20 tickets/day: 6 Informasi, 7 Gangguan, 6 Keluhan, 1 Permohonan).
     * POST /api/sampling/periods/{period}/distribute-daily
     */
    public function distributeDaily(Request $request, string $period)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $targetDate = $request->input('target_date', now()->format('Y-m-d'));
        $evaluators = $request->input('evaluators', []);
        $clearExisting = (bool)$request->input('clear_existing', false);
        $categoryTargets = (array)$request->input('category_targets', $request->input('composition', []));
        $serviceTargets = (array)$request->input('service_targets', $request->input('layanan_targets', []));
        $activeMode = (string)$request->input('active_mode', $request->input('composition_tab', 'layanan'));

        $options = [];
        if ($request->has('selected_sub_categories')) {
            $options['selected_sub_categories'] = (array)$request->input('selected_sub_categories', []);
        }
        if ($request->has('strict_sub_category')) {
            $options['strict_sub_category'] = (bool)$request->input('strict_sub_category', false);
        }
        if ($request->has('qa_exceptions')) {
            $options['qa_exceptions'] = (array)$request->input('qa_exceptions', []);
        }
        if ($request->has('weekly_cso_mode') && $request->input('weekly_cso_mode') !== null && $request->input('weekly_cso_mode') !== '') {
            $options['weekly_cso_mode'] = (int)$request->input('weekly_cso_mode');
        }
        if ($request->has('respect_service_targets') && $request->input('respect_service_targets') !== null) {
            $options['respect_service_targets'] = (bool)$request->input('respect_service_targets');
        }
        if ($request->has('strict_cluster') && $request->input('strict_cluster') !== null) {
            $options['strict_cluster'] = (bool)$request->input('strict_cluster');
        }
        if ($request->has('release_uncompleted_lock')) {
            $options['release_uncompleted_lock'] = (bool)$request->boolean('release_uncompleted_lock', false);
        }

        try {
            $result = AutoDistributionEngineService::runDailyDistribution(
                $period,
                $targetDate,
                $evaluators,
                $clearExisting,
                $categoryTargets,
                $serviceTargets,
                $activeMode,
                $options
            );

            $totalPerQa = $result['rules']['total_per_qa'] ?? AutoDistributionEngineService::DAILY_TOTAL_PER_QA;
            $assignedQasCount = count($result['evaluators'] ?? ($result['qa_allocations'] ?? []));
            $halfLabel = (($result['half_period'] ?? '2w_awal') === '2w_awal') ? 'Target 1 (Tgl 1-15)' : 'Target 2 (Tgl 16-Akhir)';

            \App\Services\NotificationService::send([
                'title'      => "Distribusi Harian Selesai",
                'message'    => "{$totalPerQa} tiket/QA ({$halfLabel} • Equal 2x/CSO) dibagikan ke {$assignedQasCount} QA ON DUTY.",
                'type'       => 'sampling',
                'action_url' => '/lembar-sampling-qa',
            ]);

            $inserted = $result['total_inserted'] ?? 0;
            $msg = $inserted > 0
                ? "Distribusi harian ({$totalPerQa} tiket/QA • {$halfLabel}) tanggal {$targetDate} berhasil ({$inserted} tiket dibagikan)."
                : "Distribusi selesai: Tidak ada tiket baru ditambahkan karena kuota QA pada tanggal {$targetDate} sudah terpenuhi ({$totalPerQa} tiket/QA) atau seluruh CSO Under-Team 2-Week sudah tersampling 1x.";

            return response()->json([
                'success' => true,
                'message' => $msg,
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Save / Update daily category, service (layanan), and sub-category checklist for a sampling period.
     * POST /api/sampling/periods/{period}/composition
     */
    public function updateComposition(Request $request, string $period)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        try {
            $periodModel = \App\Services\Sampling\SamplingTargetEngineService::getOrCreatePeriod($period);

            $composition = $request->input('composition', $request->input('category_targets', []));
            $serviceTargets = $request->input('service_targets', $request->input('layanan_targets', null));

            $cleanedCat = null;
            if (is_array($composition) && !empty($composition)) {
                $upperComp = [];
                foreach ($composition as $k => $v) {
                    $upperComp[strtoupper(trim((string)$k))] = max(0, (int)$v);
                }

                $cleanedCat = [
                    'INFORMASI'  => isset($upperComp['INFORMASI']) ? (int)$upperComp['INFORMASI'] : 6,
                    'GANGGUAN'   => isset($upperComp['GANGGUAN']) ? (int)$upperComp['GANGGUAN'] : 2,
                    'KELUHAN'    => isset($upperComp['KELUHAN']) ? (int)$upperComp['KELUHAN'] : 6,
                    'PERMOHONAN' => isset($upperComp['PERMOHONAN']) ? (int)$upperComp['PERMOHONAN'] : 0,
                ];

                $periodModel->daily_category_composition = $cleanedCat;
            }

            $cleanedSvc = null;
            if (is_array($serviceTargets) && !empty($serviceTargets)) {
                $cleanedSvc = AutoDistributionEngineService::normalizeServiceTargetsMap($serviceTargets);
                $periodModel->daily_service_composition = $cleanedSvc;
            }

            if ($request->has('selected_sub_categories')) {
                $periodModel->selected_sub_categories = AutoDistributionEngineService::normalizeSubCategorySelections(
                    $request->input('selected_sub_categories', [])
                );
            }

            $policy = is_array($periodModel->cso_sampling_policy) ? $periodModel->cso_sampling_policy : [
                'target_per_qa' => SamplingTargetEngineService::DEFAULT_TARGET_PER_QA,
                'under_team_per_2w' => SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W,
                'mandatory_per_cso' => 1,
                'optional_max_per_cso' => 2,
                'forbid_third' => true,
                'schema_mode' => 'DEFAULT_145_2W',
            ];
            if ($request->has('strict_sub_category')) {
                $policy['strict_sub_category'] = (bool)$request->input('strict_sub_category', false);
            }
            if ($request->has('respect_service_targets_in_kategori')) {
                $policy['respect_service_targets_in_kategori'] = (bool)$request->input('respect_service_targets_in_kategori', false);
            }
            if ($request->has('strict_cluster')) {
                $policy['strict_cluster'] = (bool)$request->input('strict_cluster', false);
            }
            $periodModel->cso_sampling_policy = $policy;

            $periodModel->save();

            $activeComp = $cleanedCat ?: ($periodModel->daily_category_composition ?: AutoDistributionEngineService::DAILY_CATEGORY_TARGETS_BAKU);
            $activeSvc = $cleanedSvc ?: ($periodModel->daily_service_composition ?: AutoDistributionEngineService::DAILY_SERVICE_TARGETS);

            return response()->json([
                'success' => true,
                'message' => "Komposisi kuota tiket periode {$period} berhasil disimpan.",
                'daily_composition' => $activeComp,
                'daily_service_composition' => $activeSvc,
                'selected_sub_categories' => AutoDistributionEngineService::normalizeSubCategorySelections($periodModel->selected_sub_categories ?: []),
                'strict_sub_category' => (bool)($policy['strict_sub_category'] ?? false),
                'filter_settings' => [
                    'strict_sub_category' => (bool)($policy['strict_sub_category'] ?? false),
                    'respect_service_targets_in_kategori' => (bool)($policy['respect_service_targets_in_kategori'] ?? false),
                    'strict_cluster' => (bool)($policy['strict_cluster'] ?? false),
                ],
                'daily_total_per_qa' => $cleanedSvc ? array_sum($cleanedSvc) : array_sum($activeComp),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan komposisi: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get ticket list in QA work bucket with filters.
     * GET /api/sampling/bucket/tickets
     */
    public function bucketTickets(Request $request)
    {
        if ($err = $this->requireAuthenticated($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);

        $periodCode = $request->query('period', now()->format('Y-m'));
        $evaluator = $request->query('evaluator');
        $status = $request->query('status', 'all');
        $type = $request->query('type', 'all'); // 'MANDATORY', 'ADDITIONAL', 'all'
        $channel = $request->query('channel');
        $search = $request->query('search');
        $teamLeaderId = $request->query('team_leader_id');
        $perPage = (int)$request->query('per_page', 50);

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        // Auto-expire assignments older than 7 days that are not completed (Rule: SLA 7 Hari / 1 Minggu)
        AutoDistributionEngineService::autoExpireStaleAssignments($period->id);

        $query = SamplingAssignment::with([
            'agent',
            'service',
            'assessment.category',
            'assessment.subCategory',
            'assessment.platform',
            'assessment.site',
            'assessment.employee',
        ])->where('sampling_period_id', $period->id);

        if ($teamLeaderId && $teamLeaderId !== 'all') {
            $query->whereHas('agent', function ($aQ) use ($teamLeaderId) {
                $aQ->where('team_leader_id', $teamLeaderId);
            });
        }

        if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
            $evalClean = str_replace(' ', '.', strtoupper(trim($evaluator)));
            $evalWithSpace = str_replace('.', ' ', strtoupper(trim($evaluator)));
            $evalLower = strtolower(trim($evaluator));
            $query->where(function($q) use ($evaluator, $evalClean, $evalWithSpace, $evalLower) {
                $q->where('evaluator_name', $evaluator)
                  ->orWhere('evaluator_name', $evalClean)
                  ->orWhere('evaluator_name', $evalWithSpace)
                  ->orWhere('evaluator_name', $evalLower)
                  ->orWhere('evaluator_name', 'like', "%{$evalClean}%")
                  ->orWhere('evaluator_name', 'like', "%{$evalWithSpace}%");
            });
        }

        if ($status && $status !== 'all') {
            $sLower = strtolower($status);
            $today = now()->startOfDay();
            if ($sLower === 'checked' || $sLower === 'sudah_dicek' || $sLower === 'completed') {
                $query->where('status', 'COMPLETED');
            } elseif ($sLower === 'unchecked' || $sLower === 'belum_dicek') {
                $query->whereNotIn('status', ['COMPLETED', 'CANCELLED']);
            } elseif ($sLower === 'on_cek' || $sLower === 'in_progress') {
                $query->where('status', 'IN_PROGRESS');
            } elseif ($sLower === 'pending') {
                $query->where('status', 'PENDING');
            } elseif ($sLower === 'abandoned') {
                $query->whereIn('status', ['ABANDONED', 'SKIPPED']);
            } elseif ($sLower === 'cancelled' || $sLower === 'dibatalkan') {
                $query->where('status', 'CANCELLED');
            } elseif ($sLower === 'backlog' || $sLower === 'backlog_only' || $sLower === 'menumpuk') {
                $query->whereDate('assigned_at', '<', $today)
                      ->whereNotIn('status', ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED']);
            } elseif ($sLower === 'bad_rating' || $sLower === 'bad_ratings' || $sLower === 'low_csat') {
                $query->where('status', '!=', 'CANCELLED')
                      ->where(function($q) {
                          $q->where('is_bad_rating', true)
                            ->orWhere('assignment_type', 'BAD_RATING')
                            ->orWhere('csat_rating', '<=', 2);
                      });
            } elseif ($sLower === 'today' || $sLower === 'hari_ini') {
                $query->where('status', '!=', 'CANCELLED')
                      ->whereDate('assigned_at', $today);
            } else {
                $query->where('status', strtoupper($status));
            }
        } else {
            // By default, exclude CANCELLED tickets from the active work bucket
            $query->where('status', '!=', 'CANCELLED');
        }

        if ($type && $type !== 'all') {
            $query->where('assignment_type', strtoupper($type));
        }

        if ($channel && $channel !== 'all') {
            $chLower = strtolower(str_replace(['_', '-'], ' ', trim((string)$channel)));
            $query->where(function ($q) use ($chLower, $channel) {
                if (in_array($chLower, ['email', 'email inbound', 'emailinbound'])) {
                    $q->whereIn('channel', ['Email', 'Email Inbound', 'EMAIL', 'EMAIL INBOUND'])
                      ->orWhere('notes', 'like', '%Layanan: EMAIL%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['EMAIL_INBOUND', 'EMAIL'])->orWhereIn('name', ['Email', 'Email Inbound']));
                      });
                } elseif (in_array($chLower, ['email outbound', 'email outbond', 'emailoutbound', 'outbound reguler', 'outbond reguler'])) {
                    $q->whereIn('channel', ['Email Outbound', 'Email Outbond', 'EMAIL OUTBOUND', 'EMAIL OUTBOND'])
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['EMAIL_OUTBOUND'])->orWhereIn('name', ['Email Outbound', 'Email Outbond']));
                      });
                } elseif (in_array($chLower, ['outbound call', 'outbond call', 'outboundcall', 'outbound', 'outbond', 'obc'])) {
                    $q->whereIn('channel', ['Outbound Call', 'Outbond Call', 'Outbound', 'Outbond', 'OUTBOND', 'OUTBOUND', 'OUTBOUND CALL', 'OUTBOND CALL'])
                      ->orWhere('notes', 'like', '%Layanan: OUTBOND%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['OUTBOUND_CALL'])->orWhereIn('name', ['Outbound Call', 'Outbond Call', 'Outbound']));
                      });
                } elseif (in_array($chLower, ['back office', 'backoffice', 'eskalasi bo', 'eskalasi_bo', 'ketepatan eskalasi bo', 'bo'])) {
                    $q->whereIn('channel', ['Back Office', 'BackOffice', 'BACK OFFICE', 'BACKOFFICE', 'Ketepatan Eskalasi BO'])
                      ->orWhere('notes', 'like', '%Layanan: BACK OFFICE%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['BACK_OFFICE'])->orWhereIn('name', ['Back Office', 'Ketepatan Eskalasi BO']));
                      });
                } elseif (in_array($chLower, ['digilive', 'live chat', 'livechat', 'chatbot', 'chat', 'myicon+', 'myicon', 'my icon+', 'ichat', 'i-chat', 'layanan dm', 'comment instagram', 'google play'])) {
                    $q->whereIn('channel', ['Digilive', 'Live Chat', 'LiveChat', 'Chat', 'DIGILIVE', 'MYICON', 'MyIcon+', 'MYICON+', 'DIGI DM', 'iChat', 'ICHAT', 'I-Chat', 'Layanan DM', 'Comment Instagram', 'Google Play'])
                      ->orWhere('notes', 'like', '%Layanan: DIGILIVE%')
                      ->orWhere('notes', 'like', '%Layanan: I-CHAT%')
                      ->orWhere('notes', 'like', '%Layanan: LAYANAN DM%')
                      ->orWhere('notes', 'like', '%Layanan: COMMENT INSTAGRAM%')
                      ->orWhere('notes', 'like', '%Layanan: GOOGLE PLAY%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['DIGILIVE', 'SOCMED'])->orWhereIn('name', ['Digilive', 'Live Chat', 'Socmed']));
                      });
                } elseif (in_array($chLower, ['socmed', 'sosmed', 'social media', 'whatsapp', 'instagram'])) {
                    $q->whereIn('channel', ['Socmed', 'Sosmed', 'Social Media', 'SOCMED', 'SOSMED'])
                      ->orWhere('notes', 'like', '%Layanan: SOSMED%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['SOCMED'])->orWhereIn('name', ['Socmed', 'Sosmed']));
                      });
                } elseif (in_array($chLower, ['inbound', 'inbound call', 'phone', 'voice'])) {
                    $q->whereIn('channel', ['Inbound', 'Inbound Call', 'Voice', 'Phone', 'INBOUND', 'INBOUND CALL'])
                      ->orWhere('notes', 'like', '%Layanan: INBOUND%')
                      ->orWhere(function($sub) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->whereIn('code', ['INBOUND'])->orWhereIn('name', ['Inbound', 'Inbound Call']));
                      });
                } else {
                    $q->where('channel', $channel)
                      ->orWhere('channel', 'like', "%{$channel}%")
                      ->orWhere(function($sub) use ($channel) {
                          $sub->whereNull('channel')->whereHas('service', fn($sQ) => $sQ->where('name', $channel)->orWhere('code', $channel));
                      });
                }
            });
        }

        $timeframe = strtolower(trim((string)$request->query('timeframe', '')));
        $startDate = $request->query('start_date') ?: $request->query('date_from');
        $endDate = $request->query('end_date') ?: $request->query('date_to');
        $week = strtoupper(trim((string)$request->query('week', '')));
        $category = $request->query('category');

        if ($startDate && $endDate) {
            $query->whereBetween(DB::raw('COALESCE(completed_at, assigned_at)'), [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);
        } elseif ($timeframe === 'today' || $timeframe === 'hari_ini') {
            $query->whereDate(DB::raw('COALESCE(completed_at, assigned_at)'), now()->toDateString());
        } elseif ($timeframe === 'this_week' || $timeframe === 'minggu_ini') {
            $query->whereBetween(DB::raw('COALESCE(completed_at, assigned_at)'), [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]);
        } elseif ($timeframe === 'this_month' || $timeframe === 'bulan_ini') {
            $query->whereBetween(DB::raw('COALESCE(completed_at, assigned_at)'), [
                now()->startOfMonth(),
                now()->endOfMonth(),
            ]);
        } elseif ($week || in_array($timeframe, ['w1', 'w2', 'w3', 'w4', 'w5'])) {
            $wKey = $week ?: strtoupper($timeframe);
            $year = (int)substr($periodCode, 0, 4);
            $month = (int)substr($periodCode, 5, 2);
            $ranges = [
                'W1' => [1, 7],
                'W2' => [8, 14],
                'W3' => [15, 21],
                'W4' => [22, 28],
                'W5' => [29, (int)date('t', mktime(0, 0, 0, $month, 1, $year))],
            ];
            if (isset($ranges[$wKey])) {
                $sD = Carbon::create($year, $month, $ranges[$wKey][0])->startOfDay();
                $eD = Carbon::create($year, $month, min($ranges[$wKey][1], (int)date('t', mktime(0, 0, 0, $month, 1, $year))))->endOfDay();
                $query->whereBetween(DB::raw('COALESCE(completed_at, assigned_at)'), [$sD, $eD]);
            }
        }

        if ($category && $category !== 'all') {
            $catUpper = strtoupper(trim($category));
            $query->where(function($q) use ($catUpper) {
                $q->whereRaw('UPPER(TRIM(category_name)) = ?', [$catUpper])
                  ->orWhere(function($sq) use ($catUpper) {
                      $sq->where(fn ($nQ) => $nQ->whereNull('category_name')->orWhere('category_name', ''))
                         ->where(function($subQ) use ($catUpper) {
                             if ($catUpper === 'PERMOHONAN') {
                                 $subQ->whereHas('assessment.category', fn($cQ) => $cQ->whereRaw("UPPER(name) REGEXP 'PERMOHONAN|PASANG|MUTASI'"))
                                      ->orWhere(function($orQ) {
                                          $orQ->whereHas('assessment.category', fn($cQ) => $cQ->whereRaw("UPPER(name) NOT REGEXP 'KELUHAN|KOMPLAIN'"))
                                              ->whereHas('assessment.subCategory', fn($sub) => $sub->whereRaw("UPPER(name) REGEXP 'DEAKTIVASI|PASANG|PSB|MUTASI|RELOKASI|UPGRADE|DOWNGRADE|UBAH DATA|AKTIVASI|REGISTRASI'"));
                                      });
                             } elseif ($catUpper === 'KELUHAN') {
                                 $subQ->whereHas('assessment.category', fn($cQ) => $cQ->whereRaw("UPPER(name) REGEXP 'KELUHAN|KOMPLAIN'"))
                                      ->orWhereHas('assessment.subCategory', fn($sub) => $sub->whereRaw("UPPER(name) REGEXP 'KOMPLAIN|KELUHAN|LAMBAT|SLOW|SLA|ISOLIR|UNISOLIR|REFUND|RESTITUSI|PENGADUAN|PENGECEKAN NORMAL|KENDALA PELANGGAN|PEMELIHARAAN|PEMAKAIAN TIDAK WAJAR|SUSPECT RESELLING|SETTING ONT|PERANGKAT PELANGGAN|ICON PLAY'"));
                             } elseif ($catUpper === 'GANGGUAN') {
                                 $subQ->whereHas('assessment.category', fn($cQ) => $cQ->whereRaw("UPPER(name) REGEXP 'GANGGUAN|GGN|INCIDENT|TROUBLE'"))
                                      ->orWhere(function($orQ) {
                                          $orQ->whereHas('assessment.category', fn($cQ) => $cQ->whereRaw("UPPER(name) NOT REGEXP 'KELUHAN|KOMPLAIN|^INFORMASI'"))
                                              ->whereHas('assessment.subCategory', fn($sub) => $sub->whereRaw("UPPER(name) REGEXP 'GANGGUAN|GGN|LOS|RUSAK|DOWN|PUTUS|NO INTERNET|RED BLINK|LINK LOSS|PON LOSS|INTERMITTEN|ONT PROBLEM|ONT OFFLINE|MATI TOTAL|CABLE PROBLEM|TIDAK BISA AKSES WEB'"));
                                      });
                             } else {
                                 $subQ->whereHas('assessment.category', fn($cQ) => $cQ->where('name', $catUpper));
                             }
                         });
                  });
            });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('ticket_id', 'like', "%{$search}%")
                  ->orWhere('evaluator_name', 'like', "%{$search}%")
                  ->orWhereHas('agent', function ($aQ) use ($search) {
                      $aQ->where('name', 'like', "%{$search}%")
                         ->orWhere('nik', 'like', "%{$search}%");
                  })
                  ->orWhereHas('assessment', function ($asmQ) use ($search) {
                      $asmQ->where('ticket_id', 'like', "%{$search}%")
                           ->orWhere('source_ca', 'like', "%{$search}%")
                           ->orWhere('hashtag', 'like', "%{$search}%")
                           ->orWhere('idca', 'like', "%{$search}%")
                           ->orWhere('customer_name', 'like', "%{$search}%")
                           ->orWhere('customer_phone', 'like', "%{$search}%");
                  });
            });
        }

        $paginated = $query->orderByRaw("CASE status WHEN 'IN_PROGRESS' THEN 1 WHEN 'ASSIGNED' THEN 2 WHEN 'PENDING' THEN 3 WHEN 'COMPLETED' THEN 4 WHEN 'ABANDONED' THEN 5 WHEN 'SKIPPED' THEN 6 WHEN 'REASSIGNED' THEN 7 ELSE 8 END ASC")
            ->orderBy('id', 'asc')
            ->paginate($perPage);

        // Stats summary for the bucket (excluding CANCELLED from active counts)
        $statsQuery = SamplingAssignment::where('sampling_period_id', $period->id)->where('status', '!=', 'CANCELLED');
        if ($teamLeaderId && $teamLeaderId !== 'all') {
            $statsQuery->whereHas('agent', function ($aQ) use ($teamLeaderId) {
                $aQ->where('team_leader_id', $teamLeaderId);
            });
        }
        if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
            $evalClean = str_replace(' ', '.', strtoupper(trim($evaluator)));
            $evalWithSpace = str_replace('.', ' ', strtoupper(trim($evaluator)));
            $evalLower = strtolower(trim($evaluator));
            $statsQuery->where(function($q) use ($evaluator, $evalClean, $evalWithSpace, $evalLower) {
                $q->where('evaluator_name', $evaluator)
                  ->orWhere('evaluator_name', $evalClean)
                  ->orWhere('evaluator_name', $evalWithSpace)
                  ->orWhere('evaluator_name', $evalLower)
                  ->orWhere('evaluator_name', 'like', "%{$evalClean}%")
                  ->orWhere('evaluator_name', 'like', "%{$evalWithSpace}%");
            });
        }

        $today = now()->startOfDay();
        $totalBucket = (clone $statsQuery)->count();
        $mandatoryCount = (clone $statsQuery)->where('assignment_type', 'MANDATORY')->count();
        $additionalCount = (clone $statsQuery)->where('assignment_type', 'ADDITIONAL')->count();
        $completedCount = (clone $statsQuery)->where('status', 'COMPLETED')->count();
        $inProgressCount = (clone $statsQuery)->where('status', 'IN_PROGRESS')->count();
        $pendingCount = (clone $statsQuery)->where('status', 'PENDING')->count();
        $assignedCount = (clone $statsQuery)->where('status', 'ASSIGNED')->count();
        $skippedCount = (clone $statsQuery)->where('status', 'SKIPPED')->count();
        $abandonedCount = (clone $statsQuery)->where('status', 'ABANDONED')->count();
        $reassignedCount = (clone $statsQuery)->where('status', 'REASSIGNED')->count();
        $extraQuotaCount = (clone $statsQuery)->where('is_extra_quota', true)->count();
        $badRatingCount = (clone $statsQuery)->where(function($q) {
            $q->where('is_bad_rating', true)
              ->orWhere('assignment_type', 'BAD_RATING')
              ->orWhere('csat_rating', '<=', 2);
        })->count();
        $cancelledCount = SamplingAssignment::where('sampling_period_id', $period->id)->where('status', 'CANCELLED')->count();

        // Daily Distribution & Backlog / Carry-Over Stacking Metrics
        $todayAssignedCount = (clone $statsQuery)->whereDate('assigned_at', $today)->count();
        $todayCompletedCount = (clone $statsQuery)->whereDate('completed_at', $today)->where('status', 'COMPLETED')->count();
        $backlogCount = (clone $statsQuery)
            ->whereDate('assigned_at', '<', $today)
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED'])
            ->count();

        $pageItems = collect($paginated->items());
        $icrmRefCandidates = [];
        foreach ($pageItems as $pi) {
            foreach ([$pi->icrm_ticket_id, $pi->ticket_id, $pi->assessment?->icrm_ticket_id] as $cid) {
                $cu = strtoupper(trim((string)$cid));
                if ($cu !== '' && \App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($cu)) {
                    $icrmRefCandidates[$cu] = true;
                }
            }
            if (!empty($pi->notes) && preg_match('/Ref\s+iCRM:\s*([A-Za-z0-9_\-]+)/i', (string)$pi->notes, $mN)) {
                $cu = strtoupper(trim($mN[1]));
                if (\App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($cu)) {
                    $icrmRefCandidates[$cu] = true;
                }
            }
            if (!empty($pi->assessment?->hashtag) && preg_match('/#ICRM:([A-Za-z0-9_\-]+)/i', (string)$pi->assessment->hashtag, $mH)) {
                $cu = strtoupper(trim($mH[1]));
                if (\App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($cu)) {
                    $icrmRefCandidates[$cu] = true;
                }
            }
        }

        $icrmAsmMap = [];
        if (!empty($icrmRefCandidates)) {
            $refKeys = array_keys($icrmRefCandidates);
            $icrmRows = \App\Models\CaAssessment::with(['category:id,name', 'subCategory:id,name'])
                ->where('source', 'CRM_RAW')
                ->where(function ($q) use ($refKeys) {
                    $q->whereIn('ticket_id', $refKeys)
                      ->orWhereIn('icrm_ticket_id', $refKeys);
                })
                ->orderByDesc('id')
                ->get();
            foreach ($icrmRows as $ir) {
                $srcFileUpper = strtoupper((string)($ir->source_file ?? ''));
                $isStandaloneIcrm = empty($ir->ichat_ticket_id) && empty($ir->omni_ticket_id)
                    && (str_contains($srcFileUpper, 'LISTTICKETING') || str_contains($srcFileUpper, 'ICRM') || strtoupper(trim((string)$ir->ticket_id)) === strtoupper(trim((string)$ir->icrm_ticket_id)));
                $priority = $isStandaloneIcrm ? 3 : (!empty($ir->customer_idpel) ? 2 : 1);
                foreach ([$ir->ticket_id, $ir->icrm_ticket_id] as $ik) {
                    $iku = strtoupper(trim((string)$ik));
                    if ($iku === '' || !isset($icrmRefCandidates[$iku])) continue;
                    if (!isset($icrmAsmMap[$iku]) || $priority > ($icrmAsmMap[$iku]['priority'] ?? 0)) {
                        $icrmAsmMap[$iku] = ['priority' => $priority, 'model' => $ir];
                    }
                }
            }
        }

        $formatted = $pageItems->map(function ($item) use ($today, $isBlindToQa, $icrmAsmMap) {
            $rawAgentName = $item->agent ? $item->agent->name : ($item->assessment?->agent_name ?: 'Unknown');
            $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
            $asm = $item->assessment;
            if (!$asm && !empty($item->ticket_id)) {
                $asm = \App\Models\CaAssessment::where('ticket_id', $item->ticket_id)
                    ->orWhere('source_ca', $item->ticket_id)
                    ->first();
                if ($asm) {
                    $item->assessment_id = $asm->id;
                    $item->saveQuietly();
                }
            }

            $now = now();
            $validUntil = $item->valid_until ?: ($item->assigned_at ? $item->assigned_at->copy()->addDays(7)->endOfDay() : null);
            $isExpired = $validUntil && $validUntil->isPast();
            $daysRemaining = $validUntil ? max(0, (int)$now->diffInDays($validUntil, false)) : 7;
            $canReopen = in_array($item->status, ['PENDING', 'ABANDONED', 'ASSIGNED']) || ($isExpired && $item->status !== 'COMPLETED' && $item->status !== 'CANCELLED');

            $isAssignedToday = $item->assigned_at ? $item->assigned_at->isToday() : false;
            $isBacklog = $item->assigned_at && $item->assigned_at->lt($today) && !in_array($item->status, ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED']);
            $backlogDays = ($item->assigned_at && $item->assigned_at->lt($today)) ? abs((int)$today->diffInDays($item->assigned_at->copy()->startOfDay(), false)) : 0;

            $hashtag = (string)($asm?->hashtag ?: '');
            $sourceCa = (string)($asm?->source_ca ?: '');
            $bakuInfo = \App\Services\Sampling\AutoDistributionEngineService::resolveBakuTicketInfo($asm ?: $item);
            $ichatId = $item->ichat_ticket_id ?: $bakuInfo['ichat_id'];
            $omniId = null;
            $icrmId = $item->icrm_ticket_id ?: $bakuInfo['icrm_id'];

            if (!$icrmId && !empty($item->notes)) {
                if (preg_match('/Ref\s+iCRM:\s*([A-Za-z0-9_\-]+)/i', $item->notes, $mNote)) {
                    $candIcrm = trim($mNote[1]);
                    if (\App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($candIcrm)) {
                        $icrmId = $candIcrm;
                    }
                }
            }

            if (!$icrmId) {
                $textToScan = trim(($item->notes ?? '') . ' ' . ($asm?->notes ?? '') . ' ' . ($asm?->summary ?? ''));
                if (preg_match('/\b(R[0-9A-Z]{7,12})\b/i', $textToScan, $mDirect)) {
                    $candIcrm = strtoupper(trim($mDirect[1]));
                    if (\App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($candIcrm) && $candIcrm !== $ichatId) {
                        $icrmId = $candIcrm;
                    }
                }
            }

            if (!$icrmId && $ichatId) {
                $matchedIcrm = \App\Models\CaAssessment::where(function($q) use ($ichatId) {
                    $q->where('source_ca', $ichatId)
                      ->orWhere('source_ca', 'ICHAT_' . $ichatId)
                      ->orWhere('hashtag', 'like', "%#ICHAT:{$ichatId}%");
                })
                ->when(!empty($asm?->agent_name), fn($q) => $q->where('agent_name', $asm->agent_name))
                ->where('ticket_id', '!=', $ichatId)
                ->whereNotNull('ticket_id')
                ->where('ticket_id', 'not like', 'CA-%')
                ->where('ticket_id', 'not like', 'TCK-%')
                ->first(['ticket_id']);

                if ($matchedIcrm && \App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($matchedIcrm->ticket_id)) {
                    $icrmId = $matchedIcrm->ticket_id;
                }
            }

            // Paket A Strict Guard: Fallback IDPEL hanya diizinkan bila IDPEL + Nama CSO + Tanggal Transaksi (±1 hari) SEMUA cocok
            if (!$icrmId && $asm && $ichatId && !empty($asm->agent_name)) {
                $idpel = null;
                if (preg_match('/#PELANGGAN:([^\s#]+)/i', $hashtag, $m)) {
                    $idpel = trim($m[1]);
                } elseif (!empty($asm->customer_idpel)) {
                    $idpel = trim((string)$asm->customer_idpel);
                } elseif (!empty($asm->customer_name) && preg_match('/\b(\d{8,14})\b/', $asm->customer_name, $m)) {
                    $idpel = $m[1];
                }

                $txDate = $asm->transaction_at ? \Carbon\Carbon::parse($asm->transaction_at) : null;
                if ($idpel && $txDate) {
                    $match = \App\Models\CaAssessment::where(function($sq) use ($idpel) {
                        $sq->where('hashtag', 'like', "%#PELANGGAN:{$idpel}%")
                           ->orWhere('source_ca', 'like', "%{$idpel}%")
                           ->orWhere('customer_name', 'like', "%{$idpel}%");
                    })
                    ->where('agent_name', $asm->agent_name)
                    ->whereBetween('transaction_at', [
                        $txDate->copy()->subDay()->startOfDay()->format('Y-m-d H:i:s'),
                        $txDate->copy()->addDay()->endOfDay()->format('Y-m-d H:i:s'),
                    ])
                    ->where('ticket_id', '!=', ($bakuInfo['canonical_id'] ?: $item->ticket_id))
                    ->whereNotNull('ticket_id')
                    ->where('ticket_id', 'not like', 'CA-%')
                    ->where('ticket_id', 'not like', 'TCK-%')
                    ->tap(fn ($q) => AutoDistributionEngineService::applyExcludeNgaossTicketFilter($q, 'ticket_id'))
                    ->first(['ticket_id']);

                    if ($match && \App\Services\Sampling\AutoDistributionEngineService::isValidIcrmTicketId($match->ticket_id)) {
                        $icrmId = $match->ticket_id;
                    }
                }
            }

            $custType = null;
            $custIdpel = null;
            if (preg_match('/#PELANGGAN:([^\s#]+)/i', $hashtag, $mPel)) {
                $custType = 'PELANGGAN';
                $custIdpel = trim($mPel[1]);
            } elseif (str_contains(strtoupper($hashtag), '#NON_PELANGGAN')) {
                $custType = 'NON_PELANGGAN';
            } elseif ($ichatId || $asm) {
                $custType = $asm?->customer_type ?: null;
                $custIdpel = $asm?->customer_idpel ?: null;
            }

            $lookupIcrmKey = strtoupper(trim((string)($icrmId ?: ($bakuInfo['icrm_id'] ?: ($bakuInfo['canonical_id'] ?: $item->ticket_id)))));
            $icrmAsm = ($lookupIcrmKey !== '' && isset($icrmAsmMap[$lookupIcrmKey])) ? $icrmAsmMap[$lookupIcrmKey]['model'] : null;
            $authoritativeAsm = ($icrmAsm && (!empty($icrmAsm->category_id) || !empty($icrmAsm->sub_category_id))) ? $icrmAsm : $asm;
            $resolvedCatFromAsm = $authoritativeAsm ? AutoDistributionEngineService::resolveCategoryName($authoritativeAsm) : null;
            $resolvedSubFromAsm = $authoritativeAsm ? AutoDistributionEngineService::resolveSubCategoryName($authoritativeAsm) : null;
            $placeholderSubSet = [
                '', '-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA',
                'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)',
                'LIVECHAT', 'LIVE CHAT', 'SOCMED INTERACTION', 'BELUM TERKLASIFIKASI (ICRM)',
            ];
            $itemSubNorm = strtoupper(preg_replace('/\s+/', ' ', trim((string)($item->sub_category_name ?? ''))));
            $itemSubClean = ($itemSubNorm !== '' && !in_array($itemSubNorm, $placeholderSubSet, true))
                ? $item->sub_category_name
                : null;
            $resolvedSubNorm = strtoupper(preg_replace('/\s+/', ' ', trim((string)($resolvedSubFromAsm ?? ''))));
            $resolvedSubClean = ($resolvedSubNorm !== '' && !in_array($resolvedSubNorm, $placeholderSubSet, true))
                ? $resolvedSubFromAsm
                : null;

            $resolvedIdpel = $custIdpel ?: ($icrmAsm?->customer_idpel ?: ($item->customer_idpel ?: ($bakuInfo['customer_idpel'] ?: null)));
            if ($resolvedIdpel === '' || $resolvedIdpel === '-' || $resolvedIdpel === '0') {
                $resolvedIdpel = null;
            }
            $resolvedCustType = !empty($resolvedIdpel)
                ? 'PELANGGAN'
                : ($custType ?: ($icrmAsm?->customer_type ?: ($item->customer_type ?: ($bakuInfo['customer_type'] ?: 'NON_PELANGGAN'))));

            $tarikanSource = $bakuInfo['baku_type'];

            return [
                'id' => $item->id,
                'ticket_id' => $bakuInfo['canonical_id'] ?: $item->ticket_id,
                'raw_ticket_id' => $item->ticket_id,
                'baku_id' => $bakuInfo['canonical_id'] ?: $item->ticket_id,
                'baku_type' => $bakuInfo['baku_type'],
                'baku_label' => $bakuInfo['baku_label'],
                'is_digilive' => $bakuInfo['is_digilive'],
                'idca' => $asm?->idca ?: ('CA-' . ($bakuInfo['canonical_id'] ?: $item->ticket_id)),
                'assessment_id' => $item->assessment_id,
                'agent_id' => $item->agent_id,
                'agent_name' => $cleanAgentName,
                'raw_agent_name' => $rawAgentName,
                'agent_nik' => $item->agent ? $item->agent->nik : ($asm?->employee?->sip_id ?: '-'),
                'site_id' => $item->site_id ?: ($asm?->site_id ?: (\App\Services\Sampling\NakerVerificationService::getSemarangSiteId() ?: 1)),
                'site_code' => $asm?->site?->code ?: 'SMG',
                'site_name' => $asm?->site?->name ?: 'SEMARANG',
                'cso_classification' => $item->cso_classification ?: ($asm?->cso_classification ?: ($item->agent?->cso_classification ?: 'VERIFIED_NAKER')),
                'is_naker_verified' => $item->is_naker_verified !== null ? (bool)$item->is_naker_verified : ($asm?->is_naker_verified !== null ? (bool)$asm->is_naker_verified : true),
                'evaluator_name' => $isBlindToQa ? 'QA Evaluator (Terproteksi)' : $item->evaluator_name,
                'service_id' => $item->service_id,
                'service_code' => $item->service?->code,
                'service_name' => $item->service?->name,
                'channel' => $item->channel ?: ($item->service ? $item->service->name : ($asm?->service?->name ?: 'Inbound')),
                
                // Detail Tiket Lengkap
                'category_name' => $resolvedCatFromAsm ?: ($item->category_name ?: ($asm?->category?->name ?: 'GANGGUAN')),
                'sub_category_name' => $icrmAsm ? ($resolvedSubClean ?: ($itemSubClean ?: '-')) : ($itemSubClean ?: ($resolvedSubClean ?: ($item->sub_category_name ?: '-'))),
                'platform_name' => $asm?->platform?->name ?: ($item->channel ?: 'Digilive'),
                'customer_name' => ($item->customer_name && $item->customer_name !== 'Pelanggan') ? $item->customer_name : ($asm?->customer_name ?: ($item->customer_name ?: 'Pelanggan')),
                'customer_phone' => ($item->customer_phone && $item->customer_phone !== '-') ? $item->customer_phone : ($asm?->customer_phone ?: '-'),
                'transaction_at' => $asm?->transaction_at ? $asm->transaction_at->format('Y-m-d H:i:s') : ($item->assigned_at ? $item->assigned_at->format('Y-m-d H:i:s') : null),
                'measurement_at' => $asm?->measurement_at ? $asm->measurement_at->format('Y-m-d H:i:s') : null,
                'transaction_duration_seconds' => $asm?->transaction_duration_seconds,
                'sampling_duration_seconds' => $asm?->sampling_duration_seconds,
                'hashtag' => $asm?->hashtag,
                'ever_changed' => $asm?->ever_changed ? 'Ya' : 'Tidak',
                'source_ca' => $asm?->source_ca,
                'source_layanan' => $asm?->source_layanan,
                'summary' => $asm?->summary,
                'recommendation' => $asm?->recommendation,
                'recommendation_note' => $asm?->recommendation_note,
                'fcr_note' => $asm?->fcr_note,
                'score_ca_original' => $asm?->score_ca,
                'fcr_original' => $asm?->fcr,

                // Badges & Traceability (2027: Strict iChat untuk Digilive All & iCRM untuk Non-Digilive)
                'baku_type' => $bakuInfo['baku_type'],
                'baku_label' => $bakuInfo['baku_label'],
                'baku_id' => $bakuInfo['canonical_id'] ?: $item->ticket_id,
                'is_digilive' => $bakuInfo['is_digilive'],
                'ichat_sub_service' => $bakuInfo['is_digilive']
                    ? \App\Services\Sampling\AutoDistributionEngineService::resolveIchatSubService($asm ?: $item)
                    : null,
                'ichat_ticket_id' => $ichatId,
                'omni_ticket_id' => null,
                'icrm_ticket_id' => $icrmId ?: ($bakuInfo['icrm_id'] ?? null),
                'customer_type' => $resolvedCustType,
                'customer_idpel' => $resolvedIdpel,
                'tarikan_source' => $tarikanSource,

                // Status Distribusi, Siklus Hidup, Harian & Penumpukan
                'assignment_type' => $item->assignment_type,
                'is_extra_quota' => (bool)$item->is_extra_quota,
                'valid_until' => $validUntil ? $validUntil->format('Y-m-d H:i:s') : null,
                'days_remaining' => $daysRemaining,
                'can_reopen' => $canReopen,
                'is_expired' => $isExpired,
                'is_expired_7d' => $isExpired,
                'is_today' => $isAssignedToday,
                'is_backlog' => $isBacklog,
                'backlog_days' => $backlogDays,
                'assigned_date_formatted' => $item->assigned_at ? $item->assigned_at->format('d/m/Y') : '-',
                'status' => $item->status,
                'status_label' => match($item->status) {
                    'IN_PROGRESS' => 'On Cek',
                    'PENDING'     => 'Pending',
                    'ABANDONED'   => 'Abandoned',
                    'SKIPPED'     => 'Dilewati',
                    'COMPLETED'   => 'Sudah Dicek',
                    'CANCELLED'   => 'Dibatalkan/Arsip',
                    default       => 'Antrean Siap',
                },
                'is_checked' => ($item->status === 'COMPLETED'),
                'skip_reason' => $item->skip_reason,
                'reassigned_from' => $item->reassigned_from,
                'score_ca' => $item->score_ca !== null ? (float)$item->score_ca : ($asm?->score_ca !== null ? (float)$asm->score_ca : null),
                'fcr' => $item->fcr ?: ($asm?->fcr ?: 'YA'),
                'is_bad_rating' => (bool)($item->is_bad_rating ?? $asm?->is_bad_rating ?? false),
                'csat_rating' => $item->csat_rating ?? $asm?->csat_rating ?? null,
                'bad_rating_reason' => $item->bad_rating_reason ?? $asm?->bad_rating_reason ?? null,
                'notes' => $item->notes,
                'assigned_at' => $item->assigned_at ? $item->assigned_at->format('Y-m-d H:i:s') : null,
                'started_at' => $item->started_at ? $item->started_at->format('Y-m-d H:i:s') : null,
                'hold_at' => $item->hold_at ? $item->hold_at->format('Y-m-d H:i:s') : null,
                'abandoned_at' => $item->abandoned_at ? $item->abandoned_at->format('Y-m-d H:i:s') : null,
                'completed_at' => $item->completed_at ? $item->completed_at->format('Y-m-d H:i:s') : null,
            ];
        });

        $defaultPeriodTarget = (int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? SamplingTargetEngineService::DEFAULT_TARGET_PER_QA));
        $defaultPeriodTarget = max(SamplingTargetEngineService::MIN_MONTHLY_TARGET_PER_QA, $defaultPeriodTarget);
        $targetQuota = $defaultPeriodTarget;
        $singleMonthlyTarget = $defaultPeriodTarget;
        $dailySvc = $period->daily_service_composition ?: AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        if (AutoDistributionEngineService::isDefaultOrLegacyServicePreset($dailySvc)) {
            $dailySvc = AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        } else {
            $dailySvc = AutoDistributionEngineService::normalizeServiceTargetsMap($dailySvc);
        }
        $dailyComp = $period->daily_category_composition ?: AutoDistributionEngineService::DAILY_CATEGORY_TARGETS;
        $singleDailyTarget = array_sum($dailySvc) ?: (array_sum($dailyComp) ?: AutoDistributionEngineService::DAILY_TOTAL_PER_QA);

        $evaluatorDutyInfo = null;
        if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
            $evalClean = str_replace(' ', '.', strtoupper(trim($evaluator)));
            $evalWithSpace = str_replace('.', ' ', strtoupper(trim($evaluator)));
            $tgt = SamplingTarget::where('sampling_period_id', $period->id)
                ->where(function($q) use ($evaluator, $evalClean, $evalWithSpace) {
                    $q->where('evaluator_name', $evaluator)
                      ->orWhere('evaluator_name', $evalClean)
                      ->orWhere('evaluator_name', $evalWithSpace);
                })
                ->first();
            $targetQuota = max(SamplingTargetEngineService::MIN_MONTHLY_TARGET_PER_QA, $tgt ? (int)$tgt->target_total : $defaultPeriodTarget);
            $singleMonthlyTarget = $targetQuota;
            $dailyTarget = $singleDailyTarget;

            $att = SamplingQaAttendance::where('work_date', $today->format('Y-m-d'))
                ->where(function($q) use ($evaluator, $evalClean, $evalWithSpace) {
                    $q->where('evaluator_name', $evaluator)
                      ->orWhere('evaluator_name', $evalClean)
                      ->orWhere('evaluator_name', $evalWithSpace);
                })
                ->first();

            $isOnDuty = $att ? ((bool)$att->is_ready && $att->status === 'ON_DUTY' && !empty($att->ready_at)) : false;
            $cleanStatus = $att ? (($att->status === 'ON_DUTY' && empty($att->ready_at)) ? 'STANDBY' : $att->status) : 'STANDBY';

            $evaluatorDutyInfo = [
                'evaluator_name'   => $evaluator,
                'date'             => $today->format('Y-m-d'),
                'is_on_duty'       => $isOnDuty,
                'status'           => $cleanStatus,
                'shift'            => $att ? ($att->shift ?: 'Normal') : 'Normal',
                'notes'            => $att ? $att->notes : null,
                'login_at'         => $att?->login_at ? $att->login_at->toIso8601String() : null,
                'ready_at'         => $att?->ready_at ? $att->ready_at->toIso8601String() : null,
                'end_shift_at'     => $att?->end_shift_at ? $att->end_shift_at->toIso8601String() : null,
                'login_time'       => $att?->login_at ? $att->login_at->format('H:i') : null,
                'ready_time'       => $att?->ready_at ? $att->ready_at->format('H:i') : null,
                'end_shift_time'   => $att?->end_shift_at ? $att->end_shift_at->format('H:i') : null,
                'today_assigned'   => $todayAssignedCount,
                'today_completed'  => $todayCompletedCount,
                'daily_target'     => $dailyTarget,
                'remaining_quota'  => max(0, $dailyTarget - $todayAssignedCount),
            ];
        } else {
            $activeQaCount = \App\Models\User::where('role', 'quality_assurance')
                ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
                ->count();
            if ($activeQaCount === 0) {
                $activeQaCount = SamplingTarget::where('sampling_period_id', $period->id)->where('type', 'QA')->count();
            }
            $targetQuota = $activeQaCount * $defaultPeriodTarget;
            $dailyTarget = $activeQaCount * $singleDailyTarget;
        }

        $achPct = $targetQuota > 0 ? round(($completedCount / $targetQuota) * 100, 1) : 0.0;

        // Raw CRM Imported Tickets Pool vs Assigned to QA Sampling Buckets (Strictly CRM_RAW)
        $totalRawImported = CaAssessment::where('source', 'CRM_RAW')->where(function($q) use ($periodCode) {
            $q->where(\Illuminate\Support\Facades\DB::raw("SUBSTR(COALESCE(measurement_at, transaction_at), 1, 7)"), '=', $periodCode)
              ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
        })->count();

        $latestRawTx = CaAssessment::where('source', 'CRM_RAW')->where(function($q) use ($periodCode) {
            $q->where(\Illuminate\Support\Facades\DB::raw("SUBSTR(COALESCE(measurement_at, transaction_at), 1, 7)"), '=', $periodCode)
              ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
        })->whereNotNull('transaction_at')->max('transaction_at');

        $latestTxDate = $latestRawTx ? substr((string)$latestRawTx, 0, 10) : null;
        $suggestedDistDate = null;
        if ($latestTxDate) {
            $latestCarbon = \Carbon\Carbon::parse($latestTxDate);
            $suggestedDistDate = ($latestCarbon->dayOfWeek === \Carbon\Carbon::FRIDAY)
                ? $latestCarbon->copy()->addDays(3)->format('Y-m-d')
                : $latestCarbon->copy()->addDay()->format('Y-m-d');
        }

        $totalAssignedPeriod = SamplingAssignment::where('sampling_period_id', $period->id)
            ->whereNotIn('status', ['CANCELLED'])
            ->count();

        $rawBufferRemaining = max(0, $totalRawImported - $totalAssignedPeriod);
        $activeQaCountForDaily = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->count();
        if ($activeQaCountForDaily === 0) {
            $activeQaCountForDaily = SamplingTarget::where('sampling_period_id', $period->id)->where('type', 'QA')->count();
        }
        $dailyNeededTotal = $activeQaCountForDaily * $singleDailyTarget;

        // Calculate category composition and SOP compliance in queried scope
        $catCounts = [
            'INFORMASI'  => (clone $query)->where('category_name', 'INFORMASI')->count(),
            'GANGGUAN'   => (clone $query)->where('category_name', 'GANGGUAN')->count(),
            'KELUHAN'    => (clone $query)->where('category_name', 'KELUHAN')->count(),
            'PERMOHONAN' => (clone $query)->where('category_name', 'PERMOHONAN')->count(),
        ];
        $completedScores = (clone $query)->where('status', 'COMPLETED')->whereNotNull('score_ca')->pluck('score_ca');
        $avgScoreCa = $completedScores->count() > 0 ? round($completedScores->avg(), 1) : 0.0;
        $totalCompletedScope = (clone $query)->where('status', 'COMPLETED')->count();
        $fcrYesCount = (clone $query)->where('status', 'COMPLETED')->where('fcr', 'YA')->count();
        $fcrRate = $totalCompletedScope > 0 ? round(($fcrYesCount / $totalCompletedScope) * 100, 1) : 100.0;

        // Multi-QA Comparative Matrix for Centralized SPV Monitoring
        $activeQaUsers = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->get();
        if ($activeQaUsers->isEmpty()) {
            $activeQaUsers = SamplingAssignment::where('sampling_period_id', $period->id)
                ->whereNotNull('evaluator_name')
                ->select('evaluator_name')
                ->distinct()
                ->get()
                ->map(fn($item) => (object)['name' => $item->evaluator_name]);
        }

        $qaMatrix = [];
        foreach ($activeQaUsers as $qaUser) {
            $qaName = $qaUser->name;
            $qaClean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $qaWithSpace = str_replace('.', ' ', strtoupper(trim($qaName)));

            $qaQuery = (clone $query)->where(function($q) use ($qaName, $qaClean, $qaWithSpace) {
                $q->where('evaluator_name', $qaName)
                  ->orWhere('evaluator_name', $qaClean)
                  ->orWhere('evaluator_name', $qaWithSpace)
                  ->orWhere('evaluator_name', 'like', "%{$qaClean}%")
                  ->orWhere('evaluator_name', 'like', "%{$qaWithSpace}%");
            });

            $qaTotal = (clone $qaQuery)->count();
            if ($qaTotal === 0 && $evaluator && $evaluator !== 'all') {
                continue;
            }

            $qaCompleted = (clone $qaQuery)->where('status', 'COMPLETED')->count();
            $qaInProgress = (clone $qaQuery)->where('status', 'IN_PROGRESS')->count();
            $qaPending = (clone $qaQuery)->where('status', 'PENDING')->count();
            $qaAssigned = (clone $qaQuery)->where('status', 'ASSIGNED')->count();
            $qaSkipped = (clone $qaQuery)->whereIn('status', ['SKIPPED', 'ABANDONED'])->count();

            $qaInfo = (clone $qaQuery)->where('category_name', 'INFORMASI')->count();
            $qaGangguan = (clone $qaQuery)->where('category_name', 'GANGGUAN')->count();
            $qaKeluhan = (clone $qaQuery)->where('category_name', 'KELUHAN')->count();
            $qaPermohonan = (clone $qaQuery)->where('category_name', 'PERMOHONAN')->count();

            $qaScores = (clone $qaQuery)->where('status', 'COMPLETED')->whereNotNull('score_ca')->pluck('score_ca');
            $qaAvgCa = $qaScores->count() > 0 ? round($qaScores->avg(), 1) : 0.0;

            $qaFcrYes = (clone $qaQuery)->where('status', 'COMPLETED')->where('fcr', 'YA')->count();
            $qaFcrRate = $qaCompleted > 0 ? round(($qaFcrYes / $qaCompleted) * 100, 1) : 100.0;

            $isCompliant = ($qaInfo >= ($dailyComp['INFORMASI'] ?? 6) &&
                            $qaGangguan >= ($dailyComp['GANGGUAN'] ?? 7) &&
                            $qaKeluhan >= ($dailyComp['KELUHAN'] ?? 6) &&
                            $qaPermohonan >= ($dailyComp['PERMOHONAN'] ?? 1));

            // Duty status
            $att = SamplingQaAttendance::where('work_date', $today->format('Y-m-d'))
                ->where(function($q) use ($qaName, $qaClean, $qaWithSpace) {
                    $q->where('evaluator_name', $qaName)
                      ->orWhere('evaluator_name', $qaClean)
                      ->orWhere('evaluator_name', $qaWithSpace);
                })->first();

            $dutyStatus = $att ? (($att->status === 'ON_DUTY' && empty($att->ready_at)) ? 'STANDBY' : $att->status) : 'STANDBY';
            $isOnline = $att ? (bool)$att->is_ready : false;

            $qaMatrix[] = [
                'evaluator_name'   => $qaName,
                'target_quota'     => $singleDailyTarget,
                'total_tickets'    => $qaTotal,
                'completed_count'  => $qaCompleted,
                'in_progress_count'=> $qaInProgress,
                'pending_count'    => $qaPending,
                'assigned_count'   => $qaAssigned,
                'skipped_count'    => $qaSkipped,
                'achievement_pct'  => $qaTotal > 0 ? round(($qaCompleted / $qaTotal) * 100, 1) : 0.0,
                'avg_score_ca'     => $qaAvgCa,
                'fcr_rate'         => $qaFcrRate,
                'info_count'       => $qaInfo,
                'gangguan_count'   => $qaGangguan,
                'keluhan_count'    => $qaKeluhan,
                'permohonan_count' => $qaPermohonan,
                'is_sop_compliant' => $isCompliant,
                'duty_status'      => $dutyStatus,
                'is_online'        => $isOnline,
            ];
        }

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'evaluator' => $isBlindToQa ? 'all' : ($evaluator ?: 'all'),
            'qa_duty_status' => $isBlindToQa ? null : $evaluatorDutyInfo,
            'has_custom_composition' => !empty($period->daily_category_composition) || !empty($period->daily_service_composition),
            'daily_composition' => $dailyComp,
            'daily_service_composition' => $dailySvc,
            'stats' => [
                'target_quota' => $targetQuota,
                'single_monthly_target' => $singleMonthlyTarget,
                'daily_target' => $dailyTarget,
                'daily_needed_total' => $dailyNeededTotal,
                'active_qa_count' => $activeQaCountForDaily,
                'single_daily_target' => $singleDailyTarget,
                'daily_composition' => $dailyComp,
                'raw_total_imported' => $totalRawImported,
                'raw_assigned_total' => $totalAssignedPeriod,
                'raw_buffer_remaining' => $rawBufferRemaining,
                'today_assigned' => $todayAssignedCount,
                'today_completed' => $todayCompletedCount,
                'today_achievement_pct' => $dailyTarget > 0 ? round(($todayCompletedCount / $dailyTarget) * 100, 1) : 0.0,
                'backlog_count' => $backlogCount,
                'total_bucket' => $totalBucket,
                'checked_count' => $completedCount,
                'unchecked_count' => max(0, $totalBucket - $completedCount),
                'on_cek_count' => $inProgressCount,
                'pending_count' => $pendingCount,
                'abandoned_count' => $abandonedCount + $skippedCount,
                'mandatory' => $mandatoryCount,
                'additional' => $additionalCount,
                'completed' => $completedCount,
                'in_progress' => $inProgressCount,
                'pending' => $pendingCount,
                'assigned' => $assignedCount,
                'skipped' => $skippedCount,
                'abandoned' => $abandonedCount,
                'reassigned' => $reassignedCount,
                'extra_quota_count' => $extraQuotaCount,
                'bad_rating_count' => $badRatingCount,
                'achievement_pct' => $achPct,
            ],
            'sop_compliance' => [
                'target_composition' => $dailyComp,
                'actual_composition' => $catCounts,
                'is_compliant'       => ($catCounts['INFORMASI'] >= ($dailyComp['INFORMASI'] ?? 6) &&
                                         $catCounts['GANGGUAN'] >= ($dailyComp['GANGGUAN'] ?? 2) &&
                                         $catCounts['KELUHAN'] >= ($dailyComp['KELUHAN'] ?? 6) &&
                                         $catCounts['PERMOHONAN'] >= ($dailyComp['PERMOHONAN'] ?? 0)),
                'avg_score_ca'       => $avgScoreCa,
                'fcr_rate'           => $fcrRate,
                'total_completed'    => $totalCompletedScope,
                'total_scope'        => $paginated->total(),
            ],
            'qa_matrix' => $isBlindToQa ? [] : $qaMatrix,
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'has_custom_composition' => !empty($period->daily_category_composition) || !empty($period->daily_service_composition),
            'daily_composition' => $dailyComp,
            'daily_service_composition' => $dailySvc,
            'data' => $formatted,
        ]);
    }

    /**
     * Start assessment on an assigned ticket (Status: On Cek).
     * POST /api/sampling/assignments/{id}/start
     */
    public function start(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $assignment = SamplingWorkflowService::startAssessment($id);

        \App\Services\NotificationService::triggerSync('assessment_start', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Tiket {$assignment->ticket_id} sedang dikerjakan (On Cek).",
            'data' => $assignment,
        ]);
    }

    /**
     * Hold / Postpone assessment on a ticket (Status: Pending).
     * POST /api/sampling/assignments/{id}/hold
     */
    public function hold(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $assignment = SamplingWorkflowService::holdAssessment($id);

        \App\Services\NotificationService::triggerSync('assessment_hold', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Penilaian tiket {$assignment->ticket_id} berhasil ditunda (Pending). Anda dapat mengerjakan tiket lain.",
            'data' => $assignment,
        ]);
    }

    /**
     * Abandon an assessment on a ticket (Status: Abandoned).
     * POST /api/sampling/assignments/{id}/abandon
     */
    public function abandon(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $assignment = SamplingWorkflowService::abandonAssessment($id, $request->reason);

        \App\Services\NotificationService::triggerSync('assessment_abandon', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Tiket {$assignment->ticket_id} telah ditandai DITINGGALKAN / ABANDONED (Riwayat tersimpan).",
            'data' => $assignment,
        ]);
    }

    /**
     * Complete / Check assessment on a ticket (Status: Sudah Dicek).
     * POST /api/sampling/assignments/{id}/complete
     */
    public function complete(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $request->validate([
            'score_ca' => 'nullable|numeric|min:0|max:100',
            'fcr' => 'nullable|in:YA,TIDAK,ya,tidak',
            'notes' => 'nullable|string',
            'is_bad_rating' => 'nullable|boolean',
            'csat_rating' => 'nullable|integer|min:1|max:5',
            'bad_rating_reason' => 'nullable|string|max:255',
        ]);

        $scoreCa = $request->input('score_ca') !== null ? (float)$request->input('score_ca') : 90.0;
        $fcr = $request->input('fcr') ? strtoupper($request->input('fcr')) : 'YA';

        $assignment = SamplingWorkflowService::completeAssessment($id, [
            'score_ca' => $scoreCa,
            'fcr' => $fcr,
            'notes' => $request->notes,
            'is_bad_rating' => $request->input('is_bad_rating'),
            'csat_rating' => $request->input('csat_rating'),
            'bad_rating_reason' => $request->input('bad_rating_reason'),
        ]);

        \App\Services\NotificationService::triggerSync('assessment_complete', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
            'score_ca'      => $assignment->score_ca
        ]);

        return response()->json([
            'success' => true,
            'message' => "Tiket {$assignment->ticket_id} berhasil ditandai SUDAH DICEK.",
            'data' => $assignment,
        ]);
    }

    /**
     * Uncomplete / Uncheck assessment on a ticket (revert back to On Cek / Belum Dicek).
     * POST /api/sampling/assignments/{id}/uncomplete
     */
    public function uncomplete(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $assignment = SamplingWorkflowService::uncompleteAssessment($id);

        \App\Services\NotificationService::triggerSync('assessment_uncomplete', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Status tiket {$assignment->ticket_id} telah diubah kembali menjadi BELUM DICEK.",
            'data' => $assignment,
        ]);
    }

    /**
     * Skip an assigned ticket.
     * POST /api/sampling/assignments/{id}/skip
     */
    public function skip(Request $request, int $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, $id)) {
            return $err;
        }
        $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $assignment = SamplingWorkflowService::skipAssessment($id, $request->reason);

        \App\Services\NotificationService::triggerSync('assessment_skip', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Tiket {$assignment->ticket_id} telah dilewati (SKIPPED).",
            'data' => $assignment,
        ]);
    }

    /**
     * Get QA Quota requests list.
     * GET /api/sampling/quota-requests
     */
    public function quotaRequests(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);
        $periodCode = $request->query('period', now()->format('Y-m'));
        $evaluator = $request->query('evaluator');
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $query = \App\Models\SamplingQuotaRequest::where('sampling_period_id', $period->id)
            ->orderBy('id', 'desc');

        if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
            $query->where('evaluator_name', $evaluator);
        }

        $requests = $query->take(50)->get();

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'data' => $requests,
        ]);
    }

    /**
     * QA submits request for extra quota.
     * POST /api/sampling/quota-requests
     */
    public function storeQuotaRequest(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $evaluatorNameInput = $this->isSupervisorRole($authUser)
            ? $request->input('evaluator_name', $authUser?->name)
            : ($authUser?->name ?: $request->input('evaluator_name'));
        $request->merge(['evaluator_name' => $evaluatorNameInput]);
        $request->validate([
            'period' => 'required|string',
            'evaluator_name' => 'required|string',
            'requested_count' => 'nullable|integer|min:1|max:50',
            'reason' => 'nullable|string',
        ]);

        $period = SamplingTargetEngineService::getOrCreatePeriod($request->period);

        $quotaReq = \App\Models\SamplingQuotaRequest::create([
            'sampling_period_id' => $period->id,
            'evaluator_name'     => $request->evaluator_name,
            'requested_count'    => (int)($request->requested_count ?: 10),
            'reason'             => $request->reason ?: 'Permintaan tambahan kuota sampling dari QA',
            'status'             => 'PENDING',
        ]);

        \App\Services\NotificationService::send([
            'title'       => "Pengajuan Tambahan Kuota QA",
            'message'     => "QA {$request->evaluator_name} mengajukan tambahan {$quotaReq->requested_count} tiket sampling.",
            'type'        => 'sampling',
            'action_url'  => '/auto-distribution?open_quota_modal=1',
            'target_role' => 'supervisor',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Pengajuan penambahan kuota berhasil dikirimkan ke Supervisor.",
            'data' => $quotaReq,
        ]);
    }

    /**
     * Get Deficit & Balance Analysis per QA and site-wide for extra quota mitigation.
     * GET /api/sampling/extra-quota/deficit-analysis
     */
    public function getDeficitAnalysis(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $targetEvaluator = $request->query('evaluator');
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        // Target Komposisi Harian
        $dailySvc = $period->daily_service_composition ?: AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        if (AutoDistributionEngineService::isDefaultOrLegacyServicePreset($dailySvc)) {
            $dailySvc = AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        } else {
            $dailySvc = AutoDistributionEngineService::normalizeServiceTargetsMap($dailySvc);
        }
        $dailyComp = $period->daily_category_composition ?: AutoDistributionEngineService::DAILY_CATEGORY_TARGETS;
        $dailyTotalFromTargets = array_sum($dailySvc) ?: (array_sum($dailyComp) ?: AutoDistributionEngineService::DAILY_TOTAL_PER_QA);
        $singleDailyTarget = $dailyTotalFromTargets;

        $dateWindow = AutoDistributionEngineService::resolveTargetDateWindow($request->query('target_date'), $periodCode);
        $targetDateCarbon = $dateWindow['target_date'];
        $targetDateStr = $dateWindow['target_date_str'];
        $allowedMaxPastDays = $dateWindow['allowed_max_past_days'];
        $earliestAllowedDate = $dateWindow['earliest'];
        $latestAllowedDate = $dateWindow['latest'];

        // Ambil semua nama QA aktif dari users, targets, roster, dan assignments
        $qaNamesFromUsers = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->pluck('name')
            ->toArray();
        $qaNamesFromAssignments = SamplingAssignment::where('sampling_period_id', $period->id)
            ->pluck('evaluator_name')
            ->filter()
            ->unique()
            ->toArray();
        $qaNamesFromTargets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->pluck('evaluator_name')
            ->filter()
            ->unique()
            ->toArray();
        $qaNamesFromRoster = \App\Models\SamplingQaAttendance::where('sampling_period_id', $period->id)
            ->pluck('evaluator_name')
            ->filter()
            ->unique()
            ->toArray();

        $qaCanonicalLookup = SamplingTargetEngineService::buildQaCanonicalLookup(array_merge(
            $qaNamesFromRoster,
            $qaNamesFromAssignments,
            $qaNamesFromUsers,
            $qaNamesFromTargets
        ));
        $allQaNames = collect(array_unique(array_filter(array_map(
            fn($qn) => SamplingTargetEngineService::resolveCanonicalQaName((string)$qn, $qaCanonicalLookup),
            array_merge($qaNamesFromUsers, $qaNamesFromTargets, $qaNamesFromRoster, $qaNamesFromAssignments)
        ))))->values();

        // Ambil tiket pada target_date acuan untuk semua QA dalam periode ini
        $allTodayAssignments = SamplingAssignment::where('sampling_period_id', $period->id)
            ->whereDate('assigned_at', $targetDateStr)
            ->where('status', '!=', 'CANCELLED')
            ->get();

        // Hitung ketersediaan kandidat mentah H-1 yang lolos seluruh filter SOP (NAKER, Under-Team, Eliminasi, & tanggal H-1)
        $assignedTicketLookup = [];
        $assignedAssessmentLookup = [];
        $periodAssignments = SamplingAssignment::with('assessment:id,ticket_id,icrm_ticket_id,ichat_ticket_id,omni_ticket_id,idca')
            ->where('sampling_period_id', $period->id)
            ->get(['id', 'ticket_id', 'icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'assessment_id']);
        foreach ($periodAssignments as $pa) {
            foreach ([$pa->ticket_id, $pa->icrm_ticket_id, $pa->ichat_ticket_id, $pa->omni_ticket_id] as $tk) {
                $tClean = trim((string)$tk);
                if ($tClean !== '') $assignedTicketLookup[$tClean] = true;
            }
            if (!empty($pa->assessment_id)) {
                $assignedAssessmentLookup[$pa->assessment_id] = true;
            }
            if ($pa->assessment) {
                $assignedAssessmentLookup[$pa->assessment->id] = true;
                foreach ([$pa->assessment->ticket_id, $pa->assessment->icrm_ticket_id, $pa->assessment->ichat_ticket_id, $pa->assessment->idca] as $atk) {
                    $atClean = trim((string)$atk);
                    if ($atClean !== '') $assignedTicketLookup[$atClean] = true;
                }
            }
        }

        $smgSiteId = \App\Services\Sampling\NakerVerificationService::getSemarangSiteId();
        $nakerCaches = \App\Services\Sampling\NakerVerificationService::loadNakerCaches();
        $underTeamLookup = AutoDistributionEngineService::buildUnderTeamLookup();
        $underTeamKeySet = $underTeamLookup['key_set'];
        $eliminationLookup = AutoDistributionEngineService::getEliminationLookup();

        $poolCandidates = AutoDistributionEngineService::queryRawCandidatesForDateWindow($earliestAllowedDate, $latestAllowedDate, $smgSiteId)->get();
        $poolAvailability = [
            'INFORMASI'  => 0,
            'GANGGUAN'   => 0,
            'KELUHAN'    => 0,
            'PERMOHONAN' => 0,
        ];
        $seenPoolIds = [];
        foreach ($poolCandidates as $asm) {
            $bakuInfo = AutoDistributionEngineService::resolveBakuTicketInfo($asm);
            $canonTid = $bakuInfo['canonical_id'];
            $rawTid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");
            if (isset($assignedAssessmentLookup[$asm->id])
                || isset($assignedTicketLookup[$canonTid])
                || isset($assignedTicketLookup[$rawTid])
                || isset($seenPoolIds[$canonTid])
                || isset($seenPoolIds[$rawTid])) {
                continue;
            }
            $isPriorityCand = AutoDistributionEngineService::matchesPriorityBadRating($asm, $eliminationLookup);
            if (AutoDistributionEngineService::isEliminatedTicket($asm, $eliminationLookup, $isPriorityCand)) {
                continue;
            }
            if (!AutoDistributionEngineService::isValidHumanAgentTicket($asm)) {
                continue;
            }
            [$isValidNaker, , , $valEmpId] = AutoDistributionEngineService::validateCandidateAgainstMasterNaker($asm, $nakerCaches);
            if (!$isValidNaker) {
                continue;
            }
            if (!empty($underTeamKeySet)) {
                $empSip = $valEmpId ? ($nakerCaches['employees_by_id'][$valEmpId]?->sip_id ?? null) : ($asm->employee_id ?? null);
                $csoKeys = AutoDistributionEngineService::getCsoIdentityKeys($empSip, $asm->agent_name, $asm->agent_id);
                $inUnderTeam = false;
                foreach ($csoKeys as $ck) {
                    if (isset($underTeamKeySet[$ck])) {
                        $inUnderTeam = true;
                        break;
                    }
                }
                if (!$inUnderTeam) {
                    continue;
                }
            }
            [$isValidDate] = AutoDistributionEngineService::evaluateTransactionDateForSampling($asm, $targetDateStr, $periodCode, $allowedMaxPastDays);
            if (!$isValidDate) {
                continue;
            }

            $seenPoolIds[$canonTid] = true;
            $seenPoolIds[$rawTid] = true;
            $cat = AutoDistributionEngineService::resolveCategoryName($asm);
            if (!isset($poolAvailability[$cat])) {
                $poolAvailability[$cat] = 0;
            }
            $poolAvailability[$cat]++;
        }
        $poolAvailability['TOTAL'] = array_sum($poolAvailability);

        $evaluatorAnalyses = [];
        $unbalancedCount = 0;

        foreach ($allQaNames as $qaName) {
            $qaClean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $qaWithSpace = str_replace('.', ' ', strtoupper(trim($qaName)));

            $qaTodayAssignments = $allTodayAssignments->filter(function($item) use ($qaName, $qaClean, $qaWithSpace) {
                $eval = strtoupper(trim((string)$item->evaluator_name));
                return $eval === strtoupper(trim($qaName)) || $eval === $qaClean || $eval === $qaWithSpace;
            });

            $todayCatCounts = [
                'INFORMASI'  => $qaTodayAssignments->filter(fn($a) => strtoupper(trim((string)$a->category_name)) === 'INFORMASI')->count(),
                'GANGGUAN'   => $qaTodayAssignments->filter(fn($a) => strtoupper(trim((string)$a->category_name)) === 'GANGGUAN')->count(),
                'KELUHAN'    => $qaTodayAssignments->filter(fn($a) => strtoupper(trim((string)$a->category_name)) === 'KELUHAN')->count(),
                'PERMOHONAN' => $qaTodayAssignments->filter(fn($a) => strtoupper(trim((string)$a->category_name)) === 'PERMOHONAN')->count(),
            ];
            $totalTodayAssigned = array_sum($todayCatCounts);

            $catDeficits = [];
            $missingDetails = [];
            $primaryDeficitCategory = null;
            $maxCatDeficit = 0;

            foreach ($dailyComp as $cName => $cTarget) {
                $cCurrent = $todayCatCounts[$cName] ?? 0;
                $diff = max(0, $cTarget - $cCurrent);
                $catDeficits[$cName] = $diff;
                if ($diff > 0) {
                    $missingDetails[] = [
                        'category' => $cName,
                        'current'  => $cCurrent,
                        'target'   => $cTarget,
                        'deficit'  => $diff,
                        'label'    => "Kurang {$diff} {$cName}"
                    ];
                    if ($diff > $maxCatDeficit) {
                        $maxCatDeficit = $diff;
                        $primaryDeficitCategory = $cName;
                    }
                }
            }

            $totalDeficit = max(0, $singleDailyTarget - $totalTodayAssigned);
            $isBalanced = ($totalDeficit === 0 && empty($missingDetails));
            if (!$isBalanced) {
                $unbalancedCount++;
            }

            $summaryText = $isBalanced 
                ? 'Lengkap & Seimbang ✓' 
                : (!empty($missingDetails) 
                    ? implode(', ', array_map(fn($m) => $m['label'], $missingDetails)) 
                    : "Kurang {$totalDeficit} Tiket");

            $analysis = [
                'evaluator_name'       => $qaName,
                'total_today'          => $totalTodayAssigned,
                'target_today'         => $singleDailyTarget,
                'total_deficit'        => $totalDeficit,
                'deficit_count'        => $totalDeficit,
                'is_balanced'          => $isBalanced,
                'is_deficit'           => !$isBalanced,
                'category_counts'      => $todayCatCounts,
                'current_categories'   => $todayCatCounts,
                'category_targets'     => $dailyComp,
                'target_categories'    => $dailyComp,
                'category_deficits'    => $catDeficits,
                'missing_details'      => $missingDetails,
                'recommended_category' => $primaryDeficitCategory ?: 'all',
                'recommended_count'    => $maxCatDeficit > 0 ? $maxCatDeficit : ($totalDeficit > 0 ? $totalDeficit : 1),
                'deficit_summary'      => $summaryText,
            ];

            $evaluatorAnalyses[$qaName] = $analysis;
        }

        // Resolusi target evaluator yang dipilih
        $selectedAnalysis = null;
        if ($targetEvaluator) {
            $canonTarget = SamplingTargetEngineService::resolveCanonicalQaName((string)$targetEvaluator, $qaCanonicalLookup);
            if (isset($evaluatorAnalyses[$canonTarget])) {
                $selectedAnalysis = $evaluatorAnalyses[$canonTarget];
            } elseif (isset($evaluatorAnalyses[$targetEvaluator])) {
                $selectedAnalysis = $evaluatorAnalyses[$targetEvaluator];
            }
        }
        if (!$selectedAnalysis && !empty($evaluatorAnalyses)) {
            $firstDeficitQa = collect($evaluatorAnalyses)->first(fn($a) => !$a['is_balanced']);
            $selectedAnalysis = $firstDeficitQa ?: reset($evaluatorAnalyses);
        }

        $responseData = [
            'period'                    => $periodCode,
            'today_date'                => $targetDateStr,
            'effective_target_date'     => $targetDateStr,
            'single_daily_target'       => $singleDailyTarget,
            'daily_total_target'        => $singleDailyTarget,
            'daily_composition'         => $dailyComp,
            'daily_service_composition' => $dailySvc,
            'pool_availability'         => $poolAvailability,
            'total_pool_available'      => $poolAvailability['TOTAL'] ?? 0,
            'unbalanced_count'          => $unbalancedCount,
            'evaluators'                => array_values($evaluatorAnalyses),
            'selected_qa_analysis'      => $selectedAnalysis,
        ];

        return response()->json(array_merge([
            'success' => true,
            'data'    => $responseData,
        ], $responseData));
    }

    /**
     * Supervisor grants extra quota tickets to QA with 1-day (24-hour) expiration.
     * POST /api/sampling/extra-quota/grant
     */
    public function grantExtraQuota(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'period'           => 'required|string',
            'evaluator_name'   => 'required|string',
            'extra_count'      => 'required|integer|min:1|max:50',
            'category'         => 'nullable',
            'categories'       => 'nullable',
            'reason'           => 'nullable|string|max:500',
            'request_id'       => 'nullable|integer',
            'quota_request_id' => 'nullable|integer',
            'target_date'      => 'nullable|string',
        ]);

        $requestId = $request->input('request_id') ?: $request->input('quota_request_id');
        
        // Multi-kategori support: terima array 'categories' atau string 'category'
        $rawCategories = $request->input('categories') ?: $request->input('category');
        $targetCats = [];
        if (is_array($rawCategories)) {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', $rawCategories)));
        } elseif (is_string($rawCategories) && trim($rawCategories) !== '') {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', explode(',', $rawCategories))));
        }
        $targetCats = array_values(array_filter($targetCats, fn($c) => $c !== 'ALL'));

        $targetDate = $request->input('target_date');

        try {
            $result = AutoDistributionEngineService::grantExtraQuota(
                $request->period,
                $request->evaluator_name,
                (int)$request->extra_count,
                $request->reason,
                $requestId ? (int)$requestId : null,
                !empty($targetCats) ? $targetCats : null,
                $targetDate
            );

            $grantedActual = (int)($result['granted_count'] ?? $request->extra_count);
            $catText = !empty($targetCats) ? " kategori " . implode(' & ', $targetCats) : "";
            \App\Services\NotificationService::send([
                'title'       => "Kuota Tambahan QA Disetujui",
                'message'     => "Supervisor menyetujui +{$grantedActual} tiket{$catText} untuk " . ($result['evaluator_name'] ?? $request->evaluator_name) . " (Masa berlaku 1 hari).",
                'type'        => 'sampling',
                'action_url'  => '/lembar-sampling-qa',
                'target_role' => 'quality_assurance',
            ]);

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Reassign ticket to another QA (Supervisor action).
     * POST /api/sampling/assignments/{id}/reassign
     */
    public function reassign(Request $request, int $id)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'to_evaluator' => 'required|string|max:150',
            'reason' => 'required|string',
            'reassigned_by' => 'nullable|string|max:150',
        ]);

        $assignment = SamplingWorkflowService::reassignAssessment(
            $id,
            $request->to_evaluator,
            $request->reason,
            $request->reassigned_by ?: 'Supervisor QA'
        );

        \App\Services\NotificationService::send([
            'title'       => "Tiket Sampling Dipindahkan",
            'message'     => "Tiket {$assignment->ticket_id} dialihkan ke evaluator {$assignment->evaluator_name}.",
            'type'        => 'sampling',
            'action_url'  => '/lembar-sampling-qa',
            'target_role' => 'quality_assurance',
        ]);

        \App\Services\NotificationService::triggerSync('assessment_reassign', [
            'assignment_id' => $assignment->id,
            'ticket_id'     => $assignment->ticket_id,
            'evaluator'     => $assignment->evaluator_name,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Tiket {$assignment->ticket_id} berhasil dipindahkan ke {$assignment->evaluator_name}.",
            'data' => $assignment,
        ]);
    }

    /**
     * Get reassignment audit logs.
     * GET /api/sampling/reassignment-logs?period=2026-08
     */
    public function reassignmentLogs(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $logs = SamplingReassignmentLog::with('assignment')
            ->orderBy('id', 'desc')
            ->take(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }

    /**
     * Delete a single sampling assignment ticket.
     * DELETE /api/sampling/assignments/{id}
     */
    public function destroyAssignment(Request $request, int $id)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $assignment = SamplingAssignment::findOrFail($id);
        $ticketId = $assignment->ticket_id;
        $evaluator = $assignment->evaluator_name;
        $releaseUncompletedLock = $request->boolean('release_uncompleted_lock', false);
        $periodCode = $assignment->period?->period_code ?: now()->format('Y-m');
        $halfKey = SamplingTargetEngineService::getHalfPeriodKey(
            \Carbon\Carbon::parse($assignment->assigned_at ?: $assignment->created_at ?: now())
        );

        if ($assignment->status === 'COMPLETED') {
            return response()->json([
                'success' => false,
                'message' => "Tiket #{$ticketId} sudah berstatus COMPLETED (selesai dinilai) sehingga tidak dapat ditarik dan tetap melekat pada Target CSO.",
            ], 422);
        }

        // Perlindungan Histori QA & Anti Double-Ticket:
        // Status diubah menjadi CANCELLED agar keluar dari antrean aktif QA, namun sticky lock Target 1/2 CSO
        // tetap melekat kecuali Supervisor secara eksplisit memilih release_uncompleted_lock=true.
        $assignment->update([
            'status' => 'CANCELLED',
            'notes'  => trim(($assignment->notes ? $assignment->notes . ' • ' : '') . 'Ditarik oleh Supervisor pada ' . now()->format('Y-m-d H:i:s')),
        ]);

        SamplingReassignmentLog::create([
            'assignment_id'      => $assignment->id,
            'from_evaluator'     => $evaluator ?: 'QA Evaluator',
            'to_evaluator'       => '-',
            'previous_evaluator' => $evaluator ?: 'QA Evaluator',
            'new_evaluator'      => '-',
            'reason'             => 'Ditarik oleh Supervisor (Manual Tarik Tiket)',
            'reassigned_by'      => auth()->user()?->name ?? 'Supervisor',
            'created_at'         => now(),
        ]);

        if ($releaseUncompletedLock && $assignment->agent_id && $evaluator) {
            SamplingTargetEngineService::unlockCsoSlots($periodCode, $halfKey, $evaluator, [(int)$assignment->agent_id], true);
        } else {
            SamplingTargetEngineService::syncActuals($periodCode);
        }

        return response()->json([
            'success' => true,
            'sticky_preserved' => !$releaseUncompletedLock,
            'message' => "Tiket #{$ticketId} (Evaluator: {$evaluator}) berhasil ditarik dari antrean sampling."
                . ($releaseUncompletedLock ? ' Slot Target CSO dibuka kembali.' : ' Slot Target 1/2 CSO tetap melekat.'),
        ]);
    }

    /**
     * Bulk delete sampling assignments by IDs.
     * POST /api/sampling/assignments/bulk-delete
     */
    public function bulkDeleteAssignments(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $ids = $request->input('ids', []);
        if (empty($ids) || !is_array($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih setidaknya satu tiket untuk ditarik.',
            ], 400);
        }

        $releaseUncompletedLock = $request->boolean('release_uncompleted_lock', false);

        // Perlindungan Histori QA & Anti Double-Ticket:
        // Hanya tarik tiket yang BELUM berstatus COMPLETED (Zero Data Loss: histori evaluasi terlindungi)
        $targetAssignments = SamplingAssignment::with('period')->whereIn('id', $ids)->whereNotIn('status', ['COMPLETED'])->get();
        $count = $targetAssignments->count();
        $nowStr = now()->format('Y-m-d H:i:s');
        $spvName = auth()->user()?->name ?? 'Supervisor';
        $affectedPairsByPeriod = [];

        foreach ($targetAssignments as $asgn) {
            $pCode = $asgn->period?->period_code ?: now()->format('Y-m');
            $halfKey = SamplingTargetEngineService::getHalfPeriodKey(
                \Carbon\Carbon::parse($asgn->assigned_at ?: $asgn->created_at ?: now())
            );
            if ($asgn->agent_id && $asgn->evaluator_name) {
                $affectedPairsByPeriod[$pCode][] = [
                    'evaluator_name' => $asgn->evaluator_name,
                    'agent_id'       => (int)$asgn->agent_id,
                    'half'           => $halfKey,
                ];
            }

            $asgn->update([
                'status' => 'CANCELLED',
                'notes'  => trim(($asgn->notes ? $asgn->notes . ' • ' : '') . "Ditarik oleh Supervisor pada {$nowStr}"),
            ]);
            SamplingReassignmentLog::create([
                'assignment_id'      => $asgn->id,
                'from_evaluator'     => $asgn->evaluator_name ?: 'QA Evaluator',
                'to_evaluator'       => '-',
                'previous_evaluator' => $asgn->evaluator_name ?: 'QA Evaluator',
                'new_evaluator'      => '-',
                'reason'             => 'Ditarik oleh Supervisor (Bulk Tarik Tiket)',
                'reassigned_by'      => $spvName,
                'created_at'         => now(),
            ]);
        }

        foreach ($affectedPairsByPeriod as $pCode => $pairs) {
            if ($releaseUncompletedLock) {
                SamplingTargetEngineService::unlockCsoSlots($pCode, null, null, null, true, $pairs);
            } else {
                SamplingTargetEngineService::syncActuals($pCode);
            }
        }

        return response()->json([
            'success' => true,
            'sticky_preserved' => !$releaseUncompletedLock,
            'message' => "Sebanyak {$count} tiket antrean berhasil ditarik (status CANCELLED)."
                . ($releaseUncompletedLock ? ' Slot Target CSO non-COMPLETED dibuka kembali ke 0.' : ' Slot Target 1/2 CSO tetap melekat (tidak di-reset ke 0).'),
            'deleted_count' => $count,
        ]);
    }

    /**
     * Recall / Rollback sampling tickets for a period with specific modes.
     * POST /api/sampling/bucket/recall
     */
    public function recallTickets(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);
        $periodCode = $request->input('period', now()->format('Y-m'));
        $mode = $request->input('mode', 'assigned_only'); // 'assigned_only', 'all_sampling', 'wipe_imported_data'
        $evaluator = $request->input('evaluator');
        $channel = $request->input('channel');
        $releaseUncompletedLock = $request->boolean('release_uncompleted_lock', false);

        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        if (!$period) {
            $period = \App\Services\Sampling\SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        }

        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();

        try {
            $query = SamplingAssignment::where('sampling_period_id', $period->id);

            if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
                $query->where('evaluator_name', $evaluator);
            }

            if ($channel && $channel !== 'all') {
                $chLower = strtolower(str_replace(['_', '-'], ' ', trim((string)$channel)));
                if (in_array($chLower, ['email', 'email inbound', 'emailinbound'])) {
                    $query->whereIn('channel', ['Email', 'Email Inbound']);
                } elseif (in_array($chLower, ['email outbound', 'email outbond', 'emailoutbound', 'outbound reguler', 'outbond reguler'])) {
                    $query->whereIn('channel', ['Email Outbound', 'Email Outbond']);
                } elseif (in_array($chLower, ['outbound call', 'outbond call', 'outboundcall', 'outbound', 'outbond'])) {
                    $query->whereIn('channel', ['Outbound Call', 'Outbond Call', 'Outbound']);
                } elseif (in_array($chLower, ['back office', 'backoffice', 'eskalasi bo', 'eskalasi_bo', 'ketepatan eskalasi bo', 'bo'])) {
                    $query->whereIn('channel', ['Back Office', 'BackOffice', 'Ketepatan Eskalasi BO']);
                } elseif (in_array($chLower, ['digilive', 'live chat', 'livechat', 'chat'])) {
                    $query->whereIn('channel', ['Digilive', 'Live Chat', 'LiveChat', 'Chat']);
                } elseif (in_array($chLower, ['socmed', 'sosmed', 'social media'])) {
                    $query->whereIn('channel', ['Socmed', 'Sosmed', 'Social Media']);
                } else {
                    $query->where(function ($q) use ($channel) {
                        $q->where('channel', $channel)->orWhere('channel', 'like', "%{$channel}%");
                    });
                }
            }

            $deletedCount = 0;
            $pulledPairs = [];
            $collectPair = function ($asgn) use (&$pulledPairs) {
                if ($asgn && $asgn->agent_id && $asgn->evaluator_name) {
                    $pulledPairs[] = [
                        'evaluator_name' => $asgn->evaluator_name,
                        'agent_id'       => (int)$asgn->agent_id,
                        'half'           => SamplingTargetEngineService::getHalfPeriodKey(
                            \Carbon\Carbon::parse($asgn->assigned_at ?: $asgn->created_at ?: now())
                        ),
                    ];
                }
            };

            if ($mode === 'assigned_only') {
                // Hanya tarik tiket yang belum dinilai (status ASSIGNED, IN_PROGRESS, PENDING)
                // Perlindungan Histori QA & Anti Double-Ticket:
                // Jangan hard-delete assignment dan jangan hapus SamplingReassignmentLog.
                // Update status menjadi CANCELLED agar tiket ditarik dari antrean kerja QA namun riwayat penugasan tetap ada.
                $query->whereIn('status', ['ASSIGNED', 'IN_PROGRESS', 'PENDING']);
                $targetAssignments = (clone $query)->get();
                $deletedCount = $targetAssignments->count();
                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';

                foreach ($targetAssignments as $asgn) {
                    $collectPair($asgn);
                    $asgn->update([
                        'status' => 'CANCELLED',
                        'notes'  => trim(($asgn->notes ? $asgn->notes . ' • ' : '') . "Ditarik oleh Supervisor pada {$nowStr}"),
                    ]);
                    SamplingReassignmentLog::create([
                        'assignment_id'      => $asgn->id,
                        'from_evaluator'     => $asgn->evaluator_name ?: 'QA Evaluator',
                        'to_evaluator'       => '-',
                        'previous_evaluator' => $asgn->evaluator_name ?: 'QA Evaluator',
                        'new_evaluator'      => '-',
                        'reason'             => 'Ditarik oleh Supervisor (Tarik Tiket Belum Dinilai)',
                        'reassigned_by'      => $spvName,
                        'created_at'         => now(),
                    ]);
                }
                $msg = "Sebanyak {$deletedCount} tiket yang belum dinilai berhasil ditarik (status CANCELLED). Histori penilaian QA (COMPLETED) & log audit tetap utuh dan aman.";
            } elseif ($mode === 'all_sampling') {
                // Tarik seluruh antrean tiket yang BELUM dinilai pada periode ini
                // Strict Safety Guard: Tiket COMPLETED (sudah dinilai QA) TIDAK BOLEH DIHAPUS agar histori pengerjaan & rules tidak rusak!
                $query->whereNotIn('status', ['COMPLETED', 'CANCELLED']);
                $targetAssignments = (clone $query)->get();
                $deletedCount = $targetAssignments->count();
                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';

                foreach ($targetAssignments as $asgn) {
                    $collectPair($asgn);
                    $asgn->update([
                        'status' => 'CANCELLED',
                        'notes'  => trim(($asgn->notes ? $asgn->notes . ' • ' : '') . "Ditarik oleh Supervisor pada {$nowStr}"),
                    ]);
                    SamplingReassignmentLog::create([
                        'assignment_id'      => $asgn->id,
                        'from_evaluator'     => $asgn->evaluator_name ?: 'QA Evaluator',
                        'to_evaluator'       => '-',
                        'previous_evaluator' => $asgn->evaluator_name ?: 'QA Evaluator',
                        'new_evaluator'      => '-',
                        'reason'             => 'Ditarik oleh Supervisor (Tarik Seluruh Antrean Belum Selesai)',
                        'reassigned_by'      => $spvName,
                        'created_at'         => now(),
                    ]);
                }
                $msg = "Seluruh antrean tiket sampling belum selesai dinilai ({$deletedCount} tiket) pada periode {$periodCode} berhasil ditarik (status CANCELLED). Seluruh histori pengerjaan QA (COMPLETED) & log audit tetap utuh dan terlindungi.";
            } elseif ($mode === 'stale_only') {
                // Tarik HANYA tiket yang belum dinilai dan tanggal transaksinya terbukti terpaut lampau
                // atau layanan tiketnya tidak sesuai dengan Master NAKER agen
                $today = now();
                $maxPast = ($today->dayOfWeek === \Carbon\Carbon::MONDAY) ? 4 : 3;
                $cutoffDate = $today->copy()->subDays($maxPast)->startOfDay();

                $nakerCaches = \App\Services\Sampling\NakerVerificationService::loadNakerCaches();
                $candidateAssignments = (clone $query)->whereIn('status', ['ASSIGNED', 'PENDING'])
                    ->with(['agent', 'assessment'])
                    ->get();

                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';
                $deletedCount = 0;

                foreach ($candidateAssignments as $caRow) {
                    $isStale = false;
                    if ($caRow->assessment && $caRow->assessment->transaction_at) {
                        $isStale = \Carbon\Carbon::parse($caRow->assessment->transaction_at)->lt($cutoffDate);
                    }
                    $candCheck = $caRow->assessment ?: $caRow;
                    [$isValidNaker] = \App\Services\Sampling\AutoDistributionEngineService::validateCandidateAgainstMasterNaker($candCheck, $nakerCaches);

                    if ($isStale || !$isValidNaker) {
                        $collectPair($caRow);
                        $caRow->update([
                            'status' => 'CANCELLED',
                            'notes'  => trim(($caRow->notes ? $caRow->notes . ' • ' : '') . "Ditarik (terpaut lampau / tidak sesuai NAKER) pada {$nowStr}"),
                        ]);
                        SamplingReassignmentLog::create([
                            'assignment_id'      => $caRow->id,
                            'from_evaluator'     => $caRow->evaluator_name ?: 'QA Evaluator',
                            'to_evaluator'       => '-',
                            'previous_evaluator' => $caRow->evaluator_name ?: 'QA Evaluator',
                            'new_evaluator'      => '-',
                            'reason'             => 'Ditarik oleh Supervisor (Tiket Lampau / Tidak Sesuai NAKER)',
                            'reassigned_by'      => $spvName,
                            'created_at'         => now(),
                        ]);
                        $deletedCount++;
                    }
                }
                $msg = "Sebanyak {$deletedCount} tiket terpaut lampau / tidak sesuai data Master NAKER berhasil ditarik (status CANCELLED).";
            } elseif ($mode === 'mismatched_only' || $mode === 'invalid_naker') {
                // Tarik HANYA tiket yang belum dinilai dan layanan tiketnya tidak sesuai dengan Master NAKER agen
                $nakerCaches = \App\Services\Sampling\NakerVerificationService::loadNakerCaches();
                $candidateAssignments = (clone $query)->whereIn('status', ['ASSIGNED', 'PENDING'])
                    ->with(['agent', 'assessment'])
                    ->get();

                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';
                $deletedCount = 0;

                foreach ($candidateAssignments as $caRow) {
                    $candCheck = $caRow->assessment ?: $caRow;
                    [$isValidNaker] = \App\Services\Sampling\AutoDistributionEngineService::validateCandidateAgainstMasterNaker($candCheck, $nakerCaches);
                    if (!$isValidNaker) {
                        $collectPair($caRow);
                        $caRow->update([
                            'status' => 'CANCELLED',
                            'notes'  => trim(($caRow->notes ? $caRow->notes . ' • ' : '') . "Ditarik (layanan tidak sesuai NAKER) pada {$nowStr}"),
                        ]);
                        SamplingReassignmentLog::create([
                            'assignment_id'      => $caRow->id,
                            'from_evaluator'     => $caRow->evaluator_name ?: 'QA Evaluator',
                            'to_evaluator'       => '-',
                            'previous_evaluator' => $caRow->evaluator_name ?: 'QA Evaluator',
                            'new_evaluator'      => '-',
                            'reason'             => 'Ditarik oleh Supervisor (Layanan Tidak Sesuai NAKER)',
                            'reassigned_by'      => $spvName,
                            'created_at'         => now(),
                        ]);
                        $deletedCount++;
                    }
                }
                $msg = "Sebanyak {$deletedCount} tiket yang tidak sesuai data layanan Master NAKER berhasil ditarik (status CANCELLED).";
            } elseif ($mode === 'wipe_imported_data') {
                // Tarik antrean tiket yang belum dinilai (COMPLETED dilindungi secara mutlak)
                $query->whereNotIn('status', ['COMPLETED', 'CANCELLED']);
                $targetAssignments = (clone $query)->get();
                $deletedCount = $targetAssignments->count();
                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';

                foreach ($targetAssignments as $asgn) {
                    $collectPair($asgn);
                    $asgn->update([
                        'status' => 'CANCELLED',
                        'notes'  => trim(($asgn->notes ? $asgn->notes . ' • ' : '') . "Ditarik (Wipe Pool Periode) pada {$nowStr}"),
                    ]);
                }

                // Dapatkan ID assessment yang SUDAH memiliki penilaian / score atau berstatus COMPLETED
                // Assessment ini adalah aset histori resmi QA dan TIDAK BOLEH DIHAPUS!
                $completedAsmIds = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->where('status', 'COMPLETED')
                    ->whereNotNull('assessment_id')
                    ->pluck('assessment_id')
                    ->toArray();

                $scoredAsmIds = \App\Models\CaAssessmentScore::pluck('assessment_id')->toArray();
                $protectedAsmIds = array_unique(array_filter(array_merge($completedAsmIds, $scoredAsmIds)));

                // Wipe HANYA raw CRM assessments yang BELUM pernah dinilai QA
                $matchingAsmIds = \App\Models\CaAssessment::where('source', 'CRM_RAW')
                    ->where(function ($q) use ($periodCode) {
                        $q->where('transaction_at', 'like', $periodCode . '%')
                          ->orWhere('measurement_at', 'like', $periodCode . '%')
                          ->orWhere('imported_at', 'like', $periodCode . '%')
                          ->orWhere('created_at', 'like', $periodCode . '%')
                          ->orWhere('source_file', 'like', "%{$periodCode}%");
                    })
                    ->pluck('id')
                    ->all();

                $asmIds = array_values(array_diff($matchingAsmIds, $protectedAsmIds));
                foreach (array_chunk($asmIds, 500) as $idChunk) {
                    \App\Models\CaAssessment::whereIn('id', $idChunk)->delete();
                }

                // Update SipImport & ImportBatch for this period to rolled_back
                try {
                    \App\Models\SipImport::where('import_type', 'CRM_RAW')->where(function($q) use ($periodCode) {
                        $q->where('file_name', 'like', "%{$periodCode}%")
                          ->orWhereDate('created_at', now()->toDateString());
                    })->update(['status' => 'rolled_back']);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('SipImport rollback status update note: ' . $e->getMessage());
                }

                try {
                    \App\Models\ImportBatch::where(function($q) use ($periodCode) {
                        $q->where('original_filename', 'like', "%{$periodCode}%")
                          ->orWhereDate('created_at', now()->toDateString());
                    })->update(['status' => 'rolled_back']);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('ImportBatch rollback status update note: ' . $e->getMessage());
                }

                $protectedCount = count($protectedAsmIds);
                $msg = "Antrean tiket belum dinilai ({$deletedCount} tiket) dan pool cadangan mentah berhasil dibersihkan. Seluruh histori penilaian QA ({$protectedCount} tiket COMPLETED) tetap aman dan terjaga utuh.";
            }

            if ($releaseUncompletedLock && !empty($pulledPairs)) {
                \App\Services\Sampling\SamplingTargetEngineService::unlockCsoSlots($periodCode, null, null, null, true, $pulledPairs);
                $msg .= ' Slot CSO yang belum selesai dinilai dibuka kembali ke 0 (COMPLETED tetap melekat).';
            } else {
                \App\Services\Sampling\SamplingTargetEngineService::syncActuals($periodCode);
                $msg .= ' Slot Target 1/2 CSO yang sudah terisi tetap melekat (tidak ter-reset ke 0).';
            }
            \App\Services\Sampling\AutoDistributionEngineService::releaseCancelledBadRatingLinks($period->id);

            \App\Services\NotificationService::triggerSync('sampling_data_recalled', [
                'period'           => $periodCode,
                'mode'             => $mode,
                'deleted_count'    => $deletedCount,
                'sticky_preserved' => !$releaseUncompletedLock,
            ]);

            return response()->json([
                'success' => true,
                'message' => $msg,
                'deleted_count' => $deletedCount,
                'sticky_preserved' => !$releaseUncompletedLock,
                'mode' => $mode,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('recallTickets error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal menarik data antrean: ' . $e->getMessage(),
            ], 500);
        } finally {
            \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * Clear all active uncompleted sampling assignments for a period without deleting historical audit trails.
     * POST /api/sampling/bucket/clear
     */
    public function clearBucket(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->input('period', now()->format('Y-m'));
        $releaseUncompletedLock = $request->boolean('release_uncompleted_lock', false);
        $period = SamplingPeriod::where('period_code', $periodCode)->first();

        if (!$period) {
            $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        }

        $now = now();
        $formattedDate = $now->format('d M Y H:i');

        $pulledPairs = [];
        if ($releaseUncompletedLock) {
            $affected = SamplingAssignment::where('sampling_period_id', $period->id)
                ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                ->get(['evaluator_name', 'agent_id', 'assigned_at', 'created_at']);
            foreach ($affected as $a) {
                if ($a->agent_id && $a->evaluator_name) {
                    $pulledPairs[] = [
                        'evaluator_name' => $a->evaluator_name,
                        'agent_id'       => (int)$a->agent_id,
                        'half'           => SamplingTargetEngineService::getHalfPeriodKey(
                            \Carbon\Carbon::parse($a->assigned_at ?: $a->created_at ?: $now)
                        ),
                    ];
                }
            }
        }

        // Cancel all active uncompleted assignments (preserve COMPLETED and retain in history)
        $count = SamplingAssignment::where('sampling_period_id', $period->id)
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->update([
                'status'       => 'CANCELLED',
                'notes'        => \Illuminate\Support\Facades\DB::raw("CONCAT(COALESCE(notes, ''), ' | Dikosongkan oleh Supervisor ({$formattedDate})')"),
                'abandoned_at' => $now,
                'updated_at'   => $now,
            ]);

        // Sync actuals & target engine while keeping sticky locks unless explicitly released
        if ($releaseUncompletedLock && !empty($pulledPairs)) {
            SamplingTargetEngineService::unlockCsoSlots($periodCode, null, null, null, true, $pulledPairs);
        } else {
            SamplingTargetEngineService::syncActuals($periodCode);
        }
        \App\Services\Sampling\AutoDistributionEngineService::releaseCancelledBadRatingLinks($period->id);

        \App\Services\NotificationService::triggerSync('sampling_data_recalled', [
            'period'           => $periodCode,
            'mode'             => 'clear_bucket',
            'cleared_count'    => $count,
            'sticky_preserved' => !$releaseUncompletedLock,
        ]);

        return response()->json([
            'success' => true,
            'sticky_preserved' => !$releaseUncompletedLock,
            'message' => "Seluruh antrean aktif sampling periode {$periodCode} ({$count} tiket) berhasil dikosongkan dan diarsipkan ke histori."
                . ($releaseUncompletedLock ? ' Slot CSO belum dinilai dibuka kembali ke 0.' : ' Slot Target 1/2 CSO tetap melekat (tidak di-reset ke 0).'),
            'cleared_count' => $count,
            'deleted_count' => $count,
        ]);
    }

    /**
     * Reopen an assessment ticket (QA Evaluator or Supervisor action).
     * POST /api/sampling/ticket/{id}/reopen
     */
    public function reopenTicket(Request $request, $id)
    {
        if ($err = $this->assertAssignmentOwnedOrSupervisor($request, (int)$id)) {
            return $err;
        }
        $reason = $request->input('reason', 'Reopen pengerjaan tiket oleh QA/SPV');
        try {
            $assignment = \App\Services\Sampling\SamplingWorkflowService::reopenAssessment((int)$id, $reason);
            return response()->json([
                'success' => true,
                'message' => "Tiket #{$assignment->ticket_id} berhasil di-reopen dan siap dinilai kembali.",
                'data' => $assignment,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal me-reopen tiket: ' . $e->getMessage(),
            ], 422);
        }
    }


    /**
     * Get list of import batches for rollback / recall.
     * GET /api/sampling/import-batches
     */
    public function importBatches(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $sipBatches = \App\Models\SipImport::with(['user', 'service'])
            ->where('import_type', 'CRM_RAW')
            ->orderBy('id', 'desc')
            ->take(30)
            ->get()
            ->map(function ($s) {
                return [
                    'id' => $s->id,
                    'batch_id' => $s->id,
                    'file_name' => $s->file_name ?: "Batch-{$s->id}",
                    'channel' => $s->service ? $s->service->name : 'Inbound',
                    'total_rows' => (int)$s->total_rows,
                    'success_rows' => (int)$s->success_rows,
                    'failed_rows' => (int)$s->failed_rows,
                    'status' => $s->status ?: 'completed',
                    'created_at' => $s->created_at ? $s->created_at->format('Y-m-d H:i:s') : null,
                    'uploader_name' => $s->user ? $s->user->name : 'Supervisor',
                    'assessment_count' => (int)$s->success_rows,
                ];
            });

        $batches = \App\Models\ImportBatch::with(['uploader', 'profile', 'rows'])
            ->orderBy('id', 'desc')
            ->take(30)
            ->get()
            ->map(function ($b) {
                $ticketIds = [];
                foreach ($b->rows as $row) {
                    $raw = $row->raw_data;
                    if (is_array($raw)) {
                        $tid = $raw['idtiket'] ?? $raw['id_tiket'] ?? $raw['ticket_id'] ?? $raw['ID Tiket'] ?? $raw['ID_TIKET'] ?? null;
                        if ($tid) $ticketIds[] = (string)$tid;
                    }
                }
                $assessmentCount = !empty($ticketIds) 
                    ? \App\Models\CaAssessment::where('source', 'CRM_RAW')->whereIn('ticket_id', $ticketIds)->count()
                    : $b->success_rows;

                return [
                    'id' => $b->id,
                    'batch_id' => $b->id,
                    'file_name' => $b->original_filename ?: "Batch-{$b->id}",
                    'channel' => $b->profile ? $b->profile->channel : 'Inbound',
                    'total_rows' => $b->total_rows,
                    'success_rows' => $b->success_rows,
                    'failed_rows' => $b->failed_rows,
                    'status' => $b->status,
                    'created_at' => $b->created_at ? $b->created_at->format('Y-m-d H:i:s') : null,
                    'uploader_name' => $b->uploader ? $b->uploader->name : 'Supervisor',
                    'assessment_count' => $assessmentCount,
                ];
            });

        $merged = $sipBatches->concat($batches)->sortByDesc('created_at')->values();

        return response()->json([
            'success' => true,
            'data' => $merged,
        ]);
    }

    /**
     * Rollback a specific import batch & its distributed tickets.
     * POST /api/sampling/batches/{batchId}/rollback
     */
    public function rollbackBatch(Request $request, int $batchId)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $batch = \App\Models\ImportBatch::with('rows')->findOrFail($batchId);
        $fileName = $batch->original_filename ?: "Batch-{$batchId}";
        $releaseUncompletedLock = $request->boolean('release_uncompleted_lock', false);
        $pulledPairsByPeriod = [];

        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();

        try {
            // Extract ticket IDs from rows
            $ticketIds = [];
            foreach ($batch->rows as $row) {
                $raw = $row->raw_data;
                if (is_array($raw)) {
                    $tid = $raw['idtiket'] ?? $raw['id_tiket'] ?? $raw['ticket_id'] ?? $raw['ID Tiket'] ?? $raw['ID_TIKET'] ?? null;
                    if ($tid) $ticketIds[] = (string)$tid;
                }
            }

            $deletedAssignments = 0;

            if (!empty($ticketIds)) {
                $assessments = \App\Models\CaAssessment::whereIn('ticket_id', $ticketIds)->get();
                $asmIds = $assessments->pluck('id')->toArray();

                // Hanya tarik assignment yang BELUM selesai dinilai (COMPLETED tetap terlindungi)
                $assignQuery = SamplingAssignment::with('period')->whereNotIn('status', ['COMPLETED'])
                    ->where(function ($q) use ($asmIds, $ticketIds) {
                        if (!empty($asmIds)) $q->whereIn('assessment_id', $asmIds);
                        $q->orWhereIn('ticket_id', $ticketIds);
                    });
                $targetAssignments = $assignQuery->get();
                $deletedAssignments = $targetAssignments->count();
                $nowStr = now()->format('Y-m-d H:i:s');
                $spvName = auth()->user()?->name ?? 'Supervisor';

                foreach ($targetAssignments as $asgn) {
                    $pCode = $asgn->period?->period_code ?: ($request->input('period') ?: now()->format('Y-m'));
                    if ($asgn->agent_id && $asgn->evaluator_name) {
                        $pulledPairsByPeriod[$pCode][] = [
                            'evaluator_name' => $asgn->evaluator_name,
                            'agent_id'       => (int)$asgn->agent_id,
                            'half'           => SamplingTargetEngineService::getHalfPeriodKey(
                                \Carbon\Carbon::parse($asgn->assigned_at ?: $asgn->created_at ?: now())
                            ),
                        ];
                    }

                    $asgn->update([
                        'status' => 'CANCELLED',
                        'notes'  => trim(($asgn->notes ? $asgn->notes . ' • ' : '') . "Ditarik (Rollback Batch #{$batchId}) pada {$nowStr}"),
                    ]);
                    SamplingReassignmentLog::create([
                        'assignment_id'      => $asgn->id,
                        'from_evaluator'     => $asgn->evaluator_name ?: 'QA Evaluator',
                        'to_evaluator'       => '-',
                        'previous_evaluator' => $asgn->evaluator_name ?: 'QA Evaluator',
                        'new_evaluator'      => '-',
                        'reason'             => "Ditarik oleh Supervisor (Rollback Batch #{$batchId})",
                        'reassigned_by'      => $spvName,
                        'created_at'         => now(),
                    ]);
                }

                // Dapatkan ID assessment yang sudah dinilai / COMPLETED
                $completedAsmIds = SamplingAssignment::where('status', 'COMPLETED')
                    ->whereNotNull('assessment_id')
                    ->pluck('assessment_id')
                    ->toArray();
                $scoredAsmIds = \App\Models\CaAssessmentScore::pluck('assessment_id')->toArray();
                $protectedAsmIds = array_unique(array_filter(array_merge($completedAsmIds, $scoredAsmIds)));

                $deletableAsmIds = array_diff($asmIds, $protectedAsmIds);
                if (!empty($deletableAsmIds)) {
                    \App\Models\CaAssessment::whereIn('id', $deletableAsmIds)->delete();
                }
            }

            // Delete import rows & batch record
            \App\Models\ImportRow::where('import_batch_id', $batchId)->delete();
            $batch->delete();

            if (empty($pulledPairsByPeriod)) {
                $fallbackP = $request->input('period') ?: now()->format('Y-m');
                \App\Services\Sampling\SamplingTargetEngineService::syncActuals($fallbackP);
            } else {
                foreach ($pulledPairsByPeriod as $pCode => $pairs) {
                    if ($releaseUncompletedLock) {
                        \App\Services\Sampling\SamplingTargetEngineService::unlockCsoSlots($pCode, null, null, null, true, $pairs);
                    } else {
                        \App\Services\Sampling\SamplingTargetEngineService::syncActuals($pCode);
                    }
                }
            }

            \App\Services\NotificationService::triggerSync('sampling_data_recalled', [
                'batch_id'            => $batchId,
                'deleted_assignments' => $deletedAssignments,
                'sticky_preserved'    => !$releaseUncompletedLock,
            ]);

            return response()->json([
                'success' => true,
                'sticky_preserved' => !$releaseUncompletedLock,
                'message' => "Berkas import \"{$fileName}\" dan penugasan terkait ({$deletedAssignments} tiket) berhasil di-rollback."
                    . ($releaseUncompletedLock ? ' Slot CSO belum dinilai dibuka kembali ke 0.' : ' Slot Target 1/2 CSO tetap melekat.'),
                'deleted_assignments' => $deletedAssignments,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('rollbackBatch error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal me-rollback berkas: ' . $e->getMessage(),
            ], 500);
        } finally {
            \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * Reset and clear all assessment & sampling data.
     * POST /api/sampling/reset-all
     */
    public function resetAllData(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        // NOTE (Point 9 Safeguard): real_monitorings TIDAK PERNAH di-reset / dihapus melalui fungsi reset sampling ini.
        $forceWipeLocks = $request->boolean('force_wipe_target_locks', false);

        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        if ($forceWipeLocks) {
            SamplingReassignmentLog::truncate();
            SamplingAssignment::truncate();
            \App\Models\SamplingTargetCso::query()->update([
                'actual_sampling'    => 0,
                'target_1_slot'      => 0,
                'target_1_actual'    => 0,
                'target_1_locked'    => false,
                'target_1_locked_at' => null,
                'target_2_slot'      => 0,
                'target_2_actual'    => 0,
                'target_2_locked'    => false,
                'target_2_locked_at' => null,
            ]);
            if ($request->input('wipe_assessments', false)) {
                \App\Models\CaAssessment::truncate();
                \App\Models\CaAssessmentScore::truncate();
            }
            $msg = "Data sampling, antrian kerja, & kunci Target CSO berhasil di-reset total.";
        } else {
            // Safe operational reset: CANCEL uncompleted assignments while keeping COMPLETED & Target 1/2 sticky locks intact!
            SamplingAssignment::whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                ->update([
                    'status'     => 'CANCELLED',
                    'notes'      => \Illuminate\Support\Facades\DB::raw("CONCAT(COALESCE(notes, ''), ' | Reset Antrean oleh Supervisor')"),
                    'updated_at' => now(),
                ]);
            foreach (SamplingPeriod::pluck('period_code') as $pc) {
                SamplingTargetEngineService::syncActuals($pc);
            }
            $msg = "Antrean belum selesai berhasil di-reset. Histori COMPLETED & slot Target 1/2 CSO tetap melekat (tidak ter-reset ke 0).";
        }
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();

        return response()->json([
            'success' => true,
            'sticky_preserved' => !$forceWipeLocks,
            'message' => $msg,
        ]);
    }

    /**
     * Get real-time QA handling & auto-distribution monitoring for Supervisor.
     * GET /api/sampling/monitoring/qa-handling?period=2026-08
     */
    public function monitoringQaHandling(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        // Sync actuals so target records are updated
        SamplingTargetEngineService::syncActuals($periodCode);

        // Dynamic QA list strictly from registered quality_assurance users
        $qaUsersList = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->pluck('name')
            ->toArray();

        // If no QA users exist in users table, purge any old orphan targets / attendances
        if (empty($qaUsersList)) {
            SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->delete();
            SamplingQaAttendance::where('sampling_period_id', $period->id)
                ->delete();
            $allQaNames = collect([]);
        } else {
            SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->whereNotIn('evaluator_name', $qaUsersList)
                ->delete();
            SamplingQaAttendance::where('sampling_period_id', $period->id)
                ->whereNotIn('evaluator_name', $qaUsersList)
                ->delete();
            $allQaNames = collect($qaUsersList);
        }

        // 1. Get QA Targets for this period
        $qaTargets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->get()
            ->keyBy('evaluator_name');

        // 2. Fetch all assignments for this period with relationships
        $allAssignments = SamplingAssignment::with(['agent', 'service'])
            ->where('sampling_period_id', $period->id)
            ->get();

        // 2b. Fetch attendance roster for today / this period
        $todayDateStr = now()->format('Y-m-d');
        $allAttendances = \App\Models\SamplingQaAttendance::where('sampling_period_id', $period->id)->get();

        $assignmentsByQa = $allAssignments->groupBy(function($item) {
            return strtoupper(trim(str_replace('.', ' ', $item->evaluator_name)));
        });

        // 2c. Fetch QA Users for real-time online/offline presence tracking
        $qaUsers = \App\Models\User::where('role', 'quality_assurance')->get();
        $usersByQaName = $qaUsers->keyBy(function($u) {
            return strtoupper(trim(str_replace('.', ' ', $u->name)));
        });

        $evaluatorList = [];
        $totalDistributed = $allAssignments->count();
        $totalCompleted = 0;
        $totalInProgress = 0;
        $totalAssigned = 0;
        $totalSkipped = 0;
        $totalAbandoned = 0;
        $activeEvaluatingQas = 0;
        $activeDutyQasCount = 0;
        $onlineQasCount = 0;

        foreach ($allQaNames as $qaName) {
            $normalizedName = strtoupper(trim(str_replace('.', ' ', $qaName)));
            $qaAssignments = $assignmentsByQa->get($normalizedName, collect());

            // If not found by normalized name, try finding with like or dot
            if ($qaAssignments->isEmpty()) {
                $qaAssignments = $allAssignments->filter(function($item) use ($qaName, $normalizedName) {
                    $eval = strtoupper(trim(str_replace('.', ' ', $item->evaluator_name)));
                    return $eval === $normalizedName || str_contains($eval, $normalizedName);
                });
            }

            $targetObj = $qaTargets->get($qaName);
            $defaultTargetPerQa = (int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? SamplingTargetEngineService::DEFAULT_TARGET_PER_QA));
            if ($defaultTargetPerQa <= 0) $defaultTargetPerQa = SamplingTargetEngineService::DEFAULT_TARGET_PER_QA;
            $targetQuota = $targetObj ? $targetObj->target_total : $defaultTargetPerQa;
            if ($targetQuota <= 0) $targetQuota = $defaultTargetPerQa;

            $completed = $qaAssignments->where('status', 'COMPLETED');
            $inProgress = $qaAssignments->where('status', 'IN_PROGRESS');
            $assigned = $qaAssignments->where('status', 'ASSIGNED');
            $skipped = $qaAssignments->where('status', 'SKIPPED');
            $abandoned = $qaAssignments->where('status', 'ABANDONED');
            $reassigned = $qaAssignments->where('status', 'REASSIGNED');

            $completedCount = $completed->count();
            $inProgressCount = $inProgress->count();
            $assignedCount = $assigned->count();
            $skippedCount = $skipped->count();
            $abandonedCount = $abandoned->count();
            $reassignedCount = $reassigned->count();
            $totalBucket = $qaAssignments->count();

            // Daily & Backlog Metrics for QA
            $today = now()->startOfDay();
            $evalTodayAssigned = $qaAssignments->filter(fn($a) => $a->assigned_at && $a->assigned_at->isToday())->count();
            $evalTodayCompleted = $completed->filter(fn($a) => $a->completed_at && $a->completed_at->isToday())->count();
            $evalBacklog = $qaAssignments->filter(fn($a) => $a->assigned_at && $a->assigned_at->lt($today) && !in_array($a->status, ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED']))->count();
            $evalDailyTarget = array_sum($period->daily_service_composition ?: ($period->daily_category_composition ?: AutoDistributionEngineService::DAILY_SERVICE_TARGETS)) ?: AutoDistributionEngineService::DAILY_TOTAL_PER_QA;

            $totalCompleted += $completedCount;
            $totalInProgress += $inProgressCount;
            $totalAssigned += $assignedCount;
            $totalSkipped += $skippedCount;
            $totalAbandoned += $abandonedCount;
            if ($inProgressCount > 0) {
                $activeEvaluatingQas++;
            }

            $avgScore = $completed->whereNotNull('score_ca')->avg('score_ca');
            $avgScore = $avgScore !== null ? round((float)$avgScore, 1) : ($targetObj ? (float)$targetObj->avg_score : null);

            $fcrCount = $completed->filter(fn($c) => strtoupper($c->fcr ?? '') === 'YA')->count();
            $fcrPct = $completedCount > 0 ? round(($fcrCount / $completedCount) * 100, 1) : null;

            $achievementPct = $targetQuota > 0 ? round(($completedCount / $targetQuota) * 100, 1) : 0.0;
            $abandonRatePct = $totalBucket > 0 ? round(($abandonedCount / $totalBucket) * 100, 1) : 0.0;

            // Determine status
            $currentStatus = 'IDLE';
            $statusLabel = 'Menunggu Antrean';
            if ($inProgressCount > 0) {
                $currentStatus = 'SEDANG_MENILAI';
                $statusLabel = 'Sedang Menilai';
            } elseif ($completedCount >= $targetQuota && $targetQuota > 0) {
                $currentStatus = 'SELESAI_KUOTA';
                $statusLabel = 'Kuota Tercapai';
            } elseif ($assignedCount > 0) {
                $currentStatus = 'ANTREAN_SIAP';
                $statusLabel = 'Antrean Siap';
            }

            // Extract active tickets currently being handled
            $activeTickets = $inProgress->map(function ($item) {
                $rawAgentName = $item->agent ? $item->agent->name : 'CSO Agent';
                $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
                $baku = \App\Services\Sampling\AutoDistributionEngineService::resolveBakuTicketInfo($item->assessment ?: $item);
                return [
                    'id' => $item->id,
                    'ticket_id' => $baku['canonical_id'] ?: $item->ticket_id,
                    'baku_type' => $baku['baku_type'],
                    'baku_label' => $baku['baku_label'],
                    'agent_name' => $cleanAgentName,
                    'agent_nik' => $item->agent ? $item->agent->nik : '-',
                    'channel' => $item->channel ?: ($item->service ? $item->service->name : 'Inbound'),
                    'category_name' => $item->category_name ?: 'REGULER',
                    'assignment_type' => $item->assignment_type,
                    'started_at' => $item->updated_at ? $item->updated_at->format('Y-m-d H:i:s') : null,
                    'time_display' => $item->updated_at ? $item->updated_at->format('H:i') : null,
                ];
            })->values();

            // Extract last completed ticket
            $lastCompleted = $completed->sortByDesc('completed_at')->first();
            $lastCompletedData = null;
            if ($lastCompleted) {
                $rawAgentName = $lastCompleted->agent ? $lastCompleted->agent->name : 'CSO Agent';
                $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
                $lastBaku = \App\Services\Sampling\AutoDistributionEngineService::resolveBakuTicketInfo($lastCompleted->assessment ?: $lastCompleted);
                $lastCompletedData = [
                    'id' => $lastCompleted->id,
                    'ticket_id' => $lastBaku['canonical_id'] ?: $lastCompleted->ticket_id,
                    'baku_type' => $lastBaku['baku_type'],
                    'baku_label' => $lastBaku['baku_label'],
                    'agent_name' => $cleanAgentName,
                    'channel' => $lastCompleted->channel ?: 'Inbound',
                    'score_ca' => $lastCompleted->score_ca,
                    'fcr' => $lastCompleted->fcr,
                    'completed_at' => $lastCompleted->completed_at ? $lastCompleted->completed_at->format('H:i:s') : ($lastCompleted->updated_at ? $lastCompleted->updated_at->format('H:i') : null),
                ];
            }

            // Attendance & Duty Status for today
            $qaAtts = $allAttendances->filter(function($a) use ($qaName, $normalizedName) {
                $eval = strtoupper(trim(str_replace('.', ' ', $a->evaluator_name)));
                return $eval === $normalizedName || str_contains($eval, $normalizedName) || str_contains($normalizedName, $eval);
            });
            $todayAtt = $qaAtts->first(function($a) use ($todayDateStr) {
                return Carbon::parse($a->work_date)->format('Y-m-d') === $todayDateStr;
            });
            $isOnDuty = $todayAtt ? ((bool)$todayAtt->is_ready && $todayAtt->status === \App\Services\Sampling\SamplingQaAttendanceService::STATUS_ON_DUTY && !empty($todayAtt->ready_at)) : false;
            $dutyStatus = $todayAtt ? (($todayAtt->status === 'ON_DUTY' && empty($todayAtt->ready_at)) ? 'STANDBY' : $todayAtt->status) : 'STANDBY';
            $workDaysCount = $qaAtts->where('status', 'ON_DUTY')->where('is_ready', true)->whereNotNull('ready_at')->count();
            $offDaysCount = max(0, $qaAtts->count() - $workDaysCount);

            if ($isOnDuty) {
                $activeDutyQasCount++;
            }

            $dutyStatusLabel = match ($dutyStatus) {
                'ON_DUTY'   => 'On Duty',
                'STANDBY'   => 'Standby',
                'END_SHIFT' => 'End Shift',
                'OFF_DAY'   => 'Off Day (Libur)',
                'LEAVE'     => 'Cuti / Izin',
                'SICK'      => 'Sakit',
                'TRAINING'  => 'Training',
                default     => 'Standby',
            };

            // Online / Offline presence status
            $matchedUser = $usersByQaName->get($normalizedName);
            if (!$matchedUser) {
                $matchedUser = $qaUsers->first(function($u) use ($normalizedName) {
                    $un = strtoupper(trim(str_replace('.', ' ', $u->name)));
                    return $un === $normalizedName || str_contains($un, $normalizedName) || str_contains($normalizedName, $un);
                });
            }
            $isOnline = $matchedUser ? $matchedUser->is_online : false;
            $lastSeenAt = $matchedUser && $matchedUser->last_seen_at ? $matchedUser->last_seen_at->toIso8601String() : null;
            $lastSeenText = $matchedUser ? $matchedUser->last_seen_text : 'Offline';

            if ($isOnline) {
                $onlineQasCount++;
            }

            $evaluatorList[] = [
                'evaluator_name' => $qaName,
                'user_id' => $matchedUser ? $matchedUser->id : null,
                'target_quota' => $targetQuota,
                'daily_target' => $evalDailyTarget,
                'today_assigned' => $evalTodayAssigned,
                'today_completed' => $evalTodayCompleted,
                'today_achievement_pct' => $evalDailyTarget > 0 ? round(($evalTodayCompleted / $evalDailyTarget) * 100, 1) : 0.0,
                'backlog_count' => $evalBacklog,
                'total_bucket' => $totalBucket,
                'mandatory_count' => $qaAssignments->where('assignment_type', 'MANDATORY')->count(),
                'additional_count' => $qaAssignments->where('assignment_type', 'ADDITIONAL')->count(),
                'completed_count' => $completedCount,
                'in_progress_count' => $inProgressCount,
                'assigned_count' => $assignedCount,
                'skipped_count' => $skippedCount,
                'abandoned_count' => $abandonedCount,
                'abandon_rate_pct' => $abandonRatePct,
                'reassigned_count' => $reassignedCount,
                'achievement_pct' => $achievementPct,
                'avg_score' => $avgScore,
                'fcr_pct' => $fcrPct,
                'is_on_duty' => $isOnDuty,
                'duty_status' => $dutyStatus,
                'duty_status_label' => $dutyStatusLabel,
                'is_online' => $isOnline,
                'last_seen_at' => $lastSeenAt,
                'last_seen_text' => $lastSeenText,
                'work_days_count' => $workDaysCount,
                'off_days_count' => $offDaysCount,
                'current_status' => $currentStatus,
                'status_label' => $statusLabel,
                'active_tickets' => $activeTickets,
                'active_ticket_primary' => $activeTickets->first(),
                'last_completed' => $lastCompletedData,
            ];
        }

        $defaultTargetPerQa = (int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? SamplingTargetEngineService::DEFAULT_TARGET_PER_QA));
        if ($defaultTargetPerQa <= 0) $defaultTargetPerQa = SamplingTargetEngineService::DEFAULT_TARGET_PER_QA;
        $totalSiteTarget = count($evaluatorList) * $defaultTargetPerQa;
        $teamAchievement = $totalSiteTarget > 0 ? round(($totalCompleted / $totalSiteTarget) * 100, 1) : 0.0;
        $teamCompletedAssignments = $allAssignments->where('status', 'COMPLETED')->whereNotNull('score_ca');
        $teamAvgScore = $teamCompletedAssignments->count() > 0 
            ? round((float)$teamCompletedAssignments->avg('score_ca'), 1) 
            : 0.0;

        $totalTodayAssigned = $allAssignments->filter(fn($a) => $a->assigned_at && $a->assigned_at->isToday())->count();
        $totalTodayCompleted = $allAssignments->filter(fn($a) => $a->completed_at && $a->completed_at->isToday() && $a->status === 'COMPLETED')->count();
        $totalBacklog = $allAssignments->filter(fn($a) => $a->assigned_at && $a->assigned_at->lt(now()->startOfDay()) && !in_array($a->status, ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED']))->count();
        $dailySvc = $period->daily_service_composition ?: AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        if (AutoDistributionEngineService::isDefaultOrLegacyServicePreset($dailySvc)) {
            $dailySvc = AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        } else {
            $dailySvc = AutoDistributionEngineService::normalizeServiceTargetsMap($dailySvc);
        }
        $dailyComp = $period->daily_category_composition ?: AutoDistributionEngineService::DAILY_CATEGORY_TARGETS;
        $singleDailyTarget = array_sum($dailySvc) ?: (array_sum($dailyComp) ?: AutoDistributionEngineService::DAILY_TOTAL_PER_QA);
        $totalDailyTarget = count($evaluatorList) * $singleDailyTarget;

        // Skipped tickets list
        $skippedAssignments = $allAssignments->where('status', 'SKIPPED');
        $skippedTickets = $skippedAssignments->map(function($sa) {
            $rawAgentName = $sa->agent ? $sa->agent->name : ($sa->assessment?->agent_name ?: 'CSO Agent');
            $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
            $skippedTime = $sa->completed_at ?: $sa->updated_at;

            return [
                'id' => $sa->id,
                'ticket_id' => $sa->ticket_id,
                'evaluator_name' => $sa->evaluator_name,
                'agent_name' => $cleanAgentName,
                'agent_nik' => $sa->agent ? $sa->agent->nik : '-',
                'agent_site' => is_object($sa->agent?->site) ? ($sa->agent->site->name ?? $sa->agent->site->code ?? 'Semarang') : (is_string($sa->agent?->site) ? $sa->agent->site : 'Semarang'),
                'channel' => $sa->channel ?: ($sa->service ? $sa->service->name : 'Inbound'),
                'category_name' => $sa->category_name ?: '-',
                'skip_reason' => $sa->skip_reason ?: ($sa->notes ?: 'Recording Kosong / Silent Call'),
                'notes' => $sa->notes,
                'skipped_at' => $skippedTime ? $skippedTime->format('Y-m-d H:i:s') : null,
                'skipped_time_display' => $skippedTime ? $skippedTime->format('d M Y, H:i') : '-',
            ];
        })->values();

        // Abandoned tickets list (> 7 Hari SLA timeout atau ditinggalkan)
        $abandonedAssignments = $allAssignments->where('status', 'ABANDONED');
        $abandonedTickets = $abandonedAssignments->map(function($sa) {
            $rawAgentName = $sa->agent ? $sa->agent->name : ($sa->assessment?->agent_name ?: 'CSO Agent');
            $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
            $abandonedTime = $sa->abandoned_at ?: $sa->updated_at;
            $assignedAt = $sa->assigned_at;
            $daysElapsed = $assignedAt ? max(7, (int)now()->diffInDays($assignedAt, false)) : 7;

            return [
                'id' => $sa->id,
                'ticket_id' => $sa->ticket_id,
                'evaluator_name' => $sa->evaluator_name,
                'agent_name' => $cleanAgentName,
                'agent_nik' => $sa->agent ? $sa->agent->nik : '-',
                'agent_site' => is_object($sa->agent?->site) ? ($sa->agent->site->name ?? $sa->agent->site->code ?? 'Semarang') : (is_string($sa->agent?->site) ? $sa->agent->site : 'Semarang'),
                'channel' => $sa->channel ?: ($sa->service ? $sa->service->name : 'Inbound'),
                'category_name' => $sa->category_name ?: 'GANGGUAN',
                'assignment_type' => $sa->assignment_type,
                'skip_reason' => $sa->skip_reason ?: 'Otomatis Abandoned: Melewati batas waktu pengerjaan 7 hari',
                'notes' => $sa->notes,
                'assigned_at' => $assignedAt ? $assignedAt->format('Y-m-d H:i:s') : null,
                'assigned_date_formatted' => $assignedAt ? $assignedAt->format('d/m/Y') : '-',
                'abandoned_at' => $abandonedTime ? $abandonedTime->format('Y-m-d H:i:s') : null,
                'abandoned_time_display' => $abandonedTime ? $abandonedTime->format('d M Y, H:i') : '-',
                'days_unhandled' => $daysElapsed,
                'can_reopen' => true,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'summary' => [
                'total_qa_evaluators' => count($evaluatorList),
                'active_duty_qas_count' => $activeDutyQasCount,
                'online_qas_count' => $onlineQasCount,
                'active_evaluating_qas' => $activeEvaluatingQas,
                'idle_qas' => count($evaluatorList) - $activeDutyQasCount,
                'total_distributed_tickets' => $totalDistributed,
                'total_completed_tickets' => $totalCompleted,
                'total_in_progress_tickets' => $totalInProgress,
                'total_assigned_tickets' => $totalAssigned,
                'total_skipped_tickets' => $totalSkipped,
                'total_abandoned_tickets' => $totalAbandoned,
                'abandon_rate_pct' => $totalDistributed > 0 ? round(($totalAbandoned / $totalDistributed) * 100, 1) : 0.0,
                'total_site_target' => $totalSiteTarget ?: (count($evaluatorList) * $defaultTargetPerQa),
                'site_achievement_pct' => $teamAchievement,
                'team_avg_score' => $teamAvgScore,
                'daily_target' => $totalDailyTarget,
                'single_daily_target' => $singleDailyTarget,
                'daily_composition' => $dailyComp,
                'today_assigned' => $totalTodayAssigned,
                'today_completed' => $totalTodayCompleted,
                'today_achievement_pct' => $totalDailyTarget > 0 ? round(($totalTodayCompleted / $totalDailyTarget) * 100, 1) : 0.0,
                'backlog_count' => $totalBacklog,
            ],
            'evaluators' => $evaluatorList,
            'skipped_tickets' => $skippedTickets,
            'abandoned_tickets' => $abandonedTickets,
        ]);
    }

    /**
     * Get QA performance audit & tracking by date / week (Segment 2-C/2-D Audit).
     * GET /api/sampling/monitoring/audit-performance?period=2026-08
     */
    public function auditQaPerformance(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        SamplingTargetEngineService::syncActuals($periodCode);

        // Dynamic QA list strictly from registered quality_assurance users
        $qaUsersList = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->pluck('name')
            ->toArray();

        // If no QA users exist in users table, purge any old orphan targets / attendances
        if (empty($qaUsersList)) {
            SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->delete();
            SamplingQaAttendance::where('sampling_period_id', $period->id)
                ->delete();
            $allQaNames = collect([]);
        } else {
            SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->whereNotIn('evaluator_name', $qaUsersList)
                ->delete();
            SamplingQaAttendance::where('sampling_period_id', $period->id)
                ->whereNotIn('evaluator_name', $qaUsersList)
                ->delete();
            $allQaNames = collect($qaUsersList);
        }

        // 1. Get all QA Targets for this period
        $qaTargets = SamplingTarget::where('sampling_period_id', $period->id)
            ->where('type', 'QA')
            ->get()
            ->keyBy('evaluator_name');

        // 2. Fetch all assignments with relations
        $allAssignments = SamplingAssignment::with(['agent', 'service'])
            ->where('sampling_period_id', $period->id)
            ->get();

        // 2b. Fetch attendances for work day tracking
        $allAttendances = \App\Models\SamplingQaAttendance::where('sampling_period_id', $period->id)->get();
        $todayDateStr = now()->format('Y-m-d');

        // 2c. Fetch QA Users for online presence
        $qaUsers = \App\Models\User::where('role', 'quality_assurance')->get();
        $usersByQaName = $qaUsers->keyBy(function($u) {
            return strtoupper(trim(str_replace('.', ' ', $u->name)));
        });

        $assignmentsByQa = $allAssignments->groupBy(function($item) {
            return strtoupper(trim(str_replace('.', ' ', $item->evaluator_name)));
        });

        // 3. Define Weeks of the Month (e.g. August 2026: 31 days)
        $parts = explode('-', $periodCode);
        $year = (int)($parts[0] ?? 2026);
        $month = (int)($parts[1] ?? 8);
        $daysInMonth = (int)date('t', mktime(0, 0, 0, $month, 1, $year));

        $weeksDefinition = [
            'W1' => ['label' => 'Minggu 1 (Tgl 1-7)', 'start' => 1, 'end' => 7],
            'W2' => ['label' => 'Minggu 2 (Tgl 8-14)', 'start' => 8, 'end' => 14],
            'W3' => ['label' => 'Minggu 3 (Tgl 15-21)', 'start' => 15, 'end' => 21],
            'W4' => ['label' => 'Minggu 4 (Tgl 22-28)', 'start' => 22, 'end' => 28],
            'W5' => ['label' => "Minggu 5 (Tgl 29-{$daysInMonth})", 'start' => 29, 'end' => $daysInMonth],
        ];

        // 4. Stalled / Abandoned Threshold (e.g. > 30 minutes in IN_PROGRESS)
        $now = now();
        $totalStalledCount = 0;
        $qasWithStalledCount = 0;
        $totalStagnantDaysCount = 0;

        $qaAuditCards = [];
        $weeklyMatrix = [];

        // Pre-build daily dates list
        $allDates = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $allDates[] = $dateStr;
        }

        foreach ($allQaNames as $qaName) {
            $normalizedName = strtoupper(trim(str_replace('.', ' ', $qaName)));
            $qaAssignments = $assignmentsByQa->get($normalizedName, collect());

            if ($qaAssignments->isEmpty()) {
                $qaAssignments = $allAssignments->filter(function($item) use ($normalizedName) {
                    $eval = strtoupper(trim(str_replace('.', ' ', $item->evaluator_name)));
                    return $eval === $normalizedName || str_contains($eval, $normalizedName);
                });
            }

            $targetObj = $qaTargets->get($qaName);
            $defaultTargetPerQa = (int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? SamplingTargetEngineService::DEFAULT_TARGET_PER_QA));
            $defaultTargetPerQa = max(SamplingTargetEngineService::MIN_MONTHLY_TARGET_PER_QA, $defaultTargetPerQa);
            $targetQuota = $targetObj ? (int)$targetObj->target_total : $defaultTargetPerQa;
            $targetQuota = max(SamplingTargetEngineService::MIN_MONTHLY_TARGET_PER_QA, $targetQuota);
            $weeklyTargetIdeal = round($targetQuota / 4, 1);

            $completed = $qaAssignments->where('status', 'COMPLETED');
            $inProgress = $qaAssignments->where('status', 'IN_PROGRESS');
            $assigned = $qaAssignments->where('status', 'ASSIGNED');
            $skipped = $qaAssignments->where('status', 'SKIPPED');
            $abandoned = $qaAssignments->where('status', 'ABANDONED');

            // 4a. Detect Stalled / Abandoned Tickets
            $stalledTickets = [];
            foreach ($inProgress as $ip) {
                $startTime = $ip->started_at ?: $ip->updated_at;
                $diffMinutes = $startTime ? $startTime->diffInMinutes($now) : 0;
                $diffHours = $startTime ? round($diffMinutes / 60, 1) : 0;
                
                // If in_progress for > 30 minutes, or started on earlier date, consider stalled
                $isStalled = ($diffMinutes >= 30) || ($startTime && $startTime->format('Y-m-d') < $now->format('Y-m-d'));
                
                $rawAgentName = $ip->agent ? $ip->agent->name : 'CSO Agent';
                $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);

                $durationText = '';
                if ($diffMinutes < 60) {
                    $durationText = "{$diffMinutes} menit";
                } elseif ($diffHours < 24) {
                    $durationText = "{$diffHours} jam";
                } else {
                    $days = floor($diffMinutes / 1440);
                    $remHours = floor(($diffMinutes % 1440) / 60);
                    $durationText = "{$days} hari {$remHours} jam";
                }

                $severity = 'WARNING'; // 30-120 mins
                if ($diffMinutes > 120 || ($startTime && $startTime->format('Y-m-d') < $now->format('Y-m-d'))) {
                    $severity = 'CRITICAL'; // > 2 hours or previous day
                }

                $ticketInfo = [
                    'id' => $ip->id,
                    'ticket_id' => $ip->ticket_id,
                    'agent_name' => $cleanAgentName,
                    'agent_nik' => $ip->agent ? $ip->agent->nik : '-',
                    'channel' => $ip->channel ?: ($ip->service ? $ip->service->name : 'Inbound'),
                    'started_at' => $startTime ? $startTime->format('Y-m-d H:i:s') : null,
                    'started_time_display' => $startTime ? $startTime->format('d M H:i') : '-',
                    'stalled_minutes' => $diffMinutes,
                    'duration_text' => $durationText,
                    'is_stalled' => $isStalled,
                    'severity' => $severity,
                ];

                if ($isStalled) {
                    $stalledTickets[] = $ticketInfo;
                }
            }

            if (!empty($stalledTickets)) {
                $qasWithStalledCount++;
                $totalStalledCount += count($stalledTickets);
            }

            // 4b. Weekly Breakdown Calculation (W1 - W5)
            $weeklyProgress = [];
            foreach ($weeksDefinition as $wKey => $wDef) {
                $wCompleted = $completed->filter(function($c) use ($wDef, $year, $month) {
                    $date = $c->completed_at ?: $c->updated_at;
                    if (!$date) return false;
                    $d = (int)$date->format('j');
                    $m = (int)$date->format('n');
                    $y = (int)$date->format('Y');
                    return ($y === $year && $m === $month && $d >= $wDef['start'] && $d <= $wDef['end']);
                })->count();

                $weeklyProgress[$wKey] = [
                    'week' => $wKey,
                    'label' => $wDef['label'],
                    'target' => $wKey === 'W5' ? round($targetQuota * 0.1, 1) : $weeklyTargetIdeal,
                    'completed' => $wCompleted,
                    'status' => $wCompleted >= $weeklyTargetIdeal ? 'ON_TRACK' : ($wCompleted > 0 ? 'IN_PROGRESS' : 'PENDING'),
                ];
            }

            // 4c. Daily Breakdown Calculation
            $dailyActivity = [];
            $stagnantDates = [];
            $activeDaysCount = 0;

            foreach ($allDates as $dateStr) {
                $dayCompleted = $completed->filter(function($c) use ($dateStr) {
                    $date = $c->completed_at ?: $c->updated_at;
                    return $date && $date->format('Y-m-d') === $dateStr;
                })->count();

                $dailyActivity[$dateStr] = $dayCompleted;

                // Check if stagnant: date is in the past (before today), QA had pending tickets, but 0 completed
                $isPastDate = $dateStr <= $now->format('Y-m-d');
                if ($isPastDate && $dayCompleted === 0 && $qaAssignments->count() > 0 && $completed->count() < $targetQuota) {
                    // Check if it's a weekday (Monday-Friday)
                    $dayOfWeek = date('N', strtotime($dateStr));
                    if ($dayOfWeek <= 5) {
                        $stagnantDates[] = $dateStr;
                    }
                }

                if ($dayCompleted > 0) {
                    $activeDaysCount++;
                }
            }

            $stagnantDaysCount = count($stagnantDates);
            $totalStagnantDaysCount += $stagnantDaysCount;

            // 4d. Discipline & Audit Score Calculation (0 - 100%)
            $abandonedCount = $abandoned->count();
            $penalty = (count($stalledTickets) * 15) + ($abandonedCount * 10) + (min(5, $stagnantDaysCount) * 5);
            if ($completed->count() === 0 && $assigned->count() > 0 && $now->day > 10) {
                $penalty += 20;
            }
            $auditScore = max(10, min(100, 100 - $penalty));

            $disciplineStatus = 'DISIPLIN_TINGGI';
            $disciplineLabel = 'Disiplin Tinggi';
            if (!empty($stalledTickets) || $abandonedCount > 0 || $auditScore < 70) {
                $disciplineStatus = 'SERING_MENINGGALKAN_PEKERJAAN';
                $disciplineLabel = 'Sering Meninggalkan Pekerjaan';
            } elseif ($auditScore < 85 || $stagnantDaysCount > 2) {
                $disciplineStatus = 'PERLU_PERHATIAN';
                $disciplineLabel = 'Perlu Perhatian';
            }

            // Attendance & Duty Status
            $qaAtts = $allAttendances->filter(function($a) use ($qaName, $normalizedName) {
                $eval = strtoupper(trim(str_replace('.', ' ', $a->evaluator_name)));
                return $eval === $normalizedName || str_contains($eval, $normalizedName) || str_contains($normalizedName, $eval);
            });
            $todayAtt = $qaAtts->first(function($a) use ($todayDateStr) {
                return Carbon::parse($a->work_date)->format('Y-m-d') === $todayDateStr;
            });
            $isOnDuty = $todayAtt ? ((bool)$todayAtt->is_ready && $todayAtt->status === \App\Services\Sampling\SamplingQaAttendanceService::STATUS_ON_DUTY && !empty($todayAtt->ready_at)) : false;
            $dutyStatus = $todayAtt ? (($todayAtt->status === 'ON_DUTY' && empty($todayAtt->ready_at)) ? 'STANDBY' : $todayAtt->status) : 'STANDBY';
            $workDaysCount = $qaAtts->where('status', 'ON_DUTY')->where('is_ready', true)->whereNotNull('ready_at')->count();
            $offDaysCount = max(0, $qaAtts->count() - $workDaysCount);

            $dutyStatusLabel = match ($dutyStatus) {
                'ON_DUTY'   => 'On Duty',
                'STANDBY'   => 'Standby',
                'END_SHIFT' => 'End Shift',
                'OFF_DAY'   => 'Off Day (Libur)',
                'LEAVE'     => 'Cuti / Izin',
                'SICK'      => 'Sakit',
                'TRAINING'  => 'Training',
                default     => 'Standby',
            };

            // Online status lookup
            $matchedUser = $usersByQaName->get($normalizedName);
            if (!$matchedUser) {
                $matchedUser = $qaUsers->first(function($u) use ($normalizedName) {
                    $un = strtoupper(trim(str_replace('.', ' ', $u->name)));
                    return $un === $normalizedName || str_contains($un, $normalizedName) || str_contains($normalizedName, $un);
                });
            }
            $isOnline = $matchedUser ? $matchedUser->is_online : false;
            $lastSeenAt = $matchedUser && $matchedUser->last_seen_at ? $matchedUser->last_seen_at->toIso8601String() : null;
            $lastSeenText = $matchedUser ? $matchedUser->last_seen_text : 'Offline';

            $qaCard = [
                'evaluator_name' => $qaName,
                'user_id' => $matchedUser ? $matchedUser->id : null,
                'target_quota' => $targetQuota,
                'total_bucket' => $qaAssignments->count(),
                'completed_count' => $completed->count(),
                'in_progress_count' => $inProgress->count(),
                'assigned_count' => $assigned->count(),
                'skipped_count' => $skipped->count(),
                'abandoned_count' => $abandonedCount,
                'achievement_pct' => $targetQuota > 0 ? round(($completed->count() / $targetQuota) * 100, 1) : 0,
                'avg_score' => $completed->whereNotNull('score_ca')->avg('score_ca') ? round((float)$completed->whereNotNull('score_ca')->avg('score_ca'), 1) : 0,
                'audit_score' => $auditScore,
                'discipline_status' => $disciplineStatus,
                'discipline_label' => $disciplineLabel,
                'is_on_duty' => $isOnDuty,
                'duty_status' => $dutyStatus,
                'duty_status_label' => $dutyStatusLabel,
                'is_online' => $isOnline,
                'last_seen_at' => $lastSeenAt,
                'last_seen_text' => $lastSeenText,
                'work_days_count' => $workDaysCount,
                'off_days_count' => $offDaysCount,
                'stalled_tickets_count' => count($stalledTickets),
                'stalled_tickets' => $stalledTickets,
                'stagnant_days_count' => $stagnantDaysCount,
                'stagnant_dates' => array_slice($stagnantDates, -7),
                'active_days_count' => $activeDaysCount,
                'weekly_progress' => $weeklyProgress,
                'daily_activity' => $dailyActivity,
            ];

            $qaAuditCards[] = $qaCard;

            // Add to weekly matrix
            $weeklyMatrix[] = [
                'evaluator_name' => $qaName,
                'target_quota' => $targetQuota,
                'completed_total' => $completed->count(),
                'achievement_pct' => $qaCard['achievement_pct'],
                'audit_score' => $auditScore,
                'discipline_status' => $disciplineStatus,
                'discipline_label' => $disciplineLabel,
                'is_on_duty' => $isOnDuty,
                'duty_status' => $dutyStatus,
                'duty_status_label' => $dutyStatusLabel,
                'work_days_count' => $workDaysCount,
                'off_days_count' => $offDaysCount,
                'stalled_count' => count($stalledTickets),
                'abandoned_count' => $abandonedCount,
                'w1' => $weeklyProgress['W1']['completed'],
                'w2' => $weeklyProgress['W2']['completed'],
                'w3' => $weeklyProgress['W3']['completed'],
                'w4' => $weeklyProgress['W4']['completed'],
                'w5' => $weeklyProgress['W5']['completed'],
            ];
        }

        // Team rollup
        $teamAuditScore = count($qaAuditCards) > 0 ? round(collect($qaAuditCards)->avg('audit_score'), 1) : 100;

        // Extract Skipped Tickets for Supervisor Audit
        $skippedAssignments = $allAssignments->where('status', 'SKIPPED');
        $skippedTickets = $skippedAssignments->map(function($sa) {
            $rawAgentName = $sa->agent ? $sa->agent->name : ($sa->assessment?->agent_name ?: 'CSO Agent');
            $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
            $skippedTime = $sa->completed_at ?: $sa->updated_at;

            return [
                'id' => $sa->id,
                'ticket_id' => $sa->ticket_id,
                'evaluator_name' => $sa->evaluator_name,
                'agent_name' => $cleanAgentName,
                'agent_nik' => $sa->agent ? $sa->agent->nik : '-',
                'agent_site' => is_object($sa->agent?->site) ? ($sa->agent->site->name ?? $sa->agent->site->code ?? 'Semarang') : (is_string($sa->agent?->site) ? $sa->agent->site : 'Semarang'),
                'channel' => $sa->channel ?: ($sa->service ? $sa->service->name : 'Inbound'),
                'category_name' => $sa->category_name ?: '-',
                'skip_reason' => $sa->skip_reason ?: ($sa->notes ?: 'Recording Kosong / Silent Call'),
                'notes' => $sa->notes,
                'skipped_at' => $skippedTime ? $skippedTime->format('Y-m-d H:i:s') : null,
                'skipped_time_display' => $skippedTime ? $skippedTime->format('d M Y, H:i') : '-',
            ];
        })->values();

        // Extract Abandoned Tickets for Supervisor Audit
        $abandonedAssignments = $allAssignments->where('status', 'ABANDONED');
        $abandonedTickets = $abandonedAssignments->map(function($sa) {
            $rawAgentName = $sa->agent ? $sa->agent->name : ($sa->assessment?->agent_name ?: 'CSO Agent');
            $cleanAgentName = \App\Services\Sampling\NakerVerificationService::cleanCsoName($rawAgentName);
            $abandonedTime = $sa->abandoned_at ?: $sa->updated_at;
            $assignedAt = $sa->assigned_at;
            $daysElapsed = $assignedAt ? max(7, (int)now()->diffInDays($assignedAt, false)) : 7;

            return [
                'id' => $sa->id,
                'ticket_id' => $sa->ticket_id,
                'evaluator_name' => $sa->evaluator_name,
                'agent_name' => $cleanAgentName,
                'agent_nik' => $sa->agent ? $sa->agent->nik : '-',
                'agent_site' => is_object($sa->agent?->site) ? ($sa->agent->site->name ?? $sa->agent->site->code ?? 'Semarang') : (is_string($sa->agent?->site) ? $sa->agent->site : 'Semarang'),
                'channel' => $sa->channel ?: ($sa->service ? $sa->service->name : 'Inbound'),
                'category_name' => $sa->category_name ?: 'GANGGUAN',
                'assignment_type' => $sa->assignment_type,
                'skip_reason' => $sa->skip_reason ?: 'Otomatis Abandoned: Melewati batas waktu pengerjaan 7 hari',
                'notes' => $sa->notes,
                'assigned_at' => $assignedAt ? $assignedAt->format('Y-m-d H:i:s') : null,
                'assigned_date_formatted' => $assignedAt ? $assignedAt->format('d/m/Y') : '-',
                'abandoned_at' => $abandonedTime ? $abandonedTime->format('Y-m-d H:i:s') : null,
                'abandoned_time_display' => $abandonedTime ? $abandonedTime->format('d M Y, H:i') : '-',
                'days_unhandled' => $daysElapsed,
                'can_reopen' => true,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'days_in_month' => $daysInMonth,
            'summary' => [
                'total_qa_evaluators' => count($qaAuditCards),
                'total_stalled_tickets' => $totalStalledCount,
                'total_skipped_tickets' => $skippedTickets->count(),
                'total_abandoned_tickets' => $abandonedTickets->count(),
                'qas_with_stalled_tickets' => $qasWithStalledCount,
                'total_stagnant_days' => $totalStagnantDaysCount,
                'team_audit_score' => $teamAuditScore,
                'weeks_definition' => $weeksDefinition,
            ],
            'evaluators' => $qaAuditCards,
            'weekly_matrix' => $weeklyMatrix,
            'dates_list' => $allDates,
            'skipped_tickets' => $skippedTickets,
            'abandoned_tickets' => $abandonedTickets,
        ]);
    }

    /**
     * Simulate ticket abandonment due to SLA timeout (> 7 days unhandled).
     * POST /api/sampling/simulate/expire-stale
     */
    public function simulateExpireStale(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);
        $periodCode = $request->input('period', now()->format('Y-m'));
        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        if (!$period) {
            $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        }

        // If force_simulate is true, mock older assigned_at dates for active uncompleted tickets
        if ($request->input('force_simulate', true)) {
            $daysAgo = (int)$request->input('days_ago', 8);
            $limit = (int)$request->input('limit', 20);
            $evaluator = $request->input('evaluator');

            $mockQuery = SamplingAssignment::where('sampling_period_id', $period->id)
                ->whereIn('status', ['ASSIGNED', 'IN_PROGRESS', 'PENDING']);

            if (!$isBlindToQa && $evaluator && $evaluator !== 'all') {
                $mockQuery->where('evaluator_name', $evaluator);
            }

            $mockIds = $mockQuery->limit($limit)->pluck('id');
            if ($mockIds->isNotEmpty()) {
                $pastDate = now()->subDays($daysAgo);
                SamplingAssignment::whereIn('id', $mockIds)->update([
                    'assigned_at' => $pastDate,
                    'valid_until' => $pastDate->copy()->addDays(7)->endOfDay(),
                ]);
            }
        }

        $expiredCount = AutoDistributionEngineService::autoExpireStaleAssignments($period->id);
        SamplingTargetEngineService::syncActuals($periodCode);

        \App\Services\NotificationService::send([
            'title'       => "Audit SLA: {$expiredCount} Tiket Abandoned (> 7 Hari)",
            'message'     => "Sistem mendeteksi {$expiredCount} tiket tidak di-handle lebih dari 7 hari dan otomatis dialihkan ke status ABANDONED.",
            'type'        => 'sampling',
            'action_url'  => '/auto-distribution?tab=audit_abandoned',
            'target_role' => 'supervisor',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Simulasi SLA 7 Hari berhasil dijalankan. Sebanyak {$expiredCount} tiket kadaluwarsa telah beralih status ke ABANDONED dan tercatat di histori serta monitoring supervisor.",
            'expired_count' => $expiredCount,
        ]);
    }

    /**
     * Get QA work readiness & attendance roster for a period / date (Rule 2).
     * GET /api/sampling/roster?period=2026-09&date=2026-09-12
     */
    public function getQaRoster(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $period = $request->query('period', now()->format('Y-m'));
        $date = $request->query('date', now()->format('Y-m-d'));

        $data = \App\Services\Sampling\SamplingQaAttendanceService::getPeriodRoster($period, $date);

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * Toggle or update single QA readiness / duty status for a date.
     * POST /api/sampling/roster/readiness
     */
    public function setQaReadiness(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'evaluator_name'     => 'required|string',
            'date'               => 'required|date_format:Y-m-d',
            'status'             => 'nullable|string',
            'is_ready'           => 'nullable|boolean',
            'shift'              => 'nullable|string',
            'notes'              => 'nullable|string',
            'period'             => 'nullable|string',
            'auto_pull_tickets'  => 'nullable|boolean',
        ]);

        $period = $request->input('period', now()->format('Y-m'));
        $evaluatorName = $request->input('evaluator_name');
        $dateStr = $request->input('date');
        $status = $request->input('status', 'ON_DUTY');
        $isReady = $request->input('is_ready');
        $shift = $request->input('shift', 'Normal');
        $notes = $request->input('notes');
        $autoPullTickets = $request->has('auto_pull_tickets') ? (bool)$request->input('auto_pull_tickets') : true;

        $result = \App\Services\Sampling\SamplingQaAttendanceService::setQaReadiness(
            $period,
            $evaluatorName,
            $dateStr,
            $status,
            $isReady,
            $shift,
            $notes,
            $autoPullTickets
        );

        return response()->json($result);
    }

    /**
     * Execute Shift Cutoff Sweep for a date.
     * POST /api/sampling/roster/cutoff-sweep
     */
    public function cutoffSweep(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'period'        => 'nullable|string',
            'date'          => 'required|date_format:Y-m-d',
            'cutoff_status' => 'nullable|string|in:OFF_DAY,LEAVE,SICK,TRAINING',
            'shift'         => 'nullable|string',
            'reason'        => 'nullable|string',
        ]);

        $period = $request->input('period', now()->format('Y-m'));
        $dateStr = $request->input('date');
        $cutoffStatus = $request->input('cutoff_status', 'OFF_DAY');
        $shift = $request->input('shift');
        $reason = $request->input('reason');

        $result = \App\Services\Sampling\SamplingQaAttendanceService::executeCutoffSweep(
            $period,
            $dateStr,
            $cutoffStatus,
            $shift,
            $reason
        );

        return response()->json($result);
    }

    /**
     * Bulk update roster for multiple QA / dates.
     * POST /api/sampling/roster/bulk-update
     */
    public function bulkUpdateQaRoster(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $period = $request->input('period', now()->format('Y-m'));
        $entries = (array)$request->input('entries', []);

        $result = \App\Services\Sampling\SamplingQaAttendanceService::bulkUpdateRoster($period, $entries);

        return response()->json($result);
    }

    /**
     * Get QA's own duty status and today's quota details (Rule: QA Menentukan Kerja Sendiri).
     * GET /api/sampling/my-status?evaluator_name=...&period=2026-09&date=2026-09-12
     */
    public function getMyReadiness(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $authUser = $this->resolveAuthenticatedUser($request);
        $evaluatorName = $this->isSupervisorRole($authUser)
            ? $request->query('evaluator_name', $authUser?->name ?: '')
            : ($authUser?->name ?: '');
        $period = $request->query('period', now()->format('Y-m'));
        $dateStr = $request->query('date', now()->format('Y-m-d'));

        if (empty($evaluatorName)) {
            return response()->json([
                'success' => true,
                'data'    => [
                    'evaluator_name' => '',
                    'is_on_duty' => false,
                    'status' => 'OFF_DAY',
                    'shift' => 'Normal',
                    'today_assigned_count' => 0,
                    'today_completed_count' => 0,
                    'remaining_daily_quota' => 0,
                    'is_ready' => false,
                ],
            ]);
        }

        $data = \App\Services\Sampling\SamplingQaAttendanceService::getQaReadiness($period, $evaluatorName, $dateStr);

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * QA Evaluator Self-Service: Activate ON_DUTY / OFF_DAY and pull daily quota.
     * POST /api/sampling/my-readiness
     */
    public function setMyReadiness(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'evaluator_name' => 'nullable|string',
            'status'         => 'required|string|in:ON_DUTY,OFF_DAY,CUTI,LEAVE,SAKIT,SICK,IJIN,TRAINING,STANDBY,END_SHIFT',
            'is_ready'       => 'nullable|boolean',
            'shift'          => 'nullable|string',
            'notes'          => 'nullable|string',
            'period'         => 'nullable|string',
            'date'           => 'nullable|date_format:Y-m-d',
            'pull_tickets'   => 'nullable|boolean',
        ]);

        $authUser = $this->resolveAuthenticatedUser($request);
        $evaluatorName = $this->isSupervisorRole($authUser)
            ? $request->input('evaluator_name', $authUser?->name ?: '')
            : ($authUser?->name ?: '');
        if (empty($evaluatorName)) {
            return response()->json([
                'success' => false,
                'message' => 'Nama evaluator tidak valid atau belum ditentukan.',
            ], 422);
        }
        $period = $request->input('period', now()->format('Y-m'));
        $dateStr = $request->input('date', now()->format('Y-m-d'));
        $status = strtoupper($request->input('status', 'ON_DUTY'));
        if ($status === 'CUTI' || $status === 'IJIN') $status = 'LEAVE';
        if ($status === 'SAKIT') $status = 'SICK';

        $isReady = $request->has('is_ready') ? (bool)$request->input('is_ready') : ($status === 'ON_DUTY');
        $shift = $request->input('shift', 'Normal');
        $notes = $request->input('notes');
        $pullTickets = $request->has('pull_tickets') ? (bool)$request->input('pull_tickets') : true;

        // Update attendance record with integrated JIT Auto-Pull & Safe Release
        $result = \App\Services\Sampling\SamplingQaAttendanceService::setQaReadiness(
            $period,
            $evaluatorName,
            $dateStr,
            $status,
            $isReady,
            $shift,
            $notes,
            $pullTickets
        );

        $pulledCount = $result['pulled_count'] ?? 0;
        $releasedCount = $result['released_count'] ?? 0;

        if ($status === 'ON_DUTY') {
            \App\Services\NotificationService::send([
                'title'       => "QA Bertugas: {$evaluatorName} [ON DUTY - {$shift}]",
                'message'     => "QA {$evaluatorName} mengaktifkan status ON DUTY tanggal {$dateStr} ({$shift})." . ($pulledCount > 0 ? " ({$pulledCount} tiket dialokasikan JIT)." : ""),
                'type'        => 'sampling',
                'action_url'  => '/lembar-sampling-qa',
                'target_role' => 'supervisor',
            ]);
        } elseif ($status === 'END_SHIFT') {
            \App\Services\NotificationService::send([
                'title'       => "QA End Shift: {$evaluatorName} [Selesai Shift]",
                'message'     => "QA {$evaluatorName} telah mengakhiri shift pengerjaan tiket sampling tanggal {$dateStr}." . ($releasedCount > 0 ? " ({$releasedCount} tiket antrean yang belum dikerjakan telah dilepas kembali ke pool)." : ""),
                'type'        => 'sampling',
                'action_url'  => '/lembar-sampling-qa',
                'target_role' => 'supervisor',
            ]);
        } else {
            \App\Services\NotificationService::send([
                'title'       => "QA {$status}: {$evaluatorName}",
                'message'     => "QA {$evaluatorName} beralih ke status {$status} tanggal {$dateStr}." . ($releasedCount > 0 ? " ({$releasedCount} tiket antrean diamankan kembali ke pool)." : ""),
                'type'        => 'sampling',
                'action_url'  => '/lembar-sampling-qa',
                'target_role' => 'supervisor',
            ]);
        }

        // Refresh attendance details with updated ticket count
        $updatedData = \App\Services\Sampling\SamplingQaAttendanceService::getQaReadiness($period, $evaluatorName, $dateStr);

        return response()->json([
            'success'        => true,
            'message'        => $result['message'] ?? ($status === 'ON_DUTY'
                ? "Status Anda sekarang ON DUTY ({$shift})!"
                : ($status === 'END_SHIFT'
                    ? "Shift hari ini telah berhasil diakhiri (End Shift)."
                    : "Status Anda telah diatur ke {$status}.")),
            'status'         => $status,
            'is_on_duty'     => $isReady,
            'shift'          => $shift,
            'pulled_count'   => $pulledCount,
            'released_count' => $releasedCount,
            'data'           => $updatedData,
        ]);
    }

    /**
     * Get Supervisor Daily Import & Distribution Readiness Status.
     * GET /api/sampling/import-readiness-status
     */
    public function getImportReadinessStatus(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $today = now()->format('Y-m-d');
        $periodCode = $request->query('period', now()->format('Y-m'));
        $currentHour = (int)now()->format('H');
        $isBefore7Am = $currentHour < 7;

        $periodModel = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        $dailySvc = $periodModel->daily_service_composition ?: AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        if (AutoDistributionEngineService::isDefaultOrLegacyServicePreset($dailySvc)) {
            $dailySvc = AutoDistributionEngineService::getDefaultServiceTargetsForDate(now());
        } else {
            $dailySvc = AutoDistributionEngineService::normalizeServiceTargetsMap($dailySvc);
        }
        $dailyComp = $periodModel->daily_category_composition ?: AutoDistributionEngineService::DAILY_CATEGORY_TARGETS;
        $dailyTargetPerQa = (int)array_sum($dailySvc) ?: ((int)array_sum($dailyComp) ?: AutoDistributionEngineService::DAILY_TOTAL_PER_QA);

        // 1. Raw CRM Imported Tickets Pool vs Assigned to QA Sampling Buckets (Strictly CRM_RAW source)
        $totalRawImported = CaAssessment::where('source', 'CRM_RAW')->where(function($q) use ($periodCode) {
            $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
              ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
        })->count();

        $latestRawTx = CaAssessment::where('source', 'CRM_RAW')->where(function($q) use ($periodCode) {
            $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
              ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
        })->whereNotNull('transaction_at')->max('transaction_at');

        $latestTxDate = $latestRawTx ? substr((string)$latestRawTx, 0, 10) : null;
        $suggestedDistDate = null;
        if ($latestTxDate) {
            $latestCarbon = \Carbon\Carbon::parse($latestTxDate);
            $suggestedDistDate = ($latestCarbon->dayOfWeek === \Carbon\Carbon::FRIDAY)
                ? $latestCarbon->copy()->addDays(3)->format('Y-m-d')
                : $latestCarbon->copy()->addDay()->format('Y-m-d');
        }

        $totalAssignedPeriod = SamplingAssignment::where('sampling_period_id', $periodModel->id)
            ->whereNotIn('status', ['CANCELLED'])
            ->count();

        $rawBufferRemaining = max(0, $totalRawImported - $totalAssignedPeriod);

        $todayAssignedCount = \App\Models\SamplingAssignment::where('sampling_period_id', $periodModel->id)
            ->whereDate('assigned_at', $today)
            ->where('status', '!=', 'CANCELLED')
            ->count();

        // Count raw records created/imported today specifically if any, or total active raw pool
        $todayRawCreatedCount = CaAssessment::where('source', 'CRM_RAW')->where(function($q) use ($periodCode) {
            $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
              ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
        })->whereDate('created_at', $today)->count();

        $todayImportedCount = $todayRawCreatedCount;
        $importedToday = ($todayRawCreatedCount > 0) || ($totalRawImported > 0 && ($rawBufferRemaining > 0 || $todayAssignedCount > 0));

        $lastImport = \App\Models\SipImport::where('import_type', 'CRM_RAW')->where('status', 'completed')->orderBy('id', 'desc')->first()
            ?? \App\Models\ImportBatch::where('status', 'completed')->where('original_filename', 'LIKE', '%retail%')->orderBy('id', 'desc')->first();

        // 2. Check today's QA roster & readiness
        $roster = \App\Services\Sampling\SamplingQaAttendanceService::getPeriodRoster($periodCode, $today);
        $readyQaNames = $roster['summary']['ready_qa_names'] ?? [];
        $readyCount = count($readyQaNames);

        // 3. Count how many tickets have been assigned to Ready QAs today
        $unassignedReadyQas = [];
        foreach ($readyQaNames as $qaName) {
            $assignedToQa = \App\Models\SamplingAssignment::where('sampling_period_id', $periodModel->id)
                ->whereDate('assigned_at', $today)
                ->where(function($q) use ($qaName) {
                    $clean = str_replace(' ', '.', strtoupper(trim($qaName)));
                    $withSpace = str_replace('.', ' ', strtoupper(trim($qaName)));
                    $q->where('evaluator_name', $qaName)
                      ->orWhere('evaluator_name', $clean)
                      ->orWhere('evaluator_name', $withSpace);
                })
                ->where('status', '!=', 'CANCELLED')
                ->count();
            
            if ($assignedToQa < $dailyTargetPerQa) {
                $unassignedReadyQas[] = [
                    'name'     => $qaName,
                    'assigned' => $assignedToQa,
                    'deficit'  => max(0, $dailyTargetPerQa - $assignedToQa),
                ];
            }
        }

        // 4. Determine status & reminder message for Supervisor
        $reminderLevel = 'info';
        $reminderTitle = '';
        $reminderMessage = '';

        if (!$importedToday || $totalRawImported === 0) {
            $importedToday = false;
            $todayImportedCount = 0;
            $rawBufferRemaining = 0;
            $reminderLevel = $isBefore7Am ? 'urgent' : 'warning';
            $reminderTitle = "Pengingat Tarikan Transaksi CRM";
            if ($isBefore7Am) {
                $reminderMessage = "Upload file transaksi mentah CRM (Excel 62 kolom) sebelum pukul 07:00 WIB untuk auto-distribusi {$readyCount} QA Ready On Duty.";
            } else {
                $reminderMessage = "File transaksi mentah CRM hari ini belum diunggah. Sebanyak " . count($unassignedReadyQas) . " QA On Duty masih menunggu alokasi tiket baru.";
            }
        } else {
            if (empty($unassignedReadyQas)) {
                $reminderLevel = 'success';
                $reminderTitle = "Tarikan Transaksi Hari Ini Siap & Terdistribusi";
                $reminderMessage = "Tarikan data hari ini telah di-upload ({$todayImportedCount} baris). Seluruh QA On Duty ({$readyCount} QA) telah menerima alokasi kuota harian.";
            } else {
                $reminderLevel = 'info';
                $reminderTitle = "Tarikan Transaksi Siap — QA Ready";
                $reminderMessage = "Tarikan data hari ini telah di-upload ({$todayImportedCount} baris). Sebanyak " . count($unassignedReadyQas) . " QA Ready dapat langsung mengambil tiket sampling.";
            }
        }

        $activeQaCountForDaily = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->count();
        $dailyNeededTotal = $readyCount > 0 ? ($readyCount * $dailyTargetPerQa) : ($activeQaCountForDaily * $dailyTargetPerQa);

        return response()->json([
            'success'                => true,
            'date'                   => $today,
            'formatted_date'         => \Carbon\Carbon::parse($today)->locale('id')->isoFormat('dddd, D MMMM Y'),
            'server_time'            => now()->format('H:i:s'),
            'current_hour'           => $currentHour,
            'is_before_7am'          => $isBefore7Am,
            'imported_today'         => $importedToday,
            'today_imported_count'   => $todayImportedCount,
            'daily_target_per_qa'    => $dailyTargetPerQa,
            'daily_needed_total'     => $dailyNeededTotal,
            'daily_composition'      => $dailyComp,
            'daily_service_composition' => $dailySvc,
            'raw_buffer_remaining'   => $rawBufferRemaining,
            'last_import'            => ($importedToday && $lastImport) ? [
                'file_name'    => $lastImport->file_name ?? $lastImport->original_filename ?? 'Batch Import',
                'created_at'   => $lastImport->created_at?->toIso8601String(),
                'success_rows' => $lastImport->success_rows,
                'status'       => $lastImport->status,
            ] : null,
            'ready_qas_count'        => $readyCount,
            'ready_qa_names'         => $readyQaNames,
            'latest_pool_transaction_date' => $latestTxDate,
            'suggested_distribution_date'  => $suggestedDistDate,
            'reminder'               => [
                'level'        => $reminderLevel,
                'title'        => $reminderTitle,
                'message'      => $reminderMessage,
                'action'       => $reminderAction ?? null,
                'action_label' => $reminderActionLabel ?? null,
            ],
        ]);
    }

    /**
     * Upload & Distribusikan Data Bad Rating / Low CSAT
     * POST /api/sampling/upload-badrating
     */
    public function uploadBadRating(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'rows' => 'required|array',
            'period' => 'nullable|string',
            'auto_distribute' => 'nullable|boolean',
        ]);

        $rows = $request->input('rows', []);
        $periodCode = $request->input('period', now()->format('Y-m'));
        $autoDistribute = $request->boolean('auto_distribute', true);

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        // Get active QA evaluators
        $readyQas = SamplingQaAttendanceService::getReadyQaNamesForDate($periodCode, now()->format('Y-m-d'));
        if (empty($readyQas)) {
            $readyQas = \App\Models\User::where('role', 'quality_assurance')
                ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
                ->pluck('name')
                ->toArray();
        }

        $smgSite = \App\Models\Site::where('code', 'SMG')->first();
        $qaIndex = 0;
        $qaCount = count($readyQas);

        // Preload Target 1 / Target 2 slot occupancy (assignments + sticky locks) per QA so Bad Rating avoids repeating sampled CSOs
        $qaLookupBr = SamplingTargetEngineService::buildQaCanonicalLookup($readyQas);
        $stickyBr = SamplingTargetEngineService::getStickyLockedMap($period);
        $brQaHalfOccupied = []; // [ canonQa => [ halfKey => [ agentId => true ] ] ]
        foreach (($stickyBr['per_qa_agents'] ?? []) as $sQa => $halves) {
            $cQa = SamplingTargetEngineService::resolveCanonicalQaName($sQa, $qaLookupBr);
            foreach ($halves as $hk => $agMap) {
                foreach ($agMap as $agId => $locked) {
                    if ($locked) $brQaHalfOccupied[$cQa][$hk][(int)$agId] = true;
                }
            }
        }
        $activeBrAsgns = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->get(['evaluator_name', 'agent_id', 'assigned_at', 'created_at']);
        foreach ($activeBrAsgns as $aba) {
            $cQa = SamplingTargetEngineService::resolveCanonicalQaName($aba->evaluator_name, $qaLookupBr);
            $aHalf = SamplingTargetEngineService::getHalfPeriodKey(\Carbon\Carbon::parse($aba->assigned_at ?: $aba->created_at ?: now()));
            if ($cQa !== '' && $aba->agent_id) {
                $brQaHalfOccupied[$cQa][$aHalf][(int)$aba->agent_id] = true;
            }
        }

        $importedCount = 0;
        $duplicateCount = 0;
        $newBrRecords = [];

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            foreach ($rows as $idx => $r) {
                // Support exact headers from template: User, Agent, Rating, Channel, Advice, Ticket Number, Date
                $ticketId = trim((string)($r['Ticket Number'] ?? $r['ticket_number'] ?? $r['ID Tiket'] ?? $r['ticket_id'] ?? $r['ID TIKET'] ?? $r['No Tiket'] ?? ''));
                if (!$ticketId) {
                    $ticketId = 'BR-' . strtoupper(\Illuminate\Support\Str::random(8));
                }

                $custName = trim((string)($r['User'] ?? $r['user'] ?? $r['Pelanggan'] ?? $r['customer_name'] ?? $r['Nama Pelanggan'] ?? 'Pelanggan'));
                $custPhone = trim((string)($r['No Telepon'] ?? $r['customer_phone'] ?? $r['Telepon'] ?? $r['Kontak'] ?? ''));
                $rawChannel = trim((string)($r['Channel'] ?? $r['channel'] ?? $r['Layanan'] ?? $r['Kanal'] ?? 'Inbound'));
                $channel = AutoDistributionEngineService::resolveChannel($rawChannel);
                $csatRating = isset($r['Rating']) ? (int)$r['Rating'] : (isset($r['rating']) ? (int)$r['rating'] : (isset($r['csat_rating']) ? (int)$r['csat_rating'] : 1));
                $badReason = trim((string)($r['Advice'] ?? $r['advice'] ?? $r['Alasan'] ?? $r['bad_rating_reason'] ?? $r['Alasan Bad Rating'] ?? $r['Keluhan Pelanggan'] ?? ''));
                if (!$badReason) {
                    $badReason = $csatRating <= 2 ? 'Rating Pelanggan Rendah (Low CSAT)' : 'Feedback Pelanggan';
                }

                $agentName = trim((string)($r['Agent'] ?? $r['agent'] ?? $r['agent_name'] ?? $r['Nama Agent'] ?? 'Agent CSO'));
                $agentNik = trim((string)($r['NIK'] ?? $r['nik'] ?? $r['agent_nik'] ?? $r['ID SIP'] ?? ''));
                $rawDate = $r['Date'] ?? $r['date'] ?? $r['Tgl Transaksi'] ?? $r['transaction_at'] ?? now();

                // Safe Date parsing
                $txDate = now();
                if ($rawDate) {
                    try {
                        if ($rawDate instanceof \DateTimeInterface) {
                            $txDate = \Carbon\Carbon::instance($rawDate);
                        } elseif (is_numeric($rawDate)) {
                            $txDate = \Carbon\Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($rawDate));
                        } else {
                            $cleanDateStr = str_replace('/', '-', (string)$rawDate);
                            $txDate = \Carbon\Carbon::parse($cleanDateStr);
                        }
                    } catch (\Throwable $e) {
                        $txDate = now();
                    }
                }

                // Clean agent name for employee lookup (remove SMG prefix if present e.g. "SMG ANOM WIDODO" -> "ANOM WIDODO")
                $cleanSearchName = trim(preg_replace('/^SMG\s+/i', '', $agentName));

                // Look up Master NAKER / Employee for team leader and trainer
                $employee = null;
                if ($agentNik) {
                    $employee = \App\Models\Employee::where('sip_id', $agentNik)->first();
                }
                if (!$employee) {
                    $employee = \App\Models\Employee::where('name', $agentName)
                        ->orWhere('name', $cleanSearchName)
                        ->orWhere('name', 'like', "%{$cleanSearchName}%")
                        ->first();
                }

                $resolvedNik = $agentNik ?: ($employee?->sip_id ?: null);

                // Find or create Agent safely
                $agent = \App\Models\Agent::where('name', $agentName)
                    ->orWhere('name', $cleanSearchName)
                    ->when($resolvedNik, function ($q) use ($resolvedNik) {
                        $q->orWhere('nik', $resolvedNik);
                    })
                    ->first();

                if (!$agent) {
                    // Check if resolved NIK already exists in agents table to prevent duplicate entry exception
                    $finalNik = $resolvedNik;
                    if (!$finalNik || \App\Models\Agent::where('nik', $finalNik)->exists()) {
                        $finalNik = 'AGT-' . strtoupper(\Illuminate\Support\Str::random(8));
                    }

                    $agent = \App\Models\Agent::create([
                        'name' => $agentName,
                        'nik' => $finalNik,
                        'channel' => $channel,
                        'period_month' => $periodCode,
                        'status' => 'Need Coaching',
                        'ca_score' => 80.0,
                        'fcr_score' => 70.0,
                        'evaluation_count' => 0,
                        'team_leader_id' => $employee?->activeAssignment?->team_leader_id,
                        'trainer_id' => $employee?->activeAssignment?->trainer_id,
                        'site_id' => $employee?->site_id ?: $smgSite?->id,
                    ]);
                }

                // Check existing assignment
                $existing = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->where('ticket_id', $ticketId)
                    ->first();

                $txHalfKey = SamplingTargetEngineService::getHalfPeriodKey($txDate);
                $assignedQa = null;
                if ($autoDistribute && $qaCount > 0) {
                    // Cari QA yang belum men-sampling CSO ini di Target 1/2 (mulai dari posisi round-robin)
                    for ($step = 0; $step < $qaCount; $step++) {
                        $candQa = $readyQas[($qaIndex + $step) % $qaCount];
                        if (empty($brQaHalfOccupied[$candQa][$txHalfKey][(int)$agent->id])) {
                            $assignedQa = $candQa;
                            $qaIndex = $qaIndex + $step + 1;
                            break;
                        }
                    }
                    if (!$assignedQa) {
                        $assignedQa = $readyQas[$qaIndex % $qaCount];
                        $qaIndex++;
                    }
                    $brQaHalfOccupied[$assignedQa][$txHalfKey][(int)$agent->id] = true;
                }

                $qaUser = $assignedQa ? \App\Models\User::where('name', $assignedQa)->first() : null;
                $service = \App\Services\QsfImportService::detectService($channel);

                if ($existing) {
                    $existing->update([
                        'is_bad_rating' => true,
                        'csat_rating' => $csatRating,
                        'bad_rating_reason' => $badReason,
                        'customer_name' => $custName,
                        'customer_phone' => $custPhone,
                        'transaction_at' => $txDate,
                    ]);
                    $duplicateCount++;
                } else {
                    $createdBr = SamplingAssignment::create([
                        'sampling_period_id' => $period->id,
                        'ticket_id' => $ticketId,
                        'agent_id' => $agent->id,
                        'evaluator_name' => $assignedQa ?: 'QA Antrean',
                        'qa_user_id' => $qaUser?->id,
                        'service_id' => $service?->id,
                        'channel' => $channel,
                        'category_name' => ($csatRating <= 2 ? 'BAD RATING' : ($csatRating === 3 ? 'NEUTRAL CSAT' : 'CSAT FEEDBACK')),
                        'customer_name' => $custName,
                        'customer_phone' => $custPhone,
                        'assignment_type' => 'ADDITIONAL',
                        'status' => 'ASSIGNED',
                        'is_bad_rating' => true,
                        'csat_rating' => $csatRating,
                        'bad_rating_reason' => $badReason,
                        'transaction_at' => $txDate,
                        'assigned_at' => now(),
                    ]);
                    $newBrRecords[] = $createdBr;
                    $importedCount++;
                }
            }

            if (!empty($newBrRecords)) {
                SamplingTargetEngineService::lockCsoTargetsFromAssignments($period, $newBrRecords);
                SamplingTargetEngineService::syncActuals($periodCode);
            }

            \Illuminate\Support\Facades\DB::commit();

            \App\Services\NotificationService::send([
                'title'      => 'Data Bad Rating Di-upload & Didistribusikan',
                'message'    => "Sebanyak {$importedCount} tiket Bad Rating (Low CSAT) berhasil diinjeksi ke antrean QA Evaluator.",
                'type'       => 'sampling',
                'action_url' => '/lembar-sampling-qa',
            ]);

            return response()->json([
                'success' => true,
                'message' => "Berhasil mengunggah {$importedCount} tiket Bad Rating (Duplikat terupdate: {$duplicateCount}).",
                'imported_count' => $importedCount,
                'duplicate_count' => $duplicateCount,
                'total_processed' => count($rows),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses upload data Bad Rating: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get Dynamic Weekly Quota Targets for a period
     * GET /api/sampling/weekly-targets?period=2026-08
     */
    public function getWeeklyTargets(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::ensurePeriodTargetsSynced($periodCode);
        $rosterSummary = SamplingTargetEngineService::getUnderTeamRoster();
        $underTeamCount = (int)($rosterSummary['under_team_count'] ?? SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W);
        $resolvedPolicy = SamplingTargetEngineService::resolveEffectiveTargetPolicy($period, $underTeamCount, true);

        $savedWeekly = $resolvedPolicy['weekly_quota_targets'];
        if (empty($savedWeekly['cso_modes'])) {
            $savedWeekly['cso_modes'] = ['w1' => 1, 'w2' => 1, 'w3' => 1, 'w4' => 1, 'w5' => 1];
        }

        // Calculate actual weekly achievements for this period
        $parts = explode('-', $periodCode);
        $year = $parts[0] ?? '2026';
        $month = $parts[1] ?? '08';
        $monthDays = (int)date('t', strtotime("$year-$month-01"));

        $weeksDef = [
            'w1' => ['start' => "$year-$month-01", 'end' => "$year-$month-07"],
            'w2' => ['start' => "$year-$month-08", 'end' => "$year-$month-15"], // Target 1: Tgl 1–15
            'w3' => ['start' => "$year-$month-16", 'end' => "$year-$month-22"],
            'w4' => ['start' => "$year-$month-23", 'end' => "$year-$month-28"],
            'w5' => ['start' => "$year-$month-29", 'end' => sprintf('%s-%s-%02d', $year, $month, $monthDays)], // Target 2: Tgl 16–Akhir
        ];

        $actualWeekly = [];
        $accTarget = [];
        $accActual = [];
        $runTarget = 0;
        $runActual = 0;

        foreach ($weeksDef as $wk => $dates) {
            $completedCount = SamplingAssignment::where('sampling_period_id', $period->id)
                ->where('status', 'COMPLETED')
                ->whereBetween(\Illuminate\Support\Facades\DB::raw('DATE(COALESCE(completed_at, updated_at))'), [$dates['start'], $dates['end']])
                ->count();
            $actualWeekly[$wk] = $completedCount;

            $runTarget += (int)($savedWeekly[$wk] ?? 0);
            $runActual += $completedCount;
            $accTarget[$wk] = $runTarget;
            $accActual[$wk] = $runActual;
        }

        $csoPolicy = $resolvedPolicy['cso_sampling_policy'];

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'weekly_targets' => $savedWeekly,
            'weekly_quota_targets' => $savedWeekly,
            'actual_completed' => $actualWeekly,
            'accumulated_targets' => $accTarget,
            'accumulated_actuals' => $accActual,
            'cso_sampling_policy' => $csoPolicy,
            'data' => [
                'weekly_targets' => $savedWeekly,
                'weekly_quota_targets' => $savedWeekly,
                'actual_completed' => $actualWeekly,
                'accumulated_targets' => $accTarget,
                'accumulated_actuals' => $accActual,
                'cso_sampling_policy' => $csoPolicy,
            ],
        ]);
    }

    /**
     * Save Dynamic Weekly Quota Targets, CSO Modes (1x/2x per week), and CSO Policy for a period
     * POST /api/sampling/weekly-targets
     */
    public function saveWeeklyTargets(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $rawTargets = $request->input('weekly_quota_targets') ?: $request->input('weekly_targets');
        if (!is_array($rawTargets)) {
            $rawTargets = $request->all();
        }

        $w1 = isset($rawTargets['w1']) ? (int)$rawTargets['w1'] : (int)$request->input('w1', 0);
        $w2 = isset($rawTargets['w2']) ? (int)$rawTargets['w2'] : (int)$request->input('w2', 0);
        $w3 = isset($rawTargets['w3']) ? (int)$rawTargets['w3'] : (int)$request->input('w3', 0);
        $w4 = isset($rawTargets['w4']) ? (int)$rawTargets['w4'] : (int)$request->input('w4', 0);
        $w5 = isset($rawTargets['w5']) ? (int)$rawTargets['w5'] : (int)$request->input('w5', 0);
        $periodCode = $request->input('period') ?: (isset($rawTargets['period']) ? $rawTargets['period'] : now()->format('Y-m'));

        // Strict 0x Only Policy: setiap week/half period wajib 1x per CSO (dilarang 2x ulang di paruh yang sama)
        $csoModes = [];
        foreach (['w1', 'w2', 'w3', 'w4', 'w5'] as $wk) {
            $csoModes[$wk] = 1;
        }

        $request->merge([
            'period' => $periodCode,
            'w1' => $w1,
            'w2' => $w2,
            'w3' => $w3,
            'w4' => $w4,
            'w5' => $w5,
        ]);

        $request->validate([
            'period' => 'required|string',
            'w1' => 'required|integer|min:0',
            'w2' => 'required|integer|min:0',
            'w3' => 'required|integer|min:0',
            'w4' => 'required|integer|min:0',
            'w5' => 'nullable|integer|min:0',
        ]);

        $total = $w1 + $w2 + $w3 + $w4 + $w5;

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $payload = [
            'w1' => $w1,
            'w2' => $w2,
            'w3' => $w3,
            'w4' => $w4,
            'w5' => $w5,
            'total' => $total,
            'cso_modes' => $csoModes,
        ];

        $rosterSummary = SamplingTargetEngineService::getUnderTeamRoster();
        $underTeamCount = (int)($rosterSummary['under_team_count'] ?? 0) ?: SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W;
        $mandatoryPerCso = 1;
        $csoPolicy = [
            'target_per_qa' => $total,
            'under_team_per_2w' => $underTeamCount,
            'mandatory_per_cso' => $mandatoryPerCso,
            'optional_max_per_cso' => SamplingTargetEngineService::OPTIONAL_MAX_PER_CSO,
            'forbid_third' => true,
            'schema_mode' => 'DEFAULT_145_2W',
            'is_custom_target' => ($total !== ($underTeamCount * 2)),
        ];

        $period->update([
            'weekly_quota_targets' => $payload,
            'cso_sampling_policy' => $csoPolicy,
        ]);

        // Sync to evaluator sampling targets
        SamplingTarget::where('sampling_period_id', $period->id)->update([
            'weekly_quota_targets' => $payload,
            'target_total' => $total,
            'mandatory_per_cso' => $mandatoryPerCso,
        ]);

        SamplingTargetEngineService::generatePeriodTargets($periodCode);

        \App\Services\NotificationService::send([
            'title'      => 'Target Mingguan QA Diperbarui',
            'message'    => "Target mingguan periode {$periodCode} disetel: W1={$w1}, W2={$w2} (Target 1 Tgl 1–15), W3={$w3}, W4={$w4}, W5={$w5} (Target 2 Tgl 16–Akhir), Total {$total} tiket (Strict 0x Only).",
            'type'       => 'INFO',
            'icon'       => 'SlidersHorizontal',
            'route'      => '/auto-distribution',
            'user_role'  => 'supervisor',
            'period'     => $periodCode,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Target mingguan periode {$periodCode} berhasil diperbarui (Total {$total} tiket).",
            'period'  => $periodCode,
            'weekly_quota_targets' => $payload,
            'weekly_targets' => $payload,
            'cso_sampling_policy' => $csoPolicy,
            'data' => [
                'weekly_quota_targets' => $payload,
                'weekly_targets' => $payload,
                'cso_sampling_policy' => $csoPolicy,
                'total' => $total,
            ],
        ]);
    }

    /**
     * Sinkronisasi & Eliminasi Tiket Bad Rating (Khusus iChat — Omni dinonaktifkan 2027)
     * POST /api/sampling/sync-badrating-elimination
     */
    public function syncBadRatingElimination(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $ichatRows = $request->input('ichat_bad_ratings', []);
        $periodCode = $request->input('period', now()->format('Y-m'));
        $fileNameIchat = $request->input('file_name_ichat', 'BadRating_iChat.xlsx');

        // Fallback jika frontend mengirim array bad_ratings
        if (empty($ichatRows) && !empty($request->input('bad_ratings'))) {
            foreach ($request->input('bad_ratings') as $br) {
                $ichatRows[] = $br;
            }
        }

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $matchedSamplingCount = 0;
        $matchedAssignments = [];
        $syncedIchatCount = 0;

        $smgKnownAgentNames = [];
        try {
            $smgSiteId = \App\Models\Site::where('code', 'SMG')->value('id');
            $empQuery = \App\Models\Employee::query();
            if ($smgSiteId) {
                $empQuery->where('site_id', $smgSiteId)->orWhereNull('site_id');
            }
            foreach ($empQuery->pluck('name') as $nm) {
                $cleanedNm = strtoupper(preg_replace('/[^A-Z0-9]/', '', \App\Services\Sampling\NakerVerificationService::cleanCsoName((string)$nm)));
                if (strlen($cleanedNm) >= 4) $smgKnownAgentNames[$cleanedNm] = true;
            }
            $agtQuery = \App\Models\Agent::query();
            if ($smgSiteId) {
                $agtQuery->where('site_id', $smgSiteId);
            }
            foreach ($agtQuery->pluck('name') as $nm) {
                $cleanedNm = strtoupper(preg_replace('/[^A-Z0-9]/', '', \App\Services\Sampling\NakerVerificationService::cleanCsoName((string)$nm)));
                if (strlen($cleanedNm) >= 4) $smgKnownAgentNames[$cleanedNm] = true;
            }
        } catch (\Throwable $e) {
            // Optional fallback lookup; regex check remains active
        }

        DB::beginTransaction();
        try {
            $processBadRatingBatch = function (array $rows, string $sourceChannel, string $fileName) use (
                $period,
                $periodCode,
                $smgKnownAgentNames,
                &$matchedSamplingCount,
                &$matchedAssignments
            ): int {
                $syncedCount = 0;
                $isIchatSource = strcasecmp($sourceChannel, 'iChat') === 0;
                $cleanIdVal = fn ($v): string => (($t = trim((string)$v)) === '-' || strcasecmp($t, 'null') === 0) ? '' : $t;

                foreach ($rows as $r) {
                    $csatRating = isset($r['Rating'])
                        ? (int)$r['Rating']
                        : (isset($r['rating']) ? (int)round((float)$r['rating']) : (isset($r['csat_rating']) ? (int)$r['csat_rating'] : 1));

                    // SOP Rule: Hanya Rating 1 - 2 yang merupakan Bad Rating / Low CSAT (Rating 3 ke atas tidak dieliminasi)
                    if ($csatRating <= 0 || $csatRating > 2) {
                        continue;
                    }

                    $crmTicketId = $cleanIdVal($r['ID Tiket CRM'] ?? $r['idTiketCrm'] ?? $r['id_tiket_crm'] ?? $r['ID_Tiket_CRM'] ?? $r['icrm_ticket_id'] ?? '');
                    $chatId = $cleanIdVal($r['ID Chat'] ?? $r['idChat'] ?? $r['id_chat'] ?? $r['ichat_ticket_id'] ?? '');
                    $omniTicketNumber = $cleanIdVal($r['Ticket Number'] ?? $r['ticket_number'] ?? $r['TicketNumber'] ?? $r['omni_ticket_id'] ?? $r['Ticket'] ?? '');
                    $genericTicketId = $cleanIdVal($r['ID Tiket'] ?? $r['idTiket'] ?? $r['id_tiket'] ?? $r['ticket_id'] ?? $r['ticket'] ?? '');
                    $txId = $cleanIdVal($r['No Transaksi'] ?? $r['no_transaksi'] ?? $r['noTransaksi'] ?? $r['idTransaksi'] ?? '');

                    $ticketId = $isIchatSource
                        ? ($chatId ?: ($crmTicketId ?: ($omniTicketNumber ?: $genericTicketId)))
                        : ($omniTicketNumber ?: ($crmTicketId ?: ($chatId ?: $genericTicketId)));
                    if (!$ticketId) {
                        continue;
                    }

                    $custName = trim((string)($r['namaPengguna'] ?? $r['User'] ?? $r['user'] ?? $r['Pelanggan'] ?? $r['customer_name'] ?? 'Pelanggan'));
                    $custPhone = trim((string)($r['idPelanggan'] ?? $r['idpelanggan'] ?? $r['idPengguna'] ?? $r['No Telepon'] ?? $r['customer_phone'] ?? ''));
                    $agentName = trim((string)($r['namaAgen'] ?? $r['Agent'] ?? $r['agent'] ?? $r['agent_name'] ?? 'Agent CSO'));

                    // Site Rule: Tolak eksplisit agen Jakarta/Malang/.01, dan terima agen SMG (.02/SMG) atau agen NAKER Semarang terdaftar
                    $isSmgAgent = preg_match('/^SMG[\s._\-]|[\s._\-]SMG\b|\bSMG\b|\b(CS|CSO|BO|OB|IB|AS)[\s._\-]*[0O]?2\b|\.[0O]?2\b/i', $agentName);
                    $isJktAgent = preg_match('/\b(JKT|JAKARTA|MALANG|BANTEN)\b|\.0?1\b|\b(CS|CSO|BO|OB|IB|AS)[\s._\-]*0?1\b/i', $agentName);
                    $cleanAgentLookupKey = strtoupper(preg_replace('/[^A-Z0-9]/', '', \App\Services\Sampling\NakerVerificationService::cleanCsoName($agentName)));
                    $isKnownSmg = $cleanAgentLookupKey && isset($smgKnownAgentNames[$cleanAgentLookupKey]);
                    if ($isJktAgent || (!$isSmgAgent && !$isKnownSmg)) {
                        continue;
                    }

                    // Ambil keluhan/alasan bad rating
                    $advice = trim((string)($r['Advice'] ?? $r['advice'] ?? ''));
                    $comment = trim((string)($r['comment'] ?? $r['Comment'] ?? $r['komentar'] ?? ''));
                    $keluhan = trim((string)($r['keluhan'] ?? $r['Keluhan'] ?? ''));
                    $kondisi = trim((string)($r['namaKondisi'] ?? $r['namakondisi'] ?? ''));
                    $badReason = $advice ?: ($comment ?: trim((string)($r['Alasan'] ?? $r['bad_rating_reason'] ?? '')));
                    if (!$badReason) {
                        if ($keluhan && $kondisi) $badReason = "{$keluhan} - {$kondisi}";
                        elseif ($keluhan) $badReason = $keluhan;
                        elseif ($kondisi) $badReason = $kondisi;
                        else $badReason = "Low CSAT {$csatRating}/5";
                    }

                    $lookupKeys = array_values(array_unique(array_filter(
                        [$ticketId, $crmTicketId, $chatId, $omniTicketNumber, $genericTicketId, $txId],
                        fn ($k) => is_string($k) && $k !== '' && $k !== '-' && strlen($k) >= 3
                    )));
                    $lookupKeys = array_values(array_unique(array_merge(
                        $lookupKeys,
                        array_map(fn ($k) => strtoupper($k), $lookupKeys)
                    )));

                    $assignment = SamplingAssignment::where('sampling_period_id', $period->id)
                        ->where(function ($q) use ($lookupKeys) {
                            $q->whereIn('ticket_id', $lookupKeys)
                              ->orWhereIn('icrm_ticket_id', $lookupKeys)
                              ->orWhereIn('ichat_ticket_id', $lookupKeys)
                              ->orWhereIn('omni_ticket_id', $lookupKeys);
                        })
                        ->first();

                    $isMatched = false;
                    $matchedQa = null;
                    $assignmentId = null;

                    if ($assignment) {
                        $isMatched = true;
                        $matchedQa = $assignment->evaluator_name;
                        $assignmentId = $assignment->id;
                        $matchedSamplingCount++;

                        $noteAppend = "[BAD RATING TERDETEKSI ({$sourceChannel})] CSAT: {$csatRating}/5 | Alasan: {$badReason}";
                        $existingNotes = $assignment->notes ?: '';
                        $updatedNotes = !str_contains($existingNotes, '[BAD RATING TERDETEKSI')
                            ? ($existingNotes ? ($existingNotes . "\n" . $noteAppend) : $noteAppend)
                            : $existingNotes;

                        $assignment->update([
                            'is_bad_rating' => true,
                            'csat_rating' => $csatRating,
                            'bad_rating_reason' => $badReason,
                            'notes' => $updatedNotes,
                        ]);

                        $matchedAssignments[] = [
                            'ticket_id' => $ticketId,
                            'agent_name' => $agentName,
                            'evaluator_name' => $matchedQa,
                            'channel' => $sourceChannel,
                            'csat_rating' => $csatRating,
                        ];
                    }

                    $refNoTransaksi = $isIchatSource
                        ? ($crmTicketId ?: ($txId ?: null))
                        : ($txId ?: ($crmTicketId ?: null));

                    \App\Models\BadRatingTicket::updateOrCreate(
                        [
                            'ticket_id' => $ticketId,
                            'source_channel' => $sourceChannel,
                            'period_month' => $periodCode,
                        ],
                        [
                            'no_transaksi' => $refNoTransaksi,
                            'customer_name' => $custName,
                            'customer_phone' => $custPhone,
                            'agent_name' => $agentName,
                            'csat_rating' => $csatRating,
                            'bad_rating_reason' => $badReason,
                            'sampling_assignment_id' => $assignmentId,
                            'is_matched_sampling' => $isMatched,
                            'matched_qa_name' => $matchedQa,
                            'file_name' => $fileName,
                        ]
                    );

                    \App\Models\CaAssessment::where(function ($q) use ($lookupKeys) {
                        $q->whereIn('ticket_id', $lookupKeys)
                          ->orWhereIn('source_ca', $lookupKeys)
                          ->orWhereIn('icrm_ticket_id', $lookupKeys)
                          ->orWhereIn('ichat_ticket_id', $lookupKeys)
                          ->orWhereIn('omni_ticket_id', $lookupKeys);
                    })->update([
                        'is_bad_rating' => true,
                        'csat_rating' => $csatRating,
                        'bad_rating_reason' => $badReason,
                    ]);

                    $syncedCount++;
                }

                return $syncedCount;
            };

            // Process iChat Bad Ratings (report-satisfaction & standard template) — Omni dinonaktifkan 2027
            $syncedIchatCount = $processBadRatingBatch($ichatRows, 'iChat', $fileNameIchat);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Sinkronisasi Bad Rating berhasil. Total {$syncedIchatCount} tiket Bad Rating iChat terdaftar sebagai acuan eliminasi.",
                'summary' => [
                    'total_ichat' => $syncedIchatCount,
                    'total_badrating' => $syncedIchatCount,
                    'matched_sampling_count' => $matchedSamplingCount,
                    'matched_assignments' => $matchedAssignments,
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal sinkronisasi data bad rating: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Filter standar Bad Rating untuk area Semarang (exclude JKT/Jakarta/Malang/.01 dan hanya Low CSAT 1-2).
     */
    private function applyBadRatingSmgFilter($query): void
    {
        $query->where(function ($q) {
            $q->whereNull('agent_name')
              ->orWhere(function ($aq) {
                  $aq->where('agent_name', 'not like', '%JKT%')
                     ->where('agent_name', 'not like', '%JAKARTA%')
                     ->where('agent_name', 'not like', '%MALANG%')
                     ->where('agent_name', 'not like', '%.01%')
                     ->where('agent_name', 'not like', '%CSO.01%')
                     ->where('agent_name', 'not like', '%CSO 01%')
                     ->where('agent_name', 'not like', '%BO.01%');
              });
        })->whereIn('csat_rating', [1, 2]);
    }

    /**
     * Monitoring Tiket Bad Rating untuk Supervisor
     * GET /api/sampling/badrating-tickets
     */
    public function getBadRatingTickets(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $smgFilter = fn ($q) => $this->applyBadRatingSmgFilter($q);

        $query = \App\Models\BadRatingTicket::with(['samplingAssignment'])
            ->where($smgFilter)
            ->orderBy('is_matched_sampling', 'desc')
            ->orderBy('id', 'desc');

        if ($request->filled('channel') && $request->input('channel') !== 'ALL') {
            $query->where('source_channel', $request->input('channel'));
        }

        if ($request->filled('period')) {
            $query->where('period_month', $request->input('period'));
        }

        if ($request->filled('matched')) {
            $val = filter_var($request->input('matched'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_matched_sampling', $val);
        }

        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->where(function($q) use ($s) {
                $q->where('ticket_id', 'like', "%{$s}%")
                  ->orWhere('agent_name', 'like', "%{$s}%")
                  ->orWhere('customer_name', 'like', "%{$s}%")
                  ->orWhere('matched_qa_name', 'like', "%{$s}%")
                  ->orWhere('bad_rating_reason', 'like', "%{$s}%");
            });
        }

        $perPage = (int)$request->input('per_page', 25);
        $records = $query->paginate($perPage);

        $totalAll = \App\Models\BadRatingTicket::where($smgFilter)->where('source_channel', 'iChat')->count();
        $totalMatched = \App\Models\BadRatingTicket::where($smgFilter)->where('source_channel', 'iChat')->where('is_matched_sampling', true)->count();
        $totalIchat = $totalAll;

        return response()->json([
            'success' => true,
            'data' => $records->items(),
            'current_page' => $records->currentPage(),
            'last_page' => $records->lastPage(),
            'total' => $records->total(),
            'stats' => [
                'total_all' => $totalAll,
                'total_matched' => $totalMatched,
                'total_unmatched' => $totalAll - $totalMatched,
                'total_ichat' => $totalIchat,
            ]
        ]);
    }

    /**
     * Elimination Keys for Bad Rating
     * GET /api/sampling/badrating-elimination-keys
     */
    public function getBadRatingEliminationKeys(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $smgFilter = fn ($q) => $this->applyBadRatingSmgFilter($q);

        $hasSheetCols = \Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'is_priority_bad_rating')
            && \Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'is_eliminated_only');
        $cols = $hasSheetCols
            ? ['ticket_id', 'no_transaksi', 'ichat_ticket_id', 'is_priority_bad_rating', 'is_eliminated_only']
            : ['ticket_id', 'no_transaksi'];

        $rows = \App\Models\BadRatingTicket::where($smgFilter)
            ->select($cols)
            ->get();

        $ticketIdSet = [];
        $txIdSet = [];
        $combinedKeySet = [];
        $priorityKeySet = [];

        foreach ($rows as $row) {
            $isPriority = $hasSheetCols && !empty($row->is_priority_bad_rating) && empty($row->is_eliminated_only);
            if (!empty($row->ticket_id)) {
                $t = strtoupper(trim((string)$row->ticket_id));
                if ($t !== '' && $t !== '-' && strlen($t) >= 3) {
                    $cleanT = preg_replace('/[^A-Z0-9]/', '', $t);
                    if ($isPriority) {
                        $priorityKeySet[$t] = true;
                        if ($cleanT && strlen($cleanT) >= 3) $priorityKeySet[$cleanT] = true;
                    } else {
                        $ticketIdSet[$t] = true;
                        $combinedKeySet[$t] = true;
                        if ($cleanT && strlen($cleanT) >= 3) $combinedKeySet[$cleanT] = true;
                    }
                }
            }
            if (!empty($row->no_transaksi)) {
                $tx = strtoupper(trim((string)$row->no_transaksi));
                if ($tx !== '' && $tx !== '-' && strlen($tx) >= 3) {
                    $cleanTx = preg_replace('/[^A-Z0-9]/', '', $tx);
                    if ($isPriority) {
                        $priorityKeySet[$tx] = true;
                        if ($cleanTx && strlen($cleanTx) >= 3) $priorityKeySet[$cleanTx] = true;
                    } else {
                        $txIdSet[$tx] = true;
                        $combinedKeySet[$tx] = true;
                        if ($cleanTx && strlen($cleanTx) >= 3) $combinedKeySet[$cleanTx] = true;
                    }
                }
            }
            if ($hasSheetCols && !empty($row->ichat_ticket_id)) {
                $ic = strtoupper(trim((string)$row->ichat_ticket_id));
                if ($ic !== '' && $ic !== '-' && strlen($ic) >= 3) {
                    $cleanIc = preg_replace('/[^A-Z0-9]/', '', $ic);
                    if ($isPriority) {
                        $priorityKeySet[$ic] = true;
                        if ($cleanIc && strlen($cleanIc) >= 3) $priorityKeySet[$cleanIc] = true;
                    } else {
                        $combinedKeySet[$ic] = true;
                        if ($cleanIc && strlen($cleanIc) >= 3) $combinedKeySet[$cleanIc] = true;
                    }
                }
            }
        }

        $ticketIds = array_map('strval', array_keys($ticketIdSet));
        $txIds = array_map('strval', array_keys($txIdSet));

        return response()->json([
            'success' => true,
            'ticket_ids' => $ticketIds,
            'transaksi_ids' => $txIds,
            'bad_rating_keys' => array_map('strval', array_keys($combinedKeySet)),
            'priority_bad_rating_keys' => array_map('strval', array_keys($priorityKeySet)),
            'total' => count($ticketIds),
        ]);
    }

    /**
     * Sinkronisasi ID Tiket Baku (iChat untuk Digilive All, iCRM untuk Non-Digilive)
     */
    public function syncBakuTickets(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->input('period_code');
        $updated = \App\Services\Sampling\AutoDistributionEngineService::syncBakuTicketIds($periodCode);

        return response()->json([
            'success' => true,
            'message' => "Berhasil menyinkronkan {$updated} tiket ke standar baku (iChat untuk Digilive All, iCRM untuk Non-Digilive).",
            'updated_count' => $updated,
        ]);
    }

    /**
     * Get Sub-Category Checklist Options & Current Period Configuration
     * GET /api/sampling/sub-categories/options?period=YYYY-MM
     */
    public function getSubCategoryOptions(Request $request)
    {
        if ($err = $this->requireAuthenticated($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $grouped = [
            'INFORMASI'  => [],
            'KELUHAN'    => [],
            'GANGGUAN'   => [],
            'PERMOHONAN' => [],
        ];

        // Canonical priority order & strictly categorized clean sub-categories
        $wajibInfo = ['UBAH DATA', 'UPGRADE', 'DOWNGRADE', 'GANTI PASSWORD', 'GANTI NAMA SSID'];

        $canonicalCleanMap = [
            'INFORMASI' => [
                'UBAH DATA',
                'UPGRADE',
                'DOWNGRADE',
                'GANTI PASSWORD',
                'GANTI NAMA SSID',
                'BILLING',
                'COVERAGE',
                'PRODUK',
                'DEAKTIVASI',
                'BATAL DEAKTIVASI',
                'ICONPLAY',
                'PEMASANGAN',
                'PERANGKAT PELANGGAN',
                'PERMOHONAN PENDAFTARAN',
                'REBOOT BY ACS',
                'REFUND',
                'SETTING ONT',
                'LAIN-LAIN',
            ],
            'KELUHAN' => [
                'BILLING',
                'CABLE PROBLEM',
                'ICON PLAY',
                'ISOLIR',
                'KENDALA PELANGGAN',
                'PEMAKAIAN TIDAK WAJAR',
                'PEMASANGAN',
                'PEMELIHARAAN',
                'PENGECEKAN NORMAL',
                'PENGEMBALIAN DANA / REFUND',
                'PERANGKAT PELANGGAN',
                'PERMOHONAN DOWNGRADE',
                'PERMOHONAN PENDAFTARAN',
                'PERMOHONAN RELOKASI',
                'PERMOHONAN UBAH DATA',
                'PERMOHONAN UPGRADE',
                'PETUGAS CONTACT CENTER',
                'PETUGAS GANGGUAN',
                'MYICON+ KENDALA FITUR',
                'MYICON+ KENDALA FUNCTION',
                'MYICON+ KENDALA LOG IN',
                'MYICON+ KENDALA MENGHUBUNGKAN AKUN',
                'ICONCASH',
                'PLN MOBILE',
                'SETTING ONT',
                'SUSPECT RESELLING',
                'TIDAK BISA AKSES WEB',
                'LAIN-LAIN',
            ],
            'GANGGUAN' => [
                'ONT PROBLEM',
                'ONT OFFLINE',
                'INTERMITTEN',
                'INTERNET DOWN / NO INTERNET',
                'INTERNET SLOW',
                'LINK LOSS',
                'CABLE PROBLEM',
                'DEVICE DOWN',
                'NO ACCESS',
                'TIDAK BISA AKSES WEB',
                'TV PROBLEM',
                'GANGGUAN ICONPLAY',
                'GANGGUAN VIDIO',
                'GANGGUAN VIU',
                'LAIN-LAIN',
            ],
            'PERMOHONAN' => [
                'PASANG BARU',
                'PENDAFTARAN',
                'UPGRADE',
                'DOWNGRADE',
                'MUTASI',
                'RELOKASI',
                'DEAKTIVASI',
                'UBAH DATA',
            ],
        ];

        foreach ($canonicalCleanMap as $catKey => $items) {
            $grouped[$catKey] = $items;
        }

        // Include any additional valid sub-categories from DB only if they belong to the category & are not noise/duplicates
        $normalizeSubLabel = function (string $raw, string $dbCat = ''): string {
            $s = strtoupper(trim($raw));
            $s = preg_replace('/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]\s*/i', '', $s);
            $s = preg_replace('/\s+/', ' ', (string)$s);
            $s = str_replace(['LAIN - LAIN', 'LAIN LAIN'], 'LAIN-LAIN', $s);
            $s = str_replace(['INTERNET DOWN/NO INTERNET', 'INTERNET DOWN/ NO INTERNET', 'INTERNET DOWN /NO INTERNET'], 'INTERNET DOWN / NO INTERNET', $s);
            $s = str_replace(['GANGGUAN-ICONPLAY'], 'GANGGUAN ICONPLAY', $s);
            $s = str_replace(['GANGGUAN-VIDIO'], 'GANGGUAN VIDIO', $s);
            $s = str_replace(['GANGGUAN-VIU'], 'GANGGUAN VIU', $s);
            $s = trim($s);
            if ($s === 'ICONPLAY' && str_contains(strtoupper($dbCat), 'KELUHAN')) {
                $s = 'ICON PLAY';
            } elseif ($s === 'ICON PLAY' && str_contains(strtoupper($dbCat), 'INFORMASI')) {
                $s = 'ICONPLAY';
            }
            return $s;
        };

        $classifySubCat = function (string $cleanName, string $dbCat) use ($canonicalCleanMap): string {
            $dbCatNorm = null;
            if (str_contains($dbCat, 'KELUHAN')) $dbCatNorm = 'KELUHAN';
            elseif (str_contains($dbCat, 'GANGGUAN')) $dbCatNorm = 'GANGGUAN';
            elseif (str_contains($dbCat, 'PERMOHONAN')) $dbCatNorm = 'PERMOHONAN';
            elseif (str_contains($dbCat, 'INFORMASI')) $dbCatNorm = 'INFORMASI';

            // Hormati kategori DB langsung apabila sub-kategori tercatat eksplisit di bawah kategori iCRM baku
            if ($dbCatNorm !== null) {
                if ($dbCatNorm === 'INFORMASI' && str_contains($cleanName, 'ONT OFFLINE')) {
                    return 'GANGGUAN';
                }
                return $dbCatNorm;
            }

            if (str_contains($cleanName, 'ONT PROBLEM') || str_contains($cleanName, 'ONT OFFLINE') || str_contains($cleanName, 'ONT ')
                || str_contains($cleanName, 'INTERMITTEN') || str_contains($cleanName, 'INTERNET DOWN')
                || str_contains($cleanName, 'INTERNET SLOW') || str_contains($cleanName, 'LINK LOSS') || str_contains($cleanName, 'CABLE PROBLEM')
                || str_contains($cleanName, 'DEVICE DOWN') || str_contains($cleanName, 'NO ACCESS') || str_contains($cleanName, 'AKSES WEB')
                || str_contains($cleanName, 'TV PROBLEM') || str_contains($cleanName, 'GANGGUAN ')) {
                return 'GANGGUAN';
            }
            if (str_contains($cleanName, 'KENDALA') || str_contains($cleanName, 'ISOLIR') || str_contains($cleanName, 'PETUGAS')
                || str_contains($cleanName, 'PENGEMBALIAN DANA') || str_contains($cleanName, 'PEMASANGAN') || str_contains($cleanName, 'PLN MOBILE')
                || str_contains($cleanName, 'ICONCASH') || str_contains($cleanName, 'PENGECEKAN NORMAL')
                || str_contains($cleanName, 'PEMELIHARAAN') || str_contains($cleanName, 'PEMAKAIAN TIDAK WAJAR')
                || str_contains($cleanName, 'SUSPECT RESELLING') || str_contains($cleanName, 'PERMOHONAN RELOKASI')
                || str_contains($cleanName, 'ICON PLAY')) {
                return 'KELUHAN';
            }
            if (str_contains($cleanName, 'PASANG BARU') || str_contains($cleanName, 'MUTASI') || str_contains($cleanName, 'RELOKASI')) {
                return 'PERMOHONAN';
            }
            if ($dbCatNorm) return $dbCatNorm;
            return 'INFORMASI';
        };

        $noiseSubCats = ['-', 'MYICON+ LIVECHAT', 'DOWN', 'REFUND'];
        $dbSubCats = \App\Models\SubCategory::with('category')->get();
        foreach ($dbSubCats as $sc) {
            $rawName = strtoupper(trim((string)$sc->name));
            if ($rawName === '' || $rawName === '-' || str_contains($rawName, 'TIDAK ADA RESPON') || str_contains($rawName, 'NO RESPON')) {
                continue;
            }
            $dbCat = strtoupper(trim((string)($sc->category?->name ?? 'INFORMASI')));
            $clean = $normalizeSubLabel($rawName, $dbCat);
            if ($clean === '' || in_array($clean, $noiseSubCats, true)) {
                continue;
            }
            $targetCat = $classifySubCat($clean, $dbCat);
            if (!in_array($clean, $grouped[$targetCat], true)) {
                $grouped[$targetCat][] = $clean;
            }
        }

        // Keep Wajib items at the top for INFORMASI, LAIN-LAIN at the bottom, and sort the rest cleanly
        foreach ($grouped as $catKey => &$items) {
            $items = array_values(array_unique($items));
            $hasLain = in_array('LAIN-LAIN', $items, true);
            if ($catKey === 'INFORMASI') {
                $top = array_values(array_intersect($wajibInfo, $items));
                $rest = array_values(array_diff($items, $wajibInfo, ['LAIN-LAIN']));
                sort($rest);
                if ($hasLain) $rest[] = 'LAIN-LAIN';
                $items = array_merge($top, $rest);
            } else {
                $rest = array_values(array_diff($items, ['LAIN-LAIN']));
                sort($rest);
                if ($hasLain) $rest[] = 'LAIN-LAIN';
                $items = $rest;
            }
        }
        unset($items);

        $policy = is_array($period->cso_sampling_policy) ? $period->cso_sampling_policy : [];

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'options_by_category' => $grouped,
            'wajib_info' => $wajibInfo,
            'selected_sub_categories' => AutoDistributionEngineService::normalizeSubCategorySelections($period->selected_sub_categories ?: []),
            'strict_sub_category' => (bool)($policy['strict_sub_category'] ?? false),
            'filter_settings' => [
                'strict_sub_category' => (bool)($policy['strict_sub_category'] ?? false),
                'respect_service_targets_in_kategori' => (bool)($policy['respect_service_targets_in_kategori'] ?? false),
                'strict_cluster' => (bool)($policy['strict_cluster'] ?? false),
            ],
            'required_sub_category_targets' => $period->required_sub_category_targets ?: SamplingTargetEngineService::getDefaultRequiredSubCategoryTargets(),
            'qa_custom_category_rules' => $period->qa_custom_category_rules ?: [],
        ]);
    }

    /**
     * Daftar 72 KATEGORI baku sesuai template Excel "KATEGORI TIKET SAMPLING QUALITY ASSURANCE".
     */
    protected static function getCanonicalTicketMatrixDefinitions(): array
    {
        return [
            ['key' => 'PERMOHONAN_DEAKTIVASI', 'label' => 'PERMOHONAN DEAKTIVASI', 'category' => 'PERMOHONAN', 'sub_category' => 'DEAKTIVASI', 'aliases' => ['DEAKTIVASI']],
            ['key' => 'PERMOHONAN_PENDAFTARAN', 'label' => 'PERMOHONAN PENDAFTARAN', 'category' => 'PERMOHONAN', 'sub_category' => 'PENDAFTARAN', 'aliases' => ['PENDAFTARAN', 'PASANG BARU', 'PERMOHONAN PENDAFTARAN']],
            ['key' => 'KELUHAN_ISOLIR', 'label' => 'KELUHAN ISOLIR', 'category' => 'KELUHAN', 'sub_category' => 'ISOLIR', 'aliases' => ['ISOLIR', 'UNISOLIR']],
            ['key' => 'KELUHAN_BILLING', 'label' => 'KELUHAN BILLING', 'category' => 'KELUHAN', 'sub_category' => 'BILLING', 'aliases' => ['BILLING', 'TAGIHAN']],
            ['key' => 'KELUHAN_COVERAGE', 'label' => 'KELUHAN COVERAGE', 'category' => 'KELUHAN', 'sub_category' => 'COVERAGE', 'aliases' => ['COVERAGE']],
            ['key' => 'KELUHAN_DEAKTIVASI', 'label' => 'KELUHAN DEAKTIVASI', 'category' => 'KELUHAN', 'sub_category' => 'DEAKTIVASI', 'aliases' => ['DEAKTIVASI']],
            ['key' => 'KELUHAN_DOWNGRADE', 'label' => 'KELUHAN DOWNGRADE', 'category' => 'KELUHAN', 'sub_category' => 'DOWNGRADE', 'aliases' => ['DOWNGRADE']],
            ['key' => 'KELUHAN_GANTI_NAMA_SSID', 'label' => 'KELUHAN GANTI NAMA SSID', 'category' => 'KELUHAN', 'sub_category' => 'GANTI NAMA SSID', 'aliases' => ['GANTI NAMA SSID', 'NAMA SSID']],
            ['key' => 'KELUHAN_GANTI_PASSWORD', 'label' => 'KELUHAN GANTI PASSWORD', 'category' => 'KELUHAN', 'sub_category' => 'GANTI PASSWORD', 'aliases' => ['GANTI PASSWORD', 'PASSWORD']],
            ['key' => 'KELUHAN_ICONCASH', 'label' => 'KELUHAN ICONCASH', 'category' => 'KELUHAN', 'sub_category' => 'ICONCASH', 'aliases' => ['ICONCASH']],
            ['key' => 'KELUHAN_LAIN_LAIN', 'label' => 'KELUHAN LAIN - LAIN', 'category' => 'KELUHAN', 'sub_category' => 'LAIN - LAIN', 'aliases' => ['LAIN - LAIN', 'LAIN-LAIN', 'LAIN LAIN']],
            ['key' => 'KELUHAN_MYICON_KENDALA_FITUR', 'label' => 'KELUHAN MYICON+ KENDALA FITUR', 'category' => 'KELUHAN', 'sub_category' => 'MYICON+ KENDALA FITUR', 'aliases' => ['MYICON+ KENDALA FITUR', 'KENDALA FITUR']],
            ['key' => 'KELUHAN_MYICON_KENDALA_FUNCTION', 'label' => 'KELUHAN MYICON+ KENDALA FUNCTION', 'category' => 'KELUHAN', 'sub_category' => 'MYICON+ KENDALA FUNCTION', 'aliases' => ['MYICON+ KENDALA FUNCTION', 'KENDALA FUNCTION']],
            ['key' => 'KELUHAN_MYICON_KENDALA_LOG_IN', 'label' => 'KELUHAN MYICON+ KENDALA LOG IN', 'category' => 'KELUHAN', 'sub_category' => 'MYICON+ KENDALA LOG IN', 'aliases' => ['MYICON+ KENDALA LOG IN', 'MYICON+ KENDALA LOGIN', 'KENDALA LOG IN', 'KENDALA LOGIN']],
            ['key' => 'KELUHAN_MYICON_KENDALA_MENGHUBUNGKAN_AKUN', 'label' => 'KELUHAN MYICON+ KENDALA MENGHUBUNGKAN AKUN', 'category' => 'KELUHAN', 'sub_category' => 'MYICON+ KENDALA MENGHUBUNGKAN AKUN', 'aliases' => ['MYICON+ KENDALA MENGHUBUNGKAN AKUN', 'MYICON+ KENDALA MENGHUBUNGI', 'KENDALA MENGHUBUNGKAN AKUN', 'KENDALA MENGHUBUNGI']],
            ['key' => 'KELUHAN_MYICON_KENDALA_RATING', 'label' => 'KELUHAN MYICON+ KENDALA RATING', 'category' => 'KELUHAN', 'sub_category' => 'MYICON+ KENDALA RATING', 'aliases' => ['MYICON+ KENDALA RATING', 'KENDALA RATING']],
            ['key' => 'KELUHAN_PEMASANGAN', 'label' => 'KELUHAN PEMASANGAN', 'category' => 'KELUHAN', 'sub_category' => 'PEMASANGAN', 'aliases' => ['PEMASANGAN']],
            ['key' => 'KELUHAN_PERMOHONAN_DOWNGRADE', 'label' => 'KELUHAN PERMOHONAN DOWNGRADE', 'category' => 'KELUHAN', 'sub_category' => 'PERMOHONAN DOWNGRADE', 'aliases' => ['PERMOHONAN DOWNGRADE']],
            ['key' => 'KELUHAN_PERMOHONAN_PENDAFTARAN', 'label' => 'KELUHAN PERMOHONAN PENDAFTARAN', 'category' => 'KELUHAN', 'sub_category' => 'PERMOHONAN PENDAFTARAN', 'aliases' => ['PERMOHONAN PENDAFTARAN']],
            ['key' => 'KELUHAN_PERMOHONAN_UBAH_DATA', 'label' => 'KELUHAN PERMOHONAN UBAH DATA', 'category' => 'KELUHAN', 'sub_category' => 'PERMOHONAN UBAH DATA', 'aliases' => ['PERMOHONAN UBAH DATA']],
            ['key' => 'KELUHAN_PERMOHONAN_UPGRADE', 'label' => 'KELUHAN PERMOHONAN UPGRADE', 'category' => 'KELUHAN', 'sub_category' => 'PERMOHONAN UPGRADE', 'aliases' => ['PERMOHONAN UPGRADE']],
            ['key' => 'KELUHAN_PETUGAS_AKTIVASI', 'label' => 'KELUHAN PETUGAS AKTIVASI', 'category' => 'KELUHAN', 'sub_category' => 'PETUGAS AKTIVASI', 'aliases' => ['PETUGAS AKTIVASI']],
            ['key' => 'KELUHAN_PETUGAS_CONTACT_CENTER', 'label' => 'KELUHAN PETUGAS CONTACT CENTER', 'category' => 'KELUHAN', 'sub_category' => 'PETUGAS CONTACT CENTER', 'aliases' => ['PETUGAS CONTACT CENTER']],
            ['key' => 'KELUHAN_PETUGAS_GANGGUAN', 'label' => 'KELUHAN PETUGAS GANGGUAN', 'category' => 'KELUHAN', 'sub_category' => 'PETUGAS GANGGUAN', 'aliases' => ['PETUGAS GANGGUAN']],
            ['key' => 'KELUHAN_PLN_MOBILE', 'label' => 'KELUHAN PLN MOBILE', 'category' => 'KELUHAN', 'sub_category' => 'PLN MOBILE', 'aliases' => ['PLN MOBILE']],
            ['key' => 'KELUHAN_REFUND', 'label' => 'KELUHAN REFUND', 'category' => 'KELUHAN', 'sub_category' => 'REFUND', 'aliases' => ['REFUND', 'PENGEMBALIAN DANA / REFUND', 'PENGEMBALIAN DANA']],
            ['key' => 'KELUHAN_UPGRADE', 'label' => 'KELUHAN UPGRADE', 'category' => 'KELUHAN', 'sub_category' => 'UPGRADE', 'aliases' => ['UPGRADE']],
            ['key' => 'KELUHAN_WIFI_EXTENDER', 'label' => 'KELUHAN WIFI EXTENDER', 'category' => 'KELUHAN', 'sub_category' => 'WIFI EXTENDER', 'aliases' => ['WIFI EXTENDER']],
            ['key' => 'INFORMASI_BILLING', 'label' => 'INFORMASI BILLING', 'category' => 'INFORMASI', 'sub_category' => 'BILLING', 'aliases' => ['BILLING', 'TAGIHAN']],
            ['key' => 'INFORMASI_DEAKTIVASI', 'label' => 'INFORMASI DEAKTIVASI', 'category' => 'INFORMASI', 'sub_category' => 'DEAKTIVASI', 'aliases' => ['DEAKTIVASI']],
            ['key' => 'INFORMASI_LAIN_LAIN', 'label' => 'INFORMASI LAIN - LAIN', 'category' => 'INFORMASI', 'sub_category' => 'LAIN - LAIN', 'aliases' => ['LAIN - LAIN', 'LAIN-LAIN', 'LAIN LAIN']],
            ['key' => 'INFORMASI_COVERAGE', 'label' => 'INFORMASI COVERAGE', 'category' => 'INFORMASI', 'sub_category' => 'COVERAGE', 'aliases' => ['COVERAGE']],
            ['key' => 'INFORMASI_DOWNGRADE', 'label' => 'INFORMASI DOWNGRADE', 'category' => 'INFORMASI', 'sub_category' => 'DOWNGRADE', 'aliases' => ['DOWNGRADE']],
            ['key' => 'INFORMASI_GANTI_NAMA_SSID', 'label' => 'INFORMASI GANTI NAMA SSID', 'category' => 'INFORMASI', 'sub_category' => 'GANTI NAMA SSID', 'aliases' => ['GANTI NAMA SSID', 'NAMA SSID']],
            ['key' => 'INFORMASI_GANTI_PASSWORD', 'label' => 'INFORMASI GANTI PASSWORD', 'category' => 'INFORMASI', 'sub_category' => 'GANTI PASSWORD', 'aliases' => ['GANTI PASSWORD', 'PASSWORD']],
            ['key' => 'INFORMASI_ICONPLAY', 'label' => 'INFORMASI ICONPLAY', 'category' => 'INFORMASI', 'sub_category' => 'ICONPLAY', 'aliases' => ['ICONPLAY', 'ICON PLAY']],
            ['key' => 'INFORMASI_PEMASANGAN', 'label' => 'INFORMASI PEMASANGAN', 'category' => 'INFORMASI', 'sub_category' => 'PEMASANGAN', 'aliases' => ['PEMASANGAN']],
            ['key' => 'INFORMASI_PRODUK', 'label' => 'INFORMASI PRODUK', 'category' => 'INFORMASI', 'sub_category' => 'PRODUK', 'aliases' => ['PRODUK']],
            ['key' => 'INFORMASI_REFUND', 'label' => 'INFORMASI REFUND', 'category' => 'INFORMASI', 'sub_category' => 'REFUND', 'aliases' => ['REFUND', 'PENGEMBALIAN DANA / REFUND', 'PENGEMBALIAN DANA']],
            ['key' => 'INFORMASI_TIDAK_ADA_RESPON', 'label' => 'INFORMASI TIDAK ADA RESPON', 'category' => 'INFORMASI', 'sub_category' => 'TIDAK ADA RESPON', 'aliases' => ['TIDAK ADA RESPON', 'NO RESPON', 'NO RESPONSE']],
            ['key' => 'INFORMASI_UBAH_DATA', 'label' => 'INFORMASI UBAH DATA', 'category' => 'INFORMASI', 'sub_category' => 'UBAH DATA', 'aliases' => ['UBAH DATA']],
            ['key' => 'INFORMASI_UPGRADE', 'label' => 'INFORMASI UPGRADE', 'category' => 'INFORMASI', 'sub_category' => 'UPGRADE', 'aliases' => ['UPGRADE']],
            ['key' => 'GANGGUAN_CABLE_PROBLEM', 'label' => 'GANGGUAN CABLE PROBLEM', 'category' => 'GANGGUAN', 'sub_category' => 'CABLE PROBLEM', 'aliases' => ['CABLE PROBLEM']],
            ['key' => 'GANGGUAN_GANGGUAN_CUBMU', 'label' => 'GANGGUAN GANGGUAN CUBMU', 'category' => 'GANGGUAN', 'sub_category' => 'GANGGUAN CUBMU', 'aliases' => ['GANGGUAN CUBMU', 'CUBMU']],
            ['key' => 'GANGGUAN_GANGGUAN_ICONPLAY', 'label' => 'GANGGUAN GANGGUAN ICONPLAY', 'category' => 'GANGGUAN', 'sub_category' => 'GANGGUAN ICONPLAY', 'aliases' => ['GANGGUAN ICONPLAY', 'GANGGUAN ICON PLAY', 'ICONPLAY', 'ICON PLAY']],
            ['key' => 'GANGGUAN_GANGGUAN_VIDIO', 'label' => 'GANGGUAN GANGGUAN VIDIO', 'category' => 'GANGGUAN', 'sub_category' => 'GANGGUAN VIDIO', 'aliases' => ['GANGGUAN VIDIO', 'VIDIO']],
            ['key' => 'GANGGUAN_GANGGUAN_VIU', 'label' => 'GANGGUAN GANGGUAN VIU', 'category' => 'GANGGUAN', 'sub_category' => 'GANGGUAN VIU', 'aliases' => ['GANGGUAN VIU', 'VIU']],
            ['key' => 'GANGGUAN_INTERMITTEN', 'label' => 'GANGGUAN INTERMITTEN', 'category' => 'GANGGUAN', 'sub_category' => 'INTERMITTEN', 'aliases' => ['INTERMITTEN']],
            ['key' => 'GANGGUAN_INTERNET_DOWN_NO_INTERNET', 'label' => 'GANGGUAN INTERNET DOWN/ NO INTERNET', 'category' => 'GANGGUAN', 'sub_category' => 'INTERNET DOWN/ NO INTERNET', 'aliases' => ['INTERNET DOWN/ NO INTERNET', 'INTERNET DOWN / NO INTERNET', 'INTERNET DOWN/NO INTERNET', 'DOWN', 'NO INTERNET', 'NO ACCESS']],
            ['key' => 'GANGGUAN_INTERNET_SLOW', 'label' => 'GANGGUAN INTERNET SLOW', 'category' => 'GANGGUAN', 'sub_category' => 'INTERNET SLOW', 'aliases' => ['INTERNET SLOW']],
            ['key' => 'GANGGUAN_LAIN_LAIN', 'label' => 'GANGGUAN LAIN - LAIN', 'category' => 'GANGGUAN', 'sub_category' => 'LAIN - LAIN', 'aliases' => ['LAIN - LAIN', 'LAIN-LAIN', 'LAIN LAIN']],
            ['key' => 'GANGGUAN_LINK_LOSS', 'label' => 'GANGGUAN LINK LOSS', 'category' => 'GANGGUAN', 'sub_category' => 'LINK LOSS', 'aliases' => ['LINK LOSS']],
            ['key' => 'GANGGUAN_ONT_PROBLEM', 'label' => 'GANGGUAN ONT PROBLEM', 'category' => 'GANGGUAN', 'sub_category' => 'ONT PROBLEM', 'aliases' => ['ONT PROBLEM', 'ONT OFFLINE', 'DEVICE DOWN']],
            ['key' => 'GANGGUAN_TIDAK_BISA_AKSES_WEB', 'label' => 'GANGGUAN TIDAK BISA AKSES WEB', 'category' => 'GANGGUAN', 'sub_category' => 'TIDAK BISA AKSES WEB', 'aliases' => ['TIDAK BISA AKSES WEB']],
            ['key' => 'GANGGUAN_TV_PROBLEM', 'label' => 'GANGGUAN TV PROBLEM', 'category' => 'GANGGUAN', 'sub_category' => 'TV PROBLEM', 'aliases' => ['TV PROBLEM']],
            ['key' => 'INFORMASI_REBOOT_BY_ACS', 'label' => 'INFORMASI REBOOT BY ACS', 'category' => 'INFORMASI', 'sub_category' => 'REBOOT BY ACS', 'aliases' => ['REBOOT BY ACS']],
            ['key' => 'INFORMASI_BATAL_DEAKTIVASI', 'label' => 'INFORMASI BATAL DEAKTIVASI', 'category' => 'INFORMASI', 'sub_category' => 'BATAL DEAKTIVASI', 'aliases' => ['BATAL DEAKTIVASI']],
            ['key' => 'KELUHAN_BATAL_DEAKTIVASI', 'label' => 'KELUHAN BATAL DEAKTIVASI', 'category' => 'KELUHAN', 'sub_category' => 'BATAL DEAKTIVASI', 'aliases' => ['BATAL DEAKTIVASI']],
            ['key' => 'KELUHAN_REBOOT_BY_ACS', 'label' => 'KELUHAN REBOOT BY ACS', 'category' => 'KELUHAN', 'sub_category' => 'REBOOT BY ACS', 'aliases' => ['REBOOT BY ACS']],
            ['key' => 'KELUHAN_PERMOHONAN_RELOKASI', 'label' => 'KELUHAN PERMOHONAN RELOKASI', 'category' => 'KELUHAN', 'sub_category' => 'PERMOHONAN RELOKASI', 'aliases' => ['PERMOHONAN RELOKASI', 'RELOKASI']],
            ['key' => 'KELUHAN_SETTING_ONT', 'label' => 'KELUHAN SETTING ONT', 'category' => 'KELUHAN', 'sub_category' => 'SETTING ONT', 'aliases' => ['SETTING ONT']],
            ['key' => 'KELUHAN_PERANGKAT_PELANGGAN', 'label' => 'KELUHAN PERANGKAT PELANGGAN', 'category' => 'KELUHAN', 'sub_category' => 'PERANGKAT PELANGGAN', 'aliases' => ['PERANGKAT PELANGGAN']],
            ['key' => 'KELUHAN_PENGECEKAN_NORMAL', 'label' => 'KELUHAN PENGECEKAN NORMAL', 'category' => 'KELUHAN', 'sub_category' => 'PENGECEKAN NORMAL', 'aliases' => ['PENGECEKAN NORMAL']],
            ['key' => 'KELUHAN_ICON_PLAY', 'label' => 'KELUHAN ICON PLAY', 'category' => 'KELUHAN', 'sub_category' => 'ICON PLAY', 'aliases' => ['ICON PLAY', 'ICONPLAY']],
            ['key' => 'KELUHAN_KENDALA_PELANGGAN', 'label' => 'KELUHAN KENDALA PELANGGAN', 'category' => 'KELUHAN', 'sub_category' => 'KENDALA PELANGGAN', 'aliases' => ['KENDALA PELANGGAN']],
            ['key' => 'KELUHAN_PEMELIHARAAN', 'label' => 'KELUHAN PEMELIHARAAN', 'category' => 'KELUHAN', 'sub_category' => 'PEMELIHARAAN', 'aliases' => ['PEMELIHARAAN']],
            ['key' => 'KELUHAN_PEMAKAIAN_TIDAK_WAJAR', 'label' => 'KELUHAN PEMAKAIAN TIDAK WAJAR', 'category' => 'KELUHAN', 'sub_category' => 'PEMAKAIAN TIDAK WAJAR', 'aliases' => ['PEMAKAIAN TIDAK WAJAR']],
            ['key' => 'KELUHAN_SUSPECT_RESELLING', 'label' => 'KELUHAN SUSPECT RESELLING', 'category' => 'KELUHAN', 'sub_category' => 'SUSPECT RESELLING', 'aliases' => ['SUSPECT RESELLING']],
            ['key' => 'KELUHAN_TIDAK_BISA_AKSES_WEB', 'label' => 'KELUHAN TIDAK BISA AKSES WEB', 'category' => 'KELUHAN', 'sub_category' => 'TIDAK BISA AKSES WEB', 'aliases' => ['TIDAK BISA AKSES WEB']],
            ['key' => 'KELUHAN_CABLE_PROBLEM', 'label' => 'KELUHAN CABLE PROBLEM', 'category' => 'KELUHAN', 'sub_category' => 'CABLE PROBLEM', 'aliases' => ['CABLE PROBLEM']],
            ['key' => 'INFORMASI_SETTING_ONT', 'label' => 'INFORMASI SETTING ONT', 'category' => 'INFORMASI', 'sub_category' => 'SETTING ONT', 'aliases' => ['SETTING ONT']],
            ['key' => 'INFORMASI_PERANGKAT_PELANGGAN', 'label' => 'INFORMASI PERANGKAT PELANGGAN', 'category' => 'INFORMASI', 'sub_category' => 'PERANGKAT PELANGGAN', 'aliases' => ['PERANGKAT PELANGGAN']],
        ];
    }

    /**
     * Petakan tiket SamplingAssignment atau CaAssessment ke salah satu dari 7 kolom kanal referensi Excel:
     * DIGILIVE | EMAIL | BACK_OFFICE | INBOUND | SOSMED | OUTBOUND | EMAIL_OB
     */
    protected static function resolveReportMatrixChannelKey($record, bool $isAssignment = true): string
    {
        $asm = $isAssignment ? ($record->assessment ?? null) : $record;
        $svcCode = strtoupper(trim((string)($isAssignment
            ? ($record->service?->code ?? ($asm?->service?->code ?? ''))
            : ($asm?->service?->code ?? ''))));
        $svcName = strtoupper(trim((string)($isAssignment
            ? ($record->service?->name ?? ($asm?->service?->name ?? ''))
            : ($asm?->service?->name ?? ''))));
        $asmSvcCode = strtoupper(trim((string)($asm?->service?->code ?? '')));
        $rawChan = strtoupper(trim((string)($isAssignment ? ($record->channel ?? $svcName) : $svcName)));
        $srcLay = strtoupper(trim((string)($asm?->source_layanan ?? '')));
        $srcCa = strtoupper(trim((string)($asm?->source_ca ?? '')));
        $notes = strtoupper(trim((string)($isAssignment ? ($record->notes ?? '') : ($asm?->summary ?? ''))));
        $hashtag = strtoupper(trim((string)($asm?->hashtag ?? '')));
        $plat = strtoupper(trim((string)($asm?->platform?->name ?? '')));
        $joined = "{$rawChan} {$svcName} {$srcLay} {$srcCa} {$notes} {$hashtag} {$plat}";

        // 1. EMAIL OB (Email Outbound)
        if (
            $svcCode === 'EMAIL_OUTBOUND'
            || $asmSvcCode === 'EMAIL_OUTBOUND'
            || str_contains($joined, 'EMAIL OUTBOUND')
            || str_contains($joined, 'EMAIL OUTBOND')
            || str_contains($joined, 'EMAIL_OUTBOUND')
            || str_contains($joined, 'EMAIL OB')
        ) {
            return 'EMAIL_OB';
        }

        // 2. BACK OFFICE
        if (
            $svcCode === 'BACK_OFFICE'
            || $asmSvcCode === 'BACK_OFFICE'
            || str_contains($joined, 'BACK OFFICE')
            || str_contains($joined, 'BACKOFFICE')
            || str_contains($joined, 'ESKALASI BO')
        ) {
            return 'BACK_OFFICE';
        }

        // 3. EMAIL (Inbound Email)
        if (
            in_array($svcCode, ['EMAIL', 'EMAIL_INBOUND'], true)
            || in_array($asmSvcCode, ['EMAIL', 'EMAIL_INBOUND'], true)
            || str_contains($rawChan, 'EMAIL')
            || str_contains($srcLay, 'EMAIL')
            || str_contains($notes, 'LAYANAN: EMAIL')
        ) {
            return 'EMAIL';
        }

        // 4. OUTBOUND (Outbound Call)
        if (
            $svcCode === 'OUTBOUND_CALL'
            || $asmSvcCode === 'OUTBOUND_CALL'
            || str_contains($rawChan, 'OUTBOUND')
            || str_contains($rawChan, 'OUTBOND')
            || str_contains($srcLay, 'OUTBOUND')
            || str_contains($srcLay, 'OUTBOND')
            || str_contains($notes, 'LAYANAN: OUTBOND')
            || str_contains($notes, 'LAYANAN: OUTBOUND')
        ) {
            return 'OUTBOUND';
        }

        // 5. SOSMED vs DIGILIVE
        $ichatSub = $asm ? strtoupper(AutoDistributionEngineService::resolveIchatSubService($asm)) : '';
        $isSosmedSignal = $svcCode === 'SOCMED'
            || $asmSvcCode === 'SOCMED'
            || in_array($ichatSub, ['LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'], true)
            || str_contains($joined, 'SOCMED')
            || str_contains($joined, 'SOSMED')
            || str_contains($joined, 'SOCIAL MEDIA')
            || str_contains($joined, 'LAYANAN DM')
            || str_contains($joined, 'LAYANAN_DM')
            || str_contains($joined, 'COMMENT INSTAGRAM')
            || str_contains($joined, 'COMMENT_INSTAGRAM')
            || str_contains($joined, 'INSTAGRAM')
            || str_contains($joined, 'GOOGLE PLAY')
            || str_contains($joined, 'GOOGLE_PLAY')
            || str_contains($joined, 'PLAY STORE')
            || str_contains($joined, 'WHATSAPP')
            || str_contains($joined, 'TWITTER')
            || str_contains($joined, 'FACEBOOK');

        if ($isSosmedSignal) {
            return 'SOSMED';
        }

        if (
            $svcCode === 'DIGILIVE'
            || $asmSvcCode === 'DIGILIVE'
            || str_contains($rawChan, 'DIGILIVE')
            || str_contains($srcLay, 'I-CHAT')
            || str_contains($srcLay, 'ICHAT')
            || str_contains($srcLay, 'LIVE CHAT')
            || str_contains($notes, 'LAYANAN: I-CHAT')
            || !empty($record->ichat_ticket_id)
        ) {
            return 'DIGILIVE';
        }

        return 'INBOUND';
    }

    /**
     * Cocokkan pasangan Kategori + Sub-Kategori tiket ke salah satu row KATEGORI baku (atau buat key dinamis).
     */
    protected static function resolveReportMatrixCategoryDef($record, bool $isAssignment, array $canonLookup): array
    {
        $asm = $isAssignment ? ($record->assessment ?? null) : $record;
        $rawCat = strtoupper(trim((string)($isAssignment
            ? ($record->category_name ?: ($asm ? AutoDistributionEngineService::resolveCategoryName($asm) : 'INFORMASI'))
            : AutoDistributionEngineService::resolveCategoryName($asm))));

        if (!in_array($rawCat, ['INFORMASI', 'KELUHAN', 'GANGGUAN', 'PERMOHONAN'], true)) {
            if (str_contains($rawCat, 'GANGGUAN')) $rawCat = 'GANGGUAN';
            elseif (str_contains($rawCat, 'KELUHAN')) $rawCat = 'KELUHAN';
            elseif (str_contains($rawCat, 'PERMOHONAN')) $rawCat = 'PERMOHONAN';
            else $rawCat = 'INFORMASI';
        }

        $rawSub = strtoupper(trim((string)($isAssignment
            ? ($record->sub_category_name ?: ($asm ? AutoDistributionEngineService::resolveSubCategoryName($asm) : ''))
            : AutoDistributionEngineService::resolveSubCategoryName($asm))));

        $subClean = trim((string)preg_replace('/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]\s*/i', '', $rawSub));
        $subClean = trim((string)preg_replace('/\s+/', ' ', $subClean));
        if ($subClean === '' || in_array($subClean, ['-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA', 'BELUM TERKLASIFIKASI (ICRM)'], true)) {
            $subClean = 'LAIN - LAIN';
        }

        $normToken = static fn (string $s): string => preg_replace('/[\s\-\/_]+/', '', strtoupper(trim($s)));
        $subNoSpacePrefix = trim((string)preg_replace('/^' . preg_quote($rawCat, '/') . '\s+/i', '', $subClean));
        $subTok = $normToken($subClean);
        $subNoPrefixTok = $normToken($subNoSpacePrefix);
        $catSubTok = $normToken("{$rawCat} {$subClean}");

        foreach ($canonLookup as $def) {
            if ($def['category'] !== $rawCat) {
                continue;
            }
            if ($catSubTok === $normToken($def['label'])) {
                return ['key' => $def['key'], 'label' => $def['label'], 'category' => $rawCat, 'sub_category' => $def['sub_category'], 'is_canonical' => true];
            }
            foreach ($def['aliases'] as $alias) {
                $aliasTok = $normToken($alias);
                if ($subTok !== '' && ($subTok === $aliasTok || ($subNoPrefixTok !== '' && $subNoPrefixTok === $aliasTok))) {
                    return ['key' => $def['key'], 'label' => $def['label'], 'category' => $rawCat, 'sub_category' => $def['sub_category'], 'is_canonical' => true];
                }
            }
        }

        $dynLabel = "{$rawCat} {$subClean}";
        $dynKey = 'DYN_' . preg_replace('/[^A-Z0-9]+/', '_', $dynLabel);
        return [
            'key' => trim($dynKey, '_'),
            'label' => $dynLabel,
            'category' => $rawCat,
            'sub_category' => $subClean,
            'is_canonical' => false,
        ];
    }

    /**
     * Report & View Matrix of Category and Required Sub-Category Achievement per QA
     * serta Matriks Referensi KATEGORI TIKET SAMPLING QUALITY ASSURANCE (7 Layanan + JUMLAH).
     * GET /api/sampling/monitoring/sub-category-report?period=YYYY-MM
     */
    public function getSubCategoryReport(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $requiredTargets = $period->required_sub_category_targets ?: SamplingTargetEngineService::getDefaultRequiredSubCategoryTargets();
        $qaCustomRules = $period->qa_custom_category_rules ?: [];

        $qaNames = \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->orderBy('id', 'asc')
            ->pluck('name')
            ->toArray();

        if (empty($qaNames)) {
            $qaNames = SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->pluck('evaluator_name')
                ->toArray();
        }

        $assignments = SamplingAssignment::with(['assessment.subCategory', 'assessment.category', 'assessment.service', 'assessment.platform', 'service'])
            ->where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->get();

        $qaLookup = SamplingTargetEngineService::buildQaCanonicalLookup($qaNames);
        $qaMatrix = [];
        $summaryTotals = [
            'total_qa' => count($qaNames),
            'fully_achieved_qa' => 0,
            'unachieved_qa_count' => 0,
            'total_required_items' => count(array_filter($requiredTargets, fn($rt) => !isset($rt['enabled']) || $rt['enabled'])),
        ];

        foreach ($qaNames as $qaName) {
            $clean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $withSpace = str_replace('.', ' ', strtoupper(trim($qaName)));

            $qaRows = $assignments->filter(function ($a) use ($qaName, $clean, $withSpace) {
                $eName = strtoupper(trim((string)$a->evaluator_name));
                return $eName === strtoupper(trim($qaName))
                    || str_replace(' ', '.', $eName) === $clean
                    || str_replace('.', ' ', $eName) === $withSpace;
            });

            $catCounts = [
                'INFORMASI'  => ['total' => 0, 'completed' => 0],
                'KELUHAN'    => ['total' => 0, 'completed' => 0],
                'GANGGUAN'   => ['total' => 0, 'completed' => 0],
                'PERMOHONAN' => ['total' => 0, 'completed' => 0],
            ];

            foreach ($qaRows as $row) {
                $c = strtoupper(trim((string)($row->category_name ?: ($row->assessment ? AutoDistributionEngineService::resolveCategoryName($row->assessment) : 'INFORMASI'))));
                if (!isset($catCounts[$c])) {
                    $c = 'INFORMASI';
                }
                $catCounts[$c]['total']++;
                if ($row->status === 'COMPLETED') {
                    $catCounts[$c]['completed']++;
                }
            }

            $subResults = [];
            $unachievedItems = [];

            foreach ($requiredTargets as $rt) {
                if (isset($rt['enabled']) && !$rt['enabled']) continue;
                $key = $rt['key'] ?? strtoupper(str_replace(' ', '_', $rt['label'] ?? 'ITEM'));
                $label = $rt['label'] ?? $key;
                $cat = strtoupper(trim((string)($rt['category'] ?? 'INFORMASI')));
                $minTarget = max(1, (int)($rt['min_target'] ?? 5));
                $keywords = (array)($rt['keywords'] ?? [$label]);

                $assignedOrDoneCount = 0;
                $completedCount = 0;

                foreach ($qaRows as $row) {
                    $rowCat = strtoupper(trim((string)($row->category_name ?: ($row->assessment ? AutoDistributionEngineService::resolveCategoryName($row->assessment) : ''))));
                    if ($cat !== '' && $rowCat !== '' && $rowCat !== $cat) {
                        continue;
                    }
                    $subStr = strtoupper(trim((string)($row->sub_category_name ?: ($row->assessment?->subCategory?->name ?: ($row->assessment?->sub_category_name ?: '')))));
                    $sumStr = strtoupper(trim((string)($row->assessment?->summary ?? '')));
                    $notesStr = strtoupper(trim((string)($row->notes ?? '')));
                    $hay = "{$subStr} {$sumStr} {$notesStr}";

                    $matched = false;
                    foreach ($keywords as $kw) {
                        $kwUp = strtoupper(trim((string)$kw));
                        if ($kwUp !== '' && str_contains($hay, $kwUp)) {
                            $matched = true;
                            break;
                        }
                    }

                    if ($matched) {
                        $assignedOrDoneCount++;
                        if ($row->status === 'COMPLETED') {
                            $completedCount++;
                        }
                    }
                }

                $isAchieved = $assignedOrDoneCount >= $minTarget;
                $gap = max(0, $minTarget - $assignedOrDoneCount);

                $subResults[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'category' => $cat,
                    'min_target' => $minTarget,
                    'actual_total' => $assignedOrDoneCount,
                    'actual_completed' => $completedCount,
                    'gap' => $gap,
                    'status' => $isAchieved ? 'ACHIEVE' : 'BELUM_ACHIEVE',
                ];

                if (!$isAchieved) {
                    $unachievedItems[] = [
                        'key' => $key,
                        'label' => $label,
                        'category' => $cat,
                        'gap' => $gap,
                        'keyword' => $keywords[0] ?? $label,
                    ];
                }
            }

            if (empty($unachievedItems)) {
                $summaryTotals['fully_achieved_qa']++;
            } else {
                $summaryTotals['unachieved_qa_count']++;
            }

            $customRule = [];
            foreach ($qaCustomRules as $rQa => $rule) {
                $rClean = str_replace(' ', '.', strtoupper(trim((string)$rQa)));
                $rSpace = str_replace('.', ' ', strtoupper(trim((string)$rQa)));
                if (strcasecmp((string)$rQa, $qaName) === 0 || $rClean === $clean || $rSpace === $withSpace) {
                    $customRule = is_array($rule) ? $rule : [];
                    break;
                }
            }

            $qaMatrix[] = [
                'evaluator_name' => $qaName,
                'total_assigned' => $qaRows->count(),
                'total_completed' => $qaRows->where('status', 'COMPLETED')->count(),
                'category_counts' => $catCounts,
                'sub_categories' => $subResults,
                'unachieved_count' => count($unachievedItems),
                'unachieved_items' => $unachievedItems,
                'is_all_achieved' => empty($unachievedItems),
                'custom_rule' => [
                    'exclude_from_default' => (bool)($customRule['exclude_from_default'] ?? false),
                    'custom_categories' => $customRule['custom_categories'] ?? ['INFORMASI' => 5, 'KELUHAN' => 5, 'GANGGUAN' => 0, 'PERMOHONAN' => 0],
                    'custom_sub_categories' => $customRule['custom_sub_categories'] ?? [],
                ],
            ];
        }

        // Bangun Matriks Referensi KATEGORI TIKET SAMPLING QUALITY ASSURANCE
        // untuk 2 mode data: 'completed' (Q-Apps COMPLETED + QSF Matang non-CRM_RAW tanpa duplikasi) & 'bucket' (Semua Tiket Aktif Q-Apps + QSF)
        $canonDefs = self::getCanonicalTicketMatrixDefinitions();
        $channelCols = [
            ['key' => 'DIGILIVE', 'label' => 'DIGILIVE'],
            ['key' => 'EMAIL', 'label' => 'EMAIL'],
            ['key' => 'BACK_OFFICE', 'label' => 'BACK OFFICE'],
            ['key' => 'INBOUND', 'label' => 'INBOUND'],
            ['key' => 'SOSMED', 'label' => 'SOSMED'],
            ['key' => 'OUTBOUND', 'label' => 'OUTBOUND'],
            ['key' => 'EMAIL_OB', 'label' => 'EMAIL OB'],
        ];
        $channelKeys = array_column($channelCols, 'key');
        $emptyChannelRow = array_fill_keys($channelKeys, 0);

        $linkedAssessmentIds = $assignments->pluck('assessment_id')->filter()->map(fn($id) => (int)$id)->all();
        $linkedTicketKeys = [];
        foreach ($assignments as $asg) {
            if ($asg->status === 'COMPLETED') {
                foreach ([$asg->ticket_id, $asg->ichat_ticket_id, $asg->icrm_ticket_id] as $tk) {
                    $tClean = strtoupper(trim((string)$tk));
                    if ($tClean !== '' && $tClean !== '-') {
                        $linkedTicketKeys[$tClean] = true;
                    }
                }
            }
        }

        // Query mature outside-Q-Apps / QSF assessments using cross-DB SQLite/MySQL SUBSTR syntax
        $matureQsfAssessments = CaAssessment::with(['subCategory', 'category', 'service', 'platform'])
            ->where('source', '!=', 'CRM_RAW')
            ->whereNotNull('score_ca')
            ->where('score_ca', '>', 0)
            ->where(function ($q) use ($periodCode) {
                $q->where(DB::raw('SUBSTR(COALESCE(measurement_at, transaction_at), 1, 7)'), '=', $periodCode);
            })
            ->get()
            ->filter(function ($ca) use ($linkedAssessmentIds, $linkedTicketKeys) {
                if (in_array((int)$ca->id, $linkedAssessmentIds, true)) {
                    return false;
                }
                foreach ([$ca->ticket_id, $ca->ichat_ticket_id, $ca->icrm_ticket_id] as $tk) {
                    $tClean = strtoupper(trim((string)$tk));
                    if ($tClean !== '' && $tClean !== '-' && isset($linkedTicketKeys[$tClean])) {
                        return false;
                    }
                }
                return true;
            })
            ->values();

        $allCategoriesByKey = [];
        foreach ($canonDefs as $cd) {
            $allCategoriesByKey[$cd['key']] = [
                'key' => $cd['key'],
                'label' => $cd['label'],
                'category' => $cd['category'],
                'sub_category' => $cd['sub_category'],
                'is_canonical' => true,
            ];
        }

        $scopeBuckets = ['completed' => [], 'bucket' => []];
        $extraEvaluators = [];

        $accumulateRecord = function (string $scopeKey, string $qaCanon, string $catKey, string $chanKey) use (&$scopeBuckets, $emptyChannelRow) {
            if (!isset($scopeBuckets[$scopeKey]['all'][$catKey])) {
                $scopeBuckets[$scopeKey]['all'][$catKey] = $emptyChannelRow;
            }
            $scopeBuckets[$scopeKey]['all'][$catKey][$chanKey]++;

            if ($qaCanon !== '') {
                if (!isset($scopeBuckets[$scopeKey]['by_qa'][$qaCanon][$catKey])) {
                    $scopeBuckets[$scopeKey]['by_qa'][$qaCanon][$catKey] = $emptyChannelRow;
                }
                $scopeBuckets[$scopeKey]['by_qa'][$qaCanon][$catKey][$chanKey]++;
            }
        };

        foreach ($assignments as $asg) {
            $qaCanon = SamplingTargetEngineService::resolveCanonicalQaName((string)$asg->evaluator_name, $qaLookup);
            if ($qaCanon === '' && trim((string)$asg->evaluator_name) !== '') {
                $qaCanon = trim((string)$asg->evaluator_name);
                $extraEvaluators[$qaCanon] = true;
            }
            $chanKey = self::resolveReportMatrixChannelKey($asg, true);
            $catDef = self::resolveReportMatrixCategoryDef($asg, true, $canonDefs);
            if (!isset($allCategoriesByKey[$catDef['key']])) {
                $allCategoriesByKey[$catDef['key']] = $catDef;
            }
            $accumulateRecord('bucket', $qaCanon, $catDef['key'], $chanKey);
            if ($asg->status === 'COMPLETED') {
                $accumulateRecord('completed', $qaCanon, $catDef['key'], $chanKey);
            }
        }

        foreach ($matureQsfAssessments as $ca) {
            $rawQa = trim((string)($ca->qa_name ?? ''));
            $qaCanon = $rawQa !== '' ? SamplingTargetEngineService::resolveCanonicalQaName($rawQa, $qaLookup) : '';
            if ($qaCanon === '' && $rawQa !== '') {
                $qaCanon = $rawQa;
                $extraEvaluators[$qaCanon] = true;
            }
            $chanKey = self::resolveReportMatrixChannelKey($ca, false);
            $catDef = self::resolveReportMatrixCategoryDef($ca, false, $canonDefs);
            if (!isset($allCategoriesByKey[$catDef['key']])) {
                $allCategoriesByKey[$catDef['key']] = $catDef;
            }
            $accumulateRecord('completed', $qaCanon, $catDef['key'], $chanKey);
            $accumulateRecord('bucket', $qaCanon, $catDef['key'], $chanKey);
        }

        $finalEvaluators = array_values(array_unique(array_merge($qaNames, array_keys($extraEvaluators))));
        $categoryList = array_values($allCategoriesByKey);

        $finalizeScopeView = function (array $rawRowsByCatKey) use ($categoryList, $channelKeys, $emptyChannelRow): array {
            $rowsOut = [];
            $colTotals = $emptyChannelRow;
            $grandTotal = 0;

            foreach ($categoryList as $catDef) {
                $ck = $catDef['key'];
                $counts = $rawRowsByCatKey[$ck] ?? $emptyChannelRow;
                $rowTotal = 0;
                foreach ($channelKeys as $chk) {
                    $v = (int)($counts[$chk] ?? 0);
                    $counts[$chk] = $v;
                    $colTotals[$chk] += $v;
                    $rowTotal += $v;
                }
                $counts['JUMLAH'] = $rowTotal;
                $grandTotal += $rowTotal;
                $rowsOut[$ck] = $counts;
            }

            return [
                'total_sampling' => $grandTotal,
                'column_totals' => $colTotals,
                'rows' => $rowsOut,
            ];
        };

        $referenceScopes = [];
        foreach (['completed', 'bucket'] as $sKey) {
            $byQaOut = [];
            foreach ($finalEvaluators as $evName) {
                $byQaOut[$evName] = $finalizeScopeView($scopeBuckets[$sKey]['by_qa'][$evName] ?? []);
            }
            $referenceScopes[$sKey] = [
                'all' => $finalizeScopeView($scopeBuckets[$sKey]['all'] ?? []),
                'by_qa' => $byQaOut,
            ];
        }

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'summary' => $summaryTotals,
            'required_sub_category_targets' => $requiredTargets,
            'qa_matrix' => $qaMatrix,
            'reference_matrix' => [
                'title' => 'KATEGORI TIKET SAMPLING QUALITY ASSURANCE',
                'channels' => $channelCols,
                'evaluators' => $finalEvaluators,
                'categories' => $categoryList,
                'completed' => $referenceScopes['completed'],
                'bucket' => $referenceScopes['bucket'],
                'external_qsf_count' => $matureQsfAssessments->count(),
            ],
        ]);
    }

    /**
     * Save Sub-Category Checklist, Required Targets, and Per-QA Custom Exception Rules
     * POST /api/sampling/periods/{period}/sub-category-rules
     */
    public function saveSubCategoryRules(Request $request, string $period)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $periodModel = SamplingTargetEngineService::getOrCreatePeriod($period);

        if ($request->has('selected_sub_categories')) {
            $periodModel->selected_sub_categories = AutoDistributionEngineService::normalizeSubCategorySelections(
                $request->input('selected_sub_categories', [])
            );
        }

        if ($request->has('required_sub_category_targets')) {
            $periodModel->required_sub_category_targets = (array)$request->input('required_sub_category_targets', []);
        }

        if ($request->has('qa_custom_category_rules')) {
            $periodModel->qa_custom_category_rules = (array)$request->input('qa_custom_category_rules', []);
        }

        $periodModel->save();

        return response()->json([
            'success' => true,
            'message' => "Pengaturan Sub-Kategori & Pengecualian QA periode {$period} berhasil disimpan.",
            'data' => [
                'selected_sub_categories' => AutoDistributionEngineService::normalizeSubCategorySelections($periodModel->selected_sub_categories ?: []),
                'required_sub_category_targets' => $periodModel->required_sub_category_targets ?: SamplingTargetEngineService::getDefaultRequiredSubCategoryTargets(),
                'qa_custom_category_rules' => $periodModel->qa_custom_category_rules ?: [],
            ],
        ]);
    }

    /**
     * Get Kluster A, B, C, D from Master NAKER + Weekly Rotation & Per-QA Progress
     * GET /api/sampling/clusters?period=YYYY-MM
     */
    public function getCsoClusters(Request $request)
    {
        if ($err = $this->requireQaOrSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->query('period', now()->format('Y-m'));
        $halfKey = $request->query('half_period'); // optional: '2w_awal' | '2w_akhir'
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        $clusterData = SamplingTargetEngineService::getOrBuildCsoClusters($period);
        $underTeamData = SamplingTargetEngineService::getUnderTeamProgress($period, $halfKey ?: null);

        // Compute per-agent achieved count per QA for auto-ignore visibility
        $assignments = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('status', '!=', 'CANCELLED')
            ->select('evaluator_name', 'agent_id', 'status')
            ->get();

        $qaAgentCounts = [];
        foreach ($assignments as $a) {
            $qa = $a->evaluator_name;
            $agId = (int)$a->agent_id;
            if (!isset($qaAgentCounts[$qa])) $qaAgentCounts[$qa] = [];
            $qaAgentCounts[$qa][$agId] = ($qaAgentCounts[$qa][$agId] ?? 0) + 1;
        }

        $activeWeekKey = SamplingTargetEngineService::getActiveWeekKey(now());

        return response()->json([
            'success' => true,
            'period' => $periodCode,
            'active_week' => $activeWeekKey,
            'active_half' => $underTeamData['active_half'] ?? '2w_awal',
            'total_cso' => $clusterData['total_cso'] ?? 0,
            'under_team_count' => $underTeamData['total_under_team'] ?? 0,
            'external_bo_ob_count' => $underTeamData['total_external_bo_ob'] ?? 0,
            'clusters' => $clusterData['clusters'] ?? ['A' => [], 'B' => [], 'C' => [], 'D' => []],
            'rotation' => $clusterData['rotation'] ?? [],
            'qa_agent_counts' => $qaAgentCounts,
            'under_team' => $underTeamData,
            'cso_sampling_policy' => $period->cso_sampling_policy ?: [
                'target_per_qa' => SamplingTargetEngineService::DEFAULT_TARGET_PER_QA,
                'under_team_per_2w' => SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W,
                'mandatory_per_cso' => 1,
                'optional_max_per_cso' => 2,
                'forbid_third' => true,
                'schema_mode' => 'DEFAULT_145_2W',
            ],
        ]);
    }

    /**
     * Rebuild Under-Team / Kluster A, B, C, D from Master NAKER or Save Custom Weekly Rotation
     * POST /api/sampling/clusters/rebuild
     */
    public function rebuildCsoClusters(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $periodCode = $request->input('period', now()->format('Y-m'));
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);

        $forceRebuild = (bool)$request->input('force_rebuild', true);
        $clusterData = SamplingTargetEngineService::getOrBuildCsoClusters($period, $forceRebuild);
        $underTeamData = SamplingTargetEngineService::getUnderTeamProgress($period);

        if ($request->has('rotation') && is_array($request->input('rotation'))) {
            $clusterData['rotation'] = $request->input('rotation');
            $period->update(['cso_clusters' => $clusterData]);
        }

        return response()->json([
            'success' => true,
            'message' => "Under-Team Q-Apps ({$underTeamData['total_under_team']} CSO) & Master NAKER ({$clusterData['total_cso']} CSO) berhasil diperbarui.",
            'data' => $clusterData,
            'under_team' => $underTeamData,
        ]);
    }

    /**
     * Lookup existing iCRM ticket metadata in ca_assessments for iChat/Omni references
     * missing from the active day's ListTicketingRetail upload (e.g. cross-day A... incident refs).
     * POST /api/sampling/lookup-icrm-refs
     */
    public function lookupIcrmRefs(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $rawRefs = $request->input('refs', []);
        if (!is_array($rawRefs) || empty($rawRefs)) {
            return response()->json(['success' => true, 'matches' => (object)[]]);
        }

        $normalizedKeys = [];
        $keyAliases = [];
        foreach (array_slice($rawRefs, 0, 2000) as $ref) {
            $raw = strtoupper(trim((string)$ref));
            $clean = preg_replace('/[^A-Z0-9]/', '', $raw);
            if ($clean === '' || strlen($clean) < 5) continue;
            $normalizedKeys[$raw] = true;
            $normalizedKeys[$clean] = true;
            $keyAliases[$raw] = $clean;
            $keyAliases[$clean] = $clean;
        }

        if (empty($normalizedKeys)) {
            return response()->json(['success' => true, 'matches' => (object)[]]);
        }

        $searchKeys = array_keys($normalizedKeys);
        $placeholderSubs = [
            '', '-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA',
            'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)',
            'LIVECHAT', 'LIVE CHAT', 'BELUM TERKLASIFIKASI (ICRM)',
        ];

        $matches = [];
        foreach (array_chunk($searchKeys, 400) as $chunk) {
            $rows = CaAssessment::with(['category:id,name', 'subCategory:id,name'])
                ->where(function ($q) use ($chunk) {
                    $q->whereIn('ticket_id', $chunk)
                      ->orWhereIn('icrm_ticket_id', $chunk);
                })
                ->orderByDesc('id')
                ->get([
                    'id', 'ticket_id', 'icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id',
                    'category_id', 'sub_category_id', 'source', 'source_system', 'source_file',
                    'customer_name', 'customer_type', 'customer_idpel',
                    'customer_phone', 'summary', 'transaction_at',
                ]);

            foreach ($rows as $row) {
                $catName = AutoDistributionEngineService::resolveCategoryName($row);
                $subName = trim((string)($row->subCategory?->name ?? ''));
                $subUpper = strtoupper(preg_replace('/\s+/', ' ', $subName));
                if ($subName === '' || in_array($subUpper, $placeholderSubs, true)) {
                    continue;
                }

                $srcSys = strtoupper(trim((string)($row->source_system ?? '')));
                $srcFileUpper = strtoupper(trim((string)($row->source_file ?? '')));
                $isStandaloneIcrm = empty($row->ichat_ticket_id) && empty($row->omni_ticket_id)
                    && ($srcSys === 'ICRM' || $srcSys === 'CSC' || str_contains($srcFileUpper, 'LISTTICKETING') || str_contains($srcFileUpper, 'ICRM') || strtoupper(trim((string)$row->ticket_id)) === strtoupper(trim((string)$row->icrm_ticket_id)));
                $priority = $isStandaloneIcrm ? 3 : (!empty($row->customer_idpel) ? 2 : 1);

                $cleanIdpelVal = (!empty($row->customer_idpel) && $row->customer_idpel !== '-' && $row->customer_idpel !== '0')
                    ? trim((string)$row->customer_idpel)
                    : null;
                $cleanCustTypeVal = $cleanIdpelVal ? 'PELANGGAN' : ($row->customer_type ?: 'NON_PELANGGAN');

                $payload = [
                    'category_name' => $catName !== '' ? $catName : 'GANGGUAN',
                    'sub_category_name' => $subName,
                    'summary' => $row->summary,
                    'customer_name' => $row->customer_name,
                    'customer_type' => $cleanCustTypeVal,
                    'customer_idpel' => $cleanIdpelVal,
                    'customer_phone' => $row->customer_phone,
                    'transaction_at' => $row->transaction_at ? $row->transaction_at->format('Y-m-d H:i:s') : null,
                    '_priority' => $priority,
                ];

                foreach ([$row->ticket_id, $row->icrm_ticket_id] as $candId) {
                    $uId = strtoupper(trim((string)$candId));
                    $cId = preg_replace('/[^A-Z0-9]/', '', $uId);
                    foreach (array_filter([$uId, $cId]) as $k) {
                        if (!isset($normalizedKeys[$k])) continue;
                        if (!isset($matches[$k]) || $priority > ($matches[$k]['_priority'] ?? 0)) {
                            $matches[$k] = $payload;
                        }
                    }
                }
            }
        }

        foreach ($matches as $k => $v) {
            unset($matches[$k]['_priority']);
        }

        return response()->json([
            'success' => true,
            'matches' => empty($matches) ? (object)[] : $matches,
        ]);
    }
}


