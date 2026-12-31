import React, { useState, useEffect, useMemo } from 'react';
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
  ShieldAlert,
  Layers,
  Filter,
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
  Lock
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

const DEFAULT_TAB_CONFIG = {
  over_aht: {
    tab_key: 'over_aht',
    title: 'Over AHT',
    spreadsheet_url: '',
    sheet_name: '',
    header_row: 0,
    auth_mode: 'public_link',
    api_key: '',
    service_account_json: '',
    has_api_key: false,
    has_service_account: false,
    auto_sync_minutes: 5,
    is_active: true,
    configured: false,
    last_error: null,
  },
  anev_layanan: {
    tab_key: 'anev_layanan',
    title: 'Anev Layanan',
    spreadsheet_url: '',
    sheet_name: '',
    header_row: 0,
    auth_mode: 'public_link',
    api_key: '',
    service_account_json: '',
    has_api_key: false,
    has_service_account: false,
    auto_sync_minutes: 5,
    is_active: true,
    configured: false,
    last_error: null,
  },
};

export const OverAhtAnev = () => {
  const { user } = useAuth();
  const { showToast, showConfirm } = useDialog();
  const [searchParams, setSearchParams] = useSearchParams();

  const role = (user?.role || '').toLowerCase();
  const isSupervisor = ['supervisor', 'admin', 'superadmin'].includes(role);

  const [activeTab, setActiveTab] = useState('over_aht'); // 'over_aht' | 'anev_layanan'
  const [payload, setPayload] = useState(null);
  const [loading, setLoading] = useState(true);
  const [syncing, setSyncing] = useState(false);

  // Viewer Filter / Table States
  const [search, setSearch] = useState('');
  const [serviceFilter, setServiceFilter] = useState('all');
  const [statusFilter, setStatusFilter] = useState('all');
  const [sortCol, setSortCol] = useState('');
  const [sortDir, setSortDir] = useState('asc');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);

  // Supervisor-Only Connection Settings Modal State
  const [showSettingsModal, setShowSettingsModal] = useState(false);
  const [modalTab, setModalTab] = useState('over_aht');
  const [loadingSettings, setLoadingSettings] = useState(false);
  const [savingSettings, setSavingSettings] = useState(false);
  const [testingConn, setTestingConn] = useState(false);
  const [settingsForm, setSettingsForm] = useState(DEFAULT_TAB_CONFIG);
  const [testPreview, setTestPreview] = useState(null);

  useEscapeKey(() => {
    if (showSettingsModal) setShowSettingsModal(false);
  }, showSettingsModal);

  const fetchData = async (tab = activeTab, silent = false) => {
    if (!silent) setLoading(true);
    try {
      const res = await api.getOverAhtAnevData(tab);
      if (res?.success) {
        setPayload(res.data);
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
    if (!isSupervisor && (searchParams.has('setting') || searchParams.has('settings'))) {
      showToast('Akses ditolak. Role Anda hanya diperbolehkan melihat data Over AHT & Anev Layanan.', 'error');
      setShowSettingsModal(false);
      setSearchParams({}, { replace: true });
    }
  }, [isSupervisor, searchParams, setSearchParams]);

  useEffect(() => {
    fetchData(activeTab);
    setSearch('');
    setServiceFilter('all');
    setStatusFilter('all');
    setSortCol('');
    setPage(1);
  }, [activeTab]);

  // Guard: Non-Supervisor cannot open Settings Modal under any condition
  const openSupervisorSettings = async () => {
    if (!isSupervisor) {
      showToast('Akses ditolak. Pengaturan link API Spreadsheet hanya untuk Supervisor.', 'error');
      return;
    }
    setModalTab(activeTab);
    setTestPreview(null);
    setShowSettingsModal(true);
    setLoadingSettings(true);
    try {
      const res = await api.getOverAhtAnevSettings();
      if (res?.success && res.data) {
        setSettingsForm({
          over_aht: {
            ...DEFAULT_TAB_CONFIG.over_aht,
            ...(res.data.over_aht || {}),
            api_key: '',
            service_account_json: '',
          },
          anev_layanan: {
            ...DEFAULT_TAB_CONFIG.anev_layanan,
            ...(res.data.anev_layanan || {}),
            api_key: '',
            service_account_json: '',
          },
        });
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal mengambil konfigurasi koneksi.', 'error');
      setShowSettingsModal(false);
    } finally {
      setLoadingSettings(false);
    }
  };

  const handleTestConnection = async () => {
    if (!isSupervisor) return;
    const cur = settingsForm[modalTab];
    if (!cur?.spreadsheet_url?.trim()) {
      showToast('Masukkan link API / URL Google Spreadsheet terlebih dahulu.', 'error');
      return;
    }
    setTestingConn(true);
    setTestPreview(null);
    try {
      const res = await api.testOverAhtAnevConnection({
        tab_key: modalTab,
        spreadsheet_url: cur.spreadsheet_url,
        sheet_name: cur.sheet_name,
        header_row: Number(cur.header_row) || 0,
        auth_mode: cur.auth_mode,
        api_key: cur.api_key || undefined,
        service_account_json: cur.service_account_json || undefined,
      });
      if (res?.success) {
        setTestPreview(res.data);
        showToast(res.message || 'Koneksi Spreadsheet valid!');
      } else {
        showToast(res?.message || 'Koneksi Spreadsheet gagal.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Koneksi ke Google Spreadsheet gagal.', 'error');
    } finally {
      setTestingConn(false);
    }
  };

  const handleSaveSettings = async (e) => {
    e?.preventDefault();
    if (!isSupervisor) return;

    const hasOverAht = Boolean(settingsForm.over_aht?.spreadsheet_url?.trim());
    const hasAnev = Boolean(settingsForm.anev_layanan?.spreadsheet_url?.trim());
    if (!hasOverAht && !hasAnev) {
      showToast('Isi minimal satu link Google Spreadsheet (Over AHT atau Anev Layanan).', 'error');
      return;
    }

    setSavingSettings(true);
    try {
      const buildPayloadItem = (item) => ({
        title: item.title,
        spreadsheet_url: item.spreadsheet_url?.trim() || '',
        sheet_name: item.sheet_name?.trim() || '',
        header_row: Number(item.header_row) || 0,
        auth_mode: item.auth_mode || 'public_link',
        api_key: item.api_key?.trim() || undefined,
        service_account_json: item.service_account_json?.trim() || undefined,
        auto_sync_minutes: Number(item.auto_sync_minutes ?? 5),
        is_active: true,
        disconnect_if_empty: item.configured && !item.spreadsheet_url?.trim(),
      });

      const res = await api.saveOverAhtAnevSettings({
        sync_now: true,
        sources: {
          over_aht: buildPayloadItem(settingsForm.over_aht),
          anev_layanan: buildPayloadItem(settingsForm.anev_layanan),
        },
      });

      if (res?.success) {
        showToast(res.message || 'Koneksi Google Spreadsheet berhasil disimpan & disinkronkan!');
        setShowSettingsModal(false);
        fetchData(activeTab);
      } else {
        showToast(res?.message || 'Gagal menyimpan pengaturan koneksi.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal menyimpan pengaturan koneksi.', 'error');
    } finally {
      setSavingSettings(false);
    }
  };

  const handleSyncNow = async () => {
    if (!isSupervisor) return;
    setSyncing(true);
    try {
      const res = await api.syncOverAhtAnev(activeTab);
      if (res?.success) {
        showToast(res.message || 'Data Spreadsheet berhasil disinkronkan!');
        fetchData(activeTab, true);
      } else {
        showToast(res?.message || 'Gagal menyinkronkan data.', 'error');
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal menyinkronkan data Spreadsheet.', 'error');
    } finally {
      setSyncing(false);
    }
  };

  const handleDisconnectTab = async (targetKey) => {
    if (!isSupervisor) return;
    const confirmed = await showConfirm({
      title: 'Putuskan Koneksi Spreadsheet?',
      message: targetKey === 'all'
        ? 'Link API & cache data untuk Over AHT serta Anev Layanan akan dihapus. Lanjutkan?'
        : `Link API & cache data untuk tab ${targetKey === 'over_aht' ? 'Over AHT' : 'Anev Layanan'} akan dihapus.`,
      confirmText: 'Putuskan Koneksi',
      cancelText: 'Batal',
      type: 'danger',
    });
    if (!confirmed) return;

    try {
      const res = await api.disconnectOverAhtAnev(targetKey);
      if (res?.success) {
        showToast(res.message || 'Koneksi diputuskan.');
        setSettingsForm((prev) => {
          if (targetKey === 'all') return DEFAULT_TAB_CONFIG;
          return { ...prev, [targetKey]: DEFAULT_TAB_CONFIG[targetKey] };
        });
        setTestPreview(null);
        fetchData(activeTab);
      }
    } catch (e) {
      showToast(e?.response?.data?.message || 'Gagal memutuskan koneksi.', 'error');
    }
  };

  const headers = payload?.headers || [];
  const rawRows = payload?.rows || [];
  const summary = payload?.summary || {};
  const tabsMeta = payload?.tabs_meta || {};

  const serviceCol = summary.service_column || null;
  const statusCol = summary.status_column || null;

  const serviceOptions = useMemo(() => {
    if (!serviceCol || rawRows.length === 0) return [];
    const unique = Array.from(new Set(rawRows.map((r) => (r[serviceCol] || '').trim()).filter(Boolean)));
    unique.sort((a, b) => a.localeCompare(b));
    return [{ value: 'all', label: `Semua ${serviceCol}` }, ...unique.map((s) => ({ value: s, label: s }))];
  }, [rawRows, serviceCol]);

  const statusOptions = useMemo(() => {
    if (!statusCol || rawRows.length === 0) return [];
    const unique = Array.from(new Set(rawRows.map((r) => (r[statusCol] || '').trim()).filter(Boolean)));
    unique.sort((a, b) => a.localeCompare(b));
    return [{ value: 'all', label: `Semua ${statusCol}` }, ...unique.map((s) => ({ value: s, label: s }))];
  }, [rawRows, statusCol]);

  const filteredRows = useMemo(() => {
    const q = search.trim().toLowerCase();
    let list = rawRows.filter((row) => {
      if (serviceCol && serviceFilter !== 'all') {
        if ((row[serviceCol] || '').trim() !== serviceFilter) return false;
      }
      if (statusCol && statusFilter !== 'all') {
        if ((row[statusCol] || '').trim() !== statusFilter) return false;
      }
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
        const na = Number(va.replace(/,/g, '.'));
        const nb = Number(vb.replace(/,/g, '.'));
        if (va !== '' && vb !== '' && !Number.isNaN(na) && !Number.isNaN(nb)) {
          return sortDir === 'asc' ? na - nb : nb - na;
        }
        return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
      });
    }
    return list;
  }, [rawRows, headers, search, serviceCol, serviceFilter, statusCol, statusFilter, sortCol, sortDir]);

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
    const sheetTitle = activeTab === 'over_aht' ? 'Over AHT' : 'Anev Layanan';
    XLSX.utils.book_append_sheet(wb, ws, sheetTitle);
    const stamp = new Date().toISOString().slice(0, 10);
    XLSX.writeFile(wb, `DigiQA_${activeTab === 'over_aht' ? 'Over_AHT' : 'Anev_Layanan'}_${stamp}.xlsx`);
    showToast('File Excel berhasil diekspor.');
  };

  const formatSyncTime = (iso) => {
    if (!iso) return 'Belum pernah disinkronkan';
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

  const getCellBadgeClass = (headerName, val) => {
    const upper = String(val || '').toUpperCase();
    const lh = headerName.toLowerCase();
    if (upper === 'QA EVALUATOR (TERPROTEKSI)') {
      return 'inline-flex items-center gap-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-semibold';
    }
    if (lh.includes('status') || lh.includes('over aht') || lh.includes('keterangan')) {
      if (upper.includes('OVER') || upper.includes('MELEBIHI') || upper.includes('EXCEED') || upper.includes('TIDAK')) {
        return 'inline-flex px-2 py-0.5 rounded-md bg-rose-50 border border-rose-200 text-rose-700 font-bold text-[11px]';
      }
      if (upper.includes('NORMAL') || upper.includes('SESUAI') || upper.includes('OK') || upper.includes('MEET') || upper.includes('PASS')) {
        return 'inline-flex px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-700 font-bold text-[11px]';
      }
    }
    return '';
  };

  const curModalForm = settingsForm[modalTab] || DEFAULT_TAB_CONFIG.over_aht;

  return (
    <div className="space-y-4 pb-20 lg:pb-6 animate-fade-in">
      {/* Header Banner */}
      <div className="corp-card p-4 sm:p-5 bg-white border border-slate-200 rounded-2xl shadow-xs">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3.5">
          <div className="flex items-start gap-3">
            <div className="w-11 h-11 rounded-2xl bg-[#0F2744] text-white flex items-center justify-center shrink-0 shadow-xs">
              <Clock className="w-5 h-5 text-blue-200" />
            </div>
            <div>
              <div className="flex items-center gap-2 flex-wrap">
                <h1 className="text-lg sm:text-xl font-black text-slate-900 tracking-tight">
                  Over AHT &amp; Anev Layanan
                </h1>
                {payload?.is_configured ? (
                  <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                    <CheckCircle2 className="w-3 h-3" />
                    Tersambung Google Sheet
                  </span>
                ) : (
                  <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                    <AlertCircle className="w-3 h-3" />
                    Menunggu Koneksi SPV
                  </span>
                )}
              </div>
              <p className="text-xs text-slate-500 mt-0.5">
                {isSupervisor
                  ? 'Hubungkan link API Google Spreadsheet pada modal pengaturan untuk menampilkan data real-time ke seluruh tim.'
                  : 'Monitoring data Over AHT dan Analisa Evaluasi Layanan (tampilan baca-saja terproteksi).'}
              </p>
              {payload?.last_synced_at && (
                <p className="text-[11px] text-slate-400 mt-1">
                  Terakhir diperbarui: <strong className="text-slate-600">{formatSyncTime(payload.last_synced_at)} WIB</strong>
                </p>
              )}
            </div>
          </div>

          <div className="flex items-center gap-2 flex-wrap">
            {payload?.is_configured && filteredRows.length > 0 && (
              <button
                type="button"
                onClick={handleExportExcel}
                className="px-3 py-2 rounded-xl border border-emerald-200 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
              >
                <Download className="w-3.5 h-3.5" />
                <span>Ekspor Excel</span>
              </button>
            )}

            {/* Strict RBAC: ONLY Supervisor/Admin sees Sync & Connection Settings controls */}
            {isSupervisor && (
              <>
                {payload?.is_configured && (
                  <button
                    type="button"
                    disabled={syncing}
                    onClick={handleSyncNow}
                    className="px-3.5 py-2 rounded-xl border border-blue-200 bg-blue-50 hover:bg-blue-100 text-blue-800 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
                  >
                    <RefreshCw className={`w-3.5 h-3.5 ${syncing ? 'animate-spin' : ''}`} />
                    <span>{syncing ? 'Menyinkronkan...' : 'Sinkronkan'}</span>
                  </button>
                )}

                <button
                  type="button"
                  onClick={openSupervisorSettings}
                  className="px-4 py-2 rounded-xl bg-[#0F2744] hover:bg-slate-800 text-white font-bold text-xs flex items-center gap-1.5 shadow-xs transition cursor-pointer"
                >
                  <Settings className="w-3.5 h-3.5" />
                  <span>Setting API Spreadsheet</span>
                </button>
              </>
            )}

            {!isSupervisor && (
              <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 border border-slate-200 text-slate-600 text-[11px] font-semibold">
                <Lock className="w-3.5 h-3.5 text-slate-500" />
                <span>Mode Lihat Data (Read-Only)</span>
              </span>
            )}
          </div>
        </div>

        {/* Sub-Tabs: Over AHT vs Anev Layanan */}
        <div className="mt-4 pt-3 border-t border-slate-100 flex items-center gap-2 flex-wrap">
          {[
            { key: 'over_aht', label: 'Over AHT', icon: Clock },
            { key: 'anev_layanan', label: 'Anev Layanan', icon: BarChart3 },
          ].map(({ key, label, icon: Icon }) => {
            const meta = tabsMeta[key];
            const active = activeTab === key;
            return (
              <button
                key={key}
                type="button"
                onClick={() => setActiveTab(key)}
                className={`px-4 py-2 rounded-xl text-xs font-bold flex items-center gap-2 transition cursor-pointer border ${
                  active
                    ? 'bg-[#0F2744] text-white border-[#0F2744] shadow-xs'
                    : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'
                }`}
              >
                <Icon className="w-3.5 h-3.5" />
                <span>{label}</span>
                {meta?.is_configured ? (
                  <span className={`px-1.5 py-0.5 rounded text-[10px] font-mono ${active ? 'bg-white/20 text-white' : 'bg-emerald-100 text-emerald-800'}`}>
                    {meta.row_count || 0}
                  </span>
                ) : (
                  <span className={`w-2 h-2 rounded-full ${active ? 'bg-amber-300' : 'bg-amber-400'}`} />
                )}
              </button>
            );
          })}
        </div>
      </div>

      {/* Sync Error Notice (Supervisor Only) */}
      {isSupervisor && payload?.sync_notice && (
        <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2.5">
          <AlertCircle className="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
          <div>
            <strong className="block">Catatan Sinkronisasi Terakhir (Terlihat Khusus SPV):</strong>
            <span>{payload.sync_notice}</span>
          </div>
        </div>
      )}

      {/* Main Content Body */}
      {loading ? (
        <div className="corp-card p-12 bg-white border border-slate-200 rounded-2xl text-center">
          <RefreshCw className="w-6 h-6 text-blue-600 animate-spin mx-auto mb-2" />
          <p className="text-xs font-semibold text-slate-600">Memuat data Google Spreadsheet...</p>
        </div>
      ) : !payload?.is_configured ? (
        <div className="corp-card p-8 sm:p-12 bg-white border border-slate-200 rounded-2xl text-center">
          <div className="w-14 h-14 rounded-2xl bg-amber-50 border border-amber-200 text-amber-600 flex items-center justify-center mx-auto mb-3">
            <FileSpreadsheet className="w-7 h-7" />
          </div>
          <h2 className="text-base font-bold text-slate-900 mb-1.5">
            Sumber Data {activeTab === 'over_aht' ? 'Over AHT' : 'Anev Layanan'} Belum Dihubungkan
          </h2>
          {isSupervisor ? (
            <>
              <p className="text-xs text-slate-500 max-w-lg mx-auto mb-5 leading-relaxed">
                Tempel link Google Spreadsheet (misalnya{' '}
                <code className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[11px]">
                  https://docs.google.com/spreadsheets/d/.../edit?gid=...
                </code>
                ) pada menu pengaturan koneksi agar data langsung tampil dan tersinkronkan otomatis untuk seluruh pengguna.
              </p>
              <button
                type="button"
                onClick={openSupervisorSettings}
                className="px-5 py-2.5 rounded-xl bg-[#0F2744] hover:bg-slate-800 text-white font-bold text-xs inline-flex items-center gap-2 shadow-xs cursor-pointer transition"
              >
                <Link2 className="w-4 h-4" />
                <span>Hubungkan Link API Spreadsheet</span>
              </button>
            </>
          ) : (
            <p className="text-xs text-slate-500 max-w-md mx-auto leading-relaxed">
              Supervisor QA belum menghubungkan sumber link API Google Spreadsheet untuk tab ini. Silakan hubungi Supervisor QA apabila data perlu segera ditampilkan.
            </p>
          )}
        </div>
      ) : (
        <>
          {/* 4 Summary Cards */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Total Baris Data</span>
              <span className="text-xl font-black text-slate-900 font-mono">{(summary.total_rows || 0).toLocaleString('id-ID')}</span>
              <span className="text-[11px] text-slate-500 block mt-0.5">{summary.total_columns || headers.length} Kolom Terbaca</span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Rata-Rata AHT / Durasi</span>
              <span className="text-xl font-black text-blue-700 font-mono">{summary.avg_aht_formatted || '-'}</span>
              <span className="text-[11px] text-slate-500 block mt-0.5 truncate">
                {summary.aht_column ? `Kolom: ${summary.aht_column}` : 'Menyesuaikan kolom AHT Sheet'}
              </span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Temuan Over AHT</span>
              <span className="text-xl font-black text-rose-700 font-mono">{(summary.over_aht_count || 0).toLocaleString('id-ID')}</span>
              <span className="text-[11px] text-emerald-700 block mt-0.5">
                Normal / Sesuai: {(summary.normal_aht_count || 0).toLocaleString('id-ID')}
              </span>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-xl shadow-2xs">
              <span className="text-[10px] font-bold text-slate-400 uppercase block">Cakupan Layanan</span>
              <span className="text-xl font-black text-slate-900 font-mono">{summary.unique_services || 0}</span>
              <span className="text-[11px] text-slate-500 block mt-0.5 truncate">
                {summary.service_column ? `Kolom: ${summary.service_column}` : 'Filter umum aktif'}
              </span>
            </div>
          </div>

          {/* Service Breakdown Chart (shown when Service/Layanan column detected) */}
          {(summary.service_breakdown || []).length > 0 && (
            <div className="corp-card p-4 bg-white border border-slate-200 rounded-2xl shadow-xs">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-3">
                <div>
                  <h2 className="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                    <Layers className="w-4 h-4 text-blue-600" />
                    <span>Distribusi Data Per {summary.service_column || 'Layanan'}</span>
                  </h2>
                  <p className="text-[11px] text-slate-500">Klik pill layanan di bawah untuk memfilter tabel secara instan.</p>
                </div>
                <div className="flex items-center gap-1.5 flex-wrap">
                  {summary.service_breakdown.slice(0, 6).map((sb) => (
                    <button
                      key={sb.name}
                      type="button"
                      onClick={() => {
                        setServiceFilter((prev) => (prev === sb.name ? 'all' : sb.name));
                        setPage(1);
                      }}
                      className={`px-2 py-1 rounded-lg text-[10.5px] font-bold border transition cursor-pointer ${
                        serviceFilter === sb.name
                          ? 'bg-blue-600 text-white border-blue-600'
                          : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                      }`}
                    >
                      {sb.name}: {sb.count} ({sb.pct}%)
                    </button>
                  ))}
                </div>
              </div>
              <div className="h-44 w-full">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={summary.service_breakdown} margin={{ top: 5, right: 10, left: -15, bottom: 5 }}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#E2E8F0" />
                    <XAxis dataKey="name" tick={{ fontSize: 10, fill: '#475569' }} />
                    <YAxis tick={{ fontSize: 10, fill: '#475569' }} />
                    <Tooltip
                      contentStyle={{ fontSize: '11px', borderRadius: '10px', borderColor: '#CBD5E1' }}
                      formatter={(val) => [`${val} baris`, 'Jumlah']}
                    />
                    <Bar dataKey="count" fill="#1D4ED8" radius={[6, 6, 0, 0]} maxBarSize={42} />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            </div>
          )}

          {/* Filter & Data Table */}
          <div className="corp-card bg-white border border-slate-200 rounded-2xl shadow-xs overflow-hidden">
            <div className="p-3.5 border-b border-slate-200 bg-slate-50/70 flex flex-col md:flex-row md:items-center justify-between gap-2.5">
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
                    placeholder="Cari nama CSO, layanan, atau nilai..."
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

                {statusOptions.length > 0 && (
                  <div className="w-44">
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

                {(search || serviceFilter !== 'all' || statusFilter !== 'all') && (
                  <button
                    type="button"
                    onClick={() => {
                      setSearch('');
                      setServiceFilter('all');
                      setStatusFilter('all');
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
                          {headers.map((h) => {
                            const val = row[h] ?? '';
                            const badgeCls = getCellBadgeClass(h, val);
                            return (
                              <td key={h} className="py-2.5 px-3 text-slate-800 whitespace-nowrap max-w-[320px] truncate" title={String(val)}>
                                {badgeCls ? <span className={badgeCls}>{val}</span> : (val !== '' ? val : '-')}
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
        </>
      )}

      {/* Supervisor-Only Settings Modal (NEVER mounted for non-Supervisor roles) */}
      {isSupervisor && showSettingsModal && createPortal(
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 animate-in fade-in duration-150">
          <div className="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-3xl max-h-[92vh] flex flex-col overflow-hidden">
            {/* Modal Header */}
            <div className="p-4 sm:p-5 bg-[#0F2744] text-white flex items-center justify-between">
              <div className="flex items-center gap-2.5">
                <div className="w-9 h-9 rounded-xl bg-white/10 flex items-center justify-center">
                  <Link2 className="w-4 h-4 text-blue-200" />
                </div>
                <div>
                  <h2 className="text-sm sm:text-base font-black">Setting Koneksi Link API Google Spreadsheet</h2>
                  <p className="text-[11px] text-blue-200">
                    Eksklusif Supervisor QA — Role lain tidak dapat melihat URL atau mengakses pengaturan ini.
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setShowSettingsModal(false)}
                className="p-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            {loadingSettings ? (
              <div className="p-12 text-center">
                <RefreshCw className="w-6 h-6 text-blue-600 animate-spin mx-auto mb-2" />
                <span className="text-xs text-slate-500">Memuat pengaturan koneksi...</span>
              </div>
            ) : (
              <form onSubmit={handleSaveSettings} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-4 text-xs">
                {/* Tab selector inside Setting Modal */}
                <div className="flex items-center justify-between gap-2 flex-wrap border-b border-slate-200 pb-3">
                  <div className="flex items-center gap-2">
                    {[
                      { key: 'over_aht', label: 'Tab 1: Over AHT' },
                      { key: 'anev_layanan', label: 'Tab 2: Anev Layanan' },
                    ].map(({ key, label }) => (
                      <button
                        key={key}
                        type="button"
                        onClick={() => {
                          setModalTab(key);
                          setTestPreview(null);
                        }}
                        className={`px-3.5 py-1.5 rounded-xl font-bold border transition cursor-pointer ${
                          modalTab === key
                            ? 'bg-blue-600 text-white border-blue-600'
                            : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'
                        }`}
                      >
                        {label}
                        {settingsForm[key]?.configured && ' ✓'}
                      </button>
                    ))}
                  </div>

                  {settingsForm.over_aht?.spreadsheet_url && modalTab === 'anev_layanan' && (
                    <button
                      type="button"
                      onClick={() => {
                        setSettingsForm((prev) => ({
                          ...prev,
                          anev_layanan: {
                            ...prev.anev_layanan,
                            spreadsheet_url: prev.over_aht.spreadsheet_url,
                            auth_mode: prev.over_aht.auth_mode,
                            api_key: prev.over_aht.api_key,
                            service_account_json: prev.over_aht.service_account_json,
                          },
                        }));
                        showToast('URL Spreadsheet disalin dari Tab Over AHT — silakan sesuaikan Nama Sheet / GID untuk Tab Anev Layanan.');
                      }}
                      className="px-2.5 py-1 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 font-bold text-[11px] cursor-pointer"
                    >
                      Salin Link dari Over AHT
                    </button>
                  )}
                </div>

                {/* URL Input */}
                <div>
                  <label className="block font-bold text-slate-800 mb-1">
                    Link API / URL Google Spreadsheet ({modalTab === 'over_aht' ? 'Over AHT' : 'Anev Layanan'})
                  </label>
                  <input
                    type="text"
                    value={curModalForm.spreadsheet_url}
                    onChange={(e) =>
                      setSettingsForm((prev) => ({
                        ...prev,
                        [modalTab]: { ...prev[modalTab], spreadsheet_url: e.target.value },
                      }))
                    }
                    placeholder="https://docs.google.com/spreadsheets/d/1N4P9HR2-.../edit?gid=998932234#gid=998932234"
                    className="w-full p-2.5 rounded-xl border border-slate-300 font-mono text-[11.5px] focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  <p className="text-[11px] text-slate-500 mt-1">
                    Mendukung URL Google Sheets langsung (otomatis membaca <code className="font-mono">Spreadsheet ID</code> &amp; <code className="font-mono">gid</code> tab), URL Google Apps Script JSON, maupun Google Sheets API v4.
                  </p>
                </div>

                {/* Auth Mode, Sheet Name, Header Row, Interval */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block font-bold text-slate-700 mb-1">Metode Akses</label>
                    <select
                      value={curModalForm.auth_mode}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], auth_mode: e.target.value },
                        }))
                      }
                      className="w-full p-2 rounded-xl border border-slate-300 bg-white font-semibold"
                    >
                      <option value="public_link">Share Link Google Sheet (Tanpa API Key)</option>
                      <option value="api_key">Google Sheets API v4 + API Key</option>
                      <option value="service_account">Private Sheet (Service Account JSON)</option>
                      <option value="apps_script_json">Google Apps Script Web App (JSON)</option>
                    </select>
                  </div>

                  <div>
                    <label className="block font-bold text-slate-700 mb-1">
                      Nama Tab / Sheet Override <span className="font-normal text-slate-400">(Opsional)</span>
                    </label>
                    <input
                      type="text"
                      value={curModalForm.sheet_name}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], sheet_name: e.target.value },
                        }))
                      }
                      placeholder="Kosongkan agar ikuti #gid pada link"
                      className="w-full p-2 rounded-xl border border-slate-300"
                    />
                  </div>

                  <div>
                    <label className="block font-bold text-slate-700 mb-1">Baris Header Tabel (0 = Deteksi Otomatis)</label>
                    <input
                      type="number"
                      min="0"
                      max="50"
                      value={curModalForm.header_row}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], header_row: e.target.value },
                        }))
                      }
                      className="w-full p-2 rounded-xl border border-slate-300 font-mono"
                    />
                  </div>

                  <div>
                    <label className="block font-bold text-slate-700 mb-1">Auto-Refresh Data Server</label>
                    <select
                      value={curModalForm.auto_sync_minutes}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], auto_sync_minutes: Number(e.target.value) },
                        }))
                      }
                      className="w-full p-2 rounded-xl border border-slate-300 bg-white font-semibold"
                    >
                      <option value={1}>Setiap 1 Menit</option>
                      <option value={5}>Setiap 5 Menit (Disarankan)</option>
                      <option value={15}>Setiap 15 Menit</option>
                      <option value={60}>Setiap 1 Jam</option>
                      <option value={0}>Manual (Hanya saat SPV klik Sinkronkan)</option>
                    </select>
                  </div>
                </div>

                {/* Optional Credentials per Auth Mode */}
                {curModalForm.auth_mode === 'api_key' && (
                  <div className="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <label className="block font-bold text-slate-700 mb-1 flex items-center gap-1.5">
                      <Key className="w-3.5 h-3.5 text-amber-600" />
                      <span>Google Sheets API Key {curModalForm.has_api_key && '(Sudah tersimpan terenkripsi)'}</span>
                    </label>
                    <input
                      type="password"
                      value={curModalForm.api_key}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], api_key: e.target.value },
                        }))
                      }
                      placeholder={curModalForm.has_api_key ? 'Biarkan kosong untuk tetap pakai API Key tersimpan' : 'AIza...'}
                      className="w-full p-2 rounded-xl border border-slate-300 bg-white font-mono"
                    />
                  </div>
                )}

                {curModalForm.auth_mode === 'service_account' && (
                  <div className="p-3 rounded-xl bg-slate-50 border border-slate-200">
                    <label className="block font-bold text-slate-700 mb-1">
                      Service Account JSON {curModalForm.has_service_account && '(Sudah tersimpan terenkripsi)'}
                    </label>
                    <textarea
                      rows={3}
                      value={curModalForm.service_account_json}
                      onChange={(e) =>
                        setSettingsForm((prev) => ({
                          ...prev,
                          [modalTab]: { ...prev[modalTab], service_account_json: e.target.value },
                        }))
                      }
                      placeholder="Tempel isi JSON Service Account (atau biarkan kosong bila memakai Service Account Google Backup yang aktif)"
                      className="w-full p-2 rounded-xl border border-slate-300 bg-white font-mono text-[11px]"
                    />
                  </div>
                )}

                {/* Test Connection & Preview */}
                <div className="flex items-center justify-between gap-2 pt-1">
                  <button
                    type="button"
                    disabled={testingConn}
                    onClick={handleTestConnection}
                    className="px-3.5 py-2 rounded-xl border border-blue-300 bg-blue-50 hover:bg-blue-100 text-blue-800 font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                  >
                    <Play className={`w-3.5 h-3.5 ${testingConn ? 'animate-spin' : ''}`} />
                    <span>{testingConn ? 'Menguji Koneksi...' : 'Test Koneksi & Preview'}</span>
                  </button>

                  {curModalForm.configured && (
                    <button
                      type="button"
                      onClick={() => handleDisconnectTab(modalTab)}
                      className="px-3 py-2 rounded-xl border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold flex items-center gap-1.5 cursor-pointer"
                    >
                      <Unlink className="w-3.5 h-3.5" />
                      <span>Putuskan Tab Ini</span>
                    </button>
                  )}
                </div>

                {testPreview && (
                  <div className="p-3 rounded-xl bg-emerald-50 border border-emerald-200 space-y-2">
                    <div className="flex items-center justify-between text-emerald-900 font-bold">
                      <span>Preview Valid: {testPreview.row_count} Baris • {(testPreview.headers || []).length} Kolom</span>
                      {testPreview.gid && <span className="font-mono text-[10.5px]">GID: {testPreview.gid}</span>}
                    </div>
                    <div className="flex items-center gap-1 flex-wrap">
                      {(testPreview.headers || []).map((h) => (
                        <span key={h} className="px-1.5 py-0.5 rounded bg-white border border-emerald-200 text-emerald-800 text-[10px] font-semibold">
                          {h}
                        </span>
                      ))}
                    </div>
                    {(testPreview.preview_rows || []).length > 0 && (
                      <div className="overflow-x-auto bg-white rounded-lg border border-emerald-200">
                        <table className="w-full text-[10.5px]">
                          <thead>
                            <tr className="bg-emerald-100/60 text-emerald-950 font-bold">
                              {(testPreview.headers || []).slice(0, 6).map((h) => (
                                <th key={h} className="py-1.5 px-2 text-left whitespace-nowrap">{h}</th>
                              ))}
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-emerald-100">
                            {testPreview.preview_rows.map((pr, idx) => (
                              <tr key={idx}>
                                {(testPreview.headers || []).slice(0, 6).map((h) => (
                                  <td key={h} className="py-1 px-2 whitespace-nowrap max-w-[160px] truncate">
                                    {pr[h] || '-'}
                                  </td>
                                ))}
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>
                )}

                {/* Modal Footer */}
                <div className="pt-3 border-t border-slate-200 flex items-center justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => setShowSettingsModal(false)}
                    className="px-4 py-2 rounded-xl border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700 font-bold cursor-pointer"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={savingSettings}
                    className="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                  >
                    {savingSettings ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <ShieldCheck className="w-3.5 h-3.5" />}
                    <span>{savingSettings ? 'Menyimpan & Sync...' : 'Simpan & Sinkronkan'}</span>
                  </button>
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
