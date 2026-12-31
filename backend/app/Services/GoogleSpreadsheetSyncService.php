<?php

namespace App\Services;

use App\Models\BackupSetting;
use App\Models\ExternalSpreadsheetSource;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Google\Client;
use Google\Service\Sheets;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

class GoogleSpreadsheetSyncService
{
    public const TAB_OVER_AHT = 'over_aht';
    public const TAB_ANEV_LAYANAN = 'anev_layanan';

    public const TAB_DEFAULTS = [
        self::TAB_OVER_AHT => 'Over AHT',
        self::TAB_ANEV_LAYANAN => 'Anev Layanan',
    ];

    protected const ALLOWED_GOOGLE_HOSTS = [
        'docs.google.com',
        'sheets.googleapis.com',
        'script.google.com',
        'script.googleusercontent.com',
    ];

    /**
     * Build Guzzle client reusing local cacert.pem bundle when present.
     */
    protected function buildHttpClient(): HttpClient
    {
        $caPath = storage_path('app/cacert.pem');
        return new HttpClient([
            'verify'          => file_exists($caPath) ? $caPath : true,
            'timeout'         => 20,
            'connect_timeout' => 10,
            'allow_redirects' => ['max' => 5, 'strict' => false, 'track_redirects' => true],
            'headers'         => [
                'User-Agent' => 'DigiQA-SpreadsheetSync/1.0',
                'Accept'     => 'text/csv,application/json,text/plain;q=0.9,*/*;q=0.8',
            ],
        ]);
    }

    /**
     * Parse and strictly validate Google Spreadsheet / Apps Script URL (SSRF-safe).
     */
    public static function parseGoogleUrl(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '') {
            throw new RuntimeException('Link API Google Spreadsheet wajib diisi.');
        }

        // Allow pasting raw Spreadsheet ID (>= 20 chars alphanumeric/_/-) as convenience
        if (!str_contains($url, '://') && preg_match('/^[a-zA-Z0-9_-]{20,}$/', $url)) {
            $url = "https://docs.google.com/spreadsheets/d/{$url}/edit";
        }

        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new RuntimeException('Format URL Google Spreadsheet tidak valid.');
        }

        $scheme = strtolower($parsed['scheme']);
        $host = strtolower($parsed['host']);
        if ($scheme !== 'https') {
            throw new RuntimeException('URL API Spreadsheet wajib menggunakan protokol HTTPS.');
        }

        if (!in_array($host, self::ALLOWED_GOOGLE_HOSTS, true)) {
            throw new RuntimeException("Domain '{$host}' tidak diizinkan. Gunakan link resmi Google Spreadsheet (docs.google.com), Google Sheets API (sheets.googleapis.com), atau Google Apps Script (script.google.com).");
        }

        if ($host === 'script.google.com' || $host === 'script.googleusercontent.com') {
            return [
                'kind'           => 'apps_script_json',
                'normalized_url' => $url,
                'spreadsheet_id' => null,
                'gid'            => null,
            ];
        }

        if ($host === 'sheets.googleapis.com') {
            $spreadsheetId = null;
            if (preg_match('#/v4/spreadsheets/([a-zA-Z0-9_-]+)#', $parsed['path'] ?? '', $m)) {
                $spreadsheetId = $m[1];
            }
            return [
                'kind'           => 'sheets_v4_url',
                'normalized_url' => $url,
                'spreadsheet_id' => $spreadsheetId,
                'gid'            => null,
            ];
        }

        // Standard Google Sheets URL: https://docs.google.com/spreadsheets/d/{id}/edit?gid=123#gid=123
        $path = $parsed['path'] ?? '';
        if (!preg_match('#/spreadsheets/(?:u/\d+/)?d/([a-zA-Z0-9_-]+)#', $path, $m)) {
            throw new RuntimeException('Spreadsheet ID tidak ditemukan pada URL Google Spreadsheet. Pastikan link berbentuk https://docs.google.com/spreadsheets/d/<ID>/...');
        }

        $spreadsheetId = $m[1];
        $gid = null;
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $qParams);
            if (isset($qParams['gid']) && preg_match('/^\d+$/', (string)$qParams['gid'])) {
                $gid = (string)$qParams['gid'];
            }
        }
        if ($gid === null && !empty($parsed['fragment'])) {
            if (preg_match('/gid=(\d+)/', $parsed['fragment'], $fm)) {
                $gid = $fm[1];
            }
        }

        return [
            'kind'           => 'google_sheet',
            'normalized_url' => $url,
            'spreadsheet_id' => $spreadsheetId,
            'gid'            => $gid,
        ];
    }

    /**
     * Fetch live table matrix from configured Google Spreadsheet / API URL and compute summary metrics.
     */
    public function fetchAndParse(array $config): array
    {
        $rawUrl = trim((string)($config['spreadsheet_url'] ?? ''));
        $parsed = self::parseGoogleUrl($rawUrl);
        $sheetName = trim((string)($config['sheet_name'] ?? ''));
        $headerRow = max(0, (int)($config['header_row'] ?? 0));
        $authMode = (string)($config['auth_mode'] ?? 'public_link');
        $apiKey = trim((string)($config['api_key'] ?? ''));
        $saJson = trim((string)($config['service_account_json'] ?? ''));

        if ($parsed['kind'] === 'apps_script_json') {
            $table = $this->fetchFromJsonEndpoint($parsed['normalized_url'], $sheetName);
        } elseif ($parsed['kind'] === 'sheets_v4_url') {
            $urlToCall = $parsed['normalized_url'];
            if ($apiKey !== '' && !str_contains($urlToCall, 'key=')) {
                $urlToCall .= (str_contains($urlToCall, '?') ? '&' : '?') . 'key=' . urlencode($apiKey);
            }
            $table = $this->fetchFromJsonEndpoint($urlToCall, $sheetName);
        } else {
            // Standard Google Sheets URL
            $spreadsheetId = $parsed['spreadsheet_id'];
            $gid = $parsed['gid'];

            if ($authMode === 'service_account' || $saJson !== '') {
                $matrix = $this->fetchViaServiceAccount($spreadsheetId, $gid, $sheetName, $saJson);
                $table = $this->normalizeMatrixToTable($matrix, $headerRow);
            } elseif ($authMode === 'api_key' || $apiKey !== '') {
                if ($apiKey === '') {
                    throw new RuntimeException('Mode Google Sheets API Key dipilih, tetapi API Key belum diisi.');
                }
                $matrix = $this->fetchViaSheetsApiKey($spreadsheetId, $gid, $sheetName, $apiKey);
                $table = $this->normalizeMatrixToTable($matrix, $headerRow);
            } else {
                $matrix = $this->fetchViaPublicCsv($spreadsheetId, $gid, $sheetName);
                $table = $this->normalizeMatrixToTable($matrix, $headerRow);
            }
        }

        $summary = self::buildSummaryMetrics($table['headers'], $table['rows']);

        return [
            'parsed'   => $parsed,
            'headers'  => $table['headers'],
            'rows'     => $table['rows'],
            'row_count'=> count($table['rows']),
            'summary'  => $summary,
        ];
    }

    /**
     * Sync and persist a configured tab row in DB.
     */
    public function syncSourceModel(ExternalSpreadsheetSource $source): ExternalSpreadsheetSource
    {
        $apiKey = '';
        if (!empty($source->api_key_encrypted)) {
            try {
                $apiKey = Crypt::decryptString($source->api_key_encrypted);
            } catch (Throwable) {
                $apiKey = '';
            }
        }

        $saJson = '';
        if (!empty($source->service_account_json_encrypted)) {
            try {
                $saJson = Crypt::decryptString($source->service_account_json_encrypted);
            } catch (Throwable) {
                $saJson = '';
            }
        }

        try {
            $result = $this->fetchAndParse([
                'spreadsheet_url'      => $source->spreadsheet_url,
                'sheet_name'           => $source->sheet_name,
                'header_row'           => $source->header_row,
                'auth_mode'            => $source->auth_mode ?: 'public_link',
                'api_key'              => $apiKey,
                'service_account_json' => $saJson,
            ]);

            $source->update([
                'spreadsheet_id'   => $result['parsed']['spreadsheet_id'],
                'gid'              => $result['parsed']['gid'],
                'last_synced_at'   => now(),
                'last_sync_status' => 'success',
                'last_error'       => null,
                'row_count'        => $result['row_count'],
                'cached_headers'   => $result['headers'],
                'cached_rows'      => $result['rows'],
                'cached_summary'   => $result['summary'],
            ]);

            return $source->fresh();
        } catch (Throwable $e) {
            $source->update([
                'last_sync_status' => 'failed',
                'last_error'       => mb_substr($e->getMessage(), 0, 1000),
            ]);
            throw $e;
        }
    }

    /**
     * Fetch public / link-shared Google Sheet via CSV export / GViz CSV.
     */
    protected function fetchViaPublicCsv(string $spreadsheetId, ?string $gid, string $sheetName): array
    {
        $client = $this->buildHttpClient();
        $candidates = [];

        if ($sheetName !== '') {
            $candidates[] = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/gviz/tq?tqx=out:csv&sheet=" . rawurlencode($sheetName);
        }
        $targetGid = ($gid !== null && $gid !== '') ? $gid : '0';
        $candidates[] = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/export?format=csv&gid={$targetGid}";
        $candidates[] = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/gviz/tq?tqx=out:csv&gid={$targetGid}";

        $lastErr = null;
        foreach ($candidates as $url) {
            try {
                $resp = $client->get($url, ['http_errors' => false]);
                $status = $resp->getStatusCode();
                $body = (string)$resp->getBody();
                $contentType = strtolower($resp->getHeaderLine('Content-Type'));
                $trimmed = ltrim($body);

                // Detect Google Login HTML / Access Denied HTML page
                if (
                    $status === 401
                    || $status === 403
                    || str_contains($contentType, 'text/html')
                    || str_starts_with(strtolower($trimmed), '<!doctype html')
                    || str_starts_with(strtolower($trimmed), '<html')
                    || str_contains($body, 'accounts.google.com/ServiceLogin')
                ) {
                    $lastErr = 'Spreadsheet Google masih bersifat Privat/Terbatas atau memerlukan login Google. Ubah akses share menjadi "Siapa saja yang memiliki link -> Pelihat", atau gunakan mode API Key / Service Account JSON di Setting SPV.';
                    continue;
                }

                if ($status >= 400) {
                    $lastErr = "Gagal mengambil data Google Spreadsheet (HTTP {$status}). Pastikan link & ID sheet/gid benar.";
                    continue;
                }

                $matrix = $this->parseCsvMatrix($body);
                if (!empty($matrix)) {
                    return $matrix;
                }
            } catch (Throwable $e) {
                $lastErr = 'Koneksi ke Google Spreadsheet gagal: ' . $e->getMessage();
            }
        }

        throw new RuntimeException($lastErr ?: 'Data spreadsheet kosong atau tidak dapat dibaca.');
    }

    /**
     * Fetch Google Sheet via Sheets v4 API + API Key.
     */
    protected function fetchViaSheetsApiKey(string $spreadsheetId, ?string $gid, string $sheetName, string $apiKey): array
    {
        $client = $this->buildHttpClient();
        $targetRange = $sheetName;

        if ($targetRange === '') {
            $metaUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?fields=sheets(properties(sheetId,title))&key=" . urlencode($apiKey);
            $metaResp = $client->get($metaUrl, ['http_errors' => false]);
            $metaJson = json_decode((string)$metaResp->getBody(), true);
            if ($metaResp->getStatusCode() >= 400) {
                $apiMsg = $metaJson['error']['message'] ?? "HTTP {$metaResp->getStatusCode()}";
                throw new RuntimeException("Google Sheets API Error: {$apiMsg}");
            }
            $sheetsList = $metaJson['sheets'] ?? [];
            if ($gid !== null && $gid !== '') {
                foreach ($sheetsList as $s) {
                    if ((string)($s['properties']['sheetId'] ?? '') === (string)$gid) {
                        $targetRange = (string)($s['properties']['title'] ?? '');
                        break;
                    }
                }
            }
            if ($targetRange === '' && !empty($sheetsList[0]['properties']['title'])) {
                $targetRange = (string)$sheetsList[0]['properties']['title'];
            }
        }

        if ($targetRange === '') {
            throw new RuntimeException('Nama tab/sheet pada Google Spreadsheet tidak ditemukan.');
        }

        $valuesUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/" . rawurlencode($targetRange) . '?key=' . urlencode($apiKey);
        $resp = $client->get($valuesUrl, ['http_errors' => false]);
        $json = json_decode((string)$resp->getBody(), true);
        if ($resp->getStatusCode() >= 400) {
            $apiMsg = $json['error']['message'] ?? "HTTP {$resp->getStatusCode()}";
            throw new RuntimeException("Google Sheets API Error: {$apiMsg}");
        }

        return is_array($json['values'] ?? null) ? $json['values'] : [];
    }

    /**
     * Fetch private/shared Google Sheet via Service Account JSON (or fallback to active BackupSetting SA).
     */
    protected function fetchViaServiceAccount(string $spreadsheetId, ?string $gid, string $sheetName, string $saJson): array
    {
        if ($saJson === '') {
            $backup = BackupSetting::where('is_active', true)->where('auth_type', 'service_account')->latest()->first();
            if ($backup && !empty($backup->service_account_json)) {
                $saJson = is_array($backup->service_account_json)
                    ? json_encode($backup->service_account_json)
                    : (string)$backup->service_account_json;
            }
        }

        $creds = json_decode($saJson, true);
        if (!is_array($creds) || empty($creds['client_email']) || empty($creds['private_key'])) {
            throw new RuntimeException('Service Account JSON tidak valid atau kosong (wajib berisi client_email & private_key).');
        }

        $httpClient = $this->buildHttpClient();
        $httpHandler = HttpHandlerFactory::build($httpClient);
        $saCreds = new ServiceAccountCredentials([Sheets::SPREADSHEETS_READONLY], $creds);
        $token = $saCreds->fetchAuthToken($httpHandler);
        if (empty($token['access_token'])) {
            throw new RuntimeException('Autentikasi Service Account Google Sheets gagal.');
        }

        $googleClient = new Client();
        $googleClient->setHttpClient($httpClient);
        $googleClient->setAccessToken($token);
        $sheetsService = new Sheets($googleClient);

        $targetRange = $sheetName;
        if ($targetRange === '') {
            $meta = $sheetsService->spreadsheets->get($spreadsheetId, ['fields' => 'sheets(properties(sheetId,title))']);
            $sheetsList = $meta->getSheets() ?: [];
            if ($gid !== null && $gid !== '') {
                foreach ($sheetsList as $s) {
                    if ((string)$s->getProperties()->getSheetId() === (string)$gid) {
                        $targetRange = (string)$s->getProperties()->getTitle();
                        break;
                    }
                }
            }
            if ($targetRange === '' && !empty($sheetsList[0])) {
                $targetRange = (string)$sheetsList[0]->getProperties()->getTitle();
            }
        }

        if ($targetRange === '') {
            throw new RuntimeException('Nama tab/sheet pada Google Spreadsheet tidak ditemukan.');
        }

        $response = $sheetsService->spreadsheets_values->get($spreadsheetId, $targetRange);
        return $response->getValues() ?: [];
    }

    /**
     * Fetch JSON array / object from Apps Script Web App or Sheets v4 JSON link.
     */
    protected function fetchFromJsonEndpoint(string $url, string $sheetName): array
    {
        if ($sheetName !== '' && !str_contains($url, 'sheet=') && str_contains($url, 'script.google')) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'sheet=' . urlencode($sheetName);
        }

        $client = $this->buildHttpClient();
        $resp = $client->get($url, ['http_errors' => false]);
        $status = $resp->getStatusCode();
        $body = (string)$resp->getBody();

        if ($status >= 400) {
            throw new RuntimeException("Gagal mengambil data API JSON (HTTP {$status}).");
        }

        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new RuntimeException('Respons URL API bukan JSON yang valid.');
        }

        // Case A: { headers: [...], rows: [[...]|{...}] }
        if (isset($json['headers']) && is_array($json['headers']) && isset($json['rows']) && is_array($json['rows'])) {
            $headers = array_map(fn($h) => trim((string)$h), $json['headers']);
            $rows = [];
            foreach ($json['rows'] as $r) {
                if (is_array($r) && array_is_list($r)) {
                    $assoc = [];
                    foreach ($headers as $i => $h) {
                        $assoc[$h] = isset($r[$i]) ? trim((string)$r[$i]) : '';
                    }
                    $rows[] = $assoc;
                } elseif (is_array($r)) {
                    $rows[] = $r;
                }
            }
            return ['headers' => $headers, 'rows' => $rows];
        }

        // Case B: { values: [[...], [...]] } (Google Sheets v4 raw response)
        if (isset($json['values']) && is_array($json['values'])) {
            return $this->normalizeMatrixToTable($json['values'], 0);
        }

        // Case C: { data: [...] } or { rows: [...] } or root list [...]
        $list = $json['data'] ?? ($json['rows'] ?? $json);
        if (!is_array($list) || empty($list)) {
            return ['headers' => [], 'rows' => []];
        }

        if (isset($list[0]) && is_array($list[0]) && array_is_list($list[0])) {
            return $this->normalizeMatrixToTable($list, 0);
        }

        // List of associative row objects
        $headers = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                foreach (array_keys($item) as $k) {
                    $kStr = trim((string)$k);
                    if ($kStr !== '' && !in_array($kStr, $headers, true)) {
                        $headers[] = $kStr;
                    }
                }
            }
        }
        $rows = [];
        foreach ($list as $item) {
            if (!is_array($item)) continue;
            $row = [];
            foreach ($headers as $h) {
                $val = $item[$h] ?? '';
                $row[$h] = is_scalar($val) ? trim((string)$val) : json_encode($val);
            }
            $rows[] = $row;
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Parse RFC-4180 CSV content reliably into a 2D array.
     */
    protected function parseCsvMatrix(string $csv): array
    {
        // Strip UTF-8 BOM
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $matrix = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
            if ($row === [null]) continue;
            $matrix[] = array_map(fn($cell) => trim((string)$cell), $row);
        }
        fclose($stream);

        return $matrix;
    }

    /**
     * Convert 2D spreadsheet matrix into normalized headers & associative rows.
     */
    public function normalizeMatrixToTable(array $matrix, int $explicitHeaderRow = 0): array
    {
        if (empty($matrix)) {
            return ['headers' => [], 'rows' => []];
        }

        $headerIdx = null;
        if ($explicitHeaderRow > 0 && isset($matrix[$explicitHeaderRow - 1])) {
            $headerIdx = $explicitHeaderRow - 1;
        } else {
            // Auto-detect: find first row with >= 2 non-empty cells (skips banner/title rows), fallback first non-empty row
            $firstNonEmpty = null;
            foreach ($matrix as $idx => $r) {
                $nonEmptyCount = count(array_filter($r, fn($v) => trim((string)$v) !== ''));
                if ($nonEmptyCount > 0 && $firstNonEmpty === null) {
                    $firstNonEmpty = $idx;
                }
                if ($nonEmptyCount >= 2) {
                    $headerIdx = $idx;
                    break;
                }
            }
            if ($headerIdx === null) {
                $headerIdx = $firstNonEmpty ?? 0;
            }
        }

        $rawHeaders = $matrix[$headerIdx] ?? [];
        // Trim trailing empty columns in header row
        while (!empty($rawHeaders) && trim((string)end($rawHeaders)) === '') {
            array_pop($rawHeaders);
        }

        if (empty($rawHeaders)) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = [];
        $usedNames = [];
        foreach ($rawHeaders as $i => $h) {
            $clean = preg_replace('/\s+/', ' ', trim((string)$h));
            if ($clean === '') {
                $clean = 'Kolom_' . ($i + 1);
            }
            $base = $clean;
            $suffix = 2;
            while (isset($usedNames[strtolower($clean)])) {
                $clean = "{$base} ({$suffix})";
                $suffix++;
            }
            $usedNames[strtolower($clean)] = true;
            $headers[$i] = $clean;
        }

        $rows = [];
        $colCount = count($headers);
        $totalMatrixRows = count($matrix);

        for ($rIdx = $headerIdx + 1; $rIdx < $totalMatrixRows; $rIdx++) {
            $rawRow = $matrix[$rIdx];
            $hasValue = false;
            $assoc = [];
            for ($c = 0; $c < $colCount; $c++) {
                $val = isset($rawRow[$c]) ? trim((string)$rawRow[$c]) : '';
                if ($val !== '') {
                    $hasValue = true;
                }
                $assoc[$headers[$c]] = $val;
            }
            if ($hasValue) {
                $rows[] = $assoc;
            }
        }

        return [
            'headers' => array_values($headers),
            'rows'    => $rows,
        ];
    }

    /**
     * Auto-detect AHT, Service/Layanan, and Status summary KPIs from dynamic rows.
     */
    public static function buildSummaryMetrics(array $headers, array $rows): array
    {
        $totalRows = count($rows);
        $totalCols = count($headers);

        $serviceCol = null;
        $ahtCol = null;
        $statusCol = null;
        $qaCols = [];

        foreach ($headers as $h) {
            $lh = strtolower(trim((string)$h));
            if ($serviceCol === null && (str_contains($lh, 'layanan') || str_contains($lh, 'channel') || str_contains($lh, 'kanal') || $lh === 'service')) {
                $serviceCol = $h;
            }
            if ($ahtCol === null && (preg_match('/\baht\b/i', $lh) || str_contains($lh, 'handling') || str_contains($lh, 'durasi') || str_contains($lh, 'duration'))) {
                $ahtCol = $h;
            }
            if ($statusCol === null && (str_contains($lh, 'over aht') || str_contains($lh, 'status') || str_contains($lh, 'keterangan') || str_contains($lh, 'kategori'))) {
                $statusCol = $h;
            }
            if (preg_match('/\bqa\b/i', $lh) || str_contains($lh, 'evaluator') || str_contains($lh, 'penilai')) {
                $qaCols[] = $h;
            }
        }

        $serviceCounts = [];
        $overAhtCount = 0;
        $normalAhtCount = 0;
        $ahtSecSum = 0.0;
        $ahtSecCount = 0;

        foreach ($rows as $row) {
            if ($serviceCol !== null) {
                $svcVal = trim((string)($row[$serviceCol] ?? ''));
                if ($svcVal === '') $svcVal = 'Lainnya';
                $serviceCounts[$svcVal] = ($serviceCounts[$svcVal] ?? 0) + 1;
            }

            if ($statusCol !== null) {
                $stVal = strtoupper(trim((string)($row[$statusCol] ?? '')));
                if ($stVal !== '') {
                    if (str_contains($stVal, 'OVER') || str_contains($stVal, 'MELEBIHI') || str_contains($stVal, 'LEWAT') || str_contains($stVal, 'EXCEED')) {
                        $overAhtCount++;
                    } elseif (str_contains($stVal, 'NORMAL') || str_contains($stVal, 'SESUAI') || str_contains($stVal, 'OK') || str_contains($stVal, 'PASS') || str_contains($stVal, 'UNDER') || str_contains($stVal, 'MEET')) {
                        $normalAhtCount++;
                    }
                }
            }

            if ($ahtCol !== null) {
                $sec = self::parseFlexibleDurationToSeconds((string)($row[$ahtCol] ?? ''));
                if ($sec !== null) {
                    $ahtSecSum += $sec;
                    $ahtSecCount++;
                }
            }
        }

        arsort($serviceCounts);
        $serviceBreakdown = [];
        foreach (array_slice($serviceCounts, 0, 10, true) as $name => $cnt) {
            $serviceBreakdown[] = [
                'name' => $name,
                'count' => $cnt,
                'pct' => $totalRows > 0 ? round(($cnt / $totalRows) * 100, 1) : 0,
            ];
        }

        $avgAhtSec = $ahtSecCount > 0 ? (int)round($ahtSecSum / $ahtSecCount) : null;

        return [
            'total_rows'         => $totalRows,
            'total_columns'      => $totalCols,
            'service_column'     => $serviceCol,
            'aht_column'         => $ahtCol,
            'status_column'      => $statusCol,
            'qa_columns'         => $qaCols,
            'unique_services'    => count($serviceCounts),
            'service_breakdown'  => $serviceBreakdown,
            'over_aht_count'     => $overAhtCount,
            'normal_aht_count'   => $normalAhtCount,
            'avg_aht_seconds'    => $avgAhtSec,
            'avg_aht_formatted'  => $avgAhtSec !== null ? self::formatSeconds($avgAhtSec) : null,
        ];
    }

    protected static function parseFlexibleDurationToSeconds(string $raw): ?float
    {
        $val = trim($raw);
        if ($val === '' || $val === '-' || $val === '0') {
            return null;
        }
        // HH:MM:SS or MM:SS
        if (preg_match('/^(\d{1,3}):(\d{1,2})(?::(\d{1,2}))?$/', $val, $m)) {
            if (isset($m[3]) && $m[3] !== '') {
                return ((int)$m[1] * 3600) + ((int)$m[2] * 60) + (int)$m[3];
            }
            return ((int)$m[1] * 60) + (int)$m[2];
        }
        // Pure numeric value (assume minutes if <= 60 and contains decimal, else seconds)
        $cleanNum = str_replace([',', 'detik', 'dtk', 'sec', 's', 'menit', 'mnt', 'min', 'm'], ['.', '', '', '', '', '', '', '', ''], strtolower($val));
        $cleanNum = trim($cleanNum);
        if (is_numeric($cleanNum)) {
            $num = (float)$cleanNum;
            if ($num <= 0) return null;
            if (str_contains(strtolower($val), 'menit') || str_contains(strtolower($val), 'mnt') || str_contains(strtolower($val), 'min')) {
                return $num * 60;
            }
            return $num;
        }
        return null;
    }

    protected static function formatSeconds(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        if ($h > 0) {
            return sprintf('%02d:%02d:%02d', $h, $m, $s);
        }
        return sprintf('%02d:%02d', $m, $s);
    }
}
