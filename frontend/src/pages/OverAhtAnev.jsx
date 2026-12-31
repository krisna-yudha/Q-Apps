import React, { useState, useEffect, useMemo, useRef } from 'react';
import { createPortal } from 'react-dom';
import { useSearchParams } from 'react-router-dom';
import * as XLSX from 'xlsx';
import {
  Clock,
  BarChart3,
  Settings,
  RefreshCw,
  Search,
  Download,
  CheckCircle2,
  AlertCircle,
  Link2,
  ShieldCheck,
  Layers,
  RotateCcw,
  ChevronLeft,
  ChevronRight,
  ChevronsLeft,
  ChevronsRight,
  X,
  Unlink,
  ArrowUpDown,
  ArrowUp,
  ArrowDown,
  FileSpreadsheet,
  Key,
  Lock,
  Users,
  AlertTriangle,
  Target,
  Activity,
  Eye,
  EyeOff,
  Sparkles,
  ExternalLink
} from 'lucide-react';
import { api } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { useDialog } from '../context/DialogContext';
import { CustomSelect } from '../components/common/CustomSelect';
import { useEscapeKey } from '../hooks/useEscapeKey';

const CATEGORY_META = {
  OVER_AHT:          { label: 'Over AHT / Badrat', badge: 'bg-rose-50 text-rose-700 border-rose-200', icon: Clock },
  ANEV_LAYANAN:      { label: 'Anev Layanan', badge: 'bg-blue-50 text-blue-700 border-blue-200', icon: BarChart3 },
  TARGET_PENCAPAIAN: { label: 'Target & Pencapaian', badge: 'bg-emerald-50 text-emerald-700 border-emerald-200', icon: Target },
  QA_TRACKER:        { label: 'QA Personal (Blind)', badge: 'bg-amber-50 text-amber-800 border-amber-200', icon: Lock },
  VALIDATION:        { label: 'Validasi Internal', badge: 'bg-slate-100 text-slate-500 border-slate-300', icon: ShieldCheck },
  DATABASE:          { label: 'Database Mentah', badge: 'bg-slate-100 text-slate-600 border-slate-300', icon: Layers },
  SIMULASI:          { label: 'Simulasi Internal', badge: 'bg-slate-100 text-slate-500 border-slate-200', icon: Activity },
  GENERAL:           { label: 'Data Umum', badge: 'bg-indigo-50 text-indigo-700 border-indigo-200', icon: FileSpreadsheet },
};

const parseDurationSecondsJS = (raw) => {
  const val = String(raw || '').trim();
  if (!val || val === '-' || val === '0') return null;
  const colon = val.match(/^(\d{1,3}):(\d{1,2})(?::(\d{1,2}))?$/);
  if (colon) {
    if (colon[3] !== undefined) {
      return (Number(colon[1]) * 3600) + (Number(colon[2]) * 60) + Number(colon[3]);
    }
    return (Number(colon[1]) * 60) + Number(colon[2]);
  }
  const lower = val.toLowerCase();
  const cleanNum = lower.replace(/detik|dtk|sec|menit|mnt|min|s|m/g, '').replace(',', '.').trim();
  if (cleanNum && !Number.isNaN(Number(cleanNum))) {
    const num = Number(cleanNum);
    if (num <= 0) return null;
    if (lower.includes('menit') || lower.includes('mnt') || lower.includes('min')) return num * 60;
    return num;
  }
  return null;
};

const cleanAnevCellText = (raw) => {
  const txt = String(raw ?? '').trim();
  if (!txt || txt === '-') return '';
  return txt
    .replace(/^(KETIDAKSESUAIAN\s+(?:CA|FCR)|SARAN\s+PERBAIKAN\s+DARI\s+QA|KESIMPULAN\s+DARI\s+TEMUAN\s+WEEK\s*1\s*-\s*4\s*(?:CA|FCR)?|CA|FCR)\s*:\s*/i, '')
    .trim();
};

const formatDisplayHeader = (header) => {
  const raw = String(header || '').trim();
  const up = raw.toUpperCase();
  if (up.startsWith('REALISASI PERBANTUAN INB')) return 'REALISASI INB';
  if (up === 'SISA KUOTA PERBANTUAN') return 'SISA KUOTA';
  if (up === 'TEMUAN OVER AHT') return 'OVER AHT';
  return raw;
};

const getCleanAnevCardData = (sec) => {
  const items = sec?.items || [];
  const caItem = items.find((it) => /CA/i.test(it.aspek || '')) || null;
  const fcrItem = items.find((it) => /FCR/i.test(it.aspek || '')) || null;
  const adviceItem = items.find((it) => /SARAN/i.test(it.aspek || '')) || null;

  const extractWeeks = (item) =>
    [1, 2, 3, 4].map((wk) => {
      const score = cleanAnevCellText(item?.[`avg_w${wk}`]);
      const detail = cleanAnevCellText(item?.[`w${wk}`]);
      return { week: `W${wk}`, score, detail };
    });

  const caWeeks = extractWeeks(caItem);
  const fcrWeeks = extractWeeks(fcrItem);
  const adviceWeeks = extractWeeks(adviceItem);

  const caLapbul = cleanAnevCellText(caItem?.lapbul);
  const fcrLapbul = cleanAnevCellText(fcrItem?.lapbul);

  const filledWeeksCount = [0, 1, 2, 3].filter(
    (idx) =>
      caWeeks[idx].score !== '' ||
      caWeeks[idx].detail !== '' ||
      fcrWeeks[idx].score !== '' ||
      fcrWeeks[idx].detail !== '' ||
      adviceWeeks[idx].detail !== ''
  ).length;

  const latestFinding =
    [...caWeeks, ...fcrWeeks].reverse().find((w) => w.detail !== '')?.detail || '';
  const latestAdvice = [...adviceWeeks].reverse().find((w) => w.detail !== '')?.detail || '';

  return {
    caWeeks,
    fcrWeeks,
    caLapbul,
    fcrLapbul,
    latestFinding,
    latestAdvice,
    filledWeeksCount,
    hasAnyValue: filledWeeksCount > 0 || caLapbul !== '' || fcrLapbul !== '',
  };
};

export const OverAhtAnev = () => {
  const { user } = useAuth();
  const { showToast, showConfirm } = useDialog();
  const [searchParams, setSearchParams] = useSearchParams();

  const role = (user?.role || '').toLowerCase();
  const isSupervisor = ['supervisor', 'admin', 'superadmin'].includes(role);

  const [payload, setPayload] = useState(null);
  const [selectedSlug, setSelectedSlug] = useState('');
  const [loading, setLoading] = useState(true);
  const [syncing, setSyncing] = useState(false);
  const [showAllCols, setShowAllCols] = useState(false);

  // Filter & Table states
  const [search, setSearch] = useState('');
  const [serviceFilter, setServiceFilter] = useState('all');
  const [tlFilter, setTlFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');
  const [onlyOverAht, setOnlyOverAht] = useState(false);
  const [sortCol, setSortCol] = useState('');
  const [sortDir, setSortDir] = useState('asc');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const selectedSlugRef = useRef('');

  useEffect(() => {
    selectedSlugRef.current = selectedSlug;
  }, [selectedSlug]);

  // Supervisor-Only 1-Link Workbook Modal State
  const [showSettingsModal, setShowSettingsModal] = useState(false);
  const [loadingSettings, setLoadingSettings] = useState(false);
  const [detectingSheets, setDetectingSheets] = useState(false);
  const [savingSettings, setSavingSettings] = useState(false);
  const [wbForm, setWbForm] = useState({
    spreadsheet_url: '',
    auth_mode: 'public_link',
    api_key: '',
    service_account_json: '',
    has_api_key: false,
    has_service_account: false,
    auto_sync_minutes: 5,
    aht_threshold_minutes: 10,
    configured: false,
    workbook_title: '',
  });
  const [detectedSheets, setDetectedSheets] = useState([]);

  useEscapeKey(() => {
    if (showSettingsModal) setShowSettingsModal(false);
  }, showSettingsModal);

  // Strict URL query guard: non-Supervisor cannot pass ?setting or ?settings
  useEffect(() => {
    if (!isSupervisor && (searchParams.has('setting') || searchParams.has('settings'))) {
      showToast('Akses ditolak. Role Anda hanya diperbolehkan melihat data Over AHT & Anev Layanan.', 'error');
      setShowSettingsModal(false);
      setSearchParams({}, { replace: true });
    }
  }, [isSupervisor, searchParams, setSearchParams]);

  const fetchData = async (slug = selectedSlug, silent = false) => {
    if (!silent) setLoading(true);
    try {
      const res = await api.getOverAhtAnevData(slug);
      if (res?.success) {
        setPayload(res.data);
        const resolvedSlug = res.data?.active_sheet?.sheet_slug || '';
        if (resolvedSlug && resolvedSlug !== slug) {
          setSelectedSlug(resolvedSlug);
        }
      } else {
        showToast(res?.message || 'Gagal memuat data Over AHT & Anev Layanan.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal memuat data dari server.', 'error');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchData('');
  }, []);

  // Silent Live Auto-Polling mengikuti interval auto_sync_minutes (aktif saat tab terlihat)
  useEffect(() => {
    const isConfigured = Boolean(payload?.is_configured);
    const intervalMin = Number(payload?.auto_sync_minutes ?? 0);
    if (!isConfigured || intervalMin <= 0 || showSettingsModal) {
      return undefined;
    }

    const intervalMs = Math.max(60000, intervalMin * 60 * 1000);
    const timer = setInterval(() => {
      if (typeof document !== 'undefined' && document.visibilityState === 'visible') {
        fetchData(selectedSlugRef.current, true);
      }
    }, intervalMs);

    const handleVisibility = () => {
      if (document.visibilityState !== 'visible' || !payload?.last_synced_at) return;
      const elapsedMs = Date.now() - new Date(payload.last_synced_at).getTime();
      if (!Number.isNaN(elapsedMs) && elapsedMs >= intervalMs - 3000) {
        fetchData(selectedSlugRef.current, true);
      }
    };
    document.addEventListener('visibilitychange', handleVisibility);

    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', handleVisibility);
    };
  }, [payload?.is_configured, payload?.auto_sync_minutes, payload?.last_synced_at, showSettingsModal]);

  const handleSelectSheet = (slug) => {
    setSelectedSlug(slug);
    setSearch('');
    setServiceFilter('all');
    setTlFilter('all');
    setStatusFilter('all');
    setOnlyOverAht(false);
    setSortCol('');
    setShowAllCols(false);
    setPage(1);
    fetchData(slug);
  };

  // Strict SPV Only Modal Opener
  const openSupervisorSettings = async () => {
    if (!isSupervisor) {
      showToast('Akses ditolak. Pengaturan link API Spreadsheet hanya untuk Supervisor.', 'error');
      return;
    }
    setShowSettingsModal(true);
    setLoadingSettings(true);
    try {
      const res = await api.getOverAhtAnevSettings();
      if (res?.success && res.data) {
        setWbForm({
          spreadsheet_url: res.data.spreadsheet_url || '',
          auth_mode: res.data.auth_mode || 'public_link',
          api_key: '',
          service_account_json: '',
          has_api_key: Boolean(res.data.has_api_key),
          has_service_account: Boolean(res.data.has_service_account),
          auto_sync_minutes: Number(res.data.auto_sync_minutes ?? 5),
          aht_threshold_minutes: Number(res.data.aht_threshold_minutes ?? 10),
          configured: Boolean(res.data.configured),
          workbook_title: res.data.workbook_title || '',
        });
        setDetectedSheets(Array.isArray(res.data.sheets) ? res.data.sheets : []);
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal memuat pengaturan koneksi.', 'error');
      setShowSettingsModal(false);
    } finally {
      setLoadingSettings(false);
    }
  };

  const handleDetectSheets = async () => {
    if (!isSupervisor) return;
    if (!wbForm.spreadsheet_url.trim()) {
      showToast('Masukkan 1 link Google Spreadsheet terlebih dahulu.', 'error');
      return;
    }

    setDetectingSheets(true);
    try {
      const overridesMap = {};
      detectedSheets.forEach((sh) => {
        overridesMap[sh.sheet_slug] = {
          is_visible: sh.is_visible,
          is_qa_restricted: sh.is_qa_restricted,
          header_row: Number(sh.header_row) || 0,
          sheet_category: sh.sheet_category,
          shortcut_url: sh.shortcut_url || '',
        };
      });

      const res = await api.detectOverAhtAnevSheets({
        spreadsheet_url: wbForm.spreadsheet_url.trim(),
        auth_mode: wbForm.auth_mode,
        api_key: wbForm.api_key || undefined,
        service_account_json: wbForm.service_account_json || undefined,
        aht_threshold_minutes: Number(wbForm.aht_threshold_minutes) || 10,
        sheet_overrides: overridesMap,
      });

      if (res?.success && res.data) {
        setWbForm((prev) => ({
          ...prev,
          workbook_title: res.data.workbook_title || prev.workbook_title,
        }));
        setDetectedSheets(res.data.sheets || []);
        showToast(res.message || 'Sheet berhasil dideteksi!');
      } else {
        showToast(res?.message || 'Gagal mendeteksi sheet.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal mendeteksi sheet dari link Spreadsheet.', 'error');
    } finally {
      setDetectingSheets(false);
    }
  };

  const handleSaveSettings = async (e) => {
    e?.preventDefault();
    if (!isSupervisor) return;
    if (!wbForm.spreadsheet_url.trim()) {
      showToast('Link Google Spreadsheet wajib diisi.', 'error');
      return;
    }

    setSavingSettings(true);
    try {
      const sheetOverrides = {};
      detectedSheets.forEach((sh) => {
        sheetOverrides[sh.sheet_slug] = {
          is_visible: Boolean(sh.is_visible),
          is_qa_restricted: Boolean(sh.is_qa_restricted),
          header_row: Number(sh.header_row) || 0,
          sheet_category: sh.sheet_category,
          shortcut_url: (sh.shortcut_url || '').trim(),
        };
      });

      const res = await api.saveOverAhtAnevSettings({
        spreadsheet_url: wbForm.spreadsheet_url.trim(),
        auth_mode: wbForm.auth_mode,
        api_key: wbForm.api_key?.trim() || undefined,
        service_account_json: wbForm.service_account_json?.trim() || undefined,
        auto_sync_minutes: Number(wbForm.auto_sync_minutes ?? 5),
        aht_threshold_minutes: Number(wbForm.aht_threshold_minutes ?? 10),
        sheet_overrides: sheetOverrides,
      });

      if (res?.success) {
        showToast(res.message || 'Workbook berhasil dihubungkan & seluruh sheet diolah!');
        setShowSettingsModal(false);
        fetchData('');
      } else {
        showToast(res?.message || 'Gagal menyimpan pengaturan workbook.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal menyimpan pengaturan workbook.', 'error');
    } finally {
      setSavingSettings(false);
    }
  };

  const handleSyncNow = async () => {
    if (!isSupervisor) return;
    setSyncing(true);
    try {
      const res = await api.syncOverAhtAnev();
      if (res?.success) {
        showToast(res.message || 'Seluruh sheet berhasil disinkronkan!');
        fetchData(selectedSlug, true);
      } else {
        showToast(res?.message || 'Gagal menyinkronkan data.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal menyinkronkan workbook.', 'error');
    } finally {
      setSyncing(false);
    }
  };

  const handleDisconnect = async () => {
    if (!isSupervisor) return;
    const confirmed = await showConfirm({
      title: 'Putuskan Koneksi Workbook?',
      message: 'Link Google Spreadsheet beserta seluruh hasil olahan sheet akan dihapus dari sistem. Lanjutkan?',
      confirmText: 'Putuskan Koneksi',
      cancelText: 'Batal',
      type: 'danger',
    });
    if (!confirmed) return;

    try {
      const res = await api.disconnectOverAhtAnev();
      if (res?.success) {
        showToast(res.message || 'Koneksi workbook diputuskan.');
        setDetectedSheets([]);
        setShowSettingsModal(false);
        setSelectedSlug('');
        fetchData('');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal memutuskan koneksi.', 'error');
    }
  };

  const sheets = payload?.sheets || [];
  const activeSheet = payload?.active_sheet || null;
  const headers = activeSheet?.headers || [];
  const rawRows = activeSheet?.rows || [];
  const processed = activeSheet?.processed || {};
  const kpis = processed.kpis || {};
  const colDetected = processed.columns_detected || {};
  const colMeta = processed.column_meta || {};
  const ahtThresholdMin = Number(payload?.aht_threshold_minutes || 10);
  const ahtThresholdSec = ahtThresholdMin * 60;

  const serviceCol = colDetected.service || null;
  const tlCol = colDetected.tl || null;
  const statusCol = colDetected.status || null;
  const ahtCol = colDetected.aht || null;
  const overCountCol = colDetected.over_count || null;

  const serviceOptions = useMemo(() => {
    if (!serviceCol || rawRows.length === 0) return [];
    const uniq = Array.from(new Set(rawRows.map((r) => (r[serviceCol] || '').trim()).filter(Boolean)));
    uniq.sort((a, b) => a.localeCompare(b));
    return [{ value: 'all', label: `Semua ${serviceCol}` }, ...uniq.map((s) => ({ value: s, label: s }))];
  }, [rawRows, serviceCol]);

  const tlOptions = useMemo(() => {
    if (!tlCol || rawRows.length === 0) return [];
    const uniq = Array.from(new Set(rawRows.map((r) => (r[tlCol] || '').trim()).filter(Boolean)));
    uniq.sort((a, b) => a.localeCompare(b));
    return [{ value: 'all', label: `Semua ${tlCol}` }, ...uniq.map((s) => ({ value: s, label: s }))];
  }, [rawRows, tlCol]);

  const statusOptions = useMemo(() => {
    if (!statusCol || rawRows.length === 0) return [];
    const uniq = Array.from(new Set(rawRows.map((r) => (r[statusCol] || '').trim()).filter(Boolean)));
    uniq.sort((a, b) => a.localeCompare(b));
    return [{ value: 'all', label: `Semua ${statusCol}` }, ...uniq.map((s) => ({ value: s, label: s }))];
  }, [rawRows, statusCol]);

  const isRowOverAht = (row) => {
    if (overCountCol) {
      const cnt = Number(String(row[overCountCol] ?? '').replace(',', '.'));
      if (!Number.isNaN(cnt) && cnt > 0) return true;
    }
    const st = statusCol ? String(row[statusCol] || '').toUpperCase() : '';
    if (st.includes('OVER') || st.includes('MELEBIHI') || st.includes('EXCEED') || st.includes('>')) return true;
    const sec = ahtCol ? parseDurationSecondsJS(row[ahtCol]) : null;
    if (sec !== null && sec > ahtThresholdSec) return true;
    return false;
  };

  const filteredRows = useMemo(() => {
    const q = search.trim().toLowerCase();
    let list = rawRows.filter((row) => {
      if (serviceCol && serviceFilter !== 'all' && (row[serviceCol] || '').trim() !== serviceFilter) return false;
      if (tlCol && tlFilter !== 'all' && (row[tlCol] || '').trim() !== tlFilter) return false;
      if (statusCol && statusFilter !== 'all' && (row[statusCol] || '').trim() !== statusFilter) return false;
      if (onlyOverAht && !isRowOverAht(row)) return false;
      if (q) {
        const hit = headers.some((h) => String(row[h] ?? '').toLowerCase().includes(q));
        if (!hit) return false;
      }
      return true;
    });

    if (sortCol && headers.includes(sortCol)) {
      list = [...list].sort((a, b) => {
        const va = String(a[sortCol] ?? '').trim();
        const vb = String(b[sortCol] ?? '').trim();
        const da = colMeta[sortCol]?.role === 'aht' ? parseDurationSecondsJS(va) : null;
        const db = colMeta[sortCol]?.role === 'aht' ? parseDurationSecondsJS(vb) : null;
        if (da !== null && db !== null) {
          return sortDir === 'asc' ? da - db : db - da;
        }
        const na = Number(va.replace('%', '').replace(/,/g, '.'));
        const nb = Number(vb.replace('%', '').replace(/,/g, '.'));
        if (va !== '' && vb !== '' && !Number.isNaN(na) && !Number.isNaN(nb)) {
          return sortDir === 'asc' ? na - nb : nb - na;
        }
        return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
      });
    }
    return list;
  }, [rawRows, headers, search, serviceCol, serviceFilter, tlCol, tlFilter, statusCol, statusFilter, onlyOverAht, sortCol, sortDir, ahtThresholdSec]);

  const totalPages = Math.max(1, Math.ceil(filteredRows.length / perPage));
  const safePage = Math.min(page, totalPages);
  const paginatedRows = useMemo(() => {
    const start = (safePage - 1) * perPage;
    return filteredRows.slice(start, start + perPage);
  }, [filteredRows, safePage, perPage]);

  const handleSort = (col) => {
    if (sortCol === col) {
      setSortDir((prev) => (prev === 'asc' ? 'desc' : 'asc'));
    } else {
      setSortCol(col);
      setSortDir('asc');
    }
    setPage(1);
  };

  const handleExportExcel = () => {
    if (filteredRows.length === 0) {
      showToast('Tidak ada data untuk diekspor.', 'error');
      return;
    }
    const ws = XLSX.utils.json_to_sheet(filteredRows, { header: headers });
    const wb = XLSX.utils.book_new();
    const safeSheetTitle = (activeSheet?.sheet_name || 'Data').slice(0, 30).replace(/[\\/?*[\]:]/g, '_');
    XLSX.utils.book_append_sheet(wb, ws, safeSheetTitle);
    const stamp = new Date().toISOString().slice(0, 10);
    XLSX.writeFile(wb, `DigiQA_${safeSheetTitle}_${stamp}.xlsx`);
    showToast(`Data sheet "${activeSheet?.sheet_name}" berhasil diekspor.`);
  };

  const formatSyncTime = (iso) => {
    if (!iso) return 'Belum disinkronkan';
    try {
      return new Date(iso).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
      });
    } catch {
      return iso;
    }
  };

  const renderFormattedCell = (headerName, rawValue) => {
    let val = rawValue === undefined || rawValue === null || rawValue === '' ? '-' : String(rawValue);
    if (activeSheet?.sheet_category === 'ANEV_LAYANAN' && val !== '-' && headerName !== 'LAYANAN' && headerName !== 'ASPEK / INDIKATOR') {
      const cleaned = cleanAnevCellText(val);
      if (cleaned === '') {
        return <span className="text-slate-300 select-none">—</span>;
      }
      val = cleaned;
    }
    if (val === '-') {
      return <span className="text-slate-300 select-none">—</span>;
    }
    if (val.toUpperCase() === 'QA EVALUATOR (TERPROTEKSI)') {
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-semibold">
          <Lock className="w-3 h-3" />
          {val}
        </span>
      );
    }

    const hUp = String(headerName || '').trim().toUpperCase();
    if (['NO', 'NO.', 'NOMOR', '#'].includes(hUp)) {
      return <span className="font-mono text-slate-400 text-[11px]">{val}</span>;
    }

    const cRole = colMeta[headerName]?.role || 'text';
    const upper = val.toUpperCase();

    if (cRole === 'over_count') {
      const cnt = Number(val.replace(',', '.'));
      if (!Number.isNaN(cnt)) {
        return cnt > 0 ? (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-50 border border-rose-200 text-rose-700 font-mono font-bold text-[11px]">
            <AlertTriangle className="w-3 h-3 shrink-0" />
            {val}
          </span>
        ) : (
          <span className="inline-flex px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-700 font-mono font-bold text-[11px]">
            0
          </span>
        );
      }
    }

    if (cRole === 'service') {
      const compactSvc = val.replace(/^CSO\s+DIGILIVE\s+CHAT\s*-\s*/i, 'DIGILIVE • ').replace(/^CSO\s+/i, '');
      return (
        <span className="inline-flex px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200/70 text-slate-700 text-[10.5px] font-semibold max-w-[195px] truncate" title={val}>
          {compactSvc}
        </span>
      );
    }

    if (cRole === 'tl' || hUp.includes('TRAINER')) {
      return <span className="text-slate-600 font-medium text-[11.5px]">{val}</span>;
    }

    if (cRole === 'aht' && val !== '-') {
      const sec = parseDurationSecondsJS(val);
      if (sec !== null && sec > ahtThresholdSec) {
        return (
          <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-rose-50 border border-rose-200 text-rose-700 font-mono font-bold text-[11px]">
            <AlertTriangle className="w-3 h-3 shrink-0" />
            {val}
          </span>
        );
      }
      return <span className="font-mono font-semibold text-slate-800">{val}</span>;
    }

    if (cRole === 'status' && val !== '-') {
      if (upper.includes('OVER') || upper.includes('MELEBIHI') || upper.includes('EXCEED') || upper.includes('TIDAK') || upper.includes('BELUM') || upper.includes('NEED')) {
        return (
          <span className="inline-flex px-2 py-0.5 rounded-md bg-rose-50 border border-rose-200 text-rose-700 font-bold text-[11px]">
            {val}
          </span>
        );
      }
      if (upper.includes('NORMAL') || upper.includes('SESUAI') || upper.includes('OK') || upper.includes('MEET') || upper.includes('PASS') || upper.includes('TERCAPAI') || upper.includes('SELESAI')) {
        return (
          <span className="inline-flex px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-700 font-bold text-[11px]">
            {val}
          </span>
        );
      }
    }

    if ((cRole === 'pct' || val.endsWith('%')) && val !== '-') {
      const num = Number(val.replace('%', '').replace(',', '.'));
      if (!Number.isNaN(num) && num >= 0 && num <= 200) {
        const clamped = Math.min(100, Math.max(0, num));
        const barColor = num >= 85 ? 'bg-emerald-500' : num >= 70 ? 'bg-amber-500' : 'bg-rose-500';
        return (
          <div className="flex items-center gap-2 min-w-[95px]">
            <div className="w-12 h-1.5 bg-slate-200 rounded-full overflow-hidden shrink-0">
              <div className={`h-full rounded-full ${barColor}`} style={{ width: `${clamped}%` }} />
            </div>
            <span className="font-mono font-bold text-slate-800 text-[11px]">{val}</span>
          </div>
        );
      }
    }

    if (cRole === 'agent') {
      return <span className="font-bold text-slate-900">{val}</span>;
    }

    return val;
  };

  const visibleHeaders = useMemo(() => {
    if (showAllCols || headers.length <= 14) {
      return headers;
    }
    return headers.filter((h) => {
      // In ringkas mode, hide empty daily calendar day columns (`Tgl 1..31`) unless they contain data
      if (/^Tgl \d{1,2}$/i.test(String(h).trim())) {
        return rawRows.some((r) => String(r[h] ?? '').trim() !== '');
      }
      // Hide redundant demographic noise columns in ringkas preview
      if (['JK', 'SITE', 'TIER AGEN'].includes(String(h).trim().toUpperCase())) {
        return false;
      }
      return true;
    });
  }, [headers, rawRows, showAllCols]);

  const hiddenColsCount = Math.max(0, headers.length - visibleHeaders.length);
  const hasExplicitNoCol = ['NO', 'NO.', 'NOMOR', '#'].includes(String(visibleHeaders[0] || '').trim().toUpperCase());
  const isActuallyTruncated =
    Number(processed.meta?.stored_rows || rawRows.length) < Number(processed.meta?.analyzed_rows || rawRows.length) ||
    Number(processed.meta?.analyzed_rows || 0) >= 6000;

  return (
    <div className="space-y-4 pb-20 lg:pb-6 animate-fade-in">
      {/* Top Executive Header */}
      <div className="corp-card p-4 sm:p-5 bg-white border border-slate-200 rounded-2xl shadow-xs">
        <div className="flex flex-col xl:flex-row xl:items-center justify-between gap-4">
          <div className="flex items-start gap-3 min-w-0 flex-1">
            <div className="w-11 h-11 rounded-2xl bg-[#0F2744] text-white flex items-center justify-center shrink-0 shadow-xs">
              <Clock className="w-5 h-5 text-blue-200" />
            </div>
            <div className="min-w-0">
              <div className="flex items-center gap-2 flex-wrap">
                <h1 className="text-lg sm:text-xl font-black text-slate-900 tracking-tight">
                  Over AHT &amp; Anev Layanan
                </h1>
                {payload?.is_configured ? (
                  <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                    <CheckCircle2 className="w-3 h-3" />
                    {payload.workbook_title || 'Workbook Terhubung'} ({sheets.length} Sheet)
                  </span>
                ) : (
                  <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10.5px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                    <AlertCircle className="w-3 h-3" />
                    Menunggu Koneksi SPV
                  </span>
                )}
              </div>
              <p className="text-xs text-slate-500 mt-0.5">
                {isSupervisor
                  ? 'Terhubung dengan 1 link workbook Google Spreadsheet. Setiap sheet otomatis dideteksi, dibersihkan, dan diolah ke tampilan monitoring.'
                  : 'Dashboard monitoring olahan Over AHT & Anev Layanan (mode baca-saja terproteksi).'}
              </p>
              {payload?.last_synced_at && (
                <p className="text-[11px] text-slate-400 mt-1 flex items-center gap-1.5 flex-wrap">
                  <span>
                    Sinkronisasi terakhir: <strong className="text-slate-600">{formatSyncTime(payload.last_synced_at)} WIB</strong> • Threshold Over AHT: <strong className="text-slate-600">&gt; {ahtThresholdMin} Menit</strong>
                  </span>
                  {Number(payload?.auto_sync_minutes ?? 0) > 0 ? (
                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 text-[10px] font-bold">
                      <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
                      Auto-Sync Tiap {payload.auto_sync_minutes} Menit
                    </span>
                  ) : (
                    <span className="inline-flex items-center px-2 py-0.5 rounded-full bg-slate-100 border border-slate-200 text-slate-500 text-[10px] font-semibold">
                      Mode Sync Manual
                    </span>
                  )}
                </p>
              )}
            </div>
          </div>

          <div className="flex items-center gap-2 flex-wrap xl:flex-nowrap shrink-0">
            {payload?.is_configured && filteredRows.length > 0 && (
              <button
                type="button"
                onClick={handleExportExcel}
                className="px-3 py-2 rounded-xl border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 font-bold text-xs inline-flex items-center gap-1.5 whitespace-nowrap shadow-2xs active:scale-95 transition cursor-pointer"
              >
                <Download className="w-3.5 h-3.5 shrink-0" />
                <span>Ekspor Sheet</span>
              </button>
            )}

            {/* Strict RBAC: ONLY Supervisor/Admin sees Sync & Setting buttons */}
            {isSupervisor && (
              <>
                {payload?.is_configured && (
                  <button
                    type="button"
                    disabled={syncing}
                    onClick={handleSyncNow}
                    className="px-3 py-2 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs inline-flex items-center gap-1.5 whitespace-nowrap shadow-2xs active:scale-95 transition cursor-pointer disabled:opacity-50"
                  >
                    <RefreshCw className={`w-3.5 h-3.5 shrink-0 ${syncing ? 'animate-spin' : ''}`} />
                    <span>{syncing ? 'Mengolah...' : 'Sinkronkan Sheet'}</span>
                  </button>
                )}

                <button
                  type="button"
                  onClick={openSupervisorSettings}
                  className="px-3.5 py-2 rounded-xl bg-[#0F2744] hover:bg-[#162E4D] text-white font-bold text-xs inline-flex items-center gap-1.5 whitespace-nowrap shadow-xs active:scale-95 transition cursor-pointer"
                >
                  <Settings className="w-3.5 h-3.5 shrink-0" />
                  <span>Setting Spreadsheet</span>
                </button>
              </>
            )}

            {!isSupervisor && (
              <span className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-slate-100 border border-slate-200 text-slate-600 text-[11px] font-semibold whitespace-nowrap">
                <Lock className="w-3.5 h-3.5 text-slate-500" />
                <span>Mode Lihat Data (Read-Only)</span>
              </span>
            )}
          </div>
        </div>

        {/* Focused Multi-Sheet Dashboard Cards & Shortcut Links (Default: Sheet 1 & Sheet 2) */}
        {payload?.is_configured && sheets.length > 0 && (
          <div className="mt-4 pt-3.5 border-t border-slate-100 space-y-2.5">
            <div className={`grid grid-cols-1 ${sheets.length >= 2 ? 'md:grid-cols-2' : ''} ${sheets.length > 4 ? 'xl:grid-cols-3' : ''} gap-3`}>
              {sheets.map((sh, idx) => {
                const catMeta = CATEGORY_META[sh.sheet_category] || CATEGORY_META.GENERAL;
                const Icon = catMeta.icon;
                const isActive = activeSheet?.sheet_slug === sh.sheet_slug;
                const skpi = sh.kpis || {};
                const summaryText =
                  sh.sheet_category === 'OVER_AHT'
                    ? `${skpi.unique_agents || sh.row_count || 0} CSO • ${skpi.over_aht_count || 0} Over AHT`
                    : sh.sheet_category === 'ANEV_LAYANAN'
                    ? `${skpi.unique_services || 0} Layanan Terpantau • ${sh.row_count || 0} Indikator`
                    : `${(sh.row_count || 0).toLocaleString('id-ID')} Baris Data`;

                return (
                  <div
                    key={sh.sheet_slug}
                    onClick={() => handleSelectSheet(sh.sheet_slug)}
                    className={`p-3 rounded-2xl border transition cursor-pointer flex items-center justify-between gap-3 ${
                      isActive
                        ? 'bg-[#0F2744]/[0.03] border-[#0F2744] ring-1 ring-[#0F2744]/20 shadow-2xs'
                        : 'bg-slate-50/70 border-slate-200 hover:bg-slate-100/70'
                    }`}
                  >
                    <div className="min-w-0 flex items-center gap-2.5">
                      <div
                        className={`w-9 h-9 rounded-xl flex items-center justify-center shrink-0 border ${
                          isActive
                            ? 'bg-[#0F2744] text-white border-[#0F2744]'
                            : 'bg-white text-slate-600 border-slate-200'
                        }`}
                      >
                        <Icon className="w-4 h-4" />
                      </div>
                      <div className="min-w-0">
                        <div className="flex items-center gap-1.5 flex-wrap">
                          <span className="px-1.5 py-0.5 rounded bg-slate-200/80 text-slate-700 text-[10px] font-black uppercase">
                            Sheet {(sh.sheet_index ?? idx) + 1}
                          </span>
                          <span className={`px-1.5 py-0.5 rounded border text-[9.5px] font-bold ${catMeta.badge}`}>
                            {catMeta.label}
                          </span>
                          {isActive && (
                            <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-[#0F2744] text-white text-[9.5px] font-bold">
                              <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" />
                              Aktif
                            </span>
                          )}
                        </div>
                        <h2 className="text-xs font-extrabold text-slate-900 truncate mt-0.5" title={sh.sheet_name}>
                          {sh.sheet_name}
                        </h2>
                        <span className="text-[11px] text-slate-500 block truncate">{summaryText}</span>
                      </div>
                    </div>

                    <div className="flex items-center gap-1.5 shrink-0" onClick={(e) => e.stopPropagation()}>
                      {sh.shortcut_url && (
                        <a
                          href={sh.shortcut_url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="px-2.5 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-blue-50 hover:border-blue-200 text-[#0F2744] font-bold text-[11px] inline-flex items-center gap-1 whitespace-nowrap transition shadow-2xs"
                          title={`Buka langsung ${sh.sheet_name} di Google Spreadsheet`}
                        >
                          <ExternalLink className="w-3.5 h-3.5 shrink-0 text-blue-600" />
                          <span>Shortcut Sheet</span>
                        </a>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        )}
      </div>

      {/* Sync Notice (Supervisor Only) */}
      {isSupervisor && payload?.sync_notice && (
        <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2.5">
          <AlertCircle className="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
          <div>
            <strong className="block">Catatan Sinkronisasi (Khusus SPV):</strong>
            <span>{payload.sync_notice}</span>
          </div>
        </div>
      )}

      {/* Main Content Body */}
      {loading ? (
        <div className="corp-card p-12 bg-white border border-slate-200 rounded-2xl text-center">
          <RefreshCw className="w-6 h-6 text-blue-600 animate-spin mx-auto mb-2" />
          <p className="text-xs font-semibold text-slate-600">Memuat &amp; mengolah sheet monitoring...</p>
        </div>
      ) : !payload?.is_configured ? (
        <div className="corp-card p-8 sm:p-12 bg-white border border-slate-200 rounded-2xl text-center">
          <div className="w-14 h-14 rounded-2xl bg-amber-50 border border-amber-200 text-amber-600 flex items-center justify-center mx-auto mb-3">
            <FileSpreadsheet className="w-7 h-7" />
          </div>
          <h2 className="text-base font-bold text-slate-900 mb-1.5">
            Workbook Google Spreadsheet Belum Dihubungkan
          </h2>
          {isSupervisor ? (
            <>
              <p className="text-xs text-slate-500 max-w-lg mx-auto mb-5 leading-relaxed">
                Cukup tempel <strong>1 link Google Spreadsheet</strong> di modal pengaturan. Sistem akan otomatis mendeteksi seluruh tab/sheet di dalamnya (seperti BADRAT Over AHT, Anev Layanan, Target vs Pencapaian, dll.) dan mengolahnya menjadi tampilan monitoring siap pakai.
              </p>
              <button
                type="button"
                onClick={openSupervisorSettings}
                className="px-5 py-2.5 rounded-xl bg-[#0F2744] hover:bg-slate-800 text-white font-bold text-xs inline-flex items-center gap-2 shadow-xs cursor-pointer transition"
              >
                <Link2 className="w-4 h-4" />
                <span>Hubungkan 1 Link Spreadsheet</span>
              </button>
            </>
          ) : (
            <p className="text-xs text-slate-500 max-w-md mx-auto leading-relaxed">
              Supervisor QA belum menghubungkan sumber link Google Spreadsheet. Silakan hubungi Supervisor QA apabila data monitoring perlu segera ditayangkan.
            </p>
          )}
        </div>
      ) : !activeSheet ? (
        <div className="corp-card p-10 bg-white border border-slate-200 rounded-2xl text-center text-xs text-slate-500">
          Tidak ada sheet aktif yang tersedia untuk ditampilkan pada peran Anda.
        </div>
      ) : (
        <>
          {/* Active Sheet Bar (Shown separately for ANEV cards; integrated into table card below otherwise) */}
          {(processed.anev_sections || []).length > 0 && (
            <div className="corp-card p-3.5 sm:p-4 bg-white border border-slate-200 rounded-2xl shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div className="flex items-center gap-2 flex-wrap">
                <span className="text-xs font-black text-[#0F2744]">{activeSheet.sheet_name}</span>
                <span className="text-[11px] text-slate-400">•</span>
                <span className="text-[11px] text-slate-600 font-semibold">
                  Total: <strong className="text-slate-900 font-mono">{(kpis.unique_services || processed.anev_sections.length)}</strong> Layanan Terpantau
                </span>
              </div>
              {activeSheet.shortcut_url && (
                <a
                  href={activeSheet.shortcut_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="px-3 py-1.5 rounded-xl bg-[#0F2744] hover:bg-[#162E4D] text-white font-bold text-[11px] inline-flex items-center gap-1.5 whitespace-nowrap shadow-2xs transition shrink-0"
                >
                  <ExternalLink className="w-3.5 h-3.5 shrink-0" />
                  <span>Buka Google Spreadsheet</span>
                </a>
              )}
            </div>
          )}

          {/* Structured Multi-Service Cards when sheet is ANEV LAYANAN */}
          {(processed.anev_sections || []).length > 0 && (
            <div className="corp-card p-4 sm:p-5 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-4">
              <div className="flex items-center justify-between flex-wrap gap-2 pb-3 border-b border-slate-100">
                <div className="flex items-center gap-2.5">
                  <div className="w-8 h-8 rounded-xl bg-blue-50 border border-blue-200/70 text-[#0F2744] flex items-center justify-center shrink-0">
                    <Layers className="w-4 h-4" />
                  </div>
                  <div>
                    <h2 className="text-xs sm:text-sm font-extrabold text-slate-900">
                      Evaluasi Mingguan &amp; Bulanan Per Layanan ({processed.anev_sections.length} Layanan)
                    </h2>
                    <p className="text-[11px] text-slate-500">
                      Ringkasan skor CA, FCR, dan kesimpulan Lapbul tiap layanan (Week 1–4).
                    </p>
                  </div>
                </div>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3.5">
                {processed.anev_sections.map((sec) => {
                  const parsed = getCleanAnevCardData(sec);

                  return (
                    <div
                      key={sec.service}
                      className="rounded-2xl border p-3.5 transition-all duration-150 bg-white border-slate-200/90 hover:border-slate-300 hover:shadow-xs flex flex-col justify-between gap-3"
                    >
                      {/* Service Card Header */}
                      <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 min-w-0">
                          <span
                            className={`w-2 h-2 rounded-full shrink-0 ${
                              parsed.hasAnyValue ? 'bg-emerald-500' : 'bg-slate-300'
                            }`}
                          />
                          <h3 className="text-xs font-black text-[#0F2744] truncate" title={sec.service}>
                            {sec.service}
                          </h3>
                        </div>
                        <span
                          className={`px-2 py-0.5 rounded-full border text-[10px] font-bold shrink-0 ${
                            parsed.hasAnyValue
                              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                              : 'bg-slate-50 text-slate-500 border-slate-200'
                          }`}
                        >
                          {parsed.hasAnyValue ? `${parsed.filledWeeksCount}/4 Week` : 'Belum Diisi'}
                        </span>
                      </div>

                      {/* Aligned Week 1-4 Score Grid (CA & FCR) */}
                      <div className="space-y-2">
                        <div className="p-2 rounded-xl bg-slate-50/90 border border-slate-200/70">
                          <div className="flex items-center justify-between text-[10px] font-bold text-slate-500 mb-1.5">
                            <span>RATA-RATA CA</span>
                            {parsed.caLapbul && (
                              <span className="text-blue-700 truncate max-w-[110px]" title={parsed.caLapbul}>
                                {parsed.caLapbul}
                              </span>
                            )}
                          </div>
                          <div className="grid grid-cols-4 gap-1">
                            {parsed.caWeeks.map((w) => (
                              <div
                                key={w.week}
                                title={w.detail || (w.score ? `${w.week}: ${w.score}` : `${w.week}: Belum diisi`)}
                                className={`px-1 py-1 rounded-lg text-center border ${
                                  w.score
                                    ? 'bg-white border-blue-200 text-[#0F2744]'
                                    : 'bg-white/60 border-slate-200/60 text-slate-400'
                                }`}
                              >
                                <span className="text-[9px] font-bold block leading-none">{w.week}</span>
                                <span className="text-[11px] font-mono font-extrabold block mt-0.5 truncate">
                                  {w.score || '—'}
                                </span>
                              </div>
                            ))}
                          </div>
                        </div>

                        <div className="p-2 rounded-xl bg-slate-50/90 border border-slate-200/70">
                          <div className="flex items-center justify-between text-[10px] font-bold text-slate-500 mb-1.5">
                            <span>RATA-RATA FCR</span>
                            {parsed.fcrLapbul && (
                              <span className="text-emerald-700 truncate max-w-[110px]" title={parsed.fcrLapbul}>
                                {parsed.fcrLapbul}
                              </span>
                            )}
                          </div>
                          <div className="grid grid-cols-4 gap-1">
                            {parsed.fcrWeeks.map((w) => (
                              <div
                                key={w.week}
                                title={w.detail || (w.score ? `${w.week}: ${w.score}` : `${w.week}: Belum diisi`)}
                                className={`px-1 py-1 rounded-lg text-center border ${
                                  w.score
                                    ? 'bg-white border-emerald-200 text-emerald-700'
                                    : 'bg-white/60 border-slate-200/60 text-slate-400'
                                }`}
                              >
                                <span className="text-[9px] font-bold block leading-none">{w.week}</span>
                                <span className="text-[11px] font-mono font-extrabold block mt-0.5 truncate">
                                  {w.score || '—'}
                                </span>
                              </div>
                            ))}
                          </div>
                        </div>
                      </div>

                      {/* Concise Findings / QA Notes Footer */}
                      <div className="pt-2 border-t border-slate-100 text-[10.5px]">
                        {parsed.latestAdvice || parsed.latestFinding ? (
                          <div className="space-y-1 text-slate-600">
                            {parsed.latestFinding && (
                              <p className="line-clamp-2 leading-snug" title={parsed.latestFinding}>
                                <strong className="text-slate-800">Temuan:</strong> {parsed.latestFinding}
                              </p>
                            )}
                            {parsed.latestAdvice && (
                              <p className="line-clamp-2 leading-snug text-blue-800" title={parsed.latestAdvice}>
                                <strong>Saran QA:</strong> {parsed.latestAdvice}
                              </p>
                            )}
                          </div>
                        ) : (
                          <span className="text-slate-400 italic block">
                            Menunggu pengisian evaluasi QA pada spreadsheet
                          </span>
                        )}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          )}

          {/* Cleaned & Focused Table View (Hidden on ANEV service cards sheet) */}
          {(processed.anev_sections || []).length === 0 && (
            <div className="corp-card bg-white border border-slate-200 rounded-2xl shadow-xs overflow-hidden">
              {/* Integrated Sheet Summary Header inside Table Card */}
              <div className="px-4 py-3 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                <div className="flex items-center gap-2 flex-wrap">
                  <span className="text-xs sm:text-sm font-black text-[#0F2744]">{activeSheet.sheet_name}</span>
                  <span className="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 text-[10.5px] font-bold">
                    {kpis.unique_agents > 0 ? `${kpis.unique_agents} CSO` : `${(kpis.total_rows || 0).toLocaleString('id-ID')} Baris`}
                  </span>
                  {(kpis.over_aht_count > 0 || activeSheet.sheet_category === 'OVER_AHT') && (
                    <span className={`px-2 py-0.5 rounded-md text-[10.5px] font-bold border ${
                      kpis.over_aht_count > 0
                        ? 'bg-rose-50 text-rose-700 border-rose-200'
                        : 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    }`}>
                      Over AHT (&gt;{ahtThresholdMin}m): {kpis.over_aht_count || 0}
                    </span>
                  )}
                  {kpis.avg_aht_formatted && (
                    <span className="px-2 py-0.5 rounded-md bg-blue-50 text-blue-800 border border-blue-200 text-[10.5px] font-bold">
                      Avg AHT: {kpis.avg_aht_formatted}
                    </span>
                  )}
                  {kpis.avg_achievement_pct !== null && kpis.avg_achievement_pct !== undefined && (
                    <span className="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10.5px] font-bold">
                      Pencapaian: {kpis.avg_achievement_pct}%
                    </span>
                  )}
                </div>

                {activeSheet.shortcut_url && (
                  <a
                    href={activeSheet.shortcut_url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="px-3 py-1.5 rounded-xl bg-[#0F2744] hover:bg-[#162E4D] text-white font-bold text-[11px] inline-flex items-center gap-1.5 whitespace-nowrap shadow-2xs transition shrink-0 self-start sm:self-auto"
                  >
                    <ExternalLink className="w-3.5 h-3.5 shrink-0" />
                    <span>Buka Google Spreadsheet</span>
                  </a>
                )}
              </div>

              {isActuallyTruncated && (
                <div className="px-4 py-2 bg-amber-50 border-b border-amber-200 text-[11px] text-amber-800 flex items-center justify-between gap-2 flex-wrap">
                  <span>
                    Menampilkan <strong>{(activeSheet?.stored_row_count || rawRows.length).toLocaleString('id-ID')}</strong> baris data terbaru pada tabel interaktif dari total <strong>{(processed.meta?.analyzed_rows || activeSheet?.row_count || rawRows.length).toLocaleString('id-ID')}</strong> baris terisi.
                  </span>
                  <span className="font-semibold">Analitik &amp; KPI tetap dihitung dari dataset terolah.</span>
                </div>
              )}
              <div className="px-4 py-3 border-b border-slate-200 bg-slate-50/60 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
                <div className="flex items-center gap-2 flex-wrap flex-1">
                  <div className="relative w-full sm:w-64">
                    <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                      type="text"
                      value={search}
                      onChange={(e) => {
                        setSearch(e.target.value);
                        setPage(1);
                      }}
                      placeholder="Cari CSO, layanan, kendala, atau nilai..."
                      className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-xl text-xs focus:outline-none focus:ring-1 focus:ring-blue-600"
                    />
                  </div>

                  {serviceOptions.length > 0 && (
                    <div className="w-44">
                      <CustomSelect
                        value={serviceFilter}
                        onChange={(e) => {
                          setServiceFilter(e.target.value);
                          setPage(1);
                        }}
                        options={serviceOptions}
                      />
                    </div>
                  )}

                  {tlOptions.length > 0 && (
                    <div className="w-44">
                      <CustomSelect
                        value={tlFilter}
                        onChange={(e) => {
                          setTlFilter(e.target.value);
                          setPage(1);
                        }}
                        options={tlOptions}
                      />
                    </div>
                  )}

                  {statusOptions.length > 0 && (
                    <div className="w-40">
                      <CustomSelect
                        value={statusFilter}
                        onChange={(e) => {
                          setStatusFilter(e.target.value);
                          setPage(1);
                        }}
                        options={statusOptions}
                      />
                    </div>
                  )}

                  {(ahtCol || statusCol || overCountCol) && (
                    <button
                      type="button"
                      onClick={() => {
                        setOnlyOverAht((v) => !v);
                        setPage(1);
                      }}
                      className={`px-3 py-1.5 rounded-xl border text-[11px] font-bold cursor-pointer transition ${
                        onlyOverAht
                          ? 'bg-rose-600 text-white border-rose-600'
                          : 'bg-white text-rose-700 border-rose-200 hover:bg-rose-50'
                      }`}
                    >
                      Hanya Over AHT (&gt;{ahtThresholdMin}m)
                    </button>
                  )}

                  {(search || serviceFilter !== 'all' || tlFilter !== 'all' || statusFilter !== 'all' || onlyOverAht) && (
                    <button
                      type="button"
                      onClick={() => {
                        setSearch('');
                        setServiceFilter('all');
                        setTlFilter('all');
                        setStatusFilter('all');
                        setOnlyOverAht(false);
                        setPage(1);
                      }}
                      className="px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 text-[11px] font-semibold flex items-center gap-1 cursor-pointer"
                    >
                      <RotateCcw className="w-3 h-3" />
                      <span>Reset</span>
                    </button>
                  )}
                </div>

                <div className="flex items-center gap-2 text-xs text-slate-600 shrink-0">
                  {hiddenColsCount > 0 || showAllCols ? (
                    <button
                      type="button"
                      onClick={() => setShowAllCols((v) => !v)}
                      className="px-2.5 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-100 text-[11px] font-bold text-slate-700 cursor-pointer transition whitespace-nowrap"
                    >
                      {showAllCols ? 'Mode Ringkas' : `Kolom Tanggal (${headers.length})`}
                    </button>
                  ) : null}
                  <span className="whitespace-nowrap">Tampil: <strong>{filteredRows.length}</strong> / {rawRows.length}</span>
                  <div className="w-28">
                    <CustomSelect
                      value={String(perPage)}
                      onChange={(e) => {
                        setPerPage(Number(e.target.value));
                        setPage(1);
                      }}
                      options={[
                        { value: '15', label: '15 / hal' },
                        { value: '25', label: '25 / hal' },
                        { value: '50', label: '50 / hal' },
                        { value: '100', label: '100 / hal' },
                      ]}
                    />
                  </div>
                </div>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr className="corp-table-header">
                      {!hasExplicitNoCol && (
                        <th className="py-2.5 px-2.5 w-12 text-center">No</th>
                      )}
                      {visibleHeaders.map((h) => {
                        const shortLbl = formatDisplayHeader(h);
                        const isNo = ['NO', 'NO.', 'NOMOR', '#'].includes(String(h || '').trim().toUpperCase());
                        return (
                          <th
                            key={h}
                            onClick={() => handleSort(h)}
                            title={h}
                            className={`py-2.5 px-2.5 whitespace-nowrap cursor-pointer hover:bg-slate-100/80 select-none transition ${
                              isNo ? 'w-12 text-center' : ''
                            }`}
                          >
                            <div className={`inline-flex items-center gap-1 ${isNo ? 'justify-center' : ''}`}>
                              <span>{shortLbl}</span>
                              {sortCol === h ? (
                                sortDir === 'asc' ? <ArrowUp className="w-3 h-3 text-[#0F2744]" /> : <ArrowDown className="w-3 h-3 text-[#0F2744]" />
                              ) : (
                                <ArrowUpDown className="w-3 h-3 text-slate-300" />
                              )}
                            </div>
                          </th>
                        );
                      })}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {paginatedRows.length === 0 ? (
                      <tr>
                        <td colSpan={Math.max(2, visibleHeaders.length + (hasExplicitNoCol ? 0 : 1))} className="py-10 text-center text-slate-400">
                          Tidak ada baris data yang cocok dengan filter pencarian.
                        </td>
                      </tr>
                    ) : (
                      paginatedRows.map((row, idx) => {
                        const rowNum = (safePage - 1) * perPage + idx + 1;
                        return (
                          <tr key={idx} className="hover:bg-slate-50/90 transition-colors even:bg-slate-50/30">
                            {!hasExplicitNoCol && (
                              <td className="py-2 px-2.5 text-center font-mono text-slate-400 text-[11px]">{rowNum}</td>
                            )}
                            {visibleHeaders.map((h) => {
                              const hUp = String(h || '').trim().toUpperCase();
                              const isCenter = ['NO', 'NO.', 'NOMOR', '#'].includes(hUp) || hUp === 'TEMUAN OVER AHT' || hUp.startsWith('REALISASI') || hUp.startsWith('SISA KUOTA');
                              return (
                                <td
                                  key={h}
                                  className={`py-2 px-2.5 text-slate-800 whitespace-nowrap max-w-[260px] truncate ${isCenter ? 'text-center' : ''}`}
                                  title={String(row[h] ?? '')}
                                >
                                  {renderFormattedCell(h, row[h])}
                                </td>
                              );
                            })}
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>

              {totalPages > 1 && (
                <div className="p-3 border-t border-slate-200 bg-slate-50/60 flex items-center justify-between text-xs">
                  <span className="text-slate-500">
                    Halaman <strong>{safePage}</strong> dari <strong>{totalPages}</strong>
                  </span>
                  <div className="flex items-center gap-1">
                    <button
                      type="button"
                      disabled={safePage <= 1}
                      onClick={() => setPage(1)}
                      className="p-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
                    >
                      <ChevronsLeft className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      disabled={safePage <= 1}
                      onClick={() => setPage((p) => Math.max(1, p - 1))}
                      className="p-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
                    >
                      <ChevronLeft className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      disabled={safePage >= totalPages}
                      onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                      className="p-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
                    >
                      <ChevronRight className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      disabled={safePage >= totalPages}
                      onClick={() => setPage(totalPages)}
                      className="p-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
                    >
                      <ChevronsRight className="w-3.5 h-3.5" />
                    </button>
                  </div>
                </div>
              )}
            </div>
          )}
        </>
      )}

      {/* Supervisor-Only 1-Link Workbook Modal (Matches DigiQA Enterprise Light Modal Theme) */}
      {isSupervisor && showSettingsModal && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
          <div className="bg-white rounded-t-3xl sm:rounded-3xl shadow-2xl border border-slate-200 w-full max-w-4xl max-h-[94dvh] sm:max-h-[92vh] flex flex-col overflow-hidden animate-in fade-in zoom-in-95 duration-150">
            {/* Modal Header */}
            <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3 shrink-0 bg-white">
              <div className="flex items-center gap-3 min-w-0">
                <div className="w-10 h-10 rounded-2xl bg-blue-50 border border-blue-200/80 text-[#0F2744] flex items-center justify-center shrink-0 shadow-2xs">
                  <Link2 className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <h2 className="text-sm sm:text-base font-extrabold text-slate-900 truncate">
                    Setting Koneksi 1 Link Google Spreadsheet
                  </h2>
                  <p className="text-xs text-slate-500">
                    Deteksi seluruh tab/sheet otomatis dari 1 workbook • Khusus Supervisor/Admin
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setShowSettingsModal(false)}
                className="p-2 rounded-xl text-slate-500 hover:text-slate-800 hover:bg-slate-100 transition cursor-pointer shrink-0"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            {loadingSettings ? (
              <div className="p-12 text-center bg-white">
                <RefreshCw className="w-6 h-6 text-[#0F2744] animate-spin mx-auto mb-2" />
                <span className="text-xs font-semibold text-slate-600">Memuat konfigurasi workbook...</span>
              </div>
            ) : (
              <form onSubmit={handleSaveSettings} className="flex-1 min-h-0 flex flex-col bg-white">
                <div className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-4 text-xs">
                  {/* 1 Single Link Input */}
                  <div>
                    <label className="font-bold text-slate-800 mb-1.5 flex items-center justify-between gap-2 flex-wrap">
                      <span>Link API / URL Workbook Google Spreadsheet (1 Link Untuk Semua Sheet)</span>
                      {wbForm.workbook_title && (
                        <span className="badge-navy">
                          {wbForm.workbook_title}
                        </span>
                      )}
                    </label>
                    <div className="flex flex-col sm:flex-row gap-2">
                      <input
                        type="text"
                        value={wbForm.spreadsheet_url}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, spreadsheet_url: e.target.value }))}
                        placeholder="https://docs.google.com/spreadsheets/d/1N4P9HR2-Dk9NCzFM_tPmjjDCTFWWiLMJmM_ZqdwB2m0/edit?gid=..."
                        className="flex-1 px-3.5 py-2.5 rounded-xl border border-slate-300 bg-white text-slate-900 font-mono text-[11.5px] focus:outline-none focus:ring-1 focus:ring-[#0F2744] focus:border-[#0F2744]"
                      />
                      <button
                        type="button"
                        disabled={detectingSheets}
                        onClick={handleDetectSheets}
                        className="btn-primary py-2.5 px-4 whitespace-nowrap shrink-0 cursor-pointer disabled:opacity-50"
                      >
                        <Sparkles className={`w-3.5 h-3.5 ${detectingSheets ? 'animate-spin' : ''}`} />
                        <span>{detectingSheets ? 'Mendeteksi...' : 'Deteksi Semua Sheet'}</span>
                      </button>
                    </div>
                    <p className="text-[11px] text-slate-500 mt-1.5">
                      Sistem otomatis menarik workbook penuh dan mendeteksi setiap sheet (Over AHT, Anev Layanan, Target vs Pencapaian, dll.) dari 1 link ini.
                    </p>
                  </div>

                  {/* Workbook Parameters */}
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3.5 rounded-2xl bg-slate-50/80 border border-slate-200/80">
                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Metode Akses</label>
                      <CustomSelect
                        value={wbForm.auth_mode}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, auth_mode: e.target.value }))}
                        options={[
                          { value: 'public_link', label: 'Share Link Google Sheet (XLSX Otomatis)' },
                          { value: 'api_key', label: 'Google Sheets API v4 + API Key' },
                          { value: 'service_account', label: 'Private Sheet (Service Account JSON)' },
                          { value: 'apps_script_json', label: 'Google Apps Script Multi-Sheet JSON' },
                        ]}
                      />
                    </div>

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Threshold Over AHT (Menit)</label>
                      <input
                        type="number"
                        min="1"
                        max="120"
                        value={wbForm.aht_threshold_minutes}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, aht_threshold_minutes: e.target.value }))}
                        className="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white font-mono font-semibold text-slate-800 focus:outline-none focus:ring-1 focus:ring-[#0F2744]"
                      />
                    </div>

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Auto-Refresh Data Server</label>
                      <CustomSelect
                        value={String(wbForm.auto_sync_minutes)}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, auto_sync_minutes: Number(e.target.value) }))}
                        options={[
                          { value: '1', label: 'Setiap 1 Menit' },
                          { value: '5', label: 'Setiap 5 Menit (Disarankan)' },
                          { value: '15', label: 'Setiap 15 Menit' },
                          { value: '60', label: 'Setiap 1 Jam' },
                          { value: '0', label: 'Manual (Klik Sinkronkan)' },
                        ]}
                      />
                    </div>
                  </div>

                  {/* Optional Auth Credentials */}
                  {wbForm.auth_mode === 'api_key' && (
                    <div className="p-3.5 rounded-2xl bg-slate-50 border border-slate-200">
                      <label className="font-bold text-slate-700 mb-1 flex items-center gap-1.5">
                        <Key className="w-3.5 h-3.5 text-amber-600" />
                        <span>Google Sheets API Key {wbForm.has_api_key && '(Sudah tersimpan terenkripsi)'}</span>
                      </label>
                      <input
                        type="password"
                        value={wbForm.api_key}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, api_key: e.target.value }))}
                        placeholder={wbForm.has_api_key ? 'Biarkan kosong untuk tetap pakai API Key tersimpan' : 'AIza...'}
                        className="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white font-mono"
                      />
                    </div>
                  )}

                  {wbForm.auth_mode === 'service_account' && (
                    <div className="p-3.5 rounded-2xl bg-slate-50 border border-slate-200">
                      <label className="block font-bold text-slate-700 mb-1">
                        Service Account JSON {wbForm.has_service_account && '(Sudah tersimpan terenkripsi)'}
                      </label>
                      <textarea
                        rows={3}
                        value={wbForm.service_account_json}
                        onChange={(e) => setWbForm((prev) => ({ ...prev, service_account_json: e.target.value }))}
                        placeholder="Tempel JSON Service Account (atau biarkan kosong bila memakai Service Account Google Backup yang aktif)"
                        className="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white font-mono text-[11px]"
                      />
                    </div>
                  )}

                  {/* Detected Sheets List & Visibility / Shortcut Link / Blind Audit Controls */}
                  {detectedSheets.length > 0 && (
                    <div className="border border-slate-200 rounded-2xl overflow-hidden bg-white shadow-2xs">
                      <div className="px-4 py-3 bg-slate-50/90 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                          <strong className="text-slate-900 block text-xs">
                            {detectedSheets.length} Sheet Terdeteksi di Workbook
                          </strong>
                          <span className="text-[11px] text-slate-500">
                            Default Dashboard hanya menampilkan <strong>Sheet 1 &amp; Sheet 2</strong> agar ringkas. SPV dapat mengubah visibilitas atau menautkan <strong>Link Shortcut</strong> per sheet.
                          </span>
                        </div>
                        <button
                          type="button"
                          onClick={() =>
                            setDetectedSheets((prev) =>
                              prev.map((it, idx) => ({
                                ...it,
                                is_visible: idx < 2,
                                is_qa_restricted: idx < 2 ? false : it.is_qa_restricted,
                              }))
                            )
                          }
                          className="px-3 py-1.5 rounded-xl border border-blue-200 bg-blue-50 hover:bg-blue-100 text-[#0F2744] font-bold text-[11px] whitespace-nowrap cursor-pointer transition shrink-0"
                        >
                          Fokus Sheet 1 &amp; 2 Saja
                        </button>
                      </div>
                      <div className="max-h-64 overflow-y-auto">
                        <table className="w-full text-left text-[11.5px] border-collapse">
                          <thead>
                            <tr className="corp-table-header">
                              <th className="py-2.5 px-3.5">Nama Sheet</th>
                              <th className="py-2.5 px-2.5">Kategori</th>
                              <th className="py-2.5 px-2.5">Link Shortcut Spreadsheet</th>
                              <th className="py-2.5 px-2.5 text-center">Tampilkan</th>
                              <th className="py-2.5 px-2.5 text-center">Akses Tab</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-100">
                            {detectedSheets.map((sh, sIdx) => {
                              const catInfo = CATEGORY_META[sh.sheet_category] || CATEGORY_META.GENERAL;
                              return (
                                <tr key={sh.sheet_slug} className="hover:bg-slate-50/70 transition-colors">
                                  <td className="py-2 px-3.5">
                                    <div className="font-bold text-slate-900">
                                      <span className="text-[10px] font-mono text-slate-400 mr-1">#{sIdx + 1}</span>
                                      {sh.sheet_name}
                                    </div>
                                    <span className="text-[10px] font-mono text-slate-400">
                                      {sh.row_count} × {sh.col_count} • Header row {sh.header_row || 0}
                                    </span>
                                  </td>
                                  <td className="py-2 px-2.5">
                                    <span className={`px-2 py-0.5 rounded-md border text-[10px] font-bold whitespace-nowrap ${catInfo.badge}`}>
                                      {catInfo.label}
                                    </span>
                                  </td>
                                  <td className="py-2 px-2.5 min-w-[210px]">
                                    <div className="flex items-center gap-1">
                                      <input
                                        type="text"
                                        value={sh.shortcut_url || ''}
                                        onChange={(e) => {
                                          const val = e.target.value;
                                          setDetectedSheets((prev) => prev.map((it, i) => (i === sIdx ? { ...it, shortcut_url: val } : it)));
                                        }}
                                        placeholder="Otomatis dari workbook link..."
                                        className="w-full px-2 py-1 rounded-lg border border-slate-300 bg-white font-mono text-[10.5px] text-slate-700 focus:outline-none focus:ring-1 focus:ring-[#0F2744]"
                                      />
                                      {sh.shortcut_url && (
                                        <a
                                          href={sh.shortcut_url}
                                          target="_blank"
                                          rel="noopener noreferrer"
                                          className="p-1.5 rounded-lg border border-slate-200 bg-slate-50 hover:bg-blue-50 text-[#0F2744] shrink-0"
                                          title="Tes buka link shortcut"
                                        >
                                          <ExternalLink className="w-3 h-3" />
                                        </a>
                                      )}
                                    </div>
                                  </td>
                                  <td className="py-2 px-2.5 text-center">
                                    <button
                                      type="button"
                                      onClick={() =>
                                        setDetectedSheets((prev) => prev.map((it, i) => (i === sIdx ? { ...it, is_visible: !it.is_visible } : it)))
                                      }
                                      className={`px-2.5 py-1 rounded-lg border text-[10.5px] font-bold inline-flex items-center gap-1 cursor-pointer transition ${
                                        sh.is_visible
                                          ? 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100'
                                          : 'bg-slate-100 text-slate-500 border-slate-200 hover:bg-slate-200/70'
                                      }`}
                                    >
                                      {sh.is_visible ? <Eye className="w-3 h-3" /> : <EyeOff className="w-3 h-3" />}
                                      <span>{sh.is_visible ? 'Tampil' : 'Sembunyi'}</span>
                                    </button>
                                  </td>
                                  <td className="py-2 px-2.5 text-center">
                                    <button
                                      type="button"
                                      onClick={() =>
                                        setDetectedSheets((prev) => prev.map((it, i) => (i === sIdx ? { ...it, is_qa_restricted: !it.is_qa_restricted } : it)))
                                      }
                                      className={`px-2.5 py-1 rounded-lg border text-[10.5px] font-bold inline-flex items-center gap-1 cursor-pointer transition ${
                                        sh.is_qa_restricted
                                          ? 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100'
                                          : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100'
                                      }`}
                                      title="Privat QA = tab ini disembunyikan dari TL, Trainer & Agent; Publik = tampil ke semua role"
                                    >
                                      {sh.is_qa_restricted ? <Lock className="w-3 h-3 text-amber-700" /> : <Users className="w-3 h-3 text-slate-400" />}
                                      <span>{sh.is_qa_restricted ? 'Privat QA' : 'Publik'}</span>
                                    </button>
                                  </td>
                                </tr>
                              );
                            })}
                          </tbody>
                        </table>
                      </div>
                    </div>
                  )}
                </div>

                {/* Modal Footer */}
                <div className="px-4 sm:px-5 py-3.5 bg-slate-50/90 border-t border-slate-200 flex items-center justify-between gap-2.5 flex-wrap shrink-0">
                  <div>
                    {wbForm.configured && (
                      <button
                        type="button"
                        onClick={handleDisconnect}
                        className="px-3.5 py-2 rounded-xl border border-rose-200 bg-white hover:bg-rose-50 text-rose-700 font-bold text-xs inline-flex items-center gap-1.5 transition cursor-pointer shadow-2xs"
                      >
                        <Unlink className="w-3.5 h-3.5" />
                        <span>Putuskan Workbook</span>
                      </button>
                    )}
                  </div>

                  <div className="flex items-center gap-2 ml-auto">
                    <button
                      type="button"
                      onClick={() => setShowSettingsModal(false)}
                      className="btn-secondary py-2 px-4 cursor-pointer"
                    >
                      Batal
                    </button>
                    <button
                      type="submit"
                      disabled={savingSettings}
                      className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs inline-flex items-center gap-1.5 shadow-xs active:scale-95 transition cursor-pointer disabled:opacity-50"
                    >
                      {savingSettings ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <ShieldCheck className="w-3.5 h-3.5" />}
                      <span>{savingSettings ? 'Menyimpan & Mengolah...' : 'Simpan & Sinkronkan Semua Sheet'}</span>
                    </button>
                  </div>
                </div>
              </form>
            )}
          </div>
        </div>,
        document.body
      )}
    </div>
  );
};

export default OverAhtAnev;
