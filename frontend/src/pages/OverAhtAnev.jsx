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
  Play,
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
  Sparkles
} from 'lucide-react';
import {
  ResponsiveContainer,
  BarChart,
  Bar,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip
} from 'recharts';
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
  const [viewMode, setViewMode] = useState('combined'); // 'combined' | 'analytics' | 'table'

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
  const tabsScrollRef = useRef(null);
  const selectedSlugRef = useRef('');

  useEffect(() => {
    selectedSlugRef.current = selectedSlug;
  }, [selectedSlug]);

  const scrollSheetTabs = (direction) => {
    if (!tabsScrollRef.current) return;
    const offset = direction === 'left' ? -240 : 240;
    tabsScrollRef.current.scrollBy({ left: offset, behavior: 'smooth' });
  };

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
    const val = rawValue === undefined || rawValue === null || rawValue === '' ? '-' : String(rawValue);
    if (val.toUpperCase() === 'QA EVALUATOR (TERPROTEKSI)') {
      return (
        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-semibold">
          <Lock className="w-3 h-3" />
          {val}
        </span>
      );
    }

    const cRole = colMeta[headerName]?.role || 'text';
    const upper = val.toUpperCase();

    if (cRole === 'over_count' && val !== '-') {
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

  const hasAnalyticsPanels =
    (processed.anev_sections || []).length > 0 ||
    (processed.by_service || []).length > 0 ||
    (processed.top_agents || []).length > 0 ||
    (processed.top_issues || []).length > 0 ||
    (processed.by_tl || []).length > 0;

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

        {/* Detected Multi-Sheet Switcher Bar */}
        {payload?.is_configured && sheets.length > 0 && (
          <div className="mt-4 pt-3 border-t border-slate-100 flex flex-col md:flex-row md:items-center justify-between gap-2.5">
            <div className="flex items-center gap-1 min-w-0 flex-1">
              <button
                type="button"
                onClick={() => scrollSheetTabs('left')}
                title="Geser tab ke kiri"
                className="p-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-500 hover:text-slate-800 shrink-0 cursor-pointer transition"
              >
                <ChevronLeft className="w-3.5 h-3.5" />
              </button>

              <div
                ref={tabsScrollRef}
                className="flex items-center gap-1.5 overflow-x-auto no-scrollbar flex-1 min-w-0 py-0.5 scroll-smooth"
              >
                {sheets.map((sh) => {
                  const catMeta = CATEGORY_META[sh.sheet_category] || CATEGORY_META.GENERAL;
                  const Icon = catMeta.icon;
                  const isActive = activeSheet?.sheet_slug === sh.sheet_slug;
                  return (
                    <button
                      key={sh.sheet_slug}
                      type="button"
                      onClick={() => handleSelectSheet(sh.sheet_slug)}
                      className={`shrink-0 px-2.5 py-1.5 rounded-xl text-[11.5px] font-bold flex items-center gap-1.5 transition cursor-pointer border ${
                        isActive
                          ? 'bg-[#0F2744] text-white border-[#0F2744] shadow-xs'
                          : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                      }`}
                    >
                      <Icon className={`w-3.5 h-3.5 shrink-0 ${isActive ? 'text-blue-200' : 'text-slate-500'}`} />
                      <span className="whitespace-nowrap">{sh.sheet_name}</span>
                      <span className={`px-1.5 py-0.5 rounded text-[10px] font-mono ${isActive ? 'bg-white/20 text-white' : 'bg-slate-200/80 text-slate-700'}`}>
                        {sh.row_count}
                      </span>
                    </button>
                  );
                })}
              </div>

              <button
                type="button"
                onClick={() => scrollSheetTabs('right')}
                title="Geser tab ke kanan"
                className="p-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-500 hover:text-slate-800 shrink-0 cursor-pointer transition"
              >
                <ChevronRight className="w-3.5 h-3.5" />
              </button>
            </div>

            {hasAnalyticsPanels && (
              <div className="md:pl-3 md:border-l md:border-slate-200 shrink-0 self-start md:self-auto">
                <div className="inline-flex items-center bg-slate-100 p-1 rounded-xl border border-slate-200/60">
                  {[
                    { id: 'combined', label: 'Semua (Olahan)' },
                    { id: 'analytics', label: 'Analitik' },
                    { id: 'table', label: 'Tabel Bersih' },
                  ].map((vm) => (
                    <button
                      key={vm.id}
                      type="button"
                      onClick={() => setViewMode(vm.id)}
                      className={`px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer whitespace-nowrap ${
                        viewMode === vm.id
                          ? 'bg-white text-[#0F2744] shadow-2xs'
                          : 'text-slate-600 hover:text-slate-900'
                      }`}
                    >
                      {vm.label}
                    </button>
                  ))}
                </div>
              </div>
            )}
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
          {/* 4 Smart Processed KPI Cards */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Total Data Sheet</span>
              <span className="text-xl font-black text-slate-900 font-mono">{(kpis.total_rows || 0).toLocaleString('id-ID')}</span>
              <span className="text-[11px] text-slate-500 block mt-0.5 truncate">
                Sheet: {activeSheet.sheet_name} ({kpis.total_columns || headers.length} Kolom)
              </span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">
                {kpis.avg_aht_formatted ? 'Rata-Rata & Max AHT' : (kpis.avg_achievement_pct !== null && kpis.avg_achievement_pct !== undefined ? 'Rata-Rata Pencapaian' : 'Entitas Terdata')}
              </span>
              <span className="text-xl font-black text-blue-700 font-mono">
                {kpis.avg_aht_formatted || (kpis.avg_achievement_pct !== null && kpis.avg_achievement_pct !== undefined ? `${kpis.avg_achievement_pct}%` : (kpis.unique_agents || kpis.unique_services || 0))}
              </span>
              <span className="text-[11px] text-slate-500 block mt-0.5 truncate">
                {kpis.max_aht_formatted
                  ? `Tertinggi: ${kpis.max_aht_formatted}`
                  : (kpis.total_target > 0 ? `Target: ${kpis.total_target} • Aktual: ${kpis.total_actual}` : 'Tersinkron otomatis')}
              </span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Temuan Over AHT (&gt;{ahtThresholdMin}m)</span>
              <span className="text-xl font-black text-rose-700 font-mono">{(kpis.over_aht_count || 0).toLocaleString('id-ID')}</span>
              <span className="text-[11px] text-emerald-700 block mt-0.5">
                Normal / Sesuai: {(kpis.within_aht_count || 0).toLocaleString('id-ID')}
                {kpis.over_aht_pct !== null && kpis.over_aht_pct !== undefined ? ` (${kpis.over_aht_pct}% Over)` : ''}
              </span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Cakupan CSO &amp; Layanan</span>
              <span className="text-xl font-black text-slate-900 font-mono">
                {kpis.unique_agents > 0 ? `${kpis.unique_agents} CSO` : `${kpis.unique_services || 0} Layanan`}
              </span>
              <span className="text-[11px] text-slate-500 block mt-0.5 truncate">
                {kpis.unique_services || 0} Layanan • {kpis.unique_issues || 0} Kategori/Kendala
              </span>
            </div>
          </div>

          {/* Processed Executive Analytics Panels */}
          {(viewMode === 'combined' || viewMode === 'analytics') && hasAnalyticsPanels && (
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-4">
              {/* Service Breakdown Chart */}
              {(processed.by_service || []).length > 0 && (
                <div className={`corp-card p-4 bg-white border border-slate-200 rounded-2xl shadow-xs ${(processed.top_agents || []).length > 0 ? 'lg:col-span-7' : 'lg:col-span-12'}`}>
                  <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-3">
                    <div>
                      <h2 className="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                        <BarChart3 className="w-4 h-4 text-blue-600" />
                        <span>Analisa Per {colDetected.service || 'Layanan'} (Klik untuk Filter)</span>
                      </h2>
                      <p className="text-[11px] text-slate-500">
                        Volume kasus, temuan Over AHT, serta rata-rata AHT per saluran layanan.
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center gap-1.5 flex-wrap mb-3">
                    {processed.by_service.slice(0, 8).map((sb) => (
                      <button
                        key={sb.name}
                        type="button"
                        onClick={() => {
                          setServiceFilter((prev) => (prev === sb.name ? 'all' : sb.name));
                          setPage(1);
                        }}
                        className={`px-2.5 py-1 rounded-lg text-[10.5px] font-bold border transition cursor-pointer ${
                          serviceFilter === sb.name
                            ? 'bg-blue-600 text-white border-blue-600'
                            : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                        }`}
                      >
                        {sb.name}: {sb.count}
                        {sb.avg_aht_formatted ? ` (${sb.avg_aht_formatted})` : ''}
                      </button>
                    ))}
                  </div>

                  <div className="h-52 w-full">
                    <ResponsiveContainer width="100%" height="100%">
                      <BarChart data={processed.by_service} margin={{ top: 5, right: 10, left: -15, bottom: 5 }}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#E2E8F0" />
                        <XAxis dataKey="name" tick={{ fontSize: 10, fill: '#475569' }} />
                        <YAxis tick={{ fontSize: 10, fill: '#475569' }} />
                        <Tooltip
                          contentStyle={{ fontSize: '11px', borderRadius: '10px', borderColor: '#CBD5E1' }}
                          formatter={(val, name) => [val, name === 'over_count' ? 'Over AHT' : 'Total Kasus']}
                        />
                        <Bar dataKey="count" name="Total Kasus" fill="#1D4ED8" radius={[5, 5, 0, 0]} maxBarSize={36} />
                        <Bar dataKey="over_count" name="Over AHT" fill="#E11D48" radius={[5, 5, 0, 0]} maxBarSize={36} />
                      </BarChart>
                    </ResponsiveContainer>
                  </div>
                </div>
              )}

              {/* Top Agents Leaderboard OR Top Issues */}
              {((processed.top_agents || []).length > 0 || (processed.top_issues || []).length > 0) && (
                <div className={`corp-card p-4 bg-white border border-slate-200 rounded-2xl shadow-xs ${(processed.by_service || []).length > 0 ? 'lg:col-span-5' : 'lg:col-span-12'} space-y-4`}>
                  {(processed.top_agents || []).length > 0 && (
                    <div>
                      <h2 className="text-xs font-bold text-slate-900 flex items-center gap-1.5 mb-2">
                        <Users className="w-4 h-4 text-rose-600" />
                        <span>Top CSO / Agen Perlu Monitoring (Klik untuk Filter)</span>
                      </h2>
                      <div className="space-y-1.5 max-h-56 overflow-y-auto pr-1">
                        {processed.top_agents.slice(0, 8).map((ag, idx) => (
                          <button
                            key={ag.name}
                            type="button"
                            onClick={() => {
                              setSearch((prev) => (prev === ag.name ? '' : ag.name));
                              setPage(1);
                            }}
                            className={`w-full text-left px-2.5 py-2 rounded-xl border transition cursor-pointer flex items-center justify-between gap-2 text-xs ${
                              search === ag.name
                                ? 'bg-rose-50 border-rose-400'
                                : 'bg-slate-50/80 border-slate-200/80 hover:bg-slate-100'
                            }`}
                          >
                            <div className="min-w-0">
                              <div className="flex items-center gap-1.5">
                                <span className="w-5 h-5 rounded-md bg-[#0F2744] text-white text-[10px] font-bold flex items-center justify-center shrink-0">
                                  {idx + 1}
                                </span>
                                <span className="font-bold text-slate-900 truncate">{ag.name}</span>
                              </div>
                              <span className="text-[10.5px] text-slate-500 block ml-6 truncate">
                                {ag.service}{ag.tl_name && ag.tl_name !== '-' ? ` • TL: ${ag.tl_name}` : ''}
                              </span>
                            </div>
                            <div className="text-right shrink-0">
                              <span className="px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 font-mono font-bold text-[10.5px] block">
                                {ag.over_count > 0 ? `${ag.over_count} Over` : `${ag.count}x`}
                              </span>
                              {ag.avg_aht_formatted && (
                                <span className="text-[10px] text-slate-500 font-mono block mt-0.5">
                                  Avg {ag.avg_aht_formatted}
                                </span>
                              )}
                            </div>
                          </button>
                        ))}
                      </div>
                    </div>
                  )}

                  {(processed.top_issues || []).length > 0 && (
                    <div>
                      <h3 className="text-xs font-bold text-slate-900 flex items-center gap-1.5 mb-2">
                        <AlertTriangle className="w-4 h-4 text-amber-600" />
                        <span>Top Kategori / Kendala ({colDetected.issue})</span>
                      </h3>
                      <div className="space-y-1.5">
                        {processed.top_issues.slice(0, 5).map((iss) => (
                          <button
                            key={iss.name}
                            type="button"
                            onClick={() => {
                              setSearch((prev) => (prev === iss.name ? '' : iss.name));
                              setPage(1);
                            }}
                            className="w-full text-left p-2 rounded-lg bg-slate-50 hover:bg-slate-100 border border-slate-200/70 transition cursor-pointer"
                          >
                            <div className="flex items-center justify-between text-[11px] font-semibold text-slate-800 mb-1">
                              <span className="truncate pr-2">{iss.name}</span>
                              <span className="font-mono text-slate-600 shrink-0">{iss.count} ({iss.pct}%)</span>
                            </div>
                            <div className="w-full h-1.5 bg-slate-200 rounded-full overflow-hidden">
                              <div className="h-full bg-amber-500 rounded-full" style={{ width: `${Math.min(100, iss.pct)}%` }} />
                            </div>
                          </button>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              )}
            </div>
          )}

          {/* Structured Multi-Service Cards when sheet is ANEV LAYANAN */}
          {(viewMode === 'combined' || viewMode === 'analytics') && (processed.anev_sections || []).length > 0 && (
            <div className="corp-card p-4 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-3">
              <div className="flex items-center justify-between flex-wrap gap-2">
                <div>
                  <h2 className="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                    <Layers className="w-4 h-4 text-blue-600" />
                    <span>Evaluasi Mingguan &amp; Bulanan Per Layanan ({processed.anev_sections.length} Layanan)</span>
                  </h2>
                  <p className="text-[11px] text-slate-500">
                    Struktur terolah dari laporan evaluasi CA, FCR, dan rekomendasi QA per channel layanan (Week 1–4 &amp; Lapbul).
                  </p>
                </div>
              </div>
              <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3">
                {processed.anev_sections.map((sec) => {
                  const isActiveSvc = serviceFilter === sec.service;
                  return (
                    <div
                      key={sec.service}
                      onClick={() => {
                        setServiceFilter((prev) => (prev === sec.service ? 'all' : sec.service));
                        setPage(1);
                      }}
                      className={`p-3 rounded-xl border transition cursor-pointer ${
                        isActiveSvc
                          ? 'bg-blue-50/70 border-blue-400 ring-1 ring-blue-300'
                          : 'bg-slate-50/80 border-slate-200 hover:bg-slate-100/80'
                      }`}
                    >
                      <div className="flex items-center justify-between gap-2 mb-2">
                        <span className="text-xs font-black text-[#0F2744] truncate">{sec.service}</span>
                        <span className="px-2 py-0.5 rounded-md bg-white border border-slate-200 text-[10px] font-bold text-slate-600 shrink-0">
                          {(sec.items || []).length} Indikator
                        </span>
                      </div>
                      <div className="space-y-1.5 text-[11px]">
                        {(sec.items || []).slice(0, 3).map((it, i) => (
                          <div key={i} className="p-2 rounded-lg bg-white border border-slate-200/80">
                            <span className="font-bold text-slate-800 block truncate">{it.aspek || 'Indikator'}</span>
                            <div className="grid grid-cols-2 gap-1 mt-1 text-[10px] text-slate-500">
                              <span>W1: <strong className="text-slate-700">{it.avg_w1 || it.w1 || '-'}</strong></span>
                              <span>W2: <strong className="text-slate-700">{it.avg_w2 || it.w2 || '-'}</strong></span>
                              <span>W3: <strong className="text-slate-700">{it.avg_w3 || it.w3 || '-'}</strong></span>
                              <span>W4: <strong className="text-slate-700">{it.avg_w4 || it.w4 || '-'}</strong></span>
                            </div>
                            {it.lapbul && (
                              <span className="text-[10px] text-blue-700 font-semibold block mt-1 truncate" title={it.lapbul}>
                                Lapbul: {it.lapbul}
                              </span>
                            )}
                          </div>
                        ))}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          )}

          {/* Cleaned & Processed Table View */}
          {(viewMode === 'combined' || viewMode === 'table') && (
            <div className="corp-card bg-white border border-slate-200 rounded-2xl shadow-xs overflow-hidden">
              {processed.meta?.is_truncated && (
                <div className="px-4 py-2 bg-amber-50 border-b border-amber-200 text-[11px] text-amber-800 flex items-center justify-between gap-2 flex-wrap">
                  <span>
                    Menampilkan <strong>{(activeSheet?.stored_row_count || rawRows.length).toLocaleString('id-ID')}</strong> baris data terbaru pada tabel interaktif dari total <strong>{(processed.meta?.source_rows || activeSheet?.row_count || rawRows.length).toLocaleString('id-ID')}</strong> baris sumber.
                  </span>
                  <span className="font-semibold">Analitik &amp; KPI di atas tetap terhitung dari data terolah.</span>
                </div>
              )}
              <div className="p-3.5 border-b border-slate-200 bg-slate-50/70 flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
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
                  <span>Tampil: <strong>{filteredRows.length}</strong> / {rawRows.length}</span>
                  <select
                    value={perPage}
                    onChange={(e) => {
                      setPerPage(Number(e.target.value));
                      setPage(1);
                    }}
                    className="px-2 py-1 rounded-lg border border-slate-300 bg-white text-xs font-semibold"
                  >
                    <option value={15}>15 / hal</option>
                    <option value={25}>25 / hal</option>
                    <option value={50}>50 / hal</option>
                    <option value={100}>100 / hal</option>
                  </select>
                </div>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 text-[10.5px] uppercase font-bold">
                      <th className="py-2.5 px-3 w-12 text-center">No</th>
                      {headers.map((h) => (
                        <th
                          key={h}
                          onClick={() => handleSort(h)}
                          className="py-2.5 px-3 whitespace-nowrap cursor-pointer hover:bg-slate-100 select-none transition"
                        >
                          <div className="inline-flex items-center gap-1">
                            <span>{h}</span>
                            {sortCol === h ? (
                              sortDir === 'asc' ? <ArrowUp className="w-3 h-3 text-blue-600" /> : <ArrowDown className="w-3 h-3 text-blue-600" />
                            ) : (
                              <ArrowUpDown className="w-3 h-3 text-slate-300" />
                            )}
                          </div>
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {paginatedRows.length === 0 ? (
                      <tr>
                        <td colSpan={Math.max(2, headers.length + 1)} className="py-10 text-center text-slate-400">
                          Tidak ada baris data yang cocok dengan filter pencarian.
                        </td>
                      </tr>
                    ) : (
                      paginatedRows.map((row, idx) => {
                        const rowNum = (safePage - 1) * perPage + idx + 1;
                        return (
                          <tr key={idx} className="hover:bg-slate-50/80 transition-colors">
                            <td className="py-2.5 px-3 text-center font-mono text-slate-400 text-[11px]">{rowNum}</td>
                            {headers.map((h) => (
                              <td key={h} className="py-2.5 px-3 text-slate-800 whitespace-nowrap max-w-[320px] truncate" title={String(row[h] ?? '')}>
                                {renderFormattedCell(h, row[h])}
                              </td>
                            ))}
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

                  {/* Detected Sheets List & Visibility / Blind Audit Controls */}
                  {detectedSheets.length > 0 && (
                    <div className="border border-slate-200 rounded-2xl overflow-hidden bg-white shadow-2xs">
                      <div className="px-4 py-3 bg-slate-50/90 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-1.5">
                        <div>
                          <strong className="text-slate-900 block text-xs">
                            {detectedSheets.length} Sheet Terdeteksi di Workbook
                          </strong>
                          <span className="text-[11px] text-slate-500">
                            Atur visibilitas tab monitoring. Gunakan status <strong>Privat QA</strong> khusus untuk tab rincian personal QA (tersembunyi dari TL/Trainer/Agent).
                          </span>
                        </div>
                      </div>
                      <div className="max-h-60 overflow-y-auto">
                        <table className="w-full text-left text-[11.5px] border-collapse">
                          <thead>
                            <tr className="corp-table-header">
                              <th className="py-2.5 px-3.5">Nama Sheet</th>
                              <th className="py-2.5 px-3">Kategori Olahan</th>
                              <th className="py-2.5 px-3 text-center">Dimensi</th>
                              <th className="py-2.5 px-3 text-center">Baris Header</th>
                              <th className="py-2.5 px-3 text-center">Tampilkan</th>
                              <th className="py-2.5 px-3 text-center">Akses Tab (Blind)</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-100">
                            {detectedSheets.map((sh, sIdx) => {
                              const catInfo = CATEGORY_META[sh.sheet_category] || CATEGORY_META.GENERAL;
                              return (
                                <tr key={sh.sheet_slug} className="hover:bg-slate-50/70 transition-colors">
                                  <td className="py-2 px-3.5 font-bold text-slate-900">{sh.sheet_name}</td>
                                  <td className="py-2 px-3">
                                    <span className={`px-2 py-0.5 rounded-md border text-[10px] font-bold ${catInfo.badge}`}>
                                      {catInfo.label}
                                    </span>
                                  </td>
                                  <td className="py-2 px-3 text-center font-mono text-slate-600">
                                    {sh.row_count} × {sh.col_count}
                                  </td>
                                  <td className="py-2 px-3 text-center">
                                    <input
                                      type="number"
                                      min="0"
                                      max="30"
                                      value={sh.header_row || 0}
                                      onChange={(e) => {
                                        const val = Math.max(0, Number(e.target.value) || 0);
                                        setDetectedSheets((prev) => prev.map((it, i) => (i === sIdx ? { ...it, header_row: val } : it)));
                                      }}
                                      className="w-14 py-1 px-1.5 rounded-lg border border-slate-300 text-center font-mono text-[11px] bg-white focus:outline-none focus:ring-1 focus:ring-[#0F2744]"
                                      title="0 = Deteksi otomatis"
                                    />
                                  </td>
                                  <td className="py-2 px-3 text-center">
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
                                  <td className="py-2 px-3 text-center">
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
                                      title="Privat QA = tab ini disembunyikan dari TL, Trainer & Agent; Publik = tampil ke semua role (identitas QA di dalam kolom tetap di-mask)"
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
