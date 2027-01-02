<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthorizesRoles;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\BadRatingTicket;
use App\Models\CaAssessment;
use App\Models\Category;
use App\Models\Employee;
use App\Models\ExternalSpreadsheetSheet;
use App\Models\ExternalSpreadsheetSource;
use App\Models\Platform;
use App\Models\RealMonitoring;
use App\Models\SamplingAssignment;
use App\Models\SamplingPeriod;
use App\Models\Service;
use App\Models\Site;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\GoogleSpreadsheetSyncService;
use App\Services\Sampling\AutoDistributionEngineService;
use App\Services\Sampling\NakerVerificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class BadRatingSheetController extends Controller
{
    use AuthorizesRoles;

    public function __construct(
        protected GoogleSpreadsheetSyncService $syncService
    ) {
    }

    /**
     * Resolve strict H-1 date ("tanggal hari kemaren tidak boleh lain") in Asia/Jakarta timezone.
     */
    protected function resolveStrictYesterdayYmd(?string $referenceDate = null): string
    {
        if ($referenceDate && trim($referenceDate) !== '') {
            try {
                return Carbon::parse(trim($referenceDate), 'Asia/Jakarta')->subDay()->format('Y-m-d');
            } catch (Throwable) {
                // fallback to server WIB today - 1
            }
        }
        return Carbon::now('Asia/Jakarta')->subDay()->format('Y-m-d');
    }

    /**
     * Resolve normalized iChat Digilive sub-service & hashtag token from sheet "Via" column.
     */
    protected function resolveViaSubService(?string $rawVia): array
    {
        $v = strtoupper(trim((string)$rawVia));
        if (str_contains($v, 'COMMENT') || str_contains($v, 'KOMENTAR')) {
            return ['name' => 'Comment Instagram', 'tag' => 'COMMENT_INSTAGRAM'];
        }
        if (str_contains($v, 'PLAY')) {
            return ['name' => 'Google Play', 'tag' => 'GOOGLE_PLAY'];
        }
        if (str_contains($v, 'INSTAGRAM') || str_contains($v, 'DM')) {
            return ['name' => 'Layanan DM', 'tag' => 'LAYANAN_DM'];
        }
        return ['name' => 'I-Chat', 'tag' => 'I_CHAT'];
    }

    /**
     * Enrich scraped Bad Rating rows with current iChat pool match status without persisting raw junk.
     */
    protected function annotateRowsWithPoolStatus(array $rows, string $yesterdayYmd, string $periodCode): array
    {
        if (empty($rows)) {
            return [];
        }

        $idChats = [];
        $idCrms = [];
        foreach ($rows as $r) {
            if (!empty($r['id_chat'])) {
                $idChats[] = trim((string)$r['id_chat']);
            }
            if (!empty($r['id_tiket_crm'])) {
                $idCrms[] = trim((string)$r['id_tiket_crm']);
            }
        }

        $existingRaw = CaAssessment::where('source', 'CRM_RAW')
            ->where(function ($q) use ($idChats, $idCrms) {
                if (!empty($idChats)) {
                    $q->whereIn('ticket_id', $idChats)
                      ->orWhereIn('ichat_ticket_id', $idChats)
                      ->orWhereIn('source_ca', $idChats);
                }
                if (!empty($idCrms)) {
                    $q->orWhereIn('icrm_ticket_id', $idCrms);
                }
            })
            ->get(['id', 'ticket_id', 'ichat_ticket_id', 'icrm_ticket_id', 'source_ca', 'is_bad_rating']);

        $rawMap = [];
        foreach ($existingRaw as $er) {
            foreach ([$er->ichat_ticket_id, $er->ticket_id, $er->source_ca] as $k) {
                $ku = strtoupper(trim((string)$k));
                if ($ku !== '' && $ku !== '-') {
                    $rawMap[$ku] = $er;
                }
            }
        }

        $period = SamplingPeriod::where('period_code', $periodCode)->first();
        $assignedMap = [];
        if ($period) {
            $activeAsg = SamplingAssignment::where('sampling_period_id', $period->id)
                ->where('status', '!=', 'CANCELLED')
                ->where(function ($q) use ($idChats, $idCrms) {
                    if (!empty($idChats)) {
                        $q->whereIn('ticket_id', $idChats)->orWhereIn('ichat_ticket_id', $idChats);
                    }
                    if (!empty($idCrms)) {
                        $q->orWhereIn('icrm_ticket_id', $idCrms);
                    }
                })
                ->get(['ticket_id', 'ichat_ticket_id', 'status']);
            foreach ($activeAsg as $sa) {
                foreach ([$sa->ichat_ticket_id, $sa->ticket_id] as $k) {
                    $ku = strtoupper(trim((string)$k));
                    if ($ku !== '' && $ku !== '-') {
                        $assignedMap[$ku] = $sa->status;
                    }
                }
            }
        }

        return array_map(function (array $r) use ($rawMap, $assignedMap, $yesterdayYmd) {
            $key = strtoupper(trim((string)($r['id_chat'] ?: ($r['id_tiket_crm'] ?? ''))));
            $poolStatus = 'NEW_MATURE';
            if ($key !== '' && isset($assignedMap[$key])) {
                $poolStatus = 'IN_BUCKET_' . strtoupper((string)$assignedMap[$key]);
            } elseif ($key !== '' && isset($rawMap[$key])) {
                $poolStatus = !empty($rawMap[$key]->is_bad_rating) ? 'VALIDATED_BADRAT' : 'MATCHED_ICHAT_POOL';
            }

            return [
                'id_chat'       => (string)($r['id_chat'] ?? ''),
                'id_tiket_crm'  => (string)($r['id_tiket_crm'] ?? ''),
                'rating'        => (int)($r['rating'] ?? 1),
                'tanggal'       => (string)($r['tanggal'] ?? $yesterdayYmd),
                'id_pelanggan'  => (string)($r['id_pelanggan'] ?? ''),
                'nama_pengguna' => (string)($r['nama_pengguna'] ?? ''),
                'nama_agent'    => (string)($r['nama_agent'] ?? ''),
                'keluhan'       => (string)($r['keluhan'] ?? ''),
                'nama_kondisi'  => (string)($r['nama_kondisi'] ?? ''),
                'via'           => (string)($r['via'] ?? ''),
                'pool_status'   => $poolStatus,
                'sheet_name'    => (string)($r['sheet_name'] ?? ''),
            ];
        }, $rows);
    }

    /**
     * GET /api/sampling/badrating-sheet/settings (Supervisor / Admin ONLY)
     */
    public function settings(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $yesterdayYmd = $this->resolveStrictYesterdayYmd($request->input('reference_date'));
        $periodCode = Carbon::parse($yesterdayYmd, 'Asia/Jakarta')->addDay()->format('Y-m');

        $source = ExternalSpreadsheetSource::with('sheets')
            ->where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)
            ->first();

        if (!$source) {
            return response()->json([
                'success' => true,
                'data' => [
                    'configured'          => false,
                    'can_manage_settings' => true,
                    'spreadsheet_url'     => '',
                    'workbook_title'      => '',
                    'auth_mode'           => 'public_link',
                    'has_api_key'         => false,
                    'has_service_account' => false,
                    'yesterday_date'      => $yesterdayYmd,
                    'last_synced_at'      => null,
                    'last_sync_status'    => null,
                    'last_error'          => null,
                    'sheets'              => [],
                    'selected_sheets'     => [],
                    'scraped_rows'        => [],
                    'summary'             => null,
                ],
            ]);
        }

        $sheets = $source->sheets->sortBy('sheet_index')->values()->map(fn (ExternalSpreadsheetSheet $sh) => [
            'sheet_index'  => (int)$sh->sheet_index,
            'sheet_name'   => $sh->sheet_name,
            'sheet_slug'   => $sh->sheet_slug,
            'gid'          => $sh->gid,
            'shortcut_url' => $sh->shortcut_url ?: GoogleSpreadsheetSyncService::buildDefaultSheetShortcutUrl($source->spreadsheet_id, $sh->gid),
            'is_selected'  => (bool)$sh->is_visible,
            'row_count'    => (int)$sh->row_count,
        ])->values();

        $selectedSlugs = $sheets->where('is_selected', true)->pluck('sheet_slug')->values()->all();
        $cachedSummary = is_array($source->cached_summary) ? $source->cached_summary : [];
        $cachedPayloadRows = [];
        if (($cachedSummary['yesterday_date'] ?? null) === $yesterdayYmd) {
            $decoded = json_decode((string)($source->cached_rows ?? '[]'), true);
            if (is_array($decoded)) {
                $cachedPayloadRows = $this->annotateRowsWithPoolStatus($decoded, $yesterdayYmd, $periodCode);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'configured'          => !empty($source->spreadsheet_url),
                'can_manage_settings' => true,
                'spreadsheet_url'     => $source->spreadsheet_url ?? '',
                'workbook_title'      => $source->workbook_title ?: 'Google Spreadsheet Bad Rating',
                'auth_mode'           => $source->auth_mode ?: 'public_link',
                'has_api_key'         => !empty($source->api_key_encrypted),
                'has_service_account' => !empty($source->service_account_json_encrypted),
                'yesterday_date'      => $yesterdayYmd,
                'last_synced_at'      => $source->last_synced_at?->toIso8601String(),
                'last_sync_status'    => $source->last_sync_status,
                'last_error'          => $source->last_error,
                'sheets'              => $sheets,
                'selected_sheets'     => $selectedSlugs,
                'scraped_rows'        => $cachedPayloadRows,
                'summary'             => (($cachedSummary['yesterday_date'] ?? null) === $yesterdayYmd) ? ($cachedSummary['stats'] ?? null) : null,
                'last_pool_sync'      => $cachedSummary['last_pool_sync'] ?? null,
            ],
        ]);
    }

    /**
     * POST /api/sampling/badrating-sheet/detect-sheets (Supervisor / Admin ONLY)
     */
    public function detectSheets(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $validated = $request->validate([
            'spreadsheet_url'      => 'required|string|max:2000',
            'auth_mode'            => 'nullable|in:public_link,api_key,service_account,apps_script_json',
            'api_key'              => 'nullable|string|max:500',
            'service_account_json' => 'nullable|string|max:20000',
        ]);

        $existing = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)->first();
        $apiKey = trim((string)($validated['api_key'] ?? ''));
        if ($apiKey === '' && $existing && !empty($existing->api_key_encrypted)) {
            try {
                $apiKey = Crypt::decryptString($existing->api_key_encrypted);
            } catch (Throwable) {
                $apiKey = '';
            }
        }
        $saJson = trim((string)($validated['service_account_json'] ?? ''));
        if ($saJson === '' && $existing && !empty($existing->service_account_json_encrypted)) {
            try {
                $saJson = Crypt::decryptString($existing->service_account_json_encrypted);
            } catch (Throwable) {
                $saJson = '';
            }
        }

        try {
            $detected = $this->syncService->detectWorkbookSheetsMetadata([
                'spreadsheet_url'      => $validated['spreadsheet_url'],
                'auth_mode'            => $validated['auth_mode'] ?? ($existing->auth_mode ?? 'public_link'),
                'api_key'              => $apiKey,
                'service_account_json' => $saJson,
            ]);

            $existingMap = $existing
                ? ExternalSpreadsheetSheet::where('source_id', $existing->id)->get()->keyBy('sheet_slug')
                : collect();

            $targetGid = $detected['parsed']['gid'] ?? null;
            $hasExistingSelected = $existingMap->contains(fn ($s) => (bool)$s->is_visible);

            $sheetsOut = array_map(function ($sh) use ($existingMap, $targetGid, $hasExistingSelected) {
                $prev = $existingMap->get($sh['sheet_slug']);
                if ($prev) {
                    $isSelected = (bool)$prev->is_visible;
                } elseif ($hasExistingSelected) {
                    $isSelected = false;
                } else {
                    // Smart initial default: pick tab matching URL gid OR exact tab named "SMG", else first tab
                    $isSelected = ($targetGid !== null && (string)$sh['gid'] === (string)$targetGid)
                        || strcasecmp($sh['sheet_name'], 'SMG') === 0
                        || ($targetGid === null && (int)$sh['sheet_index'] === 0);
                }

                return [
                    'sheet_index'  => $sh['sheet_index'],
                    'sheet_name'   => $sh['sheet_name'],
                    'sheet_slug'   => $sh['sheet_slug'],
                    'gid'          => $sh['gid'],
                    'shortcut_url' => $sh['shortcut_url'],
                    'is_selected'  => $isSelected,
                ];
            }, $detected['sheets']);

            // Guarantee at least 1 selected fallback if heuristic picked none
            if (!empty($sheetsOut) && !collect($sheetsOut)->contains('is_selected', true)) {
                $sheetsOut[0]['is_selected'] = true;
            }

            return response()->json([
                'success' => true,
                'message' => count($sheetsOut) . ' sheet ditemukan dari workbook "' . ($detected['workbook_title'] ?? 'Spreadsheet') . '".',
                'data' => [
                    'workbook_title' => $detected['workbook_title'],
                    'spreadsheet_id' => $detected['parsed']['spreadsheet_id'],
                    'sheets'         => $sheetsOut,
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/sampling/badrating-sheet/settings (Supervisor / Admin ONLY)
     */
    public function saveSettings(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $validated = $request->validate([
            'spreadsheet_url'      => 'required|string|max:2000',
            'auth_mode'            => 'nullable|in:public_link,api_key,service_account,apps_script_json',
            'api_key'              => 'nullable|string|max:500',
            'service_account_json' => 'nullable|string|max:20000',
            'selected_sheets'      => 'nullable|array',
            'selected_sheets.*'    => 'string|max:200',
            'reference_date'       => 'nullable|date',
            'auto_scrape'          => 'nullable|boolean',
        ]);

        try {
            $parsed = GoogleSpreadsheetSyncService::parseGoogleUrl($validated['spreadsheet_url']);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $user = $this->resolveAuthenticatedUser($request);
        $source = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)->first();

        $apiKeyPlain = trim((string)($validated['api_key'] ?? ''));
        $apiKeyEnc = ($apiKeyPlain !== '')
            ? Crypt::encryptString($apiKeyPlain)
            : ($source?->api_key_encrypted);

        $saPlain = trim((string)($validated['service_account_json'] ?? ''));
        $saEnc = ($saPlain !== '')
            ? Crypt::encryptString($saPlain)
            : ($source?->service_account_json_encrypted);

        $authMode = $validated['auth_mode']
            ?? ($parsed['kind'] === 'apps_script_json' ? 'apps_script_json' : ($source?->auth_mode ?: 'public_link'));

        $decryptSafe = static function (?string $enc): string {
            if (!$enc) return '';
            try {
                return Crypt::decryptString($enc);
            } catch (Throwable) {
                return '';
            }
        };

        try {
            $detected = $this->syncService->detectWorkbookSheetsMetadata([
                'spreadsheet_url'      => $parsed['normalized_url'],
                'auth_mode'            => $authMode,
                'api_key'              => $apiKeyPlain !== '' ? $apiKeyPlain : $decryptSafe($apiKeyEnc),
                'service_account_json' => $saPlain !== '' ? $saPlain : $decryptSafe($saEnc),
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $requestedSelection = array_map(
            fn ($v) => strtolower(trim((string)$v)),
            (array)($validated['selected_sheets'] ?? [])
        );

        DB::transaction(function () use (
            &$source,
            $parsed,
            $authMode,
            $apiKeyEnc,
            $saEnc,
            $detected,
            $requestedSelection,
            $user
        ) {
            $source = ExternalSpreadsheetSource::updateOrCreate(
                ['tab_key' => GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY],
                [
                    'title'                          => 'Monitoring Bad Rating iChat',
                    'workbook_title'                 => $detected['workbook_title'],
                    'spreadsheet_url'                => $parsed['normalized_url'],
                    'spreadsheet_id'                 => $parsed['spreadsheet_id'],
                    'gid'                            => $parsed['gid'],
                    'auth_mode'                      => $authMode,
                    'api_key_encrypted'              => $apiKeyEnc,
                    'service_account_json_encrypted' => $saEnc,
                    'is_active'                      => true,
                    'updated_by'                     => $user?->id,
                    'updated_by_name'                => $user?->name,
                ]
            );

            $keptSlugs = [];
            $selectedCount = 0;
            $targetGid = $parsed['gid'] ?? null;

            foreach ($detected['sheets'] as $idx => $sh) {
                $keptSlugs[] = $sh['sheet_slug'];
                if (!empty($requestedSelection)) {
                    $isSelected = in_array(strtolower($sh['sheet_slug']), $requestedSelection, true)
                        || in_array(strtolower($sh['sheet_name']), $requestedSelection, true)
                        || ($sh['gid'] && in_array(strtolower((string)$sh['gid']), $requestedSelection, true));
                } else {
                    $isSelected = ($targetGid !== null && (string)$sh['gid'] === (string)$targetGid)
                        || strcasecmp($sh['sheet_name'], 'SMG') === 0
                        || ($targetGid === null && $idx === 0);
                }
                if ($isSelected) {
                    $selectedCount++;
                }

                ExternalSpreadsheetSheet::updateOrCreate(
                    ['source_id' => $source->id, 'sheet_slug' => $sh['sheet_slug']],
                    [
                        'sheet_index'  => $sh['sheet_index'],
                        'gid'          => $sh['gid'],
                        'shortcut_url' => $sh['shortcut_url'],
                        'sheet_name'   => $sh['sheet_name'],
                        'sheet_category' => 'BAD_RATING',
                        'is_visible'   => $isSelected,
                        'is_qa_restricted' => false,
                    ]
                );
            }

            if ($selectedCount === 0 && !empty($detected['sheets'])) {
                ExternalSpreadsheetSheet::where('source_id', $source->id)
                    ->where('sheet_slug', $detected['sheets'][0]['sheet_slug'])
                    ->update(['is_visible' => true]);
            }

            ExternalSpreadsheetSheet::where('source_id', $source->id)
                ->whereNotIn('sheet_slug', $keptSlugs)
                ->delete();
        });

        $shouldScrape = array_key_exists('auto_scrape', $validated) ? (bool)$validated['auto_scrape'] : true;
        if ($shouldScrape) {
            return $this->refresh($request);
        }

        return $this->settings($request);
    }

    /**
     * Scrape selected Bad Rating sheet(s) strictly for H-1 ("tanggal hari kemaren tidak boleh lain").
     * POST /api/sampling/badrating-sheet/refresh
     */
    public function refresh(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $source = ExternalSpreadsheetSource::with('sheets')
            ->where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)
            ->first();

        if (!$source || empty($source->spreadsheet_url)) {
            return response()->json([
                'success' => false,
                'message' => 'Link Google Spreadsheet Monitoring Bad Rating belum diatur oleh Supervisor.',
            ], 422);
        }

        $yesterdayYmd = $this->resolveStrictYesterdayYmd($request->input('reference_date'));
        $periodCode = Carbon::parse($yesterdayYmd, 'Asia/Jakarta')->addDay()->format('Y-m');

        $selectedSheetEntries = $source->sheets
            ->where('is_visible', true)
            ->sortBy('sheet_index')
            ->map(fn (ExternalSpreadsheetSheet $sh) => [
                'sheet_name' => $sh->sheet_name,
                'sheet_slug' => $sh->sheet_slug,
                'gid'        => $sh->gid,
            ])
            ->values()
            ->all();

        if (empty($selectedSheetEntries) && $source->sheets->isNotEmpty()) {
            $first = $source->sheets->sortBy('sheet_index')->first();
            $selectedSheetEntries = [[
                'sheet_name' => $first->sheet_name,
                'sheet_slug' => $first->sheet_slug,
                'gid'        => $first->gid,
            ]];
        }

        if (empty($selectedSheetEntries)) {
            return response()->json([
                'success' => false,
                'message' => 'Belum ada sheet yang dipilih untuk discraping.',
            ], 422);
        }

        $lock = Cache::lock('dqa_badrating_sheet_scrape', 120);
        try {
            $lock->block(20);
            $scrapeResult = $this->syncService->scrapeBadRatingSheets($source, $selectedSheetEntries, $yesterdayYmd);
        } catch (Throwable $e) {
            $source->update([
                'last_sync_status' => 'failed',
                'last_error'       => mb_substr($e->getMessage(), 0, 1000),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan scraping Google Spreadsheet Bad Rating: ' . $e->getMessage(),
            ], 422);
        } finally {
            optional($lock)->release();
        }

        $eligibleRows = $scrapeResult['eligible_rows'];
        $existingSummary = is_array($source->cached_summary) ? $source->cached_summary : [];
        $now = now();

        $source->update([
            'last_synced_at'   => $now,
            'last_sync_status' => 'success',
            'last_error'       => null,
            'row_count'        => count($eligibleRows),
            'cached_headers'   => [
                'ID Chat', 'ID Tiket CRM', 'rating', 'Tanggal', 'ID Pelanggan',
                'Nama Pengguna', 'Nama Agent', 'Keluhan', 'Nama Kondisi', 'Via',
            ],
            'cached_rows'      => json_encode($eligibleRows, JSON_UNESCAPED_UNICODE),
            'cached_summary'   => [
                'yesterday_date'         => $yesterdayYmd,
                'stats'                  => $scrapeResult['stats'],
                'already_sampled_blocks' => $scrapeResult['already_sampled_blocks'],
                'non_cso_advice_blocks'  => $scrapeResult['non_cso_advice_blocks'],
                'last_pool_sync'         => $existingSummary['last_pool_sync'] ?? null,
            ],
        ]);

        $annotated = $this->annotateRowsWithPoolStatus($eligibleRows, $yesterdayYmd, $periodCode);

        return response()->json([
            'success' => true,
            'message' => "Scraping selesai untuk tanggal {$yesterdayYmd}: " . count($annotated) . " tiket Bad Rating 'Pelayanan CSO' (QA Sampling kosong) siap divalidasi ke pool.",
            'data' => [
                'yesterday_date'   => $yesterdayYmd,
                'last_synced_at'   => $now->toIso8601String(),
                'workbook_title'   => $source->workbook_title ?: 'Google Spreadsheet Bad Rating',
                'selected_sheets'  => $source->sheets->where('is_visible', true)->pluck('sheet_slug')->values()->all(),
                'scraped_rows'     => $annotated,
                'summary'          => $scrapeResult['stats'],
                'last_pool_sync'   => $existingSummary['last_pool_sync'] ?? null,
            ],
        ]);
    }

    /**
     * Validate & inject mature scraped Bad Rating rows into the shared CRM_RAW pool (validating against regular iChat pool),
     * while registering QA-sampled & Non-Pelayanan CSO rows into elimination keys per rules.
     * POST /api/sampling/badrating-sheet/sync-to-pool
     */
    public function syncToPool(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $source = ExternalSpreadsheetSource::with('sheets')
            ->where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)
            ->first();

        if (!$source || empty($source->spreadsheet_url)) {
            return response()->json([
                'success' => false,
                'message' => 'Link Google Spreadsheet Monitoring Bad Rating belum dikonfigurasi.',
            ], 422);
        }

        $yesterdayYmd = $this->resolveStrictYesterdayYmd($request->input('reference_date'));
        $periodCode = trim((string)($request->input('period') ?: Carbon::parse($yesterdayYmd, 'Asia/Jakarta')->addDay()->format('Y-m')));

        $cachedSummary = is_array($source->cached_summary) ? $source->cached_summary : [];
        $forceRefresh = filter_var($request->input('force_refresh', true), FILTER_VALIDATE_BOOLEAN);

        if ($forceRefresh || ($cachedSummary['yesterday_date'] ?? null) !== $yesterdayYmd) {
            $selectedSheetEntries = $source->sheets
                ->where('is_visible', true)
                ->sortBy('sheet_index')
                ->map(fn (ExternalSpreadsheetSheet $sh) => [
                    'sheet_name' => $sh->sheet_name,
                    'sheet_slug' => $sh->sheet_slug,
                    'gid'        => $sh->gid,
                ])
                ->values()
                ->all();
            if (empty($selectedSheetEntries) && $source->sheets->isNotEmpty()) {
                $first = $source->sheets->sortBy('sheet_index')->first();
                $selectedSheetEntries = [[
                    'sheet_name' => $first->sheet_name,
                    'sheet_slug' => $first->sheet_slug,
                    'gid'        => $first->gid,
                ]];
            }
            if (empty($selectedSheetEntries)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Belum ada sheet yang dipilih untuk discraping.',
                ], 422);
            }

            try {
                $scrapeResult = $this->syncService->scrapeBadRatingSheets($source, $selectedSheetEntries, $yesterdayYmd);
            } catch (Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal scraping sheet sebelum injeksi ke pool: ' . $e->getMessage(),
                ], 422);
            }
            $eligibleRows = $scrapeResult['eligible_rows'];
            $alreadySampledBlocks = $scrapeResult['already_sampled_blocks'];
            $nonCsoAdviceBlocks = $scrapeResult['non_cso_advice_blocks'];
            $scrapeStats = $scrapeResult['stats'];
        } else {
            $eligibleRows = json_decode((string)($source->cached_rows ?? '[]'), true) ?: [];
            $alreadySampledBlocks = (array)($cachedSummary['already_sampled_blocks'] ?? []);
            $nonCsoAdviceBlocks = (array)($cachedSummary['non_cso_advice_blocks'] ?? []);
            $scrapeStats = (array)($cachedSummary['stats'] ?? []);
        }

        $smgSite = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $digiliveService = Service::where('code', 'DIGILIVE')->first()
            ?: Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);
        $nakerCaches = NakerVerificationService::loadNakerCaches();
        $qaUser = User::where('role', 'quality_assurance')->first() ?: $this->resolveAuthenticatedUser($request);
        $period = SamplingPeriod::where('period_code', $periodCode)->first();

        // Build Real Monitoring exclusion key set (rule eliminasi tetap berlaku penuh)
        $rmKeys = [];
        if (Schema::hasTable('real_monitorings')) {
            foreach (RealMonitoring::select('no_icrm', 'no_transaksi', 'no_omni', 'no_ichat')->get() as $rm) {
                foreach ([$rm->no_transaksi, $rm->no_icrm, $rm->no_omni, $rm->no_ichat] as $val) {
                    $u = strtoupper(trim((string)$val));
                    if ($u !== '' && $u !== '-' && strlen($u) >= 3) {
                        $rmKeys[$u] = true;
                        $clean = preg_replace('/[^A-Z0-9]/', '', $u);
                        if ($clean && strlen($clean) >= 3) {
                            $rmKeys[$clean] = true;
                        }
                    }
                }
            }
        }

        $activeAssignmentKeys = [];
        if ($period) {
            foreach (SamplingAssignment::where('sampling_period_id', $period->id)->where('status', '!=', 'CANCELLED')->get(['ticket_id', 'ichat_ticket_id', 'icrm_ticket_id']) as $sa) {
                foreach ([$sa->ticket_id, $sa->ichat_ticket_id] as $val) {
                    $u = strtoupper(trim((string)$val));
                    if ($u !== '' && $u !== '-' && strlen($u) >= 3) {
                        $activeAssignmentKeys[$u] = true;
                    }
                }
            }
        }

        $hasSheetCols = Schema::hasColumn('bad_rating_tickets', 'is_priority_bad_rating')
            && Schema::hasColumn('bad_rating_tickets', 'is_eliminated_only');

        $counts = [
            'eligible_scraped'             => count($eligibleRows),
            'matched_ichat_pool'           => 0,
            'injected_new_pool'            => 0,
            'skipped_real_monitoring'      => 0,
            'skipped_non_smg_or_bot'       => 0,
            'skipped_already_assigned'     => 0,
            'skipped_no_response'          => 0,
            'eliminated_qa_sampled_sheet'  => 0,
            'eliminated_non_cso_advice'    => 0,
        ];

        $categoryCache = Category::where('service_id', $digiliveService->id)->get()->keyBy(fn ($c) => strtoupper(trim($c->name)));
        $resolveDigiliveCategory = function (string $rawCat) use (&$categoryCache, $digiliveService): Category {
            $u = strtoupper(trim($rawCat));
            $canon = 'GANGGUAN';
            if (str_contains($u, 'KELUH') || str_contains($u, 'KOMPLAIN')) $canon = 'KELUHAN';
            elseif (str_contains($u, 'INFO') || str_contains($u, 'BILLING')) $canon = 'INFORMASI';
            elseif (str_contains($u, 'MOHON')) $canon = 'PERMOHONAN';
            elseif (str_contains($u, 'GANGGU') || str_contains($u, 'GGN')) $canon = 'GANGGUAN';

            if ($categoryCache->has($canon)) {
                return $categoryCache->get($canon);
            }
            $catModel = Category::firstOrCreate(
                ['service_id' => $digiliveService->id, 'name' => $canon],
                ['code' => substr($canon, 0, 3) . '_DIG', 'status' => true]
            );
            $categoryCache->put($canon, $catModel);
            return $catModel;
        };

        $subCategoryCache = SubCategory::all()->keyBy(fn ($sc) => $sc->category_id . '|' . strtoupper(trim($sc->name)));
        $resolveSubCategory = function (int $catId, string $rawSub) use (&$subCategoryCache): ?SubCategory {
            $name = mb_substr(strtoupper(trim($rawSub)), 0, 150);
            if ($name === '' || $name === '-') {
                return null;
            }
            $k = $catId . '|' . $name;
            if ($subCategoryCache->has($k)) {
                return $subCategoryCache->get($k);
            }
            $sc = SubCategory::firstOrCreate(
                ['category_id' => $catId, 'name' => $name],
                ['code' => substr(Str::slug($name, '_'), 0, 48) ?: 'UMUM', 'status' => true]
            );
            $subCategoryCache->put($k, $sc);
            return $sc;
        };

        $platformDefault = Platform::first();

        DB::transaction(function () use (
            $eligibleRows,
            $alreadySampledBlocks,
            $nonCsoAdviceBlocks,
            $yesterdayYmd,
            $periodCode,
            $smgSite,
            $digiliveService,
            $nakerCaches,
            $qaUser,
            $rmKeys,
            $activeAssignmentKeys,
            $hasSheetCols,
            $resolveDigiliveCategory,
            $resolveSubCategory,
            $platformDefault,
            &$counts
        ) {
            // 1. Validate & Inject mature Eligible Bad Rating rows (Pelayanan CSO + empty QA Sampling)
            foreach ($eligibleRows as $row) {
                $idChat = mb_substr(trim((string)($row['id_chat'] ?? '')), 0, 95);
                $idCrm = mb_substr(trim((string)($row['id_tiket_crm'] ?? '')), 0, 95);
                $primaryId = $idChat ?: $idCrm;
                if ($primaryId === '') {
                    continue;
                }

                $uChat = strtoupper($idChat);
                $uCrm = strtoupper($idCrm);
                $uPrimary = strtoupper($primaryId);

                // Rule Check 1: Non-SMG / Bot / NGAOSS-NOC / Non-Operational NAKER
                $rawAgent = trim((string)($row['nama_agent'] ?? ''));
                $rawUpper = strtoupper($rawAgent);
                $isNonHuman = $rawUpper === ''
                    || preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA|NGAOSS|NOC|RSBS-INT|BOTIKA|BOT\b|SYSTEM|PROAKTIF)/i', $rawUpper);
                if ($isNonHuman) {
                    $counts['skipped_non_smg_or_bot']++;
                    continue;
                }

                $cso = NakerVerificationService::classifyCso($rawAgent, null, $nakerCaches);
                if ($cso['classification'] !== NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER || !$cso['is_naker_verified'] || empty($cso['employee'])) {
                    $counts['skipped_non_smg_or_bot']++;
                    continue;
                }
                if (NakerVerificationService::isNonSemarangSiteId((int)($cso['site_id'] ?? 0)) || empty($cso['is_semarang'])) {
                    $counts['skipped_non_smg_or_bot']++;
                    continue;
                }

                /** @var Employee $emp */
                $emp = $cso['employee'];
                $asn = $nakerCaches['assignments']->get($emp->id) ?? null;
                $svcCode = strtoupper((string)($asn?->service?->code ?? ''));
                if ($asn && in_array($svcCode, ['SUPERVISOR', 'QUALITY_ASSURANCE', 'TEAM_LEADER', 'TRAINER', 'KOORDINATOR_QA', 'NON_CSO_SUPPORT', 'BACK_OFFICE'], true)) {
                    $counts['skipped_non_smg_or_bot']++;
                    continue;
                }

                // Rule Check 2: Kondisi TIDAK ADA RESPON
                $keluhanRaw = trim((string)($row['keluhan'] ?? ''));
                $kondisiRaw = trim((string)($row['nama_kondisi'] ?? ''));
                if (preg_match('/TIDAK\s+ADA\s+RESPON|NO\s+RESPON/i', "{$keluhanRaw} {$kondisiRaw}")) {
                    $counts['skipped_no_response']++;
                    continue;
                }

                // Rule Check 3: Eliminasi Real Monitoring (cegah double sampling)
                $checkRm = function (string $val) use ($rmKeys): bool {
                    if ($val === '' || $val === '-' || strlen($val) < 3) return false;
                    $clean = preg_replace('/[^A-Z0-9]/', '', $val);
                    return isset($rmKeys[$val]) || ($clean !== '' && isset($rmKeys[$clean]));
                };
                if ($checkRm($uChat) || $checkRm($uCrm)) {
                    $counts['skipped_real_monitoring']++;
                    continue;
                }

                // Rule Check 4: Skip if already actively assigned or completed in this month's bucket
                if (isset($activeAssignmentKeys[$uPrimary]) || ($uChat !== '' && isset($activeAssignmentKeys[$uChat]))) {
                    $counts['skipped_already_assigned']++;
                    continue;
                }

                // Resolve Agent record safely (by canonical name or SIP/NIK)
                $cleanAgentName = trim(preg_replace('/^SMG\s+/i', '', $rawAgent));
                $resolvedNik = $emp->sip_id ?: ('AGT-' . strtoupper(Str::random(8)));
                $agent = Agent::where('name', $emp->name)
                    ->orWhere('name', $rawAgent)
                    ->orWhere('name', $cleanAgentName)
                    ->when($emp->sip_id, fn ($q) => $q->orWhere('nik', $emp->sip_id))
                    ->first();

                if (!$agent) {
                    $finalNik = Agent::where('nik', $resolvedNik)->exists()
                        ? ('AGT-' . strtoupper(Str::random(8)))
                        : $resolvedNik;
                    $agent = Agent::create([
                        'name'             => $emp->name,
                        'nik'              => $finalNik,
                        'channel'          => 'Digilive',
                        'period_month'     => $periodCode,
                        'status'           => 'Meet Target',
                        'ca_score'         => 100.0,
                        'fcr_score'        => 100.0,
                        'evaluation_count' => 0,
                        'team_leader_id'   => $asn?->team_leader_id,
                        'trainer_id'       => $asn?->trainer_id,
                        'site_id'          => $emp->site_id ?: $smgSite->id,
                        'cso_classification' => NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER,
                        'is_naker_verified'  => true,
                    ]);
                }

                $viaInfo = $this->resolveViaSubService($row['via'] ?? '');
                $catModel = $resolveDigiliveCategory($keluhanRaw);
                $subCatModel = $resolveSubCategory($catModel->id, $kondisiRaw);

                $csatRating = max(1, min(2, (int)($row['rating'] ?? 1)));
                $commentTxt = trim((string)($row['comment'] ?? ''));
                $reasonTxt = $commentTxt !== '' ? "Pelayanan CSO: {$commentTxt}" : 'Pelayanan CSO (Bad Rating)';
                $custIdpel = mb_substr(trim((string)($row['id_pelanggan'] ?? '')), 0, 50);
                $isPelanggan = $custIdpel !== '' && $custIdpel !== '-' && !str_contains(strtoupper($custIdpel), 'NON');
                $custName = mb_substr(trim((string)($row['nama_pengguna'] ?? '')) ?: ($isPelanggan ? 'Pelanggan' : 'Non-Pelanggan'), 0, 150);

                $txTime = '12:00:00';
                if (!empty($row['jam'])) {
                    try {
                        $txTime = Carbon::parse($row['jam'])->format('H:i:s');
                    } catch (Throwable) {
                        $txTime = '12:00:00';
                    }
                }
                $txCarbon = Carbon::parse("{$yesterdayYmd} {$txTime}", 'Asia/Jakarta');

                $hashtag = mb_substr(trim(sprintf(
                    '#ICHAT:%s #ICHAT_VIA:%s%s %s',
                    $primaryId,
                    $viaInfo['tag'],
                    $idCrm !== '' ? " #ICRM:{$idCrm}" : '',
                    $isPelanggan ? "#PELANGGAN:{$custIdpel}" : '#NON_PELANGGAN'
                )), 0, 255);

                // Validate against existing iChat pool (match existing uploaded CRM_RAW record first)
                $existingCa = CaAssessment::where('source', 'CRM_RAW')
                    ->where(function ($q) use ($primaryId, $idChat) {
                        $q->where('ticket_id', $primaryId)
                          ->orWhere('ichat_ticket_id', $primaryId)
                          ->orWhere('source_ca', $primaryId);
                        if ($idChat !== '' && $idChat !== $primaryId) {
                            $q->orWhere('ticket_id', $idChat)->orWhere('ichat_ticket_id', $idChat);
                        }
                    })
                    ->first();

                if ($existingCa) {
                    $updateCa = [
                        'is_bad_rating'      => true,
                        'csat_rating'        => $csatRating,
                        'bad_rating_reason'  => mb_substr($reasonTxt, 0, 255),
                        'agent_id'           => $existingCa->agent_id ?: $agent->id,
                        'employee_id'        => $existingCa->employee_id ?: $emp->id,
                        'cso_classification' => NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER,
                        'is_naker_verified'  => true,
                        'site_id'            => $smgSite->id,
                        'service_id'         => $digiliveService->id,
                    ];
                    if (empty($existingCa->ichat_ticket_id) && $idChat !== '') {
                        $updateCa['ichat_ticket_id'] = $idChat;
                    }
                    if (empty($existingCa->icrm_ticket_id) && $idCrm !== '') {
                        $updateCa['icrm_ticket_id'] = $idCrm;
                    }
                    if (empty($existingCa->customer_idpel) && $isPelanggan) {
                        $updateCa['customer_idpel'] = $custIdpel;
                        $updateCa['customer_type'] = 'PELANGGAN';
                    }
                    if (empty($existingCa->customer_name) && $custName !== '') {
                        $updateCa['customer_name'] = $custName;
                    }
                    if (!str_contains(strtoupper((string)$existingCa->hashtag), '#ICHAT_VIA:')) {
                        $updateCa['hashtag'] = $hashtag;
                    }
                    $updateCa['source_layanan'] = $viaInfo['name'];
                    if (empty($existingCa->category_id)) {
                        $updateCa['category_id'] = $catModel->id;
                    }
                    if (empty($existingCa->sub_category_id) && $subCatModel) {
                        $updateCa['sub_category_id'] = $subCatModel->id;
                    }
                    $existingCa->update($updateCa);
                    $counts['matched_ichat_pool']++;
                } else {
                    $cleanIdca = 'BR-' . $primaryId;
                    $summaryText = implode(' • ', array_filter([
                        "[{$viaInfo['name']}]",
                        $idCrm !== '' ? "Ref iCRM: {$idCrm}" : null,
                        $kondisiRaw ?: null,
                        $commentTxt ?: 'Pelayanan CSO (Bad Rating)',
                    ]));

                    CaAssessment::updateOrCreate(
                        ['idca' => $cleanIdca],
                        [
                            'ticket_id'          => $primaryId,
                            'ichat_ticket_id'    => $idChat ?: $primaryId,
                            'icrm_ticket_id'     => $idCrm !== '' ? $idCrm : null,
                            'omni_ticket_id'     => null,
                            'site_id'            => $smgSite->id,
                            'service_id'         => $digiliveService->id,
                            'category_id'        => $catModel->id,
                            'sub_category_id'    => $subCatModel?->id,
                            'platform_id'        => $platformDefault?->id,
                            'agent_id'           => $agent->id,
                            'employee_id'        => $emp->id,
                            'qa_id'              => $qaUser?->id,
                            'agent_name'         => $agent->name,
                            'qa_name'            => $qaUser?->name,
                            'customer_name'      => $custName,
                            'customer_type'      => $isPelanggan ? 'PELANGGAN' : 'NON_PELANGGAN',
                            'customer_idpel'     => $isPelanggan ? $custIdpel : null,
                            'transaction_at'     => $txCarbon,
                            'measurement_at'     => $txCarbon,
                            'source_ca'          => $primaryId,
                            'source_layanan'     => $viaInfo['name'],
                            'hashtag'            => $hashtag,
                            'summary'            => mb_substr($summaryText, 0, 500),
                            'source'             => 'CRM_RAW',
                            'source_system'      => 'CRM_RAW',
                            'source_file'        => 'monitoring-badrating-sheet',
                            'cso_classification' => NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER,
                            'is_naker_verified'  => true,
                            'is_bad_rating'      => true,
                            'csat_rating'        => $csatRating,
                            'bad_rating_reason'  => mb_substr($reasonTxt, 0, 255),
                            'imported_at'        => now(),
                        ]
                    );
                    $counts['injected_new_pool']++;
                }

                $brPayload = [
                    'no_transaksi'        => $idCrm !== '' ? mb_substr($idCrm, 0, 100) : null,
                    'customer_name'       => mb_substr($custName, 0, 150),
                    'agent_name'          => mb_substr((string)$agent->name, 0, 150),
                    'csat_rating'         => $csatRating,
                    'bad_rating_reason'   => $reasonTxt,
                    'transaction_date'    => $txCarbon,
                    'is_matched_sampling' => false,
                    'matched_qa_name'     => null,
                    'file_name'           => mb_substr('GoogleSheet:' . ($row['sheet_name'] ?? 'SMG'), 0, 250),
                ];
                if ($hasSheetCols) {
                    $brPayload['ichat_ticket_id'] = mb_substr($idChat ?: $primaryId, 0, 100);
                    $brPayload['icrm_ticket_id'] = $idCrm !== '' ? mb_substr($idCrm, 0, 100) : null;
                    $brPayload['customer_idpel'] = $isPelanggan ? mb_substr($custIdpel, 0, 80) : null;
                    $brPayload['keluhan'] = mb_substr((string)$catModel->name, 0, 100);
                    $brPayload['nama_kondisi'] = $kondisiRaw !== '' ? mb_substr($kondisiRaw, 0, 180) : null;
                    $brPayload['status_advice'] = 'Pelayanan CSO';
                    $brPayload['via_channel'] = mb_substr((string)$viaInfo['name'], 0, 80);
                    $brPayload['qa_sampling_sheet'] = null;
                    $brPayload['source_sheet_name'] = mb_substr((string)($row['sheet_name'] ?? ''), 0, 120);
                    $brPayload['is_priority_bad_rating'] = true;
                    $brPayload['is_eliminated_only'] = false;
                }

                BadRatingTicket::updateOrCreate(
                    [
                        'ticket_id'      => mb_substr($primaryId, 0, 100),
                        'source_channel' => 'iChat',
                        'period_month'   => $periodCode,
                    ],
                    $brPayload
                );
            }

            // 2. Register sheet rows already sampled by QA (QA Sampling != "") to eliminate from regular pool
            foreach ($alreadySampledBlocks as $blk) {
                $tid = mb_substr(trim((string)($blk['id_chat'] ?: ($blk['id_tiket_crm'] ?? ''))), 0, 100);
                if ($tid === '') continue;
                $qaSheet = mb_substr(trim((string)($blk['qa_sampling'] ?? '')), 0, 120);
                $idCrm = mb_substr(trim((string)($blk['id_tiket_crm'] ?? '')), 0, 100);
                $blkPeriod = !empty($blk['raw_date_ymd'])
                    ? Carbon::parse($blk['raw_date_ymd'], 'Asia/Jakarta')->format('Y-m')
                    : $periodCode;

                $brBlockPayload = [
                    'no_transaksi'        => $idCrm !== '' ? $idCrm : null,
                    'customer_name'       => mb_substr(trim((string)($blk['nama_pengguna'] ?? '')), 0, 150) ?: null,
                    'agent_name'          => mb_substr(trim((string)($blk['nama_agent'] ?? '')), 0, 150) ?: null,
                    'csat_rating'         => max(1, min(2, (int)($blk['rating'] ?? 1))),
                    'bad_rating_reason'   => 'Sudah Disampling Sheet oleh ' . $qaSheet,
                    'is_matched_sampling' => true,
                    'matched_qa_name'     => mb_substr($qaSheet, 0, 150) ?: null,
                    'file_name'           => mb_substr('GoogleSheet:' . ($blk['sheet_name'] ?? 'SMG'), 0, 250),
                ];
                if ($hasSheetCols) {
                    $brBlockPayload['ichat_ticket_id'] = mb_substr(trim((string)($blk['id_chat'] ?? '')) ?: $tid, 0, 100);
                    $brBlockPayload['icrm_ticket_id'] = $idCrm !== '' ? $idCrm : null;
                    $brBlockPayload['status_advice'] = mb_substr(trim((string)($blk['status_advice'] ?? '')), 0, 120);
                    $brBlockPayload['via_channel'] = mb_substr(trim((string)($blk['via'] ?? '')), 0, 80);
                    $brBlockPayload['qa_sampling_sheet'] = $qaSheet;
                    $brBlockPayload['source_sheet_name'] = mb_substr((string)($blk['sheet_name'] ?? ''), 0, 120);
                    $brBlockPayload['is_priority_bad_rating'] = false;
                    $brBlockPayload['is_eliminated_only'] = true;
                }
                BadRatingTicket::updateOrCreate(
                    [
                        'ticket_id'      => $tid,
                        'source_channel' => 'iChat',
                        'period_month'   => $blkPeriod,
                    ],
                    $brBlockPayload
                );

                // Ensure existing un-distributed pool copy won't enter Priority Bad Rating
                CaAssessment::where('source', 'CRM_RAW')
                    ->where('is_bad_rating', true)
                    ->where(function ($q) use ($tid) {
                        $q->where('ticket_id', $tid)->orWhere('ichat_ticket_id', $tid)->orWhere('source_ca', $tid);
                    })
                    ->update(['is_bad_rating' => false]);

                $counts['eliminated_qa_sampled_sheet']++;
            }

            // 3. Register yesterday Low-CSAT rows with Status Advice != "Pelayanan CSO" as eliminated-only (per rules)
            foreach ($nonCsoAdviceBlocks as $blk) {
                $tid = mb_substr(trim((string)($blk['id_chat'] ?: ($blk['id_tiket_crm'] ?? ''))), 0, 100);
                if ($tid === '') continue;
                $idCrm = mb_substr(trim((string)($blk['id_tiket_crm'] ?? '')), 0, 100);
                $adviceLbl = mb_substr(trim((string)($blk['status_advice'] ?? 'Non-Pelayanan CSO')), 0, 120);

                $brNonCsoPayload = [
                    'no_transaksi'        => $idCrm !== '' ? $idCrm : null,
                    'customer_name'       => mb_substr(trim((string)($blk['nama_pengguna'] ?? '')), 0, 150) ?: null,
                    'agent_name'          => mb_substr(trim((string)($blk['nama_agent'] ?? '')), 0, 150) ?: null,
                    'csat_rating'         => max(1, min(2, (int)($blk['rating'] ?? 1))),
                    'bad_rating_reason'   => "{$adviceLbl} (Dieliminasi Non-Pelayanan CSO)",
                    'is_matched_sampling' => false,
                    'matched_qa_name'     => null,
                    'file_name'           => mb_substr('GoogleSheet:' . ($blk['sheet_name'] ?? 'SMG'), 0, 250),
                ];
                if ($hasSheetCols) {
                    $brNonCsoPayload['ichat_ticket_id'] = mb_substr(trim((string)($blk['id_chat'] ?? '')) ?: $tid, 0, 100);
                    $brNonCsoPayload['icrm_ticket_id'] = $idCrm !== '' ? $idCrm : null;
                    $brNonCsoPayload['keluhan'] = mb_substr(trim((string)($blk['keluhan'] ?? '')), 0, 100) ?: null;
                    $brNonCsoPayload['nama_kondisi'] = mb_substr(trim((string)($blk['nama_kondisi'] ?? '')), 0, 180) ?: null;
                    $brNonCsoPayload['status_advice'] = $adviceLbl;
                    $brNonCsoPayload['via_channel'] = mb_substr(trim((string)($blk['via'] ?? '')), 0, 80);
                    $brNonCsoPayload['qa_sampling_sheet'] = null;
                    $brNonCsoPayload['source_sheet_name'] = mb_substr((string)($blk['sheet_name'] ?? ''), 0, 120);
                    $brNonCsoPayload['is_priority_bad_rating'] = false;
                    $brNonCsoPayload['is_eliminated_only'] = true;
                }
                BadRatingTicket::updateOrCreate(
                    [
                        'ticket_id'      => $tid,
                        'source_channel' => 'iChat',
                        'period_month'   => $periodCode,
                    ],
                    $brNonCsoPayload
                );

                CaAssessment::where('source', 'CRM_RAW')
                    ->where('is_bad_rating', true)
                    ->where(function ($q) use ($tid) {
                        $q->where('ticket_id', $tid)->orWhere('ichat_ticket_id', $tid)->orWhere('source_ca', $tid);
                    })
                    ->update(['is_bad_rating' => false]);

                $counts['eliminated_non_cso_advice']++;
            }
        });

        $lastPoolSync = [
            'synced_at'      => now()->toIso8601String(),
            'yesterday_date' => $yesterdayYmd,
            'period_code'    => $periodCode,
            'counts'         => $counts,
        ];
        $source->update([
            'cached_summary' => [
                'yesterday_date'         => $yesterdayYmd,
                'stats'                  => $scrapeStats,
                'already_sampled_blocks' => $alreadySampledBlocks,
                'non_cso_advice_blocks'  => $nonCsoAdviceBlocks,
                'last_pool_sync'         => $lastPoolSync,
            ],
        ]);

        $annotated = $this->annotateRowsWithPoolStatus($eligibleRows, $yesterdayYmd, $periodCode);

        return response()->json([
            'success' => true,
            'message' => sprintf(
                'Validasi & Injek Pool selesai (%s): %d cocok pool iChat, %d baru diinjek (%d total siap prioritas Digilive), %d diblokir (QA Sheet/Real Monit/Non-CSO).',
                $yesterdayYmd,
                $counts['matched_ichat_pool'],
                $counts['injected_new_pool'],
                $counts['matched_ichat_pool'] + $counts['injected_new_pool'],
                $counts['skipped_real_monitoring'] + $counts['eliminated_qa_sampled_sheet'] + $counts['eliminated_non_cso_advice']
            ),
            'data' => [
                'yesterday_date' => $yesterdayYmd,
                'counts'         => $counts,
                'last_pool_sync' => $lastPoolSync,
                'scraped_rows'   => $annotated,
            ],
        ]);
    }

    /**
     * DELETE /api/sampling/badrating-sheet/settings (Supervisor / Admin ONLY)
     */
    public function disconnect(Request $request): JsonResponse
    {
        if ($authErr = $this->requireSupervisor($request)) {
            return $authErr;
        }

        $source = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::BAD_RATING_TAB_KEY)->first();
        if ($source) {
            $source->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Koneksi Google Spreadsheet Monitoring Bad Rating telah diputuskan.',
        ]);
    }
}
