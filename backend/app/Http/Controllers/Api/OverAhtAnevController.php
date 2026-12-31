<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExternalSpreadsheetSheet;
use App\Models\ExternalSpreadsheetSource;
use App\Services\GoogleSpreadsheetSyncService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class OverAhtAnevController extends Controller
{
    protected GoogleSpreadsheetSyncService $syncService;

    public function __construct(GoogleSpreadsheetSyncService $syncService)
    {
        $this->syncService = $syncService;
    }

    protected function isSupervisorRole(?object $user): bool
    {
        if (!$user) return false;
        $role = strtolower(trim((string)($user->role ?? '')));
        return in_array($role, ['supervisor', 'admin', 'superadmin'], true);
    }

    protected function isBlindToQa(?object $user): bool
    {
        if (!$user) return true;
        $role = strtolower(trim((string)($user->role ?? '')));
        return in_array($role, ['team_leader', 'tl', 'trainer', 'trn', 'agent', 'cso'], true);
    }

    protected function resolveSheetShortcutUrl(ExternalSpreadsheetSource $source, ExternalSpreadsheetSheet $sh): ?string
    {
        $custom = GoogleSpreadsheetSyncService::sanitizeShortcutUrl($sh->shortcut_url);
        if ($custom !== null) {
            return $custom;
        }
        return GoogleSpreadsheetSyncService::buildDefaultSheetShortcutUrl($source->spreadsheet_id, $sh->gid);
    }

    protected function assertSupervisor(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }
        if (!$this->isSupervisorRole($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Pengaturan link API Google Spreadsheet hanya dapat diakses oleh Supervisor / Admin.',
            ], 403);
        }
        return null;
    }

    /**
     * Read processed Over AHT & Anev Layanan workbook & selected sheet (All authenticated roles).
     * Strictly hides spreadsheet_url, spreadsheet_id, gid, & credentials from non-Supervisor roles.
     * GET /api/over-aht-anev/data?sheet={slug}
     */
    public function data(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $isSupervisor = $this->isSupervisorRole($user);
        $blindToQa = $this->isBlindToQa($user);
        $requestedSlug = trim((string)$request->query('sheet', ''));

        $source = ExternalSpreadsheetSource::with('sheets')
            ->where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)
            ->first();

        if (!$source || !$source->is_active || empty($source->spreadsheet_url)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'is_configured'         => false,
                    'can_manage_settings'   => $isSupervisor,
                    'workbook_title'        => null,
                    'aht_threshold_minutes' => GoogleSpreadsheetSyncService::DEFAULT_AHT_THRESHOLD_MINUTES,
                    'auto_sync_minutes'     => 5,
                    'last_synced_at'        => null,
                    'last_sync_status'      => null,
                    'sheets'                => [],
                    'active_sheet'          => null,
                ],
            ]);
        }

        // Server-side auto-refresh when TTL elapsed (with mutex lock to avoid duplicate concurrent fetches)
        $ttlMinutes = (int)($source->auto_sync_minutes ?? 5);
        $isStale = $ttlMinutes > 0 && (
            $source->last_synced_at === null
            || abs($source->last_synced_at->diffInSeconds(now())) >= max(55, ($ttlMinutes * 60) - 3)
        );
        if ($isStale) {
            @set_time_limit(180);
            @ini_set('memory_limit', '512M');
            $lock = Cache::lock('over_aht_anev_autosync_' . $source->id, 90);
            if ($lock->get()) {
                try {
                    $source = $this->syncService->syncWorkbookSource($source);
                } catch (Throwable) {
                    // Keep cached sheets silently for uninterrupted monitoring
                } finally {
                    $lock->release();
                }
            }
        }

        $allSheets = $source->sheets ?: collect();

        // Check explicit request to a QA-restricted sheet by a Blind Audit role -> 403
        if ($requestedSlug !== '' && $blindToQa) {
            $targetCheck = $allSheets->firstWhere('sheet_slug', $requestedSlug);
            if ($targetCheck && $targetCheck->is_qa_restricted) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak. Sheet evaluasi personal QA terproteksi di bawah aturan Blind Audit.',
                ], 403);
            }
        }

        $accessibleSheets = $allSheets->filter(function (ExternalSpreadsheetSheet $sh) use ($blindToQa) {
            if (!$sh->is_visible) return false;
            if ($blindToQa && $sh->is_qa_restricted) return false;
            return true;
        })->values();

        if ($accessibleSheets->isEmpty() && $allSheets->isNotEmpty()) {
            // Fallback: if SPV toggled nothing visible, show non-restricted sheets
            $accessibleSheets = $allSheets->filter(fn($sh) => !$blindToQa || !$sh->is_qa_restricted)->values();
        }

        $activeSheet = $requestedSlug !== ''
            ? $accessibleSheets->firstWhere('sheet_slug', $requestedSlug)
            : null;
        if (!$activeSheet) {
            $activeSheet = $accessibleSheets->first();
        }

        $sheetTabs = $accessibleSheets->map(function (ExternalSpreadsheetSheet $sh) use ($source) {
            $processedMeta = is_array($sh->processed_payload) ? ($sh->processed_payload['kpis'] ?? []) : [];
            return [
                'sheet_index'      => (int)$sh->sheet_index,
                'sheet_slug'       => $sh->sheet_slug,
                'sheet_name'       => $sh->sheet_name,
                'sheet_category'   => $sh->sheet_category,
                'shortcut_url'     => $this->resolveSheetShortcutUrl($source, $sh),
                'row_count'        => (int)$sh->row_count,
                'col_count'        => (int)$sh->col_count,
                'is_qa_restricted' => (bool)$sh->is_qa_restricted,
                'kpis'             => $processedMeta,
            ];
        })->values();

        $activePayload = null;
        if ($activeSheet) {
            $headers = is_array($activeSheet->cached_headers) ? $activeSheet->cached_headers : [];
            $rows = is_array($activeSheet->cached_rows) ? $activeSheet->cached_rows : [];
            $processed = is_array($activeSheet->processed_payload) ? $activeSheet->processed_payload : [];

            // Blind Audit Masking on shared sheets containing QA columns
            if ($blindToQa) {
                $qaCols = $processed['columns_detected']['qa_cols'] ?? [];
                if (!empty($qaCols)) {
                    foreach ($rows as &$r) {
                        if (!is_array($r)) continue;
                        foreach ($qaCols as $qc) {
                            if (isset($r[$qc]) && trim((string)$r[$qc]) !== '') {
                                $r[$qc] = 'QA Evaluator (Terproteksi)';
                            }
                        }
                    }
                    unset($r);
                }
            }

            $activePayload = [
                'sheet_index'      => (int)$activeSheet->sheet_index,
                'sheet_slug'       => $activeSheet->sheet_slug,
                'sheet_name'       => $activeSheet->sheet_name,
                'sheet_category'   => $activeSheet->sheet_category,
                'shortcut_url'     => $this->resolveSheetShortcutUrl($source, $activeSheet),
                'row_count'        => (int)($activeSheet->row_count ?: count($rows)),
                'stored_row_count' => count($rows),
                'col_count'        => count($headers),
                'headers'          => $headers,
                'rows'             => $rows,
                'processed'        => $processed,
                'last_synced_at'   => $activeSheet->last_synced_at?->toIso8601String(),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'is_configured'         => true,
                'can_manage_settings'   => $isSupervisor,
                'workbook_title'        => $source->workbook_title ?: 'Google Spreadsheet Terhubung',
                'aht_threshold_minutes' => (int)($source->aht_threshold_minutes ?: GoogleSpreadsheetSyncService::DEFAULT_AHT_THRESHOLD_MINUTES),
                'auto_sync_minutes'     => $ttlMinutes,
                'last_synced_at'        => $source->last_synced_at?->toIso8601String(),
                'last_sync_status'      => $source->last_sync_status,
                'sync_notice'           => ($source->last_sync_status === 'failed' && $isSupervisor) ? $source->last_error : null,
                'sheets'                => $sheetTabs,
                'active_sheet'          => $activePayload,
            ],
        ]);
    }

    /**
     * Get 1-link workbook config & all detected sheet configs (Supervisor / Admin ONLY).
     * GET /api/over-aht-anev/settings
     */
    public function settings(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $source = ExternalSpreadsheetSource::with('sheets')
            ->where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)
            ->first();

        if (!$source) {
            return response()->json([
                'success' => true,
                'data' => [
                    'configured'            => false,
                    'spreadsheet_url'       => '',
                    'workbook_title'        => '',
                    'spreadsheet_id'        => '',
                    'auth_mode'             => 'public_link',
                    'has_api_key'           => false,
                    'has_service_account'   => false,
                    'auto_sync_minutes'     => 5,
                    'aht_threshold_minutes' => GoogleSpreadsheetSyncService::DEFAULT_AHT_THRESHOLD_MINUTES,
                    'is_active'             => true,
                    'last_synced_at'        => null,
                    'last_sync_status'      => null,
                    'last_error'            => null,
                    'row_count'             => 0,
                    'updated_by_name'       => null,
                    'sheets'                => [],
                ],
            ]);
        }

        $sheets = $source->sheets->map(fn(ExternalSpreadsheetSheet $sh) => [
            'sheet_index'      => (int)$sh->sheet_index,
            'gid'              => $sh->gid,
            'shortcut_url'     => $this->resolveSheetShortcutUrl($source, $sh),
            'sheet_name'       => $sh->sheet_name,
            'sheet_slug'       => $sh->sheet_slug,
            'sheet_category'   => $sh->sheet_category,
            'is_visible'       => (bool)$sh->is_visible,
            'is_qa_restricted' => (bool)$sh->is_qa_restricted,
            'header_row'       => (int)$sh->header_row,
            'row_count'        => (int)$sh->row_count,
            'col_count'        => (int)$sh->col_count,
        ])->values();

        return response()->json([
            'success' => true,
            'data' => [
                'configured'            => !empty($source->spreadsheet_url),
                'spreadsheet_url'       => $source->spreadsheet_url ?: '',
                'workbook_title'        => $source->workbook_title ?: '',
                'spreadsheet_id'        => $source->spreadsheet_id ?: '',
                'auth_mode'             => $source->auth_mode ?: 'public_link',
                'has_api_key'           => !empty($source->api_key_encrypted),
                'has_service_account'   => !empty($source->service_account_json_encrypted),
                'auto_sync_minutes'     => (int)($source->auto_sync_minutes ?? 5),
                'aht_threshold_minutes' => (int)($source->aht_threshold_minutes ?: GoogleSpreadsheetSyncService::DEFAULT_AHT_THRESHOLD_MINUTES),
                'is_active'             => (bool)$source->is_active,
                'last_synced_at'        => $source->last_synced_at?->toIso8601String(),
                'last_sync_status'      => $source->last_sync_status,
                'last_error'            => $source->last_error,
                'row_count'             => (int)$source->row_count,
                'updated_by_name'       => $source->updated_by_name,
                'sheets'                => $sheets,
            ],
        ]);
    }

    /**
     * Auto-detect all sheets inside 1 Google Spreadsheet URL & return processed previews (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/detect-sheets (and alias /test-connection)
     */
    public function detectSheets(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        $existing = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)->first();
        $spreadsheetUrl = trim((string)$request->input('spreadsheet_url', $existing?->spreadsheet_url ?? ''));
        $authMode = (string)$request->input('auth_mode', $existing?->auth_mode ?: 'public_link');
        $ahtThreshold = max(1, (int)$request->input('aht_threshold_minutes', $existing?->aht_threshold_minutes ?? GoogleSpreadsheetSyncService::DEFAULT_AHT_THRESHOLD_MINUTES));
        $sheetOverrides = (array)$request->input('sheet_overrides', []);

        $apiKey = trim((string)$request->input('api_key', ''));
        $saJson = trim((string)$request->input('service_account_json', ''));
        if ($apiKey === '' && $existing && !empty($existing->api_key_encrypted)) {
            try { $apiKey = Crypt::decryptString($existing->api_key_encrypted); } catch (Throwable) { $apiKey = ''; }
        }
        if ($saJson === '' && $existing && !empty($existing->service_account_json_encrypted)) {
            try { $saJson = Crypt::decryptString($existing->service_account_json_encrypted); } catch (Throwable) { $saJson = ''; }
        }

        try {
            $result = $this->syncService->fetchWorkbook([
                'spreadsheet_url'       => $spreadsheetUrl,
                'auth_mode'             => $authMode,
                'api_key'               => $apiKey,
                'service_account_json'  => $saJson,
                'aht_threshold_minutes' => $ahtThreshold,
                'sheet_overrides'       => $sheetOverrides,
            ]);

            $previewSheets = array_map(fn($sh) => [
                'sheet_index'      => $sh['sheet_index'],
                'gid'              => $sh['gid'],
                'shortcut_url'     => $sh['shortcut_url'] ?? null,
                'sheet_name'       => $sh['sheet_name'],
                'sheet_slug'       => $sh['sheet_slug'],
                'sheet_category'   => $sh['sheet_category'],
                'is_visible'       => $sh['is_visible'],
                'is_qa_restricted' => $sh['is_qa_restricted'],
                'header_row'       => $sh['header_row'],
                'row_count'        => $sh['row_count'],
                'col_count'        => $sh['col_count'],
                'headers'          => array_slice($sh['headers'], 0, 10),
                'preview_rows'     => array_slice($sh['rows'], 0, 3),
                'kpis'             => $sh['processed_payload']['kpis'] ?? [],
            ], $result['sheets']);

            return response()->json([
                'success' => true,
                'message' => 'Berhasil mendeteksi ' . count($previewSheets) . " sheet dari workbook \"{$result['workbook_title']}\".",
                'data' => [
                    'workbook_title' => $result['workbook_title'],
                    'spreadsheet_id' => $result['parsed']['spreadsheet_id'],
                    'kind'           => $result['parsed']['kind'],
                    'sheets'         => $previewSheets,
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Save 1 master Google Spreadsheet link + sheet toggles, and sync all detected sheets (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/settings
     */
    public function saveSettings(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        $user = $request->user();
        $url = trim((string)$request->input('spreadsheet_url', ''));
        if ($url === '') {
            return response()->json(['success' => false, 'message' => 'Link Google Spreadsheet wajib diisi.'], 422);
        }

        try {
            $parsed = GoogleSpreadsheetSyncService::parseGoogleUrl($url);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $existing = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)->first();

        $authMode = (string)$request->input('auth_mode', $existing?->auth_mode ?: 'public_link');
        if (!in_array($authMode, ['public_link', 'api_key', 'service_account', 'apps_script_json'], true)) {
            $authMode = 'public_link';
        }
        if ($parsed['kind'] === 'apps_script_json') {
            $authMode = 'apps_script_json';
        }

        $apiKeyEncrypted = $existing?->api_key_encrypted;
        if ($request->boolean('clear_api_key')) {
            $apiKeyEncrypted = null;
        } elseif ($request->filled('api_key')) {
            $apiKeyEncrypted = Crypt::encryptString(trim((string)$request->input('api_key')));
        }

        $saEncrypted = $existing?->service_account_json_encrypted;
        if ($request->boolean('clear_service_account')) {
            $saEncrypted = null;
        } elseif ($request->filled('service_account_json')) {
            $saRaw = trim((string)$request->input('service_account_json'));
            $decoded = json_decode($saRaw, true);
            if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
                return response()->json(['success' => false, 'message' => 'Format Service Account JSON tidak valid.'], 422);
            }
            $saEncrypted = Crypt::encryptString($saRaw);
        }

        $ahtThreshold = max(1, min(120, (int)$request->input('aht_threshold_minutes', $existing?->aht_threshold_minutes ?? 10)));
        $autoSyncMin = max(0, min(1440, (int)$request->input('auto_sync_minutes', $existing?->auto_sync_minutes ?? 5)));
        $sheetOverrides = is_array($request->input('sheet_overrides')) ? $request->input('sheet_overrides') : [];

        $source = ExternalSpreadsheetSource::updateOrCreate(
            ['tab_key' => GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY],
            [
                'title'                          => 'Over AHT & Anev Layanan Workbook',
                'spreadsheet_url'                => $parsed['normalized_url'],
                'spreadsheet_id'                 => $parsed['spreadsheet_id'],
                'gid'                            => $parsed['gid'],
                'auth_mode'                      => $authMode,
                'api_key_encrypted'              => $apiKeyEncrypted,
                'service_account_json_encrypted' => $saEncrypted,
                'auto_sync_minutes'              => $autoSyncMin,
                'aht_threshold_minutes'          => $ahtThreshold,
                'is_active'                      => true,
                'updated_by'                     => $user?->id,
                'updated_by_name'                => $user?->name,
            ]
        );

        try {
            $source = $this->syncService->syncWorkbookSource($source, $sheetOverrides);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Link tersimpan, namun sinkronisasi multi-sheet gagal: ' . $e->getMessage(),
            ], 422);
        }

        $sheetCount = $source->sheets->count();
        NotificationService::send([
            'title'      => 'Workbook Over AHT & Anev Layanan Tersambung',
            'message'    => "Supervisor ({$user?->name}) menghubungkan 1 workbook Google Spreadsheet ({$sheetCount} sheet terdeteksi).",
            'type'       => 'system',
            'action_url' => '/over-aht-anev',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Berhasil menghubungkan workbook & mengolah {$sheetCount} sheet!",
            'data'    => ['sheet_count' => $sheetCount, 'workbook_title' => $source->workbook_title],
        ]);
    }

    /**
     * Trigger manual re-sync of all sheets from the single master link (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/sync
     */
    public function syncNow(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        $source = ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)->first();
        if (!$source || empty($source->spreadsheet_url)) {
            return response()->json(['success' => false, 'message' => 'Link Google Spreadsheet belum dihubungkan oleh Supervisor.'], 422);
        }

        try {
            $fresh = $this->syncService->syncWorkbookSource($source);
            return response()->json([
                'success' => true,
                'message' => 'Berhasil menyinkronkan & mengolah ' . $fresh->sheets->count() . ' sheet (' . $fresh->row_count . ' total baris).',
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Disconnect master workbook & purge all cached sheets (Supervisor / Admin ONLY).
     * DELETE /api/over-aht-anev/settings/{tabKey?}
     */
    public function disconnect(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        ExternalSpreadsheetSource::where('tab_key', GoogleSpreadsheetSyncService::WORKBOOK_TAB_KEY)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Koneksi workbook Google Spreadsheet & seluruh cache sheet berhasil dihapus.',
        ]);
    }
}
