<?php

namespace App\Services;

use App\Models\BackupSetting;
use App\Models\ExternalSpreadsheetSheet;
use App\Models\ExternalSpreadsheetSource;
use App\Models\User;
use DOMDocument;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Google\Client;
use Google\Service\Sheets;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;
use XMLReader;
use ZipArchive;

class GoogleSpreadsheetSyncService
{
    public const WORKBOOK_TAB_KEY = 'workbook_master';
    public const DEFAULT_AHT_THRESHOLD_MINUTES = 10;
    public const MAX_PARSE_ROWS_PER_SHEET = 6000;
    public const MAX_CACHED_ROWS_PER_SHEET = 1000;
    public const MAX_CACHED_JSON_BYTES = 550000;

    protected const ALLOWED_GOOGLE_HOSTS = [
        'docs.google.com',
        'sheets.googleapis.com',
        'script.google.com',
        'script.googleusercontent.com',
    ];

    protected function buildHttpClient(): HttpClient
    {
        $caPath = storage_path('app/cacert.pem');
        return new HttpClient([
            'verify'          => file_exists($caPath) ? $caPath : true,
            'timeout'         => 35,
            'connect_timeout' => 12,
            'allow_redirects' => ['max' => 6, 'strict' => false, 'track_redirects' => true],
            'headers'         => [
                'User-Agent' => 'DigiQA-WorkbookSync/2.0',
                'Accept'     => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv,application/json,*/*;q=0.8',
            ],
        ]);
    }

    /**
     * Parse and strictly validate 1 master Google Spreadsheet / Apps Script URL (SSRF-safe).
     */
    public static function parseGoogleUrl(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '') {
            throw new RuntimeException('Link API Google Spreadsheet wajib diisi.');
        }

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
            throw new RuntimeException("Domain '{$host}' tidak diizinkan. Gunakan link resmi Google Spreadsheet (docs.google.com), Sheets API (sheets.googleapis.com), atau Apps Script (script.google.com).");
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

        $path = $parsed['path'] ?? '';
        if (!preg_match('#/spreadsheets/(?:u/\d+/)?d/([a-zA-Z0-9_-]+)#', $path, $m)) {
            throw new RuntimeException('Spreadsheet ID tidak ditemukan pada URL Google Spreadsheet.');
        }

        $spreadsheetId = $m[1];
        $gid = null;
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $qParams);
            if (isset($qParams['gid']) && preg_match('/^\d+$/', (string)$qParams['gid'])) {
                $gid = (string)$qParams['gid'];
            }
        }
        if ($gid === null && !empty($parsed['fragment']) && preg_match('/gid=(\d+)/', $parsed['fragment'], $fm)) {
            $gid = $fm[1];
        }

        return [
            'kind'           => 'google_sheet',
            'normalized_url' => $url,
            'spreadsheet_id' => $spreadsheetId,
            'gid'            => $gid,
        ];
    }

    public static function buildDefaultSheetShortcutUrl(?string $spreadsheetId, ?string $gid = null): ?string
    {
        $sid = trim((string)$spreadsheetId);
        if ($sid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $sid)) {
            return null;
        }
        $cleanGid = ($gid !== null && preg_match('/^\d+$/', (string)$gid)) ? (string)$gid : null;
        return $cleanGid !== null
            ? "https://docs.google.com/spreadsheets/d/{$sid}/edit?gid={$cleanGid}#gid={$cleanGid}"
            : "https://docs.google.com/spreadsheets/d/{$sid}/edit";
    }

    public static function sanitizeShortcutUrl(?string $rawUrl): ?string
    {
        $url = trim((string)$rawUrl);
        if ($url === '') {
            return null;
        }
        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }
        $scheme = strtolower($parsed['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            return null;
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        return mb_substr($url, 0, 2000);
    }

    /**
     * Fetch ALL sheets/tabs in a workbook from ONE Google Spreadsheet URL + classify & process every sheet.
     */
    public function fetchWorkbook(array $config): array
    {
        $rawUrl = trim((string)($config['spreadsheet_url'] ?? ''));
        $parsed = self::parseGoogleUrl($rawUrl);
        $authMode = (string)($config['auth_mode'] ?? 'public_link');
        $apiKey = trim((string)($config['api_key'] ?? ''));
        $saJson = trim((string)($config['service_account_json'] ?? ''));
        $ahtThresholdMin = max(1, (int)($config['aht_threshold_minutes'] ?? self::DEFAULT_AHT_THRESHOLD_MINUTES));
        $sheetOverrides = is_array($config['sheet_overrides'] ?? null) ? $config['sheet_overrides'] : [];

        if ($parsed['kind'] === 'apps_script_json') {
            $rawWorkbook = $this->fetchWorkbookFromAppsScript($parsed['normalized_url']);
        } elseif ($authMode === 'service_account' || $saJson !== '') {
            if (empty($parsed['spreadsheet_id'])) {
                throw new RuntimeException('Spreadsheet ID diperlukan untuk mode Service Account.');
            }
            $rawWorkbook = $this->fetchWorkbookViaServiceAccount($parsed['spreadsheet_id'], $saJson);
        } elseif ($authMode === 'api_key' || $apiKey !== '') {
            if ($apiKey === '' || empty($parsed['spreadsheet_id'])) {
                throw new RuntimeException('API Key dan Spreadsheet ID wajib diisi untuk mode Google Sheets API v4.');
            }
            $rawWorkbook = $this->fetchWorkbookViaApiKey($parsed['spreadsheet_id'], $apiKey);
        } else {
            // Default public_link: fetch multi-sheet XLSX directly (no API Key needed when link shared as Viewer)
            $rawWorkbook = $this->fetchWorkbookViaPublicXlsx($parsed['spreadsheet_id'], $parsed['gid']);
        }

        $qaFirstNames = self::loadActiveQaFirstNames();
        $processedSheets = [];

        foreach ($rawWorkbook['sheets'] as $idx => $rawSheet) {
            $sheetName = trim((string)($rawSheet['sheet_name'] ?? ('Sheet_' . ($idx + 1))));
            $slug = Str::slug($sheetName) ?: ('sheet-' . ($idx + 1));
            // Ensure unique slug inside workbook
            $existingSlugs = array_column($processedSheets, 'sheet_slug');
            $baseSlug = $slug;
            $suf = 2;
            while (in_array($slug, $existingSlugs, true)) {
                $slug = "{$baseSlug}-{$suf}";
                $suf++;
            }

            $override = $sheetOverrides[$slug] ?? ($sheetOverrides[$sheetName] ?? []);
            $headerRow = isset($override['header_row']) ? max(0, (int)$override['header_row']) : 0;

            $isHiddenSheet = (bool)($rawSheet['is_hidden_sheet'] ?? false);
            $classification = self::classifySheet($sheetName, $qaFirstNames, $isHiddenSheet, $idx);
            $isVisible = array_key_exists('is_visible', $override) ? (bool)$override['is_visible'] : $classification['default_visible'];
            $isQaRestricted = array_key_exists('is_qa_restricted', $override) ? (bool)$override['is_qa_restricted'] : $classification['is_qa_restricted'];
            $category = !empty($override['sheet_category']) ? (string)$override['sheet_category'] : $classification['category'];
            $customShortcut = array_key_exists('shortcut_url', $override)
                ? self::sanitizeShortcutUrl((string)$override['shortcut_url'])
                : null;
            $sheetGid = $rawSheet['gid'] ?? null;
            $resolvedShortcut = $customShortcut ?: self::buildDefaultSheetShortcutUrl($parsed['spreadsheet_id'] ?? null, $sheetGid);

            $table = $this->normalizeMatrixToTable($rawSheet['matrix'] ?? [], $headerRow);
            $processed = self::processSheetAnalytics($table['headers'], $table['rows'], $category, $ahtThresholdMin);

            // Auto-detect personal QA tracker tabs (e.g., FINA, AFNAN with "Kegiatan QA" / "% Occ Rate" layout) for Blind Audit
            if (!$isQaRestricted && !array_key_exists('is_qa_restricted', $override) && $category === 'GENERAL') {
                $firstColHdr = strtoupper(trim((string)($table['headers'][0] ?? '')));
                $hasOccRate = in_array('% Occ Rate', $table['headers'], true);
                if ($firstColHdr === 'KEGIATAN QA' && $hasOccRate && !str_contains(strtoupper($sheetName), 'SIMULASI')) {
                    $category = 'QA_TRACKER';
                    $isQaRestricted = true;
                    $processed['category'] = $category;
                }
            }

            $allRows = $table['rows'];
            $totalAnalyzedRows = count($allRows);
            $sourceTotalRows = max($totalAnalyzedRows, (int)($rawSheet['total_source_rows'] ?? $totalAnalyzedRows));

            $storedRows = [];
            $byteBudget = 2; // '[' + ']'
            $isTruncated = false;
            foreach ($allRows as $rowItem) {
                if (count($storedRows) >= self::MAX_CACHED_ROWS_PER_SHEET) {
                    $isTruncated = true;
                    break;
                }
                $encodedLen = strlen((string)json_encode($rowItem, JSON_UNESCAPED_UNICODE)) + 1;
                if (!empty($storedRows) && ($byteBudget + $encodedLen) > self::MAX_CACHED_JSON_BYTES) {
                    $isTruncated = true;
                    break;
                }
                $storedRows[] = $rowItem;
                $byteBudget += $encodedLen;
            }

            $processed['meta'] = [
                'source_rows'      => $totalAnalyzedRows,
                'analyzed_rows'    => $totalAnalyzedRows,
                'stored_rows'      => count($storedRows),
                'is_truncated'     => $isTruncated || ($sourceTotalRows >= self::MAX_PARSE_ROWS_PER_SHEET),
                'is_hidden_in_xlsx'=> $isHiddenSheet,
            ];

            $processedSheets[] = [
                'sheet_index'       => $idx,
                'gid'               => $sheetGid,
                'shortcut_url'      => $resolvedShortcut,
                'sheet_name'        => $sheetName,
                'sheet_slug'        => $slug,
                'sheet_category'    => $category,
                'is_visible'        => $isVisible,
                'is_qa_restricted'  => $isQaRestricted,
                'header_row'        => $headerRow,
                'headers'           => $table['headers'],
                'rows'              => $storedRows,
                'row_count'         => $totalAnalyzedRows,
                'col_count'         => count($table['headers']),
                'processed_payload' => $processed,
            ];
        }

        if (empty($processedSheets)) {
            throw new RuntimeException('Workbook tidak memiliki sheet/tab yang dapat dibaca.');
        }

        return [
            'parsed'         => $parsed,
            'workbook_title' => $rawWorkbook['workbook_title'] ?: 'Google Spreadsheet Monitoring',
            'sheets'         => $processedSheets,
        ];
    }

    /**
     * Sync master workbook & persist ALL discovered sheets cleanly into DB.
     */
    public function syncWorkbookSource(ExternalSpreadsheetSource $source, array $sheetOverrides = []): ExternalSpreadsheetSource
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

        // Merge existing per-sheet DB visibility/override preferences when caller didn't pass explicit overrides
        if (empty($sheetOverrides)) {
            $existingSheets = ExternalSpreadsheetSheet::where('source_id', $source->id)->get();
            foreach ($existingSheets as $es) {
                $sheetOverrides[$es->sheet_slug] = [
                    'is_visible'       => (bool)$es->is_visible,
                    'is_qa_restricted' => (bool)$es->is_qa_restricted,
                    'header_row'       => (int)$es->header_row,
                    'sheet_category'   => $es->sheet_category,
                    'shortcut_url'     => $es->shortcut_url,
                ];
            }
        }

        try {
            $result = $this->fetchWorkbook([
                'spreadsheet_url'       => $source->spreadsheet_url,
                'auth_mode'             => $source->auth_mode ?: 'public_link',
                'api_key'               => $apiKey,
                'service_account_json'  => $saJson,
                'aht_threshold_minutes' => (int)($source->aht_threshold_minutes ?: self::DEFAULT_AHT_THRESHOLD_MINUTES),
                'sheet_overrides'       => $sheetOverrides,
            ]);

            DB::transaction(function () use ($source, $result) {
                $totalRows = 0;
                $syncedSlugs = [];
                $now = now();

                foreach ($result['sheets'] as $sh) {
                    $syncedSlugs[] = $sh['sheet_slug'];
                    $totalRows += (int)$sh['row_count'];

                    ExternalSpreadsheetSheet::updateOrCreate(
                        [
                            'source_id'  => $source->id,
                            'sheet_slug' => $sh['sheet_slug'],
                        ],
                        [
                            'sheet_index'       => $sh['sheet_index'],
                            'gid'               => $sh['gid'],
                            'shortcut_url'      => $sh['shortcut_url'] ?? null,
                            'sheet_name'        => $sh['sheet_name'],
                            'sheet_category'    => $sh['sheet_category'],
                            'is_visible'        => $sh['is_visible'],
                            'is_qa_restricted'  => $sh['is_qa_restricted'],
                            'header_row'        => $sh['header_row'],
                            'row_count'         => $sh['row_count'],
                            'col_count'         => $sh['col_count'],
                            'cached_headers'    => $sh['headers'],
                            'cached_rows'       => $sh['rows'],
                            'processed_payload' => $sh['processed_payload'],
                            'last_synced_at'    => $now,
                        ]
                    );
                }

                // Prune deleted tabs cleanly
                ExternalSpreadsheetSheet::where('source_id', $source->id)
                    ->whereNotIn('sheet_slug', $syncedSlugs)
                    ->delete();

                $source->update([
                    'workbook_title'   => $result['workbook_title'],
                    'spreadsheet_id'   => $result['parsed']['spreadsheet_id'],
                    'gid'              => $result['parsed']['gid'],
                    'last_synced_at'   => $now,
                    'last_sync_status' => 'success',
                    'last_error'       => null,
                    'row_count'        => $totalRows,
                ]);
            });

            return $source->fresh('sheets');
        } catch (Throwable $e) {
            $source->update([
                'last_sync_status' => 'failed',
                'last_error'       => mb_substr($e->getMessage(), 0, 1000),
            ]);
            throw $e;
        }
    }

    /**
     * Fetch entire multi-sheet XLSX from a link-shared Google Sheet URL via streaming ZipArchive + XMLReader (low memory).
     */
    protected function fetchWorkbookViaPublicXlsx(string $spreadsheetId, ?string $fallbackGid = null): array
    {
        $client = $this->buildHttpClient();
        $xlsxUrl = "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/export?format=xlsx";

        $resp = $client->get($xlsxUrl, [
            'http_errors' => false,
            'headers'     => [
                'Cache-Control' => 'no-cache, no-store, must-revalidate',
                'Pragma'        => 'no-cache',
            ],
        ]);
        $status = $resp->getStatusCode();
        $body = (string)$resp->getBody();
        $contentType = strtolower($resp->getHeaderLine('Content-Type'));
        $headTrim = strtolower(ltrim(substr($body, 0, 250)));

        if (
            $status === 401
            || $status === 403
            || str_contains($contentType, 'text/html')
            || str_starts_with($headTrim, '<!doctype html')
            || str_starts_with($headTrim, '<html')
            || str_contains($body, 'accounts.google.com/ServiceLogin')
        ) {
            throw new RuntimeException(
                'Spreadsheet Google masih bersifat Privat/Terbatas atau memerlukan login Google. '
                . 'Ubah akses share menjadi "Siapa saja yang memiliki link -> Pelihat", atau gunakan mode API Key / Service Account JSON di Setting SPV.'
            );
        }

        if ($status >= 400 || strlen($body) < 100) {
            throw new RuntimeException("Gagal mengunduh workbook Google Spreadsheet (HTTP {$status}). Pastikan URL valid.");
        }

        // Single-pass lightweight htmlview metadata probe (GID map + Workbook title)
        $meta = $this->probeHtmlViewMeta($client, $spreadsheetId);
        $gidMap = $meta['gid_map'];
        $workbookTitle = $meta['title'];

        $tmpFile = tempnam(sys_get_temp_dir(), 'dqa_gs_') . '.xlsx';
        file_put_contents($tmpFile, $body);
        unset($body);

        try {
            $parsedWorkbook = $this->parseXlsxViaStreamingXml($tmpFile, $gidMap, $fallbackGid);

            return [
                'workbook_title' => $workbookTitle ?: 'Google Spreadsheet Terhubung',
                'sheets'         => $parsedWorkbook['sheets'],
            ];
        } catch (Throwable $e) {
            throw new RuntimeException('Gagal membaca struktur multi-sheet XLSX dari Google Spreadsheet: ' . $e->getMessage());
        } finally {
            @unlink($tmpFile);
        }
    }

    protected function probeHtmlViewMeta(HttpClient $client, string $spreadsheetId): array
    {
        $gidMap = [];
        $title = null;
        try {
            $resp = $client->get("https://docs.google.com/spreadsheets/d/{$spreadsheetId}/htmlview", [
                'http_errors' => false,
                'timeout'     => 5,
            ]);
            if ($resp->getStatusCode() === 200) {
                $html = (string)$resp->getBody();
                if (preg_match('/<title>([^<]+)<\/title>/i', $html, $tm)) {
                    $raw = html_entity_decode(trim($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $clean = preg_replace('/\s*-\s*Google\s+(Sheets|Spreadsheet).*$/i', '', $raw);
                    $title = trim((string)$clean) ?: null;
                }
                // Parse modern Google htmlview JS tab metadata: {name: "...", pageUrl: "...", gid: "123"}
                if (preg_match_all('/\{\s*name:\s*"((?:[^"\\\\]|\\\\.)*)"[^}]*?\bgid:\s*"?(\d+)"?/si', $html, $jsMatches, PREG_SET_ORDER)) {
                    foreach ($jsMatches as $jm) {
                        $decodedName = self::decodeJsEscapedString($jm[1]);
                        if ($decodedName !== '') {
                            $gidMap[$decodedName] = $jm[2];
                        }
                    }
                }
                // Fallback for legacy htmlview button markup
                if (preg_match_all('/id=["\']sheet-button-(\d+)["\'][^>]*>.*?<a[^>]*>([^<]+)<\/a>/si', $html, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $m) {
                        $name = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        if (!isset($gidMap[$name])) {
                            $gidMap[$name] = $m[1];
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Optional metadata only
        }
        return ['gid_map' => $gidMap, 'title' => $title];
    }

    protected static function decodeJsEscapedString(string $raw): string
    {
        $decoded = preg_replace_callback('/\\\\x([0-9a-fA-F]{2})/', fn($m) => chr(hexdec($m[1])), $raw);
        $decoded = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UCS-2BE'), (string)$decoded);
        $decoded = str_replace(['\\/', '\\"', "\\'", '\\\\'], ['/', '"', "'", '\\'], (string)$decoded);
        return trim($decoded);
    }

    /**
     * Stream-parse all sheets from an XLSX archive using ZipArchive + XMLReader (O(row) memory footprint).
     */
    protected function parseXlsxViaStreamingXml(string $xlsxPath, array $gidMap = [], ?string $fallbackGid = null): array
    {
        $zip = new ZipArchive();
        if ($zip->open($xlsxPath) !== true) {
            throw new RuntimeException('File XLSX tidak dapat dibuka sebagai arsip ZIP valid.');
        }

        try {
            $wbXml = $zip->getFromName('xl/workbook.xml');
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if (!$wbXml || !$relsXml) {
                throw new RuntimeException('Metadata xl/workbook.xml atau relationships tidak ditemukan di XLSX.');
            }

            $relMap = [];
            $relsSimple = @simplexml_load_string($relsXml);
            if ($relsSimple && isset($relsSimple->Relationship)) {
                foreach ($relsSimple->Relationship as $rel) {
                    $relMap[(string)$rel['Id']] = (string)$rel['Target'];
                }
            }

            $sharedStrings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $ssXml = $zip->getFromName('xl/sharedStrings.xml');
                if ($ssXml !== false) {
                    $sharedStrings = $this->readSharedStringsStreaming($ssXml);
                    unset($ssXml);
                }
            }

            $xfFormats = [];
            if ($zip->locateName('xl/styles.xml') !== false) {
                $stylesXml = $zip->getFromName('xl/styles.xml');
                if ($stylesXml !== false) {
                    $xfFormats = $this->parseStylesXmlFormats($stylesXml);
                    unset($stylesXml);
                }
            }

            $wbSimple = @simplexml_load_string($wbXml);
            if (!$wbSimple || !isset($wbSimple->sheets->sheet)) {
                throw new RuntimeException('Daftar sheet pada xl/workbook.xml kosong atau tidak valid.');
            }

            $sheetsData = [];
            $idx = 0;
            foreach ($wbSimple->sheets->sheet as $sh) {
                $title = trim((string)$sh['name']);
                $state = strtolower(trim((string)$sh['state']));
                $isHidden = ($state === 'hidden' || $state === 'veryhidden');
                $ridAttr = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rid = (string)($ridAttr['id'] ?? '');

                $target = $relMap[$rid] ?? '';
                if ($target === '') {
                    $idx++;
                    continue;
                }
                $target = ltrim($target, '/');
                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }

                $sheetXml = $zip->getFromName($target);
                if ($sheetXml === false) {
                    $idx++;
                    continue;
                }

                $extracted = $this->extractSheetMatrixStreaming(
                    $sheetXml,
                    $sharedStrings,
                    $xfFormats,
                    self::MAX_PARSE_ROWS_PER_SHEET,
                    60
                );
                unset($sheetXml);
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }

                $gid = $gidMap[$title] ?? ($idx === 0 && $fallbackGid ? $fallbackGid : null);
                $sheetsData[] = [
                    'sheet_name'        => $title ?: ('Sheet_' . ($idx + 1)),
                    'gid'               => $gid,
                    'is_hidden_sheet'   => $isHidden,
                    'total_source_rows' => $extracted['total_rows'],
                    'matrix'            => $extracted['matrix'],
                ];
                $idx++;
            }

            return ['sheets' => $sheetsData];
        } finally {
            $zip->close();
        }
    }

    protected function readSharedStringsStreaming(string $ssXml): array
    {
        $strings = [];
        $reader = new XMLReader();
        if (!$reader->XML($ssXml)) {
            return $strings;
        }
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'si') {
                $el = @simplexml_load_string($reader->readOuterXML());
                if ($el === false) {
                    $strings[] = '';
                    continue;
                }
                $text = '';
                if (isset($el->t)) {
                    $text = (string)$el->t;
                } elseif (isset($el->r)) {
                    foreach ($el->r as $run) {
                        $text .= (string)($run->t ?? '');
                    }
                }
                $strings[] = $text;
            }
        }
        $reader->close();
        return $strings;
    }

    protected function parseStylesXmlFormats(string $stylesXml): array
    {
        $numFmts = [];
        $xfs = [];
        $dom = new DOMDocument();
        if (!@$dom->loadXML($stylesXml)) {
            return $xfs;
        }
        foreach ($dom->getElementsByTagName('numFmt') as $n) {
            $numFmts[(int)$n->getAttribute('numFmtId')] = (string)$n->getAttribute('formatCode');
        }
        $cellXfsNode = $dom->getElementsByTagName('cellXfs')->item(0);
        if ($cellXfsNode) {
            foreach ($cellXfsNode->childNodes as $node) {
                if ($node->nodeName !== 'xf') {
                    continue;
                }
                $id = (int)$node->getAttribute('numFmtId');
                $xfs[] = [
                    'id'   => $id,
                    'code' => $numFmts[$id] ?? '',
                ];
            }
        }
        return $xfs;
    }

    protected function extractSheetMatrixStreaming(
        string $sheetXml,
        array &$sharedStrings,
        array &$xfFormats,
        int $maxRows = 6000,
        int $maxCols = 60
    ): array {
        $reader = new XMLReader();
        if (!$reader->XML($sheetXml)) {
            return ['matrix' => [], 'total_rows' => 0];
        }

        $rowGrid = [];
        $merges = [];
        $maxColSeen = 1;
        $totalRowCount = 0;

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($reader->name === 'mergeCell') {
                $ref = (string)$reader->getAttribute('ref');
                if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/i', $ref, $m)) {
                    $r1 = (int)$m[2];
                    $r2 = (int)$m[4];
                    if ($r1 <= 12) {
                        $merges[] = [
                            'c1' => self::excelColToIndex($m[1]),
                            'r1' => $r1,
                            'c2' => self::excelColToIndex($m[3]),
                            'r2' => min(12, $r2),
                        ];
                    }
                }
                continue;
            }

            if ($reader->name === 'row') {
                $totalRowCount++;
                if (count($rowGrid) >= $maxRows) {
                    continue;
                }

                $rNumAttr = $reader->getAttribute('r');
                $rowEl = @simplexml_load_string($reader->readOuterXML());
                if ($rowEl === false) {
                    continue;
                }

                $rIdx = $rNumAttr ? (int)$rNumAttr : $totalRowCount;
                $cells = [];
                $hasData = false;
                $autoCol = 1;

                foreach ($rowEl->c as $c) {
                    $cellRef = (string)($c['r'] ?? '');
                    if ($cellRef !== '' && preg_match('/^([A-Z]+)\d+$/i', $cellRef, $cm)) {
                        $col1 = self::excelColToIndex($cm[1]);
                    } else {
                        $col1 = $autoCol;
                    }
                    $autoCol = $col1 + 1;
                    if ($col1 > $maxCols) {
                        continue;
                    }

                    $formatted = $this->formatStreamCellValue($c, $sharedStrings, $xfFormats);
                    if ($formatted !== '') {
                        $hasData = true;
                        $cells[$col1] = $formatted;
                        if ($col1 > $maxColSeen) {
                            $maxColSeen = $col1;
                        }
                    }
                }

                if ($hasData || $rIdx <= 12) {
                    $rowGrid[$rIdx] = $cells;
                }
            }
        }
        $reader->close();

        // Apply top-row merge propagation cleanly (vertical + horizontal grouped headers)
        foreach ($merges as $mg) {
            $topVal = trim((string)($rowGrid[$mg['r1']][$mg['c1']] ?? ''));
            if ($topVal === '') {
                continue;
            }
            $cEnd = min($mg['c2'], $maxCols);
            for ($rr = $mg['r1']; $rr <= $mg['r2']; $rr++) {
                if (!isset($rowGrid[$rr])) {
                    $rowGrid[$rr] = [];
                }
                for ($cc = $mg['c1']; $cc <= $cEnd; $cc++) {
                    if (!isset($rowGrid[$rr][$cc]) || trim((string)$rowGrid[$rr][$cc]) === '') {
                        $rowGrid[$rr][$cc] = $topVal;
                        if ($cc > $maxColSeen) {
                            $maxColSeen = $cc;
                        }
                    }
                }
            }
        }

        ksort($rowGrid);
        $matrix = [];
        foreach ($rowGrid as $cells) {
            $hasNonEmpty = false;
            $rowArr = array_fill(0, $maxColSeen, '');
            foreach ($cells as $col1 => $val) {
                if ($val !== '') {
                    $hasNonEmpty = true;
                }
                if ($col1 >= 1 && $col1 <= $maxColSeen) {
                    $rowArr[$col1 - 1] = $val;
                }
            }
            if ($hasNonEmpty) {
                $matrix[] = $rowArr;
            }
        }

        return [
            'matrix'     => $matrix,
            'total_rows' => $totalRowCount,
        ];
    }

    protected function formatStreamCellValue(\SimpleXMLElement $cell, array &$sharedStrings, array &$xfFormats): string
    {
        $type = strtolower((string)($cell['t'] ?? ''));

        if ($type === 'inlinestr') {
            $text = '';
            if (isset($cell->is->t)) {
                $text = (string)$cell->is->t;
            } elseif (isset($cell->is->r)) {
                foreach ($cell->is->r as $run) {
                    $text .= (string)($run->t ?? '');
                }
            }
            return trim($text);
        }

        $raw = isset($cell->v) ? (string)$cell->v : '';
        if ($raw === '') {
            return '';
        }

        if ($type === 's') {
            $val = trim((string)($sharedStrings[(int)$raw] ?? ''));
            return self::cleanErrorLiteral($val);
        }
        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }
        if ($type === 'e') {
            return '';
        }
        if ($type === 'str') {
            return self::cleanErrorLiteral(trim($raw));
        }

        if (!is_numeric($raw)) {
            return self::cleanErrorLiteral(trim($raw));
        }

        $num = (float)$raw;
        $styleIdx = isset($cell['s']) ? (int)$cell['s'] : 0;
        $fmt = $xfFormats[$styleIdx] ?? ['id' => 0, 'code' => ''];
        $fmtId = (int)($fmt['id'] ?? 0);
        $fmtCode = (string)($fmt['code'] ?? '');
        $cleanCode = strtolower(preg_replace(['/"[^"]*"/', '/\[[^\]]*\]/', '/\\\\./'], '', $fmtCode));

        // 1. Percentage formatting
        if ($fmtId === 9 || $fmtId === 10 || str_contains($cleanCode, '%')) {
            $pct = $num * 100;
            $str = rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
            return ($str === '' || $str === '-0') ? '0%' : "{$str}%";
        }

        // 2. Date / Time formatting
        $isBuiltinDateTime = in_array($fmtId, [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47], true);
        $hasTimeTokens = $cleanCode !== '' && preg_match('/[hs]/', $cleanCode);
        $hasDateTokens = $cleanCode !== '' && preg_match('/[yd]|(?<!h)m/', $cleanCode) && !str_contains($cleanCode, '#') && !str_contains($cleanCode, '0');

        if ($isBuiltinDateTime || $hasTimeTokens || $hasDateTokens) {
            try {
                $dt = ExcelDate::excelToDateTimeObject($num);
                $isYearMonth = ($fmtId === 169 || preg_match('/^y+[\-\/]m+$/', trim($cleanCode)));
                if ($isYearMonth) {
                    return $dt->format('Y-m');
                }
                $isTimeOnly = in_array($fmtId, [18, 19, 20, 21, 45, 46, 47], true)
                    || ($hasTimeTokens && ($num < 1.0 || !preg_match('/[yd]/', $cleanCode)));
                if ($isTimeOnly) {
                    return $dt->format('H:i:s');
                }
                if ($hasTimeTokens) {
                    return $dt->format('Y-m-d H:i:s');
                }
                return $dt->format('Y-m-d');
            } catch (Throwable) {
                // Fall back to clean scalar formatting below
            }
        }

        // 3. Clean scalar numeric / large integer ID formatting (avoids "1.0" and "1.11E11")
        if (abs($num - round($num)) < 1e-7) {
            $rounded = round($num);
            if ($rounded == 0) {
                return '0';
            }
            return number_format($rounded, 0, '', '');
        }

        $dec = rtrim(rtrim(number_format($num, 4, '.', ''), '0'), '.');
        return ($dec === '' || $dec === '-0') ? '0' : $dec;
    }

    protected static function cleanErrorLiteral(string $val): string
    {
        $upper = strtoupper($val);
        if (in_array($upper, ['#N/A', '#REF!', '#NAME?', '#VALUE!', '#DIV/0!', '#NUM!', '#NULL!', '#ERROR!'], true)) {
            return '';
        }
        return $val;
    }

    protected static function excelColToIndex(string $colLetters): int
    {
        $colLetters = strtoupper($colLetters);
        $idx = 0;
        $len = strlen($colLetters);
        for ($i = 0; $i < $len; $i++) {
            $idx = ($idx * 26) + (ord($colLetters[$i]) - 64);
        }
        return $idx;
    }

    protected function fetchWorkbookViaApiKey(string $spreadsheetId, string $apiKey): array
    {
        $client = $this->buildHttpClient();
        $metaUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?fields=properties.title,sheets(properties(sheetId,title,hidden))&key=" . urlencode($apiKey);
        $metaResp = $client->get($metaUrl, ['http_errors' => false]);
        $metaJson = json_decode((string)$metaResp->getBody(), true);
        if ($metaResp->getStatusCode() >= 400) {
            throw new RuntimeException('Google Sheets API Error: ' . ($metaJson['error']['message'] ?? "HTTP {$metaResp->getStatusCode()}"));
        }

        $workbookTitle = (string)($metaJson['properties']['title'] ?? 'Google Spreadsheet Terhubung');
        $sheetMetaList = [];
        $rangesQuery = [];
        foreach (($metaJson['sheets'] ?? []) as $s) {
            $props = $s['properties'] ?? [];
            if (!empty($props['hidden'])) continue;
            $title = (string)($props['title'] ?? '');
            if ($title === '') continue;
            $sheetMetaList[] = ['title' => $title, 'gid' => (string)($props['sheetId'] ?? '')];
            $rangesQuery[] = 'ranges=' . rawurlencode("'{$title}'");
        }

        if (empty($sheetMetaList)) {
            return ['workbook_title' => $workbookTitle, 'sheets' => []];
        }

        $batchUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values:batchGet?" . implode('&', $rangesQuery) . '&valueRenderOption=FORMATTED_VALUE&key=' . urlencode($apiKey);
        $batchResp = $client->get($batchUrl, ['http_errors' => false]);
        $batchJson = json_decode((string)$batchResp->getBody(), true);
        if ($batchResp->getStatusCode() >= 400) {
            throw new RuntimeException('Google Sheets BatchGet Error: ' . ($batchJson['error']['message'] ?? "HTTP {$batchResp->getStatusCode()}"));
        }

        $valueRanges = $batchJson['valueRanges'] ?? [];
        $sheetsData = [];
        foreach ($sheetMetaList as $idx => $meta) {
            $matrix = is_array($valueRanges[$idx]['values'] ?? null) ? $valueRanges[$idx]['values'] : [];
            $sheetsData[] = [
                'sheet_name' => $meta['title'],
                'gid'        => $meta['gid'],
                'matrix'     => $matrix,
            ];
        }

        return ['workbook_title' => $workbookTitle, 'sheets' => $sheetsData];
    }

    protected function fetchWorkbookViaServiceAccount(string $spreadsheetId, string $saJson): array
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
            throw new RuntimeException('Service Account JSON tidak valid atau kosong.');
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

        $meta = $sheetsService->spreadsheets->get($spreadsheetId, ['fields' => 'properties.title,sheets(properties(sheetId,title,hidden))']);
        $workbookTitle = (string)($meta->getProperties()?->getTitle() ?: 'Google Spreadsheet Terhubung');

        $sheetMetaList = [];
        $ranges = [];
        foreach (($meta->getSheets() ?: []) as $s) {
            $props = $s->getProperties();
            if (!$props || $props->getHidden()) continue;
            $title = (string)$props->getTitle();
            if ($title === '') continue;
            $sheetMetaList[] = ['title' => $title, 'gid' => (string)$props->getSheetId()];
            $ranges[] = "'{$title}'";
        }

        if (empty($ranges)) {
            return ['workbook_title' => $workbookTitle, 'sheets' => []];
        }

        $batch = $sheetsService->spreadsheets_values->batchGet($spreadsheetId, [
            'ranges'            => $ranges,
            'valueRenderOption' => 'FORMATTED_VALUE',
        ]);
        $valueRanges = $batch->getValueRanges() ?: [];

        $sheetsData = [];
        foreach ($sheetMetaList as $idx => $sMeta) {
            $matrix = isset($valueRanges[$idx]) ? ($valueRanges[$idx]->getValues() ?: []) : [];
            $sheetsData[] = [
                'sheet_name' => $sMeta['title'],
                'gid'        => $sMeta['gid'],
                'matrix'     => $matrix,
            ];
        }

        return ['workbook_title' => $workbookTitle, 'sheets' => $sheetsData];
    }

    protected function fetchWorkbookFromAppsScript(string $url): array
    {
        $client = $this->buildHttpClient();
        $resp = $client->get($url, ['http_errors' => false]);
        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException("Gagal mengambil data Apps Script JSON (HTTP {$resp->getStatusCode()}).");
        }
        $json = json_decode((string)$resp->getBody(), true);
        if (!is_array($json)) {
            throw new RuntimeException('Respons Apps Script bukan JSON yang valid.');
        }

        $workbookTitle = (string)($json['workbook_title'] ?? ($json['title'] ?? 'Apps Script Spreadsheet'));
        $sheets = [];

        if (isset($json['sheets']) && is_array($json['sheets'])) {
            if (array_is_list($json['sheets'])) {
                foreach ($json['sheets'] as $idx => $sh) {
                    $name = (string)($sh['title'] ?? ($sh['sheet_name'] ?? ('Sheet_' . ($idx + 1))));
                    $matrix = is_array($sh['values'] ?? null) ? $sh['values'] : $this->assocRowsToMatrix($sh['rows'] ?? [], $sh['headers'] ?? []);
                    $sheets[] = ['sheet_name' => $name, 'gid' => null, 'matrix' => $matrix];
                }
            } else {
                foreach ($json['sheets'] as $name => $rowsOrValues) {
                    $matrix = (isset($rowsOrValues[0]) && is_array($rowsOrValues[0]) && array_is_list($rowsOrValues[0]))
                        ? $rowsOrValues
                        : $this->assocRowsToMatrix(is_array($rowsOrValues) ? $rowsOrValues : []);
                    $sheets[] = ['sheet_name' => (string)$name, 'gid' => null, 'matrix' => $matrix];
                }
            }
        } else {
            $matrix = is_array($json['values'] ?? null)
                ? $json['values']
                : $this->assocRowsToMatrix($json['rows'] ?? ($json['data'] ?? (array_is_list($json) ? $json : [])), $json['headers'] ?? []);
            $sheets[] = ['sheet_name' => 'Data Utama', 'gid' => null, 'matrix' => $matrix];
        }

        return ['workbook_title' => $workbookTitle, 'sheets' => $sheets];
    }

    protected function assocRowsToMatrix(array $rows, array $explicitHeaders = []): array
    {
        if (empty($rows)) return [];
        $headers = !empty($explicitHeaders) ? array_map('strval', $explicitHeaders) : [];
        if (empty($headers)) {
            foreach ($rows as $r) {
                if (is_array($r)) {
                    foreach (array_keys($r) as $k) {
                        if (!in_array((string)$k, $headers, true)) $headers[] = (string)$k;
                    }
                }
            }
        }
        $matrix = [$headers];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $line = [];
            foreach ($headers as $h) {
                $v = $r[$h] ?? '';
                $line[] = is_scalar($v) ? (string)$v : json_encode($v);
            }
            $matrix[] = $line;
        }
        return $matrix;
    }

    /**
     * Load active QA evaluator first/full uppercase names for smart QA_TRACKER detection.
     */
    protected static function loadActiveQaFirstNames(): array
    {
        $names = [];
        try {
            $qaUsers = User::whereIn('role', ['quality_assurance', 'qa'])->pluck('name');
            foreach ($qaUsers as $full) {
                $u = strtoupper(trim((string)$full));
                if ($u === '') continue;
                $names[] = $u;
                $parts = preg_split('/\s+/', $u);
                foreach ($parts as $part) {
                    if (strlen($part) >= 3) {
                        $names[] = $part;
                    }
                }
            }
        } catch (Throwable) {
            // Safe when running outside full seed
        }
        return array_values(array_unique($names));
    }

    /**
     * Auto-classify each sheet tab & focus default dashboard view on Sheet 1 & Sheet 2 only (index 0 & 1).
     */
    public static function classifySheet(string $sheetName, array $qaNames = [], bool $isHiddenSheet = false, int $sheetIndex = 0): array
    {
        $upper = strtoupper(trim($sheetName));
        $isPrimaryDashboardSheet = (!$isHiddenSheet && $sheetIndex < 2);

        if ($isHiddenSheet) {
            $cat = 'GENERAL';
            $isQa = false;
            if (str_contains($upper, 'VALIDATION')) $cat = 'VALIDATION';
            elseif (str_contains($upper, 'SIMULASI')) $cat = 'SIMULASI';
            elseif (str_contains($upper, 'DATABASE')) $cat = 'DATABASE';
            else {
                foreach ($qaNames as $qn) {
                    if ($upper === $qn || str_starts_with($upper, $qn . ' ')) {
                        $cat = 'QA_TRACKER';
                        $isQa = true;
                        break;
                    }
                }
            }
            return ['category' => $cat, 'default_visible' => false, 'is_qa_restricted' => $isQa];
        }

        if (str_contains($upper, 'AHT') || str_contains($upper, 'BADRAT')) {
            return ['category' => 'OVER_AHT', 'default_visible' => $isPrimaryDashboardSheet, 'is_qa_restricted' => false];
        }
        if (str_contains($upper, 'ANEV') || str_contains($upper, 'LAYANAN')) {
            return ['category' => 'ANEV_LAYANAN', 'default_visible' => $isPrimaryDashboardSheet, 'is_qa_restricted' => false];
        }
        if (str_contains($upper, 'TARGET') || str_contains($upper, 'PENCAPAIAN')) {
            return ['category' => 'TARGET_PENCAPAIAN', 'default_visible' => $isPrimaryDashboardSheet, 'is_qa_restricted' => false];
        }
        if (str_contains($upper, 'VALIDATION')) {
            return ['category' => 'VALIDATION', 'default_visible' => false, 'is_qa_restricted' => false];
        }
        if (str_contains($upper, 'SIMULASI')) {
            return ['category' => 'SIMULASI', 'default_visible' => false, 'is_qa_restricted' => false];
        }
        if (str_contains($upper, 'DATABASE')) {
            return ['category' => 'DATABASE', 'default_visible' => false, 'is_qa_restricted' => false];
        }

        // Check if tab name matches a QA Evaluator (e.g., ALMIRA, DEWI, AULIA, DIAN, FINA, HANI, IIN, AFNAN)
        foreach ($qaNames as $qn) {
            if ($upper === $qn || str_starts_with($upper, $qn . ' ')) {
                return ['category' => 'QA_TRACKER', 'default_visible' => false, 'is_qa_restricted' => true];
            }
        }

        return ['category' => 'GENERAL', 'default_visible' => $isPrimaryDashboardSheet, 'is_qa_restricted' => false];
    }

    /**
     * Clean raw matrix: handle stacked ANEV blocks, skip banner titles, combine multi-row grouped headers, drop spacer cols.
     */
    public function normalizeMatrixToTable(array $matrix, int $explicitHeaderRow = 0): array
    {
        if (empty($matrix)) {
            return ['headers' => [], 'rows' => []];
        }

        // Detect stacked ANEV LAYANAN sections (e.g. Row 1: ["LAYANAN", "INBOUND"], Row 3: ["NAMA PIC", "EVAL WEEK 1", ...])
        if ($explicitHeaderRow === 0) {
            $layananSectionCount = 0;
            foreach (array_slice($matrix, 0, 120) as $probeRow) {
                if (strtoupper(trim((string)($probeRow[0] ?? ''))) === 'LAYANAN' && trim((string)($probeRow[1] ?? '')) !== '') {
                    $layananSectionCount++;
                }
            }
            if ($layananSectionCount >= 2) {
                return $this->normalizeStackedAnevMatrix($matrix);
            }
        }

        $headerIdx = null;
        if ($explicitHeaderRow > 0 && isset($matrix[$explicitHeaderRow - 1])) {
            $headerIdx = $explicitHeaderRow - 1;
        } else {
            // Pick best header row inside top 10 rows (highest distinct non-empty cell count, excluding pure numeric data rows)
            $bestIdx = 0;
            $bestScore = -1;
            $scanLimit = min(10, count($matrix));
            for ($i = 0; $i < $scanLimit; $i++) {
                $r = $matrix[$i];
                $nonEmpty = array_filter($r, fn($v) => trim((string)$v) !== '');
                $uniqueCnt = count(array_unique(array_map(fn($v) => strtolower(trim((string)$v)), $nonEmpty)));
                $textCnt = count(array_filter($nonEmpty, fn($v) => !is_numeric(str_replace([',', '.', '%'], '', trim((string)$v)))));
                $score = ($uniqueCnt * 2) + $textCnt;
                if ($uniqueCnt >= 2 && $score > $bestScore) {
                    $bestScore = $score;
                    $bestIdx = $i;
                }
            }
            $headerIdx = $bestIdx;

            // Advance into sub-header row if row[$headerIdx] has horizontally-merged group headers (e.g. Gangguan | Keluhan) above distinct child labels (TARGET | REALISASI)
            if ($headerIdx + 1 < count($matrix)) {
                $curRow = $matrix[$headerIdx];
                $nextRow = $matrix[$headerIdx + 1];
                $curCounts = array_count_values(array_map(fn($v) => strtolower(trim((string)$v)), array_filter($curRow, fn($v) => trim((string)$v) !== '')));
                $hasRepeatedGroup = max($curCounts ?: [0]) >= 3;
                if ($hasRepeatedGroup) {
                    $childDiffers = 0;
                    $childNums = 0;
                    foreach ($nextRow as $cIdx => $nv) {
                        $nTrim = trim((string)$nv);
                        $cTrim = trim((string)($curRow[$cIdx] ?? ''));
                        if ($nTrim === '') continue;
                        if ($cTrim !== '' && strcasecmp($nTrim, $cTrim) !== 0) {
                            $childDiffers++;
                        }
                        if (is_numeric(str_replace([',', '.', '%'], '', $nTrim))) {
                            $childNums++;
                        }
                    }
                    // Allow calendar subheaders (1..31) OR pure text subheaders (TARGET, REALISASI, Kekurangan)
                    if ($childDiffers >= 3 && ($childNums === 0 || $childDiffers >= 20)) {
                        $headerIdx = $headerIdx + 1;
                    }
                }
            }
        }

        $rawHeaders = $matrix[$headerIdx] ?? [];
        $colCount = count($rawHeaders);

        // Combine grouped parent row directly above if parent contains distinct group labels (multi-row report header)
        if ($headerIdx > 0 && $explicitHeaderRow === 0) {
            $parentRow = $matrix[$headerIdx - 1];
            $parentNonEmpty = count(array_filter($parentRow, fn($v) => trim((string)$v) !== ''));
            if ($parentNonEmpty >= 2) {
                for ($c = 0; $c < $colCount; $c++) {
                    $pTxt = trim((string)($parentRow[$c] ?? ''));
                    $cTxt = trim((string)($rawHeaders[$c] ?? ''));
                    if ($pTxt !== '' && $cTxt !== '' && strcasecmp($pTxt, $cTxt) !== 0 && !str_contains($cTxt, $pTxt)) {
                        if (ctype_digit($cTxt) && (int)$cTxt >= 1 && (int)$cTxt <= 31 && str_contains(strtoupper($pTxt), 'TANGGAL')) {
                            $rawHeaders[$c] = "Tgl {$cTxt}";
                        } else {
                            $rawHeaders[$c] = "{$pTxt} - {$cTxt}";
                        }
                    } elseif ($cTxt === '' && $pTxt !== '') {
                        $rawHeaders[$c] = $pTxt;
                    }
                }
            }
        }

        // Determine active columns that have a header or at least one data value below
        $activeCols = [];
        for ($c = 0; $c < $colCount; $c++) {
            $hClean = preg_replace('/\s+/', ' ', trim((string)($rawHeaders[$c] ?? '')));
            $hasColData = false;
            for ($r = $headerIdx + 1; $r < count($matrix); $r++) {
                if (trim((string)($matrix[$r][$c] ?? '')) !== '') {
                    $hasColData = true;
                    break;
                }
            }
            if ($hClean !== '' || $hasColData) {
                $activeCols[] = $c;
            }
        }

        if (empty($activeCols)) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = [];
        $usedNames = [];
        foreach ($activeCols as $colIdx) {
            $clean = preg_replace('/\s+/', ' ', trim((string)($rawHeaders[$colIdx] ?? '')));
            if ($clean === '') {
                $clean = 'Kolom_' . ($colIdx + 1);
            }
            $base = $clean;
            $suf = 2;
            while (isset($usedNames[strtolower($clean)])) {
                $clean = "{$base} ({$suf})";
                $suf++;
            }
            $usedNames[strtolower($clean)] = true;
            $headers[$colIdx] = $clean;
        }

        // Build clean rows while dropping completely blank rows or pure repeated header rows
        $rows = [];
        $headerLowerSignature = implode('|', array_map(fn($h) => strtolower($h), $headers));

        for ($r = $headerIdx + 1; $r < count($matrix); $r++) {
            $rawRow = $matrix[$r];
            $assoc = [];
            $hasVal = false;
            $rowValsLower = [];
            foreach ($headers as $colIdx => $hName) {
                $val = preg_replace('/\s+/', ' ', trim((string)($rawRow[$colIdx] ?? '')));
                if ($val !== '') {
                    $hasVal = true;
                }
                $assoc[$hName] = $val;
                $rowValsLower[] = strtolower($val);
            }
            if (!$hasVal) continue;
            if (implode('|', $rowValsLower) === $headerLowerSignature) continue;
            $rows[] = $assoc;
        }

        return [
            'headers' => array_values($headers),
            'rows'    => $rows,
        ];
    }

    protected function normalizeStackedAnevMatrix(array $matrix): array
    {
        $headers = [
            'LAYANAN', 'ASPEK / INDIKATOR',
            'EVAL WEEK 1', 'AVG NILAI WEEK 1',
            'EVAL WEEK 2', 'AVG NILAI WEEK 2',
            'EVAL WEEK 3', 'AVG NILAI WEEK 3',
            'EVAL WEEK 4', 'AVG NILAI WEEK 4',
            'LAPBUL',
        ];
        $rows = [];
        $currentLayanan = 'UMUM';

        foreach ($matrix as $r) {
            $c0 = preg_replace('/\s+/', ' ', trim((string)($r[0] ?? '')));
            $c1 = preg_replace('/\s+/', ' ', trim((string)($r[1] ?? '')));
            $u0 = strtoupper($c0);

            if ($u0 === 'LAYANAN' && $c1 !== '') {
                $currentLayanan = $c1;
                continue;
            }
            if ($u0 === 'NAMA PIC' || str_contains(strtoupper($c1), 'EVAL WEEK 1')) {
                continue;
            }

            $vals = [];
            $hasAnyDetail = false;
            for ($i = 1; $i <= 9; $i++) {
                $v = preg_replace('/\s+/', ' ', trim((string)($r[$i] ?? '')));
                if ($v !== '') $hasAnyDetail = true;
                $vals[] = $v;
            }
            if (!$hasAnyDetail && $c0 === '') {
                continue;
            }

            $aspek = $c0;
            if ($aspek === '' && $c1 !== '') {
                if (preg_match('/^([^:]{3,40}):/', $c1, $pm)) {
                    $aspek = trim($pm[1]);
                } else {
                    $aspek = 'Evaluasi';
                }
            }

            $rows[] = [
                'LAYANAN'           => $currentLayanan,
                'ASPEK / INDIKATOR' => $aspek,
                'EVAL WEEK 1'       => $vals[0] ?? '',
                'AVG NILAI WEEK 1'  => $vals[1] ?? '',
                'EVAL WEEK 2'       => $vals[2] ?? '',
                'AVG NILAI WEEK 2'  => $vals[3] ?? '',
                'EVAL WEEK 3'       => $vals[4] ?? '',
                'AVG NILAI WEEK 3'  => $vals[5] ?? '',
                'EVAL WEEK 4'       => $vals[6] ?? '',
                'AVG NILAI WEEK 4'  => $vals[7] ?? '',
                'LAPBUL'            => $vals[8] ?? '',
            ];
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Process cleaned rows into structured analytical monitoring payload ("diolah & tidak mentah").
     */
    public static function processSheetAnalytics(array $headers, array $rows, string $category = 'GENERAL', int $ahtThresholdMinutes = 10): array
    {
        $totalRows = count($rows);
        $totalCols = count($headers);
        $thresholdSec = max(60, $ahtThresholdMinutes * 60);

        $colMeta = [];
        $agentCol = null;
        $tlCol = null;
        $serviceCol = null;
        $ahtCol = null;
        $targetCol = null;
        $actualCol = null;
        $pctCol = null;
        $statusCol = null;
        $overCountCol = null;
        $issueCol = null;
        $dateCol = null;
        $qaCols = [];

        foreach ($headers as $h) {
            $lh = strtolower(trim((string)$h));
            $role = 'text';

            if (preg_match('/\bqa\b/i', $lh) || str_contains($lh, 'evaluator') || str_contains($lh, 'penilai')) {
                $role = 'qa';
                $qaCols[] = $h;
            } elseif ($agentCol === null && (str_contains($lh, 'cso') || str_contains($lh, 'agent') || str_contains($lh, 'nama petugas') || $lh === 'nama')) {
                $role = 'agent';
                $agentCol = $h;
            } elseif ($tlCol === null && (preg_match('/\btl\b/i', $lh) || str_contains($lh, 'team leader') || str_contains($lh, 'atasan'))) {
                $role = 'tl';
                $tlCol = $h;
            } elseif ($serviceCol === null && (str_contains($lh, 'layanan') || str_contains($lh, 'channel') || str_contains($lh, 'kanal') || str_contains($lh, 'saluran') || $lh === 'service')) {
                $role = 'service';
                $serviceCol = $h;
            } elseif ($ahtCol === null && !str_contains($lh, 'temuan') && (preg_match('/\baht\b/i', $lh) || str_contains($lh, 'handling') || str_contains($lh, 'durasi') || str_contains($lh, 'duration'))) {
                $role = 'aht';
                $ahtCol = $h;
            } elseif ($overCountCol === null && (str_contains($lh, 'temuan over') || str_contains($lh, 'jumlah over'))) {
                $role = 'over_count';
                $overCountCol = $h;
            } elseif ($pctCol === null && !str_contains($lh, 'target') && (str_contains($lh, '%') || str_contains($lh, 'persen') || str_contains($lh, 'ach') || str_contains($lh, 'pencapaian'))) {
                $role = 'pct';
                $pctCol = $h;
            } elseif ($targetCol === null && (str_contains($lh, 'target') || str_contains($lh, 'standar'))) {
                $role = 'target';
                $targetCol = $h;
            } elseif ($actualCol === null && !str_contains($lh, 'perbantuan') && (str_contains($lh, 'aktual') || str_contains($lh, 'actual') || str_contains($lh, 'realisasi') || str_contains($lh, 'jumlah') || str_contains($lh, 'total'))) {
                $role = 'actual';
                $actualCol = $h;
            } elseif ($statusCol === null && (str_contains($lh, 'status') || str_contains($lh, 'over aht') || str_contains($lh, 'hasil'))) {
                $role = 'status';
                $statusCol = $h;
            } elseif ($issueCol === null && (str_contains($lh, 'kendala') || str_contains($lh, 'kategori') || str_contains($lh, 'sub kategori') || str_contains($lh, 'issue') || str_contains($lh, 'alasan') || str_contains($lh, 'keterangan') || str_contains($lh, 'case'))) {
                $role = 'issue';
                $issueCol = $h;
            } elseif ($dateCol === null && (str_contains($lh, 'tanggal') || str_contains($lh, 'tgl') || str_contains($lh, 'date') || str_contains($lh, 'periode') || str_contains($lh, 'bulan'))) {
                $role = 'date';
                $dateCol = $h;
            }

            $colMeta[$h] = [
                'key'  => $h,
                'role' => $role,
            ];
        }

        $uniqueAgents = [];
        $serviceAgg = [];
        $agentAgg = [];
        $issueCounts = [];
        $tlAgg = [];

        $ahtSecSum = 0.0;
        $ahtSecCnt = 0;
        $maxAhtSec = 0.0;
        $overCount = 0;
        $withinCount = 0;
        $pctSum = 0.0;
        $pctCnt = 0;
        $targetSum = 0.0;
        $actualSum = 0.0;

        $anevSectionsMap = [];
        $hasTotalRow = false;
        foreach ($rows as $row) {
            $agentName = $agentCol ? trim((string)($row[$agentCol] ?? '')) : '';
            $serviceName = $serviceCol ? trim((string)($row[$serviceCol] ?? '')) : '';
            $tlName = $tlCol ? trim((string)($row[$tlCol] ?? '')) : '';
            $issueName = $issueCol ? trim((string)($row[$issueCol] ?? '')) : '';
            $statusVal = $statusCol ? strtoupper(trim((string)($row[$statusCol] ?? ''))) : '';
            $ahtSec = $ahtCol ? self::parseFlexibleDurationToSeconds((string)($row[$ahtCol] ?? '')) : null;
            $rowOverCountNum = $overCountCol ? self::parsePlainNumber((string)($row[$overCountCol] ?? '')) : null;

            $firstColVal = strtoupper(trim((string)(reset($row) ?: '')));
            if (in_array($firstColVal, ['TOTAL', 'GRAND TOTAL', 'RATA-RATA', 'AVERAGE'], true)) {
                $hasTotalRow = true;
                continue;
            }
            // Also skip summary rows if agent or QA column literally says TOTAL / GRAND TOTAL
            if ($agentCol && in_array(strtoupper(trim((string)($row[$agentCol] ?? ''))), ['TOTAL', 'GRAND TOTAL'], true)) {
                continue;
            }

            if ($category === 'ANEV_LAYANAN' && $serviceName !== '' && isset($row['ASPEK / INDIKATOR'])) {
                if (!isset($anevSectionsMap[$serviceName])) {
                    $anevSectionsMap[$serviceName] = [
                        'service' => $serviceName,
                        'items'   => [],
                    ];
                }
                $anevSectionsMap[$serviceName]['items'][] = [
                    'aspek'  => $row['ASPEK / INDIKATOR'],
                    'w1'     => $row['EVAL WEEK 1'] ?? '',
                    'avg_w1' => $row['AVG NILAI WEEK 1'] ?? '',
                    'w2'     => $row['EVAL WEEK 2'] ?? '',
                    'avg_w2' => $row['AVG NILAI WEEK 2'] ?? '',
                    'w3'     => $row['EVAL WEEK 3'] ?? '',
                    'avg_w3' => $row['AVG NILAI WEEK 3'] ?? '',
                    'w4'     => $row['EVAL WEEK 4'] ?? '',
                    'avg_w4' => $row['AVG NILAI WEEK 4'] ?? '',
                    'lapbul' => $row['LAPBUL'] ?? '',
                ];
            }

            $isOverRow = false;
            $isNormalRow = false;
            $overIncrement = 1;
            if ($rowOverCountNum !== null) {
                if ($rowOverCountNum > 0) {
                    $isOverRow = true;
                    $overIncrement = (int)round($rowOverCountNum);
                } else {
                    $isNormalRow = true;
                }
            } elseif ($statusVal !== '') {
                if (str_contains($statusVal, 'OVER') || str_contains($statusVal, 'MELEBIHI') || str_contains($statusVal, 'EXCEED') || str_contains($statusVal, '>')) {
                    $isOverRow = true;
                } elseif (str_contains($statusVal, 'NORMAL') || str_contains($statusVal, 'SESUAI') || str_contains($statusVal, 'OK') || str_contains($statusVal, 'PASS') || str_contains($statusVal, 'UNDER') || str_contains($statusVal, 'MEET')) {
                    $isNormalRow = true;
                }
            }
            if (!$isOverRow && !$isNormalRow && $ahtSec !== null) {
                if ($ahtSec > $thresholdSec) {
                    $isOverRow = true;
                } else {
                    $isNormalRow = true;
                }
            } elseif (!$isOverRow && !$isNormalRow && $category === 'OVER_AHT' && $overCountCol === null) {
                $isOverRow = true;
            }

            if ($isOverRow) $overCount += $overIncrement;
            elseif ($isNormalRow) $withinCount++;

            if ($ahtSec !== null) {
                $ahtSecSum += $ahtSec;
                $ahtSecCnt++;
                if ($ahtSec > $maxAhtSec) $maxAhtSec = $ahtSec;
            }

            $rowTarget = $targetCol ? self::parsePlainNumber((string)($row[$targetCol] ?? '')) : null;
            $rowActual = $actualCol ? self::parsePlainNumber((string)($row[$actualCol] ?? '')) : null;
            $rowPct = $pctCol ? self::parsePlainNumber(str_replace('%', '', (string)($row[$pctCol] ?? ''))) : null;
            if ($rowTarget !== null && abs($rowTarget) < 1e9) $targetSum += $rowTarget;
            if ($rowActual !== null && abs($rowActual) < 1e9) $actualSum += $rowActual;
            if ($rowPct !== null) {
                $pctSum += $rowPct;
                $pctCnt++;
            }

            if ($agentName !== '' && !in_array(strtoupper($agentName), ['TOTAL', 'GRAND TOTAL', 'RATA-RATA', 'AVERAGE'], true)) {
                $uniqueAgents[strtoupper($agentName)] = $agentName;
                if (!isset($agentAgg[$agentName])) {
                    $agentAgg[$agentName] = [
                        'name'       => $agentName,
                        'service'    => $serviceName ?: '-',
                        'tl_name'    => $tlName ?: '-',
                        'count'      => 0,
                        'over_count' => 0,
                        'aht_sum'    => 0.0,
                        'aht_cnt'    => 0,
                        'max_aht'    => 0.0,
                    ];
                }
                $agentAgg[$agentName]['count']++;
                if ($isOverRow) $agentAgg[$agentName]['over_count'] += $overIncrement;
                if ($ahtSec !== null) {
                    $agentAgg[$agentName]['aht_sum'] += $ahtSec;
                    $agentAgg[$agentName]['aht_cnt']++;
                    if ($ahtSec > $agentAgg[$agentName]['max_aht']) $agentAgg[$agentName]['max_aht'] = $ahtSec;
                }
            }

            if ($serviceCol !== null) {
                $svcKey = $serviceName !== '' ? $serviceName : 'Lainnya';
                if (!in_array(strtoupper($svcKey), ['TOTAL', 'GRAND TOTAL', 'RATA-RATA'], true)) {
                    if (!isset($serviceAgg[$svcKey])) {
                        $serviceAgg[$svcKey] = [
                            'name'       => $svcKey,
                            'count'      => 0,
                            'over_count' => 0,
                            'aht_sum'    => 0.0,
                            'aht_cnt'    => 0,
                            'target_sum' => 0.0,
                            'actual_sum' => 0.0,
                            'pct_sum'    => 0.0,
                            'pct_cnt'    => 0,
                        ];
                    }
                    $serviceAgg[$svcKey]['count']++;
                    if ($isOverRow) $serviceAgg[$svcKey]['over_count'] += $overIncrement;
                    if ($ahtSec !== null) {
                        $serviceAgg[$svcKey]['aht_sum'] += $ahtSec;
                        $serviceAgg[$svcKey]['aht_cnt']++;
                    }
                    if ($rowTarget !== null) $serviceAgg[$svcKey]['target_sum'] += $rowTarget;
                    if ($rowActual !== null) $serviceAgg[$svcKey]['actual_sum'] += $rowActual;
                    if ($rowPct !== null) {
                        $serviceAgg[$svcKey]['pct_sum'] += $rowPct;
                        $serviceAgg[$svcKey]['pct_cnt']++;
                    }
                }
            }

            if ($tlCol !== null && $tlName !== '' && !in_array(strtoupper($tlName), ['TOTAL', 'GRAND TOTAL'], true)) {
                if (!isset($tlAgg[$tlName])) {
                    $tlAgg[$tlName] = ['name' => $tlName, 'count' => 0, 'over_count' => 0, 'aht_sum' => 0.0, 'aht_cnt' => 0];
                }
                $tlAgg[$tlName]['count']++;
                if ($isOverRow) $tlAgg[$tlName]['over_count'] += $overIncrement;
                if ($ahtSec !== null) {
                    $tlAgg[$tlName]['aht_sum'] += $ahtSec;
                    $tlAgg[$tlName]['aht_cnt']++;
                }
            }

            if ($issueCol !== null && $issueName !== '' && $issueName !== '-') {
                $issueCounts[$issueName] = ($issueCounts[$issueName] ?? 0) + 1;
            }
        }

        // Format breakdowns
        uasort($serviceAgg, fn($a, $b) => $b['count'] <=> $a['count']);
        $byService = [];
        foreach (array_slice($serviceAgg, 0, 15, true) as $s) {
            $avgS = $s['aht_cnt'] > 0 ? (int)round($s['aht_sum'] / $s['aht_cnt']) : null;
            $byService[] = [
                'name'              => $s['name'],
                'count'             => $s['count'],
                'pct'               => $totalRows > 0 ? round(($s['count'] / $totalRows) * 100, 1) : 0,
                'over_count'        => $s['over_count'],
                'avg_aht_seconds'   => $avgS,
                'avg_aht_formatted' => $avgS !== null ? self::formatSeconds($avgS) : null,
                'target_sum'        => round($s['target_sum'], 1),
                'actual_sum'        => round($s['actual_sum'], 1),
                'avg_pct'           => $s['pct_cnt'] > 0 ? round($s['pct_sum'] / $s['pct_cnt'], 1) : null,
            ];
        }

        uasort($agentAgg, function ($a, $b) {
            if ($b['over_count'] !== $a['over_count']) return $b['over_count'] <=> $a['over_count'];
            if ($b['count'] !== $a['count']) return $b['count'] <=> $a['count'];
            return $b['aht_sum'] <=> $a['aht_sum'];
        });
        $topAgents = [];
        foreach (array_slice($agentAgg, 0, 12, true) as $ag) {
            $avgS = $ag['aht_cnt'] > 0 ? (int)round($ag['aht_sum'] / $ag['aht_cnt']) : null;
            $topAgents[] = [
                'name'              => $ag['name'],
                'service'           => $ag['service'],
                'tl_name'           => $ag['tl_name'],
                'count'             => $ag['count'],
                'over_count'        => $ag['over_count'],
                'avg_aht_seconds'   => $avgS,
                'avg_aht_formatted' => $avgS !== null ? self::formatSeconds($avgS) : null,
                'max_aht_formatted' => $ag['max_aht'] > 0 ? self::formatSeconds((int)round($ag['max_aht'])) : null,
            ];
        }

        arsort($issueCounts);
        $topIssues = [];
        foreach (array_slice($issueCounts, 0, 10, true) as $name => $cnt) {
            $topIssues[] = [
                'name'  => $name,
                'count' => $cnt,
                'pct'   => $totalRows > 0 ? round(($cnt / $totalRows) * 100, 1) : 0,
            ];
        }

        uasort($tlAgg, fn($a, $b) => $b['count'] <=> $a['count']);
        $byTl = [];
        foreach (array_slice($tlAgg, 0, 10, true) as $tl) {
            $avgS = $tl['aht_cnt'] > 0 ? (int)round($tl['aht_sum'] / $tl['aht_cnt']) : null;
            $byTl[] = [
                'name'              => $tl['name'],
                'count'             => $tl['count'],
                'over_count'        => $tl['over_count'],
                'avg_aht_formatted' => $avgS !== null ? self::formatSeconds($avgS) : null,
            ];
        }

        $avgAhtSec = $ahtSecCnt > 0 ? (int)round($ahtSecSum / $ahtSecCnt) : null;
        $avgAchPct = ($targetSum > 0 && $actualSum > 0)
            ? round(($actualSum / $targetSum) * 100, 1)
            : ($pctCnt > 0 ? round($pctSum / $pctCnt, 1) : null);

        return [
            'category'       => $category,
            'aht_threshold_s'=> $thresholdSec,
            'columns_detected' => [
                'agent'      => $agentCol,
                'tl'         => $tlCol,
                'service'    => $serviceCol,
                'aht'        => $ahtCol,
                'target'     => $targetCol,
                'actual'     => $actualCol,
                'pct'        => $pctCol,
                'status'     => $statusCol,
                'over_count' => $overCountCol,
                'issue'      => $issueCol,
                'date'       => $dateCol,
                'qa_cols'    => $qaCols,
            ],
            'column_meta' => $colMeta,
            'kpis' => [
                'total_rows'          => $totalRows,
                'total_columns'       => $totalCols,
                'unique_agents'       => count($uniqueAgents),
                'unique_services'     => count($serviceAgg),
                'unique_issues'       => count($issueCounts),
                'over_aht_count'      => $overCount,
                'within_aht_count'    => $withinCount,
                'over_aht_pct'        => ($overCount + $withinCount) > 0 ? round(($overCount / ($overCount + $withinCount)) * 100, 1) : null,
                'avg_aht_seconds'     => $avgAhtSec,
                'avg_aht_formatted'   => $avgAhtSec !== null ? self::formatSeconds($avgAhtSec) : null,
                'max_aht_formatted'   => $maxAhtSec > 0 ? self::formatSeconds((int)round($maxAhtSec)) : null,
                'total_target'        => round($targetSum, 1),
                'total_actual'        => round($actualSum, 1),
                'avg_achievement_pct' => $avgAchPct,
            ],
            'by_service'    => $byService,
            'top_agents'    => $topAgents,
            'top_issues'    => $topIssues,
            'by_tl'         => $byTl,
            'anev_sections' => array_values($anevSectionsMap),
        ];
    }

    protected static function parsePlainNumber(string $raw): ?float
    {
        $clean = trim(str_replace([',', ' '], ['.', ''], $raw));
        if ($clean === '' || !is_numeric($clean)) {
            return null;
        }
        return (float)$clean;
    }

    public static function parseFlexibleDurationToSeconds(string $raw): ?float
    {
        $val = trim($raw);
        if ($val === '' || $val === '-' || $val === '0') {
            return null;
        }
        if (preg_match('/^(\d{1,3}):(\d{1,2})(?::(\d{1,2}))?$/', $val, $m)) {
            if (isset($m[3]) && $m[3] !== '') {
                return ((int)$m[1] * 3600) + ((int)$m[2] * 60) + (int)$m[3];
            }
            return ((int)$m[1] * 60) + (int)$m[2];
        }
        $lower = strtolower($val);
        $cleanNum = trim(str_replace([',', 'detik', 'dtk', 'sec', 's', 'menit', 'mnt', 'min', 'm'], ['.', '', '', '', '', '', '', '', ''], $lower));
        if (is_numeric($cleanNum)) {
            $num = (float)$cleanNum;
            if ($num <= 0) return null;
            if (str_contains($lower, 'menit') || str_contains($lower, 'mnt') || str_contains($lower, 'min')) {
                return $num * 60;
            }
            return $num;
        }
        return null;
    }

    public static function formatSeconds(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        return $h > 0 ? sprintf('%02d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
    }
}
