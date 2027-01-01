<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesRoles;
use App\Models\Agent;
use App\Models\MonthlyTrend;
use App\Models\Notification;
use App\Models\TeamLeader;
use App\Models\Trainer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AgentRecapController extends Controller
{
    use AuthorizesRoles;

    // View 5: Rekap Rata-Rata Nilai Per Agent
    public function index(Request $request)
    {
        $period = $request->query('period');
        $search = $request->query('search');
        $channel = $request->query('channel');
        $tlId = $request->query('team_leader_id');
        $trainerId = $request->query('trainer_id');
        $sortBy = $request->query('sort_by', 'ca_score');
        $sortOrder = $request->query('sort_order', 'asc');

        $query = Agent::with(['teamLeader', 'trainer'])->where('evaluation_count', '>', 0);

        if ($period && $period !== 'all') {
            $query->where('period_month', $period);
        }

        if ($search) {
            $cleanSearch = trim($search);
            $query->where(function ($q) use ($cleanSearch) {
                $q->where('name', 'like', "%{$cleanSearch}%")
                    ->orWhere('nik', 'like', "%{$cleanSearch}%")
                    ->orWhere('channel', 'like', "%{$cleanSearch}%")
                    ->orWhere('status', 'like', "%{$cleanSearch}%")
                    ->orWhereHas('teamLeader', function ($tlQ) use ($cleanSearch) {
                        $tlQ->where('name', 'like', "%{$cleanSearch}%");
                    })
                    ->orWhereHas('trainer', function ($trnQ) use ($cleanSearch) {
                        $trnQ->where('name', 'like', "%{$cleanSearch}%");
                    });

                if (is_numeric($cleanSearch)) {
                    $numVal = (float)$cleanSearch;
                    $q->orWhereBetween('ca_score', [$numVal - 0.5, $numVal + 0.5])
                      ->orWhereBetween('fcr_score', [$numVal - 0.5, $numVal + 0.5]);
                }
            });
        }

        if ($channel && $channel !== 'all') {
            $chLower = strtolower(str_replace(['_', '-'], ' ', trim((string)$channel)));
            if (in_array($chLower, ['email', 'email inbound', 'emailinbound'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Email', 'Email Inbound', 'Email_Inbound'])
                      ->orWhere('channel', 'like', '%Email%');
                });
            } elseif (in_array($chLower, ['email outbound', 'email outbond', 'emailoutbound', 'outbound reguler', 'outbond reguler'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Email Outbound', 'Email Outbond', 'Email_Outbound', 'Outbound Reguler']);
                });
            } elseif (in_array($chLower, ['outbound call', 'outbond call', 'outboundcall', 'outbound', 'outbond'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Outbound Call', 'Outbond Call', 'Outbound', 'Outbound_Call']);
                });
            } elseif (in_array($chLower, ['back office', 'backoffice', 'back office', 'eskalasi bo', 'eskalasi_bo', 'ketepatan eskalasi bo', 'bo'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Back Office', 'BackOffice', 'Ketepatan Eskalasi BO', 'Back_Office', 'Eskalasi BO']);
                });
            } elseif (in_array($chLower, ['digilive', 'live chat', 'livechat', 'chat'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Digilive', 'Live Chat', 'LiveChat', 'Chat']);
                });
            } elseif (in_array($chLower, ['socmed', 'sosmed', 'social media', 'social_media'])) {
                $query->where(function ($q) {
                    $q->whereIn('channel', ['Socmed', 'Sosmed', 'Social Media']);
                });
            } else {
                $query->where(function ($q) use ($channel) {
                    $q->where('channel', $channel)->orWhere('channel', 'like', "%{$channel}%");
                });
            }
        }

        $tlNameReq = $request->query('team_leader_name');
        $trainerNameReq = $request->query('trainer_name');

        if ($tlId || $tlNameReq) {
            $matchedTlIds = [];
            if ($tlId && is_numeric($tlId)) {
                $matchedTlIds[] = (int)$tlId;
                $tlRecord = TeamLeader::find($tlId);
                if ($tlRecord) {
                    $empRecord = \App\Models\Employee::where('name', 'like', "%{$tlRecord->name}%")->first();
                    if ($empRecord) $matchedTlIds[] = $empRecord->id;
                }
            }
            if ($tlNameReq) {
                $cleanTl = trim($tlNameReq);
                $tlFound = TeamLeader::where('name', 'like', "%{$cleanTl}%")->pluck('id')->toArray();
                $empFound = \App\Models\Employee::where('name', 'like', "%{$cleanTl}%")->pluck('id')->toArray();
                $matchedTlIds = array_unique(array_merge($matchedTlIds, $tlFound, $empFound));
            }

            $query->where(function ($q) use ($matchedTlIds, $tlNameReq) {
                if (!empty($matchedTlIds)) {
                    $q->whereIn('team_leader_id', $matchedTlIds);
                }
                if ($tlNameReq) {
                    $cleanTl = trim($tlNameReq);
                    $q->orWhereHas('teamLeader', fn($tlQ) => $tlQ->where('name', 'like', "%{$cleanTl}%"));
                }
            });
        }

        if ($trainerId || $trainerNameReq) {
            $matchedTrnIds = [];
            if ($trainerId && is_numeric($trainerId)) {
                $matchedTrnIds[] = (int)$trainerId;
                $trnRecord = Trainer::find($trainerId);
                if ($trnRecord) {
                    $empRecord = \App\Models\Employee::where('name', 'like', "%{$trnRecord->name}%")->first();
                    if ($empRecord) $matchedTrnIds[] = $empRecord->id;
                }
            }
            if ($trainerNameReq) {
                $cleanTrn = trim($trainerNameReq);
                $trnFound = Trainer::where('name', 'like', "%{$cleanTrn}%")->pluck('id')->toArray();
                $empFound = \App\Models\Employee::where('name', 'like', "%{$cleanTrn}%")->pluck('id')->toArray();
                $matchedTrnIds = array_unique(array_merge($matchedTrnIds, $trnFound, $empFound));
            }

            $query->where(function ($q) use ($matchedTrnIds, $trainerNameReq) {
                if (!empty($matchedTrnIds)) {
                    $q->whereIn('trainer_id', $matchedTrnIds);
                }
                if ($trainerNameReq) {
                    $cleanTrn = trim($trainerNameReq);
                    $q->orWhereHas('trainer', fn($trnQ) => $trnQ->where('name', 'like', "%{$cleanTrn}%"));
                }
            });
        }

        if ($sortBy === 'name') {
            $query->orderBy('name', $sortOrder);
        } else {
            $query->orderBy($sortBy, $sortOrder);
        }

        $agents = $query->get();

        // Preload active Master NAKER assignments for instant live resolution
        $employeesWithAssignments = \App\Models\Employee::with(['currentAssignment.teamLeader', 'currentAssignment.trainer'])->get();
        $empByNameMap = [];
        $empBySipMap = [];
        $empBySipSpacedMap = [];
        $empByFirstLastMap = [];

        foreach ($employeesWithAssignments as $emp) {
            $norm = strtolower(str_replace(['.', ' ', '-', '_'], '', (string)$emp->name));
            $empByNameMap[$norm] = $emp;
            if ($emp->sip_id) {
                $rawSip = strtolower(trim((string)$emp->sip_id));
                $normSip = strtolower(str_replace(['.', ' ', '-', '_'], '', (string)$emp->sip_id));
                $empBySipMap[$rawSip] = $emp;
                $empBySipMap[$normSip] = $emp;
                $empBySipSpacedMap[strtoupper(str_replace('.', ' ', (string)$emp->sip_id))] = $emp;
                $empBySipSpacedMap[strtoupper((string)$emp->sip_id)] = $emp;
            }

            $parts = preg_split('/\s+/', strtoupper(trim((string)$emp->name)));
            if (count($parts) >= 2) {
                $fl = $parts[0] . ' ' . end($parts);
                $flNorm = strtolower(str_replace(['.', ' ', '-', '_'], '', $fl));
                $empByFirstLastMap[$flNorm] = $emp;
                $empByFirstLastMap[strtoupper($fl)] = $emp;
            }
        }

        $formatted = $agents->map(function ($agent) use ($empByNameMap, $empBySipMap, $empBySipSpacedMap, $empByFirstLastMap) {
            $tlName = ($agent->teamLeader && !in_array($agent->teamLeader->name, ['TL Umum', 'None', '-']))
                ? $agent->teamLeader->name
                : null;

            $trnName = ($agent->trainer && !in_array($agent->trainer->name, ['TRN Umum', 'None', '-']))
                ? $agent->trainer->name
                : null;

            $normName = strtolower(str_replace(['.', ' ', '-', '_'], '', (string)$agent->name));
            $normNik = strtolower(str_replace(['.', ' ', '-', '_'], '', (string)$agent->nik));
            $rawUpperName = strtoupper(trim((string)$agent->name));

            // Multi-tier Employee matching from ID SIP or Name
            $emp = null;
            if ($agent->nik && !str_starts_with($agent->nik, 'AGT-')) {
                $emp = $empBySipMap[strtolower(trim((string)$agent->nik))] ?? ($empBySipMap[$normNik] ?? null);
            }
            if (!$emp) {
                $emp = $empBySipMap[$normName]
                    ?? ($empBySipSpacedMap[$rawUpperName]
                    ?? ($empByNameMap[$normName]
                    ?? ($empByFirstLastMap[$normName]
                    ?? ($empByFirstLastMap[$rawUpperName] ?? null))));
            }

            $finalName = $agent->name;
            $finalNik = $agent->nik;

            if ($emp) {
                $finalName = $emp->name;
                if ($emp->sip_id && (str_starts_with((string)$agent->nik, 'AGT-') || empty($agent->nik))) {
                    $finalNik = $emp->sip_id;
                }
                if ((!$tlName || in_array($tlName, ['TL Umum', 'None', '-'])) && $emp->currentAssignment?->teamLeader?->name) {
                    $tlName = $emp->currentAssignment->teamLeader->name;
                }
                if ((!$trnName || in_array($trnName, ['TRN Umum', 'None', '-'])) && $emp->currentAssignment?->trainer?->name) {
                    $trnName = $emp->currentAssignment->trainer->name;
                }
            }

            return [
                'id' => $agent->id,
                'name' => $finalName,
                'nik' => $finalNik,
                'ca' => (float)$agent->ca_score,
                'ca_score' => (float)$agent->ca_score,
                'fcr' => (float)$agent->fcr_score,
                'fcr_score' => (float)$agent->fcr_score,
                'channel' => ($agent->channel === 'Email Inbound') ? 'Email' : ($agent->channel ?? 'Inbound'),
                'period_month' => $agent->period_month ?? '2026-08',
                'tl' => $tlName ?: 'TL Umum',
                'trainer' => $trnName ?: 'TRN Umum',
                'team_leader_name' => $tlName ?: 'TL Umum',
                'trainer_name' => $trnName ?: 'TRN Umum',
                'status' => $agent->status,
                'evaluations' => $agent->evaluation_count,
                'source_role' => $agent->source_role ?? 'supervisor',
                'imported_by' => $agent->imported_by ?? 'Supervisor',
                'avatar' => $agent->avatar,
            ];
        });

        // 1. Collect all distinct Team Leaders from active Master NAKER & actual Agent assessments
        $activeTlNames = \App\Models\Employee::where('status', 'active')
            ->where(function ($q) {
                $q->whereHas('currentAssignment.service', function ($sq) {
                    $sq->where('code', 'TEAM_LEADER');
                })->orWhere('sip_id', 'like', 'TL-%');
            })
            ->pluck('name');

        $teamLeaders = TeamLeader::where('is_active', true)
            ->where('name', '!=', 'TL Umum')
            ->where(function ($q) use ($activeTlNames) {
                $q->whereIn('name', $activeTlNames)
                  ->orWhereHas('agents');
            })
            ->orderBy('name')
            ->get()
            ->map(function ($tl) use ($period) {
                $q = Agent::where('team_leader_id', $tl->id)->where('evaluation_count', '>', 0);
                if ($period && $period !== 'all') {
                    $q->where('period_month', $period);
                }
                $agentCount = $q->count();
                return [
                    'id' => $tl->id,
                    'name' => $tl->name,
                    'agent_count' => $agentCount,
                ];
            })
            ->filter(function ($tl) {
                return $tl['agent_count'] > 0;
            })
            ->values();

        // 2. Collect all distinct Trainers from active Master NAKER & actual Agent assessments
        $activeTrnNames = \App\Models\Employee::where('status', 'active')
            ->where(function ($q) {
                $q->whereHas('currentAssignment.service', function ($sq) {
                    $sq->where('code', 'TRAINER');
                })->orWhere('sip_id', 'like', 'TRN-%');
            })
            ->pluck('name');

        $trainers = Trainer::where('is_active', true)
            ->where('name', '!=', 'TRN Umum')
            ->where(function ($q) use ($activeTrnNames) {
                $q->whereIn('name', $activeTrnNames)
                  ->orWhereHas('agents');
            })
            ->orderBy('name')
            ->get()
            ->map(function ($trn) use ($period) {
                $q = Agent::where('trainer_id', $trn->id)->where('evaluation_count', '>', 0);
                if ($period && $period !== 'all') {
                    $q->where('period_month', $period);
                }
                $agentCount = $q->count();
                return [
                    'id' => $trn->id,
                    'name' => $trn->name,
                    'agent_count' => $agentCount,
                ];
            })
            ->filter(function ($trn) {
                return $trn['agent_count'] > 0;
            })
            ->values();

        // 3. Distinct periods available in agents with real evaluations
        $monthFullNames = [
            '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
            '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
            '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
        ];

        $distinctPeriods = Agent::where('evaluation_count', '>', 0)->distinct()->orderByDesc('period_month')->pluck('period_month')->filter()->values();
        $periods = $distinctPeriods->map(function ($p) use ($monthFullNames) {
            $parts = explode('-', $p);
            $m = $parts[1] ?? '08';
            $y = $parts[0] ?? '2026';
            return [
                'value' => $p,
                'label' => ($monthFullNames[$m] ?? $m) . ' ' . $y
            ];
        });

        if ($periods->isEmpty()) {
            $periods = collect([
                ['value' => '2026-09', 'label' => 'September 2026']
            ]);
        }

        // 4. Distinct channels dynamically from Agent data
        $channels = Agent::distinct()->pluck('channel')->filter()->values();
        if ($channels->isEmpty()) {
            $channels = collect(['Inbound', 'Digilive', 'Socmed', 'Email', 'Email Outbound', 'Outbound Call', 'Back Office']);
        }

        return response()->json([
            'success' => true,
            'period' => $period,
            'periods' => $periods,
            'data' => $formatted,
            'total' => $formatted->count(),
            'teamLeaders' => $teamLeaders,
            'trainers' => $trainers,
            'channels' => $channels,
        ]);
    }

    /**
     * Preview & Audit Redundansi Data Excel (Dry-Run Sebelum Inject) menggunakan QsfImportService
     */
    public function previewExcel(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $rows = $request->input('data', []);
        $channel = $request->input('channel', 'Inbound');
        $fileName = $request->input('file_name', 'Report.xlsx');

        if (empty($rows)) {
            return response()->json([
                'success' => false,
                'message' => 'Data baris Excel kosong atau tidak dapat dibaca.'
            ], 422);
        }

        $importer = new \App\Services\QsfImportService();
        $result = $importer->preview($rows, $channel, $fileName);

        return response()->json($result);
    }

    /**
     * Injeksi Data ke Database Relasional menggunakan QsfImportService
     */
    public function importExcel(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $rows = $request->input('data', []);
        $channel = $request->input('channel', 'Inbound');
        $fileName = $request->input('file_name', 'Report.xlsx');
        $importMode = $request->input('import_mode', 'upsert');

        if (empty($rows)) {
            return response()->json([
                'success' => false,
                'message' => 'Data baris Excel kosong atau format tidak sesuai.'
            ], 422);
        }

        // Validasi Wajib: Master Data NAKER harus sudah diunggah untuk impor QSF
        if (\App\Models\Employee::count() === 0) {
            return response()->json([
                'success' => false,
                'code' => 'NAKER_DATA_REQUIRED',
                'message' => 'Injeksi data QSF ditolak: Master Data NAKER belum diunggah ke sistem. Silakan unggah berkas Master NAKER terlebih dahulu pada menu Input/Setting sebelum mengimpor data QSF layanan.'
            ], 422);
        }

        $importer = new \App\Services\QsfImportService();
        $result = $importer->import($rows, $channel, $fileName, $importMode, auth()->id());

        return response()->json($result);
    }

    /**
     * Detail Nilai Parameter untuk 1 Transaksi Assessment Tertentu
     */
    public function assessmentScores(Request $request, $id)
    {
        $assessment = \App\Models\CaAssessment::with([
            'site',
            'service',
            'category',
            'subCategory',
            'platform',
            'agent',
            'qa',
            'scores.parameter'
        ])->find($id);

        if (!$assessment) {
            return response()->json(['success' => false, 'message' => 'Assessment tidak ditemukan'], 404);
        }

        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);

        if ($isBlindToQa) {
            $assessment->qa_name = 'QA Evaluator (Terproteksi)';
            $assessment->evaluator_name = 'QA Evaluator (Terproteksi)';
            $assessment->created_by = null;
            if ($assessment->relationLoaded('qa')) {
                $assessment->setRelation('qa', (object)['id' => 0, 'name' => 'QA Evaluator (Terproteksi)', 'sip_id' => '***']);
            }
        }

        return response()->json([
            'success' => true,
            'assessment' => $assessment,
            'scores' => $assessment->scores->map(function ($s) {
                return [
                    'parameter_code' => $s->parameter ? $s->parameter->code : '-',
                    'parameter_name' => $s->parameter ? $s->parameter->name : '-',
                    'sequence' => $s->parameter ? $s->parameter->sequence : 1,
                    'score' => (float)$s->score,
                    'note' => $s->note
                ];
            })->sortBy('sequence')->values()
        ]);
    }

    /**
     * Daftar Parameter Master Berdasarkan Service
     */
    public function getServicesParameters(Request $request)
    {
        $serviceCode = $request->query('service');
        $query = \App\Models\Service::with(['parameters' => function ($q) {
            $q->orderBy('sequence');
        }]);

        if ($serviceCode && $serviceCode !== 'all') {
            $query->where('code', strtoupper($serviceCode));
        }

        $services = $query->get();

        return response()->json([
            'success' => true,
            'data' => $services
        ]);
    }

    /**
     * Input Manual Satu Per Satu dari Supervisor
     */
    public function storeManual(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'nik' => 'required|string|max:100',
            'ca_score' => 'required|numeric|min:0|max:100',
            'fcr_score' => 'nullable|numeric|min:0|max:100',
            'fcr' => 'nullable|string', // 'YA' | 'TIDAK'
            'channel' => 'required|string',
            'team_leader_name' => 'nullable|string',
            'trainer_name' => 'nullable|string',
            'evaluation_count' => 'nullable|integer|min:1',
            'is_bad_rating' => 'nullable|boolean',
            'csat_rating' => 'nullable|integer|min:1|max:5',
            'bad_rating_reason' => 'nullable|string|max:255',
            'ticket_id' => 'nullable|string|max:150',
            'summary' => 'nullable|string',
            'recommendation' => 'nullable|string',
            'qa_name' => 'nullable|string',
        ]);

        $tlName = $request->input('team_leader_name') ?: 'TL Umum';
        $trnName = $request->input('trainer_name') ?: 'TRN Umum';
        $periodMonth = $request->input('period_month', '2026-08');

        $tl = TeamLeader::firstOrCreate(
            ['name' => trim((string)$tlName)],
            ['code' => 'TL-' . strtoupper(Str::random(4)), 'is_active' => true]
        );

        $trn = Trainer::firstOrCreate(
            ['name' => trim((string)$trnName)],
            ['code' => 'TRN-' . strtoupper(Str::random(4)), 'is_active' => true]
        );

        $ca = floatval($request->ca_score);
        $fcr = $request->input('fcr_score') !== null ? floatval($request->fcr_score) : ($request->input('fcr') === 'YA' ? 100.0 : 0.0);
        $fcrString = $request->input('fcr') ?: ($fcr >= 100 ? 'YA' : 'TIDAK');
        $isBadRating = $request->boolean('is_bad_rating', false);
        $csatRating = $request->input('csat_rating') ? (int)$request->input('csat_rating') : null;
        $badRatingReason = $request->input('bad_rating_reason');

        $status = 'Meet Target';
        if ($ca >= 96) {
            $status = 'Exceed Target';
        } elseif ($ca < 85) {
            $status = 'Need Coaching';
        }

        $agent = Agent::updateOrCreate(
            ['nik' => trim($request->nik)],
            [
                'name' => trim($request->name),
                'ca_score' => $ca,
                'fcr_score' => $fcr,
                'channel' => $request->channel,
                'period_month' => $periodMonth,
                'team_leader_id' => $tl->id,
                'trainer_id' => $trn->id,
                'status' => $status,
                'evaluation_count' => intval($request->evaluation_count) ?: 1,
                'source_role' => 'supervisor',
                'imported_by' => $request->input('imported_by', 'Supervisor'),
            ]
        );

        // Find or create canonical Service
        $service = \App\Services\QsfImportService::detectService($request->channel);
        $site = \App\Models\Site::where('code', 'SMG')->first();
        $employee = \App\Models\Employee::where('sip_id', $agent->nik)->orWhere('name', $agent->name)->first();

        // Also inject into ca_assessments for deep dashboard & parameter linkage
        $ticketId = $request->input('ticket_id') ?: ('M-MANUAL-' . strtoupper(Str::random(8)));
        $idca = 'IDCA-' . strtoupper(Str::random(8));

        \App\Models\CaAssessment::create([
            'idca' => $idca,
            'ticket_id' => $ticketId,
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'employee_id' => $employee?->id,
            'service_id' => $service->id,
            'site_id' => $site?->id,
            'source_ca' => $service->name,
            'source_layanan' => $service->name,
            'score_ca' => $ca,
            'fcr' => $fcrString,
            'fcr_note' => $request->input('fcr_note'),
            'is_bad_rating' => $isBadRating,
            'csat_rating' => $csatRating,
            'bad_rating_reason' => $badRatingReason,
            'summary' => $request->input('summary'),
            'recommendation' => $request->input('recommendation'),
            'qa_name' => $request->input('qa_name', $request->user()?->name ?: 'Supervisor'),
            'transaction_at' => $request->input('transaction_at') ?: now(),
            'measurement_at' => $request->input('measurement_at') ?: now(),
            'source' => 'MANUAL_INPUT',
            'source_system' => 'MANUAL'
        ]);

        // Recalculate Monthly Trend for the month
        $monthNum = (int)date('n', strtotime($periodMonth . '-01'));
        $avgCA = Agent::where('period_month', $periodMonth)->avg('ca_score') ?: $ca;
        $avgFCR = Agent::where('period_month', $periodMonth)->avg('fcr_score') ?: $fcr;
        $totalCalls = Agent::where('period_month', $periodMonth)->sum('evaluation_count') ?: 1;

        MonthlyTrend::where('month_num', $monthNum)->update([
            'ca_score' => round($avgCA, 1),
            'fcr_score' => round($avgFCR, 1),
            'total_calls' => $totalCalls,
        ]);

        \App\Services\NotificationService::send([
            'title'      => 'Input Manual Evaluasi Disimpan',
            'message'    => "Penilaian CA ({$ca}%) & FCR ({$fcrString})" . ($isBadRating ? " [BAD RATING CSAT {$csatRating}]" : "") . " untuk agen {$agent->name} berhasil disimpan.",
            'type'       => 'system',
            'action_url' => '/rekap-agent',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Data evaluasi agen {$agent->name} berhasil disimpan!",
            'data' => $agent
        ]);
    }

    /**
     * Get 7 Channel QSF Summary Cards
     */
    public function getChannelSummary(Request $request)
    {
        $period = $request->query('period');
        $channels = ['Inbound', 'Digilive', 'Socmed', 'Email', 'Email Outbound', 'Outbound Call', 'Back Office'];
        $summary = [];

        foreach ($channels as $ch) {
            // 1. Service resolution
            $serviceIds = \App\Models\Service::where(function ($q) use ($ch) {
                $q->where('name', $ch);
                if ($ch === 'Email') {
                    $q->orWhereIn('name', ['Email Inbound', 'Email_Inbound']);
                } elseif ($ch === 'Email Outbound') {
                    $q->orWhereIn('name', ['Email_Outbound', 'Outbound Reguler']);
                } elseif ($ch === 'Outbound Call') {
                    $q->orWhereIn('name', ['Outbond Call', 'Outbound Reguler']);
                } elseif ($ch === 'Back Office') {
                    $q->orWhereIn('name', ['Ketepatan Eskalasi BO', 'Backoffice', 'Back Office']);
                }
            })->pluck('id');

            // 2. Agents query with real evaluations
            $agentsQ = Agent::where('evaluation_count', '>', 0)->where(function ($q) use ($ch) {
                $q->where('channel', $ch);
                if ($ch === 'Email') {
                    $q->orWhereIn('channel', ['Email Inbound', 'Email_Inbound']);
                } elseif ($ch === 'Email Outbound') {
                    $q->orWhereIn('channel', ['Email_Outbound', 'Outbound Reguler']);
                } elseif ($ch === 'Outbound Call') {
                    $q->orWhereIn('channel', ['Outbond Call', 'Outbound Reguler']);
                } elseif ($ch === 'Back Office') {
                    $q->orWhereIn('channel', ['Ketepatan Eskalasi BO', 'Back Office']);
                }
            });

            if ($period && $period !== 'all') {
                $agentsQ->where('period_month', $period);
            }

            $agents = $agentsQ->get();
            $agentCount = $agents->count();

            // 3. Assessments query (Strictly Processed / Matang QSF Data)
            $assessmentsQ = \App\Models\CaAssessment::whereIn('service_id', $serviceIds)
                ->where('source', '!=', 'CRM_RAW')
                ->whereNotNull('score_ca');
            if ($period && $period !== 'all') {
                $assessmentsQ->where(function ($q) use ($period) {
                    $q->whereRaw("LEFT(COALESCE(measurement_at, transaction_at), 7) = ?", [$period]);
                });
            }

            $assessmentCount = (clone $assessmentsQ)->count();
            $distinctAssessAgents = (clone $assessmentsQ)->distinct('agent_id')->whereNotNull('agent_id')->count('agent_id');

            $finalCount = max($agentCount, $distinctAssessAgents);
            $avgCa = $assessmentCount > 0 
                ? round((float)$assessmentsQ->avg('score_ca'), 1) 
                : ($agentCount > 0 ? round((float)$agents->avg('ca_score'), 1) : 0.0);
            $avgFcr = $agentCount > 0 ? round((float)$agents->avg('fcr_score'), 1) : 0.0;
            $totalEvals = max($assessmentCount, (int)$agents->sum('evaluation_count'));

            $hasData = ($finalCount > 0 || $assessmentCount > 0);

            $summary[] = [
                'channel' => $ch,
                'agent_count' => $finalCount,
                'assessment_count' => $assessmentCount,
                'avg_ca' => $avgCa,
                'avg_fcr' => $avgFcr,
                'total_evaluations' => $totalEvals,
                'has_data' => $hasData,
                'status' => $hasData ? 'Tersedia' : 'Belum Ada Data'
            ];
        }

        $totalAgentsQuery = Agent::where('evaluation_count', '>', 0);
        if ($period && $period !== 'all') {
            $totalAgentsQuery->where('period_month', $period);
        }

        return response()->json([
            'success' => true,
            'period' => $period ?: 'all',
            'total_all_agents' => $totalAgentsQuery->count(),
            'channels' => $summary
        ]);
    }

    // Clear agent & assessment data (Contextual & Mass Wipe Support)
    public function clearData(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        // NOTE (Point 9 Safeguard): Menu Real Monitoring (`real_monitorings`) tidak pernah disentuh/dihapus saat clearData atau Factory Reset.
        $target = $request->input('target', 'all'); // 'channel', 'current_channel', 'all_assessments', 'naker', 'sampling', 'all_system'
        $channel = $request->input('channel'); // e.g. 'Inbound', 'Digilive', 'Socmed', 'Email', 'Email Outbound', 'Outbound Call', 'Back Office', 'NAKER'
        $period = $request->input('period'); // optional period filter (YYYY-MM)

        \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        try {
            if ($target === 'channel' || ($target === 'current_channel' && $channel)) {
                if (strtoupper((string)$channel) === 'NAKER') {
                    // Clear NAKER Master Data
                    \App\Models\EmployeeAssignment::truncate();
                    \App\Models\Employee::truncate();
                    // Clean up non-supervisor/admin accounts created from naker
                    \App\Models\User::whereNotIn('role', ['supervisor', 'admin', 'superadmin'])->delete();
                    $message = 'Seluruh data Master NAKER dan relasi penugasan berhasil dikosongkan.';
                } elseif ($channel === 'all') {
                    // Clear all QSF assessments and agent recaps
                    if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                        \App\Models\AssessmentHistory::truncate();
                    }
                    if (\Illuminate\Support\Facades\Schema::hasTable('sip_import_rows')) {
                        \App\Models\SipImportRow::truncate();
                    }
                    \App\Models\SipImport::truncate();
                    \App\Models\CaAssessmentScore::truncate();
                    \App\Models\CaAssessment::truncate();
                    \App\Models\Agent::truncate();
                    \App\Models\EvaluatorSampling::truncate();

                    \App\Models\MonthlyTrend::query()->update([
                        'ca_score' => 0,
                        'fcr_score' => 0,
                        'total_calls' => 0,
                    ]);
                    $message = 'Seluruh data asesmen penilaian (7 Saluran) dan rekap agen berhasil dikosongkan.';
                } else {
                    $channelRaw = (string)$channel;
                    $channelClean = trim($channelRaw);
                    $channelLower = strtolower(str_replace(['_', '-'], ' ', $channelClean));

                    $canonicalChannel = 'Inbound';
                    $serviceNames = [];
                    $serviceCodes = [];
                    $agentChannels = [];

                    if (in_array($channelLower, ['email', 'email inbound', 'email_inbound', 'emailinbound'])) {
                        $canonicalChannel = 'Email';
                        $serviceNames = ['Email', 'Email Inbound', 'Email_Inbound'];
                        $serviceCodes = ['EMAIL_INBOUND', 'EMAIL'];
                        $agentChannels = ['Email', 'Email Inbound', 'Email_Inbound'];
                    } elseif (in_array($channelLower, ['email outbound', 'email outbond', 'email_outbound', 'emailoutbound', 'outbound reguler', 'outbond reguler'])) {
                        $canonicalChannel = 'Email Outbound';
                        $serviceNames = ['Email Outbound', 'Email Outbond', 'Email_Outbound'];
                        $serviceCodes = ['EMAIL_OUTBOUND', 'EMAIL_OUTBOND'];
                        $agentChannels = ['Email Outbound', 'Email Outbond', 'Email_Outbound', 'Outbound Reguler'];
                    } elseif (in_array($channelLower, ['outbound call', 'outbond call', 'outbound_call', 'outboundcall', 'outbound', 'outbond'])) {
                        $canonicalChannel = 'Outbound Call';
                        $serviceNames = ['Outbound Call', 'Outbond Call', 'Outbound', 'Outbound_Call'];
                        $serviceCodes = ['OUTBOUND_CALL', 'OUTBOUND'];
                        $agentChannels = ['Outbound Call', 'Outbond Call', 'Outbound'];
                    } elseif (in_array($channelLower, ['back office', 'backoffice', 'back_office', 'eskalasi bo', 'eskalasi_bo', 'ketepatan eskalasi bo', 'bo'])) {
                        $canonicalChannel = 'Back Office';
                        $serviceNames = ['Back Office', 'BackOffice', 'Ketepatan Eskalasi BO', 'Back_Office', 'Eskalasi BO'];
                        $serviceCodes = ['BACK_OFFICE', 'BO'];
                        $agentChannels = ['Back Office', 'BackOffice', 'Ketepatan Eskalasi BO', 'Back_Office'];
                    } elseif (in_array($channelLower, ['digilive', 'live chat', 'livechat', 'chat'])) {
                        $canonicalChannel = 'Digilive';
                        $serviceNames = ['Digilive', 'Live Chat', 'LiveChat', 'Chat'];
                        $serviceCodes = ['DIGILIVE'];
                        $agentChannels = ['Digilive', 'Live Chat', 'LiveChat', 'Chat'];
                    } elseif (in_array($channelLower, ['socmed', 'sosmed', 'social media', 'social_media'])) {
                        $canonicalChannel = 'Socmed';
                        $serviceNames = ['Socmed', 'Sosmed', 'Social Media'];
                        $serviceCodes = ['SOCMED'];
                        $agentChannels = ['Socmed', 'Sosmed', 'Social Media'];
                    } else {
                        $canonicalChannel = 'Inbound';
                        $serviceNames = ['Inbound', 'Inbound Call', 'Voice', 'Inbound_Call'];
                        $serviceCodes = ['INBOUND'];
                        $agentChannels = ['Inbound', 'Inbound Call', 'Voice'];
                    }

                    // Find service IDs
                    $serviceIds = \App\Models\Service::whereIn('name', $serviceNames)
                        ->orWhereIn('code', $serviceCodes)
                        ->pluck('id')
                        ->toArray();

                    // 1. Delete CaAssessment and CaAssessmentScore
                    $assessmentQuery = \App\Models\CaAssessment::query();
                    $assessmentQuery->where(function ($q) use ($serviceIds, $serviceNames, $canonicalChannel) {
                        if (!empty($serviceIds)) {
                            $q->whereIn('service_id', $serviceIds);
                        }
                        $q->orWhereIn('source_layanan', $serviceNames)
                          ->orWhere('source_layanan', 'like', "%{$canonicalChannel}%")
                          ->orWhere('source_file', 'like', "%{$canonicalChannel}%");
                    });

                    if ($period && $period !== 'all') {
                        $assessmentQuery->where(function ($q) use ($period) {
                            $q->whereRaw("LEFT(COALESCE(measurement_at, transaction_at, imported_at, created_at), 7) = ?", [$period]);
                        });
                    }

                    $assessmentIds = $assessmentQuery->pluck('id')->toArray();
                    if (!empty($assessmentIds)) {
                        if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                            \App\Models\AssessmentHistory::whereIn('assessment_id', $assessmentIds)->delete();
                        }
                        \App\Models\CaAssessmentScore::whereIn('assessment_id', $assessmentIds)->delete();
                        \App\Models\CaAssessment::whereIn('id', $assessmentIds)->delete();
                    }

                    // 2. Delete Agent records
                    $agentQuery = \App\Models\Agent::query();
                    $agentQuery->where(function ($q) use ($agentChannels, $canonicalChannel) {
                        $q->whereIn('channel', $agentChannels)
                          ->orWhere('channel', 'like', "%{$canonicalChannel}%");
                    });
                    if ($period && $period !== 'all') {
                        $agentQuery->where('period_month', $period);
                    }
                    $agentQuery->delete();

                    // 3. Delete SipImport & SipImportRows
                    $sipImportQuery = \App\Models\SipImport::query();
                    $sipImportQuery->where(function ($q) use ($serviceIds, $canonicalChannel) {
                        if (!empty($serviceIds)) {
                            $q->whereIn('service_id', $serviceIds);
                        }
                        $q->orWhere('file_name', 'like', "%{$canonicalChannel}%");
                    });
                    $sipImportIds = $sipImportQuery->pluck('id')->toArray();
                    if (!empty($sipImportIds)) {
                        if (\Illuminate\Support\Facades\Schema::hasTable('sip_import_rows')) {
                            \App\Models\SipImportRow::whereIn('import_id', $sipImportIds)->delete();
                        }
                        \App\Models\SipImport::whereIn('id', $sipImportIds)->delete();
                    }

                    // 4. Delete ImportBatches, ImportRows, ImportLogs if exists
                    if (\Illuminate\Support\Facades\Schema::hasTable('import_batches')) {
                        $profileIds = [];
                        if (\Illuminate\Support\Facades\Schema::hasTable('import_profiles')) {
                            $profileQuery = \App\Models\ImportProfile::query();
                            if (!empty($serviceIds)) {
                                $profileQuery->whereIn('service_id', $serviceIds);
                            }
                            $profileQuery->orWhere('code', 'like', "%{$canonicalChannel}%")
                                         ->orWhere('name', 'like', "%{$canonicalChannel}%");
                            $profileIds = $profileQuery->pluck('id')->toArray();
                        }

                        $batchQuery = \App\Models\ImportBatch::query();
                        $batchQuery->where(function ($q) use ($profileIds, $canonicalChannel) {
                            if (!empty($profileIds)) {
                                $q->whereIn('import_profile_id', $profileIds);
                            }
                            $q->orWhere('original_filename', 'like', "%{$canonicalChannel}%");
                        });
                        $batchIds = $batchQuery->pluck('id')->toArray();
                        if (!empty($batchIds)) {
                            if (\Illuminate\Support\Facades\Schema::hasTable('import_rows')) {
                                \App\Models\ImportRow::whereIn('import_batch_id', $batchIds)->delete();
                            }
                            if (\Illuminate\Support\Facades\Schema::hasTable('import_logs')) {
                                \App\Models\ImportLog::whereIn('import_batch_id', $batchIds)->delete();
                            }
                            \App\Models\ImportBatch::whereIn('id', $batchIds)->delete();
                        }
                    }

                    // 5. Recalculate MonthlyTrend if all data is cleared
                    $remainingAssessmentsCount = \App\Models\CaAssessment::count();
                    if ($remainingAssessmentsCount === 0 && \App\Models\Agent::count() === 0) {
                        \App\Models\MonthlyTrend::query()->update([
                            'ca_score' => 0,
                            'fcr_score' => 0,
                            'total_calls' => 0,
                        ]);
                    }

                    $message = "Seluruh data penilaian untuk saluran [{$canonicalChannel}] berhasil dikosongkan.";
                }
            } elseif ($target === 'naker') {
                \App\Models\EmployeeAssignment::truncate();
                \App\Models\Employee::truncate();
                \App\Models\User::whereNotIn('role', ['supervisor', 'admin', 'superadmin'])->delete();
                $message = 'Seluruh data Master NAKER dan akun yang diinjeksi berhasil dikosongkan.';
            } elseif ($target === 'sampling') {
                $forceWipeLocks = $request->boolean('force_wipe_target_locks', false);
                if ($forceWipeLocks) {
                    \App\Models\SamplingAssignment::truncate();
                    \App\Models\SamplingTargetCso::truncate();
                    \App\Models\SamplingTarget::truncate();
                    \App\Models\SamplingQaAttendance::truncate();
                    \App\Models\SamplingQuotaRequest::truncate();
                    \App\Models\SamplingReassignmentLog::truncate();
                    $message = 'Seluruh data antrean, target sampling, dan lock Target CSO berhasil dikosongkan sepenuhnya.';
                } else {
                    \App\Models\SamplingAssignment::whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                        ->update([
                            'status'     => 'CANCELLED',
                            'notes'      => \Illuminate\Support\Facades\DB::raw("CONCAT(COALESCE(notes, ''), ' | Dikosongkan dari Settings')"),
                            'updated_at' => now(),
                        ]);
                    foreach (\App\Models\SamplingPeriod::pluck('period_code') as $pc) {
                        \App\Services\Sampling\SamplingTargetEngineService::syncActuals($pc);
                    }
                    $message = 'Antrean aktif sampling berhasil dikosongkan. Histori COMPLETED dan slot Target 1/2 CSO tetap melekat (aman dari reset ke 0).';
                }
            } elseif ($target === 'all_assessments') {
                if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                    \App\Models\AssessmentHistory::truncate();
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('sip_import_rows')) {
                    \App\Models\SipImportRow::truncate();
                }
                \App\Models\SipImport::truncate();
                \App\Models\CaAssessmentScore::truncate();
                \App\Models\CaAssessment::truncate();
                \App\Models\Agent::truncate();
                \App\Models\EvaluatorSampling::truncate();

                \App\Models\MonthlyTrend::query()->update([
                    'ca_score' => 0,
                    'fcr_score' => 0,
                    'total_calls' => 0,
                ]);
                $message = 'Seluruh data asesmen penilaian (7 Saluran) dan rekap agen berhasil dikosongkan.';
            } else {
                // 'all_system' / 'all' - Full Factory Reset
                if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                    \App\Models\AssessmentHistory::truncate();
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('sip_import_rows')) {
                    \App\Models\SipImportRow::truncate();
                }
                \App\Models\SipImport::truncate();
                \App\Models\CaAssessmentScore::truncate();
                \App\Models\CaAssessment::truncate();
                \App\Models\Agent::truncate();
                \App\Models\EmployeeAssignment::truncate();
                \App\Models\Employee::truncate();
                \App\Models\EvaluatorSampling::truncate();
                \App\Models\SamplingAssignment::truncate();
                \App\Models\SamplingTargetCso::truncate();
                \App\Models\SamplingTarget::truncate();
                \App\Models\SamplingQaAttendance::truncate();
                \App\Models\SamplingQuotaRequest::truncate();
                \App\Models\SamplingReassignmentLog::truncate();

                \App\Models\MonthlyTrend::query()->update([
                    'ca_score' => 0,
                    'fcr_score' => 0,
                    'total_calls' => 0,
                ]);

                // Clean non-admin users
                \App\Models\User::whereNotIn('role', ['supervisor', 'admin', 'superadmin'])->delete();

                $message = 'Seluruh data sistem (Asesmen, Master NAKER, Akun Personel, & Sampling) berhasil dikosongkan sepenuhnya.';
            }

            \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=1;');

            \App\Services\NotificationService::send([
                'title'       => 'Pengosongan Data Berhasil',
                'message'     => $message,
                'type'        => 'system',
                'action_url'  => '/settings',
                'target_role' => 'supervisor',
            ]);

            return response()->json([
                'success' => true,
                'target'  => $target,
                'channel' => $channel,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=1;');
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengosongkan data: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Hapus data nilai agen spesifik (satuan) pada saluran tertentu atau seluruh asesmennya
     */
    public function destroyAgent(Request $request, $id)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $channel = $request->input('channel');
            $agent = Agent::find($id);

            if (!$agent) {
                return response()->json([
                    'success' => false,
                    'message' => "Data agen dengan ID {$id} tidak ditemukan."
                ], 404);
            }

            $agentName = $agent->name;
            $agentNik = $agent->nik;

            // Query seluruh asesmen untuk agent ini
            $asmQuery = \App\Models\CaAssessment::where('agent_id', $agent->id);
            if ($channel && $channel !== 'all') {
                $service = \App\Services\QsfImportService::detectService($channel);
                if ($service) {
                    $asmQuery->where('service_id', $service->id);
                }
            }

            $asmIds = $asmQuery->pluck('id')->toArray();
            $deletedAssessments = 0;
            if (!empty($asmIds)) {
                \App\Models\CaAssessmentScore::whereIn('assessment_id', $asmIds)->delete();
                if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                    \App\Models\AssessmentHistory::whereIn('assessment_id', $asmIds)->delete();
                }
                $deletedAssessments = \App\Models\CaAssessment::whereIn('id', $asmIds)->delete();
            }

            // Cek apakah agen masih memiliki asesmen di kanal lain
            $remainingCount = \App\Models\CaAssessment::where('agent_id', $agent->id)->whereNotNull('score_ca')->count();
            if ($remainingCount > 0) {
                $agg = \App\Models\CaAssessment::where('agent_id', $agent->id)
                    ->where('source', 'QSF')
                    ->whereNotNull('score_ca')
                    ->selectRaw("AVG(score_ca) as avg_ca, COUNT(*) as total_eval, SUM(CASE WHEN UPPER(TRIM(fcr)) = 'YA' THEN 1 ELSE 0 END) as fcr_yes_count")
                    ->first();

                $avgCa = (float)($agg?->avg_ca ?? 0);
                $totalEval = (int)($agg?->total_eval ?? 0);
                $avgFcr = $totalEval > 0 ? (($agg->fcr_yes_count / $totalEval) * 100) : 0;

                $status = 'Meet Target';
                if ($avgCa >= 96) $status = 'Exceed Target';
                elseif ($avgCa < 85) $status = 'Need Coaching';

                $agent->update([
                    'ca_score'         => round($avgCa, 1),
                    'fcr_score'        => round($avgFcr, 1),
                    'evaluation_count' => $totalEval,
                    'status'           => $status
                ]);
            } else {
                // Jika tidak ada asesmen tersisa, cek apakah agent ada di Master NAKER
                $isNaker = $agentNik ? \App\Models\Employee::where('sip_id', $agentNik)->exists() : false;
                if (!$isNaker && str_starts_with((string)$agentNik, 'AGT-')) {
                    $agent->delete();
                } else {
                    $agent->update([
                        'ca_score'         => 0,
                        'fcr_score'        => 0,
                        'evaluation_count' => 0,
                        'status'           => 'Need Coaching'
                    ]);
                }
            }

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Data nilai agen \"{$agentName}\" berhasil dihapus ({$deletedAssessments} transaksi asesmen dibersihkan)."
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => "Gagal menghapus data agen: " . $e->getMessage()
            ], 500);
        }
    }
}

