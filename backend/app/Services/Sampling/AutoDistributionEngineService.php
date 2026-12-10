<?php

namespace App\Services\Sampling;

use App\Models\Agent;
use App\Models\CaAssessment;
use App\Models\SamplingAssignment;
use App\Models\SamplingPeriod;
use App\Models\SamplingQaAttendance;
use App\Models\SamplingQuotaRequest;
use App\Models\SamplingTarget;
use App\Models\SamplingTargetCso;
use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AutoDistributionEngineService
{
    /**
     * Daily Category Allocation Target per QA Evaluator
     * Skema Aktif Q-Apps (11 Tiket / Hari): Keluhan 5 + Informasi 5 + Gangguan 1
     */
    public const DAILY_CATEGORY_TARGETS_BAKU = [
        'INFORMASI'  => 5,
        'GANGGUAN'   => 1,
        'KELUHAN'    => 5,
        'PERMOHONAN' => 0,
    ];

    /**
     * Daily Service (Layanan) Bucket Capacity per QA Evaluator (Skema 197 / 19 Hari Kerja = 11 Tiket/Hari):
     * - MYICON  : 7/hari (133 CSO x 1x = 133/bulan)
     * - INBOUND : 3/hari (28 CSO x 2x = 56/bulan)
     * - EMAIL   : 1/hari [Max 2 Bucket/Minggu] (4 CSO x 2x = 8/bulan)
     * Layanan Luar Q-Apps (83/bulan = 16 BO + 16 OB + 51 Badrat Gangguan) disetel 0.
     */
    public const DAILY_SERVICE_TARGETS = [
        'INBOUND'     => 3,
        'EMAIL'       => 1,
        'DIGI DM'     => 0,
        'SOSMED'      => 0,
        'MYICON'      => 7,
        'OUTBOND'     => 0,
        'BACK OFFICE' => 0,
    ];

    public const SERVICE_QUOTA_SCHEMA_197 = [
        'MYICON'  => ['cso_count' => 133, 'max_per_cso' => 1, 'daily_cap' => 7, 'weekly_cap' => null, 'monthly_cap' => 133],
        'EMAIL'   => ['cso_count' => 4,   'max_per_cso' => 2, 'daily_cap' => 1, 'weekly_cap' => 2,    'monthly_cap' => 8],
        'INBOUND' => ['cso_count' => 28,  'max_per_cso' => 2, 'daily_cap' => 3, 'weekly_cap' => null, 'monthly_cap' => 56],
    ];

    public const DAILY_TOTAL_PER_QA = 11;
    public const DAILY_TOTAL_PER_QA_BAKU = 11;
    public const DAILY_CATEGORY_TARGETS = self::DAILY_CATEGORY_TARGETS_BAKU;
    public const MAX_PER_AGENT_PER_QA_MONTHLY = 2; // Hard Cap Global: Max 2x (Myicon 1x, Email & Inbound 2x), 3x Dilarang

    /**
     * Resolve standardized sub-category name from raw assessment
     */
    public static function resolveSubCategoryName($asm): string
    {
        $subCat = strtoupper(trim((string)($asm->subCategory?->name ?? ($asm->sub_category_name ?? ''))));
        if (!empty($subCat) && $subCat !== '-' && $subCat !== 'NULL') {
            return $subCat;
        }
        $cat = strtoupper(trim((string)($asm->category?->name ?? ($asm->category_name ?? ''))));
        if (!empty($cat) && $cat !== '-' && $cat !== 'NULL') {
            return $cat;
        }
        return 'UMUM';
    }

    /**
     * Normalize selected_sub_categories into a strictly isolated per-category map:
     * ['INFORMASI' => [...], 'GANGGUAN' => [...], 'KELUHAN' => [...], 'PERMOHONAN' => [...]]
     */
    public static function normalizeSubCategorySelections($raw): array
    {
        $categories = ['INFORMASI', 'GANGGUAN', 'KELUHAN', 'PERMOHONAN'];
        $map = [
            'INFORMASI'  => [],
            'GANGGUAN'   => [],
            'KELUHAN'    => [],
            'PERMOHONAN' => [],
        ];

        if (!is_array($raw) || empty($raw)) {
            return $map;
        }

        $hasAssocCat = false;
        foreach ($categories as $cat) {
            if (array_key_exists($cat, $raw) || array_key_exists(strtolower($cat), $raw)) {
                $hasAssocCat = true;
                $items = $raw[$cat] ?? ($raw[strtolower($cat)] ?? []);
                foreach ((array)$items as $item) {
                    $clean = strtoupper(trim((string)$item));
                    if ($clean !== '' && !in_array($clean, $map[$cat], true)) {
                        $map[$cat][] = $clean;
                    }
                }
            }
        }

        if ($hasAssocCat) {
            return $map;
        }

        // Legacy flat list or "CATEGORY::SUB" scoped keys
        foreach ($raw as $key => $val) {
            if (is_string($key) && in_array(strtoupper(trim($key)), $categories, true)) {
                $c = strtoupper(trim($key));
                foreach ((array)$val as $item) {
                    $clean = strtoupper(trim((string)$item));
                    if ($clean !== '' && !in_array($clean, $map[$c], true)) {
                        $map[$c][] = $clean;
                    }
                }
                continue;
            }

            $str = strtoupper(trim((string)$val));
            if ($str === '') continue;

            if (str_contains($str, '::')) {
                [$catPart, $subPart] = explode('::', $str, 2);
                $catPart = strtoupper(trim($catPart));
                $subPart = strtoupper(trim($subPart));
                if (isset($map[$catPart]) && $subPart !== '' && !in_array($subPart, $map[$catPart], true)) {
                    $map[$catPart][] = $subPart;
                }
                continue;
            }

            // Explicit prefix like "INFORMASI - UBAH DATA" -> put ONLY in that category
            if (preg_match('/^(INFORMASI|GANGGUAN|KELUHAN|PERMOHONAN)\s*[-:]\s*(.+)$/i', $str, $m)) {
                $catPart = strtoupper(trim($m[1]));
                $subPart = strtoupper(trim($m[2]));
                if (isset($map[$catPart]) && $subPart !== '' && !in_array($subPart, $map[$catPart], true)) {
                    $map[$catPart][] = $subPart;
                }
            }
        }

        return $map;
    }

    /**
     * Canonical CSO identity keys (all applicable keys: cleaned NAME:... + non-AGT NIK:..., fallback ID:...)
     * so duplicate agents rows or NULL vs populated employee_id always collide on the same person.
     */
    public static function getCsoIdentityKeys(?string $nik, ?string $name, ?int $fallbackId = null): array
    {
        $keys = [];
        $s = strtoupper(trim((string)$name));
        // Strip leading/token prefixes (CSO.02, CSO.O2, CS 02, BO.01, SMG, etc.)
        $s = preg_replace('/\b(CSO|CS|BO|OB|AS|IB|KOOPS|QA|TL|SMG)[\s._\-]*[0O]?[12]?\b/i', ' ', $s);
        $cleanName = preg_replace('/[^A-Z0-9]/', '', (string)$s);
        if ($cleanName !== '') {
            $keys[] = 'NAME:' . $cleanName;
        }

        $n = strtoupper(trim((string)$nik));
        if ($n !== '' && !str_starts_with($n, 'AGT-') && $n !== '-') {
            $cleanNik = preg_replace('/[^A-Z0-9]/', '', $n);
            if ($cleanNik !== '') {
                $keys[] = 'NIK:' . $cleanNik;
            }
        }

        if (empty($keys)) {
            $keys[] = 'ID:' . (string)($fallbackId ?: 0);
        }
        return array_values(array_unique($keys));
    }

    /**
     * Canonical primary CSO identity key.
     */
    public static function normalizeCsoIdentityKey(?string $nik, ?string $name, ?int $fallbackId = null): string
    {
        return self::getCsoIdentityKeys($nik, $name, $fallbackId)[0];
    }

    /**
     * Check whether a candidate assessment matches any sub-category in a checklist.
     */
    public static function matchesSubCategoryList($asm, array $subCategoryChecklist): bool
    {
        if (empty($subCategoryChecklist)) {
            return true;
        }
        $subName = self::resolveSubCategoryName($asm);
        $strippedSub = trim((string)preg_replace('/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]\s*/i', '', $subName));
        $compactSub = preg_replace('/[\s\-_]+/', '', $strippedSub);
        $placeholderSubs = [
            '', '-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA',
            'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)',
            'LIVECHAT', 'LIVE CHAT', 'SOCMED INTERACTION', 'BELUM TERKLASIFIKASI (ICRM)',
        ];
        $normSubCheck = strtoupper(preg_replace('/\s+/', ' ', $subName));
        $isPlaceholderSub = in_array($normSubCheck, $placeholderSubs, true);
        $summary = strtoupper(trim((string)($asm->summary ?? ($asm->notes ?? ''))));
        $hashtag = strtoupper(trim((string)($asm->hashtag ?? '')));
        $haystack = $isPlaceholderSub ? "{$subName} {$summary} {$hashtag}" : $subName;

        foreach ($subCategoryChecklist as $item) {
            $needle = strtoupper(trim((string)$item));
            if ($needle === '') continue;

            if (str_contains($needle, '::')) {
                [, $needle] = explode('::', $needle, 2);
                $needle = trim($needle);
            }

            // Hanya kupas prefix kategori jika memakai pemisah eksplisit ("KELUHAN - ..." / "INFORMASI: ..."),
            // jangan memotong nama sub-kategori resmi seperti "PERMOHONAN DOWNGRADE" / "PERMOHONAN UBAH DATA".
            $stripped = preg_replace('/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]\s*/i', '', $needle);
            $stripped = trim((string)$stripped);
            if ($stripped === '') $stripped = $needle;
            $compactNeedle = preg_replace('/[\s\-_]+/', '', $stripped);

            if ($subName === $needle || ($strippedSub !== '' && $strippedSub === $stripped)) {
                return true;
            }
            if ($compactNeedle !== '' && strlen($compactNeedle) >= 5 && $compactSub !== '' && ($compactSub === $compactNeedle || str_contains($compactSub, $compactNeedle))) {
                return true;
            }
            if (str_contains($subName, $needle) || ($stripped !== '' && str_contains($subName, $stripped))) {
                return true;
            }
            if ($isPlaceholderSub && $stripped !== '' && strlen($stripped) >= 4 && str_contains($haystack, $stripped)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Helper to resolve standardized category name from raw assessment
     */
    public static function resolveCategoryName($asm): string
    {
        $catName = strtoupper(trim((string)($asm->category?->name ?? ($asm->category_name ?? ''))));
        $subCatName = strtoupper(trim((string)($asm->subCategory?->name ?? ($asm->sub_category_name ?? ''))));

        $explicitCat = null;
        if (!empty($catName) && !in_array($catName, ['ALL', 'LAINNYA', 'OTHER', 'GENERAL', 'UMUM', '-'])) {
            if (str_contains($catName, 'GANGGUAN') || str_contains($catName, 'GGN') || str_contains($catName, 'INCIDENT') || str_contains($catName, 'TROUBLE')) {
                $explicitCat = 'GANGGUAN';
            } elseif (str_contains($catName, 'KELUHAN') || str_contains($catName, 'KOMPLAIN') || str_contains($catName, 'COMPLAINT') || str_contains($catName, 'KLH')) {
                $explicitCat = 'KELUHAN';
            } elseif (str_contains($catName, 'PERMOHONAN') || str_contains($catName, 'REQUEST') || str_contains($catName, 'PASANG') || str_contains($catName, 'MUTASI')) {
                $explicitCat = 'PERMOHONAN';
            } elseif (str_contains($catName, 'INFORMASI') || str_contains($catName, 'INFO') || str_contains($catName, 'BILLING') || str_contains($catName, 'TAGIHAN')) {
                $explicitCat = 'INFORMASI';
            }
        }

        // 0. Patokan UTAMA = Kategori eksplisit dari row iCRM (namaKelompok: GANGGUAN / KELUHAN / PERMOHONAN / INFORMASI)
        // Subkategori yang sama lintas kategori (mis. PEMASANGAN, BILLING, DEAKTIVASI, ISOLIR, UPGRADE, DOWNGRADE, REBOOT BY ACS)
        // tidak boleh menimpa kategori baku yang sudah tertera pada row iCRM.
        if ($explicitCat !== null) {
            return $explicitCat;
        }

        // 0b. Jika kategori kosong/umum, hormati prefix eksplisit di sub-kategori jika ada (mis. "INFORMASI - UBAH DATA", "KELUHAN - BILLING")
        if (!empty($subCatName) && preg_match('/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]\s*/i', $subCatName, $pm)) {
            return strtoupper($pm[1]);
        }

        // 1. Cek Subkategori yang spesifik terlebih dahulu
        if (!empty($subCatName)) {
            $isPureOutageSubCat = str_contains($subCatName, 'GANGGUAN') || str_contains($subCatName, 'GGN') || str_contains($subCatName, 'LOS')
                || str_contains($subCatName, 'RUSAK') || (!str_contains($subCatName, 'DOWNGRADE') && str_contains($subCatName, 'DOWN')) || str_contains($subCatName, 'PUTUS')
                || str_contains($subCatName, 'NO INTERNET') || str_contains($subCatName, 'RED BLINK') || str_contains($subCatName, 'LINK LOSS')
                || str_contains($subCatName, 'PON LOSS') || str_contains($subCatName, 'INTERMITTEN')
                || str_contains($subCatName, 'ONT PROBLEM') || str_contains($subCatName, 'ONT OFFLINE') || str_contains($subCatName, 'ONT RUSAK') || str_contains($subCatName, 'ONT MATI')
                || str_contains($subCatName, 'MATI TOTAL') || str_contains($subCatName, 'LAMBAT') || str_contains($subCatName, 'SLOW')
                || str_contains($subCatName, 'NO ACCESS') || str_contains($subCatName, 'TV PROBLEM')
                || str_contains($subCatName, 'KENDALA JARINGAN') || str_contains($subCatName, 'KENDALA KONEKSI')
                || str_contains($subCatName, 'KENDALA WIFI') || str_contains($subCatName, 'KENDALA INTERNET');

            // Hormati kategori induk KELUHAN untuk seluruh sub-kategori KELUHAN (termasuk PERMOHONAN RELOKASI,
            // SETTING ONT, PERANGKAT PELANGGAN, PENGECEKAN NORMAL, ICON PLAY, KENDALA PELANGGAN, PEMELIHARAAN,
            // PEMAKAIAN TIDAK WAJAR, SUSPECT RESELLING, ISOLIR, TIDAK BISA AKSES WEB, CABLE PROBLEM).
            if ($explicitCat === 'KELUHAN') {
                if ($isPureOutageSubCat) {
                    return 'GANGGUAN';
                }
                return 'KELUHAN';
            }

            // Prioritas Subkategori: GANGGUAN (termasuk internet lambat/slow, kendala jaringan/wifi/koneksi)
            if ($isPureOutageSubCat || str_contains($subCatName, 'CABLE PROBLEM') || str_contains($subCatName, 'AKSES WEB')) {
                return 'GANGGUAN';
            }

            // Prioritas Subkategori: PERMOHONAN
            // Catatan: Jika kategori sudah eksplisit INFORMASI, item seperti UBAH DATA / UPGRADE / DOWNGRADE / DEAKTIVASI
            // tetap dipertahankan sebagai INFORMASI (sesuai checklist Wajib Info & master sub-kategori INFORMASI).
            $isUnambiguousPermohonan = str_contains($subCatName, 'PERMOHONAN') || str_contains($subCatName, 'PASANG')
                || str_contains($subCatName, 'PSB') || str_contains($subCatName, 'MUTASI') || str_contains($subCatName, 'RELOKASI')
                || str_contains($subCatName, 'PENDAFTARAN');
            $isSharedInfoOrPermohonan = str_contains($subCatName, 'DEAKTIVASI') || str_contains($subCatName, 'UPGRADE')
                || str_contains($subCatName, 'DOWNGRADE') || str_contains($subCatName, 'UBAH DATA')
                || str_contains($subCatName, 'AKTIVASI') || str_contains($subCatName, 'REGISTRASI');

            if ($isUnambiguousPermohonan || ($isSharedInfoOrPermohonan && $explicitCat !== 'INFORMASI' && $explicitCat !== 'KELUHAN')) {
                return 'PERMOHONAN';
            }

            // Prioritas Subkategori: KELUHAN (komplain non-teknis, SLA penagihan/handling, isolir, refund, petugas, kendala fitur aplikasi)
            if (str_contains($subCatName, 'KELUHAN') || str_contains($subCatName, 'KOMPLAIN') || str_contains($subCatName, 'SLA')
                || str_contains($subCatName, 'ISOLIR') || str_contains($subCatName, 'UNISOLIR')
                || (str_contains($subCatName, 'REFUND') && $explicitCat !== 'INFORMASI') || str_contains($subCatName, 'RESTITUSI')
                || str_contains($subCatName, 'PENGADUAN') || str_contains($subCatName, 'PETUGAS') || str_contains($subCatName, 'PEMASANGAN')
                || str_contains($subCatName, 'KENDALA FITUR') || str_contains($subCatName, 'KENDALA FUNCTION')
                || str_contains($subCatName, 'KENDALA LOG') || str_contains($subCatName, 'KENDALA MENGHUBUNGKAN')
                || str_contains($subCatName, 'PENGECEKAN NORMAL') || str_contains($subCatName, 'KENDALA PELANGGAN')
                || str_contains($subCatName, 'PEMELIHARAAN') || str_contains($subCatName, 'PEMAKAIAN TIDAK WAJAR')
                || str_contains($subCatName, 'SUSPECT RESELLING') || str_contains($subCatName, 'ICON PLAY')
                || ($explicitCat !== 'INFORMASI' && (str_contains($subCatName, 'SETTING ONT') || str_contains($subCatName, 'PERANGKAT PELANGGAN')))) {
                return 'KELUHAN';
            }
        }

        // 2. Nama Kategori Baku
        if ($explicitCat !== null) {
            return $explicitCat;
        }

        // 3. Fallback Subkategori untuk INFORMASI
        if (!empty($subCatName)) {
            if (str_contains($subCatName, 'INFORMASI') || str_contains($subCatName, 'INFO') || str_contains($subCatName, 'TAGIHAN')
                || str_contains($subCatName, 'BILLING') || str_contains($subCatName, 'BIAYA') || str_contains($subCatName, 'CARA BAYAR')
                || str_contains($subCatName, 'PRODUK') || str_contains($subCatName, 'ADMINISTRASI') || str_contains($subCatName, 'COVERAGE')) {
                return 'INFORMASI';
            }
        }

        // 3. Fallback: Summary / Notes / Hashtag
        $summary = strtoupper(trim((string)($asm->summary ?? ($asm->notes ?? ($asm->issue_description ?? '')))));
        $hashtag = strtoupper(trim((string)($asm->hashtag ?? '')));
        $combined = "{$summary} {$hashtag}";

        if (str_contains($combined, 'GANGGUAN') || str_contains($combined, 'GGN') || str_contains($combined, 'TROUBLE')
            || str_contains($combined, 'INCIDENT') || str_contains($combined, 'RUSAK') || str_contains($combined, 'DOWN')
            || str_contains($combined, 'LOS') || str_contains($combined, 'LINK LOSS') || str_contains($combined, 'INTERNET DOWN')
            || str_contains($combined, 'INTERNET SLOW') || str_contains($combined, 'LAMBAT') || str_contains($combined, 'SLOW')
            || str_contains($combined, 'INTERMITTEN') || str_contains($combined, 'MATI TOTAL') || str_contains($combined, 'PUTUS')
            || str_contains($combined, 'NO INTERNET') || str_contains($combined, 'RED BLINK') || str_contains($combined, 'PON LOSS')) {
            return 'GANGGUAN';
        }

        if (str_contains($combined, 'INFORMASI') || str_contains($combined, 'BILLING')
            || str_contains($combined, 'TAGIHAN') || str_contains($combined, 'PEMBAYARAN') || str_contains($combined, 'BIAYA')
            || str_contains($combined, 'INVOICE') || str_contains($combined, 'PRODUK') || str_contains($combined, 'ADMINISTRASI')
            || str_contains($combined, 'CARA BAYAR') || str_contains($combined, 'PENJELASAN') || str_contains($combined, 'CEK STATUS')
            || str_contains($combined, 'JADWAL') || str_contains($combined, 'PROMO') || str_contains($combined, 'TANYA')) {
            return 'INFORMASI';
        }

        if (str_contains($combined, 'KELUHAN') || str_contains($combined, 'KOMPLAIN') || str_contains($combined, 'COMPLAINT')
            || str_contains($combined, 'KLH') || str_contains($combined, 'SLA') || str_contains($combined, 'REFUND')
            || str_contains($combined, 'RESTITUSI') || str_contains($combined, 'ISOLIR') || str_contains($combined, 'UNISOLIR')
            || str_contains($combined, 'PENGADUAN') || str_contains($combined, 'KEBERATAN') || str_contains($combined, 'PETUGAS')) {
            return 'KELUHAN';
        }

        if (str_contains($combined, 'PERMOHONAN') || str_contains($combined, 'PASANG') || str_contains($combined, 'PSB')
            || str_contains($combined, 'MUTASI') || str_contains($combined, 'REQUEST') || str_contains($combined, 'REGISTRASI')
            || str_contains($combined, 'RELOKASI') || str_contains($combined, 'UBAH DATA') || str_contains($combined, 'GANTI PAKET')
            || str_contains($combined, 'GANTI PASSWORD') || str_contains($combined, 'GANTI NAMA') || str_contains($combined, 'UPGRADE')
            || str_contains($combined, 'DOWNGRADE') || str_contains($combined, 'AKTIVASI') || str_contains($combined, 'BERLANGGANAN')) {
            return 'PERMOHONAN';
        }

        if (str_contains($combined, 'INFORMASI') || str_contains($combined, 'INFO') || str_contains($combined, 'BILLING')
            || str_contains($combined, 'TAGIHAN') || str_contains($combined, 'PEMBAYARAN') || str_contains($combined, 'BIAYA')
            || str_contains($combined, 'INVOICE') || str_contains($combined, 'PRODUK') || str_contains($combined, 'ADMINISTRASI')
            || str_contains($combined, 'CARA BAYAR') || str_contains($combined, 'PENJELASAN') || str_contains($combined, 'CEK STATUS')
            || str_contains($combined, 'JADWAL') || str_contains($combined, 'PROMO') || str_contains($combined, 'TANYA')) {
            return 'INFORMASI';
        }

        return 'INFORMASI';
    }

    /**
     * Memvalidasi apakah string merupakan nomor tiket iCRM yang sah.
     * Aturan Baku:
     * - Tiket iCRM BUKAN pure numerik (karena 4-8 digit angka murni adalah nomor sesi/transaksi iChat atau Omni).
     * - Tiket iCRM tidak diawali dengan prefix sistem (CA-, TCK-, DIG-, ICHAT_, A14).
     * - Tiket iCRM wajib alfanumerik dan MENGANDUNG MINIMAL 1 HURUF (contoh: R2JCT3NH, R2JX95TL, IN123456, REQ890).
     */
    public static function isValidIcrmTicketId(?string $id): bool
    {
        if (!$id) return false;
        $clean = strtoupper(trim($id));
        if (empty($clean) || $clean === '-' || $clean === 'NULL' || $clean === 'UNDEFINED') return false;

        // Reject pure numeric strings (pure numbers are iChat IDs, interaction IDs, or customer IDPELs)
        if (preg_match('/^\d+$/', $clean)) {
            return false;
        }

        // Reject common Indonesian/English words like RELOKASI, RESPONSE, REQUEST, RUMAHNYA, etc.
        $wordBlocklist = [
            'RELOKASI', 'RESPONSE', 'RESPONDE', 'REQUEST', 'REQUESTS', 'REGISTER', 'REGISTRASI',
            'RESTART', 'RESTARTS', 'ROUTER', 'ROUTING', 'RESOLVE', 'RESOLVED', 'RESOLVES', 'RESOLUSI',
            'REKOMENDASI', 'REPORT', 'REPORTED', 'REKAP', 'REVIEW', 'REVIEWED', 'RETENTION', 'REKENING',
            'REGIONAL', 'REACTIVE', 'RECOVERY', 'RECEIVED', 'RECEIVER', 'REFERRAL', 'REFUNDED',
            'REJECTED', 'RELEASED', 'REMAINED', 'REMEMBER', 'REMINDER', 'REMOVING', 'REOPENED',
            'REPEATED', 'REPLYING', 'REQUIRED', 'REQUIRES', 'RESOURCE', 'RESTORED', 'RETRIEVE',
            'RESEARCH', 'RESELLER', 'RESERVED', 'RESIDENT', 'RETESTED', 'RETAINED', 'RETURNED',
            'REVERSED', 'REVISION', 'RESCHEDULE', 'RESOLUTION', 'REKONFIRMASI', 'RUMAHNYA',
            'RUSAKNYA', 'RUTINNYA', 'REDUNDAN', 'REPUBLIC', 'REVERSAL', 'ROTATION'
        ];
        if (in_array($clean, $wordBlocklist, true)) {
            return false;
        }

        // Reject system prefixes
        if (
            str_starts_with($clean, 'CA-') ||
            str_starts_with($clean, 'TCK-') ||
            str_starts_with($clean, 'DIG-') ||
            str_starts_with($clean, 'ICHAT_') ||
            str_starts_with($clean, 'A14')
        ) {
            return false;
        }

        // Standard alphanumeric format with length 5-35 containing at least one letter and one digit
        if (preg_match('/^[A-Z0-9_\-]{5,35}$/', $clean) && preg_match('/[A-Z]/', $clean) && preg_match('/[0-9]/', $clean)) {
            return true;
        }

        // Pure-alpha 8-char iCRM ticket code starting with R (e.g. RPHJGAZD, RPHJGCBX, RULWVNEU), excluding prose suffixes
        if (preg_match('/^R[A-Z]{7}$/', $clean) && !preg_match('/(NYA|KAN|LAH|PUN|ING|TION|MENT|ABLE|ENCE|ANCE|NESS|LESS|SHIP|SION)$/', $clean)) {
            return true;
        }

        return false;
    }

    /**
     * Build clean standardized notes string for sampling_assignments preserving Layanan, Ref iCRM, & ticket summary/keterangan.
     */
    public static function buildAssignmentNotes(string $layanan, array $bakuInfo, $asm = null, string $prefix = '', string $extraNote = ''): string
    {
        $parts = ["Layanan: {$layanan}"];
        if (!empty($bakuInfo['icrm_id']) && self::isValidIcrmTicketId($bakuInfo['icrm_id']) && ($bakuInfo['baku_type'] ?? '') !== 'ICRM') {
            $parts[] = "Ref iCRM: {$bakuInfo['icrm_id']}";
        }
        $rawSummary = trim((string)($asm?->summary ?? ''));
        $tid = trim((string)($bakuInfo['canonical_id'] ?? ($asm?->ticket_id ?? '')));
        if ($rawSummary !== '' && strcasecmp($rawSummary, (string)($bakuInfo['icrm_id'] ?? '')) !== 0 && strcasecmp($rawSummary, $tid) !== 0) {
            $cleanSum = trim(preg_replace('/[\r\n\t]+/', ' ', $rawSummary));
            $cleanSum = preg_replace('/^Ref\s+iCRM:\s*[A-Z0-9_\-]+\s*(?:•|\|)\s*/iu', '', $cleanSum);
            $cleanSum = mb_substr(trim((string)$cleanSum), 0, 300);
            if ($cleanSum !== '') {
                $parts[] = "Ket: {$cleanSum}";
            }
        }
        if ($extraNote !== '') {
            $parts[] = $extraNote;
        }
        $body = implode(' • ', $parts);
        return $prefix !== '' ? "{$prefix} • {$body}" : $body;
    }

    /**
     * Helper to classify Digilive sub-sources (ICHAT vs OMNI)
     */
    public static function classifyDigiliveSubSource($asm): string
    {
        $baku = self::resolveBakuTicketInfo($asm);
        if ($baku['baku_type'] === 'OMNI') {
            return 'OMNI';
        }
        return 'ICHAT';
    }

    /**
     * Evaluasi kelayakan tanggal transaksi tiket untuk skema sampling harian.
     * Sesuai aturan: Skema sampling adalah per hari (transaksi tanggal 1 didistribusikan tanggal 2, dst).
     * Tiket yang terpaut lampau (> toleransi hari atau beda periode lampau) otomatis ditolak (invalid).
     *
     * @param \App\Models\CaAssessment|object $asm
     * @param string $targetDateString Format 'Y-m-d'
     * @param string $periodCode Format 'Y-m'
     * @param int $maxPastDays Default 3 hari (toleransi akhir pekan)
     * @return array [bool $isValid, int $daysGap, int|null $dateTier, string $reason]
     */
    public static function evaluateTransactionDateForSampling($asm, string $targetDateString, string $periodCode, int $maxPastDays = 1): array
    {
        $txTimestamp = $asm->transaction_at ?: $asm->measurement_at ?: $asm->created_at;
        if (!$txTimestamp) {
            return [false, null, null, 'Tanggal transaksi tidak ditemukan'];
        }

        try {
            $targetDate = Carbon::parse($targetDateString)->startOfDay();
            $txCarbon = Carbon::parse($txTimestamp)->startOfDay();
            $txPeriod = Carbon::parse($txTimestamp)->format('Y-m');

            // Selisih hari kalender: targetDate - txDate
            // Misal: targetDate 2026-11-02 vs tx 2026-11-01 => $daysGap = 1 (H-1)
            // Misal: targetDate 2026-11-02 vs tx 2026-11-02 => $daysGap = 0 (Intraday / Same-day)
            // Misal: targetDate 2026-11-02 vs tx 2026-11-03 => $daysGap = -1 (Future)
            // Misal: targetDate 2026-11-02 vs tx 2026-10-17 => $daysGap = 16 (Terpaut 16 hari lampau)
            $daysGap = (int)$txCarbon->diffInDays($targetDate, false);

            // 1. Tanggal transaksi sama dengan hari distribusi (intraday) atau di masa depan
            // Rule: Jika tiket bertanggal sama dengan hari sampling atau lebih, otomatis dieliminasi (Wajib H-1 atau sebelumnya).
            if ($daysGap <= 0) {
                if ($daysGap === 0) {
                    return [false, $daysGap, null, "Tanggal transaksi ({$txCarbon->format('Y-m-d')}) bertanggal sama dengan hari sampling ({$targetDateString}) - Wajib H-1 atau sebelumnya (Dieliminasi)"];
                }
                return [false, $daysGap, null, "Tanggal transaksi ({$txCarbon->format('Y-m-d')}) melebihi hari sampling ({$targetDateString}) (Dieliminasi)"];
            }

            // Aturan Baku KETAT H-1 (Strict H-1 Rule):
            // - Hari Senin: toleransi 3 hari (mencakup transaksi Jumat H-3, Sabtu H-2, Minggu H-1)
            // - Hari Biasa (Selasa - Minggu): toleransi KETAT 1 hari (Strict H-1)
            $allowedMaxDays = ($targetDate->dayOfWeek === Carbon::MONDAY) ? 3 : 1;

            if ($daysGap > $allowedMaxDays) {
                return [false, $daysGap, null, "Terpaut lampau {$daysGap} hari (maksimal {$allowedMaxDays} hari untuk skema harian H-1)"];
            }

            // 3. Validasi periode bulan: jika beda bulan dan bukan transisi tgl 1 (H-1)
            if ($txPeriod !== $periodCode && $daysGap > $allowedMaxDays) {
                return [false, $daysGap, null, "Periode transaksi ({$txPeriod}) tidak sesuai dengan periode aktif ({$periodCode})"];
            }

            // 4. Klasifikasi Tier Prioritas Tanggal (Wajib H-1 atau sebelumnya):
            // Tier 1: H-1 (Golden standard)
            // Tier 2: H-2 (Sabtu)
            // Tier 3: H-3 (Jumat)
            $dateTier = match (true) {
                $daysGap === 1 => 1,
                $daysGap === 2 => 2,
                $daysGap === 3 => 3,
                default        => 4,
            };

            return [true, $daysGap, $dateTier, 'Valid'];
        } catch (\Exception $e) {
            return [false, null, null, 'Format tanggal transaksi tidak valid: ' . $e->getMessage()];
        }
    }

    /**
     * Helper to resolve channel string
     */
    public static function resolveChannel($raw): string
    {
        $u = strtoupper(trim((string)$raw));
        if (empty($u)) return 'Inbound';

        // 1. Email Outbound (Specific before generic Email)
        if (str_contains($u, 'EMAIL OUTBOUND') || str_contains($u, 'EMAIL OUTBOND') || str_contains($u, 'EMAIL_OUTBOUND') || str_contains($u, 'EMAIL_OUTBOND') || str_contains($u, 'OUTBOUND REGULER') || str_contains($u, 'OUTBOND REGULER')) {
            return 'Email Outbound';
        }

        // 2. Outbound Call (Specific before generic Inbound / Call)
        if (str_contains($u, 'OUTBOUND CALL') || str_contains($u, 'OUTBOND CALL') || str_contains($u, 'OUTBOUND_CALL') || str_contains($u, 'OUTBOND_CALL') || $u === 'OUTBOUND' || $u === 'OUTBOND' || $u === 'OBC') {
            return 'Outbound Call';
        }

        // 3. Socmed (Specific before generic Chat - handles WhatsApp, Instagram, Google Play, Social Media, Twitter, Facebook, Coster)
        if (str_contains($u, 'SOCMED') || str_contains($u, 'SOSMED') || str_contains($u, 'SOCIAL') || str_contains($u, 'INSTAGRAM') || str_contains($u, 'WHATSAPP') || str_contains($u, 'WA') || str_contains($u, 'COSTER') || str_contains($u, 'GOOGLE PLAY') || str_contains($u, 'PLAYSTORE') || str_contains($u, 'PLAY STORE') || str_contains($u, 'TWITTER') || str_contains($u, 'FACEBOOK') || str_contains($u, 'FB') || str_contains($u, 'TIKTOK')) {
            return 'Socmed';
        }

        // 4. Back Office (Specific before generic)
        if (str_contains($u, 'BACK OFFICE') || str_contains($u, 'BACKOFFICE') || str_contains($u, 'ESKALASI') || str_contains($u, 'KETEPATAN ESKALASI BO') || str_contains($u, 'INTERNAL') || str_contains($u, 'SALES') || $u === 'BO' || str_ends_with($u, ' BO') || str_starts_with($u, 'BO ') || str_contains($u, 'SBU')) {
            return 'Back Office';
        }

        // 5. Digilive (Live Chat, Digilive, Webhook, Portal, Botika, My Icon+, PLN Mobile, Ngaoss, ichat, Chatbot)
        if (str_contains($u, 'DIGILIVE') || str_contains($u, 'LIVE CHAT') || str_contains($u, 'LIVECHAT') || str_contains($u, 'CHATBOT') || str_contains($u, 'BOTIKA') || str_contains($u, 'WEBHOOK') || str_contains($u, 'PORTAL') || str_contains($u, 'MY ICON') || str_contains($u, 'MYICON') || str_contains($u, 'PLN') || str_contains($u, 'NGAOSS') || str_contains($u, 'ICHAT') || str_contains($u, 'CHAT')) {
            return 'Digilive';
        }

        // 6. Email (Email Inbound)
        if (str_contains($u, 'EMAIL') || str_contains($u, 'MAIL')) {
            return 'Email';
        }

        // 7. Inbound Call (Voice, Phone, Retail)
        if ($u === 'PHONE' || str_contains($u, 'INBOUND') || str_contains($u, 'INBOND') || str_contains($u, 'VOICE') || str_contains($u, 'CALL') || str_contains($u, 'RETAIL')) {
            return 'Inbound';
        }

        return 'Inbound';
    }

    /**
     * Helper to resolve standardized Layanan from raw assessment (7 Layanan Baku)
     * 1. INBOUND : Inbound Call / Voice / Phone
     * 2. EMAIL : Email (Inbound Email)
     * 3. DIGI DM : Digilive DM (Omni / Live Chat non-iChat)
     * 4. SOSMED : Social Media (Instagram, FB, Twitter, TikTok, Coster, Google Play)
     * 5. MYICON : MyIcon+ (Digilive iChat)
     * 6. OUTBOND : Outbound Call / Email Outbound
     * 7. BACK OFFICE : Back Office / Eskalasi BO
     */
    public static function resolveLayanan($asm, ?array $nakerCaches = null): string
    {
        if (!empty($asm->validated_layanan)) {
            return $asm->validated_layanan;
        }

        $valChan = $asm->validated_channel ?? null;
        if ($valChan === 'Email Outbound' || $valChan === 'Outbound Call') {
            return 'OUTBOND';
        }
        if ($valChan === 'Email') {
            return 'EMAIL';
        }
        if ($valChan === 'Inbound') {
            return 'INBOUND';
        }
        if ($valChan === 'Socmed') {
            return 'SOSMED';
        }
        if ($valChan === 'Back Office') {
            return 'BACK OFFICE';
        }

        $rawChannel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));
        $u = strtoupper(trim((string)(($asm->source_layanan ?? '') . ' ' . ($asm->source_ca ?? '') . ' ' . ($asm->source_file ?? '') . ' ' . ($asm->hashtag ?? ''))));

        // 1. Back Office (Eskalasi BO / Kategori Internal iCRM / Penugasan Master NAKER)
        $catName = strtoupper(trim((string)($asm->category?->name ?? ($asm->category_name ?? ''))));
        if ($rawChannel === 'Back Office' 
            || str_contains($catName, 'INTERNAL')
            || str_contains($u, 'BACK OFFICE') 
            || str_contains($u, 'BACKOFFICE') 
            || str_contains($u, 'ESKALASI') 
            || str_contains($u, 'KETEPATAN ESKALASI BO')
            || str_contains($u, 'INTERNAL')) {
            return 'BACK OFFICE';
        }

        if ($nakerCaches) {
            $rawName = (string)($asm->agent_name ?? ($asm->agent?->name ?? ''));
            $nik = (string)($asm->employee_id ?? ($asm->agent?->nik ?? ''));
            $cso = NakerVerificationService::classifyCso($rawName, $nik, $nakerCaches);
            if (!empty($cso['employee'])) {
                $asn = $nakerCaches['assignments']->get($cso['employee']->id) ?? null;
                $boSvcCode = strtoupper((string)($asn->service?->code ?? ''));
                if ($asn && ($boSvcCode === 'BACK_OFFICE'
                    || ($boSvcCode === '' && $asn->service_id == 7)
                    || str_contains(strtoupper($asn->service?->code ?? ''), 'BACK_OFFICE')
                    || str_contains(strtoupper($asn->service?->name ?? ''), 'BACK OFFICE')
                    || str_contains(strtoupper($asn->sub_service ?? ''), 'BACK OFFICE'))) {
                    return 'BACK OFFICE';
                }
            }
        }

        // 2. Outbound eksplisit pada tiket (Call or Email Outbound)
        if ($rawChannel === 'Outbound Call' || $rawChannel === 'Email Outbound' || str_contains($u, 'OUTBOUND CALL') || str_contains($u, 'OUTBOND CALL') || str_contains($u, 'EMAIL OUTBOUND') || str_contains($u, 'EMAIL OUTBOND') || str_contains($u, 'OBC')) {
            return 'OUTBOND';
        }

        // 3. Email incoming (Presisi Validasi Master NAKER: Email Outbound vs Email Inbound)
        if ($rawChannel === 'Email' || str_contains($u, 'EMAIL') || str_contains($u, 'MAIL')) {
            if ($nakerCaches) {
                $rawName = (string)($asm->agent_name ?? ($asm->agent?->name ?? ''));
                $nik = (string)($asm->employee_id ?? ($asm->agent?->nik ?? ''));
                $cso = NakerVerificationService::classifyCso($rawName, $nik, $nakerCaches);
                if (!empty($cso['employee'])) {
                    $asn = $nakerCaches['assignments']->get($cso['employee']->id) ?? null;
                    $emSvcCode = strtoupper((string)($asn->service?->code ?? ''));
                    if ($asn && (($emSvcCode === '' && $asn->service_id == 5) || str_contains($emSvcCode, 'OUTBOUND') || str_contains(strtoupper($asn->service?->name ?? ''), 'OUTBOUND'))) {
                        return 'OUTBOND';
                    }
                }
            }
            return 'EMAIL';
        }

        // 4. Inbound / Phone incoming (Presisi Validasi Master NAKER: Outbound Call vs Inbound Call)
        if ($rawChannel === 'Inbound' || str_contains($u, 'INBOUND') || str_contains($u, 'INBOND') || str_contains($u, 'VOICE') || str_contains($u, 'PHONE') || str_contains($u, 'CALL')) {
            if ($nakerCaches) {
                $rawName = (string)($asm->agent_name ?? ($asm->agent?->name ?? ''));
                $nik = (string)($asm->employee_id ?? ($asm->agent?->nik ?? ''));
                $cso = NakerVerificationService::classifyCso($rawName, $nik, $nakerCaches);
                if (!empty($cso['employee'])) {
                    $asn = $nakerCaches['assignments']->get($cso['employee']->id) ?? null;
                    $inbSvcCode = strtoupper((string)($asn->service?->code ?? ''));
                    if ($asn && (($inbSvcCode === '' && $asn->service_id == 6) || str_contains($inbSvcCode, 'OUTBOUND') || str_contains(strtoupper($asn->service?->name ?? ''), 'OUTBOUND') || str_contains(strtoupper($asn->sub_service ?? ''), 'OUTBOUND'))) {
                        return 'OUTBOND';
                    }
                }
            }
            return 'INBOUND';
        }

        // 5. Socmed (Social Media Comments & DM)
        if ($rawChannel === 'Socmed' || str_contains($u, 'SOCMED') || str_contains($u, 'SOSMED') || str_contains($u, 'SOCIAL') || str_contains($u, 'INSTAGRAM')) {
            return 'SOSMED';
        }

        // 6. Digilive: MyIcon vs Digi DM (Omni)
        if ($rawChannel === 'Digilive' || str_contains($u, 'DIGILIVE') || str_contains($u, 'MYICON') || str_contains($u, 'ICHAT') || str_contains($u, 'OMNI')) {
            $baku = self::resolveBakuTicketInfo($asm);
            if ($baku['baku_type'] === 'ICHAT' || str_contains($u, 'MYICON') || str_contains($u, 'ICHAT')) {
                return 'MYICON';
            }
            return 'DIGI DM';
        }

        return 'INBOUND';
    }

    /**
     * Validasi kesesuaian data tiket terhadap Data Master NAKER (datamasternaker)
     * Aturan:
     * 1. Agen pada tiket harus terverifikasi sebagai Human CSO di Data Master NAKER.
     * 2. Agen bukan merupakan peran non-operasional (TL, Trainer, QA, Supervisor, Pendukung Operasional, dsb).
     * 3. Layanan tiket (source_layanan / source_ca) HARUS SESUAI dan SELARAS dengan Layanan Penugasan
     *    agen di Master NAKER secara presisi:
     *    - Email Inbound vs Email Outbound: Di iCRM incoming berlabel 'Email'. Jika agen di Master NAKER
     *      bertugas di EMAIL_OUTBOUND -> diakui sebagai Email Outbound (OUTBOND). Jika EMAIL_INBOUND/Email -> Email Inbound (EMAIL).
     *    - Inbound Call vs Outbound Call: Di iCRM incoming berlabel 'Phone'/'Inbound'. Jika agen di Master NAKER
     *      bertugas di OUTBOUND_CALL -> diakui sebagai Outbound Call (OUTBOND). Jika INBOUND -> Inbound Call (INBOUND).
     * 
     * @return array [bool $isValid, int|null $serviceId, string|null $channelName, int|null $employeeId, string $reason, string|null $validatedLayanan]
     */
    public static function validateCandidateAgainstMasterNaker($cand, ?array $nakerCaches = null): array
    {
        $caches = $nakerCaches ?? NakerVerificationService::loadNakerCaches();

        $rawName = (string)($cand->agent_name ?? ($cand->agent?->name ?? ''));
        $nik = (string)($cand->employee_id ?? ($cand->agent?->nik ?? ''));
        $rawUpper = strtoupper(trim((string)$rawName));

        // 1. Eliminasi Mutlak Agen Jakarta / Non-Semarang (CSO.01, OB.01, BO.01, .01, JKT, dsb.)
        // DigiQA adalah sistem kendali mutu khusus Site Semarang (CSO.02). Agen Jakarta TIDAK BOLEH disampling.
        $isExplicitJakarta = preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA)/i', $rawUpper);
        if ($isExplicitJakarta) {
            return [false, null, null, null, "Agen '{$rawName}' terdeteksi berkode Jakarta (CSO.01 / .01). DigiQA khusus untuk agen Semarang (CSO.02).", null];
        }

        if (NakerVerificationService::isNonSemarangSiteId((int)($cand->site_id ?? 0))) {
            return [false, null, null, null, "Tiket tercatat berasal dari Site non-Semarang (site_id: {$cand->site_id}). DigiQA khusus Site Semarang (CSO.02).", null];
        }

        $cso = NakerVerificationService::classifyCso($rawName, $nik, $caches);
        if ($cso['classification'] !== NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER || !$cso['is_naker_verified']) {
            return [false, null, null, null, "Agen '{$rawName}' tidak terverifikasi di Master NAKER (Non-Human CSO / Bot)", null];
        }

        $emp = $cso['employee'] ?? null;
        if (!$emp) {
            return [false, null, null, null, "Data employee '{$rawName}' tidak ditemukan di Master NAKER", null];
        }

        $asn = $caches['assignments']->get($emp->id) ?? null;
        if (!$asn || !$asn->service_id) {
            return [false, null, null, null, "Employee '{$emp->name}' belum memiliki penugasan layanan aktif di Master NAKER", null];
        }

        // VALIDASI SITE SEMARANG (CSO.02 / Site SMG dinamis) UNTUK SEMUA LAYANAN:
        // Agen wajib berasal dari Site Semarang (kode CSO.02 / OB.02 / BO.02 / SMG).
        $siteInfo = NakerVerificationService::detectSite($rawUpper, $emp, $caches);
        $empSiteId = (int)($asn->site_id ?? 0);
        $smgSiteId = (int)($caches['smg_site_id'] ?? (NakerVerificationService::getSemarangSiteId() ?? 0));
        $isInvalidEmpSite = ($empSiteId > 0 && $smgSiteId > 0)
            ? ($empSiteId !== $smgSiteId)
            : ($empSiteId !== 0 && $empSiteId !== 1);
        if (!$siteInfo['is_semarang'] || $isInvalidEmpSite) {
            return [
                false,
                null,
                null,
                null,
                "Agen '{$emp->name}' bukan agen SMG Semarang (Terdeteksi Site: " . ($siteInfo['site_name'] ?? 'Non-SMG') . " / CSO.01). Wajib CSO.02 Semarang.",
                null
            ];
        }

        // Batasi hanya untuk CSO operasional (berbasis kode layanan DB / bukan TL, Trainer, QA, SPV, Koordinator, Support).
        $agentMasterServiceCode = strtoupper(trim((string)($asn->service?->code ?? '')));
        $agentMasterServiceName = strtoupper(trim((string)($asn->service?->name ?? '')));
        $operationalServiceCodes = ['INBOUND', 'DIGILIVE', 'SOCMED', 'EMAIL', 'EMAIL_INBOUND', 'EMAIL_OUTBOUND', 'OUTBOUND_CALL', 'BACK_OFFICE'];
        $nonOperationalServiceCodes = ['SUPERVISOR', 'QUALITY_ASSURANCE', 'TEAM_LEADER', 'TRAINER', 'KOORDINATOR_QA', 'NON_CSO_SUPPORT'];
        $isOperationalRole = in_array($agentMasterServiceCode, $operationalServiceCodes, true)
            || ($agentMasterServiceCode === '' && !preg_match('/(SUPERVISOR|QUALITY|TEAM LEADER|TRAINER|KOORDINATOR|PENDUKUNG)/i', $agentMasterServiceName) && (int)$asn->service_id <= 7);
        if (!$isOperationalRole || in_array($agentMasterServiceCode, $nonOperationalServiceCodes, true)) {
            $srvName = $asn->service?->name ?? "ID {$asn->service_id}";
            return [false, null, null, null, "Employee '{$emp->name}' bukan CSO operasional ({$srvName})", null];
        }

        $subServiceUpper = strtoupper(trim((string)$asn->sub_service));
        if (str_contains($subServiceUpper, 'NON CSO') || str_contains($subServiceUpper, 'TRAINER') || str_contains($subServiceUpper, 'LEADER')) {
            return [false, null, null, null, "Employee '{$emp->name}' berstatus non-CSO ({$asn->sub_service})", null];
        }

        // Resolusi kanal resmi Master NAKER
        $agentMasterChannel = self::resolveChannel($asn->service?->name ?: $asn->sub_service);
        $agentServiceId = (int)$asn->service_id;
        $resolveSvcId = function (string $code, int $legacyId) use ($caches, $asn): int {
            if (!empty($caches['services_by_code'][$code])) {
                return (int)$caches['services_by_code'][$code];
            }
            return (int)($asn->service_id ?: $legacyId);
        };

        // Resolusi kanal pada tiket transaksi mentah
        $ticketRaw = (string)($cand->source_layanan ?: ($cand->source_ca ?: ''));
        $ticketUpper = strtoupper(trim($ticketRaw));
        $ticketChannel = self::resolveChannel($ticketRaw);
        $validatedLayanan = null;

        // ---------------------------------------------------------------------
        // 1. ATURAN BAKU EMAIL: Inbound Email vs Email Outbound
        // ---------------------------------------------------------------------
        $isEmailTicket = ($ticketChannel === 'Email' || str_contains($ticketUpper, 'EMAIL') || str_contains($ticketUpper, 'MAIL'));
        $isAgentEmail = ($agentMasterServiceCode === 'EMAIL_INBOUND'
            || $agentMasterServiceCode === 'EMAIL_OUTBOUND'
            || $agentMasterServiceCode === 'EMAIL'
            || str_contains($agentMasterServiceName, 'EMAIL')
            || str_contains($subServiceUpper, 'EMAIL')
            || str_contains($agentMasterChannel, 'Email')
            || ($agentMasterServiceCode === '' && ($agentServiceId === 4 || $agentServiceId === 5)));

        if ($isEmailTicket) {
            if ($isAgentEmail) {
                $ticketChannel = 'Email';
                $agentMasterChannel = 'Email';
                $agentServiceId = $resolveSvcId('EMAIL_INBOUND', 4);
                $validatedLayanan = 'EMAIL';
            } else {
                return [
                    false,
                    null,
                    null,
                    null,
                    "Tiket Email di-handling oleh agen '{$emp->name}' yang di Master NAKER bertugas pada '{$agentMasterChannel}' (Bukan CSO Email)",
                    null
                ];
            }
        }

        // ---------------------------------------------------------------------
        // 2. ATURAN BAKU BACK OFFICE: Kategori Internal iCRM & CSO Back Office
        // ---------------------------------------------------------------------
        $ticketCategory = strtoupper(trim((string)($cand->category?->name ?? ($cand->category_name ?? ''))));
        $isAgentBackOffice = ($agentMasterServiceCode === 'BACK_OFFICE'
            || str_contains($agentMasterServiceName, 'BACK OFFICE')
            || str_contains($agentMasterServiceName, 'BACKOFFICE')
            || str_contains($subServiceUpper, 'BACK OFFICE')
            || str_contains($subServiceUpper, 'BACKOFFICE')
            || ($agentMasterChannel === 'Back Office')
            || ($agentMasterServiceCode === '' && $agentServiceId === 7));

        $isInternalTicket = ($ticketChannel === 'Back Office'
            || str_contains($ticketCategory, 'INTERNAL')
            || str_contains($ticketUpper, 'INTERNAL')
            || str_contains($ticketUpper, 'BACK OFFICE')
            || str_contains($ticketUpper, 'BACKOFFICE')
            || str_contains($ticketUpper, 'ESKALASI')
            || str_contains($ticketUpper, 'KETEPATAN ESKALASI BO'));

        if ($isAgentBackOffice) {
            // Validasi Ketat BO 02: Wajib Agent SMG Semarang. Kode Jakarta (.01 / JKT) ditolak.
            $rawUpperCheck = strtoupper((string)($cand->agent_name ?? $rawName));
            $isExplicitNonSmg = preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA)/i', $rawUpperCheck);

            if ($isExplicitNonSmg || !$siteInfo['is_semarang'] || $isInvalidEmpSite) {
                return [
                    false,
                    null,
                    null,
                    null,
                    "Tiket Back Office di-handling oleh agen '{$emp->name}' bukan dari agent SMG Semarang (Wajib BO 02)",
                    null
                ];
            }

            $ticketChannel = 'Back Office';
            $agentMasterChannel = 'Back Office';
            $agentServiceId = $resolveSvcId('BACK_OFFICE', 7);
            $validatedLayanan = 'BACK OFFICE';
        } elseif ($isInternalTicket && !$isEmailTicket) {
            return [
                false,
                null,
                null,
                null,
                "Tiket Kategori Internal/Back Office di-handling oleh agen '{$emp->name}' yang di Master NAKER bertugas pada '{$agentMasterChannel}' (Bukan CSO Back Office)",
                null
            ];
        }

        // ---------------------------------------------------------------------
        // 3. ATURAN BAKU PHONE / TELEPON: Inbound Call vs Outbound Call
        // ---------------------------------------------------------------------
        $isPhoneTicket = ($ticketChannel === 'Inbound' || str_contains($ticketUpper, 'INBOUND') || str_contains($ticketUpper, 'PHONE') || str_contains($ticketUpper, 'VOICE') || str_contains($ticketUpper, 'CALL'));
        $isAgentOutboundCall = ($agentMasterServiceCode === 'OUTBOUND_CALL'
            || str_contains($agentMasterServiceName, 'OUTBOUND CALL')
            || str_contains($agentMasterServiceName, 'OUTBOND CALL')
            || str_contains($subServiceUpper, 'OUTBOUND CALL')
            || str_contains($subServiceUpper, 'OUTBOND CALL')
            || ($agentMasterChannel === 'Outbound Call')
            || ($agentMasterServiceCode === '' && $agentServiceId === 6));

        $isAgentInboundCall = ($agentMasterServiceCode === 'INBOUND'
            || (str_contains($agentMasterServiceName, 'INBOUND') && !str_contains($agentMasterServiceName, 'EMAIL'))
            || ($agentMasterChannel === 'Inbound')
            || ($agentMasterServiceCode === '' && $agentServiceId === 1));

        if ($isPhoneTicket && !$isEmailTicket && !$isAgentBackOffice) {
            if ($isAgentOutboundCall) {
                $ticketChannel = 'Outbound Call';
                $agentMasterChannel = 'Outbound Call';
                $agentServiceId = $resolveSvcId('OUTBOUND_CALL', 6);
                $validatedLayanan = 'OUTBOND';
            } elseif ($isAgentInboundCall) {
                $ticketChannel = 'Inbound';
                $agentMasterChannel = 'Inbound';
                $agentServiceId = $resolveSvcId('INBOUND', 1);
                $validatedLayanan = 'INBOUND';
            } else {
                return [
                    false,
                    null,
                    null,
                    null,
                    "Tiket Telepon/Inbound di-handling oleh agen '{$emp->name}' yang di Master NAKER bertugas pada '{$agentMasterChannel}' (Bukan CSO Telepon/Voice)",
                    null
                ];
            }
        }

        // ---------------------------------------------------------------------
        // 4. ATURAN DIGILIVE & SOCMED: iChat (MyIcon+) vs Omni (Livechat / DM / Socmed)
        // ---------------------------------------------------------------------
        $isIchat = !empty($cand->ichat_ticket_id)
                || str_contains(strtolower((string)($cand->source_file ?? '')), 'conversation')
                || str_contains(strtolower((string)($cand->source_file ?? '')), 'ichat')
                || str_contains(strtoupper((string)($cand->hashtag ?? '')), '#ICHAT');
        if ($isIchat && !$validatedLayanan) {
            $ticketChannel = 'Digilive';
            $agentMasterChannel = 'Digilive';
            $agentServiceId = $resolveSvcId('DIGILIVE', 2);
            $validatedLayanan = 'MYICON';
        }

        // Rule Eliminasi: Tiket Omni dengan sub layanan WhatsApp / Whats Up tidak disampling karena diarahkan ke iChat
        if (self::isOmniWhatsAppTicket($cand, $caches)) {
            return [
                false,
                null,
                null,
                null,
                "Tiket Omni sub-layanan WhatsApp/Whats Up dieliminasi (layanan WhatsApp telah dialihkan ke iChat MyIcon+)",
                null
            ];
        }

        $isOmniOrSocmed = str_contains(strtolower((string)($cand->source_file ?? '')), 'summary')
                       || str_contains(strtolower((string)($cand->source_file ?? '')), 'omni')
                       || str_contains(strtoupper((string)($cand->hashtag ?? '')), '#OMNI')
                       || $ticketChannel === 'Socmed' || $ticketChannel === 'Digilive';

        if ($isOmniOrSocmed && !$validatedLayanan) {
            if ($agentMasterChannel === 'Digilive') {
                $ticketChannel = 'Digilive';
                $agentServiceId = $resolveSvcId('DIGILIVE', 2);
                $validatedLayanan = 'DIGI DM';
            } elseif ($agentMasterChannel === 'Socmed' || $agentMasterChannel === 'Sosmed') {
                $ticketChannel = 'Socmed';
                $agentServiceId = $resolveSvcId('SOCMED', 3);
                $validatedLayanan = 'SOSMED';
            }
        }

        // ---------------------------------------------------------------------
        // 5. ATURAN SOCMED & BACK OFFICE
        // ---------------------------------------------------------------------
        if ($ticketChannel === 'Socmed' && ($agentMasterChannel === 'Socmed' || $agentMasterChannel === 'Sosmed')) {
            $validatedLayanan = 'SOSMED';
        }
        if ($ticketChannel === 'Back Office' && $agentMasterChannel === 'Back Office') {
            $validatedLayanan = 'BACK OFFICE';
        }

        // Fallback Layanan resolution if not yet resolved
        if (!$validatedLayanan) {
            if ($ticketChannel === 'Email Outbound' || $ticketChannel === 'Outbound Call') {
                $validatedLayanan = 'OUTBOND';
            } elseif ($ticketChannel === 'Email') {
                $validatedLayanan = 'EMAIL';
            } elseif ($ticketChannel === 'Digilive') {
                $validatedLayanan = $isIchat ? 'MYICON' : 'DIGI DM';
            } elseif ($ticketChannel === 'Socmed') {
                $validatedLayanan = 'SOSMED';
            } elseif ($ticketChannel === 'Back Office') {
                $validatedLayanan = 'BACK OFFICE';
            } else {
                $validatedLayanan = 'INBOUND';
            }
        }

        // Validasi ketat: Layanan Tiket HARUS sama dengan Layanan Master NAKER
        if (strtolower($ticketChannel) !== strtolower($agentMasterChannel)) {
            return [
                false,
                null,
                null,
                null,
                "Layanan tiket ('{$ticketChannel}') tidak sesuai dengan layanan Master NAKER ('{$agentMasterChannel}') untuk agen '{$emp->name}'",
                null
            ];
        }

        return [true, $agentServiceId, $ticketChannel, $emp->id, 'OK', $validatedLayanan];
    }

    /**
     * Get active QA evaluator names
     */
    public static function getActiveQaNames(SamplingPeriod $period): array
    {
        return \App\Models\User::where('role', 'quality_assurance')
            ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
            ->pluck('name')
            ->toArray();
    }

    /**
     * Run Daily Auto Distribution (Default 13 Tiket di 7 Layanan berbeda per QA)
     * Enforces:
     * 1. 13 tiket / QA / day di 7 Layanan Baku:
     *    - INBOUND : 2
     *    - EMAIL : 1
     *    - DIGI DM : 2
     *    - EMAIL : 1
     *    - DIGI DM : 2
     *    - SOSMED : 1
     *    - MYICON : 2
     *    - OUTBOND : 1
     *    - BACK OFFICE : 1
     *    Total: 10 Tiket.
     * 2. Komposisi Kategori Berimbang: Informasi = 5, Keluhan = 5, Gangguan = 0, Permohonan = 0 (Total = 10).
     * 3. Target CSO: 1x Wajib, 2x Opsional (Hard Cap Max 2, 3x Dilarang).
     * 4. Klastering A/B/C/D per Week + Auto-Ignore CSO yang sudah achieve.
     * 5. Checklist Sub-Kategori & Pengecualian Distribusi per QA untuk kejar kategori belum achieve.
     */
    public static function runDailyDistribution(
        string $periodCode = '2026-08',
        ?string $dateStr = null,
        array $customQaList = [],
        bool $clearExistingForDay = false,
        array $customCategoryTargets = [],
        array $customServiceTargets = [],
        string $activeMode = 'layanan',
        array $options = []
    ): array {
        ini_set('memory_limit', '512M');

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        SamplingTargetEngineService::generatePeriodTargets($periodCode);

        // 1. Resolve service (layanan) composition targets (priority: passed custom -> saved period -> Skema 197 Bucket 11)
        $serviceTargets = self::DAILY_SERVICE_TARGETS;
        if (!empty($customServiceTargets)) {
            $cleanedSvc = [];
            foreach ($customServiceTargets as $k => $v) {
                $cleanedSvc[strtoupper(trim((string)$k))] = max(0, (int)$v);
            }
            $serviceTargets = [
                'INBOUND'     => isset($cleanedSvc['INBOUND']) ? $cleanedSvc['INBOUND'] : 3,
                'EMAIL'       => isset($cleanedSvc['EMAIL']) ? $cleanedSvc['EMAIL'] : 1,
                'DIGI DM'     => isset($cleanedSvc['DIGI DM']) ? $cleanedSvc['DIGI DM'] : (isset($cleanedSvc['DIGI_DM']) ? $cleanedSvc['DIGI_DM'] : 0),
                'SOSMED'      => isset($cleanedSvc['SOSMED']) ? $cleanedSvc['SOSMED'] : (isset($cleanedSvc['SOCMED']) ? $cleanedSvc['SOCMED'] : 0),
                'MYICON'      => isset($cleanedSvc['MYICON']) ? $cleanedSvc['MYICON'] : (isset($cleanedSvc['MY ICON']) ? $cleanedSvc['MY ICON'] : 7),
                'OUTBOND'     => isset($cleanedSvc['OUTBOND']) ? $cleanedSvc['OUTBOND'] : (isset($cleanedSvc['OUTBOUND']) ? $cleanedSvc['OUTBOUND'] : 0),
                'BACK OFFICE' => isset($cleanedSvc['BACK OFFICE']) ? $cleanedSvc['BACK OFFICE'] : (isset($cleanedSvc['BACK_OFFICE']) ? $cleanedSvc['BACK_OFFICE'] : 0),
            ];
            $period->update(['daily_service_composition' => $serviceTargets]);
        } elseif (!empty($period->daily_service_composition) && is_array($period->daily_service_composition)) {
            $serviceTargets = [
                'INBOUND'     => max(0, (int)($period->daily_service_composition['INBOUND'] ?? 3)),
                'EMAIL'       => max(0, (int)($period->daily_service_composition['EMAIL'] ?? 1)),
                'DIGI DM'     => max(0, (int)($period->daily_service_composition['DIGI DM'] ?? ($period->daily_service_composition['DIGI_DM'] ?? 0))),
                'SOSMED'      => max(0, (int)($period->daily_service_composition['SOSMED'] ?? ($period->daily_service_composition['SOCMED'] ?? 0))),
                'MYICON'      => max(0, (int)($period->daily_service_composition['MYICON'] ?? ($period->daily_service_composition['MY ICON'] ?? 7))),
                'OUTBOND'     => max(0, (int)($period->daily_service_composition['OUTBOND'] ?? ($period->daily_service_composition['OUTBOUND'] ?? 0))),
                'BACK OFFICE' => max(0, (int)($period->daily_service_composition['BACK OFFICE'] ?? ($period->daily_service_composition['BACK_OFFICE'] ?? 0))),
            ];
        }

        // 2. Resolve category composition targets (Default Skema Baru: Keluhan 5, Informasi 5, Gangguan 1, Permohonan 0)
        $categoryTargets = self::DAILY_CATEGORY_TARGETS;
        if (!empty($customCategoryTargets)) {
            $cleaned = [];
            foreach ($customCategoryTargets as $k => $v) {
                $cleaned[strtoupper(trim((string)$k))] = max(0, (int)$v);
            }
            $categoryTargets = [
                'INFORMASI'  => isset($cleaned['INFORMASI']) ? $cleaned['INFORMASI'] : 5,
                'GANGGUAN'   => isset($cleaned['GANGGUAN']) ? $cleaned['GANGGUAN'] : 1,
                'KELUHAN'    => isset($cleaned['KELUHAN']) ? $cleaned['KELUHAN'] : 5,
                'PERMOHONAN' => isset($cleaned['PERMOHONAN']) ? $cleaned['PERMOHONAN'] : 0,
            ];
            $period->update(['daily_category_composition' => $categoryTargets]);
        } elseif (!empty($period->daily_category_composition) && is_array($period->daily_category_composition)) {
            $categoryTargets = [
                'INFORMASI'  => max(0, (int)($period->daily_category_composition['INFORMASI'] ?? 5)),
                'GANGGUAN'   => max(0, (int)($period->daily_category_composition['GANGGUAN'] ?? 1)),
                'KELUHAN'    => max(0, (int)($period->daily_category_composition['KELUHAN'] ?? 5)),
                'PERMOHONAN' => max(0, (int)($period->daily_category_composition['PERMOHONAN'] ?? 0)),
            ];
        }

        $catSum = array_sum($categoryTargets);
        $svcSum = array_sum($serviceTargets);

        // Deteksi Skema 197 (Myicon 1x, Email 2x max 2/minggu, Inbound 2x max 3/hari; BO & OB di luar Q-Apps)
        $isScheme197 = (
            ((int)($serviceTargets['BACK OFFICE'] ?? 0) === 0 && (int)($serviceTargets['OUTBOND'] ?? 0) === 0 && (int)($serviceTargets['MYICON'] ?? 0) >= 5)
            || ((int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? 0)) === 197)
        );

        // Penentuan total kuota harian per QA mengacu langsung pada mode aktif (layanan vs kategori)
        if ($activeMode === 'layanan') {
            $dailyTotalPerQa = ($svcSum > 0) ? $svcSum : ($catSum > 0 ? $catSum : self::DAILY_TOTAL_PER_QA_BAKU);
        } else {
            $dailyTotalPerQa = ($catSum > 0) ? $catSum : ($svcSum > 0 ? $svcSum : self::DAILY_TOTAL_PER_QA_BAKU);
        }

        $targetDate = $dateStr ? Carbon::parse($dateStr) : now();
        $targetDateString = $targetDate->format('Y-m-d');

        // Load Kluster A/B/C/D, Weekly CSO Mode (1x Wajib / 2x Opsional), Sub-Category Checklist, & QA Custom Exceptions
        $clusterData = SamplingTargetEngineService::getOrBuildCsoClusters($period);
        $agentClusterMap = $clusterData['agent_cluster_map'] ?? [];
        $activeWeekKey = SamplingTargetEngineService::getActiveWeekKey($targetDate);
        $weeklyRotation = $clusterData['rotation'][$activeWeekKey] ?? ($clusterData['rotation']['w1'] ?? []);

        $weeklyTargets = $period->weekly_quota_targets ?: [];
        $csoPolicy = $period->cso_sampling_policy ?: [];
        $explicitCsoMode = (isset($options['weekly_cso_mode']) && (int)$options['weekly_cso_mode'] > 0)
            ? max(1, min(self::MAX_PER_AGENT_PER_QA_MONTHLY, (int)$options['weekly_cso_mode']))
            : null;
        $weeklyCsoMode = $explicitCsoMode ?? (int)($weeklyTargets['cso_modes'][$activeWeekKey] ?? ($csoPolicy['mandatory_per_cso'] ?? 1));
        $weeklyCsoMode = max(1, min(self::MAX_PER_AGENT_PER_QA_MONTHLY, $weeklyCsoMode));

        $rawSubCategories = array_key_exists('selected_sub_categories', $options)
            ? (array)$options['selected_sub_categories']
            : ($period->selected_sub_categories ?: []);
        $selectedSubCategories = self::normalizeSubCategorySelections($rawSubCategories);
        $strictSubCategory = array_key_exists('strict_sub_category', $options)
            ? (bool)$options['strict_sub_category']
            : (bool)($csoPolicy['strict_sub_category'] ?? false);
        $respectServiceTargets = array_key_exists('respect_service_targets', $options)
            ? (bool)$options['respect_service_targets']
            : ($activeMode === 'layanan' || (bool)($csoPolicy['respect_service_targets_in_kategori'] ?? false));
        $enforceServiceCaps = ($activeMode === 'layanan') || $respectServiceTargets;
        $strictCluster = array_key_exists('strict_cluster', $options)
            ? (bool)$options['strict_cluster']
            : (bool)($csoPolicy['strict_cluster'] ?? false);
        $qaCustomRules = $period->qa_custom_category_rules ?: [];
        $qaExceptionsInput = array_map(fn($n) => strtoupper(trim((string)$n)), (array)($options['qa_exceptions'] ?? []));

        // Resolve active QA evaluators who are ON DUTY / Ready for this day (Rule 2: Daily Readiness Roster)
        // Jika belum ada QA yang explicitly ON DUTY hari ini, gunakan fallback ke seluruh QA aktif terdaftar agar distribusi dari pool tidak mandek
        $readyNames = SamplingQaAttendanceService::getReadyQaNamesForDate($periodCode, $targetDateString);
        if (!empty($customQaList)) {
            $activeInCustom = array_values(array_filter($customQaList, function($q) use ($readyNames) {
                return in_array($q, $readyNames);
            }));
            $qaNames = !empty($activeInCustom) ? $activeInCustom : $customQaList;
        } else {
            $qaNames = !empty($readyNames) ? $readyNames : self::getActiveQaNames($period);
        }

        if (empty($qaNames)) {
            $qaNames = \App\Models\User::where('role', 'quality_assurance')
                ->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])
                ->pluck('name')
                ->toArray();
        }

        if (empty($qaNames)) {
            throw new \Exception("Belum ada akun QA Evaluator aktif yang terdaftar pada sistem.");
        }

        $smgSite = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $smgSiteId = $smgSite?->id;

        // 1. Fetch Verified Human CSO Agents
        $activeAgents = Agent::where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function($q) {
                $q->where('name', 'not like', '%.01%')
                  ->where('name', 'not like', '%CSO.01%')
                  ->where('name', 'not like', '%OB.01%')
                  ->where('name', 'not like', '%AS.01%');
            })
            ->get();

        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::whereNotIn('name', ['VIA MY ICONNET MOBILE', 'VIA BOTIKA', 'VIA PLN MOBILE', 'VIA NGAOSS', 'SYSTEM', 'BOT'])->get();
        }

        $agentsByName = $activeAgents->keyBy(fn($a) => strtoupper(trim((string)$a->name)));
        $agentsByCleanName = $activeAgents->keyBy(function($a) {
            foreach (self::getCsoIdentityKeys($a->nik, $a->name, $a->id) as $k) {
                if (str_starts_with($k, 'NAME:')) return $k;
            }
            return strtoupper(trim((string)$a->name));
        });
        $agentsByNik = $activeAgents->keyBy(fn($a) => strtoupper(trim((string)$a->nik)));
        $agentsById = $activeAgents->keyBy('id');
        $employeesById = \App\Models\Employee::pluck('sip_id', 'id');
        $firstAgentId = $activeAgents->first()?->id ?? 1;

        $resolveAgentId = function($cand) use ($agentsByName, $agentsByCleanName, $agentsByNik, $agentsById, $employeesById, $firstAgentId) {
            if (!empty($cand->agent_id) && $agentsById->has($cand->agent_id)) return $cand->agent_id;
            if (!empty($cand->employee_id)) {
                $empVal = trim((string)$cand->employee_id);
                if (is_numeric($empVal) && $employeesById->has((int)$empVal)) {
                    $sipUpper = strtoupper(trim((string)$employeesById->get((int)$empVal)));
                    if ($sipUpper !== '' && $agentsByNik->has($sipUpper)) return $agentsByNik->get($sipUpper)->id;
                }
                $nikUpper = strtoupper($empVal);
                if ($agentsByNik->has($nikUpper)) return $agentsByNik->get($nikUpper)->id;
            }
            if (!empty($cand->agent_name)) {
                $nameUpper = strtoupper(trim((string)$cand->agent_name));
                if ($agentsByName->has($nameUpper)) return $agentsByName->get($nameUpper)->id;
                foreach (self::getCsoIdentityKeys(null, $cand->agent_name, null) as $ck) {
                    if (str_starts_with($ck, 'NAME:') && $agentsByCleanName->has($ck)) {
                        return $agentsByCleanName->get($ck)->id;
                    }
                }
            }
            if (!empty($cand->agent_id)) return $cand->agent_id;
            return $firstAgentId;
        };

        // Canonical CSO Identity Keys (semua key NAME: + NIK: agar NIK NULL vs terisi tetap bertumbukan pada orang yang sama)
        $resolveCsoKeys = function($candOrAssign, ?int $resolvedAgId = null) use ($agentsById, $resolveAgentId): array {
            $agId = $resolvedAgId ?? ($candOrAssign->agent_id ?? $resolveAgentId($candOrAssign));
            $agModel = $agId ? $agentsById->get($agId) : ($candOrAssign->agent ?? null);
            $nik = $agModel?->nik ?? ($candOrAssign->employee_id ?? null);
            $name = $agModel?->name ?? ($candOrAssign->agent_name ?? null);
            return self::getCsoIdentityKeys($nik, $name, $agId);
        };
        $csoKeyMax = function(array $counterMap, array $csoKeys): int {
            $max = 0;
            foreach ($csoKeys as $k) {
                $v = (int)($counterMap[$k] ?? 0);
                if ($v > $max) $max = $v;
            }
            return $max;
        };
        $csoKeyInc = function(array &$counterMap, array $csoKeys): void {
            foreach ($csoKeys as $k) {
                $counterMap[$k] = ($counterMap[$k] ?? 0) + 1;
            }
        };

        $targetDateCarbon = Carbon::parse($targetDateString);
        // Aturan Baku KETAT H-1 (Strict H-1 Rule):
        // Hari Senin: toleransi 3 hari (Jumat, Sabtu, Minggu)
        // Hari Biasa: toleransi KETAT 1 hari (Strict H-1)
        $allowedMaxPastDays = ($targetDateCarbon->dayOfWeek === Carbon::MONDAY) ? 3 : 1;
        $earliestAllowedDate = $targetDateCarbon->copy()->subDays($allowedMaxPastDays)->startOfDay()->format('Y-m-d H:i:s');
        $latestAllowedDate = $targetDateCarbon->copy()->subDay()->endOfDay()->format('Y-m-d H:i:s'); // Maksimal H-1 23:59:59 (Hari sama / masa depan dieliminasi)

        // Muat cache Data Master NAKER untuk verifikasi O(1)
        $nakerCaches = NakerVerificationService::loadNakerCaches();

        // Pembersihan otomatis yang aman (Anti-Double Sampling & Perlindungan Histori):
        // Catatan: jika $clearExistingForDay = true, pembatalan tiket ASSIGNED hari ini ditunda ke dalam DB transaction
        // setelah pool tervalidasi, agar gagal distribusi karena pool kosong tidak menghanguskan antrean QA yang ada.
        // 1. Jika terdapat tiket ASSIGNED pada target tanggal ini yang layanannya tidak sesuai SOP NAKER,
        //    ATAU duplikat CSO yang sama di hari yang sama, batalkan (CANCELLED) agar digantikan tiket valid & seimbang.
        $activeTodayRows = SamplingAssignment::where('sampling_period_id', $period->id)
            ->whereDate('assigned_at', $targetDateString)
            ->where('status', '!=', 'CANCELLED')
            ->with(['agent', 'assessment'])
            ->orderByRaw("CASE status WHEN 'COMPLETED' THEN 0 WHEN 'IN_PROGRESS' THEN 1 WHEN 'PENDING' THEN 2 WHEN 'HOLD' THEN 3 ELSE 4 END ASC")
            ->orderBy('id', 'asc')
            ->get();

        $eliminationLookup = self::getEliminationLookup();
        $mismatchedAssignedIds = [];
        $seenTodayCsoKeys = [];
        foreach ($activeTodayRows as $saRow) {
            if ($clearExistingForDay && $saRow->status === 'ASSIGNED') {
                continue;
            }
            $rowKeys = $resolveCsoKeys($saRow, $saRow->agent_id);
            $alreadyHasToday = $csoKeyMax($seenTodayCsoKeys, $rowKeys) >= 1;

            if ($saRow->status === 'ASSIGNED') {
                $candCheck = $saRow->assessment ?: $saRow;
                $saTid = (string)($saRow->ticket_id ?? ($candCheck->ticket_id ?? ''));
                $saSourceCa = (string)($candCheck->source_ca ?? '');
                if (!$saRow->assessment) {
                    $candCheck->source_layanan = $saRow->channel;
                    $candCheck->agent_name = $saRow->agent?->name;
                    $candCheck->employee_id = $saRow->agent?->nik;
                    if (!isset($candCheck->icrm_ticket_id) && $saRow->icrm_ticket_id) {
                        $candCheck->icrm_ticket_id = $saRow->icrm_ticket_id;
                    }
                }
                if (self::isNonCsoAlarmTicket($saTid, $saSourceCa, $candCheck)) {
                    $mismatchedAssignedIds[] = $saRow->id;
                    continue;
                }
                if (!in_array(strtoupper((string)$saRow->assignment_type), ['BAD_RATING', 'ADDITIONAL'], true)) {
                    if (!empty($saRow->is_bad_rating) || self::isEliminatedTicket($candCheck, $eliminationLookup)) {
                        $mismatchedAssignedIds[] = $saRow->id;
                        continue;
                    }
                }
                [$isValidNaker] = self::validateCandidateAgainstMasterNaker($candCheck, $nakerCaches);
                if (!$isValidNaker || $alreadyHasToday) {
                    $mismatchedAssignedIds[] = $saRow->id;
                    continue;
                }
            }
            $csoKeyInc($seenTodayCsoKeys, $rowKeys);
        }
        if (!empty($mismatchedAssignedIds)) {
            SamplingAssignment::whereIn('id', $mismatchedAssignedIds)->update(['status' => 'CANCELLED']);
        }

        // 2b. Fetch already assigned tickets in this period to enforce anti-duplicate & count per CSO identity per QA
        $existingAssignments = SamplingAssignment::with(['assessment', 'agent'])->where('sampling_period_id', $period->id)->get();
        $assignedTicketIds = [];
        $assignedAssessmentIds = [];
        $agentsAssignedToday = [];      // [ csoKey => count ]
        $agentCountPerQa = [];          // [ qaName => [ csoKey => count ] ]
        $csoOverallCount = [];          // [ csoKey => total_active_or_completed ]
        $weeklyServiceCountPerQa = [];  // [ qaName => [ svc => count in activeWeekKey ] ]
        $monthlyServiceCountPerQa = []; // [ qaName => [ svc => count in month ] ]

        foreach ($existingAssignments as $ea) {
            $qa = $ea->evaluator_name;
            $agId = $ea->agent_id;
            $csoKeys = $resolveCsoKeys($ea, $agId);

            if ($ea->status !== 'CANCELLED') {
                $willBeCleared = $clearExistingForDay
                    && $ea->status === 'ASSIGNED'
                    && $ea->assigned_at
                    && $ea->assigned_at->isSameDay($targetDateCarbon);
                if ($willBeCleared) {
                    continue;
                }

                if (!empty($ea->ticket_id)) {
                    $assignedTicketIds[trim((string)$ea->ticket_id)] = true;
                }
                if (!empty($ea->assessment_id)) {
                    $assignedAssessmentIds[$ea->assessment_id] = true;
                }

                if ($ea->assessment) {
                    $assignedAssessmentIds[$ea->assessment->id] = true;
                    if (!empty($ea->assessment->ticket_id)) {
                        $assignedTicketIds[trim((string)$ea->assessment->ticket_id)] = true;
                    }
                    if (!empty($ea->assessment->idca)) {
                        $assignedTicketIds[trim((string)$ea->assessment->idca)] = true;
                    }
                    $bInfo = self::resolveBakuTicketInfo($ea->assessment);
                    if (!empty($bInfo['canonical_id'])) $assignedTicketIds[$bInfo['canonical_id']] = true;
                    if (!empty($bInfo['icrm_id'])) $assignedTicketIds[$bInfo['icrm_id']] = true;
                    if (!empty($bInfo['ichat_id'])) $assignedTicketIds[$bInfo['ichat_id']] = true;
                    if (!empty($bInfo['omni_id'])) $assignedTicketIds[$bInfo['omni_id']] = true;
                }

                if (!isset($agentCountPerQa[$qa])) {
                    $agentCountPerQa[$qa] = [];
                }
                $csoKeyInc($agentCountPerQa[$qa], $csoKeys);
                $csoKeyInc($csoOverallCount, $csoKeys);

                $eaSvc = self::resolveLayanan($ea->assessment ?: $ea, $nakerCaches);
                $monthlyServiceCountPerQa[$qa][$eaSvc] = ($monthlyServiceCountPerQa[$qa][$eaSvc] ?? 0) + 1;
                if ($ea->assigned_at && SamplingTargetEngineService::getActiveWeekKey($ea->assigned_at) === $activeWeekKey) {
                    $weeklyServiceCountPerQa[$qa][$eaSvc] = ($weeklyServiceCountPerQa[$qa][$eaSvc] ?? 0) + 1;
                }

                // Track CSOs who already have an assignment on targetDate across ALL QAs
                if ($ea->assigned_at && $ea->assigned_at->isSameDay($targetDateCarbon)) {
                    $csoKeyInc($agentsAssignedToday, $csoKeys);
                }
            }
        }

        // Auto-verifikasi instan pada assessment CRM_RAW yang belum ter-link ke NAKER
        $unmappedRaw = CaAssessment::where('source', 'CRM_RAW')
            ->where('is_naker_verified', false)
            ->where(function($q) use ($earliestAllowedDate, $latestAllowedDate) {
                $q->whereBetween('transaction_at', [$earliestAllowedDate, $latestAllowedDate])
                  ->orWhere(function($sub) use ($earliestAllowedDate, $latestAllowedDate) {
                      $sub->whereNull('transaction_at')
                          ->whereBetween('measurement_at', [$earliestAllowedDate, $latestAllowedDate]);
                  });
            })
            ->get();

        if ($unmappedRaw->isNotEmpty()) {
            foreach ($unmappedRaw as $uRaw) {
                // Jangan verifikasi tiket dari Site 2 (Jakarta) atau ber-prefix Jakarta .01
                if (NakerVerificationService::isNonSemarangSiteId((int)($uRaw->site_id ?? 0)) || preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA)/i', (string)$uRaw->agent_name)) {
                    continue;
                }
                $cso = NakerVerificationService::classifyCso($uRaw->agent_name, $uRaw->employee_id, $nakerCaches);
                if ($cso['is_naker_verified'] && $cso['is_semarang'] && !NakerVerificationService::isNonSemarangSiteId((int)($cso['site_id'] ?? 0))) {
                    $agId = $resolveAgentId($uRaw);
                    $uRaw->update([
                        'cso_classification' => NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER,
                        'is_naker_verified'  => true,
                        'agent_id'           => $agId ?: $uRaw->agent_id,
                        'site_id'            => $smgSiteId ?: 1,
                    ]);
                }
            }
        }

        // 3. Query all eligible raw CRM assessments from DB across verified sites (excluding TIDAK ADA RESPON)
        // Strictly filter candidates within the allowed transaction date window [earliestAllowedDate .. latestAllowedDate]
        // Strictly enforce Site Semarang (site_id: 1, excluding site_id: 2 and Jakarta codes)
        $allAssessments = CaAssessment::where('source', 'CRM_RAW')
            ->with(['category', 'subCategory'])
            ->select(
                'id', 'ticket_id', 'icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'idca', 'agent_id', 'employee_id', 'site_id', 'agent_name',
                'source_layanan', 'source', 'source_ca', 'source_file', 'service_id', 'category_id', 'sub_category_id', 'transaction_at',
                'measurement_at', 'created_at', 'transaction_duration_seconds', 'cso_classification', 'is_naker_verified', 'is_bad_rating', 'hashtag',
                'summary', 'customer_name', 'customer_type', 'customer_idpel', 'customer_phone'
            )
            ->where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)
                      ->orWhereNull('site_id');
                } else {
                    $q->where('site_id', 1)
                      ->orWhereNull('site_id');
                }
            })
            ->where(function($q) use ($earliestAllowedDate, $latestAllowedDate) {
                $q->whereBetween('transaction_at', [$earliestAllowedDate, $latestAllowedDate])
                  ->orWhere(function($sub) use ($earliestAllowedDate, $latestAllowedDate) {
                      $sub->whereNull('transaction_at')
                          ->whereBetween('measurement_at', [$earliestAllowedDate, $latestAllowedDate]);
                  });
            })
            ->where(function($q) {
                $q->where('agent_name', 'not like', '%.01%')
                  ->where('agent_name', 'not like', '%CSO.01%')
                  ->where('agent_name', 'not like', '%CSO 01%')
                  ->where('agent_name', 'not like', '%OB.01%')
                  ->where('agent_name', 'not like', '%OB 01%')
                  ->where('agent_name', 'not like', '%BO.01%')
                  ->where('agent_name', 'not like', '%BO 01%')
                  ->where('agent_name', 'not like', '%AS.01%')
                  ->where('agent_name', 'not like', '%JKT%')
                  ->where('agent_name', 'not like', '%JAKARTA%')
                  ->where('agent_name', 'not like', '%NOC%')
                  ->where('agent_name', 'not like', '%NGAOSS%')
                  ->where('agent_name', 'not like', '%RSBS-INT%');
            })
            ->where(function ($q) {
                $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
            })
            ->where(function ($q) {
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
                self::applyExcludeNgaossTicketFilter($q, 'icrm_ticket_id', true);
            })
            ->where(function ($q) {
                $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
            })
            ->where(function ($q) {
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
                self::applyExcludeNgaossTicketFilter($q, 'icrm_ticket_id', true);
            })
            ->where(function($q) {
                $q->whereNull('summary')
                  ->orWhere(function($sq) {
                      $sq->where('summary', 'not like', '%TIDAK ADA RESPON%')
                         ->where('summary', 'not like', '%NO RESPONSE%')
                         ->where('summary', 'not like', '%NO RESPON%')
                         ->where('summary', 'not like', '%TIDAK RESPON%');
                  });
            })
            ->whereDoesntHave('subCategory', function($sq) {
                $sq->where('name', 'like', '%TIDAK ADA RESPON%')
                   ->orWhere('name', 'like', '%NO RESPONSE%')
                   ->orWhere('name', 'like', '%NO RESPON%')
                   ->orWhere('name', 'like', '%TIDAK RESPON%');
            })
            ->get();

        if ($allAssessments->isEmpty()) {
            throw new \Exception("Tiket transaksi mentah CRM untuk tanggal distribusi {$targetDateString} (skema transaksi H-1) belum tersedia di pool cadangan. Pastikan file tarikan CRM harian terbaru telah diunggah di Modul 7.");
        }

        // Categorize available pools by 7 Layanan and 4 Categories
        $servicePools = [
            'INBOUND'     => collect(),
            'EMAIL'       => collect(),
            'DIGI DM'     => collect(),
            'SOSMED'      => collect(),
            'MYICON'      => collect(),
            'OUTBOND'     => collect(),
            'BACK OFFICE' => collect(),
        ];
        $categorizedPool = [
            'INFORMASI'  => collect(),
            'GANGGUAN'   => collect(),
            'KELUHAN'    => collect(),
            'PERMOHONAN' => collect(),
        ];
        // Fine-grained pools: [Category][Layanan] = collect()
        // Prioritaskan Digilive (MYICON / iChat & DIGI DM / Omni) di awal urutan layanan
        $categorizedServicePools = [
            'PERMOHONAN' => ['MYICON' => collect(), 'DIGI DM' => collect(), 'INBOUND' => collect()],
            'KELUHAN'    => ['MYICON' => collect(), 'DIGI DM' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'SOSMED' => collect(), 'BACK OFFICE' => collect()],
            'GANGGUAN'   => ['MYICON' => collect(), 'DIGI DM' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'OUTBOND' => collect(), 'SOSMED' => collect(), 'BACK OFFICE' => collect()],
            'INFORMASI'  => ['MYICON' => collect(), 'DIGI DM' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'OUTBOND' => collect(), 'SOSMED' => collect(), 'BACK OFFICE' => collect()],
        ];

        $seenCandidateTicketIds = [];

        foreach ($allAssessments as $asm) {
            // Validasi interaksi Human Agent vs Bot/NOC/Otomasi & Ambigu (SOP Rule)
            if (!self::isValidHumanAgentTicket($asm)) {
                continue;
            }

            if (self::isEliminatedTicket($asm, $eliminationLookup)) {
                continue; // Skip ticket matching Real Monitoring or Bad Rating
            }

            // Validasi ketat kesesuaian data tiket terhadap data layanan penugasan Master NAKER agen
            [$isValidNaker, $valSvcId, $valChan, $valEmpId, $nakerMsg, $valLayanan] = self::validateCandidateAgainstMasterNaker($asm, $nakerCaches);
            if (!$isValidNaker) {
                continue; // Lewati tiket yang layanannya tidak sesuai data layanan Master NAKER agen
            }
            $asm->validated_service_id = $valSvcId;
            $asm->validated_channel = $valChan;
            $asm->validated_employee_id = $valEmpId;
            $asm->validated_layanan = $valLayanan ?? self::resolveLayanan($asm, $nakerCaches);

            // Resolusi Identitas Tiket Baku (iChat / Omni untuk Digilive, iCRM untuk lainnya)
            $bakuInfo = self::resolveBakuTicketInfo($asm);
            $bakuTid = $bakuInfo['canonical_id'];
            $asm->baku_ticket_info = $bakuInfo;

            $tid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");
            if (isset($assignedTicketIds[$bakuTid]) || isset($assignedTicketIds[$tid]) || isset($assignedAssessmentIds[$asm->id]) || isset($seenCandidateTicketIds[$bakuTid]) || isset($seenCandidateTicketIds[$tid])) {
                continue; // Skip already assigned in this period or duplicate in raw pool
            }

            // Validasi ketat tanggal transaksi (Skema Harian: cegah tiket terpaut lampau)
            [$isValidDate, $daysGap, $dateTier, $dateMsg] = self::evaluateTransactionDateForSampling(
                $asm,
                $targetDateString,
                $periodCode,
                $allowedMaxPastDays
            );

            if (!$isValidDate) {
                continue; // Lewati tiket yang terpaut lampau atau tidak sesuai aturan harian
            }

            $asm->sampling_date_tier = $dateTier;
            $asm->sampling_days_gap = $daysGap;

            $seenCandidateTicketIds[$bakuTid] = true;
            $seenCandidateTicketIds[$tid] = true;
            if (!empty($bakuInfo['icrm_id'])) {
                $seenCandidateTicketIds[$bakuInfo['icrm_id']] = true;
            }

            $cat = self::resolveCategoryName($asm);
            $layanan = $asm->validated_layanan ?: self::resolveLayanan($asm, $nakerCaches);
            $asm->resolved_category = $cat;
            $asm->resolved_layanan = $layanan;

            $categorizedPool[$cat]->push($asm);
            if (isset($servicePools[$layanan])) {
                $servicePools[$layanan]->push($asm);
            } else {
                $servicePools['INBOUND']->push($asm);
            }

            if (!isset($categorizedServicePools[$cat])) {
                $categorizedServicePools[$cat] = [];
            }
            if (!isset($categorizedServicePools[$cat][$layanan])) {
                $categorizedServicePools[$cat][$layanan] = collect();
            }
            $categorizedServicePools[$cat][$layanan]->push($asm);
        }

        $totalValidCandidates = array_sum(array_map(fn($c) => count($c), $categorizedPool));
        if ($totalValidCandidates === 0) {
            throw new \Exception("Tiket transaksi mentah CRM yang memenuhi aturan tanggal harian (transaksi H-1 / maksimal {$allowedMaxPastDays} hari terakhir) belum tersedia di pool cadangan. Pastikan file tarikan CRM harian terbaru telah diunggah di Modul 7.");
        }

        // Shuffle each fine-grained pool for fairness, then prioritize least-sampled CSOs in this period
        foreach ($categorizedServicePools as $cKey => $svcs) {
            foreach ($svcs as $sKey => $col) {
                $categorizedServicePools[$cKey][$sKey] = $col->shuffle()->sortBy(function($cand) use ($resolveCsoKeys, $csoKeyMax, $csoOverallCount) {
                    return $csoKeyMax($csoOverallCount, $resolveCsoKeys($cand));
                })->values();
            }
        }

        $now = now();
        $recordsToInsert = [];
        $allocatedPerQa = [];
        $serviceCountPerQa = [];

        foreach ($qaNames as $qaName) {
            $allocatedPerQa[$qaName] = [
                'TOTAL' => 0,
            ];
            $serviceCountPerQa[$qaName] = [
                'INBOUND'     => 0,
                'EMAIL'       => 0,
                'DIGI DM'     => 0,
                'SOSMED'      => 0,
                'MYICON'      => 0,
                'OUTBOND'     => 0,
                'BACK OFFICE' => 0,
            ];
            foreach ($categoryTargets as $catKey => $count) {
                $allocatedPerQa[$qaName][$catKey] = 0;
            }

            if (!isset($agentCountPerQa[$qaName])) {
                $agentCountPerQa[$qaName] = [];
            }

            // Check how many tickets are ALREADY assigned to this QA on the target date
            $todayQaAssignments = $existingAssignments->filter(function($ea) use ($qaName, $targetDate, $clearExistingForDay) {
                if ($ea->evaluator_name !== $qaName || !$ea->assigned_at || !$ea->assigned_at->isSameDay($targetDate)) {
                    return false;
                }
                if ($ea->status === 'CANCELLED') {
                    return false; // CANCELLED tickets are pulled/recalled and must NOT count towards active quota
                }
                if ($clearExistingForDay && $ea->status === 'ASSIGNED') {
                    return false; // will be deleted and replaced with fresh SOP-compliant tickets
                }
                return true;
            });

            foreach ($todayQaAssignments as $tqa) {
                $c = $tqa->category_name ?: ($tqa->assessment ? self::resolveCategoryName($tqa->assessment) : 'INFORMASI');
                if (!isset($allocatedPerQa[$qaName][$c])) {
                    $allocatedPerQa[$qaName][$c] = 0;
                }
                $allocatedPerQa[$qaName][$c]++;
                $allocatedPerQa[$qaName]['TOTAL']++;

                $lay = self::resolveLayanan($tqa->assessment ?: $tqa, $nakerCaches);
                if (!isset($serviceCountPerQa[$qaName][$lay])) {
                    $serviceCountPerQa[$qaName][$lay] = 0;
                }
                $serviceCountPerQa[$qaName][$lay]++;
            }
        }

        // Urutan pemenuhan kategori (dari yang paling spesifik & langka ke yang umum):
        // PERMOHONAN -> KELUHAN -> GANGGUAN -> INFORMASI
        $categoryOrder = ['PERMOHONAN', 'KELUHAN', 'GANGGUAN', 'INFORMASI'];
        // Urutan preferensi layanan per kategori agar layanan beragam masuk ke setiap QA
        $allocatedSubCategories = [
            'INFORMASI'  => [],
            'GANGGUAN'   => [],
            'KELUHAN'    => [],
            'PERMOHONAN' => [],
        ];
        $serviceDiversityPref = [
            'PERMOHONAN' => ['MYICON', 'INBOUND'],
            'KELUHAN'    => ['BACK OFFICE', 'DIGI DM', 'EMAIL', 'SOSMED', 'INBOUND', 'MYICON'],
            'GANGGUAN'   => ['BACK OFFICE', 'DIGI DM', 'EMAIL', 'OUTBOND', 'SOSMED', 'INBOUND', 'MYICON'],
            'INFORMASI'  => ['BACK OFFICE', 'EMAIL', 'DIGI DM', 'OUTBOND', 'SOSMED', 'INBOUND', 'MYICON'],
        ];

        // Resolusi canonical channel & service_id standar berbasis ID layanan aktual di DB
        $svcIdsByCode = $nakerCaches['services_by_code'] ?? [];
        $resolveCanonicalChannelInfo = function($layanan, $candidate) use ($svcIdsByCode) {
            return match ($layanan) {
                'EMAIL' => ['Email', $svcIdsByCode['EMAIL_INBOUND'] ?? ($svcIdsByCode['EMAIL'] ?? ($candidate->validated_service_id ?? 4))],
                'DIGI DM', 'MYICON' => ['Digilive', $svcIdsByCode['DIGILIVE'] ?? ($candidate->validated_service_id ?? 2)],
                'SOSMED' => ['Socmed', $svcIdsByCode['SOCMED'] ?? ($candidate->validated_service_id ?? 3)],
                'OUTBOND' => ['Outbound Call', $svcIdsByCode['OUTBOUND_CALL'] ?? ($candidate->validated_service_id ?? 6)],
                'BACK OFFICE' => ['Back Office', $svcIdsByCode['BACK_OFFICE'] ?? ($candidate->validated_service_id ?? 7)],
                default => ['Inbound', $svcIdsByCode['INBOUND'] ?? ($candidate->validated_service_id ?? 1)],
            };
        };

        // Helper: Resolve QA Active Cluster for the week
        $resolveQaCluster = function (string $qaName) use ($weeklyRotation): ?string {
            $clean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $withSpace = str_replace('.', ' ', strtoupper(trim($qaName)));
            foreach ($weeklyRotation as $rQa => $cl) {
                $rClean = str_replace(' ', '.', strtoupper(trim((string)$rQa)));
                $rSpace = str_replace('.', ' ', strtoupper(trim((string)$rQa)));
                if (strcasecmp($rQa, $qaName) === 0 || $rClean === $clean || $rSpace === $withSpace) {
                    return $cl;
                }
            }
            return null;
        };

        // Helper: Resolve QA Custom Exception Rule
        $resolveQaCustomRule = function (string $qaName) use ($qaCustomRules, $qaExceptionsInput): array {
            $clean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $withSpace = str_replace('.', ' ', strtoupper(trim($qaName)));
            $matchedRule = [];
            foreach ($qaCustomRules as $rQa => $rule) {
                $rClean = str_replace(' ', '.', strtoupper(trim((string)$rQa)));
                $rSpace = str_replace('.', ' ', strtoupper(trim((string)$rQa)));
                if (strcasecmp((string)$rQa, $qaName) === 0 || $rClean === $clean || $rSpace === $withSpace) {
                    $matchedRule = is_array($rule) ? $rule : [];
                    break;
                }
            }
            $isFlaggedInModal = in_array(strtoupper(trim($qaName)), $qaExceptionsInput, true)
                || in_array($clean, $qaExceptionsInput, true)
                || in_array($withSpace, $qaExceptionsInput, true);

            if ($isFlaggedInModal) {
                $matchedRule['exclude_from_default'] = true;
            }
            return $matchedRule;
        };

        // Helper: Compute unachieved required sub-categories for a QA automatically if custom list is empty
        $getUnachievedSubCatsForQa = function (string $qaName) use ($period, $existingAssignments): array {
            $reqTargets = $period->required_sub_category_targets ?: SamplingTargetEngineService::getDefaultRequiredSubCategoryTargets();
            $clean = str_replace(' ', '.', strtoupper(trim($qaName)));
            $withSpace = str_replace('.', ' ', strtoupper(trim($qaName)));
            $qaAsgn = $existingAssignments->filter(function ($ea) use ($qaName, $clean, $withSpace) {
                if ($ea->status === 'CANCELLED') return false;
                $eName = strtoupper(trim((string)$ea->evaluator_name));
                return $eName === strtoupper(trim($qaName)) || str_replace(' ', '.', $eName) === $clean || str_replace('.', ' ', $eName) === $withSpace;
            });

            $missing = [];
            foreach ($reqTargets as $rt) {
                if (isset($rt['enabled']) && !$rt['enabled']) continue;
                $minTarget = (int)($rt['min_target'] ?? 5);
                $keywords = (array)($rt['keywords'] ?? [$rt['label'] ?? '']);
                $cnt = 0;
                foreach ($qaAsgn as $ea) {
                    $subStr = strtoupper(trim((string)($ea->sub_category_name ?: ($ea->assessment?->subCategory?->name ?: ($ea->assessment?->sub_category_name ?: '')))));
                    $sumStr = strtoupper(trim((string)($ea->assessment?->summary ?? '')));
                    $hay = "{$subStr} {$sumStr}";
                    foreach ($keywords as $kw) {
                        $kwUp = strtoupper(trim((string)$kw));
                        if ($kwUp !== '' && str_contains($hay, $kwUp)) {
                            $cnt++;
                            break;
                        }
                    }
                }
                if ($cnt < $minTarget) {
                    foreach ($keywords as $kw) {
                        if (trim((string)$kw) !== '') {
                            $missing[] = trim((string)$kw);
                            break;
                        }
                    }
                }
            }
            return array_values(array_unique($missing));
        };

        // Helper: Per-Service Bucket Capacity (Harian, Mingguan Email max 2/mgg, Bulanan 133/8/56) & Multiplier CSO
        $getMaxCsoForService = function (string $svc) use ($isScheme197, $explicitCsoMode, $enforceServiceCaps): int {
            if ($explicitCsoMode !== null) {
                return $explicitCsoMode;
            }
            if ($isScheme197 && $enforceServiceCaps && isset(self::SERVICE_QUOTA_SCHEMA_197[$svc])) {
                return (int)self::SERVICE_QUOTA_SCHEMA_197[$svc]['max_per_cso'];
            }
            return self::MAX_PER_AGENT_PER_QA_MONTHLY;
        };

        $canAssignServiceForQa = function (string $qaName, string $svc, bool $allowDailyFlex = false) use (
            &$serviceCountPerQa,
            &$weeklyServiceCountPerQa,
            &$monthlyServiceCountPerQa,
            $serviceTargets,
            $isScheme197,
            $enforceServiceCaps
        ): bool {
            if ($enforceServiceCaps) {
                $dailyCap = (int)($serviceTargets[$svc] ?? 0);
                if ($dailyCap <= 0) {
                    return false;
                }
                if (!$allowDailyFlex && ($serviceCountPerQa[$qaName][$svc] ?? 0) >= $dailyCap) {
                    return false;
                }
            }
            if ($isScheme197 && isset(self::SERVICE_QUOTA_SCHEMA_197[$svc])) {
                $rule = self::SERVICE_QUOTA_SCHEMA_197[$svc];
                if ($rule['weekly_cap'] !== null && ($weeklyServiceCountPerQa[$qaName][$svc] ?? 0) >= (int)$rule['weekly_cap']) {
                    return false;
                }
                if ($rule['monthly_cap'] !== null && ($monthlyServiceCountPerQa[$qaName][$svc] ?? 0) >= (int)$rule['monthly_cap']) {
                    return false;
                }
            }
            return true;
        };

        // Helper: Find best eligible candidate honoring Kluster A/B/C/D, Per-Service CSO Multiplier, Weekly/Monthly Caps, & Sub-Category Checklist
        $findBestCandidate = function (
            string $qaName,
            array $allowedCategories,
            array $allowedServices,
            array $subCategoryChecklist,
            bool $strictSubCat,
            bool $allowOptional2x,
            bool $allowCrossCluster,
            int $maxTodayPerAgent,
            bool $allowDailyFlex = false
        ) use (
            &$categorizedServicePools,
            &$assignedTicketIds,
            &$assignedAssessmentIds,
            &$agentsAssignedToday,
            &$agentCountPerQa,
            &$csoOverallCount,
            $qaNames,
            $resolveAgentId,
            $resolveCsoKeys,
            $csoKeyMax,
            $agentClusterMap,
            $resolveQaCluster,
            $getMaxCsoForService,
            $canAssignServiceForQa
        ) {
            $qaActiveCluster = $resolveQaCluster($qaName);
            $bestPick = null;
            $bestRank = 999;

            foreach ($allowedCategories as $cat) {
                // Isolasi ceklis sub-kategori per kategori: jika $subCategoryChecklist berbentuk map per-kategori,
                // ambil hanya checklist milik kategori $cat; jika berbentuk flat array (mis. Pengecualian QA), gunakan langsung.
                $isScopedChecklist = array_key_exists('INFORMASI', $subCategoryChecklist)
                    || array_key_exists('GANGGUAN', $subCategoryChecklist)
                    || array_key_exists('KELUHAN', $subCategoryChecklist)
                    || array_key_exists('PERMOHONAN', $subCategoryChecklist);
                $catSubChecklist = $isScopedChecklist
                    ? (array)($subCategoryChecklist[$cat] ?? [])
                    : $subCategoryChecklist;

                foreach ($allowedServices as $svc) {
                    if (!$canAssignServiceForQa($qaName, $svc, $allowDailyFlex)) continue;

                    $col = $categorizedServicePools[$cat][$svc] ?? null;
                    if (!$col || $col->isEmpty()) continue;

                    $svcMaxCso = $getMaxCsoForService($svc);

                    foreach ($col as $idx => $cand) {
                        $bakuInfo = $cand->baku_ticket_info ?? self::resolveBakuTicketInfo($cand);
                        $tid = $bakuInfo['canonical_id'];
                        if (isset($assignedTicketIds[$tid]) || isset($assignedAssessmentIds[$cand->id])) continue;
                        if (!empty($bakuInfo['icrm_id']) && isset($assignedTicketIds[$bakuInfo['icrm_id']])) continue;
                        if (!empty($bakuInfo['ichat_id']) && isset($assignedTicketIds[$bakuInfo['ichat_id']])) continue;
                        if (!empty($bakuInfo['omni_id']) && isset($assignedTicketIds[$bakuInfo['omni_id']])) continue;

                        $agId = $resolveAgentId($cand);
                        $csoKeys = $resolveCsoKeys($cand, $agId);

                        // Anti-double sampling today per CSO identity (strict across NAME: & NIK:)
                        if ($csoKeyMax($agentsAssignedToday, $csoKeys) >= $maxTodayPerAgent) continue;

                        // Per-Service Cap: Myicon MAX 1x/CSO/QA; Email & Inbound MAX 2x/CSO/QA (3x mutlak dilarang)
                        $currentQaAgentCount = $csoKeyMax($agentCountPerQa[$qaName] ?? [], $csoKeys);
                        if ($currentQaAgentCount >= $svcMaxCso) continue;

                        // Utamakan 1x lebih dulu kecuali mode 2x diizinkan untuk service yg mendukung 2x
                        if (!$allowOptional2x && $currentQaAgentCount >= 1) continue;

                        $csoDone = $csoKeyMax($csoOverallCount, $csoKeys);
                        if ($csoDone >= (count($qaNames) * $svcMaxCso)) continue;

                        $inActiveCluster = ($qaActiveCluster === null) || (($agentClusterMap[$agId] ?? null) === $qaActiveCluster);
                        if (!$allowCrossCluster && !$inActiveCluster) continue;

                        // Mode Ketat hanya mengikat kategori yang memiliki sub-kategori tercentang; kategori kosong checklist tetap bebas
                        $matchesSub = empty($catSubChecklist) ? true : self::matchesSubCategoryList($cand, $catSubChecklist);
                        if ($strictSubCat && !empty($catSubChecklist) && !$matchesSub) continue;

                        $candSubUpper = strtoupper(preg_replace('/\s+/', ' ', trim((string)($cand->subCategory->name ?? ''))));
                        $isPlaceholderSub = $candSubUpper === '' || in_array($candSubUpper, [
                            '-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA',
                            'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)',
                            'LIVECHAT', 'LIVE CHAT', 'BELUM TERKLASIFIKASI (ICRM)',
                        ], true);

                        // Prioritaskan sub-kategori terpilih (#1) sebelum klaster/fallback jika kategori punya ceklis
                        if (!empty($catSubChecklist)) {
                            if ($matchesSub) {
                                if ($currentQaAgentCount === 0 && $inActiveCluster) {
                                    $rank = 1;
                                } elseif ($currentQaAgentCount === 0) {
                                    $rank = 2;
                                } elseif ($inActiveCluster) {
                                    $rank = 3;
                                } else {
                                    $rank = 4;
                                }
                            } else {
                                if ($currentQaAgentCount === 0 && $inActiveCluster) {
                                    $rank = 5;
                                } elseif ($currentQaAgentCount === 0) {
                                    $rank = 6;
                                } elseif ($inActiveCluster) {
                                    $rank = 7;
                                } else {
                                    $rank = 8;
                                }
                            }
                        } else {
                            if ($currentQaAgentCount === 0 && $inActiveCluster) {
                                $rank = 1;
                            } elseif ($currentQaAgentCount === 0) {
                                $rank = 2;
                            } elseif ($inActiveCluster) {
                                $rank = 3;
                            } else {
                                $rank = 4;
                            }
                        }

                        if ($isPlaceholderSub) {
                            $rank += 8;
                        } elseif (!empty($catSubChecklist) && !$matchesSub) {
                            $rank += 2;
                        }

                        if ($rank < $bestRank) {
                            $bestRank = $rank;
                            $bestPick = [$cand, $cat, $svc, $idx];
                            if ($rank === 1) {
                                return $bestPick;
                            }
                        }
                    }
                }
            }

            return $bestPick;
        };

        // Helper: Commit picked candidate into recordsToInsert & update tracking counters
        $commitPick = function (string $qaName, $foundCandidate, string $foundCategory, string $foundLayanan, $foundKey, string $extraNote = '') use (
            &$categorizedServicePools,
            &$assignedTicketIds,
            &$assignedAssessmentIds,
            &$agentsAssignedToday,
            &$csoOverallCount,
            &$agentCountPerQa,
            &$serviceCountPerQa,
            &$weeklyServiceCountPerQa,
            &$monthlyServiceCountPerQa,
            &$allocatedPerQa,
            &$allocatedSubCategories,
            &$recordsToInsert,
            $resolveAgentId,
            $resolveCsoKeys,
            $csoKeyMax,
            $csoKeyInc,
            $resolveCanonicalChannelInfo,
            $targetDate,
            $period,
            $smgSiteId,
            $now
        ) {
            $categorizedServicePools[$foundCategory][$foundLayanan]->forget($foundKey);
            $bakuInfo = $foundCandidate->baku_ticket_info ?? self::resolveBakuTicketInfo($foundCandidate);
            $tid = $bakuInfo['canonical_id'];
            $agId = $resolveAgentId($foundCandidate);
            $csoKeys = $resolveCsoKeys($foundCandidate, $agId);

            $assignedTicketIds[$tid] = true;
            if (!empty($bakuInfo['icrm_id'])) $assignedTicketIds[$bakuInfo['icrm_id']] = true;
            if (!empty($bakuInfo['ichat_id'])) $assignedTicketIds[$bakuInfo['ichat_id']] = true;
            if (!empty($bakuInfo['omni_id'])) $assignedTicketIds[$bakuInfo['omni_id']] = true;
            $assignedAssessmentIds[$foundCandidate->id] = true;

            $csoKeyInc($agentsAssignedToday, $csoKeys);
            $csoKeyInc($csoOverallCount, $csoKeys);
            if (!isset($agentCountPerQa[$qaName])) {
                $agentCountPerQa[$qaName] = [];
            }
            $csoKeyInc($agentCountPerQa[$qaName], $csoKeys);
            $qaCsoTotalNow = $csoKeyMax($agentCountPerQa[$qaName], $csoKeys);
            $serviceCountPerQa[$qaName][$foundLayanan] = ($serviceCountPerQa[$qaName][$foundLayanan] ?? 0) + 1;
            $weeklyServiceCountPerQa[$qaName][$foundLayanan] = ($weeklyServiceCountPerQa[$qaName][$foundLayanan] ?? 0) + 1;
            $monthlyServiceCountPerQa[$qaName][$foundLayanan] = ($monthlyServiceCountPerQa[$qaName][$foundLayanan] ?? 0) + 1;
            $allocatedPerQa[$qaName][$foundCategory] = ($allocatedPerQa[$qaName][$foundCategory] ?? 0) + 1;
            $allocatedPerQa[$qaName]['TOTAL']++;

            [$canonicalChannel, $canonicalSvcId] = $resolveCanonicalChannelInfo($foundLayanan, $foundCandidate);
            $subCatResolved = self::resolveSubCategoryName($foundCandidate);
            $subKey = $subCatResolved !== '' ? $subCatResolved : 'UMUM';
            if (!isset($allocatedSubCategories[$foundCategory])) {
                $allocatedSubCategories[$foundCategory] = [];
            }
            $allocatedSubCategories[$foundCategory][$subKey] = ($allocatedSubCategories[$foundCategory][$subKey] ?? 0) + 1;

            $assignedAt = $targetDate->copy()->setTime(now()->hour, now()->minute, now()->second);
            $validUntil = $assignedAt->copy()->addDays(7)->endOfDay();

            $notesStr = self::buildAssignmentNotes($foundLayanan, $bakuInfo, $foundCandidate, '', $extraNote);

            $recordsToInsert[] = [
                'sampling_period_id' => $period->id,
                'ticket_id'          => $tid,
                'icrm_ticket_id'     => $bakuInfo['icrm_id'] ?? ($foundCandidate->icrm_ticket_id ?? null),
                'ichat_ticket_id'    => $bakuInfo['ichat_id'] ?? ($foundCandidate->ichat_ticket_id ?? null),
                'omni_ticket_id'     => $bakuInfo['omni_id'] ?? ($foundCandidate->omni_ticket_id ?? null),
                'agent_id'           => $agId,
                'evaluator_name'     => $qaName,
                'service_id'         => $canonicalSvcId,
                'site_id'            => $smgSiteId ?: 1,
                'channel'            => $canonicalChannel,
                'category_name'      => $foundCategory,
                'sub_category_name'  => $subCatResolved,
                'customer_name'      => $foundCandidate->customer_name ?: null,
                'customer_type'      => $bakuInfo['customer_type'] ?? ($foundCandidate->customer_type ?? null),
                'customer_idpel'     => $bakuInfo['customer_idpel'] ?? ($foundCandidate->customer_idpel ?? null),
                'customer_phone'     => $foundCandidate->customer_phone ?: null,
                'cso_classification' => 'VERIFIED_NAKER',
                'is_naker_verified'  => true,
                'assignment_type'    => ($qaCsoTotalNow >= 2) ? 'ADDITIONAL' : 'MANDATORY',
                'is_extra_quota'     => false,
                'valid_until'        => $validUntil,
                'status'             => 'ASSIGNED',
                'assessment_id'      => $foundCandidate->id,
                'score_ca'           => null,
                'fcr'                => null,
                'notes'              => $notesStr,
                'assigned_at'        => $assignedAt,
                'started_at'         => null,
                'completed_at'       => null,
                'hold_at'            => null,
                'abandoned_at'       => null,
                'quota_request_id'   => null,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];
        };

        // FASE 0: Pengecualian Distribusi per QA (Prioritas Kejar Kategori / Sub-Kategori Belum Achieve)
        $exceptionQaNames = [];
        $allLayananList = ['MYICON', 'DIGI DM', 'INBOUND', 'EMAIL', 'SOSMED', 'OUTBOND', 'BACK OFFICE'];
        $activeFase0Services = $enforceServiceCaps
            ? array_values(array_filter($allLayananList, fn($s) => (int)($serviceTargets[$s] ?? 0) > 0))
            : $allLayananList;
        if (empty($activeFase0Services)) {
            $activeFase0Services = $allLayananList;
        }
        foreach ($qaNames as $qaName) {
            $qaRule = $resolveQaCustomRule($qaName);
            if (!empty($qaRule['exclude_from_default'])) {
                $exceptionQaNames[$qaName] = true;
                $customSubCats = (array)($qaRule['custom_sub_categories'] ?? []);
                if (empty($customSubCats)) {
                    $customSubCats = $getUnachievedSubCatsForQa($qaName);
                }
                $customCatsMap = (array)($qaRule['custom_categories'] ?? []);
                $allowedExCats = [];
                foreach ($customCatsMap as $cKey => $cQty) {
                    if ((int)$cQty > 0) $allowedExCats[] = strtoupper((string)$cKey);
                }
                if (empty($allowedExCats)) {
                    $allowedExCats = ['INFORMASI', 'KELUHAN', 'GANGGUAN', 'PERMOHONAN'];
                }

                $allow2xEx = $explicitCsoMode !== null ? ($explicitCsoMode >= 2) : ($weeklyCsoMode >= 2);
                // Loop up to daily quota prioritizing unachieved sub-categories, 1x CSO first, then 2x optional (NEVER 3x)
                while (($allocatedPerQa[$qaName]['TOTAL'] ?? 0) < $dailyTotalPerQa) {
                    $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, true, false, false, 1);
                    if (!$picked && !$strictCluster) {
                        $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, true, false, true, 1);
                    }
                    if (!$picked && $allow2xEx) {
                        $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, true, true, !$strictCluster, 1);
                    }
                    if (!$picked) {
                        $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, false, $allow2xEx, !$strictCluster, 1);
                    }

                    if (!$picked) break;
                    [$cand, $cat, $svc, $idx] = $picked;
                    $commitPick($qaName, $cand, $cat, $svc, $idx, 'Pengecualian Kejar Kategori');
                }
            }
        }

        // Daftar QA normal (yang tidak dicentang pengecualian)
        $normalQaNames = array_values(array_filter($qaNames, fn($q) => !isset($exceptionQaNames[$q])));
        $activeAllowedCategories = array_values(array_filter($categoryOrder, fn($c) => ($categoryTargets[$c] ?? 0) > 0));
        if (empty($activeAllowedCategories)) {
            $activeAllowedCategories = ['INFORMASI', 'KELUHAN'];
        }

        // FASE 1: Distribusi Berimbang 7 Layanan Baku & Kategori Terpilih (plus Ceklis Sub-Kategori & Kluster Week)
        if ($activeMode === 'layanan') {
            $orderedLayananList = array_keys($serviceTargets);
            usort($orderedLayananList, fn($a, $b) => ($serviceTargets[$b] ?? 0) <=> ($serviceTargets[$a] ?? 0));
            $maxSvcTarget = !empty($serviceTargets) ? max($serviceTargets) : 1;

            for ($slot = 1; $slot <= $maxSvcTarget; $slot++) {
                foreach ($orderedLayananList as $svc) {
                    $svcTarget = $serviceTargets[$svc] ?? 0;
                    if ($slot > $svcTarget) continue;

                    foreach ($normalQaNames as $qaName) {
                        if (($serviceCountPerQa[$qaName][$svc] ?? 0) >= $svcTarget) continue;
                        if ($allocatedPerQa[$qaName]['TOTAL'] >= $dailyTotalPerQa) continue;

                        // Hanya ambil kategori yang kuotanya > 0 dan masih memiliki defisit kuota QA ini
                        $candidateCats = [];
                        foreach ($activeAllowedCategories as $c) {
                            $cTarget = $categoryTargets[$c] ?? 0;
                            $cAlloc = $allocatedPerQa[$qaName][$c] ?? 0;
                            if ($cAlloc < $cTarget) {
                                $candidateCats[] = ['cat' => $c, 'deficit' => $cTarget - $cAlloc];
                            }
                        }
                        usort($candidateCats, fn($a, $b) => $b['deficit'] <=> $a['deficit']);
                        $orderedCats = array_map(fn($item) => $item['cat'], $candidateCats);
                        if (empty($orderedCats)) {
                            if ($svcSum > $catSum && ($allocatedPerQa[$qaName]['TOTAL'] ?? 0) >= $catSum) {
                                $orderedCats = $activeAllowedCategories;
                            } else {
                                continue;
                            }
                        }

                        // Prioritas bertingkat sesuai pengaturan CSO & Klaster
                        $allow2xForSvc = $explicitCsoMode !== null
                            ? ($explicitCsoMode >= 2)
                            : ($isScheme197 ? ($getMaxCsoForService($svc) >= 2) : ($weeklyCsoMode >= 2));

                        $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, $strictSubCategory, false, false, 1);
                        if (!$picked && !$strictCluster) {
                            $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, $strictSubCategory, false, true, 1);
                        }
                        if (!$picked && $allow2xForSvc) {
                            $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, $strictSubCategory, true, !$strictCluster, 1);
                        }

                        if ($picked) {
                            [$cand, $cat, $lay, $idx] = $picked;
                            $commitPick($qaName, $cand, $cat, $lay, $idx);
                        }
                    }
                }
            }
        } else {
            // Mode Kategori: Hanya kategori dengan target > 0 (layanan mengikuti batas 7 Layanan jika diaktifkan, atau bebas semua layanan)
            foreach ($activeAllowedCategories as $cat) {
                $catTarget = $categoryTargets[$cat] ?? 0;
                if ($catTarget <= 0) continue;

                $prefServices = $serviceDiversityPref[$cat] ?? ['INBOUND', 'MYICON', 'SOSMED', 'EMAIL', 'DIGI DM', 'OUTBOND', 'BACK OFFICE'];
                $allowedSvcList = $enforceServiceCaps
                    ? array_values(array_filter($prefServices, fn($s) => (int)($serviceTargets[$s] ?? 0) > 0))
                    : $prefServices;
                if (empty($allowedSvcList)) continue;

                for ($slot = 1; $slot <= $catTarget; $slot++) {
                    foreach ($normalQaNames as $qaName) {
                        if (($allocatedPerQa[$qaName][$cat] ?? 0) >= $catTarget) continue;
                        if ($allocatedPerQa[$qaName]['TOTAL'] >= $dailyTotalPerQa) continue;

                        $orderedServices = $allowedSvcList;
                        usort($orderedServices, function ($s1, $s2) use ($serviceCountPerQa, $serviceTargets, $qaName) {
                            $def1 = ($serviceTargets[$s1] ?? 0) - ($serviceCountPerQa[$qaName][$s1] ?? 0);
                            $def2 = ($serviceTargets[$s2] ?? 0) - ($serviceCountPerQa[$qaName][$s2] ?? 0);
                            if ($def1 !== $def2) return $def2 <=> $def1;
                            return ($serviceCountPerQa[$qaName][$s1] ?? 0) <=> ($serviceCountPerQa[$qaName][$s2] ?? 0);
                        });

                        $allow2xCat = $explicitCsoMode !== null
                            ? ($explicitCsoMode >= 2)
                            : ($isScheme197 || ($weeklyCsoMode >= 2));

                        $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, $strictSubCategory, false, false, 1);
                        if (!$picked && !$strictCluster) {
                            $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, $strictSubCategory, false, true, 1);
                        }
                        if (!$picked && $allow2xCat) {
                            $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, $strictSubCategory, true, !$strictCluster, 1);
                        }

                        if ($picked) {
                            [$cand, $c, $lay, $idx] = $picked;
                            $commitPick($qaName, $cand, $c, $lay, $idx);
                        }
                    }
                }
            }
        }

        // FASE 2: Safety Backfill (Menjaga ketat batas kuota Layanan, Kategori, & Ceklis Sub-Kategori; hanya melonggarkan klaster/2x jika diizinkan)
        $activeServiceList = $enforceServiceCaps
            ? array_values(array_filter($allLayananList, fn($s) => (int)($serviceTargets[$s] ?? 0) > 0))
            : $allLayananList;
        if (empty($activeServiceList)) {
            $activeServiceList = $enforceServiceCaps ? [] : $allLayananList;
        }
        for ($safetyPass = 1; $safetyPass <= 3; $safetyPass++) {
            $allowCross = !$strictCluster && ($safetyPass >= 2);
            $allowDailyFlex = false; // Patuhi kuota 7 Layanan secara ketat jika diaktifkan
            $allowOpt2x = ($safetyPass >= 3) && ($explicitCsoMode !== null ? ($explicitCsoMode >= 2) : ($weeklyCsoMode >= 2 || ($isScheme197 && $enforceServiceCaps)));
            $maxToday = 1; // Ketat: max 1 tiket per CSO per hari
            $anyAssigned = false;

            foreach ($normalQaNames as $qaName) {
                while ($allocatedPerQa[$qaName]['TOTAL'] < $dailyTotalPerQa) {
                    $deficitCats = array_values(array_filter($activeAllowedCategories, fn($c) => ($allocatedPerQa[$qaName][$c] ?? 0) < ($categoryTargets[$c] ?? 0)));
                    $catsToTry = !empty($deficitCats)
                        ? $deficitCats
                        : (($enforceServiceCaps && $svcSum > $catSum && ($allocatedPerQa[$qaName]['TOTAL'] ?? 0) >= $catSum) ? $activeAllowedCategories : []);
                    if (empty($catsToTry)) break;

                    $eligibleSvcs = array_values(array_filter($activeServiceList, fn($s) => $canAssignServiceForQa($qaName, $s, $allowDailyFlex)));
                    if (empty($eligibleSvcs)) break;

                    usort($eligibleSvcs, function ($s1, $s2) use ($serviceCountPerQa, $serviceTargets, $qaName) {
                        $def1 = ($serviceTargets[$s1] ?? 0) - ($serviceCountPerQa[$qaName][$s1] ?? 0);
                        $def2 = ($serviceTargets[$s2] ?? 0) - ($serviceCountPerQa[$qaName][$s2] ?? 0);
                        if ($def1 !== $def2) return $def2 <=> $def1;
                        return ($serviceCountPerQa[$qaName][$s1] ?? 0) <=> ($serviceCountPerQa[$qaName][$s2] ?? 0);
                    });

                    $picked = $findBestCandidate($qaName, $catsToTry, $eligibleSvcs, $selectedSubCategories, $strictSubCategory, $allowOpt2x, $allowCross, $maxToday, $allowDailyFlex);
                    if (!$picked) break;

                    [$cand, $cat, $lay, $idx] = $picked;
                    $commitPick($qaName, $cand, $cat, $lay, $idx);
                    $anyAssigned = true;
                }
            }

            if (!$anyAssigned && $safetyPass >= 2) break;
        }

        DB::beginTransaction();
        try {
            if ($clearExistingForDay) {
                SamplingAssignment::where('sampling_period_id', $period->id)
                    ->whereDate('assigned_at', $targetDateString)
                    ->where('status', 'ASSIGNED')
                    ->update(['status' => 'CANCELLED']);
            }

            // Deduplicate records on [sampling_period_id, ticket_id]
            $uniqueRecords = [];
            foreach ($recordsToInsert as $rec) {
                $uniqueKey = $rec['sampling_period_id'] . '_' . $rec['ticket_id'];
                if (!isset($uniqueRecords[$uniqueKey])) {
                    $uniqueRecords[$uniqueKey] = $rec;
                }
            }
            $recordsToInsert = array_values($uniqueRecords);

            // Jika tiket yang akan di-assign sebelumnya berstatus CANCELLED (misal akibat tarik tiket SPV),
            // hidupkan kembali (revive) menjadi ASSIGNED dengan penugasan QA & layanan terbaru
            $ticketIdsToAssign = array_column($recordsToInsert, 'ticket_id');
            $cancelledExisting = SamplingAssignment::where('sampling_period_id', $period->id)
                ->whereIn('ticket_id', $ticketIdsToAssign)
                ->where('status', 'CANCELLED')
                ->get()
                ->keyBy('ticket_id');

            $newRecords = [];
            foreach ($recordsToInsert as $rec) {
                $tId = $rec['ticket_id'];
                if (isset($cancelledExisting[$tId])) {
                    $existingAsgn = $cancelledExisting[$tId];
                    $existingAsgn->update([
                        'evaluator_name'     => $rec['evaluator_name'],
                        'icrm_ticket_id'     => $rec['icrm_ticket_id'] ?? null,
                        'ichat_ticket_id'    => $rec['ichat_ticket_id'] ?? null,
                        'omni_ticket_id'     => $rec['omni_ticket_id'] ?? null,
                        'agent_id'           => $rec['agent_id'],
                        'service_id'         => $rec['service_id'],
                        'site_id'            => $rec['site_id'],
                        'channel'            => $rec['channel'],
                        'category_name'      => $rec['category_name'],
                        'sub_category_name'  => $rec['sub_category_name'] ?? null,
                        'customer_name'      => $rec['customer_name'] ?? null,
                        'customer_type'      => $rec['customer_type'] ?? null,
                        'customer_idpel'     => $rec['customer_idpel'] ?? null,
                        'customer_phone'     => $rec['customer_phone'] ?? null,
                        'cso_classification' => $rec['cso_classification'],
                        'is_naker_verified'  => $rec['is_naker_verified'],
                        'assignment_type'    => $rec['assignment_type'],
                        'is_extra_quota'     => $rec['is_extra_quota'],
                        'valid_until'        => $rec['valid_until'],
                        'status'             => 'ASSIGNED',
                        'assessment_id'      => $rec['assessment_id'],
                        'score_ca'           => null,
                        'fcr'                => null,
                        'notes'              => $rec['notes'],
                        'assigned_at'        => $rec['assigned_at'],
                        'started_at'         => null,
                        'completed_at'       => null,
                        'hold_at'            => null,
                        'abandoned_at'       => null,
                        'quota_request_id'   => null,
                        'updated_at'         => $now,
                    ]);
                } else {
                    $newRecords[] = $rec;
                }
            }

            foreach (array_chunk($newRecords, 500) as $chunk) {
                SamplingAssignment::insertOrIgnore($chunk);
            }

            SamplingTargetEngineService::syncActuals($periodCode);

            // Update tickets_distributed_count on SamplingQaAttendance
            foreach ($qaNames as $allocatedQaName) {
                $actualAssignedToday = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->whereDate('assigned_at', $targetDateString)
                    ->where(function($q) use ($allocatedQaName) {
                        $clean = str_replace(' ', '.', strtoupper(trim($allocatedQaName)));
                        $withSpace = str_replace('.', ' ', strtoupper(trim($allocatedQaName)));
                        $q->where('evaluator_name', $allocatedQaName)
                          ->orWhere('evaluator_name', $clean)
                          ->orWhere('evaluator_name', $withSpace);
                    })
                    ->where('status', '!=', 'CANCELLED')
                    ->count();

                SamplingQaAttendance::where('sampling_period_id', $period->id)
                    ->where(function($q) use ($allocatedQaName) {
                        $clean = str_replace(' ', '.', strtoupper(trim($allocatedQaName)));
                        $withSpace = str_replace('.', ' ', strtoupper(trim($allocatedQaName)));
                        $q->where('evaluator_name', $allocatedQaName)
                          ->orWhere('evaluator_name', $clean)
                          ->orWhere('evaluator_name', $withSpace);
                    })
                    ->whereDate('work_date', $targetDateString)
                    ->update(['tickets_distributed_count' => $actualAssignedToday]);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'period'                  => $periodCode,
            'distribution_mode'       => 'CUSTOM_DAILY_SERVICE_AND_CATEGORY_QUOTA',
            'active_mode'             => $activeMode,
            'target_date'             => $targetDateString,
            'active_week'             => $activeWeekKey,
            'weekly_cso_mode'         => $weeklyCsoMode,
            'strict_sub_category'     => $strictSubCategory,
            'respect_service_targets' => $respectServiceTargets,
            'strict_cluster'          => $strictCluster,
            'exception_qas'           => array_keys($exceptionQaNames),
            'selected_sub_categories' => $selectedSubCategories,
            'allocated_sub_categories'=> $allocatedSubCategories,
            'service_targets'         => $serviceTargets,
            'category_targets'        => $categoryTargets,
            'is_scheme_197'           => $isScheme197,
            'service_weekly_usage'    => $weeklyServiceCountPerQa,
            'service_monthly_usage'   => $monthlyServiceCountPerQa,
            'rules' => [
                'service_targets'   => $serviceTargets,
                'composition'       => $categoryTargets,
                'total_per_qa'      => $dailyTotalPerQa,
                'max_agent_per_qa'  => self::MAX_PER_AGENT_PER_QA_MONTHLY,
                'cso_policy'        => ['mandatory' => 1, 'optional_max' => 2, 'forbid_third' => true],
                'service_schema_197'=> self::SERVICE_QUOTA_SCHEMA_197,
            ],
            'total_inserted'        => count($recordsToInsert),
            'qa_allocations'        => $allocatedPerQa,
            'qa_service_allocations'=> $serviceCountPerQa,
        ];
    }

    /**
     * SPV Extra Quota Grant (Rule 1):
     * Grants $extraCount additional tickets to $evaluatorName with 1-day (24-hour) expiration.
     */
    public static function grantExtraQuota(
        string $periodCode,
        string $evaluatorName,
        int $extraCount = 5,
        ?string $reason = null,
        ?int $requestId = null,
        string|array|null $targetCategory = null,
        ?string $targetDateStr = null
    ): array {
        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        $smgSite = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $smgSiteId = $smgSite?->id;

        $validUntil = now()->addHours(24);
        $now = now();

        // Normalisasi Target Multi-Kategori (dukungan array atau string comma-separated):
        $targetCats = [];
        if (is_array($targetCategory)) {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', $targetCategory)));
        } elseif (is_string($targetCategory) && trim($targetCategory) !== '') {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', explode(',', $targetCategory))));
        }
        $targetCats = array_values(array_filter($targetCats, fn($c) => $c !== 'ALL'));
        $targetCatUpper = !empty($targetCats) ? implode(', ', $targetCats) : null;

        // Tentukan Target Tanggal Sampling H-1 untuk Kuota Tambahan SPV:
        // Prioritas: parameter targetDateStr -> tanggal transaksi pool terbaru + 1 hari -> hari ini
        if (!empty($targetDateStr)) {
            $targetDateCarbon = Carbon::parse($targetDateStr);
        } else {
            $latestTx = CaAssessment::where('source', 'CRM_RAW')
                ->where(function($q) use ($periodCode) {
                    $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
                      ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
                })
                ->whereNotNull('transaction_at')
                ->max('transaction_at');
            if ($latestTx) {
                $txC = Carbon::parse($latestTx);
                // Jika transaksi hari Jumat, target hari Senin (+3 hari) atau Sabtu (+1 hari)
                $targetDateCarbon = ($txC->dayOfWeek === Carbon::FRIDAY) ? $txC->copy()->addDays(3) : $txC->copy()->addDay();
            } else {
                $targetDateCarbon = now();
            }
        }

        // Aturan Baku KETAT H-1 (Strict H-1 Rule):
        // Hari Senin: toleransi 3 hari (Jumat, Sabtu, Minggu)
        // Hari Biasa: toleransi KETAT 1 hari (Strict H-1)
        $allowedMaxPastDays = ($targetDateCarbon->dayOfWeek === Carbon::MONDAY) ? 3 : 1;
        $earliestAllowedDate = $targetDateCarbon->copy()->subDays($allowedMaxPastDays)->startOfDay()->format('Y-m-d H:i:s');
        $latestAllowedDate = $targetDateCarbon->copy()->subDay()->endOfDay()->format('Y-m-d H:i:s'); // Maksimal H-1 (Hari sama / masa depan dieliminasi)

        $activeAgents = Agent::where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->get();
        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::all();
        }

        // Fetch already assigned tickets in this period & track CSO identities assigned today + monthly per evaluator
        $existingAssignments = SamplingAssignment::with(['assessment', 'agent'])->where('sampling_period_id', $period->id)->get();
        $assignedTicketIds = [];
        $assignedAssessmentIds = [];
        $agentsAssignedToday = [];
        $qaCsoMonthlyCounts = [];

        $resolveExtraCsoKeys = function($obj, ?int $agId = null) use ($activeAgents): array {
            $ag = $agId ? $activeAgents->firstWhere('id', $agId) : ($obj->agent ?? null);
            return self::getCsoIdentityKeys(
                $ag?->nik ?? ($obj->employee_id ?? null),
                $ag?->name ?? ($obj->agent_name ?? null),
                $agId
            );
        };

        foreach ($existingAssignments as $ea) {
            if (!empty($ea->ticket_id)) $assignedTicketIds[trim((string)$ea->ticket_id)] = true;
            if (!empty($ea->assessment_id)) $assignedAssessmentIds[$ea->assessment_id] = true;

            if ($ea->assessment) {
                $assignedAssessmentIds[$ea->assessment->id] = true;
                if (!empty($ea->assessment->ticket_id)) $assignedTicketIds[trim((string)$ea->assessment->ticket_id)] = true;
                if (!empty($ea->assessment->idca)) $assignedTicketIds[trim((string)$ea->assessment->idca)] = true;
                $b = self::resolveBakuTicketInfo($ea->assessment);
                if (!empty($b['canonical_id'])) $assignedTicketIds[$b['canonical_id']] = true;
                if (!empty($b['icrm_id'])) $assignedTicketIds[$b['icrm_id']] = true;
                if (!empty($b['ichat_id'])) $assignedTicketIds[$b['ichat_id']] = true;
                if (!empty($b['omni_id'])) $assignedTicketIds[$b['omni_id']] = true;
            }

            if ($ea->status !== 'CANCELLED') {
                $eaKeys = $resolveExtraCsoKeys($ea, $ea->agent_id);
                if ($ea->assigned_at && $ea->assigned_at->isSameDay($targetDateCarbon)) {
                    foreach ($eaKeys as $k) {
                        $agentsAssignedToday[$k] = ($agentsAssignedToday[$k] ?? 0) + 1;
                    }
                }
                if (strcasecmp(trim((string)$ea->evaluator_name), trim((string)$evaluatorName)) === 0) {
                    foreach ($eaKeys as $k) {
                        $qaCsoMonthlyCounts[$k] = ($qaCsoMonthlyCounts[$k] ?? 0) + 1;
                    }
                }
            }
        }

        // Get unassigned raw CRM assessments (strictly excluding TIDAK ADA RESPON, DUMMY/TEST, Jakarta site, and lampau tickets)
        $candidateQuery = CaAssessment::where('source', 'CRM_RAW')
            ->with(['category', 'subCategory'])
            ->where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)->orWhereNull('site_id');
                } else {
                    $q->where('site_id', 1)->orWhereNull('site_id');
                }
            })
            ->where(function($q) {
                $q->where('agent_name', 'not like', '%.01%')
                  ->where('agent_name', 'not like', '%CSO.01%')
                  ->where('agent_name', 'not like', '%CSO 01%')
                  ->where('agent_name', 'not like', '%OB.01%')
                  ->where('agent_name', 'not like', '%OB 01%')
                  ->where('agent_name', 'not like', '%BO.01%')
                  ->where('agent_name', 'not like', '%BO 01%')
                  ->where('agent_name', 'not like', '%AS.01%')
                  ->where('agent_name', 'not like', '%JKT%')
                  ->where('agent_name', 'not like', '%JAKARTA%')
                  ->where('agent_name', 'not like', '%NOC%')
                  ->where('agent_name', 'not like', '%NGAOSS%')
                  ->where('agent_name', 'not like', '%RSBS-INT%');
            })
            ->where(function ($q) {
                $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
            })
            ->where(function ($q) {
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
                self::applyExcludeNgaossTicketFilter($q, 'icrm_ticket_id', true);
            })
            ->where(function($q) use ($earliestAllowedDate, $latestAllowedDate) {
                $q->whereBetween('transaction_at', [$earliestAllowedDate, $latestAllowedDate])
                  ->orWhere(function($sub) use ($earliestAllowedDate, $latestAllowedDate) {
                      $sub->whereNull('transaction_at')
                          ->whereBetween('measurement_at', [$earliestAllowedDate, $latestAllowedDate]);
                  });
            })
            ->where(function($q) {
                $q->whereNull('summary')
                  ->orWhere(function($sq) {
                      $sq->where('summary', 'not like', '%TIDAK ADA RESPON%')
                         ->where('summary', 'not like', '%NO RESPONSE%')
                         ->where('summary', 'not like', '%NO RESPON%')
                         ->where('summary', 'not like', '%TIDAK RESPON%')
                         ->where('summary', 'not like', '%DUMMY%')
                         ->where('summary', 'not like', '%TEST%');
                  });
            })
            ->whereDoesntHave('subCategory', function($sq) {
                $sq->where('name', 'like', '%TIDAK ADA RESPON%')
                   ->orWhere('name', 'like', '%NO RESPONSE%')
                   ->orWhere('name', 'like', '%NO RESPON%')
                   ->orWhere('name', 'like', '%TIDAK RESPON%');
            });

        $candidates = $candidateQuery->get()->shuffle();

        $seenCandidates = [];
        $eliminationLookup = self::getEliminationLookup();
        $nakerCachesExtra = NakerVerificationService::loadNakerCaches();

        $availableCandidates = $candidates->filter(function($asm) use ($assignedTicketIds, $assignedAssessmentIds, &$seenCandidates, $eliminationLookup, $targetCatUpper, $nakerCachesExtra, $targetDateCarbon, $periodCode, $allowedMaxPastDays) {
            $bakuInfo = self::resolveBakuTicketInfo($asm);
            $canonicalTid = $bakuInfo['canonical_id'];
            $tid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");
            if (
                isset($assignedTicketIds[$canonicalTid]) ||
                isset($assignedTicketIds[$tid]) ||
                isset($assignedAssessmentIds[$asm->id]) ||
                isset($seenCandidates[$canonicalTid]) ||
                isset($seenCandidates[$tid])
            ) {
                return false;
            }
            if (self::isEliminatedTicket($asm, $eliminationLookup)) {
                return false;
            }
            if (!self::isValidHumanAgentTicket($asm)) {
                return false;
            }

            // Validasi ketat kesesuaian data tiket dan layanan Master NAKER agen
            [$isValidNaker, $valSvcId, $valChan, $valEmpId] = self::validateCandidateAgainstMasterNaker($asm, $nakerCachesExtra);
            if (!$isValidNaker) {
                return false;
            }
            $asm->validated_service_id = $valSvcId;
            $asm->validated_channel = $valChan;
            $asm->validated_employee_id = $valEmpId;

            // Exclude dummy or test tickets
            $tidUpper = strtoupper($tid);
            $summaryUpper = strtoupper((string)($asm->summary ?? ''));
            $agentUpper = strtoupper((string)($asm->agent_name ?? ''));
            if (
                str_contains($tidUpper, 'DUMMY') ||
                str_contains($tidUpper, 'TEST') ||
                str_contains($summaryUpper, 'DUMMY') ||
                str_contains($summaryUpper, 'TEST TIKET') ||
                str_contains($summaryUpper, 'TIKET DUMMY') ||
                str_contains($summaryUpper, 'UJI COBA') ||
                str_contains($agentUpper, 'DUMMY') ||
                str_contains($agentUpper, 'TEST')
            ) {
                return false;
            }

            // Validasi kelayakan tanggal transaksi untuk mitigasi kuota harian (cegah tiket terpaut lampau)
            [$isValidDate, $daysGap, $dateTier] = self::evaluateTransactionDateForSampling(
                $asm,
                $targetDateCarbon->format('Y-m-d'),
                $periodCode,
                $allowedMaxPastDays
            );
            if (!$isValidDate) {
                return false;
            }
            $asm->sampling_date_tier = $dateTier;

            // Target Category Filter (Multi-kategori)
            if (!empty($targetCats)) {
                $cat = self::resolveCategoryName($asm);
                if (!in_array(strtoupper($cat), $targetCats)) {
                    return false;
                }
            }

            $seenCandidates[$canonicalTid] = true;
            $seenCandidates[$tid] = true;
            return true;
        });

        if ($availableCandidates->isEmpty()) {
            if (!empty($targetCats)) {
                $catListStr = implode(', ', $targetCats);
                throw new \Exception("Tiket transaksi mentah CRM di pool cadangan untuk kategori [{$catListStr}] yang memenuhi aturan tanggal harian (H-1 / maksimal {$allowedMaxPastDays} hari) tidak tersedia atau sudah habis. Silakan gunakan kategori lain atau unggah berkas raw CRM baru.");
            }
            throw new \Exception("Tiket transaksi mentah CRM di pool cadangan yang memenuhi aturan tanggal harian (H-1 / maksimal {$allowedMaxPastDays} hari) tidak mencukupi untuk tambahan kuota. Silakan setor berkas raw CRM baru.");
        }

        // Target kuota per kategori (Multi-kategori balancing & presisi):
        $effectiveTargetCats = !empty($targetCats) ? $targetCats : [];
        if (empty($effectiveTargetCats)) {
            $distinctCats = $availableCandidates->map(fn($a) => self::resolveCategoryName($a))->unique()->values()->all();
            $effectiveTargetCats = !empty($distinctCats) ? $distinctCats : ['INFORMASI', 'GANGGUAN', 'KELUHAN', 'PERMOHONAN'];
        }

        $quotaPerCategory = [];
        $numCats = count($effectiveTargetCats);
        $basePerCat = intdiv($extraCount, $numCats);
        $remainder = $extraCount % $numCats;

        foreach ($effectiveTargetCats as $idx => $tc) {
            $quotaPerCategory[$tc] = $basePerCat + ($idx < $remainder ? 1 : 0);
        }

        // Track current channel count for this evaluator
        $currentEvaluatorChannels = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where('evaluator_name', $evaluatorName)
            ->selectRaw('channel, count(*) as cnt')
            ->groupBy('channel')
            ->pluck('cnt', 'channel')
            ->toArray();

        // Sort candidates PER KATEGORI agar kanal prioritas (iChat/Digilive) tidak memonopoli kategori lain
        $sortedCandidatesByCat = [];
        foreach ($effectiveTargetCats as $tc) {
            $catCandidates = $availableCandidates->filter(fn($a) => strtoupper(self::resolveCategoryName($a)) === strtoupper($tc));
            $sorted = $catCandidates->map(function($asm) use ($currentEvaluatorChannels) {
                $chan = self::resolveChannel($asm->source_layanan ?: $asm->source_ca);
                $hashtag = strtoupper((string)($asm->hashtag ?? ''));
                $sourceFile = strtoupper((string)($asm->source_file ?? ''));
                $sourceLay = strtoupper((string)($asm->source_layanan ?? ''));

                // Klasifikasi Prioritas Kanal:
                // Tier 1: iChat (MyIcon+ LiveChat)
                // Tier 2: Digilive Omni (Live Chat DM Omni)
                // Tier 3: Kanal lain (Inbound, Email, Outbound, Socmed, Back Office)
                $isIchat = str_contains($hashtag, '#ICHAT') || str_contains($sourceFile, 'ICHAT') || str_contains($sourceLay, 'ICHAT') || str_contains($sourceLay, 'MYICON') || !empty($asm->ichat_ticket_id);
                $isDigilive = ($chan === 'Digilive') || str_contains($sourceLay, 'DIGILIVE') || str_contains($sourceLay, 'DIGI DM') || str_contains($hashtag, '#OMNI');

                $priorityTier = $isIchat ? 1 : ($isDigilive ? 2 : 3);
                $cnt = $currentEvaluatorChannels[$chan] ?? 0;

                return [
                    'asm'           => $asm,
                    'chan'          => $chan,
                    'priority_tier' => $priorityTier,
                    'chan_count'    => $cnt,
                    'date_tier'     => $asm->sampling_date_tier ?? 1,
                    'rand'          => mt_rand(1, 10000),
                ];
            })->sort(function($a, $b) {
                // 1. Prioritas Kanal (Tier 1: iChat -> Tier 2: Digilive Omni -> Tier 3: Lainnya)
                if ($a['priority_tier'] !== $b['priority_tier']) {
                    return $a['priority_tier'] <=> $b['priority_tier'];
                }
                // 2. Date Tier (H-1 terlebih dahulu)
                if ($a['date_tier'] !== $b['date_tier']) {
                    return $a['date_tier'] <=> $b['date_tier'];
                }
                // 3. Random within tier
                return $a['rand'] <=> $b['rand'];
            })->values();

            $sortedCandidatesByCat[$tc] = $sorted;
        }

        $recordsToInsert = [];
        $granted = 0;
        $grantedPerCat = array_fill_keys($effectiveTargetCats, 0);

        // Strict anti-double sampling: maksimal 1 tiket per CSO per hari, & patuhi batas bulanan QA + layanan aktif
        $periodSvcCaps = $period->daily_service_composition ?: self::DAILY_SERVICE_TARGETS;
        $hasActiveSvcFilter = array_sum(array_map('intval', $periodSvcCaps)) > 0;

        for ($svcFilterPass = 1; $svcFilterPass <= 2; $svcFilterPass++) {
            if ($granted >= $extraCount) break;
            if ($svcFilterPass === 2 && !$hasActiveSvcFilter) break;

            $progressMade = true;
            while ($progressMade && $granted < $extraCount) {
                $progressMade = false;
                foreach ($effectiveTargetCats as $tc) {
                    if ($granted >= $extraCount) break;
                    if ($grantedPerCat[$tc] >= $quotaPerCategory[$tc]) {
                        continue;
                    }

                    $cList = $sortedCandidatesByCat[$tc] ?? collect();
                    foreach ($cList as $idx => $candObj) {
                        $asm = $candObj['asm'];
                        $bakuInfo = self::resolveBakuTicketInfo($asm);
                        $canonicalTid = $bakuInfo['canonical_id'];
                        $rawTid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");

                        // Jangan ambil jika sudah di-assign di pass sebelumnya
                        if (isset($assignedTicketIds[$canonicalTid]) || isset($assignedTicketIds[$rawTid]) || isset($assignedAssessmentIds[$asm->id])) {
                            continue;
                        }

                        $candAgId = $asm->agent_id ?: ($activeAgents->first()->id ?? 1);
                        $candCsoKeys = $resolveExtraCsoKeys($asm, $candAgId);
                        $layanan = self::resolveLayanan($asm, $nakerCachesExtra);

                        // Pada pass 1 hormati layanan yang aktif (> 0) di Skema 197 (blokir Sosmed/BO/OB/DigiDM jika 0)
                        if ($svcFilterPass === 1 && $hasActiveSvcFilter && (int)($periodSvcCaps[$layanan] ?? 0) <= 0) {
                            continue;
                        }

                        // Ketat: maksimal 1x CSO per hari & hormati cap per QA (MYICON 1x, lainnya 2x)
                        $maxTodayForCso = 0;
                        $maxMonthlyQaForCso = 0;
                        foreach ($candCsoKeys as $ck) {
                            if (($agentsAssignedToday[$ck] ?? 0) > $maxTodayForCso) $maxTodayForCso = $agentsAssignedToday[$ck];
                            if (($qaCsoMonthlyCounts[$ck] ?? 0) > $maxMonthlyQaForCso) $maxMonthlyQaForCso = $qaCsoMonthlyCounts[$ck];
                        }
                        $maxCsoCap = isset(self::SERVICE_QUOTA_SCHEMA_197[$layanan]) && $hasActiveSvcFilter
                            ? (int)self::SERVICE_QUOTA_SCHEMA_197[$layanan]['max_per_cso']
                            : self::MAX_PER_AGENT_PER_QA_MONTHLY;
                        if ($maxTodayForCso >= 1 || $maxMonthlyQaForCso >= $maxCsoCap) {
                            continue;
                        }

                        $channel = $candObj['chan'];
                        $tid = $canonicalTid;
                        $catName = self::resolveCategoryName($asm);

                        $refNotes = ["Layanan: {$layanan}"];
                        if (!empty($bakuInfo['icrm_id']) && self::isValidIcrmTicketId($bakuInfo['icrm_id']) && $bakuInfo['baku_type'] !== 'ICRM') {
                            $refNotes[] = "Ref iCRM: {$bakuInfo['icrm_id']}";
                        }

                        $catTag = !empty($targetCats) ? " [Kategori: {$catName}]" : "";
                        $spvPrefix = $reason ? "Kuota Tambahan SPV (1 Hari){$catTag}: {$reason}" : "Kuota Tambahan SPV (1 Hari){$catTag}";
                        $fullNotes = self::buildAssignmentNotes($layanan, $bakuInfo, $asm, $spvPrefix);

                        $recordsToInsert[] = [
                            'sampling_period_id' => $period->id,
                            'ticket_id'          => $tid,
                            'icrm_ticket_id'     => $bakuInfo['icrm_id'] ?? ($asm->icrm_ticket_id ?? null),
                            'ichat_ticket_id'    => $bakuInfo['ichat_id'] ?? ($asm->ichat_ticket_id ?? null),
                            'omni_ticket_id'     => $bakuInfo['omni_id'] ?? ($asm->omni_id ?? null),
                            'agent_id'           => $candAgId,
                            'evaluator_name'     => $evaluatorName,
                            'service_id'         => $asm->validated_service_id ?: $asm->service_id,
                            'site_id'            => $smgSiteId,
                            'channel'            => $asm->validated_channel ?: ($bakuInfo['is_digilive'] ? 'Digilive' : $channel),
                            'category_name'      => $catName,
                            'sub_category_name'  => self::resolveSubCategoryName($asm),
                            'customer_name'      => $asm->customer_name ?: null,
                            'customer_type'      => $bakuInfo['customer_type'] ?? ($asm->customer_type ?? null),
                            'customer_idpel'     => $bakuInfo['customer_idpel'] ?? ($asm->customer_idpel ?? null),
                            'customer_phone'     => $asm->customer_phone ?: null,
                            'cso_classification' => 'VERIFIED_NAKER',
                            'is_naker_verified'  => true,
                            'assignment_type'    => 'ADDITIONAL',
                            'is_extra_quota'     => true,
                            'valid_until'        => $validUntil,
                            'status'             => 'ASSIGNED',
                            'assessment_id'      => $asm->id,
                            'score_ca'           => null,
                            'fcr'                => null,
                            'notes'              => $fullNotes,
                            'assigned_at'        => $now,
                            'started_at'         => null,
                            'completed_at'       => null,
                            'hold_at'            => null,
                            'abandoned_at'       => null,
                            'quota_request_id'   => $requestId,
                            'created_at'         => $now,
                            'updated_at'         => $now,
                        ];

                        $assignedTicketIds[$canonicalTid] = true;
                        $assignedTicketIds[$rawTid] = true;
                        $assignedAssessmentIds[$asm->id] = true;
                        foreach ($candCsoKeys as $ck) {
                            $agentsAssignedToday[$ck] = ($agentsAssignedToday[$ck] ?? 0) + 1;
                            $qaCsoMonthlyCounts[$ck] = ($qaCsoMonthlyCounts[$ck] ?? 0) + 1;
                        }
                        $currentEvaluatorChannels[$channel] = ($currentEvaluatorChannels[$channel] ?? 0) + 1;
                        $granted++;
                        $grantedPerCat[$tc]++;
                        $progressMade = true;

                        $sortedCandidatesByCat[$tc]->forget($idx);
                        break;
                    }
                }
            }
        }

        // Fallback pass: jika kuota belum genap $extraCount, penuhi dari kategori terpilih lainnya
        // tetap mematuhi multi-key CSO identity (maks 1x/CSO/hari & cap bulanan QA) dan layanan aktif.
        if ($granted < $extraCount) {
            for ($svcPass = 1; $svcPass <= 2; $svcPass++) {
                if ($granted >= $extraCount) break;
                if ($svcPass === 2 && !$hasActiveSvcFilter) break;
                foreach ($effectiveTargetCats as $tc) {
                    if ($granted >= $extraCount) break;
                    $cList = $sortedCandidatesByCat[$tc] ?? collect();
                    foreach ($cList as $idx => $candObj) {
                        if ($granted >= $extraCount) break;

                        $asm = $candObj['asm'];
                        $bakuInfo = self::resolveBakuTicketInfo($asm);
                        $canonicalTid = $bakuInfo['canonical_id'];
                        $rawTid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");

                        if (isset($assignedTicketIds[$canonicalTid]) || isset($assignedTicketIds[$rawTid]) || isset($assignedAssessmentIds[$asm->id])) {
                            continue;
                        }

                        $candAgId = $asm->agent_id ?: ($activeAgents->first()->id ?? 1);
                        $candCsoKeys = $resolveExtraCsoKeys($asm, $candAgId);
                        $layanan = self::resolveLayanan($asm, $nakerCachesExtra);
                        if ($svcPass === 1 && $hasActiveSvcFilter && (int)($periodSvcCaps[$layanan] ?? 0) <= 0) {
                            continue;
                        }

                        $maxTodayForCso = 0;
                        $maxMonthlyQaForCso = 0;
                        foreach ($candCsoKeys as $ck) {
                            if (($agentsAssignedToday[$ck] ?? 0) > $maxTodayForCso) $maxTodayForCso = $agentsAssignedToday[$ck];
                            if (($qaCsoMonthlyCounts[$ck] ?? 0) > $maxMonthlyQaForCso) $maxMonthlyQaForCso = $qaCsoMonthlyCounts[$ck];
                        }
                        $maxCsoCap = isset(self::SERVICE_QUOTA_SCHEMA_197[$layanan]) && $hasActiveSvcFilter
                            ? (int)self::SERVICE_QUOTA_SCHEMA_197[$layanan]['max_per_cso']
                            : self::MAX_PER_AGENT_PER_QA_MONTHLY;
                        if ($maxTodayForCso >= 1 || $maxMonthlyQaForCso >= $maxCsoCap) {
                            continue;
                        }

                        $channel = $candObj['chan'];
                        $tid = $canonicalTid;
                        $catName = self::resolveCategoryName($asm);

                        $catTag = !empty($targetCats) ? " [Kategori: {$catName}]" : "";
                        $spvPrefix = $reason ? "Kuota Tambahan SPV (1 Hari){$catTag}: {$reason}" : "Kuota Tambahan SPV (1 Hari){$catTag}";
                        $fullNotes = self::buildAssignmentNotes($layanan, $bakuInfo, $asm, $spvPrefix);

                        $recordsToInsert[] = [
                            'sampling_period_id' => $period->id,
                            'ticket_id'          => $tid,
                            'icrm_ticket_id'     => $bakuInfo['icrm_id'] ?? ($asm->icrm_ticket_id ?? null),
                            'ichat_ticket_id'    => $bakuInfo['ichat_id'] ?? ($asm->ichat_ticket_id ?? null),
                            'omni_ticket_id'     => $bakuInfo['omni_id'] ?? ($asm->omni_id ?? null),
                            'agent_id'           => $candAgId,
                            'evaluator_name'     => $evaluatorName,
                            'service_id'         => $asm->validated_service_id ?: $asm->service_id,
                            'site_id'            => $smgSiteId,
                            'channel'            => $asm->validated_channel ?: ($bakuInfo['is_digilive'] ? 'Digilive' : $channel),
                            'category_name'      => $catName,
                            'sub_category_name'  => self::resolveSubCategoryName($asm),
                            'customer_name'      => $asm->customer_name ?: null,
                            'customer_type'      => $bakuInfo['customer_type'] ?? ($asm->customer_type ?? null),
                            'customer_idpel'     => $bakuInfo['customer_idpel'] ?? ($asm->customer_idpel ?? null),
                            'customer_phone'     => $asm->customer_phone ?: null,
                            'cso_classification' => 'VERIFIED_NAKER',
                            'is_naker_verified'  => true,
                            'assignment_type'    => 'ADDITIONAL',
                            'is_extra_quota'     => true,
                            'valid_until'        => $validUntil,
                            'status'             => 'ASSIGNED',
                            'assessment_id'      => $asm->id,
                            'score_ca'           => null,
                            'fcr'                => null,
                            'notes'              => $fullNotes,
                            'assigned_at'        => $now,
                            'started_at'         => null,
                            'completed_at'       => null,
                            'hold_at'            => null,
                            'abandoned_at'       => null,
                            'quota_request_id'   => $requestId,
                            'created_at'         => $now,
                            'updated_at'         => $now,
                        ];

                        $assignedTicketIds[$canonicalTid] = true;
                        $assignedTicketIds[$rawTid] = true;
                        $assignedAssessmentIds[$asm->id] = true;
                        foreach ($candCsoKeys as $ck) {
                            $agentsAssignedToday[$ck] = ($agentsAssignedToday[$ck] ?? 0) + 1;
                            $qaCsoMonthlyCounts[$ck] = ($qaCsoMonthlyCounts[$ck] ?? 0) + 1;
                        }
                        $currentEvaluatorChannels[$channel] = ($currentEvaluatorChannels[$channel] ?? 0) + 1;
                        $granted++;
                        $grantedPerCat[$tc]++;

                        $sortedCandidatesByCat[$tc]->forget($idx);
                    }
                }
            }
        }

        DB::beginTransaction();
        try {
            $uniqueRecords = [];
            foreach ($recordsToInsert as $rec) {
                $uniqueKey = $rec['sampling_period_id'] . '_' . $rec['ticket_id'];
                if (!isset($uniqueRecords[$uniqueKey])) {
                    $uniqueRecords[$uniqueKey] = $rec;
                }
            }
            foreach ($uniqueRecords as $rec) {
                SamplingAssignment::updateOrCreate(
                    [
                        'sampling_period_id' => $rec['sampling_period_id'],
                        'ticket_id'          => $rec['ticket_id'],
                    ],
                    $rec
                );
            }

            // Update Quota Request record if provided
            if ($requestId) {
                $req = SamplingQuotaRequest::find($requestId);
                if ($req) {
                    $req->update([
                        'status'         => 'APPROVED',
                        'approved_by'    => auth()->user()?->name ?? 'Supervisor QA',
                        'approved_count' => $granted,
                        'valid_until'    => $validUntil,
                    ]);
                }
            }

            // Sync targets
            $target = SamplingTarget::where('sampling_period_id', $period->id)
                ->where('evaluator_name', $evaluatorName)
                ->first();
            if ($target) {
                $target->increment('target_total', $granted);
                $target->increment('additional_target', $granted);
            }

            SamplingTargetEngineService::syncActuals($periodCode);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'success'          => true,
            'evaluator_name'   => $evaluatorName,
            'granted_count'    => $granted,
            'category'         => $targetCatUpper ?: 'ALL',
            'categories'       => $targetCats,
            'valid_until'      => $validUntil->toIso8601String(),
            'valid_hours'      => 24,
            'message'          => !empty($targetCats)
                ? "+{$granted} tiket ekstra kategori " . implode(' & ', $targetCats) . " untuk {$evaluatorName} berhasil ditambahkan."
                : "+{$granted} tiket ekstra untuk {$evaluatorName} berhasil ditambahkan.",
        ];
    }

    /**
     * Run Full Monthly Auto Distribution Engine (Mandatory 2/CSO/QA + Additional with Channel Balancing)
     */
    public static function runDistribution(string $periodCode = '2026-08', string $siteFilter = 'SMG'): array
    {
        ini_set('memory_limit', '512M');

        $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
        SamplingTargetEngineService::generatePeriodTargets($periodCode);
        $now = now();

        $qaNames = self::getActiveQaNames($period);
        if (empty($qaNames)) {
            throw new \Exception("Belum ada akun QA Evaluator terdaftar.");
        }
        $smgSite = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $smgSiteId = $smgSite?->id;

        $activeAgents = Agent::where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)
                      ->orWhereNull('site_id');
                } else {
                    $q->whereNull('site_id');
                }
            })
            ->where(function($q) {
                $q->where('name', 'not like', '%.01%')
                  ->where('name', 'not like', '%CSO.01%')
                  ->where('name', 'not like', '%OB.01%')
                  ->where('name', 'not like', '%AS.01%');
            })
            ->get();

        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::whereNotIn('name', ['VIA MY ICONNET MOBILE', 'VIA BOTIKA', 'VIA PLN MOBILE', 'VIA NGAOSS', 'SYSTEM', 'BOT'])->get();
        }

        $allAssessments = CaAssessment::where('source', 'CRM_RAW')
            ->with(['category', 'subCategory'])
            ->select(
                'id', 'ticket_id', 'icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'idca', 'agent_id', 'employee_id', 'site_id', 'agent_name',
                'source_layanan', 'source', 'source_ca', 'source_file', 'service_id', 'category_id', 'sub_category_id', 'transaction_at',
                'measurement_at', 'created_at', 'transaction_duration_seconds', 'cso_classification', 'is_naker_verified',
                'summary', 'customer_name', 'customer_type', 'customer_idpel', 'customer_phone', 'hashtag'
            )
            ->where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function($q) use ($periodCode) {
                $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
                  ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
            })
            ->where(function($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)
                      ->orWhereNull('site_id');
                } else {
                    $q->whereNull('site_id');
                }
            })
            ->where(function($q) {
                $q->where('agent_name', 'not like', '%.01%')
                  ->where('agent_name', 'not like', '%CSO.01%')
                  ->where('agent_name', 'not like', '%OB.01%')
                  ->where('agent_name', 'not like', '%AS.01%')
                  ->where('agent_name', 'not like', '%NOC%')
                  ->where('agent_name', 'not like', '%NGAOSS%')
                  ->where('agent_name', 'not like', '%RSBS-INT%');
            })
            ->where(function ($q) {
                $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
            })
            ->where(function ($q) {
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
                self::applyExcludeNgaossTicketFilter($q, 'icrm_ticket_id', true);
            })
            ->where(function ($q) {
                $q->where('is_bad_rating', false)->orWhereNull('is_bad_rating');
            })
            ->where(function ($q) {
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
                self::applyExcludeNgaossTicketFilter($q, 'icrm_ticket_id', true);
            })
            ->get();

        $nakerCachesFull = NakerVerificationService::loadNakerCaches();
        $allAssessments = $allAssessments->filter(function($asm) use ($nakerCachesFull) {
            [$isValidNaker, $valSvcId, $valChan] = self::validateCandidateAgainstMasterNaker($asm, $nakerCachesFull);
            if (!$isValidNaker) return false;
            $asm->validated_service_id = $valSvcId;
            $asm->validated_channel = $valChan;
            return true;
        });

        if ($allAssessments->isEmpty()) {
            throw new \Exception('Tiket transaksi mentah CRM di pool cadangan yang sesuai dengan data penugasan Master NAKER belum tersedia. Silakan lakukan Setor Berkas transaksi CRM (Excel 62 kolom) di Modul 7 terlebih dahulu.');
        }

        $assessmentsByAgent = $allAssessments->groupBy('agent_id');
        $numQas = count($qaNames);
        $totalPoolTarget = (int)($period->weekly_quota_targets['total'] ?? ($period->cso_sampling_policy['target_per_qa'] ?? 197));
        if ($totalPoolTarget <= 0) $totalPoolTarget = 197;
        $baseQuota = intdiv($totalPoolTarget, $numQas);
        $remainder = $totalPoolTarget % $numQas;

        $qaTargetQuotas = [];
        $qaBuckets = [];
        $qaAgentCounts = []; // Enforce max 2 per agent per QA
        $qaChannelCounts = []; // Enforce channel balancing across all 7 channels

        foreach ($qaNames as $index => $qa) {
            $qaTargetQuotas[$qa] = $baseQuota + ($index < $remainder ? 1 : 0);
            $qaBuckets[$qa] = [];
            $qaAgentCounts[$qa] = [];
            $qaChannelCounts[$qa] = [];
        }

        $usedAssessmentIds = [];
        $usedTicketIds = [];

        // ---------------------------------------------------------------------
        // Phase 1: Mandatory Sampling (2 tickets per CSO, strict <= 2 per QA)
        // ---------------------------------------------------------------------
        $shuffledAgents = $activeAgents->shuffle();
        $agentPicks = [];
        $eliminationLookup = self::getEliminationLookup();

        foreach ($shuffledAgents as $agent) {
            $agentAsms = $assessmentsByAgent->get($agent->id, collect());
            $availableAsms = $agentAsms->whereNotIn('id', array_keys($usedAssessmentIds))
                ->reject(fn($a) => self::isEliminatedTicket($a, $eliminationLookup));
            if ($availableAsms->isEmpty()) continue;

            $gAsms = $availableAsms->filter(fn($a) => self::resolveCategoryName($a) === 'GANGGUAN')->shuffle();
            $kAsms = $availableAsms->filter(fn($a) => self::resolveCategoryName($a) === 'KELUHAN')->shuffle();
            $iAsms = $availableAsms->filter(fn($a) => self::resolveCategoryName($a) === 'INFORMASI')->shuffle();
            $pAsms = $availableAsms->filter(fn($a) => self::resolveCategoryName($a) === 'PERMOHONAN')->shuffle();

            $picks = collect();
            if ($pAsms->isNotEmpty()) {
                $picks->push($pAsms->first());
            } elseif ($kAsms->isNotEmpty()) {
                $picks->push($kAsms->first());
            } elseif ($gAsms->isNotEmpty()) {
                $picks->push($gAsms->first());
            } elseif ($iAsms->isNotEmpty()) {
                $picks->push($iAsms->first());
            }

            $rem = $availableAsms->whereNotIn('id', $picks->pluck('id')->toArray());
            if ($rem->isNotEmpty()) {
                $p1Cat = self::resolveCategoryName($picks->first());
                $diffCat = $rem->filter(fn($a) => self::resolveCategoryName($a) !== $p1Cat)->shuffle();
                if ($diffCat->isNotEmpty()) {
                    $picks->push($diffCat->first());
                } else {
                    $picks->push($rem->first());
                }
            }

            foreach ($picks as $asm) {
                if (!$asm) continue;
                $ticketId = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");
                if (isset($usedTicketIds[$ticketId])) continue;

                $usedAssessmentIds[$asm->id] = true;
                $usedTicketIds[$ticketId] = true;

                $agentPicks[] = [
                    'assessment_id'   => $asm->id,
                    'ticket_id'       => $ticketId,
                    'agent_id'        => $agent->id,
                    'channel'         => $asm->validated_channel ?: self::resolveChannel($asm->source_layanan ?: $asm->source_ca),
                    'category_name'   => self::resolveCategoryName($asm),
                    'service_id'      => $asm->validated_service_id ?: $asm->service_id,
                    'assignment_type' => 'MANDATORY',
                    'assigned_at'     => $now,
                ];
            }
        }

        $activeAgentsById = $activeAgents->keyBy('id');
        $resolveBatchCsoKeys = function ($agId, $fallbackObj = null) use ($activeAgentsById): array {
            $ag = $agId ? $activeAgentsById->get($agId) : null;
            return self::getCsoIdentityKeys(
                $ag?->nik ?? ($fallbackObj->employee_id ?? null),
                $ag?->name ?? ($fallbackObj->agent_name ?? null),
                $agId
            );
        };
        $batchCsoMax = function (array $map, array $keys): int {
            $max = 0;
            foreach ($keys as $k) {
                $v = (int)($map[$k] ?? 0);
                if ($v > $max) $max = $v;
            }
            return $max;
        };

        // Equitable distribution of mandatory picks across QAs with channel balancing
        $shuffledPicks = collect($agentPicks)->shuffle();
        foreach ($shuffledPicks as $item) {
            $agId = $item['agent_id'];
            $csoKeys = $resolveBatchCsoKeys($agId);
            $itemChan = $item['channel'];

            $availQas = collect($qaNames)->filter(function($q) use ($qaBuckets, $qaTargetQuotas, $qaAgentCounts, $csoKeys, $batchCsoMax) {
                $quotaOk = count($qaBuckets[$q]) < $qaTargetQuotas[$q];
                $agentOk = $batchCsoMax($qaAgentCounts[$q] ?? [], $csoKeys) < self::MAX_PER_AGENT_PER_QA_MONTHLY;
                return $quotaOk && $agentOk;
            });

            if ($availQas->isEmpty()) {
                $availQas = collect($qaNames)->filter(function($q) use ($qaAgentCounts, $csoKeys, $batchCsoMax) {
                    return $batchCsoMax($qaAgentCounts[$q] ?? [], $csoKeys) < self::MAX_PER_AGENT_PER_QA_MONTHLY;
                });
            }

            if ($availQas->isNotEmpty()) {
                // Pick QA that has lowest channel count for this item, then lowest total bucket
                $sortedAvail = $availQas->sortBy(function($q) use ($qaBuckets, $qaChannelCounts, $itemChan) {
                    $chanCnt = $qaChannelCounts[$q][$itemChan] ?? 0;
                    $totCnt = count($qaBuckets[$q]);
                    return ($chanCnt * 1000) + $totCnt;
                });

                $targetQa = $sortedAvail->first();
                $qaBuckets[$targetQa][] = $item;
                foreach ($csoKeys as $ck) {
                    $qaAgentCounts[$targetQa][$ck] = ($qaAgentCounts[$targetQa][$ck] ?? 0) + 1;
                }
                $qaChannelCounts[$targetQa][$itemChan] = ($qaChannelCounts[$targetQa][$itemChan] ?? 0) + 1;
            }
        }

        // ---------------------------------------------------------------------
        // Phase 2: Additional Sampling to fill remaining quota up to 370 with Channel Balancing
        // ---------------------------------------------------------------------
        $remainingPool = $allAssessments->whereNotIn('id', array_keys($usedAssessmentIds))->shuffle()->values();
        $remIdx = 0;

        foreach ($qaNames as $qa) {
            $quota = $qaTargetQuotas[$qa];
            while (count($qaBuckets[$qa]) < $quota && $remIdx < $remainingPool->count()) {
                // Find candidate from remaining pool that balances channel for this QA
                $bestCandIdx = null;
                $lowestChanScore = 999999;

                for ($scan = $remIdx; $scan < min($remainingPool->count(), $remIdx + 100); $scan++) {
                    $cand = $remainingPool[$scan];
                    if (!$cand) continue;
                    $tid = trim((string)$cand->ticket_id) ?: (trim((string)$cand->idca) ?: "TCK-{$cand->id}");
                    if (isset($usedTicketIds[$tid]) || isset($usedAssessmentIds[$cand->id])) continue;

                    $candAgId = $cand->agent_id ?: ($activeAgents->first()->id ?? 1);
                    $candCsoKeys = $resolveBatchCsoKeys($candAgId, $cand);
                    if ($batchCsoMax($qaAgentCounts[$qa] ?? [], $candCsoKeys) >= self::MAX_PER_AGENT_PER_QA_MONTHLY) continue;

                    $candChan = self::resolveChannel($cand->source_layanan ?: $cand->source_ca);
                    $chanCnt = $qaChannelCounts[$qa][$candChan] ?? 0;

                    if ($chanCnt < $lowestChanScore) {
                        $lowestChanScore = $chanCnt;
                        $bestCandIdx = $scan;
                        if ($chanCnt === 0) break; // optimal found
                    }
                }

                if ($bestCandIdx === null) {
                    $remIdx++;
                    continue;
                }

                $candidateAsm = $remainingPool[$bestCandIdx];
                if ($bestCandIdx === $remIdx) {
                    $remIdx++;
                }

                if (!$candidateAsm) continue;
                $ticketId = trim((string)$candidateAsm->ticket_id) ?: (trim((string)$candidateAsm->idca) ?: "TCK-{$candidateAsm->id}");
                if (isset($usedTicketIds[$ticketId]) || isset($usedAssessmentIds[$candidateAsm->id])) continue;

                $agId = $candidateAsm->agent_id ?: ($activeAgents->first()->id ?? 1);
                $csoKeys = $resolveBatchCsoKeys($agId, $candidateAsm);
                if ($batchCsoMax($qaAgentCounts[$qa] ?? [], $csoKeys) >= self::MAX_PER_AGENT_PER_QA_MONTHLY) {
                    $remIdx++;
                    continue;
                }

                $usedAssessmentIds[$candidateAsm->id] = true;
                $usedTicketIds[$ticketId] = true;
                foreach ($csoKeys as $ck) {
                    $qaAgentCounts[$qa][$ck] = ($qaAgentCounts[$qa][$ck] ?? 0) + 1;
                }

                $catName = self::resolveCategoryName($candidateAsm);
                $channel = self::resolveChannel($candidateAsm->source_layanan ?: $candidateAsm->source_ca);
                $qaChannelCounts[$qa][$channel] = ($qaChannelCounts[$qa][$channel] ?? 0) + 1;

                $qaBuckets[$qa][] = [
                    'assessment_id'   => $candidateAsm->id,
                    'ticket_id'       => $ticketId,
                    'agent_id'        => $agId,
                    'channel'         => $candidateAsm->validated_channel ?: $channel,
                    'category_name'   => $catName,
                    'service_id'      => $candidateAsm->validated_service_id ?: $candidateAsm->service_id,
                    'assignment_type' => 'ADDITIONAL',
                    'assigned_at'     => $now,
                ];
            }
        }

        $records = [];
        $totalAssigned = 0;

        foreach ($qaNames as $qa) {
            $queue = collect($qaBuckets[$qa])->shuffle();
            foreach ($queue as $item) {
                $records[] = [
                    'sampling_period_id' => $period->id,
                    'ticket_id'          => $item['ticket_id'],
                    'agent_id'           => $item['agent_id'],
                    'evaluator_name'     => $qa,
                    'service_id'         => $item['service_id'],
                    'site_id'            => $smgSiteId,
                    'channel'            => $item['channel'],
                    'category_name'      => $item['category_name'],
                    'cso_classification' => 'VERIFIED_NAKER',
                    'is_naker_verified'  => true,
                    'assignment_type'    => $item['assignment_type'],
                    'is_extra_quota'     => false,
                    'valid_until'        => $now->copy()->addDays(7)->endOfDay(),
                    'status'             => 'ASSIGNED',
                    'assessment_id'      => $item['assessment_id'],
                    'score_ca'           => null,
                    'fcr'                => null,
                    'notes'              => null,
                    'assigned_at'        => $now,
                    'started_at'         => null,
                    'completed_at'       => null,
                    'hold_at'            => null,
                    'abandoned_at'       => null,
                    'quota_request_id'   => null,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ];
                $totalAssigned++;
            }
        }

        DB::beginTransaction();
        try {
            SamplingAssignment::where('sampling_period_id', $period->id)->delete();

            $uniqueRecords = [];
            foreach ($records as $rec) {
                $uniqueKey = $rec['sampling_period_id'] . '_' . $rec['ticket_id'];
                if (!isset($uniqueRecords[$uniqueKey])) {
                    $uniqueRecords[$uniqueKey] = $rec;
                }
            }
            $records = array_values($uniqueRecords);

            foreach (array_chunk($records, 500) as $chunk) {
                SamplingAssignment::insertOrIgnore($chunk);
            }

            SamplingTargetEngineService::syncActuals($periodCode);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'period'                 => $periodCode,
            'source'                 => 'REAL_IMPORTED_DATA',
            'distribution_mode'      => 'FAIR_RANDOMIZED_EVEN_WITH_MANDATORY_2_LIMIT',
            'total_assigned_tickets' => $totalAssigned,
            'total_completed_tickets' => 0,
        ];
    }

    /**
     * Automatically mark tickets older than 7 days (1 week) that are still uncompleted as ABANDONED.
     * Enforces SLA lifecycle:
     * - Day 1 to Day 7: Valid & can be reopened / worked on.
     * - After Day 7 (> 7 days): Automatically becomes ABANDONED, logged to QA history, and counted towards supervisor audit/penalties.
     */
    public static function autoExpireStaleAssignments(?int $periodId = null): int
    {
        $cutoff = now()->subDays(7);

        $query = SamplingAssignment::whereNotIn('status', ['COMPLETED', 'CANCELLED', 'ABANDONED', 'SKIPPED'])
            ->where(function ($q) use ($cutoff) {
                $q->where(function ($sub) {
                    $sub->whereNotNull('valid_until')
                        ->where('valid_until', '<', now());
                })->orWhere(function ($sub) use ($cutoff) {
                    $sub->whereNull('valid_until')
                        ->whereNotNull('assigned_at')
                        ->where('assigned_at', '<', $cutoff);
                });
            });

        if ($periodId) {
            $query->where('sampling_period_id', $periodId);
        }

        $staleAssignments = $query->get();
        $expiredCount = 0;

        foreach ($staleAssignments as $asm) {
            $asm->update([
                'status'       => 'ABANDONED',
                'abandoned_at' => now(),
                'skip_reason'  => 'Otomatis Abandoned: Melewati batas waktu pengerjaan 7 hari (1 minggu)',
                'notes'        => $asm->notes ? ($asm->notes . ' | Otomatis Abandoned: Melewati batas waktu 7 hari') : 'Otomatis Abandoned: Melewati batas waktu pengerjaan 7 hari (1 minggu)',
            ]);
            $expiredCount++;
        }

        return $expiredCount;
    }

    /**
     * Get lookup maps of tickets to eliminate (Real Monitoring & Bad Rating)
     */
    public static function getEliminationLookup(): array
    {
        $realMonitKeys = [];
        $badRatingKeys = [];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('real_monitorings')) {
                $rmRecords = \App\Models\RealMonitoring::select('no_icrm', 'no_transaksi', 'no_omni', 'no_ichat')->get();
                foreach ($rmRecords as $r) {
                    if ($r->no_transaksi) {
                        $tx = strtoupper(trim($r->no_transaksi));
                        $realMonitKeys[$tx] = true;
                        $clean = preg_replace('/[^A-Z0-9]/', '', $tx);
                        if ($clean) $realMonitKeys[$clean] = true;
                    }
                    if ($r->no_icrm) {
                        $icrm = strtoupper(trim($r->no_icrm));
                        $realMonitKeys[$icrm] = true;
                        $clean = preg_replace('/[^A-Z0-9]/', '', $icrm);
                        if ($clean) $realMonitKeys[$clean] = true;
                    }
                    if ($r->no_omni) {
                        $omni = strtoupper(trim($r->no_omni));
                        if ($omni && $omni !== '-' && strlen($omni) >= 3) {
                            $realMonitKeys[$omni] = true;
                            $clean = preg_replace('/[^A-Z0-9]/', '', $omni);
                            if ($clean && strlen($clean) >= 3) $realMonitKeys[$clean] = true;
                        }
                    }
                    if ($r->no_ichat) {
                        $ichat = strtoupper(trim($r->no_ichat));
                        if ($ichat && $ichat !== '-' && strlen($ichat) >= 3) {
                            $realMonitKeys[$ichat] = true;
                            $clean = preg_replace('/[^A-Z0-9]/', '', $ichat);
                            if ($clean && strlen($clean) >= 3) $realMonitKeys[$clean] = true;
                        }
                    }
                }
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('bad_rating_tickets')) {
                $brRecords = \App\Models\BadRatingTicket::where(function ($q) {
                    $q->whereIn('csat_rating', [1, 2])->orWhereNull('csat_rating');
                })->select('ticket_id', 'no_transaksi')->get();
                foreach ($brRecords as $b) {
                    if ($b->ticket_id) {
                        $tid = strtoupper(trim($b->ticket_id));
                        if ($tid && $tid !== '-' && strlen($tid) >= 3) {
                            $badRatingKeys[$tid] = true;
                            $clean = preg_replace('/[^A-Z0-9]/', '', $tid);
                            if ($clean && strlen($clean) >= 3) $badRatingKeys[$clean] = true;
                        }
                    }
                    if ($b->no_transaksi) {
                        $tx = strtoupper(trim($b->no_transaksi));
                        if ($tx && $tx !== '-' && strlen($tx) >= 3) {
                            $badRatingKeys[$tx] = true;
                            $clean = preg_replace('/[^A-Z0-9]/', '', $tx);
                            if ($clean && strlen($clean) >= 3) $badRatingKeys[$clean] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Elimination lookup build warning: ' . $e->getMessage());
        }

        return [
            'real_monitoring' => $realMonitKeys,
            'bad_rating' => $badRatingKeys,
        ];
    }

    /**
     * Cek apakah ID tiket memiliki awalan NGAOSS (awalan huruf "A" diikuti angka, mis. A1480306, A3433746).
     */
    public static function isNgaossTicketPrefix(?string $val): bool
    {
        if (!$val) return false;
        $u = strtoupper(trim((string)$val));
        $clean = preg_replace('/[^A-Z0-9]/', '', $u);
        if (!$clean || $clean === '-') return false;

        return preg_match('/^A[0-9]{2,}/', $clean) === 1;
    }

    /**
     * Kecualikan seluruh tiket NGAOSS berawalan A0..A9 pada query SQL (kompatibel MySQL & SQLite).
     */
    public static function applyExcludeNgaossTicketFilter($query, string $column = 'ticket_id', bool $nullable = false): void
    {
        $query->where(function ($sub) use ($column, $nullable) {
            if ($nullable) {
                $sub->whereNull($column)->orWhere(function ($nonNull) use ($column) {
                    for ($d = 0; $d <= 9; $d++) {
                        $nonNull->where($column, 'not like', "A{$d}%");
                    }
                });
            } else {
                for ($d = 0; $d <= 9; $d++) {
                    $sub->where($column, 'not like', "A{$d}%");
                }
            }
        });
    }

    /**
     * Cek apakah tiket merupakan tiket iCRM alarm / non-CSO / NGAOSS (awalan A... seperti A14..., A34..., atau sistem NOC/NGAOSS).
     */
    public static function isNonCsoAlarmTicket(?string $tid, ?string $sourceCa = '', $asm = null): bool
    {
        $checkList = array_filter([
            (string)$tid,
            (string)$sourceCa,
            $asm ? (string)($asm->icrm_ticket_id ?? '') : '',
            $asm ? (string)($asm->source_ca ?? '') : '',
        ]);

        if ($asm) {
            foreach ([(string)($asm->hashtag ?? ''), (string)($asm->summary ?? ''), (string)($asm->notes ?? '')] as $textBlob) {
                if (!$textBlob) continue;
                if (preg_match_all('/#ICRM:([A-Z0-9_\-]+)|\bRef\s*iCRM[:\s#]*([A-Z0-9_\-]+)/i', $textBlob, $mRefs)) {
                    foreach (array_merge($mRefs[1] ?? [], $mRefs[2] ?? []) as $refTok) {
                        if ($refTok) $checkList[] = $refTok;
                    }
                }
            }
        }

        foreach ($checkList as $raw) {
            if (self::isNgaossTicketPrefix((string)$raw)) {
                return true;
            }
        }

        // Jika objek assessment disertakan, lakukan audit tambahan dari agent/penerima/sumber
        if ($asm) {
            $agentName = strtoupper((string)($asm->agent_name ?? ($asm->agent?->name ?? '')));
            $sourceLay = strtoupper((string)($asm->source_layanan ?? ($asm->source_ca ?? '')));

            // Indikasi sistem NOC / NGAOSS non-CSO
            if (str_contains($agentName, 'NOC') || str_contains($agentName, 'NGAOSS') || str_contains($agentName, 'RSBS-INT') || str_contains($sourceLay, 'VIA NGAOSS')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a candidate assessment is eliminated due to Real Monitoring, Bad Rating, or Non-CSO iCRM/NGAOSS Alarm Tickets
     */
    public static function isEliminatedTicket($asm, array $lookup): bool
    {
        if (!empty($asm->is_bad_rating)) {
            return true;
        }

        $tid = strtoupper(trim((string)($asm->ticket_id ?: $asm->idca ?: '')));
        $sourceCa = strtoupper(trim((string)($asm->source_ca ?: '')));
        $icrmTid = strtoupper(trim((string)($asm->icrm_ticket_id ?? '')));
        $ichatTid = strtoupper(trim((string)($asm->ichat_ticket_id ?? '')));
        $omniTid = strtoupper(trim((string)($asm->omni_ticket_id ?? '')));

        // Rule Eliminasi: Tiket NGAOSS / iCRM Non-CSO / Alarm (Awalan A... atau sistem NOC/NGAOSS)
        if (self::isNonCsoAlarmTicket($tid, $sourceCa, $asm)) {
            return true;
        }

        // Rule Validasi: Wajib di-handling oleh Human CSO Agent (Bukan Bot/NGAOSS/NOC/Alarm/Ambigu)
        if (!self::isValidHumanAgentTicket($asm)) {
            return true;
        }

        // Check all structured ticket IDs against Bad Rating & Real Monitoring lookups
        $candidateIds = array_unique(array_filter(
            [$tid, $sourceCa, $icrmTid, $ichatTid, $omniTid],
            fn ($v) => $v !== '' && $v !== '-'
        ));
        foreach ($candidateIds as $cid) {
            $cleanCid = preg_replace('/[^A-Z0-9]/', '', $cid);
            if (isset($lookup['bad_rating'][$cid]) || ($cleanCid && isset($lookup['bad_rating'][$cleanCid]))) {
                return true;
            }
            if (isset($lookup['real_monitoring'][$cid]) || ($cleanCid && isset($lookup['real_monitoring'][$cleanCid]))) {
                return true;
            }
        }

        // Check tokens inside hashtag (e.g. #ICRM:XYZ #ICHAT:123 #OMNI:ABC)
        if (!empty($asm->hashtag)) {
            preg_match_all('/#([A-Z_]+):([A-Z0-9_\-]+)/i', $asm->hashtag, $matches);
            if (!empty($matches[2])) {
                foreach ($matches[2] as $idx => $token) {
                    $tagType = strtoupper(trim((string)($matches[1][$idx] ?? '')));
                    $uToken = strtoupper(trim($token));
                    $cleanToken = preg_replace('/[^A-Z0-9]/', '', $uToken);
                    if ($uToken && (isset($lookup['real_monitoring'][$uToken]) || ($cleanToken && isset($lookup['real_monitoring'][$cleanToken])))) {
                        return true;
                    }
                    if ($uToken && (isset($lookup['bad_rating'][$uToken]) || ($cleanToken && isset($lookup['bad_rating'][$cleanToken])))) {
                        return true;
                    }
                    if ($tagType !== 'PELANGGAN' && self::isNonCsoAlarmTicket($uToken)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Resolves canonical / standard (tiket baku) ticket information based on service/channel.
     * Rule:
     * - Untuk DIGILIVE (Live Chat / MyIcon+ / Omni): Tiket bakunya adalah ICHAT atau OMNI
     *   (iChat diprioritaskan karena agen MyIcon+ didominasi iChat, Omni sebagai saluran utama lainnya).
     *   iCRM tetap disimpan sebagai referensi sekunder (#ICRM:...) karena 1 iCRM bisa disundul banyak sesi chat iChat/Omni.
     * - Untuk LAYANAN LAIN (Inbound, Email, Back Office, Socmed non-Digilive, dll):
     *   Tiket bakunya adalah TIKET iCRM (karena kanal ini tidak menggunakan iChat/Omni).
     */
    public static function resolveBakuTicketInfo($asm): array
    {
        $hashtag = (string)($asm->hashtag ?? '');
        $sourceCa = (string)($asm->source_ca ?? '');
        $ticketId = trim((string)($asm->ticket_id ?? ''));
        $idca = trim((string)($asm->idca ?? ''));
        $srcFile = strtolower((string)($asm->source_file ?? ''));

        $isSummaryFile = str_contains($srcFile, 'summary') || str_contains($srcFile, 'omni');
        $isConversationFile = str_contains($srcFile, 'conversation') || str_contains($srcFile, 'ichat');
        $isOmni = (!empty($asm->omni_ticket_id)) || $isSummaryFile || str_contains(strtoupper($hashtag), '#OMNI');
        $isIchat = (!empty($asm->ichat_ticket_id)) || str_contains(strtoupper($hashtag), '#ICHAT') || ($isConversationFile && (str_contains(strtoupper($asm->source_layanan ?? ''), 'DIGILIVE') || is_numeric($ticketId)));

        $rawChannel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));
        $isSocmed = in_array(strtoupper($rawChannel), ['SOCMED', 'SOSMED', 'SOCIAL MEDIA']);
        $isNonDigiliveChannel = in_array(strtoupper($rawChannel), ['INBOUND', 'BILLING', 'EMAIL', 'EMAIL OUTBOUND', 'OUTBOUND CALL', 'BACK OFFICE', 'WALK IN', 'OUTBOUND', 'SOCMED', 'SOSMED', 'SOCIAL MEDIA']);

        $isDigilive = (strtoupper($rawChannel) === 'DIGILIVE') || (!$isNonDigiliveChannel && ($isOmni || $isIchat));
        $channel = $isDigilive ? 'Digilive' : $rawChannel;

        $ichatId = !empty($asm->ichat_ticket_id) ? trim((string)$asm->ichat_ticket_id) : null;
        $omniId = !empty($asm->omni_ticket_id) ? trim((string)$asm->omni_ticket_id) : null;
        $icrmId = (!empty($asm->icrm_ticket_id) && self::isValidIcrmTicketId($asm->icrm_ticket_id)) ? trim((string)$asm->icrm_ticket_id) : null;

        // 1. Ekstrak dari hashtag (#ICHAT:xxx #OMNI:xxx #ICRM:xxx)
        if (preg_match('/#ICHAT:([^\s#]+)/i', $hashtag, $m)) {
            $ichatId = trim($m[1]);
        }
        if (preg_match('/#OMNI:([^\s#]+)/i', $hashtag, $m)) {
            $omniId = trim($m[1]);
        }
        if (preg_match('/#ICRM:([^\s#]+)/i', $hashtag, $m) && !empty(trim($m[1]))) {
            $candIcrm = trim($m[1]);
            if (self::isValidIcrmTicketId($candIcrm)) {
                $icrmId = $candIcrm;
            }
        }
        if (!$icrmId && !empty($asm->id_tiket_crm) && self::isValidIcrmTicketId($asm->id_tiket_crm)) {
            $icrmId = trim((string)$asm->id_tiket_crm);
        }
        if (!$icrmId && !empty($asm->idTiketCrm) && self::isValidIcrmTicketId($asm->idTiketCrm)) {
            $icrmId = trim((string)$asm->idTiketCrm);
        }
        if (!$icrmId && !empty($asm->icrm_ticket_id) && self::isValidIcrmTicketId($asm->icrm_ticket_id)) {
            $icrmId = trim((string)$asm->icrm_ticket_id);
        }
        if (!$ichatId && !empty($asm->ichat_ticket_id)) {
            $ichatId = trim((string)$asm->ichat_ticket_id);
        }
        if (!$icrmId && !empty($asm->notes) && preg_match('/Ref\s+iCRM:\s*([A-Za-z0-9_\-]+)/i', $asm->notes, $mNote)) {
            $candIcrm = trim($mNote[1]);
            if (self::isValidIcrmTicketId($candIcrm)) {
                $icrmId = $candIcrm;
            }
        }
        if (!$icrmId) {
            $textToScan = trim(($asm->notes ?? '') . ' ' . ($asm->summary ?? ''));
            if (preg_match('/\b(R[0-9A-Z]{7,12})\b/i', $textToScan, $mDirect)) {
                $cand = strtoupper(trim($mDirect[1]));
                if (self::isValidIcrmTicketId($cand) && $cand !== $ichatId && $cand !== $omniId) {
                    $icrmId = $cand;
                }
            }
        }

        // 2. Ekstrak dari source_ca / source_file jika belum ketemu
        $isSummaryFile = str_contains($srcFile, 'summary') || str_contains($srcFile, 'omni');
        $isConversationFile = str_contains($srcFile, 'conversation') || str_contains($srcFile, 'ichat');

        if (!$ichatId && !$isSummaryFile) {
            if (str_starts_with($sourceCa, 'ICHAT_')) {
                $ichatId = substr($sourceCa, 6);
            } elseif ($isConversationFile && is_numeric($sourceCa)) {
                $ichatId = $sourceCa;
            }
        }

        if (!$omniId && $isSummaryFile) {
            // Pada berkas Summary Omni: source_ca menyimpan ID sesi/interaksi Omni (misal 8334074)
            if ($sourceCa && is_numeric($sourceCa) && !str_starts_with($sourceCa, 'CA-')) {
                $omniId = $sourceCa;
            } elseif ($ticketId && is_numeric($ticketId)) {
                $omniId = $ticketId;
            } elseif ($sourceCa && !str_starts_with($sourceCa, 'CA-') && $sourceCa !== $ichatId) {
                $omniId = $sourceCa;
            }
        }

        if (!$icrmId) {
            // Pada berkas Summary Omni atau CRM: ticket_id menyimpan nomor tiket iCRM (misal R2JX95TL, R2JCT3NH)
            if ($ticketId && self::isValidIcrmTicketId($ticketId) && $ticketId !== $ichatId && $ticketId !== $omniId) {
                $icrmId = $ticketId;
            } elseif ($sourceCa && self::isValidIcrmTicketId($sourceCa) && $sourceCa !== $ichatId && $sourceCa !== $omniId) {
                $icrmId = $sourceCa;
            }
        }

        // 3. Tentukan Tiket Baku & Aturan Eksklusif (Mutual Exclusivity)
        // Rule:
        // - Jika Digilive:
        //     * iChat -> bakuType: ICHAT, bakuLabel: 'iChat', canonical_id: ichatId
        //     * Omni -> bakuType: OMNI, bakuLabel: 'Omni', canonical_id: omniId
        //     * Lainnya -> bakuType: DIGILIVE_GENERAL, canonical_id: ticketId
        // - Jika Socmed:
        //     * Omni -> bakuType: OMNI, bakuLabel: 'Omni', canonical_id: omniId
        //     * iCRM -> bakuType: ICRM, bakuLabel: 'iCRM', canonical_id: icrmId ?: ticketId
        // - Jika Non-Digilive (Inbound, Email, Outbound Call, Back Office):
        //     * bakuType: ICRM, bakuLabel: 'iCRM', canonical_id: icrmId ?: ticketId
        if ($isDigilive) {
            if ($ichatId) {
                $bakuId = $ichatId;
                $bakuType = 'ICHAT';
                $bakuLabel = 'iChat';
                $omniId = null; // Eksklusif: Hapus Omni jika tiket adalah iChat
            } elseif ($omniId) {
                $bakuId = $omniId;
                $bakuType = 'OMNI';
                $bakuLabel = 'Omni';
                $ichatId = null; // Eksklusif: Hapus iChat jika tiket adalah Omni
            } else {
                $bakuId = $ticketId ?: ($idca ?: "DIG-{$asm->id}");
                $bakuType = 'DIGILIVE_GENERAL';
                $bakuLabel = 'Digilive';
                $ichatId = null;
                $omniId = null;
            }
        } elseif ($isSocmed) {
            $ichatId = null; // Socmed tidak pernah berasal dari iChat
            if ($omniId) {
                $bakuId = $omniId;
                $bakuType = 'OMNI';
                $bakuLabel = 'Omni';
            } else {
                $bakuId = $icrmId ?: ($ticketId ?: ($idca ?: "SOC-{$asm->id}"));
                $bakuType = 'ICRM';
                $bakuLabel = 'iCRM';
            }
        } else {
            $bakuId = $icrmId ?: ($ticketId ?: ($idca ?: "TCK-{$asm->id}"));
            $bakuType = 'ICRM';
            $bakuLabel = 'iCRM';
            $ichatId = null;
            $omniId = null;
        }

        // Jika tipe baku adalah ICRM atau nomor referensi CRM sama persis dengan bakuId, kosongkan agar tidak redundan
        if ($bakuType === 'ICRM' || $icrmId === $bakuId) {
            $icrmId = null;
        }

        // Point 3: Kemunculan ID Pelanggan pada lembar sampling tiket mengacu pada Point 1 dan 2
        $idpel = null;
        $isPelanggan = false;
        if (preg_match('/#PELANGGAN:([^\s#]+)/i', $hashtag, $m)) {
            $idpel = trim($m[1]);
            $isPelanggan = true;
        }
        if (str_contains(strtoupper($hashtag), '#NON_PELANGGAN')) {
            $isPelanggan = false;
            $idpel = null;
        }
        if (!$idpel && !empty($asm->customer_idpel)) {
            $idpel = trim((string)$asm->customer_idpel);
            $isPelanggan = !empty($idpel) && !str_contains(strtoupper($idpel), 'NON') && $idpel !== '-';
        }
        if ($idpel && (str_contains(strtoupper($idpel), 'NON') || $idpel === '-')) {
            $idpel = null;
            $isPelanggan = false;
        }

        return [
            'canonical_id'   => $bakuId,
            'baku_type'      => $bakuType,
            'baku_label'     => match($bakuType) {
                'ICHAT' => 'iChat',
                'OMNI'  => 'Omni',
                default => 'iCRM',
            },
            'ichat_id'       => $ichatId,
            'omni_id'        => $omniId,
            'icrm_id'        => $icrmId,
            'channel'        => $channel,
            'is_digilive'    => $isDigilive,
            'is_pelanggan'   => $isPelanggan,
            'customer_type'  => $isPelanggan ? 'PELANGGAN' : 'NON_PELANGGAN',
            'customer_idpel' => $idpel,
        ];
    }

    /**
     * Memvalidasi bahwa tiket benar-benar di-handling oleh HUMAN CSO Agent,
     * dan bukan berasal dari aplikasi otomasi/sistem lain seperti NGAOSS, BOTIKA, PLN MOBILE, SYSTEM, NOC, dll.
     * Serta memastikan tiket tidak ambigu untuk kanal Digilive (wajib punya ID iChat atau Omni).
     */
    public static function isValidHumanAgentTicket($asm): bool
    {
        if (!$asm) return false;

        $agentName = strtoupper(trim((string)($asm->agent_name ?? ($asm->agent?->name ?? ''))));
        $sourceLay = strtoupper(trim((string)($asm->source_layanan ?? ($asm->source_ca ?? ''))));
        $sourceFile = strtoupper(trim((string)($asm->source_file ?? '')));
        $summary = strtoupper(trim((string)($asm->summary ?? '')));
        $tid = strtoupper(trim((string)($asm->ticket_id ?? ($asm->idca ?? ''))));

        // 0. Eliminasi Tiket Berasal dari Site non-Semarang (Jakarta & Banten / SBU lain)
        if (NakerVerificationService::isNonSemarangSiteId((int)($asm->site_id ?? 0))) {
            return false;
        }

        // 1. Cek Kata Kunci Sistem / Otomasi / NOC / Kode Jakarta pada Nama Agent
        $invalidAgentKeywords = [
            'NGAOSS', 'VIA NGAOSS', 'NOC', 'NOC SBU', 'RSBS-INT', 'BOTIKA', 'VIA BOTIKA',
            'SYSTEM', 'BOT', 'AUTOBOT', 'VIA PLN MOBILE', 'VIA MY ICONNET MOBILE',
            'CSO.01', 'CSO 01', 'OB.01', 'OB 01', 'BO.01', 'BO 01', 'AS.01', 'AS 01',
            'IB.01', 'IB 01', 'KOOPS.01', 'KOOPS 01', 'QA.01', 'TL.01', 'PROAKTIF', 'INTEGRASI', 'ALARM'
        ];
        foreach ($invalidAgentKeywords as $kw) {
            if (str_contains($agentName, $kw)) {
                return false;
            }
        }
        if (preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA)/i', $agentName)) {
            return false;
        }

        // 2. Cek Kata Kunci Otomasi pada Saluran / Sumber Layanan
        $invalidSourceKeywords = ['NGAOSS', 'BOTIKA', 'PLN MOBILE', 'NOC SBU', 'RSBS-INT'];
        foreach ($invalidSourceKeywords as $skw) {
            if (str_contains($sourceLay, $skw)) {
                return false;
            }
        }

        // 3. Cek Summary Alarm Perangkat / Sistem Unmonitor (hanya untuk tiket standalone iCRM, bukan interaksi CSO iChat/Omni)
        $hashtagUpper = strtoupper((string)($asm->hashtag ?? ''));
        $isInteractiveChatOrOmni = !empty($asm->ichat_ticket_id)
            || !empty($asm->omni_ticket_id)
            || str_contains($hashtagUpper, '#ICHAT')
            || str_contains($hashtagUpper, '#OMNI')
            || str_contains($sourceFile, 'CONVERSATION')
            || str_contains($sourceFile, 'SUMMARY');
        if (!$isInteractiveChatOrOmni) {
            $alarmKeywords = [
                '[OLT]', 'UNMONITOR', '[ALARM]', 'ONT TERDETEKSI OFFLINE', 'PERANGKAT OLT',
                'FO CUT', 'KABEL PUTUS', 'DEVICE DOWN'
            ];
            foreach ($alarmKeywords as $akw) {
                if (str_contains($summary, $akw)) {
                    return false;
                }
            }
        }

        // 4. Cek Tiket Non-CSO / Alarm format A1480306 / A14
        if (self::isNonCsoAlarmTicket($tid, (string)($asm->source_ca ?? ''), $asm)) {
            return false;
        }

        // 5. Cek Tiket Tanpa Respon (No Response)
        $noRespKeywords = ['TIDAK ADA RESPON', 'NO RESPONSE', 'NO RESPON', 'TIDAK RESPON'];
        foreach ($noRespKeywords as $nr) {
            if (str_contains($summary, $nr)) {
                return false;
            }
        }
        $subCatName = strtoupper(trim((string)($asm->subCategory?->name ?? '')));
        foreach ($noRespKeywords as $nr) {
            if (str_contains($subCatName, $nr)) {
                return false;
            }
        }

        // 6. Validasi Khusus Kanal DIGILIVE & Omni WhatsApp:
        // Rule Eliminasi: Tiket Omni dengan sub layanan WhatsApp / Whats Up tidak disampling karena diarahkan ke iChat
        if (self::isOmniWhatsAppTicket($asm)) {
            return false;
        }

        // Patokan baku adalah iChat / Omni. Tiket Digilive yang tidak punya ID iChat dan tidak punya ID Omni adalah AMBIGU / tidak dapat dicari di aplikasi kerja agent
        $channel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));
        if (strtoupper($channel) === 'DIGILIVE') {
            $hashtag = (string)($asm->hashtag ?? '');
            $sourceCa = (string)($asm->source_ca ?? '');
            $hasIchat = preg_match('/#ICHAT:([^\s#]+)/i', $hashtag) || str_starts_with($sourceCa, 'ICHAT_') || ((str_contains($sourceFile, 'CONVERSATION') || str_contains($sourceFile, 'ICHAT')) && is_numeric($sourceCa));
            $hasOmni = preg_match('/#OMNI:([^\s#]+)/i', $hashtag) || (str_contains($sourceFile, 'SUMMARY') || str_contains($sourceFile, 'OMNI'));
            if (!$hasIchat && !$hasOmni) {
                return false;
            }
        }

        return true;
    }

    /**
     * Memeriksa apakah tiket Omni merupakan sub layanan WhatsApp / Whats Up / WA.
     * Rule: Tiket Omni sub-layanan WhatsApp sudah tidak disampling karena traffic WhatsApp dialihkan ke iChat MyIcon+.
     */
    public static function isOmniWhatsAppTicket($asm, ?array $nakerCaches = null): bool
    {
        if (!$asm) return false;

        $sourceFile = strtolower((string)($asm->source_file ?? ''));
        $hashtag = strtoupper((string)($asm->hashtag ?? ''));
        $isOmni = str_contains($sourceFile, 'summary') 
               || str_contains($sourceFile, 'omni') 
               || str_contains($hashtag, '#OMNI');

        if (!$isOmni) {
            return false;
        }

        // 1. Cek dari platform atau saluran / hashtag resmi sub-layanan (bukan dari isi catatan pelanggan)
        $sourceLayanan = strtoupper((string)($asm->source_layanan ?? ''));
        $platformName = strtoupper((string)($asm->platform?->name ?? ''));
        $subChannel = strtoupper((string)($asm->agent?->sub_channel ?? ''));

        if (str_contains($platformName, 'WHATSAPP') 
            || str_contains($platformName, 'WHATS UP') 
            || str_contains($platformName, 'WHATSUP')
            || str_contains($platformName, 'CHAT - WA')
            || str_contains($platformName, 'CHAT-WA')
            || str_contains($hashtag, '#WA')
            || str_contains($hashtag, '#WHATSAPP')
            || str_contains($sourceLayanan, 'WHATSAPP')
            || str_contains($sourceLayanan, 'CHAT - WA')
            || str_contains($sourceLayanan, 'CHAT-WA')) {
            return true;
        }

        // 2. Cek Sub-Channel / Sub-Service Agen di Master Data (misal: "CSO DIGILIVE CHAT - WA")
        if (str_contains($subChannel, 'WA') || str_contains($subChannel, 'WHATSAPP')) {
            return true;
        }
        $agentName = trim((string)($asm->agent_name ?? ''));
        if ($agentName) {
            static $waAgentNames = null;
            if ($waAgentNames === null) {
                $waAgentNames = Agent::where(function($q) {
                    $q->where('sub_channel', 'like', '%WA%')
                      ->orWhere('sub_channel', 'like', '%WHATSAPP%');
                })->pluck('name')->map(fn($n) => strtoupper(trim($n)))->flip()->toArray();
            }
            if (isset($waAgentNames[strtoupper($agentName)])) {
                return true;
            }

            if ($nakerCaches && isset($nakerCaches['employees'])) {
                $emp = $nakerCaches['employees']->get(strtoupper($agentName));
                if ($emp) {
                    $asn = $nakerCaches['assignments']->get($emp->id) ?? null;
                    if ($asn) {
                        $subService = strtoupper((string)($asn->sub_service ?? ''));
                        if (str_contains($subService, 'WA') || str_contains($subService, 'WHATSAPP')) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Helper to synchronize existing sampling_assignments with their canonical baku ticket IDs
     */
    public static function syncBakuTicketIds(?string $periodCode = null): int
    {
        $q = SamplingAssignment::with('assessment');
        if ($periodCode) {
            $period = SamplingTargetEngineService::getOrCreatePeriod($periodCode);
            $q->where('sampling_period_id', $period->id);
        }
        $assignments = $q->whereNotNull('assessment_id')->get();
        $updated = 0;
        foreach ($assignments as $a) {
            if (!$a->assessment) continue;
            $baku = self::resolveBakuTicketInfo($a->assessment);
            $canUpdateTicketId = ($a->ticket_id !== $baku['canonical_id'])
                && !SamplingAssignment::where('sampling_period_id', $a->sampling_period_id)
                    ->where('ticket_id', $baku['canonical_id'])
                    ->where('id', '!=', $a->id)
                    ->exists();
            $needsSync = $canUpdateTicketId
                || (empty($a->icrm_ticket_id) && !empty($baku['icrm_id']))
                || (empty($a->ichat_ticket_id) && !empty($baku['ichat_id']))
                || (empty($a->omni_ticket_id) && !empty($baku['omni_id']))
                || (empty($a->customer_idpel) && !empty($baku['customer_idpel']))
                || (empty($a->customer_name) && !empty($a->assessment->customer_name))
                || (empty($a->customer_phone) && !empty($a->assessment->customer_phone));
            if ($needsSync) {
                $notes = $a->notes;
                if (!empty($baku['icrm_id']) && $baku['baku_type'] !== 'ICRM' && (!str_contains((string)$notes, 'Ref iCRM:'))) {
                    $notes = trim($notes . " • Ref iCRM: {$baku['icrm_id']}");
                }
                $updateData = [
                    'icrm_ticket_id'  => $a->icrm_ticket_id ?: ($baku['icrm_id'] ?? null),
                    'ichat_ticket_id' => $a->ichat_ticket_id ?: ($baku['ichat_id'] ?? null),
                    'omni_ticket_id'  => $a->omni_ticket_id ?: ($baku['omni_id'] ?? null),
                    'customer_type'   => $a->customer_type ?: ($baku['customer_type'] ?? null),
                    'customer_idpel'  => $a->customer_idpel ?: ($baku['customer_idpel'] ?? null),
                    'customer_name'   => $a->customer_name ?: ($a->assessment->customer_name ?: null),
                    'customer_phone'  => $a->customer_phone ?: ($a->assessment->customer_phone ?: null),
                    'notes'           => $notes,
                ];
                if ($canUpdateTicketId) {
                    $updateData['ticket_id'] = $baku['canonical_id'];
                }
                $a->update($updateData);
                $updated++;
            }
        }
        return $updated;
    }
}

