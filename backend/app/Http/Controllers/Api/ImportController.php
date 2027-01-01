<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesRoles;
use App\Models\CaAssessment;
use App\Models\CaParameter;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\ImportBatch;
use App\Models\ImportProfile;
use App\Models\ImportRow;
use App\Models\Service;
use App\Services\NakerImportService;
use App\Services\QsfImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ImportController extends Controller
{
    use AuthorizesRoles;

    protected NakerImportService $nakerService;
    protected QsfImportService $qsfService;

    public function __construct(NakerImportService $nakerService, QsfImportService $qsfService)
    {
        $this->nakerService = $nakerService;
        $this->qsfService = $qsfService;
    }

    /**
     * Daftar Import Profiles yang didukung sistem
     */
    public function getProfiles()
    {
        $profiles = ImportProfile::with('service')
            ->where('status', true)
            ->orderByRaw("FIELD(import_type, 'NAKER', 'QSF')")
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $profiles
        ]);
    }

    /**
     * Preview dan Validasi Excel sebelum injeksi
     */
    public function preview(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        try {
            $request->validate([
                'profile_code' => 'nullable|string',
                'import_type' => 'nullable|string',
                'rows' => 'required|array',
                'file_name' => 'nullable|string',
                'channel' => 'nullable|string',
            ]);

            $profileCode = $request->input('profile_code');
            $importType = $request->input('import_type');
            $rows = $request->input('rows', []);
            $fileName = $request->input('file_name', 'Import.xlsx');
            $channel = $request->input('channel', 'Inbound');

            $lowerFile = strtolower($fileName);
            $isNaker = $importType === 'NAKER'
                || str_starts_with($profileCode ?? '', 'NAKER')
                || str_contains($lowerFile, 'naker')
                || str_contains($lowerFile, 'ploting')
                || str_contains($lowerFile, 'plotting')
                || str_contains($lowerFile, 'tenaga kerja')
                || str_contains($lowerFile, 'karyawan')
                || $channel === 'NAKER';

            if ($isNaker) {
                $result = $this->nakerService->preview($rows, $fileName);
                return response()->json($result);
            }

            // QSF or CRM_RAW Import Preview
            $resolvedImportType = $importType ?: (str_contains(strtolower($fileName), 'listticketing') || str_contains(strtolower($fileName), 'retail') ? 'CRM_RAW' : 'QSF');
            $result = $this->qsfService->preview($rows, $channel, $fileName, $resolvedImportType);
            return response()->json($result);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Import preview failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal membaca pratinjau berkas: ' . $e->getMessage(),
                'error_detail' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Eksekusi Injeksi Data ke Database
     */
    public function process(Request $request)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        try {
            $request->validate([
                'profile_code' => 'nullable|string',
                'import_type' => 'nullable|string',
                'rows' => 'required|array',
                'file_name' => 'nullable|string',
                'channel' => 'nullable|string',
                'import_mode' => 'nullable|string',
                'period_month' => 'nullable|string',
            ]);

            $profileCode = $request->input('profile_code');
            $importType = $request->input('import_type');
            $rows = $request->input('rows', []);
            $fileName = $request->input('file_name', 'Import.xlsx');
            $channel = $request->input('channel', 'Inbound');
            $importMode = $request->input('import_mode', 'upsert');
            $userId = $request->user()?->id;

            $resolvedImportType = $importType ?: (str_contains(strtolower($fileName), 'listticketing') || str_contains(strtolower($fileName), 'retail') || $channel === 'Auto' ? 'CRM_RAW' : 'QSF');

            $batchOptions = [
                'is_first_batch' => $request->boolean('is_first_batch', true),
                'is_last_batch' => $request->boolean('is_last_batch', true),
                'batch_index' => (int)$request->input('batch_index', 1),
                'total_batches' => (int)$request->input('total_batches', 1),
                'import_id' => $request->input('import_id') ?: $request->input('batch_id'),
                'batch_id' => $request->input('batch_id') ?: $request->input('import_id'),
                'total_expected_rows' => $request->input('total_expected_rows') ? (int)$request->input('total_expected_rows') : null,
                'import_type' => $resolvedImportType,
                'period_month' => $request->input('period_month'),
            ];

            $lowerFile = strtolower($fileName);
            $isNaker = $importType === 'NAKER'
                || str_starts_with($profileCode ?? '', 'NAKER')
                || str_contains($lowerFile, 'naker')
                || str_contains($lowerFile, 'ploting')
                || str_contains($lowerFile, 'plotting')
                || str_contains($lowerFile, 'tenaga kerja')
                || str_contains($lowerFile, 'karyawan')
                || $channel === 'NAKER';

            if ($isNaker) {
                $result = $this->nakerService->import($rows, $fileName, $importMode, $userId, $batchOptions);
                return response()->json($result);
            }

            // Validasi: Cegah impor QSF jika Master NAKER belum ada
            if ($resolvedImportType === 'QSF' && \App\Models\Employee::count() === 0) {
                return response()->json([
                    'success' => false,
                    'code' => 'NAKER_DATA_REQUIRED',
                    'message' => 'Injeksi data QSF ditolak: Master Data NAKER belum diunggah ke sistem. Silakan unggah berkas Master NAKER terlebih dahulu pada menu Input/Setting sebelum mengimpor data QSF layanan.'
                ], 422);
            }

            // QSF or CRM_RAW Import
            $result = $this->qsfService->import($rows, $channel, $fileName, $importMode, $userId, $batchOptions);
            return response()->json($result);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Import process failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses injeksi data: ' . $e->getMessage(),
                'error_detail' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Riwayat Sesi Import (Import History) — Menggabungkan sesi QSF (7 Saluran) & Master NAKER
     */
    public function getHistory(Request $request)
    {
        $page = max(1, (int)$request->input('page', 1));
        $perPage = max(1, (int)$request->input('per_page', 20));
        $typeFilter = $request->input('type', 'all'); // 'all', 'QSF', 'NAKER'
        $search = strtolower(trim((string)$request->input('search', '')));

        $formatDate = function ($val) {
            if (!$val) return null;
            if ($val instanceof \DateTimeInterface) {
                return $val->format('Y-m-d H:i:s');
            }
            return (string)$val;
        };

        // 1. Ambil riwayat QSF dari tabel sip_imports
        $sipImports = \App\Models\SipImport::with(['service', 'user'])
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($s) use ($formatDate) {
                $chName = $s->service ? $s->service->name : 'Inbound';
                return [
                    'id'            => 'QSF-' . $s->id,
                    'raw_id'        => $s->id,
                    'type'          => 'QSF',
                    'file_name'     => $s->file_name ?: "QSF_{$chName}.xlsx",
                    'channel'       => $chName,
                    'service_code'  => $s->service ? $s->service->code : 'INBOUND',
                    'total_rows'    => (int)$s->total_rows,
                    'success_rows'  => (int)$s->success_rows,
                    'failed_rows'   => (int)$s->failed_rows,
                    'status'        => $s->status ?: 'completed',
                    'uploader_name' => $s->user ? $s->user->name : 'Supervisor',
                    'started_at'    => $formatDate($s->started_at) ?: $formatDate($s->created_at),
                    'completed_at'  => $formatDate($s->completed_at) ?: $formatDate($s->updated_at),
                    'created_at'    => $s->created_at ? ($s->created_at instanceof \DateTimeInterface ? $s->created_at->toISOString() : (string)$s->created_at) : null,
                ];
            });

        // 2. Ambil riwayat NAKER / Ticketing dari tabel import_batches
        $nakerBatches = \App\Models\ImportBatch::with(['profile', 'uploader'])
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($b) use ($formatDate) {
                $isNaker = ($b->profile && $b->profile->import_type === 'NAKER') || str_contains(strtolower($b->original_filename ?: ''), 'naker') || str_contains(strtolower($b->profile?->name ?: ''), 'naker');
                $chName = $isNaker ? 'Master NAKER' : ($b->profile ? $b->profile->channel : 'Ticketing');
                return [
                    'id'            => 'BATCH-' . $b->id,
                    'raw_id'        => $b->id,
                    'type'          => $isNaker ? 'NAKER' : 'TICKETING',
                    'file_name'     => $b->original_filename ?: "Import-{$b->id}.xlsx",
                    'channel'       => $chName,
                    'service_code'  => $isNaker ? 'NAKER' : ($b->profile ? $b->profile->code : 'RAW_TICKETING'),
                    'total_rows'    => (int)$b->total_rows,
                    'success_rows'  => (int)$b->success_rows,
                    'failed_rows'   => (int)$b->failed_rows,
                    'status'        => $b->status ?: 'completed',
                    'uploader_name' => $b->uploader ? $b->uploader->name : 'Supervisor',
                    'started_at'    => $formatDate($b->started_at) ?: $formatDate($b->created_at),
                    'completed_at'  => $formatDate($b->completed_at) ?: $formatDate($b->updated_at),
                    'created_at'    => $b->created_at ? ($b->created_at instanceof \DateTimeInterface ? $b->created_at->toISOString() : (string)$b->created_at) : null,
                ];
            });

        // 3. Gabungkan dan urutkan berdasarkan waktu mulai / pembuatan terbaru
        $merged = $sipImports->concat($nakerBatches)->sortByDesc(function ($item) {
            return $item['started_at'] ?? $item['created_at'] ?? '';
        })->values();

        if ($typeFilter && $typeFilter !== 'all') {
            $merged = $merged->filter(fn($item) => $item['type'] === $typeFilter)->values();
        }

        if ($search !== '') {
            $merged = $merged->filter(function ($item) use ($search) {
                return str_contains(strtolower((string)($item['file_name'] ?? '')), $search)
                    || str_contains(strtolower((string)($item['channel'] ?? '')), $search)
                    || str_contains(strtolower((string)($item['uploader_name'] ?? '')), $search)
                    || str_contains(strtolower((string)($item['type'] ?? '')), $search);
            })->values();
        }

        $total = $merged->count();
        $paginated = $merged->forPage($page, $perPage)->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'current_page' => $page,
                'data'         => $paginated,
                'total'        => $total,
                'per_page'     => $perPage,
                'last_page'    => max(1, (int)ceil($total / $perPage)),
            ]
        ]);
    }

    /**
     * Detail Error Baris untuk Batch Tertentu
     */
    public function getErrors($batchId)
    {
        $batch = ImportBatch::with('profile')->findOrFail($batchId);
        $errorRows = ImportRow::where('import_batch_id', $batchId)
            ->whereIn('status', ['failed', 'warning', 'duplicate'])
            ->get();

        return response()->json([
            'success' => true,
            'batch' => $batch,
            'errors' => $errorRows
        ]);
    }

    /**
     * Export Master Data NAKER ke format rows JSON (frontend generate XLSX)
     * Sesuai Roadmap §8 Mapping NAKER ke Database + §28 Contoh Import Profile
     * Kolom: NO, NAMA, JK, LAYANAN, TEAM TL, TRAINER, SITE, ID SIP
     */
    public function exportNaker(Request $request)
    {
        $search = $request->input('search');
        $service = $request->input('service');
        $subService = $request->input('sub_service');
        $gender = $request->input('gender');
        $periodMonth = $request->input('period_month') ?: $request->input('period');
        if (!$periodMonth) {
            $latestPeriod = \App\Models\EmployeeAssignment::max('period_month');
            $periodMonth = $latestPeriod ?: date('Y-m');
        }

        $query = Employee::where('status', 'active');

        if ($periodMonth && $periodMonth !== 'all') {
            $query->whereHas('assignments', fn($q) => $q->where('period_month', $periodMonth));
        } else {
            $query->whereHas('assignments', fn($q) => $q->where('status', true));
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sip_id', 'like', "%{$search}%");
            });
        }

        if ($gender && $gender !== 'all') {
            $query->where('gender', strtoupper($gender));
        }

        $employees = $query->orderBy('name')->get();

        // Preload assignments for the period
        $assignmentsQuery = \App\Models\EmployeeAssignment::with(['service', 'site', 'teamLeader', 'trainer']);
        if ($periodMonth && $periodMonth !== 'all') {
            $assignmentsQuery->where('period_month', $periodMonth);
        } else {
            $assignmentsQuery->where('status', true);
        }
        $assignments = $assignmentsQuery->get()->groupBy('employee_id');

        // Filter by service if needed
        if ($service && $service !== 'all') {
            $employees = $employees->filter(function ($emp) use ($service, $assignments) {
                $asn = $assignments->get($emp->id)?->first();
                $svc = $asn?->service;
                return $svc && (
                    stripos($svc->name, $service) !== false ||
                    stripos($svc->code, $service) !== false
                );
            })->values();
        }

        // Filter by sub_service if needed
        if ($subService && $subService !== 'all') {
            $employees = $employees->filter(function ($emp) use ($subService, $assignments) {
                $asn = $assignments->get($emp->id)?->first();
                $sub = $asn?->sub_service ?? $emp->sub_service;
                return $sub && (stripos($sub, $subService) !== false || strtoupper($sub) === strtoupper($subService));
            })->values();
        }

        $rows = $employees->map(function ($emp, $idx) use ($assignments) {
            $assignment = $assignments->get($emp->id)?->first();
            return [
                'NO'          => $idx + 1,
                'NAMA'        => $emp->name,
                'JK'          => $emp->gender === 'PRIA' ? 'L' : ($emp->gender === 'WANITA' ? 'P' : ''),
                'LAYANAN'     => $assignment?->service?->name ?? '',
                'SUB LAYANAN' => $assignment?->sub_service ?? $emp->sub_service ?? '',
                'TEAM TL'     => $assignment?->teamLeader?->name ?? '',
                'TRAINER'     => $assignment?->trainer?->name ?? '',
                'SITE'        => $assignment?->site?->code ?? 'SMG',
                'ID SIP'      => $emp->sip_id,
            ];
        });

        return response()->json([
            'success' => true,
            'total'   => $rows->count(),
            'rows'    => $rows->values(),
            'columns' => ['NO', 'NAMA', 'JK', 'LAYANAN', 'SUB LAYANAN', 'TEAM TL', 'TRAINER', 'SITE', 'ID SIP'],
        ]);
    }

    /**
     * Export Data Assessment QSF per channel ke format rows JSON (frontend generate XLSX)
     * Sesuai Roadmap §29.1 Mapping Kolom Umum + §22 Parameter per Service
     *
     * Kolom output:
     * No, Site, IDCA, ID Tiket, CA, Layanan, Kategori, Sub Kategori, Pelanggan, Agent, Tgl Transaksi,
     * Durasi Transaksi, Durasi Sampling, QA, Tgl Ukur, [Platform jika ada], Hashtag, FCR, Ket FCR,
     * [Parameter dinamis per service], Score CA, Ket Summary, Rekomendasi, Ket Rekomendasi, Pernah Diubah
     */
    public function exportQsf(Request $request)
    {
        $channel = $request->input('channel', 'Inbound');
        $period  = $request->input('period'); // optional: '2026-08'

        // Detect canonical service code from channel name
        $service = QsfImportService::detectService($channel);

        // Get parameters for this service
        $parameters = CaParameter::where('service_id', $service->id)
            ->where('status', true)
            ->orderBy('sequence')
            ->get();

        // Build assessment query with all relations
        $query = CaAssessment::with([
            'site',
            'service',
            'category',
            'subCategory',
            'platform',
            'agent',
            'employee',
            'qa',
            'scores.parameter',
        ])->where('service_id', $service->id);

        if ($period) {
            // Filter by period (month format: 2026-08)
            try {
                [$year, $month] = explode('-', $period);
                $query->whereYear('measurement_at', $year)
                      ->whereMonth('measurement_at', $month);
            } catch (\Throwable $e) {
                // ignore invalid period, return all
            }
        }

        $assessments = $query->orderBy('measurement_at')->get();

        // Determine if this service has platform field
        $hasPlatform = in_array($service->code, ['DIGILIVE', 'SOCMED']);

        // Build score lookup: assessment_id → [param_code => score]
        $scoresByAssessment = [];
        foreach ($assessments as $assessment) {
            $scoresByAssessment[$assessment->id] = [];
            foreach ($assessment->scores as $score) {
                if ($score->parameter) {
                    $scoresByAssessment[$assessment->id][$score->parameter->code] = $score->score;
                }
            }
        }

        $authUser = $this->resolveAuthenticatedUser($request);
        $isBlindToQa = $this->isBlindToQaRole($authUser);

        $rows = $assessments->map(function ($a, $idx) use ($parameters, $scoresByAssessment, $hasPlatform, $isBlindToQa) {
            // Resolve agent name: prefer employee, fallback to agent_name
            $agentName = $a->employee?->sip_id
                ?? $a->agent?->name
                ?? $a->agent_name
                ?? '';

            // Resolve QA name: prefer qa user, fallback to qa_name (Mask if Blind Audit)
            $qaName = $isBlindToQa
                ? 'QA Evaluator (Terproteksi)'
                : ($a->qa?->name ?? $a->qa_name ?? '');

            // Format duration seconds to HH:MM:SS
            $formatDuration = function ($seconds) {
                if ($seconds === null) return '';
                $h = intdiv($seconds, 3600);
                $m = intdiv($seconds % 3600, 60);
                $s = $seconds % 60;
                return sprintf('%02d:%02d:%02d', $h, $m, $s);
            };

            $row = [
                'No'               => $idx + 1,
                'Site'             => $a->site?->code ?? 'SMG',
                'IDCA'             => $a->idca,
                'ID Tiket'         => $a->ticket_id ?? '',
                'CA'               => $a->source_ca ?? $a->service?->name ?? '',
                'Layanan'          => $a->source_layanan ?? $a->service?->name ?? '',
                'Kategori'         => $a->category?->name ?? '',
                'Sub Kategori'     => $a->subCategory?->name ?? '',
                'Pelanggan'        => $a->customer_name ?? '',
                'Agent'            => $agentName,
                'Tgl Transaksi'    => $a->transaction_at ? $a->transaction_at->format('Y-m-d H:i:s') : '',
                'Durasi Transaksi' => $formatDuration($a->transaction_duration_seconds),
                'Durasi Sampling'  => $formatDuration($a->sampling_duration_seconds),
                'QA'               => $qaName,
                'Tgl Ukur'         => $a->measurement_at ? $a->measurement_at->format('Y-m-d H:i:s') : '',
            ];

            // Platform (hanya untuk Digilive dan Socmed)
            if ($hasPlatform) {
                $row['Platform'] = $a->platform?->name ?? '';
            }

            $row['Hashtag'] = $a->hashtag ?? '';
            $row['FCR']     = $a->fcr ?? '';
            $row['Ket FCR'] = $a->fcr_note ?? '';

            // Dynamic parameters
            $scores = $scoresByAssessment[$a->id] ?? [];
            foreach ($parameters as $param) {
                $row[$param->code] = $scores[$param->code] ?? '';
            }

            $row['Score CA']         = $a->score_ca ?? '';
            $row['Ket Summary']      = $a->summary ?? '';
            $row['Rekomendasi']      = $a->recommendation ?? '';
            $row['Ket Rekomendasi']  = $a->recommendation_note ?? '';
            $row['Pernah Diubah']    = $a->ever_changed ? 'YA' : 'TIDAK';

            return $row;
        });

        // Build column list for frontend reference
        $columns = [
            'No', 'Site', 'IDCA', 'ID Tiket', 'CA', 'Layanan', 'Kategori', 'Sub Kategori',
            'Pelanggan', 'Agent', 'Tgl Transaksi', 'Durasi Transaksi', 'Durasi Sampling',
            'QA', 'Tgl Ukur',
        ];
        if ($hasPlatform) $columns[] = 'Platform';
        $columns[] = 'Hashtag';
        $columns[] = 'FCR';
        $columns[] = 'Ket FCR';
        foreach ($parameters as $param) {
            $columns[] = $param->code;
        }
        $columns = array_merge($columns, ['Score CA', 'Ket Summary', 'Rekomendasi', 'Ket Rekomendasi', 'Pernah Diubah']);

        return response()->json([
            'success'         => true,
            'service'         => ['code' => $service->code, 'name' => $service->name],
            'total'           => $rows->count(),
            'parameters'      => $parameters->map(fn ($p) => ['code' => $p->code, 'name' => $p->name]),
            'columns'         => $columns,
            'rows'            => $rows->values(),
        ]);
    }

    /**
     * Hapus / Batalkan Sesi Import (Rollback Sesi QSF atau NAKER Batch)
     * Membersihkan data asesmen terkait, detail skor parameter, dan mereferesh rekap agen.
     */
    public function deleteHistory(Request $request, $id)
    {
        if ($err = $this->requireSupervisor($request)) {
            return $err;
        }
        DB::beginTransaction();
        try {
            $deletedAssessments = 0;
            $deletedScores = 0;
            $batchType = 'UNKNOWN';
            $channelName = '-';
            $fileName = '-';

            // 1. Tangani Sesi Import QSF (dari tabel sip_imports)
            if (str_starts_with($id, 'QSF-') || is_numeric($id)) {
                $rawId = (int)str_replace('QSF-', '', $id);
                $sipImport = \App\Models\SipImport::with('service')->find($rawId);

                if (!$sipImport) {
                    return response()->json([
                        'success' => false,
                        'message' => "Sesi import QSF #{$id} tidak ditemukan di sistem."
                    ], 404);
                }

                $batchType = 'QSF';
                $channelName = $sipImport->service ? $sipImport->service->name : 'Semua Saluran';
                $fileName = $sipImport->file_name ?: "QSF_{$channelName}.xlsx";

                // Cari seluruh transaksi asesmen yang terkait dengan sesi import ini
                $assessmentQuery = \App\Models\CaAssessment::query();
                $assessmentQuery->where(function ($q) use ($rawId, $sipImport) {
                    $q->where('sip_import_id', $rawId);
                    if ($sipImport->file_name) {
                        $q->orWhere(function ($sub) use ($sipImport) {
                            $sub->where('source_file', $sipImport->file_name);
                            if ($sipImport->service_id) {
                                $sub->where('service_id', $sipImport->service_id);
                            }
                        });
                    }
                });

                $assessments = $assessmentQuery->get();
                $assessmentIds = $assessments->pluck('id')->toArray();
                $affectedAgentIds = $assessments->pluck('agent_id')->filter()->unique()->toArray();

                if (!empty($assessmentIds)) {
                    // Hapus detail skor parameter
                    $deletedScores = \App\Models\CaAssessmentScore::whereIn('assessment_id', $assessmentIds)->delete();

                    // Hapus riwayat asesmen jika tabel ada
                    if (\Illuminate\Support\Facades\Schema::hasTable('assessment_histories')) {
                        \App\Models\AssessmentHistory::whereIn('assessment_id', $assessmentIds)->delete();
                    }

                    // Hapus transaksi asesmen
                    $deletedAssessments = \App\Models\CaAssessment::whereIn('id', $assessmentIds)->delete();
                }

                // 2. Hitung ulang (recalculate) nilai agregat agen yang terdampak
                if (!empty($affectedAgentIds)) {
                    $remainingAggregates = \App\Models\CaAssessment::selectRaw("
                        agent_id,
                        AVG(score_ca) as avg_ca,
                        COUNT(*) as total_eval,
                        SUM(CASE WHEN UPPER(TRIM(fcr)) = 'YA' THEN 1 ELSE 0 END) as fcr_yes_count
                    ")
                    ->whereIn('agent_id', $affectedAgentIds)
                    ->where('source', 'QSF')
                    ->whereNotNull('score_ca')
                    ->groupBy('agent_id')
                    ->get()
                    ->keyBy('agent_id');

                    foreach ($affectedAgentIds as $agId) {
                        if ($remainingAggregates->has($agId)) {
                            $agg = $remainingAggregates->get($agId);
                            $avgCa = (float)$agg->avg_ca;
                            $totalEval = (int)$agg->total_eval;
                            $avgFcr = $totalEval > 0 ? (($agg->fcr_yes_count / $totalEval) * 100) : 0;

                            $status = 'Meet Target';
                            if ($avgCa >= 96) $status = 'Exceed Target';
                            elseif ($avgCa < 85) $status = 'Need Coaching';

                            \App\Models\Agent::where('id', $agId)->update([
                                'ca_score'         => round($avgCa, 1),
                                'fcr_score'        => round($avgFcr, 1),
                                'evaluation_count' => $totalEval,
                                'status'           => $status
                            ]);
                        } else {
                            // Jika agen tidak memiliki asesmen lain yang tersisa
                            $agentModel = \App\Models\Agent::find($agId);
                            $hasNaker = false;
                            if ($agentModel && $agentModel->nik) {
                                $hasNaker = \App\Models\Employee::where('sip_id', $agentModel->nik)->exists();
                            }

                            if (!$hasNaker && $agentModel && str_starts_with((string)$agentModel->nik, 'AGT-')) {
                                $agentModel->delete();
                            } else {
                                \App\Models\Agent::where('id', $agId)->update([
                                    'ca_score'         => 0,
                                    'fcr_score'        => 0,
                                    'evaluation_count' => 0,
                                    'status'           => 'Need Coaching'
                                ]);
                            }
                        }
                    }
                }

                // 3. Hapus baris staging dan header sip_import
                if (\Illuminate\Support\Facades\Schema::hasTable('sip_import_rows')) {
                    \App\Models\SipImportRow::where('import_id', $rawId)->delete();
                }
                $sipImport->delete();

            } elseif (str_starts_with($id, 'BATCH-')) {
                // 2. Tangani Sesi Import Batch (NAKER / Ticketing dari import_batches)
                $rawId = (int)str_replace('BATCH-', '', $id);
                $batch = \App\Models\ImportBatch::with('profile')->find($rawId);

                if (!$batch) {
                    return response()->json([
                        'success' => false,
                        'message' => "Sesi import batch #{$id} tidak ditemukan."
                    ], 404);
                }

                $batchType = $batch->profile?->import_type ?: 'BATCH';
                $channelName = $batch->profile?->name ?: 'NAKER/Ticketing';
                $fileName = $batch->original_filename ?: "Import_{$rawId}.xlsx";

                if (\Illuminate\Support\Facades\Schema::hasTable('import_rows')) {
                    \App\Models\ImportRow::where('import_batch_id', $rawId)->delete();
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('import_logs')) {
                    \App\Models\ImportLog::where('import_batch_id', $rawId)->delete();
                }
                $batch->delete();
            } else {
                return response()->json([
                    'success' => false,
                    'message' => "Format identitas sesi import tidak valid: {$id}"
                ], 400);
            }

            // 4. Sinkronisasi Ulang Trend Bulanan Secara Bersih
            $distinctPeriods = \App\Models\CaAssessment::where('source', 'QSF')
                ->whereNotNull('score_ca')
                ->where(function ($q) {
                    $q->whereNotNull('measurement_at')
                      ->orWhereNotNull('transaction_at');
                })
                ->selectRaw("
                    LEFT(COALESCE(measurement_at, transaction_at), 7) as period,
                    COUNT(id) as total_calls,
                    ROUND(AVG(score_ca), 1) as avg_ca,
                    ROUND(SUM(CASE WHEN UPPER(fcr) = 'YA' THEN 100 ELSE 0 END) / NULLIF(SUM(CASE WHEN UPPER(fcr) IN ('YA', 'TIDAK') THEN 1 ELSE 0 END), 0), 1) as avg_fcr
                ")
                ->groupBy(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"))
                ->get();

            $monthNamesMap = [
                1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
                5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
                9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
            ];

            // Reset monthly trends if all QSF assessments deleted
            if ($distinctPeriods->isEmpty()) {
                \App\Models\MonthlyTrend::query()->update([
                    'ca_score'    => 0,
                    'fcr_score'   => 0,
                    'total_calls' => 0,
                ]);
            } else {
                foreach ($distinctPeriods as $dp) {
                    if (!$dp->period) continue;
                    $parts = explode('-', $dp->period);
                    $year = isset($parts[0]) ? (int)$parts[0] : (int)date('Y');
                    $monthNum = isset($parts[1]) ? (int)$parts[1] : 1;
                    $monthLabel = ($monthNamesMap[$monthNum] ?? 'Bln') . ' ' . $year;

                    \App\Models\MonthlyTrend::updateOrCreate(
                        ['month' => $monthLabel, 'year' => $year],
                        [
                            'total_calls' => $dp->total_calls,
                            'ca_score'    => $dp->avg_ca,
                            'fcr_score'   => $dp->avg_fcr ?? 0
                        ]
                    );
                }
            }

            DB::commit();

            \App\Services\NotificationService::send([
                'title'       => 'Sesi Import Dihapus',
                'message'     => "Sesi import {$fileName} ({$channelName}) berhasil dihapus. {$deletedAssessments} transaksi asesmen dibersihkan.",
                'type'        => 'system',
                'action_url'  => '/settings?tab=history',
                'target_role' => 'supervisor',
            ]);

            return response()->json([
                'success' => true,
                'message' => "Sesi import \"{$fileName}\" ({$channelName}) berhasil dihapus.",
                'details' => [
                    'session_id'          => $id,
                    'batch_type'          => $batchType,
                    'channel'             => $channelName,
                    'file_name'           => $fileName,
                    'deleted_assessments' => $deletedAssessments,
                    'deleted_scores'      => $deletedScores,
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error("Failed to delete import history {$id}: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => "Gagal menghapus sesi import: " . $e->getMessage()
            ], 500);
        }
    }
}
