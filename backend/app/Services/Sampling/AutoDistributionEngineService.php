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
     * Daily Category Allocation Target per QA Evaluator (Default Skema 14 Tiket: Keluhan 6 + Informasi 6 + Gangguan 2)
     */
    public const DAILY_CATEGORY_TARGETS_BAKU = [
        'INFORMASI'  => 6,
        'GANGGUAN'   => 2,
        'KELUHAN'    => 6,
        'PERMOHONAN' => 0,
    ];

    /**
     * Default Daily Service (Layanan) Bucket Capacity per QA Evaluator (Skema Default Baru):
     * - Base Q-Apps 13 Bucket: MYICON (Digilive) = 10/hr + INBOUND = 3/hr
     * - +1 DM/Sosmed di atasnya (Total Base = 14/hr): 2W Awal (tgl 1-15) Full DIGI DM, 2W Akhir (tgl 16-akhir) Full SOSMED
     * - EMAIL: Masuk Under-Team 145, kondisional max 1/hari (dibagi hari, wajib min 1x <= tgl 15 & akhir bulan)
     * - BACK OFFICE & OUTBOND: Di luar Under-Team 145, kondisional max 1/hari jika file diupload (wajib <= tgl 15 & akhir)
     */
    public const DAILY_SERVICE_TARGETS = [
        'I-CHAT'            => 9,
        'LAYANAN DM'        => 1,
        'COMMENT INSTAGRAM' => 0,
        'GOOGLE PLAY'       => 0,
        'INBOUND'           => 3,
        'EMAIL'             => 1,
        'OUTBOND'           => 0,
    ];

    public const SERVICE_QUOTA_SCHEMA_DEFAULT = [
        'I-CHAT'            => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 9, 'conditional' => false, 'in_under_team' => true],
        'LAYANAN DM'        => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 1, 'conditional' => false, 'in_under_team' => true],
        'COMMENT INSTAGRAM' => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 0, 'conditional' => false, 'in_under_team' => true],
        'GOOGLE PLAY'       => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 0, 'conditional' => false, 'in_under_team' => true],
        'INBOUND'           => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 3, 'conditional' => false, 'in_under_team' => true],
        'EMAIL'             => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 1, 'conditional' => true,  'in_under_team' => true],
        'OUTBOND'           => ['max_per_2w' => 1, 'max_per_cso' => 2, 'daily_cap' => 1, 'conditional' => true,  'in_under_team' => true],
    ];

    public const DAILY_TOTAL_PER_QA = 14;
    public const DAILY_TOTAL_PER_QA_BAKU = 14;
    public const DAILY_CATEGORY_TARGETS = self::DAILY_CATEGORY_TARGETS_BAKU;
    public const MAX_PER_AGENT_PER_QA_MONTHLY = 2; // Hard Cap Global: Max 2x/bln (1x di Tgl 1-15 + 1x di Tgl 16-31), 3x Dilarang

    /**
     * Resolve default daily service targets (2027 Unified iChat 4 Sub-Layanan + Non-Digilive tanpa Back Office).
     */
    public static function getDefaultServiceTargetsForDate(\Carbon\Carbon $date): array
    {
        return self::DAILY_SERVICE_TARGETS;
    }

    /**
     * Normalisasi peta target layanan harian (mendukung 7 key 2027 maupun alias lama MYICON/DIGI DM/SOSMED; Back Office dihapus).
     */
    public static function normalizeServiceTargetsMap(array $svc): array
    {
        $u = [];
        foreach ($svc as $k => $v) {
            $u[strtoupper(trim((string)$k))] = max(0, (int)$v);
        }

        $has2027Keys = array_key_exists('I-CHAT', $u)
            || array_key_exists('LAYANAN DM', $u)
            || array_key_exists('COMMENT INSTAGRAM', $u)
            || array_key_exists('GOOGLE PLAY', $u);

        if ($has2027Keys) {
            return [
                'I-CHAT'            => (int)($u['I-CHAT'] ?? ($u['ICHAT'] ?? 0)),
                'LAYANAN DM'        => (int)($u['LAYANAN DM'] ?? ($u['LAYANAN_DM'] ?? 0)),
                'COMMENT INSTAGRAM' => (int)($u['COMMENT INSTAGRAM'] ?? ($u['COMMENT_INSTAGRAM'] ?? 0)),
                'GOOGLE PLAY'       => (int)($u['GOOGLE PLAY'] ?? ($u['GOOGLE_PLAY'] ?? 0)),
                'INBOUND'           => (int)($u['INBOUND'] ?? 0),
                'EMAIL'             => (int)($u['EMAIL'] ?? 0),
                'OUTBOND'           => (int)($u['OUTBOND'] ?? ($u['OUTBOUND'] ?? 0)),
            ];
        }

        $legacyMyIcon = (int)($u['MYICON'] ?? ($u['MY ICON'] ?? 0));
        $legacyDmSoc = (int)($u['DIGI DM'] ?? ($u['DIGI_DM'] ?? 0)) + (int)($u['SOSMED'] ?? ($u['SOCMED'] ?? 0));

        return [
            'I-CHAT'            => $legacyMyIcon,
            'LAYANAN DM'        => $legacyDmSoc,
            'COMMENT INSTAGRAM' => 0,
            'GOOGLE PLAY'       => 0,
            'INBOUND'           => (int)($u['INBOUND'] ?? 0),
            'EMAIL'             => (int)($u['EMAIL'] ?? 0),
            'OUTBOND'           => (int)($u['OUTBOND'] ?? ($u['OUTBOUND'] ?? 0)),
        ];
    }

    /**
     * Detect whether stored/passed service targets represent any standard/legacy system default preset.
     */
    public static function isDefaultOrLegacyServicePreset(array $svc): bool
    {
        $u = [];
        foreach ($svc as $k => $v) {
            $u[strtoupper(trim((string)$k))] = (int)$v;
        }

        if ((int)($u['I-CHAT'] ?? -1) === 9 && (int)($u['LAYANAN DM'] ?? -1) === 1
            && (int)($u['COMMENT INSTAGRAM'] ?? 0) === 0 && (int)($u['GOOGLE PLAY'] ?? 0) === 0
            && (int)($u['INBOUND'] ?? -1) === 3 && (int)($u['EMAIL'] ?? -1) === 1
            && (int)($u['OUTBOND'] ?? 0) === 0) {
            return true;
        }

        $inb = (int)($u['INBOUND'] ?? -1);
        $eml = (int)($u['EMAIL'] ?? -1);
        $dm  = (int)($u['DIGI DM'] ?? ($u['DIGI_DM'] ?? -1));
        $soc = (int)($u['SOSMED'] ?? ($u['SOCMED'] ?? -1));
        $myi = (int)($u['MYICON'] ?? ($u['MY ICON'] ?? -1));
        $ob  = (int)($u['OUTBOND'] ?? ($u['OUTBOUND'] ?? -1));
        $bo  = (int)($u['BACK OFFICE'] ?? ($u['BACK_OFFICE'] ?? -1));

        if ($myi === 10 && $inb === 3 && $eml === 0 && $ob === 0 && $bo === 0 && (($dm === 1 && $soc === 0) || ($dm === 0 && $soc === 1))) {
            return true;
        }
        if ($myi === 7 && $inb === 3 && $eml === 1 && $dm === 0 && $soc === 0 && $ob === 0 && $bo === 0) {
            return true;
        }
        if ($myi === 2 && $inb === 2 && $eml === 1 && $dm === 2 && $soc === 1 && $ob === 1 && $bo === 1) {
            return true;
        }
        if ($myi === 1 && $inb === 1 && $eml === 1 && $dm === 1 && $soc === 1 && $ob === 1 && $bo === 1) {
            return true;
        }
        return false;
    }

    /**
     * Formula 2027 Point 3: Pemetaan via / idVia iChat ke 4 kategori baru pengganti Omni:
     * - Instagram / idVia 5           -> Layanan DM
     * - Instagram Comment / idVia 10  -> Comment Instagram
     * - MyIconnet / idVia 6           -> I-Chat
     * - Play Store Review / Playstore -> Google Play
     */
    public static function resolveIchatSubService($asm): string
    {
        if (!$asm) {
            return 'I-Chat';
        }
        $viaRaw = trim((string)($asm->ichat_via ?? ($asm->via ?? '')));
        $idViaRaw = trim((string)($asm->idVia ?? ($asm->id_via ?? '')));
        $srcLay = trim((string)($asm->source_layanan ?? ($asm->channel ?? '')));
        $hashtag = strtoupper((string)($asm->hashtag ?? ''));
        $notes = strtoupper((string)($asm->notes ?? ''));

        if (preg_match('/#ICHAT_VIA:([A-Z0-9_\-]+)/i', $hashtag, $m)) {
            $tok = strtoupper(str_replace('_', ' ', $m[1]));
            if (str_contains($tok, 'COMMENT')) return 'Comment Instagram';
            if (str_contains($tok, 'LAYANAN DM') || str_contains($tok, 'INSTAGRAM') || $tok === 'DM') return 'Layanan DM';
            if (str_contains($tok, 'PLAY')) return 'Google Play';
            if (str_contains($tok, 'I CHAT') || str_contains($tok, 'ICHAT') || str_contains($tok, 'MYICON')) return 'I-Chat';
        }

        $blob = strtoupper(trim("{$viaRaw} {$srcLay} {$notes}"));
        if (str_contains($blob, 'INSTAGRAM COMMENT') || str_contains($blob, 'COMMENT INSTAGRAM') || str_contains($blob, 'KOMENTAR INSTAGRAM') || $idViaRaw === '10') {
            return 'Comment Instagram';
        }
        if (str_contains($blob, 'PLAY STORE') || str_contains($blob, 'PLAYSTORE') || str_contains($blob, 'GOOGLE PLAY')) {
            return 'Google Play';
        }
        if (str_contains($blob, 'LAYANAN DM') || str_contains($blob, 'INSTAGRAM') || str_contains($blob, 'DM INSTAGRAM') || $idViaRaw === '5') {
            return 'Layanan DM';
        }
        return 'I-Chat';
    }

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

        // 5. Digilive (Live Chat, Digilive, DIGI DM, Omni, Webhook, Portal, Botika, My Icon+, PLN Mobile, Ngaoss, ichat, Chatbot, 2027 iChat sub-services)
        if (str_contains($u, 'DIGILIVE') || str_contains($u, 'LAYANAN DM') || str_contains($u, 'DM INSTAGRAM') || str_contains($u, 'I-CHAT') || str_contains($u, 'DIGI DM') || str_contains($u, 'DIGI_DM') || str_contains($u, 'OMNI') || str_contains($u, 'LIVE CHAT') || str_contains($u, 'LIVECHAT') || str_contains($u, 'CHATBOT') || str_contains($u, 'BOTIKA') || str_contains($u, 'WEBHOOK') || str_contains($u, 'PORTAL') || str_contains($u, 'MY ICON') || str_contains($u, 'MYICON') || str_contains($u, 'PLN') || str_contains($u, 'NGAOSS') || str_contains($u, 'ICHAT') || str_contains($u, 'CHAT')) {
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
     * Helper to resolve standardized Layanan from raw assessment (Formula 2027)
     */
    public static function resolveLayanan($asm, ?array $nakerCaches = null): string
    {
        if (!empty($asm->validated_layanan)) {
            return $asm->validated_layanan;
        }

        $baku = self::resolveBakuTicketInfo($asm);
        $u = strtoupper(trim((string)(($asm->source_layanan ?? '') . ' ' . ($asm->source_ca ?? '') . ' ' . ($asm->source_file ?? '') . ' ' . ($asm->hashtag ?? '') . ' ' . ($asm->notes ?? ''))));
        if ($baku['baku_type'] === 'ICHAT'
            || str_contains($u, '#ICHAT')
            || str_contains($u, 'I-CHAT')
            || str_contains($u, 'LAYANAN DM')
            || str_contains($u, 'COMMENT INSTAGRAM')
            || str_contains($u, 'GOOGLE PLAY')
            || str_contains($u, 'PLAY STORE')) {
            return strtoupper(self::resolveIchatSubService($asm));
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
        if ($valChan === 'Digilive' || $valChan === 'Socmed') {
            return strtoupper(self::resolveIchatSubService($asm));
        }

        $rawChannel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));

        if ($rawChannel === 'Outbound Call' || $rawChannel === 'Email Outbound' || str_contains($u, 'OUTBOUND CALL') || str_contains($u, 'OUTBOND CALL') || str_contains($u, 'EMAIL OUTBOUND') || str_contains($u, 'EMAIL OUTBOND') || str_contains($u, 'OBC')) {
            return 'OUTBOND';
        }

        if ($rawChannel === 'Email' || str_contains($u, 'EMAIL') || str_contains($u, 'MAIL')) {
            return 'EMAIL';
        }

        if ($rawChannel === 'Digilive' || $rawChannel === 'Socmed' || str_contains($u, 'DIGILIVE') || str_contains($u, 'MYICON') || str_contains($u, 'ICHAT')) {
            return strtoupper(self::resolveIchatSubService($asm));
        }

        if ($nakerCaches) {
            $rawName = (string)($asm->agent_name ?? ($asm->agent?->name ?? ''));
            $nik = (string)($asm->employee_id ?? ($asm->agent?->nik ?? ''));
            $cso = NakerVerificationService::classifyCso($rawName, $nik, $nakerCaches);
            if (!empty($cso['employee'])) {
                $asn = $nakerCaches['assignments']->get($cso['employee']->id) ?? null;
                $svcCode = strtoupper((string)($asn->service?->code ?? ''));
                $subSvcUpper = strtoupper(trim((string)($asn->sub_service ?? '')));
                if ($svcCode === 'OUTBOUND_CALL'
                    || ($svcCode === '' && $asn->service_id == 6)
                    || (!str_contains($subSvcUpper, 'EMAIL') && (str_contains($subSvcUpper, 'OUTBOUND') || str_contains($subSvcUpper, 'OUTBOND')))) {
                    return 'OUTBOND';
                }
                if (in_array($svcCode, ['EMAIL_INBOUND', 'EMAIL_OUTBOUND', 'EMAIL'], true)) {
                    return 'EMAIL';
                }
                if (in_array($svcCode, ['DIGILIVE', 'SOCMED'], true)) {
                    return strtoupper(self::resolveIchatSubService($asm));
                }
            }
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

        // Tolak tiket Omni lama (Point 4 & 10: Omni sudah dinonaktifkan)
        $hashtagUpper = strtoupper((string)($cand->hashtag ?? ''));
        $sourceFileLower = strtolower((string)($cand->source_file ?? ''));
        $sourceCaUpper = strtoupper((string)($cand->source_ca ?? ''));
        $isIchat = !empty($cand->ichat_ticket_id)
            || str_contains($hashtagUpper, '#ICHAT')
            || str_starts_with($sourceCaUpper, 'ICHAT_')
            || str_contains($sourceFileLower, 'conversation')
            || str_contains($sourceFileLower, 'ichat');
        $isOmniLegacy = !empty($cand->omni_ticket_id)
            || str_contains($hashtagUpper, '#OMNI')
            || str_contains($sourceFileLower, 'omni')
            || str_contains($sourceFileLower, 'ticket_summary')
            || str_contains($sourceFileLower, 'tickets_summary');
        if ($isOmniLegacy && !$isIchat) {
            return [false, null, null, null, "Tiket Omni sudah dinonaktifkan pada Formula 2027 (Digilive wajib tarikan iChat)", null];
        }

        // Batasi hanya untuk CSO operasional (Back Office dihapus per Formula 2027 Point 10).
        $agentMasterServiceCode = strtoupper(trim((string)($asn->service?->code ?? '')));
        $agentMasterServiceName = strtoupper(trim((string)($asn->service?->name ?? '')));
        $operationalServiceCodes = ['INBOUND', 'DIGILIVE', 'SOCMED', 'EMAIL', 'EMAIL_INBOUND', 'EMAIL_OUTBOUND', 'OUTBOUND_CALL'];
        $nonOperationalServiceCodes = ['SUPERVISOR', 'QUALITY_ASSURANCE', 'TEAM_LEADER', 'TRAINER', 'KOORDINATOR_QA', 'NON_CSO_SUPPORT', 'BACK_OFFICE'];
        $isOperationalRole = in_array($agentMasterServiceCode, $operationalServiceCodes, true)
            || ($agentMasterServiceCode === '' && !preg_match('/(SUPERVISOR|QUALITY|TEAM LEADER|TRAINER|KOORDINATOR|PENDUKUNG|BACK OFFICE|BACKOFFICE)/i', $agentMasterServiceName) && (int)$asn->service_id <= 6);
        if (!$isOperationalRole || in_array($agentMasterServiceCode, $nonOperationalServiceCodes, true)) {
            $srvName = $asn->service?->name ?? "ID {$asn->service_id}";
            return [false, null, null, null, "Layanan '{$srvName}' pada '{$emp->name}' bukan target sampling operasional 2027 (Back Office dihapus)", null];
        }

        $subServiceUpper = strtoupper(trim((string)$asn->sub_service));
        if (str_contains($subServiceUpper, 'NON CSO') || str_contains($subServiceUpper, 'TRAINER') || str_contains($subServiceUpper, 'LEADER') || str_contains($subServiceUpper, 'BACK OFFICE') || str_contains($subServiceUpper, 'BACKOFFICE')) {
            return [false, null, null, null, "Employee '{$emp->name}' tidak masuk sampling operasional ({$asn->sub_service})", null];
        }

        // Resolusi kanal resmi Master NAKER (Socmed & Digilive disatukan menjadi Digilive All 2027)
        $agentMasterChannel = self::resolveChannel($asn->service?->name ?: $asn->sub_service);
        if ($agentMasterChannel === 'Socmed' || $agentMasterServiceCode === 'SOCMED') {
            $agentMasterChannel = 'Digilive';
        }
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

        // Point 10: Tolak tiket Back Office / Internal secara mutlak
        $ticketCategory = strtoupper(trim((string)($cand->category?->name ?? ($cand->category_name ?? ''))));
        $isBoTicket = ($ticketChannel === 'Back Office'
            || str_contains($ticketCategory, 'INTERNAL')
            || str_contains($ticketUpper, 'INTERNAL')
            || str_contains($ticketUpper, 'BACK OFFICE')
            || str_contains($ticketUpper, 'BACKOFFICE')
            || str_contains($ticketUpper, 'ESKALASI BO')
            || str_contains($ticketUpper, 'KETEPATAN ESKALASI BO'));
        if ($isBoTicket) {
            return [false, null, null, null, "Tiket Back Office / Internal dihapus dari sampling Non-Digilive 2027", null];
        }

        // Point 5: Digilive All wajib berasal dari tarikan iChat; Non-Digilive wajib berasal dari iCRM
        $isAgentDigiliveAll = ($agentMasterChannel === 'Digilive' || in_array($agentMasterServiceCode, ['DIGILIVE', 'SOCMED'], true));
        if ($isAgentDigiliveAll) {
            if (!$isIchat) {
                return [false, null, null, null, "CSO Digilive '{$emp->name}' wajib disampling dari tarikan iChat (Point 5)", null];
            }
            $ichatSub = self::resolveIchatSubService($cand);
            return [true, $resolveSvcId('DIGILIVE', 2), 'Digilive', $emp->id, 'OK', strtoupper($ichatSub)];
        }

        if ($isIchat || in_array($ticketChannel, ['Digilive', 'Socmed'], true) || str_contains($ticketUpper, 'ICHAT') || str_contains($ticketUpper, 'LIVE CHAT') || str_contains($ticketUpper, 'MY ICON') || str_contains($ticketUpper, 'MYICON') || str_contains($ticketUpper, 'INSTAGRAM') || str_contains($ticketUpper, 'PLAY STORE')) {
            return [false, null, null, null, "CSO Non-Digilive '{$emp->name}' ({$agentMasterChannel}) hanya disampling dari iCRM Non-Digilive (Point 5)", null];
        }

        // Email Inbound & Email Outbound masuk kelompok EMAIL (iCRM)
        $isEmailTicket = ($ticketChannel === 'Email' || $ticketChannel === 'Email Outbound' || str_contains($ticketUpper, 'EMAIL') || str_contains($ticketUpper, 'MAIL'));
        $isAgentEmail = (in_array($agentMasterServiceCode, ['EMAIL_INBOUND', 'EMAIL_OUTBOUND', 'EMAIL'], true)
            || str_contains($agentMasterServiceName, 'EMAIL')
            || str_contains($subServiceUpper, 'EMAIL')
            || str_contains($agentMasterChannel, 'Email')
            || ($agentMasterServiceCode === '' && in_array($agentServiceId, [4, 5], true)));

        if ($isEmailTicket) {
            if ($isAgentEmail) {
                return [true, $resolveSvcId('EMAIL_INBOUND', $agentServiceId), 'Email', $emp->id, 'OK', 'EMAIL'];
            }
            return [false, null, null, null, "Tiket Email di-handling oleh agen '{$emp->name}' yang bertugas pada '{$agentMasterChannel}'", null];
        }

        // Telepon (Inbound Call vs Outbound Call, termasuk sub_service 'CSO OUTBOUND - CX' pada NAKER)
        $isAgentOutboundCall = ($agentMasterServiceCode === 'OUTBOUND_CALL'
            || str_contains($agentMasterServiceName, 'OUTBOUND CALL')
            || str_contains($agentMasterServiceName, 'OUTBOND CALL')
            || str_contains($subServiceUpper, 'OUTBOUND CALL')
            || str_contains($subServiceUpper, 'OUTBOND CALL')
            || (!str_contains($subServiceUpper, 'EMAIL') && (str_contains($subServiceUpper, 'OUTBOUND') || str_contains($subServiceUpper, 'OUTBOND')))
            || (!str_contains($agentMasterServiceName, 'EMAIL') && (str_contains($agentMasterServiceName, 'OUTBOUND') || str_contains($agentMasterServiceName, 'OUTBOND')))
            || $agentMasterChannel === 'Outbound Call'
            || ($agentMasterServiceCode === '' && $agentServiceId === 6));
        $isAgentInboundCall = ($agentMasterServiceCode === 'INBOUND'
            || (str_contains($agentMasterServiceName, 'INBOUND') && !str_contains($agentMasterServiceName, 'EMAIL'))
            || $agentMasterChannel === 'Inbound'
            || ($agentMasterServiceCode === '' && $agentServiceId === 1));

        $isPhoneTicket = ($ticketChannel === 'Inbound' || $ticketChannel === 'Outbound Call' || str_contains($ticketUpper, 'INBOUND') || str_contains($ticketUpper, 'OUTBOUND') || str_contains($ticketUpper, 'OUTBOND') || str_contains($ticketUpper, 'PHONE') || str_contains($ticketUpper, 'VOICE') || str_contains($ticketUpper, 'CALL') || str_contains($ticketUpper, 'OBC'));
        if ($isPhoneTicket) {
            if ($isAgentOutboundCall) {
                return [true, $resolveSvcId('OUTBOUND_CALL', 6), 'Outbound Call', $emp->id, 'OK', 'OUTBOND'];
            }
            if ($isAgentInboundCall) {
                return [true, $resolveSvcId('INBOUND', 1), 'Inbound', $emp->id, 'OK', 'INBOUND'];
            }
            return [false, null, null, null, "Tiket Telepon di-handling oleh agen '{$emp->name}' yang bertugas pada '{$agentMasterChannel}'", null];
        }

        if ($isAgentEmail) {
            return [true, $resolveSvcId('EMAIL_INBOUND', $agentServiceId), 'Email', $emp->id, 'OK', 'EMAIL'];
        }
        if ($isAgentOutboundCall) {
            return [true, $resolveSvcId('OUTBOUND_CALL', 6), 'Outbound Call', $emp->id, 'OK', 'OUTBOND'];
        }
        if ($isAgentInboundCall) {
            return [true, $resolveSvcId('INBOUND', 1), 'Inbound', $emp->id, 'OK', 'INBOUND'];
        }

        return [
            false,
            null,
            null,
            null,
            "Layanan tiket ('{$ticketChannel}') tidak sesuai dengan layanan Master NAKER ('{$agentMasterChannel}') untuk agen '{$emp->name}'",
            null
        ];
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
    /**
     * Resolve effective H-1 target date & transaction window consistent across Daily Distribution,
     * Extra Quota SPV, and Deficit Analysis.
     */
    public static function resolveTargetDateWindow(?string $dateStr, string $periodCode): array
    {
        if (!empty($dateStr)) {
            $targetDate = Carbon::parse($dateStr);
        } else {
            $latestTx = CaAssessment::where('source', 'CRM_RAW')
                ->where(function ($q) use ($periodCode) {
                    $q->where(\Illuminate\Support\Facades\DB::raw("LEFT(COALESCE(measurement_at, transaction_at), 7)"), '=', $periodCode)
                      ->orWhere('source_file', 'LIKE', "%{$periodCode}%");
                })
                ->whereNotNull('transaction_at')
                ->max('transaction_at');

            if ($latestTx) {
                $txC = Carbon::parse($latestTx);
                $targetDate = ($txC->dayOfWeek === Carbon::FRIDAY)
                    ? $txC->copy()->addDays(3)
                    : $txC->copy()->addDay();
            } else {
                $targetDate = now();
            }
        }

        $allowedMaxPastDays = ($targetDate->dayOfWeek === Carbon::MONDAY) ? 3 : 1;
        return [
            'target_date'           => $targetDate,
            'target_date_str'       => $targetDate->format('Y-m-d'),
            'allowed_max_past_days' => $allowedMaxPastDays,
            'earliest'              => $targetDate->copy()->subDays($allowedMaxPastDays)->startOfDay()->format('Y-m-d H:i:s'),
            'latest'                => $targetDate->copy()->subDay()->endOfDay()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Build active Under-Team CSO identity key lookup & service groups from latest Master NAKER plotting.
     */
    public static function buildUnderTeamLookup(?array $roster = null): array
    {
        $underTeamRoster = $roster ?? SamplingTargetEngineService::getUnderTeamRoster();
        $keySet = [];
        $byGroup = [
            'DIGILIVE' => [],
            'INBOUND'  => [],
            'EMAIL'    => [],
            'OUTBOND'  => [],
        ];

        foreach ($underTeamRoster['all_operational'] as $rosterAg) {
            $agKeys = self::getCsoIdentityKeys($rosterAg->nik, $rosterAg->name, $rosterAg->id);
            $g = $rosterAg->service_group ?? 'INBOUND';
            if (!isset($byGroup[$g])) {
                $byGroup[$g] = [];
            }
            $byGroup[$g][] = ['agent' => $rosterAg, 'keys' => $agKeys];
            foreach ($agKeys as $uk) {
                $keySet[$uk] = true;
            }
        }

        return [
            'roster'   => $underTeamRoster,
            'key_set'  => $keySet,
            'by_group' => $byGroup,
        ];
    }

    /**
     * Auto-verify unmapped Semarang CRM_RAW assessments inside the active H-1 window against Master NAKER.
     */
    public static function autoVerifyRawAssessmentsForWindow(
        string $earliestAllowedDate,
        string $latestAllowedDate,
        array $nakerCaches,
        ?int $smgSiteId,
        callable $resolveAgentId
    ): void {
        $unmappedRaw = CaAssessment::where('source', 'CRM_RAW')
            ->where('is_naker_verified', false)
            ->where(function ($q) use ($earliestAllowedDate, $latestAllowedDate) {
                $q->whereBetween('transaction_at', [$earliestAllowedDate, $latestAllowedDate])
                  ->orWhere(function ($sub) use ($earliestAllowedDate, $latestAllowedDate) {
                      $sub->whereNull('transaction_at')
                          ->whereBetween('measurement_at', [$earliestAllowedDate, $latestAllowedDate]);
                  });
            })
            ->get();

        foreach ($unmappedRaw as $uRaw) {
            if (NakerVerificationService::isNonSemarangSiteId((int)($uRaw->site_id ?? 0))
                || preg_match('/(\.0?1\b|\b(CSO|OB|AS|BO|IB|KOOPS|QA|TL)[\s._]*0?1\b|\bJKT\b|JAKARTA)/i', (string)$uRaw->agent_name)) {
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

    /**
     * Query eligible Semarang CRM_RAW candidate rows inside the strict H-1 window (shared by Distribution, Extra Quota, & Deficit Analysis).
     */
    public static function queryRawCandidatesForDateWindow(string $earliestAllowedDate, string $latestAllowedDate, ?int $smgSiteId = null)
    {
        return CaAssessment::where('source', 'CRM_RAW')
            ->with(['category', 'subCategory'])
            ->select(
                'id', 'ticket_id', 'icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'idca', 'agent_id', 'employee_id', 'site_id', 'agent_name',
                'source_layanan', 'source', 'source_ca', 'source_file', 'service_id', 'category_id', 'sub_category_id', 'transaction_at',
                'measurement_at', 'created_at', 'transaction_duration_seconds', 'cso_classification', 'is_naker_verified', 'is_bad_rating', 'hashtag',
                'summary', 'customer_name', 'customer_type', 'customer_idpel', 'customer_phone'
            )
            ->where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function ($q) use ($smgSiteId) {
                if ($smgSiteId) {
                    $q->where('site_id', $smgSiteId)->orWhereNull('site_id');
                } else {
                    $q->where('site_id', 1)->orWhereNull('site_id');
                }
            })
            ->where(function ($q) use ($earliestAllowedDate, $latestAllowedDate) {
                $q->whereBetween('transaction_at', [$earliestAllowedDate, $latestAllowedDate])
                  ->orWhere(function ($sub) use ($earliestAllowedDate, $latestAllowedDate) {
                      $sub->whereNull('transaction_at')
                          ->whereBetween('measurement_at', [$earliestAllowedDate, $latestAllowedDate]);
                  });
            })
            ->where(function ($q) {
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
                self::applyExcludeNgaossTicketFilter($q, 'ticket_id', true);
            })
            ->where(function ($q) {
                $q->whereNull('summary')
                  ->orWhere(function ($sq) {
                      $sq->where('summary', 'not like', '%TIDAK ADA RESPON%')
                         ->where('summary', 'not like', '%NO RESPONSE%')
                         ->where('summary', 'not like', '%NO RESPON%')
                         ->where('summary', 'not like', '%TIDAK RESPON%')
                         ->where('summary', 'not like', '%DUMMY%')
                         ->where('summary', 'not like', '%TEST%');
                  });
            })
            ->whereDoesntHave('subCategory', function ($sq) {
                $sq->where('name', 'like', '%TIDAK ADA RESPON%')
                   ->orWhere('name', 'like', '%NO RESPONSE%')
                   ->orWhere('name', 'like', '%NO RESPON%')
                   ->orWhere('name', 'like', '%TIDAK RESPON%');
            });
    }

    /**
     * Map canonical 2027 service label (I-CHAT, LAYANAN DM, INBOUND, EMAIL, OUTBOND, ...) to [channelName, serviceId].
     */
    public static function resolveCanonicalChannelForLayanan(string $layanan, array $svcIdsByCode, $candidate = null): array
    {
        return match ($layanan) {
            'EMAIL' => ['Email', $svcIdsByCode['EMAIL_INBOUND'] ?? ($svcIdsByCode['EMAIL_OUTBOUND'] ?? ($svcIdsByCode['EMAIL'] ?? ($candidate?->validated_service_id ?? 4)))],
            'I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY' => ['Digilive', $svcIdsByCode['DIGILIVE'] ?? ($candidate?->validated_service_id ?? 2)],
            'OUTBOND' => ['Outbound Call', $svcIdsByCode['OUTBOUND_CALL'] ?? ($candidate?->validated_service_id ?? 6)],
            default => ['Inbound', $svcIdsByCode['INBOUND'] ?? ($candidate?->validated_service_id ?? 1)],
        };
    }

    /**
     * Distribution Engine V2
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

        $targetDate = $dateStr ? Carbon::parse($dateStr) : now();
        $targetDateString = $targetDate->format('Y-m-d');
        $halfPeriodKey = SamplingTargetEngineService::getHalfPeriodKey($targetDate); // '2w_awal' (tgl 1-15) | '2w_akhir' (tgl 16-akhir)
        $remainingWorkDaysInHalf = SamplingTargetEngineService::getRemainingWorkDaysInHalf($targetDate);

        // 1. Resolve service (layanan) composition targets (Formula 2027: 4 iChat Sub-Layanan + Non-Digilive tanpa Back Office)
        $defaultSvcForDate = self::getDefaultServiceTargetsForDate($targetDate);
        $serviceTargets = $defaultSvcForDate;
        $isUsingDefaultServiceSchema = true;

        if (!empty($customServiceTargets)) {
            $serviceTargets = self::normalizeServiceTargetsMap($customServiceTargets);
            if (self::isDefaultOrLegacyServicePreset($customServiceTargets) || self::isDefaultOrLegacyServicePreset($serviceTargets)) {
                $serviceTargets = $defaultSvcForDate;
                $isUsingDefaultServiceSchema = true;
            } else {
                $isUsingDefaultServiceSchema = false;
            }
            $period->update(['daily_service_composition' => $serviceTargets]);
        } elseif (!empty($period->daily_service_composition) && is_array($period->daily_service_composition)) {
            $rawSavedSvc = $period->daily_service_composition;
            $savedSvc = self::normalizeServiceTargetsMap($rawSavedSvc);
            if (self::isDefaultOrLegacyServicePreset($rawSavedSvc) || self::isDefaultOrLegacyServicePreset($savedSvc)) {
                $serviceTargets = $defaultSvcForDate;
                $isUsingDefaultServiceSchema = true;
                $period->update(['daily_service_composition' => $serviceTargets]);
            } else {
                $serviceTargets = $savedSvc;
                $isUsingDefaultServiceSchema = false;
            }
        }

        // 2. Resolve category composition targets (Default Skema 14: Keluhan 6, Informasi 6, Gangguan 2, Permohonan 0)
        $categoryTargets = self::DAILY_CATEGORY_TARGETS;
        if (!empty($customCategoryTargets)) {
            $cleaned = [];
            foreach ($customCategoryTargets as $k => $v) {
                $cleaned[strtoupper(trim((string)$k))] = max(0, (int)$v);
            }
            $categoryTargets = [
                'INFORMASI'  => isset($cleaned['INFORMASI']) ? $cleaned['INFORMASI'] : 6,
                'GANGGUAN'   => isset($cleaned['GANGGUAN']) ? $cleaned['GANGGUAN'] : 2,
                'KELUHAN'    => isset($cleaned['KELUHAN']) ? $cleaned['KELUHAN'] : 6,
                'PERMOHONAN' => isset($cleaned['PERMOHONAN']) ? $cleaned['PERMOHONAN'] : 0,
            ];
            $period->update(['daily_category_composition' => $categoryTargets]);
        } elseif (!empty($period->daily_category_composition) && is_array($period->daily_category_composition)) {
            $savedCat = [
                'INFORMASI'  => max(0, (int)($period->daily_category_composition['INFORMASI'] ?? 6)),
                'GANGGUAN'   => max(0, (int)($period->daily_category_composition['GANGGUAN'] ?? 2)),
                'KELUHAN'    => max(0, (int)($period->daily_category_composition['KELUHAN'] ?? 6)),
                'PERMOHONAN' => max(0, (int)($period->daily_category_composition['PERMOHONAN'] ?? 0)),
            ];
            $savedCatSum = array_sum($savedCat);
            if ($isUsingDefaultServiceSchema && in_array($savedCatSum, [3, 10, 11, 15], true)) {
                $categoryTargets = self::DAILY_CATEGORY_TARGETS;
                $period->update(['daily_category_composition' => $categoryTargets]);
            } else {
                $categoryTargets = $savedCat;
            }
        }

        $catSum = array_sum($categoryTargets);
        $svcSum = array_sum($serviceTargets);

        $isDefaultUnderTeamMode = $isUsingDefaultServiceSchema || (bool)($options['use_under_team_2w'] ?? true);

        // Penentuan total kuota dasar harian per QA (Default = 14: 10 MYICON + 3 INBOUND + 1 DM/Sosmed; + kondisional Email/BO/OB)
        if ($activeMode === 'layanan') {
            $dailyTotalPerQa = ($svcSum > 0) ? $svcSum : ($catSum > 0 ? $catSum : self::DAILY_TOTAL_PER_QA_BAKU);
        } else {
            $dailyTotalPerQa = ($catSum > 0) ? $catSum : ($svcSum > 0 ? $svcSum : self::DAILY_TOTAL_PER_QA_BAKU);
        }

        // Load Under-Team Q-Apps Roster (~145 CSO) + Kluster A/B/C/D (fallback kompatibilitas), Weekly CSO Mode, Checklist & Rules
        $underTeamRoster = SamplingTargetEngineService::getUnderTeamRoster();
        $clusterData = SamplingTargetEngineService::getOrBuildCsoClusters($period);
        $agentClusterMap = $clusterData['agent_cluster_map'] ?? [];
        $activeWeekKey = SamplingTargetEngineService::getActiveWeekKey($targetDate);
        $weeklyRotation = $clusterData['rotation'][$activeWeekKey] ?? ($clusterData['rotation']['w1'] ?? []);

        $weeklyTargets = $period->weekly_quota_targets ?: [];
        $csoPolicy = $period->cso_sampling_policy ?: [];
        // Strict 0x Only Policy per Target 1 (Tgl 1–15) & Target 2 (Tgl 16–Akhir Bulan):
        // Setiap CSO yang sudah terisi slotnya (>= 1) pada paruh berjalan DILARANG didistribusikan ulang ke QA yang sama.
        $explicitCsoMode = 1;
        $weeklyCsoMode = 1;
        $releaseUncompletedLock = !empty($options['release_uncompleted_lock']);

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

        // 2b. Fetch already assigned tickets in this period & build equal Under-Team set + SPV S.1/S.2 lock map
        $digiliveLockMap = SamplingTargetEngineService::getDigiliveServiceLockMap($period->id);
        $activeLockSlot = ($halfPeriodKey === '2w_awal') ? 's1' : 's2';

        $underTeamLookup = self::buildUnderTeamLookup($underTeamRoster);
        $underTeamKeySet = $underTeamLookup['key_set'];
        $underTeamByGroup = $underTeamLookup['by_group'];

        $existingAssignments = SamplingAssignment::with(['assessment', 'agent'])->where('sampling_period_id', $period->id)->get();
        $assignedTicketIds = [];
        $assignedAssessmentIds = [];
        $agentsAssignedToday = [];      // [ csoKey => global count today ] (soft penalty antar QA)
        $qaAgentsAssignedToday = [];    // [ qaName => [ csoKey => count today ] ] (strict max 1/QA/hari)
        $agentCountPerQa = [];          // [ qaName => [ csoKey => monthly count ] ]
        $halfAgentCountPerQa = [];      // [ qaName => [ csoKey => half-period count (2w_awal / 2w_akhir) ] ]
        $csoOverallCount = [];          // [ csoKey => monthly total active_or_completed ]
        $csoHalfOverallCount = [];      // [ csoKey => 2-week period total active_or_completed ]
        $weeklyServiceCountPerQa = [];  // [ qaName => [ svc => count in activeWeekKey ] ]
        $monthlyServiceCountPerQa = []; // [ qaName => [ svc => count in month ] ]
        $halfServiceDaysPerQa = [];     // [ qaName => [ svc => [ 'Y-m-d' => true ] ] ]

        $stickyLockedMap = SamplingTargetEngineService::getStickyLockedMap($period);
        $qaCanonicalForLock = SamplingTargetEngineService::buildQaCanonicalLookup($qaNames);
        $stickyPerQa = [];
        foreach (($stickyLockedMap['per_qa'] ?? []) as $rawQa => $halvesMap) {
            $canonQa = SamplingTargetEngineService::resolveCanonicalQaName($rawQa, $qaCanonicalForLock);
            $stickyPerQa[$canonQa] = $halvesMap;
        }

        // Pre-scan non-today active/completed assignments per [canonQa][agent_id][halfKey] to handle release_uncompleted_lock accurately
        $otherDayActiveInHalf = [];
        $todayAssignedPairsToUnlock = [];
        foreach ($existingAssignments as $eaScan) {
            if ($eaScan->status === 'CANCELLED') continue;
            $cQaScan = SamplingTargetEngineService::resolveCanonicalQaName($eaScan->evaluator_name, $qaCanonicalForLock);
            $eaHalf = $eaScan->assigned_at ? SamplingTargetEngineService::getHalfPeriodKey($eaScan->assigned_at) : '2w_awal';
            $isTodayAssigned = $eaScan->status === 'ASSIGNED' && $eaScan->assigned_at && $eaScan->assigned_at->isSameDay($targetDateCarbon);
            if ($clearExistingForDay && $isTodayAssigned) {
                $todayAssignedPairsToUnlock[] = [
                    'evaluator_name' => $cQaScan,
                    'agent_id'       => (int)$eaScan->agent_id,
                    'half'           => $eaHalf,
                ];
            } else {
                $otherDayActiveInHalf[$cQaScan][(int)$eaScan->agent_id][$eaHalf] = true;
            }
        }

        $unlockedTodayCsoKeySet = [];
        if ($clearExistingForDay && $releaseUncompletedLock) {
            foreach ($todayAssignedPairsToUnlock as $pair) {
                $pQa = $pair['evaluator_name'];
                $pAgId = $pair['agent_id'];
                $pHalf = $pair['half'];
                if ($pHalf === $halfPeriodKey && empty($otherDayActiveInHalf[$pQa][$pAgId][$pHalf])) {
                    $agObj = $agentsById->get($pAgId);
                    $pKeys = self::getCsoIdentityKeys($agObj?->nik, $agObj?->name, $pAgId);
                    foreach ($pKeys as $pk) {
                        $unlockedTodayCsoKeySet[$pQa][$pk] = true;
                    }
                }
            }
        }

        foreach ($existingAssignments as $ea) {
            $qa = SamplingTargetEngineService::resolveCanonicalQaName($ea->evaluator_name, $qaCanonicalForLock);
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
                if (!isset($halfAgentCountPerQa[$qa])) {
                    $halfAgentCountPerQa[$qa] = [];
                }
                $csoKeyInc($agentCountPerQa[$qa], $csoKeys);
                $csoKeyInc($csoOverallCount, $csoKeys);

                $eaSvc = self::resolveLayanan($ea->assessment ?: $ea, $nakerCaches);
                $monthlyServiceCountPerQa[$qa][$eaSvc] = ($monthlyServiceCountPerQa[$qa][$eaSvc] ?? 0) + 1;

                $eaHalfKey = $ea->assigned_at ? SamplingTargetEngineService::getHalfPeriodKey($ea->assigned_at) : '2w_awal';
                if ($eaHalfKey === $halfPeriodKey) {
                    $wasFirstInHalfForQa = ($csoKeyMax($halfAgentCountPerQa[$qa], $csoKeys) === 0);
                    $csoKeyInc($halfAgentCountPerQa[$qa], $csoKeys);
                    if ($wasFirstInHalfForQa) {
                        $csoKeyInc($csoHalfOverallCount, $csoKeys);
                    }
                    if ($ea->assigned_at) {
                        $halfServiceDaysPerQa[$qa][$eaSvc][$ea->assigned_at->format('Y-m-d')] = true;
                    }
                }

                if ($ea->assigned_at && SamplingTargetEngineService::getActiveWeekKey($ea->assigned_at) === $activeWeekKey) {
                    $weeklyServiceCountPerQa[$qa][$eaSvc] = ($weeklyServiceCountPerQa[$qa][$eaSvc] ?? 0) + 1;
                }

                // Track CSOs who already have an assignment on targetDate (per QA strictly + globally for balancing)
                if ($ea->assigned_at && $ea->assigned_at->isSameDay($targetDateCarbon)) {
                    $csoKeyInc($agentsAssignedToday, $csoKeys);
                    if (!isset($qaAgentsAssignedToday[$qa])) {
                        $qaAgentsAssignedToday[$qa] = [];
                    }
                    $csoKeyInc($qaAgentsAssignedToday[$qa], $csoKeys);
                }
            }
        }

        // Merge persistent sticky locks from sampling_target_cso into halfAgentCountPerQa & csoHalfOverallCount
        // so CSOs already slotted in Target 1 (Tgl 1–15) or Target 2 (Tgl 16–Akhir) stay locked even after ticket recall/reset.
        foreach ($stickyPerQa as $lockedQa => $halvesMap) {
            foreach (($halvesMap[$halfPeriodKey] ?? []) as $ck => $isLocked) {
                if (!$isLocked) continue;
                if (!empty($unlockedTodayCsoKeySet[$lockedQa][$ck])) continue;
                if (($halfAgentCountPerQa[$lockedQa][$ck] ?? 0) < 1) {
                    $halfAgentCountPerQa[$lockedQa][$ck] = 1;
                    $csoHalfOverallCount[$ck] = ($csoHalfOverallCount[$ck] ?? 0) + 1;
                }
                if (($agentCountPerQa[$lockedQa][$ck] ?? 0) < 1) {
                    $agentCountPerQa[$lockedQa][$ck] = 1;
                    $csoOverallCount[$ck] = ($csoOverallCount[$ck] ?? 0) + 1;
                }
            }
        }

        // Auto-verifikasi instan pada assessment CRM_RAW yang belum ter-link ke NAKER
        self::autoVerifyRawAssessmentsForWindow($earliestAllowedDate, $latestAllowedDate, $nakerCaches, $smgSiteId, $resolveAgentId);

        // 3. Query all eligible raw CRM assessments from DB across verified sites (excluding TIDAK ADA RESPON)
        $allAssessments = self::queryRawCandidatesForDateWindow($earliestAllowedDate, $latestAllowedDate, $smgSiteId)->get();

        if ($allAssessments->isEmpty()) {
            throw new \Exception("Tiket transaksi mentah CRM untuk tanggal distribusi {$targetDateString} (skema transaksi H-1) belum tersedia di pool cadangan. Pastikan file tarikan CRM harian terbaru telah diunggah di Modul 7.");
        }

        // Categorize available pools by 7 Active 2027 Services and 4 Categories (No Back Office / No Omni)
        $servicePools = [
            'I-CHAT'            => collect(),
            'LAYANAN DM'        => collect(),
            'COMMENT INSTAGRAM' => collect(),
            'GOOGLE PLAY'       => collect(),
            'INBOUND'           => collect(),
            'EMAIL'             => collect(),
            'OUTBOND'           => collect(),
        ];
        $categorizedPool = [
            'INFORMASI'  => collect(),
            'GANGGUAN'   => collect(),
            'KELUHAN'    => collect(),
            'PERMOHONAN' => collect(),
        ];
        $categorizedServicePools = [
            'PERMOHONAN' => ['I-CHAT' => collect(), 'LAYANAN DM' => collect(), 'COMMENT INSTAGRAM' => collect(), 'GOOGLE PLAY' => collect(), 'INBOUND' => collect()],
            'KELUHAN'    => ['I-CHAT' => collect(), 'LAYANAN DM' => collect(), 'COMMENT INSTAGRAM' => collect(), 'GOOGLE PLAY' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'OUTBOND' => collect()],
            'GANGGUAN'   => ['I-CHAT' => collect(), 'LAYANAN DM' => collect(), 'COMMENT INSTAGRAM' => collect(), 'GOOGLE PLAY' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'OUTBOND' => collect()],
            'INFORMASI'  => ['I-CHAT' => collect(), 'LAYANAN DM' => collect(), 'COMMENT INSTAGRAM' => collect(), 'GOOGLE PLAY' => collect(), 'INBOUND' => collect(), 'EMAIL' => collect(), 'OUTBOND' => collect()],
        ];
        $badRatingDigiliveCandidates = collect();

        $seenCandidateTicketIds = [];

        foreach ($allAssessments as $asm) {
            // Validasi interaksi Human Agent vs Bot/NOC/Otomasi & Ambigu (SOP Rule)
            if (!self::isValidHumanAgentTicket($asm)) {
                continue;
            }

            $isCandidateBadRating = !empty($asm->is_bad_rating)
                || self::matchesPriorityBadRating($asm, $eliminationLookup);
            if (self::isEliminatedTicket($asm, $eliminationLookup, $isCandidateBadRating)) {
                continue; // Skip ticket matching Real Monitoring, NGAOSS, or Non-CSO/Already-Sampled Bad Rating
            }

            // Validasi ketat kesesuaian data tiket terhadap data layanan penugasan Master NAKER agen
            [$isValidNaker, $valSvcId, $valChan, $valEmpId, $nakerMsg, $valLayanan] = self::validateCandidateAgainstMasterNaker($asm, $nakerCaches);
            if (!$isValidNaker && $isCandidateBadRating) {
                // Bad Rating Pelayanan CSO tetap diprioritaskan di Digilive selama agen terbukti Human CSO Semarang operasional NAKER (termasuk CSO perbantuan)
                $brCso = NakerVerificationService::classifyCso((string)$asm->agent_name, (string)$asm->employee_id, $nakerCaches);
                $brEmp = $brCso['employee'] ?? null;
                $brAsn = $brEmp ? ($nakerCaches['assignments']->get($brEmp->id) ?? null) : null;
                $brCode = strtoupper(trim((string)($brAsn?->service?->code ?? '')));
                $brNonOp = ['SUPERVISOR', 'QUALITY_ASSURANCE', 'TEAM_LEADER', 'TRAINER', 'KOORDINATOR_QA', 'NON_CSO_SUPPORT', 'BACK_OFFICE'];
                if (
                    $brCso['classification'] === NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER
                    && !empty($brCso['is_naker_verified'])
                    && !empty($brCso['is_semarang'])
                    && $brEmp
                    && (!$brAsn || !in_array($brCode, $brNonOp, true))
                ) {
                    $digIdFallback = $nakerCaches['services_by_code']['DIGILIVE'] ?? ($valSvcId ?: 2);
                    $isValidNaker = true;
                    $valSvcId = $digIdFallback;
                    $valChan = 'Digilive';
                    $valEmpId = $brEmp->id;
                    $valLayanan = strtoupper(self::resolveIchatSubService($asm));
                }
            }
            if (!$isValidNaker) {
                continue; // Lewati tiket yang layanannya tidak sesuai data layanan Master NAKER agen
            }
            $asm->validated_service_id = $valSvcId;
            $asm->validated_channel = $valChan;
            $asm->validated_employee_id = $valEmpId;
            $asm->validated_layanan = $valLayanan ?? self::resolveLayanan($asm, $nakerCaches);

            // Resolusi Identitas Tiket Baku (iChat untuk Digilive, iCRM untuk lainnya)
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
            if (!empty($bakuInfo['ichat_id'])) {
                $seenCandidateTicketIds[$bakuInfo['ichat_id']] = true;
            }

            $cat = self::resolveCategoryName($asm);
            $layanan = $asm->validated_layanan ?: self::resolveLayanan($asm, $nakerCaches);
            $asm->resolved_category = $cat;
            $asm->resolved_layanan = $layanan;

            // Tiket Bad Rating Digilive dipisahkan ke jalur Prioritas Pertama (Fase 0B) sebelum pool reguler
            $isDigiliveLayanan = in_array($layanan, ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'], true)
                || strcasecmp((string)$asm->validated_channel, 'Digilive') === 0;
            if ($isCandidateBadRating && $isDigiliveLayanan) {
                if (!in_array($layanan, ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'], true)) {
                    $layanan = strtoupper(self::resolveIchatSubService($asm));
                    $asm->resolved_layanan = $layanan;
                }
                $badRatingDigiliveCandidates->push($asm);
                continue;
            }
            if ($isCandidateBadRating) {
                continue;
            }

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

        $totalValidCandidates = $badRatingDigiliveCandidates->count() + array_sum(array_map(fn($c) => count($c), $categorizedPool));
        if ($totalValidCandidates === 0) {
            throw new \Exception("Tiket transaksi mentah CRM yang memenuhi aturan tanggal harian (transaksi H-1 / maksimal {$allowedMaxPastDays} hari terakhir) belum tersedia di pool cadangan. Pastikan file tarikan CRM harian terbaru telah diunggah di Modul 7.");
        }

        // Shuffle each fine-grained pool for fairness, then prioritize least-sampled CSOs in active 2-week window first
        foreach ($categorizedServicePools as $cKey => $svcs) {
            foreach ($svcs as $sKey => $col) {
                $categorizedServicePools[$cKey][$sKey] = $col->shuffle()->sortBy(function($cand) use ($resolveCsoKeys, $csoKeyMax, $csoHalfOverallCount, $csoOverallCount) {
                    $keys = $resolveCsoKeys($cand);
                    return ($csoKeyMax($csoHalfOverallCount, $keys) * 100) + $csoKeyMax($csoOverallCount, $keys);
                })->values();
            }
        }

        $now = now();
        $recordsToInsert = [];
        $allocatedPerQa = [];
        $serviceCountPerQa = [];
        $badRatingAllocatedPerQaToday = [];

        foreach ($qaNames as $qaName) {
            $badRatingAllocatedPerQaToday[$qaName] = 0;
            $allocatedPerQa[$qaName] = [
                'TOTAL' => 0,
            ];
            $serviceCountPerQa[$qaName] = [
                'I-CHAT'            => 0,
                'LAYANAN DM'        => 0,
                'COMMENT INSTAGRAM' => 0,
                'GOOGLE PLAY'       => 0,
                'INBOUND'           => 0,
                'EMAIL'             => 0,
                'OUTBOND'           => 0,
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
                if (!empty($tqa->is_bad_rating) || strtoupper((string)$tqa->assignment_type) === 'BAD_RATING') {
                    $badRatingAllocatedPerQaToday[$qaName]++;
                }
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
            'PERMOHONAN' => ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'INBOUND'],
            'KELUHAN'    => ['LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'EMAIL', 'OUTBOND', 'INBOUND', 'I-CHAT'],
            'GANGGUAN'   => ['LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'EMAIL', 'OUTBOND', 'INBOUND', 'I-CHAT'],
            'INFORMASI'  => ['EMAIL', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'OUTBOND', 'INBOUND', 'I-CHAT'],
        ];

        // Resolusi canonical channel & service_id standar berbasis ID layanan aktual di DB
        $svcIdsByCode = $nakerCaches['services_by_code'] ?? [];
        $resolveCanonicalChannelInfo = fn($layanan, $candidate) => self::resolveCanonicalChannelForLayanan((string)$layanan, $svcIdsByCode, $candidate);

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

        // Helper: Monthly hard cap = 2x/CSO/QA (1x di Target 1 + 1x di Target 2); per 2-week tetap Strict 0x Only (1x)
        $getMaxCsoForService = function (string $svc): int {
            return self::MAX_PER_AGENT_PER_QA_MONTHLY;
        };

        $digiliveGroupSvcsList = ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'];
        $digiliveGroupCapSum = array_sum(array_map(fn($s) => (int)($serviceTargets[$s] ?? 0), $digiliveGroupSvcsList));

        $canAssignServiceForQa = function (string $qaName, string $svc, bool $allowDailyFlex = false) use (
            &$serviceCountPerQa,
            $serviceTargets,
            $enforceServiceCaps,
            $digiliveGroupSvcsList,
            $digiliveGroupCapSum
        ): bool {
            if ($enforceServiceCaps && !$allowDailyFlex) {
                $dailyCap = (int)($serviceTargets[$svc] ?? 0);
                if ($dailyCap <= 0) {
                    return false;
                }
                if (($serviceCountPerQa[$qaName][$svc] ?? 0) >= $dailyCap) {
                    return false;
                }
                if (in_array($svc, $digiliveGroupSvcsList, true) && $digiliveGroupCapSum > 0) {
                    $digUsed = array_sum(array_map(fn($dSvc) => (int)($serviceCountPerQa[$qaName][$dSvc] ?? 0), $digiliveGroupSvcsList));
                    if ($digUsed >= $digiliveGroupCapSum) {
                        return false;
                    }
                }
            }
            return true;
        };

        // Helper: Find best eligible candidate honoring Per-QA Under-Team 2-Week 1x rule, Per-QA Same-Day uniqueness, & Equity
        $findBestCandidate = function (
            string $qaName,
            array $allowedCategories,
            array $allowedServices,
            array $subCategoryChecklist,
            bool $strictSubCat,
            bool $allowOptional2x,
            bool $allowCrossCluster,
            int $maxTodayPerAgent,
            bool $allowDailyFlex = false,
            bool $underTeamOnly = false
        ) use (
            &$categorizedServicePools,
            &$assignedTicketIds,
            &$assignedAssessmentIds,
            &$agentsAssignedToday,
            &$qaAgentsAssignedToday,
            &$agentCountPerQa,
            &$halfAgentCountPerQa,
            &$csoOverallCount,
            &$csoHalfOverallCount,
            $underTeamKeySet,
            $qaNames,
            $resolveAgentId,
            $resolveCsoKeys,
            $csoKeyMax,
            $agentClusterMap,
            $resolveQaCluster,
            $getMaxCsoForService,
            $canAssignServiceForQa,
            $isDefaultUnderTeamMode,
            $remainingWorkDaysInHalf,
            $digiliveLockMap,
            $activeLockSlot
        ) {
            $qaActiveCluster = $resolveQaCluster($qaName);
            $bestPick = null;
            $bestScore = PHP_INT_MAX;

            foreach ($allowedCategories as $catIdx => $cat) {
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

                        // Formula 2027 Point 1 & 2: Wajib patuhi penguncian layanan iChat oleh SPV pada S.1 (1-15) / S.2 (16-31)
                        $lockedIchatSvc = $digiliveLockMap[(int)$agId][$activeLockSlot] ?? null;
                        if ($lockedIchatSvc !== null) {
                            $candIchatSvc = self::resolveIchatSubService($cand);
                            if (strcasecmp($candIchatSvc, $lockedIchatSvc) !== 0) {
                                continue;
                            }
                        }

                        // Under-Team Filter: pastikan mengambil CSO operasional aktif sesuai NAKER
                        if ($underTeamOnly && !empty($underTeamKeySet)) {
                            $inUnderTeam = false;
                            foreach ($csoKeys as $ck) {
                                if (isset($underTeamKeySet[$ck])) {
                                    $inUnderTeam = true;
                                    break;
                                }
                            }
                            if (!$inUnderTeam) continue;
                        }

                        // Strict Same-Day Uniqueness PER QA (1 nama CSO max 1 tiket/hari pada bucket QA tsb)
                        if ($csoKeyMax($qaAgentsAssignedToday[$qaName] ?? [], $csoKeys) >= $maxTodayPerAgent) continue;

                        // Hard Monthly Cap (Max 2x/bln/QA)
                        $currentQaAgentCount = $csoKeyMax($agentCountPerQa[$qaName] ?? [], $csoKeys);
                        if ($currentQaAgentCount >= $svcMaxCso) continue;

                        // Active 2-Week Window Strict 0x Only Cap:
                        // Jika slot Target 1 (Tgl 1-15) atau Target 2 (Tgl 16-Akhir) CSO sudah terisi (>= 1),
                        // dilarang keras mendistribusikan CSO ini lagi ke QA yang sama di paruh tsb.
                        $qaHalfCount = $csoKeyMax($halfAgentCountPerQa[$qaName] ?? [], $csoKeys);
                        if ($qaHalfCount >= 1) continue;

                        // Site-Wide Half-Period Cap (Opsi B: Maks 7 QA per CSO di Target 1 & 7 QA di Target 2 -> 0/7)
                        $siteHalfCap = SamplingTargetEngineService::MAX_SITE_SLOTS_PER_CSO_PER_HALF;
                        $csoSiteHalfNow = $csoKeyMax($csoHalfOverallCount, $csoKeys);
                        if ($csoSiteHalfNow >= $siteHalfCap) continue;

                        $csoDone = $csoKeyMax($csoOverallCount, $csoKeys);
                        if ($csoDone >= ($siteHalfCap * $svcMaxCso)) continue;

                        $inActiveCluster = ($qaActiveCluster === null) || (($agentClusterMap[$agId] ?? null) === $qaActiveCluster);
                        if (!$allowCrossCluster && !$inActiveCluster) continue;

                        $matchesSub = empty($catSubChecklist) ? true : self::matchesSubCategoryList($cand, $catSubChecklist);
                        if ($strictSubCat && !empty($catSubChecklist) && !$matchesSub) continue;

                        $candSubUpper = strtoupper(preg_replace('/\s+/', ' ', trim((string)($cand->subCategory->name ?? ''))));
                        $isPlaceholderSub = $candSubUpper === '' || in_array($candSubUpper, [
                            '-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA',
                            'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)',
                            'LIVECHAT', 'LIVE CHAT', 'BELUM TERKLASIFIKASI (ICRM)',
                        ], true);

                        // Scoring prioritas adil & merata (Target 1 / Target 2):
                        // 1. Non-placeholder & kecocokan checklist sub-kategori
                        // 2. CSO yang masih 0 di seluruh QA pada Target 1/2 berjalan diprioritaskan utama
                        // 3. CSO yang belum disentuh QA manapun hari ini (sebar merata lintas QA)
                        // 4. Bonus percepatan menjelang batas akhir Tgl 15 / Tgl 31
                        $globalTodayCount = $csoKeyMax($agentsAssignedToday, $csoKeys);
                        $overallHalf = $csoKeyMax($csoHalfOverallCount, $csoKeys);
                        $score = 0;
                        if ($isPlaceholderSub) $score += 200000;
                        if (!empty($catSubChecklist) && !$matchesSub) $score += 100000;
                        $score += ($globalTodayCount * 10000);
                        $score += ($overallHalf === 0
                            ? ($remainingWorkDaysInHalf <= 3 ? 0 : 2000)
                            : (15000 + min($overallHalf, 50) * 1000));
                        $score += ($catIdx * 20);
                        if (!$inActiveCluster) $score += 5;

                        if ($score < $bestScore) {
                            $bestScore = $score;
                            $bestPick = [$cand, $cat, $svc, $idx];
                            if ($score === 0 && !$isPlaceholderSub && $matchesSub) {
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
            &$qaAgentsAssignedToday,
            &$csoOverallCount,
            &$csoHalfOverallCount,
            &$agentCountPerQa,
            &$halfAgentCountPerQa,
            &$serviceCountPerQa,
            &$weeklyServiceCountPerQa,
            &$monthlyServiceCountPerQa,
            &$halfServiceDaysPerQa,
            &$allocatedPerQa,
            &$allocatedSubCategories,
            &$badRatingAllocatedPerQaToday,
            &$recordsToInsert,
            $targetDateString,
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
            if ($foundKey !== null && isset($categorizedServicePools[$foundCategory][$foundLayanan])) {
                $categorizedServicePools[$foundCategory][$foundLayanan]->forget($foundKey);
            }
            $bakuInfo = $foundCandidate->baku_ticket_info ?? self::resolveBakuTicketInfo($foundCandidate);
            $tid = $bakuInfo['canonical_id'];
            $agId = $resolveAgentId($foundCandidate);
            $csoKeys = $resolveCsoKeys($foundCandidate, $agId);
            $isBadRatingCand = !empty($foundCandidate->is_bad_rating);

            $assignedTicketIds[$tid] = true;
            if (!empty($bakuInfo['icrm_id'])) $assignedTicketIds[$bakuInfo['icrm_id']] = true;
            if (!empty($bakuInfo['ichat_id'])) $assignedTicketIds[$bakuInfo['ichat_id']] = true;
            if (!empty($bakuInfo['omni_id'])) $assignedTicketIds[$bakuInfo['omni_id']] = true;
            $assignedAssessmentIds[$foundCandidate->id] = true;

            $csoKeyInc($agentsAssignedToday, $csoKeys);
            if (!isset($qaAgentsAssignedToday[$qaName])) {
                $qaAgentsAssignedToday[$qaName] = [];
            }
            $csoKeyInc($qaAgentsAssignedToday[$qaName], $csoKeys);

            $wasFirstOverallForQa = ($csoKeyMax($agentCountPerQa[$qaName] ?? [], $csoKeys) === 0);
            if (!isset($agentCountPerQa[$qaName])) {
                $agentCountPerQa[$qaName] = [];
            }
            $csoKeyInc($agentCountPerQa[$qaName], $csoKeys);
            if ($wasFirstOverallForQa) {
                $csoKeyInc($csoOverallCount, $csoKeys);
            }
            if (!isset($halfAgentCountPerQa[$qaName])) {
                $halfAgentCountPerQa[$qaName] = [];
            }
            $wasFirstInHalfForQaCommit = ($csoKeyMax($halfAgentCountPerQa[$qaName], $csoKeys) === 0);
            $csoKeyInc($halfAgentCountPerQa[$qaName], $csoKeys);
            if ($wasFirstInHalfForQaCommit) {
                $csoKeyInc($csoHalfOverallCount, $csoKeys);
            }
            $halfServiceDaysPerQa[$qaName][$foundLayanan][$targetDateString] = true;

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

            $notesStr = self::buildAssignmentNotes(
                $foundLayanan,
                $bakuInfo,
                $foundCandidate,
                $isBadRatingCand ? '[BAD RATING PRIORITAS]' : '',
                $extraNote
            );

            if ($isBadRatingCand) {
                $badRatingAllocatedPerQaToday[$qaName] = ($badRatingAllocatedPerQaToday[$qaName] ?? 0) + 1;
            }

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
                'category_name'      => mb_substr((string)$foundCategory, 0, 150),
                'sub_category_name'  => mb_substr((string)$subCatResolved, 0, 150),
                'customer_name'      => $foundCandidate->customer_name ? mb_substr((string)$foundCandidate->customer_name, 0, 150) : null,
                'customer_type'      => ($ctTmp = $bakuInfo['customer_type'] ?? ($foundCandidate->customer_type ?? null)) ? mb_substr((string)$ctTmp, 0, 30) : null,
                'customer_idpel'     => ($ciTmp = $bakuInfo['customer_idpel'] ?? ($foundCandidate->customer_idpel ?? null)) ? mb_substr((string)$ciTmp, 0, 50) : null,
                'customer_phone'     => $foundCandidate->customer_phone ? mb_substr((string)$foundCandidate->customer_phone, 0, 50) : null,
                'cso_classification' => 'VERIFIED_NAKER',
                'is_naker_verified'  => true,
                'assignment_type'    => $isBadRatingCand ? 'BAD_RATING' : (($qaCsoTotalNow >= 2) ? 'ADDITIONAL' : 'MANDATORY'),
                'is_extra_quota'     => false,
                'is_bad_rating'      => $isBadRatingCand,
                'csat_rating'        => $isBadRatingCand ? ($foundCandidate->csat_rating ?? 1) : null,
                'bad_rating_reason'  => $isBadRatingCand ? ($foundCandidate->bad_rating_reason ?: 'Pelayanan CSO (Bad Rating)') : null,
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

        $allowCrossClusterDefault = !$strictCluster || $isDefaultUnderTeamMode;
        $allowOpt2xExplicit = false; // Strict 0x Only: dilarang mengulang CSO di Target 1 maupun Target 2
        $baseUnderTeamOnly = $isDefaultUnderTeamMode;

        // FASE 0: Pengecualian Distribusi per QA (Prioritas Kejar Kategori / Sub-Kategori Belum Achieve)
        $exceptionQaNames = [];
        $allLayananList = ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'INBOUND', 'EMAIL', 'OUTBOND'];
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

                $allow2xEx = $allowOpt2xExplicit;
                // Loop up to daily quota prioritizing unachieved sub-categories, 1x CSO per 2-week first
                while (($allocatedPerQa[$qaName]['TOTAL'] ?? 0) < $dailyTotalPerQa) {
                    $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, true, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                    if (!$picked) {
                        $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, false, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                    }
                    if (!$picked && $allow2xEx) {
                        $picked = $findBestCandidate($qaName, $allowedExCats, $activeFase0Services, $customSubCats, false, true, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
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
        $allCategoriesFallback = array_values(array_unique(array_merge($activeAllowedCategories, ['KELUHAN', 'INFORMASI', 'GANGGUAN', 'PERMOHONAN'])));

        // FASE 0B: PRIORITAS BAD RATING DIGILIVE (Didahulukan sebelum Pool Reguler iChat)
        // - CSO dengan jumlah Bad Rating terbanyak diprioritaskan paling awal.
        // - Multi-Badrat untuk CSO yang sama pada 1 hari wajib dibagi ke QA berbeda (validasi harian ketat).
        // - Validasi lintas hari bersifat harian: di lusa hari / hari berbeda, QA yang sama boleh menyampling Bad Rating CSO tsb lagi.
        // - Masuk dalam kuota Digilive QA (menyesuaikan skema harian 14/QA; sisa slot Digilive baru diisi pool reguler).
        $badRatingTargetQas = !empty($normalQaNames) ? $normalQaNames : $qaNames;
        $badRatingEffectiveDigiliveCap = $enforceServiceCaps
            ? $digiliveGroupCapSum
            : $dailyTotalPerQa;

        if ($badRatingDigiliveCandidates->isNotEmpty() && !empty($badRatingTargetQas) && $badRatingEffectiveDigiliveCap > 0) {
            $groupedByCso = [];
            foreach ($badRatingDigiliveCandidates as $brCand) {
                $agId = $resolveAgentId($brCand);
                $keys = $resolveCsoKeys($brCand, $agId);
                $primaryKey = $keys[0] ?? ('ID:' . $agId);
                if (!isset($groupedByCso[$primaryKey])) {
                    $groupedByCso[$primaryKey] = [
                        'keys'  => $keys,
                        'items' => [],
                    ];
                }
                $groupedByCso[$primaryKey]['items'][] = $brCand;
            }

            // Urutkan CSO dengan tiket Bad Rating terbanyak paling atas
            uasort($groupedByCso, function ($a, $b) {
                $cntCmp = count($b['items']) <=> count($a['items']);
                if ($cntCmp !== 0) {
                    return $cntCmp;
                }
                return mt_rand(-1, 1);
            });

            foreach ($groupedByCso as $csoGroup) {
                $csoKeys = $csoGroup['keys'];
                $csoItems = $csoGroup['items'];
                usort($csoItems, fn($x, $y) => ((int)($x->csat_rating ?? 1)) <=> ((int)($y->csat_rating ?? 1)));

                foreach ($csoItems as $brCand) {
                    $bakuInfo = $brCand->baku_ticket_info ?? self::resolveBakuTicketInfo($brCand);
                    $tid = $bakuInfo['canonical_id'];
                    if (isset($assignedTicketIds[$tid]) || isset($assignedAssessmentIds[$brCand->id])) {
                        continue;
                    }
                    if (!empty($bakuInfo['icrm_id']) && isset($assignedTicketIds[$bakuInfo['icrm_id']])) {
                        continue;
                    }
                    if (!empty($bakuInfo['ichat_id']) && isset($assignedTicketIds[$bakuInfo['ichat_id']])) {
                        continue;
                    }

                    $layanan = $brCand->resolved_layanan ?: strtoupper(self::resolveIchatSubService($brCand));
                    $cat = $brCand->resolved_category ?: self::resolveCategoryName($brCand);

                    $chosenQa = null;
                    foreach ([false, true] as $allowBorrowOtherDigiliveSlot) {
                        $bestQaScore = PHP_INT_MAX;
                        foreach ($badRatingTargetQas as $qaCand) {
                            if (($allocatedPerQa[$qaCand]['TOTAL'] ?? 0) >= $dailyTotalPerQa) {
                                continue;
                            }
                            $digUsedToday = array_sum(array_map(fn($dSvc) => (int)($serviceCountPerQa[$qaCand][$dSvc] ?? 0), $digiliveGroupSvcsList));
                            if ($digUsedToday >= $badRatingEffectiveDigiliveCap) {
                                continue;
                            }

                            // Pass 1: patuhi jatah sub-layanan Digilive masing-masing (mis. I-CHAT max 7, DM max 1, dll.)
                            if (!$allowBorrowOtherDigiliveSlot && $enforceServiceCaps) {
                                $subTarget = (int)($serviceTargets[$layanan] ?? 0);
                                if ($subTarget <= 0 || ($serviceCountPerQa[$qaCand][$layanan] ?? 0) >= $subTarget) {
                                    continue;
                                }
                            }

                            // VALIDASI HARIAN KETAT:
                            // 1 QA tidak boleh menerima nama CSO yang sama > 1 kali di hari yang sama (sebar multi-badrat ke QA berbeda).
                            // Sengaja TIDAK memblokir via $halfAgentCountPerQa agar CSO tsb di lusa hari bisa disampling QA yang sama lagi.
                            if ($csoKeyMax($qaAgentsAssignedToday[$qaCand] ?? [], $csoKeys) >= 1) {
                                continue;
                            }

                            $brToday = (int)($badRatingAllocatedPerQaToday[$qaCand] ?? 0);
                            $catDeficit = max(0, (int)($categoryTargets[$cat] ?? 0) - (int)($allocatedPerQa[$qaCand][$cat] ?? 0));
                            $hadHalfPrior = ($csoKeyMax($halfAgentCountPerQa[$qaCand] ?? [], $csoKeys) >= 1) ? 1 : 0;

                            // Prioritas QA: beban Bad Rating hari ini tersedikit -> belum pernah sampling CSO di 2-week -> butuh kategori tsb -> total teringan
                            $qaScore = ($brToday * 100000)
                                + ($hadHalfPrior * 10000)
                                - ($catDeficit > 0 ? 500 : 0)
                                + ((int)($allocatedPerQa[$qaCand]['TOTAL'] ?? 0) * 50)
                                + ((int)($serviceCountPerQa[$qaCand][$layanan] ?? 0) * 5);

                            if ($qaScore < $bestQaScore) {
                                $bestQaScore = $qaScore;
                                $chosenQa = $qaCand;
                            }
                        }
                        if ($chosenQa !== null) {
                            break;
                        }
                    }

                    if ($chosenQa !== null) {
                        $commitPick($chosenQa, $brCand, $cat, $layanan, null, 'Prioritas Bad Rating Digilive');
                    }
                }
            }
        }

        // FASE 1: Distribusi Berimbang Bucket Dasar Harian (2027: 4 Layanan iChat + Inbound/Email/Outbound)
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

                        $candidateCats = [];
                        foreach ($activeAllowedCategories as $c) {
                            $cTarget = $categoryTargets[$c] ?? 0;
                            $cAlloc = $allocatedPerQa[$qaName][$c] ?? 0;
                            $candidateCats[] = ['cat' => $c, 'deficit' => $cTarget - $cAlloc];
                        }
                        usort($candidateCats, fn($a, $b) => $b['deficit'] <=> $a['deficit']);
                        $orderedCats = array_values(array_unique(array_merge(
                            array_map(fn($item) => $item['cat'], $candidateCats),
                            $allCategoriesFallback
                        )));

                        $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, $strictSubCategory, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        if (!$picked && $strictSubCategory) {
                            $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, false, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        }
                        if (!$picked && $allowOpt2xExplicit) {
                            $picked = $findBestCandidate($qaName, $orderedCats, [$svc], $selectedSubCategories, false, true, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        }

                        if ($picked) {
                            [$cand, $cat, $lay, $idx] = $picked;
                            $commitPick($qaName, $cand, $cat, $lay, $idx);
                        }
                    }
                }
            }
        } else {
            // Mode Kategori: Hanya kategori dengan target > 0 (tetap patuhi 1x/CSO per 2-Week Under-Team)
            foreach ($activeAllowedCategories as $cat) {
                $catTarget = $categoryTargets[$cat] ?? 0;
                if ($catTarget <= 0) continue;

                $prefServices = $serviceDiversityPref[$cat] ?? ['INBOUND', 'I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'EMAIL', 'OUTBOND'];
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

                        $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, $strictSubCategory, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        if (!$picked && $strictSubCategory) {
                            $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, false, false, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        }
                        if (!$picked && $allowOpt2xExplicit) {
                            $picked = $findBestCandidate($qaName, [$cat], $orderedServices, $selectedSubCategories, false, true, $allowCrossClusterDefault, 1, false, $baseUnderTeamOnly);
                        }

                        if ($picked) {
                            [$cand, $c, $lay, $idx] = $picked;
                            $commitPick($qaName, $cand, $c, $lay, $idx);
                        }
                    }
                }
            }
        }

        // FASE 1B: Layanan Non-Digilive Tambahan Berbasis 2-Week (EMAIL & OUTBOND masuk Under-Team 2x; tanpa Back Office)
        $conditionalAllocated = ['EMAIL' => 0, 'OUTBOND' => 0];
        if ($isDefaultUnderTeamMode) {
            $condServiceList = ['EMAIL', 'OUTBOND'];
            $allCondCats = $allCategoriesFallback;

            foreach ($condServiceList as $condSvc) {
                if ((int)($serviceTargets[$condSvc] ?? 0) > 0) {
                    continue;
                }
                $hasPoolForCondSvc = false;
                foreach ($allCondCats as $cc) {
                    if (!empty($categorizedServicePools[$cc][$condSvc]) && $categorizedServicePools[$cc][$condSvc]->isNotEmpty()) {
                        $hasPoolForCondSvc = true;
                        break;
                    }
                }
                if (!$hasPoolForCondSvc) {
                    continue;
                }

                $condUnderTeamOnly = true;
                $rosterGroupMembers = $underTeamByGroup[$condSvc] ?? [];

                foreach ($normalQaNames as $qaName) {
                    $alreadyTodayCond = (int)($serviceCountPerQa[$qaName][$condSvc] ?? 0);
                    if ($alreadyTodayCond >= 1) {
                        continue;
                    }

                    $unsampledCountForQa = 0;
                    foreach ($rosterGroupMembers as $member) {
                        if ($csoKeyMax($halfAgentCountPerQa[$qaName] ?? [], $member['keys']) === 0) {
                            $unsampledCountForQa++;
                        }
                    }
                    if (!empty($rosterGroupMembers) && $unsampledCountForQa === 0) {
                        continue;
                    }

                    $priorDaysCount = count($halfServiceDaysPerQa[$qaName][$condSvc] ?? []);
                    $dailyCondCap = ($remainingWorkDaysInHalf <= 1 && $priorDaysCount >= 1 && $unsampledCountForQa >= 2) ? 2 : 1;

                    for ($cSlot = 1; $cSlot <= $dailyCondCap; $cSlot++) {
                        $picked = $findBestCandidate(
                            $qaName,
                            $allCondCats,
                            [$condSvc],
                            [],
                            false,
                            false,
                            true,
                            1,
                            true,
                            $condUnderTeamOnly
                        );
                        if (!$picked) break;

                        [$cand, $cat, $lay, $idx] = $picked;
                        $tagNote = "Equal Under-Team {$condSvc} (1x/2-Week • Sebar Hari)";
                        $commitPick($qaName, $cand, $cat, $lay, $idx, $tagNote);
                        $conditionalAllocated[$condSvc] = ($conditionalAllocated[$condSvc] ?? 0) + 1;
                    }
                }
            }
        }

        // FASE 2: Safety Backfill untuk menjaga bucket dasar harian (14 tiket) dari CSO Under-Team yang BELUM ter-sampling 1x
        $activeServiceList = $enforceServiceCaps
            ? array_values(array_filter($allLayananList, fn($s) => (int)($serviceTargets[$s] ?? 0) > 0))
            : $allLayananList;
        if (empty($activeServiceList)) {
            $activeServiceList = $enforceServiceCaps ? [] : $allLayananList;
        }
        $condCountForQa = fn(string $q): int => ((int)($serviceTargets['EMAIL'] ?? 0) === 0 ? (int)($serviceCountPerQa[$q]['EMAIL'] ?? 0) : 0)
            + ((int)($serviceTargets['OUTBOND'] ?? 0) === 0 ? (int)($serviceCountPerQa[$q]['OUTBOND'] ?? 0) : 0);

        $digiliveGroupSvcs = ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'];
        $digiliveTargetSum = array_sum(array_map(fn($s) => (int)($serviceTargets[$s] ?? 0), $digiliveGroupSvcs));
        $flexBackfillSvcs = array_values(array_unique(array_merge(
            $activeServiceList,
            ['I-CHAT', 'LAYANAN DM', 'INBOUND', 'COMMENT INSTAGRAM', 'GOOGLE PLAY']
        )));

        for ($safetyPass = 1; $safetyPass <= 3; $safetyPass++) {
            $allowCross = $allowCrossClusterDefault || ($safetyPass >= 2);
            $allowDailyFlex = ($safetyPass >= 2);
            $allowOpt2x = false; // Strict 0x Only: jika CSO belum 1x habis, harian < 14 diperbolehkan tanpa mengulang CSO
            $maxToday = 1; // Ketat: max 1 tiket per CSO per QA per hari
            $anyAssigned = false;

            foreach ($normalQaNames as $qaName) {
                $baseAllocatedToday = ($allocatedPerQa[$qaName]['TOTAL'] ?? 0) - $condCountForQa($qaName);
                while ($baseAllocatedToday < $dailyTotalPerQa) {
                    $deficitCats = array_values(array_filter($activeAllowedCategories, fn($c) => ($allocatedPerQa[$qaName][$c] ?? 0) < ($categoryTargets[$c] ?? 0)));
                    $catsToTry = ($activeMode === 'layanan' || $safetyPass >= 2)
                        ? (!empty($deficitCats) ? array_values(array_unique(array_merge($deficitCats, $allCategoriesFallback))) : $allCategoriesFallback)
                        : (!empty($deficitCats) ? $deficitCats : $allCategoriesFallback);
                    if (empty($catsToTry)) break;

                    if ($safetyPass === 1) {
                        $eligibleSvcs = array_values(array_filter($activeServiceList, fn($s) => $canAssignServiceForQa($qaName, $s, false)));
                    } elseif ($safetyPass === 2) {
                        // Pass 2: Tutup kekurangan sub-layanan (mis. Google Play / Comment IG kosong) dari kelompok Digilive dulu
                        $digAllocated = array_sum(array_map(fn($s) => (int)($serviceCountPerQa[$qaName][$s] ?? 0), $digiliveGroupSvcs));
                        if ($digiliveTargetSum > 0 && $digAllocated < $digiliveTargetSum) {
                            $eligibleSvcs = $digiliveGroupSvcs;
                        } else {
                            $eligibleSvcs = array_values(array_filter($activeServiceList, fn($s) => !in_array($s, $digiliveGroupSvcs, true)));
                        }
                    } else {
                        // Pass 3: Jika kanal lain (mis. Inbound) kosong/kurang di pool H-1 tgl tsb, top-up ke kuota harian QA dari CSO Under-Team 0x tersisa
                        $eligibleSvcs = $flexBackfillSvcs;
                    }
                    if (empty($eligibleSvcs)) break;

                    usort($eligibleSvcs, function ($s1, $s2) use ($serviceCountPerQa, $serviceTargets, $qaName) {
                        $def1 = ($serviceTargets[$s1] ?? 0) - ($serviceCountPerQa[$qaName][$s1] ?? 0);
                        $def2 = ($serviceTargets[$s2] ?? 0) - ($serviceCountPerQa[$qaName][$s2] ?? 0);
                        if ($def1 !== $def2) return $def2 <=> $def1;
                        return ($serviceCountPerQa[$qaName][$s1] ?? 0) <=> ($serviceCountPerQa[$qaName][$s2] ?? 0);
                    });

                    $picked = $findBestCandidate($qaName, $catsToTry, $eligibleSvcs, $selectedSubCategories, $strictSubCategory && $safetyPass === 1, $allowOpt2x, $allowCross, $maxToday, $allowDailyFlex, $baseUnderTeamOnly);
                    if (!$picked && $safetyPass === 2 && !empty($flexBackfillSvcs)) {
                        $altSvcs = array_values(array_diff($flexBackfillSvcs, $eligibleSvcs));
                        if (!empty($altSvcs)) {
                            $picked = $findBestCandidate($qaName, $catsToTry, $altSvcs, $selectedSubCategories, false, $allowOpt2x, $allowCross, $maxToday, true, $baseUnderTeamOnly);
                        }
                    }
                    if (!$picked) break;

                    [$cand, $cat, $lay, $idx] = $picked;
                    $commitPick($qaName, $cand, $cat, $lay, $idx);
                    $baseAllocatedToday++;
                    $anyAssigned = true;
                }
            }

            if (!$anyAssigned && $safetyPass >= 2) break;
        }

        DB::beginTransaction();
        try {
            if ($clearExistingForDay) {
                $toClearRows = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->whereDate('assigned_at', $targetDateString)
                    ->where('status', 'ASSIGNED')
                    ->get(['id', 'evaluator_name', 'agent_id', 'assigned_at']);

                if ($toClearRows->isNotEmpty()) {
                    SamplingAssignment::whereIn('id', $toClearRows->pluck('id')->all())
                        ->update(['status' => 'CANCELLED']);

                    if ($releaseUncompletedLock) {
                        $unlockPairs = $toClearRows->map(fn($r) => [
                            'evaluator_name' => $r->evaluator_name,
                            'agent_id'       => (int)$r->agent_id,
                            'half'           => $r->assigned_at ? SamplingTargetEngineService::getHalfPeriodKey($r->assigned_at) : $halfPeriodKey,
                        ])->all();
                        SamplingTargetEngineService::unlockCsoSlots($periodCode, $halfPeriodKey, null, null, true, $unlockPairs);
                    }
                }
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
                        'is_bad_rating'      => $rec['is_bad_rating'] ?? false,
                        'csat_rating'        => $rec['csat_rating'] ?? null,
                        'bad_rating_reason'  => $rec['bad_rating_reason'] ?? null,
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

            // Kunci permanen slot Target 1 / Target 2 CSO yang baru terdistribusi agar melekat meski antrean ditarik/reset
            SamplingTargetEngineService::lockCsoTargetsFromAssignments($period, $recordsToInsert);
            SamplingTargetEngineService::syncActuals($periodCode);

            // Sinkronkan status matched di bad_rating_tickets untuk tiket Bad Rating yang berhasil terdistribusi & lepas link tiket CANCELLED
            self::releaseCancelledBadRatingLinks($period->id);
            $brDistributedRecords = array_values(array_filter($recordsToInsert, fn($r) => !empty($r['is_bad_rating'])));
            if (!empty($brDistributedRecords) && \Illuminate\Support\Facades\Schema::hasTable('bad_rating_tickets')) {
                $brTicketIds = array_values(array_unique(array_filter(array_map(fn($r) => $r['ticket_id'] ?? null, $brDistributedRecords))));
                $insertedAssignmentsMap = SamplingAssignment::where('sampling_period_id', $period->id)
                    ->whereIn('ticket_id', $brTicketIds)
                    ->where('status', '!=', 'CANCELLED')
                    ->get(['id', 'ticket_id', 'evaluator_name'])
                    ->keyBy('ticket_id');

                foreach ($insertedAssignmentsMap as $tKey => $saObj) {
                    \App\Models\BadRatingTicket::where(function ($q) use ($tKey) {
                        $q->where('ticket_id', $tKey);
                        if (\Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'ichat_ticket_id')) {
                            $q->orWhere('ichat_ticket_id', $tKey);
                        }
                    })->where(function ($q) {
                        if (\Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'is_eliminated_only')) {
                            $q->where('is_eliminated_only', false)->orWhereNull('is_eliminated_only');
                        }
                    })->update([
                        'sampling_assignment_id' => $saObj->id,
                        'is_matched_sampling'    => true,
                        'matched_qa_name'        => $saObj->evaluator_name,
                    ]);
                }
            }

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
            'period'                     => $periodCode,
            'schema_mode'                => $isDefaultUnderTeamMode ? 'DEFAULT_145_2W' : 'CUSTOM',
            'distribution_mode'          => 'CUSTOM_DAILY_SERVICE_AND_CATEGORY_QUOTA',
            'active_mode'                => $activeMode,
            'target_date'                => $targetDateString,
            'half_period'                => $halfPeriodKey,
            'remaining_work_days_in_half'=> $remainingWorkDaysInHalf,
            'active_week'                => $activeWeekKey,
            'weekly_cso_mode'            => $weeklyCsoMode,
            'strict_sub_category'        => $strictSubCategory,
            'respect_service_targets'    => $respectServiceTargets,
            'strict_cluster'             => $strictCluster,
            'exception_qas'              => array_keys($exceptionQaNames),
            'selected_sub_categories'    => $selectedSubCategories,
            'allocated_sub_categories'   => $allocatedSubCategories,
            'service_targets'            => $serviceTargets,
            'category_targets'           => $categoryTargets,
            'is_default_145_2w'          => $isDefaultUnderTeamMode,
            'conditional_allocated'      => $conditionalAllocated,
            'service_weekly_usage'       => $weeklyServiceCountPerQa,
            'service_monthly_usage'      => $monthlyServiceCountPerQa,
            'under_team_count'           => $underTeamRoster['under_team_count'] ?? 145,
            'rules' => [
                'service_targets'        => $serviceTargets,
                'composition'            => $categoryTargets,
                'total_per_qa'           => $dailyTotalPerQa,
                'max_agent_per_qa'       => self::MAX_PER_AGENT_PER_QA_MONTHLY,
                'cso_policy'             => ['mandatory' => 1, 'optional_max' => 2, 'forbid_third' => true],
                'service_schema_default' => self::SERVICE_QUOTA_SCHEMA_DEFAULT,
            ],
            'total_inserted'             => count($recordsToInsert),
            'total_bad_rating_distributed'=> count(array_filter($recordsToInsert, fn($r) => !empty($r['is_bad_rating']))),
            'bad_rating_per_qa'          => $badRatingAllocatedPerQaToday,
            'qa_allocations'             => $allocatedPerQa,
            'qa_service_allocations'     => $serviceCountPerQa,
        ];
    }

    /**
     * SPV Extra Quota Grant (Rule 1):
     * Grants $extraCount additional tickets to $evaluatorName with 1-day (24-hour) expiration,
     * applying the exact same 2027 Under-Team, NAKER Point 5, SPV Digilive Lock, and H-1 rules as runDailyDistribution.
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
        SamplingTargetEngineService::generatePeriodTargets($periodCode);
        $smgSite = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $smgSiteId = $smgSite?->id;

        $now = now();
        $validUntil = $now->copy()->addHours(24);

        // Normalize multi-category targets (accept array or comma-separated string)
        $targetCats = [];
        if (is_array($targetCategory)) {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', $targetCategory)));
        } elseif (is_string($targetCategory) && trim($targetCategory) !== '') {
            $targetCats = array_filter(array_map('strtoupper', array_map('trim', explode(',', $targetCategory))));
        }
        $targetCats = array_values(array_filter($targetCats, fn($c) => $c !== 'ALL'));
        $targetCatUpper = !empty($targetCats) ? implode(', ', $targetCats) : null;

        // Shared H-1 window resolver (identical to runDailyDistribution / getDeficitAnalysis)
        $dateWindow = self::resolveTargetDateWindow($targetDateStr, $periodCode);
        $targetDateCarbon = $dateWindow['target_date'];
        $allowedMaxPastDays = $dateWindow['allowed_max_past_days'];
        $earliestAllowedDate = $dateWindow['earliest'];
        $latestAllowedDate = $dateWindow['latest'];
        $assignedAt = $targetDateCarbon->copy()->setTime($now->hour, $now->minute, $now->second);

        // Resolve canonical QA evaluator name across dot/space variants (SamplingTarget / User always takes canonical priority)
        $allKnownQas = array_values(array_unique(array_merge(
            [$evaluatorName],
            \App\Models\User::where('role', 'quality_assurance')->whereNotIn('name', ['QA Lead 1', 'QA.INBOUND'])->pluck('name')->all(),
            SamplingTarget::where('sampling_period_id', $period->id)->where('type', 'QA')->pluck('evaluator_name')->all()
        )));
        $qaCanonicalLookup = SamplingTargetEngineService::buildQaCanonicalLookup($allKnownQas);
        $canonicalEvaluator = SamplingTargetEngineService::resolveCanonicalQaName($evaluatorName, $qaCanonicalLookup);

        $activeAgents = Agent::where('cso_classification', NakerVerificationService::CLASSIFICATION_VERIFIED_NAKER)
            ->where('is_naker_verified', true)
            ->where(function ($q) {
                $q->where('name', 'not like', '%.01%')
                  ->where('name', 'not like', '%CSO.01%')
                  ->where('name', 'not like', '%OB.01%')
                  ->where('name', 'not like', '%AS.01%');
            })
            ->get();
        if ($activeAgents->isEmpty()) {
            $activeAgents = Agent::whereNotIn('name', ['VIA MY ICONNET MOBILE', 'VIA BOTIKA', 'VIA PLN MOBILE', 'VIA NGAOSS', 'SYSTEM', 'BOT'])->get();
        }
        $agentsById = $activeAgents->keyBy('id');
        $agentsByNik = $activeAgents->keyBy(fn($a) => strtoupper(trim((string)$a->nik)));
        $agentsByName = $activeAgents->keyBy(fn($a) => strtoupper(trim((string)$a->name)));
        $employeesById = \App\Models\Employee::pluck('sip_id', 'id');
        $firstAgentId = $activeAgents->first()?->id ?? 1;

        $resolveExtraAgentId = function ($cand) use ($agentsById, $agentsByNik, $agentsByName, $employeesById, $firstAgentId) {
            if (!empty($cand->agent_id) && $agentsById->has($cand->agent_id)) return $cand->agent_id;
            if (!empty($cand->employee_id)) {
                $empVal = trim((string)$cand->employee_id);
                if (is_numeric($empVal) && $employeesById->has((int)$empVal)) {
                    $sipUp = strtoupper(trim((string)$employeesById->get((int)$empVal)));
                    if ($sipUp !== '' && $agentsByNik->has($sipUp)) return $agentsByNik->get($sipUp)->id;
                }
            }
            if (!empty($cand->agent_name)) {
                $nameUp = strtoupper(trim((string)$cand->agent_name));
                if ($agentsByName->has($nameUp)) return $agentsByName->get($nameUp)->id;
            }
            return $cand->agent_id ?: $firstAgentId;
        };

        $nakerCachesExtra = NakerVerificationService::loadNakerCaches();
        self::autoVerifyRawAssessmentsForWindow($earliestAllowedDate, $latestAllowedDate, $nakerCachesExtra, $smgSiteId, $resolveExtraAgentId);

        $underTeamLookup = self::buildUnderTeamLookup();
        $underTeamKeySet = $underTeamLookup['key_set'];

        $halfPeriodKey = SamplingTargetEngineService::getHalfPeriodKey($targetDateCarbon);
        $existingAssignments = SamplingAssignment::with(['assessment', 'agent'])->where('sampling_period_id', $period->id)->get();
        $assignedTicketIds = [];
        $assignedAssessmentIds = [];
        $agentsAssignedToday = [];
        $qaAgentsAssignedToday = [];
        $qaCsoHalfCounts = [];
        $qaCsoMonthlyCounts = [];
        $allQaHalfExtra = [];
        $siteCsoHalfCounts = [];

        $resolveExtraCsoKeys = function ($obj, ?int $agId = null) use ($agentsById): array {
            $ag = $agId ? $agentsById->get($agId) : ($obj->agent ?? null);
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
                $eaCanonQa = SamplingTargetEngineService::resolveCanonicalQaName($ea->evaluator_name, $qaCanonicalLookup);
                $isSameQa = strcasecmp($eaCanonQa, $canonicalEvaluator) === 0;
                $isSameHalf = ($ea->assigned_at ? SamplingTargetEngineService::getHalfPeriodKey($ea->assigned_at) : '2w_awal') === $halfPeriodKey;

                if ($ea->assigned_at && $ea->assigned_at->isSameDay($targetDateCarbon)) {
                    foreach ($eaKeys as $k) {
                        $agentsAssignedToday[$k] = ($agentsAssignedToday[$k] ?? 0) + 1;
                        if ($isSameQa) {
                            $qaAgentsAssignedToday[$k] = ($qaAgentsAssignedToday[$k] ?? 0) + 1;
                        }
                    }
                }
                if ($isSameHalf && $eaCanonQa !== '') {
                    $firstSiteExtra = true;
                    foreach ($eaKeys as $k) {
                        if (($allQaHalfExtra[$eaCanonQa][$k] ?? 0) >= 1) {
                            $firstSiteExtra = false;
                            break;
                        }
                    }
                    foreach ($eaKeys as $k) {
                        $allQaHalfExtra[$eaCanonQa][$k] = 1;
                        if ($firstSiteExtra) {
                            $siteCsoHalfCounts[$k] = ($siteCsoHalfCounts[$k] ?? 0) + 1;
                        }
                    }
                }
                if ($isSameQa) {
                    foreach ($eaKeys as $k) {
                        $qaCsoMonthlyCounts[$k] = ($qaCsoMonthlyCounts[$k] ?? 0) + 1;
                        if ($isSameHalf) {
                            $qaCsoHalfCounts[$k] = ($qaCsoHalfCounts[$k] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        // Merge persistent sticky locks across ALL QAs + current evaluator in active Target 1 / Target 2
        $stickyMapExtra = SamplingTargetEngineService::getStickyLockedMap($period);
        foreach (($stickyMapExtra['per_qa'] ?? []) as $sQa => $halves) {
            $canonLockedQa = SamplingTargetEngineService::resolveCanonicalQaName((string)$sQa, $qaCanonicalLookup);
            $isTargetQa = strcasecmp($canonLockedQa, $canonicalEvaluator) === 0;
            foreach (($halves[$halfPeriodKey] ?? []) as $ck => $isL) {
                if (!$isL) continue;
                if (($allQaHalfExtra[$canonLockedQa][$ck] ?? 0) < 1) {
                    $allQaHalfExtra[$canonLockedQa][$ck] = 1;
                    $siteCsoHalfCounts[$ck] = ($siteCsoHalfCounts[$ck] ?? 0) + 1;
                }
                if ($isTargetQa && ($qaCsoHalfCounts[$ck] ?? 0) < 1) {
                    $qaCsoHalfCounts[$ck] = 1;
                }
                if ($isTargetQa && ($qaCsoMonthlyCounts[$ck] ?? 0) < 1) {
                    $qaCsoMonthlyCounts[$ck] = 1;
                }
            }
        }

        $candidates = self::queryRawCandidatesForDateWindow($earliestAllowedDate, $latestAllowedDate, $smgSiteId)->get()->shuffle();

        $seenCandidates = [];
        $eliminationLookup = self::getEliminationLookup();

        $availableCandidates = $candidates->filter(function ($asm) use (
            $assignedTicketIds,
            $assignedAssessmentIds,
            &$seenCandidates,
            $eliminationLookup,
            $nakerCachesExtra,
            $targetDateCarbon,
            $periodCode,
            $allowedMaxPastDays,
            $targetCats,
            $underTeamKeySet,
            $resolveExtraAgentId,
            $resolveExtraCsoKeys
        ) {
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
            [$isValidNaker, $valSvcId, $valChan, $valEmpId, , $valLayanan] = self::validateCandidateAgainstMasterNaker($asm, $nakerCachesExtra);
            if (!$isValidNaker) {
                return false;
            }
            $asm->validated_service_id = $valSvcId;
            $asm->validated_channel = $valChan;
            $asm->validated_employee_id = $valEmpId;
            $asm->validated_layanan = $valLayanan;

            // Strict Under-Team NAKER roster check (match runDailyDistribution base pool)
            if (!empty($underTeamKeySet)) {
                $candAgId = $resolveExtraAgentId($asm);
                $csoKeys = $resolveExtraCsoKeys($asm, $candAgId);
                $inUnderTeam = false;
                foreach ($csoKeys as $ck) {
                    if (isset($underTeamKeySet[$ck])) {
                        $inUnderTeam = true;
                        break;
                    }
                }
                if (!$inUnderTeam) {
                    return false;
                }
            }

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

            [$isValidDate, , $dateTier] = self::evaluateTransactionDateForSampling(
                $asm,
                $targetDateCarbon->format('Y-m-d'),
                $periodCode,
                $allowedMaxPastDays
            );
            if (!$isValidDate) {
                return false;
            }
            $asm->sampling_date_tier = $dateTier;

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

        $evalClean = str_replace(' ', '.', strtoupper(trim($canonicalEvaluator)));
        $evalWithSpace = str_replace('.', ' ', strtoupper(trim($canonicalEvaluator)));

        $currentEvaluatorChannels = SamplingAssignment::where('sampling_period_id', $period->id)
            ->where(function ($q) use ($canonicalEvaluator, $evaluatorName, $evalClean, $evalWithSpace) {
                $q->where('evaluator_name', $canonicalEvaluator)
                  ->orWhere('evaluator_name', $evaluatorName)
                  ->orWhere('evaluator_name', $evalClean)
                  ->orWhere('evaluator_name', $evalWithSpace);
            })
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw('channel, count(*) as cnt')
            ->groupBy('channel')
            ->pluck('cnt', 'channel')
            ->toArray();

        $sortedCandidatesByCat = [];
        foreach ($effectiveTargetCats as $tc) {
            $catCandidates = $availableCandidates->filter(fn($a) => strtoupper(self::resolveCategoryName($a)) === strtoupper($tc));
            $sorted = $catCandidates->map(function ($asm) use ($currentEvaluatorChannels) {
                $chan = self::resolveChannel($asm->source_layanan ?: $asm->source_ca);
                $hashtag = strtoupper((string)($asm->hashtag ?? ''));
                $sourceFile = strtoupper((string)($asm->source_file ?? ''));
                $sourceLay = strtoupper((string)($asm->source_layanan ?? ''));

                $isIchat = str_contains($hashtag, '#ICHAT') || str_contains($sourceFile, 'ICHAT') || str_contains($sourceFile, 'CONVERSATION') || str_contains($sourceLay, 'ICHAT') || str_contains($sourceLay, 'I-CHAT') || str_contains($sourceLay, 'LAYANAN DM') || str_contains($sourceLay, 'COMMENT INSTAGRAM') || str_contains($sourceLay, 'GOOGLE PLAY') || !empty($asm->ichat_ticket_id);
                $isDigilive = ($chan === 'Digilive') || str_contains($sourceLay, 'DIGILIVE') || $isIchat;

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
            })->sort(function ($a, $b) {
                if ($a['priority_tier'] !== $b['priority_tier']) {
                    return $a['priority_tier'] <=> $b['priority_tier'];
                }
                if ($a['date_tier'] !== $b['date_tier']) {
                    return $a['date_tier'] <=> $b['date_tier'];
                }
                return $a['rand'] <=> $b['rand'];
            })->values();

            $sortedCandidatesByCat[$tc] = $sorted;
        }

        $recordsToInsert = [];
        $granted = 0;
        $grantedPerCat = array_fill_keys($effectiveTargetCats, 0);

        $digiliveLockMapExtra = SamplingTargetEngineService::getDigiliveServiceLockMap($period->id);
        $activeLockSlotExtra = ($halfPeriodKey === '2w_awal') ? 's1' : 's2';
        $svcIdsByCodeExtra = $nakerCachesExtra['services_by_code'] ?? [];

        $rawPeriodSvcCaps = $period->daily_service_composition ?: self::getDefaultServiceTargetsForDate($targetDateCarbon);
        $periodSvcCaps = self::normalizeServiceTargetsMap($rawPeriodSvcCaps);
        $hasActiveSvcFilter = array_sum(array_map('intval', $periodSvcCaps)) > 0;

        $tryPickExtraCandidate = function ($candObj, string $tc, int $svcFilterPass) use (
            &$assignedTicketIds,
            &$assignedAssessmentIds,
            &$agentsAssignedToday,
            &$qaAgentsAssignedToday,
            &$qaCsoHalfCounts,
            &$qaCsoMonthlyCounts,
            &$siteCsoHalfCounts,
            &$allQaHalfExtra,
            &$currentEvaluatorChannels,
            &$recordsToInsert,
            &$granted,
            &$grantedPerCat,
            $resolveExtraAgentId,
            $resolveExtraCsoKeys,
            $nakerCachesExtra,
            $digiliveLockMapExtra,
            $activeLockSlotExtra,
            $hasActiveSvcFilter,
            $periodSvcCaps,
            $targetCats,
            $reason,
            $period,
            $canonicalEvaluator,
            $smgSiteId,
            $svcIdsByCodeExtra,
            $validUntil,
            $assignedAt,
            $now,
            $requestId
        ): bool {
            $asm = $candObj['asm'];
            $bakuInfo = self::resolveBakuTicketInfo($asm);
            $canonicalTid = $bakuInfo['canonical_id'];
            $rawTid = trim((string)$asm->ticket_id) ?: (trim((string)$asm->idca) ?: "TCK-{$asm->id}");

            if (isset($assignedTicketIds[$canonicalTid]) || isset($assignedTicketIds[$rawTid]) || isset($assignedAssessmentIds[$asm->id])) {
                return false;
            }

            $candAgId = $resolveExtraAgentId($asm);
            $candCsoKeys = $resolveExtraCsoKeys($asm, $candAgId);
            $layanan = self::resolveLayanan($asm, $nakerCachesExtra);
            if ($layanan === 'BACK OFFICE') {
                return false;
            }

            $lockedIchatExtra = $digiliveLockMapExtra[(int)$candAgId][$activeLockSlotExtra] ?? null;
            if ($lockedIchatExtra !== null && strcasecmp(self::resolveIchatSubService($asm), $lockedIchatExtra) !== 0) {
                return false;
            }

            if ($svcFilterPass === 1 && $hasActiveSvcFilter && (int)($periodSvcCaps[$layanan] ?? 0) <= 0) {
                return false;
            }

            $maxQaTodayForCso = 0;
            $maxHalfQaForCso = 0;
            $maxMonthlyQaForCso = 0;
            $maxSiteHalfForCso = 0;
            foreach ($candCsoKeys as $ck) {
                if (($qaAgentsAssignedToday[$ck] ?? 0) > $maxQaTodayForCso) $maxQaTodayForCso = $qaAgentsAssignedToday[$ck];
                if (($qaCsoHalfCounts[$ck] ?? 0) > $maxHalfQaForCso) $maxHalfQaForCso = $qaCsoHalfCounts[$ck];
                if (($qaCsoMonthlyCounts[$ck] ?? 0) > $maxMonthlyQaForCso) $maxMonthlyQaForCso = $qaCsoMonthlyCounts[$ck];
                if (($siteCsoHalfCounts[$ck] ?? 0) > $maxSiteHalfForCso) $maxSiteHalfForCso = $siteCsoHalfCounts[$ck];
            }
            if (
                $maxQaTodayForCso >= 1
                || $maxHalfQaForCso >= 1
                || $maxMonthlyQaForCso >= self::MAX_PER_AGENT_PER_QA_MONTHLY
                || $maxSiteHalfForCso >= SamplingTargetEngineService::MAX_SITE_SLOTS_PER_CSO_PER_HALF
            ) {
                return false;
            }

            [$canonicalChannel, $canonicalSvcId] = self::resolveCanonicalChannelForLayanan($layanan, $svcIdsByCodeExtra, $asm);
            $catName = self::resolveCategoryName($asm);
            $catTag = !empty($targetCats) ? " [Kategori: {$catName}]" : "";
            $spvPrefix = $reason ? "Kuota Tambahan SPV (1 Hari){$catTag}: {$reason}" : "Kuota Tambahan SPV (1 Hari){$catTag}";
            $fullNotes = self::buildAssignmentNotes($layanan, $bakuInfo, $asm, $spvPrefix);

            $recordsToInsert[] = [
                'sampling_period_id' => $period->id,
                'ticket_id'          => $canonicalTid,
                'icrm_ticket_id'     => $bakuInfo['icrm_id'] ?? ($asm->icrm_ticket_id ?? null),
                'ichat_ticket_id'    => $bakuInfo['ichat_id'] ?? ($asm->ichat_ticket_id ?? null),
                'omni_ticket_id'     => $bakuInfo['omni_id'] ?? ($asm->omni_id ?? null),
                'agent_id'           => $candAgId,
                'evaluator_name'     => $canonicalEvaluator,
                'service_id'         => $canonicalSvcId,
                'site_id'            => $smgSiteId,
                'channel'            => $canonicalChannel,
                'category_name'      => mb_substr((string)$catName, 0, 150),
                'sub_category_name'  => mb_substr(self::resolveSubCategoryName($asm), 0, 150),
                'customer_name'      => $asm->customer_name ? mb_substr((string)$asm->customer_name, 0, 150) : null,
                'customer_type'      => ($ctTmp = $bakuInfo['customer_type'] ?? ($asm->customer_type ?? null)) ? mb_substr((string)$ctTmp, 0, 30) : null,
                'customer_idpel'     => ($ciTmp = $bakuInfo['customer_idpel'] ?? ($asm->customer_idpel ?? null)) ? mb_substr((string)$ciTmp, 0, 50) : null,
                'customer_phone'     => $asm->customer_phone ? mb_substr((string)$asm->customer_phone, 0, 50) : null,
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
                'assigned_at'        => $assignedAt,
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
            $wasNewSiteSlot = ($maxHalfQaForCso === 0);
            foreach ($candCsoKeys as $ck) {
                $agentsAssignedToday[$ck] = ($agentsAssignedToday[$ck] ?? 0) + 1;
                $qaAgentsAssignedToday[$ck] = ($qaAgentsAssignedToday[$ck] ?? 0) + 1;
                $qaCsoHalfCounts[$ck] = ($qaCsoHalfCounts[$ck] ?? 0) + 1;
                $qaCsoMonthlyCounts[$ck] = ($qaCsoMonthlyCounts[$ck] ?? 0) + 1;
                $allQaHalfExtra[$canonicalEvaluator][$ck] = 1;
                if ($wasNewSiteSlot) {
                    $siteCsoHalfCounts[$ck] = ($siteCsoHalfCounts[$ck] ?? 0) + 1;
                }
            }
            $currentEvaluatorChannels[$canonicalChannel] = ($currentEvaluatorChannels[$canonicalChannel] ?? 0) + 1;
            $granted++;
            $grantedPerCat[$tc]++;
            return true;
        };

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
                        if ($tryPickExtraCandidate($candObj, $tc, $svcFilterPass)) {
                            $progressMade = true;
                            $sortedCandidatesByCat[$tc]->forget($idx);
                            break;
                        }
                    }
                }
            }
        }

        // Fallback pass: penuhi sisa kuota dengan tetap memprioritaskan komposisi layanan aktif pada pass 1
        if ($granted < $extraCount) {
            for ($svcPass = 1; $svcPass <= 2; $svcPass++) {
                if ($granted >= $extraCount) break;
                if ($svcPass === 2 && !$hasActiveSvcFilter) break;
                foreach ($effectiveTargetCats as $tc) {
                    if ($granted >= $extraCount) break;
                    $cList = $sortedCandidatesByCat[$tc] ?? collect();
                    foreach ($cList as $idx => $candObj) {
                        if ($granted >= $extraCount) break;
                        if ($tryPickExtraCandidate($candObj, $tc, $svcPass)) {
                            $sortedCandidatesByCat[$tc]->forget($idx);
                        }
                    }
                }
            }
        }

        if ($granted === 0) {
            throw new \Exception("Seluruh kandidat H-1 yang tersedia untuk {$canonicalEvaluator} sudah melewati batas 1x CSO per periode 2-Week (Strict 0x Only), 1x CSO/hari, atau terkunci SPV Digilive Lock.");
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

            $target = SamplingTarget::where('sampling_period_id', $period->id)
                ->where('type', 'QA')
                ->where(function ($q) use ($canonicalEvaluator, $evaluatorName, $evalClean, $evalWithSpace) {
                    $q->where('evaluator_name', $canonicalEvaluator)
                      ->orWhere('evaluator_name', $evaluatorName)
                      ->orWhere('evaluator_name', $evalClean)
                      ->orWhere('evaluator_name', $evalWithSpace);
                })
                ->first();
            if ($target) {
                $target->increment('target_total', $granted);
                $target->increment('additional_target', $granted);
            }

            SamplingTargetEngineService::lockCsoTargetsFromAssignments($period, $uniqueRecords);
            SamplingTargetEngineService::syncActuals($periodCode);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'success'          => true,
            'evaluator_name'   => $canonicalEvaluator,
            'granted_count'    => $granted,
            'category'         => $targetCatUpper ?: 'ALL',
            'categories'       => $targetCats,
            'valid_until'      => $validUntil->toIso8601String(),
            'valid_hours'      => 24,
            'target_date'      => $targetDateCarbon->format('Y-m-d'),
            'message'          => !empty($targetCats)
                ? "+{$granted} tiket ekstra kategori " . implode(' & ', $targetCats) . " untuk {$canonicalEvaluator} berhasil ditambahkan."
                : "+{$granted} tiket ekstra untuk {$canonicalEvaluator} berhasil ditambahkan.",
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

        $underTeamRoster = SamplingTargetEngineService::getUnderTeamRoster();
        $underTeamAgents = $underTeamRoster['under_team_agents'];
        if ($underTeamAgents->isEmpty()) {
            $underTeamAgents = $underTeamRoster['all_operational'];
        }
        $underTeamIds = $underTeamAgents->pluck('id')->map(fn($v) => (int)$v)->all();
        $underTeamSet = array_flip($underTeamIds);

        $allAssessments = $allAssessments->filter(function ($asm) use ($underTeamSet) {
            return empty($underTeamSet) || isset($underTeamSet[(int)$asm->agent_id]);
        });

        if ($allAssessments->isEmpty()) {
            throw new \Exception('Tiket transaksi mentah CRM di pool cadangan untuk CSO Under-Team (145/147) belum tersedia. Silakan setor berkas CRM terlebih dahulu.');
        }

        $halfPeriodKey = SamplingTargetEngineService::getHalfPeriodKey($now);
        $digiliveLockMap = SamplingTargetEngineService::getDigiliveServiceLockMap($period->id);
        $activeLockSlot = ($halfPeriodKey === '2w_awal') ? 's1' : 's2';
        $qaLookup = SamplingTargetEngineService::buildQaCanonicalLookup($qaNames);
        $halfTargetPerQa = max($underTeamAgents->count(), SamplingTargetEngineService::DEFAULT_UNDER_TEAM_PER_2W);

        // Load existing non-cancelled assignments + persistent Target 1 / Target 2 sticky locks
        $existingAssignments = SamplingAssignment::with(['assessment', 'agent'])
            ->where('sampling_period_id', $period->id)
            ->get();

        $usedAssessmentIds = [];
        $usedTicketIds = [];
        $qaHalfBuckets = [];
        $qaAgentHalfCounts = [];
        $qaChannelCounts = [];
        $csoHalfOverallCount = [];

        foreach ($qaNames as $qa) {
            $qaHalfBuckets[$qa] = [];
            $qaAgentHalfCounts[$qa] = [];
            $qaChannelCounts[$qa] = [];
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

        foreach ($existingAssignments as $ea) {
            if ($ea->status === 'CANCELLED') continue;
            if (!empty($ea->ticket_id)) $usedTicketIds[trim((string)$ea->ticket_id)] = true;
            if (!empty($ea->assessment_id)) $usedAssessmentIds[$ea->assessment_id] = true;
            if ($ea->assessment) {
                $bInfo = self::resolveBakuTicketInfo($ea->assessment);
                if (!empty($bInfo['canonical_id'])) $usedTicketIds[$bInfo['canonical_id']] = true;
                if (!empty($bInfo['icrm_id'])) $usedTicketIds[$bInfo['icrm_id']] = true;
                if (!empty($bInfo['ichat_id'])) $usedTicketIds[$bInfo['ichat_id']] = true;
                if (!empty($bInfo['omni_id'])) $usedTicketIds[$bInfo['omni_id']] = true;
            }

            $canonQa = SamplingTargetEngineService::resolveCanonicalQaName($ea->evaluator_name, $qaLookup);
            if ($canonQa === '' || !isset($qaAgentHalfCounts[$canonQa])) continue;
            $eaHalf = $ea->assigned_at ? SamplingTargetEngineService::getHalfPeriodKey($ea->assigned_at) : '2w_awal';
            if ($eaHalf === $halfPeriodKey) {
                $cKeys = $resolveBatchCsoKeys($ea->agent_id, $ea);
                foreach ($cKeys as $ck) {
                    $qaAgentHalfCounts[$canonQa][$ck] = ($qaAgentHalfCounts[$canonQa][$ck] ?? 0) + 1;
                    $csoHalfOverallCount[$ck] = ($csoHalfOverallCount[$ck] ?? 0) + 1;
                }
                $ch = $ea->channel ?: 'Inbound';
                $qaChannelCounts[$canonQa][$ch] = ($qaChannelCounts[$canonQa][$ch] ?? 0) + 1;
                $qaHalfBuckets[$canonQa][] = $ea;
            }
        }

        // Merge persistent Target 1 / Target 2 sticky locks so locked CSOs are NEVER re-distributed
        $stickyMap = SamplingTargetEngineService::getStickyLockedMap($period);
        foreach (($stickyMap['per_qa'] ?? []) as $rawQa => $halves) {
            $canonQa = SamplingTargetEngineService::resolveCanonicalQaName($rawQa, $qaLookup);
            if ($canonQa === '' || !isset($qaAgentHalfCounts[$canonQa])) continue;
            foreach (($halves[$halfPeriodKey] ?? []) as $ck => $isL) {
                if ($isL && ($qaAgentHalfCounts[$canonQa][$ck] ?? 0) < 1) {
                    $qaAgentHalfCounts[$canonQa][$ck] = 1;
                    $csoHalfOverallCount[$ck] = ($csoHalfOverallCount[$ck] ?? 0) + 1;
                }
            }
        }

        $assessmentsByAgent = $allAssessments->groupBy('agent_id');
        $eliminationLookup = self::getEliminationLookup();
        $newRecords = [];

        // Prioritize Under-Team CSOs with fewest overall samples in the active Target 1 / Target 2 half
        $orderedAgents = $underTeamAgents->sortBy(function ($ag) use ($csoHalfOverallCount) {
            $keys = self::getCsoIdentityKeys($ag->nik, $ag->name, $ag->id);
            $maxC = 0;
            foreach ($keys as $k) {
                $v = (int)($csoHalfOverallCount[$k] ?? 0);
                if ($v > $maxC) $maxC = $v;
            }
            return ($maxC * 1000) + mt_rand(0, 999);
        })->values();

        foreach ($orderedAgents as $agent) {
            $csoKeys = $resolveBatchCsoKeys($agent->id);
            $agentAsms = $assessmentsByAgent->get($agent->id, collect())
                ->reject(function ($a) use ($usedAssessmentIds, $usedTicketIds, $eliminationLookup) {
                    if (isset($usedAssessmentIds[$a->id])) return true;
                    $tid = trim((string)$a->ticket_id) ?: (trim((string)$a->idca) ?: "TCK-{$a->id}");
                    if (isset($usedTicketIds[$tid])) return true;
                    return self::isEliminatedTicket($a, $eliminationLookup);
                })
                ->shuffle();

            if ($agentAsms->isEmpty()) continue;

            // Distribute max 1 ticket per CSO to each QA whose Target 1/2 slot for this CSO is still 0
            $qasNeedingThisCso = collect($qaNames)->filter(function ($q) use ($qaAgentHalfCounts, $qaHalfBuckets, $halfTargetPerQa, $csoKeys, $batchCsoMax) {
                if (count($qaHalfBuckets[$q]) >= $halfTargetPerQa) return false;
                return $batchCsoMax($qaAgentHalfCounts[$q] ?? [], $csoKeys) === 0;
            })->sortBy(fn($q) => count($qaHalfBuckets[$q]));

            $lockedIchatForAgent = $digiliveLockMap[(int)$agent->id][$activeLockSlot] ?? null;

            $siteHalfCapBatch = SamplingTargetEngineService::MAX_SITE_SLOTS_PER_CSO_PER_HALF;
            if ($batchCsoMax($csoHalfOverallCount, $csoKeys) >= $siteHalfCapBatch) {
                continue;
            }

            foreach ($qasNeedingThisCso as $qa) {
                if ($batchCsoMax($csoHalfOverallCount, $csoKeys) >= $siteHalfCapBatch) {
                    break;
                }
                $cand = $agentAsms->first(function ($a) use ($usedAssessmentIds, $usedTicketIds, $lockedIchatForAgent) {
                    $bInfo = self::resolveBakuTicketInfo($a);
                    $tid = $bInfo['canonical_id'];
                    if (isset($usedAssessmentIds[$a->id]) || isset($usedTicketIds[$tid])) {
                        return false;
                    }
                    if ($lockedIchatForAgent !== null && strcasecmp(self::resolveIchatSubService($a), $lockedIchatForAgent) !== 0) {
                        return false;
                    }
                    return true;
                });
                if (!$cand) break;

                $bInfo = self::resolveBakuTicketInfo($cand);
                $tid = $bInfo['canonical_id'];
                $usedAssessmentIds[$cand->id] = true;
                $usedTicketIds[$tid] = true;
                if (!empty($bInfo['icrm_id'])) $usedTicketIds[$bInfo['icrm_id']] = true;
                if (!empty($bInfo['ichat_id'])) $usedTicketIds[$bInfo['ichat_id']] = true;
                if (!empty($bInfo['omni_id'])) $usedTicketIds[$bInfo['omni_id']] = true;

                foreach ($csoKeys as $ck) {
                    $qaAgentHalfCounts[$qa][$ck] = ($qaAgentHalfCounts[$qa][$ck] ?? 0) + 1;
                    $csoHalfOverallCount[$ck] = ($csoHalfOverallCount[$ck] ?? 0) + 1;
                }
                $channel = $cand->validated_channel ?: self::resolveChannel($cand->source_layanan ?: $cand->source_ca);
                $catName = self::resolveCategoryName($cand);
                $qaChannelCounts[$qa][$channel] = ($qaChannelCounts[$qa][$channel] ?? 0) + 1;
                $qaHalfBuckets[$qa][] = $cand;

                $newRecords[] = [
                    'sampling_period_id' => $period->id,
                    'ticket_id'          => $tid,
                    'icrm_ticket_id'     => $bInfo['icrm_id'] ?? ($cand->icrm_ticket_id ?? null),
                    'ichat_ticket_id'    => $bInfo['ichat_id'] ?? ($cand->ichat_ticket_id ?? null),
                    'omni_ticket_id'     => null,
                    'agent_id'           => $agent->id,
                    'evaluator_name'     => $qa,
                    'service_id'         => $cand->validated_service_id ?: $cand->service_id,
                    'site_id'            => $smgSiteId,
                    'channel'            => $channel,
                    'category_name'      => mb_substr((string)$catName, 0, 150),
                    'sub_category_name'  => mb_substr(self::resolveSubCategoryName($cand), 0, 150),
                    'customer_name'      => $cand->customer_name ? mb_substr((string)$cand->customer_name, 0, 150) : null,
                    'customer_type'      => ($ctTmp = $bInfo['customer_type'] ?? ($cand->customer_type ?? null)) ? mb_substr((string)$ctTmp, 0, 30) : null,
                    'customer_idpel'     => ($ciTmp = $bInfo['customer_idpel'] ?? ($cand->customer_idpel ?? null)) ? mb_substr((string)$ciTmp, 0, 50) : null,
                    'customer_phone'     => $cand->customer_phone ? mb_substr((string)$cand->customer_phone, 0, 50) : null,
                    'cso_classification' => 'VERIFIED_NAKER',
                    'is_naker_verified'  => true,
                    'assignment_type'    => 'MANDATORY',
                    'is_extra_quota'     => false,
                    'valid_until'        => $now->copy()->addDays(7)->endOfDay(),
                    'status'             => 'ASSIGNED',
                    'assessment_id'      => $cand->id,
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
            }
        }

        DB::beginTransaction();
        try {
            $uniqueRecords = [];
            foreach ($newRecords as $rec) {
                $uniqueKey = $rec['sampling_period_id'] . '_' . $rec['ticket_id'];
                if (!isset($uniqueRecords[$uniqueKey])) {
                    $uniqueRecords[$uniqueKey] = $rec;
                }
            }
            $records = array_values($uniqueRecords);

            foreach (array_chunk($records, 500) as $chunk) {
                SamplingAssignment::insertOrIgnore($chunk);
            }

            SamplingTargetEngineService::lockCsoTargetsFromAssignments($period, $records);
            SamplingTargetEngineService::syncActuals($periodCode);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            'period'                  => $periodCode,
            'half_period'             => $halfPeriodKey,
            'source'                  => 'REAL_IMPORTED_DATA',
            'distribution_mode'       => 'STRICT_0X_UNDER_TEAM_2W_EQUITY',
            'total_assigned_tickets'  => count($records),
            'total_completed_tickets' => SamplingAssignment::where('sampling_period_id', $period->id)->where('status', 'COMPLETED')->count(),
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
     * Lepaskan link matched BadRatingTicket yang berasal dari penugasan CANCELLED (recall/clear)
     * tanpa menyentuh baris yang memang sudah ditandai QA Sampling langsung di sheet.
     */
    public static function releaseCancelledBadRatingLinks(?int $samplingPeriodId = null): void
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('bad_rating_tickets')) {
                return;
            }
            $q = \App\Models\BadRatingTicket::whereNotNull('sampling_assignment_id')
                ->whereHas('samplingAssignment', function ($sq) use ($samplingPeriodId) {
                    $sq->where('status', 'CANCELLED');
                    if ($samplingPeriodId) {
                        $sq->where('sampling_period_id', $samplingPeriodId);
                    }
                });
            if (\Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'qa_sampling_sheet')) {
                $q->where(fn ($sub) => $sub->whereNull('qa_sampling_sheet')->orWhere('qa_sampling_sheet', ''));
            }
            $q->update([
                'sampling_assignment_id' => null,
                'is_matched_sampling'    => false,
                'matched_qa_name'        => null,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('releaseCancelledBadRatingLinks warning: ' . $e->getMessage());
        }
    }

    /**
     * Get lookup maps of tickets to eliminate (Real Monitoring & Eliminated-Only Bad Rating).
     */
    public static function getEliminationLookup(): array
    {
        $realMonitKeys = [];
        $badRatingKeys = [];
        $priorityBadRatingKeys = [];

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('real_monitorings')) {
                $rmRecords = \App\Models\RealMonitoring::select('no_icrm', 'no_transaksi', 'no_omni', 'no_ichat')->get();
                foreach ($rmRecords as $r) {
                    foreach ([$r->no_transaksi, $r->no_icrm, $r->no_omni, $r->no_ichat] as $val) {
                        $v = strtoupper(trim((string)$val));
                        if ($v !== '' && $v !== '-' && strlen($v) >= 3) {
                            $realMonitKeys[$v] = true;
                            $clean = preg_replace('/[^A-Z0-9]/', '', $v);
                            if ($clean && strlen($clean) >= 3) $realMonitKeys[$clean] = true;
                        }
                    }
                }
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('bad_rating_tickets')) {
                $hasSheetFlags = \Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'is_priority_bad_rating')
                    && \Illuminate\Support\Facades\Schema::hasColumn('bad_rating_tickets', 'is_eliminated_only');
                $cols = $hasSheetFlags
                    ? ['ticket_id', 'no_transaksi', 'ichat_ticket_id', 'is_priority_bad_rating', 'is_eliminated_only']
                    : ['ticket_id', 'no_transaksi'];

                $brRecords = \App\Models\BadRatingTicket::where(function ($q) {
                    $q->whereIn('csat_rating', [1, 2])->orWhereNull('csat_rating');
                })->select($cols)->get();

                foreach ($brRecords as $b) {
                    $isPriority = $hasSheetFlags && !empty($b->is_priority_bad_rating) && empty($b->is_eliminated_only);
                    $keysToAdd = [$b->ticket_id, $b->no_transaksi];
                    if ($hasSheetFlags && !empty($b->ichat_ticket_id)) {
                        $keysToAdd[] = $b->ichat_ticket_id;
                    }
                    foreach ($keysToAdd as $rawK) {
                        $k = strtoupper(trim((string)$rawK));
                        if ($k === '' || $k === '-' || strlen($k) < 3) continue;
                        $clean = preg_replace('/[^A-Z0-9]/', '', $k);
                        if ($isPriority) {
                            $priorityBadRatingKeys[$k] = true;
                            if ($clean && strlen($clean) >= 3) $priorityBadRatingKeys[$clean] = true;
                        } else {
                            $badRatingKeys[$k] = true;
                            if ($clean && strlen($clean) >= 3) $badRatingKeys[$clean] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Elimination lookup build warning: ' . $e->getMessage());
        }

        return [
            'real_monitoring'     => $realMonitKeys,
            'bad_rating'          => $badRatingKeys,
            'priority_bad_rating' => $priorityBadRatingKeys,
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
        $agentName = $asm ? strtoupper(trim((string)($asm->agent_name ?? ($asm->agent?->name ?? '')))) : '';
        $sourceLay = $asm ? strtoupper(trim((string)($asm->source_layanan ?? ($asm->source_ca ?? '')))) : '';
        $summaryStr = $asm ? strtoupper(trim((string)($asm->summary ?? ''))) : '';
        $hashtagStr = $asm ? strtoupper(trim((string)($asm->hashtag ?? ''))) : '';
        $sourceFileStr = $asm ? strtolower(trim((string)($asm->source_file ?? ''))) : '';

        // Indikasi sistem NOC / NGAOSS / BOT selalu dieliminasi
        if (str_contains($agentName, 'NOC') || str_contains($agentName, 'NGAOSS') || str_contains($agentName, 'RSBS-INT') || str_contains($agentName, 'BOTIKA')
            || str_contains($sourceLay, 'VIA NGAOSS') || str_contains($sourceLay, 'NGAOSS')) {
            return true;
        }

        // Untuk sesi interaktif Digilive (iChat / Bad Rating Sheet) milik Human CSO SMG,
        // ID Tiket CRM pelanggan berawalan A5... (mis. A5491308, A5711945) & teks chat "[ALARM] ONT..." BUKAN alarm NGAOSS!
        $isInteractiveDigilive = $asm && (
            !empty($asm->ichat_ticket_id)
            || str_contains($hashtagStr, '#ICHAT')
            || str_starts_with(strtoupper((string)($asm->source_ca ?? '')), 'ICHAT_')
            || str_contains($sourceFileStr, 'conversation')
            || str_contains($sourceFileStr, 'ichat')
            || str_contains($sourceFileStr, 'badrating')
        );

        if ($isInteractiveDigilive) {
            // Cek hanya ID utama chat (tid/ichat) agar ticket iCRM A5... tidak salah diblokir sebagai NGAOSS
            return self::isNgaossTicketPrefix((string)$tid);
        }

        foreach (['[OLT]', 'UNMONITOR', '[ALARM]', 'PERANGKAT OLT', 'DEVICE DOWN', 'FOC - OLT'] as $hwKw) {
            if (str_contains($summaryStr, $hwKw)) {
                return true;
            }
        }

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

        return false;
    }

    /**
     * Check whether a candidate assessment matches active Pelayanan CSO Priority Bad Rating keys.
     */
    public static function matchesPriorityBadRating($asm, array $lookup): bool
    {
        $priorityMap = $lookup['priority_bad_rating'] ?? [];
        if (empty($priorityMap)) {
            return false;
        }
        foreach ([$asm->ticket_id, $asm->idca, $asm->source_ca, $asm->ichat_ticket_id, $asm->icrm_ticket_id] as $raw) {
            $u = strtoupper(trim((string)$raw));
            if ($u === '' || $u === '-') continue;
            $clean = preg_replace('/[^A-Z0-9]/', '', $u);
            if (isset($priorityMap[$u]) || ($clean && isset($priorityMap[$clean]))) {
                return true;
            }
        }
        if (!empty($asm->hashtag) && preg_match_all('/#(?:ICRM|ICHAT|OMNI|TRANSAKSI):([A-Z0-9_\-]+)/i', (string)$asm->hashtag, $mTags)) {
            foreach ($mTags[1] as $tok) {
                $uTok = strtoupper(trim($tok));
                $cTok = preg_replace('/[^A-Z0-9]/', '', $uTok);
                if ($uTok !== '' && (isset($priorityMap[$uTok]) || ($cTok && isset($priorityMap[$cTok])))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Check if a candidate assessment is eliminated due to Real Monitoring, Eliminated Bad Rating, or Non-CSO iCRM/NGAOSS Alarm Tickets
     */
    public static function isEliminatedTicket($asm, array $lookup, bool $allowPriorityBadRating = false): bool
    {
        if (!empty($asm->is_bad_rating) && !$allowPriorityBadRating) {
            return true;
        }

        $tid = strtoupper(trim((string)($asm->ticket_id ?: $asm->idca ?: '')));
        $sourceCa = strtoupper(trim((string)($asm->source_ca ?: '')));
        $icrmTid = strtoupper(trim((string)($asm->icrm_ticket_id ?? '')));
        $ichatTid = strtoupper(trim((string)($asm->ichat_ticket_id ?? '')));
        $omniTid = strtoupper(trim((string)($asm->omni_ticket_id ?? '')));

        // Rule Eliminasi: Tiket NGAOSS / iCRM Non-CSO / Alarm
        if (self::isNonCsoAlarmTicket($tid, $sourceCa, $asm)) {
            return true;
        }

        // Rule Validasi: Wajib di-handling oleh Human CSO Agent (Bukan Bot/NGAOSS/NOC/Alarm/Ambigu)
        if (!self::isValidHumanAgentTicket($asm)) {
            return true;
        }

        // Check all structured ticket IDs against Eliminated Bad Rating & Real Monitoring lookups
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
        $isInteractiveChat = !empty($asm->ichat_ticket_id)
            || str_contains(strtoupper((string)($asm->hashtag ?? '')), '#ICHAT')
            || str_contains(strtolower((string)($asm->source_file ?? '')), 'conversation')
            || str_contains(strtolower((string)($asm->source_file ?? '')), 'ichat')
            || str_contains(strtolower((string)($asm->source_file ?? '')), 'badrating');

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
                    if (!$isInteractiveChat && $tagType !== 'PELANGGAN' && self::isNonCsoAlarmTicket($uToken)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Resolves canonical / standard (tiket baku) ticket information based on Formula 2027:
     * - Digilive All (Live Chat / MyIcon / Instagram DM / Comment IG / Play Store): Tiket bakunya STRICT ICHAT (tanpa Omni).
     * - Non-Digilive (Inbound, Email, Email Outbound, Outbound Call): Tiket bakunya STRICT ICRM.
     */
    public static function resolveBakuTicketInfo($asm): array
    {
        $hashtag = (string)($asm->hashtag ?? '');
        $sourceCa = (string)($asm->source_ca ?? '');
        $ticketId = trim((string)($asm->ticket_id ?? ''));
        $idca = trim((string)($asm->idca ?? ''));
        $srcFile = strtolower((string)($asm->source_file ?? ''));

        $isConversationFile = str_contains($srcFile, 'conversation') || str_contains($srcFile, 'ichat');
        $isIchat = (!empty($asm->ichat_ticket_id)) || str_contains(strtoupper($hashtag), '#ICHAT') || ($isConversationFile && (str_contains(strtoupper($asm->source_layanan ?? ''), 'DIGILIVE') || is_numeric($ticketId)));

        $rawChannel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));
        $srcSubUpper = strtoupper(trim((string)($asm->source_layanan ?? '') . ' ' . ($asm->channel ?? '')));
        $isIchatSubChannel = str_contains($srcSubUpper, 'LAYANAN DM')
            || str_contains($srcSubUpper, 'COMMENT INSTAGRAM')
            || str_contains($srcSubUpper, 'GOOGLE PLAY')
            || str_contains($srcSubUpper, 'I-CHAT')
            || str_contains(strtoupper($hashtag), '#ICHAT_VIA:');
        $isNonDigiliveChannel = !$isIchat && !$isIchatSubChannel && in_array(strtoupper($rawChannel), ['INBOUND', 'BILLING', 'EMAIL', 'EMAIL OUTBOUND', 'OUTBOUND CALL', 'WALK IN', 'OUTBOUND'], true);

        $isDigilive = $isIchatSubChannel || in_array(strtoupper($rawChannel), ['DIGILIVE', 'SOCMED'], true) || (!$isNonDigiliveChannel && $isIchat);
        $channel = $isDigilive ? 'Digilive' : $rawChannel;

        $ichatId = !empty($asm->ichat_ticket_id) ? trim((string)$asm->ichat_ticket_id) : null;
        $omniId = null;
        $icrmId = (!empty($asm->icrm_ticket_id) && self::isValidIcrmTicketId($asm->icrm_ticket_id)) ? trim((string)$asm->icrm_ticket_id) : null;

        if (preg_match('/#ICHAT:([^\s#]+)/i', $hashtag, $m)) {
            $ichatId = trim($m[1]);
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
            if (preg_match('/\b([ER][0-9A-Z]{7,12})\b/i', $textToScan, $mDirect)) {
                $cand = strtoupper(trim($mDirect[1]));
                if (self::isValidIcrmTicketId($cand) && $cand !== $ichatId) {
                    $icrmId = $cand;
                }
            }
        }

        if (!$ichatId) {
            if (str_starts_with($sourceCa, 'ICHAT_')) {
                $ichatId = substr($sourceCa, 6);
            } elseif ($isConversationFile && is_numeric($sourceCa)) {
                $ichatId = $sourceCa;
            }
        }

        if (!$icrmId) {
            if ($ticketId && self::isValidIcrmTicketId($ticketId) && $ticketId !== $ichatId) {
                $icrmId = $ticketId;
            } elseif ($sourceCa && self::isValidIcrmTicketId($sourceCa) && $sourceCa !== $ichatId) {
                $icrmId = $sourceCa;
            }
        }

        if ($isDigilive) {
            if ($ichatId) {
                $bakuId = $ichatId;
                $bakuType = 'ICHAT';
                $bakuLabel = 'iChat';
            } else {
                $bakuId = $ticketId ?: ($idca ?: "DIG-{$asm->id}");
                $bakuType = 'DIGILIVE_GENERAL';
                $bakuLabel = 'Digilive';
                $ichatId = null;
            }
        } else {
            $bakuId = $icrmId ?: ($ticketId ?: ($idca ?: "TCK-{$asm->id}"));
            $bakuType = 'ICRM';
            $bakuLabel = 'iCRM';
            $ichatId = null;
        }

        if ($bakuType === 'ICRM' || $icrmId === $bakuId) {
            $icrmId = null;
        }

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
            'baku_label'     => $bakuType === 'ICHAT' ? 'iChat' : 'iCRM',
            'ichat_id'       => $ichatId,
            'omni_id'        => null,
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

        // 3. Cek Summary Alarm Perangkat / Sistem Unmonitor (hanya untuk tiket standalone iCRM, bukan interaksi CSO iChat)
        $hashtagUpper = strtoupper((string)($asm->hashtag ?? ''));
        $isInteractiveChat = !empty($asm->ichat_ticket_id)
            || str_contains($hashtagUpper, '#ICHAT')
            || str_contains($sourceFile, 'CONVERSATION');
        if (!$isInteractiveChat) {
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

        // 6. Formula 2027: Back Office dihapus; Omni dihapus; Digilive All WAJIB punya ID iChat
        $channel = self::resolveChannel($asm->validated_channel ?? ($asm->source_layanan ?? ($asm->channel ?? '')));
        if (strtoupper($channel) === 'BACK OFFICE') {
            return false;
        }
        if (strtoupper($channel) === 'DIGILIVE' || strtoupper($channel) === 'SOCMED') {
            $hashtag = (string)($asm->hashtag ?? '');
            $sourceCa = (string)($asm->source_ca ?? '');
            $hasIchat = !empty($asm->ichat_ticket_id)
                || preg_match('/#ICHAT:([^\s#]+)/i', $hashtag)
                || str_starts_with($sourceCa, 'ICHAT_')
                || ((str_contains($sourceFile, 'CONVERSATION') || str_contains($sourceFile, 'ICHAT')) && is_numeric($sourceCa));
            if (!$hasIchat) {
                return false;
            }
        }

        return true;
    }

    /**
     * Omni dinonaktifkan pada Formula 2027 (dipertahankan sebagai no-op agar backward-compatible).
     */
    public static function isOmniWhatsAppTicket($asm, ?array $nakerCaches = null): bool
    {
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
                || !empty($a->omni_ticket_id)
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
                    'omni_ticket_id'  => null,
                    'customer_type'   => ($ctTmp = $a->customer_type ?: ($baku['customer_type'] ?? null)) ? mb_substr((string)$ctTmp, 0, 30) : null,
                    'customer_idpel'  => ($ciTmp = $a->customer_idpel ?: ($baku['customer_idpel'] ?? null)) ? mb_substr((string)$ciTmp, 0, 50) : null,
                    'customer_name'   => ($cnTmp = $a->customer_name ?: ($a->assessment->customer_name ?: null)) ? mb_substr((string)$cnTmp, 0, 150) : null,
                    'customer_phone'  => ($cpTmp = $a->customer_phone ?: ($a->assessment->customer_phone ?: null)) ? mb_substr((string)$cpTmp, 0, 50) : null,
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

