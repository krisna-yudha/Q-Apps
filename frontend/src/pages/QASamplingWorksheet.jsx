import React, { useState, useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { isValidIcrm } from '../utils/ticketValidation';
import * as XLSX from 'xlsx';
import jsPDF from 'jspdf';
import 'jspdf-autotable';
import {
  ClipboardCheck,
  Search,
  CheckCircle2,
  Clock,
  Play,
  RotateCcw,
  Check,
  X,
  Copy,
  TrendingUp,
  Award,
  Sparkles,
  RefreshCw,
  UserCheck,
  Send,
  ArrowRight,
  ShieldCheck,
  AlertTriangle,
  FileCheck2,
  CheckSquare,
  CheckCheck,
  Activity,
  LayoutGrid,
  Users,
  Eye,
  ArrowRightLeft,
  ChevronRight,
  Filter,
  BarChart3,
  Layers,
  Inbox,
  AlertCircle,
  Calendar,
  CalendarDays,
  Flame,
  ShieldAlert,
  HelpCircle,
  Pause,
  Save,
  AlertOctagon,
  SkipForward,
  Tag,
  FileText,
  MessageSquare,
  Hash,
  User,
  ExternalLink,
  ChevronDown,
  ChevronLeft,
  Download,
  FileSpreadsheet,
  Star,
  SlidersHorizontal,
  Table as TableIcon,
  ChevronsLeft,
  ChevronsRight
} from 'lucide-react';
import { api } from '../services/api';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { useDialog } from '../context/DialogContext';
import { CustomSelect } from '../components/common/CustomSelect';
import { useEscapeKey } from '../hooks/useEscapeKey';

// Official Master CA Parameters Per Channel (CC ICONNET Standard)
const OFFICIAL_PARAMETERS = {
  DIGILIVE: [
    { code: '1.1', name: 'Menggunakan Salam Pembuka Sesuai Standar', weight: 5 },
    { code: '2.1', name: 'Pemilihan Kata', weight: 5 },
    { code: '2.2', name: 'Pemilihan Kalimat', weight: 5 },
    { code: '2.3', name: 'Penggunaan Tanda Baca', weight: 5 },
    { code: '3.1', name: 'Konfirmasi Kejelasan Informasi & Menawarkan Bantuan Berikutnya Secara Terstruktur', weight: 5 },
    { code: '4.1', name: 'Menggunakan Salam Penutup Sesuai Standar', weight: 5 },
    { code: '5.1', name: 'Cepat dan Tanggap Menangani Pelanggan', weight: 5 },
    { code: '5.2', name: 'Proses Hold Sesuai Ketentuan', weight: 5 },
    { code: '5.3', name: 'Alur Transaksi Sesuai Ketentuan', weight: 5 },
    { code: '6.1', name: 'Menunjukan Empati atau Apresiasi', weight: 5 },
    { code: '6.2', name: 'Etika Pelayanan', weight: 5 },
    { code: '7.1', name: 'Aktif Menyebutkan Nama Pelapor', weight: 5 },
    { code: '8.1', name: 'Menanyakan Permasalahan Pelanggan, Data Inti dan/atau Data Pendukung', weight: 10 },
    { code: '8.2', name: 'Menanyakan Secara Terstruktur', weight: 5 },
    { code: '9.1', name: 'Verifikasi Data Sesuai Dengan Tahapan dan Ketentuan serta Menjaga Kerahasian Data', weight: 10 },
    { code: '9.2', name: 'Akad Transaksi', weight: 5 },
    { code: '10.1', name: 'Ketepatan Informasi/Solusi', weight: 5 },
    { code: '10.2', name: 'Kesesuaian Pencatatan', weight: 5 }
  ],
  INBOUND: [
    { code: '1', name: 'Salam Pembuka', weight: 5 },
    { code: '2', name: 'Verifikasi Data Pelanggan/ Konfirmasi Data Non Pelanggan', weight: 10 },
    { code: '3', name: 'Menyimak Permintaan Pelanggan atau Non Pelanggan', weight: 5 },
    { code: '4', name: 'Probing', weight: 10 },
    { code: '5', name: 'Intonasi, Volume, Kejelasan Ucapan & Kecepatan Berbicara', weight: 10 },
    { code: '6', name: 'Penggunaan Kata & Kalimat', weight: 5 },
    { code: '7', name: 'Magic Word', weight: 5 },
    { code: '8', name: 'Akurasi Informasi / Solusi', weight: 15 },
    { code: '9', name: 'Menyebut Nama Pelanggan atau Non Pelanggan', weight: 5 },
    { code: '10', name: 'Akad Transaksi', weight: 5 },
    { code: '11', name: 'Konfirmasi Kejelasan Informasi & Menawarkan Bantuan Berikutnya', weight: 5 },
    { code: '12', name: 'Etika Berkomunikasi', weight: 5 },
    { code: '13', name: 'Pencatatan CRM', weight: 10 },
    { code: '14', name: 'Salam Penutup', weight: 5 }
  ],
  EMAIL: [
    { code: '1', name: 'Sapa nama pelanggan', weight: 5 },
    { code: '2', name: 'Salam Pembuka', weight: 5 },
    { code: '3', name: 'Konfirmasi Email', weight: 5 },
    { code: '4', name: 'Identifikasi Email (Nomor/ ID Tiket)', weight: 5 },
    { code: '5', name: 'Penggunaan Bahasa yang Sesuai', weight: 5 },
    { code: '6', name: 'Cara penulisan CSO dalam membalas e-mail', weight: 10 },
    { code: '7', name: 'Informasi kanal lain', weight: 5 },
    { code: '8', name: 'Salam penutup email', weight: 5 },
    { code: '9', name: 'Emphaty/ Apreciation', weight: 5 },
    { code: '10', name: 'Etika/kesopanan', weight: 5 },
    { code: '11', name: 'Validasi data pelanggan', weight: 10 },
    { code: '12', name: 'Akad Transaksi', weight: 5 },
    { code: '13', name: 'Kemampuan Probing', weight: 10 },
    { code: '14', name: 'Informasi/Solusi', weight: 15 },
    { code: '15', name: 'Kesesuaian Pencatatan CRM', weight: 10 }
  ],
  SOSMED: [
    { code: '1', name: 'Sapa Nama Pemilik Akun', weight: 10 },
    { code: '2', name: 'Kreatifitas Kalimat', weight: 10 },
    { code: '3', name: 'Kemampuan Menyimak', weight: 15 },
    { code: '4', name: 'Memberikan Solusi Lengkap dan Akurat', weight: 20 },
    { code: '5', name: 'Empati atau Apresiasi', weight: 15 },
    { code: '6', name: 'Kemampuan Menulis', weight: 10 },
    { code: '7', name: 'Melakukan Pencatatan CRM', weight: 10 },
    { code: '8', name: 'Kesesuaian Pencatatan CRM', weight: 10 }
  ],
  OUTBOUND_CALL: [
    { code: '1', name: 'Salam Pembuka', weight: 5 },
    { code: '2', name: 'Verifikasi Data Pelanggan/ Konfirmasi Data Non Pelanggan', weight: 10 },
    { code: '3', name: 'Menyimak Informasi Pelanggan', weight: 5 },
    { code: '4', name: 'Kemampuan Negosiasi atau Cara Konfirmasi', weight: 10 },
    { code: '5', name: 'Intonasi, Volume, Kejelasan Ucapan & Kecepatan Berbicara', weight: 10 },
    { code: '6', name: 'Penggunaan Kata & Kalimat', weight: 5 },
    { code: '7', name: 'Etika Komunikasi', weight: 5 },
    { code: '8', name: 'Kelengkapan Informasi', weight: 15 },
    { code: '9', name: 'Menyebut Nama Pelanggan atau Non Pelanggan', weight: 5 },
    { code: '10', name: 'Konfirmasi Kejelasan Informasi', weight: 5 },
    { code: '11', name: 'Pencatatan CRM', weight: 15 },
    { code: '12', name: 'Salam Penutup', weight: 5 }
  ],
  EMAIL_OUTBOUND: [
    { code: '1', name: 'Ketidaksesuaian prosedur Outbound (CSO sudah menghubungi pelanggan sebanyak 3 kali melalui telepon)', weight: 10 },
    { code: '2', name: 'Sapa nama pelanggan', weight: 5 },
    { code: '3', name: 'Salam Pembuka', weight: 5 },
    { code: '4', name: 'Konfirmasi Laporan', weight: 5 },
    { code: '5', name: 'Identifikasi Email (Nomor/ ID Tiket)', weight: 5 },
    { code: '6', name: 'Penggunaan Bahasa yang Sesuai', weight: 5 },
    { code: '7', name: 'Cara penulisan CSO', weight: 10 },
    { code: '8', name: 'Informasi kanal lain', weight: 5 },
    { code: '9', name: 'Salam penutup email', weight: 5 },
    { code: '10', name: 'Emphaty/ Apreciation', weight: 5 },
    { code: '11', name: 'Etika/ Kesopanan', weight: 5 },
    { code: '12', name: 'Validasi data pelanggan', weight: 10 },
    { code: '13', name: 'Kelengkapan Informasi/Solusi', weight: 10 },
    { code: '14', name: 'Pencatatan CRM', weight: 10 },
    { code: '15', name: 'Kesesuaian pengisian CRM', weight: 5 }
  ],
  BACK_OFFICE: [
    { code: '1', name: 'Kesesuaian Analisa', weight: 40 },
    { code: '2', name: 'Kesesuaian Pencatatan dan Ketepatan Bidang Eskalasi', weight: 40 },
    { code: '3', name: 'Penggunaan Kalimat', weight: 20 }
  ]
};

// Helper: Clean CRM operational prefixes from agent names
const formatAgentName = (name = '') => {
  if (!name) return '-';
  return String(name)
    .replace(/^[A-Z0-9._-]+\//i, '')
    .replace(/^[A-Z0-9._-]+_/i, '')
    .replace(/^(OB|IB|CSO|AS|BO)[\s._0-9]+\s*/i, '')
    .replace(/^(FL|OPHAR)[\s._0-9A-Za-z-]*-\s*/i, '')
    .replace(/^[-._\s:]+/, '')
    .trim() || String(name);
};

// Helper: Normalize Channel String to Parameter Key
const normalizeChannelKey = (channelStr = '', serviceCodeOrName = '') => {
  const c = String(channelStr || '').toLowerCase();
  const s = String(serviceCodeOrName || '').toLowerCase();
  if (s.includes('email_outbound') || s.includes('email outbound') || s.includes('email outbond')) return 'EMAIL_OUTBOUND';
  if (s.includes('outbound_call') || s.includes('outbound call') || s.includes('outbond call')) return 'OUTBOUND_CALL';
  if (c.includes('email outbound') || c.includes('outbound email')) return 'EMAIL_OUTBOUND';
  if (c.includes('outbound call') || c.includes('outbond call') || c.includes('obc')) return 'OUTBOUND_CALL';
  if (c.includes('outbond') || c.includes('outbound')) {
    if (s.includes('email') || c.includes('email')) return 'EMAIL_OUTBOUND';
    return 'OUTBOUND_CALL';
  }
  if (c.includes('digilive') || c.includes('chat') || c.includes('live') || c.includes('myicon') || c.includes('dm')) return 'DIGILIVE';
  if (c.includes('socmed') || c.includes('sosmed') || c.includes('instagram') || c.includes('media')) return 'SOSMED';
  if (c.includes('email') || s.includes('email')) return 'EMAIL';
  if (c.includes('back office') || c.includes('back_office') || c.includes('bo') || c.includes('eskalasi')) return 'BACK_OFFICE';
  return 'INBOUND';
};

// Helper: Format duration seconds to HH:MM:SS or MM:SS (durasi bila ada pakai saja)
const formatDuration = (seconds) => {
  if (seconds === null || seconds === undefined || seconds === '' || seconds === 0 || seconds === '0') return '-';
  const sec = parseInt(seconds, 10);
  if (isNaN(sec) || sec <= 0) return '-';
  const hours = Math.floor(sec / 3600);
  const mins = Math.floor((sec % 3600) / 60);
  const remSec = sec % 60;
  if (hours > 0) {
    return `${String(hours).padStart(2, '0')}:${String(mins).padStart(2, '0')}:${String(remSec).padStart(2, '0')}`;
  }
  return `00:${String(mins).padStart(2, '0')}:${String(remSec).padStart(2, '0')}`;
};

// Helper: Format date time (YYYY-MM-DD HH:mm:ss)
const formatDateTime = (dtStr) => {
  if (!dtStr) return '-';
  try {
    const d = new Date(dtStr);
    if (isNaN(d.getTime())) return dtStr;
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    const hours = String(d.getHours()).padStart(2, '0');
    const minutes = String(d.getMinutes()).padStart(2, '0');
    const seconds = String(d.getSeconds()).padStart(2, '0');
    return `${year}-${month}-${day} ${hours}:${minutes}:${seconds}`;
  } catch {
    return dtStr;
  }
};

export const QASamplingWorksheet = () => {
  const navigate = useNavigate();
  const { user } = useAuth();
  const { showAlert, showToast } = useDialog();

  const userRole = (user?.role || '').toLowerCase();
  const isSupervisor = userRole === 'supervisor' || userRole === 'admin' || userRole === 'superadmin';
  const isTL = userRole === 'team_leader' || userRole === 'tl';
  const isTrainer = userRole === 'trainer' || userRole === 'trn';
  const isAgent = userRole === 'agent' || userRole === 'cso';
  const shouldHideQaIdentity = isTL || isTrainer || isAgent;
  const currentEvaluatorName = (user?.evaluator_name || user?.name || '').toUpperCase().trim();

  // Navigation & Sub-Tabs State
  const now = new Date();
  const currentRunningPeriod = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;

  // View Mode: For supervisor default to 'monitoring', can switch to 'audit' or 'worksheet'
  const [viewMode, setViewMode] = useState(isSupervisor ? 'monitoring' : 'worksheet');

  // Selected QA Evaluator for worksheet filtering (Supervisor can choose specific QA or 'all')
  const [selectedQaEvaluator, setSelectedQaEvaluator] = useState(isSupervisor ? 'all' : currentEvaluatorName);

  // Filters & State
  const [selectedMonth, setSelectedMonth] = useState(currentRunningPeriod);
  const [statusFilter, setStatusFilter] = useState('all');
  const [categoryFilter, setCategoryFilter] = useState('all');
  const [channelFilter, setChannelFilter] = useState('all');
  const [search, setSearch] = useState('');
  const [copiedId, setCopiedId] = useState(null);

  // Monitoring State (For Supervisor Real-Time)
  const [monitoringData, setMonitoringData] = useState({
    summary: {},
    evaluators: [],
    skipped_tickets: []
  });
  const [loadingMonitoring, setLoadingMonitoring] = useState(false);
  const [monitoringFilter, setMonitoringFilter] = useState('all'); // 'all' | 'in_progress' | 'assigned' | 'completed'
  const [monitoringSearch, setMonitoringSearch] = useState('');

  // Audit State (For Supervisor Date / Week Tracking & Abandoned Work Audit)
  const [auditData, setAuditData] = useState({
    summary: {},
    evaluators: [],
    weekly_matrix: [],
    dates_list: [],
    skipped_tickets: []
  });
  const [loadingAudit, setLoadingAudit] = useState(false);
  const [auditSubTab, setAuditSubTab] = useState('weekly'); // 'weekly' | 'daily' | 'findings' | 'skipped'
  const [auditSearch, setAuditSearch] = useState('');
  const [auditSkipReasonFilter, setAuditSkipReasonFilter] = useState('all');
  const [selectedDailyDate, setSelectedDailyDate] = useState('all');

  // Detail QA Monitoring & SOP Compliance State
  const [selectedDetailQa, setSelectedDetailQa] = useState(isSupervisor ? 'all' : currentEvaluatorName);
  const [detailTimeframe, setDetailTimeframe] = useState('all'); // 'all' | 'today' | 'this_week' | 'w1' | 'w2' | 'w3' | 'w4' | 'w5' | 'this_month' | 'custom'
  const [detailStartDate, setDetailStartDate] = useState('');
  const [detailEndDate, setDetailEndDate] = useState('');
  const [detailCategoryFilter, setDetailCategoryFilter] = useState('all');
  const [detailStatusFilter, setDetailStatusFilter] = useState('all');
  const [detailSearch, setDetailSearch] = useState('');
  const [detailTickets, setDetailTickets] = useState([]);
  const [detailPage, setDetailPage] = useState(1);
  const [detailPerPage, setDetailPerPage] = useState(15);
  const [detailQaMatrix, setDetailQaMatrix] = useState([]);
  const [detailStats, setDetailStats] = useState({});
  const [detailSopCompliance, setDetailSopCompliance] = useState(null);
  const [loadingDetail, setLoadingDetail] = useState(false);
  const [detailExporting, setDetailExporting] = useState(false);

  // Tickets & Stats (For Worksheet)
  const [tickets, setTickets] = useState([]);
  const [stats, setStats] = useState({
    target_quota: 370,
    total_bucket: 0,
    completed: 0,
    in_progress: 0,
    assigned: 0,
    skipped: 0,
    achievement_pct: 0.0
  });
  const [loading, setLoading] = useState(true);

  // QA Self-Service Duty Status State (Rule: QA Menentukan Kerja Sendiri)
  const [qaDutyStatus, setQaDutyStatus] = useState({
    is_on_duty: false,
    status: 'OFF_DAY',
    shift: 'Normal',
    today_assigned: 0,
    today_completed: 0,
    remaining_quota: 20
  });
  const [togglingDuty, setTogglingDuty] = useState(false);

  // Active Ticket Selection & Evaluation Form
  const [selectedTicket, setSelectedTicket] = useState(null);
  const [paramScores, setParamScores] = useState({}); // { [paramCode]: true (100) | false (0) }
  const [fcrValue, setFcrValue] = useState('YA');
  const [isBadRating, setIsBadRating] = useState(false);
  const [csatRating, setCsatRating] = useState(1);
  const [badRatingReason, setBadRatingReason] = useState('');
  const [evaluationNotes, setEvaluationNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [holding, setHolding] = useState(false);

  // Supervisor Real-Time Interactive Live Wallboard & Auto-Walk (Revision Item 6)
  const [autoScrollActive, setAutoScrollActive] = useState(true);
  const [autoScrollSpeed, setAutoScrollSpeed] = useState('normal'); // 'slow' (8s) | 'normal' (5s) | 'fast' (3s)
  const [isHoveredAutoScroll, setIsHoveredAutoScroll] = useState(false);
  const [monitoringViewType, setMonitoringViewType] = useState('grid'); // 'grid' | 'table'
  const [activeSpotlightIndex, setActiveSpotlightIndex] = useState(0);
  const [activeTickerIndex, setActiveTickerIndex] = useState(0);
  const monitoringScrollContainerRef = useRef(null);
  const spotlightItemRefs = useRef({});
  const selectedTicketRef = useRef(null);
  selectedTicketRef.current = selectedTicket;
  const myTicketsReqSeqRef = useRef(0);
  const detailTicketsReqSeqRef = useRef(0);
  const syncHandlerRef = useRef(null);

  // Auto-cycle loop for Live Wallboard spotlight and active evaluation carousel
  useEffect(() => {
    if (!autoScrollActive || isHoveredAutoScroll) return;

    const intervalMs = autoScrollSpeed === 'slow' ? 8000 : autoScrollSpeed === 'fast' ? 3000 : 5000;

    const intervalId = setInterval(() => {
      setActiveTickerIndex((prev) => prev + 1);
      setActiveSpotlightIndex((prev) => prev + 1);
    }, intervalMs);

    return () => clearInterval(intervalId);
  }, [autoScrollActive, autoScrollSpeed, isHoveredAutoScroll]);

  // Quota Request Modal (Rule 1 & Rule 3: QA Minta Tambahan Kuota Tiket)
  const [showQuotaRequestModal, setShowQuotaRequestModal] = useState(false);
  const [quotaRequestCount, setQuotaRequestCount] = useState(10);
  const [quotaRequestReason, setQuotaRequestReason] = useState('Kuota harian/bulanan telah terpenuhi, mengajukan tambahan tiket untuk sampling mutu');
  const [submittingQuotaRequest, setSubmittingQuotaRequest] = useState(false);

  // Abandon Modal (Rule 2: Status Abandoned)
  const [showAbandonModal, setShowAbandonModal] = useState(false);
  const [abandonReason, setAbandonReason] = useState('Sesi Terputus / Abandoned oleh Pelanggan');
  const [customAbandonReason, setCustomAbandonReason] = useState('');
  const [submittingAbandon, setSubmittingAbandon] = useState(false);

  // Skip Modal
  const [showSkipModal, setShowSkipModal] = useState(false);
  const [skipReason, setSkipReason] = useState('Recording Kosong / Silent Call');
  const [customSkipReason, setCustomSkipReason] = useState('');

  // Reassign Modal (Supervisor feature)
  const [showReassignModal, setShowReassignModal] = useState(false);
  const [reassignTicketTarget, setReassignTicketTarget] = useState(null);
  const [reassignForm, setReassignForm] = useState({
    to_evaluator: '',
    reason: 'Pemerataan Beban Sampling Mutu',
    reassigned_by: user?.name || 'Supervisor QA'
  });
  const [reassigning, setReassigning] = useState(false);

  // Dynamic daily target per QA (respects SPV configuration e.g. 15 tickets)
  const singleDailyTarget = Number(
    stats?.single_daily_target ||
    monitoringData?.summary?.single_daily_target ||
    qaDutyStatus?.daily_target ||
    (stats?.daily_composition ? Object.values(stats.daily_composition).reduce((a, b) => Number(a) + Number(b), 0) : 0) ||
    15
  );

  // Helper identifikasi metadata asal tarikan & tipe pelanggan tiket
  const getTicketSourceMetadata = (item) => {
    if (!item) return { source: 'ICRM', bakuType: 'ICRM', bakuLabel: 'iCRM', bakuId: null, ichatId: null, omniId: null, icrmId: null, isPelanggan: false, idpel: null, isDigilive: false };

    const hashtag = String(item.hashtag || '');
    let ichatId = item.ichat_ticket_id || item.ichat_id || null;
    let omniId = item.omni_ticket_id || item.omni_id || null;
    let icrmId = item.icrm_ticket_id || item.icrm_id || null;
    if (!item.icrm_ticket_id && icrmId && !isValidIcrm(icrmId)) icrmId = null;

    let idpel = item.customer_idpel || item.id_pelanggan || null;
    if (idpel && (String(idpel).trim() === '' || String(idpel).trim() === '-' || String(idpel).trim() === '0' || String(idpel).toUpperCase().includes('NON'))) {
      idpel = null;
    }
    let isPelanggan = String(item.customer_type || '').toUpperCase().trim() === 'PELANGGAN' || Boolean(idpel);

    if (!ichatId) {
      const m = hashtag.match(/#ICHAT:([A-Za-z0-9_\-]+)/);
      if (m) ichatId = m[1];
    }
    if (!omniId) {
      const m = hashtag.match(/#OMNI:([A-Za-z0-9_\-]+)/);
      if (m) omniId = m[1];
    }
    if (!icrmId) {
      const m = hashtag.match(/#ICRM:([A-Za-z0-9_\-]+)/);
      if (m && m[1] && isValidIcrm(m[1])) icrmId = m[1];
    }
    if (!icrmId && item.notes) {
      const mNote = String(item.notes).match(/Ref\s+iCRM:\s*([A-Za-z0-9_\-]+)/i);
      if (mNote && mNote[1] && isValidIcrm(mNote[1])) icrmId = mNote[1];
    }
    if (!icrmId) {
      const textToScan = [item.notes, item.summary, item.issue_description, item.note, item.Note].filter(Boolean).join(' ');
      const mDirect = textToScan.match(/\b(R[0-9A-Z]{7,12})\b/i);
      if (mDirect && mDirect[1] && isValidIcrm(mDirect[1])) {
        icrmId = mDirect[1].toUpperCase();
      }
    }
    if (!icrmId && item.source_ca && isValidIcrm(item.source_ca)) {
      icrmId = item.source_ca;
    }
    if (!icrmId && item.raw_ticket_id && isValidIcrm(item.raw_ticket_id) && item.raw_ticket_id !== item.ticket_id) {
      icrmId = item.raw_ticket_id;
    }
    if (!idpel) {
      const m = hashtag.match(/#PELANGGAN:([A-Za-z0-9_\-]+)/);
      if (m) {
        idpel = m[1];
        isPelanggan = true;
      }
    }
    if (!idpel && hashtag.includes('#NON_PELANGGAN')) {
      isPelanggan = false;
      idpel = null;
    }

    // Validasi ketat ID Pelanggan: Hilangkan jika dummy, "-", atau mengandung "NON"
    if (idpel && (String(idpel).trim() === '' || String(idpel).trim() === '-' || String(idpel).toUpperCase().includes('NON'))) {
      idpel = null;
      isPelanggan = false;
    }

    if (!ichatId && item.source_ca && String(item.source_ca).startsWith('ICHAT_')) {
      ichatId = String(item.source_ca).replace(/^ICHAT_/, '');
    }
    if (!omniId && item.source_ca && item.source_ca !== item.ticket_id && !String(item.source_ca).startsWith('ICHAT_') && !isValidIcrm(item.source_ca)) {
      omniId = item.source_ca;
    }

    const channelName = String(item.channel || item.platform_name || '').toUpperCase();
    const isSocmed = channelName.includes('SOCMED') || channelName.includes('SOSMED');
    const isDigilive = !isSocmed && (item.is_digilive ?? (channelName.includes('DIGILIVE') || channelName.includes('CHAT') || !!ichatId));

    let bakuType = item.baku_type;
    let bakuId = item.baku_id;
    let bakuLabel = item.baku_label;

    if (!bakuType) {
      if (isDigilive) {
        if (ichatId) {
          bakuType = 'ICHAT';
          bakuId = ichatId;
          bakuLabel = 'iChat';
        } else if (omniId) {
          bakuType = 'OMNI';
          bakuId = omniId;
          bakuLabel = 'Omni';
        } else {
          bakuType = 'ICRM';
          bakuId = item.ticket_id || icrmId;
          bakuLabel = 'iCRM';
        }
      } else if (isSocmed && (omniId || item.tarikan_source === 'OMNI' || hashtag.includes('#OMNI'))) {
        bakuType = 'OMNI';
        bakuId = omniId || item.ticket_id;
        bakuLabel = 'Omni';
      } else {
        bakuType = 'ICRM';
        bakuId = icrmId || item.ticket_id;
        bakuLabel = 'iCRM';
      }
    }
    if (!bakuId) bakuId = item.ticket_id;

    // Aturan Eksklusif (Mutual Exclusivity):
    // Jika tiket adalah iChat, maka JANGAN ada Omni.
    // Jika tiket adalah Omni, maka JANGAN ada iChat.
    // Jika tiket adalah Socmed, iChat HARUS null (iChat eksklusif MyIcon+ Live Chat).
    // Jika tiket adalah kanal non-Digilive / non-Omni (iCRM), maka tidak ada iChat maupun Omni.
    if (bakuType === 'ICHAT') {
      omniId = null;
    } else if (bakuType === 'OMNI') {
      ichatId = null;
    } else {
      ichatId = null;
      omniId = null;
    }
    if (isSocmed) {
      ichatId = null;
    }

    if (icrmId === bakuId) {
      icrmId = null;
    }

    let source = bakuType || (ichatId ? 'ICHAT' : (omniId ? 'OMNI' : 'ICRM'));

    return { source, bakuType, bakuLabel, bakuId, ichatId, omniId, icrmId, isPelanggan, idpel, isDigilive };
  };

  // -------------------------------------------------------------------------
  // Export Excel & PDF (Revision Item 7)
  // -------------------------------------------------------------------------
  const handleExportExcel = () => {
    try {
      if (!tickets || tickets.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket sampling untuk diunduh.', type: 'warning' });
        return;
      }

      const rows = tickets.map((t, idx) => {
        const meta = getTicketSourceMetadata(t);
        return {
          'No': idx + 1,
          'ID Tiket (Baku)': meta.bakuId || t.ticket_id || '-',
          'Tipe Baku': meta.bakuLabel || '-',
          'Ref iChat': meta.ichatId || '-',
          'Ref Omni': meta.omniId || '-',
          'Ref iCRM': meta.icrmId || '-',
          'Asal Tarikan': meta.source === 'ICHAT' ? 'iChat (MyIcon+)' : meta.source === 'OMNI' ? 'Omni' : 'iCRM',
          'Tipe Pelanggan': meta.isPelanggan ? 'Pelanggan' : 'Non-Pelanggan',
          'ID Pelanggan (IDPEL)': meta.idpel || '-',
          'Kanal': t.channel || '-',
          'Nama Agent': formatAgentName(t.agent_name),
          'NIK Agent': t.agent_nik || '-',
          'Site': t.agent_site || 'Semarang',
          'Status': t.status_label || t.status || '-',
          'Nilai CA': t.score_ca !== null && t.score_ca !== undefined ? t.score_ca : '-',
          'FCR': t.fcr || '-',
          'Bad Rating': t.is_bad_rating ? `YA (CSAT ${t.csat_rating || 1}★)` : 'TIDAK',
          'Alasan Bad Rating': t.bad_rating_reason || '-',
          'QA Evaluator': shouldHideQaIdentity ? 'QA Evaluator (Terproteksi)' : (t.evaluator_name || '-'),
          'Kategori': t.category_name || '-',
          'Sub Kategori': t.sub_category_name || '-',
          'Nama Pelanggan': t.customer_name || '-',
          'No Telp Pelanggan': t.customer_phone || '-',
          'Durasi (Detik)': t.transaction_duration_seconds || 0,
          'Tgl Transaksi': t.transaction_at || '-',
          'Tgl Distribusi': t.assigned_date_formatted || t.assigned_at || '-',
          'Selesai Pada': t.completed_at || '-',
          'Catatan QA': t.notes || '-'
        };
      });

      const worksheet = XLSX.utils.json_to_sheet(rows);
      const workbook = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(workbook, worksheet, 'Lembar Sampling QA');

      worksheet['!cols'] = [
        { wch: 6 }, { wch: 16 }, { wch: 16 }, { wch: 22 }, { wch: 20 },
        { wch: 16 }, { wch: 20 }, { wch: 14 }, { wch: 22 }, { wch: 14 },
        { wch: 12 }, { wch: 14 }, { wch: 10 }, { wch: 8 }, { wch: 16 },
        { wch: 24 }, { wch: 22 }, { wch: 18 }, { wch: 20 }, { wch: 20 },
        { wch: 16 }, { wch: 12 }, { wch: 18 }, { wch: 14 }, { wch: 18 },
        { wch: 30 }
      ];

      const fileName = `DigiQA_Lembar_Sampling_${selectedMonth}_${selectedQaEvaluator === 'all' ? 'All_QA' : (shouldHideQaIdentity ? 'Protected' : selectedQaEvaluator.replace(/\s+/g, '_'))}.xlsx`;
      XLSX.writeFile(workbook, fileName);
      showToast(`✓ File Excel berhasil diunduh: ${fileName}`);
    } catch (err) {
      console.error('Export Excel error:', err);
      showAlert({ title: 'Gagal Download Excel', message: err.message, type: 'error' });
    }
  };

  const handleExportPDF = () => {
    try {
      if (!tickets || tickets.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket sampling untuk diunduh.', type: 'warning' });
        return;
      }

      const doc = new jsPDF('landscape');

      doc.setFontSize(13);
      doc.setTextColor(15, 39, 68);
      doc.text('LAPORAN LEMBAR KERJA SAMPLING & MUTU QA', 14, 15);

      doc.setFontSize(9);
      doc.setTextColor(100, 116, 139);
      doc.text(`Periode: ${selectedMonth} | Evaluator: ${shouldHideQaIdentity ? 'Terproteksi (Blind Audit)' : (selectedQaEvaluator === 'all' ? 'Semua QA' : selectedQaEvaluator)} | Total Tiket: ${tickets.length} | Diunduh: ${new Date().toLocaleString('id-ID')}`, 14, 21);

      const tableRows = tickets.slice(0, 150).map((t, idx) => [
        idx + 1,
        t.ticket_id || '-',
        t.channel || '-',
        formatAgentName(t.agent_name),
        t.agent_nik || '-',
        t.status_label || t.status || '-',
        t.score_ca !== null && t.score_ca !== undefined ? `${t.score_ca}` : '-',
        t.fcr || '-',
        t.is_bad_rating ? `YA (${t.csat_rating || 1}★)` : 'TIDAK',
        shouldHideQaIdentity ? 'Terproteksi' : (t.evaluator_name ? t.evaluator_name.split(' ')[0] : '-'),
        t.category_name ? `${t.category_name}${t.sub_category_name && t.sub_category_name !== '-' ? ` - ${t.sub_category_name}` : ''}` : '-',
        t.completed_at ? t.completed_at.split(' ')[0] : (t.assigned_date_formatted || '-')
      ]);

      doc.autoTable({
        startY: 25,
        head: [['No', 'ID Tiket', 'Kanal', 'Nama Agent', 'NIK', 'Status', 'CA', 'FCR', 'Bad Rating', 'QA', 'Kategori', 'Tanggal']],
        body: tableRows,
        theme: 'striped',
        headStyles: { fillColor: [15, 39, 68], textColor: 255, fontSize: 8, fontStyle: 'bold' },
        bodyStyles: { fontSize: 7.5, textColor: [30, 41, 59] },
        alternateRowStyles: { fillColor: [248, 250, 252] },
        styles: { cellPadding: 2 }
      });

      const fileName = `DigiQA_Lembar_Sampling_${selectedMonth}.pdf`;
      doc.save(fileName);
      showToast(`✓ File PDF berhasil diunduh: ${fileName}`);
    } catch (err) {
      console.error('Export PDF error:', err);
      showAlert({ title: 'Gagal Download PDF', message: err.message, type: 'error' });
    }
  };

  // -------------------------------------------------------------------------
  // Export Detail QA & Sentralisasi SPV (Excel & PDF) with Verification Columns
  // -------------------------------------------------------------------------
  const handleExportDetailExcel = () => {
    try {
      if (!detailTickets || detailTickets.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket evaluasi QA untuk diunduh pada filter ini.', type: 'warning' });
        return;
      }

      setDetailExporting(true);
      const workbook = XLSX.utils.book_new();

      // 1. PRIMARY SHEET (Sheet 1): Full Detailed Tickets List (All QA or Per QA)
      const rows = detailTickets.map((t, idx) => {
        const meta = getTicketSourceMetadata(t);
        return {
          'No': idx + 1,
          'ID Tiket (Baku)': meta.bakuId || t.ticket_id || '-',
          'Tipe Baku': meta.bakuLabel || '-',
          'Ref iChat': meta.ichatId || '-',
          'Ref Omni': meta.omniId || '-',
          'Ref iCRM': meta.icrmId || '-',
          'Asal Tarikan': meta.source === 'ICHAT' ? 'iChat (MyIcon+)' : meta.source === 'OMNI' ? 'Omni' : 'iCRM',
          'Tipe Pelanggan': meta.isPelanggan ? 'Pelanggan' : 'Non-Pelanggan',
          'ID Pelanggan (IDPEL)': meta.idpel || '-',
          'IDCA': t.idca || '-',
          'Kanal': t.channel || '-',
          'Platform': t.platform_name || '-',
          'Nama Agent (CSO)': formatAgentName(t.agent_name),
          'NIK Agent': t.agent_nik || '-',
          'Site': t.site_name || t.agent_site || 'Semarang',
          'Kategori': t.category_name || '-',
          'Sub Kategori': t.sub_category_name || '-',
          'Durasi (Detik)': t.transaction_duration_seconds || 0,
          'Durasi (Format)': formatDuration(t.transaction_duration_seconds),
          'Nilai CA': t.score_ca !== null && t.score_ca !== undefined ? t.score_ca : '-',
          'FCR': t.fcr || '-',
          'Bad Rating': t.is_bad_rating ? `YA (CSAT ${t.csat_rating || 1}★)` : 'TIDAK',
          'Alasan Bad Rating': t.bad_rating_reason || '-',
          'Status Pengerjaan': t.status_label || t.status || '-',
          'QA Evaluator': shouldHideQaIdentity ? 'QA Evaluator (Terproteksi)' : (t.evaluator_name || (selectedDetailQa !== 'all' ? selectedDetailQa : '-')),
          'Nama Pelanggan': t.customer_name || '-',
          'No Telp Pelanggan': t.customer_phone || '-',
          'Tgl Transaksi': t.transaction_at || '-',
          'Tgl Ditugaskan': t.assigned_date_formatted || t.assigned_at || '-',
          'Mulai Dinilai': t.started_at || '-',
          'Selesai Dinilai': t.completed_at || '-',
          'Catatan Evaluasi QA': t.notes || '-',
          'Rekomendasi QA': t.recommendation || t.recommendation_note || '-'
        };
      });

      const wsTickets = XLSX.utils.json_to_sheet(rows);
      wsTickets['!cols'] = [
        { wch: 6 }, { wch: 16 }, { wch: 16 }, { wch: 22 }, { wch: 20 },
        { wch: 16 }, { wch: 20 }, { wch: 16 }, { wch: 14 }, { wch: 14 },
        { wch: 26 }, { wch: 16 }, { wch: 12 }, { wch: 16 }, { wch: 22 },
        { wch: 14 }, { wch: 14 }, { wch: 10 }, { wch: 8 }, { wch: 14 },
        { wch: 24 }, { wch: 16 }, { wch: 24 }, { wch: 20 }, { wch: 16 },
        { wch: 20 }, { wch: 16 }, { wch: 20 }, { wch: 20 }, { wch: 35 },
        { wch: 35 }
      ];

      const sheetName = selectedDetailQa === 'all'
        ? 'Tiket_Semua_QA'
        : `Tiket_${selectedDetailQa.replace(/[^a-zA-Z0-9]/g, '_').substring(0, 20)}`;
      XLSX.utils.book_append_sheet(workbook, wsTickets, sheetName);

      // 2. SECONDARY SHEET (Sheet 2): Rekap Matriks Kepatuhan SOP (Untuk Mode All QA)
      if (selectedDetailQa === 'all' && detailQaMatrix && detailQaMatrix.length > 0) {
        const matrixRows = detailQaMatrix.map((m, idx) => ({
          'No': idx + 1,
          'Nama QA Evaluator': m.evaluator_name,
          'Status Shift / Duty': m.duty_status || (m.is_online ? 'ON_DUTY' : 'STANDBY'),
          'Kesiapan': m.is_online ? 'READY (ON DUTY)' : 'STANDBY / OFF',
          'Total Tiket': m.total_tickets || 0,
          'Tiket Selesai': m.completed_count || 0,
          'On Cek': m.in_progress_count || 0,
          'Pending / Antrean': (m.pending_count || 0) + (m.assigned_count || 0),
          'Dilewati (Skip)': m.skipped_count || 0,
          'Pencapaian (%)': `${m.achievement_pct || 0}%`,
          'Info (Tgt 6)': `${m.info_count || 0} / 6`,
          'Gangguan (Tgt 7)': `${m.gangguan_count || 0} / 7`,
          'Keluhan (Tgt 6)': `${m.keluhan_count || 0} / 6`,
          'Permohonan (Tgt 1)': `${m.permohonan_count || 0} / 1`,
          'Status Kepatuhan SOP': m.is_sop_compliant ? 'SESUAI SOP' : 'PROSES PEMENUHAN',
          'Rata-rata Skor CA': `${m.avg_score_ca || 0}%`,
          'FCR Rate': `${m.fcr_rate || 100}%`
        }));

        const wsMatrix = XLSX.utils.json_to_sheet(matrixRows);
        wsMatrix['!cols'] = [
          { wch: 6 }, { wch: 28 }, { wch: 20 }, { wch: 18 }, { wch: 12 },
          { wch: 14 }, { wch: 10 }, { wch: 16 }, { wch: 14 }, { wch: 14 },
          { wch: 14 }, { wch: 16 }, { wch: 14 }, { wch: 18 }, { wch: 22 },
          { wch: 18 }, { wch: 14 }
        ];
        XLSX.utils.book_append_sheet(workbook, wsMatrix, 'Rekap Kepatuhan SOP');
      }

      const qaTag = (selectedDetailQa === 'all' ? 'Semua_QA' : selectedDetailQa).replace(/\s+/g, '_');
      const timeTag = detailTimeframe || 'all';
      const fileName = `DigiQA_Tiket_Sampling_${qaTag}_${selectedMonth}.xlsx`;
      XLSX.writeFile(workbook, fileName);
      showToast(`✓ File Excel ${selectedDetailQa === 'all' ? `Semua Tiket Sampling (${rows.length} Tiket All QA)` : `Tiket Sampling ${selectedDetailQa}`} berhasil diunduh`);
    } catch (err) {
      console.error('Export Detail Excel error:', err);
      showAlert({ title: 'Gagal Download Excel', message: err.message, type: 'error' });
    } finally {
      setDetailExporting(false);
    }
  };

  const handleExportDetailPDF = () => {
    try {
      if (!detailTickets || detailTickets.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket evaluasi QA untuk diunduh pada filter ini.', type: 'warning' });
        return;
      }

      const doc = new jsPDF('landscape');
      const timeLabel = detailTimeframe === 'today' ? 'Hari Ini (Daily)' :
        detailTimeframe === 'this_week' ? 'Minggu Ini' :
          detailTimeframe.startsWith('w') ? `Minggu ${detailTimeframe.toUpperCase()}` :
            detailTimeframe === 'this_month' ? 'Bulan Ini' :
              detailTimeframe === 'custom' ? `${detailStartDate || 'Awal'} s/d ${detailEndDate || 'Akhir'}` : 'Semua Periode';

      if (selectedDetailQa === 'all') {
        // Mode All QA: Detail Tiket Sampling Seluruh Evaluator QA
        doc.setFontSize(13);
        doc.setTextColor(15, 39, 68);
        doc.text('LAPORAN DETAIL EVALUASI SAMPLING TIM QA (SEMUA EVALUATOR)', 14, 13);

        doc.setFontSize(8);
        doc.setTextColor(71, 85, 105);
        doc.text(`Site: Semarang | Periode: ${selectedMonth} | Total Tiket: ${detailTickets.length} Tiket | Total Evaluator: ${detailQaMatrix?.length || 5} QA | Diunduh: ${new Date().toLocaleString('id-ID')}`, 14, 18);

        // Tabel Utama: Rincian Tiket Sampling Semua QA
        const tableRows = detailTickets.map((t, idx) => [
          idx + 1,
          t.ticket_id || '-',
          t.channel || '-',
          formatAgentName(t.agent_name),
          t.agent_nik || '-',
          t.category_name ? `${t.category_name}${t.sub_category_name && t.sub_category_name !== '-' ? ` - ${t.sub_category_name}` : ''}` : '-',
          formatDuration(t.transaction_duration_seconds),
          t.status_label || t.status || '-',
          t.score_ca !== null && t.score_ca !== undefined ? `${t.score_ca}` : '-',
          t.fcr || '-',
          shouldHideQaIdentity ? 'Terproteksi' : (t.evaluator_name ? t.evaluator_name.split(' ')[0] : '-'),
          (t.notes || t.recommendation || '-').substring(0, 35) + ((t.notes || t.recommendation || '').length > 35 ? '...' : ''),
          t.completed_at ? t.completed_at.split(' ')[0] : (t.assigned_date_formatted || '-')
        ]);

        doc.autoTable({
          startY: 22,
          head: [['No', 'ID Tiket', 'Kanal', 'Nama Agent', 'NIK', 'Kategori', 'Durasi', 'Status', 'CA', 'FCR', 'QA Evaluator', 'Catatan & Rekomendasi', 'Tanggal']],
          body: tableRows,
          theme: 'striped',
          headStyles: { fillColor: [15, 39, 68], textColor: 255, fontSize: 7.5, fontStyle: 'bold' },
          bodyStyles: { fontSize: 6.5, textColor: [30, 41, 59] },
          alternateRowStyles: { fillColor: [248, 250, 252] },
          styles: { cellPadding: 1.5 }
        });

        // Tabel Kedua: Matriks Kepatuhan SOP (jika ada)
        if (detailQaMatrix && detailQaMatrix.length > 0) {
          const nextY = doc.lastAutoTable.finalY + 8;
          doc.setFontSize(10);
          doc.setTextColor(15, 39, 68);
          doc.text('Ringkasan Matriks Kepatuhan SOP Tim QA:', 14, nextY);

          const matrixRows = detailQaMatrix.map((m, idx) => [
            idx + 1,
            m.evaluator_name,
            m.duty_status || (m.is_online ? 'ON_DUTY' : 'STANDBY'),
            `${m.completed_count}/${m.total_tickets}`,
            `${m.achievement_pct}%`,
            `${m.info_count}/6`,
            `${m.gangguan_count}/7`,
            `${m.keluhan_count}/6`,
            `${m.permohonan_count}/1`,
            m.is_sop_compliant ? 'SESUAI' : 'PROSES',
            `${m.avg_score_ca}%`,
            `${m.fcr_rate}%`
          ]);

          doc.autoTable({
            startY: nextY + 3,
            head: [['No', 'QA Evaluator', 'Status', 'Selesai/Tgt', 'Prog %', 'Info (6)', 'Gangguan (7)', 'Keluhan (6)', 'Permohonan (1)', 'Status SOP', 'Rata CA', 'FCR']],
            body: matrixRows,
            theme: 'striped',
            headStyles: { fillColor: [30, 41, 59], textColor: 255, fontSize: 7, fontStyle: 'bold' },
            bodyStyles: { fontSize: 6.5, textColor: [30, 41, 59] },
            alternateRowStyles: { fillColor: [248, 250, 252] },
            styles: { cellPadding: 1.5 }
          });
        }

        const fileName = `DigiQA_Tiket_Sampling_Semua_QA_${selectedMonth}.pdf`;
        doc.save(fileName);
        showToast(`✓ File PDF Semua Tiket Sampling berhasil diunduh: ${fileName}`);
      } else {
        // Mode Per QA PDF
        doc.setFontSize(14);
        doc.setTextColor(15, 39, 68);
        doc.text(`LAPORAN DETAIL EVALUASI QA: ${selectedDetailQa.toUpperCase()}`, 14, 14);

        doc.setFontSize(8.5);
        doc.setTextColor(71, 85, 105);
        const compStatus = detailSopCompliance ? (detailSopCompliance.is_compliant ? 'SESUAI SOP (6 Info, 7 Gangguan, 6 Keluhan, 1 Permohonan)' : 'PROSES PEMENUHAN SOP') : '-';
        const avgCa = detailSopCompliance ? `${detailSopCompliance.avg_score_ca}%` : '-';
        const fcrRate = detailSopCompliance ? `${detailSopCompliance.fcr_rate}%` : '-';

        doc.text(`Periode: ${selectedMonth} | Filter Waktu: ${timeLabel} | Total Tiket: ${detailTickets.length} | Diunduh: ${new Date().toLocaleString('id-ID')}`, 14, 20);
        doc.text(`Kepatuhan SOP: ${compStatus} | Rata-rata CA: ${avgCa} | FCR Rate: ${fcrRate}`, 14, 25);

        const tableRows = detailTickets.map((t, idx) => [
          idx + 1,
          t.ticket_id || '-',
          t.channel || '-',
          formatAgentName(t.agent_name),
          t.agent_nik || '-',
          t.category_name ? `${t.category_name}${t.sub_category_name && t.sub_category_name !== '-' ? ` - ${t.sub_category_name}` : ''}` : '-',
          formatDuration(t.transaction_duration_seconds),
          t.status_label || t.status || '-',
          t.score_ca !== null && t.score_ca !== undefined ? `${t.score_ca}` : '-',
          t.fcr || '-',
          shouldHideQaIdentity ? 'Terproteksi' : (t.evaluator_name ? t.evaluator_name.split(' ')[0] : selectedDetailQa),
          (t.notes || t.recommendation || '-').substring(0, 40) + ((t.notes || t.recommendation || '').length > 40 ? '...' : ''),
          t.completed_at ? t.completed_at.split(' ')[0] : (t.assigned_date_formatted || '-')
        ]);

        doc.autoTable({
          startY: 29,
          head: [['No', 'ID Tiket', 'Kanal', 'Nama Agent', 'NIK', 'Kategori', 'Durasi', 'Status', 'CA', 'FCR', 'QA Evaluator', 'Catatan & Rekomendasi', 'Tanggal']],
          body: tableRows,
          theme: 'striped',
          headStyles: { fillColor: [15, 39, 68], textColor: 255, fontSize: 7.5, fontStyle: 'bold' },
          bodyStyles: { fontSize: 7, textColor: [30, 41, 59] },
          alternateRowStyles: { fillColor: [248, 250, 252] },
          styles: { cellPadding: 1.8 }
        });

        const qaTag = selectedDetailQa.replace(/\s+/g, '_');
        const fileName = `DigiQA_Tiket_Sampling_${qaTag}_${selectedMonth}.pdf`;
        doc.save(fileName);
        showToast(`✓ File PDF Evaluator berhasil diunduh: ${fileName}`);
      }
    } catch (err) {
      console.error('Export Detail PDF error:', err);
      showAlert({ title: 'Gagal Download PDF', message: err.message, type: 'error' });
    }
  };

  // -------------------------------------------------------------------------
  // Fetch Functions
  // -------------------------------------------------------------------------

  // Fetch Supervisor Monitoring Data (Silent background reload option)
  const fetchMonitoringData = async (silent = false) => {
    if (!isSupervisor) return;
    try {
      if (!silent && (!monitoringData.evaluators || monitoringData.evaluators.length === 0)) {
        setLoadingMonitoring(true);
      }
      const res = await api.getSamplingQaMonitoring(selectedMonth);
      if (res && res.success) {
        setMonitoringData({
          summary: res.summary || {},
          evaluators: res.evaluators || [],
          skipped_tickets: res.skipped_tickets || []
        });
      }
    } catch (err) {
      console.error('Error fetching QA monitoring data:', err);
    } finally {
      if (!silent) setLoadingMonitoring(false);
    }
  };

  // Fetch Supervisor Audit & Date/Week Performance Data
  const fetchAuditData = async (silent = false) => {
    if (!isSupervisor) return;
    try {
      if (!silent && (!auditData.evaluators || auditData.evaluators.length === 0)) {
        setLoadingAudit(true);
      }
      const res = await api.getSamplingQaAuditPerformance(selectedMonth);
      if (res && res.success) {
        setAuditData({
          summary: res.summary || {},
          evaluators: res.evaluators || [],
          weekly_matrix: res.weekly_matrix || [],
          dates_list: res.dates_list || [],
          skipped_tickets: res.skipped_tickets || []
        });
      }
    } catch (err) {
      console.error('Error fetching QA audit data:', err);
    } finally {
      if (!silent) setLoadingAudit(false);
    }
  };

  // Fetch QA Detail Tickets (For Dedicated QA Monitoring & SOP Compliance View)
  const fetchQaDetailTickets = async (silent = false) => {
    const reqId = ++detailTicketsReqSeqRef.current;
    try {
      if (!silent && detailTickets.length === 0) {
        setLoadingDetail(true);
      }
      let evaluatorParam = undefined;
      if (isSupervisor) {
        evaluatorParam = selectedDetailQa !== 'all' ? selectedDetailQa : undefined;
      } else {
        evaluatorParam = currentEvaluatorName;
      }

      const params = {
        period: selectedMonth,
        evaluator: evaluatorParam,
        timeframe: detailTimeframe !== 'all' && detailTimeframe !== 'custom' ? detailTimeframe : undefined,
        week: ['w1', 'w2', 'w3', 'w4', 'w5'].includes(detailTimeframe) ? detailTimeframe.toUpperCase() : undefined,
        start_date: detailTimeframe === 'custom' && detailStartDate ? detailStartDate : undefined,
        end_date: detailTimeframe === 'custom' && detailEndDate ? detailEndDate : undefined,
        category: detailCategoryFilter !== 'all' ? detailCategoryFilter : undefined,
        status: detailStatusFilter !== 'all' ? detailStatusFilter : undefined,
        search: detailSearch.trim() || undefined,
        per_page: 500
      };

      const res = await api.getSamplingBucketTickets(params);
      if (reqId !== detailTicketsReqSeqRef.current) return;
      if (res && res.success) {
        setDetailTickets(res.data || []);
        setDetailStats(res.stats || {});
        setDetailSopCompliance(res.sop_compliance || null);
        setDetailQaMatrix(res.qa_matrix || []);
      }
    } catch (err) {
      console.error('Error fetching QA detail tickets:', err);
    } finally {
      if (!silent && reqId === detailTicketsReqSeqRef.current) setLoadingDetail(false);
    }
  };

  // Fetch Assigned Tickets for Worksheet
  const fetchMyTickets = async (autoSelectId = null, silent = false) => {
    const reqId = ++myTicketsReqSeqRef.current;
    try {
      if (!silent && (!tickets || tickets.length === 0)) {
        setLoading(true);
      }

      let evaluatorParam = undefined;
      if (isSupervisor) {
        evaluatorParam = selectedQaEvaluator !== 'all' ? selectedQaEvaluator : undefined;
      } else {
        evaluatorParam = currentEvaluatorName;
      }

      const res = await api.getSamplingBucketTickets({
        period: selectedMonth,
        evaluator: evaluatorParam,
        status: statusFilter === 'all' ? undefined : statusFilter,
        category: categoryFilter !== 'all' ? categoryFilter : undefined,
        channel: channelFilter !== 'all' ? channelFilter : undefined,
        search: search.trim() || undefined,
        per_page: 200
      });

      if (reqId !== myTicketsReqSeqRef.current) return;

      if (res && res.success) {
        const list = res.data || [];
        setTickets(list);
        if (res.stats) {
          setStats(res.stats);
        }
        if (res.qa_duty_status) {
          setQaDutyStatus(res.qa_duty_status);
        }

        const currentSelected = selectedTicketRef.current;
        const currentInList = currentSelected ? list.find(t => t.id === currentSelected.id) : null;

        // Determine which ticket should be selected without overriding active user filter/selection on background sync
        if (autoSelectId) {
          const found = list.find(t => t.id === autoSelectId);
          if (found) {
            initTicketForm(found, false);
          }
        } else if (silent) {
          if (currentInList) {
            setSelectedTicket(currentInList);
          } else if (!currentSelected && list.length > 0) {
            const inProgress = list.find(t => t.status === 'IN_PROGRESS');
            const nextUncompleted = list.find(t => t.status === 'ASSIGNED' || t.status === 'PENDING');
            initTicketForm(inProgress || nextUncompleted || list[0], false);
          }
        } else {
          const inProgress = list.find(t => t.status === 'IN_PROGRESS');
          if (currentInList && currentSelected.status !== 'COMPLETED' && currentSelected.status !== 'SKIPPED') {
            setSelectedTicket(currentInList);
          } else if (inProgress && (!currentSelected || currentSelected.status === 'COMPLETED' || currentSelected.status === 'SKIPPED')) {
            initTicketForm(inProgress, false);
          } else if (list.length > 0 && (!currentSelected || !currentInList)) {
            const nextUncompleted = inProgress || list.find(t => t.status === 'ASSIGNED' || t.status === 'PENDING') || list[0];
            initTicketForm(nextUncompleted, false);
          }
        }
      }
    } catch (err) {
      console.error('Error fetching QA sampling tickets:', err);
    } finally {
      if (!silent && reqId === myTicketsReqSeqRef.current) setLoading(false);
    }
  };

  // Initial and reactive data fetching
  useEffect(() => {
    if (isSupervisor) {
      fetchMonitoringData();
      fetchAuditData();
    } else {
      setViewMode('worksheet');
      if (currentEvaluatorName && selectedQaEvaluator === 'all') {
        setSelectedQaEvaluator(currentEvaluatorName);
      }
      if (currentEvaluatorName && selectedDetailQa === 'all') {
        setSelectedDetailQa(currentEvaluatorName);
      }
    }
  }, [selectedMonth, isSupervisor, currentEvaluatorName]);

  useEffect(() => {
    fetchMyTickets();
  }, [selectedMonth, selectedQaEvaluator, statusFilter, categoryFilter, channelFilter, search]);

  // Reactive fetch for detail QA tickets when in detail_qa view
  useEffect(() => {
    setDetailPage(1);
    if (viewMode === 'detail_qa') {
      fetchQaDetailTickets();
    }
  }, [selectedMonth, selectedDetailQa, detailTimeframe, detailStartDate, detailEndDate, detailCategoryFilter, detailStatusFilter, detailSearch, viewMode]);

  // Live Auto-Refresh Listener (menggunakan ref agar filter aktif, pencarian, & selectedTicket tidak pernah stale)
  syncHandlerRef.current = () => {
    if (isSupervisor) {
      fetchMonitoringData(true);
      fetchAuditData(true);
    }
    if (viewMode === 'detail_qa') {
      fetchQaDetailTickets(true);
    }
    fetchMyTickets(null, true);
  };

  useEffect(() => {
    const onDataRefresh = () => {
      syncHandlerRef.current?.();
    };
    window.addEventListener('digiqa:data_refresh', onDataRefresh);
    return () => window.removeEventListener('digiqa:data_refresh', onDataRefresh);
  }, []);

  useEscapeKey(() => {
    if (showQuotaRequestModal) {
      if (!submittingQuotaRequest) setShowQuotaRequestModal(false);
    } else if (showAbandonModal) {
      if (!submittingAbandon) setShowAbandonModal(false);
    } else if (showSkipModal) {
      setShowSkipModal(false);
    } else if (showReassignModal) {
      if (!reassigning) setShowReassignModal(false);
    }
  }, showQuotaRequestModal || showAbandonModal || showSkipModal || showReassignModal);

  // Handle Switch to QA Worksheet from Monitoring Card, Audit Card, or Detail View
  const handleOpenQaWorksheet = (qaName, ticketId = null) => {
    setSelectedQaEvaluator(qaName);
    setViewMode('worksheet');
    if (ticketId) {
      fetchMyTickets(ticketId, true);
    } else {
      setSelectedTicket(null);
    }
    showToast(`Membuka lembar kerja sampling QA: ${qaName}`);
  };

  // Handle Switch to Detail QA View
  const handleOpenDetailQa = (qaName) => {
    setSelectedDetailQa(qaName);
    setViewMode('detail_qa');
    showToast(`Membuka monitoring detail & SOP QA: ${qaName}`);
  };

  // Handle Ticket Selection & Init Form
  const initTicketForm = (ticket, shouldAutoStart = true) => {
    setSelectedTicket(ticket);
    const channelKey = normalizeChannelKey(ticket.channel, ticket.service_code || ticket.service_name || ticket.service?.name);
    const paramsList = OFFICIAL_PARAMETERS[channelKey] || OFFICIAL_PARAMETERS.INBOUND;

    const initScores = {};
    paramsList.forEach(p => {
      initScores[p.code] = true;
    });

    setParamScores(initScores);
    setFcrValue(ticket.fcr ? ticket.fcr.toUpperCase() : 'YA');
    setIsBadRating(Boolean(ticket.is_bad_rating));
    setCsatRating(ticket.csat_rating ? Number(ticket.csat_rating) : 1);
    setBadRatingReason(ticket.bad_rating_reason || '');
    setEvaluationNotes(ticket.notes || '');

    // If shouldAutoStart is true and ticket status is ASSIGNED, start it (IN_PROGRESS) ONLY IF ON DUTY
    const isCurrentQaOffDuty = !isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty;
    if (shouldAutoStart && ticket.status === 'ASSIGNED' && !isCurrentQaOffDuty) {
      setSelectedTicket(prev => prev ? { ...prev, status: 'IN_PROGRESS' } : null);
      setTickets(prev => prev.map(t => t.id === ticket.id ? { ...t, status: 'IN_PROGRESS' } : t));
      api.startSamplingAssignment(ticket.id).then(() => {
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }).catch(() => { });
    }
  };

  const handleSelectTicket = (ticket) => {
    // If ticket was PENDING (Ditunda), don't force auto-start immediately until QA resumes or edits
    if (ticket.status === 'PENDING') {
      initTicketForm(ticket, false);
    } else {
      initTicketForm(ticket, true);
    }
  };

  // Hold / Pause Ticket Evaluation
  const handleHoldTicket = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat mengubah status tiket saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    setHolding(true);
    try {
      const res = await api.holdSamplingAssignment(selectedTicket.id);
      if (res?.success) {
        showToast(`Tiket #${selectedTicket.ticket_id} ditunda.`);
        setSelectedTicket(prev => prev ? { ...prev, status: 'PENDING' } : null);
        setTickets(prev => prev.map(t => t.id === selectedTicket.id ? { ...t, status: 'PENDING' } : t));
        fetchMyTickets(selectedTicket.id, true);
        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menunda penilaian tiket', 'error');
      }
    } catch (err) {
      showToast('Gagal menunda penilaian tiket', 'error');
    } finally {
      setHolding(false);
    }
  };

  // Resume / Start Ticket Evaluation
  const handleResumeTicket = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat memulai pengerjaan tiket saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    try {
      const res = await api.startSamplingAssignment(selectedTicket.id);
      if (res?.success) {
        showToast(`Melanjutkan tiket #${selectedTicket.ticket_id}.`);
        setSelectedTicket(prev => prev ? { ...prev, status: 'IN_PROGRESS' } : null);
        setTickets(prev => prev.map(t => t.id === selectedTicket.id ? { ...t, status: 'IN_PROGRESS' } : t));
        fetchMyTickets(selectedTicket.id, true);
        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (err) {
      showToast('Gagal memulai penilaian tiket', 'error');
    }
  };

  // Reopen Ticket Evaluation (SLA 7 Hari / Reopen)
  const handleReopenTicket = async (ticketToReopen = null) => {
    const target = ticketToReopen || selectedTicket;
    if (!target) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat me-reopen atau mengerjakan tiket saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    try {
      const res = await api.reopenSamplingAssignment(target.id, 'Reopen pengerjaan tiket oleh QA/SPV');
      if (res?.success) {
        showToast(`Tiket #${target.ticket_id} di-reopen.`);
        setSelectedTicket(prev => prev && prev.id === target.id ? { ...prev, status: 'IN_PROGRESS', is_checked: false } : prev);
        setTickets(prev => prev.map(t => t.id === target.id ? { ...t, status: 'IN_PROGRESS', is_checked: false } : t));
        fetchMyTickets(target.id, true);
        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal me-reopen tiket', 'error');
      }
    } catch (err) {
      showToast('Gagal me-reopen tiket: ' + (err.response?.data?.message || err.message), 'error');
    }
  };

  // QA Self-Service On-Duty / Standby / End-Shift Lifecycle (Rule: QA Menentukan Kerja Sendiri)
  const handleToggleDuty = async (targetStatus = null, pullTickets = true) => {
    const currentEval = isSupervisor && selectedQaEvaluator !== 'all'
      ? selectedQaEvaluator
      : (user?.evaluator_name || user?.name || '');

    // Default cycle if targetStatus is not specified
    let newStatus = targetStatus;
    if (!newStatus) {
      if (qaDutyStatus.is_on_duty) {
        newStatus = 'END_SHIFT';
      } else {
        newStatus = 'ON_DUTY';
      }
    }
    const isGoingOnDuty = newStatus === 'ON_DUTY';

    try {
      setTogglingDuty(true);
      const res = await api.setMySamplingReadiness({
        evaluator_name: currentEval,
        status: newStatus,
        is_ready: isGoingOnDuty,
        period: selectedMonth,
        date: new Date().toISOString().split('T')[0],
        pull_tickets: isGoingOnDuty && pullTickets
      });

      if (res?.success) {
        if (isGoingOnDuty) {
          showToast(res.message || `ON DUTY (${res.pulled_count || singleDailyTarget} tiket masuk antrean).`);
        } else if (newStatus === 'END_SHIFT') {
          showToast(res.message || '🏁 Shift berakhir (End Shift).');
        } else if (newStatus === 'STANDBY') {
          showToast('Status: STANDBY.', 'info');
        } else {
          showToast(`Status: ${newStatus}.`, 'info');
        }
        if (res.data) {
          setQaDutyStatus({
            is_on_duty: res.data.is_ready,
            status: res.data.status,
            shift: res.data.shift || 'Normal',
            today_assigned: res.data.today_assigned_count || 0,
            today_completed: res.data.today_completed_count || 0,
            remaining_quota: Math.max(0, singleDailyTarget - (res.data.today_assigned_count || 0)),
            login_at: res.data.login_at,
            ready_at: res.data.ready_at,
            end_shift_at: res.data.end_shift_at,
            login_time: res.data.login_time,
            ready_time: res.data.ready_time,
            end_shift_time: res.data.end_shift_time,
          });
        }
        await fetchMyTickets(null, true);
        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal mengubah status kesiapan QA', 'error');
      }
    } catch (err) {
      showToast('Gagal mengubah status: ' + (err.response?.data?.message || err.message), 'error');
    } finally {
      setTogglingDuty(false);
    }
  };

  // Toggle Parameter Score
  const handleToggleParam = (paramCode, passed) => {
    setParamScores(prev => ({
      ...prev,
      [paramCode]: passed
    }));
  };

  // Set All Parameters Sesuai (100%)
  const handleSetAllPassed = () => {
    const channelKey = normalizeChannelKey(selectedTicket?.channel, selectedTicket?.service_code || selectedTicket?.service_name || selectedTicket?.service?.name);
    const paramsList = OFFICIAL_PARAMETERS[channelKey] || OFFICIAL_PARAMETERS.INBOUND;
    const allOk = {};
    paramsList.forEach(p => { allOk[p.code] = true; });
    setParamScores(allOk);
    showToast('Semua parameter SESUAI (100%).');
  };

  // Set All Parameters Deviasi (0%)
  const handleSetAllDeviasi = () => {
    const channelKey = normalizeChannelKey(selectedTicket?.channel, selectedTicket?.service_code || selectedTicket?.service_name || selectedTicket?.service?.name);
    const paramsList = OFFICIAL_PARAMETERS[channelKey] || OFFICIAL_PARAMETERS.INBOUND;
    const allDeviasi = {};
    paramsList.forEach(p => { allDeviasi[p.code] = false; });
    setParamScores(allDeviasi);
    showToast('Semua parameter DEVIASI (0%).', 'warning');
  };

  // Quick Coaching Template
  const handleAddTemplateNote = (templateText) => {
    setEvaluationNotes(prev => prev ? `${prev} | ${templateText}` : templateText);
  };

  // Calculate Real-Time Score CA
  const calculateCurrentScore = () => {
    if (!selectedTicket) return 100;
    const channelKey = normalizeChannelKey(selectedTicket.channel, selectedTicket.service_code || selectedTicket.service_name || selectedTicket.service?.name);
    const paramsList = OFFICIAL_PARAMETERS[channelKey] || OFFICIAL_PARAMETERS.INBOUND;

    let totalWeight = 0;
    let earnedWeight = 0;

    paramsList.forEach(p => {
      totalWeight += p.weight;
      if (paramScores[p.code] !== false) {
        earnedWeight += p.weight;
      }
    });

    if (totalWeight === 0) return 100;
    return Math.round((earnedWeight / totalWeight) * 1000) / 10;
  };

  const calculatedScore = calculateCurrentScore();

  // Submit / Mark Check on Ticket
  const handleSubmitCheck = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat menyimpan hasil pengecekan saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    const currentTicketId = selectedTicket.ticket_id;
    const currentId = selectedTicket.id;

    try {
      setSubmitting(true);
      const res = await api.completeSamplingAssignment(selectedTicket.id, {
        score_ca: calculatedScore,
        fcr: fcrValue || selectedTicket.fcr || 'YA',
        notes: evaluationNotes || selectedTicket.notes || 'Pengecekan sampling selesai diverifikasi.',
        is_bad_rating: isBadRating,
        csat_rating: isBadRating ? csatRating : null,
        bad_rating_reason: isBadRating ? badRatingReason : null
      });

      if (res && res.success) {
        // Cari tiket berikutnya yang belum dicek
        const currentIndex = tickets.findIndex(t => t.id === currentId);
        const remainingTickets = tickets.filter(t => t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED');

        let nextTicket = null;
        if (currentIndex !== -1) {
          nextTicket = tickets.find((t, idx) => idx > currentIndex && t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED');
        }
        if (!nextTicket && remainingTickets.length > 0) {
          nextTicket = remainingTickets[0];
        }

        // Update local ticket item status immediately
        setTickets(prev => prev.map(t => t.id === currentId ? {
          ...t,
          status: 'COMPLETED',
          is_checked: true,
          score_ca: calculatedScore,
          is_bad_rating: isBadRating,
          csat_rating: isBadRating ? csatRating : null,
          bad_rating_reason: isBadRating ? badRatingReason : null,
          notes: evaluationNotes || t.notes,
          fcr: fcrValue || t.fcr,
          completed_at: new Date().toISOString()
        } : t));

        if (nextTicket) {
          initTicketForm(nextTicket, true);
          showToast(`Tiket #${currentTicketId} selesai. Lanjut #${nextTicket.ticket_id}.`);
          fetchMyTickets(nextTicket.id, true);
        } else {
          setSelectedTicket(prev => prev ? { ...prev, status: 'COMPLETED', is_checked: true } : null);
          showToast(`Tiket #${currentTicketId} selesai. Semua tiket telah dinilai!`);
          fetchMyTickets(currentId, true);
        }

        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (err) {
      showAlert({
        title: 'Gagal Menyimpan Pengecekan',
        message: err.response?.data?.message || err.message,
        type: 'error'
      });
    } finally {
      setSubmitting(false);
    }
  };

  // Ubah Kembali ke Belum Dicek (Uncomplete)
  const handleUncompleteCheck = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat mengubah status tiket saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    const currentTicketId = selectedTicket.ticket_id;
    const currentId = selectedTicket.id;

    try {
      setSubmitting(true);
      const res = await api.uncompleteSamplingAssignment(selectedTicket.id);
      if (res && res.success) {
        setTickets(prev => prev.map(t => t.id === currentId ? {
          ...t,
          status: 'IN_PROGRESS',
          is_checked: false,
          completed_at: null
        } : t));
        setSelectedTicket(prev => prev ? { ...prev, status: 'IN_PROGRESS', is_checked: false, completed_at: null } : null);
        showToast(`Tiket #${currentTicketId} diubah ke BELUM DICEK.`);
        fetchMyTickets(currentId, true);

        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (err) {
      showToast('Gagal mengubah status tiket', 'error');
    } finally {
      setSubmitting(false);
    }
  };

  const handleSubmitEvaluation = handleSubmitCheck;

  // Skip Ticket
  const handleSkipTicket = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat melewati tiket saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    const currentTicketId = selectedTicket.ticket_id;
    const currentId = selectedTicket.id;
    const finalReason = skipReason === 'Lainnya' ? customSkipReason : skipReason;
    if (!finalReason) {
      showAlert({ title: 'Alasan Wajib Diisi', message: 'Silakan tentukan alasan lewati tiket.', type: 'warning' });
      return;
    }

    try {
      setSubmitting(true);
      const res = await api.skipSamplingAssignment(selectedTicket.id, finalReason);
      if (res.success) {
        setShowSkipModal(false);

        // Find next uncompleted ticket
        const currentIndex = tickets.findIndex(t => t.id === currentId);
        const remainingTickets = tickets.filter(t => t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED');

        let nextTicket = null;
        if (currentIndex !== -1) {
          nextTicket = tickets.find((t, idx) => idx > currentIndex && t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED');
        }
        if (!nextTicket && remainingTickets.length > 0) {
          nextTicket = remainingTickets[0];
        }

        setTickets(prev => prev.map(t => t.id === currentId ? { ...t, status: 'SKIPPED' } : t));

        if (nextTicket) {
          initTicketForm(nextTicket, true);
          showToast(`Tiket #${currentTicketId} dilewati (SKIPPED). Membuka tiket #${nextTicket.ticket_id}`);
          fetchMyTickets(nextTicket.id, true);
        } else {
          setSelectedTicket(null);
          showToast(`Tiket #${currentTicketId} dilewati (SKIPPED).`);
          fetchMyTickets(null, true);
        }

        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (err) {
      showAlert({
        title: 'Gagal Melewati Tiket',
        message: err.response?.data?.message || err.message,
        type: 'error'
      });
    } finally {
      setSubmitting(false);
    }
  };

  // Abandon Ticket (Rule 2: Status Abandoned)
  const handleAbandonTicket = async () => {
    if (!selectedTicket) return;
    if (!isSupervisor && selectedQaEvaluator !== 'all' && !qaDutyStatus.is_on_duty) {
      showAlert({
        title: 'Status STANDBY / OFF DAY',
        message: 'Anda tidak dapat menandai abandoned saat berstatus STANDBY / OFF DAY. Silakan aktifkan status READY (ON DUTY) terlebih dahulu.',
        type: 'warning'
      });
      return;
    }
    const currentTicketId = selectedTicket.ticket_id;
    const currentId = selectedTicket.id;
    const finalReason = abandonReason === 'Lainnya' ? customAbandonReason : abandonReason;
    if (!finalReason) {
      showAlert({ title: 'Alasan Wajib Diisi', message: 'Silakan tentukan alasan abandoned.', type: 'warning' });
      return;
    }

    try {
      setSubmittingAbandon(true);
      const res = await api.abandonSamplingAssignment(selectedTicket.id, finalReason);
      if (res && res.success) {
        setShowAbandonModal(false);

        const currentIndex = tickets.findIndex(t => t.id === currentId);
        const remainingTickets = tickets.filter(t => t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED' && t.status !== 'ABANDONED');

        let nextTicket = null;
        if (currentIndex !== -1) {
          nextTicket = tickets.find((t, idx) => idx > currentIndex && t.id !== currentId && t.status !== 'COMPLETED' && t.status !== 'SKIPPED' && t.status !== 'ABANDONED');
        }
        if (!nextTicket && remainingTickets.length > 0) {
          nextTicket = remainingTickets[0];
        }

        setTickets(prev => prev.map(t => t.id === currentId ? { ...t, status: 'ABANDONED', notes: finalReason } : t));

        if (nextTicket) {
          initTicketForm(nextTicket, true);
          showToast(`Tiket #${currentTicketId} ditandai ABANDONED. Membuka tiket #${nextTicket.ticket_id}`);
          fetchMyTickets(nextTicket.id, true);
        } else {
          setSelectedTicket(prev => prev ? { ...prev, status: 'ABANDONED', notes: finalReason } : null);
          showToast(`Tiket #${currentTicketId} ditandai ABANDONED (Riwayat tersimpan dalam sebulan).`);
          fetchMyTickets(null, true);
        }

        if (isSupervisor) {
          fetchMonitoringData(true);
          fetchAuditData(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (err) {
      showAlert({
        title: 'Gagal Menandai Abandoned',
        message: err.response?.data?.message || err.message,
        type: 'error'
      });
    } finally {
      setSubmittingAbandon(false);
    }
  };

  // Submit Request Tambahan Kuota (Rule 1 & Rule 3: QA Minta Tambahan Kuota)
  const handleRequestQuotaSubmit = async (e) => {
    e.preventDefault();
    setSubmittingQuotaRequest(true);
    try {
      const evalName = (isSupervisor && selectedQaEvaluator !== 'all') ? selectedQaEvaluator : currentEvaluatorName;
      const res = await api.requestQuotaAddition({
        period: selectedMonth,
        evaluator_name: evalName,
        requested_count: parseInt(quotaRequestCount, 10) || 10,
        reason: quotaRequestReason,
      });
      if (res && res.success) {
        showToast(`✓ Permintaan tambahan ${quotaRequestCount} tiket untuk ${evalName} berhasil dikirimkan ke Supervisor!`);
        setShowQuotaRequestModal(false);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal mengajukan tambahan kuota', 'error');
      }
    } catch (err) {
      showToast('Gagal mengajukan tambahan kuota', 'error');
    } finally {
      setSubmittingQuotaRequest(false);
    }
  };

  // Navigate next / previous ticket
  const handleNextTicket = () => {
    if (!selectedTicket || tickets.length === 0) return;
    const currentIndex = tickets.findIndex(t => t.id === selectedTicket.id);
    if (currentIndex !== -1 && currentIndex < tickets.length - 1) {
      initTicketForm(tickets[currentIndex + 1]);
    } else if (tickets.length > 0) {
      initTicketForm(tickets[0]);
    }
  };

  const handlePrevTicket = () => {
    if (!selectedTicket || tickets.length === 0) return;
    const currentIndex = tickets.findIndex(t => t.id === selectedTicket.id);
    if (currentIndex > 0) {
      initTicketForm(tickets[currentIndex - 1]);
    } else if (tickets.length > 0) {
      initTicketForm(tickets[tickets.length - 1]);
    }
  };

  // Reassign Ticket (Supervisor Feature)
  const handleOpenReassignModal = (ticket) => {
    setReassignTicketTarget(ticket);
    const availableQas = monitoringData.evaluators
      .map(e => e.evaluator_name)
      .filter(name => name !== (ticket.evaluator_name || selectedQaEvaluator));

    setReassignForm({
      to_evaluator: availableQas[0] || 'DEWI RIKA IRAWATI',
      reason: 'Pemerataan Beban Kerja Sampling Mutu',
      reassigned_by: user?.name || 'Supervisor QA'
    });
    setShowReassignModal(true);
  };

  const handleConfirmReassign = async () => {
    if (!reassignTicketTarget || !reassignForm.to_evaluator) return;
    try {
      setReassigning(true);
      const res = await api.reassignSamplingAssignment(reassignTicketTarget.id, reassignForm);
      if (res && res.success) {
        showToast(`✓ Tiket #${reassignTicketTarget.ticket_id} berhasil dipindahkan ke ${reassignForm.to_evaluator}`);
        setShowReassignModal(false);
        fetchMyTickets(null, true);
        fetchMonitoringData(true);
        fetchAuditData(true);
      }
    } catch (err) {
      showAlert({
        title: 'Gagal Memindahkan Tiket',
        message: err.response?.data?.message || err.message,
        type: 'error'
      });
    } finally {
      setReassigning(false);
    }
  };

  const copyToClipboard = (text, id) => {
    navigator.clipboard.writeText(text);
    setCopiedId(id);
    showToast(`Tersalin ke clipboard: ${text}`);
    setTimeout(() => setCopiedId(null), 2000);
  };

  const activeChannelKey = selectedTicket ? normalizeChannelKey(selectedTicket.channel, selectedTicket.service_code || selectedTicket.service_name || selectedTicket.service?.name) : 'INBOUND';
  const activeParameters = OFFICIAL_PARAMETERS[activeChannelKey] || OFFICIAL_PARAMETERS.INBOUND;

  // Filtered QA Evaluators for Monitoring Tab (Actively Evaluating QAs always appear first at the top)
  const filteredEvaluators = monitoringData.evaluators
    .filter((qa) => {
      const matchSearch = !monitoringSearch || qa.evaluator_name.toLowerCase().includes(monitoringSearch.toLowerCase());
      if (!matchSearch) return false;

      if (monitoringFilter === 'in_progress') return qa.in_progress_count > 0;
      if (monitoringFilter === 'assigned') return qa.assigned_count > 0;
      if (monitoringFilter === 'skipped') return (qa.skipped_count || 0) > 0;
      if (monitoringFilter === 'completed') return qa.completed_count >= qa.target_quota && qa.target_quota > 0;
      return true;
    })
    .sort((a, b) => {
      const aEvaluating = (a.in_progress_count || 0) > 0 ? 1 : 0;
      const bEvaluating = (b.in_progress_count || 0) > 0 ? 1 : 0;
      if (bEvaluating !== aEvaluating) {
        return bEvaluating - aEvaluating;
      }
      const aDuty = a.is_on_duty ? 1 : 0;
      const bDuty = b.is_on_duty ? 1 : 0;
      if (bDuty !== aDuty) {
        return bDuty - aDuty;
      }
      const aOnline = a.is_online ? 1 : 0;
      const bOnline = b.is_online ? 1 : 0;
      if (bOnline !== aOnline) {
        return bOnline - aOnline;
      }
      return a.evaluator_name.localeCompare(b.evaluator_name);
    });

  const activeEvaluatorsList = monitoringData.evaluators.filter(q => q.in_progress_count > 0 && q.active_ticket_primary);

  // Skipped tickets source (from monitoringData or auditData fallback)
  const allSkippedTickets = (monitoringData.skipped_tickets && monitoringData.skipped_tickets.length > 0)
    ? monitoringData.skipped_tickets
    : (auditData.skipped_tickets || []);

  const filteredMonitoringSkippedTickets = allSkippedTickets.filter((item) => {
    const q = (monitoringSearch || '').toLowerCase();
    const matchSearch = !q ||
      item.ticket_id?.toLowerCase().includes(q) ||
      item.evaluator_name?.toLowerCase().includes(q) ||
      item.agent_name?.toLowerCase().includes(q) ||
      item.agent_nik?.toLowerCase().includes(q) ||
      item.skip_reason?.toLowerCase().includes(q) ||
      item.channel?.toLowerCase().includes(q);

    return matchSearch;
  });
  const filteredAuditEvaluators = auditData.evaluators.filter((qa) => {
    const matchSearch = !auditSearch || qa.evaluator_name.toLowerCase().includes(auditSearch.toLowerCase());
    return matchSearch;
  });

  // Filtered Skipped Tickets for Audit Tab
  const filteredSkippedTickets = (auditData.skipped_tickets || []).filter((item) => {
    const q = auditSearch.toLowerCase();
    const matchSearch = !q ||
      item.ticket_id?.toLowerCase().includes(q) ||
      item.evaluator_name?.toLowerCase().includes(q) ||
      item.agent_name?.toLowerCase().includes(q) ||
      item.agent_nik?.toLowerCase().includes(q) ||
      item.skip_reason?.toLowerCase().includes(q) ||
      item.channel?.toLowerCase().includes(q);

    const matchReason = auditSkipReasonFilter === 'all' || item.skip_reason === auditSkipReasonFilter;

    return matchSearch && matchReason;
  });

  // QA list for select dropdown
  const qaSelectOptions = [
    { value: 'all', label: 'Semua QA Evaluator' },
    ...(monitoringData.evaluators || []).map(qa => ({
      value: qa.evaluator_name,
      label: `${qa.evaluator_name} (${qa.in_progress_count > 0 ? '⚡ Menilai' : `${qa.completed_count}/${qa.target_quota}`})`
    }))
  ];

  // Pagination calculations for Detail QA Sampling Tickets (Daftar Tiket Sampling)
  const totalDetailItems = detailTickets.length;
  const detailPageSize = detailPerPage === 'all' ? totalDetailItems : (parseInt(detailPerPage, 10) || 15);
  const totalDetailPages = detailPerPage === 'all' ? 1 : Math.max(1, Math.ceil(totalDetailItems / (detailPageSize || 1)));
  const validDetailPage = Math.min(Math.max(1, detailPage), totalDetailPages);
  const paginatedDetailTickets = detailPerPage === 'all'
    ? detailTickets
    : detailTickets.slice((validDetailPage - 1) * detailPageSize, validDetailPage * detailPageSize);
  const detailStartIndex = totalDetailItems === 0 ? 0 : (validDetailPage - 1) * (detailPerPage === 'all' ? totalDetailItems : detailPageSize) + 1;
  const detailEndIndex = detailPerPage === 'all' ? totalDetailItems : Math.min(validDetailPage * detailPageSize, totalDetailItems);

  return (
    <div className="space-y-4 sm:space-y-5 pb-10">
      {/* 1. CORPORATE HEADER & MAIN FILTER RIBBON */}
      <div className="corp-card p-5 sm:p-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div className="space-y-1.5 flex-1 min-w-0">
          <h1 className="text-lg sm:text-2xl font-black text-slate-900 tracking-tight">
            {viewMode === 'monitoring'
              ? 'Monitoring Handling QA'
              : viewMode === 'audit'
                ? 'Audit Kinerja QA'
                : viewMode === 'detail_qa'
                  ? 'Monitoring Detail Pengerjaan & Kepatuhan SOP per QA'
                  : 'Lembar Sampling & Mutu CA'}
          </h1>
        </div>

        {/* Action Controls: Period Selector & Refresh */}
        <div className="flex items-center gap-2.5 flex-wrap self-start lg:self-auto flex-shrink-0">
          {/* Live QA Duty Status Badge & Corporate Quick Switcher */}
          {(!isSupervisor || selectedQaEvaluator !== 'all') && (
            <div className="flex items-center gap-1.5 p-1 bg-white border border-slate-200/90 rounded-xl shadow-2xs">
              {qaDutyStatus.is_on_duty ? (
                <div className="flex items-center gap-1">
                  <div className="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200 text-xs font-bold flex items-center gap-1.5">
                    <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span className="font-mono">🟢 ON DUTY</span>
                  </div>
                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('END_SHIFT', false)}
                    className="px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-900 text-white text-xs font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 disabled:opacity-50 shadow-2xs"
                    title="Akhiri shift hari ini"
                  >
                    {togglingDuty ? <RefreshCw className="w-3 h-3 animate-spin" /> : <span>🏁 End Shift</span>}
                  </button>
                </div>
              ) : qaDutyStatus.status === 'END_SHIFT' ? (
                <div className="flex items-center gap-1">
                  <div className="px-2.5 py-1 rounded-lg bg-purple-50 text-purple-900 border border-purple-200 text-xs font-bold flex items-center gap-1.5">
                    <span className="w-2 h-2 rounded-full bg-purple-600"></span>
                    <span className="font-mono">🏁 END SHIFT</span>
                  </div>
                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('ON_DUTY', true)}
                    className="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 disabled:opacity-50 shadow-2xs"
                    title="Buka kembali shift"
                  >
                    {togglingDuty ? <RefreshCw className="w-3 h-3 animate-spin" /> : <span>🟢 Buka Shift</span>}
                  </button>
                </div>
              ) : (
                <div className="flex items-center gap-1">
                  <div className="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-900 border border-amber-200 text-xs font-bold flex items-center gap-1.5">
                    <span className="w-2 h-2 rounded-full bg-amber-500"></span>
                    <span className="font-mono">⏳ STANDBY</span>
                  </div>
                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('ON_DUTY', true)}
                    className="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 disabled:opacity-50 shadow-2xs"
                    title="Mulai bertugas dan tarik tiket"
                  >
                    {togglingDuty ? <RefreshCw className="w-3 h-3 animate-spin" /> : <span>🟢 Ready</span>}
                  </button>
                </div>
              )}
            </div>
          )}

          {!isSupervisor && (
            <button
              type="button"
              onClick={() => setShowQuotaRequestModal(true)}
              className="px-3.5 py-2 rounded-xl bg-amber-400 hover:bg-amber-500 text-slate-950 font-black text-xs transition flex items-center gap-1.5 cursor-pointer active:scale-95 shadow-2xs border border-amber-500"
              title="Ajukan penambahan kuota tiket sampling ke Supervisor"
            >
              <Sparkles className="w-3.5 h-3.5 text-slate-950 fill-slate-950" />
              <span>Minta Tambahan Kuota</span>
            </button>
          )}

          <div className="w-44">
            <CustomSelect
              value={selectedMonth}
              onChange={(e) => setSelectedMonth(e.target.value)}
              options={[
                { value: '2026-01', label: 'Januari 2026' },
                { value: '2026-02', label: 'Februari 2026' },
                { value: '2026-03', label: 'Maret 2026' },
                { value: '2026-04', label: 'April 2026' },
                { value: '2026-05', label: 'Mei 2026' },
                { value: '2026-06', label: 'Juni 2026' },
                { value: '2026-07', label: 'Juli 2026' },
                { value: '2026-08', label: 'Agustus 2026' },
                { value: '2026-09', label: 'September 2026' },
                { value: '2026-10', label: 'Oktober 2026' },
                { value: '2026-11', label: 'November 2026' },
                { value: '2026-12', label: 'Desember 2026' }
              ]}
              icon={Calendar}
            />
          </div>

          {/* Download Sampling Data (Revision Item 7) */}
          <div className="flex items-center gap-1.5 bg-white border border-slate-200/90 rounded-xl p-1 shadow-2xs">
            <button
              type="button"
              onClick={viewMode === 'detail_qa' ? handleExportDetailExcel : handleExportExcel}
              className="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer active:scale-95 border border-emerald-200"
              title="Unduh data sampling ke format Excel (.xlsx)"
            >
              <FileSpreadsheet className="w-3.5 h-3.5 text-emerald-600" />
              <span>Excel</span>
            </button>
            <button
              type="button"
              onClick={viewMode === 'detail_qa' ? handleExportDetailPDF : handleExportPDF}
              className="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-800 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer active:scale-95 border border-rose-200"
              title="Unduh laporan ringkasan sampling ke format PDF (.pdf)"
            >
              <FileText className="w-3.5 h-3.5 text-rose-600" />
              <span>PDF</span>
            </button>
          </div>

          <button
            type="button"
            onClick={() => {
              if (isSupervisor) {
                fetchMonitoringData(true);
                fetchAuditData(true);
              }
              if (viewMode === 'detail_qa') {
                fetchQaDetailTickets(true);
              }
              fetchMyTickets(null, true);
              showToast('Data diperbarui dari server.');
            }}
            className="p-2.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 transition shadow-2xs cursor-pointer active:scale-95"
            title="Segarkan antrean & monitoring"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${loading || loadingMonitoring || loadingAudit || loadingDetail ? 'animate-spin text-[#0F2744]' : ''}`} />
          </button>
        </div>
      </div>

      {/* 2. DEDICATED NAVIGATION BAR & CONTEXT RIBBON */}
      {isSupervisor ? (
        <div className="corp-card p-2 sm:p-2.5 flex flex-col xl:flex-row xl:items-center justify-between gap-2.5 sm:gap-3 shadow-2xs">
          {/* Left: Tab Switcher Buttons (Horizontal swipe on mobile) */}
          <div className="flex items-center gap-1.5 p-1 bg-slate-100/90 rounded-xl border border-slate-200/80 overflow-x-auto no-scrollbar scroll-smooth snap-x w-full xl:w-auto">
            <button
              type="button"
              onClick={() => setViewMode('monitoring')}
              className={`shrink-0 snap-start px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 sm:gap-2 cursor-pointer whitespace-nowrap active:scale-95 touch-manipulation ${viewMode === 'monitoring'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <LayoutGrid className="w-3.5 h-3.5 shrink-0" />
              <span>Monitoring Real-Time</span>
              {monitoringData.summary?.active_evaluating_qas > 0 && (
                <span className="flex h-2 w-2 relative shrink-0">
                  <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                  <span className="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                </span>
              )}
            </button>

            <button
              type="button"
              onClick={() => setViewMode('audit')}
              className={`shrink-0 snap-start px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 sm:gap-2 cursor-pointer whitespace-nowrap active:scale-95 touch-manipulation ${viewMode === 'audit'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <ShieldAlert className="w-3.5 h-3.5 text-amber-500 shrink-0" />
              <span>Audit Kinerja</span>
              {auditData.summary?.total_stalled_tickets > 0 && (
                <span className="px-1.5 py-0.5 rounded-full bg-rose-500 text-white text-[10px] font-black leading-none shrink-0">
                  {auditData.summary?.total_stalled_tickets}
                </span>
              )}
            </button>

            <button
              type="button"
              onClick={() => setViewMode('detail_qa')}
              className={`shrink-0 snap-start px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 sm:gap-2 cursor-pointer whitespace-nowrap active:scale-95 touch-manipulation ${viewMode === 'detail_qa'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <FileCheck2 className="w-3.5 h-3.5 text-cyan-400 shrink-0" />
              <span>Monitoring Detail per QA</span>
            </button>

            <button
              type="button"
              onClick={() => setViewMode('worksheet')}
              className={`shrink-0 snap-start px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 sm:gap-2 cursor-pointer whitespace-nowrap active:scale-95 touch-manipulation ${viewMode === 'worksheet'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <ClipboardCheck className="w-3.5 h-3.5 shrink-0" />
              <span>Lembar Sampling</span>
            </button>
          </div>

          {/* Right: Contextual Controls / Summary per Mode (Responsive on mobile) */}
          {viewMode === 'worksheet' ? (
            <div className="flex items-center gap-2 flex-wrap sm:flex-nowrap w-full xl:w-auto justify-between sm:justify-end px-1">
              <span className="text-xs font-bold text-slate-700 whitespace-nowrap">Filter QA:</span>
              <div className="w-full sm:w-56">
                <CustomSelect
                  value={selectedQaEvaluator}
                  onChange={(e) => {
                    setSelectedQaEvaluator(e.target.value);
                    setSelectedTicket(null);
                  }}
                  options={qaSelectOptions}
                  icon={UserCheck}
                  buttonClassName="bg-white border-slate-300 py-1.5 px-3 text-xs font-bold text-slate-800 shadow-2xs"
                />
              </div>
              <span className="text-[11px] font-bold text-slate-700 bg-slate-100 px-2 py-1 rounded-lg border border-slate-200 whitespace-nowrap hidden sm:inline-flex items-center gap-1">
                <span>Termuat:</span>
                <strong className="text-slate-900 font-mono">{tickets.length}</strong>
                <span>Tiket</span>
              </span>
            </div>
          ) : viewMode === 'detail_qa' ? (
            <div className="flex items-center gap-2 px-1 text-xs text-slate-600 overflow-x-auto no-scrollbar py-0.5">
              <span className={`inline-flex items-center gap-1.5 font-bold px-2.5 py-1 rounded-lg border whitespace-nowrap shrink-0 text-[11px] ${detailSopCompliance?.is_compliant
                ? 'text-emerald-900 bg-emerald-50 border-emerald-200'
                : 'text-amber-900 bg-amber-50 border-amber-200'
                }`}>
                <ShieldCheck className="w-3 h-3 text-emerald-600" />
                {detailSopCompliance?.is_compliant ? 'Komposisi SOP Terpenuhi' : 'Komposisi SOP Belum Terpenuhi'}
              </span>
              <span className="inline-flex items-center gap-1.5 font-bold text-blue-900 bg-blue-50 px-2.5 py-1 rounded-lg border border-blue-200 whitespace-nowrap shrink-0 text-[11px]">
                <FileSpreadsheet className="w-3 h-3 text-blue-600" />
                {detailTickets.length} Tiket Termuat
              </span>
            </div>
          ) : viewMode === 'monitoring' ? (
            <div className="flex items-center gap-2 px-1 text-xs text-slate-600 overflow-x-auto no-scrollbar py-0.5">
              <span className="inline-flex items-center gap-1.5 font-bold text-emerald-800 bg-emerald-50 px-2.5 py-1 rounded-lg border border-emerald-200 whitespace-nowrap shrink-0 text-[11px]">
                <span className="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                {monitoringData.summary?.active_evaluating_qas || 0} QA Aktif Menilai
              </span>
              <span className="inline-flex items-center gap-1.5 font-bold text-blue-800 bg-blue-50 px-2.5 py-1 rounded-lg border border-blue-200 whitespace-nowrap shrink-0 text-[11px]">
                <Users className="w-3 h-3 text-blue-600" />
                {monitoringData.evaluators?.length || 0} Total Evaluator
              </span>
            </div>
          ) : (
            <div className="flex items-center gap-2 px-1 text-xs text-slate-600 overflow-x-auto no-scrollbar py-0.5">
              <span className="inline-flex items-center gap-1.5 font-bold text-amber-900 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200 whitespace-nowrap shrink-0 text-[11px]">
                <AlertTriangle className="w-3 h-3 text-amber-600" />
                Deteksi Stalled: {'>'} 2 Hari Belum Selesai
              </span>
            </div>
          )}
        </div>
      ) : (
        <div className="corp-card p-2 sm:p-2.5 flex items-center justify-between gap-2.5 shadow-2xs">
          <div className="flex items-center gap-1.5 p-1 bg-slate-100/90 rounded-xl border border-slate-200/80 overflow-x-auto no-scrollbar">
            <button
              type="button"
              onClick={() => setViewMode('worksheet')}
              className={`px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 cursor-pointer whitespace-nowrap active:scale-95 ${viewMode === 'worksheet'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <ClipboardCheck className="w-3.5 h-3.5" />
              <span>Lembar Sampling Saya</span>
            </button>
            <button
              type="button"
              onClick={() => setViewMode('detail_qa')}
              className={`px-3.5 py-2 rounded-lg text-xs font-black transition-all flex items-center gap-1.5 cursor-pointer whitespace-nowrap active:scale-95 ${viewMode === 'detail_qa'
                ? 'bg-[#0F2744] text-white shadow-sm'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-200/60'
                }`}
            >
              <FileCheck2 className="w-3.5 h-3.5 text-cyan-500" />
              <span>Rekap Pengerjaan & Kepatuhan SOP</span>
            </button>
          </div>
          <div className="text-xs text-slate-500 font-bold hidden sm:flex items-center gap-1.5">
            <UserCheck className="w-3.5 h-3.5 text-blue-600" />
            <span>Evaluator: <strong className="text-slate-800">{currentEvaluatorName}</strong></span>
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* SECTION A: SUPERVISOR LIVE REAL-TIME MONITORING VIEW                     */}
      {/* ========================================================================= */}
      {isSupervisor && viewMode === 'monitoring' && (
        <div className="space-y-4 sm:space-y-5 animate-in fade-in duration-200">
          {/* A1. MACRO KPI MONITORING BANNER */}
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 sm:gap-4">
            {/* Total QA Active */}
            <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between border-blue-200 bg-blue-50/20">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-blue-800 uppercase tracking-wider">QA Evaluator</span>
                <Users className="w-4 h-4 text-blue-600" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-blue-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_qa_evaluators ?? (monitoringData.evaluators?.length || 0)}
                </div>
                <div className="text-[10px] sm:text-[11px] text-blue-700 font-medium mt-1 flex items-center gap-2 truncate">
                  <span className="flex items-center gap-1">
                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse shrink-0"></span>
                    <strong>{monitoringData.summary?.online_qas_count ?? monitoringData.evaluators?.filter(q => q.is_online)?.length ?? 0}</strong> Online
                  </span>
                  <span className="text-blue-300">•</span>
                  <span>{monitoringData.summary?.active_duty_qas_count ?? monitoringData.evaluators?.filter(q => q.is_on_duty)?.length ?? 0} On Duty</span>
                </div>
              </div>
            </div>

            {/* Total Sampling Distributed */}
            <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider">Terdistribusi</span>
                <Layers className="w-4 h-4 text-[#0F2744]" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_distributed_tickets || 0}
                </div>
                <div className="text-[10px] sm:text-[11px] text-slate-500 font-medium mt-1 truncate">Kuota Site SMG</div>
              </div>
            </div>

            {/* Sedang Di-handling Real-time */}
            <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between border-amber-200 bg-amber-50/30">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-amber-800 uppercase tracking-wider">Sedang Dinilai</span>
                <Clock className="w-4 h-4 text-amber-600 animate-spin" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-amber-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_in_progress_tickets || 0}
                </div>
                <div className="text-[10px] sm:text-[11px] text-amber-700 font-bold mt-1 truncate">
                  Pengerjaan Real-Time
                </div>
              </div>
            </div>

            {/* Antrean Menunggu */}
            <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider">Antrean Siap</span>
                <Play className="w-4 h-4 text-blue-600" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_assigned_tickets || 0}
                </div>
                <div className="text-[10px] sm:text-[11px] text-slate-500 font-medium mt-1 truncate">Menunggu Pengerjaan</div>
              </div>
            </div>

            {/* Dilewati / Skip / Salah / Abandon */}
            <div
              onClick={() => setMonitoringFilter(monitoringFilter === 'skipped' ? 'all' : 'skipped')}
              className={`corp-card p-3.5 sm:p-4 flex flex-col justify-between cursor-pointer transition hover:border-rose-400 active:scale-95 ${monitoringFilter === 'skipped'
                ? 'border-2 border-rose-500 bg-rose-50/50 ring-2 ring-rose-200 shadow-sm'
                : 'border-rose-200 bg-rose-50/30'
                }`}
            >
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-rose-800 uppercase tracking-wider">Dilewati / Skip</span>
                <AlertOctagon className="w-4 h-4 text-rose-600" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-rose-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_skipped_tickets || allSkippedTickets.length || 0}
                </div>
                <div className="text-[10px] sm:text-[11px] text-rose-700 font-bold mt-1 flex flex-col sm:flex-row sm:items-center justify-between gap-0.5">
                  <span>Abandon/Skip</span>
                  <span className="text-[10px] font-bold underline whitespace-nowrap">
                    {monitoringFilter === 'skipped' ? 'Tutup ×' : 'Lihat Tiket →'}
                  </span>
                </div>
              </div>
            </div>

            {/* Realisasi Selesai */}
            <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between border-emerald-200 bg-emerald-50/20">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-emerald-800 uppercase tracking-wider">Selesai Dinilai</span>
                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
              </div>
              <div className="mt-2">
                <div className="text-xl sm:text-2xl font-black text-emerald-900 tracking-tight leading-none font-mono">
                  {monitoringData.summary?.total_completed_tickets || 0}
                </div>
                <div className="text-[10px] sm:text-[11px] text-emerald-700 font-bold mt-1 truncate">
                  {monitoringData.summary?.site_achievement_pct || 0}% • CA {monitoringData.summary?.team_avg_score || 0}%
                </div>
              </div>
            </div>
          </div>

          {/* A2. FILTER & SEARCH CONTROLS FOR MONITORING */}
          <div className="corp-card p-3 sm:p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 sm:gap-3">
            {/* Status Filter Pills - Native Mobile Horizontal Swipeable Chips */}
            <div className="flex items-center gap-2 overflow-x-auto no-scrollbar py-0.5 px-0.5 -mx-0.5 scroll-smooth snap-x">
              <button
                type="button"
                onClick={() => setMonitoringFilter('all')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer whitespace-nowrap active:scale-95 touch-manipulation ${monitoringFilter === 'all'
                  ? 'bg-[#0F2744] text-white shadow-sm ring-1 ring-[#0F2744]'
                  : 'bg-slate-100 hover:bg-slate-200 text-slate-700'
                  }`}
              >
                Semua QA ({monitoringData.evaluators.length})
              </button>

              <button
                type="button"
                onClick={() => setMonitoringFilter('in_progress')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${monitoringFilter === 'in_progress'
                  ? 'bg-amber-600 text-white shadow-sm ring-1 ring-amber-500'
                  : 'bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200'
                  }`}
              >
                <span className="w-2 h-2 rounded-full bg-amber-400 animate-pulse"></span>
                <span>Sedang Menilai ({monitoringData.evaluators.filter(q => q.in_progress_count > 0).length})</span>
              </button>

              <button
                type="button"
                onClick={() => setMonitoringFilter('assigned')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${monitoringFilter === 'assigned'
                  ? 'bg-blue-600 text-white shadow-sm ring-1 ring-blue-500'
                  : 'bg-blue-50 hover:bg-blue-100 text-blue-900 border border-blue-200'
                  }`}
              >
                <Play className="w-3 h-3 text-current" />
                <span>Antrean Siap ({monitoringData.evaluators.filter(q => q.assigned_count > 0).length})</span>
              </button>

              <button
                type="button"
                onClick={() => setMonitoringFilter('skipped')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${monitoringFilter === 'skipped'
                  ? 'bg-rose-600 text-white shadow-sm ring-1 ring-rose-500'
                  : 'bg-rose-50 hover:bg-rose-100 text-rose-900 border border-rose-200'
                  }`}
              >
                <AlertOctagon className="w-3.5 h-3.5 text-current" />
                <span>Dilewati / Skip ({allSkippedTickets.length || monitoringData.summary?.total_skipped_tickets || 0})</span>
              </button>

              <button
                type="button"
                onClick={() => setMonitoringFilter('completed')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${monitoringFilter === 'completed'
                  ? 'bg-emerald-600 text-white shadow-sm ring-1 ring-emerald-500'
                  : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-900 border border-emerald-200'
                  }`}
              >
                <CheckCircle2 className="w-3.5 h-3.5 text-current" />
                <span>Selesai Kuota ({monitoringData.evaluators.filter(q => q.completed_count >= q.target_quota && q.target_quota > 0).length})</span>
              </button>
            </div>

            {/* Right: Search & View Mode Switcher */}
            <div className="flex items-center gap-2 w-full sm:w-auto">
              <div className="relative flex-1 sm:w-64">
                <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="text"
                  value={monitoringSearch}
                  onChange={(e) => setMonitoringSearch(e.target.value)}
                  placeholder={monitoringFilter === 'skipped' ? "Cari ID tiket, CSO, QA..." : "Cari nama QA Evaluator..."}
                  className="w-full pl-9 pr-3 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:bg-white focus:ring-1 focus:ring-[#0F2744] focus:border-[#0F2744] transition-all"
                />
              </div>

              {/* View Switcher: Grid vs Table */}
              <div className="flex items-center bg-slate-100 p-0.5 rounded-xl border border-slate-200 shrink-0">
                <button
                  type="button"
                  onClick={() => setMonitoringViewType('grid')}
                  className={`px-2.5 py-1.5 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${monitoringViewType === 'grid'
                    ? 'bg-white text-[#0F2744] shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                    }`}
                  title="Tampilan Grid Kartu Evaluator"
                >
                  <LayoutGrid className="w-3.5 h-3.5" />
                  <span className="hidden sm:inline">Kartu</span>
                </button>

                <button
                  type="button"
                  onClick={() => setMonitoringViewType('table')}
                  className={`px-2.5 py-1.5 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${monitoringViewType === 'table'
                    ? 'bg-white text-[#0F2744] shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                    }`}
                  title="Tampilan Tabel Interaktif Berjalan"
                >
                  <TableIcon className="w-3.5 h-3.5" />
                  <span className="hidden sm:inline">Tabel</span>
                </button>
              </div>
            </div>
          </div>

          {/* A3. MAIN CONTENT: SKIPPED TICKETS TABLE / LIVE INTERACTIVE TABLE / QA CARDS GRID */}
          {monitoringFilter === 'skipped' ? (
            <div className="space-y-4">
              {/* Header Card for Skipped Tickets */}
              <div className="corp-card p-4 bg-rose-50/50 border-rose-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                  <div className="w-9 h-9 rounded-xl bg-rose-100 text-rose-700 border border-rose-300 flex items-center justify-center flex-shrink-0">
                    <AlertOctagon className="w-5 h-5" />
                  </div>
                  <div>
                    <h3 className="text-xs font-black text-rose-950 uppercase flex items-center gap-2">
                      <span>Daftar Tiket Sampling Dilewati / Skip</span>
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-rose-200 text-rose-900">
                        {allSkippedTickets.length} Tiket Terdata
                      </span>
                    </h3>
                    <p className="text-[11px] text-rose-800 mt-0.5">
                      Transparansi data operasional: Memantau tiket sampling yang dilewati (SKIPPED) beserta alasan dan QA evaluator terkait.
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-2 self-start sm:self-auto">
                  <button
                    type="button"
                    onClick={() => setMonitoringFilter('all')}
                    className="px-3 py-1.5 rounded-xl bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 text-xs font-bold transition cursor-pointer shadow-2xs flex items-center gap-1"
                  >
                    <span>← Kembali ke Semua QA</span>
                  </button>
                </div>
              </div>

              {/* Skipped Tickets Table */}
              <div className="corp-card overflow-hidden divide-y divide-slate-200 shadow-sm">
                <div className="p-4 bg-slate-50/80 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div>
                    <h3 className="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-1.5">
                      <AlertOctagon className="w-4 h-4 text-rose-600" />
                      Rincian Tiket Dilewati QA (Periode {selectedMonth})
                    </h3>
                    <p className="text-[11px] text-slate-500 mt-0.5">
                      Menampilkan {filteredMonitoringSkippedTickets.length} dari total {allSkippedTickets.length} tiket yang di-skip.
                    </p>
                  </div>
                </div>

                <div className="overflow-x-auto">
                  <table className="w-full text-xs text-left">
                    <thead className="bg-slate-100/90 text-slate-700 font-bold uppercase text-[10px] tracking-wider border-b border-slate-200">
                      <tr>
                        <th className="py-3 px-3 text-center">No</th>
                        <th className="py-3 px-4">ID Tiket</th>
                        <th className="py-3 px-3">Kanal</th>
                        <th className="py-3 px-4">Petugas CSO & NIK</th>
                        <th className="py-3 px-4">QA Evaluator</th>
                        <th className="py-3 px-4">Alasan Dilewati (Skip)</th>
                        <th className="py-3 px-3">Waktu Skip</th>
                        <th className="py-3 px-4 text-right">Aksi Supervisor</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-200">
                      {loadingMonitoring && allSkippedTickets.length === 0 ? (
                        <tr>
                          <td colSpan={8} className="py-10 text-center text-slate-500">
                            <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-2 text-[#0F2744]" />
                            Memuat data tiket yang dilewati...
                          </td>
                        </tr>
                      ) : filteredMonitoringSkippedTickets.length === 0 ? (
                        <tr>
                          <td colSpan={8} className="py-10 text-center text-slate-500">
                            <div className="w-12 h-12 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto mb-2 border border-emerald-200">
                              <CheckCircle2 className="w-6 h-6" />
                            </div>
                            <div className="font-bold text-slate-800 text-sm">Tidak Ada Tiket Dilewati</div>
                            <p className="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                              {monitoringSearch
                                ? 'Tidak ada tiket dilewati yang cocok dengan pencarian Anda.'
                                : 'Seluruh tiket sampling yang dikerjakan QA dinilai secara valid tanpa ada yang di-skip.'}
                            </p>
                          </td>
                        </tr>
                      ) : (
                        filteredMonitoringSkippedTickets.map((st, idx) => {
                          return (
                            <tr key={st.id || idx} className="hover:bg-rose-50/20 transition-colors">
                              <td className="py-3 px-3 text-center font-mono text-slate-400 text-[11px]">
                                {idx + 1}
                              </td>
                              <td className="py-3 px-4">
                                <div className="flex items-center gap-1.5">
                                  <span className="font-mono text-xs font-black text-slate-900">
                                    #{st.ticket_id}
                                  </span>
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(st.ticket_id, `mon-skip-${st.id}`)}
                                    title="Salin ID Tiket"
                                    className="text-slate-400 hover:text-slate-700 p-0.5 rounded cursor-pointer"
                                  >
                                    {copiedId === `mon-skip-${st.id}` ? (
                                      <Check className="w-3 h-3 text-emerald-600" />
                                    ) : (
                                      <Copy className="w-3 h-3" />
                                    )}
                                  </button>
                                </div>
                                <div className="text-[10px] text-slate-400 font-mono mt-0.5">
                                  Kategori: {st.category_name}
                                </div>
                              </td>
                              <td className="py-3 px-3">
                                <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200 uppercase font-mono">
                                  {st.channel}
                                </span>
                              </td>
                              <td className="py-3 px-4">
                                <div className="font-bold text-slate-900 text-xs">
                                  {formatAgentName(st.agent_name)}
                                </div>
                                <div className="text-[10px] text-slate-500 font-mono mt-0.5 flex items-center gap-1.5">
                                  <span>NIK: {st.agent_nik}</span>
                                  <span>•</span>
                                  <span className="text-slate-600">{st.agent_site || 'Semarang'}</span>
                                </div>
                              </td>
                              <td className="py-3 px-4">
                                <div className="flex items-center gap-2">
                                  <div className="w-6 h-6 rounded-lg bg-[#0F2744] text-white flex items-center justify-center font-bold text-[10px]">
                                    {(st.evaluator_name || 'Q').charAt(0)}
                                  </div>
                                  <div>
                                    <div className="font-bold text-slate-900 text-xs">
                                      {st.evaluator_name}
                                    </div>
                                    <div className="text-[10px] text-slate-500">
                                      QA Evaluator
                                    </div>
                                  </div>
                                </div>
                              </td>
                              <td className="py-3 px-4">
                                <span className="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-rose-50 text-rose-900 border border-rose-200 inline-flex items-center gap-1.5">
                                  <AlertOctagon className="w-3 h-3 text-rose-600 flex-shrink-0" />
                                  <span>{st.skip_reason}</span>
                                </span>
                                {st.notes && st.notes !== st.skip_reason && (
                                  <div className="text-[10px] text-slate-500 italic mt-1">
                                    Catatan: "{st.notes}"
                                  </div>
                                )}
                              </td>
                              <td className="py-3 px-3 text-slate-600 font-mono text-[11px] whitespace-nowrap">
                                <div className="flex items-center gap-1">
                                  <Clock className="w-3 h-3 text-slate-400" />
                                  <span>{st.skipped_time_display}</span>
                                </div>
                              </td>
                              <td className="py-3 px-4 text-right">
                                <div className="flex items-center justify-end gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => handleOpenQaWorksheet(st.evaluator_name)}
                                    className="px-2.5 py-1 rounded-lg bg-[#0F2744] hover:bg-[#1A365D] text-white text-[11px] font-bold transition cursor-pointer active:scale-95 shadow-2xs inline-flex items-center gap-1"
                                    title="Periksa lembar kerja QA"
                                  >
                                    <span>Buka Lembar</span>
                                    <ChevronRight className="w-3 h-3" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => handleOpenReassignModal({
                                      id: st.id,
                                      ticket_id: st.ticket_id,
                                      agent_name: st.agent_name,
                                      agent_nik: st.agent_nik,
                                      evaluator_name: st.evaluator_name
                                    })}
                                    className="px-2.5 py-1 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-[11px] font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 shadow-2xs"
                                    title="Pindahkan tiket ini ke QA lain agar dinilai ulang"
                                  >
                                    <ArrowRightLeft className="w-3 h-3" />
                                    <span>Reassign</span>
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          ) : monitoringViewType === 'table' ? (
            /* ========================================================================= */
            /* INTERACTIVE LIVE WALLBOARD TABLE VIEW (Tabel Interaktif Berjalan)         */
            /* ========================================================================= */
            <div
              onMouseEnter={() => setIsHoveredAutoScroll(true)}
              onMouseLeave={() => setIsHoveredAutoScroll(false)}
              className="corp-card overflow-hidden divide-y divide-slate-200 shadow-sm animate-in fade-in duration-200"
            >
              <div className="p-3.5 sm:p-4 bg-gradient-to-r from-slate-50 to-slate-100/80 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                  <div className="w-8 h-8 rounded-xl bg-[#0F2744] text-white flex items-center justify-center font-bold">
                    <TableIcon className="w-4 h-4" />
                  </div>
                  <div>
                    <h3 className="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-1.5">
                      <span>Tabel Monitoring Interaktif QA Evaluator</span>
                      <span className="px-2 py-0.5 rounded-md text-[9px] font-mono font-bold bg-amber-100 text-amber-900 border border-amber-300">
                        Live Surveillance
                      </span>
                    </h3>
                    <p className="text-[11px] text-slate-500 mt-0.5">
                      Pemantauan real-time aktivitas pengerjaan tiket oleh seluruh tim QA. QA yang sedang mengecek tiket diprioritaskan di posisi atas.
                    </p>
                  </div>
                </div>
                <div className="text-[11px] font-mono text-slate-600 bg-white px-2.5 py-1 rounded-lg border border-slate-200 shadow-2xs">
                  Total {filteredEvaluators.length} QA Terdata
                </div>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-100/90 text-slate-700 font-bold uppercase text-[10px] tracking-wider border-b border-slate-200">
                    <tr>
                      <th className="py-3 px-3 text-center">No</th>
                      <th className="py-3 px-4">QA Evaluator</th>
                      <th className="py-3 px-3">Status Kerja</th>
                      <th className="py-3 px-4">Tiket Sedang Dinilai</th>
                      <th className="py-3 px-4">Progres Bulan Ini</th>
                      <th className="py-3 px-3 text-center">Antrean</th>
                      <th className="py-3 px-3 text-center">Selesai</th>
                      <th className="py-3 px-3 text-center">Skip</th>
                      <th className="py-3 px-3 text-center">Rata CA</th>
                      <th className="py-3 px-4 text-right">Aksi</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-200">
                    {loadingMonitoring && (!monitoringData.evaluators || monitoringData.evaluators.length === 0) ? (
                      <tr>
                        <td colSpan={10} className="py-12 text-center text-slate-500">
                          <RefreshCw className="w-6 h-6 animate-spin mx-auto mb-2 text-[#0F2744]" />
                          <p className="font-bold text-xs">Memuat data live monitoring QA...</p>
                        </td>
                      </tr>
                    ) : filteredEvaluators.length === 0 ? (
                      <tr>
                        <td colSpan={10} className="py-12 text-center text-slate-500">
                          <Users className="w-8 h-8 mx-auto mb-2 text-slate-300" />
                          <p className="font-bold text-xs">Tidak ada data QA yang sesuai dengan filter.</p>
                        </td>
                      </tr>
                    ) : (
                      filteredEvaluators.map((qa, idx) => {
                        const isEvaluating = qa.in_progress_count > 0;
                        const isAchieved = qa.completed_count >= qa.target_quota && qa.target_quota > 0;
                        const activeTicket = qa.active_ticket_primary;
                        const isSpotlighted = autoScrollActive && (idx === (activeSpotlightIndex % filteredEvaluators.length));

                        return (
                          <tr
                            key={qa.evaluator_name}
                            className={`transition-all duration-300 ${isEvaluating
                              ? 'bg-amber-50/70 hover:bg-amber-50 font-medium'
                              : isSpotlighted
                                ? 'bg-blue-50/40 hover:bg-blue-50/60'
                                : 'hover:bg-slate-50/80'
                              }`}
                          >
                            <td className="py-3 px-3 text-center font-mono text-slate-400 text-[11px]">
                              {idx + 1}
                            </td>
                            <td className="py-3 px-4">
                              <div className="flex items-center gap-2.5">
                                <div className="relative">
                                  <div className={`w-8 h-8 rounded-xl flex items-center justify-center font-black text-xs shadow-2xs ${isEvaluating
                                    ? 'bg-amber-200 text-amber-950 ring-2 ring-amber-400'
                                    : 'bg-slate-100 text-slate-800 border border-slate-200'
                                    }`}>
                                    {qa.evaluator_name.charAt(0)}
                                  </div>
                                  <span
                                    className={`absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 rounded-full border-2 border-white ${qa.is_online ? 'bg-emerald-500 ring-1 ring-emerald-300 animate-pulse' : 'bg-slate-300'
                                      }`}
                                  />
                                </div>
                                <div>
                                  <div className="font-bold text-slate-900 text-xs flex items-center gap-1.5">
                                    <span>{qa.evaluator_name}</span>
                                    {isEvaluating && (
                                      <span className="w-2 h-2 rounded-full bg-amber-500 animate-ping"></span>
                                    )}
                                  </div>
                                  <div className="text-[10px] text-slate-500 flex items-center gap-1 mt-0.5">
                                    <span>{qa.is_online ? 'Online' : 'Offline'}</span>
                                    <span>•</span>
                                    <span className="font-medium text-slate-600">{qa.duty_status_label || 'Standby'}</span>
                                  </div>
                                </div>
                              </div>
                            </td>

                            <td className="py-3 px-3">
                              {isEvaluating ? (
                                <span className="px-2.5 py-1 rounded-lg text-[10px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-1.5 animate-pulse whitespace-nowrap shadow-2xs">
                                  <Activity className="w-3 h-3 text-amber-600 animate-spin" />
                                  <span>Sedang Menilai</span>
                                </span>
                              ) : isAchieved ? (
                                <span className="px-2.5 py-1 rounded-lg text-[10px] font-black bg-emerald-100 text-emerald-900 border border-emerald-300 inline-flex items-center gap-1.5 whitespace-nowrap">
                                  <CheckCircle2 className="w-3 h-3 text-emerald-600" />
                                  <span>Selesai Kuota</span>
                                </span>
                              ) : (
                                <span className="px-2 py-0.5 rounded-md text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200 inline-flex items-center gap-1 whitespace-nowrap">
                                  <Clock className="w-2.5 h-2.5 text-blue-500" />
                                  <span>Antrean Siap</span>
                                </span>
                              )}
                            </td>

                            <td className="py-3 px-4">
                              {isEvaluating && activeTicket ? (
                                <div className="space-y-0.5">
                                  <div className="flex items-center gap-1.5 font-mono text-xs font-black text-slate-900">
                                    <span className="bg-amber-100/90 text-amber-900 px-1.5 py-0.5 rounded border border-amber-300">
                                      #{activeTicket.ticket_id}
                                    </span>
                                    <span className="px-1.5 py-0.2 rounded text-[10px] bg-slate-200 text-slate-800 uppercase font-bold">
                                      {activeTicket.channel}
                                    </span>
                                  </div>
                                  <div className="text-[11px] text-slate-700 font-bold truncate max-w-[200px]">
                                    CSO: {activeTicket.agent_name}
                                  </div>
                                </div>
                              ) : (
                                <span className="text-[11px] text-slate-400 italic">
                                  Menunggu tiket dibuka ({qa.assigned_count} siap)
                                </span>
                              )}
                            </td>

                            <td className="py-3 px-4 min-w-[150px]">
                              <div className="flex items-center justify-between text-[11px] mb-1">
                                <span className="font-bold text-slate-800">
                                  {qa.completed_count} / {qa.target_quota}
                                </span>
                                <span className="font-mono font-black text-slate-900">
                                  {qa.achievement_pct}%
                                </span>
                              </div>
                              <div className="w-full bg-slate-200 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-full rounded-full transition-all duration-300 ${isAchieved
                                    ? 'bg-emerald-500'
                                    : qa.achievement_pct > 50
                                      ? 'bg-blue-600'
                                      : 'bg-[#0F2744]'
                                    }`}
                                  style={{ width: `${Math.min(100, Math.max(3, qa.achievement_pct))}%` }}
                                ></div>
                              </div>
                            </td>

                            <td className="py-3 px-3 text-center font-mono font-bold text-slate-800">
                              {qa.assigned_count}
                            </td>

                            <td className="py-3 px-3 text-center font-mono font-black text-emerald-700">
                              {qa.completed_count}
                            </td>

                            <td className="py-3 px-3 text-center font-mono text-slate-600">
                              {qa.skipped_count > 0 ? (
                                <span className="text-rose-600 font-bold">{qa.skipped_count}</span>
                              ) : (
                                '0'
                              )}
                            </td>

                            <td className="py-3 px-3 text-center font-mono font-bold text-blue-700">
                              {qa.avg_score ? `${qa.avg_score}%` : '-'}
                            </td>

                            <td className="py-3 px-4 text-right">
                              <div className="flex items-center justify-end gap-1.5">
                                <button
                                  type="button"
                                  onClick={() => handleOpenDetailQa(qa.evaluator_name)}
                                  className="px-2.5 py-1.5 rounded-xl bg-cyan-50 hover:bg-cyan-100 text-cyan-900 border border-cyan-200 text-xs font-bold transition cursor-pointer active:scale-95 shadow-2xs inline-flex items-center gap-1"
                                  title="Lihat detail tiket pengerjaan & SOP QA"
                                >
                                  <FileCheck2 className="w-3.5 h-3.5 text-cyan-700" />
                                  <span>Detail SOP</span>
                                </button>
                                <button
                                  type="button"
                                  onClick={() => handleOpenQaWorksheet(qa.evaluator_name)}
                                  className="px-2.5 py-1.5 rounded-xl bg-[#0F2744] hover:bg-[#1A365D] text-white text-xs font-bold transition cursor-pointer active:scale-95 shadow-2xs inline-flex items-center gap-1"
                                  title="Buka lembar kerja evaluasi QA"
                                >
                                  <ClipboardCheck className="w-3.5 h-3.5" />
                                  <span>Lembar</span>
                                </button>
                              </div>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          ) : (
            /* ========================================================================= */
            /* GRID CARDS VIEW WITH AUTO-SPOTLIGHT                                       */
            /* ========================================================================= */
            <div
              ref={monitoringScrollContainerRef}
              onMouseEnter={() => setIsHoveredAutoScroll(true)}
              onMouseLeave={() => setIsHoveredAutoScroll(false)}
              className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 pr-1"
            >
              {loadingMonitoring && (!monitoringData.evaluators || monitoringData.evaluators.length === 0) ? (
                <div className="col-span-full corp-card p-12 text-center text-slate-500 space-y-2">
                  <RefreshCw className="w-6 h-6 animate-spin mx-auto text-[#0F2744]" />
                  <p className="text-xs font-bold text-slate-700">Memuat status pengerjaan QA Evaluator...</p>
                </div>
              ) : filteredEvaluators.length === 0 ? (
                <div className="col-span-full corp-card p-12 text-center text-slate-500 space-y-2">
                  <Users className="w-8 h-8 mx-auto text-slate-300" />
                  <p className="text-xs font-bold text-slate-700">
                    {(!monitoringData.evaluators || monitoringData.evaluators.length === 0)
                      ? 'Belum ada akun QA Evaluator yang terdaftar. Silakan lakukan sinkronisasi atau pembuatan akun QA di Modul Kelola Akun (User Setting).'
                      : 'Tidak ada data QA yang sesuai dengan filter pencarian.'}
                  </p>
                </div>
              ) : (
                filteredEvaluators.map((qa, idx) => {
                  const isEvaluating = qa.in_progress_count > 0;
                  const isAchieved = qa.completed_count >= qa.target_quota && qa.target_quota > 0;
                  const activeTicket = qa.active_ticket_primary;
                  const isSpotlighted = autoScrollActive && (idx === (activeSpotlightIndex % filteredEvaluators.length));

                  return (
                    <div
                      key={qa.evaluator_name}
                      ref={(el) => (spotlightItemRefs.current[qa.evaluator_name] = el)}
                      className={`corp-card p-4 space-y-3 flex flex-col justify-between transition-all duration-300 relative ${isEvaluating
                        ? 'border-amber-400 bg-gradient-to-b from-amber-50/40 to-white shadow-md ring-2 ring-amber-300/80 scale-[1.01]'
                        : isSpotlighted
                          ? 'border-blue-400 ring-2 ring-blue-300/60 shadow-md scale-[1.01]'
                          : isAchieved
                            ? 'border-emerald-300 bg-emerald-50/10'
                            : 'hover:border-slate-300'
                        }`}
                    >
                      {/* Active Spotlight Progress Bar Indicator */}
                      {isSpotlighted && (
                        <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-blue-500 via-amber-400 to-blue-500 animate-pulse rounded-t-2xl"></div>
                      )}

                      <div>
                        {/* Top QA Identity & Status Pill */}
                        <div className="space-y-2 mb-2.5 pb-2 border-b border-slate-100">
                          <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2 min-w-0">
                              <div className="relative">
                                <div className={`w-8 h-8 rounded-xl flex items-center justify-center font-black text-xs flex-shrink-0 shadow-2xs ${isEvaluating
                                  ? 'bg-amber-200 text-amber-950 border border-amber-400 ring-1 ring-amber-300'
                                  : isAchieved
                                    ? 'bg-emerald-100 text-emerald-900 border border-emerald-300'
                                    : 'bg-slate-100 text-slate-800 border border-slate-200'
                                  }`}>
                                  {qa.evaluator_name.charAt(0)}
                                </div>
                                <span
                                  className={`absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 rounded-full border-2 border-white ${qa.is_online ? 'bg-emerald-500 ring-1 ring-emerald-300 animate-pulse' : 'bg-slate-300'
                                    }`}
                                  title={qa.is_online ? 'Online sekarang' : (qa.last_seen_text || 'Offline')}
                                />
                              </div>
                              <div className="min-w-0">
                                <h3 className="text-xs font-bold text-slate-900 truncate leading-tight flex items-center gap-1.5" title={qa.evaluator_name}>
                                  <span>{qa.evaluator_name}</span>
                                  {isEvaluating && (
                                    <span className="w-1.5 h-1.5 rounded-full bg-amber-500 animate-ping"></span>
                                  )}
                                </h3>
                                <p className="text-[10px] text-slate-500 font-medium leading-none mt-0.5">
                                  QA Evaluator • SMG
                                </p>
                              </div>
                            </div>

                            {/* Activity Status Badge */}
                            {isEvaluating ? (
                              <span className="px-1.5 py-0.5 rounded-md text-[8.5px] font-bold bg-amber-50 text-amber-900 border border-amber-300 inline-flex items-center gap-1 animate-pulse flex-shrink-0 whitespace-nowrap shadow-2xs">
                                <span className="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                                Sedang Menilai
                              </span>
                            ) : isAchieved ? (
                              <span className="px-1.5 py-0.5 rounded-md text-[8.5px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-300 inline-flex items-center gap-1 flex-shrink-0 whitespace-nowrap">
                                <CheckCircle2 className="w-2 h-2 text-emerald-600" />
                                Kuota Tercapai
                              </span>
                            ) : (
                              <span className="px-1.5 py-0.5 rounded-md text-[8.5px] font-semibold bg-blue-50/80 text-blue-700 border border-blue-200 inline-flex items-center gap-1 flex-shrink-0 whitespace-nowrap">
                                <Clock className="w-2 h-2 text-blue-500" />
                                Antrean Siap
                              </span>
                            )}
                          </div>

                          {/* Dual Status Row: Presence (Online/Offline) & Work Duty Status */}
                          <div className="flex items-center justify-between gap-2 text-[10px] pt-1 border-t border-slate-100/60">
                            {/* Online Presence Status */}
                            <div
                              className="flex items-center gap-1.5 min-w-0 cursor-default"
                              title={qa.last_seen_text || (qa.is_online ? 'Online sekarang' : 'Offline')}
                            >
                              <span className={`w-2 h-2 rounded-full flex-shrink-0 ${qa.is_online ? 'bg-emerald-500 ring-2 ring-emerald-200 animate-pulse' : 'bg-slate-300'
                                }`} />
                              <span className={`text-[10px] font-bold truncate ${qa.is_online ? 'text-emerald-700' : 'text-slate-400'
                                }`}>
                                {qa.is_online ? 'Online' : (qa.last_seen_text || 'Offline')}
                              </span>
                            </div>

                            {/* Work Duty Status */}
                            <span className={`px-2 py-0.5 text-[9px] font-bold rounded-md border inline-flex items-center gap-1 whitespace-nowrap ${qa.is_on_duty
                              ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                              : 'bg-slate-100 text-slate-600 border-slate-200'
                              }`}>
                              <span>{qa.is_on_duty ? 'ON DUTY' : (qa.duty_status_label || 'STANDBY')}</span>
                            </span>
                          </div>
                        </div>

                        {/* Progress Bar & Percentage */}
                        <div className="space-y-1 my-2">
                          <div className="flex items-center justify-between text-[11px]">
                            <span className="font-bold text-slate-700">
                              Progres: <strong className="text-slate-900">{qa.completed_count}</strong> / {qa.target_quota} Tiket
                            </span>
                            <span className="font-mono font-black text-slate-900">
                              {qa.achievement_pct}%
                            </span>
                          </div>
                          <div className="w-full bg-slate-100 rounded-full h-2 overflow-hidden">
                            <div
                              className={`h-full rounded-full transition-all duration-300 ${isAchieved
                                ? 'bg-emerald-500'
                                : qa.achievement_pct > 50
                                  ? 'bg-blue-600'
                                  : 'bg-[#0F2744]'
                                }`}
                              style={{ width: `${Math.min(100, Math.max(3, qa.achievement_pct))}%` }}
                            ></div>
                          </div>
                        </div>

                        {/* CURRENT ACTIVE HANDLING HIGHLIGHT BOX */}
                        <div className={`p-2.5 rounded-xl border text-xs my-2.5 ${isEvaluating
                          ? 'bg-amber-100/70 border-amber-300 text-amber-950 shadow-2xs ring-1 ring-amber-300/60'
                          : 'bg-slate-50/80 border-slate-200 text-slate-600'
                          }`}>
                          {isEvaluating && activeTicket ? (
                            <div className="space-y-1">
                              <div className="flex items-center justify-between text-[10px] font-black uppercase text-amber-900">
                                <span className="inline-flex items-center gap-1">
                                  <Activity className="w-3 h-3 text-amber-700 animate-spin" />
                                  Tiket Sedang Dinilai
                                </span>
                                <span className="font-mono text-amber-800 bg-amber-200/80 px-1.5 py-0.2 rounded font-bold">{activeTicket.time_display || 'Saat ini'}</span>
                              </div>
                              <div className="font-mono font-black text-xs text-slate-950 flex items-center gap-1.5">
                                <span>#{activeTicket.ticket_id}</span>
                                <span>•</span>
                                <span className="text-amber-800 uppercase px-1.5 py-0.2 bg-amber-200/60 rounded text-[10px]">{activeTicket.channel}</span>
                              </div>
                              <div className="text-[11px] font-bold text-slate-900 truncate">
                                CSO: {activeTicket.agent_name}
                              </div>
                            </div>
                          ) : (
                            <div className="flex items-center gap-2 py-0.5 text-slate-500">
                              <Inbox className="w-4 h-4 text-slate-400 flex-shrink-0" />
                              <span className="text-[11px] leading-tight">
                                Menunggu pengerjaan ({qa.assigned_count} tiket siap dinilai)
                              </span>
                            </div>
                          )}
                        </div>

                        {/* Stats Mini Grid */}
                        <div className="grid grid-cols-4 gap-1.5 text-center text-[10px] pt-1">
                          <div className="bg-slate-50 p-1.5 rounded-lg border border-slate-200/60">
                            <span className="text-slate-500 block">Antrean</span>
                            <strong className="font-mono text-slate-800 text-xs">{qa.assigned_count}</strong>
                          </div>
                          <div className="bg-emerald-50/60 p-1.5 rounded-lg border border-emerald-200/60">
                            <span className="text-emerald-700 block">Selesai</span>
                            <strong className="font-mono text-emerald-900 text-xs">{qa.completed_count}</strong>
                          </div>
                          <div className={`p-1.5 rounded-lg border ${qa.skipped_count > 0 ? 'bg-rose-50 border-rose-200' : 'bg-slate-50/60 border-slate-200/60'}`}>
                            <span className={`${qa.skipped_count > 0 ? 'text-rose-700' : 'text-slate-500'} block`}>Skip</span>
                            <strong className={`font-mono text-xs ${qa.skipped_count > 0 ? 'text-rose-900 font-black' : 'text-slate-800'}`}>
                              {qa.skipped_count || 0}
                            </strong>
                          </div>
                          <div className="bg-blue-50/60 p-1.5 rounded-lg border border-blue-200/60">
                            <span className="text-blue-700 block">Rata CA</span>
                            <strong className="font-mono text-blue-900 text-xs">
                              {qa.avg_score ? `${qa.avg_score}%` : '-'}
                            </strong>
                          </div>
                        </div>

                        {/* Deficit Alert & Quick Extra Quota Action */}
                        {qa.assigned_count < (qa.daily_target || singleDailyTarget || 15) && (
                          <div className="mt-2 p-2 bg-amber-50/90 border border-amber-300 rounded-xl flex items-center justify-between text-[11px]">
                            <div className="flex items-center gap-1.5 text-amber-950 font-bold">
                              <AlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                              <span>Kurang {(qa.daily_target || singleDailyTarget || 15) - qa.assigned_count} Tiket</span>
                              <span className="text-[10px] text-amber-700 font-normal">({qa.assigned_count}/{qa.daily_target || singleDailyTarget || 15})</span>
                            </div>
                            {isSupervisor && (
                              <button
                                type="button"
                                onClick={() => {
                                  navigate(`/auto-distribution?action=extra_quota&qa=${encodeURIComponent(qa.evaluator_name)}`);
                                }}
                                className="px-2 py-0.5 rounded-md bg-amber-500 hover:bg-amber-600 text-slate-950 font-black text-[10px] transition cursor-pointer shadow-2xs flex items-center gap-0.5 active:scale-95"
                                title="Buka mitigasi penambahan kuota SPV per kategori"
                              >
                                <span>+ Kuota SPV</span>
                                <ChevronRight className="w-3 h-3" />
                              </button>
                            )}
                          </div>
                        )}
                      </div>

                      {/* Action Buttons: Detail QA & Jump to Worksheet */}
                      <div className="pt-2 border-t border-slate-100 grid grid-cols-2 gap-1.5">
                        <button
                          type="button"
                          onClick={() => handleOpenDetailQa(qa.evaluator_name)}
                          className="py-2 px-2 rounded-xl bg-cyan-50 hover:bg-cyan-100 text-cyan-950 border border-cyan-200 text-xs font-bold transition flex items-center justify-center gap-1 cursor-pointer active:scale-95 shadow-2xs"
                          title="Lihat kepatuhan SOP & detail tiket QA"
                        >
                          <FileCheck2 className="w-3.5 h-3.5 text-cyan-700" />
                          <span>Detail SOP</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => handleOpenQaWorksheet(qa.evaluator_name)}
                          className="btn-primary py-2 px-2 text-xs font-bold flex items-center justify-center gap-1 cursor-pointer active:scale-95 shadow-2xs"
                          title="Buka lembar kerja penilaian"
                        >
                          <ClipboardCheck className="w-3.5 h-3.5" />
                          <span>Buka Lembar</span>
                        </button>
                      </div>
                    </div>
                  );
                })
              )}
            </div>
          )}
        </div>
      )}

      {/* ========================================================================= */}
      {/* SECTION B: SUPERVISOR AUDIT KINERJA & PELACAKAN TANGGAL / MINGGU          */}
      {/* ========================================================================= */}
      {isSupervisor && viewMode === 'audit' && (
        <div className="space-y-4 sm:space-y-5 animate-in fade-in duration-200">
          {/* B1. AUDIT KPI SUMMARY BANNER */}
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 sm:gap-4">
            {/* Tiket Menggantung / Abandoned */}
            <div className={`corp-card p-4 flex flex-col justify-between border-2 ${(auditData.summary?.total_stalled_tickets || 0) > 0
              ? 'border-rose-300 bg-rose-50/30 ring-2 ring-rose-200'
              : 'border-emerald-200 bg-emerald-50/20'
              }`}>
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black uppercase tracking-wider text-rose-900">
                  Tiket Menggantung
                </span>
                <ShieldAlert className={`w-4 h-4 ${(auditData.summary?.total_stalled_tickets || 0) > 0 ? 'text-rose-600 animate-bounce' : 'text-emerald-600'
                  }`} />
              </div>
              <div className="mt-2">
                <div className="text-2xl font-black text-rose-900 tracking-tight leading-none">
                  {auditData.summary?.total_stalled_tickets || 0} <span className="text-xs font-bold text-rose-700">Kasus</span>
                </div>
                <div className="text-[11px] text-rose-700 font-medium mt-1">
                  {(auditData.summary?.qas_with_stalled_tickets || 0) > 0
                    ? `${auditData.summary?.qas_with_stalled_tickets} QA belum menyelesaikan tiket aktif`
                    : 'Tidak ada tiket tertunda'}
                </div>
              </div>
            </div>

            {/* Tiket Dilewati / Skip */}
            <div
              onClick={() => setAuditSubTab('skipped')}
              className={`corp-card p-4 flex flex-col justify-between cursor-pointer transition hover:border-purple-300 ${(auditData.skipped_tickets?.length || auditData.summary?.total_skipped_tickets || 0) > 0
                ? 'border-purple-200 bg-purple-50/20 hover:bg-purple-50/40'
                : 'border-slate-200'
                }`}
            >
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-purple-900 uppercase tracking-wider">Tiket Dilewati / Skip</span>
                <SkipForward className="w-4 h-4 text-purple-600" />
              </div>
              <div className="mt-2">
                <div className="text-2xl font-black text-purple-950 tracking-tight leading-none font-mono">
                  {auditData.skipped_tickets?.length || auditData.summary?.total_skipped_tickets || 0} <span className="text-xs font-bold text-purple-700">Tiket</span>
                </div>
                <div className="text-[11px] text-purple-700 font-medium mt-1 flex items-center justify-between">
                  <span>Alasan tidak valid / skip</span>
                  <span className="text-[10px] font-bold underline">Lihat →</span>
                </div>
              </div>
            </div>

            {/* QA Temuan Audit */}
            <div className="corp-card p-4 flex flex-col justify-between border-amber-200 bg-amber-50/20">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-amber-800 uppercase tracking-wider">QA Temuan Audit</span>
                <AlertTriangle className="w-4 h-4 text-amber-600" />
              </div>
              <div className="mt-2">
                <div className="text-2xl font-black text-amber-900 tracking-tight leading-none">
                  {(auditData.evaluators || []).filter(q => q.discipline_status === 'SERING_MENINGGALKAN_PEKERJAAN').length} <span className="text-xs font-bold text-amber-700">QA</span>
                </div>
                <div className="text-[11px] text-amber-700 font-medium mt-1">
                  Status: Sering Menggantung
                </div>
              </div>
            </div>

            {/* Total Hari Stagnan */}
            <div className="corp-card p-4 flex flex-col justify-between">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider">Total Hari Stagnan</span>
                <Calendar className="w-4 h-4 text-[#0F2744]" />
              </div>
              <div className="mt-2">
                <div className="text-2xl font-black text-slate-900 tracking-tight leading-none">
                  {auditData.summary?.total_stagnant_days || 0} <span className="text-xs font-bold text-slate-500">Hari Kerja</span>
                </div>
                <div className="text-[11px] text-slate-500 font-medium mt-1">
                  Ada antrean namun 0 pengerjaan
                </div>
              </div>
            </div>

            {/* Skor Disiplin Tim */}
            <div className="corp-card p-4 flex flex-col justify-between border-blue-200 bg-blue-50/20 col-span-2 sm:col-span-1">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-bold text-blue-800 uppercase tracking-wider">Skor Disiplin Tim</span>
                <Award className="w-4 h-4 text-blue-600" />
              </div>
              <div className="mt-2">
                <div className="text-2xl font-black text-blue-900 tracking-tight leading-none font-mono">
                  {auditData.summary?.team_audit_score || 100}%
                </div>
                <div className="text-[11px] text-blue-700 font-medium mt-1">
                  Audit Disiplin & SLA
                </div>
              </div>
            </div>
          </div>

          {/* B2. AUDIT SUB-TABS SELECTOR & SEARCH - NATIVE MOBILE HORIZONTAL SWIPEABLE CHIPS */}
          <div className="corp-card p-3 sm:p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 sm:gap-3">
            <div className="flex items-center gap-2 overflow-x-auto no-scrollbar py-0.5 px-0.5 -mx-0.5 scroll-smooth snap-x">
              <button
                type="button"
                onClick={() => setAuditSubTab('weekly')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${auditSubTab === 'weekly'
                  ? 'bg-[#0F2744] text-white shadow-sm ring-1 ring-[#0F2744]'
                  : 'bg-slate-100 hover:bg-slate-200 text-slate-700'
                  }`}
              >
                <CalendarDays className="w-3.5 h-3.5" />
                <span>Pelacakan Mingguan (W1 - W5)</span>
              </button>

              <button
                type="button"
                onClick={() => setAuditSubTab('daily')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${auditSubTab === 'daily'
                  ? 'bg-[#0F2744] text-white shadow-sm ring-1 ring-[#0F2744]'
                  : 'bg-slate-100 hover:bg-slate-200 text-slate-700'
                  }`}
              >
                <Calendar className="w-3.5 h-3.5" />
                <span>Pelacakan Harian (Per Tanggal)</span>
              </button>

              <button
                type="button"
                onClick={() => setAuditSubTab('findings')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${auditSubTab === 'findings'
                  ? 'bg-rose-600 text-white shadow-sm ring-1 ring-rose-500'
                  : 'bg-rose-50 hover:bg-rose-100 text-rose-800 border border-rose-200'
                  }`}
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                <span>Temuan Menggantung ({auditData.summary?.total_stalled_tickets || 0})</span>
              </button>

              <button
                type="button"
                onClick={() => setAuditSubTab('skipped')}
                className={`shrink-0 snap-start px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap active:scale-95 touch-manipulation ${auditSubTab === 'skipped'
                  ? 'bg-purple-700 text-white shadow-sm ring-1 ring-purple-600'
                  : 'bg-purple-50 hover:bg-purple-100 text-purple-900 border border-purple-200'
                  }`}
              >
                <SkipForward className="w-3.5 h-3.5" />
                <span>Tiket Dilewati ({auditData.skipped_tickets?.length || auditData.summary?.total_skipped_tickets || 0})</span>
              </button>
            </div>

            {/* QA Search */}
            <div className="relative w-full sm:w-64">
              <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
              <input
                type="text"
                value={auditSearch}
                onChange={(e) => setAuditSearch(e.target.value)}
                placeholder="Cari nama QA untuk audit..."
                className="w-full pl-9 pr-3 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:bg-white focus:ring-1 focus:ring-[#0F2744] focus:border-[#0F2744] transition-all"
              />
            </div>
          </div>

          {/* B3. SUB-VIEW 1: PELACAKAN MINGGUAN (W1 - W5) */}
          {auditSubTab === 'weekly' && (
            <div className="corp-card overflow-hidden divide-y divide-slate-200 shadow-sm">
              <div className="p-4 bg-slate-50/80 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                  <h3 className="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-1.5">
                    <CalendarDays className="w-4 h-4 text-[#0F2744]" />
                    Matriks Progres Mingguan QA (Periode {selectedMonth})
                  </h3>
                  <p className="text-[11px] text-slate-500 mt-0.5">
                    Target mingguan ideal: <strong>~{(() => {
                      const avgQuota = auditData.evaluators?.length > 0
                        ? Math.round(auditData.evaluators.reduce((acc, q) => acc + (Number(q.target_quota) || 0), 0) / auditData.evaluators.length)
                        : (stats?.target_quota || 370);
                      return `${(avgQuota / 4).toFixed(1)} tiket / minggu per QA Evaluator (Pace ${avgQuota} Kuota / Bulan)`;
                    })()}</strong>.
                  </p>
                </div>
              </div>

              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-100/90 text-slate-700 font-bold uppercase text-[10px] tracking-wider border-b border-slate-200">
                    <tr>
                      <th className="py-3 px-4">Nama QA Evaluator</th>
                      <th className="py-3 px-3 text-center">Target Kuota</th>
                      <th className="py-3 px-3 text-center bg-blue-50/50">W1 (Tgl 1-7)</th>
                      <th className="py-3 px-3 text-center bg-blue-50/50">W2 (Tgl 8-14)</th>
                      <th className="py-3 px-3 text-center bg-blue-50/50">W3 (Tgl 15-21)</th>
                      <th className="py-3 px-3 text-center bg-blue-50/50">W4 (Tgl 22-28)</th>
                      <th className="py-3 px-3 text-center bg-blue-50/50">W5 (Tgl 29-31)</th>
                      <th className="py-3 px-3 text-center">Total Selesai</th>
                      <th className="py-3 px-3 text-center">Skor Disiplin</th>
                      <th className="py-3 px-3 text-center">Status Audit</th>
                      <th className="py-3 px-4 text-right">Aksi</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-200">
                    {loadingAudit && (!auditData.evaluators || auditData.evaluators.length === 0) ? (
                      <tr>
                        <td colSpan={11} className="py-10 text-center text-slate-500">
                          <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-2 text-[#0F2744]" />
                          Memuat audit mingguan QA...
                        </td>
                      </tr>
                    ) : filteredAuditEvaluators.length === 0 ? (
                      <tr>
                        <td colSpan={11} className="py-8 text-center text-slate-500">
                          Tidak ada data audit yang ditemukan.
                        </td>
                      </tr>
                    ) : (
                      filteredAuditEvaluators.map((qa) => {
                        const isViolator = qa.discipline_status === 'SERING_MENINGGALKAN_PEKERJAAN';
                        const isWarning = qa.discipline_status === 'PERLU_PERHATIAN';

                        return (
                          <tr
                            key={qa.evaluator_name}
                            className={`hover:bg-slate-50/80 transition-colors ${isViolator ? 'bg-rose-50/30' : isWarning ? 'bg-amber-50/20' : ''
                              }`}
                          >
                            <td className="py-3 px-4">
                              <div className="flex items-center gap-2">
                                <span className="font-bold text-slate-900">{qa.evaluator_name}</span>
                                <span className={`px-1.5 py-0.2 rounded text-[9px] font-bold whitespace-nowrap inline-flex items-center gap-1 ${qa.is_on_duty
                                  ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                                  : 'bg-slate-100 text-slate-600 border border-slate-300'
                                  }`}>
                                  {qa.is_on_duty ? '🟢 Duty' : '⚪ Off'}
                                </span>
                              </div>
                              <div className="text-[10px] text-slate-500 mt-0.5 flex items-center gap-2">
                                <span>{qa.work_days_count || qa.active_days_count || 0} Hari Kerja</span>
                                <span>•</span>
                                <span>{qa.off_days_count || 0} Hari Libur</span>
                                {qa.stalled_tickets_count > 0 && (
                                  <span className="text-rose-700 font-bold">⚠️ {qa.stalled_tickets_count} menggantung</span>
                                )}
                              </div>
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-bold text-slate-700">
                              {qa.target_quota}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-blue-900 bg-blue-50/30">
                              {qa.weekly_progress?.W1?.completed || 0}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-blue-900 bg-blue-50/30">
                              {qa.weekly_progress?.W2?.completed || 0}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-blue-900 bg-blue-50/30">
                              {qa.weekly_progress?.W3?.completed || 0}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-blue-900 bg-blue-50/30">
                              {qa.weekly_progress?.W4?.completed || 0}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-blue-900 bg-blue-50/30">
                              {qa.weekly_progress?.W5?.completed || 0}
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black text-emerald-900">
                              {qa.completed_count} <span className="text-[10px] font-normal text-slate-500">({qa.achievement_pct}%)</span>
                            </td>
                            <td className="py-3 px-3 text-center font-mono font-black">
                              <span className={`px-2 py-0.5 rounded text-[11px] ${qa.audit_score >= 85
                                ? 'bg-emerald-100 text-emerald-800'
                                : qa.audit_score >= 70
                                  ? 'bg-amber-100 text-amber-800'
                                  : 'bg-rose-100 text-rose-800 border border-rose-300 font-black'
                                }`}>
                                {qa.audit_score}%
                              </span>
                            </td>
                            <td className="py-3 px-3 text-center">
                              {isViolator ? (
                                <span className="px-2 py-0.5 rounded-full text-[9px] font-black bg-rose-100 text-rose-800 border border-rose-300 inline-flex items-center gap-1">
                                  <ShieldAlert className="w-2.5 h-2.5 text-rose-600" />
                                  Sering Menggantung
                                </span>
                              ) : isWarning ? (
                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-amber-100 text-amber-800 border border-amber-300 inline-flex items-center gap-1">
                                  <AlertTriangle className="w-2.5 h-2.5 text-amber-600" />
                                  Perlu Perhatian
                                </span>
                              ) : (
                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-300 inline-flex items-center gap-1">
                                  <CheckCircle2 className="w-2.5 h-2.5 text-emerald-600" />
                                  Disiplin Tinggi
                                </span>
                              )}
                            </td>
                            <td className="py-3 px-4 text-right">
                              <button
                                type="button"
                                onClick={() => handleOpenQaWorksheet(qa.evaluator_name)}
                                className="px-2.5 py-1 rounded-lg bg-[#0F2744] hover:bg-[#1A365D] text-white text-[11px] font-bold transition cursor-pointer active:scale-95 shadow-2xs inline-flex items-center gap-1"
                              >
                                <span>Buka Lembar</span>
                                <ChevronRight className="w-3 h-3" />
                              </button>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          )}

          {/* B4. SUB-VIEW 2: PELACAKAN HARIAN (PER TANGGAL) */}
          {auditSubTab === 'daily' && (
            <div className="corp-card p-5 space-y-4 shadow-sm">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div>
                  <h3 className="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-1.5">
                    <Calendar className="w-4 h-4 text-[#0F2744]" />
                    Aktivitas Pengerjaan Harian QA (Heatmap & Konsistensi)
                  </h3>
                  <p className="text-[11px] text-slate-500 mt-0.5">
                    Memantau tanggal aktif dan mendeteksi hari di mana QA tidak mengerjakan tiket sama sekali (Stagnan).
                  </p>
                </div>
              </div>

              {/* Daily Matrix Table */}
              <div className="overflow-x-auto max-h-[500px] overflow-y-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-100 sticky top-0 z-10 text-slate-700 font-bold uppercase text-[10px] tracking-wider border-b border-slate-200">
                    <tr>
                      <th className="py-2.5 px-3 bg-slate-100">Nama QA Evaluator</th>
                      {(auditData.dates_list || []).map((dt) => {
                        const dayNum = dt.split('-')[2];
                        return (
                          <th key={dt} className="py-2 px-1 text-center font-mono text-[10px] min-w-[32px]">
                            {dayNum}
                          </th>
                        );
                      })}
                      <th className="py-2.5 px-3 text-center bg-slate-100">Total Selesai</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-200">
                    {filteredAuditEvaluators.map((qa) => {
                      return (
                        <tr key={qa.evaluator_name} className="hover:bg-slate-50">
                          <td className="py-2.5 px-3 font-bold text-slate-900 whitespace-nowrap">
                            {qa.evaluator_name}
                          </td>
                          {(auditData.dates_list || []).map((dt) => {
                            const count = qa.daily_activity ? (qa.daily_activity[dt] || 0) : 0;
                            const isStagnant = qa.stagnant_dates && qa.stagnant_dates.includes(dt);

                            return (
                              <td key={dt} className="py-1 px-1 text-center">
                                {count > 0 ? (
                                  <span
                                    title={`Tgl ${dt}: ${count} tiket selesai`}
                                    className={`w-6 h-6 rounded-md inline-flex items-center justify-center font-mono font-bold text-[10px] ${count >= 5
                                      ? 'bg-emerald-600 text-white font-black'
                                      : count >= 2
                                        ? 'bg-emerald-100 text-emerald-900'
                                        : 'bg-blue-100 text-blue-900'
                                      }`}
                                  >
                                    {count}
                                  </span>
                                ) : isStagnant ? (
                                  <span
                                    title={`Tgl ${dt}: 0 pengerjaan (Hari Kerja Stagnan)`}
                                    className="w-6 h-6 rounded-md inline-flex items-center justify-center font-mono text-[10px] bg-rose-50 text-rose-600 border border-rose-200"
                                  >
                                    0
                                  </span>
                                ) : (
                                  <span className="w-6 h-6 rounded-md inline-flex items-center justify-center font-mono text-[10px] text-slate-300">
                                    -
                                  </span>
                                )}
                              </td>
                            );
                          })}
                          <td className="py-2.5 px-3 text-center font-mono font-black text-emerald-900">
                            {qa.completed_count}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>

              {/* Heatmap Legend */}
              <div className="flex items-center gap-4 text-[11px] text-slate-600 pt-2 border-t border-slate-100 flex-wrap">
                <span className="font-bold text-slate-800">Keterangan:</span>
                <div className="flex items-center gap-1.5">
                  <span className="w-4 h-4 rounded bg-emerald-600 inline-block"></span>
                  <span>Produktif Tinggi (&gt;= 5 Tiket)</span>
                </div>
                <div className="flex items-center gap-1.5">
                  <span className="w-4 h-4 rounded bg-emerald-100 border border-emerald-300 inline-block"></span>
                  <span>Produktif (2 - 4 Tiket)</span>
                </div>
                <div className="flex items-center gap-1.5">
                  <span className="w-4 h-4 rounded bg-rose-50 border border-rose-300 inline-block"></span>
                  <span>Hari Kerja Stagnan (0 Pengerjaan)</span>
                </div>
              </div>
            </div>
          )}

          {/* B5. SUB-VIEW 3: DAFTAR TEMUAN AUDIT (TIKET MENGGANTUNG & DISIPLIN) */}
          {auditSubTab === 'findings' && (
            <div className="space-y-4">
              <div className="corp-card p-4 bg-rose-50/50 border-rose-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                  <ShieldAlert className="w-5 h-5 text-rose-600 flex-shrink-0" />
                  <div>
                    <h3 className="text-xs font-black text-rose-900 uppercase">
                      Monitoring Tiket In Progress Tertunda
                    </h3>
                    <p className="text-[11px] text-rose-800 mt-0.5">
                      Daftar tiket berstatus <strong>IN PROGRESS</strong> yang belum diselesaikan melebihi batas waktu (&gt; 30 menit).
                    </p>
                  </div>
                </div>

                <div className="text-xs text-rose-900 font-bold bg-white px-3 py-1.5 rounded-xl border border-rose-200 self-start sm:self-auto shadow-2xs">
                  Total Temuan: {auditData.summary?.total_stalled_tickets || 0} Tiket
                </div>
              </div>

              {/* Cards Grid per QA with Audited Findings */}
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {filteredAuditEvaluators.map((qa) => {
                  const hasStalled = qa.stalled_tickets_count > 0;
                  const isViolator = qa.discipline_status === 'SERING_MENINGGALKAN_PEKERJAAN';

                  return (
                    <div
                      key={qa.evaluator_name}
                      className={`corp-card p-5 space-y-3.5 transition-all ${hasStalled
                        ? 'border-2 border-rose-300 bg-rose-50/10 shadow-sm'
                        : 'border-slate-200'
                        }`}
                    >
                      {/* Card Header */}
                      <div className="flex items-start justify-between gap-2 border-b border-slate-100 pb-3">
                        <div className="flex items-center gap-2.5">
                          <div className={`w-9 h-9 rounded-xl flex items-center justify-center font-bold text-xs ${hasStalled ? 'bg-rose-100 text-rose-900 border border-rose-300' : 'bg-slate-100 text-slate-800'
                            }`}>
                            {(qa.evaluator_name || 'Q').charAt(0)}
                          </div>
                          <div>
                            <h4 className="text-xs font-black text-slate-900">{qa.evaluator_name}</h4>
                            <span className="text-[10px] text-slate-500">QA Evaluator Site Semarang</span>
                          </div>
                        </div>

                        <div className="text-right">
                          <div className="text-[10px] font-bold text-slate-500 uppercase">Skor Disiplin</div>
                          <div className={`font-mono text-base font-black ${qa.audit_score >= 85 ? 'text-emerald-700' : qa.audit_score >= 70 ? 'text-amber-700' : 'text-rose-600'
                            }`}>
                            {qa.audit_score}%
                          </div>
                        </div>
                      </div>

                      {/* Stalled Tickets List */}
                      {hasStalled ? (
                        <div className="space-y-2">
                          <div className="flex items-center justify-between text-[11px] font-black text-rose-900 uppercase">
                            <span className="inline-flex items-center gap-1">
                              <ShieldAlert className="w-3.5 h-3.5 text-rose-600 animate-pulse" />
                              Tiket In-Progress Tertunda ({qa.stalled_tickets_count} Kasus):
                            </span>
                          </div>

                          <div className="space-y-2">
                            {(qa.stalled_tickets || []).map((st) => (
                              <div
                                key={st.id}
                                className="p-3 bg-rose-50 border border-rose-200 rounded-xl space-y-1.5"
                              >
                                <div className="flex items-center justify-between gap-2">
                                  <span className="font-mono text-xs font-black text-slate-900">
                                    #{st.ticket_id}
                                  </span>
                                  <span className="px-2 py-0.5 rounded-full text-[9px] font-black bg-rose-600 text-white animate-pulse">
                                    Durasi: {st.duration_text}
                                  </span>
                                </div>

                                <div className="text-xs text-slate-800">
                                  CSO: <strong>{st.agent_name}</strong> ({st.agent_nik}) • Kanal: <strong className="uppercase">{st.channel}</strong>
                                </div>
                                <div className="text-[10px] text-slate-500">
                                  Mulai dikerjakan: <strong>{st.started_time_display}</strong> (belum disimpan/diselesaikan)
                                </div>

                                {/* Reassign Button directly from audit */}
                                <div className="pt-1.5 flex items-center justify-end gap-2 border-t border-rose-200/60">
                                  <button
                                    type="button"
                                    onClick={() => handleOpenReassignModal({
                                      id: st.id,
                                      ticket_id: st.ticket_id,
                                      agent_name: st.agent_name,
                                      agent_nik: st.agent_nik,
                                      evaluator_name: qa.evaluator_name
                                    })}
                                    className="px-2.5 py-1 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-[11px] font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 shadow-2xs"
                                  >
                                    <ArrowRightLeft className="w-3 h-3" />
                                    <span>Pindahkan (Reassign)</span>
                                  </button>
                                </div>
                              </div>
                            ))}
                          </div>
                        </div>
                      ) : (
                        <div className="p-3 bg-emerald-50/60 border border-emerald-200 rounded-xl flex items-center gap-2 text-xs text-emerald-900">
                          <CheckCircle2 className="w-4 h-4 text-emerald-600 flex-shrink-0" />
                          <span>Tidak ada tiket tertunda. Pengerjaan berjalan tertib dan tepat waktu.</span>
                        </div>
                      )}

                      {/* Stagnant Days Warning */}
                      {qa.stagnant_days_count > 0 && (
                        <div className="text-[11px] text-slate-600 bg-slate-50 p-2 rounded-lg border border-slate-200 flex items-center justify-between">
                          <span>Hari Kerja Tanpa Pengerjaan (Stagnan):</span>
                          <strong className="text-amber-800 font-mono">{qa.stagnant_days_count} Hari</strong>
                        </div>
                      )}

                      {/* Card Bottom Footer */}
                      <div className="pt-2 border-t border-slate-100 flex items-center justify-between gap-2">
                        <div className="text-[11px] text-slate-500">
                          Realisasi: <strong className="text-slate-800">{qa.completed_count}</strong> / {qa.target_quota} Selesai
                        </div>
                        <button
                          type="button"
                          onClick={() => handleOpenQaWorksheet(qa.evaluator_name)}
                          className="btn-secondary py-1.5 px-3 text-xs font-bold text-slate-800 flex items-center gap-1 cursor-pointer"
                        >
                          <span>Periksa Lembar Kerja</span>
                          <ChevronRight className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
          )}

          {/* B6. SUB-VIEW 4: AUDIT TIKET DILEWATI / SKIP (ABANDON / INVALID) */}
          {auditSubTab === 'skipped' && (
            <div className="space-y-4">
              {/* Header Card & Reason Breakdown */}
              <div className="corp-card p-4 bg-purple-50/50 border-purple-200 flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                  <div className="w-9 h-9 rounded-xl bg-purple-100 text-purple-800 border border-purple-300 flex items-center justify-center flex-shrink-0">
                    <SkipForward className="w-5 h-5 text-purple-700" />
                  </div>
                  <div>
                    <h3 className="text-xs font-black text-purple-950 uppercase flex items-center gap-2">
                      <span>Audit Tiket Dilewati / Skip (Abandon & Invalid Data)</span>
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-purple-200 text-purple-900">
                        {auditData.skipped_tickets?.length || 0} Tiket
                      </span>
                    </h3>
                    <p className="text-[11px] text-purple-800 mt-0.5">
                      Transparansi penuh data operasional: Memantau seluruh tiket yang dilewati oleh QA Evaluator dengan alasan rekaman kosong, salah routing, kontak tidak valid, dsb.
                    </p>
                  </div>
                </div>

                {/* Filter Reason Badges */}
                <div className="flex items-center gap-1.5 flex-wrap">
                  {[
                    { id: 'all', label: 'Semua Alasan' },
                    { id: 'Recording Kosong / Silent Call', label: 'Recording Kosong' },
                    { id: 'Salah Routing Kanal / Unit', label: 'Salah Kanal' },
                    { id: 'Salah Nomor / Kontak Tidak Valid', label: 'Salah Nomor' },
                    { id: 'Informasi Belum Terverifikasi / Kurang', label: 'Info Kurang' },
                  ].map(cat => {
                    const count = cat.id === 'all'
                      ? (auditData.skipped_tickets?.length || 0)
                      : (auditData.skipped_tickets || []).filter(s => s.skip_reason === cat.id).length;

                    const isSelected = auditSkipReasonFilter === cat.id;

                    return (
                      <button
                        key={cat.id}
                        type="button"
                        onClick={() => setAuditSkipReasonFilter(cat.id)}
                        className={`px-2.5 py-1 rounded-lg text-[10px] font-bold transition cursor-pointer flex items-center gap-1 ${isSelected
                          ? 'bg-purple-800 text-white shadow-2xs'
                          : 'bg-white text-purple-900 border border-purple-200 hover:bg-purple-100/60'
                          }`}
                      >
                        <span>{cat.label}</span>
                        <span className={`px-1 py-0.2 rounded font-mono ${isSelected ? 'bg-purple-900 text-purple-100' : 'bg-purple-100 text-purple-800'}`}>
                          {count}
                        </span>
                      </button>
                    );
                  })}
                </div>
              </div>

              {/* Skipped Tickets Table */}
              <div className="corp-card overflow-hidden divide-y divide-slate-200 shadow-sm">
                <div className="p-4 bg-slate-50/80 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div>
                    <h3 className="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-1.5">
                      <SkipForward className="w-4 h-4 text-purple-700" />
                      Daftar Tiket Dilewati QA (Periode {selectedMonth})
                    </h3>
                    <p className="text-[11px] text-slate-500 mt-0.5">
                      Menampilkan {filteredSkippedTickets.length} dari total {auditData.skipped_tickets?.length || 0} tiket yang dilewati.
                    </p>
                  </div>
                </div>

                <div className="overflow-x-auto">
                  <table className="w-full text-xs text-left">
                    <thead className="bg-slate-100/90 text-slate-700 font-bold uppercase text-[10px] tracking-wider border-b border-slate-200">
                      <tr>
                        <th className="py-3 px-3 text-center">No</th>
                        <th className="py-3 px-4">ID Tiket</th>
                        <th className="py-3 px-3">Kanal</th>
                        <th className="py-3 px-4">Petugas CSO & NIK</th>
                        <th className="py-3 px-4">QA Evaluator</th>
                        <th className="py-3 px-4">Alasan Dilewati (Skip)</th>
                        <th className="py-3 px-3">Waktu Skip</th>
                        <th className="py-3 px-4 text-right">Aksi Supervisor</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-200">
                      {loadingAudit && (!auditData.skipped_tickets || auditData.skipped_tickets.length === 0) ? (
                        <tr>
                          <td colSpan={8} className="py-10 text-center text-slate-500">
                            <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-2 text-[#0F2744]" />
                            Memuat data audit tiket yang dilewati...
                          </td>
                        </tr>
                      ) : filteredSkippedTickets.length === 0 ? (
                        <tr>
                          <td colSpan={8} className="py-10 text-center text-slate-500">
                            <div className="w-12 h-12 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto mb-2 border border-emerald-200">
                              <CheckCircle2 className="w-6 h-6" />
                            </div>
                            <div className="font-bold text-slate-800 text-sm">Tidak Ada Tiket Dilewati</div>
                            <p className="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                              {auditSearch || auditSkipReasonFilter !== 'all'
                                ? 'Tidak ada tiket dilewati yang cocok dengan filter atau pencarian Anda.'
                                : 'Seluruh tiket sampling yang dikerjakan QA dinilai secara valid tanpa ada yang di-skip.'}
                            </p>
                          </td>
                        </tr>
                      ) : (
                        filteredSkippedTickets.map((st, idx) => {
                          return (
                            <tr key={st.id || idx} className="hover:bg-purple-50/20 transition-colors">
                              <td className="py-3 px-3 text-center font-mono text-slate-400 text-[11px]">
                                {idx + 1}
                              </td>
                              <td className="py-3 px-4">
                                <div className="flex items-center gap-1.5">
                                  <span className="font-mono text-xs font-black text-slate-900">
                                    #{st.ticket_id}
                                  </span>
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(st.ticket_id, `skip-${st.id}`)}
                                    title="Salin ID Tiket"
                                    className="text-slate-400 hover:text-slate-700 p-0.5 rounded cursor-pointer"
                                  >
                                    {copiedId === `skip-${st.id}` ? (
                                      <Check className="w-3 h-3 text-emerald-600" />
                                    ) : (
                                      <Copy className="w-3 h-3" />
                                    )}
                                  </button>
                                </div>
                                <div className="text-[10px] text-slate-400 font-mono mt-0.5">
                                  Kategori: {st.category_name}
                                </div>
                              </td>
                              <td className="py-3 px-3">
                                <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200 uppercase font-mono">
                                  {st.channel}
                                </span>
                              </td>
                              <td className="py-3 px-4">
                                <div className="font-bold text-slate-900 text-xs">
                                  {formatAgentName(st.agent_name)}
                                </div>
                                <div className="text-[10px] text-slate-500 font-mono mt-0.5 flex items-center gap-1.5">
                                  <span>NIK: {st.agent_nik}</span>
                                  <span>•</span>
                                  <span className="text-slate-600">{st.agent_site || 'Semarang'}</span>
                                </div>
                              </td>
                              <td className="py-3 px-4">
                                <div className="flex items-center gap-2">
                                  <div className="w-6 h-6 rounded-lg bg-[#0F2744] text-white flex items-center justify-center font-bold text-[10px]">
                                    {(st.evaluator_name || 'Q').charAt(0)}
                                  </div>
                                  <div>
                                    <div className="font-bold text-slate-900 text-xs">
                                      {st.evaluator_name}
                                    </div>
                                    <div className="text-[10px] text-slate-500">
                                      QA Evaluator
                                    </div>
                                  </div>
                                </div>
                              </td>
                              <td className="py-3 px-4">
                                <span className="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-purple-50 text-purple-900 border border-purple-200 inline-flex items-center gap-1.5">
                                  <SkipForward className="w-3 h-3 text-purple-600 flex-shrink-0" />
                                  <span>{st.skip_reason}</span>
                                </span>
                                {st.notes && st.notes !== st.skip_reason && (
                                  <div className="text-[10px] text-slate-500 italic mt-1">
                                    Catatan: "{st.notes}"
                                  </div>
                                )}
                              </td>
                              <td className="py-3 px-3 text-slate-600 font-mono text-[11px] whitespace-nowrap">
                                <div className="flex items-center gap-1">
                                  <Clock className="w-3 h-3 text-slate-400" />
                                  <span>{st.skipped_time_display}</span>
                                </div>
                              </td>
                              <td className="py-3 px-4 text-right">
                                <div className="flex items-center justify-end gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => handleOpenQaWorksheet(st.evaluator_name)}
                                    className="px-2.5 py-1 rounded-lg bg-[#0F2744] hover:bg-[#1A365D] text-white text-[11px] font-bold transition cursor-pointer active:scale-95 shadow-2xs inline-flex items-center gap-1"
                                    title="Periksa lembar kerja QA"
                                  >
                                    <span>Buka Lembar</span>
                                    <ChevronRight className="w-3 h-3" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => handleOpenReassignModal({
                                      id: st.id,
                                      ticket_id: st.ticket_id,
                                      agent_name: st.agent_name,
                                      agent_nik: st.agent_nik,
                                      evaluator_name: st.evaluator_name
                                    })}
                                    className="px-2.5 py-1 rounded-lg bg-purple-600 hover:bg-purple-700 text-white text-[11px] font-bold transition flex items-center gap-1 cursor-pointer active:scale-95 shadow-2xs"
                                    title="Pindahkan tiket ini ke QA lain agar dinilai ulang"
                                  >
                                    <ArrowRightLeft className="w-3 h-3" />
                                    <span>Reassign</span>
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}
        </div>
      )}

      {/* ========================================================================= */}
      {/* ========================================================================= */}
      {/* SECTION D: SENTRALISASI SPV & MONITORING DETAIL KEPATUHAN SOP PER QA     */}
      {/* ========================================================================= */}
      {viewMode === 'detail_qa' && (
        <div className="space-y-3.5 sm:space-y-4 animate-in fade-in duration-200">
          {/* D1. EXECUTIVE FILTER & CONTROL TOOLBAR */}
          <div className="corp-card p-3.5 sm:p-4 bg-white border border-slate-200 rounded-2xl shadow-2xs space-y-3">
            {/* Top Row: Title, SOP Badge & Export Actions */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 pb-2.5 border-b border-slate-100">
              <div className="flex items-center gap-2.5 min-w-0">
                <div className="w-9 h-9 rounded-xl bg-[#0F2744] text-cyan-400 flex items-center justify-center font-bold shrink-0 shadow-2xs">
                  <ShieldCheck className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <div className="flex items-center gap-2 flex-wrap">
                    <h3 className="text-xs sm:text-sm font-black text-slate-900 truncate">
                      {selectedDetailQa === 'all'
                        ? 'Sentralisasi Monitoring Kepatuhan SOP'
                        : `Detail Evaluator: ${selectedDetailQa}`}
                    </h3>
                    {selectedDetailQa !== 'all' ? (
                      <button
                        type="button"
                        onClick={() => setSelectedDetailQa('all')}
                        className="px-2 py-0.5 rounded-lg text-[10px] font-bold bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200 transition flex items-center gap-1 active:scale-95 cursor-pointer touch-manipulation"
                        title="Kembali ke sentralisasi semua QA"
                      >
                        <ChevronLeft className="w-3 h-3" />
                        <span>Semua QA</span>
                      </button>
                    ) : (
                      <span className="px-2 py-0.5 rounded-md text-[10px] font-bold bg-purple-50 text-purple-800 border border-purple-200">
                        Site Semarang
                      </span>
                    )}
                  </div>
                  <p className="text-[10px] sm:text-[11px] text-slate-500 font-medium truncate mt-0.5">
                    Standar SOP: 6 Info • 7 Gangguan • 6 Keluhan • 1 Permohonan (20 Tiket/Hari)
                  </p>
                </div>
              </div>

              {/* Action Buttons: Export Excel & PDF */}
              <div className="flex items-center gap-1.5 self-end sm:self-auto shrink-0">
                <button
                  type="button"
                  onClick={handleExportDetailExcel}
                  disabled={detailExporting || detailTickets.length === 0}
                  className="px-2.5 sm:px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] transition flex items-center gap-1.5 cursor-pointer active:scale-95 shadow-2xs disabled:opacity-50 touch-manipulation"
                  title="Unduh Excel"
                >
                  <FileSpreadsheet className="w-3.5 h-3.5" />
                  <span>Excel</span>
                  <span className="px-1.5 py-0.2 rounded bg-emerald-800/80 text-[9px] font-mono">
                    {detailTickets.length}
                  </span>
                </button>

                <button
                  type="button"
                  onClick={handleExportDetailPDF}
                  disabled={detailExporting || detailTickets.length === 0}
                  className="px-2.5 sm:px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-[11px] transition flex items-center gap-1.5 cursor-pointer active:scale-95 shadow-2xs disabled:opacity-50 touch-manipulation"
                  title="Unduh PDF"
                >
                  <FileText className="w-3.5 h-3.5" />
                  <span>PDF</span>
                </button>
              </div>
            </div>

            {/* QA Evaluator Fast-Switch Native Avatar Chips (Supervisor View) */}
            {isSupervisor && (monitoringData.evaluators || []).length > 0 && (
              <div className="flex items-center gap-1.5 overflow-x-auto no-scrollbar py-0.5 scroll-smooth touch-pan-x">
                <button
                  type="button"
                  onClick={() => setSelectedDetailQa('all')}
                  className={`px-3 py-1.5 rounded-xl text-[11px] font-bold transition flex items-center gap-1.5 cursor-pointer whitespace-nowrap active:scale-95 shrink-0 touch-manipulation ${selectedDetailQa === 'all'
                    ? 'bg-[#0F2744] text-white shadow-2xs'
                    : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200'
                    }`}
                >
                  <Users className="w-3.5 h-3.5" />
                  <span>Semua QA ({monitoringData.evaluators?.length || 0})</span>
                </button>

                {(monitoringData.evaluators || []).map((qa) => {
                  const isSelected = selectedDetailQa === qa.evaluator_name;
                  return (
                    <button
                      key={qa.evaluator_name}
                      type="button"
                      onClick={() => setSelectedDetailQa(qa.evaluator_name)}
                      className={`px-2.5 py-1.5 rounded-xl text-[11px] font-bold transition flex items-center gap-1.5 cursor-pointer whitespace-nowrap active:scale-95 shrink-0 touch-manipulation ${isSelected
                        ? 'bg-[#0F2744] text-white shadow-2xs'
                        : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200'
                        }`}
                    >
                      <div className={`w-4 h-4 rounded-full flex items-center justify-center text-[9px] font-black ${isSelected ? 'bg-cyan-400 text-slate-900' : 'bg-slate-300 text-slate-800'
                        }`}>
                        {(qa.evaluator_name || 'Q').charAt(0)}
                      </div>
                      <span className="truncate max-w-[120px]">{qa.evaluator_name}</span>
                      <span className={`px-1 py-0.2 rounded text-[9px] font-mono ${isSelected ? 'bg-white/20 text-cyan-200' : 'bg-slate-200 text-slate-600'
                        }`}>
                        {qa.completed_count}/{qa.target_quota}
                      </span>
                    </button>
                  );
                })}
              </div>
            )}

            {/* Filter Dropdowns Grid */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-2.5">
              {/* Evaluator Selector */}
              <div>
                <label className="block text-[10px] uppercase font-bold text-slate-500 mb-0.5">Pilih Evaluator:</label>
                {isSupervisor ? (
                  <CustomSelect
                    value={selectedDetailQa}
                    onChange={(e) => setSelectedDetailQa(e.target.value)}
                    options={qaSelectOptions}
                    icon={UserCheck}
                    className="w-full"
                  />
                ) : (
                  <div className="p-2 rounded-xl bg-slate-50 border border-slate-200 text-xs font-bold text-slate-800 flex items-center gap-2">
                    <UserCheck className="w-3.5 h-3.5 text-blue-600" />
                    <span className="truncate">{currentEvaluatorName}</span>
                  </div>
                )}
              </div>

              {/* Category Filter */}
              <div>
                <label className="block text-[10px] uppercase font-bold text-slate-500 mb-0.5">Kategori SOP:</label>
                <CustomSelect
                  value={detailCategoryFilter}
                  onChange={(e) => setDetailCategoryFilter(e.target.value)}
                  options={[
                    { value: 'all', label: 'Semua Kategori' },
                    { value: 'INFORMASI', label: 'Informasi (Target 6)' },
                    { value: 'GANGGUAN', label: 'Gangguan (Target 7)' },
                    { value: 'KELUHAN', label: 'Keluhan (Target 6)' },
                    { value: 'PERMOHONAN', label: 'Permohonan (Target 1)' }
                  ]}
                  icon={Tag}
                  className="w-full"
                />
              </div>

              {/* Status Filter */}
              <div>
                <label className="block text-[10px] uppercase font-bold text-slate-500 mb-0.5">Status Pengerjaan:</label>
                <CustomSelect
                  value={detailStatusFilter}
                  onChange={(e) => setDetailStatusFilter(e.target.value)}
                  options={[
                    { value: 'all', label: 'Semua Status' },
                    { value: 'COMPLETED', label: 'Selesai (Sudah Dicek)' },
                    { value: 'IN_PROGRESS', label: 'On Cek (Sedang Dinilai)' },
                    { value: 'PENDING', label: 'Pending (Ditunda)' },
                    { value: 'ASSIGNED', label: 'Antrean Siap' },
                    { value: 'SKIPPED', label: 'Dilewati (Skip)' }
                  ]}
                  icon={CheckSquare}
                  className="w-full"
                />
              </div>

              {/* Search Box */}
              <div>
                <label className="block text-[10px] uppercase font-bold text-slate-500 mb-0.5">Pencarian:</label>
                <div className="relative">
                  <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                  <input
                    type="text"
                    value={detailSearch}
                    onChange={(e) => setDetailSearch(e.target.value)}
                    placeholder="Cari ID Tiket, CSO, NIK..."
                    className="w-full pl-8 pr-7 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:ring-1 focus:ring-[#0F2744] focus:bg-white text-slate-800 placeholder-slate-400"
                  />
                  {detailSearch && (
                    <button
                      type="button"
                      onClick={() => setDetailSearch('')}
                      className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 text-xs p-0.5"
                    >
                      <X className="w-3.5 h-3.5" />
                    </button>
                  )}
                </div>
              </div>
            </div>

            {/* Timeframe Chips (Horizontal Native Swipe) */}
            <div className="pt-2 border-t border-slate-100 flex items-center gap-1.5 overflow-x-auto no-scrollbar py-0.5 touch-pan-x">
              {[
                { id: 'all', label: 'Semua Periode', icon: Layers },
                { id: 'today', label: 'Hari Ini', icon: Clock },
                { id: 'this_week', label: 'Minggu Ini', icon: CalendarDays },
                { id: 'w1', label: 'W1', icon: Calendar },
                { id: 'w2', label: 'W2', icon: Calendar },
                { id: 'w3', label: 'W3', icon: Calendar },
                { id: 'w4', label: 'W4', icon: Calendar },
                { id: 'w5', label: 'W5', icon: Calendar },
                { id: 'this_month', label: 'Bulan Ini', icon: CalendarDays },
                { id: 'custom', label: 'Kustom', icon: SlidersHorizontal }
              ].map((tf) => {
                const Icon = tf.icon;
                const isSelected = detailTimeframe === tf.id;
                return (
                  <button
                    key={tf.id}
                    type="button"
                    onClick={() => setDetailTimeframe(tf.id)}
                    className={`px-2.5 py-1 rounded-lg text-[11px] font-bold transition flex items-center gap-1 cursor-pointer whitespace-nowrap active:scale-95 shrink-0 touch-manipulation ${isSelected
                      ? 'bg-[#0F2744] text-white shadow-2xs'
                      : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-200/80'
                      }`}
                  >
                    <Icon className="w-3 h-3" />
                    <span>{tf.label}</span>
                  </button>
                );
              })}

              {/* Custom Date Pickers */}
              {detailTimeframe === 'custom' && (
                <div className="flex items-center gap-1.5 pl-2 border-l border-slate-200 shrink-0">
                  <input
                    type="date"
                    value={detailStartDate}
                    onChange={(e) => setDetailStartDate(e.target.value)}
                    className="p-1 bg-white border border-slate-200 rounded-lg text-[11px] font-mono font-bold text-slate-800"
                  />
                  <span className="text-slate-400 text-xs">-</span>
                  <input
                    type="date"
                    value={detailEndDate}
                    onChange={(e) => setDetailEndDate(e.target.value)}
                    className="p-1 bg-white border border-slate-200 rounded-lg text-[11px] font-mono font-bold text-slate-800"
                  />
                </div>
              )}
            </div>
          </div>

          {/* D2-A. SENTRALISASI SPV KPI CARDS (If selectedDetailQa === 'all') */}
          {selectedDetailQa === 'all' && (
            <div className="space-y-3">
              <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
                {/* Tim QA Online */}
                <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                  <span className="text-[10px] uppercase font-bold text-slate-500">Tim QA Evaluator</span>
                  <div className="mt-1">
                    <div className="text-lg sm:text-xl font-black text-slate-900 font-mono">
                      {detailQaMatrix.filter(m => m.is_online).length} <span className="text-xs font-normal text-slate-400">/ {detailQaMatrix.length} QA</span>
                    </div>
                    <span className="text-[10px] font-bold text-emerald-700">
                      {detailQaMatrix.filter(m => m.duty_status === 'ON_DUTY').length} On Duty
                    </span>
                  </div>
                </div>

                {/* Total Scope */}
                <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                  <span className="text-[10px] uppercase font-bold text-slate-500">Total Tiket Scope</span>
                  <div className="mt-1">
                    <div className="text-lg sm:text-xl font-black text-slate-900 font-mono">
                      {detailTickets.length} <span className="text-xs font-normal text-slate-400">Tiket</span>
                    </div>
                    <span className="text-[10px] font-bold text-slate-600">
                      {detailTickets.filter(t => t.status === 'COMPLETED').length} Selesai • {detailTickets.filter(t => t.status !== 'COMPLETED').length} Antrean
                    </span>
                  </div>
                </div>

                {/* Kepatuhan SOP */}
                <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                  <span className="text-[10px] uppercase font-bold text-slate-500">Kepatuhan SOP Tim</span>
                  <div className="mt-1">
                    <div className="text-lg sm:text-xl font-black text-emerald-800 font-mono">
                      {detailQaMatrix.filter(m => m.is_sop_compliant).length} <span className="text-xs font-normal text-slate-400">/ {detailQaMatrix.length} QA</span>
                    </div>
                    <span className="text-[10px] font-bold text-emerald-700">
                      Komposisi 6:7:6:1
                    </span>
                  </div>
                </div>

                {/* Mutu CA Tim */}
                <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                  <span className="text-[10px] uppercase font-bold text-slate-500">Rata Mutu CA Tim</span>
                  <div className="mt-1">
                    <div className="text-lg sm:text-xl font-black text-blue-900 font-mono">
                      {detailSopCompliance?.avg_score_ca || 0}%
                    </div>
                    <span className="text-[10px] font-bold text-blue-700">
                      {(detailSopCompliance?.avg_score_ca || 0) >= 85 ? 'Target Tercapai (>=85%)' : 'Di Bawah Target'}
                    </span>
                  </div>
                </div>

                {/* FCR Rate */}
                <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs col-span-2 sm:col-span-1">
                  <span className="text-[10px] uppercase font-bold text-slate-500">First Contact Resolution</span>
                  <div className="mt-1">
                    <div className="text-lg sm:text-xl font-black text-teal-900 font-mono">
                      {detailSopCompliance?.fcr_rate || 100}%
                    </div>
                    <span className="text-[10px] font-bold text-teal-700">
                      Solusi Kontak Pertama
                    </span>
                  </div>
                </div>
              </div>

              {/* Multi-QA Comparative SOP Matrix (Desktop Table + Mobile Native Cards) */}
              <div className="corp-card bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
                <div className="p-3 sm:p-3.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
                  <h4 className="text-xs font-black text-slate-900 uppercase">
                    Matriks Komparasi Kepatuhan SOP Tim QA ({detailQaMatrix.length} Evaluator)
                  </h4>
                  <span className="text-[10px] text-slate-500 font-mono font-bold hidden sm:inline">
                    Target: 6 Info • 7 Ggn • 6 Kel • 1 Perm
                  </span>
                </div>

                {/* Desktop Table View */}
                <div className="hidden md:block overflow-x-auto">
                  <table className="w-full text-left text-xs border-collapse">
                    <thead>
                      <tr className="bg-[#0F2744] text-white text-[10px] font-black uppercase tracking-wider">
                        <th className="py-2.5 px-3 text-center w-10">No</th>
                        <th className="py-2.5 px-3">Evaluator QA</th>
                        <th className="py-2.5 px-2 text-center">Status</th>
                        <th className="py-2.5 px-2 text-center">Selesai</th>
                        <th className="py-2.5 px-3 min-w-[100px]">Progress</th>
                        <th className="py-2.5 px-2 text-center bg-[#1A365D]">Info (6)</th>
                        <th className="py-2.5 px-2 text-center bg-[#1A365D]">Ggn (7)</th>
                        <th className="py-2.5 px-2 text-center bg-[#1A365D]">Kel (6)</th>
                        <th className="py-2.5 px-2 text-center bg-[#1A365D]">Perm (1)</th>
                        <th className="py-2.5 px-2 text-center">SOP</th>
                        <th className="py-2.5 px-2 text-center">Mutu CA</th>
                        <th className="py-2.5 px-2 text-center">FCR</th>
                        <th className="py-2.5 px-3 text-right">Aksi</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-[11px]">
                      {detailQaMatrix.length === 0 ? (
                        <tr>
                          <td colSpan="13" className="py-8 text-center text-slate-500 font-bold">
                            Belum ada data matriks evaluator QA.
                          </td>
                        </tr>
                      ) : (
                        detailQaMatrix.map((m, idx) => {
                          const isInfoOk = m.info_count >= 6;
                          const isGangguanOk = m.gangguan_count >= 7;
                          const isKeluhanOk = m.keluhan_count >= 6;
                          const isPermohonanOk = m.permohonan_count >= 1;

                          return (
                            <tr key={m.evaluator_name} className="hover:bg-slate-50 transition">
                              <td className="py-2 px-3 text-center font-mono text-slate-400 font-bold">
                                {idx + 1}
                              </td>
                              <td className="py-2 px-3">
                                <div className="flex items-center gap-2">
                                  <div className="w-6 h-6 rounded-lg bg-[#0F2744] text-white flex items-center justify-center font-bold text-[10px] shrink-0">
                                    {(m.evaluator_name || 'Q').charAt(0)}
                                  </div>
                                  <span className="font-bold text-slate-900 truncate">{m.evaluator_name}</span>
                                </div>
                              </td>
                              <td className="py-2 px-2 text-center">
                                <span className={`px-1.5 py-0.5 rounded text-[9.5px] font-bold font-mono ${m.duty_status === 'ON_DUTY' ? 'bg-emerald-100 text-emerald-800' :
                                  m.duty_status === 'END_SHIFT' ? 'bg-purple-100 text-purple-800' :
                                    'bg-amber-100 text-amber-900'
                                  }`}>
                                  {m.duty_status === 'ON_DUTY' ? 'DUTY' : m.duty_status === 'END_SHIFT' ? 'END' : 'STANDBY'}
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono font-bold">
                                <span className="text-emerald-700">{m.completed_count}</span>
                                <span className="text-slate-400 font-normal">/{m.total_tickets}</span>
                              </td>
                              <td className="py-2 px-3">
                                <div className="flex items-center justify-between text-[10px] font-mono font-bold text-slate-600 mb-0.5">
                                  <span>{m.achievement_pct}%</span>
                                  {m.in_progress_count > 0 && <span className="text-blue-600">{m.in_progress_count} On Cek</span>}
                                </div>
                                <div className="w-full bg-slate-100 h-1.5 rounded-full overflow-hidden">
                                  <div
                                    className={`h-full rounded-full ${m.achievement_pct >= 100 ? 'bg-emerald-500' : 'bg-blue-600'}`}
                                    style={{ width: `${Math.min(100, m.achievement_pct)}%` }}
                                  />
                                </div>
                              </td>
                              <td className="py-2 px-2 text-center font-mono">
                                <span className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${isInfoOk ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                                  {m.info_count}/6
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono">
                                <span className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${isGangguanOk ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                                  {m.gangguan_count}/7
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono">
                                <span className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${isKeluhanOk ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                                  {m.keluhan_count}/6
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono">
                                <span className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${isPermohonanOk ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                                  {m.permohonan_count}/1
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center">
                                <span className={`px-2 py-0.5 rounded text-[9.5px] font-bold uppercase font-mono ${m.is_sop_compliant ? 'bg-emerald-600 text-white' : 'bg-amber-500 text-white'
                                  }`}>
                                  {m.is_sop_compliant ? 'SESUAI' : 'CEK SOP'}
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono font-bold">
                                <span className={m.avg_score_ca >= 85 ? 'text-emerald-700' : 'text-slate-800'}>
                                  {m.avg_score_ca}%
                                </span>
                              </td>
                              <td className="py-2 px-2 text-center font-mono font-bold">
                                <span className={m.fcr_rate >= 90 ? 'text-teal-700' : 'text-slate-800'}>
                                  {m.fcr_rate}%
                                </span>
                              </td>
                              <td className="py-2 px-3 text-right">
                                <div className="flex items-center justify-end gap-1">
                                  <button
                                    type="button"
                                    onClick={() => setSelectedDetailQa(m.evaluator_name)}
                                    className="px-2 py-1 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-800 text-[10px] font-bold border border-blue-200 transition cursor-pointer active:scale-95 touch-manipulation"
                                  >
                                    Detail
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => handleOpenQaWorksheet(m.evaluator_name)}
                                    className="px-2 py-1 rounded-lg bg-[#0F2744] hover:bg-[#1A365D] text-white text-[10px] font-bold transition cursor-pointer active:scale-95 touch-manipulation"
                                  >
                                    Lembar
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>

                {/* Mobile View: Android Native Cards */}
                <div className="md:hidden divide-y divide-slate-100 p-2 space-y-2">
                  {detailQaMatrix.map((m) => (
                    <div key={m.evaluator_name} className="p-3 bg-slate-50/70 border border-slate-200 rounded-xl space-y-2 active:scale-[0.99] transition-transform">
                      <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 min-w-0">
                          <div className="w-7 h-7 rounded-lg bg-[#0F2744] text-white flex items-center justify-center font-bold text-xs shrink-0">
                            {(m.evaluator_name || 'Q').charAt(0)}
                          </div>
                          <div className="min-w-0">
                            <h5 className="font-bold text-xs text-slate-900 truncate">{m.evaluator_name}</h5>
                            <span className="text-[10px] text-slate-500 font-mono">
                              {m.completed_count}/{m.total_tickets} Selesai ({m.achievement_pct}%)
                            </span>
                          </div>
                        </div>
                        <span className={`px-2 py-0.5 rounded text-[10px] font-bold font-mono ${m.duty_status === 'ON_DUTY' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900'
                          }`}>
                          {m.duty_status === 'ON_DUTY' ? 'DUTY' : 'STANDBY'}
                        </span>
                      </div>

                      {/* 4 Category Pill Chips */}
                      <div className="grid grid-cols-4 gap-1 text-center text-[10px] font-mono font-bold">
                        <div className="p-1 rounded bg-white border border-slate-200">
                          <span className="text-[8.5px] text-slate-400 block font-normal">INFO</span>
                          <span className={m.info_count >= 6 ? 'text-emerald-700' : 'text-slate-800'}>{m.info_count}/6</span>
                        </div>
                        <div className="p-1 rounded bg-white border border-slate-200">
                          <span className="text-[8.5px] text-slate-400 block font-normal">GGN</span>
                          <span className={m.gangguan_count >= 7 ? 'text-emerald-700' : 'text-slate-800'}>{m.gangguan_count}/7</span>
                        </div>
                        <div className="p-1 rounded bg-white border border-slate-200">
                          <span className="text-[8.5px] text-slate-400 block font-normal">KEL</span>
                          <span className={m.keluhan_count >= 6 ? 'text-emerald-700' : 'text-slate-800'}>{m.keluhan_count}/6</span>
                        </div>
                        <div className="p-1 rounded bg-white border border-slate-200">
                          <span className="text-[8.5px] text-slate-400 block font-normal">PERM</span>
                          <span className={m.permohonan_count >= 1 ? 'text-emerald-700' : 'text-slate-800'}>{m.permohonan_count}/1</span>
                        </div>
                      </div>

                      {/* Action Row */}
                      <div className="flex items-center justify-between pt-1 border-t border-slate-200/60 text-[11px]">
                        <span className="font-mono text-slate-600">CA: <strong>{m.avg_score_ca}%</strong> • FCR: <strong>{m.fcr_rate}%</strong></span>
                        <div className="flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => setSelectedDetailQa(m.evaluator_name)}
                            className="px-2.5 py-1 rounded-lg bg-blue-600 text-white font-bold text-[10px] active:scale-95 touch-manipulation"
                          >
                            Detail Tiket
                          </button>
                          <button
                            type="button"
                            onClick={() => handleOpenQaWorksheet(m.evaluator_name)}
                            className="px-2.5 py-1 rounded-lg bg-[#0F2744] text-white font-bold text-[10px] active:scale-95 touch-manipulation"
                          >
                            Lembar
                          </button>
                        </div>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            </div>
          )}

          {/* D2-B. SINGLE QA VIEW: SOP COMPLIANCE CARD & KPI SUMMARY */}
          {selectedDetailQa !== 'all' && (
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5 sm:gap-3">
              {/* Card 1: SOP Composition (Col Span 2) */}
              <div className={`corp-card p-3 sm:p-3.5 col-span-1 sm:col-span-2 bg-white border-2 rounded-xl flex flex-col justify-between shadow-2xs ${detailSopCompliance?.is_compliant
                ? 'border-emerald-300'
                : 'border-amber-300'
                }`}>
                <div className="flex items-center justify-between gap-2">
                  <div className="flex items-center gap-2">
                    <ShieldCheck className={`w-4 h-4 ${detailSopCompliance?.is_compliant ? 'text-emerald-600' : 'text-amber-600'}`} />
                    <span className="text-[10px] uppercase font-black tracking-wider text-slate-700">
                      Kesesuaian Komposisi SOP
                    </span>
                  </div>
                  <span className={`px-2 py-0.5 rounded text-[10px] font-black uppercase font-mono ${detailSopCompliance?.is_compliant
                    ? 'bg-emerald-600 text-white'
                    : 'bg-amber-600 text-white'
                    }`}>
                    {detailSopCompliance?.is_compliant ? 'SESUAI SOP' : 'PEMENUHAN SOP'}
                  </span>
                </div>

                {/* 4 Category Progress Mini Tiles */}
                <div className="grid grid-cols-4 gap-1.5 mt-2 pt-2 border-t border-slate-100">
                  {[
                    { key: 'INFORMASI', label: 'Info', target: detailSopCompliance?.target_composition?.INFORMASI || 6 },
                    { key: 'GANGGUAN', label: 'Gangguan', target: detailSopCompliance?.target_composition?.GANGGUAN || 7 },
                    { key: 'KELUHAN', label: 'Keluhan', target: detailSopCompliance?.target_composition?.KELUHAN || 6 },
                    { key: 'PERMOHONAN', label: 'Permohonan', target: detailSopCompliance?.target_composition?.PERMOHONAN || 1 },
                  ].map(cat => {
                    const actual = detailSopCompliance?.actual_composition?.[cat.key] || 0;
                    const target = cat.target;
                    const isOk = actual >= target;
                    return (
                      <div key={cat.key} className="bg-slate-50 p-1.5 rounded-lg border border-slate-200 text-center">
                        <span className="text-[9px] font-bold text-slate-500 block uppercase truncate">{cat.label}</span>
                        <div className="text-xs font-black font-mono mt-0.5">
                          <span className={isOk ? 'text-emerald-700' : 'text-slate-800'}>{actual}</span>
                          <span className="text-slate-400 font-normal">/{target}</span>
                        </div>
                        <div className="w-full bg-slate-200 h-1 rounded-full mt-1 overflow-hidden">
                          <div
                            className={`h-full rounded-full ${isOk ? 'bg-emerald-500' : 'bg-amber-500'}`}
                            style={{ width: `${Math.min(100, target > 0 ? (actual / target) * 100 : 0)}%` }}
                          />
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* Card 2: Total Scope Tickets */}
              <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                <span className="text-[10px] uppercase font-bold text-slate-500">Total Tiket Scope</span>
                <div className="mt-1">
                  <div className="text-lg sm:text-xl font-black text-slate-900 font-mono">
                    {detailTickets.length} <span className="text-xs font-normal text-slate-400">Tiket</span>
                  </div>
                  <span className="text-[10px] font-bold text-slate-600">
                    {detailTickets.filter(t => t.status === 'COMPLETED').length} Selesai • {detailTickets.filter(t => t.status !== 'COMPLETED').length} Antrean
                  </span>
                </div>
              </div>

              {/* Card 3: Average CA Score */}
              <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                <span className="text-[10px] uppercase font-bold text-slate-500">Rata-Rata Mutu CA</span>
                <div className="mt-1">
                  <div className="text-lg sm:text-xl font-black text-blue-900 font-mono">
                    {detailSopCompliance?.avg_score_ca || 0}%
                  </div>
                  <span className="text-[10px] font-bold text-blue-700">
                    {(detailSopCompliance?.avg_score_ca || 0) >= 85 ? 'Target Tercapai (>=85%)' : 'Di Bawah Standar'}
                  </span>
                </div>
              </div>

              {/* Card 4: FCR Rate */}
              <div className="corp-card p-3 sm:p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col justify-between shadow-2xs">
                <span className="text-[10px] uppercase font-bold text-slate-500">First Contact Resolution</span>
                <div className="mt-1">
                  <div className="text-lg sm:text-xl font-black text-teal-900 font-mono">
                    {detailSopCompliance?.fcr_rate || 100}%
                  </div>
                  <span className="text-[10px] font-bold text-teal-700">
                    Solusi Kontak Pertama
                  </span>
                </div>
              </div>
            </div>
          )}

          {/* D3. TICKETS LIST (Desktop Table + Native Android Mobile Cards) */}
          <div className="corp-card bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
            <div className="p-3 sm:p-3.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <TableIcon className="w-4 h-4 text-slate-700" />
                <h4 className="text-xs font-black text-slate-900 uppercase">
                  Daftar Tiket Sampling ({detailTickets.length} Tiket)
                </h4>
              </div>
              <span className="text-[10px] text-slate-500 font-medium hidden sm:inline">
                Master NAKER Verified Semarang
              </span>
            </div>

            {/* Desktop Table View */}
            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-[#0F2744] text-white text-[10px] font-black uppercase tracking-wider">
                    <th className="py-2.5 px-3 text-center w-10">No</th>
                    <th className="py-2.5 px-3">ID Tiket</th>
                    <th className="py-2.5 px-2 text-center">Kanal</th>
                    <th className="py-2.5 px-3">CSO (Master NAKER)</th>
                    <th className="py-2.5 px-2 text-center">Kategori</th>
                    <th className="py-2.5 px-2 text-center">Durasi</th>
                    <th className="py-2.5 px-2 text-center">Nilai CA</th>
                    <th className="py-2.5 px-2 text-center">FCR</th>
                    <th className="py-2.5 px-2 text-center">Status</th>
                    <th className="py-2.5 px-3">Evaluator QA</th>
                    <th className="py-2.5 px-3">Catatan / Rekomendasi</th>
                    <th className="py-2.5 px-3 text-right">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 text-[11px]">
                  {loadingDetail ? (
                    <tr>
                      <td colSpan="12" className="py-10 text-center text-slate-500">
                        <RefreshCw className="w-5 h-5 animate-spin mx-auto text-[#0F2744] mb-1.5" />
                        <span className="font-bold">Memuat tiket...</span>
                      </td>
                    </tr>
                  ) : detailTickets.length === 0 ? (
                    <tr>
                      <td colSpan="12" className="py-10 text-center text-slate-500">
                        <Inbox className="w-7 h-7 mx-auto text-slate-300 mb-1.5" />
                        <p className="font-bold text-slate-700">Tidak ada tiket yang sesuai filter.</p>
                      </td>
                    </tr>
                  ) : (
                    paginatedDetailTickets.map((t, idx) => {
                      const rowNum = (validDetailPage - 1) * (detailPerPage === 'all' ? 0 : detailPageSize) + idx + 1;
                      return (
                        <tr key={t.id} className="hover:bg-slate-50 transition">
                          <td className="py-2 px-3 text-center font-mono text-slate-400 font-bold">
                            {rowNum}
                          </td>
                          <td className="py-2 px-3">
                            {(() => {
                              const tMeta = getTicketSourceMetadata(t);
                              return (
                                <div className="space-y-1">
                                  <div className="flex items-center gap-1.5 flex-wrap">
                                    <span className="font-mono font-black text-slate-900 text-xs">
                                      #{t.ticket_id}
                                    </span>
                                    <button
                                      type="button"
                                      onClick={() => copyToClipboard(t.ticket_id, t.id)}
                                      className="p-0.5 text-slate-400 hover:text-slate-700 cursor-pointer"
                                      title="Salin ID"
                                    >
                                      {copiedId === t.id ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                                    </button>
                                  </div>
                                  <div className="flex items-center gap-1 flex-wrap">
                                    {tMeta.bakuType === 'ICHAT' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-300" title="Kanal Baku: iChat MyIcon+">
                                        #iChat
                                      </span>
                                    )}
                                    {tMeta.bakuType === 'OMNI' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-purple-50 text-purple-700 border border-purple-300" title={`Kanal Baku: Omni ${tMeta.isDigilive ? 'Digilive' : 'Socmed'}`}>
                                        #Omni
                                      </span>
                                    )}
                                    {tMeta.bakuType === 'ICRM' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-blue-50 text-blue-700 border border-blue-300" title="Kanal Baku: iCRM">
                                        #iCRM
                                      </span>
                                    )}
                                    {tMeta.icrmId && tMeta.icrmId !== t.ticket_id && (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-medium bg-slate-50 text-slate-600 border border-slate-200" title={`Ref iCRM: ${tMeta.icrmId}`}>
                                        Ref: #{tMeta.icrmId}
                                      </span>
                                    )}
                                    {tMeta.isPelanggan ? (
                                      <span className="px-1.5 py-0.2 rounded text-[9px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200" title={`ID Pelanggan: ${tMeta.idpel || '-'}`}>
                                        👤 Pelanggan {tMeta.idpel ? `(${tMeta.idpel})` : ''}
                                      </span>
                                    ) : (
                                      tMeta.isDigilive ? (
                                        <span className="px-1.5 py-0.2 rounded text-[9px] font-semibold bg-slate-100 text-slate-600 border border-slate-200">
                                          👥 Non-Pelanggan
                                        </span>
                                      ) : null
                                    )}
                                  </div>
                                </div>
                              );
                            })()}
                          </td>
                          <td className="py-2 px-2 text-center">
                            <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-slate-100 text-slate-700 border border-slate-200 uppercase font-mono">
                              {t.channel || 'Inbound'}
                            </span>
                          </td>
                          <td className="py-2 px-3">
                            <div className="font-bold text-slate-900 text-xs truncate max-w-[150px]">
                              {formatAgentName(t.agent_name)}
                            </div>
                            <span className="text-[10px] text-slate-400 font-mono">NIK: {t.agent_nik || '-'}</span>
                          </td>
                          <td className="py-2 px-2 text-center">
                            <div className="flex flex-col items-center gap-0.5">
                              <span className={`px-1.5 py-0.5 rounded text-[9.5px] font-bold uppercase font-mono ${t.category_name === 'INFORMASI' ? 'bg-blue-50 text-blue-800 border border-blue-200' :
                                t.category_name === 'GANGGUAN' ? 'bg-rose-50 text-rose-800 border border-rose-200' :
                                  t.category_name === 'KELUHAN' ? 'bg-amber-50 text-amber-800 border border-amber-200' :
                                    'bg-purple-50 text-purple-800 border border-purple-200'
                                }`}>
                                {t.category_name || '-'}
                              </span>
                              {t.sub_category_name && t.sub_category_name !== '-' && (
                                <span className="text-[9.5px] text-slate-600 truncate max-w-[130px]" title={t.sub_category_name}>
                                  {t.sub_category_name}
                                </span>
                              )}
                            </div>
                          </td>
                          <td className="py-2 px-2 text-center font-mono text-slate-600 text-[10px]">
                            {formatDuration(t.transaction_duration_seconds)}
                          </td>
                          <td className="py-2 px-2 text-center">
                            {t.score_ca !== null && t.score_ca !== undefined ? (
                              <span className={`px-1.5 py-0.5 rounded text-[11px] font-black font-mono ${t.score_ca >= 85 ? 'bg-emerald-100 text-emerald-900' : 'bg-rose-100 text-rose-900'
                                }`}>
                                {t.score_ca}%
                              </span>
                            ) : (
                              <span className="text-slate-400 font-mono">-</span>
                            )}
                          </td>
                          <td className="py-2 px-2 text-center font-mono font-bold text-[10px]">
                            {t.fcr === 'YA' ? (
                              <span className="text-emerald-700">YA</span>
                            ) : t.fcr === 'TIDAK' ? (
                              <span className="text-rose-700">TIDAK</span>
                            ) : (
                              <span className="text-slate-400">-</span>
                            )}
                          </td>
                          <td className="py-2 px-2 text-center">
                            <span className={`px-2 py-0.5 rounded-full text-[9.5px] font-bold ${t.status === 'COMPLETED' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' :
                              t.status === 'IN_PROGRESS' ? 'bg-blue-50 text-blue-800 border border-blue-200' :
                                'bg-slate-100 text-slate-700'
                              }`}>
                              {t.status_label || t.status}
                            </span>
                          </td>
                          <td className="py-2 px-3 font-bold text-slate-800 text-xs truncate max-w-[130px]">
                            {shouldHideQaIdentity ? 'QA Evaluator (Terproteksi)' : (t.evaluator_name || '-')}
                          </td>
                          <td className="py-2 px-3 max-w-[180px]">
                            <p className="text-[10px] text-slate-600 truncate" title={t.notes || t.recommendation || '-'}>
                              {t.notes || t.recommendation || '-'}
                            </p>
                          </td>
                          <td className="py-2 px-3 text-right">
                            <button
                              type="button"
                              onClick={() => handleOpenQaWorksheet(t.evaluator_name, t.id)}
                              className="px-2 py-1 rounded-lg bg-[#0F2744] hover:bg-[#1A365D] text-white text-[10px] font-bold transition inline-flex items-center gap-1 cursor-pointer active:scale-95 touch-manipulation"
                            >
                              <span>Buka</span>
                              <ChevronRight className="w-3 h-3" />
                            </button>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>

            {/* Mobile Native Card List View */}
            <div className="md:hidden divide-y divide-slate-100 p-2 space-y-2">
              {loadingDetail ? (
                <div className="py-10 text-center text-slate-500">
                  <RefreshCw className="w-5 h-5 animate-spin mx-auto text-[#0F2744] mb-1.5" />
                  <span className="font-bold text-xs">Memuat tiket...</span>
                </div>
              ) : detailTickets.length === 0 ? (
                <div className="py-10 text-center text-slate-500">
                  <Inbox className="w-7 h-7 mx-auto text-slate-300 mb-1.5" />
                  <p className="font-bold text-xs text-slate-700">Tidak ada tiket yang sesuai filter.</p>
                </div>
              ) : (
                paginatedDetailTickets.map((t) => (
                  <div key={t.id} className="p-3 bg-slate-50/70 border border-slate-200 rounded-xl space-y-2 active:scale-[0.99] transition-transform">
                    {/* Header Row: Ticket ID + Status */}
                    <div className="flex items-start justify-between gap-2">
                      <div className="flex flex-col gap-1 min-w-0">
                        <div className="flex items-center gap-1.5 flex-wrap">
                          <span className="font-mono font-black text-slate-900 text-xs">#{t.ticket_id}</span>
                          <span className="px-1.5 py-0.2 rounded text-[9px] font-bold bg-slate-200 text-slate-700 uppercase font-mono">
                            {t.channel || 'Inbound'}
                          </span>
                        </div>
                        {(() => {
                          const tMeta = getTicketSourceMetadata(t);
                          return (
                            <div className="flex items-center gap-1 flex-wrap">
                              {tMeta.bakuType === 'ICHAT' && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-300" title="Kanal Baku: iChat MyIcon+">
                                  #iChat
                                </span>
                              )}
                              {tMeta.bakuType === 'OMNI' && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-purple-50 text-purple-700 border border-purple-300" title={`Kanal Baku: Omni ${tMeta.isDigilive ? 'Digilive' : 'Socmed'}`}>
                                  #Omni
                                </span>
                              )}
                              {tMeta.bakuType === 'ICRM' && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-blue-50 text-blue-700 border border-blue-300" title="Kanal Baku: iCRM">
                                  #iCRM
                                </span>
                              )}
                              {tMeta.icrmId && tMeta.icrmId !== t.ticket_id && (
                                <span className="px-1.5 py-0.5 rounded text-[8.5px] font-medium bg-slate-100 text-slate-600 border border-slate-200" title={`Ref iCRM: ${tMeta.icrmId}`}>
                                  Ref: #{tMeta.icrmId}
                                </span>
                              )}
                              {tMeta.isPelanggan ? (
                                <span className="px-1.5 py-0.2 rounded text-[8.5px] font-semibold bg-emerald-50 text-emerald-700">
                                  👤 Pelanggan {tMeta.idpel ? `(${tMeta.idpel})` : ''}
                                </span>
                              ) : (
                                tMeta.isDigilive ? (
                                  <span className="px-1.5 py-0.2 rounded text-[8.5px] font-semibold bg-slate-100 text-slate-600">
                                    👥 Non-Pelanggan
                                  </span>
                                ) : null
                              )}
                            </div>
                          );
                        })()}
                      </div>
                      <span className={`px-2 py-0.5 rounded-full text-[9.5px] font-bold shrink-0 ${t.status === 'COMPLETED' ? 'bg-emerald-100 text-emerald-800' :
                        t.status === 'IN_PROGRESS' ? 'bg-blue-100 text-blue-800' :
                          'bg-slate-200 text-slate-700'
                        }`}>
                        {t.status_label || t.status}
                      </span>
                    </div>

                    {/* CSO Agent Row */}
                    <div className="flex items-center justify-between text-xs">
                      <div className="min-w-0">
                        <span className="font-bold text-slate-900 truncate block">{formatAgentName(t.agent_name)}</span>
                        <span className="text-[10px] text-slate-400 font-mono">NIK: {t.agent_nik || '-'}</span>
                      </div>
                      <div className="flex flex-col items-end gap-0.5 max-w-[55%]">
                        <span className={`px-2 py-0.5 rounded text-[10px] font-bold uppercase font-mono ${t.category_name === 'INFORMASI' ? 'bg-blue-50 text-blue-800' :
                          t.category_name === 'GANGGUAN' ? 'bg-rose-50 text-rose-800' :
                            t.category_name === 'KELUHAN' ? 'bg-amber-50 text-amber-800' :
                              'bg-purple-50 text-purple-800'
                          }`}>
                          {t.category_name || '-'}
                        </span>
                        {t.sub_category_name && t.sub_category_name !== '-' && (
                          <span className="text-[10px] text-slate-600 truncate max-w-full" title={t.sub_category_name}>
                            {t.sub_category_name}
                          </span>
                        )}
                      </div>
                    </div>

                    {/* Scores & Details Row */}
                    <div className="flex items-center justify-between pt-1 border-t border-slate-200/60 text-[11px] font-mono">
                      <div className="flex items-center gap-2">
                        {t.score_ca !== null && t.score_ca !== undefined ? (
                          <span className={`px-1.5 py-0.2 rounded text-[10px] font-bold ${t.score_ca >= 85 ? 'bg-emerald-100 text-emerald-900' : 'bg-rose-100 text-rose-900'
                            }`}>
                            CA: {t.score_ca}%
                          </span>
                        ) : (
                          <span className="text-slate-400">CA: -</span>
                        )}
                        <span className="text-slate-600">FCR: <strong>{t.fcr || '-'}</strong></span>
                      </div>
                      <span className="text-[10px] text-slate-500 font-bold truncate max-w-[110px]">
                        QA: {shouldHideQaIdentity ? 'Terproteksi' : (t.evaluator_name || '-')}
                      </span>
                    </div>

                    {/* Touch Action Button */}
                    <button
                      type="button"
                      onClick={() => handleOpenQaWorksheet(t.evaluator_name, t.id)}
                      className="w-full py-1.5 rounded-lg bg-[#0F2744] text-white text-xs font-bold transition flex items-center justify-center gap-1 cursor-pointer active:scale-95 touch-manipulation shadow-2xs"
                    >
                      <span>Buka Lembar Kerja</span>
                      <ChevronRight className="w-3.5 h-3.5" />
                    </button>
                  </div>
                ))
              )}
            </div>

            {/* Pagination Controls Bar */}
            {totalDetailItems > 0 && (
              <div className="p-3.5 bg-slate-50 border-t border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs">
                {/* Left side: Info count */}
                <div className="text-slate-600 font-semibold flex items-center gap-1">
                  <span>Menampilkan</span>
                  <strong className="text-slate-900 font-mono">{detailStartIndex} - {detailEndIndex}</strong>
                  <span>dari</span>
                  <strong className="text-slate-900 font-mono">{totalDetailItems}</strong>
                  <span>tiket</span>
                  {totalDetailPages > 1 && (
                    <span className="text-slate-400 font-normal">
                      • Halaman {validDetailPage} dari {totalDetailPages}
                    </span>
                  )}
                </div>

                {/* Middle: Page Size Selector */}
                <div className="flex items-center gap-2 text-slate-600">
                  <span className="text-[11px] font-medium whitespace-nowrap">Baris per halaman:</span>
                  <CustomSelect
                    value={detailPerPage}
                    onChange={(e) => {
                      setDetailPerPage(e.target.value === 'all' ? 'all' : parseInt(e.target.value, 10));
                      setDetailPage(1);
                    }}
                    options={[
                      { value: 10, label: '10' },
                      { value: 15, label: '15' },
                      { value: 25, label: '25' },
                      { value: 50, label: '50' },
                      { value: 100, label: '100' },
                      { value: 'all', label: `Semua (${totalDetailItems})` }
                    ]}
                    direction="up"
                    className="w-28 sm:w-32"
                    buttonClassName="bg-white border-slate-300 py-1 px-2.5 text-xs font-bold text-slate-800 shadow-2xs"
                  />
                </div>

                {/* Right: Page Navigation Buttons */}
                {totalDetailPages > 1 && (
                  <div className="flex items-center gap-1">
                    <button
                      type="button"
                      disabled={validDetailPage <= 1}
                      onClick={() => setDetailPage(1)}
                      className="p-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition shadow-2xs"
                      title="Halaman Pertama"
                    >
                      <ChevronsLeft className="w-3.5 h-3.5" />
                    </button>

                    <button
                      type="button"
                      disabled={validDetailPage <= 1}
                      onClick={() => setDetailPage(p => Math.max(1, p - 1))}
                      className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition flex items-center gap-1 shadow-2xs"
                    >
                      <ChevronLeft className="w-3.5 h-3.5" />
                      <span className="hidden sm:inline">Sebelumnya</span>
                    </button>

                    {/* Numeric Buttons */}
                    <div className="flex items-center gap-1 px-0.5">
                      {Array.from({ length: Math.min(5, totalDetailPages) }, (_, i) => {
                        let pageNum;
                        if (totalDetailPages <= 5) {
                          pageNum = i + 1;
                        } else if (validDetailPage <= 3) {
                          pageNum = i + 1;
                        } else if (validDetailPage >= totalDetailPages - 2) {
                          pageNum = totalDetailPages - 4 + i;
                        } else {
                          pageNum = validDetailPage - 2 + i;
                        }

                        const isActive = validDetailPage === pageNum;
                        return (
                          <button
                            key={pageNum}
                            type="button"
                            onClick={() => setDetailPage(pageNum)}
                            className={`w-7 h-7 rounded-lg text-xs font-bold transition flex items-center justify-center ${isActive
                              ? 'bg-[#0F2744] text-white shadow-xs'
                              : 'bg-white border border-slate-300 text-slate-700 hover:bg-slate-100 shadow-2xs'
                              }`}
                          >
                            {pageNum}
                          </button>
                        );
                      })}
                    </div>

                    <button
                      type="button"
                      disabled={validDetailPage >= totalDetailPages}
                      onClick={() => setDetailPage(p => Math.min(totalDetailPages, p + 1))}
                      className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition flex items-center gap-1 shadow-2xs"
                    >
                      <span className="hidden sm:inline">Selanjutnya</span>
                      <ChevronRight className="w-3.5 h-3.5" />
                    </button>

                    <button
                      type="button"
                      disabled={validDetailPage >= totalDetailPages}
                      onClick={() => setDetailPage(totalDetailPages)}
                      className="p-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition shadow-2xs"
                      title="Halaman Terakhir"
                    >
                      <ChevronsRight className="w-3.5 h-3.5" />
                    </button>
                  </div>
                )}
              </div>
            )}
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* SECTION C: QA WORKSHEET & SCORING VIEW (Dual-Pane Interactive Sheet)      */}
      {/* ========================================================================= */}
      {viewMode === 'worksheet' && (
        <div className="space-y-4 animate-in fade-in duration-200">
          {/* QA SHIFT LIFECYCLE RIBBON (Corporate Clean Minimalist) */}
          {selectedQaEvaluator !== 'all' && (
            qaDutyStatus.is_on_duty ? (
              /* State 1: READY / ON DUTY */
              <div className="corp-card p-3 sm:p-3.5 bg-white border border-emerald-300 rounded-xl flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 shadow-2xs ring-1 ring-emerald-500/10">
                <div className="flex items-center gap-2.5">
                  <div className="w-8 h-8 rounded-lg bg-emerald-700 text-white flex items-center justify-center shrink-0 font-bold shadow-2xs">
                    <ShieldCheck className="w-4 h-4 text-emerald-300" />
                  </div>
                  <div>
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-800 border border-emerald-200 text-[10px] font-mono font-bold uppercase tracking-wider flex items-center gap-1.5">
                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 animate-pulse"></span>
                        ON DUTY
                      </span>
                      <span className="text-xs font-bold text-slate-900">
                        {qaDutyStatus.evaluator_name || (isSupervisor && selectedQaEvaluator !== 'all' ? selectedQaEvaluator : currentEvaluatorName)}
                      </span>
                      {qaDutyStatus.ready_time && (
                        <span className="text-[10px] text-slate-500 font-mono">
                          (Mulai: {qaDutyStatus.ready_time})
                        </span>
                      )}
                    </div>
                    <p className="text-[11px] text-slate-600 font-medium mt-0.5">
                      Kuotamu: <strong className="text-slate-900 font-mono">{qaDutyStatus.today_assigned || stats.today_assigned || 0} / {singleDailyTarget}</strong> • Selesai: <strong className="text-emerald-700 font-mono">{qaDutyStatus.today_completed || stats.today_completed || 0} Tiket</strong>
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-2 self-stretch sm:self-auto shrink-0">
                  {(qaDutyStatus.today_assigned || stats.today_assigned || 0) < singleDailyTarget && (
                    <button
                      type="button"
                      disabled={togglingDuty}
                      onClick={() => handleToggleDuty('ON_DUTY', true)}
                      className="flex-1 sm:flex-none px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-2xs transition cursor-pointer flex items-center justify-center gap-1.5 active:scale-95 disabled:opacity-50"
                      title={`Tarik sisa kuota harian jika belum genap ${singleDailyTarget}`}
                    >
                      <RefreshCw className={`w-3.5 h-3.5 ${togglingDuty ? 'animate-spin' : ''}`} />
                      <span>Tarik Sisa ({Math.max(0, singleDailyTarget - (qaDutyStatus.today_assigned || stats.today_assigned || 0))})</span>
                    </button>
                  )}

                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('END_SHIFT', false)}
                    className="flex-1 sm:flex-none px-3.5 py-1.5 rounded-lg bg-slate-900 hover:bg-slate-950 text-white font-black text-xs shadow-2xs transition cursor-pointer flex items-center justify-center gap-1.5 active:scale-95 disabled:opacity-50"
                    title="Akhiri shift kerja hari ini"
                  >
                    <span>🏁 Akhiri Shift</span>
                  </button>

                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('STANDBY', false)}
                    className="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-50 text-slate-600 font-bold text-xs border border-slate-300 shadow-2xs transition cursor-pointer flex items-center justify-center gap-1 active:scale-95 disabled:opacity-50"
                    title="Ganti sementara ke Standby"
                  >
                    <span>⏳ Standby</span>
                  </button>
                </div>
              </div>
            ) : qaDutyStatus.status === 'END_SHIFT' ? (
              /* State 2: END SHIFT */
              <div className="corp-card p-3 sm:p-3.5 bg-gradient-to-r from-purple-50/90 to-slate-50 border border-purple-300 rounded-xl flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 shadow-2xs">
                <div className="flex items-center gap-2.5">
                  <div className="w-8 h-8 rounded-lg bg-purple-700 text-white flex items-center justify-center shrink-0 font-bold shadow-2xs">
                    <CheckCheck className="w-4 h-4 text-purple-200" />
                  </div>
                  <div>
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="px-2 py-0.5 rounded-md bg-purple-100 text-purple-900 border border-purple-300 text-[10px] font-mono font-bold uppercase tracking-wider flex items-center gap-1.5">
                        <span className="w-1.5 h-1.5 rounded-full bg-purple-700"></span>
                        END SHIFT
                      </span>
                      <span className="text-xs font-bold text-slate-900">
                        {qaDutyStatus.evaluator_name || (isSupervisor && selectedQaEvaluator !== 'all' ? selectedQaEvaluator : currentEvaluatorName)}
                      </span>
                    </div>
                    <p className="text-[11px] text-slate-600 font-medium mt-0.5">
                      Shift selesai{qaDutyStatus.end_shift_time ? ` (${qaDutyStatus.end_shift_time})` : ''} • Terverifikasi: <strong className="text-purple-900 font-mono">{qaDutyStatus.today_completed || stats.today_completed || 0} Tiket Selesai</strong>
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-2 self-stretch sm:self-auto shrink-0">
                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('ON_DUTY', true)}
                    className="w-full sm:w-auto px-3.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs shadow-2xs transition cursor-pointer flex items-center justify-center gap-1.5 active:scale-95 disabled:opacity-50"
                    title="Buka kembali shift dan mulai on duty"
                  >
                    <RefreshCw className={`w-3.5 h-3.5 ${togglingDuty ? 'animate-spin' : ''}`} />
                    <span>🟢 Buka Shift (On Duty)</span>
                  </button>
                </div>
              </div>
            ) : (
              /* State 3: STANDBY / OFF DAY */
              <div className="corp-card p-3 sm:p-3.5 bg-amber-50/70 border border-amber-200 rounded-xl flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 shadow-2xs">
                <div className="flex items-center gap-2.5">
                  <div className="w-8 h-8 rounded-lg bg-amber-500 text-slate-950 flex items-center justify-center shrink-0 font-bold shadow-2xs">
                    <Clock className="w-4 h-4 text-slate-950" />
                  </div>
                  <div>
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="px-2 py-0.5 rounded-md bg-amber-100 text-amber-950 border border-amber-300 text-[10px] font-mono font-bold uppercase tracking-wider flex items-center gap-1.5">
                        <span className="w-1.5 h-1.5 rounded-full bg-amber-600"></span>
                        STANDBY
                      </span>
                      <span className="text-xs font-bold text-slate-900">
                        {qaDutyStatus.evaluator_name || (isSupervisor && selectedQaEvaluator !== 'all' ? selectedQaEvaluator : currentEvaluatorName)}
                      </span>
                    </div>
                    <p className="text-[11px] text-slate-700 font-medium mt-0.5">
                      {qaDutyStatus.login_time ? `Login pukul ${qaDutyStatus.login_time} WIB.` : 'Login awal shift.'} Klik Ready saat siap menarik {singleDailyTarget} tiket sampling.
                    </p>
                  </div>
                </div>

                <div className="flex items-center gap-2 self-stretch sm:self-auto shrink-0">
                  <button
                    type="button"
                    disabled={togglingDuty}
                    onClick={() => handleToggleDuty('ON_DUTY', true)}
                    className="w-full sm:w-auto px-4 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs shadow-2xs transition cursor-pointer flex items-center justify-center gap-1.5 active:scale-95 disabled:opacity-50"
                  >
                    <Sparkles className="w-3.5 h-3.5" />
                    <span>🟢 Ready / Mulai On Duty</span>
                  </button>
                </div>
              </div>
            )
          )}

          {/* 2. KPI TARGET & WORK PROGRESS CARDS (BULANAN, HARIAN & PENUMPUKAN TIKET) */}
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4">
            {/* Target Kuota Bulanan */}
            <div className="corp-card p-4 flex flex-col justify-between border-t-2 border-t-blue-600 bg-white shadow-2xs hover:shadow-xs transition">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black text-slate-400 uppercase tracking-wider">Target Bulanan</span>
                <span className="w-2 h-2 rounded-full bg-blue-600"></span>
              </div>
              <div className="mt-2.5">
                <div className="text-2xl font-black text-slate-900 tracking-tight leading-none font-mono">
                  {selectedQaEvaluator === 'all'
                    ? ((monitoringData.evaluators?.length || 0) > 0 ? ((monitoringData.evaluators.length) * 370).toLocaleString('id-ID') : '0')
                    : '370'}
                </div>
                <div className="text-[11px] text-slate-500 font-medium mt-1">
                  {selectedQaEvaluator === 'all'
                    ? `Total Site (${monitoringData.evaluators?.length || 0} QA × 370)`
                    : '370 Sesi / Kuota QA'}
                </div>
              </div>
            </div>

            {/* Kuota Harian (Target Harian Sesuai Setting SPV) */}
            <div className="corp-card p-4 flex flex-col justify-between border-t-2 border-t-indigo-500 bg-indigo-50/20 shadow-2xs hover:shadow-xs transition">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black text-indigo-800 uppercase tracking-wider">Kuota Harian</span>
                <Calendar className="w-4 h-4 text-indigo-600" />
              </div>
              <div className="mt-2.5">
                <div className="text-2xl font-black text-indigo-950 tracking-tight leading-none font-mono">
                  {selectedQaEvaluator === 'all'
                    ? ((monitoringData.evaluators?.length || 0) > 0 ? ((monitoringData.evaluators.length) * singleDailyTarget).toLocaleString('id-ID') : (stats.daily_target || '0'))
                    : singleDailyTarget}
                </div>
                <div className="text-[11px] text-indigo-700 font-semibold mt-1">
                  {selectedQaEvaluator === 'all'
                    ? `Total Site (${monitoringData.evaluators?.length || 0} QA × ${singleDailyTarget})`
                    : `Masuk: ${stats.today_assigned || 0} Tiket`}
                </div>
              </div>
            </div>

            {/* Selesai Hari Ini */}
            <div className="corp-card p-4 flex flex-col justify-between border-t-2 border-t-emerald-500 bg-emerald-50/20 shadow-2xs hover:shadow-xs transition">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black text-emerald-800 uppercase tracking-wider">Selesai Hari Ini</span>
                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
              </div>
              <div className="mt-2.5">
                <div className="text-2xl font-black text-emerald-950 tracking-tight leading-none font-mono">
                  {stats.today_completed || 0}
                </div>
                <div className="text-[11px] text-emerald-700 font-bold mt-1">
                  {stats.today_achievement_pct || 0}% Target Harian
                </div>
              </div>
            </div>

            {/* Tiket Menumpuk (Backlog Sisa Hari Sebelumnya) */}
            <div className={`corp-card p-4 flex flex-col justify-between border-t-2 shadow-2xs hover:shadow-xs transition ${(stats.backlog_count || 0) > 0
              ? 'border-t-amber-500 bg-amber-50/40 ring-1 ring-amber-300/70'
              : 'border-t-slate-300 bg-slate-50/40'
              }`}>
              <div className="flex items-center justify-between">
                <span className={`text-[10px] font-black uppercase tracking-wider ${(stats.backlog_count || 0) > 0 ? 'text-amber-900 font-bold' : 'text-slate-500'
                  }`}>
                  Tiket Menumpuk
                </span>
                <Layers className={`w-4 h-4 ${(stats.backlog_count || 0) > 0 ? 'text-amber-600 animate-bounce' : 'text-slate-400'
                  }`} />
              </div>
              <div className="mt-2.5">
                <div className={`text-2xl font-black tracking-tight leading-none font-mono ${(stats.backlog_count || 0) > 0 ? 'text-amber-950' : 'text-slate-700'
                  }`}>
                  {stats.backlog_count || 0}
                </div>
                <div className={`text-[11px] font-semibold mt-1 ${(stats.backlog_count || 0) > 0 ? 'text-amber-800' : 'text-slate-500'
                  }`}>
                  {(stats.backlog_count || 0) > 0 ? '⚠️ Sisa Hari Sebelumnya' : '✓ Tidak Ada Penumpukan'}
                </div>
              </div>
            </div>

            {/* Sudah Dicek Total */}
            <div className="corp-card p-4 flex flex-col justify-between border-t-2 border-t-teal-600 bg-white shadow-2xs hover:shadow-xs transition">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black text-slate-500 uppercase tracking-wider">Sudah Dicek (Total)</span>
                <Sparkles className="w-4 h-4 text-teal-600" />
              </div>
              <div className="mt-2.5">
                <div className="text-2xl font-black text-slate-900 tracking-tight leading-none font-mono">
                  {stats.completed || stats.checked_count || 0}
                </div>
                <div className="text-[11px] text-teal-700 font-bold mt-1">
                  {stats.achievement_pct || 0}% Diverifikasi
                </div>
              </div>
            </div>

            {/* Total Bucket & Sisa Antrean */}
            <div className="corp-card p-4 flex flex-col justify-between border-t-2 border-t-slate-800 bg-white shadow-2xs hover:shadow-xs transition">
              <div className="flex items-center justify-between">
                <span className="text-[10px] font-black text-slate-400 uppercase tracking-wider">Sisa Antrean Aktif</span>
                <TrendingUp className="w-4 h-4 text-[#0F2744]" />
              </div>
              <div className="mt-2.5">
                <div className="text-2xl font-black text-slate-900 tracking-tight leading-none font-mono">
                  {stats.unchecked_count !== undefined
                    ? stats.unchecked_count
                    : Math.max(0, (stats.total_bucket || tickets.length) - (stats.completed || 0))}
                </div>
                <div className="text-[11px] text-slate-500 font-medium mt-1">
                  Dari {stats.total_bucket || tickets.length} Total Bucket
                </div>
              </div>
            </div>
          </div>

          {/* 2.5 BACKLOG STACKING WARNING BANNER */}
          {(stats.backlog_count || 0) > 0 && (
            <div className="p-4 bg-amber-50/90 border border-amber-300/80 rounded-2xl flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-amber-950 shadow-2xs">
              <div className="flex items-start sm:items-center gap-3">
                <div className="w-8 h-8 rounded-xl bg-amber-200/90 text-amber-900 flex items-center justify-center flex-shrink-0 mt-0.5 sm:mt-0 font-bold shadow-2xs">
                  <Layers className="w-4 h-4" />
                </div>
                <div>
                  <div className="text-xs font-black text-amber-950 flex items-center gap-2 flex-wrap">
                    <span>Perhatian: Terdapat {stats.backlog_count} Tiket Menumpuk dari Hari Sebelumnya</span>
                    <span className="px-2 py-0.5 rounded-md bg-amber-200 text-amber-900 text-[10px] font-black uppercase tracking-wider border border-amber-300">
                      Akumulasi Antrean
                    </span>
                  </div>
                  <p className="text-[11px] text-amber-800 mt-0.5 leading-relaxed">
                    Tiket yang belum selesai dihandle pada distribusi hari-hari sebelumnya otomatis diakumulasikan (menumpuk) di bucket bersama tiket baru hari ini. Selesaikan evaluasi sebelum SLA 7 hari kedaluwarsa.
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-2 self-end sm:self-auto flex-shrink-0">
                <button
                  type="button"
                  onClick={() => setStatusFilter('backlog')}
                  className="px-3.5 py-2 rounded-xl bg-amber-700 hover:bg-amber-800 text-white font-bold text-xs shadow-2xs transition cursor-pointer flex items-center gap-1.5 active:scale-95"
                >
                  <Filter className="w-3.5 h-3.5" />
                  <span>Filter Tiket Menumpuk ({stats.backlog_count})</span>
                </button>
              </div>
            </div>
          )}

          {/* 3. TWO-PANE INTERACTIVE WORKSPACE */}
          <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
            {/* LEFT PANE: TICKET WORKLIST (5 COLS) */}
            <div className="lg:col-span-5 space-y-3">
              <div className="corp-card p-3.5 space-y-2.5 bg-white border border-slate-200/90 shadow-2xs">
                {/* Search & Channel Filter */}
                <div className="relative">
                  <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Cari ID Tiket, NIK, Nama Agen, Kategori..."
                    className="w-full pl-9 pr-3.5 py-2 bg-slate-50/80 border border-slate-300/80 rounded-xl text-xs text-slate-900 placeholder-slate-400 focus:outline-none focus:bg-white focus:ring-1.5 focus:ring-[#0F2744] focus:border-[#0F2744] transition shadow-inner"
                  />
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-1.5">
                  <CustomSelect
                    value={statusFilter}
                    onChange={(e) => setStatusFilter(e.target.value)}
                    options={[
                      { value: 'all', label: 'Semua Status' },
                      { value: 'bad_rating', label: `⭐ Bad Rating (${stats.bad_rating_count || 0})` },
                      { value: 'backlog', label: `⚠️ Menumpuk (${stats.backlog_count || 0})` },
                      { value: 'today', label: `✨ Hari Ini (${stats.today_assigned || 0})` },
                      { value: 'in_progress', label: '⚡ On Cek' },
                      { value: 'pending', label: '⏳ Pending' },
                      { value: 'abandoned', label: '✕ Abandoned' },
                      { value: 'completed', label: '✓ Sudah Dicek' },
                      { value: 'assigned', label: 'Belum Dicek' },
                      { value: 'skipped', label: 'Dilewati (Skip)' }
                    ]}
                    className="w-full"
                    buttonClassName="bg-white border-slate-300 py-1.5 text-slate-800 text-[11px] shadow-2xs font-bold"
                  />

                  <CustomSelect
                    value={categoryFilter}
                    onChange={(e) => setCategoryFilter(e.target.value)}
                    options={[
                      { value: 'all', label: 'Semua Kategori' },
                      { value: 'GANGGUAN', label: '🔴 Gangguan' },
                      { value: 'INFORMASI', label: '🟣 Informasi' },
                      { value: 'KELUHAN', label: '🟣 Keluhan' },
                      { value: 'PERMOHONAN', label: '🟢 Permohonan' }
                    ]}
                    className="w-full"
                    buttonClassName="bg-white border-slate-300 py-1.5 text-slate-800 text-[11px] shadow-2xs font-bold"
                  />

                  <CustomSelect
                    value={channelFilter}
                    onChange={(e) => setChannelFilter(e.target.value)}
                    options={[
                      { value: 'all', label: 'Semua Saluran' },
                      { value: 'Inbound', label: 'Inbound Call' },
                      { value: 'Digilive', label: 'Digilive (Chat)' },
                      { value: 'Socmed', label: 'Social Media' },
                      { value: 'Email', label: 'Email Inbound' },
                      { value: 'Email Outbound', label: 'Email Outbound' },
                      { value: 'Outbound Call', label: 'Outbound Call' },
                      { value: 'Back Office', label: 'Back Office' }
                    ]}
                    className="w-full"
                    buttonClassName="bg-white border-slate-300 py-1.5 text-slate-800 text-[11px] shadow-2xs"
                  />
                </div>
              </div>

              {/* Ticket Items List */}
              <div className="space-y-2 max-h-[720px] overflow-y-auto pr-1">
                {loading && (!tickets || tickets.length === 0) ? (
                  <div className="corp-card p-10 text-center text-slate-500">
                    <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-2 text-[#0F2744]" />
                    <span className="text-xs font-medium">Memuat antrean tiket sampling...</span>
                  </div>
                ) : tickets.length === 0 ? (
                  <div className="corp-card p-7 text-center text-slate-500 space-y-3">
                    <div className="w-12 h-12 rounded-2xl bg-slate-100 flex items-center justify-center mx-auto text-slate-400">
                      <ClipboardCheck className="w-6 h-6" />
                    </div>
                    {!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' ? (
                      <div className="space-y-2.5">
                        <div className="space-y-0.5">
                          <p className="font-bold text-slate-900 text-xs">Bucket Standby (Belum Ready)</p>
                          <p className="text-[11px] text-slate-500 max-w-xs mx-auto">
                            Klik tombol di bawah saat siap bertugas untuk menarik {singleDailyTarget} tiket sampling hari ini.
                          </p>
                        </div>
                        <button
                          type="button"
                          disabled={togglingDuty}
                          onClick={() => handleToggleDuty('ON_DUTY', true)}
                          className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs transition shadow-2xs inline-flex items-center gap-1.5 cursor-pointer active:scale-95 disabled:opacity-50"
                        >
                          {togglingDuty ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Sparkles className="w-3.5 h-3.5" />}
                          <span>🟢 Ready & Tarik {singleDailyTarget} Tiket</span>
                        </button>
                      </div>
                    ) : (
                      <div className="space-y-0.5">
                        <p className="font-bold text-slate-800 text-xs">Tidak Ada Tiket</p>
                        <p className="text-[11px] text-slate-500">
                          Semua tiket telah selesai dicek atau sesuaikan filter pencarian.
                        </p>
                      </div>
                    )}
                  </div>
                ) : (
                  tickets.map((t) => {
                    const isSelected = selectedTicket?.id === t.id;
                    const isCompleted = t.status === 'COMPLETED' || t.is_checked;
                    const isInProgress = t.status === 'IN_PROGRESS' || t.status === 'ON_CEK';
                    const isPending = t.status === 'PENDING';
                    const isAbandoned = t.status === 'ABANDONED';
                    const isSkipped = t.status === 'SKIPPED';
                    const isBadRatingTicket = Boolean(t.is_bad_rating || t.assignment_type === 'BAD_RATING' || (t.csat_rating && Number(t.csat_rating) <= 2));

                    return (
                      <div
                        key={t.id}
                        onClick={() => handleSelectTicket(t)}
                        className={`corp-card p-3.5 cursor-pointer transition-all duration-150 relative border ${isSelected
                          ? isBadRatingTicket
                            ? 'border-rose-600 bg-rose-50/50 shadow-sm ring-1 ring-rose-500 border-l-4 border-l-rose-600'
                            : 'border-[#0F2744] bg-blue-50/40 shadow-sm ring-1 ring-[#0F2744] border-l-4 border-l-[#0F2744]'
                          : isBadRatingTicket && !isCompleted
                            ? 'bg-rose-50/30 border-rose-200/90 hover:border-rose-400 hover:bg-rose-50/50 shadow-2xs border-l-4 border-l-rose-500'
                            : t.is_backlog && !isCompleted
                              ? 'bg-amber-50/25 border-amber-300/80 hover:border-amber-400 hover:bg-amber-50/50 shadow-2xs border-l-4 border-l-amber-500'
                              : 'bg-white border-slate-200/90 hover:border-slate-300 hover:bg-slate-50/60 shadow-2xs'
                          }`}
                      >
                        <div className="flex items-start justify-between gap-2.5">
                          <div className="min-w-0 flex-1">
                            {/* Badges row */}
                            <div className="flex items-center gap-1.5 flex-wrap mb-1">
                              <span className="font-mono text-xs font-black text-slate-900 tracking-tight bg-slate-100/90 px-1.5 py-0.5 rounded border border-slate-200/80">
                                #{t.ticket_id}
                              </span>

                              {/* Bad Rating Badge */}
                              {isBadRatingTicket && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-rose-100 text-rose-800 border border-rose-300 inline-flex items-center gap-0.5 shadow-2xs">
                                  <Star className="w-2.5 h-2.5 text-rose-600 fill-rose-600" />
                                  Bad Rating {t.csat_rating ? `(${t.csat_rating}★)` : ''}
                                </span>
                              )}

                              {/* Rollover / Backlog Badge */}
                              {t.is_backlog && !isCompleted && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5 animate-pulse">
                                  <Layers className="w-2.5 h-2.5 text-amber-700" />
                                  Menumpuk ({t.backlog_days ? `${t.backlog_days}h lalu` : t.assigned_date_formatted})
                                </span>
                              )}

                              {/* Fresh Today Badge */}
                              {t.is_today && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-sky-50 text-sky-700 border border-sky-200 inline-flex items-center gap-0.5">
                                  <Sparkles className="w-2.5 h-2.5 text-sky-600" />
                                  Hari Ini
                                </span>
                              )}

                              <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-[#0F2744]/10 text-[#0F2744] border border-[#0F2744]/20 uppercase">
                                {t.channel}
                              </span>
                              {String(t.channel || '').toUpperCase().includes('OUTB') && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-amber-50 text-amber-800 border border-amber-300" title={`Sub-layanan Outbound: ${normalizeChannelKey(t.channel, t.service_code || t.service_name || t.service?.name) === 'EMAIL_OUTBOUND' ? 'Email Outbound' : 'Outbound Call'}`}>
                                  {normalizeChannelKey(t.channel, t.service_code || t.service_name || t.service?.name) === 'EMAIL_OUTBOUND' ? '#Email Outbound' : '#Outbound Call'}
                                </span>
                              )}
                              {String(t.channel || '').toUpperCase() === 'BACK OFFICE' && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-purple-50 text-purple-800 border border-purple-200" title="Back Office BO 02 Semarang">
                                  #BO 02
                                </span>
                              )}
                              {(() => {
                                const tMeta = getTicketSourceMetadata(t);
                                return (
                                  <>
                                    {tMeta.bakuType === 'ICHAT' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-300" title="Kanal Baku: iChat MyIcon+">
                                        #iChat
                                      </span>
                                    )}
                                    {tMeta.bakuType === 'OMNI' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-purple-50 text-purple-700 border border-purple-300" title={`Kanal Baku: Omni ${tMeta.isDigilive ? 'Digilive' : 'Socmed'}`}>
                                        #Omni
                                      </span>
                                    )}
                                    {tMeta.bakuType === 'ICRM' && (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-blue-50 text-blue-700 border border-blue-300" title="Kanal Baku: iCRM">
                                        #iCRM
                                      </span>
                                    )}
                                    {tMeta.icrmId && tMeta.icrmId !== t.ticket_id && (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-medium bg-slate-100 text-slate-600 border border-slate-200" title={`Ref iCRM: ${tMeta.icrmId}`}>
                                        Ref: #{tMeta.icrmId}
                                      </span>
                                    )}
                                    {tMeta.isPelanggan ? (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200" title={`ID Pelanggan: ${tMeta.idpel || '-'}`}>
                                        👤 Pelanggan {tMeta.idpel ? `(${tMeta.idpel})` : ''}
                                      </span>
                                    ) : (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-semibold bg-slate-100 text-slate-600 border border-slate-200" title="Non-Pelanggan">
                                        👥 Non-Pelanggan
                                      </span>
                                    )}
                                  </>
                                );
                              })()}
                              {t.is_extra_quota && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5">
                                  <Sparkles className="w-2.5 h-2.5 text-amber-600" />
                                  Extra SPV (1 Hari)
                                </span>
                              )}
                              {t.evaluator_name && isSupervisor && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-purple-50 text-purple-700 border border-purple-200">
                                  {t.evaluator_name?.split(' ')[0] || t.evaluator_name}
                                </span>
                              )}
                              {t.assignment_type === 'MANDATORY' && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-blue-100 text-[#0F2744]">
                                  Wajib
                                </span>
                              )}
                              {t.is_naker_verified && (
                                <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-0.5">
                                  <CheckCheck className="w-2.5 h-2.5 text-emerald-600" />
                                  NAKER
                                </span>
                              )}
                            </div>

                            {/* Agent Name */}
                            <div className="text-xs font-black text-slate-900 truncate">
                              {formatAgentName(t.agent_name)}
                            </div>

                            {/* Ticket Category & Details */}
                            <div
                              className="text-[10px] text-blue-900 font-semibold mt-0.5 truncate flex items-center gap-1"
                              title={`${t.category_name || 'Kategori Umum'}${t.sub_category_name && t.sub_category_name !== '-' ? ` • ${t.sub_category_name}` : ''}`}
                            >
                              <Tag className="w-2.5 h-2.5 text-blue-600 flex-shrink-0" />
                              <span className="truncate">
                                {t.category_name || 'Kategori Umum'}
                                {t.sub_category_name && t.sub_category_name !== '-' ? ` • ${t.sub_category_name}` : ''}
                              </span>
                            </div>

                            <div className="text-[10px] text-slate-500 font-mono truncate mt-0.5">
                              {t.customer_name ? `Pelanggan: ${t.customer_name}` : `NIK: ${t.agent_nik}`}
                            </div>

                            {/* Bad Rating Customer Advice snippet if present */}
                            {isBadRatingTicket && t.bad_rating_reason && (
                              <div className="text-[10px] text-rose-800 font-medium italic mt-1 px-1.5 py-0.5 bg-rose-50/90 rounded border border-rose-200/70 truncate flex items-center gap-1">
                                <MessageSquare className="w-2.5 h-2.5 text-rose-600 shrink-0" />
                                <span className="truncate">Keluhan: "{t.bad_rating_reason}"</span>
                              </div>
                            )}

                            {/* 7-Day SLA Validity & Reopen Indicator */}
                            <div className="mt-1.5 pt-1 border-t border-slate-100 flex items-center justify-between text-[9.5px]">
                              <span className="text-slate-400 font-mono">
                                Dist: <strong className="text-slate-600 font-bold">{t.assigned_date_formatted || '-'}</strong>
                              </span>
                              {!isCompleted && t.status !== 'CANCELLED' && (
                                t.is_expired_7d || t.status === 'ABANDONED' ? (
                                  <span className="text-rose-700 font-bold flex items-center gap-1">
                                    <AlertOctagon className="w-2.5 h-2.5 text-rose-600" />
                                    Expired / Abandon
                                  </span>
                                ) : (
                                  <span className="text-slate-500 font-mono">
                                    SLA: <strong className="text-slate-700 font-bold">{t.sla_remaining_days || 'Aktif'}</strong>
                                  </span>
                                )
                              )}
                            </div>
                          </div>

                          {/* Status Pill Badge Right */}
                          <div className="text-right shrink-0">
                            {isCompleted ? (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-black bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-1 shadow-2xs">
                                <CheckCircle2 className="w-3 h-3 text-emerald-600" />
                                Selesai
                              </span>
                            ) : isInProgress ? (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-black bg-blue-50 text-blue-800 border border-blue-200 inline-flex items-center gap-1 shadow-2xs animate-pulse">
                                <span className="w-1.5 h-1.5 rounded-full bg-blue-600"></span>
                                On Cek
                              </span>
                            ) : isPending ? (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200 inline-flex items-center gap-1 shadow-2xs">
                                <Clock className="w-3 h-3 text-amber-600" />
                                Pending
                              </span>
                            ) : isAbandoned ? (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-rose-50 text-rose-800 border border-rose-200 inline-flex items-center gap-1 shadow-2xs">
                                <AlertOctagon className="w-3 h-3 text-rose-600" />
                                Abandon
                              </span>
                            ) : isSkipped ? (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-300 inline-block shadow-2xs">
                                Dilewati
                              </span>
                            ) : (
                              <span className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-slate-100 text-slate-600 border border-slate-200 inline-flex items-center gap-1 shadow-2xs">
                                <Clock className="w-3 h-3 text-slate-400" />
                                Belum Dicek
                              </span>
                            )}
                          </div>
                        </div>
                      </div>
                    );
                  })
                )}
              </div>
            </div>

            {/* RIGHT PANE: CORPORATE EXECUTIVE TICKET INSPECTION CONSOLE (7 COLS) */}
            <div className="lg:col-span-7">
              {!selectedTicket ? (
                <div className="corp-card p-8 sm:p-12 text-center text-slate-500 space-y-2.5 min-h-[420px] sm:min-h-[520px] flex flex-col items-center justify-center bg-white border border-slate-200">
                  <div className="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-slate-100 flex items-center justify-center text-slate-400">
                    <ClipboardCheck className="w-6 h-6 sm:w-7 sm:h-7 text-slate-400" />
                  </div>
                  <h3 className="text-sm sm:text-base font-black text-slate-800">Pilih Tiket untuk Pengecekan</h3>
                  <p className="text-xs text-slate-500 max-w-xs leading-relaxed">
                    Pilih salah satu tiket dari antrean di samping untuk meninjau data percakapan dan memverifikasi penilaian mutu.
                  </p>
                </div>
              ) : (
                <div className="corp-card overflow-hidden shadow-xs border border-slate-200 bg-white divide-y divide-slate-200">
                  {/* 1. EXECUTIVE DOSSIER HEADER */}
                  <div className="bg-slate-50/90 p-3.5 sm:p-5 space-y-2.5">
                    {/* Top Row: Mobile Back Button + Ticket ID, Status Badge & Pager */}
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <div className="flex items-center gap-2 flex-wrap">
                        {/* Mobile Back to List Button */}
                        <button
                          type="button"
                          onClick={() => setSelectedTicket(null)}
                          className="lg:hidden px-2.5 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700 text-xs font-bold flex items-center gap-1 shadow-2xs active:scale-95 cursor-pointer"
                          title="Kembali ke antrean tiket"
                        >
                          <ChevronLeft className="w-4 h-4" />
                          <span>Daftar</span>
                        </button>

                        {/* Asal Tarikan & Identitas Tiket Baku (iChat / Omni / iCRM) */}
                        {(() => {
                          const selMeta = getTicketSourceMetadata(selectedTicket);
                          const isSocmed = String(selectedTicket.channel || selectedTicket.platform_name || '').toUpperCase().includes('SOCMED') || String(selectedTicket.channel || selectedTicket.platform_name || '').toUpperCase().includes('SOSMED');

                          const primaryBaku = selMeta.bakuType === 'ICHAT'
                            ? { type: 'ICHAT', label: 'iChat (Baku MyIcon+)', id: selMeta.ichatId || selectedTicket.ticket_id, bg: 'bg-emerald-50', border: 'border-emerald-300', tagBg: 'bg-emerald-100 text-emerald-800 border-emerald-200', text: 'text-emerald-950', copyKey: 'ichat' }
                            : selMeta.bakuType === 'OMNI'
                              ? { type: 'OMNI', label: isSocmed ? 'Omni (Baku Socmed)' : 'Omni (Baku Digilive)', id: selMeta.omniId || selectedTicket.ticket_id, bg: 'bg-purple-50', border: 'border-purple-300', tagBg: 'bg-purple-100 text-purple-800 border-purple-200', text: 'text-purple-950', copyKey: 'omni' }
                              : { type: 'ICRM', label: 'iCRM (Baku)', id: selMeta.icrmId || selectedTicket.ticket_id, bg: 'bg-white', border: 'border-slate-300', tagBg: 'bg-blue-50 text-blue-700 border-blue-200', text: 'text-slate-900', copyKey: 'icrm' };

                          const refIcrm = selMeta.icrmId || (selectedTicket.raw_ticket_id && selectedTicket.raw_ticket_id !== primaryBaku.id ? selectedTicket.raw_ticket_id : null);
                          const showRefIcrm = (primaryBaku.type === 'ICHAT' || primaryBaku.type === 'OMNI') && refIcrm && refIcrm !== primaryBaku.id;

                          const isIchatTicket = selMeta.bakuType === 'ICHAT' || selMeta.source === 'ICHAT';
                          const isOmniTicket = selMeta.bakuType === 'OMNI' || selMeta.source === 'OMNI';
                          const dateLabel = isIchatTicket
                            ? 'TGL ICHAT (SELESAI TRANSAKSI):'
                            : isOmniTicket
                              ? 'TGL OMNI:'
                              : 'TGL TRANSAKSI:';
                          const dateTitle = isIchatTicket
                            ? 'Tanggal & Waktu Selesai Transaksi iChat MyIcon+'
                            : isOmniTicket
                              ? 'Tanggal & Waktu Interaksi Chat Omni'
                              : 'Tanggal & Waktu Transaksi iCRM';
                          const copyTitle = isIchatTicket
                            ? 'Salin Tanggal Selesai Transaksi iChat'
                            : isOmniTicket
                              ? 'Salin Tanggal & Waktu Omni'
                              : 'Salin Tanggal & Waktu Transaksi';

                          return (
                            <>
                              {/* PRIMARY BAKU BOX */}
                              <div className={`flex items-center gap-1.5 ${primaryBaku.bg} px-2.5 sm:px-3 py-1.5 rounded-lg border ${primaryBaku.border} shadow-2xs`} title={`ID Tiket Baku Utama (${primaryBaku.label}) untuk dicek di aplikasi kerja agent`}>
                                <span className={`text-[10px] font-bold px-1.5 py-0.5 rounded border uppercase ${primaryBaku.tagBg}`}>
                                  {primaryBaku.label}
                                </span>
                                <span className={`font-mono text-xs sm:text-sm font-black tracking-tight ${primaryBaku.text}`}>
                                  #{primaryBaku.id}
                                </span>
                                <button
                                  type="button"
                                  onClick={() => copyToClipboard(primaryBaku.id, `${primaryBaku.copyKey}-${selectedTicket.id}`)}
                                  className="p-1 rounded hover:bg-black/5 text-slate-500 hover:text-slate-800 transition cursor-pointer"
                                  title={`Salin ID Tiket Baku (${primaryBaku.type})`}
                                >
                                  {copiedId === `${primaryBaku.copyKey}-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                </button>
                              </div>

                              {/* Referensi Tiket iCRM (Untuk tiket iChat / Omni yang memiliki nomor tiket iCRM terhubung) */}
                              {showRefIcrm && (
                                <div className="flex items-center gap-1.5 bg-white px-2.5 sm:px-3 py-1.5 rounded-lg border border-slate-300 shadow-2xs" title="Nomor Tiket iCRM (Ref Incident / Laporan CRM)">
                                  <span className="text-[10px] font-bold text-blue-700 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200 uppercase">
                                    Ref iCRM
                                  </span>
                                  <span className="font-mono text-xs font-semibold tracking-tight text-slate-700">
                                    #{refIcrm}
                                  </span>
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(refIcrm, `icrm-ref-${selectedTicket.id}`)}
                                    className="p-1 rounded hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                                    title="Salin ID Tiket iCRM"
                                  >
                                    {copiedId === `icrm-ref-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                  </button>
                                </div>
                              )}

                              {/* Tipe Pelanggan Badge */}
                              {selMeta.isPelanggan ? (
                                <div className="flex items-center gap-1.5 bg-emerald-50 px-2.5 sm:px-3 py-1.5 rounded-lg border border-emerald-200 shadow-2xs" title={`Pelanggan Teridentifikasi (IDPEL: ${selMeta.idpel || '-'})`}>
                                  <span className="text-[10px] font-bold text-emerald-800 bg-emerald-100 px-1.5 py-0.5 rounded uppercase">
                                    👤 Pelanggan
                                  </span>
                                  {selMeta.idpel && (
                                    <span className="font-mono text-xs font-black tracking-tight text-emerald-950">
                                      IDPEL: {selMeta.idpel}
                                    </span>
                                  )}
                                </div>
                              ) : (
                                <div className="flex items-center gap-1.5 bg-slate-100 px-2.5 sm:px-3 py-1.5 rounded-lg border border-slate-300 shadow-2xs" title="Interaksi Non-Pelanggan">
                                  <span className="text-[10px] font-bold text-slate-700 bg-slate-200 px-1.5 py-0.5 rounded uppercase">
                                    👥 Non-Pelanggan
                                  </span>
                                </div>
                              )}

                              {/* Tanggal & Waktu Selesai Transaksi (iChat) vs Interaksi (Omni) vs Transaksi (iCRM) */}
                              {selectedTicket.transaction_at && (
                                <div
                                  className="flex items-center gap-1.5 bg-slate-100/80 px-2.5 sm:px-3 py-1.5 rounded-lg border border-slate-300 shadow-2xs"
                                  title={dateTitle}
                                >
                                  <Clock className="w-3.5 h-3.5 text-slate-500" />
                                  <span className="text-[10px] font-bold text-slate-600 uppercase">
                                    {dateLabel}
                                  </span>
                                  <span className="font-mono text-xs font-bold text-slate-800">
                                    {formatDateTime(selectedTicket.transaction_at)}
                                  </span>
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(formatDateTime(selectedTicket.transaction_at), `date-${selectedTicket.id}`)}
                                    className="p-1 rounded hover:bg-slate-200 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                                    title={copyTitle}
                                  >
                                    {copiedId === `date-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                  </button>
                                </div>
                              )}
                            </>
                          );
                        })()}

                        {selectedTicket.status === 'COMPLETED' || selectedTicket.is_checked ? (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-emerald-50 text-emerald-700 border border-emerald-300 inline-flex items-center gap-1.5 shadow-2xs">
                            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-600" />
                            SUDAH DICEK
                          </span>
                        ) : selectedTicket.status === 'IN_PROGRESS' || selectedTicket.status === 'ON_CEK' ? (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-blue-50 text-blue-800 border border-blue-300 inline-flex items-center gap-1.5 shadow-2xs animate-pulse">
                            <span className="w-2 h-2 rounded-full bg-blue-600"></span>
                            ON CEK
                          </span>
                        ) : selectedTicket.status === 'PENDING' ? (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-amber-50 text-amber-800 border border-amber-300 inline-flex items-center gap-1.5 shadow-2xs">
                            <Clock className="w-3.5 h-3.5 text-amber-600" />
                            PENDING
                          </span>
                        ) : selectedTicket.status === 'ABANDONED' ? (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-rose-50 text-rose-800 border border-rose-300 inline-flex items-center gap-1.5 shadow-2xs">
                            <AlertOctagon className="w-3.5 h-3.5 text-rose-600" />
                            ABANDONED
                          </span>
                        ) : (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-slate-100 text-slate-700 border border-slate-300 inline-flex items-center gap-1.5 shadow-2xs">
                            <Clock className="w-3.5 h-3.5 text-slate-500" />
                            BELUM DICEK
                          </span>
                        )}

                        {selectedTicket.is_extra_quota && (
                          <span className="px-2.5 py-1 rounded-lg text-[11px] font-black bg-amber-100 text-amber-950 border border-amber-300 inline-flex items-center gap-1 shadow-2xs">
                            <Sparkles className="w-3 h-3 text-amber-700" />
                            + Kuota Tambahan SPV (Valid 24 Jam)
                          </span>
                        )}

                        {(selectedTicket.is_bad_rating || selectedTicket.assignment_type === 'BAD_RATING' || (selectedTicket.csat_rating && Number(selectedTicket.csat_rating) <= 2)) && (
                          <span className="px-2.5 sm:px-3 py-1.5 rounded-lg text-xs font-black bg-rose-100 text-rose-800 border border-rose-300 inline-flex items-center gap-1.5 shadow-2xs animate-pulse">
                            <Star className="w-3.5 h-3.5 text-rose-600 fill-rose-600" />
                            BAD RATING ({selectedTicket.csat_rating || 1}★)
                          </span>
                        )}
                      </div>

                      {/* Compact Pager */}
                      <div className="flex items-center border border-slate-300 rounded-lg overflow-hidden bg-white shadow-2xs">
                        <button
                          type="button"
                          onClick={handlePrevTicket}
                          title="Tiket Sebelumnya"
                          className="p-1.5 hover:bg-slate-100 text-slate-600 transition cursor-pointer"
                        >
                          <ChevronLeft className="w-4 h-4" />
                        </button>
                        <span className="px-3 text-xs font-mono font-bold text-slate-700 border-x border-slate-200">
                          {tickets.findIndex(t => t.id === selectedTicket.id) + 1} / {tickets.length}
                        </span>
                        <button
                          type="button"
                          onClick={handleNextTicket}
                          title="Tiket Berikutnya"
                          className="p-1.5 hover:bg-slate-100 text-slate-600 transition cursor-pointer"
                        >
                          <ChevronRight className="w-4 h-4" />
                        </button>
                      </div>
                    </div>

                    {/* Bottom Row: Corporate Badges & Meta */}
                    <div className="flex items-center justify-between gap-2 flex-wrap text-xs pt-1 border-t border-slate-200/80">
                      <div className="flex items-center gap-1.5 flex-wrap">
                        <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-[#0F2744]/10 text-[#0F2744] border border-[#0F2744]/20 uppercase">
                          {selectedTicket.channel}
                        </span>
                        {String(selectedTicket.channel || '').toUpperCase().includes('OUTB') && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-300 inline-flex items-center gap-1">
                            {normalizeChannelKey(selectedTicket.channel, selectedTicket.service_code || selectedTicket.service_name || selectedTicket.service?.name) === 'EMAIL_OUTBOUND' ? '✉️ Email Outbound' : '📞 Outbound Call'}
                          </span>
                        )}
                        {String(selectedTicket.channel || '').toUpperCase() === 'BACK OFFICE' && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-purple-50 text-purple-800 border border-purple-200 inline-flex items-center gap-1">
                            🏢 BO 02 (Semarang)
                          </span>
                        )}

                        <span className="px-2 py-0.5 rounded text-[11px] font-medium bg-slate-100 text-slate-700 border border-slate-200">
                          Site {selectedTicket.agent_site || 'Semarang'}
                        </span>

                        {(selectedTicket.is_bad_rating || selectedTicket.assignment_type === 'BAD_RATING' || (selectedTicket.csat_rating && Number(selectedTicket.csat_rating) <= 2)) && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-black bg-rose-100 text-rose-900 border border-rose-300 inline-flex items-center gap-1">
                            <Star className="w-3 h-3 text-rose-600 fill-rose-600" />
                            Bad Rating (Low CSAT)
                          </span>
                        )}

                        {selectedTicket.is_backlog && selectedTicket.status !== 'COMPLETED' && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-1 animate-pulse">
                            <Layers className="w-3 h-3 text-amber-700" />
                            Tiket Menumpuk ({selectedTicket.backlog_days ? `${selectedTicket.backlog_days} Hari Lalu` : selectedTicket.assigned_date_formatted})
                          </span>
                        )}

                        {selectedTicket.is_today && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-sky-50 text-sky-700 border border-sky-200 inline-flex items-center gap-1">
                            <Sparkles className="w-3 h-3 text-sky-600" />
                            Distribusi Hari Ini
                          </span>
                        )}

                        {selectedTicket.is_naker_verified && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 inline-flex items-center gap-1">
                            <CheckCheck className="w-3 h-3 text-emerald-600" />
                            NAKER
                          </span>
                        )}

                        {selectedTicket.assignment_type === 'MANDATORY' && (
                          <span className="px-2 py-0.5 rounded text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                            Wajib
                          </span>
                        )}
                      </div>

                      <div className="text-[11px] font-mono text-slate-500 flex items-center gap-2">
                        <span>Tgl Distribusi: <strong className="text-slate-800 font-bold">{selectedTicket.assigned_date_formatted || '-'}</strong></span>
                        <span className="text-slate-300">|</span>
                        <span>IDCA: {selectedTicket.idca || selectedTicket.ticket_id}</span>
                      </div>
                    </div>
                  </div>

                  {/* DEDICATED BAD RATING / LOW CSAT NOTICE CALLOUT */}
                  {(selectedTicket.is_bad_rating || selectedTicket.assignment_type === 'BAD_RATING' || (selectedTicket.csat_rating && Number(selectedTicket.csat_rating) <= 2)) && (
                    <div className="bg-gradient-to-r from-rose-50 via-rose-50/80 to-amber-50/40 border-b border-rose-200/90 p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 text-xs">
                      <div className="flex items-start gap-3 min-w-0 flex-1">
                        <div className="w-9 h-9 rounded-xl bg-rose-100 border border-rose-300 text-rose-700 flex items-center justify-center shrink-0 mt-0.5">
                          <AlertOctagon className="w-5 h-5 text-rose-600" />
                        </div>
                        <div className="space-y-1 min-w-0 flex-1">
                          <div className="flex items-center gap-2 flex-wrap">
                            <span className="font-black text-xs text-rose-950 uppercase tracking-wide">
                              Tiket Prioritas: Evaluasi Bad Rating / Low CSAT
                            </span>
                            <span className="px-2 py-0.5 rounded-md text-[10.5px] font-black bg-rose-200 text-rose-900 border border-rose-300 inline-flex items-center gap-1">
                              <Star className="w-3 h-3 fill-rose-600 text-rose-600" />
                              CSAT Pelanggan: {selectedTicket.csat_rating || 1} / 5 Bintang
                            </span>
                          </div>
                          {selectedTicket.bad_rating_reason ? (
                            <div className="text-[11.5px] text-rose-950 font-medium leading-relaxed bg-white/90 p-2.5 rounded-xl border border-rose-200/80 mt-1 shadow-2xs">
                              <strong className="text-rose-900 font-bold block mb-0.5">💬 Keluhan / Komentar Pelanggan (Advice):</strong>
                              <span className="italic text-slate-800 font-normal">"{selectedTicket.bad_rating_reason}"</span>
                            </div>
                          ) : (
                            <p className="text-[11px] text-rose-800">
                              Tiket ini masuk dalam antrean khusus evaluasi ketidakpuasan pelanggan. Mohon periksa kesesuaian SOP, empati, dan FCR.
                            </p>
                          )}
                        </div>
                      </div>
                      <div className="shrink-0 flex items-center gap-1.5 text-[10.5px] font-bold text-rose-800 bg-white px-2.5 py-1.5 rounded-lg border border-rose-200 shadow-2xs self-start sm:self-center">
                        <ShieldAlert className="w-3.5 h-3.5 text-rose-600" />
                        <span>Audit Mutu Ketat</span>
                      </div>
                    </div>
                  )}

                  {/* 2. AGENT & EVALUATOR CONTEXT STRIP */}
                  <div className="p-3.5 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                    <div className="flex items-center gap-3">
                      <div className="w-9 h-9 rounded-xl bg-[#0F2744] text-white flex items-center justify-center font-black text-xs flex-shrink-0 shadow-2xs">
                        {(formatAgentName(selectedTicket.agent_name) || 'A').charAt(0)}
                      </div>
                      <div>
                        <div className="text-xs font-black text-slate-900">
                          {formatAgentName(selectedTicket.agent_name)}
                        </div>
                        <div className="text-[11px] text-slate-500 font-mono">
                          NIK: <strong>{selectedTicket.agent_nik || '-'}</strong> • Site {selectedTicket.agent_site || 'Semarang'}
                        </div>
                      </div>
                    </div>

                    <div className="flex items-center gap-3 sm:justify-end border-t sm:border-t-0 pt-2 sm:pt-0 border-slate-100">
                      <div className="text-left sm:text-right">
                        <div className="text-[10px] text-slate-400 font-bold uppercase tracking-wider">QA Evaluator:</div>
                        <div className="text-xs font-bold text-purple-900">
                          {shouldHideQaIdentity ? 'Terproteksi (Blind Audit)' : (selectedTicket.evaluator_name || currentEvaluatorName)}
                        </div>
                      </div>
                      <div className="w-9 h-9 rounded-xl bg-purple-50 text-purple-800 border border-purple-200 flex items-center justify-center font-bold text-xs flex-shrink-0">
                        {shouldHideQaIdentity ? 'QA' : (selectedTicket.evaluator_name || currentEvaluatorName || 'Q').charAt(0)}
                      </div>
                    </div>
                  </div>

                  {/* OFF DUTY RESTRICTION BANNER (Corporate Executive Style) */}
                  {!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor && (
                    <div className="bg-amber-50/90 border-b border-amber-200/90 px-4 py-3 flex items-center justify-between gap-3 text-xs">
                      <div className="flex items-center gap-2.5 text-amber-950">
                        <div className="w-8 h-8 rounded-lg bg-amber-100 border border-amber-300 flex items-center justify-center shrink-0">
                          <AlertTriangle className="w-4 h-4 text-amber-700" />
                        </div>
                        <div>
                          <p className="font-bold text-slate-900">Pengerjaan Terkunci (Status: STANDBY / OFF DAY)</p>
                          <p className="text-[11px] text-amber-800">
                            Penilaian, verifikasi SOP, dan aksi pengerjaan sampling tiket dikunci. Silakan aktifkan status <strong>READY (ON DUTY)</strong> untuk mulai mengerjakan.
                          </p>
                        </div>
                      </div>
                      <button
                        type="button"
                        disabled={togglingDuty}
                        onClick={() => handleToggleDuty('ON_DUTY', true)}
                        className="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5 shrink-0 disabled:opacity-50"
                      >
                        {togglingDuty ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Sparkles className="w-3.5 h-3.5" />}
                        <span>Mulai ON DUTY</span>
                      </button>
                    </div>
                  )}

                  {/* 3. QUICK ACTION TOOLBAR */}
                  <div className="p-3 bg-slate-50/60 flex items-center justify-between gap-2.5 flex-wrap">
                    <div className="flex items-center gap-2 flex-wrap">
                      {selectedTicket.status !== 'COMPLETED' && !selectedTicket.is_checked ? (
                        <button
                          type="button"
                          onClick={handleSubmitCheck}
                          disabled={submitting || (!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor)}
                          title={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor ? 'Aktifkan status ON DUTY terlebih dahulu untuk mengerjakan' : 'Tandai sudah dicek & lanjut'}
                          className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1.5 cursor-pointer active:scale-95 transition disabled:opacity-40 disabled:cursor-not-allowed"
                        >
                          <CheckCircle2 className="w-4 h-4" />
                          <span>{submitting ? 'Menyimpan...' : 'Tandai Sudah Dicek & Lanjut'}</span>
                        </button>
                      ) : (
                        <button
                          type="button"
                          onClick={handleUncompleteCheck}
                          disabled={submitting || (!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor)}
                          title={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor ? 'Aktifkan status ON DUTY terlebih dahulu untuk mengerjakan' : 'Ubah kembali ke belum dicek'}
                          className="px-4 py-2 rounded-xl bg-white hover:bg-amber-50 text-amber-900 border border-amber-300 font-bold text-xs shadow-2xs flex items-center gap-1.5 cursor-pointer active:scale-95 transition disabled:opacity-40 disabled:cursor-not-allowed"
                        >
                          <RotateCcw className="w-4 h-4 text-amber-700" />
                          <span>{submitting ? 'Mengubah...' : 'Ubah ke Belum Dicek'}</span>
                        </button>
                      )}

                      {/* Hold (Pending) / Resume (On Cek) */}
                      {selectedTicket.status === 'IN_PROGRESS' || selectedTicket.status === 'ON_CEK' ? (
                        <button
                          type="button"
                          onClick={handleHoldTicket}
                          disabled={holding || (!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor)}
                          className="px-3.5 py-2 rounded-xl bg-white hover:bg-amber-50 text-amber-800 border border-amber-300 font-bold text-xs flex items-center gap-1.5 cursor-pointer active:scale-95 transition shadow-2xs disabled:opacity-40 disabled:cursor-not-allowed"
                        >
                          <Pause className="w-3.5 h-3.5 text-amber-700" />
                          <span>{holding ? 'Menunda...' : 'Pending (Tunda)'}</span>
                        </button>
                      ) : (selectedTicket.status === 'PENDING' || selectedTicket.status === 'ASSIGNED') ? (
                        <button
                          type="button"
                          onClick={handleResumeTicket}
                          disabled={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor}
                          className="px-3.5 py-2 rounded-xl bg-white hover:bg-blue-50 text-blue-900 border border-blue-300 font-bold text-xs flex items-center gap-1.5 cursor-pointer active:scale-95 transition shadow-2xs disabled:opacity-40 disabled:cursor-not-allowed"
                        >
                          <Play className="w-3.5 h-3.5 text-blue-700 fill-blue-700" />
                          <span>Mulai Cek (On Cek)</span>
                        </button>
                      ) : null}

                      {/* Reopen Button for Pending / Abandoned / Expired within validity */}
                      {(selectedTicket.status === 'ABANDONED' || selectedTicket.status === 'PENDING' || selectedTicket.is_expired_7d) && (
                        <button
                          type="button"
                          onClick={() => handleReopenTicket(selectedTicket)}
                          disabled={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor}
                          className="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-black text-xs flex items-center gap-1.5 cursor-pointer active:scale-95 transition shadow-2xs disabled:opacity-40 disabled:cursor-not-allowed"
                        >
                          <Play className="w-3.5 h-3.5 fill-white" />
                          <span>Reopen (Buka Kembali)</span>
                        </button>
                      )}

                      {/* Abandon Button (Rule 2) */}
                      <button
                        type="button"
                        onClick={() => setShowAbandonModal(true)}
                        disabled={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor}
                        className="px-3.5 py-2 rounded-xl bg-white hover:bg-rose-50 text-rose-700 border border-rose-300 font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1 disabled:opacity-40 disabled:cursor-not-allowed"
                      >
                        <AlertOctagon className="w-3.5 h-3.5 text-rose-600" />
                        <span>Abandoned</span>
                      </button>

                      {/* Skip */}
                      <button
                        type="button"
                        onClick={() => setShowSkipModal(true)}
                        disabled={!qaDutyStatus.is_on_duty && selectedQaEvaluator !== 'all' && !isSupervisor}
                        className="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs disabled:opacity-40 disabled:cursor-not-allowed"
                      >
                        Lewati (Skip)
                      </button>
                    </div>

                    {/* Supervisor Reassign */}
                    {isSupervisor && (
                      <button
                        type="button"
                        onClick={() => handleOpenReassignModal(selectedTicket)}
                        className="px-3.5 py-2 rounded-xl bg-purple-50 hover:bg-purple-100 text-purple-700 border border-purple-200 font-bold text-xs flex items-center gap-1 cursor-pointer active:scale-95 transition shadow-2xs"
                      >
                        <ArrowRightLeft className="w-3.5 h-3.5" />
                        <span>Pindahkan QA</span>
                      </button>
                    )}
                  </div>

                  {/* 7-DAY SLA VALIDITY & LIFECYCLE BANNER */}
                  {selectedTicket.status !== 'COMPLETED' && selectedTicket.status !== 'CANCELLED' && (
                    <div className="px-4 py-2.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between gap-3 text-xs">
                      {selectedTicket.is_expired_7d || selectedTicket.status === 'ABANDONED' ? (
                        <div className="flex items-center gap-2 text-rose-800">
                          <AlertOctagon className="w-4 h-4 text-rose-600 shrink-0" />
                          <span className="text-[11px] leading-tight">
                            <strong>Melewati Batas Waktu 7 Hari:</strong> Tiket ini berstatus Abandoned dan tercatat di histori evaluasi serta audit kedisiplinan. Anda dapat menekan <strong>Reopen</strong> untuk melanjutkan pengerjaan.
                          </span>
                        </div>
                      ) : (
                        <div className="flex items-center justify-between w-full gap-2">
                          <div className="flex items-center gap-2 text-slate-700">
                            <Calendar className="w-4 h-4 text-blue-600 shrink-0" />
                            <span className="text-[11px]">
                              Masa Berlaku Pengerjaan: Sisa <strong>{selectedTicket.days_remaining ?? 7} Hari</strong> (Berlaku s/d {selectedTicket.valid_until ? selectedTicket.valid_until.split(' ')[0] : '1 Minggu'})
                            </span>
                          </div>
                          <span className="text-[10px] font-bold text-blue-700 bg-blue-50 px-2 py-0.5 rounded border border-blue-200 shrink-0">
                            SLA 7 Hari
                          </span>
                        </div>
                      )}
                    </div>
                  )}

                  {/* 4. INFORMASI TIKET (SESUAI REFERENSI QSF) */}
                  <div className="p-0">
                    <div className="bg-slate-100/80 px-4 py-2.5 border-b border-slate-200 flex items-center justify-between">
                      <span className="text-[11px] font-black text-slate-800 uppercase tracking-wider flex items-center gap-1.5">
                        <Tag className="w-3.5 h-3.5 text-[#0F2744]" />
                        Informasi Tiket
                      </span>
                    </div>

                    <div className="divide-y divide-slate-100 text-xs">
                      {/* Row 1: Identitas Tiket & Asal Tarikan (iCRM, iChat, Omni, Tipe Pelanggan) */}
                      {(() => {
                        const selMeta = getTicketSourceMetadata(selectedTicket);
                        return (
                          <>
                            <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                              <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                                <span className="text-slate-500 font-medium text-[11px]">
                                  {selMeta.bakuType === 'ICHAT'
                                    ? 'Tiket Baku iChat (MyIcon+)'
                                    : selMeta.bakuType === 'OMNI'
                                      ? (String(selectedTicket.channel || '').toUpperCase().includes('SOCMED') ? 'Tiket Baku Omni (Socmed)' : 'Tiket Baku Omni (Digilive)')
                                      : 'Tiket Baku iCRM'}
                                </span>
                                <div className="flex items-center gap-1.5">
                                  <span className={`font-mono font-black text-xs border px-2 py-0.5 rounded shadow-2xs ${
                                    selMeta.bakuType === 'ICHAT'
                                      ? 'bg-emerald-50 text-emerald-900 border-emerald-300'
                                      : selMeta.bakuType === 'OMNI'
                                        ? 'bg-purple-50 text-purple-900 border-purple-300'
                                        : 'bg-blue-50 text-blue-900 border-blue-300'
                                  }`}>
                                    #{selMeta.bakuId || selectedTicket.ticket_id}
                                  </span>
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(selMeta.bakuId || selectedTicket.ticket_id, `tbl-baku-${selectedTicket.id}`)}
                                    className="p-1 rounded hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                                    title="Salin Tiket Baku"
                                  >
                                    {copiedId === `tbl-baku-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                  </button>
                                </div>
                              </div>

                              <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                                <span className="text-slate-500 font-medium text-[11px]">
                                  {selMeta.bakuType === 'ICHAT' || selMeta.bakuType === 'OMNI' || selMeta.isDigilive || String(selectedTicket.channel || '').toUpperCase().includes('SOCMED') || String(selectedTicket.channel || '').toUpperCase().includes('DIGILIVE') || selMeta.icrmId
                                    ? 'Ref Tiket iCRM'
                                    : 'Kanal Layanan'}
                                </span>
                                <div className="flex items-center gap-1.5">
                                  {selMeta.bakuType === 'ICHAT' || selMeta.bakuType === 'OMNI' || selMeta.isDigilive || String(selectedTicket.channel || '').toUpperCase().includes('SOCMED') || String(selectedTicket.channel || '').toUpperCase().includes('DIGILIVE') || selMeta.icrmId ? (
                                    selMeta.icrmId && selMeta.icrmId !== (selMeta.bakuId || selectedTicket.ticket_id) ? (
                                      <>
                                        <span className="font-mono font-bold text-xs text-blue-900 bg-blue-50 border border-blue-200 px-2 py-0.5 rounded shadow-2xs">
                                          #{selMeta.icrmId}
                                        </span>
                                        <button
                                          type="button"
                                          onClick={() => copyToClipboard(selMeta.icrmId, `tbl-icrm-ref-${selectedTicket.id}`)}
                                          className="p-1 rounded hover:bg-blue-100 text-blue-600 hover:text-blue-900 transition cursor-pointer"
                                          title="Salin Ref Tiket iCRM"
                                        >
                                          {copiedId === `tbl-icrm-ref-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                        </button>
                                      </>
                                    ) : (
                                      <span className="text-slate-400 italic font-mono text-[11px]">-</span>
                                    )
                                  ) : (
                                    <span className="font-bold text-xs text-slate-800 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded">
                                      {selectedTicket.channel || 'Inbound'}
                                    </span>
                                  )}
                                </div>
                              </div>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100 border-t border-slate-100">
                              <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                                <span className="text-slate-500 font-medium text-[11px]">Kategori & Saluran</span>
                                <div className="flex items-center gap-1.5">
                                  <span className="font-bold text-xs text-slate-800 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded">
                                    {selectedTicket.category_name || 'GANGGUAN'}
                                  </span>
                                  <span className="font-medium text-[11px] text-slate-500">
                                    ({selectedTicket.channel || 'Digilive'})
                                  </span>
                                </div>
                              </div>

                              <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                                <span className="text-slate-500 font-medium text-[11px]">Tipe Pelanggan & IDPEL</span>
                                <div className="flex items-center gap-1.5">
                                  {selMeta.isPelanggan ? (
                                    <div className="flex items-center gap-1.5">
                                      <span className="font-bold text-xs text-emerald-800 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded">
                                        👤 Pelanggan
                                      </span>
                                      {selMeta.idpel && (
                                        <span className="font-mono font-bold text-xs text-slate-800 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded">
                                          IDPEL: {selMeta.idpel}
                                        </span>
                                      )}
                                    </div>
                                  ) : (
                                    <span className="font-bold text-xs text-slate-700 bg-slate-100 border border-slate-200 px-2 py-0.5 rounded">
                                      👥 Non-Pelanggan
                                    </span>
                                  )}
                                </div>
                              </div>
                            </div>
                          </>
                        );
                      })()}

                      {/* Row 2: Tanggal Transaksi / Interaksi & Durasi */}
                      {(() => {
                        const selMeta = getTicketSourceMetadata(selectedTicket);
                        const isIchatTicket = selMeta.bakuType === 'ICHAT' || selMeta.source === 'ICHAT';
                        const isOmniTicket = selMeta.bakuType === 'OMNI' || selMeta.source === 'OMNI';
                        const rowDateLabel = isIchatTicket
                          ? 'Tanggal Selesai Transaksi (iChat MyIcon+)'
                          : isOmniTicket
                            ? 'Tanggal Interaksi (Omni)'
                            : 'Tanggal Transaksi (iCRM)';
                        const copyDateTitle = isIchatTicket
                          ? 'Salin Tanggal Selesai Transaksi (iChat)'
                          : isOmniTicket
                            ? 'Salin Tanggal Omni'
                            : 'Salin Tanggal Transaksi';

                        return (
                          <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                            <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                              <span className="text-slate-500 font-medium text-[11px]">
                                {rowDateLabel}
                              </span>
                              <div className="flex items-center gap-1.5">
                                <span className="font-mono font-bold text-slate-800 bg-slate-100 px-2 py-0.5 rounded border border-slate-200">
                                  {formatDateTime(selectedTicket.transaction_at)}
                                </span>
                                {selectedTicket.transaction_at && (
                                  <button
                                    type="button"
                                    onClick={() => copyToClipboard(formatDateTime(selectedTicket.transaction_at), `tbl-date-${selectedTicket.id}`)}
                                    className="p-1 rounded hover:bg-slate-200 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                                    title={copyDateTitle}
                                  >
                                    {copiedId === `tbl-date-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                                  </button>
                                )}
                              </div>
                            </div>

                            <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                              <span className="text-slate-500 font-medium text-[11px]">Durasi Interaksi / Transaksi</span>
                              <span className="font-mono font-bold text-slate-800 bg-slate-100 px-2 py-0.5 rounded border border-slate-200">
                                {formatDuration(selectedTicket.transaction_duration_seconds)}
                              </span>
                            </div>
                          </div>
                        );
                      })()}

                      {/* Row 3: Agent & Kategori */}
                      <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">Agent (CSO)</span>
                          <div className="flex items-center gap-1.5">
                            <div className="text-right">
                              <span className="font-bold text-slate-900 block">{formatAgentName(selectedTicket.agent_name)}</span>
                              <span className="text-[10px] text-slate-400 font-mono">NIK: {selectedTicket.agent_nik || '-'}</span>
                            </div>
                            <button
                              type="button"
                              onClick={() => copyToClipboard(formatAgentName(selectedTicket.agent_name), `tbl-agent-${selectedTicket.id}`)}
                              className="p-1 rounded hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                              title="Salin Nama Agent"
                            >
                              {copiedId === `tbl-agent-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                            </button>
                          </div>
                        </div>

                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">Kategori & Sub Kategori</span>
                          <div className="text-right space-y-0.5">
                            <span className={`font-bold px-2 py-0.5 rounded text-[10.5px] border inline-block ${selectedTicket.category_name === 'GANGGUAN'
                              ? 'bg-rose-50 text-rose-800 border-rose-200'
                              : selectedTicket.category_name === 'KELUHAN'
                                ? 'bg-amber-50 text-amber-900 border-amber-200'
                                : 'bg-blue-50 text-blue-900 border-blue-200'
                              }`}>
                              {selectedTicket.category_name || 'GANGGUAN'}
                            </span>
                            {selectedTicket.sub_category_name && (
                              <span className="text-[10.5px] text-slate-600 font-medium block">
                                {selectedTicket.sub_category_name}
                              </span>
                            )}
                          </div>
                        </div>
                      </div>

                      {/* Row 4: Nama PLG & No Telp PLG */}
                      <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">Nama Pelanggan</span>
                          <span className="font-bold text-slate-900 truncate max-w-[200px] text-right">{selectedTicket.customer_name || '-'}</span>
                        </div>

                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">No Telp Pelanggan</span>
                          <div className="flex items-center gap-1.5">
                            <span className="font-mono font-bold text-slate-800">{selectedTicket.customer_phone || '-'}</span>
                            {selectedTicket.customer_phone && selectedTicket.customer_phone !== '-' && (
                              <button
                                type="button"
                                onClick={() => copyToClipboard(selectedTicket.customer_phone, `tbl-phone-${selectedTicket.id}`)}
                                className="p-1 rounded hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition cursor-pointer"
                                title="Salin Nomor Telepon"
                              >
                                {copiedId === `tbl-phone-${selectedTicket.id}` ? <Check className="w-3.5 h-3.5 text-emerald-600" /> : <Copy className="w-3.5 h-3.5" />}
                              </button>
                            )}
                          </div>
                        </div>
                      </div>

                      {/* Row 5: Saluran Pelayanan & User QA */}
                      <div className="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-slate-100">
                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">Saluran (Channel) & IDCA</span>
                          <div className="flex items-center gap-1.5">
                            <span className="px-2 py-0.5 rounded text-[10px] font-bold bg-[#0F2744]/10 text-[#0F2744] border border-[#0F2744]/20 uppercase">
                              {selectedTicket.channel || 'Inbound'}
                            </span>
                            {String(selectedTicket.channel || '').toUpperCase().includes('OUTB') && (
                              <span className="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-300">
                                {normalizeChannelKey(selectedTicket.channel, selectedTicket.service_code || selectedTicket.service_name || selectedTicket.service?.name) === 'EMAIL_OUTBOUND' ? 'Email Outbound' : 'Outbound Call'}
                              </span>
                            )}
                            {selectedTicket.idca && (
                              <button
                                type="button"
                                onClick={() => copyToClipboard(selectedTicket.idca, `tbl-idca-${selectedTicket.id}`)}
                                className="font-mono text-[10px] text-slate-500 hover:text-slate-800 p-0.5 rounded transition cursor-pointer"
                                title="Salin IDCA"
                              >
                                {selectedTicket.idca}
                              </button>
                            )}
                          </div>
                        </div>

                        <div className="p-3 sm:px-4 flex items-center justify-between bg-white hover:bg-slate-50/50">
                          <span className="text-slate-500 font-medium text-[11px]">User QA Evaluator</span>
                          <span className="font-bold text-purple-950 bg-purple-50 px-2 py-0.5 rounded border border-purple-200">
                            {shouldHideQaIdentity ? 'QA Evaluator (Terproteksi)' : (selectedTicket.evaluator_name || currentEvaluatorName)}
                          </span>
                        </div>
                      </div>

                      {/* Row 6: Keterangan / Laporan Tiket */}
                      {(selectedTicket.summary || selectedTicket.notes) && (
                        <div className="p-3 sm:px-4 bg-slate-50/60 flex flex-col sm:flex-row sm:items-start justify-between gap-2">
                          <span className="text-slate-500 font-medium text-[11px] shrink-0">Keterangan / Laporan Tiket</span>
                          <p className="text-xs text-slate-800 font-medium sm:text-right leading-relaxed break-words max-w-2xl">
                            {selectedTicket.summary && selectedTicket.notes && !String(selectedTicket.notes).includes(selectedTicket.summary)
                              ? `${selectedTicket.summary} • ${selectedTicket.notes}`
                              : (selectedTicket.notes || selectedTicket.summary)}
                          </p>
                        </div>
                      )}
                    </div>
                  </div>

                  {/* 5. BAD RATING ASSESSMENT SECTION (Revision Item 8 & 9) */}
                  <div className={`p-4 border-b ${isBadRating ? 'bg-rose-50/60 border-rose-200' : 'bg-slate-50/40 border-slate-200'} transition`}>
                    <div className="flex items-center justify-between gap-3">
                      <div className="flex items-center gap-2.5">
                        <div className={`w-8 h-8 rounded-xl flex items-center justify-center flex-shrink-0 ${isBadRating ? 'bg-rose-100 text-rose-700 border border-rose-300' : 'bg-slate-100 text-slate-400'}`}>
                          <Star className={`w-4 h-4 ${isBadRating ? 'fill-current animate-bounce' : ''}`} />
                        </div>
                        <div>
                          <span className="text-xs font-black text-slate-900 block">
                            Evaluasi Bad Rating / Low CSAT (Bintang 1-2)
                          </span>
                          <span className="text-[11px] text-slate-500">
                            Tandai bila interaksi memiliki tingkat kepuasan buruk atau keluhan tajam
                          </span>
                        </div>
                      </div>

                      <label className="relative inline-flex items-center cursor-pointer">
                        <input
                          type="checkbox"
                          checked={isBadRating}
                          onChange={(e) => setIsBadRating(e.target.checked)}
                          className="sr-only peer"
                        />
                        <div className="w-11 h-6 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-rose-600"></div>
                      </label>
                    </div>

                    {isBadRating && (
                      <div className="mt-3.5 pt-3 border-t border-rose-200/80 grid grid-cols-1 sm:grid-cols-12 gap-3 text-xs animate-in fade-in">
                        <div className="sm:col-span-4 space-y-1">
                          <label className="block text-[11px] font-bold text-rose-950">
                            Rating Bintang (CSAT):
                          </label>
                          <div className="flex items-center gap-1 p-1.5 bg-white rounded-xl border border-rose-200 shadow-2xs">
                            {[1, 2, 3, 4, 5].map((star) => (
                              <button
                                key={star}
                                type="button"
                                onClick={() => setCsatRating(star)}
                                className={`p-1 rounded-lg transition cursor-pointer ${csatRating >= star ? 'text-amber-500 fill-amber-500' : 'text-slate-200'
                                  }`}
                              >
                                <Star className={`w-3.5 h-3.5 ${csatRating >= star ? 'fill-current' : ''}`} />
                              </button>
                            ))}
                            <span className="font-mono font-black text-xs text-rose-900 ml-1">
                              {csatRating} ★
                            </span>
                          </div>
                        </div>

                        <div className="sm:col-span-8 space-y-1.5">
                          <div className="flex items-center justify-between">
                            <label className="block text-[11px] font-bold text-rose-950">
                              Alasan / Keluhan Bad Rating:
                            </label>
                            {selectedTicket?.bad_rating_reason && (
                              <span className="text-[10px] text-rose-800 font-bold bg-rose-100/90 border border-rose-300/80 px-1.5 py-0.5 rounded">
                                Impor CSAT
                              </span>
                            )}
                          </div>
                          <textarea
                            rows={2}
                            value={badRatingReason}
                            onChange={(e) => setBadRatingReason(e.target.value)}
                            placeholder="Tuliskan temuan atau keluhan pelanggan penyebab bad rating..."
                            className="w-full p-2 bg-white border border-rose-200 rounded-xl text-xs text-slate-900 focus:ring-1 focus:ring-rose-500 focus:outline-none font-medium leading-relaxed resize-none"
                          />
                          <div className="flex items-center gap-1 flex-wrap">
                            <span className="text-[10px] text-slate-400 font-semibold">Pilihan Cepat:</span>
                            {[
                              'Pelayanan Kurang Ramah / Empati',
                              'Solusi Tidak Tepat / Salah',
                              'Waktu Penanganan Lama / Idle',
                              'Komplain Berulang / Gangguan',
                              'Sikap CSO Kurang Proaktif'
                            ].map((preset) => (
                              <button
                                key={preset}
                                type="button"
                                onClick={() => setBadRatingReason(preset)}
                                className="text-[9.5px] px-1.5 py-0.5 rounded-md bg-white hover:bg-rose-100 text-rose-800 border border-rose-200 transition cursor-pointer"
                              >
                                {preset}
                              </button>
                            ))}
                          </div>
                        </div>
                      </div>
                    )}
                  </div>

                </div>
              )}
            </div>
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* 4. MODALS (SKIP & REASSIGN)                                              */}
      {/* ========================================================================= */}

      {/* MODAL SKIP TICKET */}
      {showSkipModal && selectedTicket && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
          <div className="corp-card w-full max-w-md p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95">
            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
              <h3 className="text-sm font-black text-slate-900">
                Lewati Penilaian Tiket #{selectedTicket.ticket_id}
              </h3>
              <button
                type="button"
                onClick={() => setShowSkipModal(false)}
                className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="space-y-3">
              <p className="text-xs text-slate-600">
                Pilih alasan mengapa tiket ini tidak dapat dilakukan penilaian sampling:
              </p>

              <CustomSelect
                value={skipReason}
                onChange={(e) => setSkipReason(e.target.value)}
                options={[
                  { value: 'Recording Kosong / Silent Call', label: 'Recording Kosong / Silent Call' },
                  { value: 'Salah Routing Kanal / Unit', label: 'Salah Routing Kanal / Unit' },
                  { value: 'Kendala Audio / Rekaman Terputus', label: 'Kendala Audio / Rekaman Terputus' },
                  { value: 'Data Tiket Tidak Lengkap di CRM', label: 'Data Tiket Tidak Lengkap di CRM' },
                  { value: 'Lainnya', label: 'Alasan Lainnya (Input Manual)' }
                ]}
                className="w-full"
                buttonClassName="bg-white border-slate-300 py-2 text-xs"
              />

              {skipReason === 'Lainnya' && (
                <input
                  type="text"
                  value={customSkipReason}
                  onChange={(e) => setCustomSkipReason(e.target.value)}
                  placeholder="Ketik alasan spesifik..."
                  className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs"
                />
              )}
            </div>

            <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
              <button
                type="button"
                onClick={() => setShowSkipModal(false)}
                className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={handleSkipTicket}
                disabled={submitting}
                className="px-4 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs transition cursor-pointer active:scale-95"
              >
                {submitting ? 'Memproses...' : 'Konfirmasi Lewati'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}

      {/* MODAL REASSIGN TICKET (SUPERVISOR ONLY) */}
      {showReassignModal && reassignTicketTarget && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
          <div className="corp-card w-full max-w-md p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95">
            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
              <div className="flex items-center gap-2">
                <ArrowRightLeft className="w-4 h-4 text-purple-600" />
                <h3 className="text-sm font-black text-slate-900">
                  Pindahkan Tiket #{reassignTicketTarget.ticket_id}
                </h3>
              </div>
              <button
                type="button"
                onClick={() => setShowReassignModal(false)}
                className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="space-y-3 text-xs">
              <div className="p-3 bg-purple-50/60 border border-purple-200 rounded-xl space-y-1">
                <div className="text-slate-600">
                  CSO: <strong className="text-slate-900">{formatAgentName(reassignTicketTarget.agent_name)}</strong> ({reassignTicketTarget.agent_nik})
                </div>
                <div className="text-slate-600">
                  Evaluator Asal: <strong className="text-purple-900">{reassignTicketTarget.evaluator_name || selectedQaEvaluator}</strong>
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-800 mb-1">
                  Pindahkan ke QA Evaluator Tujuan:
                </label>
                <CustomSelect
                  value={reassignForm.to_evaluator}
                  onChange={(e) => setReassignForm(prev => ({ ...prev, to_evaluator: e.target.value }))}
                  options={
                    (monitoringData.evaluators || [])
                      .filter(q => q.evaluator_name !== (reassignTicketTarget?.evaluator_name || selectedQaEvaluator))
                      .map(q => ({
                        value: q.evaluator_name,
                        label: `${q.evaluator_name} (${q.completed_count}/${q.target_quota} Selesai)`
                      }))
                  }
                  className="w-full"
                  buttonClassName="bg-white border-slate-300 py-2 text-xs"
                />
              </div>

              <div>
                <label className="block font-bold text-slate-800 mb-1">
                  Alasan Reassign / Catatan Audit:
                </label>
                <textarea
                  value={reassignForm.reason}
                  onChange={(e) => setReassignForm(prev => ({ ...prev, reason: e.target.value }))}
                  placeholder="Ketik alasan pemindahan penugasan sampling..."
                  rows={2}
                  className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs"
                />
              </div>
            </div>

            <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
              <button
                type="button"
                onClick={() => setShowReassignModal(false)}
                className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={handleConfirmReassign}
                disabled={reassigning || !reassignForm.to_evaluator}
                className="px-4 py-1.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs"
              >
                {reassigning ? 'Memindahkan...' : 'Konfirmasi Pindahkan'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}

      {/* MODAL AJUKAN TAMBAHAN KUOTA (RULE 1 & RULE 3) */}
      {showQuotaRequestModal && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
          <div className="corp-card w-full max-w-md p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95 bg-white shadow-xl">
            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
              <div className="flex items-center gap-2">
                <div className="w-8 h-8 rounded-lg bg-amber-100 text-amber-900 flex items-center justify-center">
                  <Sparkles className="w-4 h-4 text-amber-600" />
                </div>
                <div>
                  <h3 className="text-sm font-black text-slate-900">
                    Minta Tambahan Kuota Sampling
                  </h3>
                  <p className="text-[11px] text-slate-500">
                    Evaluator: <strong className="text-slate-800">{(isSupervisor && selectedQaEvaluator !== 'all') ? selectedQaEvaluator : currentEvaluatorName}</strong>
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setShowQuotaRequestModal(false)}
                className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <form onSubmit={handleRequestQuotaSubmit} className="space-y-3.5 text-xs">
              <div className="p-3 bg-amber-50 border border-amber-200 rounded-xl space-y-1">
                <div className="text-[11px] font-bold text-amber-950 flex items-center gap-1.5">
                  <Sparkles className="w-3.5 h-3.5 text-amber-600 flex-shrink-0" />
                  <span>Ketentuan Tambahan Kuota:</span>
                </div>
                <p className="text-[10px] text-amber-900 leading-relaxed">
                  Permintaan kuota tambahan yang disetujui Supervisor memiliki <strong>masa berlaku 1 hari (24 Jam)</strong>. Setelah batas waktu tersebut, tiket tambahan yang belum dinilai akan otomatis kedaluwarsa.
                </p>
              </div>

              <div>
                <label className="block font-bold text-slate-800 mb-1">
                  Jumlah Tambahan Tiket:
                </label>
                <div className="grid grid-cols-4 gap-2 mb-2">
                  {[5, 10, 15, 20].map((num) => (
                    <button
                      key={num}
                      type="button"
                      onClick={() => setQuotaRequestCount(num)}
                      className={`py-1.5 rounded-lg font-mono font-bold text-xs border transition cursor-pointer ${quotaRequestCount === num
                        ? 'bg-[#0F2744] text-white border-[#0F2744]'
                        : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                        }`}
                    >
                      +{num} Tiket
                    </button>
                  ))}
                </div>
                <input
                  type="number"
                  min="1"
                  max="50"
                  value={quotaRequestCount}
                  onChange={(e) => setQuotaRequestCount(e.target.value)}
                  className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold"
                  placeholder="Atau ketik jumlah tiket..."
                  required
                />
              </div>

              <div>
                <label className="block font-bold text-slate-800 mb-1">
                  Alasan Permintaan:
                </label>
                <textarea
                  value={quotaRequestReason}
                  onChange={(e) => setQuotaRequestReason(e.target.value)}
                  placeholder="Ketik alasan mengajukan tambahan tiket sampling..."
                  rows={3}
                  className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs"
                  required
                />
              </div>

              <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                <button
                  type="button"
                  onClick={() => setShowQuotaRequestModal(false)}
                  className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={submittingQuotaRequest}
                  className="px-4 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5 border border-amber-600"
                >
                  <Sparkles className="w-3.5 h-3.5" />
                  <span>{submittingQuotaRequest ? 'Mengirim...' : 'Kirim Permintaan ke SPV'}</span>
                </button>
              </div>
            </form>
          </div>
        </div>,
        document.body
      )}

      {/* MODAL TANDAI ABANDONED (RULE 2) */}
      {showAbandonModal && selectedTicket && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
          <div className="corp-card w-full max-w-md p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95 bg-white shadow-xl">
            <div className="flex items-center justify-between border-b border-slate-200 pb-3">
              <div className="flex items-center gap-2">
                <div className="w-8 h-8 rounded-lg bg-rose-100 text-rose-900 flex items-center justify-center">
                  <AlertOctagon className="w-4 h-4 text-rose-600" />
                </div>
                <div>
                  <h3 className="text-sm font-black text-slate-900">
                    Tandai Tiket #{selectedTicket.ticket_id} Abandoned
                  </h3>
                  <p className="text-[11px] text-slate-500">
                    Agent: <strong className="text-slate-800">{formatAgentName(selectedTicket.agent_name)}</strong> ({selectedTicket.agent_nik})
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setShowAbandonModal(false)}
                className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="space-y-3.5 text-xs">
              <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl space-y-1">
                <div className="text-[11px] font-bold text-rose-950 flex items-center gap-1.5">
                  <AlertOctagon className="w-3.5 h-3.5 text-rose-600 flex-shrink-0" />
                  <span>Penyimpanan Riwayat Sebulan:</span>
                </div>
                <p className="text-[10px] text-rose-900 leading-relaxed">
                  Tiket yang ditandai Abandoned akan tersimpan permanen dalam database riwayat sampling bulanan dan dapat diaudit sewaktu-waktu oleh Supervisor.
                </p>
              </div>

              <div>
                <label className="block font-bold text-slate-800 mb-1">
                  Pilih Alasan Abandoned:
                </label>
                <CustomSelect
                  value={abandonReason}
                  onChange={(e) => setAbandonReason(e.target.value)}
                  options={[
                    { value: 'Sesi Terputus / Abandoned oleh Pelanggan', label: 'Sesi Terputus / Abandoned oleh Pelanggan' },
                    { value: 'Panggilan Masuk Terputus Sebelum Respon CSO', label: 'Panggilan Masuk Terputus Sebelum Respon CSO' },
                    { value: 'Customer Menutup Chat Sebelum Pengecekan Selesai', label: 'Customer Menutup Chat Sebelum Pengecekan Selesai' },
                    { value: 'Sesi Tidak Aktif / Idle Timeout', label: 'Sesi Tidak Aktif / Idle Timeout' },
                    { value: 'Lainnya', label: 'Alasan Lainnya (Input Manual)' }
                  ]}
                  className="w-full"
                  buttonClassName="bg-white border-slate-300 py-2 text-xs font-bold"
                />
              </div>

              {abandonReason === 'Lainnya' && (
                <div>
                  <label className="block font-bold text-slate-800 mb-1">
                    Alasan Keterangan Spesifik:
                  </label>
                  <input
                    type="text"
                    value={customAbandonReason}
                    onChange={(e) => setCustomAbandonReason(e.target.value)}
                    placeholder="Ketik keterangan detail abandoned..."
                    className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs"
                    required
                  />
                </div>
              )}
            </div>

            <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
              <button
                type="button"
                onClick={() => setShowAbandonModal(false)}
                className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={handleAbandonTicket}
                disabled={submittingAbandon}
                className="px-4 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5"
              >
                <AlertOctagon className="w-3.5 h-3.5" />
                <span>{submittingAbandon ? 'Menyimpan...' : 'Simpan Status Abandoned'}</span>
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </div>
  );
};

export default QASamplingWorksheet;
