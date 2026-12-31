<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExternalSpreadsheetSource;
use App\Services\GoogleSpreadsheetSyncService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        if (!$user) {
            return false;
        }
        $role = strtolower(trim((string)($user->role ?? '')));
        return in_array($role, ['supervisor', 'admin', 'superadmin'], true);
    }

    protected function isBlindToQa(?object $user): bool
    {
        if (!$user) {
            return true;
        }
        $role = strtolower(trim((string)($user->role ?? '')));
        return in_array($role, ['team_leader', 'tl', 'trainer', 'trn', 'agent', 'cso'], true);
    }

    protected function assertSupervisor(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!$this->isSupervisorRole($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Pengaturan link API Google Spreadsheet hanya dapat diakses oleh Supervisor / Admin.',
            ], 403);
        }

        return null;
    }

    protected function normalizeTabKey(?string $tab): string
    {
        $clean = strtolower(trim((string)$tab));
        return in_array($clean, [GoogleSpreadsheetSyncService::TAB_OVER_AHT, GoogleSpreadsheetSyncService::TAB_ANEV_LAYANAN], true)
            ? $clean
            : GoogleSpreadsheetSyncService::TAB_OVER_AHT;
    }

    /**
     * Read synced data for Over AHT or Anev Layanan (All authenticated roles).
     * NEVER exposes spreadsheet URL, spreadsheet ID, GID, or credentials to non-Supervisor users.
     * GET /api/over-aht-anev/data?tab=over_aht|anev_layanan
     */
    public function data(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $isSupervisor = $this->isSupervisorRole($user);
        $blindToQa = $this->isBlindToQa($user);
        $tabKey = $this->normalizeTabKey($request->query('tab', GoogleSpreadsheetSyncService::TAB_OVER_AHT));
        $title = GoogleSpreadsheetSyncService::TAB_DEFAULTS[$tabKey] ?? 'Over AHT';

        // Also return connection availability status for both tabs (strictly without URLs/secrets)
        $allSources = ExternalSpreadsheetSource::whereIn('tab_key', array_keys(GoogleSpreadsheetSyncService::TAB_DEFAULTS))
            ->get()
            ->keyBy('tab_key');

        $source = $allSources->get($tabKey);

        // Server-side auto-refresh when cache TTL has elapsed (non-blocking fallback to cached snapshot on transient failure)
        if ($source && $source->is_active && !empty($source->spreadsheet_url)) {
            $ttlMinutes = (int)($source->auto_sync_minutes ?? 5);
            $isStale = $ttlMinutes > 0 && (
                $source->last_synced_at === null
                || abs($source->last_synced_at->diffInMinutes(now())) >= $ttlMinutes
            );

            if ($isStale) {
                try {
                    $source = $this->syncService->syncSourceModel($source);
                    $allSources->put($tabKey, $source);
                } catch (Throwable) {
                    // Keep last valid snapshot silently for viewer continuity
                }
            }
        }

        $tabsMeta = [];
        foreach (GoogleSpreadsheetSyncService::TAB_DEFAULTS as $k => $defaultTitle) {
            $src = $allSources->get($k);
            $tabsMeta[$k] = [
                'tab_key' => $k,
                'title' => $src?->title ?: $defaultTitle,
                'is_configured' => (bool)($src && $src->is_active && !empty($src->spreadsheet_url)),
                'row_count' => (int)($src?->row_count ?? 0),
                'last_synced_at' => $src?->last_synced_at?->toIso8601String(),
                'last_sync_status' => $src?->last_sync_status,
            ];
        }

        if (!$source || !$source->is_active || empty($source->spreadsheet_url)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'tab_key' => $tabKey,
                    'title' => $title,
                    'is_configured' => false,
                    'can_manage_settings' => $isSupervisor,
                    'last_synced_at' => null,
                    'last_sync_status' => null,
                    'headers' => [],
                    'rows' => [],
                    'row_count' => 0,
                    'summary' => [
                        'total_rows' => 0,
                        'total_columns' => 0,
                        'service_breakdown' => [],
                        'over_aht_count' => 0,
                        'normal_aht_count' => 0,
                        'avg_aht_seconds' => null,
                        'avg_aht_formatted' => null,
                    ],
                    'tabs_meta' => $tabsMeta,
                ],
            ]);
        }

        $headers = is_array($source->cached_headers) ? $source->cached_headers : [];
        $rows = is_array($source->cached_rows) ? $source->cached_rows : [];
        $summary = is_array($source->cached_summary) ? $source->cached_summary : [];

        // Blind Audit Rule (AGENTS.md #7): mask QA evaluator identity columns for TL, Trainer, & Agent/CSO
        if ($blindToQa && !empty($summary['qa_columns']) && is_array($summary['qa_columns'])) {
            $qaCols = $summary['qa_columns'];
            foreach ($rows as &$r) {
                if (!is_array($r)) continue;
                foreach ($qaCols as $qCol) {
                    if (isset($r[$qCol]) && trim((string)$r[$qCol]) !== '') {
                        $r[$qCol] = 'QA Evaluator (Terproteksi)';
                    }
                }
            }
            unset($r);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'tab_key' => $tabKey,
                'title' => $source->title ?: $title,
                'is_configured' => true,
                'can_manage_settings' => $isSupervisor,
                'last_synced_at' => $source->last_synced_at?->toIso8601String(),
                'last_sync_status' => $source->last_sync_status,
                'sync_notice' => ($source->last_sync_status === 'failed' && $isSupervisor) ? $source->last_error : null,
                'headers' => $headers,
                'rows' => $rows,
                'row_count' => count($rows),
                'summary' => $summary,
                'tabs_meta' => $tabsMeta,
            ],
        ]);
    }

    /**
     * Get Spreadsheet API connection configuration (Supervisor / Admin ONLY).
     * GET /api/over-aht-anev/settings
     */
    public function settings(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $sources = ExternalSpreadsheetSource::whereIn('tab_key', array_keys(GoogleSpreadsheetSyncService::TAB_DEFAULTS))
            ->get()
            ->keyBy('tab_key');

        $payload = [];
        foreach (GoogleSpreadsheetSyncService::TAB_DEFAULTS as $k => $defaultTitle) {
            $src = $sources->get($k);
            $payload[$k] = [
                'tab_key' => $k,
                'title' => $src?->title ?: $defaultTitle,
                'configured' => (bool)($src && !empty($src->spreadsheet_url)),
                'spreadsheet_url' => $src?->spreadsheet_url ?: '',
                'spreadsheet_id' => $src?->spreadsheet_id ?: '',
                'gid' => $src?->gid ?: '',
                'sheet_name' => $src?->sheet_name ?: '',
                'header_row' => (int)($src?->header_row ?? 0),
                'auth_mode' => $src?->auth_mode ?: 'public_link',
                'has_api_key' => !empty($src?->api_key_encrypted),
                'has_service_account' => !empty($src?->service_account_json_encrypted),
                'auto_sync_minutes' => (int)($src?->auto_sync_minutes ?? 5),
                'is_active' => $src ? (bool)$src->is_active : true,
                'last_synced_at' => $src?->last_synced_at?->toIso8601String(),
                'last_sync_status' => $src?->last_sync_status,
                'last_error' => $src?->last_error,
                'row_count' => (int)($src?->row_count ?? 0),
                'updated_by_name' => $src?->updated_by_name,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Test Google Spreadsheet link before saving (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/test-connection
     */
    public function testConnection(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $tabKey = $this->normalizeTabKey($request->input('tab_key', GoogleSpreadsheetSyncService::TAB_OVER_AHT));
        $existing = ExternalSpreadsheetSource::where('tab_key', $tabKey)->first();

        $spreadsheetUrl = trim((string)$request->input('spreadsheet_url', $existing?->spreadsheet_url ?? ''));
        $apiKey = trim((string)$request->input('api_key', ''));
        $saJson = trim((string)$request->input('service_account_json', ''));
        $authMode = (string)$request->input('auth_mode', $existing?->auth_mode ?: 'public_link');

        if ($apiKey === '' && $existing && !empty($existing->api_key_encrypted)) {
            try {
                $apiKey = Crypt::decryptString($existing->api_key_encrypted);
            } catch (Throwable) {
                $apiKey = '';
            }
        }
        if ($saJson === '' && $existing && !empty($existing->service_account_json_encrypted)) {
            try {
                $saJson = Crypt::decryptString($existing->service_account_json_encrypted);
            } catch (Throwable) {
                $saJson = '';
            }
        }

        try {
            $result = $this->syncService->fetchAndParse([
                'spreadsheet_url' => $spreadsheetUrl,
                'sheet_name' => $request->input('sheet_name', $existing?->sheet_name ?? ''),
                'header_row' => (int)$request->input('header_row', $existing?->header_row ?? 0),
                'auth_mode' => $authMode,
                'api_key' => $apiKey,
                'service_account_json' => $saJson,
            ]);

            return response()->json([
                'success' => true,
                'message' => "Koneksi berhasil! Terbaca {$result['row_count']} baris dan " . count($result['headers']) . ' kolom.',
                'data' => [
                    'spreadsheet_id' => $result['parsed']['spreadsheet_id'],
                    'gid' => $result['parsed']['gid'],
                    'kind' => $result['parsed']['kind'],
                    'headers' => $result['headers'],
                    'preview_rows' => array_slice($result['rows'], 0, 5),
                    'row_count' => $result['row_count'],
                    'summary' => $result['summary'],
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
     * Save Google Spreadsheet API connection for one or both tabs and sync immediately (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/settings
     */
    public function saveSettings(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $user = $request->user();
        $syncNow = $request->boolean('sync_now', true);
        $sourcesInput = $request->input('sources');

        if (!is_array($sourcesInput)) {
            $tabKey = $this->normalizeTabKey($request->input('tab_key', GoogleSpreadsheetSyncService::TAB_OVER_AHT));
            $sourcesInput = [
                $tabKey => $request->only([
                    'title',
                    'spreadsheet_url',
                    'sheet_name',
                    'header_row',
                    'auth_mode',
                    'api_key',
                    'service_account_json',
                    'auto_sync_minutes',
                    'is_active',
                    'clear_api_key',
                    'clear_service_account',
                ]),
            ];
        }

        $savedTabs = [];
        $syncErrors = [];

        foreach ($sourcesInput as $rawKey => $cfg) {
            if (!is_array($cfg)) continue;
            $tabKey = $this->normalizeTabKey((string)$rawKey);
            $defaultTitle = GoogleSpreadsheetSyncService::TAB_DEFAULTS[$tabKey];
            $existing = ExternalSpreadsheetSource::where('tab_key', $tabKey)->first();

            $url = trim((string)($cfg['spreadsheet_url'] ?? ''));
            if ($url === '') {
                // If user emptied a tab URL when saving multi-tab, skip or disconnect cleanly if already existing
                if ($existing && !empty($cfg['disconnect_if_empty'])) {
                    $existing->delete();
                }
                continue;
            }

            try {
                $parsed = GoogleSpreadsheetSyncService::parseGoogleUrl($url);
            } catch (Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => "[{$defaultTitle}] " . $e->getMessage(),
                ], 422);
            }

            $authMode = (string)($cfg['auth_mode'] ?? ($existing?->auth_mode ?: 'public_link'));
            if (!in_array($authMode, ['public_link', 'api_key', 'service_account', 'apps_script_json'], true)) {
                $authMode = 'public_link';
            }
            if ($parsed['kind'] === 'apps_script_json') {
                $authMode = 'apps_script_json';
            }

            $apiKeyEncrypted = $existing?->api_key_encrypted;
            if (!empty($cfg['clear_api_key'])) {
                $apiKeyEncrypted = null;
            } elseif (!empty($cfg['api_key'])) {
                $apiKeyEncrypted = Crypt::encryptString(trim((string)$cfg['api_key']));
            }

            $saEncrypted = $existing?->service_account_json_encrypted;
            if (!empty($cfg['clear_service_account'])) {
                $saEncrypted = null;
            } elseif (!empty($cfg['service_account_json'])) {
                $saRaw = trim((string)$cfg['service_account_json']);
                $decoded = json_decode($saRaw, true);
                if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
                    return response()->json([
                        'success' => false,
                        'message' => "[{$defaultTitle}] Format Service Account JSON tidak valid.",
                    ], 422);
                }
                $saEncrypted = Crypt::encryptString($saRaw);
            }

            $source = ExternalSpreadsheetSource::updateOrCreate(
                ['tab_key' => $tabKey],
                [
                    'title' => trim((string)($cfg['title'] ?? $defaultTitle)) ?: $defaultTitle,
                    'spreadsheet_url' => $parsed['normalized_url'],
                    'spreadsheet_id' => $parsed['spreadsheet_id'],
                    'gid' => $parsed['gid'],
                    'sheet_name' => trim((string)($cfg['sheet_name'] ?? '')) ?: null,
                    'header_row' => max(0, min(50, (int)($cfg['header_row'] ?? 0))),
                    'auth_mode' => $authMode,
                    'api_key_encrypted' => $apiKeyEncrypted,
                    'service_account_json_encrypted' => $saEncrypted,
                    'auto_sync_minutes' => max(0, min(1440, (int)($cfg['auto_sync_minutes'] ?? 5))),
                    'is_active' => array_key_exists('is_active', $cfg) ? (bool)$cfg['is_active'] : true,
                    'updated_by' => $user?->id,
                    'updated_by_name' => $user?->name,
                ]
            );

            if ($syncNow && $source->is_active) {
                try {
                    $source = $this->syncService->syncSourceModel($source);
                } catch (Throwable $e) {
                    $syncErrors[$tabKey] = $e->getMessage();
                }
            }

            $savedTabs[] = $tabKey;
        }

        if (empty($savedTabs)) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal satu link Google Spreadsheet harus diisi untuk disimpan.',
            ], 422);
        }

        NotificationService::send([
            'title' => 'Koneksi Spreadsheet Over AHT & Anev Layanan Diperbarui',
            'message' => "Supervisor ({$user?->name}) memperbarui sumber Google Spreadsheet untuk tab: " . implode(', ', $savedTabs) . '.',
            'type' => 'system',
            'action_url' => '/over-aht-anev',
        ]);

        if (!empty($syncErrors)) {
            $firstErr = reset($syncErrors);
            return response()->json([
                'success' => false,
                'message' => "Link tersimpan, namun sinkronisasi awal gagal: {$firstErr}",
                'sync_errors' => $syncErrors,
                'saved_tabs' => $savedTabs,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Link API Google Spreadsheet berhasil dihubungkan dan disinkronkan!',
            'saved_tabs' => $savedTabs,
        ]);
    }

    /**
     * Trigger manual live refresh from saved Google Spreadsheet URL(s) (Supervisor / Admin ONLY).
     * POST /api/over-aht-anev/sync
     */
    public function syncNow(Request $request): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $requestedTab = strtolower(trim((string)$request->input('tab', 'all')));
        $keys = ($requestedTab === 'all')
            ? array_keys(GoogleSpreadsheetSyncService::TAB_DEFAULTS)
            : [$this->normalizeTabKey($requestedTab)];

        $sources = ExternalSpreadsheetSource::whereIn('tab_key', $keys)->get();
        if ($sources->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Link Google Spreadsheet belum dihubungkan oleh Supervisor.',
            ], 422);
        }

        $synced = [];
        $errors = [];
        foreach ($sources as $src) {
            if (empty($src->spreadsheet_url)) continue;
            try {
                $fresh = $this->syncService->syncSourceModel($src);
                $synced[$src->tab_key] = $fresh->row_count;
            } catch (Throwable $e) {
                $errors[$src->tab_key] = $e->getMessage();
            }
        }

        if (!empty($errors)) {
            return response()->json([
                'success' => false,
                'message' => reset($errors),
                'synced' => $synced,
                'errors' => $errors,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Sinkronisasi data Google Spreadsheet berhasil diperbarui.',
            'synced' => $synced,
        ]);
    }

    /**
     * Disconnect / clear configured Google Spreadsheet link (Supervisor / Admin ONLY).
     * DELETE /api/over-aht-anev/settings/{tabKey?}
     */
    public function disconnect(Request $request, ?string $tabKey = null): JsonResponse
    {
        if ($authErr = $this->assertSupervisor($request)) {
            return $authErr;
        }

        $target = strtolower(trim((string)($tabKey ?: $request->query('tab', 'all'))));
        if ($target === 'all') {
            ExternalSpreadsheetSource::query()->delete();
        } else {
            ExternalSpreadsheetSource::where('tab_key', $this->normalizeTabKey($target))->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Koneksi link API Google Spreadsheet berhasil diputuskan dan cache dibersihkan.',
        ]);
    }
}
