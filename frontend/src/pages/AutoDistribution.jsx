import React, { useState, useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { isValidIcrm } from '../utils/ticketValidation';
import {
  Zap,
  Filter,
  Calendar,
  CheckCircle2,
  TrendingUp,
  Target,
  BarChart2,
  Users,
  RefreshCw,
  FolderOpen,
  AlignLeft,
  ArrowRight,
  Inbox,
  Layers,
  Play,
  Check,
  CheckCheck,
  XCircle,
  ArrowRightLeft,
  Search,
  AlertCircle,
  AlertTriangle,
  Info,
  ShieldCheck,
  ShieldAlert,
  Database,
  FileSpreadsheet,
  Clock,
  Sliders,
  ChevronRight,
  Sparkles,
  ExternalLink,
  History,
  X,
  PhoneCall,
  Mail,
  MessageSquare,
  Building2,
  Edit3,
  Upload,
  Download,
  Copy,
  FileUp,
  FileCheck2,
  Radio,
  SlidersHorizontal,
  Trash2,
  RotateCcw,
  ChevronDown,
  ChevronUp,
  ChevronLeft,
  ChevronsLeft,
  ChevronsRight,
  UserCheck,
  UserX,
  CalendarDays,
  ToggleLeft,
  ToggleRight,
  Sun,
  Moon,
  Star,
  Save,
  Link2,
  GitCompare,
  FileText,
  Activity,
  Ban,
  Globe,
  Tag,
  PhoneOutgoing,
  Headphones,
  Share2,
  Lock
} from 'lucide-react';
import * as XLSX from 'xlsx';
import { useSearchParams } from 'react-router-dom';
import { api } from '../services/api';
import { useAuth } from '../context/AuthContext';
import { useDialog } from '../context/DialogContext';
import { CustomSelect } from '../components/common/CustomSelect';
import { SupervisorImportReminder } from '../components/common/SupervisorImportReminder';
import { useEscapeKey } from '../hooks/useEscapeKey';

export const AutoDistribution = () => {
  const { user } = useAuth();
  const [searchParams] = useSearchParams();
  const { showConfirm, showAlert, showToast } = useDialog();
  const role = user?.role || 'supervisor';
  const isSupervisor = role === 'supervisor' || role === 'admin' || role === 'superadmin';
  const isQA = role === 'quality_assurance' || role === 'qa';
  const isTL = role === 'team_leader' || role === 'tl';

  // Navigation & Sub-Tabs State
  const now = new Date();
  const currentRunningPeriod = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;

  const [activeTab, setActiveTab] = useState('qa_bucket'); // 'qa_bucket' | 'target_breakdown' | 'reassign_logs'
  const [selectedMonth, setSelectedMonth] = useState(currentRunningPeriod);
  const [copiedId, setCopiedId] = useState(null);

  // Tab 1: QA Bucket & Auto Distribution State
  const [bucketData, setBucketData] = useState(null);
  const [loadingBucket, setLoadingBucket] = useState(false);
  const [selectedBucketQa, setSelectedBucketQa] = useState('all');
  const [bucketStatusFilter, setBucketStatusFilter] = useState('all');
  const [bucketTypeFilter, setBucketTypeFilter] = useState('all');
  const [bucketChannelFilter, setBucketChannelFilter] = useState('all');
  const [bucketCategoryFilter, setBucketCategoryFilter] = useState('all');
  const [bucketSearch, setBucketSearch] = useState('');
  const [bucketPage, setBucketPage] = useState(1);

  // Tab 2: Site Target Breakdown State
  const [siteSummary, setSiteSummary] = useState(null);
  const [loadingSite, setLoadingSite] = useState(false);
  const [csoMatrix, setCsoMatrix] = useState([]);
  const [csoSummary, setCsoSummary] = useState(null);
  const [loadingCso, setLoadingCso] = useState(false);
  const [csoSearch, setCsoSearch] = useState('');
  const [csoQaFilter, setCsoQaFilter] = useState('all');
  const [csoChannelFilter, setCsoChannelFilter] = useState('all');
  const [csoScopeFilter, setCsoScopeFilter] = useState('under_team'); // 'under_team' | 'external' | 'all'
  const [csoHalfFilter, setCsoHalfFilter] = useState('all'); // 'all' | 't1_empty' | 't2_empty' | 't1_full' | 't2_full'
  const [unlockingSlots, setUnlockingSlots] = useState(false);
  const [csoPage, setCsoPage] = useState(1);
  const [csoPerPage, setCsoPerPage] = useState(25);

  // Tab 3: Reassignment Logs State
  const [reassignmentLogs, setReassignmentLogs] = useState([]);
  const [loadingLogs, setLoadingLogs] = useState(false);

  // Tab 4: Audit & Abandoned Tickets (> 7 Hari SLA) State
  const [monitoringData, setMonitoringData] = useState(null);
  const [loadingMonitoring, setLoadingMonitoring] = useState(false);
  const [abandonedSearch, setAbandonedSearch] = useState('');
  const [abandonedQaFilter, setAbandonedQaFilter] = useState('all');
  const [abandonedChannelFilter, setAbandonedChannelFilter] = useState('all');
  const [simulatingAbandon, setSimulatingAbandon] = useState(false);
  const [reopeningId, setReopeningId] = useState(null);

  // Modals & Action State
  const [actionModal, setActionModal] = useState(null); // { type: 'complete' | 'skip' | 'reassign' | 'import', ticket: obj }
  const [completeForm, setCompleteForm] = useState({ score_ca: 85, fcr: 'YA', notes: '' });
  const [skipReason, setSkipReason] = useState('Recording Kosong / Silent Call');
  const [customSkipReason, setCustomSkipReason] = useState('');
  const [reassignForm, setReassignForm] = useState({ to_evaluator: '', reason: '', reassigned_by: 'Supervisor QA' });
  const [submittingAction, setSubmittingAction] = useState(false);

  // Import & Dual-Matching State in Modul 7
  const [importModalOpen, setImportModalOpen] = useState(false);

  // Slot 1: Tarikan iCRM Retail (Khusus Sampling Non-Digilive: Inbound, Email, Outbound Call)
  const [icrmFile, setIcrmFile] = useState(null);
  const [icrmFileName, setIcrmFileName] = useState('');
  const [icrmFileSizeText, setIcrmFileSizeText] = useState('');
  const [icrmRows, setIcrmRows] = useState([]);

  // Slot 2: Tarikan iChat (Khusus Sampling Digilive All: I-Chat, Layanan DM, Comment Instagram, Google Play)
  const [ichatFile, setIchatFile] = useState(null);
  const [ichatFileName, setIchatFileName] = useState('');
  const [ichatFileSizeText, setIchatFileSizeText] = useState('');
  const [ichatRows, setIchatRows] = useState([]);

  // SPV Bad Rating Monitor Modal State (Google Spreadsheet Scraper & Pool Validation)
  const [spvBadRatingModalOpen, setSpvBadRatingModalOpen] = useState(false);
  const [spvBadRatingLoading, setSpvBadRatingLoading] = useState(false);
  const [spvBadRatingSearch, setSpvBadRatingSearch] = useState('');
  const [brSheetConfigured, setBrSheetConfigured] = useState(false);
  const [brSheetShowConfig, setBrSheetShowConfig] = useState(false);
  const [brSheetUrlInput, setBrSheetUrlInput] = useState('');
  const [brSheetAuthMode, setBrSheetAuthMode] = useState('public_link');
  const [brSheetApiKey, setBrSheetApiKey] = useState('');
  const [brSheetSaJson, setBrSheetSaJson] = useState('');
  const [brSheetHasApiKey, setBrSheetHasApiKey] = useState(false);
  const [brSheetHasSaJson, setBrSheetHasSaJson] = useState(false);
  const [brSheetWorkbookTitle, setBrSheetWorkbookTitle] = useState('');
  const [brSheetTabs, setBrSheetTabs] = useState([]);
  const [brSheetSelectedSlugs, setBrSheetSelectedSlugs] = useState([]);
  const [brSheetYesterdayDate, setBrSheetYesterdayDate] = useState('');
  const [brSheetLastSyncedAt, setBrSheetLastSyncedAt] = useState(null);
  const [brSheetScrapedRows, setBrSheetScrapedRows] = useState([]);
  const [brSheetSummary, setBrSheetSummary] = useState(null);
  const [brSheetLastPoolSync, setBrSheetLastPoolSync] = useState(null);
  const [brSheetDetecting, setBrSheetDetecting] = useState(false);
  const [brSheetSaving, setBrSheetSaving] = useState(false);
  const [brSheetSyncingPool, setBrSheetSyncingPool] = useState(false);
  const [brSheetError, setBrSheetError] = useState('');
  const [realMonitEliminationKeys, setRealMonitEliminationKeys] = useState(null);
  const [dbBadRatingEliminationKeys, setDbBadRatingEliminationKeys] = useState(null);

  // Dual-Source Matching Result & Stats (iCRM Non-Digilive + iChat Digilive All + Eliminasi Bad Rating & Real Monit)
  const [matchingResult, setMatchingResult] = useState({
    matched: [],
    sopBalanced: [],
    unmatchedSmg: [],
    nonSmgRows: [],
    nonSmgCount: 0,
    noResponseRows: [],
    noResponseCount: 0,
    eliminatedBadRating: [],
    eliminatedBadRatingCount: 0,
    eliminatedRealMonit: [],
    eliminatedRealMonitCount: 0,
    eliminatedAlarm: [],
    eliminatedAlarmCount: 0,
    eliminatedSameDayOrFuture: [],
    eliminatedSameDayOrFutureCount: 0,
    totalIcrm: 0,
    totalIchat: 0,
    totalIchatSmg: 0,
    totalBadRatingIchat: 0,
    ichatPelangganCount: 0,
    ichatSubServiceCounts: { 'I-Chat': 0, 'Layanan DM': 0, 'Comment Instagram': 0, 'Google Play': 0 },
    otherChannelsCount: 0,
  });
  const [previewFilterTab, setPreviewFilterTab] = useState('sop_balanced'); // 'sop_balanced' | 'eliminated_bad_rating' | 'eliminated_real_monit' | 'eliminated_alarm' | 'eliminated_date' | 'matched' | 'unmatched' | 'non_smg' | 'no_response'
  const [previewSearchTerm, setPreviewSearchTerm] = useState('');
  const [previewBakuFilter, setPreviewBakuFilter] = useState('ALL'); // 'ALL' | 'ICHAT' | 'ICRM'
  const [previewConfidenceFilter, setPreviewConfidenceFilter] = useState('ALL'); // 'ALL' | 'EXACT_ID' | 'WEAK' | 'CONFLICT'
  const [highlightIchat, setHighlightIchat] = useState(true);
  const [previewRowLimit, setPreviewRowLimit] = useState(100);
  const [injectSelection, setInjectSelection] = useState('sop_digilive_balanced'); // 'sop_digilive_balanced' | 'matched_only' | 'all_smg'
  const [showAdvancedInjectSettings, setShowAdvancedInjectSettings] = useState(false); // Sembunyikan opsi lanjutan secara default agar UI bersih & tidak pusing

  const [importFile, setImportFile] = useState(null);
  const [importFileName, setImportFileName] = useState('');
  const [importFileSizeText, setImportFileSizeText] = useState('');
  const [selectedChannel, setSelectedChannel] = useState('Auto');
  const [detectedChannel, setDetectedChannel] = useState('');
  const [importMode, setImportMode] = useState('upsert');
  const [parsedRows, setParsedRows] = useState([]);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [previewResult, setPreviewResult] = useState(null);
  const [isDragging, setIsDragging] = useState(false);
  const [isDraggingIcrm, setIsDraggingIcrm] = useState(false);
  const [isDraggingIchat, setIsDraggingIchat] = useState(false);
  const [importing, setImporting] = useState(false);
  const [importProgress, setImportProgress] = useState(null);
  const [importStatus, setImportStatus] = useState({ type: '', message: '' });
  const [injectLimitMode, setInjectLimitMode] = useState('all'); // 'auto_need' | 'custom' | 'all'
  const [customInjectLimit, setCustomInjectLimit] = useState(0);
  const [bufferReserveCount, setBufferReserveCount] = useState(50);
  const fileInputRef = useRef(null);
  const icrmFileInputRef = useRef(null);
  const ichatFileInputRef = useRef(null);

  // SPV Penguncian CSO Digilive State (Formula 2027 - S.1 Tgl 1-15 & S.2 Tgl 16-Akhir)
  const ICHAT_LOCK_OPTIONS = [
    { value: 'ALL', label: 'Semua iChat (4 Kanal)' },
    { value: 'I-Chat', label: 'I-Chat (MyIconnet)' },
    { value: 'Layanan DM', label: 'Layanan DM (Instagram)' },
    { value: 'Comment Instagram', label: 'Comment Instagram' },
    { value: 'Google Play', label: 'Google Play (Play Store)' },
  ];
  const [digiliveLockRows, setDigiliveLockRows] = useState([]);
  const [digiliveLockSummary, setDigiliveLockSummary] = useState({ total_digilive: 0, summary_s1: {}, summary_s2: {} });
  const [loadingDigiliveLocks, setLoadingDigiliveLocks] = useState(false);
  const [savingDigiliveLockId, setSavingDigiliveLockId] = useState(null);
  const [bulkSavingDigiliveLocks, setBulkSavingDigiliveLocks] = useState(false);
  const [digiliveLockSearch, setDigiliveLockSearch] = useState('');
  const [digiliveLockFilterSub, setDigiliveLockFilterSub] = useState('ALL');
  const [digiliveLockFilterS1, setDigiliveLockFilterS1] = useState('ALL_FILTER');
  const [digiliveLockFilterS2, setDigiliveLockFilterS2] = useState('ALL_FILTER');
  const [bulkLockTargetHalf, setBulkLockTargetHalf] = useState('S1'); // 'S1' | 'S2' | 'BOTH'
  const [bulkLockValue, setBulkLockValue] = useState('ALL');

  // Recall, Delete & Rollback State (Supervisor Only)
  const [selectedTicketIds, setSelectedTicketIds] = useState([]);
  const [recallModalOpen, setRecallModalOpen] = useState(false);
  const [recallActiveTab, setRecallActiveTab] = useState('recall_queue'); // 'recall_queue' | 'import_batches'
  const [recallMode, setRecallMode] = useState('assigned_only'); // 'assigned_only' | 'all_sampling' | 'wipe_imported_data'
  const [recallChannel, setRecallChannel] = useState('all');
  const [recallEvaluator, setRecallEvaluator] = useState('all');
  const [recallReleaseUncompletedLock, setRecallReleaseUncompletedLock] = useState(false);
  const [importBatchesList, setImportBatchesList] = useState([]);
  const [loadingBatches, setLoadingBatches] = useState(false);
  const [recallingQueue, setRecallingQueue] = useState(false);
  const [rollingBackBatchId, setRollingBackBatchId] = useState(null);
  const [deletingTicketId, setDeletingTicketId] = useState(null);

  // Extra Quota & Daily Distribution State (Rule 1, Rule 2, Rule 3)
  const [distributingDaily, setDistributingDaily] = useState(false);
  const [showDailyDistModal, setShowDailyDistModal] = useState(false);
  const ACTIVE_2027_SERVICE_KEYS = ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY', 'INBOUND', 'EMAIL', 'OUTBOND'];

  const getDefaultDailyServiceForDate = () => ({
    'I-CHAT': 7,
    'LAYANAN DM': 2,
    'COMMENT INSTAGRAM': 1,
    'GOOGLE PLAY': 1,
    INBOUND: 3,
    EMAIL: 0,
    OUTBOND: 0,
  });

  const normalizeServiceCompMap = (obj) => {
    const def = getDefaultDailyServiceForDate();
    if (!obj || typeof obj !== 'object') return def;
    const hasNewKeys = ['I-CHAT', 'LAYANAN DM', 'COMMENT INSTAGRAM', 'GOOGLE PLAY'].some((k) => obj[k] !== undefined);
    if (hasNewKeys) {
      return {
        'I-CHAT': Number(obj['I-CHAT'] ?? def['I-CHAT']),
        'LAYANAN DM': Number(obj['LAYANAN DM'] ?? def['LAYANAN DM']),
        'COMMENT INSTAGRAM': Number(obj['COMMENT INSTAGRAM'] ?? def['COMMENT INSTAGRAM']),
        'GOOGLE PLAY': Number(obj['GOOGLE PLAY'] ?? def['GOOGLE PLAY']),
        INBOUND: Number(obj.INBOUND ?? def.INBOUND),
        EMAIL: Number(obj.EMAIL ?? def.EMAIL),
        OUTBOND: Number(obj.OUTBOND ?? (obj.OUTBOUND ?? def.OUTBOND)),
      };
    }
    return {
      'I-CHAT': Number(obj.MYICON ?? (obj['MY ICON'] ?? def['I-CHAT'])),
      'LAYANAN DM': Number(obj['DIGI DM'] ?? (obj.DIGI_DM ?? def['LAYANAN DM'])),
      'COMMENT INSTAGRAM': Number(obj.SOSMED ?? (obj.SOCMED ?? def['COMMENT INSTAGRAM'])),
      'GOOGLE PLAY': Number(obj['GOOGLE PLAY'] ?? def['GOOGLE PLAY']),
      INBOUND: Number(obj.INBOUND ?? def.INBOUND),
      EMAIL: Number(obj.EMAIL ?? def.EMAIL),
      OUTBOND: Number(obj.OUTBOND ?? (obj.OUTBOUND ?? def.OUTBOND)),
    };
  };

  const DEFAULT_DAILY_SERVICE = getDefaultDailyServiceForDate();

  const DEFAULT_DAILY_CATEGORY = {
    INFORMASI: 6,
    GANGGUAN: 2,
    KELUHAN: 6,
    PERMOHONAN: 0,
  };

  const isLegacyDefaultServiceComp = (obj) => {
    if (!obj || typeof obj !== 'object') return false;
    const isLegacy10 = Number(obj.INBOUND) === 2 && Number(obj.EMAIL) === 1 && Number(obj['DIGI DM']) === 2 && Number(obj.SOSMED) === 1 && Number(obj.MYICON) === 2 && Number(obj.OUTBOND) === 1 && Number(obj['BACK OFFICE']) === 1;
    const isLegacy197 = Number(obj.INBOUND) === 3 && Number(obj.EMAIL) === 1 && Number(obj['DIGI DM']) === 0 && Number(obj.SOSMED) === 0 && Number(obj.MYICON) === 7 && Number(obj.OUTBOND) === 0 && Number(obj['BACK OFFICE']) === 0;
    const isAllOnes = Number(obj.INBOUND) === 1 && Number(obj.EMAIL) === 1 && Number(obj['DIGI DM']) === 1 && Number(obj.SOSMED) === 1 && Number(obj.MYICON) === 1 && Number(obj.OUTBOND) === 1 && Number(obj['BACK OFFICE']) === 1;
    const is2026Standard14 = Number(obj.MYICON) === 10 && Number(obj.INBOUND) === 3 && (Number(obj['DIGI DM'] || 0) + Number(obj.SOSMED || 0) <= 1);
    return isLegacy10 || isLegacy197 || isAllOnes || is2026Standard14 || obj['BACK OFFICE'] !== undefined || obj.BACK_OFFICE !== undefined;
  };

  const [dailyComposition, setDailyComposition] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_daily_comp_${selectedMonth}`);
      if (saved) {
        const parsed = JSON.parse(saved);
        if (parsed && typeof parsed === 'object') {
          const schemaVer = localStorage.getItem('digiqa_sampling_schema_v');
          const total = Object.values(parsed).reduce((a, b) => a + (Number(b) || 0), 0);
          if (schemaVer !== '2027_equal_v1' && [3, 10, 11, 15].includes(total)) {
            return DEFAULT_DAILY_CATEGORY;
          }
          return parsed;
        }
      }
    } catch (e) { }
    return DEFAULT_DAILY_CATEGORY;
  });

  const [dailyServiceComposition, setDailyServiceComposition] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_daily_svc_comp_${selectedMonth}`);
      if (saved) {
        const parsed = JSON.parse(saved);
        if (parsed && typeof parsed === 'object') {
          const schemaVer = localStorage.getItem('digiqa_sampling_schema_v');
          if (schemaVer !== '2027_equal_v1' || isLegacyDefaultServiceComp(parsed)) {
            return DEFAULT_DAILY_SERVICE;
          }
          return normalizeServiceCompMap(parsed);
        }
      }
    } catch (e) { }
    return DEFAULT_DAILY_SERVICE;
  });

  useEffect(() => {
    try {
      localStorage.setItem('digiqa_sampling_schema_v', '2027_equal_v1');
    } catch (e) { }
  }, []);

  const [compositionTab, setCompositionTab] = useState('layanan'); // 'layanan' | 'kategori' | 'non_achieve'
  const [compositionSaving, setCompositionSaving] = useState(false);
  const isInitialCompLoad = useRef(true);

  const [subCategoryOptions, setSubCategoryOptions] = useState({ INFORMASI: [], KELUHAN: [], GANGGUAN: [], PERMOHONAN: [] });
  const EMPTY_SUB_CAT_MAP_INIT = { INFORMASI: [], GANGGUAN: [], KELUHAN: [], PERMOHONAN: [] };
  const [selectedSubCategories, setSelectedSubCategories] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_selected_subs_${selectedMonth}`);
      if (saved) {
        const parsed = JSON.parse(saved);
        if (parsed && typeof parsed === 'object') {
          return { ...EMPTY_SUB_CAT_MAP_INIT, ...parsed };
        }
      }
    } catch (e) { }
    return EMPTY_SUB_CAT_MAP_INIT;
  });
  const [strictSubCategory, setStrictSubCategory] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_strict_sub_${selectedMonth}`);
      if (saved !== null) return saved === '1' || saved === 'true';
    } catch (e) { }
    return true;
  });
  const [respectServiceInCategory, setRespectServiceInCategory] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_respect_svc_in_cat_${selectedMonth}`);
      if (saved !== null) return saved === '1' || saved === 'true';
    } catch (e) { }
    return true;
  });
  const [strictCluster, setStrictCluster] = useState(() => {
    try {
      const saved = localStorage.getItem(`digiqa_strict_cluster_${selectedMonth}`);
      if (saved !== null) return saved === '1' || saved === 'true';
    } catch (e) { }
    return false;
  });
  const [distCsoModeOverride, setDistCsoModeOverride] = useState('1'); // Strict 0x Only: terkunci 1x/2-Week
  const [dailyReleaseUncompletedLock, setDailyReleaseUncompletedLock] = useState(false);

  // Sync composition & distribution filters on month change from localStorage if available
  useEffect(() => {
    try {
      const savedCat = localStorage.getItem(`digiqa_daily_comp_${selectedMonth}`);
      if (savedCat) {
        const parsed = JSON.parse(savedCat);
        if (parsed && typeof parsed === 'object') {
          setDailyComposition(parsed);
        }
      }
      const savedSvc = localStorage.getItem(`digiqa_daily_svc_comp_${selectedMonth}`);
      if (savedSvc) {
        const parsed = JSON.parse(savedSvc);
        if (parsed && typeof parsed === 'object') {
          setDailyServiceComposition(parsed);
        }
      }
      const savedSubs = localStorage.getItem(`digiqa_selected_subs_${selectedMonth}`);
      if (savedSubs) {
        const parsed = JSON.parse(savedSubs);
        if (parsed && typeof parsed === 'object') {
          setSelectedSubCategories({ INFORMASI: [], GANGGUAN: [], KELUHAN: [], PERMOHONAN: [], ...parsed });
        }
      }
      const savedStrictSub = localStorage.getItem(`digiqa_strict_sub_${selectedMonth}`);
      if (savedStrictSub !== null) {
        setStrictSubCategory(savedStrictSub === '1' || savedStrictSub === 'true');
      }
      const savedRespectSvc = localStorage.getItem(`digiqa_respect_svc_in_cat_${selectedMonth}`);
      if (savedRespectSvc !== null) {
        setRespectServiceInCategory(savedRespectSvc === '1' || savedRespectSvc === 'true');
      }
      const savedStrictCls = localStorage.getItem(`digiqa_strict_cluster_${selectedMonth}`);
      if (savedStrictCls !== null) {
        setStrictCluster(savedStrictCls === '1' || savedStrictCls === 'true');
      }
    } catch (e) { }
  }, [selectedMonth]);

  const getCompExtraOptions = () => ({
    strict_sub_category: Boolean(strictSubCategory),
    respect_service_targets_in_kategori: Boolean(respectServiceInCategory),
    strict_cluster: Boolean(strictCluster),
  });

  // Auto-save composition & distribution filters whenever settings change
  useEffect(() => {
    // Immediate local persistence (never resets on modal close or navigation)
    try {
      localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(dailyComposition));
      localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(dailyServiceComposition));
      localStorage.setItem(`digiqa_selected_subs_${selectedMonth}`, JSON.stringify(selectedSubCategories));
      localStorage.setItem(`digiqa_strict_sub_${selectedMonth}`, strictSubCategory ? '1' : '0');
      localStorage.setItem(`digiqa_respect_svc_in_cat_${selectedMonth}`, respectServiceInCategory ? '1' : '0');
      localStorage.setItem(`digiqa_strict_cluster_${selectedMonth}`, strictCluster ? '1' : '0');
    } catch (e) { }

    // Avoid remote API call on initial mount
    if (isInitialCompLoad.current) {
      isInitialCompLoad.current = false;
      return;
    }

    setCompositionSaving(true);
    const timer = setTimeout(async () => {
      try {
        await api.saveSamplingComposition(
          selectedMonth,
          dailyComposition,
          dailyServiceComposition,
          selectedSubCategories,
          getCompExtraOptions()
        );
      } catch (err) {
        console.warn('Auto-save composition error:', err);
      } finally {
        setCompositionSaving(false);
      }
    }, 450);

    return () => clearTimeout(timer);
  }, [dailyComposition, dailyServiceComposition, selectedSubCategories, strictSubCategory, respectServiceInCategory, strictCluster, selectedMonth]);
  const [dailyTargetDate, setDailyTargetDate] = useState(() => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  });
  const [dailyClearExisting, setDailyClearExisting] = useState(false);

  // Tab 5: QA Daily Readiness & Work Day Roster Tracking State (Rule 2)
  const [qaRosterData, setQaRosterData] = useState(null);
  const [loadingRoster, setLoadingRoster] = useState(false);
  const [togglingQaReadiness, setTogglingQaReadiness] = useState(null);
  const [rosterViewMode, setRosterViewMode] = useState('matrix'); // 'matrix' | 'cards'
  const [rosterSelectedDate, setRosterSelectedDate] = useState(() => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  });

  const dailyServiceTotal = Object.values(dailyServiceComposition || {}).reduce((acc, v) => acc + (Number(v) || 0), 0);
  const dailyCategoryTotal = Object.values(dailyComposition || {}).reduce((acc, v) => acc + (Number(v) || 0), 0);
  const dailyTotalPerQa = compositionTab === 'kategori'
    ? (dailyCategoryTotal > 0 ? dailyCategoryTotal : dailyServiceTotal)
    : (dailyServiceTotal > 0 ? dailyServiceTotal : (dailyCategoryTotal > 0 ? dailyCategoryTotal : 14));
  const activeDutyCount = qaRosterData?.summary?.active_duty_qas_count !== undefined
    ? qaRosterData.summary.active_duty_qas_count
    : 0;
  const dailyTotalSite = dailyTotalPerQa * activeDutyCount;

  const [showExtraQuotaModal, setShowExtraQuotaModal] = useState(false);
  const [extraQuotaActiveTab, setExtraQuotaActiveTab] = useState('requests'); // 'requests' | 'manual'

  // Bad Rating Distribution State (Revision Item 8)
  const [showBadRatingModal, setShowBadRatingModal] = useState(false);
  const [badRatingFile, setBadRatingFile] = useState(null);
  const [badRatingFileName, setBadRatingFileName] = useState('');
  const [badRatingUploading, setBadRatingUploading] = useState(false);
  const [badRatingPriority, setBadRatingPriority] = useState('HIGH');
  const [badRatingFilter, setBadRatingFilter] = useState('low_only'); // 'low_only' | 'all'
  const [badRatingAutoDistribute, setBadRatingAutoDistribute] = useState(true);
  const [badRatingParsedRows, setBadRatingParsedRows] = useState([]);
  const [badRatingStats, setBadRatingStats] = useState({ total: 0, bad: 0, neutral: 0, good: 0, channels: {} });
  const badRatingFileInputRef = useRef(null);

  // Dynamic Weekly Quota Targets State (Default Skema 145 Under-Team x 2 = 290/QA)
  const [showWeeklyTargetsModal, setShowWeeklyTargetsModal] = useState(false);
  const [weeklyTargets, setWeeklyTargets] = useState({
    w1: 75,
    w2: 70,
    w3: 75,
    w4: 70,
    w5: 0,
    cso_modes: { w1: 1, w2: 1, w3: 1, w4: 1, w5: 1 }
  });
  const [weeklyActuals, setWeeklyActuals] = useState({ w1: 0, w2: 0, w3: 0, w4: 0, w5: 0 });
  const [weeklyCsoPolicy, setWeeklyCsoPolicy] = useState({
    target_per_qa: 290,
    under_team_per_2w: 145,
    mandatory_per_cso: 1,
    optional_max_per_cso: 2,
    forbid_third: true,
  });
  const [loadingWeeklyTargets, setLoadingWeeklyTargets] = useState(false);
  const [savingWeeklyTargets, setSavingWeeklyTargets] = useState(false);

  // Sub-Category Checklist, Required Sub-Category Report, Custom QA Exceptions & Kluster A-D
  const EMPTY_SUB_CAT_MAP = { INFORMASI: [], GANGGUAN: [], KELUHAN: [], PERMOHONAN: [] };
  const normalizeSubCatMap = (raw) => {
    const out = { INFORMASI: [], GANGGUAN: [], KELUHAN: [], PERMOHONAN: [] };
    if (!raw) return out;
    if (!Array.isArray(raw) && typeof raw === 'object') {
      Object.keys(out).forEach((cat) => {
        const list = raw[cat] || raw[cat.toLowerCase()] || [];
        out[cat] = Array.from(new Set((Array.isArray(list) ? list : []).map(s => String(s).trim().toUpperCase()).filter(Boolean)));
      });
      return out;
    }
    if (Array.isArray(raw)) {
      raw.forEach((item) => {
        const str = String(item || '').trim().toUpperCase();
        if (!str) return;
        if (str.includes('::')) {
          const [catPart, subPart] = str.split('::', 2);
          if (out[catPart] && subPart) {
            out[catPart] = Array.from(new Set([...out[catPart], subPart.trim()]));
          }
        }
      });
    }
    return out;
  };
  const [subCatChecklistFilter, setSubCatChecklistFilter] = useState('');
  const [subCategoryPopupCat, setSubCategoryPopupCat] = useState(null); // null | 'INFORMASI' | 'GANGGUAN' | 'KELUHAN' | 'PERMOHONAN'
  const [lastDistSummary, setLastDistSummary] = useState(null);
  const totalSelectedSubCount = Object.values(selectedSubCategories || {}).reduce((sum, arr) => sum + (Array.isArray(arr) ? arr.length : 0), 0);
  const [qaExceptionsInDist, setQaExceptionsInDist] = useState([]);
  const [subCategoryReport, setSubCategoryReport] = useState({ summary: {}, required_sub_category_targets: [], qa_matrix: [], reference_matrix: null });
  const [loadingSubCatReport, setLoadingSubCatReport] = useState(false);
  const [refMatrixScope, setRefMatrixScope] = useState('completed'); // 'completed' (Completed + QSF Matang) | 'bucket' (Semua Bucket Aktif)
  const [refMatrixQaFilter, setRefMatrixQaFilter] = useState('all'); // 'all' | '<QA_NAME>'
  const [refMatrixCatSearch, setRefMatrixCatSearch] = useState('');
  const [refMatrixOnlyNonZero, setRefMatrixOnlyNonZero] = useState(false);
  const [showWajibConfigSection, setShowWajibConfigSection] = useState(false);
  const [savingSubCatRules, setSavingSubCatRules] = useState(false);
  const [requiredSubCategoryTargets, setRequiredSubCategoryTargets] = useState([]);
  const [newReqSubLabel, setNewReqSubLabel] = useState('');
  const [newReqSubCategory, setNewReqSubCategory] = useState('INFORMASI');
  const [newReqSubMin, setNewReqSubMin] = useState(5);
  const [customQaModal, setCustomQaModal] = useState(null); // { evaluator_name, exclude_from_default, custom_categories, custom_sub_categories, unachieved_items }
  const [reportSubTab, setReportSubTab] = useState('matrix'); // 'matrix' | 'clusters'
  const [clusterData, setClusterData] = useState({ clusters: { A: [], B: [], C: [], D: [] }, rotation: {}, qa_agent_counts: {}, active_week: 'w1', active_half: '2w_awal', total_cso: 0, under_team_count: 145, external_bo_ob_count: 16, under_team: null });
  const [loadingClusters, setLoadingClusters] = useState(false);
  const [rebuildingClusters, setRebuildingClusters] = useState(false);
  const [selectedClusterView, setSelectedClusterView] = useState('A');
  const [selectedHalfView, setSelectedHalfView] = useState(() => (new Date().getDate() <= 15 ? '2w_awal' : '2w_akhir'));
  const [underTeamStatusFilter, setUnderTeamStatusFilter] = useState('all'); // 'all' | 'unsampled' | 'sampled'
  const [underTeamGroupFilter, setUnderTeamGroupFilter] = useState('UNDER_TEAM'); // 'UNDER_TEAM' | 'EXTERNAL'
  const [clusterQaFilter, setClusterQaFilter] = useState('all');
  const [extraQuotaTargetQa, setExtraQuotaTargetQa] = useState('');
  const [extraQuotaCount, setExtraQuotaCount] = useState(1);
  const [extraQuotaCategory, setExtraQuotaCategory] = useState('all');
  const [extraQuotaCategories, setExtraQuotaCategories] = useState(['all']);
  const [extraQuotaReason, setExtraQuotaReason] = useState('Penambahan kuota sampling harian / mitigasi backlog');
  const [pendingQuotaRequests, setPendingQuotaRequests] = useState([]);
  const [loadingQuotaRequests, setLoadingQuotaRequests] = useState(false);
  const [grantingQuota, setGrantingQuota] = useState(false);
  const [deficitAnalysis, setDeficitAnalysis] = useState(null);
  const [loadingDeficitAnalysis, setLoadingDeficitAnalysis] = useState(false);

  // Body overflow lock when any modal is active
  const isAnyModalOpen = importModalOpen || Boolean(actionModal) || recallModalOpen || showExtraQuotaModal || showDailyDistModal || showWeeklyTargetsModal || Boolean(customQaModal) || Boolean(subCategoryPopupCat) || spvBadRatingModalOpen || showBadRatingModal;

  useEffect(() => {
    if (isAnyModalOpen) {
      const originalOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      return () => {
        document.body.style.overflow = originalOverflow;
      };
    }
  }, [isAnyModalOpen]);

  useEscapeKey(() => {
    if (subCategoryPopupCat) {
      setSubCategoryPopupCat(null);
    } else if (customQaModal) {
      setCustomQaModal(null);
    } else if (showWeeklyTargetsModal) {
      if (!savingWeeklyTargets) setShowWeeklyTargetsModal(false);
    } else if (showBadRatingModal) {
      if (!badRatingUploading) setShowBadRatingModal(false);
    } else if (showDailyDistModal) {
      if (!distributingDaily) setShowDailyDistModal(false);
    } else if (showExtraQuotaModal) {
      if (!grantingQuota) setShowExtraQuotaModal(false);
    } else if (recallModalOpen) {
      if (!recallingQueue) setRecallModalOpen(false);
    } else if (actionModal) {
      setActionModal(null);
    } else if (spvBadRatingModalOpen) {
      setSpvBadRatingModalOpen(false);
    } else if (importModalOpen) {
      if (!importing) setImportModalOpen(false);
    }
  }, isAnyModalOpen);

  const copyToClipboard = (text, id) => {
    navigator.clipboard.writeText(text);
    setCopiedId(id);
    showToast(`ID Tiket #${text} berhasil disalin!`);
    setTimeout(() => {
      setCopiedId(null);
    }, 2000);
  };

  // -------------------------------------------------------------------------
  // Fetch Functions
  // -------------------------------------------------------------------------

  // Fetch Tab 1: QA Bucket
  const bucketReqSeqRef = useRef(0);
  const autoSyncHandlerRef = useRef(null);
  const fetchBucketTickets = async (page = 1, silent = false) => {
    const reqId = ++bucketReqSeqRef.current;
    if (!silent && (!bucketData?.data || bucketData.data.length === 0)) {
      setLoadingBucket(true);
    }
    try {
      const res = await api.getSamplingBucketTickets({
        period: selectedMonth,
        evaluator: selectedBucketQa === 'all' ? '' : selectedBucketQa,
        status: bucketStatusFilter === 'all' ? '' : bucketStatusFilter,
        type: bucketTypeFilter === 'all' ? '' : bucketTypeFilter,
        channel: bucketChannelFilter === 'all' ? '' : bucketChannelFilter,
        category: bucketCategoryFilter === 'all' ? '' : bucketCategoryFilter,
        search: bucketSearch,
        team_leader_id: (isTL && user?.team_leader_id) ? user.team_leader_id : undefined,
        page: page,
        per_page: 25
      });
      if (reqId !== bucketReqSeqRef.current) return;
      if (res?.success) {
        setBucketData(res);
        setBucketPage(page);
        const comp = res.daily_composition || res.stats?.daily_composition;
        if (comp) {
          const remoteComp = {
            INFORMASI: Number(comp.INFORMASI ?? 6),
            GANGGUAN: Number(comp.GANGGUAN ?? 2),
            KELUHAN: Number(comp.KELUHAN ?? 6),
            PERMOHONAN: Number(comp.PERMOHONAN ?? 0),
          };
          setDailyComposition(remoteComp);
          try {
            localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(remoteComp));
          } catch (e) { }
        }
        const svcComp = res.daily_service_composition || res.stats?.daily_service_composition;
        if (svcComp) {
          let remoteSvc = normalizeServiceCompMap(svcComp);
          if (isLegacyDefaultServiceComp(svcComp)) {
            remoteSvc = getDefaultDailyServiceForDate(dailyTargetDate);
          }
          setDailyServiceComposition(remoteSvc);
          try {
            localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(remoteSvc));
          } catch (e) { }
        }
      }
    } catch (e) {
      console.error('Error fetching bucket tickets:', e);
    } finally {
      if (!silent) setLoadingBucket(false);
    }
  };

  // Fetch Tab 2: Target Breakdown
  const fetchSiteSummary = async (silent = false) => {
    if (!silent && !siteSummary) {
      setLoadingSite(true);
    }
    try {
      const res = await api.getSamplingSiteSummary(selectedMonth);
      if (res?.success) {
        setSiteSummary(res.data);
        if (res.data?.suggested_distribution_date) {
          setDailyTargetDate(prev => {
            const todayStr = (() => {
              const d = new Date();
              return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            })();
            if (!prev || prev === todayStr) {
              return res.data.suggested_distribution_date;
            }
            return prev;
          });
        }
      }
    } catch (e) {
      console.error('Error fetching site summary:', e);
    } finally {
      if (!silent) setLoadingSite(false);
    }
  };

  const fetchCsoTargets = async (silent = false) => {
    if (!silent && (!csoMatrix || csoMatrix.length === 0)) {
      setLoadingCso(true);
    }
    try {
      const res = await api.getSamplingCsoTargets(
        selectedMonth,
        csoQaFilter === 'all' ? '' : csoQaFilter,
        csoScopeFilter
      );
      if (res?.success) {
        setCsoMatrix(res.data || []);
        setCsoSummary(res.summary || null);
      }
    } catch (e) {
      console.error('Error fetching CSO targets:', e);
    } finally {
      if (!silent) setLoadingCso(false);
    }
  };

  const handleUnlockNonCompletedSlots = async (halfKey = null) => {
    const halfLabel = halfKey === '2w_awal'
      ? 'Target 1 (Tgl 1–15)'
      : (halfKey === '2w_akhir' ? 'Target 2 (Tgl 16–Akhir Bulan)' : 'Target 1 & Target 2');
    const qaLabel = csoQaFilter === 'all' ? 'Semua QA' : csoQaFilter;
    const ok = await showConfirm({
      title: `Buka Kunci Slot ${halfLabel}`,
      message: `Buka kunci slot CSO yang belum selesai dinilai (non-COMPLETED / tidak punya antrean aktif) untuk ${qaLabel}?\n\nCSO yang tiketnya sudah COMPLETED atau masih aktif di antrean QA tetap aman terkunci 1.`,
      type: 'warning',
      confirmText: 'Ya, Buka Kunci Slot Belum Selesai',
    });
    if (!ok) return;

    setUnlockingSlots(true);
    try {
      const res = await api.unlockCsoTargetSlots({
        period: selectedMonth,
        half: halfKey || undefined,
        evaluator_name: csoQaFilter === 'all' ? undefined : csoQaFilter,
        only_non_completed: true,
      });
      if (res?.success) {
        showToast(res.message || 'Slot belum selesai berhasil dibuka kuncinya.');
        fetchCsoTargets();
        fetchSiteSummary();
      } else {
        showToast(res?.message || 'Gagal membuka kunci slot.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || 'Gagal membuka kunci slot.', 'error');
    } finally {
      setUnlockingSlots(false);
    }
  };

  // Fetch Tab: Penguncian CSO Digilive (SPV S.1 & S.2 iChat Locks)
  const fetchDigiliveLocks = async (silent = false) => {
    if (!silent && digiliveLockRows.length === 0) {
      setLoadingDigiliveLocks(true);
    }
    try {
      const res = await api.getDigiliveLocks(selectedMonth);
      if (res?.success) {
        setDigiliveLockRows(res.data || []);
        setDigiliveLockSummary({
          total_digilive: res.total_digilive || (res.data || []).length,
          summary_s1: res.summary_s1 || {},
          summary_s2: res.summary_s2 || {},
        });
      }
    } catch (e) {
      console.error('Error fetching digilive locks:', e);
    } finally {
      if (!silent) setLoadingDigiliveLocks(false);
    }
  };

  const handleUpdateDigiliveLock = async (agentId, field, value) => {
    const normalizedVal = value || 'ALL';
    setSavingDigiliveLockId(`${agentId}:${field}`);

    // Optimistic sync across Penguncian Digilive tab & Target CSO matrix
    setDigiliveLockRows(prev => prev.map(row => Number(row.agent_id) === Number(agentId) ? { ...row, [field]: normalizedVal } : row));
    setCsoMatrix(prev => (prev || []).map(row => Number(row.agent_id) === Number(agentId) ? { ...row, [field]: normalizedVal } : row));

    try {
      const res = await api.saveDigiliveLock({
        period: selectedMonth,
        agent_id: agentId,
        [field]: normalizedVal,
      });
      if (res?.success) {
        showToast(res.message || `Penguncian ${field === 's1_locked_service' ? 'S.1' : 'S.2'} berhasil disimpan.`);
        fetchDigiliveLocks(true);
        fetchCsoTargets(true);
      } else {
        showToast(res?.message || 'Gagal menyimpan penguncian CSO Digilive.', 'error');
        fetchDigiliveLocks(true);
        fetchCsoTargets(true);
      }
    } catch (e) {
      showToast(e.response?.data?.message || 'Gagal menyimpan penguncian CSO Digilive.', 'error');
      fetchDigiliveLocks(true);
      fetchCsoTargets(true);
    } finally {
      setSavingDigiliveLockId(null);
    }
  };

  const handleBulkSaveDigiliveLocks = async (targetRows) => {
    if (!targetRows || targetRows.length === 0) {
      showToast('Tidak ada CSO Digilive pada filter saat ini.', 'error');
      return;
    }
    setBulkSavingDigiliveLocks(true);
    try {
      const locks = targetRows.map(row => ({
        agent_id: row.agent_id,
        ...(bulkLockTargetHalf === 'S1' || bulkLockTargetHalf === 'BOTH' ? { s1_locked_service: bulkLockValue } : {}),
        ...(bulkLockTargetHalf === 'S2' || bulkLockTargetHalf === 'BOTH' ? { s2_locked_service: bulkLockValue } : {}),
      }));
      const res = await api.bulkSaveDigiliveLocks({ period: selectedMonth, locks });
      if (res?.success) {
        showToast(res.message || `Penguncian massal berhasil diperbarui (${locks.length} CSO).`);
        fetchDigiliveLocks(true);
        fetchCsoTargets(true);
      } else {
        showToast(res?.message || 'Gagal menyimpan penguncian massal.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || 'Gagal menyimpan penguncian massal.', 'error');
    } finally {
      setBulkSavingDigiliveLocks(false);
    }
  };

  // Fetch Tab 3: Logs
  const fetchReassignmentLogs = async (silent = false) => {
    if (!silent && (!reassignmentLogs || reassignmentLogs.length === 0)) {
      setLoadingLogs(true);
    }
    try {
      const res = await api.getSamplingReassignmentLogs(selectedMonth);
      if (res?.success) {
        setReassignmentLogs(res.data || []);
      }
    } catch (e) {
      console.error('Error fetching logs:', e);
    } finally {
      if (!silent) setLoadingLogs(false);
    }
  };

  // Fetch Tab 4: QA Monitoring & Abandoned Tickets (> 7 Hari)
  const fetchMonitoringData = async (silent = false) => {
    if (!silent && !monitoringData) {
      setLoadingMonitoring(true);
    }
    try {
      const res = await api.getSamplingQaMonitoring(selectedMonth);
      if (res?.success) {
        setMonitoringData(res);
      }
    } catch (e) {
      console.error('Error fetching QA monitoring data:', e);
    } finally {
      if (!silent) setLoadingMonitoring(false);
    }
  };

  // Fetch Tab 5 & Modal: QA Attendance & Readiness Roster (Rule 2)
  const fetchQaRoster = async (targetDate = null, silent = false) => {
    if (!silent && !qaRosterData) {
      setLoadingRoster(true);
    }
    try {
      const res = await api.getSamplingQaRoster(selectedMonth, targetDate || dailyTargetDate);
      if (res?.success) {
        setQaRosterData(res.data);
      }
    } catch (e) {
      console.error('Error fetching QA roster:', e);
    } finally {
      if (!silent) setLoadingRoster(false);
    }
  };

  const handleToggleQaReadiness = async (evaluatorName, currentStatus, targetDate = null) => {
    let nextStatus = 'ON_DUTY';
    if (currentStatus === 'ON_DUTY') {
      nextStatus = 'END_SHIFT';
    } else if (currentStatus === 'END_SHIFT') {
      nextStatus = 'OFF_DAY';
    } else {
      nextStatus = 'ON_DUTY';
    }
    setTogglingQaReadiness(evaluatorName);
    try {
      const isDuty = nextStatus === 'ON_DUTY';
      const res = await api.setSamplingQaReadiness({
        period: selectedMonth,
        evaluator_name: evaluatorName,
        date: targetDate || rosterSelectedDate || dailyTargetDate,
        status: nextStatus,
        is_ready: isDuty,
        pull_tickets: isDuty,
        notes: isDuty ? 'Bertugas / Siap (JIT Auto-Pull)' : (nextStatus === 'END_SHIFT' ? 'Shift Selesai (End Shift)' : 'Off Day / Libur')
      });
      if (res?.success) {
        if (isDuty && res.pulled_count > 0) {
          showToast(`🟢 ${evaluatorName}: ON DUTY (${res.pulled_count} tiket dialokasikan).`);
        } else if (nextStatus === 'END_SHIFT') {
          showToast(`🏁 ${evaluatorName}: END SHIFT.`);
        } else if (!isDuty && res.released_count > 0) {
          showToast(`⚪ ${evaluatorName}: OFF DAY (${res.released_count} tiket dilepas).`);
        } else {
          showToast(`${evaluatorName}: Status ${nextStatus}.`);
        }
        await fetchQaRoster(targetDate || rosterSelectedDate || dailyTargetDate, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal update status QA.', 'error');
    } finally {
      setTogglingQaReadiness(null);
    }
  };

  const handleSetSpecificQaStatus = async (evaluatorName, status, targetDate = null, notes = '', shift = null) => {
    setTogglingQaReadiness(evaluatorName);
    try {
      const isDuty = status === 'ON_DUTY';
      const res = await api.setSamplingQaReadiness({
        period: selectedMonth,
        evaluator_name: evaluatorName,
        date: targetDate || rosterSelectedDate || dailyTargetDate,
        status: status,
        is_ready: isDuty,
        pull_tickets: isDuty,
        shift: shift || undefined,
        notes: notes || (isDuty ? 'Bertugas / Siap (JIT Auto-Pull)' : (status === 'END_SHIFT' ? 'Shift Selesai (End Shift)' : `Status: ${status}`))
      });
      if (res?.success) {
        let msg = `${evaluatorName}: Status ${status}`;
        if (res.pulled_count > 0) msg += ` (${res.pulled_count} tiket dialokasikan)`;
        if (res.released_count > 0) msg += ` (${res.released_count} tiket dilepas)`;
        showToast(msg);
        await fetchQaRoster(targetDate || rosterSelectedDate || dailyTargetDate, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal update status QA.', 'error');
    } finally {
      setTogglingQaReadiness(null);
    }
  };

  const handleBulkSetAllDuty = async (isDuty = true) => {
    const status = isDuty ? 'ON_DUTY' : 'OFF_DAY';
    const targetDate = rosterSelectedDate || dailyTargetDate;
    const entries = (qaRosterData?.evaluators || []).map(evaluator => ({
      evaluator_name: evaluator.evaluator_name,
      date: targetDate,
      status: status,
      notes: isDuty ? 'Set Masuk Kerja Bersama (JIT Auto-Pull)' : 'Set Libur Bersama'
    }));
    setLoadingRoster(true);
    try {
      const res = await api.bulkUpdateSamplingQaRoster(selectedMonth, entries);
      if (res?.success) {
        showToast(res.message || `Semua QA di-set ${isDuty ? 'ON DUTY' : 'OFF DAY'}.`);
        await fetchQaRoster(targetDate, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal update roster massal.', 'error');
    } finally {
      setLoadingRoster(false);
    }
  };

  const handleExecuteCutoffSweep = async (shift = null) => {
    const shiftLabel = shift ? (shift === 'Pagi' ? 'Shift Pagi (07:00 - 15:00)' : shift === 'Siang' ? 'Shift Siang (13:00 - 21:00)' : shift) : 'Semua Shift';
    const targetDate = rosterSelectedDate || dailyTargetDate;
    const ok = await showConfirm({
      title: `⚡ Eksekusi Cutoff Shift Protection (${shiftLabel})`,
      message: `Jalankan sapuan batas waktu cutoff shift untuk tanggal ${targetDate}?\n\n` +
        `• QA yang masih berstatus STANDBY / Belum Ready pada jadwal ini akan otomatis ditandai sebagai OFF DAY (Libur) / CUTI.\n` +
        `• Antrean mereka tetap BERSIH (0 tiket) sehingga TIDAK TERTRACK sebagai beban mangkrak atau terkena penalti SLA Abandoned.\n` +
        `• Tiket di pool database tetap aman dan dapat dialokasikan ke QA yang bertugas.\n` +
        `• Perubahan akan langsung disinkronkan secara real-time.`,
      type: 'warning',
      confirmText: 'Eksekusi Cutoff Shift',
    });
    if (!ok) return;

    setLoadingRoster(true);
    try {
      const res = await api.executeShiftCutoffSweep({
        period: selectedMonth,
        date: targetDate,
        shift: shift || null,
        target_status: 'OFF_DAY',
        notes: `Cutoff Sweep ${shiftLabel} otomatis oleh Supervisor`
      });

      if (res?.success) {
        showToast(res.message || `Cutoff: ${res.swept_count || 0} QA ditandai OFF DAY.`);
        await fetchQaRoster(targetDate, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal cutoff sweep.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal cutoff sweep.', 'error');
    } finally {
      setLoadingRoster(false);
    }
  };

  // -------------------------------------------------------------------------
  // Handlers for Weekly Targets & Bad Rating Upload (Revision Items 5 & 8)
  // -------------------------------------------------------------------------
  const fetchWeeklyTargets = async () => {
    try {
      setLoadingWeeklyTargets(true);
      const res = await api.getWeeklyQuotaTargets(selectedMonth);
      const targets = res?.weekly_quota_targets || res?.weekly_targets || res?.data?.weekly_quota_targets || res?.data?.weekly_targets;
      if (targets) {
        setWeeklyTargets({
          w1: targets.w1 !== undefined ? targets.w1 : 70,
          w2: targets.w2 !== undefined ? targets.w2 : 75,
          w3: targets.w3 !== undefined ? targets.w3 : 75,
          w4: targets.w4 !== undefined ? targets.w4 : 60,
          w5: targets.w5 !== undefined ? targets.w5 : 0,
          cso_modes: targets.cso_modes || { w1: 1, w2: 1, w3: 2, w4: 2, w5: 2 },
        });
      }
      const actuals = res?.actual_completed || res?.data?.actual_completed;
      if (actuals) {
        setWeeklyActuals(actuals);
      }
      const policy = res?.cso_sampling_policy || res?.data?.cso_sampling_policy;
      if (policy) {
        setWeeklyCsoPolicy(policy);
      }
    } catch (err) {
      console.error('Error fetching weekly targets:', err);
    } finally {
      setLoadingWeeklyTargets(false);
    }
  };

  const handleSaveWeeklyTargets = async (e) => {
    e.preventDefault();
    try {
      setSavingWeeklyTargets(true);
      const payload = {
        period: selectedMonth,
        w1: Number(weeklyTargets.w1) || 0,
        w2: Number(weeklyTargets.w2) || 0,
        w3: Number(weeklyTargets.w3) || 0,
        w4: Number(weeklyTargets.w4) || 0,
        w5: Number(weeklyTargets.w5) || 0,
        cso_modes: weeklyTargets.cso_modes || { w1: 1, w2: 1, w3: 2, w4: 2, w5: 2 },
        weekly_quota_targets: weeklyTargets,
        cso_sampling_policy: {
          ...weeklyCsoPolicy,
          mandatory_per_cso: Number(weeklyCsoPolicy?.mandatory_per_cso) === 2 ? 2 : 1,
          optional_max_per_cso: 2,
          forbid_third: true,
        },
      };
      const res = await api.saveWeeklyQuotaTargets(payload);
      if (res && res.success) {
        showToast('✓ Setting target mingguan (W1-W4/W5), komposisi CSO (1x/2x), & akumulasi diperbarui!');
        setShowWeeklyTargetsModal(false);
        fetchBucketTickets(bucketPage, true);
        fetchSiteSummary(true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showAlert({ title: 'Gagal Menyimpan', message: res?.message || 'Gagal menyimpan target mingguan', type: 'error' });
      }
    } catch (err) {
      showAlert({ title: 'Gagal Menyimpan', message: err.response?.data?.message || err.message, type: 'error' });
    } finally {
      setSavingWeeklyTargets(false);
    }
  };

  // Sub-Category Checklist, Report & Kluster A-D Fetchers / Handlers
  const fetchSubCategoryOptions = async () => {
    try {
      const res = await api.getSubCategoryOptions(selectedMonth);
      if (res?.success) {
        setSubCategoryOptions(res.options_by_category || { INFORMASI: [], KELUHAN: [], GANGGUAN: [], PERMOHONAN: [] });
        if (res.selected_sub_categories) {
          const normalizedRemote = normalizeSubCatMap(res.selected_sub_categories);
          setSelectedSubCategories(normalizedRemote);
          try {
            localStorage.setItem(`digiqa_selected_subs_${selectedMonth}`, JSON.stringify(normalizedRemote));
          } catch (e) { }
        }
        if (typeof res.strict_sub_category === 'boolean' && localStorage.getItem(`digiqa_strict_sub_${selectedMonth}`) === null) {
          setStrictSubCategory(res.strict_sub_category);
        }
        if (res.filter_settings) {
          if (typeof res.filter_settings.respect_service_targets_in_kategori === 'boolean' && localStorage.getItem(`digiqa_respect_svc_in_cat_${selectedMonth}`) === null) {
            setRespectServiceInCategory(res.filter_settings.respect_service_targets_in_kategori);
          }
          if (typeof res.filter_settings.strict_cluster === 'boolean' && localStorage.getItem(`digiqa_strict_cluster_${selectedMonth}`) === null) {
            setStrictCluster(res.filter_settings.strict_cluster);
          }
        }
        if (Array.isArray(res.required_sub_category_targets)) {
          setRequiredSubCategoryTargets(res.required_sub_category_targets);
        }
      }
    } catch (e) {
      console.error('Error fetching sub-category options:', e);
    }
  };

  const fetchSubCategoryReport = async (silent = false) => {
    if (!silent) setLoadingSubCatReport(true);
    try {
      const res = await api.getSubCategoryReport(selectedMonth);
      if (res?.success) {
        setSubCategoryReport({
          summary: res.summary || {},
          required_sub_category_targets: res.required_sub_category_targets || [],
          qa_matrix: res.qa_matrix || [],
          reference_matrix: res.reference_matrix || null,
        });
        if (Array.isArray(res.required_sub_category_targets)) {
          setRequiredSubCategoryTargets(res.required_sub_category_targets);
        }
        // Pre-populate exception checkboxes for QAs with exclude_from_default active
        const activeExceptions = (res.qa_matrix || [])
          .filter(q => q.custom_rule?.exclude_from_default)
          .map(q => q.evaluator_name);
        setQaExceptionsInDist(activeExceptions);
      }
    } catch (e) {
      console.error('Error fetching sub-category report:', e);
    } finally {
      if (!silent) setLoadingSubCatReport(false);
    }
  };

  const fetchCsoClusters = async (silent = false) => {
    if (!silent) setLoadingClusters(true);
    try {
      const res = await api.getCsoClusters(selectedMonth);
      if (res?.success) {
        setClusterData({
          clusters: res.clusters || { A: [], B: [], C: [], D: [] },
          rotation: res.rotation || {},
          qa_agent_counts: res.qa_agent_counts || {},
          active_week: res.active_week || 'w1',
          active_half: res.active_half || '2w_awal',
          total_cso: res.total_cso || 0,
          under_team_count: res.under_team_count || res.under_team?.total_under_team || 145,
          external_bo_ob_count: res.external_bo_ob_count || res.under_team?.total_external_bo_ob || 16,
          under_team: res.under_team || null,
        });
      }
    } catch (e) {
      console.error('Error fetching CSO clusters:', e);
    } finally {
      if (!silent) setLoadingClusters(false);
    }
  };

  const handleSaveRequiredSubTargets = async (nextTargets = requiredSubCategoryTargets) => {
    setSavingSubCatRules(true);
    try {
      const res = await api.saveSubCategoryRules(selectedMonth, {
        required_sub_category_targets: nextTargets,
      });
      if (res?.success) {
        showToast('✓ Daftar Sub-Kategori Wajib & target minimal QA disimpan!');
        fetchSubCategoryReport(true);
      }
    } catch (e) {
      showToast(e.response?.data?.message || 'Gagal menyimpan sub-kategori wajib', 'error');
    } finally {
      setSavingSubCatRules(false);
    }
  };

  const handleSaveCustomQaRule = async (e) => {
    if (e) e.preventDefault();
    if (!customQaModal) return;
    setSavingSubCatRules(true);
    try {
      const currentRules = {};
      (subCategoryReport.qa_matrix || []).forEach(q => {
        if (q.custom_rule) {
          currentRules[q.evaluator_name] = q.custom_rule;
        }
      });
      currentRules[customQaModal.evaluator_name] = {
        exclude_from_default: Boolean(customQaModal.exclude_from_default),
        custom_categories: customQaModal.custom_categories || { INFORMASI: 5, KELUHAN: 5, GANGGUAN: 0, PERMOHONAN: 0 },
        custom_sub_categories: customQaModal.custom_sub_categories || [],
      };
      const res = await api.saveSubCategoryRules(selectedMonth, {
        qa_custom_category_rules: currentRules,
      });
      if (res?.success) {
        showToast(`✓ Custom kategori & pengecualian untuk ${customQaModal.evaluator_name} berhasil disimpan!`);
        setCustomQaModal(null);
        fetchSubCategoryReport(true);
      }
    } catch (err) {
      showToast(err.response?.data?.message || 'Gagal menyimpan aturan custom QA', 'error');
    } finally {
      setSavingSubCatRules(false);
    }
  };

  const handleRebuildClusters = async () => {
    setRebuildingClusters(true);
    try {
      const res = await api.rebuildCsoClusters(selectedMonth, { force_rebuild: true });
      if (res?.success) {
        showToast(res.message || 'Kluster A-D berhasil diperbarui dari Master NAKER.');
        fetchCsoClusters(true);
      }
    } catch (e) {
      showToast(e.response?.data?.message || 'Gagal membangun kluster', 'error');
    } finally {
      setRebuildingClusters(false);
    }
  };

  const handleExportSubCategoryReportExcel = () => {
    const refMat = subCategoryReport.reference_matrix;
    const wb = XLSX.utils.book_new();

    if (refMat && Array.isArray(refMat.categories)) {
      const scopeData = refMat[refMatrixScope] || refMat.completed || {};
      const activeView = refMatrixQaFilter === 'all'
        ? (scopeData.all || { total_sampling: 0, column_totals: {}, rows: {} })
        : (scopeData.by_qa?.[refMatrixQaFilter] || { total_sampling: 0, column_totals: {}, rows: {} });
      const qaDisplayLabel = refMatrixQaFilter === 'all' ? 'SEMUA QUALITY ASSURANCE' : refMatrixQaFilter;
      const scopeDisplayLabel = refMatrixScope === 'completed' ? 'Completed + QSF (Matang)' : 'Semua Bucket (Assigned + Completed)';

      const aoa = [
        ['KATEGORI TIKET SAMPLING QUALITY ASSURANCE', '', '', '', '', '', '', '', ''],
        ['QUALITY ASSURANCE', qaDisplayLabel, '', '', `Periode: ${selectedMonth}`, scopeDisplayLabel, 'TOTAL SAMPLING', activeView.total_sampling || 0, ''],
        ['KATEGORI', 'DIGILIVE', 'EMAIL', 'BACK OFFICE', 'INBOUND', 'SOSMED', 'OUTBOUND', 'EMAIL OB', 'JUMLAH'],
      ];

      refMat.categories.forEach((cat) => {
        const r = activeView.rows?.[cat.key] || {};
        const vDig = Number(r.DIGILIVE || 0);
        const vEml = Number(r.EMAIL || 0);
        const vBo  = Number(r.BACK_OFFICE || 0);
        const vInb = Number(r.INBOUND || 0);
        const vSos = Number(r.SOSMED || 0);
        const vOb  = Number(r.OUTBOUND || 0);
        const vEob = Number(r.EMAIL_OB || 0);
        const vJml = Number(r.JUMLAH ?? (vDig + vEml + vBo + vInb + vSos + vOb + vEob));
        if (refMatrixOnlyNonZero && vJml === 0) return;
        aoa.push([cat.label, vDig, vEml, vBo, vInb, vSos, vOb, vEob, vJml]);
      });

      const ct = activeView.column_totals || {};
      aoa.push([
        'TOTAL KESELURUHAN',
        Number(ct.DIGILIVE || 0),
        Number(ct.EMAIL || 0),
        Number(ct.BACK_OFFICE || 0),
        Number(ct.INBOUND || 0),
        Number(ct.SOSMED || 0),
        Number(ct.OUTBOUND || 0),
        Number(ct.EMAIL_OB || 0),
        Number(activeView.total_sampling || 0),
      ]);

      const wsRef = XLSX.utils.aoa_to_sheet(aoa);
      wsRef['!cols'] = [
        { wch: 44 }, { wch: 11 }, { wch: 11 }, { wch: 14 }, { wch: 11 }, { wch: 11 }, { wch: 12 }, { wch: 11 }, { wch: 12 },
      ];
      XLSX.utils.book_append_sheet(wb, wsRef, 'Kategori_Tiket_QA');
    }

    const reqList = subCategoryReport.required_sub_category_targets || [];
    const qaRows = (subCategoryReport.qa_matrix || []).map((q, idx) => {
      const row = {
        No: idx + 1,
        'QA Evaluator': q.evaluator_name,
        'Total Assigned': q.total_assigned,
        'Total Completed': q.total_completed,
        'Informasi': q.category_counts?.INFORMASI?.total || 0,
        'Keluhan': q.category_counts?.KELUHAN?.total || 0,
        'Gangguan': q.category_counts?.GANGGUAN?.total || 0,
        'Permohonan': q.category_counts?.PERMOHONAN?.total || 0,
        'Status Keseluruhan': q.is_all_achieved ? 'ACHIEVE SEMUA' : `BELUM ACHIEVE (${q.unachieved_count})`,
      };
      reqList.forEach(rt => {
        const k = rt.key || rt.label;
        const item = q.sub_categories?.[k];
        row[`${rt.label} (Min ${rt.min_target || 5})`] = item ? `${item.actual_total}/${item.min_target} (${item.status})` : '0/5';
      });
      return row;
    });
    const wsAchieve = XLSX.utils.json_to_sheet(qaRows);
    XLSX.utils.book_append_sheet(wb, wsAchieve, 'Acuan_Wajib_QA');
    XLSX.writeFile(wb, `Kategori_Tiket_Sampling_QA_${selectedMonth}.xlsx`);
    showToast('✓ Report Matriks Kategori Tiket QA berhasil diekspor ke Excel!');
  };

  // Download Template Bad Rating Excel (Matched to DATA BADRATTING template)
  const handleDownloadBadRatingTemplate = () => {
    try {
      const templateHeaders = [
        'User',
        'Agent',
        'Rating',
        'Channel',
        'Advice',
        'Ticket Number',
        'Date'
      ];

      const sampleData = [
        templateHeaders,
        ['211100254328-Seno Prayudi', 'SMG ANOM WIDODO', 1, 'Webhook', 'Pelayanan lambat dan kurang ramah', 8243057, '22-09-2026 23:42:49'],
        ['Rahmawati', 'SMG MUHAMMAD ABDULHAFIZH AL MUTASHIM', 2, 'Official Account Whatsapp Coster', 'Penjelasan informasi agent kurang jelas', 8242988, '22-09-2026 23:09:07'],
        ['111001025678 Setiyo Setiyo', 'Smg Sugeng Riyadi', 1, 'Instagram Direct Message', 'Masalah kendala tagihan belum terselesaikan', 8242979, '22-09-2026 22:52:33'],
        ['Ell', 'SMG AFI FACHMI NOOR ZEIN', 2, 'Official Account Whatsapp Coster', 'Respon chat sangat lambat', 8242963, '22-09-2026 22:52:31'],
        ['Budi Santoso', 'SMG DWI CAHYONO', 3, 'Official Account Whatsapp Coster', 'Cukup ramah tapi solusi agak berbelit', 8242950, '22-09-2026 21:15:00'],
        ['Siti Rahayu', 'SMG ANOM WIDODO', 5, 'Webhook', 'Pelayanan sangat cepat dan solutif', 8242940, '22-09-2026 20:45:10']
      ];

      const ws = XLSX.utils.aoa_to_sheet(sampleData);
      ws['!cols'] = [
        { wch: 32 }, // User
        { wch: 38 }, // Agent
        { wch: 10 }, // Rating
        { wch: 34 }, // Channel
        { wch: 48 }, // Advice
        { wch: 18 }, // Ticket Number
        { wch: 22 }, // Date
      ];

      const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, ws, 'Template Bad Rating');
      XLSX.writeFile(wb, `Template_Data_Bad_Rating_${selectedMonth || '2026-09'}.xlsx`);
      showToast('✓ Template data bad rating (.xlsx) berhasil diunduh!');
    } catch (err) {
      showAlert({ title: 'Gagal Unduh Template', message: err.message, type: 'error' });
    }
  };

  const handleBadRatingFileChange = (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    setBadRatingFile(file);
    setBadRatingFileName(file.name);

    const reader = new FileReader();
    reader.onload = (evt) => {
      try {
        const buffer = evt.target.result;
        const rawData = parseExcelBufferToRows(buffer, file.name);

        if (rawData && rawData.length > 0) {
          let badCount = 0;
          let neutralCount = 0;
          let goodCount = 0;
          const channelMap = {};

          const parsed = rawData.map((r, idx) => {
            const user = getRowVal(r, ['User', 'user', 'namaPengguna', 'namapengguna', 'Pelanggan', 'Nama Pelanggan', 'customer_name']) || 'Pelanggan';
            const agent = cleanSmgAgentName(getRowVal(r, ['Agent', 'agent', 'namaAgen', 'namaagen', 'Nama Agent', 'cso', 'agent_name'])) || getRowVal(r, ['Agent', 'agent', 'namaAgen']) || 'Agent CSO';
            const ratingRaw = getRowVal(r, ['Rating', 'rating', 'CSAT', 'csat_rating', 'nilai', 'score']) || '1';
            const rating = Number(ratingRaw) || 1;
            const channelRaw = getRowVal(r, ['Channel', 'channel', 'Layanan', 'Kanal', 'Source']) || (r['ID Chat'] || r['Ticket Number'] ? 'Digilive' : 'Inbound');
            const channel = resolveChannel(channelRaw);

            // Alasan/Advice/Keluhan
            const advice = getRowVal(r, ['Advice', 'advice', 'saran', 'Saran']);
            const comment = getRowVal(r, ['comment', 'Comment', 'komentar']);
            const keluhan = getRowVal(r, ['keluhan', 'Keluhan']);
            const kondisi = getRowVal(r, ['namaKondisi', 'namakondisi']);
            const genericReason = getRowVal(r, ['Alasan', 'bad_rating_reason', 'reason', 'keterangan']);
            let finalReason = advice || comment || genericReason || '';
            if (!finalReason) {
              if (keluhan && kondisi) finalReason = `${keluhan} - ${kondisi}`;
              else if (keluhan) finalReason = keluhan;
              else if (kondisi) finalReason = kondisi;
              else finalReason = rating <= 2 ? 'Rating Pelanggan Rendah (Low CSAT)' : 'Feedback Pelanggan';
            }

            const ticketNumber = getRowVal(r, ['ID Tiket CRM', 'idTiketCrm', 'Ticket Number', 'ticket_number', 'TicketNumber', 'ID Chat', 'idChat', 'ID Tiket', 'idTiket', 'ticket_id', 'ticket']) || `BR-${idx + 1}`;
            const date = getRowVal(r, ['Date', 'date', 'tanggalBuat', 'Tanggal', 'Tgl Transaksi', 'transaction_at']) || '';

            if (rating <= 2) badCount++;
            else if (rating === 3) neutralCount++;
            else goodCount++;

            channelMap[channel] = (channelMap[channel] || 0) + 1;

            return {
              'User': user,
              'Agent': agent,
              'Rating': rating,
              'Channel': channel,
              'Advice': finalReason,
              'Ticket Number': ticketNumber,
              'Date': date,
              ticket_id: ticketNumber,
              customer_name: user,
              agent_name: agent,
              csat_rating: rating,
              channel: channel,
              bad_rating_reason: finalReason,
              transaction_at: date
            };
          }).filter(r => r.ticket_id && r.agent_name);

          setBadRatingParsedRows(parsed);
          setBadRatingStats({
            total: parsed.length,
            bad: badCount,
            neutral: neutralCount,
            good: goodCount,
            channels: channelMap
          });
        } else {
          setBadRatingParsedRows([]);
          setBadRatingStats({ total: 0, bad: 0, neutral: 0, good: 0, channels: {} });
          showAlert({ title: 'File Kosong', message: 'File Excel tidak berisi data baris transaksi.', type: 'warning' });
        }
      } catch (err) {
        console.error('Error reading bad rating preview:', err);
        showAlert({ title: 'Gagal Membaca File', message: 'Pastikan file memiliki format Excel/CSV yang valid.', type: 'error' });
      }
    };
    reader.readAsArrayBuffer(file);
  };

  const handleUploadBadRatingSubmit = async (e) => {
    e.preventDefault();
    if (!badRatingParsedRows || badRatingParsedRows.length === 0) {
      showAlert({ title: 'File Belum Dipilih', message: 'Silakan pilih file Excel data bad rating terlebih dahulu.', type: 'warning' });
      return;
    }

    const rowsToSubmit = badRatingFilter === 'low_only'
      ? badRatingParsedRows.filter(r => r.csat_rating <= 2)
      : badRatingParsedRows;

    if (rowsToSubmit.length === 0) {
      showAlert({ title: 'Tidak Ada Data Terpilih', message: 'Tidak ada baris dengan Rating 1-2 pada file ini untuk diimpor.', type: 'warning' });
      return;
    }

    try {
      setBadRatingUploading(true);
      const res = await api.uploadBadRatingData({
        rows: rowsToSubmit,
        period: selectedMonth,
        auto_distribute: badRatingAutoDistribute,
        priority: badRatingPriority
      });

      if (res && res.success) {
        showToast(res.message || `✓ ${res.imported_count || rowsToSubmit.length} data bad rating berhasil diunggah & dialokasikan ke antrean QA!`);
        setShowBadRatingModal(false);
        setBadRatingFile(null);
        setBadRatingFileName('');
        setBadRatingParsedRows([]);
        setBadRatingStats({ total: 0, bad: 0, neutral: 0, good: 0, channels: {} });
        fetchBucketTickets(bucketPage, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showAlert({ title: 'Gagal Upload Bad Rating', message: res?.message || 'Gagal memproses file', type: 'error' });
      }
    } catch (err) {
      showAlert({ title: 'Gagal Upload Bad Rating', message: err.response?.data?.message || err.message, type: 'error' });
    } finally {
      setBadRatingUploading(false);
    }
  };

  const handleSimulateExpireStale = async () => {
    const ok = await showConfirm({
      title: '⚡ Simulasikan Kedaluwarsa SLA (> 7 Hari)',
      message: `Jalankan simulasi otomatis untuk tiket yang belum dikerjakan lebih dari 7 hari (1 minggu)?\n\nTiket yang melewati batas waktu 7 hari akan otomatis beralih status ke ABANDONED, tersimpan di histori pengerjaan QA, dan masuk ke radar monitoring kedisiplinan Supervisor.`,
      type: 'warning',
      confirmText: 'Jalankan Simulasi Sekarang',
    });
    if (!ok) return;

    setSimulatingAbandon(true);
    try {
      const res = await api.simulateExpireStale({
        period: selectedMonth,
        force_simulate: true,
        days_ago: 8,
        limit: 20
      });
      if (res?.success) {
        showToast(res.message || 'Simulasi SLA selesai.');
        fetchMonitoringData(true);
        fetchBucketTickets(bucketPage, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal simulasi SLA.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal simulasi SLA.', 'error');
    } finally {
      setSimulatingAbandon(false);
    }
  };

  const handleReopenAbandoned = async (ticket) => {
    const ok = await showConfirm({
      title: 'Reopen Tiket Abandoned',
      message: `Buka kembali tiket #${ticket.ticket_id} (CSO: ${ticket.agent_name}) ke antrean aktif QA Evaluator ${ticket.evaluator_name}?`,
      type: 'info',
      confirmText: 'Ya, Reopen Tiket',
    });
    if (!ok) return;

    setReopeningId(ticket.id);
    try {
      const res = await api.reopenSamplingAssignment(ticket.id, 'Reopen tiket abandoned oleh Supervisor');
      if (res?.success) {
        showToast(res.message || `Tiket #${ticket.ticket_id} di-reopen.`);
        fetchMonitoringData(true);
        fetchBucketTickets(bucketPage, true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal me-reopen tiket.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal me-reopen tiket.', 'error');
    } finally {
      setReopeningId(null);
    }
  };

  // -------------------------------------------------------------------------
  // Handlers & Actions
  // -------------------------------------------------------------------------

  // Harmonisasi Komposisi manual (hanya saat tombol Sinkronkan diklik secara eksplisit)
  const harmonizeCategoryComposition = (targetTotal, currentComp) => {
    const total = Math.max(1, targetTotal);
    const curTotal = Object.values(currentComp || {}).reduce((a, b) => a + (Number(b) || 0), 0);
    if (curTotal <= 0) {
      if (total === 10) return { INFORMASI: 3, GANGGUAN: 3, KELUHAN: 3, PERMOHONAN: 1 };
      if (total === 13) return { INFORMASI: 4, GANGGUAN: 3, KELUHAN: 5, PERMOHONAN: 1 };
      if (total === 15) return { INFORMASI: 4, GANGGUAN: 5, KELUHAN: 5, PERMOHONAN: 1 };
      if (total === 20) return { INFORMASI: 6, GANGGUAN: 7, KELUHAN: 6, PERMOHONAN: 1 };
      return { INFORMASI: Math.round(total * 0.3), GANGGUAN: Math.round(total * 0.3), KELUHAN: Math.round(total * 0.3), PERMOHONAN: Math.max(1, total - (Math.round(total * 0.3) * 3)) };
    }

    let info = Math.round(((Number(currentComp?.INFORMASI) || 0) / curTotal) * total);
    let ggn = Math.round(((Number(currentComp?.GANGGUAN) || 0) / curTotal) * total);
    let kel = Math.round(((Number(currentComp?.KELUHAN) || 0) / curTotal) * total);
    let perm = Math.max(0, total - (info + ggn + kel));
    return {
      INFORMASI: Math.max(0, info),
      GANGGUAN: Math.max(0, ggn),
      KELUHAN: Math.max(0, kel),
      PERMOHONAN: Math.max(0, perm),
    };
  };

  const harmonizeServiceComposition = (targetTotal, currentSvc) => {
    const total = Math.max(1, targetTotal);
    const services = ACTIVE_2027_SERVICE_KEYS;
    const normalizedCur = normalizeServiceCompMap(currentSvc);
    const curTotal = services.reduce((a, k) => a + (Number(normalizedCur[k]) || 0), 0);
    if (curTotal <= 0) {
      if (total === 14) return getDefaultDailyServiceForDate(dailyTargetDate);
      if (total === 13) return { 'I-CHAT': 7, 'LAYANAN DM': 2, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 0, INBOUND: 3, EMAIL: 0, OUTBOND: 0 };
      if (total === 10) return { 'I-CHAT': 4, 'LAYANAN DM': 1, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 1, INBOUND: 2, EMAIL: 1, OUTBOND: 0 };
      if (total === 15) return { 'I-CHAT': 6, 'LAYANAN DM': 2, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 1, INBOUND: 3, EMAIL: 1, OUTBOND: 1 };
      if (total === 20) return { 'I-CHAT': 8, 'LAYANAN DM': 3, 'COMMENT INSTAGRAM': 2, 'GOOGLE PLAY': 1, INBOUND: 4, EMAIL: 1, OUTBOND: 1 };
      if (total === 25) return { 'I-CHAT': 10, 'LAYANAN DM': 3, 'COMMENT INSTAGRAM': 3, 'GOOGLE PLAY': 2, INBOUND: 4, EMAIL: 2, OUTBOND: 1 };
    }

    const result = {};
    let allocated = 0;
    services.forEach((s, idx) => {
      if (idx === services.length - 1) {
        result[s] = Math.max(0, total - allocated);
      } else {
        const alloc = Math.max(0, Math.round(((Number(normalizedCur?.[s]) || 0) / curTotal) * total));
        result[s] = alloc;
        allocated += alloc;
      }
    });
    return result;
  };

  // Kustomisasi Komposisi & Auto-Distribusi Harian (Benar-benar dapat dicustom independen sesuai kebutuhan)
  const handleCompositionChange = (category, value) => {
    const val = Math.max(0, parseInt(value, 10) || 0);
    setDailyComposition(prev => ({
      ...prev,
      [category]: val
    }));
  };

  const handleStepComposition = (category, delta) => {
    setDailyComposition(prev => ({
      ...prev,
      [category]: Math.max(0, (Number(prev[category]) || 0) + delta)
    }));
  };

  const handleServiceChange = (service, value) => {
    const val = Math.max(0, parseInt(value, 10) || 0);
    setDailyServiceComposition(prev => ({
      ...prev,
      [service]: val
    }));
  };

  const handleStepService = (service, delta) => {
    setDailyServiceComposition(prev => ({
      ...prev,
      [service]: Math.max(0, (Number(prev[service]) || 0) + delta)
    }));
  };

  const handleApplyPresetQuota = async (presetTotal) => {
    let newComp = { INFORMASI: 6, GANGGUAN: 2, KELUHAN: 6, PERMOHONAN: 0 };
    let newSvc = getDefaultDailyServiceForDate(dailyTargetDate);

    if (presetTotal === 14) {
      newComp = { INFORMASI: 6, GANGGUAN: 2, KELUHAN: 6, PERMOHONAN: 0 };
      newSvc = getDefaultDailyServiceForDate(dailyTargetDate);
    } else if (presetTotal === 13) {
      newComp = { INFORMASI: 6, GANGGUAN: 1, KELUHAN: 6, PERMOHONAN: 0 };
      newSvc = { 'I-CHAT': 7, 'LAYANAN DM': 2, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 0, INBOUND: 3, EMAIL: 0, OUTBOND: 0 };
    } else if (presetTotal === 10) {
      newComp = { INFORMASI: 4, GANGGUAN: 2, KELUHAN: 4, PERMOHONAN: 0 };
      newSvc = { 'I-CHAT': 4, 'LAYANAN DM': 1, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 1, INBOUND: 2, EMAIL: 1, OUTBOND: 0 };
    } else if (presetTotal === 15) {
      newComp = { INFORMASI: 4, GANGGUAN: 5, KELUHAN: 5, PERMOHONAN: 1 };
      newSvc = { 'I-CHAT': 6, 'LAYANAN DM': 2, 'COMMENT INSTAGRAM': 1, 'GOOGLE PLAY': 1, INBOUND: 3, EMAIL: 1, OUTBOND: 1 };
    } else if (presetTotal === 20) {
      newComp = { INFORMASI: 6, GANGGUAN: 7, KELUHAN: 6, PERMOHONAN: 1 };
      newSvc = { 'I-CHAT': 8, 'LAYANAN DM': 3, 'COMMENT INSTAGRAM': 2, 'GOOGLE PLAY': 1, INBOUND: 4, EMAIL: 1, OUTBOND: 1 };
    } else if (presetTotal === 25) {
      newComp = { INFORMASI: 8, GANGGUAN: 9, KELUHAN: 7, PERMOHONAN: 1 };
      newSvc = { 'I-CHAT': 10, 'LAYANAN DM': 3, 'COMMENT INSTAGRAM': 3, 'GOOGLE PLAY': 2, INBOUND: 4, EMAIL: 2, OUTBOND: 1 };
    }

    setDailyComposition(newComp);
    setDailyServiceComposition(newSvc);
    try {
      localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(newComp));
      localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(newSvc));
      await api.saveSamplingComposition(selectedMonth, newComp, newSvc, selectedSubCategories, getCompExtraOptions());
      showToast(presetTotal === 14
        ? 'Skema Formula 2027 (14/Hari: 4 Kanal iChat Digilive All + Inbound/Email/Outbound Call; Tanpa Back Office) diterapkan.'
        : `Preset kuota ${presetTotal} tiket/QA (Formula 2027) diterapkan & tersimpan.`);
    } catch (e) {
      showToast(`Preset kuota ${presetTotal} tiket/QA diterapkan.`);
    }
  };

  const handleResetCompositionToDefault = async () => {
    const standardComp = {
      INFORMASI: 6,
      GANGGUAN: 2,
      KELUHAN: 6,
      PERMOHONAN: 0
    };
    const standardSvc = getDefaultDailyServiceForDate(dailyTargetDate);
    setDailyComposition(standardComp);
    setDailyServiceComposition(standardSvc);
    try {
      localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(standardComp));
      localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(standardSvc));
      await api.saveSamplingComposition(selectedMonth, standardComp, standardSvc, selectedSubCategories, getCompExtraOptions());
    } catch (e) { }
    showToast('Komposisi harian dikembalikan ke Standar Formula 2027 (14 Bucket: I-Chat, Layanan DM, Comment IG, Google Play + Non-Digilive).');
  };

  const handleExecuteDailyDistribution = async (e) => {
    if (e) e.preventDefault();
    if (dailyTotalPerQa <= 0) {
      showToast('Total kuota harian per QA harus minimal 1 tiket', 'error');
      return;
    }

    setDistributingDaily(true);
    try {
      // 1. Explicitly persist chosen composition & filter settings to database first
      try {
        await api.saveSamplingComposition(selectedMonth, dailyComposition, dailyServiceComposition, selectedSubCategories, getCompExtraOptions());
        localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(dailyComposition));
        localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(dailyServiceComposition));
        localStorage.setItem(`digiqa_selected_subs_${selectedMonth}`, JSON.stringify(selectedSubCategories));
        localStorage.setItem(`digiqa_strict_sub_${selectedMonth}`, strictSubCategory ? '1' : '0');
        localStorage.setItem(`digiqa_respect_svc_in_cat_${selectedMonth}`, respectServiceInCategory ? '1' : '0');
        localStorage.setItem(`digiqa_strict_cluster_${selectedMonth}`, strictCluster ? '1' : '0');
      } catch (saveErr) {
        console.warn('Pre-distribution save composition warning:', saveErr);
      }

      const activeDistMode = compositionTab === 'non_achieve' ? 'kategori' : compositionTab;
      const res = await api.distributeDailySampling(selectedMonth, {
        target_date: dailyTargetDate,
        clear_existing: dailyClearExisting,
        release_uncompleted_lock: dailyClearExisting && dailyReleaseUncompletedLock,
        category_targets: dailyComposition,
        service_targets: dailyServiceComposition,
        active_mode: activeDistMode,
        selected_sub_categories: selectedSubCategories,
        strict_sub_category: strictSubCategory,
        respect_service_targets: activeDistMode === 'layanan' ? true : respectServiceInCategory,
        strict_cluster: strictCluster,
        weekly_cso_mode: 1,
        qa_exceptions: qaExceptionsInDist,
      });
      if (res?.success) {
        if (res.data?.allocated_sub_categories) {
          setLastDistSummary({
            target_date: res.data.target_date || dailyTargetDate,
            total_inserted: res.data.total_inserted || 0,
            selected_sub_categories: normalizeSubCatMap(res.data.selected_sub_categories || selectedSubCategories),
            allocated_sub_categories: res.data.allocated_sub_categories,
            category_targets: res.data.category_targets || dailyComposition,
          });
        }
        showToast(res.message || `Distribusi harian (${dailyTotalPerQa} tiket/QA) berhasil.`);
        setShowDailyDistModal(false);
        fetchBucketTickets(1);
        if (activeTab === 'target_breakdown') {
          fetchSiteSummary();
          fetchCsoTargets();
        } else if (activeTab === 'sub_category_report') {
          fetchSubCategoryReport(true);
          fetchCsoClusters(true);
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Distribusi harian gagal.', 'error');
      }
    } catch (err) {
      showToast(err.response?.data?.message || err.message || 'Distribusi harian gagal.', 'error');
    } finally {
      setDistributingDaily(false);
    }
  };

  // Fetch Quota Requests from QA
  const fetchPendingQuotaRequests = async () => {
    setLoadingQuotaRequests(true);
    try {
      const res = await api.getSamplingQuotaRequests(selectedMonth);
      if (res?.success) {
        setPendingQuotaRequests(res.data || []);
      }
    } catch (e) {
      console.error('Error fetching quota requests:', e);
    } finally {
      setLoadingQuotaRequests(false);
    }
  };

  // Fetch Evaluators Deficit & Category Balance Analysis
  const fetchDeficitAnalysis = async (targetEvaluator = null) => {
    setLoadingDeficitAnalysis(true);
    try {
      const res = await api.getExtraQuotaDeficitAnalysis(
        selectedMonth,
        targetEvaluator || extraQuotaTargetQa || undefined,
        dailyTargetDate || undefined
      );
      const payload = res?.data || (res?.success ? res : null);
      if (payload) {
        setDeficitAnalysis(payload);
      }
    } catch (e) {
      console.error('Error fetching extra quota deficit analysis:', e);
    } finally {
      setLoadingDeficitAnalysis(false);
    }
  };

  const handleToggleCategory = (catId) => {
    if (catId === 'all') {
      setExtraQuotaCategories(['all']);
      setExtraQuotaCategory('all');
      setExtraQuotaReason('Penambahan kuota sampling harian / mitigasi backlog');
      return;
    }
    setExtraQuotaCategories((prev) => {
      let next;
      if (prev.includes('all')) {
        next = [catId];
      } else if (prev.includes(catId)) {
        next = prev.filter((c) => c !== catId);
        if (next.length === 0) next = ['all'];
      } else {
        next = [...prev, catId];
      }
      const isAll = next.includes('all') || next.length === 0;
      setExtraQuotaCategory(isAll ? 'all' : next.join(','));
      if (isAll) {
        setExtraQuotaReason('Penambahan kuota sampling harian / mitigasi backlog');
      } else {
        setExtraQuotaReason(`Pengganti tiket dummy / mitigasi sampling multi-kategori: ${next.join(', ')}`);
      }
      // Auto-sesuaikan kuota minimal agar setiap kategori terpilih minimal mendapatkan 1 tiket
      if (!isAll && next.length > 1) {
        setExtraQuotaCount((prevCount) => {
          const current = parseInt(prevCount, 10) || 1;
          return current < next.length ? next.length : current;
        });
      }
      return next;
    });
  };

  const handleSelectTargetQa = (qaName) => {
    setExtraQuotaTargetQa(qaName);
    if (!qaName) return;
    const matched = deficitAnalysis?.evaluators?.find(
      (e) => e.evaluator_name?.toUpperCase() === qaName?.toUpperCase()
    );
    if (matched && matched.is_deficit && matched.recommended_category) {
      setExtraQuotaCategory(matched.recommended_category);
      setExtraQuotaCategories([matched.recommended_category]);
      setExtraQuotaCount(matched.recommended_count || matched.deficit_count || 1);
      setExtraQuotaReason(
        `Auto-mitigasi penyeimbangan: tambah +${matched.recommended_count || matched.deficit_count} tiket ${matched.recommended_category} (saat ini ${matched.total_today}/${matched.target_today})`
      );
    }
  };

  const handleApplyDeficitMitigation = (evaluatorItem) => {
    if (!evaluatorItem) return;
    setExtraQuotaTargetQa(evaluatorItem.evaluator_name);
    if (evaluatorItem.recommended_category) {
      setExtraQuotaCategory(evaluatorItem.recommended_category);
      setExtraQuotaCategories([evaluatorItem.recommended_category]);
      setExtraQuotaCount(evaluatorItem.recommended_count || evaluatorItem.deficit_count || 1);
      setExtraQuotaReason(
        `Auto-mitigasi penyeimbangan: tambah +${evaluatorItem.recommended_count || evaluatorItem.deficit_count} tiket ${evaluatorItem.recommended_category} (saat ini ${evaluatorItem.total_today}/${evaluatorItem.target_today})`
      );
    }
  };

  // Grant Extra Quota (SPV Access - 1 Day Expiration)
  const handleGrantExtraQuotaSubmit = async (e) => {
    if (e) e.preventDefault();
    setGrantingQuota(true);
    try {
      const isAll = extraQuotaCategories.includes('all') || extraQuotaCategories.length === 0;
      const res = await api.grantExtraQuota({
        period: selectedMonth,
        evaluator_name: extraQuotaTargetQa,
        extra_count: parseInt(extraQuotaCount, 10) || 1,
        categories: isAll ? [] : extraQuotaCategories,
        category: isAll ? undefined : extraQuotaCategories.join(','),
        reason: extraQuotaReason,
        target_date: dailyTargetDate
      });
      if (res?.success) {
        const catLabel = !isAll ? ` kategori ${extraQuotaCategories.join(' & ')}` : '';
        showToast(res?.message || `+${extraQuotaCount} tiket${catLabel} untuk ${extraQuotaTargetQa} berhasil ditambahkan.`);
        setShowExtraQuotaModal(false);
        fetchBucketTickets(1);
        fetchPendingQuotaRequests();
        fetchDeficitAnalysis();
        fetchMonitoringData(true);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menambah kuota.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal menambah kuota.', 'error');
    } finally {
      setGrantingQuota(false);
    }
  };

  // Approve Quota Request from QA
  const handleApproveQuotaRequest = async (req) => {
    setGrantingQuota(true);
    try {
      const res = await api.grantExtraQuota({
        period: selectedMonth,
        evaluator_name: req.evaluator_name,
        extra_count: req.requested_count || 10,
        reason: req.reason || 'Persetujuan SPV atas permintaan kuota QA',
        quota_request_id: req.id,
        target_date: dailyTargetDate
      });
      if (res?.success) {
        showToast(`Kuota QA ${req.evaluator_name} (+${req.requested_count} tiket) disetujui.`);
        fetchPendingQuotaRequests();
        fetchBucketTickets(1);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menyetujui kuota.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal menyetujui kuota.', 'error');
    } finally {
      setGrantingQuota(false);
    }
  };

  // Selection Handlers (Multi-Select Recall)
  const toggleSelectAll = (checked) => {
    if (checked && bucketData?.data) {
      setSelectedTicketIds(bucketData.data.map(t => t.id));
    } else {
      setSelectedTicketIds([]);
    }
  };

  const toggleSelectTicket = (id) => {
    setSelectedTicketIds(prev =>
      prev.includes(id) ? prev.filter(item => item !== id) : [...prev, id]
    );
  };

  const handleDeleteSingleTicket = async (ticket) => {
    const ok = await showConfirm({
      title: 'Tarik Tiket Sampling',
      message: `Tarik / Hapus tiket #${ticket.ticket_id || ticket.id} dari antrean sampling QA?`,
      type: 'warning',
      confirmText: 'Ya, Tarik Tiket',
    });
    if (!ok) return;
    setDeletingTicketId(ticket.id);
    try {
      const res = await api.deleteSamplingAssignment(ticket.id);
      if (res?.success) {
        showToast(res.message || `Tiket #${ticket.ticket_id} berhasil ditarik.`);
        setSelectedTicketIds(prev => prev.filter(id => id !== ticket.id));
        fetchBucketTickets(bucketPage);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menarik tiket', 'error');
      }
    } catch (e) {
      showToast('Gagal menarik tiket', 'error');
    } finally {
      setDeletingTicketId(null);
    }
  };

  const handleBulkDeleteSelected = async () => {
    if (selectedTicketIds.length === 0) return;
    const ok = await showConfirm({
      title: 'Tarik Tiket Terpilih',
      message: `Yakin ingin menarik / menghapus ${selectedTicketIds.length} tiket terpilih dari antrean sampling?`,
      type: 'warning',
      confirmText: `Tarik ${selectedTicketIds.length} Tiket`,
    });
    if (!ok) return;
    setSubmittingAction(true);
    try {
      const res = await api.bulkDeleteSamplingAssignments(selectedTicketIds);
      if (res?.success) {
        showToast(res.message || `${selectedTicketIds.length} tiket terpilih berhasil ditarik.`);
        setSelectedTicketIds([]);
        fetchBucketTickets(bucketPage);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menarik tiket terpilih', 'error');
      }
    } catch (e) {
      showToast('Gagal menarik tiket terpilih', 'error');
    } finally {
      setSubmittingAction(false);
    }
  };

  const fetchImportBatches = async () => {
    setLoadingBatches(true);
    try {
      const res = await api.getSamplingImportBatches(selectedMonth);
      if (res?.success) {
        setImportBatchesList(res.data || []);
      }
    } catch (e) {
      console.error('Error fetching import batches:', e);
    } finally {
      setLoadingBatches(false);
    }
  };

  const handleRecallQueueSubmit = async (e) => {
    e.preventDefault();
    let confirmTitle = 'Konfirmasi Penarikan Tiket';
    let confirmMsg = 'Konfirmasi penarikan tiket sampling?';
    let confirmType = 'warning';
    const stickyNote = recallReleaseUncompletedLock
      ? '\n\n⚠️ Opsi Buka Kunci Slot aktif: CSO dari tiket non-COMPLETED yang ditarik akan kembali menjadi 0 agar dapat didistribusi ulang (tiket COMPLETED tetap 1).'
      : '\n\n🔒 Perlindungan Target CSO Aktif: Nama CSO yang sudah terisi slot Target 1 / Target 2 tetap MELEKAT (tidak reset ke 0).';
    if (recallMode === 'assigned_only') {
      confirmMsg = `Tarik tiket yang belum dinilai (ASSIGNED / IN PROGRESS) dari antrean QA? Tiket yang sudah dinilai (COMPLETED) tetap aman.${stickyNote}`;
    } else if (recallMode === 'all_sampling') {
      confirmMsg = `Kosongkan antrean sampling yang belum dinilai periode ${selectedMonth}? Tiket yang sudah selesai dinilai (COMPLETED) tetap aman dan utuh.${stickyNote}`;
      confirmType = 'warning';
    } else if (recallMode === 'wipe_imported_data') {
      confirmTitle = 'Konfirmasi Pembersihan Cadangan';
      confirmMsg = `Tarik antrean belum dinilai dan bersihkan pool cadangan mentah impor periode ${selectedMonth}? Histori pengerjaan QA (COMPLETED) dijamin 100% aman dan terlindungi.${stickyNote}`;
      confirmType = 'warning';
    }
    const ok = await showConfirm({
      title: confirmTitle,
      message: confirmMsg,
      type: confirmType,
      confirmText: 'Ya, Lanjutkan',
    });
    if (!ok) return;

    setRecallingQueue(true);
    try {
      const res = await api.recallSamplingBucket({
        period: selectedMonth,
        mode: recallMode,
        channel: recallChannel,
        evaluator: recallEvaluator,
        release_uncompleted_lock: recallReleaseUncompletedLock,
      });
      if (res?.success) {
        showToast(res.message || 'Data antrean berhasil ditarik.');
        setRecallModalOpen(false);
        setSelectedTicketIds([]);
        fetchBucketTickets(1);
        if (activeTab === 'target_breakdown') {
          fetchSiteSummary();
          fetchCsoTargets();
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menarik antrean.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal menarik antrean.', 'error');
    } finally {
      setRecallingQueue(false);
    }
  };

  const handleRollbackBatch = async (batch) => {
    const ok = await showConfirm({
      title: 'Rollback Berkas Impor',
      message: `Yakin ingin menarik / me-rollback berkas "${batch.file_name}"?\n\nSeluruh data raw asesmen dan penugasan tiket sampling (${batch.assessment_count || 0} asesmen) yang berasal dari berkas ini akan dihapus bersih.`,
      type: 'danger',
      confirmText: 'Rollback & Hapus Data',
    });
    if (!ok) return;
    setRollingBackBatchId(batch.id);
    try {
      const res = await api.rollbackSamplingBatch(batch.id, selectedMonth);
      if (res?.success) {
        showToast(res.message || `Berkas ${batch.file_name} di-rollback.`);
        fetchImportBatches();
        fetchBucketTickets(1);
        if (activeTab === 'target_breakdown') {
          fetchSiteSummary();
          fetchCsoTargets();
        }
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal rollback berkas.', 'error');
      }
    } catch (e) {
      showToast(e.response?.data?.message || e.message || 'Gagal rollback berkas.', 'error');
    } finally {
      setRollingBackBatchId(null);
    }
  };

  const handleClearBucket = async () => {
    const ok = await showConfirm({
      title: 'Kosongkan Antrian Sampling',
      message: 'Kosongkan semua antrian tiket sampling di bucket?\n\nStatus antrian akan kembali bersih (0 tiket).',
      type: 'danger',
      confirmText: 'Kosongkan Antrian',
    });
    if (!ok) return;
    try {
      const res = await api.clearSamplingBucket(selectedMonth);
      if (res?.success) {
        showToast(res.message || 'Antrian tiket sampling berhasil dikosongkan!');
        setSelectedTicketIds([]);
        fetchBucketTickets(1);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal mengosongkan antrian', 'error');
      }
    } catch (e) {
      showToast('Gagal mengosongkan antrian', 'error');
    }
  };

  const handleStartTicket = async (ticketId) => {
    try {
      const res = await api.startSamplingAssignment(ticketId);
      if (res?.success) {
        showToast(`Tiket #${res.data?.ticket_id || ticketId} mulai dinilai.`);
        fetchBucketTickets(bucketPage);
      }
    } catch (e) {
      showToast('Gagal memulai penilaian tiket', 'error');
    }
  };

  const handleOpenCompleteModal = (ticket) => {
    setCompleteForm({
      score_ca: ticket.score_ca !== null && ticket.score_ca !== undefined ? ticket.score_ca : 85,
      fcr: ticket.fcr || 'YA',
      notes: ''
    });
    setActionModal({ type: 'complete', ticket });
  };

  const handleCompleteSubmit = async (e) => {
    e.preventDefault();
    if (!actionModal?.ticket) return;
    setSubmittingAction(true);
    try {
      const res = await api.completeSamplingAssignment(actionModal.ticket.id, completeForm);
      if (res?.success) {
        showToast(`Penilaian tiket #${actionModal.ticket.ticket_id} berhasil diselesaikan!`);
        setActionModal(null);
        fetchBucketTickets(bucketPage);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal menyimpan penilaian tiket', 'error');
      }
    } catch (e) {
      showToast('Gagal menyimpan penilaian tiket', 'error');
    } finally {
      setSubmittingAction(false);
    }
  };

  const handleSkipSubmit = async (e) => {
    e.preventDefault();
    if (!actionModal?.ticket) return;
    const finalReason = skipReason === 'Lainnya' ? customSkipReason : skipReason;
    if (!finalReason) {
      showToast('Harap pilih atau masukkan alasan skip', 'error');
      return;
    }
    setSubmittingAction(true);
    try {
      const res = await api.skipSamplingAssignment(actionModal.ticket.id, finalReason);
      if (res?.success) {
        showToast(`Tiket #${actionModal.ticket.ticket_id} telah dilewati (SKIPPED).`);
        setActionModal(null);
        fetchBucketTickets(bucketPage);
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal melewati tiket', 'error');
      }
    } catch (e) {
      showToast('Gagal melewati tiket', 'error');
    } finally {
      setSubmittingAction(false);
    }
  };

  const handleReassignSubmit = async (e) => {
    e.preventDefault();
    if (!actionModal?.ticket) return;
    if (!reassignForm.to_evaluator) {
      showToast('Pilih evaluator tujuan', 'error');
      return;
    }
    setSubmittingAction(true);
    try {
      const res = await api.reassignSamplingAssignment(actionModal.ticket.id, reassignForm);
      if (res?.success) {
        showToast(`Tiket #${actionModal.ticket.ticket_id} berhasil dipindahkan ke ${reassignForm.to_evaluator}`);
        setActionModal(null);
        fetchBucketTickets(bucketPage);
        fetchReassignmentLogs();
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
      } else {
        showToast(res?.message || 'Gagal memindahkan tiket', 'error');
      }
    } catch (e) {
      showToast('Gagal memindahkan tiket', 'error');
    } finally {
      setSubmittingAction(false);
    }
  };

  // -------------------------------------------------------------------------
  // Excel File Parsing & Direct Import Logic (Supports QSF & ListTicketingRetail)
  // -------------------------------------------------------------------------

  const RETAIL_TICKET_HEADERS = [
    'idtiket', 'idpelanggan', 'idinsiden', 'namapelanggan', 'sidbaru', 'sidlama', 'idpln',
    'namakelompok', 'namakondisi', 'namasbu', 'namakp', 'telepon', 'namapelapor', 'isilaporan',
    'tanggapan', 'status', 'waktugangguan', 'penerimalaporan', 'produk', 'posisitiket', 'idolt',
    'brandolt', 'idsplitter', 'penyebab', 'penyebabdetail', 'namamitra', 'petugaslapangan',
    'tipetiket', 'laporanberulang', 'gangguanke', 'namasumber', 'segmenicon', 'waktulapor',
    'waktulaporanselesai', 'durasilaporan', 'durasilaporanmenit', 'waktugangguan',
    'waktugangguanselesai', 'durasigangguan', 'durasigangguanmenit', 'durasistopclock',
    'durasigangguaminusstopclock', 'endcustomer', 'durasistopclockpelanggan',
    'durasigangguanminusstopclockpelanggan', 'keteranganclose', 'segmenpelanggan', 'bandwidth',
    'lastkomen', 'latlongpelanggan', 'provinsipelanggan', 'kabupatenpelanggan',
    'kecamatanpelanggan', 'kelurahanpelanggan', 'latlongsplitter', 'provinsisplitter',
    'kabupatensplitter', 'kecamatansplitter', 'kelurahansplitter', 'vip', 'tanggalinsiden',
    'tanggalsendnoc'
  ];

  const handleDownloadRetailTemplate = () => {
    const ws = XLSX.utils.aoa_to_sheet([RETAIL_TICKET_HEADERS]);
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'ListTicketingRetail');
    XLSX.writeFile(wb, 'Template_ListTicketingRetail_Kosong_62_Kolom.xlsx');
    showToast('Template Excel Kosong (62 Kolom CRM Ticketing Retail) berhasil diunduh!');
  };

  const handleExportQABucketExcel = async () => {
    try {
      showToast('Menyiapkan berkas ekspor antrean sampling QA...');
      const res = await api.getSamplingBucketTickets({
        period: selectedMonth,
        evaluator: selectedBucketQa === 'all' ? '' : selectedBucketQa,
        status: bucketStatusFilter === 'all' ? '' : bucketStatusFilter,
        type: bucketTypeFilter === 'all' ? '' : bucketTypeFilter,
        channel: bucketChannelFilter === 'all' ? '' : bucketChannelFilter,
        category: bucketCategoryFilter === 'all' ? '' : bucketCategoryFilter,
        search: bucketSearch,
        per_page: 5000
      });

      const ticketsToExport = res?.data || bucketData?.data || [];
      if (ticketsToExport.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket dalam antrean untuk diekspor.', type: 'warning' });
        return;
      }

      const rows = ticketsToExport.map((t, idx) => {
        const meta = getTicketSourceMetadata(t);
        return {
          'No': idx + 1,
          'ID Tiket iCRM (Primary)': t.ticket_id || meta.icrmId || '-',
          'Asal Tarikan': meta.source === 'ICHAT' ? 'iChat (Digilive All)' : 'iCRM (Non-Digilive)',
          'Sub-Layanan iChat': meta.ichatSubService || '-',
          'ID Tiket iChat (Ref)': meta.ichatId || '-',
          'Tipe Pelanggan': meta.isPelanggan ? 'Pelanggan' : 'Non-Pelanggan',
          'ID Pelanggan (IDPEL)': meta.idpel || t.customer_idpel || '-',
          'Tgl Interaksi': t.transaction_at || '-',
          'Kanal / Saluran': t.channel || '-',
          'Nama CSO': t.agent_name || '-',
          'NIK CSO': t.agent_nik || '-',
          'Site': t.site_name || 'Semarang',
          'Kategori': t.category_name || '-',
          'Sub Kategori': t.sub_category_name || '-',
          'Pelanggan': t.customer_name || '-',
          'QA Evaluator': t.evaluator_name || '-',
          'Jenis Kuota': t.assignment_type === 'MANDATORY' ? 'Wajib (Mandatory)' : 'Tambahan (Additional)',
          'Status': t.status_label || t.status || 'BELUM DICEK',
          'Tgl Ditugaskan': t.assigned_date_formatted || t.assigned_at || '-',
          'SLA Berlaku': t.sla_remaining_days || 'Aktif',
          'Skor CA': t.score_ca !== null && t.score_ca !== undefined ? t.score_ca : '-',
          'FCR': t.fcr || '-',
          'Catatan / Note': t.summary || t.notes || '-'
        };
      });

      const wb = XLSX.utils.book_new();
      const ws = XLSX.utils.json_to_sheet(rows);
      ws['!cols'] = [
        { wch: 6 }, { wch: 18 }, { wch: 18 }, { wch: 22 }, { wch: 14 },
        { wch: 28 }, { wch: 18 }, { wch: 12 }, { wch: 16 }, { wch: 20 },
        { wch: 24 }, { wch: 24 }, { wch: 20 }, { wch: 16 }, { wch: 16 },
        { wch: 14 }, { wch: 10 }, { wch: 8 }, { wch: 35 }
      ];
      XLSX.utils.book_append_sheet(wb, ws, 'Antrean_Sampling_QA');

      const fileName = `DigiQA_Antrean_Sampling_${selectedMonth}_${new Date().toISOString().slice(0, 10)}.xlsx`;
      XLSX.writeFile(wb, fileName);
      showToast(`✓ Berhasil mengunduh ${rows.length} tiket sampling ke Excel!`);
    } catch (e) {
      console.error('Export error:', e);
      showToast('Gagal mengekspor data ke Excel', 'error');
    }
  };

  const handleExportCsoMatrixExcel = () => {
    try {
      const dataToExport = filteredCsoMatrix.length > 0 ? filteredCsoMatrix : csoMatrix;
      if (!dataToExport || dataToExport.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada data matriks CSO untuk diekspor.', type: 'warning' });
        return;
      }

      const rows = dataToExport.map((cso, idx) => {
        const t1Quota = cso.target_1_quota ?? 1;
        const t1Slot = cso.target_1_slot ?? 0;
        const t1Actual = cso.target_1_actual ?? 0;
        const t2Quota = cso.target_2_quota ?? 1;
        const t2Slot = cso.target_2_slot ?? 0;
        const t2Actual = cso.target_2_actual ?? 0;
        const targetSessions = cso.target_sessions ?? cso.target_sampling ?? (t1Quota + t2Quota);
        const completedSessions = cso.completed_sessions ?? cso.actual_sampling ?? (t1Actual + t2Actual);
        const slotTotal = cso.slot_sampling ?? (t1Slot + t2Slot);
        const achievementPct = targetSessions > 0
          ? Math.round((slotTotal / targetSessions) * 100)
          : (cso.achievement_pct ? Math.round(cso.achievement_pct) : 0);
        const avgCaText = (cso.avg_score_ca !== null && cso.avg_score_ca !== undefined)
          ? cso.avg_score_ca
          : (cso.avg_ca !== null && cso.avg_ca !== undefined ? cso.avg_ca : '-');
        const statusText = cso.status || (completedSessions >= targetSessions ? 'COMPLETED' : (slotTotal > 0 ? 'TERISI' : 'BELUM (0)'));

        return {
          'No': idx + 1,
          'Nama CSO': cso.agent_name || '-',
          'NIK CSO': cso.nik || '-',
          'Grup Layanan': cso.service_group || '-',
          'Kelompok': 'Under-Team Q-Apps (2x/CSO)',
          'Kanal / Saluran': cso.channel || 'Inbound',
          'Target 1 (Tgl 1-15) Slot': `${t1Slot}/${t1Quota}`,
          'S.1 (Kunci SPV Digilive)': ['DIGILIVE', 'SOCMED'].includes(String(cso.channel || '').toUpperCase()) ? (cso.s1_locked_service || 'ALL') : '-',
          'Target 1 Selesai': t1Actual,
          'Target 1 Lock': cso.target_1_locked ? 'MELEKAT' : '-',
          'Target 2 (Tgl 16-Akhir) Slot': `${t2Slot}/${t2Quota}`,
          'S.2 (Kunci SPV Digilive)': ['DIGILIVE', 'SOCMED'].includes(String(cso.channel || '').toUpperCase()) ? (cso.s2_locked_service || 'ALL') : '-',
          'Target 2 Selesai': t2Actual,
          'Target 2 Lock': cso.target_2_locked ? 'MELEKAT' : '-',
          'Total Slot Terisi': `${slotTotal}/${targetSessions}`,
          'Realisasi Selesai (Sesi)': completedSessions,
          'Pencapaian Slot (%)': `${achievementPct}%`,
          'Rata-Rata CA (%)': avgCaText,
          'Status Sampling': statusText,
          'Periode': selectedMonth
        };
      });

      const wb = XLSX.utils.book_new();
      const ws = XLSX.utils.json_to_sheet(rows);
      ws['!cols'] = [
        { wch: 6 }, { wch: 28 }, { wch: 18 }, { wch: 16 }, { wch: 24 }, { wch: 16 },
        { wch: 20 }, { wch: 22 }, { wch: 14 }, { wch: 14 }, { wch: 22 }, { wch: 22 }, { wch: 14 }, { wch: 14 },
        { wch: 16 }, { wch: 18 }, { wch: 16 }, { wch: 16 }, { wch: 16 }, { wch: 12 }
      ];
      XLSX.utils.book_append_sheet(wb, ws, 'Matriks_Sampling_CSO');
      const fileName = `DigiQA_Matriks_Sampling_CSO_${selectedMonth}_${new Date().toISOString().slice(0, 10)}.xlsx`;
      XLSX.writeFile(wb, fileName);
      showToast(`✓ Berhasil mengunduh ${rows.length} data Matriks CSO ke Excel!`);
    } catch (e) {
      console.error('Export CSO matrix error:', e);
      showToast('Gagal mengekspor Matriks CSO ke Excel', 'error');
    }
  };

  const handleExportAbandonedExcel = () => {
    try {
      const tickets = monitoringData?.abandoned_tickets || [];
      if (tickets.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada tiket abandoned pada periode ini.', type: 'info' });
        return;
      }

      const rows = tickets.map((t, idx) => ({
        'No': idx + 1,
        'ID Tiket': t.ticket_id || '-',
        'QA Evaluator': t.evaluator_name || '-',
        'Nama CSO': t.agent_name || '-',
        'NIK CSO': t.agent_nik || '-',
        'Site': t.agent_site || 'Semarang',
        'Saluran': t.channel || 'Inbound',
        'Kategori': t.category_name || '-',
        'Sub Kategori': t.sub_category_name || '-',
        'Tgl Ditugaskan': t.assigned_date_formatted || t.assigned_at || '-',
        'Tgl Abandoned': t.abandoned_time_display || t.abandoned_at || '-',
        'Hari Terbengkalai': `${t.days_unhandled || 7} hari`,
        'Alasan / Catatan': t.skip_reason || t.notes || 'Melewati batas waktu pengerjaan 7 hari SLA'
      }));

      const wb = XLSX.utils.book_new();
      const ws = XLSX.utils.json_to_sheet(rows);
      ws['!cols'] = [
        { wch: 6 }, { wch: 18 }, { wch: 24 }, { wch: 28 },
        { wch: 18 }, { wch: 14 }, { wch: 16 }, { wch: 18 },
        { wch: 16 }, { wch: 18 }, { wch: 18 }, { wch: 45 }
      ];
      XLSX.utils.book_append_sheet(wb, ws, 'Audit_Tiket_Abandoned');
      const fileName = `DigiQA_Audit_Tiket_Abandoned_${selectedMonth}_${new Date().toISOString().slice(0, 10)}.xlsx`;
      XLSX.writeFile(wb, fileName);
      showToast(`✓ Berhasil mengunduh ${rows.length} data tiket abandoned ke Excel!`);
    } catch (e) {
      console.error('Export abandoned error:', e);
      showToast('Gagal mengekspor data tiket abandoned ke Excel', 'error');
    }
  };

  const handleExportRosterExcel = () => {
    try {
      const rosterList = qaRosterData?.evaluators || [];
      if (rosterList.length === 0) {
        showAlert({ title: 'Tidak Ada Data', message: 'Tidak ada data jadwal/roster untuk diekspor.', type: 'info' });
        return;
      }

      const rows = rosterList.map((ev, idx) => ({
        'No': idx + 1,
        'Nama QA Evaluator': ev.evaluator_name || '-',
        'Shift Kerja': ev.shift || 'Normal',
        'Status Kesiapan': ev.duty_status_label || ev.duty_status || (ev.is_on_duty ? 'ON DUTY' : 'OFF DAY'),
        'Jam Ready': ev.ready_time ? `${ev.ready_time} WIB` : '-',
        'Jam End Shift': ev.end_shift_time ? `${ev.end_shift_time} WIB` : '-',
        'Tiket Ditugaskan Hari Ini': ev.today_assigned || 0,
        'Tiket Selesai Hari Ini': ev.today_completed || 0,
        'Total Tiket Bulan Ini': ev.total_distributed || 0,
        'Hari Kerja Bulan Ini': ev.total_duty_days || 0,
        'Penyelesaian Bulan Ini': `${ev.total_completed || 0} (${ev.completion_rate_pct || 0}%)`,
        'Catatan': ev.notes || '-'
      }));

      const wb = XLSX.utils.book_new();
      const ws = XLSX.utils.json_to_sheet(rows);
      ws['!cols'] = [
        { wch: 6 }, { wch: 28 }, { wch: 14 }, { wch: 20 },
        { wch: 14 }, { wch: 14 }, { wch: 24 }, { wch: 22 },
        { wch: 22 }, { wch: 20 }, { wch: 24 }, { wch: 30 }
      ];
      XLSX.utils.book_append_sheet(wb, ws, 'Jadwal_Kesiapan_QA');
      const fileName = `DigiQA_Jadwal_Kesiapan_QA_${selectedMonth}_${new Date().toISOString().slice(0, 10)}.xlsx`;
      XLSX.writeFile(wb, fileName);
      showToast(`✓ Berhasil mengunduh ${rows.length} data jadwal kesiapan QA ke Excel!`);
    } catch (e) {
      console.error('Export roster error:', e);
      showToast('Gagal mengekspor data roster ke Excel', 'error');
    }
  };

  // Helper standardisasi saluran (7 Canonical Channels)
  const resolveChannel = (raw = '') => {
    if (!raw) return 'Inbound';
    const u = String(raw).toUpperCase().trim();

    // 1. Email Outbound (Specific before generic Email)
    if (u.includes('EMAIL OUTBOUND') || u.includes('EMAIL OUTBOND') || u.includes('EMAIL_OUTBOUND') || u.includes('EMAIL_OUTBOND') || u.includes('OUTBOUND REGULER') || u.includes('OUTBOND REGULER')) {
      return 'Email Outbound';
    }

    // 2. Outbound Call (Specific before generic Inbound / Call)
    if (u.includes('OUTBOUND CALL') || u.includes('OUTBOND CALL') || u.includes('OUTBOUND_CALL') || u.includes('OUTBOND_CALL') || u === 'OUTBOUND' || u === 'OUTBOND' || u === 'OBC') {
      return 'Outbound Call';
    }

    // 2b. Penanda eksplisit iChat / MyIcon+ / Digilive SELALU menang atas kata Socmed (mis. "MyIcon+ WhatsApp")
    if (u.includes('MYICON') || u.includes('MY ICON') || u.includes('ICHAT') || u.includes('LIVE CHAT') || u.includes('LIVECHAT') || u.includes('DIGILIVE')) {
      return 'Digilive';
    }

    // 3. Socmed (WhatsApp, Instagram, Google Play, Social Media, Twitter, Facebook, Coster) - check before generic chat
    // Catatan: 'WA' & 'FB' wajib berdiri sebagai kata utuh agar tidak salah menangkap kata lain (mis. SWARA, JAWA, FEEDBACK)
    if (u.includes('WHATSAPP') || /\bWA\b/.test(u) || u.includes('INSTAGRAM') || u.includes('SOCMED') || u.includes('SOSMED') || u.includes('SOCIAL') || u.includes('GOOGLE PLAY') || u.includes('PLAYSTORE') || u.includes('PLAY STORE') || u.includes('TWITTER') || u.includes('FACEBOOK') || /\bFB\b/.test(u) || u.includes('COSTER') || u.includes('TIKTOK')) {
      return 'Socmed';
    }

    // 4. Back Office (Specific before generic)
    if (u.includes('BACK OFFICE') || u.includes('BACKOFFICE') || u.includes('ESKALASI') || u.includes('KETEPATAN ESKALASI BO') || u.includes('INTERNAL') || u.includes('SALES') || u === 'BO' || u.endsWith(' BO') || u.startsWith('BO ') || u.includes('SBU')) {
      return 'Back Office';
    }

    // 5. Digilive (Live Chat, Digilive, Webhook, Portal, Botika, My Icon+, PLN Mobile, Ngaoss, ichat, Chatbot)
    if (u.includes('DIGILIVE') || u.includes('LIVE CHAT') || u.includes('LIVECHAT') || u.includes('CHATBOT') || u.includes('BOTIKA') || u.includes('WEBHOOK') || u.includes('PORTAL') || u.includes('MY ICON') || u.includes('MYICON') || u.includes('PLN') || u.includes('NGAOSS') || u.includes('ICHAT') || u.includes('CHAT')) {
      return 'Digilive';
    }

    // 6. Email (Email Inbound)
    if (u.includes('EMAIL') || u.includes('MAIL')) {
      return 'Email';
    }

    // 7. Inbound Call (Voice, Phone, Retail)
    if (u === 'PHONE' || u.includes('INBOUND') || u.includes('INBOND') || u.includes('VOICE') || u.includes('CALL') || u.includes('RETAIL')) {
      return 'Inbound';
    }

    return 'Inbound';
  };

  const detectChannelFromFileName = (name = '', rows = null) => {
    const lower = name.toLowerCase();
    if (lower.includes('naker') || lower.includes('plotting') || lower.includes('database all naker') || lower.includes('databased all naker')) {
      return 'NAKER';
    }
    if (lower.includes('listticketing') || lower.includes('ticketingretail') || lower.includes('retail') || lower.includes('tarikan') || lower.includes('crm')) {
      return 'Auto';
    }
    if (lower.includes('email out') || lower.includes('email_out') || lower.includes('outbound email') || lower.includes('email outbond')) {
      return 'Email Outbound';
    }
    if (lower.includes('outbound call') || lower.includes('outbond call') || lower.includes('obc') || lower === 'outbound' || lower === 'outbond') {
      return 'Outbound Call';
    }
    if (lower.includes('socmed') || lower.includes('sosmed') || lower.includes('social') || lower.includes('instagram') || lower.includes('twitter') || lower.includes('facebook') || lower.includes('whatsapp') || lower.includes('google play') || lower.includes('coster')) {
      return 'Socmed';
    }
    if (lower.includes('digilive') || lower.includes('chat') || lower.includes('livechat') || lower.includes('botika') || lower.includes('webhook') || lower.includes('my icon') || lower.includes('pln')) {
      return 'Digilive';
    }
    if (lower.includes('backoffice') || lower.includes('back office') || lower.includes('bo') || lower.includes('eskalasi') || lower.includes('internal')) {
      return 'Back Office';
    }
    if (lower.includes('email') || lower.includes('em_') || lower.includes('mail')) {
      return 'Email';
    }
    if (lower.includes('inbound') || lower.includes('inbond') || lower.includes('voice') || lower.includes('call') || lower.includes('phone')) {
      return 'Inbound';
    }

    if (rows && rows.length > 0) {
      const r = rows[0];
      if ('idtiket' in r || 'penerimalaporan' in r || 'namasumber' in r) {
        return 'Auto';
      }
      if ('Ticket' in r && 'Handling' in r) {
        return 'Auto';
      }
      if ('ID SIP' in r || 'ID_SIP' in r || 'TEAM TL' in r || ('NAMA' in r && 'JK' in r)) return 'NAKER';
      const ca = (r['CA'] || r['Layanan'] || r['Saluran'] || r['namaSumber'] || '').toString();
      return resolveChannel(ca);
    }

    return 'Auto';
  };

  // Helper fleksibel untuk mengambil nilai kolom objek tanpa terpengaruh huruf besar/kecil atau karakter BOM
  const getRowVal = (row, candidates = []) => {
    if (!row) return '';
    // 1. Direct key match
    for (const c of candidates) {
      if (row[c] !== undefined && row[c] !== null && String(row[c]).trim() !== '') {
        return String(row[c]).trim();
      }
    }
    // 2. Case-insensitive and normalized key match
    const rowKeys = Object.keys(row);
    for (const c of candidates) {
      const cleanC = c.replace(/[^a-zA-Z0-9]/g, '').toLowerCase();
      const foundKey = rowKeys.find(k => k.replace(/[^a-zA-Z0-9]/g, '').toLowerCase() === cleanC);
      if (foundKey && row[foundKey] !== undefined && row[foundKey] !== null && String(row[foundKey]).trim() !== '') {
        return String(row[foundKey]).trim();
      }
    }
    return '';
  };

  // Helper untuk membersihkan prefix SMG / BO / CS / CSO dari nama Agent (Secondary Rule)
  const cleanSmgAgentName = (rawName = '') => {
    if (!rawName) return '';
    return String(rawName)
      .replace(/^(?:CSO?|BO|SMG|Smg|smg|Bo|bo|OB|IB|AS)(?:[\s.\-_]*(?:[0O]?[12]\b))?[\s.\-_]*/i, '')
      .replace(/^(?:0?2|O2)[\s.\-_]+/i, '')
      .replace(/\s+/g, ' ')
      .trim();
  };

  // Helper normalisasi ID Pelanggan (hapus .0, spasi, non-digit)
  const cleanIdpel = (val) => {
    if (!val) return '';
    let s = String(val).trim();
    if (s.endsWith('.0')) s = s.slice(0, -2);
    s = s.replace(/\.0+$/, '');
    if (/[A-Za-z]/.test(s)) {
      return extractIdpelFromText(s);
    }
    const digits = s.replace(/\D/g, '');
    if (!digits || digits.length < 6 || /^(?:0|62)8\d{6,}$/.test(digits)) return '';
    return digits;
  };

  // Normalisasi nomor telepon pelanggan (buang awalan +62 / 62 / 0 agar bisa dicocokkan lintas format)
  const cleanPhone = (val) => {
    if (!val) return '';
    let d = String(val).replace(/\.0+$/, '').replace(/\D/g, '');
    if (d.startsWith('62') && d.length >= 10) d = d.slice(2);
    if (d.startsWith('0') && d.length >= 9) d = d.slice(1);
    return (d.length >= 8 && d.length <= 13 && d.startsWith('8')) ? d : '';
  };

  // Konversi durasi HH:MM:SS / MM:SS / detik numerik / fraksi hari Excel ke total detik
  const parseDurationSeconds = (val) => {
    if (val === null || val === undefined || val === '' || val === '-') return null;
    if (typeof val === 'number') {
      if (val > 0 && val < 1) return Math.round(val * 86400);
      return Math.round(val);
    }
    const s = String(val).trim();
    if (!s || s === '-') return null;
    if (/^\d+(\.\d+)?$/.test(s)) {
      const f = parseFloat(s);
      return (f > 0 && f < 1 && s.includes('.')) ? Math.round(f * 86400) : Math.round(f);
    }
    const parts = s.split(':').map(p => parseInt(p.replace(/\D/g, ''), 10) || 0);
    if (parts.length === 3) return (parts[0] * 3600) + (parts[1] * 60) + parts[2];
    if (parts.length === 2) return (parts[0] * 60) + parts[1];
    const digits = s.replace(/\D/g, '');
    return digits ? parseInt(digits, 10) : null;
  };

  // Ekstrak IDPEL jika tersimpan di kolom nama pelanggan (misal: "151001022038 - Nengah Adi"), hindari nomor HP (08/628)
  const extractIdpelFromText = (text) => {
    if (!text) return '';
    const matches = String(text).match(/\b(\d{8,14})\b/g) || [];
    for (const m of matches) {
      if (!/^(?:0|62)8\d+$/.test(m)) return m;
    }
    return '';
  };

  // Helper normalisasi nama pelanggan menjadi kata-kata kunci
  const normalizeCustName = (rawName) => {
    if (!rawName) return '';
    let s = String(rawName).toUpperCase();
    s = s.replace(/\b\d{8,14}\b/g, ''); // Buang nomor IDPEL jika tercampur di nama
    s = s.replace(/[^A-Z0-9\s]/g, ' ');
    return s.replace(/\s+/g, ' ').trim();
  };

  const getCustWords = (rawName) => {
    const norm = normalizeCustName(rawName);
    if (!norm) return [];
    const STOP = ['KAK', 'IBU', 'BAPAK', 'PAK', 'BPK', 'MAS', 'MBAK', 'MBA', 'SDR', 'SDRA', 'MRS', 'MR', 'MS', 'USER', 'PELANGGAN', 'NON', 'PLN', 'ICONNET', 'MYICON', 'MY', 'VIP'];
    return norm.split(' ').filter(w => w.length >= 3 && !STOP.includes(w));
  };

  const isCustNameMatch = (words1, words2) => {
    if (!words1 || !words2 || words1.length === 0 || words2.length === 0) return false;
    const joined1 = words1.join(' ');
    const joined2 = words2.join(' ');
    if (joined1 === joined2) return true;
    if (joined1.length >= 6 && joined2.length >= 6 && (joined1.includes(joined2) || joined2.includes(joined1))) return true;
    const common = words1.filter(w => words2.includes(w));
    if (common.length >= 2) return true;
    // Izinkan match 1 kata (>= 4 huruf) ketika dikombinasikan dengan kecocokan CSO Agent & Tanggal pada caller
    if (common.length === 1 && common[0].length >= 4 && (words1.length === 1 || words2.length === 1 || words1[0] === words2[0])) {
      return true;
    }
    return false;
  };

  // Helper normalisasi nama CSO / Agent (buang prefix CSO.02, titik, underscore, spasi)
  const normalizeAgentName = (rawName) => {
    if (!rawName) return '';
    let s = cleanSmgAgentName(rawName).toUpperCase();
    return s.replace(/[^A-Z0-9]/g, '');
  };

  // Jarak edit terbatas (early-exit) untuk toleransi typo nama CSO (mis. MIFTAKHURROHMAH vs MIFTAHURROHMAH)
  const boundedEditDistance = (a, b, maxDist) => {
    if (Math.abs(a.length - b.length) > maxDist) return maxDist + 1;
    let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) {
      const cur = [i];
      let rowMin = i;
      for (let j = 1; j <= b.length; j++) {
        const cost = a[i - 1] === b[j - 1] ? 0 : 1;
        const v = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost);
        cur.push(v);
        if (v < rowMin) rowMin = v;
      }
      if (rowMin > maxDist) return maxDist + 1;
      prev = cur;
    }
    return prev[b.length];
  };

  // Helper token bersih kata nama agent untuk pencocokan First+Last
  const getAgentTokens = (rawName) => {
    const s = cleanSmgAgentName(rawName).toUpperCase().replace(/[^A-Z0-9\s]/g, ' ').replace(/\s+/g, ' ').trim();
    return s ? s.split(' ').filter(w => w.length >= 2) : [];
  };

  const isAgentNameMatch = (norm1, norm2) => {
    if (!norm1 || !norm2) return false;
    if (norm1 === norm2) return true;
    if (norm1.includes(norm2) || norm2.includes(norm1)) {
      const minLen = Math.min(norm1.length, norm2.length);
      if (minLen >= 5) return true;
    }
    // Toleransi typo: 1 karakter untuk nama >= 8 huruf, 2 karakter untuk nama >= 14 huruf
    const minLen = Math.min(norm1.length, norm2.length);
    if (minLen >= 8) {
      const maxDist = minLen >= 14 ? 2 : 1;
      if (boundedEditDistance(norm1, norm2, maxDist) <= maxDist) return true;
    }
    return false;
  };

  const isAgentNameOrTokensMatch = (norm1, norm2, clean1 = '', clean2 = '') => {
    if (isAgentNameMatch(norm1, norm2)) return true;
    if (clean1 && clean2) {
      const t1 = getAgentTokens(clean1);
      const t2 = getAgentTokens(clean2);
      if (t1.length >= 2 && t2.length >= 2) {
        if (t1[0].length >= 3 && t1[t1.length - 1].length >= 3 && t1[0] === t2[0] && t1[t1.length - 1] === t2[t2.length - 1]) {
          return true;
        }
        const s1 = new Set(t1.filter(w => w.length >= 3));
        const s2 = new Set(t2.filter(w => w.length >= 3));
        if (s1.size >= 2 && s2.size >= 2) {
          let shared = 0;
          s1.forEach(w => { if (s2.has(w)) shared++; });
          if (shared >= 2 && shared >= Math.min(s1.size, s2.size)) return true;
        }
      }
    }
    return false;
  };

  // Helper normalisasi kategori baku (INFORMASI, PERMOHONAN, KELUHAN, GANGGUAN)
  const resolveCategoryName = (rawCat, fallback = 'INFORMASI') => {
    if (!rawCat) return fallback;
    const u = String(rawCat).toUpperCase().trim();
    if (!u || ['ALL', 'LAINNYA', 'OTHER', 'GENERAL', 'UMUM', '-'].includes(u)) return fallback;

    // 0. Hormati kategori baku atau prefix eksplisit (e.g. "INFORMASI - BILLING", "GANGGUAN - INTERNET SLOW")
    const prefixMatch = u.match(/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]/);
    if (prefixMatch) {
      return prefixMatch[1];
    }
    if (u === 'INFORMASI' || u === 'KELUHAN' || u === 'GANGGUAN' || u === 'PERMOHONAN') {
      return u;
    }

    // 0b. Cek explicit PERMOHONAN dahulu sebelum GANGGUAN agar "DOWNGRADE" tidak terkena substring "DOWN"
    if (u.includes('PERMOHONAN RELOKASI')) {
      return 'KELUHAN';
    }
    if (u.includes('DOWNGRADE') || u.includes('UPGRADE')) {
      return 'PERMOHONAN';
    }

    // 1. Prioritas Utama: GANGGUAN (termasuk internet lambat / slow / link loss / putus / kendala jaringan)
    if (u === 'GANGGUAN' || u.startsWith('GANGGUAN') || u.includes('GGN') || u.includes('TROUBLE') || u.includes('INCIDENT')
      || u.includes('RUSAK') || u.includes('INTERNET DOWN') || /\bDOWN\b/.test(u) || /\bLOS\b/.test(u) || u.includes('LINK LOSS')
      || u.includes('INTERNET SLOW') || u.includes('LAMBAT') || u.includes('SLOW')
      || u.includes('INTERMITTEN') || u.includes('MATI TOTAL') || u.includes('PUTUS')
      || u.includes('NO INTERNET') || u.includes('RED BLINK') || u.includes('PON LOSS')
      || u.includes('ONT PROBLEM') || u.includes('ONT OFFLINE') || u.includes('CABLE') || u.includes('NO ACCESS')
      || u.includes('TIDAK BISA AKSES WEB') || u.includes('KENDALA JARINGAN') || u.includes('KENDALA KONEKSI')
      || u.includes('KENDALA WIFI') || u.includes('KENDALA INTERNET')) {
      return 'GANGGUAN';
    }

    // 2. INFORMASI (prioritaskan billing/tagihan/info eksplisit sebelum keluhan agar INFO BILLING tidak terbaca KELUHAN)
    if (u === 'INFORMASI' || u.startsWith('INFORMASI') || u.includes('INFO') || u.includes('TAGIHAN') || u.includes('BILLING')
      || u.includes('PRODUK') || u.includes('BIAYA') || u.includes('ADMINISTRASI') || u.includes('PEMBAYARAN')
      || u.includes('INVOICE') || u.includes('CARA BAYAR') || u.includes('PENJELASAN') || u.includes('COVERAGE')
      || u.includes('PROMO') || u.includes('TANYA') || u.includes('JADWAL') || u === 'ICONPLAY') {
      return 'INFORMASI';
    }

    // 3. KELUHAN (komplain non-teknis, isolir, refund, petugas, kendala aplikasi, pengecekan normal, setting ONT, dll.)
    if (u === 'KELUHAN' || u.startsWith('KELUHAN') || u.includes('KOMPLAIN') || u.includes('COMPLAINT') || u.includes('KLH')
      || u.includes('SLA') || u.includes('REFUND') || u.includes('PENGEMBALIAN DANA') || u.includes('RESTITUSI')
      || u.includes('ISOLIR') || u.includes('UNISOLIR') || u.includes('PENGADUAN') || u.includes('KEBERATAN')
      || u.includes('PETUGAS')
      || u.includes('KENDALA FITUR') || u.includes('KENDALA FUNCTION') || u.includes('KENDALA LOG') || u.includes('KENDALA MENGHUBUNGKAN')
      || u.includes('PENGECEKAN NORMAL') || u.includes('KENDALA PELANGGAN') || u.includes('PEMELIHARAAN')
      || u.includes('PEMAKAIAN TIDAK WAJAR') || u.includes('SUSPECT RESELLING') || u.includes('SETTING ONT')
      || u.includes('PERANGKAT PELANGGAN') || u.includes('ICON PLAY')) {
      return 'KELUHAN';
    }

    // 4. PERMOHONAN
    if (u === 'PERMOHONAN' || u.startsWith('PERMOHONAN') || u.includes('REQUEST') || u.includes('PASANG') || u.includes('PSB')
      || u.includes('MUTASI') || u.includes('REGISTRASI') || u.includes('RELOKASI') || u.includes('UBAH DATA')
      || u.includes('GANTI PAKET') || u.includes('GANTI PASSWORD') || u.includes('GANTI NAMA') || u.includes('UPGRADE')
      || u.includes('DOWNGRADE') || u.includes('AKTIVASI') || u.includes('BERLANGGANAN') || u.includes('DEAKTIVASI')) {
      return 'PERMOHONAN';
    }

    return fallback;
  };

  // Helper validasi kode Agent Handling:
  // - Khusus tarikan iCRM (ListTicketingRetail):
  //     * Back Office WAJIB memiliki kode BO.02 (e.g. BO.02 VINA WIRANATA, BO 02, BO-02)
  //     * CSO (Inbound, Email, Outbound, Socmed) WAJIB CS.02 atau CSO.02 atau SMG
  // - Khusus tarikan Live Chat (iChat / MyIcon+) dan Omni (Tickets Summary):
  //     * Platform LiveChat/Omni memakai username/display name normal (misal ACHMAD NUROCHIM, achmad.nurochim).
  //     * Selama bukan sistem/bot dan bukan Jakarta (.01 / JKT), agen diakui sebagai CSO Semarang yang valid.
  // - Menolak agen Jakarta / non-Semarang (.01, CSO.01, BO.01, JKT, Jakarta, dll) dan sistem (VIA NGAOSS, BOTIKA, SYSTEM)
  const validateAgentCode = (rawAgent = '', channel = '', source = 'ICRM') => {
    if (!rawAgent) return { isValid: false, reason: 'Nama agen kosong' };
    const str = String(rawAgent).trim();
    const upper = str.toUpperCase();

    // 1. Tolak agen sistem / dummy / bot / bukan agent manusia
    if (
      upper.includes('VIA NGAOSS') ||
      upper.includes('NGAOSS') ||
      upper === 'SYSTEM' ||
      upper.startsWith('SYSTEM ') ||
      upper.includes('BOT') ||
      upper.includes('ROBOT') ||
      upper.includes('AUTO') ||
      upper === 'ADMIN' ||
      upper.includes('DUMMY') ||
      upper.includes('TEST')
    ) {
      return { isValid: false, reason: 'Akun Sistem / Robot (Bukan Agent Manusia)' };
    }

    // 2. Tolak agen Jakarta / non-Semarang (.01, CSO.01, BO.01, OB.01, JKT, JAKARTA, MALANG, dll)
    const isExplicitJakarta = /\b(CSO|CS|OB|AS|BO|IB|KOOPS|QA|TL)[\s._\-]*0?1\b|\.0?1\b|\bJKT\b|\bJAKARTA\b|\bMALANG\b/i.test(upper);
    if (isExplicitJakarta) {
      return { isValid: false, reason: 'Agen Jakarta / Non-Semarang (.01 / JKT - Disaring)' };
    }

    const isBackOffice = /\b(BACK[\s._\-]*OFFICE|BACKOFFICE|BO)\b/i.test(channel) || (channel || '').toUpperCase().trim() === 'BO';

    if (source === 'ICRM') {
      if (isBackOffice) {
        // Back Office iCRM: WAJIB memiliki kode BO.02 (e.g. BO.02, BO 02, BO-02, BO_02, BO02, BO.O2)
        const hasBo02 = /\bBO[\s._\-]*[0O]?2\b/i.test(upper) || /^BO[\s._\-]*[0O]?2/i.test(upper) || /\bSMG\b/i.test(upper);
        if (!hasBo02) {
          return { isValid: false, reason: 'Back Office iCRM wajib menggunakan kode BO.02 (Semarang)' };
        }
        return { isValid: true, reason: 'Valid BO.02 Semarang' };
      } else {
        // CSO iCRM (Inbound, Email, Outbound, Socmed):
        // WAJIB memiliki kode CS.02 atau CSO.02 (e.g. CS.02, CSO.02, CSO.O2, CS 02, CSO 02, CS-02, CSO-02, CS_02, CSO_02, CS02, CSO02) atau SMG
        const hasCs02 = /\b(CS|CSO)[\s._\-]*[0O]?2\b/i.test(upper) || /^(CS|CSO)[\s._\-]*[0O]?2/i.test(upper) || /\bSMG\b/i.test(upper);
        if (!hasCs02) {
          return { isValid: false, reason: 'CSO iCRM wajib menggunakan kode CS.02 / CSO.02 (Semarang)' };
        }
        return { isValid: true, reason: 'Valid CS.02 / CSO.02 Semarang' };
      }
    } else {
      // Sumber ICHAT & OMNI:
      if (isBackOffice) {
        const hasBo02 = /\bBO[\s._\-]*[0O]?2\b/i.test(upper) || /^BO[\s._\-]*[0O]?2/i.test(upper) || /\bSMG\b/i.test(upper);
        if (hasBo02) return { isValid: true, reason: 'Valid BO.02 Semarang' };
        return { isValid: true, reason: 'Valid BO Agent' };
      }

      const hasCs02 = /\b(CS|CSO)[\s._\-]*[0O]?2\b/i.test(upper) || /^(CS|CSO)[\s._\-]*[0O]?2/i.test(upper) || /\bSMG\b/i.test(upper);
      if (hasCs02) {
        return { isValid: true, reason: 'Valid CS.02 / CSO.02 Semarang' };
      }

      // Valid Human CSO Semarang untuk kanal iChat & Omni
      return { isValid: true, reason: 'Valid CSO Agent (Live Chat / Omni)' };
    }
  };

  // Helper deteksi kondisi tiket 'TIDAK ADA RESPON'
  const isNoResponseCondition = (val = '') => {
    if (!val) return false;
    const str = String(val).toUpperCase().trim();
    return str === 'TIDAK ADA RESPON'
      || str.includes('TIDAK ADA RESPON')
      || str.includes('NO RESPONSE')
      || str.includes('NO RESPON')
      || str.includes('TIDAK RESPON')
      || str.includes('TIDAK DIRESPON')
      || str.includes('TIDAK_ADA_RESPON')
      || str.includes('UNRESPONSIVE');
  };

  // Helper untuk mengekstrak seluruh token nomor tiket iCRM (termasuk yang menempel tanpa spasi, misal RPHKHX2VRPHKJ7N9RPHKJLQ8)
  const extractAllIcrmTokensFromText = (note = '') => {
    if (!note) return [];
    const str = String(note).toUpperCase().trim();
    const result = [];
    const seen = new Set();
    const pushTok = (tok) => {
      const t = String(tok || '').toUpperCase().trim();
      if (t && !seen.has(t) && isValidIcrm(t)) {
        seen.add(t);
        result.push(t);
      }
    };
    const bounded = str.match(/\b(?:R[A-Z0-9]{7,12}|A\d{6,9})\b/g) || [];
    bounded.forEach(pushTok);
    // Tangkap kasus multi-tiket digabung tanpa spasi pada Note Omni
    const gluedChunks = str.match(/[A-Z0-9]{15,}/g) || [];
    gluedChunks.forEach(chunk => {
      const splitTokens = chunk.match(/R[A-Z0-9]{7}|A\d{6,9}/g) || [];
      splitTokens.forEach(pushTok);
    });
    return result;
  };

  // Helper untuk mengekstrak nomor tiket iCRM dari kolom Note Omni (Validasi Sesi Digilive)
  const extractIcrmTicketFromNote = (note = '') => {
    if (!note) return null;
    const explicitIcrm = extractAllIcrmTokensFromText(note);
    if (explicitIcrm.length > 0) return explicitIcrm[0];
    const str = String(note).trim();
    const matches = str.match(/[A-Za-z0-9]{6,20}/g);
    if (!matches) return null;
    const filtered = matches.filter(m => !/^UNCOMPL|^COMPL|^TICKET|^NOTES|^TANGGAL/i.test(m));
    return filtered.length > 0 ? filtered[0].toUpperCase() : null;
  };

  // Helper parser Excel / TSV fleksibel dengan deteksi baris Header otomatis
  const parseExcelBufferToRows = (buffer, fileName = '') => {
    // 1. Cek format TSV / UTF-16LE text (ListTicketingRetail iCRM)
    try {
      const decoder = new TextDecoder('utf-16le');
      const decodedText = decoder.decode(buffer);
      if (decodedText.includes('\t') && (decodedText.toLowerCase().includes('idtiket') || decodedText.toLowerCase().includes('penerimalaporan') || decodedText.toLowerCase().includes('namapelanggan'))) {
        const lines = decodedText.split(/\r?\n/).filter(l => l.trim() !== '');
        if (lines.length > 1) {
          const headers = lines[0].split('\t').map(h => h.trim().replace(/^[\uFEFF\xEF\xBB\xBF]+/, ''));
          const rows = [];
          for (let i = 1; i < lines.length; i++) {
            const cols = lines[i].split('\t');
            if (cols.length >= 2) {
              const rowObj = {};
              headers.forEach((h, idx) => {
                if (h) {
                  const prev = rowObj[h];
                  const next = cols[idx] !== undefined ? cols[idx].trim() : '';
                  if (prev === undefined || prev === '' || prev === '-' || (next !== '' && next !== '-')) {
                    rowObj[h] = next;
                  }
                }
              });
              rows.push(rowObj);
            }
          }
          if (rows.length > 0) return rows;
        }
      }
    } catch (e) {
      // Fallback ke xlsx
    }

    // 2. Parser SheetJS dengan Smart Header Detection (mendukung file dengan banner baris 1 seperti Botika)
    const wb = XLSX.read(buffer, { type: 'array' });
    let bestRows = [];

    for (const sName of wb.SheetNames) {
      const ws = wb.Sheets[sName];
      if (!ws || !ws['!ref']) continue;

      const matrix = XLSX.utils.sheet_to_json(ws, { header: 1, defval: '', raw: false });
      if (!matrix || matrix.length === 0) continue;

      // Cari baris header sebenarnya (scan 10 baris pertama)
      let headerIdx = -1;
      for (let r = 0; r < Math.min(matrix.length, 10); r++) {
        const rowCells = matrix[r].map(c => String(c || '').toLowerCase().trim().replace(/^[\uFEFF\xEF\xBB\xBF]+/, ''));
        const isHeader = rowCells.some(c =>
          c === 'ticket' || c === 'idtiket' || c === 'id tiket' || c === 'no tiket' ||
          c === 'handling' || c === 'agent' || c === 'penerimalaporan' ||
          c === 'namapelanggan' || c === 'idca' || c === 'idpengguna' || c === 'idagen' ||
          c === 'namaagen' || c === 'namapengguna' || c === 'handlingtime' ||
          c === 'idtiketcrm' || c === 'id tiket crm'
        );
        if (isHeader) {
          headerIdx = r;
          break;
        }
      }

      if (headerIdx !== -1) {
        const headers = matrix[headerIdx].map(h => String(h || '').trim().replace(/^[\uFEFF\xEF\xBB\xBF]+/, ''));
        const extracted = [];
        for (let r = headerIdx + 1; r < matrix.length; r++) {
          const row = matrix[r];
          if (!row || row.every(c => c === '' || c === null || c === undefined)) continue;
          const item = {};
          headers.forEach((h, col) => {
            if (h) {
              const prev = item[h];
              const next = row[col] !== undefined && row[col] !== null ? String(row[col]).trim() : '';
              if (prev === undefined || prev === '' || prev === '-' || (next !== '' && next !== '-')) {
                item[h] = next;
              }
            }
          });
          if (Object.keys(item).length >= 2) extracted.push(item);
        }
        if (extracted.length > bestRows.length) {
          bestRows = extracted;
        }
      } else {
        const rows = XLSX.utils.sheet_to_json(ws, { defval: '', raw: false });
        if (rows && rows.length > bestRows.length) {
          bestRows = rows;
        }
      }
    }
    return bestRows;
  };

  // Deteksi peran file (Formula 2027: iCRM Non-Digilive, iChat Digilive All, Bad Rating iChat, NAKER)
  const detectFileRole = (fileName = '', rows = []) => {
    const fLower = fileName.toLowerCase();

    // 1. Filename heuristic untuk berkas Bad Rating / Survey Kepuasan
    const isSatOrBadRatingName = fLower.includes('badrating') ||
      fLower.includes('bad_rating') ||
      fLower.includes('bad rating') ||
      fLower.includes('low_csat') ||
      fLower.includes('low csat') ||
      fLower.includes('satisfaction') ||
      fLower.includes('user_satisfaction');

    if (isSatOrBadRatingName) {
      if (fLower.includes('omni') || fLower.includes('user_satisfaction')) return 'omni_deprecated';
      if (fLower.includes('ichat') || fLower.includes('myicon') || fLower.includes('report-satisfaction')) return 'badrating_ichat';
    }

    // 2. Schema / Header Inspection (100% akurat berdasarkan kolom file)
    if (rows && rows.length > 0) {
      const first = rows[0];
      const keys = Object.keys(first).map(k => k.toLowerCase().trim().replace(/[^a-z0-9]/g, ''));

      // iChat Satisfaction (report-satisfaction): ada idrating atau (rating dan (idchat atau idtiketcrm atau via))
      if (keys.includes('idrating') || (keys.includes('rating') && (keys.includes('idchat') || keys.includes('idtiketcrm') || keys.includes('namakondisi')))) {
        return 'badrating_ichat';
      }

      // Omni Satisfaction usang: tolak cleanly
      if (keys.includes('rating') && (keys.includes('ticketnumber') || fLower.includes('omni'))) {
        return 'omni_deprecated';
      }

      // General bad rating with rating + reason/keluhan/comment
      if (keys.includes('rating') && (keys.includes('advice') || keys.includes('alasan') || keys.includes('bad_rating_reason') || keys.includes('comment') || keys.includes('keluhan'))) {
        return 'badrating_ichat';
      }
    }

    if (fLower.includes('naker') || fLower.includes('plotting') || fLower.includes('database all naker')) return 'naker';
    if (fLower.includes('report-conversation') || fLower.includes('ichat') || fLower.includes('livechat') || fLower.includes('myicon')) return 'ichat';
    if (fLower.includes('listticketing') || fLower.includes('retail') || fLower.includes('icrm')) return 'icrm';
    if (fLower.includes('ticket_summary') || fLower.includes('tickets_summary') || fLower.includes('omni') || fLower.includes('summary_iconnet') || fLower.includes('ntjpqhu5') || fLower.includes('ntmg7svr') || fLower.includes('botika')) return 'omni_deprecated';

    if (rows && rows.length > 0) {
      const first = rows[0];
      const keys = Object.keys(first).map(k => k.toLowerCase().trim().replace(/[^a-z0-9]/g, ''));
      if ((keys.includes('idtiket') || keys.includes('idtiketcrm')) && (keys.includes('idpengguna') || keys.includes('namapengguna') || keys.includes('idagen') || keys.includes('namaagen'))) return 'ichat';
      if (keys.includes('idtiketcrm') && (keys.includes('handlingtime') || keys.includes('tanggalmasuk') || keys.includes('tanggalselesai'))) return 'ichat';
      if (keys.includes('idtiket') || keys.includes('namapelanggan') || keys.includes('penerimalaporan') || keys.includes('namakelompok') || keys.includes('namakondisi') || keys.includes('idpelanggan')) return 'icrm';
      if (keys.includes('ticket') && (keys.includes('handling') || keys.includes('subject') || keys.includes('channel') || keys.includes('note'))) return 'omni_deprecated';
      if (keys.includes('agent') && keys.includes('idca')) return 'qsf';
    }
    return 'unknown';
  };

  // Helper mapping layanan iChat (Formula 2027 Point 3):
  // Instagram -> Layanan DM | Instagram Comment -> Comment Instagram | Myiconnet -> I-Chat | Play Store Review -> Google Play
  const resolveIchatSubService = (row = {}) => {
    const rawVia = String(getRowVal(row, ['via', 'Via', 'kanal', 'channel', 'Platform', 'platform', 'sub_layanan', 'ichat_sub_service']) || '').trim().toUpperCase();
    const rawIdVia = String(getRowVal(row, ['idVia', 'id_via', 'IdVia']) || '').trim();
    if (rawVia.includes('INSTAGRAM COMMENT') || rawVia.includes('COMMENT INSTAGRAM') || rawIdVia === '10') {
      return 'Comment Instagram';
    }
    if (rawVia === 'INSTAGRAM' || rawVia.includes('LAYANAN DM') || rawVia.includes('DM INSTAGRAM') || rawIdVia === '5') {
      return 'Layanan DM';
    }
    if (rawVia.includes('PLAY STORE') || rawVia.includes('PLAYSTORE') || rawVia.includes('GOOGLE PLAY')) {
      return 'Google Play';
    }
    if (rawVia.includes('MYICONNET') || rawVia.includes('MY ICONNET') || rawVia.includes('I-CHAT') || rawVia.includes('ICHAT') || rawIdVia === '6') {
      return 'I-Chat';
    }
    return 'I-Chat';
  };

  // Helper identifikasi metadata asal tarikan & tipe pelanggan tiket (Formula 2027: iChat Digilive All vs iCRM Non-Digilive)
  const getTicketSourceMetadata = (item) => {
    if (!item) return { source: 'ICRM', bakuType: 'ICRM', bakuLabel: 'iCRM', bakuId: null, ichatId: null, ichatSubService: null, icrmId: null, isPelanggan: false, idpel: null, isDigilive: false };

    const hashtag = String(item.hashtag || '');
    let ichatId = item.ichat_ticket_id || item.ichat_id || item.idTiket || null;
    let icrmId = item.icrm_ticket_id || item.icrm_id || item.id_tiket_crm || item.idTiketCrm || null;
    if (!item.icrm_ticket_id && icrmId && !isValidIcrm(icrmId)) icrmId = null;

    let ichatSubService = item.ichat_sub_service || null;
    if (!ichatSubService) {
      const mVia = hashtag.match(/#ICHAT_VIA:([^\n#]+)/);
      if (mVia && mVia[1]) {
        ichatSubService = mVia[1].trim();
      }
    }

    let isPelanggan = item.customer_type === 'PELANGGAN';
    let idpel = item.customer_idpel || item.id_pelanggan || null;

    if (!ichatId) {
      const m = hashtag.match(/#ICHAT:([A-Za-z0-9_\-]+)/);
      if (m) ichatId = m[1];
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
    if (hashtag.includes('#NON_PELANGGAN')) {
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

    const channelName = String(item.channel || item.platform_name || '').toUpperCase();
    const isSocmed = channelName.includes('SOCMED') || channelName.includes('SOSMED');
    const isDigilive = Boolean(ichatId) || channelName.includes('DIGILIVE') || channelName.includes('CHAT') || isSocmed;

    let bakuType = item.baku_type === 'OMNI' ? null : item.baku_type;
    let bakuId = item.baku_type === 'OMNI' ? null : item.baku_id;
    let bakuLabel = item.baku_type === 'OMNI' ? null : item.baku_label;

    if (!bakuType) {
      if (isDigilive && ichatId) {
        bakuType = 'ICHAT';
        bakuId = ichatId;
        bakuLabel = ichatSubService ? `iChat (${ichatSubService})` : 'iChat';
      } else {
        bakuType = 'ICRM';
        bakuId = icrmId || item.ticket_id;
        bakuLabel = 'iCRM';
      }
    }
    if (!bakuId) bakuId = item.ticket_id;

    if (bakuType !== 'ICHAT') {
      ichatId = null;
      ichatSubService = null;
    }

    if (icrmId === bakuId) {
      icrmId = null;
    }

    const source = bakuType || (ichatId ? 'ICHAT' : 'ICRM');

    return { source, bakuType, bakuLabel, bakuId, ichatId, ichatSubService, icrmId, isPelanggan, idpel, isDigilive };
  };

  // Core Dual-Source Matching Engine 2027: iCRM (Non-Digilive) + iChat (Digilive All: 4 Kanal)
  // Tanpa Omni & tanpa Back Office; Tanpa eliminasi silang iCRM vs iChat;
  // Tetap menerapkan Eliminasi Bad Rating iChat + DB, Real Monitoring, Alarm NGAOSS (A...), dan H-1.
  const executeTriMatching = (
    icrmData = icrmRows,
    ichatData = ichatRows,
    badRatingIchatData = [],
    eliminationKeys = realMonitEliminationKeys,
    targetDistributionDate = dailyTargetDate,
    dbBadKeys = dbBadRatingEliminationKeys
  ) => {
    // Helper standardisasi string tanggal transaksi menjadi YYYY-MM-DD
    const parseItemDateString = (rawDate) => {
      if (!rawDate) return null;
      if (rawDate instanceof Date && !isNaN(rawDate)) {
        const y = rawDate.getFullYear();
        const m = String(rawDate.getMonth() + 1).padStart(2, '0');
        const d = String(rawDate.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
      }
      let str = String(rawDate).trim();
      if (!str || str === '-' || str.toLowerCase() === 'null') return null;

      // Numeric Excel serial date (e.g. 45500)
      if (!isNaN(str) && Number(str) > 30000 && Number(str) < 70000) {
        try {
          const excelEpoch = new Date(Date.UTC(1899, 11, 30));
          const ms = Math.round(Number(str) * 86400 * 1000);
          const dt = new Date(excelEpoch.getTime() + ms);
          const y = dt.getUTCFullYear();
          const m = String(dt.getUTCMonth() + 1).padStart(2, '0');
          const d = String(dt.getUTCDate()).padStart(2, '0');
          return `${y}-${m}-${d}`;
        } catch (e) { }
      }

      // Format DD/MM/YYYY or DD-MM-YYYY (e.g. 01/11/2026, 01/11/2026 15:03, 1-11-2026)
      const dmyMatch = str.match(/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{4})/);
      if (dmyMatch) {
        const d = String(dmyMatch[1]).padStart(2, '0');
        const m = String(dmyMatch[2]).padStart(2, '0');
        const y = dmyMatch[3];
        return `${y}-${m}-${d}`;
      }

      // Format YYYY-MM-DD or YYYY/MM/DD (e.g. 2026-11-01, 2026/11/01 15:03)
      const ymdMatch = str.match(/^(\d{4})[\/\-\.](\d{1,2})[\/\-\.](\d{1,2})/);
      if (ymdMatch) {
        const y = ymdMatch[1];
        const m = String(ymdMatch[2]).padStart(2, '0');
        const d = String(ymdMatch[3]).padStart(2, '0');
        return `${y}-${m}-${d}`;
      }

      // Fallback Date.parse
      try {
        const dt = new Date(str);
        if (!isNaN(dt.getTime())) {
          const y = dt.getFullYear();
          const m = String(dt.getMonth() + 1).padStart(2, '0');
          const d = String(dt.getDate()).padStart(2, '0');
          return `${y}-${m}-${d}`;
        }
      } catch (e) { }

      return null;
    };

    // Helper ekstrak jam:menit transaksi (misal: 19:07 dari "06/11/2026 19:07" atau "2026-11-06 19:07:43.68")
    const extractTimeInfo = (rawVal) => {
      if (!rawVal) return null;
      if (rawVal instanceof Date && !isNaN(rawVal)) {
        const hh = rawVal.getHours();
        const mm = rawVal.getMinutes();
        return { hh, mm, totalMinutes: hh * 60 + mm, timeStr: `${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}` };
      }
      const str = String(rawVal).trim();
      const m = str.match(/(\d{1,2}):(\d{2})(?::(\d{2}))?/);
      if (m) {
        const hh = parseInt(m[1], 10);
        const mm = parseInt(m[2], 10);
        if (hh >= 0 && hh < 24 && mm >= 0 && mm < 60) {
          return { hh, mm, totalMinutes: hh * 60 + mm, timeStr: `${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}` };
        }
      }
      return null;
    };

    // 0. Bangun Bad Rating Lookup Map & Sets
    const badRatingLookup = new Map();
    const badRatingKeysSet = new Set();

    const addBadRatingRow = (row, defaultSource) => {
      if (!row) return;

      const rawRating = getRowVal(row, ['rating', 'csat_rating', 'csat', 'nilai', 'score', 'Rating']);
      const numRating = Number(rawRating);

      // SOP Rule: Hanya Rating 1 - 2 yang merupakan Bad Rating / Low CSAT (Rating 3 ke atas tidak dieliminasi)
      if (isNaN(numRating) || numRating <= 0 || numRating > 2) {
        return;
      }

      // Site Rule: Hanya Agent SMG (CS.02 / BO.02) yang masuk ke DigiQA (Semarang). Agen JKT / Jakarta / Non-SMG disaring dan diabaikan!
      const rawAgent = getRowVal(row, ['namaAgen', 'Agent', 'agent', 'nama_agen', 'penerimalaporan', 'PenerimaLaporan', 'namaPengguna', 'agent_name']);
      const agentCheck = validateAgentCode(rawAgent, 'CSO', 'ICHAT');
      if (!agentCheck.isValid) {
        return; // Lewati agen non-SMG / agen JKT!
      }

      const tId = getRowVal(row, [
        'id_tiket_crm', 'ID Tiket CRM', 'idTiketCrm', 'ID_Tiket_CRM',
        'ticket_number', 'Ticket Number', 'TicketNumber',
        'idTiket', 'idtiket', 'ID Tiket', 'ID_Tiket',
        'ticket_id', 'ticket', 'source_ca', 'TicketID', 'Ticket'
      ]);
      const chatId = getRowVal(row, ['id_chat', 'ID Chat', 'idChat']);
      const trxId = getRowVal(row, ['no_transaksi', 'noTransaksi', 'transaksi_id', 'transaction_id']);
      const idPengguna = getRowVal(row, ['idPengguna', 'idpengguna', 'ID Pengguna', 'id_pengguna', 'idPelanggan', 'idpelanggan', 'ID Pelanggan', 'userId']);

      const advice = getRowVal(row, ['advice', 'Advice', 'saran', 'Saran']);
      const comment = getRowVal(row, ['comment', 'Comment', 'komentar', 'Komentar']);
      const keluhan = getRowVal(row, ['keluhan', 'Keluhan']);
      const kondisi = getRowVal(row, ['namaKondisi', 'namakondisi', 'Sub Kategori', 'Subkategori']);
      const genericReason = getRowVal(row, ['reason', 'alasan', 'bad_rating_reason', 'keterangan']);

      let combinedReason = advice || comment || genericReason || '';
      if (!combinedReason) {
        if (keluhan && kondisi) combinedReason = `${keluhan} - ${kondisi}`;
        else if (keluhan) combinedReason = keluhan;
        else if (kondisi) combinedReason = kondisi;
        else combinedReason = `Low CSAT ${numRating}★`;
      }

      const meta = {
        source: defaultSource,
        rating: String(numRating),
        reason: combinedReason,
        raw: row
      };

      const badKeysToRegister = [tId, chatId, trxId];
      if (!tId && !chatId && !trxId && idPengguna) {
        badKeysToRegister.push(idPengguna);
      }

      badKeysToRegister.forEach(k => {
        if (k && String(k).trim() && String(k).trim() !== '-' && String(k).trim().length >= 3) {
          const u = String(k).trim().toUpperCase();
          badRatingLookup.set(u, meta);
          badRatingKeysSet.add(u);
          const clean = u.replace(/[^A-Za-z0-9]/g, '');
          if (clean && clean.length >= 3) {
            badRatingLookup.set(clean, meta);
            badRatingKeysSet.add(clean);
          }
        }
      });
    };

    if (badRatingIchatData && badRatingIchatData.length > 0) {
      badRatingIchatData.forEach(r => addBadRatingRow(r, 'ICHAT'));
    }
    if (dbBadKeys) {
      const dbBadKeyList = [
        ...(dbBadKeys.ticket_ids || []),
        ...(dbBadKeys.transaksi_ids || []),
        ...(dbBadKeys.bad_rating_keys || [])
      ];
      dbBadKeyList.forEach(kRaw => {
        if (!kRaw || String(kRaw).trim() === '-' || String(kRaw).trim().length < 3) return;
        const u = String(kRaw).trim().toUpperCase();
        const meta = badRatingLookup.get(u) || {
          source: 'DB_BAD_RATING',
          rating: '1-2',
          reason: 'Terdaftar pada database Bad Rating (Low CSAT 1 - 2)',
          raw: null
        };
        if (!badRatingLookup.has(u)) badRatingLookup.set(u, meta);
        badRatingKeysSet.add(u);
        const clean = u.replace(/[^A-Za-z0-9]/g, '');
        if (clean && clean.length >= 3) {
          if (!badRatingLookup.has(clean)) badRatingLookup.set(clean, meta);
          badRatingKeysSet.add(clean);
        }
      });
    }

    // Bangun lookup set untuk Real Monitoring Hari Kemarin / Riwayat
    const realMonitTrxSet = new Set([
      ...(eliminationKeys?.transaksi || []),
      ...(eliminationKeys?.transaction_numbers || [])
    ].map(s => String(s).trim().toUpperCase()));

    const realMonitIcrmSet = new Set([
      ...(eliminationKeys?.icrm || []),
      ...(eliminationKeys?.icrm_ticket_ids || [])
    ].map(s => String(s).trim().toUpperCase()));

    const realMonitIchatSet = new Set([
      ...(eliminationKeys?.ichat || []),
      ...(eliminationKeys?.ichat_ticket_ids || [])
    ].map(s => String(s).trim().toUpperCase()));

    const priorityBadKeysSet = new Set();
    if (dbBadKeys?.priority_bad_rating_keys) {
      dbBadKeys.priority_bad_rating_keys.forEach(kRaw => {
        if (!kRaw || String(kRaw).trim() === '-' || String(kRaw).trim().length < 3) return;
        const u = String(kRaw).trim().toUpperCase();
        priorityBadKeysSet.add(u);
        const clean = u.replace(/[^A-Za-z0-9]/g, '');
        if (clean && clean.length >= 3) priorityBadKeysSet.add(clean);
      });
    }

    const checkPriorityBadRating = (item) => {
      if (priorityBadKeysSet.size === 0) return false;
      const keys = [
        item.ticket_id, item.icrm_ticket_id, item.ichat_ticket_id,
        item.no_transaksi, item.transaksi_id, item.idTiketCrm, item.id_tiket_crm,
      ];
      for (const rawK of keys) {
        if (!rawK) continue;
        const u = String(rawK).trim().toUpperCase();
        if (!u || u === '-' || u.length < 3) continue;
        const clean = u.replace(/[^A-Za-z0-9]/g, '');
        if (priorityBadKeysSet.has(u) || (clean.length >= 3 && priorityBadKeysSet.has(clean))) {
          return true;
        }
      }
      return false;
    };

    // Helper pengecekan eliminasi
    const checkElimination = (item) => {
      const tId = item.ticket_id ? String(item.ticket_id).trim().toUpperCase() : '';
      const icrmId = item.icrm_ticket_id ? String(item.icrm_ticket_id).trim().toUpperCase() : '';
      const ichatId = item.ichat_ticket_id ? String(item.ichat_ticket_id).trim().toUpperCase() : '';
      const trxId = (item.no_transaksi || item.transaksi_id || item.transaction_id || '') ? String(item.no_transaksi || item.transaksi_id || item.transaction_id).trim().toUpperCase() : '';
      const idPel = item.customer_idpel ? String(item.customer_idpel).trim().toUpperCase() : '';

      const rawIcrmRefField = (item.idTiketCrm || item.id_tiket_crm || item.note || item.Note || '')
        ? String(item.idTiketCrm || item.id_tiket_crm || item.note || item.Note).trim().toUpperCase()
        : '';
      const hashtagRefTokens = [];
      if (item.hashtag) {
        const tagMatches = String(item.hashtag).matchAll(/#([A-Z_]+):([A-Z0-9_\-]+)/gi);
        for (const tm of tagMatches) {
          if (tm[1]?.toUpperCase() !== 'PELANGGAN' && tm[1]?.toUpperCase() !== 'ICHAT_VIA' && tm[2]) {
            hashtagRefTokens.push(String(tm[2]).trim().toUpperCase());
          }
        }
      }
      if (item.summary) {
        const sumRefMatches = String(item.summary).matchAll(/\bRef\s*iCRM[:\s#]*([A-Z0-9_\-]+)/gi);
        for (const sm of sumRefMatches) {
          if (sm[1]) hashtagRefTokens.push(String(sm[1]).trim().toUpperCase());
        }
      }

      // Check 1: Bad Rating Match (Bad Rating iChat / DB Bad Rating) - Bad Rating TIDAK BOLEH di-sampling rutin
      let matchedBad = null;
      for (const k of [tId, icrmId, ichatId, trxId, rawIcrmRefField, ...hashtagRefTokens, idPel]) {
        if (k && k !== '-' && k.length >= 3) {
          if (badRatingLookup.has(k)) {
            matchedBad = badRatingLookup.get(k);
            break;
          }
          const clean = k.replace(/[^A-Za-z0-9]/g, '');
          if (clean && clean.length >= 3 && badRatingLookup.has(clean)) {
            matchedBad = badRatingLookup.get(clean);
            break;
          }
        }
      }

      if (matchedBad) {
        return {
          type: 'BAD_RATING',
          rating: matchedBad.rating,
          reason: matchedBad.reason,
          elimination_reason: `Dieliminasi: Bad Rating (Low CSAT ${matchedBad.rating}★) - Tidak Disampling Rutin`
        };
      }

      // Check 2: Real Monitoring Match (Hari kemarin / On-Duty) - Cegah Double Sampling
      const checkKeyMatch = (key, set) => {
        if (!key || key === '-' || key.length < 3) return false;
        const u = key.toUpperCase();
        if (set.has(u)) return true;
        const clean = u.replace(/[^A-Za-z0-9]/g, '');
        return clean.length >= 3 && set.has(clean);
      };

      const isTrxMatch = checkKeyMatch(trxId, realMonitTrxSet) || checkKeyMatch(tId, realMonitTrxSet);
      const isIcrmMatch = checkKeyMatch(icrmId, realMonitIcrmSet) || checkKeyMatch(tId, realMonitIcrmSet);
      const isIchatMatch = checkKeyMatch(ichatId, realMonitIchatSet) || checkKeyMatch(tId, realMonitIchatSet);

      if (isTrxMatch || isIcrmMatch || isIchatMatch) {
        return {
          type: 'REAL_MONITORING',
          elimination_reason: 'Dieliminasi: Sudah Dinilai via Real Monitoring Langsung On-Duty (Cegah Duplikasi)'
        };
      }

      // Check 3: Validasi Ketat Tiket Human CSO Agent vs Alarm/Perangkat/Bot/NOC/NGAOSS
      // Tiket alarm/perangkat NOC/NGAOSS (awalan A...) & Botika tidak di-handle oleh CSO dan wajib dieliminasi dari antrean sampling
      const isHumanInteractiveChat = item.tarikan_source === 'ICHAT'
        || Boolean(item.ichat_ticket_id)
        || String(item.source_file || '').toLowerCase().includes('conversation');
      const isAlarmTicket = (val) => {
        if (!val || val === '-') return false;
        const clean = String(val).trim().toUpperCase().replace(/[^A-Z0-9]/g, '');
        return /^A\d{2,}/.test(clean);
      };
      const hasNgaossId = (
        isAlarmTicket(tId) ||
        (!isHumanInteractiveChat && (
          isAlarmTicket(icrmId) ||
          isAlarmTicket(item.source_ca) ||
          isAlarmTicket(trxId) ||
          isAlarmTicket(rawIcrmRefField) ||
          hashtagRefTokens.some(tok => isAlarmTicket(tok))
        ))
      );

      const rawAgentUpper = String(item.agent_name || item.raw_handling || item.penerimaLaporan || item.Agent || '').toUpperCase().trim();
      const summaryUpper = String(item.summary || item.notes || item.issue_description || item.isiLaporan || item.keluhan || '').toUpperCase();
      const channelUpper = String(item.channel || item.source_layanan || item.source_ca || item.namaSumber || '').toUpperCase();

      const isNonHumanAgent = (
        !rawAgentUpper ||
        rawAgentUpper === '-' ||
        rawAgentUpper === 'UNKNOWN' ||
        rawAgentUpper.includes('NOC') ||
        rawAgentUpper.includes('NGAOSS') ||
        rawAgentUpper.includes('RSBS-INT') ||
        rawAgentUpper.includes('SYSTEM') ||
        rawAgentUpper.includes('BOTIKA') ||
        rawAgentUpper.includes('BOT') ||
        rawAgentUpper.includes('VIA PLN MOBILE') ||
        rawAgentUpper.includes('PROAKTIF') ||
        rawAgentUpper.includes('AUTO') ||
        rawAgentUpper.includes('DUMMY') ||
        rawAgentUpper.includes('TEST')
      );

      const isAlarmHardwareSummary = (
        summaryUpper.includes('[OLT]') ||
        summaryUpper.includes('UNMONITOR') ||
        summaryUpper.includes('PERANGKAT OLT') ||
        summaryUpper.includes('LINK FO') ||
        summaryUpper.includes('FO CUT') ||
        summaryUpper.includes('FOC - OLT') ||
        summaryUpper.includes('KABEL PUTUS') ||
        summaryUpper.includes('DEVICE DOWN') ||
        summaryUpper.includes('[ALARM]') ||
        summaryUpper.includes('DOWN LINK') ||
        summaryUpper.includes('OPTICAL POWER')
      );

      const isAutomatedChannel = (
        channelUpper.includes('VIA NGAOSS') ||
        channelUpper.includes('NGAOSS') ||
        channelUpper.includes('BOTIKA') ||
        channelUpper.includes('PLN MOBILE BOT')
      );

      if (hasNgaossId || isNonHumanAgent || (!isHumanInteractiveChat && (isAlarmHardwareSummary || isAutomatedChannel))) {
        return {
          type: 'ALARM_NON_CSO',
          elimination_reason: hasNgaossId
            ? 'Dieliminasi: Tiket NGAOSS/Alarm iCRM (Awalan A...) - Tidak Di-handle oleh CSO'
            : isAlarmHardwareSummary
              ? 'Dieliminasi: Gangguan Alarm Perangkat/Hardware (OLT/FO Cut/Down Link) - Otomatis Sistem'
              : 'Dieliminasi: Tiket Di-handle Sistem Otomatis/Bot/NGAOSS/NOC - Bukan Human CSO Agent'
        };
      }

      // Check 4: Validasi Tanggal Transaksi - Eliminasi Tiket Bertanggal Sama atau Lebih dari Hari Sampling (Wajib H-1 atau Sebelumnya)
      // Serta eliminasi tiket lampau (> H-1 pada hari biasa, > H-3 pada hari Senin per SOP Baku Harian)
      const rawTxDate = item.transaction_at || item.interaction_date || item.tanggalMasuk || item.waktuGangguan || item.waktuLapor || item.Date || item.date || item.tanggal || item.createdAt;
      const parsedTxDate = parseItemDateString(rawTxDate);
      const targetDateToCompare = targetDistributionDate || dailyTargetDate;
      if (parsedTxDate && targetDateToCompare) {
        const dTx = new Date(parsedTxDate + 'T00:00:00');
        const dTarget = new Date(targetDateToCompare + 'T00:00:00');
        const diffTime = dTarget.getTime() - dTx.getTime();
        const daysGap = Math.round(diffTime / (1000 * 3600 * 24));

        if (daysGap <= 0) {
          const isSameDay = (daysGap === 0);
          return {
            type: 'SAME_OR_FUTURE_DATE',
            ticket_date: parsedTxDate,
            target_date: targetDateToCompare,
            elimination_reason: isSameDay
              ? `Dieliminasi: Tanggal transaksi (${parsedTxDate}) bertanggal sama dengan hari sampling (${targetDateToCompare}) - Wajib H-1 atau sebelumnya`
              : `Dieliminasi: Tanggal transaksi (${parsedTxDate}) melebihi hari sampling (${targetDateToCompare}) - Masa depan`
          };
        }

        // Toleransi selisih tanggal di Pool Data Mentah (Cadangan Pool):
        // Di tahap import berkas pool, data mentah dapat mencakup transaksi beberapa hari dalam periode aktif.
        // Hanya eliminasi jika terpaut sangat lampau di luar periode (> 35 hari).
        // Aturan ketat H-1 (H-1 hari biasa, H-3 hari Senin) akan diterapkan secara dinamis oleh Mesin Distribusi saat tombol 'Distribusi Hari Ini' diklik.
        if (daysGap > 35) {
          return {
            type: 'LAMPAU_DATE',
            ticket_date: parsedTxDate,
            target_date: targetDateToCompare,
            elimination_reason: `Dieliminasi: Tanggal transaksi (${parsedTxDate}) di luar periode sampling aktif (> 35 hari lampau)`
          };
        }
      }

      return null;
    };

    // 1. Bangun index lookup map dari iCRM berdasarkan idTiket, noTransaksi, dan nama CSO
    // Badge Acuan Sampling V2:
    // - Khusus Digilive: Cocokkan no tiket iCRM mengacu NOMOR TRANSAKSI, BUKAN ID Pelanggan!
    // - Khusus Non-Digilive: Mengacu NAMA CSO, BUKAN ID Pelanggan!
    // - ID Pelanggan BUKAN point utama pencarian tiket iCRM.
    const icrmEntries = [];
    const icrmMapByTicket = new Map();
    const icrmMapByTransaction = new Map();
    const icrmMapByIdpel = new Map();
    const icrmMapByAgent = new Map();
    const icrmMapByCustomerWord = new Map();
    const icrmMapByPelaporWord = new Map();
    const icrmMapByPhone = new Map();
    const icrmMapByCustomerAndDate = new Map();
    const icrmMapByIdpelAndAgent = new Map();
    const icrmMapByIdpelAndAgentNoDate = new Map();
    const icrmMapByAgentAndDate = new Map();
    const icrmMapByAgentAndChannel = new Map();

    if (icrmData && icrmData.length > 0) {
      for (const row of icrmData) {
        // Index by Tiket iCRM
        const idTiket = getRowVal(row, [
          'idTiket', 'idtiket', 'ID_Tiket', 'ID Tiket', 'Ticket', 'ticket',
          'id_tiket', 'No Tiket', 'idca', 'IDCA', 'Ticket Number', 'TicketID',
          'No. Tiket', 'no_tiket', 'Nomor Tiket', 'nomor_tiket'
        ]);
        const uTicket = idTiket ? String(idTiket).toUpperCase().trim() : '';
        if (uTicket) {
          icrmMapByTicket.set(uTicket, row);
          const cleanId = uTicket.replace(/[^A-Za-z0-9]/g, '');
          if (cleanId) icrmMapByTicket.set(cleanId, row);
        }

        // Index by Nomor Transaksi (Acuan Utama Tri-Matching Digilive V2)
        const noTrx = getRowVal(row, [
          'noTransaksi', 'notransaksi', 'no_transaksi', 'No Transaksi', 'No_Transaksi',
          'nomor_transaksi', 'nomortransaksi', 'transaksi_id', 'idTransaksi', 'transaction_id',
          'noTrx', 'No Trx', 'Transaction ID', 'Transaction No', 'No. Transaksi', 'idChat', 'id_chat',
          'idinsiden', 'id_insiden', 'ID Insiden', 'Incident ID', 'incident_id', 'sidbaru', 'sidlama',
          'Session ID', 'session_id', 'order_id', 'Order ID', 'No Pesanan', 'ref_tiket', 'referensi',
          'idinteraksi', 'id_interaksi', 'interaction_id', 'kode_chat', 'room_id', 'conversation_id', 'ticket_ref', 'no_ref', 'ref'
        ]);
        const indexTrxKey = (rawVal) => {
          if (!rawVal) return;
          const uTrx = String(rawVal).toUpperCase().trim();
          if (!uTrx || uTrx === '-' || uTrx.length < 3) return;
          if (!icrmMapByTransaction.has(uTrx)) icrmMapByTransaction.set(uTrx, []);
          icrmMapByTransaction.get(uTrx).push(row);

          const cleanTrx = uTrx.replace(/[^A-Za-z0-9]/g, '');
          if (cleanTrx && cleanTrx !== uTrx) {
            if (!icrmMapByTransaction.has(cleanTrx)) icrmMapByTransaction.set(cleanTrx, []);
            icrmMapByTransaction.get(cleanTrx).push(row);
          }
          // Jika berawalan ICHAT_12345 / ICHAT-12345, indeks juga bagian angka 12345
          const mIchat = uTrx.match(/^ICHAT[_\-: ]*(\d{4,15})$/i);
          if (mIchat && mIchat[1]) {
            if (!icrmMapByTransaction.has(mIchat[1])) icrmMapByTransaction.set(mIchat[1], []);
            icrmMapByTransaction.get(mIchat[1]).push(row);
          }
        };
        indexTrxKey(noTrx);

        // Ekstrak HANYA token ID terstruktur (mengandung angka: misal RPHJ..., R2JC..., no transaksi >= 5 digit, atau ICHAT_...)
        // JANGAN index kata deskripsi umum seperti BILLING / LAMBAT / UPGRADE agar tidak memicu false match lintas pelanggan/CSO
        const isiDesc = getRowVal(row, [
          'isiLaporan', 'isilaporan', 'isi_laporan', 'keluhan', 'keterangan', 'tanggapan',
          'lastkomen', 'keteranganclose', 'idinsiden', 'penyebabdetail', 'notes', 'note'
        ]);
        if (isiDesc) {
          const descTokens = String(isiDesc).match(/\b[A-Za-z0-9_\-]{5,25}\b/g) || [];
          for (const tok of descTokens) {
            const uTok = tok.toUpperCase().trim();
            const isStructuredId = isValidIcrm(uTok) || /^\d{5,15}$/.test(uTok) || /^ICHAT[_\-]*\d{4,15}$/i.test(uTok);
            if (isStructuredId) {
              indexTrxKey(uTok);
            }
          }
        }

        // Index Relasi Spesifik iCRM Sesuai Alur:
        // idTiket, idPelanggan, namaKelompok (kategori), namaPelanggan, waktuGangguan (waktu tiket tsb), penerimaLaporan (CSO naker), namaSumber (layanan)
        const idPel = getRowVal(row, ['idPelanggan', 'idpelanggan', 'id_pelanggan', 'ID Pelanggan', 'id_pengguna', 'idPengguna']);
        const rawCustIcrm = getRowVal(row, ['namaPelanggan', 'namapelanggan', 'Customer Name', 'Customer', 'User', 'Name', 'namaPengguna', 'namapengguna']);
        const rawPelaporIcrm = getRowVal(row, ['namaPelapor', 'namapelapor', 'nama_pelapor', 'Nama Pelapor', 'NamaPelapor', 'pelapor', 'Pelapor']);
        const rawAgentIcrm = getRowVal(row, ['penerimaLaporan', 'penerimalaporan', 'Agent', 'agent', 'nama_agen', 'penerima', 'Handling', 'handling', 'namaAgent', 'namaagen']);
        const rawKelompokIcrm = getRowVal(row, ['namaKelompok', 'namakelompok', 'Category', 'category', 'Kelompok', 'topik', 'Topic']);
        const waktuSelesaiIcrm = getRowVal(row, [
          'WaktuLaporanSelesai', 'waktulaporanselesai', 'waktu_laporan_selesai', 'Waktu Laporan Selesai',
          'Waktu Selesai', 'waktuSelesai', 'tanggalSelesai', 'tanggalselesai'
        ]);
        const waktuGangguan = waktuSelesaiIcrm || getRowVal(row, ['waktuGangguan', 'waktugangguan', 'waktuLapor', 'waktulapor', 'waktu', 'tanggal', 'date', 'Date', 'tanggalMasuk']);
        const rawSumberIcrm = getRowVal(row, ['namaSumber', 'namasumber', 'Layanan', 'layanan', 'Channel', 'channel', 'sumber']);
        const resChannelIcrm = resolveChannel(rawSumberIcrm || 'Inbound');
        const isIcrmIchatSource = /ICHAT|LIVE\s*CHAT|MY\s*ICON|MYICON|DIGILIVE/i.test(String(rawSumberIcrm || ''));

        const cleanIdpelIcrm = cleanIdpel(idPel) || extractIdpelFromText(rawCustIcrm) || extractIdpelFromText(isiDesc);
        const rawPhoneIcrm = getRowVal(row, ['telepon', 'telppelanggan', 'noTelp', 'no_telp', 'teleponPelapor', 'hp', 'phone', 'contact']);
        const phoneInDesc = isiDesc ? (String(isiDesc).match(/\b(?:\+?62|0)8\d{7,11}\b/) || [null])[0] : null;
        const cleanPhoneIcrm = cleanPhone(rawPhoneIcrm) || cleanPhone(phoneInDesc);
        const normAgentIcrm = normalizeAgentName(rawAgentIcrm);
        const cleanAgentIcrm = cleanSmgAgentName(rawAgentIcrm);
        const normCustIcrm = normalizeCustName(rawCustIcrm);
        const custWordsIcrm = getCustWords(rawCustIcrm);
        const normPelaporIcrm = normalizeCustName(rawPelaporIcrm);
        const pelaporWordsIcrm = getCustWords(rawPelaporIcrm);
        const catIcrm = resolveCategoryName(rawKelompokIcrm);
        const waktuLaporIcrm = getRowVal(row, ['waktuGangguan', 'waktugangguan', 'waktuLapor', 'waktulapor', 'waktubuat', 'tanggalMasuk', 'waktu', 'tanggal', 'date', 'Date']);
        const parsedTxDate = parseItemDateString(waktuLaporIcrm || waktuSelesaiIcrm || waktuGangguan);
        const timeInfoIcrm = extractTimeInfo(waktuLaporIcrm || waktuSelesaiIcrm || waktuGangguan);
        const dateStr = parsedTxDate ? parsedTxDate.replace(/-/g, '') : (waktuGangguan ? String(waktuGangguan).slice(0, 10).replace(/[^0-9]/g, '') : '');

        const icrmEntry = {
          row,
          ticketId: uTicket,
          noTrx: noTrx ? String(noTrx).toUpperCase().trim() : '',
          idpel: cleanIdpelIcrm,
          phone: cleanPhoneIcrm,
          normAgent: normAgentIcrm,
          cleanAgent: cleanAgentIcrm,
          normCust: normCustIcrm,
          custWords: custWordsIcrm,
          rawPelapor: rawPelaporIcrm,
          normPelapor: normPelaporIcrm,
          pelaporWords: pelaporWordsIcrm,
          category: catIcrm,
          dateStr: parsedTxDate,
          timeInfo: timeInfoIcrm,
          isIchatSource: isIcrmIchatSource,
          channel: resChannelIcrm,
          usedForIchat: false,
        };
        icrmEntries.push(icrmEntry);

        if (cleanIdpelIcrm) {
          if (!icrmMapByIdpel.has(cleanIdpelIcrm)) {
            icrmMapByIdpel.set(cleanIdpelIcrm, []);
          }
          icrmMapByIdpel.get(cleanIdpelIcrm).push(icrmEntry);
        }

        if (normAgentIcrm) {
          if (!icrmMapByAgent.has(normAgentIcrm)) {
            icrmMapByAgent.set(normAgentIcrm, []);
          }
          icrmMapByAgent.get(normAgentIcrm).push(icrmEntry);
        }

        for (const w of custWordsIcrm) {
          if (!icrmMapByCustomerWord.has(w)) {
            icrmMapByCustomerWord.set(w, []);
          }
          icrmMapByCustomerWord.get(w).push(icrmEntry);
        }

        for (const w of pelaporWordsIcrm) {
          if (!icrmMapByPelaporWord.has(w)) {
            icrmMapByPelaporWord.set(w, []);
          }
          icrmMapByPelaporWord.get(w).push(icrmEntry);
        }

        if (cleanPhoneIcrm) {
          if (!icrmMapByPhone.has(cleanPhoneIcrm)) {
            icrmMapByPhone.set(cleanPhoneIcrm, []);
          }
          icrmMapByPhone.get(cleanPhoneIcrm).push(icrmEntry);
        }

        // Backward compatibility key maps
        if (cleanIdpelIcrm && cleanAgentIcrm && dateStr) {
          const keyAgentIdpel = `${cleanIdpelIcrm}_${cleanAgentIcrm.toUpperCase()}_${dateStr}`;
          if (!icrmMapByIdpelAndAgent.has(keyAgentIdpel)) {
            icrmMapByIdpelAndAgent.set(keyAgentIdpel, []);
          }
          icrmMapByIdpelAndAgent.get(keyAgentIdpel).push(row);
        }

        if (cleanIdpelIcrm && cleanAgentIcrm) {
          const keyNoDate = `${cleanIdpelIcrm}_${cleanAgentIcrm.toUpperCase()}`;
          if (!icrmMapByIdpelAndAgentNoDate.has(keyNoDate)) {
            icrmMapByIdpelAndAgentNoDate.set(keyNoDate, []);
          }
          icrmMapByIdpelAndAgentNoDate.get(keyNoDate).push(row);
        }

        if (cleanIdpelIcrm && dateStr) {
          const key = `${cleanIdpelIcrm}_${dateStr}`;
          if (!icrmMapByCustomerAndDate.has(key)) {
            icrmMapByCustomerAndDate.set(key, []);
          }
          icrmMapByCustomerAndDate.get(key).push(row);
        }

        if (cleanAgentIcrm && dateStr) {
          const keyAgentDate = `${cleanAgentIcrm.toUpperCase()}_${dateStr}`;
          if (!icrmMapByAgentAndDate.has(keyAgentDate)) {
            icrmMapByAgentAndDate.set(keyAgentDate, []);
          }
          icrmMapByAgentAndDate.get(keyAgentDate).push(row);
        }

        if (cleanAgentIcrm) {
          const uAgent = cleanAgentIcrm.toUpperCase().trim();
          const uChan = (resChannelIcrm || '').toUpperCase().trim();
          const agentChanKey = `${uAgent}_${uChan}`;
          if (!icrmMapByAgentAndChannel.has(agentChanKey)) {
            icrmMapByAgentAndChannel.set(agentChanKey, []);
          }
          icrmMapByAgentAndChannel.get(agentChanKey).push(row);

          if (!icrmMapByAgentAndChannel.has(uAgent)) {
            icrmMapByAgentAndChannel.set(uAgent, []);
          }
          icrmMapByAgentAndChannel.get(uAgent).push(row);
        }
      }
    }

    const matchedIcrmTicketSet = new Set();
    const usedIcrmTicketsForIchat = new Set();
    const seenGlobalCandidateKeys = new Set();

    const ichatDigiliveList = [];
    const ichatSubServiceCounts = { 'I-Chat': 0, 'Layanan DM': 0, 'Comment Instagram': 0, 'Google Play': 0 };
    const otherChannelsList = [];
    const unmatchedSmgList = [];
    const nonSmgList = [];
    const noResponseList = [];
    const conflictList = [];
    const eliminatedBadRatingList = [];
    const eliminatedRealMonitList = [];
    const eliminatedAlarmList = [];
    const eliminatedSameDayOrFutureList = [];

    // Shared validator kecocokan metadata opsional iChat terhadap iCRM (hanya untuk pengayaan informasi jika Ref cocok; tidak pernah mengeliminasi iChat)
    const areCategoriesSoftCompatible = (c1, c2) => {
      if (!c1 || !c2 || c1 === c2) return true;
      const pair = [c1, c2].sort().join('|');
      // Hanya blokir kontras domain nyata (mis. GANGGUAN vs INFORMASI), izinkan kasus INFORMASI<->PERMOHONAN/KELUHAN atau GANGGUAN<->KELUHAN
      return pair === 'INFORMASI|PERMOHONAN' || pair === 'INFORMASI|KELUHAN' || pair === 'GANGGUAN|KELUHAN';
    };

    const evaluateIcrmCandidateConsistency = (icrmRow, ctx, matchSource = 'FALLBACK') => {
      if (!icrmRow) return { ok: false, confidence: 'CONFLICT', reason: 'Baris iCRM kosong' };
      const icrmAgent = getRowVal(icrmRow, ['penerimaLaporan', 'penerimalaporan', 'Agent', 'agent', 'nama_agen', 'penerima', 'Handling']);
      const normIcrmAgent = normalizeAgentName(icrmAgent);
      const cleanIcrmAgent = cleanSmgAgentName(icrmAgent);
      const icrmIdpelRaw = getRowVal(icrmRow, ['idPelanggan', 'idpelanggan', 'ID Pelanggan', 'id_pelanggan']);
      const icrmCustRaw = getRowVal(icrmRow, ['namaPelanggan', 'namapelanggan', 'Customer Name', 'User', 'Name']);
      const icrmDescRaw = getRowVal(icrmRow, ['isiLaporan', 'isilaporan', 'keluhan', 'keterangan', 'tanggapan']);
      const cleanIcrmIdpel = cleanIdpel(icrmIdpelRaw) || extractIdpelFromText(icrmCustRaw) || extractIdpelFromText(icrmDescRaw);
      const icrmPhoneRaw = getRowVal(icrmRow, ['telepon', 'telppelanggan', 'noTelp', 'no_telp', 'teleponPelapor', 'hp', 'phone', 'contact']);
      const phoneInIcrmDesc = icrmDescRaw ? (String(icrmDescRaw).match(/\b(?:\+?62|0)8\d{7,11}\b/) || [null])[0] : null;
      const icrmPhone = cleanPhone(icrmPhoneRaw) || cleanPhone(phoneInIcrmDesc);
      const icrmStartDate = parseItemDateString(getRowVal(icrmRow, ['waktuGangguan', 'waktugangguan', 'waktuLapor', 'waktulapor', 'waktubuat', 'tanggalMasuk', 'waktu', 'tanggal']));
      const icrmEndDate = parseItemDateString(getRowVal(icrmRow, ['WaktuLaporanSelesai', 'waktulaporanselesai', 'waktuSelesai', 'tanggalSelesai', 'date', 'Date']));
      const icrmDate = icrmStartDate || icrmEndDate;
      const icrmCat = resolveCategoryName(getRowVal(icrmRow, ['namaKelompok', 'namakelompok', 'Category', 'category']), '');

      const agentConsistent = (!ctx.normAgent || !normIcrmAgent) ? true : isAgentNameOrTokensMatch(ctx.normAgent, normIcrmAgent, ctx.cleanAgent, cleanIcrmAgent);
      const explicitAgentMatch = Boolean(ctx.normAgent && normIcrmAgent && isAgentNameOrTokensMatch(ctx.normAgent, normIcrmAgent, ctx.cleanAgent, cleanIcrmAgent));
      const idpelConflict = Boolean(ctx.idpel && cleanIcrmIdpel && ctx.idpel !== cleanIcrmIdpel);
      const idpelMatched = Boolean(ctx.idpel && cleanIcrmIdpel && ctx.idpel === cleanIcrmIdpel);
      const phoneMatched = Boolean(ctx.phone && icrmPhone && ctx.phone === icrmPhone);

      let dayDiff = 0;
      const icrmDatesToCheck = [icrmStartDate, icrmEndDate].filter(Boolean);
      if (ctx.dateStr && icrmDatesToCheck.length > 0) {
        dayDiff = Math.min(...icrmDatesToCheck.map(d =>
          Math.abs(Math.round((new Date(ctx.dateStr + 'T00:00:00') - new Date(d + 'T00:00:00')) / 86400000))
        ));
      }
      const allowedDayDiff = (idpelMatched || phoneMatched) ? 2 : 1;
      const dateConflict = Boolean(ctx.dateStr && icrmDatesToCheck.length > 0 && dayDiff > allowedDayDiff);
      const categoryConflict = Boolean(ctx.category && icrmCat && !areCategoriesSoftCompatible(ctx.category, icrmCat) && matchSource === 'FALLBACK');

      if (idpelConflict && matchSource !== 'EXACT_ID') {
        return { ok: false, confidence: 'CONFLICT', reason: `Konflik IDPEL (${ctx.idpel} vs iCRM ${cleanIcrmIdpel})` };
      }
      if (idpelConflict && matchSource === 'EXACT_ID' && !agentConsistent && dateConflict) {
        return { ok: false, confidence: 'CONFLICT', reason: `Konflik IDPEL (${ctx.idpel} vs iCRM ${cleanIcrmIdpel}) & CSO/Tanggal berbeda` };
      }
      if (dateConflict && matchSource !== 'EXACT_ID') {
        return { ok: false, confidence: 'CONFLICT', reason: `Selisih tanggal (${ctx.dateStr} vs iCRM ${icrmDate})` };
      }
      if (!agentConsistent && matchSource === 'FALLBACK') {
        return { ok: false, confidence: 'CONFLICT', reason: `Beda CSO Penangan (${ctx.cleanAgent || ctx.normAgent} vs iCRM ${cleanSmgAgentName(icrmAgent) || icrmAgent})` };
      }
      if (categoryConflict && !idpelMatched && !phoneMatched) {
        return { ok: false, confidence: 'CONFLICT', reason: `Beda Kategori (${ctx.category} vs iCRM ${icrmCat})` };
      }

      if (matchSource === 'EXACT_ID') {
        if (!agentConsistent) {
          return {
            ok: true,
            confidence: 'WEAK',
            ownershipMismatch: true,
            idpelConflict,
            reason: idpelConflict
              ? `Ref iCRM cocok (IDPEL/CSO terkait berbeda: ${ctx.cleanAgent || '-'} vs ${cleanSmgAgentName(icrmAgent) || '-'})`
              : `Ref iCRM cocok, namun beda CSO (${ctx.cleanAgent || '-'} vs iCRM ${cleanSmgAgentName(icrmAgent) || '-'})`,
          };
        }
        if (idpelConflict) {
          return {
            ok: true,
            confidence: 'EXACT_ID',
            ownershipMismatch: false,
            idpelConflict: true,
            reason: `Exact ID + CSO cocok (IDPEL akun ${ctx.idpel} vs iCRM ${cleanIcrmIdpel})`,
          };
        }
        return {
          ok: true,
          confidence: 'EXACT_ID',
          ownershipMismatch: false,
          idpelConflict: false,
          reason: idpelMatched ? 'Exact ID + CSO + IDPEL cocok' : 'Exact ID + CSO cocok',
        };
      }

      if (!explicitAgentMatch) {
        return { ok: false, confidence: 'CONFLICT', reason: 'CSO penangan tidak terkonfirmasi' };
      }
      return {
        ok: true,
        confidence: 'WEAK',
        ownershipMismatch: false,
        reason: idpelMatched ? 'Cocok via CSO + IDPEL + Tanggal' : 'Cocok via CSO + Pelanggan + Tanggal',
      };
    };

    // Helper push candidate with elimination routing & strict anti-duplication
    const handlePushCandidate = (item, targetList) => {
      // 1. Strict anti-duplicate check
      const primaryKey = (item.ticket_id || item.icrm_ticket_id || item.source_ca || item.ichat_ticket_id || '').toUpperCase().trim();
      if (!primaryKey) return;

      const altKeys = [
        primaryKey,
        item.icrm_ticket_id ? item.icrm_ticket_id.toUpperCase().trim() : null,
        item.ichat_ticket_id ? item.ichat_ticket_id.toUpperCase().trim() : null,
        item.source_ca ? String(item.source_ca).toUpperCase().trim() : null,
      ].filter(k => k && k !== '-' && k.length >= 3);

      const isDuplicate = altKeys.some(k => seenGlobalCandidateKeys.has(k));
      if (isDuplicate) {
        return; // Ignore duplicate ticket to maintain zero redundancy!
      }

      // 2. Elimination check (Bad Rating, Real Monitoring, Non-CSO Alarm & Same/Future Date)
      const elim = checkElimination(item);
      if (elim) {
        if (elim.type === 'BAD_RATING') {
          eliminatedBadRatingList.push({
            ...item,
            is_bad_rating: true,
            csat_rating: elim.rating,
            bad_rating_reason: elim.reason,
            is_eliminated: true,
            elimination_reason: elim.elimination_reason,
            notes: (item.notes ? item.notes + ' ' : '') + `[BAD RATING TERDETEKSI: CSAT ${elim.rating}★ - ${elim.reason}]`
          });
        } else if (elim.type === 'REAL_MONITORING') {
          eliminatedRealMonitList.push({
            ...item,
            is_real_monit: true,
            is_eliminated: true,
            elimination_reason: elim.elimination_reason,
            notes: (item.notes ? item.notes + ' ' : '') + `[REAL MONITORING: Terdata pada pengamatan langsung on-duty]`
          });
        } else if (elim.type === 'ALARM_NON_CSO') {
          eliminatedAlarmList.push({
            ...item,
            is_non_cso: true,
            is_eliminated: true,
            elimination_reason: elim.elimination_reason,
            notes: (item.notes ? item.notes + ' ' : '') + `[NON-CSO ALARM: Tiket sistem NOC/NGAOSS awalan A...]`
          });
        } else if (elim.type === 'SAME_OR_FUTURE_DATE' || elim.type === 'LAMPAU_DATE') {
          eliminatedSameDayOrFutureList.push({
            ...item,
            is_same_or_future_date: true,
            is_eliminated: true,
            elimination_reason: elim.elimination_reason,
            notes: (item.notes ? item.notes + ' ' : '') + `[TANGGAL ELIMINASI: ${elim.elimination_reason}]`
          });
        }
      } else {
        const isPriorityBr = checkPriorityBadRating(item);
        targetList.push(isPriorityBr ? { ...item, is_bad_rating: true, is_eliminated: false } : item);
      }

      // Register all keys so this ticket is NEVER duplicated
      altKeys.forEach(k => seenGlobalCandidateKeys.add(k));
    };

    // Alias kolom Ref iCRM pada berkas iChat (dipakai bersama oleh pra-indeks reservasi & loop utama)
    const ICHAT_CRM_REF_KEYS = [
      'idTiketCrm', 'id_tiket_crm', 'ID Tiket CRM', 'ID_Tiket_CRM', 'idTiketCRM', 'idTiket_CRM',
      'ticket_crm', 'crm_ticket', 'id_crm', 'idCrm', 'No Tiket CRM', 'No. Tiket CRM',
      'No Tiket iCRM', 'No. Tiket iCRM', 'noTiketIcrm', 'no_tiket_icrm', 'ticket_icrm',
      'icrm_ticket', 'icrm_id', 'Ticket iCRM', 'ID Tiket iCRM', 'Ref iCRM', 'ref_icrm',
      'ref_tiket', 'referensi', 'no_referensi'
    ];
    const cleanRefKey = (v) => String(v || '').toUpperCase().replace(/[^A-Z0-9]/g, '');

    // Helper buang kolom mentah Excel yg berbenturan dengan metadata canonical (Hashtag, Tags, Durasi, dll)
    const cleanSpread = (obj) => {
      if (!obj || typeof obj !== 'object') return {};
      const { Hashtag, hashtag, Tag, Tags, tags, IDCA, idca, Note, note, Durasi, durasi, Duration, ...rest } = obj;
      return rest;
    };

    // RESERVASI: iCRM yang sudah ditunjuk eksplisit oleh kolom idTiketCrm sebuah chat TIDAK BOLEH dicuri
    // oleh chat lain lewat fallback nama/CSO/waktu (penyebab tiket iChat saling tertukar Ref iCRM-nya).
    const explicitCrmRefOwner = new Map(); // cleanRef -> jumlah chat yang menunjuk
    if (ichatData && ichatData.length > 0) {
      for (const rr of ichatData) {
        const ref = String(getRowVal(rr, ICHAT_CRM_REF_KEYS) || '').trim().toUpperCase();
        if (!isValidIcrm(ref)) continue;
        const ck = cleanRefKey(ref);
        explicitCrmRefOwner.set(ck, (explicitCrmRefOwner.get(ck) || 0) + 1);
      }
    }

    // Cache pencarian kunci CSO iCRM yang cocok (toleran typo & First+Last) per nama CSO iChat
    const fuzzyAgentKeyCache = new Map();
    const findIcrmAgentKeys = (normAgent, cleanAgent = '') => {
      const cacheKey = `${normAgent}|${cleanAgent}`;
      if (!normAgent) return [];
      if (fuzzyAgentKeyCache.has(cacheKey)) return fuzzyAgentKeyCache.get(cacheKey);
      const keys = [];
      for (const k of icrmMapByAgent.keys()) {
        if (isAgentNameOrTokensMatch(normAgent, k, cleanAgent, k)) keys.push(k);
      }
      fuzzyAgentKeyCache.set(cacheKey, keys);
      return keys;
    };

    // 2. PEMROSESAN BERKAS ICHAT: Layanan Digilive Sub Layanan MyIcon+ (Live Chat)
    let ichatSmgCount = 0;
    if (ichatData && ichatData.length > 0) {
      for (const r of ichatData) {
        const rawAgent = getRowVal(r, [
          'namaAgen', 'namaagen', 'Agent', 'agent', 'Handling', 'handling',
          'idAgen', 'idagen', 'Operator', 'operator', 'Petugas', 'CSO', 'cso',
          'Nama Agent', 'nama_agen', 'User Name', 'username', 'Nama Lengkap'
        ]);
        const ichatTicketId = getRowVal(r, [
          'idTiket', 'idtiket', 'ID Tiket', 'ticket_id', 'Ticket', 'TicketID',
          'idChat', 'id_chat', 'Session ID', 'SessionID', 'session_id',
          'Conversation ID', 'ConversationID', 'conversation_id', 'ID Sesi', 'ID Chat', 'ID_Tiket'
        ]);
        const idTiketCrm = getRowVal(r, ICHAT_CRM_REF_KEYS);
        const ichatTrxId = getRowVal(r, [
          'noTransaksi', 'notransaksi', 'no_transaksi', 'No Transaksi', 'No_Transaksi',
          'nomor_transaksi', 'nomortransaksi', 'transaksi_id', 'idTransaksi', 'transaction_id',
          'noTrx', 'No Trx', 'Transaction ID', 'Transaction No', 'No. Transaksi',
          'Order ID', 'OrderID', 'order_id', 'id_insiden', 'Incident ID'
        ]);
        const idPengguna = getRowVal(r, [
          'idPengguna', 'idpengguna', 'ID Pengguna', 'id_pengguna', 'userId', 'user_id',
          'customerId', 'customer_id', 'idPelanggan', 'idpelanggan', 'ID Pelanggan', 'IDPel'
        ]);
        const namaPengguna = getRowVal(r, [
          'namaPengguna', 'namapelanggan', 'namapengguna', 'Nama Pengguna', 'User', 'Name',
          'Customer Name', 'Customer', 'Pelanggan', 'nama'
        ]);
        const rawDateSelesai = getRowVal(r, [
          'tanggalSelesai', 'tanggalselesai', 'tanggal_selesai', 'Waktu Selesai', 'waktuSelesai',
          'Closed At', 'Ended At', 'Waktu Tutup', 'waktuTutup'
        ]);
        const rawDateMasuk = getRowVal(r, [
          'tanggalMasuk', 'tanggalmasuk', 'Tanggal Masuk', 'tanggalPickup', 'tanggal', 'Date', 'date',
          'waktu', 'waktuLapor', 'waktuGangguan', 'createdAt', 'startChat', 'Timestamp'
        ]);
        const rawDate = rawDateSelesai || rawDateMasuk;
        const rawHandlingTime = getRowVal(r, ['handlingTime', 'handlingtime', 'duration', 'durasi', 'Duration']);
        const chatCategoryRaw = getRowVal(r, ['keluhan', 'Keluhan', 'kategori', 'category', 'Kategori', 'kelompok', 'namaKelompok', 'nama_kelompok', 'Category', 'Group']);
        const chatSubCatRaw = getRowVal(r, [
          'namaKondisi', 'nama_kondisi', 'namakondisi', 'subKategori', 'sub_category', 'Sub Kategori', 'Subkategori',
          'Type of Complaint', 'typeOfComplaint', 'type_of_complaint', 'Complaint Type', 'complaint_type', 'Jenis Keluhan'
        ]);
        const chatTopic = getRowVal(r, [
          'topik', 'topic', 'issue', 'Subjek', 'Subject', 'Tag', 'Tags', 'Deskripsi', 'kategori', 'category', 'status'
        ]);
        const isPlaceholderSubVal = (val = '') => {
          const u = String(val || '').toUpperCase().replace(/\s+/g, ' ').trim();
          return !u || ['-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA', 'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)', 'LIVECHAT', 'LIVE CHAT', 'SOCMED INTERACTION', 'BELUM TERKLASIFIKASI (ICRM)'].includes(u);
        };

        const ichatSubService = resolveIchatSubService(r);
        // Filter Agen SMG (Semarang): Validasi Human CSO Semarang untuk Live Chat (iChat Digilive All)
        const agentVal = validateAgentCode(rawAgent, 'Digilive', 'ICHAT');
        if (!agentVal.isValid) {
          nonSmgList.push({
            ...r,
            ticket_id: ichatTicketId,
            agent_name: rawAgent,
            raw_handling: rawAgent,
            channel: 'Digilive',
            ichat_sub_service: ichatSubService,
            sub_category: `${ichatSubService} (${chatSubCatRaw || 'Live Chat'})`,
            tarikan_source: 'ICHAT',
            is_matched: false,
            reason: agentVal.reason
          });
          continue;
        }

        ichatSmgCount++;
        const cleanAgent = cleanSmgAgentName(rawAgent);
        const idPenggunaAsPhone = cleanPhone(idPengguna);
        const cleanIchatPhone = cleanPhone(getRowVal(r, ['telepon', 'noTelp', 'no_telp', 'hp', 'phone', 'teleponPengguna'])) || idPenggunaAsPhone;
        const cleanIchatIdpel = idPenggunaAsPhone ? extractIdpelFromText(namaPengguna) : (cleanIdpel(idPengguna) || extractIdpelFromText(namaPengguna));
        const normIchatAgent = normalizeAgentName(rawAgent);
        const normIchatCust = normalizeCustName(namaPengguna);
        const ichatCustWords = getCustWords(namaPengguna);
        const ichatCategory = resolveCategoryName(chatCategoryRaw || chatSubCatRaw || chatTopic, chatTopic ? resolveCategoryName(chatTopic) : 'INFORMASI');
        const ichatDate = parseItemDateString(rawDateSelesai || rawDate);
        const ichatTimeInfo = extractTimeInfo(rawDateSelesai || rawDate);

        const uIdTiketCrm = idTiketCrm ? String(idTiketCrm).trim().toUpperCase() : '';
        const hasValidCrmId = isValidIcrm(uIdTiketCrm);

        let matchedIcrmRow = null;
        let matchedIcrmTicketId = null;
        let directIcrmInTopic = [];
        let matchConfidenceInfo = { confidence: 'UNMATCHED', reason: 'Belum ada pasangan iCRM', ownershipMismatch: false };
        const ichatMatchCtx = {
          idpel: cleanIchatIdpel,
          phone: cleanIchatPhone,
          normAgent: normIchatAgent,
          cleanAgent,
          dateStr: ichatDate,
          category: ichatCategory,
        };

        // 1. MAGNETIC POINT 1 (PRIORITAS TERTINGGI): Cek langsung idTiketCrm terhadap idTiket di iCRM
        // Izinkan pembacaan metadata iCRM meskipun sudah direferensikan sesi iChat lain (agar sub-kategori tetap terbaca akurat; anti-duplikasi tetap dijaga seenGlobalCandidateKeys)
        if (hasValidCrmId) {
          const directMatch = icrmMapByTicket.get(uIdTiketCrm) || (uIdTiketCrm.replace(/[^A-Za-z0-9]/g, '') ? icrmMapByTicket.get(uIdTiketCrm.replace(/[^A-Za-z0-9]/g, '')) : null);
          if (directMatch) {
            const crTicket = (getRowVal(directMatch, ['idTiket', 'idtiket', 'ID_Tiket', 'ticket_id', 'Ticket']) || uIdTiketCrm).toUpperCase().trim();
            const check = evaluateIcrmCandidateConsistency(directMatch, ichatMatchCtx, 'EXACT_ID');
            if (check.ok) {
              matchedIcrmRow = directMatch;
              matchedIcrmTicketId = crTicket;
              matchConfidenceInfo = check;
            } else {
              matchConfidenceInfo = check;
            }
          }
        }

        // 2. MAGNETIC POINT 2: Cek HANYA nomor transaksi terstruktur / ID tiket / pola iCRM (R...) — tanpa kata deskripsi umum
        if (!matchedIcrmRow) {
          const candidateTrxKeys = [
            ...(hasValidCrmId ? [uIdTiketCrm, uIdTiketCrm.replace(/[^A-Za-z0-9]/g, '')] : []),
            ichatTrxId,
            ichatTicketId,
          ].filter(k => {
            const s = String(k || '').trim();
            return s !== '' && s !== '-' && (isValidIcrm(s) || /^\d{5,15}$/.test(s));
          });

          const ichatTextToScan = [chatTopic, getRowVal(r, ['notes', 'Note', 'keterangan', 'catatan', 'kesimpulan', 'ringkasan', 'deskripsi', 'keluhan', 'issue'])].filter(Boolean).join(' ');
          const rawTopicTokens = (String(ichatTextToScan).match(/\b([A-Z]{1,3}[0-9][0-9A-Z]{5,12})\b/gi) || []).filter(v => {
            const up = v.toUpperCase().trim();
            if (!isValidIcrm(up)) return false;
            // Prefix R... diakui langsung; prefix non-R (mis. A09...) hanya diakui jika benar ada di tarikan iCRM
            return up.startsWith('R') || icrmMapByTicket.has(up) || icrmMapByTransaction.has(up);
          });
          directIcrmInTopic = Array.from(new Set(rawTopicTokens.map(v => v.toUpperCase().trim())));
          for (const m of directIcrmInTopic) {
            candidateTrxKeys.unshift(m);
          }

          for (const cand of candidateTrxKeys) {
            const uCand = String(cand).toUpperCase().trim();
            const cleanCand = uCand.replace(/[^A-Za-z0-9]/g, '');

            // Cek index noTransaksi iCRM (prioritaskan yang lolos exact ownership & tanpa konflik IDPEL)
            for (const lookupKey of [uCand, cleanCand].filter(Boolean)) {
              if (!icrmMapByTransaction.has(lookupKey)) continue;
              const rows = icrmMapByTransaction.get(lookupKey);
              const eligible = rows.filter(cr => {
                const crTicket = (getRowVal(cr, ['idTiket', 'idtiket', 'ID_Tiket', 'ticket_id', 'Ticket']) || '').toUpperCase().trim();
                return !usedIcrmTicketsForIchat.has(crTicket) && !matchedIcrmTicketSet.has(crTicket);
              });
              // Utamakan yang EXACT_ID (CSO + IDPEL cocok), baru yang WEAK
              let chosen = null;
              let chosenCheck = null;
              for (const cr of eligible) {
                const ck = evaluateIcrmCandidateConsistency(cr, ichatMatchCtx, 'EXACT_ID');
                if (ck.ok && ck.confidence === 'EXACT_ID') {
                  chosen = cr;
                  chosenCheck = ck;
                  break;
                }
                if (ck.ok && !chosen) {
                  chosen = cr;
                  chosenCheck = ck;
                }
              }
              if (chosen) {
                matchedIcrmRow = chosen;
                matchedIcrmTicketId = (getRowVal(chosen, ['idTiket', 'idtiket', 'ID_Tiket', 'ticket_id', 'Ticket']) || '').toUpperCase().trim();
                matchConfidenceInfo = chosenCheck;
                break;
              }
            }
            if (matchedIcrmRow) break;

            // Cek index idTiket iCRM (EXACT_ID tetap mewarisi metadata kategori/sub-kategori meski sudah dipakai sesi lain)
            for (const lookupKey of [uCand, cleanCand].filter(Boolean)) {
              if (!icrmMapByTicket.has(lookupKey)) continue;
              const cr = icrmMapByTicket.get(lookupKey);
              const ck = evaluateIcrmCandidateConsistency(cr, ichatMatchCtx, 'EXACT_ID');
              if (ck.ok) {
                matchedIcrmRow = cr;
                matchedIcrmTicketId = lookupKey;
                matchConfidenceInfo = ck;
                break;
              }
            }
            if (matchedIcrmRow) break;
          }
        }

        // 3. Multi-Criteria Scored Matching Sesuai 5 Poin Magnetik Relasi iChat -> iCRM:
        // Poin 1: idTiketCrm (idTiketCrm vs idTiket di iCRM)
        // Poin 2: idTiket (ichatTicketId vs noTransaksi/idChat/ref_tiket di iCRM)
        // Poin 3: idPengguna (cleanIchatIdpel vs idPelanggan di iCRM)
        // Poin 4: namaPengguna (namaPengguna di iChat vs namaPelapor di iCRM - Pendekatan Utama, fallback namaPelanggan)
        // Poin 5: namaAgen (namaAgen di iChat vs penerimaLaporan di iCRM)
        if (!matchedIcrmRow) {
          const candidatePool = [];
          const seenCandIds = new Set();
          const uRefClean = hasValidCrmId ? cleanRefKey(uIdTiketCrm) : '';
          const addCandEntry = (entry, allowReserved = false) => {
            if (!entry || !entry.ticketId || entry.usedForIchat) return;
            const cKey = cleanRefKey(entry.ticketId);
            if (matchedIcrmTicketSet.has(entry.ticketId) || usedIcrmTicketsForIchat.has(entry.ticketId) || (cKey && (matchedIcrmTicketSet.has(cKey) || usedIcrmTicketsForIchat.has(cKey)))) return;
            // Cegah chat tanpa ref / ref berbeda mencuri tiket iCRM yang sudah ditunjuk eksplisit oleh iChat lain
            if (!allowReserved && cKey && explicitCrmRefOwner.has(cKey) && uRefClean !== cKey) return;
            if (seenCandIds.has(entry.ticketId)) return;
            seenCandIds.add(entry.ticketId);
            candidatePool.push(entry);
          };

          // A1. Cari kandidat berdasarkan idTiketCrm jika ada
          if (hasValidCrmId) {
            for (const e of icrmEntries) {
              if (e.ticketId === uIdTiketCrm || cleanRefKey(e.ticketId) === uRefClean) {
                addCandEntry(e, true);
              }
            }
          }

          // A2. Cari kandidat berdasarkan IDPEL (Point 3)
          if (cleanIchatIdpel && icrmMapByIdpel.has(cleanIchatIdpel)) {
            for (const e of icrmMapByIdpel.get(cleanIchatIdpel)) addCandEntry(e);
          }

          // A3. Cari kandidat berdasarkan No Telepon Pelanggan (untuk kasus Non-IDPEL / INFORMASI)
          if (cleanIchatPhone && icrmMapByPhone.has(cleanIchatPhone)) {
            for (const e of icrmMapByPhone.get(cleanIchatPhone)) addCandEntry(e);
          }

          // B1. Cari kandidat berdasarkan namaPelapor iCRM vs namaPengguna iChat (Point 4 - Pendekatan Utama)
          for (const w of ichatCustWords) {
            if (icrmMapByPelaporWord.has(w)) {
              for (const e of icrmMapByPelaporWord.get(w)) addCandEntry(e);
            }
          }

          // B2. Cari kandidat berdasarkan Nama Pelanggan (Kata kunci)
          for (const w of ichatCustWords) {
            if (icrmMapByCustomerWord.has(w)) {
              for (const e of icrmMapByCustomerWord.get(w)) addCandEntry(e);
            }
          }

          // C. Cari kandidat berdasarkan Nama CSO Agent yang menangani (Point 5 - toleran typo & First+Last)
          for (const ak of findIcrmAgentKeys(normIchatAgent, cleanAgent)) {
            for (const e of (icrmMapByAgent.get(ak) || [])) addCandEntry(e);
          }

          // Evaluasi dan skoring setiap kandidat dengan Hard Ownership, Date, & IDPEL Guard (tanpa tebak acak)
          let bestCand = null;
          let bestScore = 0;
          let bestCheck = null;

          for (const cand of candidatePool) {
            const ck = evaluateIcrmCandidateConsistency(cand.row, ichatMatchCtx, 'FALLBACK');
            if (!ck.ok) continue;

            let score = 0;

            // Point 1: Skor idTiketCrm Match (200 poin)
            if (hasValidCrmId && (cand.ticketId === uIdTiketCrm || cand.ticketId.replace(/[^A-Za-z0-9]/g, '') === uIdTiketCrm.replace(/[^A-Za-z0-9]/g, ''))) {
              score += 200;
            }

            // Point 2: Skor idTiket (ichat session ID) Match ke noTransaksi iCRM (150 poin)
            const trxMatched = cand.noTrx && (cand.noTrx === ichatTicketId || cand.noTrx === ichatTrxId);
            if (trxMatched) score += 150;

            // Point 3: Skor IDPEL / idPengguna / No Telp Match (100 poin IDPEL / 85 poin Telepon)
            const idpelMatched = cleanIchatIdpel && cand.idpel && cleanIchatIdpel === cand.idpel;
            if (idpelMatched) score += 100;
            const phoneMatched = cleanIchatPhone && cand.phone && cleanIchatPhone === cand.phone;
            if (phoneMatched) score += 85;

            // Point 4: Skor namaPengguna vs namaPelapor iCRM (60 poin, fallback namaPelanggan 35 poin)
            const pelaporMatched = isCustNameMatch(ichatCustWords, cand.pelaporWords);
            const custNameMatched = isCustNameMatch(ichatCustWords, cand.custWords);
            if (pelaporMatched) {
              score += 60;
            } else if (custNameMatched) {
              score += 35;
            }

            // Point 5: Skor namaAgen vs penerimaLaporan iCRM (50 poin, toleran typo & First+Last)
            const agentMatched = normIchatAgent && cand.normAgent && isAgentNameOrTokensMatch(normIchatAgent, cand.normAgent, cleanAgent, cand.cleanAgent);
            if (agentMatched) score += 50;

            // Tanpa Exact ID, wajib punya minimal (IDPEL, No Telp, atau Nama Pelanggan match) agar CSO sibuk tidak salah ambil tiket pelanggan lain
            if (!hasValidCrmId && !trxMatched && !idpelMatched && !phoneMatched && !pelaporMatched && !custNameMatched) {
              continue;
            }

            // Skor Sumber Kanal iCRM (ICHAT, LIVE CHAT MY ICON+): 40 poin
            if (cand.isIchatSource) score += 40;

            // Skor Tanggal Transaksi Match (YYYY-MM-DD): 25 poin
            const dateMatched = ichatDate && cand.dateStr && ichatDate === cand.dateStr;
            if (dateMatched) score += 25;

            // Skor Presisi Waktu Transaksi: s/d 30 poin
            if (ichatTimeInfo && cand.timeInfo && dateMatched) {
              const diffMinutes = Math.abs(ichatTimeInfo.totalMinutes - cand.timeInfo.totalMinutes);
              if (diffMinutes === 0) {
                score += 30;
              } else if (diffMinutes <= 3) {
                score += 25;
              } else if (diffMinutes <= 10) {
                score += 15;
              } else if (diffMinutes <= 30) {
                score += 10;
              }
            }

            // Skor Kategori Match: 20 poin
            const catMatched = ichatCategory && cand.category && ichatCategory === cand.category;
            if (catMatched) score += 20;

            if (score >= 100 && score > bestScore) {
              bestScore = score;
              bestCand = cand;
              bestCheck = ck;
            }
          }

          if (bestCand) {
            matchedIcrmRow = bestCand.row;
            matchedIcrmTicketId = bestCand.ticketId;
            matchConfidenceInfo = bestCheck || { confidence: 'WEAK', reason: 'Fallback Multi-Kriteria', ownershipMismatch: false };
            bestCand.usedForIchat = true;
          }
        }

        // Fallback pola tiket iCRM langsung dari topik jika belum ada row iCRM & tidak berstatus CONFLICT
        if (!matchedIcrmTicketId && directIcrmInTopic.length > 0 && matchConfidenceInfo.confidence !== 'CONFLICT') {
          matchedIcrmTicketId = directIcrmInTopic[0].toUpperCase().trim();
          matchConfidenceInfo = { confidence: 'EXACT_ID', reason: 'Pola Ref iCRM eksplisit pada topik', ownershipMismatch: false };
        }

        // Point 3: Kemunculan ID Pelanggan pada lembar sampling tiket mengacu pada relasi transaksi
        let isPelanggan = true;
        let finalIdpel = null;
        let customerNameVal = namaPengguna || '';
        let customerPhoneVal = '';

        if (matchedIcrmRow) {
          if (matchedIcrmTicketId) {
            const cM = cleanRefKey(matchedIcrmTicketId);
            matchedIcrmTicketSet.add(matchedIcrmTicketId);
            usedIcrmTicketsForIchat.add(matchedIcrmTicketId);
            if (cM) {
              matchedIcrmTicketSet.add(cM);
              usedIcrmTicketsForIchat.add(cM);
            }
          }

          const custNameFromIcrm = (getRowVal(matchedIcrmRow, ['namaPelanggan', 'namapelanggan', 'Customer Name', 'User', 'Name']) || '').toUpperCase();
          const idpelFromIcrm = getRowVal(matchedIcrmRow, ['idPelanggan', 'idpelanggan', 'ID Pelanggan', 'id_pelanggan', 'idpel', 'id_pel', 'no_pelanggan', 'noPelanggan']);
          const cleanIcrmIdpel = cleanIdpel(idpelFromIcrm) || extractIdpelFromText(custNameFromIcrm);

          if (cleanIcrmIdpel && (!custNameFromIcrm.includes('NON PELANGGAN') || /^\d{8,16}$/.test(cleanIcrmIdpel)) && !matchConfidenceInfo.idpelConflict) {
            finalIdpel = cleanIcrmIdpel;
            isPelanggan = true;
          } else if (cleanIchatIdpel) {
            finalIdpel = cleanIchatIdpel;
            isPelanggan = true;
          } else if (cleanIcrmIdpel && !custNameFromIcrm.includes('NON PELANGGAN')) {
            finalIdpel = cleanIcrmIdpel;
            isPelanggan = true;
          } else {
            isPelanggan = false;
            finalIdpel = null;
          }
          customerNameVal = matchConfidenceInfo.idpelConflict
            ? (namaPengguna || getRowVal(matchedIcrmRow, ['namaPelapor', 'namapelapor', 'pelapor']) || 'Pelanggan')
            : (getRowVal(matchedIcrmRow, ['namaPelapor', 'namapelapor', 'pelapor']) || getRowVal(matchedIcrmRow, ['namaPelanggan', 'namapelanggan']) || namaPengguna || 'Pelanggan');
          customerPhoneVal = getRowVal(matchedIcrmRow, ['telepon', 'telppelanggan', 'noTelp']) || cleanIchatPhone || '';
        } else {
          // Jika tidak ada baris iCRM: ambil data pelanggan dari sesi iChat sendiri
          if (cleanIchatIdpel && !String(namaPengguna || '').toUpperCase().includes('NON PELANGGAN')) {
            finalIdpel = cleanIchatIdpel;
            isPelanggan = true;
          } else {
            isPelanggan = false;
            finalIdpel = null;
          }
        }

        if (matchedIcrmRow) {
          const rawKondisi = getRowVal(matchedIcrmRow, ['namaKondisi', 'namakondisi', 'NamaKondisi', 'Sub Kategori', 'Subkategori', 'sub_category', 'Subject']);
          const rawKelompok = getRowVal(matchedIcrmRow, ['namaKelompok', 'namakelompok', 'Category', 'category']) || '';
          const icrmCatResolved = resolveCategoryName(rawKelompok || chatCategoryRaw, resolveCategoryName(rawKondisi || chatSubCatRaw, 'INFORMASI'));
          const hasExplicitIcrmMeta = Boolean(rawKelompok || rawKondisi);
          const preferIchatRealTopic = !hasExplicitIcrmMeta
            && Boolean(chatCategoryRaw || chatSubCatRaw || chatTopic)
            && Boolean(ichatCategory);
          let resolvedCategory = preferIchatRealTopic ? ichatCategory : icrmCatResolved;
          const interactionDateVal = rawDate || getRowVal(matchedIcrmRow, ['waktuLapor', 'waktuGangguan', 'waktubuat', 'date']) || '';

          // Patokan UTAMA = row iCRM / kolom eksplisit iChat (keluhan & namaKondisi)
          let cleanIchatSubCat = ((preferIchatRealTopic ? (chatSubCatRaw || chatTopic) : (rawKondisi || chatSubCatRaw || chatTopic)) || 'MyIcon+ LiveChat').trim();
          if (cleanIchatSubCat.length > 100 || cleanIchatSubCat.includes('\n') || cleanIchatSubCat.includes('\r')) {
            cleanIchatSubCat = cleanIchatSubCat.replace(/[\r\n\t]+/g, ' ').slice(0, 100);
          }

          const ichatDurSec = parseDurationSeconds(rawHandlingTime);
          const item = {
            ...cleanSpread(r),
            ticket_id: ichatTicketId,
            baku_ticket_id: ichatTicketId,
            baku_type: 'ICHAT',
            baku_label: `iChat (${ichatSubService})`,
            baku_id: ichatTicketId,
            is_digilive: true,
            ichat_sub_service: ichatSubService,
            service_group: 'DIGILIVE',
            icrm_ticket_id: matchedIcrmTicketId,
            ichat_ticket_id: ichatTicketId,
            omni_ticket_id: null,
            source_ca: ichatTicketId,
            hashtag: `#ICHAT:${ichatTicketId} #ICHAT_VIA:${ichatSubService}${matchedIcrmTicketId ? ' #ICRM:' + matchedIcrmTicketId : ''} ${isPelanggan && finalIdpel ? '#PELANGGAN:' + finalIdpel : '#NON_PELANGGAN'}`,
            agent_name: cleanAgent || rawAgent,
            raw_handling: rawAgent,
            channel: 'Digilive',
            category: resolvedCategory,
            sub_category: cleanIchatSubCat,
            namaKelompok: resolvedCategory,
            namaKondisi: cleanIchatSubCat,
            _has_explicit_cat_sub: Boolean(resolvedCategory && cleanIchatSubCat && !isPlaceholderSubVal(cleanIchatSubCat)),
            customer_name: customerNameVal,
            customer_phone: customerPhoneVal,
            customer_type: isPelanggan ? 'PELANGGAN' : 'NON_PELANGGAN',
            customer_idpel: finalIdpel,
            transaction_duration_seconds: ichatDurSec,
            tarikan_source: 'ICHAT',
            digilive_sub_source: isPelanggan ? 'ICHAT_PELANGGAN' : 'ICHAT_NON_PELANGGAN',
            summary: [
              `[${ichatSubService}]`,
              matchedIcrmTicketId ? `Ref iCRM: ${matchedIcrmTicketId}` : null,
              cleanIchatSubCat && !isPlaceholderSubVal(cleanIchatSubCat) ? cleanIchatSubCat : null,
              getRowVal(matchedIcrmRow, ['isiLaporan', 'keluhan']) || chatTopic || null,
            ].filter(Boolean).join(' • ').slice(0, 500),
            note: matchedIcrmTicketId,
            Note: matchedIcrmTicketId,
            notes: `[iChat ${ichatSubService}] Ref iCRM: ${matchedIcrmTicketId} | No Sesi: ${ichatTicketId} | ID Pengguna: ${finalIdpel || idPengguna || '-'} | Pelapor: ${getRowVal(matchedIcrmRow, ['namaPelapor', 'namapelapor', 'pelapor']) || namaPengguna || '-'} | CSO: ${cleanAgent} | Durasi: ${rawHandlingTime || '-'}`,
            issue_description: getRowVal(matchedIcrmRow, ['isiLaporan', 'keluhan']) || `${ichatSubService} #${ichatTicketId}`,
            interaction_date: interactionDateVal,
            transaction_at: interactionDateVal,
            Date: interactionDateVal,
            date: interactionDateVal,
            is_matched: true,
            icrm_matched: true,
            match_confidence: matchConfidenceInfo.confidence,
            match_reason: `${matchConfidenceInfo.reason} (${ichatSubService})`,
            ownership_mismatch: Boolean(matchConfidenceInfo.ownershipMismatch),
          };

          if (isNoResponseCondition(rawKondisi) || isNoResponseCondition(chatSubCatRaw) || isNoResponseCondition(chatCategoryRaw) || isNoResponseCondition(chatTopic)) {
            noResponseList.push({ ...item, is_matched: false, reason: 'Kondisi: TIDAK ADA RESPON (Disaring)' });
          } else {
            ichatSubServiceCounts[ichatSubService] = (ichatSubServiceCounts[ichatSubService] || 0) + 1;
            handlePushCandidate(item, ichatDigiliveList);
          }
        } else {
          // Formula 2027 (Poin 3, 4 & 5): iChat dikhususkan untuk seluruh sampling Digilive All (4 Sub-Layanan),
          // TANPA eliminasi silang terhadap iCRM jika tidak match atau tidak memiliki idTiketCrm.
          const isConflict = matchConfidenceInfo.confidence === 'CONFLICT';
          const directCrmRef = (!isConflict && (hasValidCrmId || Boolean(matchedIcrmTicketId)))
            ? (hasValidCrmId ? uIdTiketCrm : matchedIcrmTicketId).toUpperCase().trim()
            : (!isConflict && directIcrmInTopic.length > 0 ? directIcrmInTopic[0].toUpperCase().trim() : null);

          if (directCrmRef) {
            const directCrmClean = cleanRefKey(directCrmRef);
            matchedIcrmTicketSet.add(directCrmRef);
            usedIcrmTicketsForIchat.add(directCrmRef);
            if (directCrmClean) {
              matchedIcrmTicketSet.add(directCrmClean);
              usedIcrmTicketsForIchat.add(directCrmClean);
            }
          }

          const interactionDateVal = rawDate || '';
          const defaultCat = (directCrmRef && /^A\d+/i.test(directCrmRef)) ? 'GANGGUAN' : 'INFORMASI';
          const resolvedCategory = resolveCategoryName(chatCategoryRaw || chatSubCatRaw || chatTopic, defaultCat);

          let cleanTopic = (chatSubCatRaw || chatTopic || `${ichatSubService} LiveChat`).trim();
          if (cleanTopic.length > 100 || cleanTopic.includes('\n') || cleanTopic.includes('\r')) {
            cleanTopic = cleanTopic.replace(/[\r\n\t]+/g, ' ').slice(0, 100);
          }

          const hasExplicitIchatMeta = Boolean((chatCategoryRaw || '').trim() && cleanTopic && !isPlaceholderSubVal(cleanTopic));
          const ichatDurSecDirect = parseDurationSeconds(rawHandlingTime);
          const item = {
            ...cleanSpread(r),
            ticket_id: ichatTicketId,
            baku_ticket_id: ichatTicketId,
            baku_type: 'ICHAT',
            baku_label: `iChat (${ichatSubService})`,
            baku_id: ichatTicketId,
            is_digilive: true,
            ichat_sub_service: ichatSubService,
            service_group: 'DIGILIVE',
            icrm_ticket_id: directCrmRef || null,
            ichat_ticket_id: ichatTicketId,
            omni_ticket_id: null,
            source_ca: ichatTicketId,
            hashtag: `#ICHAT:${ichatTicketId} #ICHAT_VIA:${ichatSubService}${directCrmRef ? ' #ICRM:' + directCrmRef : ''} ${isPelanggan && finalIdpel ? '#PELANGGAN:' + finalIdpel : '#NON_PELANGGAN'}`,
            agent_name: cleanAgent || rawAgent,
            raw_handling: rawAgent,
            channel: 'Digilive',
            category: resolvedCategory,
            sub_category: cleanTopic,
            namaKelompok: resolvedCategory,
            namaKondisi: cleanTopic,
            _has_explicit_cat_sub: hasExplicitIchatMeta,
            _needs_icrm_db_lookup: Boolean(directCrmRef),
            customer_name: namaPengguna || (isPelanggan ? 'Pelanggan' : 'Non-Pelanggan'),
            customer_phone: cleanIchatPhone || '',
            customer_type: isPelanggan ? 'PELANGGAN' : 'NON_PELANGGAN',
            customer_idpel: finalIdpel,
            transaction_duration_seconds: ichatDurSecDirect,
            tarikan_source: 'ICHAT',
            digilive_sub_source: isPelanggan ? 'ICHAT_PELANGGAN' : 'ICHAT_NON_PELANGGAN',
            summary: [
              `[${ichatSubService}]`,
              directCrmRef ? `Ref iCRM: ${directCrmRef}` : null,
              cleanTopic && !isPlaceholderSubVal(cleanTopic) ? cleanTopic : null,
              chatTopic && chatTopic !== cleanTopic ? chatTopic : null,
            ].filter(Boolean).join(' • ').slice(0, 500),
            note: directCrmRef || '',
            Note: directCrmRef || '',
            notes: `[iChat ${ichatSubService}]${directCrmRef ? ` Ref iCRM: ${directCrmRef} |` : ''} No Sesi: ${ichatTicketId} | ID Pengguna: ${finalIdpel || idPengguna || '-'} | Pelapor: ${namaPengguna || '-'} | CSO: ${cleanAgent} | Durasi: ${rawHandlingTime || '-'}`,
            issue_description: `${ichatSubService} #${ichatTicketId}${directCrmRef ? ` (iCRM: ${directCrmRef})` : ''} - ${cleanTopic}`,
            interaction_date: interactionDateVal,
            transaction_at: interactionDateVal,
            Date: interactionDateVal,
            date: interactionDateVal,
            is_matched: true,
            icrm_matched: Boolean(directCrmRef),
            match_confidence: 'EXACT_ID',
            match_reason: directCrmRef
              ? `Tarikan iChat Digilive All (${ichatSubService}) + Ref iCRM`
              : `Tarikan Mandiri iChat Digilive All (${ichatSubService})`,
            ownership_mismatch: false,
          };

          if (isNoResponseCondition(chatSubCatRaw) || isNoResponseCondition(chatCategoryRaw) || isNoResponseCondition(chatTopic)) {
            noResponseList.push({ ...item, is_matched: false, reason: 'Kondisi: TIDAK ADA RESPON (Disaring)' });
          } else {
            ichatSubServiceCounts[ichatSubService] = (ichatSubServiceCounts[ichatSubService] || 0) + 1;
            handlePushCandidate(item, ichatDigiliveList);
          }
        }
      }
    }

    // 3. PEMROSESAN TIKET iCRM (Formula 2027 Poin 5 & 10):
    // KHUSUS Non-Digilive (Inbound, Email, Email Outbound, Outbound Call).
    // Back Office dihapus; Digilive All/Socmed tidak diambil dari iCRM melainkan eksklusif dari tarikan iChat.
    if (icrmData && icrmData.length > 0) {
      for (const r of icrmData) {
        const idTiket = getRowVal(r, ['idTiket', 'idtiket', 'ID_Tiket', 'ID Tiket', 'Ticket', 'ticket', 'id_tiket', 'No Tiket', 'idca', 'IDCA']);
        if (!idTiket) continue;
        const uId = idTiket.toUpperCase().trim();
        const cleanId = uId.replace(/[^A-Za-z0-9]/g, '');

        if (matchedIcrmTicketSet.has(uId) || usedIcrmTicketsForIchat.has(uId) || seenGlobalCandidateKeys.has(uId) || (cleanId && (matchedIcrmTicketSet.has(cleanId) || usedIcrmTicketsForIchat.has(cleanId) || seenGlobalCandidateKeys.has(cleanId)))) {
          continue;
        }
        matchedIcrmTicketSet.add(uId);
        if (cleanId) matchedIcrmTicketSet.add(cleanId);

        const rawKondisi = getRowVal(r, ['namaKondisi', 'namakondisi', 'Sub Kategori', 'sub_category', 'Subkategori']);
        const rawSumber = getRowVal(r, ['namaSumber', 'namasumber', 'Layanan', 'layanan', 'Channel', 'channel', 'sumber']);
        const rawAgent = getRowVal(r, ['penerimaLaporan', 'penerimalaporan', 'Agent', 'agent']);
        const rawKelompok = getRowVal(r, ['namaKelompok', 'namakelompok', 'Category', 'category']) || '';
        const customerName = getRowVal(r, ['namaPelanggan', 'namapelanggan', 'Customer Name', 'User', 'Name']);
        const issueDesc = getRowVal(r, ['isiLaporan', 'keluhan', 'tanggapan', 'summary', 'Subject', 'subject']);
        const rawPhoneField = getRowVal(r, ['telepon', 'telppelanggan', 'Phone', 'phone', 'noTelp']);
        const customerPhone = rawPhoneField || (issueDesc ? (String(issueDesc).match(/\b(?:\+?62|0)8\d{7,11}\b/) || [''])[0] : '');
        const interactionDate = getRowVal(r, ['waktuGangguan', 'waktugangguan', 'waktuLapor', 'waktulapor', 'waktubuat', 'Date', 'date']);
        const idPelRaw = getRowVal(r, ['idPelanggan', 'idpelanggan', 'ID Pelanggan', 'id_pelanggan', 'idpel', 'id_pel', 'no_pelanggan', 'noPelanggan']);
        const idPel = cleanIdpel(idPelRaw) || extractIdpelFromText(customerName) || extractIdpelFromText(issueDesc);
        let icrmDurSec = parseDurationSeconds(getRowVal(r, ['Durasi Transaksi', 'durasi_transaksi', 'Durasi', 'durasi', 'Duration', 'AHT', 'handlingTime', 'handlingtime']));
        if (icrmDurSec === null || icrmDurSec === undefined) {
          const rawDurMenit = getRowVal(r, ['durasiLaporanMenit', 'durasilaporanmenit', 'durasi_laporan_menit']);
          if (rawDurMenit !== '' && rawDurMenit !== '-') {
            const mMenit = parseFloat(String(rawDurMenit).replace(',', '.'));
            if (!isNaN(mMenit) && mMenit >= 0) icrmDurSec = Math.round(mMenit * 60);
          }
        }

        let isNonPelanggan = false;
        if ((customerName || '').toUpperCase().includes('NON PELANGGAN') || !idPel) {
          isNonPelanggan = true;
        }

        const catUpper = (rawKelompok || '').toUpperCase();
        const sumberUpper = (rawSumber || '').toUpperCase();
        let resolvedCategory = resolveCategoryName(rawKelompok, resolveCategoryName(rawKondisi, 'INFORMASI'));

        const cleanAgent = cleanSmgAgentName(rawAgent);
        let resolvedChannel = resolveChannel(rawSumber || 'Inbound');
        if (
          catUpper.includes('INTERNAL') ||
          sumberUpper.includes('INTERNAL') ||
          sumberUpper.includes('MANAJEMEN') ||
          sumberUpper.includes('BACK OFFICE') ||
          sumberUpper.includes('BACKOFFICE') ||
          sumberUpper.includes('ESKALASI') ||
          resolvedChannel === 'Back Office'
        ) {
          resolvedChannel = 'Back Office';
        }

        // Point 10: Tolak tiket Back Office / Internal dari sampling Non-Digilive 2027
        if (resolvedChannel === 'Back Office') {
          unmatchedSmgList.push({
            ...cleanSpread(r),
            ticket_id: idTiket,
            baku_ticket_id: idTiket,
            baku_type: 'ICRM',
            baku_label: 'iCRM',
            baku_id: idTiket,
            agent_name: cleanAgent || rawAgent,
            raw_handling: rawAgent,
            channel: 'Back Office',
            category: resolvedCategory,
            sub_category: rawKondisi || '-',
            tarikan_source: 'ICRM',
            is_matched: false,
            reason: 'Dihapus: Tiket Back Office / Internal dikeluarkan dari sampling Non-Digilive 2027',
          });
          continue;
        }

        let cleanIcrmSubCat = (rawKondisi || '').trim();
        if (cleanIcrmSubCat.length > 100 || cleanIcrmSubCat.includes('\n') || cleanIcrmSubCat.includes('\r')) {
          cleanIcrmSubCat = cleanIcrmSubCat.replace(/[\r\n\t]+/g, ' ').slice(0, 100);
        }

        // Validasi Ketat Agent Handling:
        // - Back Office WAJIB BO.02 (e.g. BO.02 VINA WIRANATA, BO 02). Selain BO.02 disaring!
        // - CSO (Inbound, Email, Outbound, Socmed) WAJIB CS.02 / CSO.02. Agen Jakarta (.01) disaring!
        const agentVal = validateAgentCode(rawAgent, resolvedChannel, 'ICRM');
        if (!agentVal.isValid) {
          nonSmgList.push({
            ...r,
            ticket_id: idTiket,
            agent_name: rawAgent,
            raw_handling: rawAgent,
            channel: resolvedChannel,
            sub_category: cleanIcrmSubCat,
            tarikan_source: 'ICRM',
            is_matched: false,
            reason: `Non-SMG Agent (${resolvedChannel}: ${agentVal.reason})`
          });
          continue;
        }

        const icrmItem = {
          ...cleanSpread(r),
          ticket_id: idTiket,
          baku_ticket_id: idTiket,
          baku_type: 'ICRM',
          baku_label: 'iCRM',
          baku_id: idTiket,
          is_digilive: (resolvedChannel === 'Digilive'),
          icrm_ticket_id: idTiket,
          ichat_ticket_id: null,
          omni_ticket_id: null,
          agent_name: cleanAgent || rawAgent,
          raw_handling: rawAgent,
          source_ca: idTiket,
          hashtag: `#ICRM:${idTiket} ${isNonPelanggan ? '#NON_PELANGGAN' : '#PELANGGAN:' + (idPel || '')}`,
          channel: resolvedChannel,
          category: resolvedCategory,
          sub_category: cleanIcrmSubCat,
          namaKelompok: resolvedCategory,
          namaKondisi: cleanIcrmSubCat,
          customer_name: customerName,
          customer_phone: customerPhone,
          customer_type: isNonPelanggan ? 'NON_PELANGGAN' : 'PELANGGAN',
          customer_idpel: isNonPelanggan ? null : (idPel && idPel !== '-' ? idPel : null),
          transaction_duration_seconds: icrmDurSec,
          tarikan_source: 'ICRM',
          digilive_sub_source: 'DIGILIVE_GENERAL',
          notes: issueDesc,
          summary: issueDesc ? String(issueDesc).slice(0, 500) : '',
          issue_description: issueDesc,
          interaction_date: interactionDate,
          transaction_at: interactionDate,
          Date: interactionDate,
          date: interactionDate,
          is_matched: true,
          icrm_matched: true,
        };

        if (isNoResponseCondition(rawKondisi)) {
          noResponseList.push({
            ...icrmItem,
            is_matched: false,
            reason: 'Kondisi: TIDAK ADA RESPON (Disaring, tidak perlu disampling)'
          });
          continue;
        }

        if (resolvedChannel === 'Digilive' || resolvedChannel === 'Socmed') {
          unmatchedSmgList.push({
            ...icrmItem,
            is_matched: false,
            reason: 'Dialihkan ke iChat: Formula 2027 mengambil Digilive All / Socmed secara eksklusif dari tarikan iChat (Point 5)'
          });
        } else {
          handlePushCandidate(icrmItem, otherChannelsList);
        }
      }
    }

    // Helper deduplikasi mutlak untuk memastikan 100% tiket unik (Anti-Redundancy Guarantee)
    const deduplicateTickets = (list) => {
      const seen = new Set();
      const unique = [];
      for (const item of list) {
        const id = (item.ticket_id || item.icrm_ticket_id || item.ichat_ticket_id || item.source_ca || '').toUpperCase().trim();
        if (!id || seen.has(id)) continue;
        seen.add(id);
        unique.push(item);
      }
      return unique;
    };

    // 4. POOL UNIFIED 2027: iChat Digilive All (4 Sub-Layanan) + iCRM Non-Digilive (Inbound, Email, Email Outbound, Outbound Call)
    const allMatchedList = deduplicateTickets([...otherChannelsList, ...ichatDigiliveList]);
    const sopBalancedList = allMatchedList;

    const exactMatchCount = allMatchedList.filter(t => !t.match_confidence || t.match_confidence === 'EXACT_ID').length;
    const weakMatchCount = allMatchedList.filter(t => t.match_confidence === 'WEAK').length;
    const conflictCount = conflictList.length;

    const matchingSummary = {
      matched: allMatchedList,
      sopBalanced: sopBalancedList,
      unmatchedSmg: unmatchedSmgList,
      conflictRows: conflictList,
      nonSmgRows: nonSmgList,
      nonSmgCount: nonSmgList.length,
      noResponseRows: noResponseList,
      noResponseCount: noResponseList.length,
      exactMatchCount,
      weakMatchCount,
      conflictCount,
      eliminatedBadRating: eliminatedBadRatingList,
      eliminatedBadRatingCount: eliminatedBadRatingList.length,
      eliminatedRealMonit: eliminatedRealMonitList,
      eliminatedRealMonitCount: eliminatedRealMonitList.length,
      eliminatedAlarm: eliminatedAlarmList,
      eliminatedAlarmCount: eliminatedAlarmList.length,
      eliminatedSameDayOrFuture: eliminatedSameDayOrFutureList,
      eliminatedSameDayOrFutureCount: eliminatedSameDayOrFutureList.length,
      totalIcrm: icrmData.length,
      totalIchat: ichatData.length,
      totalIchatSmg: ichatSmgCount,
      totalBadRatingIchat: badRatingIchatData ? badRatingIchatData.length : 0,
      ichatPelangganCount: ichatDigiliveList.length,
      ichatSubServiceCounts,
      otherChannelsCount: otherChannelsList.length,
    };

    setMatchingResult(matchingSummary);

    // Tentukan rows yang akan diinjeksi berdasarkan injectSelection
    let rowsToUse = sopBalancedList;
    if (injectSelection === 'matched_only') {
      rowsToUse = allMatchedList.length > 0 ? allMatchedList : sopBalancedList;
    } else if (injectSelection === 'all_smg') {
      rowsToUse = [...allMatchedList, ...unmatchedSmgList];
    }
    setParsedRows(rowsToUse);

    if (rowsToUse.length > 0) {
      setCustomInjectLimit(rowsToUse.length);
    }

    // Enrich unresolved iCRM refs (e.g. cross-day refs / iChat direct refs missing from uploaded ListTicketingRetail) from DB before preview & submit
    const candidatePoolForLookup = [
      ...rowsToUse,
      ...(matchingSummary.matched || []),
      ...(matchingSummary.sopBalanced || []),
      ...(matchingSummary.unmatchedSmg || []),
    ];
    const unresolvedIcrmRefs = Array.from(new Set(
      candidatePoolForLookup
        .filter(item => item?._needs_icrm_db_lookup && item?.icrm_ticket_id)
        .map(item => String(item.icrm_ticket_id).toUpperCase().trim())
        .filter(Boolean)
    ));

    const enrichPromise = unresolvedIcrmRefs.length > 0
      ? api.lookupIcrmRefs(unresolvedIcrmRefs).then(lookupRes => {
        const matchesMap = (lookupRes?.success && lookupRes?.matches) ? lookupRes.matches : {};
        if (!matchesMap || Object.keys(matchesMap).length === 0) return rowsToUse;
        let enrichedCount = 0;
        const applyDbIcrmMeta = (item, trackCount = false) => {
          if (!item?._needs_icrm_db_lookup || !item?.icrm_ticket_id) return item;
          const rawRef = String(item.icrm_ticket_id).toUpperCase().trim();
          const cleanRef = rawRef.replace(/[^A-Z0-9]/g, '');
          const meta = matchesMap[rawRef] || (cleanRef ? matchesMap[cleanRef] : null);
          if (!meta) return item;
          if (trackCount) enrichedCount++;
          const curSubUpper = String(item.sub_category || '').toUpperCase().replace(/\s+/g, ' ').trim();
          const curIsPlaceholder = !curSubUpper || ['-', 'N/A', 'UMUM', 'OTHER', 'LAINNYA', 'MYICON+ LIVECHAT', 'MYICON+ LIVE CHAT', 'MYICON+ (LIVE CHAT)', 'LIVECHAT', 'LIVE CHAT', 'SOCMED INTERACTION', 'BELUM TERKLASIFIKASI (ICRM)'].includes(curSubUpper);
          const shouldUpdateCatSub = !item._has_explicit_cat_sub || curIsPlaceholder;
          const nextCat = shouldUpdateCatSub ? resolveCategoryName(meta.category_name, item.category || 'GANGGUAN') : (item.category || resolveCategoryName(meta.category_name, 'GANGGUAN'));
          const nextSub = shouldUpdateCatSub ? (meta.sub_category_name || item.sub_category || '').trim() : (item.sub_category || meta.sub_category_name || '').trim();
          const nextIdpel = item.customer_idpel || meta.customer_idpel || null;
          const nextCustType = (nextIdpel && nextIdpel !== '-') ? 'PELANGGAN' : (meta.customer_type || item.customer_type);
          const nextCustName = (!item.customer_name || item.customer_name === 'Non-Pelanggan' || String(item.customer_name).startsWith('User')) && meta.customer_name
            ? meta.customer_name
            : item.customer_name;
          const nextHashtag = (nextIdpel && nextIdpel !== '-')
            ? (String(item.hashtag || '').includes('#PELANGGAN:')
              ? String(item.hashtag || '')
              : `${String(item.hashtag || '').replace(/#NON_PELANGGAN/gi, '').trim()} #PELANGGAN:${nextIdpel}`.trim())
            : String(item.hashtag || '');
          return {
            ...item,
            hashtag: nextHashtag,
            category: nextCat,
            sub_category: nextSub || item.sub_category,
            namaKelompok: nextCat,
            namaKondisi: nextSub || item.sub_category,
            customer_idpel: nextIdpel,
            customer_type: nextCustType,
            customer_name: nextCustName,
            customer_phone: item.customer_phone || meta.customer_phone || '',
            summary: [
              `Ref iCRM: ${rawRef}`,
              nextSub || null,
              meta.summary ? String(meta.summary).slice(0, 350) : null,
            ].filter(Boolean).join(' • ').slice(0, 500),
            match_reason: `${item.match_reason || 'Ref iCRM'} + DB iCRM (${nextCat} / ${nextSub})`,
            _needs_icrm_db_lookup: false,
          };
        };
        const updatedRows = rowsToUse.map(item => applyDbIcrmMeta(item, true));
        setParsedRows(updatedRows);
        setMatchingResult(prev => prev ? {
          ...prev,
          matched: (prev.matched || []).map(item => applyDbIcrmMeta(item, false)),
          sopBalanced: (prev.sopBalanced || []).map(item => applyDbIcrmMeta(item, false)),
          unmatchedSmg: (prev.unmatchedSmg || []).map(item => applyDbIcrmMeta(item, false)),
          dbEnrichedIcrmCount: enrichedCount,
        } : prev);
        return updatedRows;
      }).catch(() => rowsToUse)
      : Promise.resolve(rowsToUse);

    // Trigger preview payload audit (ambil sampel representatif iCRM & iChat beserta asal berkas per baris)
    enrichPromise.then(finalRowsForPreview => {
      const icrmSample = finalRowsForPreview.filter(r => r.tarikan_source !== 'ICHAT').slice(0, 25);
      const ichatSample = finalRowsForPreview.filter(r => r.tarikan_source === 'ICHAT').slice(0, 25);
      const sampleRows = [...icrmSample, ...ichatSample].map(r => ({
        ...r,
        tarikan_source: r.tarikan_source === 'ICHAT' ? 'ICHAT' : 'ICRM',
        source_file: r.tarikan_source === 'ICHAT'
          ? (ichatFileName || 'report-conversation.xlsx')
          : (icrmFileName || 'ListTicketingRetail_iCRM.xlsx')
      }));
      const previewFileName = (icrmSample.length > 0 && ichatSample.length > 0)
        ? 'Matched_iCRM_NonDigilive_iChat_Digilive.xlsx'
        : (ichatSample.length > 0
          ? (ichatFileName || 'report-conversation.xlsx')
          : (icrmFileName || 'ListTicketingRetail_iCRM.xlsx'));
      const payload = {
        import_type: 'CRM_RAW',
        rows: sampleRows,
        file_name: previewFileName,
        channel: 'Auto',
      };
      return api.previewImport(payload);
    }).then(res => {
      if (res?.success) {
        setPreviewResult({
          ...res,
          summary: {
            ...res.summary,
            total_rows: rowsToUse.length,
            valid_count: rowsToUse.length,
            new_count: rowsToUse.length,
          }
        });
      }
    }).catch(err => {
      console.warn('Preview import audit notice:', err);
    });
  };

  // Backwards compatibility alias
  const executeDualMatching = (icrmData = []) => {
    executeTriMatching(icrmData, ichatRows, [], realMonitEliminationKeys);
  };

  // Handler Upload Slot 1: iCRM Retail (ListTicketingRetail 62 Kolom — Non-Digilive)
  const handleIcrmFile = (file) => {
    if (!file) return;
    setPreviewLoading(true);

    const reader = new FileReader();
    reader.onload = (e) => {
      try {
        const buffer = e.target.result;
        const rows = parseExcelBufferToRows(buffer, file.name);
        const role = detectFileRole(file.name, rows);

        if (role === 'omni_deprecated') {
          showToast('Berkas Omni sudah tidak digunakan pada Q-Apps 2027. Gunakan tarikan iCRM (Non-Digilive), iChat (Digilive All), atau Bad Rating iChat.', 'error');
          return;
        }
        if (role === 'badrating_ichat') {
          showToast('Upload report-satisfaction tidak lagi diperlukan. Bad Rating diolah melalui menu Monitoring Bad Rating (Google Spreadsheet).', 'warning');
          setPreviewLoading(false);
          return;
        }
        if (role === 'ichat' && (!ichatFile || ichatRows.length === 0)) {
          setIchatFile(file);
          setIchatFileName(file.name);
          setIchatFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
          setIchatRows(rows);
          showToast(`Berkas terdeteksi sebagai Tarikan iChat (${rows.length.toLocaleString('id-ID')} baris) dan dialihkan ke Slot 2.`);
          executeTriMatching(icrmRows, rows, [], realMonitEliminationKeys);
          return;
        }

        setIcrmFile(file);
        setIcrmFileName(file.name);
        setIcrmFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
        setIcrmRows(rows);
        showToast(`Berkas iCRM Non-Digilive (${rows.length.toLocaleString('id-ID')} baris) berhasil dimuat.`);

        executeTriMatching(rows, ichatRows, [], realMonitEliminationKeys);
      } catch (err) {
        setImportStatus({ type: 'error', message: 'Gagal membaca berkas iCRM: ' + err.message });
      } finally {
        setPreviewLoading(false);
      }
    };
    reader.readAsArrayBuffer(file);
  };

  // Handler Upload Slot 2: iChat Report Conversation (Digilive All: I-Chat, Layanan DM, Comment IG, Google Play)
  const handleIchatFile = (file) => {
    if (!file) return;
    setPreviewLoading(true);

    const reader = new FileReader();
    reader.onload = (e) => {
      try {
        const buffer = e.target.result;
        const rows = parseExcelBufferToRows(buffer, file.name);
        const role = detectFileRole(file.name, rows);

        if (role === 'omni_deprecated') {
          showToast('Berkas Omni sudah tidak digunakan pada Q-Apps 2027. Unggah Report Conversation iChat untuk Digilive All.', 'error');
          return;
        }
        if (role === 'badrating_ichat') {
          showToast('Upload report-satisfaction tidak lagi diperlukan. Bad Rating diolah melalui menu Monitoring Bad Rating (Google Spreadsheet).', 'warning');
          setPreviewLoading(false);
          return;
        }
        if (role === 'icrm' && (!icrmFile || icrmRows.length === 0)) {
          setIcrmFile(file);
          setIcrmFileName(file.name);
          setIcrmFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
          setIcrmRows(rows);
          showToast(`Berkas terdeteksi sebagai ListTicketingRetail dan dialihkan ke Slot 1.`);
          executeTriMatching(rows, ichatRows, [], realMonitEliminationKeys);
          return;
        }

        setIchatFile(file);
        setIchatFileName(file.name);
        setIchatFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
        setIchatRows(rows);
        showToast(`Berkas iChat Digilive All (${rows.length.toLocaleString('id-ID')} percakapan) berhasil dimuat.`);

        executeTriMatching(icrmRows, rows, [], realMonitEliminationKeys);
      } catch (err) {
        setImportStatus({ type: 'error', message: 'Gagal membaca berkas iChat: ' + err.message });
      } finally {
        setPreviewLoading(false);
      }
    };
    reader.readAsArrayBuffer(file);
  };

  // Multi-File Drop Handler (Formula 2027: iCRM Non-Digilive & iChat Digilive All)
  const handleMultiFileDrop = (fileList) => {
    if (!fileList || fileList.length === 0) return;
    const files = Array.from(fileList);

    let nextIcrm = icrmRows;
    let nextIchat = ichatRows;

    let pendingReads = files.length;
    let skippedOmniCount = 0;

    files.forEach(file => {
      const reader = new FileReader();
      reader.onload = (e) => {
        const rows = parseExcelBufferToRows(e.target.result, file.name);
        const detected = detectFileRole(file.name, rows);

        if (detected === 'omni_deprecated') {
          skippedOmniCount++;
        } else if (detected === 'badrating_ichat') {
          showToast('Berkas report-satisfaction dilewati — Bad Rating kini diolah langsung dari Monitoring Bad Rating (Google Spreadsheet).', 'warning');
        } else if (detected === 'ichat') {
          setIchatFile(file);
          setIchatFileName(file.name);
          setIchatFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
          setIchatRows(rows);
          nextIchat = rows;
        } else {
          setIcrmFile(file);
          setIcrmFileName(file.name);
          setIcrmFileSizeText((file.size / (1024 * 1024)).toFixed(2) + ' MB');
          setIcrmRows(rows);
          nextIcrm = rows;
        }

        pendingReads--;
        if (pendingReads === 0) {
          if (skippedOmniCount > 0) {
            showToast(`${skippedOmniCount} berkas Omni dilewati karena Omni tidak lagi digunakan pada Q-Apps 2027.`, 'warning');
          }
          executeTriMatching(nextIcrm, nextIchat, [], realMonitEliminationKeys);
        }
      };
      reader.readAsArrayBuffer(file);
    });
  };

  const handleFileChange = (e) => {
    const file = e.target.files && e.target.files[0];
    if (file) {
      handleMultiFileDrop([file]);
    }
  };

  const handleDragOver = (e) => {
    e.preventDefault();
    e.stopPropagation();
    if (!isDragging) setIsDragging(true);
  };

  const handleDragEnter = (e) => {
    e.preventDefault();
    e.stopPropagation();
    setIsDragging(true);
  };

  const handleDragLeave = (e) => {
    e.preventDefault();
    e.stopPropagation();
    if (e.currentTarget.contains(e.relatedTarget)) return;
    setIsDragging(false);
  };

  const handleDrop = (e) => {
    e.preventDefault();
    e.stopPropagation();
    setIsDragging(false);
    if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
      handleMultiFileDrop(e.dataTransfer.files);
    }
  };

  const submitImport = async () => {
    // Tentukan rows yang akan diinjeksi
    let sourceRows = parsedRows;
    if (matchingResult.matched.length > 0) {
      if (injectSelection === 'sop_digilive_balanced' && matchingResult.sopBalanced && matchingResult.sopBalanced.length > 0) {
        sourceRows = matchingResult.sopBalanced;
      } else if (injectSelection === 'matched_only') {
        sourceRows = matchingResult.matched;
      } else if (injectSelection === 'all_smg') {
        sourceRows = [...matchingResult.matched, ...matchingResult.unmatchedSmg];
      }
    }

    if (!sourceRows || sourceRows.length === 0) {
      setImportStatus({ type: 'error', message: 'Pilih dan proses berkas Excel tarikan iCRM (Non-Digilive) atau iChat (Digilive All) terlebih dahulu.' });
      return;
    }

    // Zero Redundancy / Duplication: Dedup final sourceRows against any potential duplicate ticket ID
    const uniqueSourceRows = [];
    const seenInjectTicketKeys = new Set();
    for (const r of sourceRows) {
      const rawKey = String(r.ticket_id || r.idTiket || r.icrm_ticket_id || r.source_ca || r['Ticket ID'] || r['No Tiket'] || '').toUpperCase().trim();
      if (rawKey && rawKey !== '-' && rawKey.length >= 3) {
        if (seenInjectTicketKeys.has(rawKey)) {
          continue; // Hindari tiket ganda / duplikasi masuk ke pool cadangan
        }
        seenInjectTicketKeys.add(rawKey);
      }
      uniqueSourceRows.push(r);
    }
    sourceRows = uniqueSourceRows;

    // Hitung limit efektif berdasarkan mode yang dipilih
    let effectiveLimit = sourceRows.length;
    if (injectLimitMode === 'auto_need') {
      const calculatedNeed = ((activeDutyCount || 8) * (dailyTotalPerQa || 20)) + (Number(bufferReserveCount) || 0);
      effectiveLimit = Math.min(sourceRows.length, Math.max(1, calculatedNeed));
    } else if (injectLimitMode === 'custom') {
      effectiveLimit = Math.min(sourceRows.length, Math.max(1, Number(customInjectLimit) || 1));
    } else {
      effectiveLimit = sourceRows.length;
    }

    const rowsToInject = sourceRows.slice(0, effectiveLimit);

    setImporting(true);
    setImportStatus({ type: '', message: '' });

    // Pisahkan pengiriman berdasarkan sumber tarikan (iCRM Non-Digilive vs iChat Digilive All)
    // agar file_name batch & header SipImport tidak saling menimpa antar kanal.
    const BATCH_SIZE = 100;
    const uploadGroups = [];
    const icrmRowsToSend = rowsToInject.filter(r => r.tarikan_source !== 'ICHAT');
    const ichatRowsToSend = rowsToInject.filter(r => r.tarikan_source === 'ICHAT');
    if (icrmRowsToSend.length > 0) {
      uploadGroups.push({
        sourceType: 'ICRM',
        fileName: icrmFileName || 'ListTicketingRetail_iCRM.xlsx',
        label: 'iCRM Non-Digilive',
        rows: icrmRowsToSend,
      });
    }
    if (ichatRowsToSend.length > 0) {
      uploadGroups.push({
        sourceType: 'ICHAT',
        fileName: ichatFileName || 'report-conversation-ichat.xlsx',
        label: 'iChat Digilive All',
        rows: ichatRowsToSend,
      });
    }

    const totalChunks = uploadGroups.reduce((acc, g) => acc + Math.ceil(g.rows.length / BATCH_SIZE), 0);

    setImportProgress({
      currentBatch: 1,
      totalBatches: totalChunks,
      processedRows: 0,
      totalRows: rowsToInject.length,
      percent: 0,
      statusText: `Mempersiapkan injeksi batch (Total ${totalChunks} batch, ${rowsToInject.length.toLocaleString('id-ID')} tiket ter-match)...`
    });

    try {
      let totalSuccess = 0;
      let totalFailed = 0;
      let globalChunkNum = 0;
      let processedOverall = 0;

      for (const group of uploadGroups) {
        const groupChunks = [];
        for (let i = 0; i < group.rows.length; i += BATCH_SIZE) {
          groupChunks.push(group.rows.slice(i, i + BATCH_SIZE));
        }

        let activeImportId = null;
        let activeBatchId = null;

        for (let b = 0; b < groupChunks.length; b++) {
          const currentChunk = groupChunks[b];
          const isFirstInGroup = (b === 0);
          const isLastInGroup = (b === groupChunks.length - 1);
          globalChunkNum += 1;
          const isOverallLast = (globalChunkNum === totalChunks);

          setImportProgress({
            currentBatch: globalChunkNum,
            totalBatches: totalChunks,
            processedRows: processedOverall,
            totalRows: rowsToInject.length,
            percent: Math.round(((globalChunkNum - 1) / totalChunks) * 100),
            statusText: `Menginjeksi Batch ${globalChunkNum}/${totalChunks} [${group.label}] (${currentChunk.length} baris)...`
          });

          const payload = {
            import_type: 'CRM_RAW',
            rows: currentChunk.map(r => ({
              ...r,
              tarikan_source: group.sourceType,
              source_file: group.fileName,
            })),
            file_name: group.fileName,
            channel: selectedChannel,
            import_mode: importMode,
            is_first_batch: isFirstInGroup,
            is_last_batch: isLastInGroup,
            batch_index: b + 1,
            total_batches: groupChunks.length,
            import_id: activeImportId,
            batch_id: activeBatchId,
            total_expected_rows: group.rows.length
          };

          let res = null;
          let lastError = null;
          for (let attempt = 1; attempt <= 2; attempt++) {
            try {
              res = await api.processImport(payload);
              if (res?.success) break;
              throw new Error(res?.message || `Gagal pada Batch ${globalChunkNum}`);
            } catch (err) {
              lastError = err;
              if (attempt < 2) {
                setImportProgress(prev => ({
                  ...prev,
                  statusText: `Mencoba ulang Batch ${globalChunkNum}... (${err.message})`
                }));
                await new Promise(r => setTimeout(r, 1500));
              }
            }
          }

          if (!res?.success) {
            throw new Error(lastError?.response?.data?.message || lastError?.message || `Gagal pada Batch ${globalChunkNum}`);
          }

          if (res.import_id) activeImportId = res.import_id;
          if (res.batch_id) activeBatchId = res.batch_id;
          if (res.batch_success_rows !== undefined) totalSuccess += res.batch_success_rows;
          if (res.batch_failed_rows !== undefined) totalFailed += res.batch_failed_rows;

          processedOverall = Math.min(processedOverall + currentChunk.length, rowsToInject.length);
          setImportProgress({
            currentBatch: globalChunkNum,
            totalBatches: totalChunks,
            processedRows: processedOverall,
            totalRows: rowsToInject.length,
            percent: Math.round((globalChunkNum / totalChunks) * 100),
            statusText: isOverallLast
              ? `Finalisasi penyimpanan data tiket matched ke pool cadangan...`
              : `Batch ${globalChunkNum}/${totalChunks} [${group.label}] selesai (${processedOverall.toLocaleString('id-ID')}/${rowsToInject.length.toLocaleString('id-ID')} data)`
          });
        }
      }

      setImportStatus({
        type: 'success',
        message: `Berhasil menginjeksi ${rowsToInject.length.toLocaleString('id-ID')} tiket iCRM Non-Digilive & iChat Digilive All ke pool! Lanjutkan pengolahan Bad Rating di menu Monitoring Bad Rating bila diperlukan.`
      });

      showToast(`Injeksi ${rowsToInject.length.toLocaleString('id-ID')} tiket iCRM & iChat berhasil!`);

      fetchRealMonitoringKeys();

      // Auto-Refresh Bucket & Site Target
      fetchBucketTickets(1);
      fetchSiteSummary();
      fetchCsoTargets();
      window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));

      setTimeout(() => {
        setImportModalOpen(false);
        resetImport();
      }, 2500);

    } catch (err) {
      setImportStatus({
        type: 'error',
        message: 'Terjadi kesalahan pada proses injeksi data: ' + (err.response?.data?.message || err.message)
      });
    } finally {
      setImporting(false);
    }
  };

  const resetImport = () => {
    setIcrmFile(null);
    setIcrmFileName('');
    setIcrmFileSizeText('');
    setIcrmRows([]);
    setIchatFile(null);
    setIchatFileName('');
    setIchatFileSizeText('');
    setIchatRows([]);
    setMatchingResult({
      matched: [],
      sopBalanced: [],
      unmatchedSmg: [],
      nonSmgRows: [],
      nonSmgCount: 0,
      noResponseRows: [],
      noResponseCount: 0,
      eliminatedBadRating: [],
      eliminatedBadRatingCount: 0,
      eliminatedRealMonit: [],
      eliminatedRealMonitCount: 0,
      eliminatedAlarm: [],
      eliminatedAlarmCount: 0,
      eliminatedSameDayOrFuture: [],
      eliminatedSameDayOrFutureCount: 0,
      totalIcrm: 0,
      totalIchat: 0,
      totalIchatSmg: 0,
      totalBadRatingIchat: 0,
      ichatPelangganCount: 0,
      ichatSubServiceCounts: { 'I-Chat': 0, 'Layanan DM': 0, 'Comment Instagram': 0, 'Google Play': 0 },
      otherChannelsCount: 0,
    });
    setPreviewFilterTab('sop_balanced');
    setPreviewSearchTerm('');
    setPreviewBakuFilter('ALL');
    setPreviewConfidenceFilter('ALL');
    setHighlightIchat(true);
    setPreviewRowLimit(100);
    setInjectSelection('sop_digilive_balanced');
    setShowAdvancedInjectSettings(false);
    setImportFile(null);
    setImportFileName('');
    setImportFileSizeText('');
    setSelectedChannel('Auto');
    setDetectedChannel('');
    setParsedRows([]);
    setPreviewResult(null);
    setImportProgress(null);
    setImportStatus({ type: '', message: '' });
    setInjectLimitMode('all');
    setCustomInjectLimit(0);
    setBufferReserveCount(50);
    if (fileInputRef.current) fileInputRef.current.value = '';
    if (icrmFileInputRef.current) icrmFileInputRef.current.value = '';
    if (ichatFileInputRef.current) ichatFileInputRef.current.value = '';
  };

  const fetchRealMonitoringKeys = async () => {
    try {
      const [rmRes, brRes] = await Promise.allSettled([
        api.getRealMonitoringEliminationKeys(),
        api.getBadRatingEliminationKeys(),
      ]);
      let realKeys = null;
      if (rmRes.status === 'fulfilled' && rmRes.value?.success) {
        realKeys = rmRes.value.keys || null;
        setRealMonitEliminationKeys(realKeys);
      }
      if (brRes.status === 'fulfilled' && brRes.value?.success) {
        setDbBadRatingEliminationKeys(brRes.value);
      }
      return realKeys;
    } catch (err) {
      console.warn('Gagal memuat kunci eliminasi Real Monitoring / Bad Rating:', err);
    }
    return null;
  };

  const applyBadRatingSheetPayload = (d = {}) => {
    setBrSheetConfigured(Boolean(d.configured));
    if (typeof d.spreadsheet_url === 'string' && d.spreadsheet_url) {
      setBrSheetUrlInput(d.spreadsheet_url);
    }
    if (d.auth_mode) setBrSheetAuthMode(d.auth_mode);
    setBrSheetHasApiKey(Boolean(d.has_api_key));
    setBrSheetHasSaJson(Boolean(d.has_service_account));
    if (d.workbook_title) setBrSheetWorkbookTitle(d.workbook_title);
    if (Array.isArray(d.sheets)) setBrSheetTabs(d.sheets);
    if (Array.isArray(d.selected_sheets)) setBrSheetSelectedSlugs(d.selected_sheets);
    if (d.yesterday_date) setBrSheetYesterdayDate(d.yesterday_date);
    setBrSheetLastSyncedAt(d.last_synced_at || null);
    if (Array.isArray(d.scraped_rows)) setBrSheetScrapedRows(d.scraped_rows);
    if (d.summary !== undefined) setBrSheetSummary(d.summary);
    if (d.last_pool_sync !== undefined) setBrSheetLastPoolSync(d.last_pool_sync);
  };

  const fetchSpvBadRatingTickets = async () => {
    setSpvBadRatingLoading(true);
    setBrSheetError('');
    try {
      const res = await api.getBadRatingSheetSettings();
      if (res?.success && res.data) {
        applyBadRatingSheetPayload(res.data);
        if (!res.data.configured) {
          setBrSheetShowConfig(true);
        }
      }
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal memuat pengaturan Monitoring Bad Rating.');
    } finally {
      setSpvBadRatingLoading(false);
    }
  };

  const handleDetectBadRatingSheets = async () => {
    if (!brSheetUrlInput.trim()) {
      setBrSheetError('Masukkan Link / URL Google Spreadsheet terlebih dahulu.');
      return;
    }
    setBrSheetDetecting(true);
    setBrSheetError('');
    try {
      const res = await api.detectBadRatingSheets({
        spreadsheet_url: brSheetUrlInput.trim(),
        auth_mode: brSheetAuthMode,
        api_key: brSheetApiKey.trim() || undefined,
        service_account_json: brSheetSaJson.trim() || undefined,
      });
      if (res?.success && res.data) {
        setBrSheetWorkbookTitle(res.data.workbook_title || 'Google Spreadsheet');
        const detectedTabs = res.data.sheets || [];
        setBrSheetTabs(detectedTabs);
        const preSelected = detectedTabs.filter(t => t.is_selected).map(t => t.sheet_slug);
        setBrSheetSelectedSlugs(preSelected.length > 0 ? preSelected : (detectedTabs[0] ? [detectedTabs[0].sheet_slug] : []));
        showToast(res.message || 'Sheet berhasil dideteksi!');
      }
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal mendeteksi sheet workbook.');
    } finally {
      setBrSheetDetecting(false);
    }
  };

  const handleSaveAndScrapeBadRating = async () => {
    if (!brSheetUrlInput.trim()) {
      setBrSheetError('Link Google Spreadsheet wajib diisi.');
      return;
    }
    setBrSheetSaving(true);
    setBrSheetError('');
    try {
      const res = await api.saveBadRatingSheetSettings({
        spreadsheet_url: brSheetUrlInput.trim(),
        auth_mode: brSheetAuthMode,
        api_key: brSheetApiKey.trim() || undefined,
        service_account_json: brSheetSaJson.trim() || undefined,
        selected_sheets: brSheetSelectedSlugs,
        auto_scrape: true,
      });
      if (res?.success && res.data) {
        setBrSheetConfigured(true);
        setBrSheetShowConfig(false);
        setBrSheetApiKey('');
        setBrSheetSaJson('');
        applyBadRatingSheetPayload({ ...res.data, configured: true });
        showToast(res.message || 'Konfigurasi disimpan & scraping berhasil!');
      }
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal menyimpan & scraping Google Spreadsheet.');
    } finally {
      setBrSheetSaving(false);
    }
  };

  const handleRefreshBadRatingSheet = async () => {
    setSpvBadRatingLoading(true);
    setBrSheetError('');
    try {
      const res = await api.refreshBadRatingSheet({});
      if (res?.success && res.data) {
        applyBadRatingSheetPayload({ ...res.data, configured: true });
        showToast(res.message || 'Data Bad Rating H-1 diperbarui.');
      }
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal refresh scraping Bad Rating.');
    } finally {
      setSpvBadRatingLoading(false);
    }
  };

  const handleSyncBadRatingToPool = async () => {
    setBrSheetSyncingPool(true);
    setBrSheetError('');
    try {
      const res = await api.syncBadRatingSheetToPool({
        period: selectedMonth,
        force_refresh: true,
      });
      if (res?.success && res.data) {
        applyBadRatingSheetPayload({ ...res.data, configured: true });
        fetchRealMonitoringKeys();
        fetchBucketTickets(1);
        fetchSiteSummary();
        window.dispatchEvent(new CustomEvent('digiqa:data_refresh'));
        showToast(res.message || 'Tiket Bad Rating berhasil divalidasi & diinjek ke pool!');
      }
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal memvalidasi & menginjek Bad Rating ke pool.');
    } finally {
      setBrSheetSyncingPool(false);
    }
  };

  const handleDisconnectBadRatingSheet = async () => {
    const ok = await showConfirm('Putuskan koneksi Google Spreadsheet Monitoring Bad Rating saat ini?', {
      title: 'Putuskan Link Spreadsheet',
      confirmText: 'Ya, Putuskan',
      type: 'warning',
    });
    if (!ok) return;
    try {
      await api.disconnectBadRatingSheet();
      setBrSheetConfigured(false);
      setBrSheetShowConfig(true);
      setBrSheetTabs([]);
      setBrSheetSelectedSlugs([]);
      setBrSheetScrapedRows([]);
      setBrSheetSummary(null);
      setBrSheetLastPoolSync(null);
      showToast('Koneksi Spreadsheet Bad Rating diputuskan.');
    } catch (err) {
      setBrSheetError(err.response?.data?.message || err.message || 'Gagal memutuskan koneksi.');
    }
  };

  // -------------------------------------------------------------------------
  // Lifecycle Effects
  // -------------------------------------------------------------------------

  useEffect(() => {
    // Selalu sinkronkan summary monitoring, roster, dan kunci eliminasi Real Monitoring agar eliminasi otomatis selalu aktif
    fetchRealMonitoringKeys();
    if (isSupervisor) {
      fetchMonitoringData(true);
      fetchQaRoster(dailyTargetDate, true);
      fetchSubCategoryOptions();
    }

    if (activeTab === 'qa_bucket') {
      fetchBucketTickets(1);
    } else if (activeTab === 'target_breakdown') {
      fetchSiteSummary();
      fetchCsoTargets();
    } else if (activeTab === 'digilive_lock') {
      fetchDigiliveLocks();
    } else if (activeTab === 'sub_category_report') {
      fetchSubCategoryOptions();
      fetchSubCategoryReport();
      fetchCsoClusters();
    } else if (activeTab === 'reassign_logs') {
      fetchReassignmentLogs();
    } else if (activeTab === 'audit_abandoned') {
      fetchMonitoringData();
    } else if (activeTab === 'qa_roster') {
      fetchQaRoster(rosterSelectedDate);
    }
  }, [selectedMonth, activeTab, isSupervisor, dailyTargetDate, rosterSelectedDate]);

  useEffect(() => {
    if (activeTab === 'qa_bucket') {
      fetchBucketTickets(1);
    }
  }, [selectedBucketQa, bucketStatusFilter, bucketTypeFilter, bucketChannelFilter, bucketCategoryFilter]);

  useEffect(() => {
    if (activeTab === 'target_breakdown') {
      fetchCsoTargets();
    }
  }, [csoQaFilter, csoScopeFilter]);

  useEffect(() => {
    setCsoPage(1);
  }, [csoSearch, csoQaFilter, csoChannelFilter, csoScopeFilter, csoHalfFilter, selectedMonth, csoPerPage]);

  // Deep-Link & Notification Query Params Listener
  useEffect(() => {
    const action = searchParams.get('action');
    const openQuota = searchParams.get('open_quota_modal');
    const tabParam = searchParams.get('tab');
    const qaParam = searchParams.get('qa');

    if (action === 'extra_quota' || openQuota === '1' || tabParam === 'quota_requests') {
      if (tabParam === 'quota_requests') {
        setExtraQuotaActiveTab('requests');
      } else {
        setExtraQuotaActiveTab('manual');
      }
      if (qaParam) {
        setExtraQuotaTargetQa(qaParam);
      }
      fetchPendingQuotaRequests();
      fetchDeficitAnalysis(qaParam || undefined);
      setShowExtraQuotaModal(true);
    }
    if (tabParam === 'audit_abandoned') {
      setActiveTab('audit_abandoned');
      fetchMonitoringData();
    }
  }, [searchParams]);

  // Live Auto-Refresh Listener (gunakan ref agar filter & halaman aktif tidak pernah stale saat auto-sync berjalan)
  autoSyncHandlerRef.current = () => {
    if (isSupervisor) {
      fetchMonitoringData(true);
      fetchQaRoster(dailyTargetDate, true);
    }
    if (activeTab === 'qa_bucket') {
      fetchBucketTickets(bucketPage, true);
    } else if (activeTab === 'target_breakdown') {
      fetchSiteSummary(true);
      fetchCsoTargets(true);
    } else if (activeTab === 'digilive_lock') {
      fetchDigiliveLocks(true);
    } else if (activeTab === 'reassign_logs') {
      fetchReassignmentLogs(true);
    } else if (activeTab === 'audit_abandoned') {
      fetchMonitoringData(true);
    } else if (activeTab === 'qa_roster') {
      fetchQaRoster(rosterSelectedDate, true);
    }
  };

  useEffect(() => {
    const onDataRefresh = () => {
      autoSyncHandlerRef.current?.();
    };
    window.addEventListener('digiqa:data_refresh', onDataRefresh);
    return () => window.removeEventListener('digiqa:data_refresh', onDataRefresh);
  }, []);

  // Evaluator List options for Dropdowns
  const qaEvaluatorOptions = [
    { value: 'all', label: 'Semua Evaluator QA' },
    ...((monitoringData?.evaluators || qaRosterData?.evaluators || []).map(q => ({
      value: q.evaluator_name,
      label: q.evaluator_name
    })))
  ];

  // Helper for Channel Icons & Colors
  const getChannelBadge = (channelName = '') => {
    const c = String(channelName).toLowerCase();
    if (c.includes('email outbound') || c.includes('email outbond')) {
      return {
        icon: Mail,
        label: 'Email Outbound',
        bg: 'bg-violet-50/90 text-violet-800 border-violet-200/80',
        dot: 'bg-violet-500'
      };
    }
    if (c.includes('email')) {
      return {
        icon: Mail,
        label: 'Email Inbound',
        bg: 'bg-indigo-50/90 text-indigo-800 border-indigo-200/80',
        dot: 'bg-indigo-500'
      };
    }
    if (c.includes('outbound call') || c.includes('outbond call') || c === 'outbound' || c === 'outbond' || c.includes('obc')) {
      return {
        icon: PhoneCall,
        label: 'Outbound Call',
        bg: 'bg-blue-50/90 text-blue-900 border-blue-300/80',
        dot: 'bg-blue-500'
      };
    }
    if (c.includes('socmed') || c.includes('sosmed') || c.includes('social') || c.includes('whatsapp') || c.includes('instagram') || c.includes('twitter') || c.includes('facebook') || c.includes('coster') || c.includes('google play')) {
      return {
        icon: MessageSquare,
        label: 'Social Media',
        bg: 'bg-sky-50/90 text-sky-900 border-sky-300/80',
        dot: 'bg-sky-500'
      };
    }
    if (c.includes('digilive') || c.includes('live chat') || c.includes('chatbot') || c.includes('webhook') || c.includes('portal') || c.includes('my icon') || c.includes('pln') || c.includes('ngaoss')) {
      return {
        icon: Zap,
        label: 'Digilive Chat',
        bg: 'bg-amber-50/90 text-amber-900 border-amber-300/80',
        dot: 'bg-amber-500'
      };
    }
    if (c.includes('back office') || c.includes('backoffice') || c.includes('bo') || c.includes('eskalasi') || c.includes('internal')) {
      return {
        icon: Building2,
        label: 'Back Office',
        bg: 'bg-purple-50/90 text-purple-900 border-purple-300/80',
        dot: 'bg-purple-500'
      };
    }
    return {
      icon: PhoneCall,
      label: channelName || 'Inbound Call',
      bg: 'bg-emerald-50/90 text-emerald-900 border-emerald-300/80',
      dot: 'bg-emerald-500'
    };
  };

  const CANONICAL_CHANNEL_OPTIONS = [
    { value: 'all', label: 'Semua Saluran' },
    { value: 'Digilive', label: 'Digilive (iChat All)' },
    { value: 'Inbound', label: 'Inbound' },
    { value: 'Email', label: 'Email' },
    { value: 'Email Outbound', label: 'Email Outbound' },
    { value: 'Outbound Call', label: 'Outbound Call' },
  ];

  // Filtered CSO Matrix for Tab 2
  const filteredCsoMatrix = csoMatrix.filter(cso => {
    const matchSearch = csoSearch === '' ||
      (cso.agent_name && cso.agent_name.toLowerCase().includes(csoSearch.toLowerCase())) ||
      (cso.nik && cso.nik.toLowerCase().includes(csoSearch.toLowerCase()));
    const matchChannel = csoChannelFilter === 'all' ||
      (cso.channel && cso.channel.toLowerCase().includes(csoChannelFilter.toLowerCase())) ||
      (cso.service_name && cso.service_name.toLowerCase().includes(csoChannelFilter.toLowerCase())) ||
      (cso.service_group && cso.service_group.toLowerCase().includes(csoChannelFilter.toLowerCase()));
    const t1Slot = cso.target_1_slot ?? 0;
    const t1Quota = cso.target_1_quota ?? 1;
    const t2Slot = cso.target_2_slot ?? 0;
    const t2Quota = cso.target_2_quota ?? 1;
    const matchHalf = csoHalfFilter === 'all'
      || (csoHalfFilter === 't1_empty' && t1Slot === 0)
      || (csoHalfFilter === 't2_empty' && t2Slot === 0)
      || (csoHalfFilter === 't1_full' && t1Slot >= t1Quota)
      || (csoHalfFilter === 't2_full' && t2Slot >= t2Quota);
    return matchSearch && matchChannel && matchHalf;
  });

  // CSO Matrix Pagination calculations
  const totalCsoCount = filteredCsoMatrix.length;
  const isCsoAll = csoPerPage === 'all';
  const effectiveCsoPerPage = isCsoAll ? totalCsoCount : Number(csoPerPage);
  const totalCsoPages = isCsoAll ? 1 : Math.max(1, Math.ceil(totalCsoCount / effectiveCsoPerPage));
  const validCsoPage = Math.min(Math.max(1, csoPage), totalCsoPages);
  const csoStartIndex = totalCsoCount === 0 ? 0 : (validCsoPage - 1) * effectiveCsoPerPage + 1;
  const csoEndIndex = isCsoAll ? totalCsoCount : Math.min(validCsoPage * effectiveCsoPerPage, totalCsoCount);
  const paginatedCsoMatrix = isCsoAll
    ? filteredCsoMatrix
    : filteredCsoMatrix.slice((validCsoPage - 1) * effectiveCsoPerPage, validCsoPage * effectiveCsoPerPage);

  // Mobile View Switcher (Auto switches to Card View on mobile devices / WebViews, Table on Desktop)
  const [mobileViewMode, setMobileViewMode] = useState('cards'); // 'cards' | 'table'

  return (
    <div className="w-full max-w-full space-y-4 pb-28 sm:pb-12">

      {/* 1. Pure Corporate Executive Header Card */}
      <div className="corp-card p-4 sm:p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white border border-slate-200/90 shadow-xs">
        <div className="space-y-1 max-w-3xl">
          <h1 className="text-base sm:text-xl font-bold text-slate-900 tracking-tight">
            Distribusi Sampling Mutu & Kuota Otomatis
          </h1>
        </div>

        {/* Period Selector & Refresh Controls */}
        <div className="flex items-center gap-2.5 self-start lg:self-auto shrink-0 w-full sm:w-auto">
          <div className="w-full sm:w-44">
            <CustomSelect
              value={selectedMonth}
              onChange={(e) => setSelectedMonth(e.target.value)}
              options={[
                { value: '2027-01', label: 'Januari 2027' },
                { value: '2027-02', label: 'Februari 2027' },
                { value: '2027-03', label: 'Maret 2027' },
                { value: '2027-04', label: 'April 2027' },
                { value: '2027-05', label: 'Mei 2027' },
                { value: '2027-06', label: 'Juni 2027' },
                { value: '2027-07', label: 'Juli 2027' },
                { value: '2027-08', label: 'Agustus 2027' },
                { value: '2027-09', label: 'September 2027' },
                { value: '2027-10', label: 'Oktober 2027' },
                { value: '2027-11', label: 'November 2027' },
                { value: '2027-12', label: 'Desember 2027' },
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

          <button
            type="button"
            onClick={() => {
              if (activeTab === 'qa_bucket') fetchBucketTickets(bucketPage);
              else if (activeTab === 'target_breakdown') { fetchSiteSummary(); fetchCsoTargets(); }
              else if (activeTab === 'digilive_lock') fetchDigiliveLocks();
              else if (activeTab === 'reassign_logs') fetchReassignmentLogs();
            }}
            className="p-2.5 rounded-xl bg-slate-50 hover:bg-slate-100 border border-slate-300 text-slate-700 hover:text-slate-900 transition shadow-2xs flex items-center justify-center cursor-pointer"
            title="Refresh Data"
          >
            <RefreshCw className={`w-4 h-4 ${(loadingBucket || loadingSite || loadingLogs) ? 'animate-spin text-blue-600' : ''}`} />
          </button>
        </div>
      </div>

      {/* SUPERVISOR DAILY IMPORT & READINESS REMINDER BANNER */}
      {isSupervisor && <SupervisorImportReminder period={selectedMonth} />}

      {/* 2. Symmetrical 2-Panel Command Center (For Supervisor) */}
      {isSupervisor && (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-3.5">
          {/* Panel 1: Manajemen Berkas CRM (Raw Data) */}
          <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between gap-3 bg-white border border-slate-200 shadow-xs rounded-2xl">
            <div className="flex items-center justify-between gap-2 flex-wrap">
              <div className="flex items-center gap-2.5 min-w-0">
                <div className="w-8 h-8 rounded-xl bg-blue-50 border border-blue-200 flex items-center justify-center text-[#0F2744] shrink-0">
                  <FileSpreadsheet className="w-4 h-4 text-[#0F2744]" />
                </div>
                <div className="min-w-0">
                  <h3 className="text-xs font-bold text-slate-900 uppercase tracking-wider truncate">Manajemen Berkas CRM</h3>
                  <p className="text-[11px] text-slate-500 truncate">File transaksi mentah CRM</p>
                </div>
              </div>
              <div className="flex items-center gap-1.5 shrink-0">
                <span className="text-[10px] font-mono font-bold px-2 py-0.5 rounded bg-blue-50 text-[#0F2744] border border-blue-200">
                  {(bucketData?.stats?.raw_total_imported || 0).toLocaleString('id-ID')} Mentah
                </span>
                <span className="text-[10px] font-mono font-bold px-2 py-0.5 rounded bg-slate-100 text-slate-600 border border-slate-200 hidden sm:inline">
                  Excel 62 Kolom
                </span>
              </div>
            </div>

            {/* Sisa Tiket Mentah Indicator Bar */}
            <div className="p-2.5 bg-slate-50/90 rounded-xl border border-slate-200 flex items-center justify-between gap-1.5 flex-wrap text-xs">
              <div className="flex items-center gap-1.5">
                <Database className="w-3.5 h-3.5 text-blue-700 shrink-0" />
                <span className="text-[11px] text-slate-600 font-medium">Sisa Pool Mentah:</span>
              </div>
              <div className="flex items-center gap-1.5 flex-wrap">
                <span className="font-mono font-bold text-emerald-800 text-xs bg-emerald-100/80 px-2 py-0.5 rounded-md border border-emerald-200">
                  {(bucketData?.stats?.raw_buffer_remaining || 0).toLocaleString('id-ID')} Tiket
                </span>
                <span className="text-[10px] text-slate-400">
                  (Terbagi: {(bucketData?.stats?.raw_assigned_total || bucketData?.stats?.total_bucket || 0).toLocaleString('id-ID')})
                </span>
              </div>
            </div>

            <div className="grid grid-cols-2 gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                onClick={() => {
                  resetImport();
                  fetchRealMonitoringKeys();
                  setImportModalOpen(true);
                }}
                className="px-2.5 py-2 rounded-xl bg-[#0F2744] hover:bg-[#1A365D] text-white font-bold text-xs flex items-center justify-center gap-1.5 shadow-xs transition cursor-pointer"
                title="Setor & Unggah File Raw 2027 (iCRM Non-Digilive, iChat Digilive All, Bad Rating iChat)"
              >
                <Upload className="w-3.5 h-3.5 text-blue-300" />
                <span>Setor Berkas</span>
              </button>

              <button
                type="button"
                onClick={() => {
                  setRecallActiveTab('recall_queue');
                  fetchImportBatches();
                  setRecallModalOpen(true);
                }}
                className="px-2.5 py-2 rounded-xl bg-white hover:bg-rose-50 text-rose-700 font-semibold text-xs border border-rose-200 flex items-center justify-center gap-1.5 shadow-2xs transition cursor-pointer"
                title="Tarik Antrean & Rollback Data Impor"
              >
                <RotateCcw className="w-3.5 h-3.5 text-rose-600" />
                <span>Tarik Data</span>
              </button>

              {isSupervisor && (
                <button
                  type="button"
                  onClick={() => {
                    fetchSpvBadRatingTickets();
                    setSpvBadRatingModalOpen(true);
                  }}
                  className="col-span-2 px-2.5 py-1.5 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-900 font-bold text-xs border border-amber-200 flex items-center justify-center gap-1.5 shadow-2xs transition cursor-pointer"
                  title="Monitoring Tiket Bad Rating iChat (Low CSAT 1 - 2)"
                >
                  <Ban className="w-3.5 h-3.5 text-amber-700" />
                  <span>Monitoring Bad Rating</span>
                </button>
              )}
            </div>
          </div>

          {/* Panel 2: Operasional Auto-Distribusi (Sampling Engine) */}
          <div className="corp-card p-3.5 sm:p-4 flex flex-col justify-between gap-3 bg-white border border-slate-200 shadow-xs rounded-2xl">
            <div className="flex items-center justify-between gap-2 flex-wrap">
              <div className="flex items-center gap-2.5 min-w-0">
                <div className="w-8 h-8 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-center text-emerald-700 shrink-0">
                  <SlidersHorizontal className="w-4 h-4 text-emerald-700" />
                </div>
                <div className="min-w-0">
                  <h3 className="text-xs font-bold text-slate-900 uppercase tracking-wider truncate">Operasional Distribusi</h3>
                  <p className="text-[11px] text-slate-500 truncate">
                    {dailyTotalPerQa} Tiket/QA • 7 Layanan Baku ({dailyComposition.INFORMASI} Info, {dailyComposition.GANGGUAN} Ggn, {dailyComposition.KELUHAN} Kel, {dailyComposition.PERMOHONAN} Perm)
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-1.5 shrink-0">
                <span className="text-[10px] font-mono font-bold px-2 py-0.5 rounded bg-blue-50 text-[#0F2744] border border-blue-200">
                  {bucketData?.stats?.daily_needed_total || dailyTotalSite || 160} Tiket/Hari
                </span>
              </div>
            </div>

            {/* Daily Requirement vs Buffer Pool Indicator */}
            <div className="p-2.5 bg-indigo-50/50 rounded-xl border border-indigo-100 flex items-center justify-between gap-1.5 flex-wrap text-xs">
              <div className="flex items-center gap-1.5">
                <Target className="w-3.5 h-3.5 text-indigo-700 shrink-0" />
                <span className="text-[11px] text-indigo-950 font-semibold">
                  Kebutuhan: <strong>{bucketData?.stats?.daily_needed_total || dailyTotalSite || ((bucketData?.stats?.active_qa_count || 8) * dailyTotalPerQa)} Tiket</strong> ({bucketData?.stats?.single_daily_target || dailyTotalPerQa || 20}/QA)
                </span>
              </div>
              <span className="text-[11px] font-bold text-amber-900 bg-amber-100/90 px-2 py-0.5 rounded-md border border-amber-300">
                Cadangan: {(bucketData?.stats?.raw_buffer_remaining || 0).toLocaleString('id-ID')} Siap
              </span>
            </div>

            <div className="space-y-2 pt-2 border-t border-slate-100">
              {/* Row 1: Primary Distribution Actions */}
              <div className="grid grid-cols-1 gap-2">
                <button
                  type="button"
                  onClick={() => {
                    fetchSubCategoryOptions();
                    fetchSubCategoryReport(true);
                    fetchCsoClusters(true);
                    setShowDailyDistModal(true);
                  }}
                  disabled={distributingDaily}
                  className="px-3 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs flex items-center justify-center gap-2 shadow-xs transition cursor-pointer disabled:opacity-50"
                  title={`Kustomisasi & Jalankan Distribusi Harian (${dailyTotalPerQa} Tiket/QA)`}
                >
                  <Play className={`w-3.5 h-3.5 text-white fill-white ${distributingDaily ? 'animate-spin' : ''}`} />
                  <span className="truncate">{distributingDaily ? 'Membagi...' : `Distribusi Harian (${dailyTotalPerQa}/QA)`}</span>
                </button>
              </div>

              {/* Row 2: Secondary / Target & Setting Utilities */}
              <div className="grid grid-cols-2 gap-2">
                <button
                  type="button"
                  onClick={() => {
                    fetchWeeklyTargets();
                    setShowWeeklyTargetsModal(true);
                  }}
                  className="px-2 py-2 rounded-xl bg-purple-50 hover:bg-purple-100 text-purple-900 border border-purple-200 font-bold text-[11px] flex items-center justify-center gap-1.5 transition cursor-pointer shadow-2xs whitespace-nowrap"
                  title="Setting target kuota tiket mingguan (W1-W4/W5), mode CSO 1x/2x, & akumulasi"
                >
                  <SlidersHorizontal className="w-3.5 h-3.5 text-purple-600 shrink-0" />
                  <span>Target W1–W5</span>
                </button>

                <button
                  type="button"
                  onClick={() => {
                    fetchPendingQuotaRequests();
                    fetchDeficitAnalysis(extraQuotaTargetQa || undefined);
                    setShowExtraQuotaModal(true);
                  }}
                  className="px-2 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold text-[11px] flex items-center justify-center gap-1.5 transition cursor-pointer shadow-2xs relative whitespace-nowrap"
                  title="Akses Tambah Tiket SPV (Batas Waktu 1 Hari)"
                >
                  <Sparkles className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                  <span>+ Kuota SPV</span>
                  {pendingQuotaRequests.filter(r => r.status === 'PENDING').length > 0 && (
                    <span className="w-2 h-2 rounded-full bg-rose-600 animate-pulse absolute -top-0.5 -right-0.5"></span>
                  )}
                </button>
              </div>
            </div>
          </div>
        </div>
      )}


      {/* 3. Sleek Tab Navigation */}
      <div className="flex items-center gap-1 border-b border-slate-200 bg-white px-3 pt-2 rounded-t-xl overflow-x-auto scrollbar-none">
        <button
          type="button"
          onClick={() => setActiveTab('qa_bucket')}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'qa_bucket'
            ? 'border-[#0F2744] text-[#0F2744]'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <Inbox className="w-3.5 h-3.5" />
          <span>Antrean Kerja QA</span>
          <span className={`px-2 py-0.5 rounded text-[10px] font-mono font-bold ${activeTab === 'qa_bucket'
            ? 'bg-blue-50 text-[#0F2744] border border-blue-200'
            : 'bg-slate-100 text-slate-600'
            }`}>
            {bucketData?.pagination?.total || 0}
          </span>
        </button>

        <button
          type="button"
          onClick={() => {
            setActiveTab('qa_roster');
            fetchQaRoster(rosterSelectedDate);
          }}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'qa_roster'
            ? 'border-emerald-600 text-emerald-800 bg-emerald-50/40'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <CalendarDays className="w-3.5 h-3.5 text-emerald-600" />
          <span>Jadwal & Kesiapan QA</span>
          <span className={`px-2 py-0.5 rounded text-[10px] font-mono font-bold ${(qaRosterData?.summary?.active_duty_qas_count ?? 8) === 8
            ? 'bg-emerald-100 text-emerald-800 border border-emerald-200'
            : 'bg-amber-100 text-amber-900 border border-amber-200'
            }`}>
            {qaRosterData?.summary?.active_duty_qas_count !== undefined ? `${qaRosterData.summary.active_duty_qas_count}/8 Duty` : '8/8 Duty'}
          </span>
        </button>

        <button
          type="button"
          onClick={() => setActiveTab('target_breakdown')}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'target_breakdown'
            ? 'border-[#0F2744] text-[#0F2744]'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <Target className="w-3.5 h-3.5" />
          <span>Target Site & CSO</span>
          <span className={`px-2 py-0.5 rounded text-[10px] font-mono font-bold ${activeTab === 'target_breakdown'
            ? 'bg-blue-50 text-[#0F2744] border border-blue-200'
            : 'bg-slate-100 text-slate-600'
            }`}>
            {Number(siteSummary?.total_site_quota ?? ((siteSummary?.total_evaluators || 0) * (siteSummary?.target_per_evaluator || ((csoSummary?.under_team_count ?? siteSummary?.under_team_cso_count ?? 145) * 2)))).toLocaleString('id-ID')}
          </span>
        </button>

        <button
          type="button"
          onClick={() => {
            setActiveTab('digilive_lock');
            fetchDigiliveLocks();
          }}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'digilive_lock'
            ? 'border-cyan-600 text-cyan-900 bg-cyan-50/40'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <Lock className="w-3.5 h-3.5 text-cyan-600" />
          <span>Penguncian CSO Digilive</span>
          {(digiliveLockSummary?.total_digilive || digiliveLockRows.length) > 0 && (
            <span className={`px-2 py-0.5 rounded text-[10px] font-mono font-bold ${activeTab === 'digilive_lock'
              ? 'bg-cyan-100 text-cyan-900 border border-cyan-300'
              : 'bg-slate-100 text-slate-600'
              }`}>
              {digiliveLockSummary?.total_digilive || digiliveLockRows.length} CSO
            </span>
          )}
        </button>

        <button
          type="button"
          onClick={() => {
            setActiveTab('sub_category_report');
            fetchSubCategoryOptions();
            fetchSubCategoryReport();
            fetchCsoClusters();
          }}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'sub_category_report'
            ? 'border-indigo-600 text-indigo-800 bg-indigo-50/40'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <BarChart2 className="w-3.5 h-3.5 text-indigo-600" />
          <span>Report Sub-Kategori & Kluster A–D</span>
          {(subCategoryReport?.summary?.unachieved_qa_count || 0) > 0 && (
            <span className="px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-amber-100 text-amber-900 border border-amber-200">
              {subCategoryReport.summary.unachieved_qa_count} QA Belum Achieve
            </span>
          )}
        </button>

        <button
          type="button"
          onClick={() => setActiveTab('reassign_logs')}
          className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'reassign_logs'
            ? 'border-[#0F2744] text-[#0F2744]'
            : 'border-transparent text-slate-500 hover:text-slate-800'
            }`}
        >
          <History className="w-3.5 h-3.5" />
          <span>Log Reassignment</span>
        </button>

        {isSupervisor && (
          <button
            type="button"
            onClick={() => {
              setActiveTab('audit_abandoned');
              fetchMonitoringData();
            }}
            className={`px-4 py-2.5 text-xs font-bold border-b-2 transition flex items-center gap-2 whitespace-nowrap cursor-pointer ${activeTab === 'audit_abandoned'
              ? 'border-rose-600 text-rose-700 bg-rose-50/40'
              : 'border-transparent text-slate-500 hover:text-slate-800'
              }`}
          >
            <AlertCircle className="w-3.5 h-3.5 text-rose-600" />
            <span>Audit & Tiket Abandoned (&gt; 7 Hari)</span>
            {(monitoringData?.summary?.total_abandoned_tickets || 0) > 0 && (
              <span className="px-1.5 py-0.5 rounded text-[10px] font-mono font-bold bg-rose-100 text-rose-800 border border-rose-200">
                {monitoringData.summary.total_abandoned_tickets}
              </span>
            )}
          </button>
        )}
      </div>

      {/* =================================================================== */}
      {/* TAB 1: QA WORK BUCKET */}
      {/* =================================================================== */}
      {activeTab === 'qa_bucket' && (
        <div className="space-y-3">

          {/* SUPERVISOR RAW TICKET BUFFER & EXTRA QUOTA BANNER */}
          {isSupervisor && (
            <div className="corp-card p-3.5 sm:p-4 rounded-2xl bg-white border border-slate-200/90 shadow-xs space-y-3">
              {/* Header: Title & Action */}
              <div className="flex items-center justify-between gap-2.5">
                <div className="flex items-center gap-2.5 min-w-0">
                  <div className="w-8 h-8 sm:w-9 sm:h-9 rounded-xl bg-blue-50 border border-blue-200 flex items-center justify-center text-[#0F2744] shrink-0 shadow-2xs">
                    <Database className="w-4 h-4 text-[#0F2744]" />
                  </div>
                  <div className="min-w-0">
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="px-2 py-0.5 rounded-md text-[10px] font-bold font-mono uppercase tracking-wider bg-blue-50 text-[#0F2744] border border-blue-200 flex items-center gap-1 shrink-0">
                        <span className="w-1.5 h-1.5 rounded-full bg-blue-600"></span>
                        STATUS POOL TIKET MENTAH
                      </span>
                      <span className="text-[11px] text-slate-500 font-medium hidden sm:inline">
                        Tersedia untuk Alokasi Cadangan & Distribusi Harian
                      </span>
                    </div>
                  </div>
                </div>
              </div>

              {/* Responsive 4-Card Metric Strip (2 cols on mobile, 4 cols on desktop) */}
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-0.5">
                <div className="p-2 sm:p-2.5 bg-slate-50/80 rounded-xl border border-slate-200/80">
                  <span className="text-[10px] uppercase font-semibold text-slate-500 block truncate">Total Tarikan Mentah</span>
                  <div className="flex items-baseline gap-1 mt-0.5">
                    <strong className="text-sm sm:text-base font-bold text-slate-900 font-mono">
                      {(bucketData?.stats?.raw_total_imported || 0).toLocaleString('id-ID')}
                    </strong>
                    <span className="text-[10px] text-slate-400">Tiket</span>
                  </div>
                </div>

                <div className="p-2 sm:p-2.5 bg-indigo-50/40 rounded-xl border border-indigo-100">
                  <span className="text-[10px] uppercase font-semibold text-indigo-800 block truncate">Kebutuhan Harian</span>
                  <div className="flex items-baseline gap-1 mt-0.5">
                    <strong className="text-sm sm:text-base font-bold text-indigo-950 font-mono">
                      {bucketData?.stats?.daily_needed_total || dailyTotalSite || 120}
                    </strong>
                    <span className="text-[10px] text-indigo-600">
                      {bucketData?.stats?.active_qa_count || qaEvaluatorOptions?.filter(o => o.value !== 'all').length || 8} QA × {bucketData?.stats?.single_daily_target || dailyTotalPerQa || 20}
                    </span>
                  </div>
                </div>

                <div className="p-2 sm:p-2.5 bg-slate-50/80 rounded-xl border border-slate-200/80">
                  <span className="text-[10px] uppercase font-semibold text-slate-500 block truncate">Sudah Dialokasikan</span>
                  <div className="flex items-baseline gap-1 mt-0.5">
                    <strong className="text-sm sm:text-base font-bold text-slate-800 font-mono">
                      {(bucketData?.stats?.raw_assigned_total || bucketData?.stats?.total_bucket || 0).toLocaleString('id-ID')}
                    </strong>
                    <span className="text-[10px] text-slate-400">Tiket</span>
                  </div>
                </div>

                <div className="p-2 sm:p-2.5 bg-emerald-50/90 rounded-xl border border-emerald-200 shadow-2xs">
                  <span className="text-[10px] uppercase font-bold text-emerald-800 block truncate">Sisa Cadangan Pool</span>
                  <div className="flex items-baseline gap-1 mt-0.5">
                    <strong className="text-sm sm:text-base font-black text-emerald-900 font-mono">
                      {(bucketData?.stats?.raw_buffer_remaining || 0).toLocaleString('id-ID')}
                    </strong>
                    <span className="text-[10px] text-emerald-700 font-semibold">Tersedia</span>
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Compact Enterprise KPI Strip */}
          <div className="bg-white border border-slate-200 rounded-xl p-3 shadow-xs">
            <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 divide-y sm:divide-y-0 sm:divide-x divide-slate-100 text-center">
              <div className="px-2 py-1">
                <span className="text-[10px] font-medium text-slate-400 uppercase tracking-wider block">Target Bulanan</span>
                <span className="text-base font-bold text-slate-900 font-mono">
                  {selectedBucketQa === 'all'
                    ? (bucketData?.stats?.target_quota || 0).toLocaleString('id-ID')
                    : Math.max(300, Number(bucketData?.stats?.single_monthly_target || bucketData?.stats?.target_quota || 300)).toLocaleString('id-ID')}
                </span>
                <span className="text-[10px] text-slate-400 block">
                  {selectedBucketQa === 'all'
                    ? `Total Site (${(monitoringData?.evaluators?.length || qaRosterData?.evaluators?.length || 0)} QA)`
                    : 'Sesi / QA (Min. 300)'}
                </span>
              </div>
              <div className="px-2 py-1 bg-indigo-50/30">
                <span className="text-[10px] font-semibold text-indigo-800 uppercase tracking-wider block">Kuota Harian</span>
                <span className="text-base font-bold text-indigo-950 font-mono">
                  {selectedBucketQa === 'all'
                    ? (bucketData?.stats?.daily_target || 0).toLocaleString('id-ID')
                    : (bucketData?.stats?.single_daily_target || dailyTotalPerQa || 20)}
                </span>
                <span className="text-[10px] text-indigo-600 block">
                  {selectedBucketQa === 'all'
                    ? `Total Site (${(monitoringData?.evaluators?.length || qaRosterData?.evaluators?.length || 0)} QA)`
                    : `Masuk: ${bucketData?.stats?.today_assigned || 0} Tiket`}
                </span>
              </div>
              <div className="px-2 py-1 bg-emerald-50/30">
                <span className="text-[10px] font-semibold text-emerald-800 uppercase tracking-wider block">Selesai Hari Ini</span>
                <span className="text-base font-bold text-emerald-800 font-mono">{bucketData?.stats?.today_completed || 0}</span>
                <span className="text-[10px] text-emerald-600 font-semibold block">{bucketData?.stats?.today_achievement_pct || 0}% Target</span>
              </div>
              <div className={`px-2 py-1 ${(bucketData?.stats?.backlog_count || 0) > 0 ? 'bg-amber-50/60' : ''}`}>
                <span className={`text-[10px] uppercase tracking-wider block ${(bucketData?.stats?.backlog_count || 0) > 0 ? 'text-amber-900 font-bold' : 'text-slate-500'}`}>
                  Tiket Menumpuk
                </span>
                <span className={`text-base font-bold font-mono ${(bucketData?.stats?.backlog_count || 0) > 0 ? 'text-amber-950' : 'text-slate-700'}`}>
                  {bucketData?.stats?.backlog_count || 0}
                </span>
                <span className={`text-[10px] block ${(bucketData?.stats?.backlog_count || 0) > 0 ? 'text-amber-800 font-medium' : 'text-slate-400'}`}>
                  {(bucketData?.stats?.backlog_count || 0) > 0 ? '⚠️ Sisa Kemarin' : '✓ 0 Backlog'}
                </span>
              </div>
              <div className="px-2 py-1">
                <span className="text-[10px] font-medium text-teal-700 uppercase tracking-wider block">Sudah Dicek (Total)</span>
                <span className="text-base font-bold text-teal-700 font-mono">{bucketData?.stats?.completed || 0}</span>
                <span className="text-[10px] text-teal-700 font-semibold block">{bucketData?.stats?.achievement_pct || 0}%</span>
              </div>
              <div className="px-2 py-1">
                <span className="text-[10px] font-medium text-amber-700 uppercase tracking-wider block">On Cek / Dinilai</span>
                <span className="text-base font-bold text-amber-700 font-mono">{bucketData?.stats?.in_progress || 0}</span>
                <span className="text-[10px] text-slate-400 block">Sedang Dinilai</span>
              </div>
              <div className="px-2 py-1">
                <span className="text-[10px] font-medium text-slate-400 uppercase tracking-wider block">Sisa Antrean</span>
                <span className="text-base font-bold text-slate-800 font-mono">{bucketData?.stats?.unchecked_count || 0}</span>
                <span className="text-[10px] text-slate-400 block">Belum Selesai</span>
              </div>
              <div className="px-2 py-1">
                <span className="text-[10px] font-medium text-rose-600 uppercase tracking-wider block">Abandoned / Skip</span>
                <span className="text-base font-bold text-rose-600 font-mono">{bucketData?.stats?.skipped || 0}</span>
                <span className="text-[10px] text-slate-400 block">Riwayat 1 Bulan</span>
              </div>
            </div>
          </div>

          {/* Ringkasan Kategori & Sub-Kategori Terdistribusi Terakhir */}
          {lastDistSummary && (
            <div className="bg-indigo-50/70 border border-indigo-200 rounded-xl p-3 space-y-2">
              <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-2 text-xs font-bold text-indigo-950">
                  <Tag className="w-3.5 h-3.5 text-indigo-600 shrink-0" />
                  <span>
                    Verifikasi Distribusi ({lastDistSummary.target_date}) — {lastDistSummary.total_inserted} Tiket Baru
                  </span>
                </div>
                <button
                  type="button"
                  onClick={() => setLastDistSummary(null)}
                  className="p-1 rounded-lg text-indigo-400 hover:text-indigo-700 hover:bg-indigo-100 cursor-pointer"
                  title="Tutup ringkasan"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                {['INFORMASI', 'KELUHAN', 'GANGGUAN', 'PERMOHONAN'].map((catKey) => {
                  const chosen = lastDistSummary.selected_sub_categories?.[catKey] || [];
                  const distMap = lastDistSummary.allocated_sub_categories?.[catKey] || {};
                  const distEntries = Object.entries(distMap);
                  const totalInCat = distEntries.reduce((s, [, c]) => s + Number(c || 0), 0);
                  return (
                    <div key={catKey} className="bg-white rounded-lg border border-indigo-100 p-2 text-[10.5px] space-y-1">
                      <div className="flex items-center justify-between font-bold text-slate-800">
                        <span>{catKey}</span>
                        <span className="font-mono text-indigo-700">{totalInCat} tiket</span>
                      </div>
                      {chosen.length > 0 && (
                        <div className="text-[9.5px] text-indigo-700 truncate" title={chosen.join(', ')}>
                          Ceklis: {chosen.join(', ')}
                        </div>
                      )}
                      {distEntries.length > 0 ? (
                        <div className="flex flex-wrap gap-1 pt-0.5">
                          {distEntries.slice(0, 4).map(([sub, cnt]) => (
                            <span key={sub} className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-semibold text-[9px]">
                              {sub}: {cnt}
                            </span>
                          ))}
                          {distEntries.length > 4 && (
                            <span className="text-[9px] text-slate-400 font-semibold">+{distEntries.length - 4} lagi</span>
                          )}
                        </div>
                      ) : (
                        <span className="text-[9.5px] text-slate-400 block">0 terdistribusi baru</span>
                      )}
                    </div>
                  );
                })}
              </div>
            </div>
          )}

          {/* Ticket Listing & Integrated Filters */}
          <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
            {/* Filter Toolbar */}
            <div className="p-3 border-b border-slate-200 bg-slate-50/70 flex flex-col md:flex-row md:items-center justify-between gap-2.5">
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2 flex-1">
                <div className="relative">
                  <Search className="w-3.5 h-3.5 absolute left-3 top-2.5 text-slate-400" />
                  <input
                    type="text"
                    placeholder="Cari ID / CSO / NIK..."
                    value={bucketSearch}
                    onChange={(e) => setBucketSearch(e.target.value)}
                    onKeyDown={(e) => e.key === 'Enter' && fetchBucketTickets(1)}
                    className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:ring-1 focus:ring-slate-800 focus:outline-none"
                  />
                </div>

                <CustomSelect
                  value={selectedBucketQa}
                  onChange={(e) => setSelectedBucketQa(e.target.value)}
                  options={qaEvaluatorOptions}
                  icon={Users}
                />

                <CustomSelect
                  value={bucketStatusFilter}
                  onChange={(e) => setBucketStatusFilter(e.target.value)}
                  options={[
                    { value: 'all', label: 'Semua Status' },
                    { value: 'backlog', label: `⚠️ Tiket Menumpuk (${bucketData?.stats?.backlog_count || 0})` },
                    { value: 'today', label: `✨ Masuk Hari Ini (${bucketData?.stats?.today_assigned || 0})` },
                    { value: 'IN_PROGRESS', label: '⚡ ON CEK (Sedang Dinilai)' },
                    { value: 'PENDING', label: '⏳ PENDING (Ditunda)' },
                    { value: 'ABANDONED', label: '✕ ABANDONED (Sesi Terputus)' },
                    { value: 'COMPLETED', label: '✓ SUDAH DICEK (Selesai)' },
                    { value: 'ASSIGNED', label: 'BELUM DICEK (Antrean)' },
                    { value: 'SKIPPED', label: 'SKIPPED (Dilewati)' }
                  ]}
                  icon={Filter}
                />

                <CustomSelect
                  value={bucketCategoryFilter}
                  onChange={(e) => setBucketCategoryFilter(e.target.value)}
                  options={[
                    { value: 'all', label: 'Semua Kategori' },
                    { value: 'GANGGUAN', label: '🔴 Gangguan' },
                    { value: 'INFORMASI', label: '🟣 Informasi' },
                    { value: 'KELUHAN', label: '🟣 Keluhan' },
                    { value: 'PERMOHONAN', label: '🟢 Permohonan' }
                  ]}
                  icon={Tag}
                />

                <CustomSelect
                  value={bucketChannelFilter}
                  onChange={(e) => setBucketChannelFilter(e.target.value)}
                  options={CANONICAL_CHANNEL_OPTIONS}
                  icon={Sliders}
                />
              </div>

              {/* View Switcher & Progress */}
              <div className="flex items-center justify-between md:justify-end gap-3 shrink-0">
                {/* Mobile View Switcher */}
                <div className="flex sm:hidden items-center bg-slate-200 p-0.5 rounded-lg text-[10px] font-semibold">
                  <button
                    type="button"
                    onClick={() => setMobileViewMode('cards')}
                    className={`px-2 py-1 rounded transition ${mobileViewMode === 'cards' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600'}`}
                  >
                    Card
                  </button>
                  <button
                    type="button"
                    onClick={() => setMobileViewMode('table')}
                    className={`px-2 py-1 rounded transition ${mobileViewMode === 'table' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600'}`}
                  >
                    Tabel
                  </button>
                </div>

                <div className="flex items-center gap-2">
                  <span className="text-xs font-semibold text-slate-600">
                    Selesai: <strong className="text-emerald-700 font-mono">{bucketData?.stats?.achievement_pct || 0}%</strong>
                  </span>
                  <div className="w-16 sm:w-24 bg-slate-200 h-1.5 rounded-full overflow-hidden">
                    <div
                      className="h-full bg-emerald-600 rounded-full transition-all duration-300"
                      style={{ width: `${Math.min(bucketData?.stats?.achievement_pct || 0, 100)}%` }}
                    ></div>
                  </div>
                  <button
                    type="button"
                    onClick={handleExportQABucketExcel}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 font-bold text-xs flex items-center gap-1.5 shadow-2xs transition cursor-pointer shrink-0"
                    title="Ekspor seluruh antrean sampling ke Excel"
                  >
                    <Download className="w-3.5 h-3.5 text-slate-600" />
                    <span className="hidden sm:inline">Ekspor Excel</span>
                  </button>
                </div>
              </div>
            </div>

            {/* Floating Bulk Action Bar for Supervisor */}
            {selectedTicketIds.length > 0 && isSupervisor && (
              <div className="fixed bottom-6 left-1/2 -translate-x-1/2 z-40 bg-slate-900 text-white px-4 py-2.5 rounded-2xl shadow-2xl border border-slate-700 flex items-center gap-3 animate-in fade-in slide-in-from-bottom-4 max-w-[92vw]">
                <div className="flex items-center gap-2">
                  <span className="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                  <span className="text-xs font-bold whitespace-nowrap">{selectedTicketIds.length} Tiket Terpilih</span>
                </div>
                <div className="h-4 w-px bg-slate-700"></div>
                <button
                  type="button"
                  onClick={() => setSelectedTicketIds([])}
                  className="text-xs text-slate-400 hover:text-white px-2 py-1 rounded-lg cursor-pointer whitespace-nowrap"
                >
                  Batal
                </button>
                <button
                  type="button"
                  onClick={handleBulkDeleteSelected}
                  disabled={submittingAction}
                  className="px-3 py-1.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs flex items-center gap-1.5 shadow-md cursor-pointer transition disabled:opacity-50 whitespace-nowrap"
                >
                  {submittingAction ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Trash2 className="w-3.5 h-3.5" />}
                  <span>Tarik {selectedTicketIds.length} Tiket</span>
                </button>
              </div>
            )}

            {/* Mobile Cards View */}
            <div className={`p-3 space-y-2 sm:hidden ${mobileViewMode === 'table' ? 'hidden' : 'block'}`}>
              {loadingBucket && (!bucketData?.data || bucketData.data.length === 0) ? (
                <div className="py-8 text-center text-slate-500 space-y-1.5">
                  <RefreshCw className="w-4 h-4 text-blue-600 animate-spin mx-auto" />
                  <p className="text-xs">Memuat antrean...</p>
                </div>
              ) : bucketData?.data?.length === 0 ? (
                <div className="py-8 text-center text-slate-400 space-y-1">
                  <Inbox className="w-6 h-6 text-slate-300 mx-auto" />
                  <p className="font-semibold text-xs text-slate-600">Tidak ada tiket di antrean</p>
                  <p className="text-[11px] text-slate-400">Setor berkas Excel atau jalankan auto-distribusi.</p>
                </div>
              ) : (
                bucketData?.data?.map((item) => {
                  const isCompleted = item.status === 'COMPLETED' || item.is_checked;
                  const isInProgress = item.status === 'IN_PROGRESS' || item.status === 'ON_CEK';
                  const isPending = item.status === 'PENDING';
                  const isAbandoned = item.status === 'ABANDONED';
                  const isSkipped = item.status === 'SKIPPED';
                  const isAssigned = item.status === 'ASSIGNED' || !item.status;
                  const channelStyle = getChannelBadge(item.channel);
                  const ChannelIcon = channelStyle.icon;
                  const fullTicketId = item.ticket_id || '';
                  const isSelected = selectedTicketIds.includes(item.id);

                  return (
                    <div key={item.id} className={`p-3 bg-white border rounded-xl shadow-2xs space-y-2 transition ${isSelected ? 'border-blue-400 bg-blue-50/20 ring-1 ring-blue-400/30' : 'border-slate-200'}`}>
                      <div className="flex items-center justify-between gap-2 flex-wrap">
                        <div className="flex items-center gap-1.5 flex-wrap">
                          {isSupervisor && (
                            <input
                              type="checkbox"
                              checked={isSelected}
                              onChange={() => toggleSelectTicket(item.id)}
                              className="w-3.5 h-3.5 rounded border-slate-300 text-slate-900 focus:ring-slate-900 cursor-pointer mr-0.5"
                            />
                          )}
                          {(() => {
                            const meta = getTicketSourceMetadata(item);
                            const isIchat = meta.source === 'ICHAT' || meta.bakuType === 'ICHAT';
                            const isIcrm = !isIchat;

                            return (
                              <div className="flex flex-col gap-1 w-full">
                                <div className="flex items-center gap-1.5 flex-wrap">
                                  <div className="inline-flex items-center bg-slate-100 rounded-md border border-slate-200 shadow-2xs overflow-hidden">
                                    <span className="font-mono font-bold text-slate-900 px-1.5 py-0.5 text-xs">
                                      #{meta.bakuId || fullTicketId}
                                    </span>
                                    <button
                                      type="button"
                                      onClick={() => copyToClipboard(meta.bakuId || fullTicketId, item.id)}
                                      className="px-1.5 py-0.5 bg-slate-200/70 hover:bg-slate-300 text-slate-500 hover:text-slate-800 transition cursor-pointer border-l border-slate-200"
                                      title="Salin ID Tiket"
                                    >
                                      {copiedId === item.id ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                                    </button>
                                  </div>

                                  {isIchat && (
                                    <span className="font-mono font-bold text-emerald-800 bg-emerald-50 border border-emerald-300 px-1.5 py-0.5 rounded text-[10px] inline-flex items-center gap-1 shadow-2xs" title={`Kanal Baku: iChat${meta.ichatSubService ? ` (${meta.ichatSubService})` : ''}`}>
                                      <Sparkles className="w-2.5 h-2.5 text-emerald-600" />
                                      <span>#iChat{meta.ichatSubService ? ` • ${meta.ichatSubService}` : ''}</span>
                                    </span>
                                  )}
                                  {isIcrm && (
                                    <span className="font-mono font-bold text-blue-800 bg-blue-50 border border-blue-300 px-1.5 py-0.5 rounded text-[10px] inline-flex items-center gap-1 shadow-2xs" title="Kanal Baku: iCRM (Non-Digilive)">
                                      <FileText className="w-2.5 h-2.5 text-blue-600" />
                                      <span>#iCRM</span>
                                    </span>
                                  )}

                                  {meta.icrmId && meta.icrmId !== (meta.bakuId || fullTicketId) && (
                                    <span className="font-mono text-[9.5px] font-bold text-blue-800 bg-blue-50 border border-blue-200 px-1.5 py-0.5 rounded shadow-2xs" title={`Referensi Tiket iCRM: ${meta.icrmId}`}>
                                      Ref: #{meta.icrmId}
                                    </span>
                                  )}
                                </div>

                                <div className="flex items-center gap-1.5 flex-wrap">
                                  {meta.isPelanggan ? (
                                    <span className="px-1.5 py-0.5 rounded text-[9.5px] font-semibold bg-sky-50 text-sky-800 border border-sky-200 inline-flex items-center gap-1" title={`Pelanggan (IDPEL: ${meta.idpel || '-'})`}>
                                      <span>👤 Pelanggan{meta.idpel ? ` (${meta.idpel})` : ''}</span>
                                    </span>
                                  ) : (
                                    <span className="px-1.5 py-0.5 rounded text-[9.5px] font-semibold bg-slate-100 text-slate-600 border border-slate-200 inline-flex items-center gap-1" title="Non-Pelanggan">
                                      <span>👥 Non-Pelanggan</span>
                                    </span>
                                  )}

                                  {item.is_today && (
                                    <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-sky-50 text-sky-700 border border-sky-200 inline-flex items-center gap-0.5">
                                      <Sparkles className="w-2.5 h-2.5 text-sky-600" />
                                      Hari Ini
                                    </span>
                                  )}

                                  {item.is_backlog && !isCompleted && (
                                    <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5 animate-pulse">
                                      <Layers className="w-2.5 h-2.5 text-amber-700" />
                                      Menumpuk ({item.backlog_days ? `${item.backlog_days}h` : item.assigned_date_formatted})
                                    </span>
                                  )}

                                  {item.is_extra_quota && (
                                    <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5">
                                      <Sparkles className="w-2.5 h-2.5 text-amber-600" />
                                      Extra SPV
                                    </span>
                                  )}
                                </div>
                              </div>
                            );
                          })()}
                          {item.is_backlog && !isCompleted && (
                            <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5 animate-pulse">
                              <Layers className="w-2.5 h-2.5 text-amber-700" />
                              Menumpuk ({item.backlog_days ? `${item.backlog_days}h` : item.assigned_date_formatted})
                            </span>
                          )}
                          {item.is_today && (
                            <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-sky-50 text-sky-700 border border-sky-200 inline-flex items-center gap-0.5">
                              <Sparkles className="w-2.5 h-2.5 text-sky-600" />
                              Hari Ini
                            </span>
                          )}
                          {item.is_extra_quota && (
                            <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5">
                              <Sparkles className="w-2.5 h-2.5 text-amber-600" />
                              Extra SPV (1 Hari)
                            </span>
                          )}
                        </div>
                        <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-bold border ${isCompleted
                          ? 'bg-emerald-50 text-emerald-800 border-emerald-300'
                          : isInProgress
                            ? 'bg-blue-50 text-blue-800 border-blue-300 animate-pulse'
                            : isPending
                              ? 'bg-amber-50 text-amber-800 border-amber-300'
                              : isAbandoned
                                ? 'bg-rose-50 text-rose-800 border-rose-300'
                                : isSkipped
                                  ? 'bg-slate-100 text-slate-700 border-slate-300'
                                  : 'bg-slate-100 text-slate-600 border-slate-200'
                          }`}>
                          {isCompleted ? 'Sudah Dicek' : isInProgress ? 'On Cek' : isPending ? 'Pending' : isAbandoned ? 'Abandoned' : isSkipped ? 'Dilewati' : 'Belum Dicek'}
                        </span>
                      </div>

                      <div className="flex items-start justify-between gap-2 text-xs">
                        <div>
                          <strong className="text-slate-900 block font-semibold">{item.agent_name}</strong>
                          <span className="text-[10px] text-slate-500 font-mono">NIK: {item.agent_nik || '-'}</span>
                        </div>
                        <div className="text-right space-y-0.5">
                          <span className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold border ${channelStyle.bg}`}>
                            <ChannelIcon className="w-2.5 h-2.5" />
                            <span>{item.channel || 'Inbound'}</span>
                          </span>
                          <div className="text-[9.5px] font-semibold text-indigo-700 truncate max-w-[160px]" title={`${item.category_name || '-'} • ${item.sub_category_name || '-'}`}>
                            {item.category_name || '-'}{item.sub_category_name && item.sub_category_name !== '-' ? ` • ${item.sub_category_name}` : ''}
                          </div>
                          <div className="text-[10px] text-slate-500">QA: <strong>{item.evaluator_name}</strong></div>
                        </div>
                      </div>

                      {/* Result Details */}
                      {isCompleted && (
                        <div className="flex items-center gap-2 pt-1 border-t border-slate-100 text-xs">
                          <span className="text-emerald-700 font-bold font-mono">CA: {item.score_ca}%</span>
                          <span className="text-slate-400">•</span>
                          <span className="text-blue-700 font-semibold font-mono">FCR: {item.fcr}</span>
                        </div>
                      )}

                      {/* Actions */}
                      <div className="flex items-center justify-end gap-1.5 pt-2 border-t border-slate-100">
                        {isTL ? (
                          <span className="text-[10px] font-semibold text-slate-400">Read-Only</span>
                        ) : (
                          <>
                            {(isAssigned || isInProgress) && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => handleOpenCompleteModal(item)}
                                  className="px-2.5 py-1 rounded-md bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-[11px] flex items-center gap-1 cursor-pointer"
                                >
                                  <Check className="w-3 h-3" />
                                  <span>Nilai</span>
                                </button>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setSkipReason('Recording Kosong / Silent Call');
                                    setCustomSkipReason('');
                                    setActionModal({ type: 'skip', ticket: item });
                                  }}
                                  className="px-2 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-[11px] cursor-pointer"
                                >
                                  Skip
                                </button>
                              </>
                            )}
                            {isCompleted && (
                              <button
                                type="button"
                                onClick={() => handleOpenCompleteModal(item)}
                                className="px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-[11px] flex items-center gap-1 cursor-pointer border border-slate-200"
                              >
                                <Edit3 className="w-3 h-3" />
                                <span>Edit</span>
                              </button>
                            )}
                            {isSupervisor && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setReassignForm({ to_evaluator: '', reason: '', reassigned_by: user?.name || 'Supervisor QA' });
                                    setActionModal({ type: 'reassign', ticket: item });
                                  }}
                                  className="p-1.5 rounded-md text-slate-400 hover:text-purple-700 hover:bg-purple-50 cursor-pointer"
                                  title="Pindahkan Tiket"
                                >
                                  <ArrowRightLeft className="w-3.5 h-3.5" />
                                </button>
                                <button
                                  type="button"
                                  onClick={() => handleDeleteSingleTicket(item)}
                                  disabled={deletingTicketId === item.id}
                                  className="p-1.5 rounded-md text-slate-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer"
                                  title="Tarik / Hapus Tiket Ini Dari Antrean"
                                >
                                  {deletingTicketId === item.id ? <RefreshCw className="w-3.5 h-3.5 animate-spin text-rose-600" /> : <Trash2 className="w-3.5 h-3.5" />}
                                </button>
                              </>
                            )}
                          </>
                        )}
                      </div>
                    </div>
                  );
                })
              )}
            </div>

            {/* Desktop Table View */}
            <div className={`overflow-x-auto ${mobileViewMode === 'cards' ? 'hidden sm:block' : 'block'}`}>
              <table className="w-full text-left text-xs border-collapse min-w-[800px]">
                <thead>
                  <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 uppercase tracking-wider font-bold text-[10px] sticky top-0">
                    {isSupervisor && (
                      <th className="py-2.5 px-3 text-center w-8">
                        <input
                          type="checkbox"
                          checked={bucketData?.data?.length > 0 && selectedTicketIds.length === bucketData?.data?.length}
                          onChange={(e) => toggleSelectAll(e.target.checked)}
                          className="w-3.5 h-3.5 rounded border-slate-300 text-slate-900 focus:ring-slate-900 cursor-pointer"
                        />
                      </th>
                    )}
                    <th className="py-2.5 px-3.5">ID Tiket</th>
                    <th className="py-2.5 px-3.5">Nama CSO & NIK</th>
                    <th className="py-2.5 px-3.5">Saluran</th>
                    <th className="py-2.5 px-3.5">Tipe</th>
                    <th className="py-2.5 px-3.5">QA Evaluator</th>
                    <th className="py-2.5 px-3.5 text-center">Status</th>
                    <th className="py-2.5 px-3.5 text-center">Hasil Observasi</th>
                    <th className="py-2.5 px-3.5 text-right">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {loadingBucket && (!bucketData?.data || bucketData.data.length === 0) ? (
                    <tr>
                      <td colSpan={isSupervisor ? 9 : 8} className="py-10 text-center text-slate-500">
                        <RefreshCw className="w-4 h-4 text-blue-600 animate-spin mx-auto mb-1" />
                        <span className="font-semibold text-xs">Memuat antrean sampling...</span>
                      </td>
                    </tr>
                  ) : bucketData?.data?.length === 0 ? (
                    <tr>
                      <td colSpan={isSupervisor ? 9 : 8} className="py-10 text-center text-slate-400">
                        <Inbox className="w-6 h-6 text-slate-300 mx-auto mb-1" />
                        <span className="text-xs">Tidak ada tiket dalam antrean</span>
                      </td>
                    </tr>
                  ) : (
                    bucketData?.data?.map((item) => {
                      const isCompleted = item.status === 'COMPLETED' || item.is_checked;
                      const isInProgress = item.status === 'IN_PROGRESS' || item.status === 'ON_CEK';
                      const isPending = item.status === 'PENDING';
                      const isAbandoned = item.status === 'ABANDONED';
                      const isSkipped = item.status === 'SKIPPED';
                      const isAssigned = item.status === 'ASSIGNED' || !item.status;
                      const channelStyle = getChannelBadge(item.channel);
                      const ChannelIcon = channelStyle.icon;
                      const fullTicketId = item.ticket_id || '';
                      const isSelected = selectedTicketIds.includes(item.id);

                      return (
                        <tr key={item.id} className={`hover:bg-slate-50/80 transition-colors ${isSelected ? 'bg-blue-50/40' : ''}`}>
                          {isSupervisor && (
                            <td className="py-2.5 px-3 text-center" onClick={(e) => e.stopPropagation()}>
                              <input
                                type="checkbox"
                                checked={isSelected}
                                onChange={() => toggleSelectTicket(item.id)}
                                className="w-3.5 h-3.5 rounded border-slate-300 text-slate-900 focus:ring-slate-900 cursor-pointer"
                              />
                            </td>
                          )}

                          <td className="py-2.5 px-3.5">
                            {(() => {
                              const meta = getTicketSourceMetadata(item);
                              const isIchat = meta.source === 'ICHAT' || meta.bakuType === 'ICHAT';
                              const isIcrm = !isIchat;

                              return (
                                <div className="flex flex-col gap-1.5 min-w-[190px]">
                                  {/* Baris 1: ID Tiket Baku + Badge Baku (iChat / iCRM) + Ref iCRM */}
                                  <div className="flex items-center gap-1.5 flex-wrap">
                                    <div className="inline-flex items-center bg-slate-100/90 rounded-md border border-slate-200/90 shadow-2xs overflow-hidden">
                                      <span className="font-mono font-bold text-slate-900 px-2 py-0.5 text-xs">
                                        #{meta.bakuId || fullTicketId}
                                      </span>
                                      <button
                                        type="button"
                                        onClick={() => copyToClipboard(meta.bakuId || fullTicketId, item.id)}
                                        className="px-1.5 py-0.5 bg-slate-200/70 hover:bg-slate-300 text-slate-500 hover:text-slate-800 transition cursor-pointer border-l border-slate-200"
                                        title="Salin ID Tiket"
                                      >
                                        {copiedId === item.id ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                                      </button>
                                    </div>

                                    {/* Badge Saluran Baku: Hijau Muda (iChat), Biru (iCRM) */}
                                    {isIchat && (
                                      <span className="font-mono font-bold text-emerald-800 bg-emerald-50 border border-emerald-300 px-2 py-0.5 rounded text-[10px] inline-flex items-center gap-1 shadow-2xs" title={`Kanal Baku: iChat${meta.ichatSubService ? ` (${meta.ichatSubService})` : ''}`}>
                                        <Sparkles className="w-2.5 h-2.5 text-emerald-600" />
                                        <span>#iChat{meta.ichatSubService ? ` • ${meta.ichatSubService}` : ''}</span>
                                      </span>
                                    )}
                                    {isIcrm && (
                                      <span className="font-mono font-bold text-blue-800 bg-blue-50 border border-blue-300 px-2 py-0.5 rounded text-[10px] inline-flex items-center gap-1 shadow-2xs" title="Kanal Baku: iCRM (Non-Digilive)">
                                        <FileText className="w-2.5 h-2.5 text-blue-600" />
                                        <span>#iCRM</span>
                                      </span>
                                    )}

                                    {/* Ref iCRM (HANYA jika ada nomor referensi iCRM berbeda dari ID tiket) */}
                                    {meta.icrmId && meta.icrmId !== (meta.bakuId || fullTicketId) && (
                                      <span className="font-mono text-[9.5px] font-bold text-blue-800 bg-blue-50 border border-blue-200 px-1.5 py-0.5 rounded shadow-2xs" title={`Referensi Tiket iCRM: ${meta.icrmId}`}>
                                        Ref: #{meta.icrmId}
                                      </span>
                                    )}
                                  </div>

                                  {/* Baris 2: Data Pelanggan / IDPEL + Status Hari Ini / Backlog / Extra */}
                                  <div className="flex items-center gap-1.5 flex-wrap">
                                    {meta.isPelanggan ? (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-semibold bg-sky-50 text-sky-800 border border-sky-200 inline-flex items-center gap-1" title={`Pelanggan (IDPEL: ${meta.idpel || '-'})`}>
                                        <span>👤 Pelanggan{meta.idpel ? ` (${meta.idpel})` : ''}</span>
                                      </span>
                                    ) : (
                                      <span className="px-1.5 py-0.5 rounded text-[9.5px] font-semibold bg-slate-100 text-slate-600 border border-slate-200 inline-flex items-center gap-1" title="Non-Pelanggan">
                                        <span>👥 Non-Pelanggan</span>
                                      </span>
                                    )}

                                    {item.is_today && (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-bold bg-sky-50 text-sky-700 border border-sky-200 inline-flex items-center gap-0.5">
                                        <Sparkles className="w-2.5 h-2.5 text-sky-600" />
                                        Hari Ini
                                      </span>
                                    )}

                                    {item.is_backlog && !isCompleted && (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5">
                                        <Layers className="w-2.5 h-2.5 text-amber-700" />
                                        Menumpuk ({item.backlog_days ? `${item.backlog_days}h` : item.assigned_date_formatted})
                                      </span>
                                    )}

                                    {item.is_extra_quota && (
                                      <span className="px-1.5 py-0.5 rounded text-[9px] font-black bg-amber-100 text-amber-900 border border-amber-300 inline-flex items-center gap-0.5">
                                        <Sparkles className="w-2.5 h-2.5 text-amber-600" />
                                        Extra SPV
                                      </span>
                                    )}
                                  </div>
                                </div>
                              );
                            })()}
                          </td>

                          <td className="py-2.5 px-3.5">
                            <div className="font-semibold text-slate-900">{item.agent_name}</div>
                            <div className="text-[10px] text-slate-400 font-mono">NIK: {item.agent_nik || '-'}</div>
                          </td>

                          <td className="py-2.5 px-3.5">
                            <div className="space-y-1">
                              <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-semibold border ${channelStyle.bg}`}>
                                <ChannelIcon className="w-2.5 h-2.5" />
                                <span>{item.channel || 'Inbound'}</span>
                              </span>
                              <div className="text-[10px] font-semibold text-slate-600 flex items-center gap-1 flex-wrap">
                                <span className={`px-1.5 py-0.5 rounded text-[9px] font-bold ${item.category_name === 'GANGGUAN'
                                  ? 'bg-rose-50 text-rose-700 border border-rose-200'
                                  : item.category_name === 'KELUHAN'
                                    ? 'bg-purple-50 text-purple-700 border border-purple-200'
                                    : item.category_name === 'PERMOHONAN'
                                      ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                      : 'bg-indigo-50 text-indigo-700 border border-indigo-200'
                                  }`}>
                                  {item.category_name || 'INFORMASI'}
                                </span>
                                {item.sub_category_name && item.sub_category_name !== '-' && (
                                  <span className="text-[9.5px] text-slate-600 truncate max-w-[140px]" title={item.sub_category_name}>
                                    {item.sub_category_name}
                                  </span>
                                )}
                              </div>
                            </div>
                          </td>

                          <td className="py-2.5 px-3.5">
                            <span className={`px-2 py-0.5 rounded text-[10px] font-semibold ${item.sample_type === 'MANDATORY'
                              ? 'bg-slate-100 text-slate-700'
                              : 'bg-purple-50 text-purple-700'
                              }`}>
                              {item.sample_type || 'MANDATORY'}
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5 font-semibold text-slate-800">
                            {item.evaluator_name}
                          </td>

                          <td className="py-2.5 px-3.5 text-center">
                            <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border ${isCompleted
                              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                              : isInProgress
                                ? 'bg-blue-50 text-blue-700 border-blue-200 animate-pulse'
                                : isPending
                                  ? 'bg-amber-50 text-amber-700 border-amber-200'
                                  : isAbandoned
                                    ? 'bg-rose-50 text-rose-700 border-rose-200 font-bold'
                                    : isSkipped
                                      ? 'bg-slate-100 text-slate-600 border-slate-200'
                                      : 'bg-slate-100 text-slate-600 border-slate-200'
                              }`}>
                              {isCompleted ? 'Sudah Dicek' : isInProgress ? 'On Cek' : isPending ? 'Pending' : isAbandoned ? 'Abandoned' : isSkipped ? 'Dilewati' : 'Belum Dicek'}
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5 text-center">
                            {isCompleted ? (
                              <div className="flex items-center justify-center gap-1.5 font-mono text-[11px]">
                                <span className="font-bold text-emerald-700">CA: {item.score_ca}%</span>
                                <span className="text-slate-300">|</span>
                                <span className="text-slate-600">FCR: {item.fcr}</span>
                              </div>
                            ) : isSkipped ? (
                              <span className="text-[10px] text-slate-400 italic">
                                Skip: {item.skip_reason}
                              </span>
                            ) : (
                              <span className="text-[10px] text-slate-300">- Belum Dinilai -</span>
                            )}
                          </td>

                          <td className="py-2.5 px-3.5 text-right">
                            <div className="flex items-center justify-end gap-1">
                              {isTL ? (
                                <span className="text-[10px] font-medium text-slate-400">Read-Only</span>
                              ) : isSupervisor ? (
                                <div className="flex items-center gap-1">
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setReassignForm({ to_evaluator: '', reason: '', reassigned_by: user?.name || 'Supervisor QA' });
                                      setActionModal({ type: 'reassign', ticket: item });
                                    }}
                                    className="p-1.5 rounded-lg text-slate-500 hover:text-purple-700 hover:bg-purple-50 cursor-pointer transition border border-transparent hover:border-purple-200"
                                    title="Pindahkan Tiket ke QA Lain"
                                  >
                                    <ArrowRightLeft className="w-3.5 h-3.5" />
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => handleDeleteSingleTicket(item)}
                                    disabled={deletingTicketId === item.id}
                                    className="p-1.5 rounded-lg text-slate-500 hover:text-rose-600 hover:bg-rose-50 cursor-pointer transition border border-transparent hover:border-rose-200"
                                    title="Tarik / Hapus Tiket Ini Dari Antrean"
                                  >
                                    {deletingTicketId === item.id ? <RefreshCw className="w-3.5 h-3.5 animate-spin text-rose-600" /> : <Trash2 className="w-3.5 h-3.5" />}
                                  </button>
                                </div>
                              ) : (
                                <>
                                  {(isAssigned || isInProgress) && (
                                    <>
                                      <button
                                        type="button"
                                        onClick={() => handleOpenCompleteModal(item)}
                                        className="px-2 py-1 rounded bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-[10px] flex items-center gap-1 cursor-pointer transition"
                                      >
                                        <Check className="w-3 h-3" />
                                        <span>Nilai</span>
                                      </button>
                                      <button
                                        type="button"
                                        onClick={() => {
                                          setSkipReason('Recording Kosong / Silent Call');
                                          setCustomSkipReason('');
                                          setActionModal({ type: 'skip', ticket: item });
                                        }}
                                        className="px-2 py-1 rounded bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-[10px] cursor-pointer transition"
                                      >
                                        Skip
                                      </button>
                                    </>
                                  )}

                                  {isCompleted && (
                                    <button
                                      type="button"
                                      onClick={() => handleOpenCompleteModal(item)}
                                      className="px-2 py-1 rounded bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-[10px] flex items-center gap-1 cursor-pointer border border-slate-200"
                                    >
                                      <Edit3 className="w-3 h-3 text-slate-500" />
                                      <span>Edit</span>
                                    </button>
                                  )}

                                  {isSkipped && (
                                    <button
                                      type="button"
                                      onClick={() => handleOpenCompleteModal(item)}
                                      className="px-2 py-1 rounded bg-amber-50 hover:bg-amber-100 text-amber-800 font-semibold text-[10px] cursor-pointer"
                                    >
                                      Nilai Ulang
                                    </button>
                                  )}
                                </>
                              )}
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>

            {/* Pagination */}
            {bucketData?.pagination?.last_page > 1 && (
              <div className="p-3 bg-slate-50 border-t border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                <span className="text-slate-500">
                  Halaman <strong>{bucketData.pagination.current_page}</strong> dari <strong>{bucketData.pagination.last_page}</strong> ({bucketData.pagination.total} Tiket)
                </span>
                <div className="flex items-center gap-1">
                  <button
                    type="button"
                    disabled={bucketPage <= 1}
                    onClick={() => fetchBucketTickets(bucketPage - 1)}
                    className="px-2.5 py-1 rounded border border-slate-300 bg-white font-semibold text-slate-700 disabled:opacity-40 cursor-pointer hover:bg-slate-50 text-xs"
                  >
                    Sebelumnya
                  </button>
                  <button
                    type="button"
                    disabled={bucketPage >= bucketData.pagination.last_page}
                    onClick={() => fetchBucketTickets(bucketPage + 1)}
                    className="px-2.5 py-1 rounded border border-slate-300 bg-white font-semibold text-slate-700 disabled:opacity-40 cursor-pointer hover:bg-slate-50 text-xs"
                  >
                    Selanjutnya
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}


      {/* =================================================================== */}
      {/* TAB 2: TARGET SITE & CSO */}
      {/* =================================================================== */}
      {activeTab === 'target_breakdown' && (
        <div className="space-y-3">
          {/* Macro Overview Strip */}
          {(() => {
            const effectiveUnderTeam = Number(csoSummary?.under_team_count ?? siteSummary?.under_team_cso_count ?? 145);
            const effectiveExternal = Number(csoSummary?.external_count ?? siteSummary?.external_bo_ob_count ?? 16);
            const effectiveTargetPerEval = Number(siteSummary?.target_per_evaluator || (effectiveUnderTeam * 2));
            const totalEvalCount = Number(siteSummary?.total_evaluators || 0);
            const totalQaCount = Number(siteSummary?.total_qa || 0);
            const totalSiteQuota = Number(siteSummary?.total_site_quota ?? (totalEvalCount * effectiveTargetPerEval));
            const totalQaQuota = Number(siteSummary?.total_qa_quota ?? (totalQaCount * effectiveTargetPerEval));

            return (
              <div className="bg-white border border-slate-200 rounded-xl p-4 shadow-xs">
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 border-b border-slate-100 pb-3 mb-3">
                  <div>
                    <div className="flex items-center gap-2">
                      <span className="text-xs font-bold text-slate-900 uppercase">
                        SITE {siteSummary?.site_name || 'SEMARANG (SMG)'}
                      </span>
                      <span className="text-xs text-slate-400">•</span>
                      <span className="text-xs text-slate-500">Periode: <strong>{selectedMonth}</strong></span>
                    </div>
                    <p className="text-xs text-slate-500 mt-0.5">
                      Target Mutu: CA {siteSummary?.target_ca || 85}% | FCR {siteSummary?.target_fcr || 100}% • Target Bulanan: {effectiveTargetPerEval} Sesi/Evaluator (T1 {effectiveUnderTeam} + T2 {effectiveUnderTeam})
                    </p>
                  </div>
                </div>

                {/* 6 Macro Numbers */}
                <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 divide-y sm:divide-y-0 sm:divide-x divide-slate-100 text-center">
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">Total Target Site</span>
                    <span className="text-base font-bold text-slate-900 font-mono">{totalSiteQuota.toLocaleString('id-ID')}</span>
                    <span className="text-[10px] text-slate-400 block">{totalEvalCount} Evaluator × {effectiveTargetPerEval}</span>
                  </div>
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">Target QA Utama</span>
                    <span className="text-base font-bold text-slate-900 font-mono">{totalQaQuota.toLocaleString('id-ID')}</span>
                    <span className="text-[10px] text-slate-400 block">{totalQaCount} QA × {effectiveTargetPerEval} Sesi</span>
                  </div>
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">CSO Aktif (2x/Bln)</span>
                    <span className="text-base font-bold text-slate-900 font-mono">{effectiveUnderTeam}</span>
                    <span className="text-[10px] text-emerald-700 font-semibold block">Merata 2x • Tanpa BO</span>
                  </div>
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">Target 1 (Tgl 1–15)</span>
                    <span className="text-base font-bold text-blue-700 font-mono">{effectiveUnderTeam} CSO</span>
                    <span className="text-[10px] text-slate-400 block">1x / CSO / QA (Max Tgl 15)</span>
                  </div>
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">Target 2 (Tgl 16–Akhir)</span>
                    <span className="text-base font-bold text-emerald-700 font-mono">{effectiveUnderTeam} CSO</span>
                    <span className="text-[10px] text-slate-400 block">1x / CSO / QA (Max Tgl 31)</span>
                  </div>
                  <div className="px-2 py-1">
                    <span className="text-[10px] text-slate-400 font-medium uppercase block">Kebijakan Pemerataan</span>
                    <span className="text-sm font-bold text-emerald-700 font-mono">Strict 0x Only</span>
                    <span className="text-[10px] text-indigo-600 font-semibold block">🔒 Melekat Anti-Reset</span>
                  </div>
                </div>
              </div>
            );
          })()}

          {/* Per-QA Progress Strip for Target 1 (Tgl 1-15) & Target 2 (Tgl 16-Akhir) */}
          {(csoSummary?.qa_progress || []).length > 0 && (
            <div className="bg-white border border-slate-200 rounded-xl p-3.5 shadow-xs space-y-2.5">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                  <span className="text-xs font-bold text-slate-900">
                    Progress Pemerataan Per QA (Klik nama QA untuk filter matriks Target 1 &amp; Target 2)
                  </span>
                  <p className="text-[11px] text-slate-500">
                    Setiap QA wajib memenuhi 1x sampling seluruh Under-Team ({csoSummary?.under_team_count || 147} CSO) pada <strong>Target 1 (Tgl 1–15)</strong> dan <strong>Target 2 (Tgl 16–Akhir Bulan)</strong>. Nama yang sudah terisi slotnya terkunci melekat &amp; otomatis di-skip oleh Auto Distribution.
                  </p>
                </div>
                {isSupervisor && (
                  <button
                    type="button"
                    disabled={unlockingSlots}
                    onClick={() => handleUnlockNonCompletedSlots(null)}
                    className="px-2.5 py-1.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-900 font-bold text-[11px] flex items-center gap-1.5 shrink-0 cursor-pointer disabled:opacity-50 transition"
                    title="Buka kunci slot non-COMPLETED yang tidak memiliki antrean aktif (COMPLETED & antrean aktif tetap terkunci)"
                  >
                    <RotateCcw className={`w-3.5 h-3.5 ${unlockingSlots ? 'animate-spin' : ''}`} />
                    <span>Buka Kunci Slot Non-COMPLETED</span>
                  </button>
                )}
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                {csoSummary.qa_progress.map((qp) => {
                  const isSelectedQa = csoQaFilter === qp.evaluator_name;
                  return (
                    <button
                      key={qp.evaluator_name}
                      type="button"
                      onClick={() => setCsoQaFilter(isSelectedQa ? 'all' : qp.evaluator_name)}
                      className={`text-left p-2.5 rounded-xl border transition cursor-pointer ${isSelectedQa
                        ? 'bg-indigo-50 border-indigo-500 ring-1 ring-indigo-500/30 shadow-2xs'
                        : 'bg-slate-50/70 border-slate-200 hover:bg-slate-100/70'
                        }`}
                    >
                      <div className="flex items-center justify-between gap-1 mb-1.5">
                        <span className="font-bold text-[11px] text-slate-900 truncate">{qp.evaluator_name}</span>
                        <span className="text-[9.5px] font-mono font-semibold text-slate-500 shrink-0">
                          {qp.under_team_total} CSO
                        </span>
                      </div>
                      <div className="grid grid-cols-2 gap-1.5 text-[10px]">
                        <div className="px-2 py-1 rounded-lg bg-white border border-blue-200/80">
                          <span className="text-[9px] text-slate-400 block">Target 1 (1–15)</span>
                          <strong className="font-mono text-blue-700">{qp.t1_slot_count}/{qp.under_team_total}</strong>
                          <span className="text-[9px] text-emerald-700 ml-1">({qp.t1_done_count} ✓)</span>
                        </div>
                        <div className="px-2 py-1 rounded-lg bg-white border border-emerald-200/80">
                          <span className="text-[9px] text-slate-400 block">Target 2 (16–Akhir)</span>
                          <strong className="font-mono text-emerald-700">{qp.t2_slot_count}/{qp.under_team_total}</strong>
                          <span className="text-[9px] text-emerald-700 ml-1">({qp.t2_done_count} ✓)</span>
                        </div>
                      </div>
                    </button>
                  );
                })}
              </div>
            </div>
          )}

          {/* CSO Matrix Table */}
          <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
            {/* Top Toolbar 1: Title, Scope Pills, Half Status, Evaluator Filter & Search */}
            <div className="p-3 border-b border-slate-200 bg-slate-50/70 space-y-2.5">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                <div className="flex items-center gap-2 flex-wrap">
                  <span className="font-bold text-xs text-slate-900">
                    Target CSO — Matriks Target 1 &amp; Target 2
                  </span>
                  <span className="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-200/80 text-slate-700">
                    {totalCsoCount} CSO
                  </span>
                  <span className="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-800 border border-blue-200">
                    {csoQaFilter === 'all' ? 'Target 0/7 per Periode (0/14 Bulan)' : 'Target 0/1 per QA / Periode'}
                  </span>
                  <div className="inline-flex rounded-lg bg-white border border-slate-300 p-0.5 text-[10.5px] font-bold">
                    {[
                      { id: 'under_team', label: `CSO Operasional 2x (${csoSummary?.under_team_count ?? totalCsoCount})` },
                      { id: 'all', label: `Semua (${csoSummary?.total_operational_count ?? totalCsoCount})` },
                    ].map(sc => (
                      <button
                        key={sc.id}
                        type="button"
                        onClick={() => setCsoScopeFilter(sc.id)}
                        className={`px-2 py-1 rounded-md cursor-pointer transition ${csoScopeFilter === sc.id
                          ? 'bg-[#0F2744] text-white shadow-2xs'
                          : 'text-slate-600 hover:text-slate-900'
                          }`}
                      >
                        {sc.label}
                      </button>
                    ))}
                  </div>
                </div>

                <div className="flex items-center gap-2 flex-wrap sm:flex-nowrap">
                  <div className="w-full sm:w-44">
                    <CustomSelect
                      value={csoQaFilter}
                      onChange={(e) => setCsoQaFilter(e.target.value)}
                      options={qaEvaluatorOptions}
                      icon={Users}
                    />
                  </div>
                  <div className="w-full sm:w-40">
                    <CustomSelect
                      value={csoChannelFilter}
                      onChange={(e) => setCsoChannelFilter(e.target.value)}
                      options={CANONICAL_CHANNEL_OPTIONS}
                      icon={Sliders}
                    />
                  </div>
                  <div className="w-full sm:w-44 relative">
                    <Search className="w-3.5 h-3.5 absolute left-3 top-2 text-slate-400" />
                    <input
                      type="text"
                      placeholder="Cari CSO / NIK..."
                      value={csoSearch}
                      onChange={(e) => setCsoSearch(e.target.value)}
                      className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:outline-none"
                    />
                  </div>
                  <button
                    type="button"
                    onClick={handleExportCsoMatrixExcel}
                    className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 font-bold text-xs flex items-center gap-1.5 shadow-2xs transition cursor-pointer shrink-0"
                    title="Ekspor Matriks Target 1 & Target 2 CSO ke Excel"
                  >
                    <Download className="w-3.5 h-3.5 text-slate-600" />
                    <span className="hidden sm:inline">Ekspor Excel</span>
                  </button>
                </div>
              </div>

              {/* Filter Status Target 1 / Target 2 */}
              <div className="flex items-center gap-1.5 flex-wrap text-[10.5px]">
                <span className="text-slate-500 font-semibold mr-1">Filter Slot Target:</span>
                {[
                  { id: 'all', label: 'Semua Status' },
                  { id: 't1_empty', label: 'Target 1 Kosong (0)' },
                  { id: 't1_full', label: 'Target 1 Penuh' },
                  { id: 't2_empty', label: 'Target 2 Kosong (0)' },
                  { id: 't2_full', label: 'Target 2 Penuh' },
                ].map(hf => (
                  <button
                    key={hf.id}
                    type="button"
                    onClick={() => setCsoHalfFilter(hf.id)}
                    className={`px-2.5 py-1 rounded-full border font-bold cursor-pointer transition ${csoHalfFilter === hf.id
                      ? 'bg-indigo-600 text-white border-indigo-700 shadow-2xs'
                      : 'bg-white text-slate-600 border-slate-300 hover:bg-slate-100'
                      }`}
                  >
                    {hf.label}
                  </button>
                ))}
              </div>
            </div>

            {/* Top Toolbar 2: Pagination Controls (Di Atas Tabel) */}
            {totalCsoCount > 0 && (
              <div className="px-3.5 py-2.5 bg-white border-b border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-2.5 text-xs">
                <div className="flex items-center gap-3">
                  <span className="text-slate-500 font-medium">
                    Menampilkan <strong className="text-slate-800">{csoStartIndex} - {csoEndIndex}</strong> dari <strong className="text-slate-800">{totalCsoCount}</strong> CSO
                  </span>
                  <div className="flex items-center gap-1.5">
                    <span className="text-slate-500 text-[11px] font-medium">Baris:</span>
                    <div className="relative inline-flex items-center">
                      <select
                        value={String(csoPerPage)}
                        onChange={(e) => {
                          const val = e.target.value === 'all' ? 'all' : Number(e.target.value);
                          setCsoPerPage(val);
                          setCsoPage(1);
                        }}
                        className="appearance-none bg-white border border-slate-300 hover:border-slate-400 rounded-lg pl-2.5 pr-7 py-1 text-xs font-semibold text-slate-800 focus:outline-none focus:ring-2 focus:ring-emerald-500/30 focus:border-emerald-500 cursor-pointer shadow-2xs transition"
                      >
                        <option value="15">15 / hal</option>
                        <option value="25">25 / hal</option>
                        <option value="50">50 / hal</option>
                        <option value="100">100 / hal</option>
                        <option value="200">200 / hal</option>
                        <option value="all">Semua</option>
                      </select>
                      <ChevronDown className="w-3.5 h-3.5 text-slate-500 absolute right-2 pointer-events-none" />
                    </div>
                  </div>
                </div>

                {totalCsoPages > 1 && (
                  <div className="flex items-center gap-1">
                    <button
                      type="button"
                      disabled={validCsoPage <= 1}
                      onClick={() => setCsoPage(1)}
                      className="p-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition shadow-2xs cursor-pointer"
                      title="Halaman Pertama"
                    >
                      <ChevronsLeft className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      disabled={validCsoPage <= 1}
                      onClick={() => setCsoPage(p => Math.max(1, p - 1))}
                      className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition flex items-center gap-1 shadow-2xs cursor-pointer"
                    >
                      <ChevronLeft className="w-3.5 h-3.5" />
                      <span className="hidden sm:inline">Sebelumnya</span>
                    </button>

                    <div className="flex items-center gap-1 px-0.5">
                      {Array.from({ length: Math.min(5, totalCsoPages) }, (_, i) => {
                        let pageNum;
                        if (totalCsoPages <= 5) {
                          pageNum = i + 1;
                        } else if (validCsoPage <= 3) {
                          pageNum = i + 1;
                        } else if (validCsoPage >= totalCsoPages - 2) {
                          pageNum = totalCsoPages - 4 + i;
                        } else {
                          pageNum = validCsoPage - 2 + i;
                        }
                        const isActive = validCsoPage === pageNum;
                        return (
                          <button
                            key={pageNum}
                            type="button"
                            onClick={() => setCsoPage(pageNum)}
                            className={`w-7 h-7 rounded-lg text-xs font-bold transition flex items-center justify-center cursor-pointer ${isActive
                              ? 'bg-emerald-600 text-white shadow-xs'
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
                      disabled={validCsoPage >= totalCsoPages}
                      onClick={() => setCsoPage(p => Math.min(totalCsoPages, p + 1))}
                      className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-bold text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition flex items-center gap-1 shadow-2xs cursor-pointer"
                    >
                      <span className="hidden sm:inline">Berikutnya</span>
                      <ChevronRight className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      disabled={validCsoPage >= totalCsoPages}
                      onClick={() => setCsoPage(totalCsoPages)}
                      className="p-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-100 disabled:opacity-35 disabled:pointer-events-none transition shadow-2xs cursor-pointer"
                      title="Halaman Terakhir"
                    >
                      <ChevronsRight className="w-3.5 h-3.5" />
                    </button>
                  </div>
                )}
              </div>
            )}

            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs border-collapse min-w-[1040px]">
                <thead>
                  <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 uppercase tracking-wider font-bold text-[10px]">
                    <th className="py-2.5 px-3.5">Nama CSO</th>
                    <th className="py-2.5 px-3.5">NIK</th>
                    <th className="py-2.5 px-3.5">Saluran &amp; Grup</th>
                    <th className="py-2.5 px-3 text-center bg-blue-50/60 text-blue-900">
                      Target 1<span className="block text-[9px] font-normal normal-case text-blue-700">Tgl 1–15</span>
                    </th>
                    <th className="py-2.5 px-3 text-center bg-cyan-50/70 text-cyan-900 min-w-[140px]">
                      S.1<span className="block text-[9px] font-normal normal-case text-cyan-700">Kunci SPV 1–15</span>
                    </th>
                    <th className="py-2.5 px-3 text-center bg-emerald-50/60 text-emerald-900">
                      Target 2<span className="block text-[9px] font-normal normal-case text-emerald-700">Tgl 16–Akhir</span>
                    </th>
                    <th className="py-2.5 px-3 text-center bg-teal-50/70 text-teal-900 min-w-[140px]">
                      S.2<span className="block text-[9px] font-normal normal-case text-teal-700">Kunci SPV 16–Akhir</span>
                    </th>
                    <th className="py-2.5 px-3.5 text-center">Total Selesai</th>
                    <th className="py-2.5 px-3.5 text-center">Rata-Rata CA</th>
                    <th className="py-2.5 px-3.5 text-center">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {loadingCso && (!csoMatrix || csoMatrix.length === 0) ? (
                    <tr>
                      <td colSpan="10" className="py-10 text-center text-slate-500">
                        <RefreshCw className="w-4 h-4 text-emerald-600 animate-spin mx-auto mb-1" />
                        <span className="text-xs">Memuat matriks CSO Target 1 &amp; Target 2...</span>
                      </td>
                    </tr>
                  ) : paginatedCsoMatrix.length === 0 ? (
                    <tr>
                      <td colSpan="10" className="py-8 text-center text-slate-400 text-xs">
                        Tidak ada data CSO yang cocok dengan filter.
                      </td>
                    </tr>
                  ) : (
                    paginatedCsoMatrix.map((cso, idx) => {
                      const t1Quota = cso.target_1_quota ?? (csoQaFilter === 'all' ? 7 : 1);
                      const t1Slot = cso.target_1_slot ?? 0;
                      const t1Actual = cso.target_1_actual ?? 0;
                      const t2Quota = cso.target_2_quota ?? (csoQaFilter === 'all' ? 7 : 1);
                      const t2Slot = cso.target_2_slot ?? 0;
                      const t2Actual = cso.target_2_actual ?? 0;
                      const targetSessions = cso.target_sessions ?? cso.target_sampling ?? (t1Quota + t2Quota);
                      const completedSessions = cso.completed_sessions ?? cso.actual_sampling ?? (t1Actual + t2Actual);
                      const avgCaText = (cso.avg_score_ca !== null && cso.avg_score_ca !== undefined)
                        ? `${cso.avg_score_ca}%`
                        : (cso.avg_ca !== null && cso.avg_ca !== undefined ? `${cso.avg_ca}%` : '-');
                      const statusText = cso.status || (completedSessions >= targetSessions ? 'COMPLETED' : 'BELUM (0)');
                      const isDigiliveCso = ['DIGILIVE', 'SOCMED'].includes(String(cso.channel || '').toUpperCase()) || String(cso.service_group || '').toUpperCase().includes('DIGILIVE');
                      const s1Val = cso.s1_locked_service || 'ALL';
                      const s2Val = cso.s2_locked_service || 'ALL';

                      return (
                        <tr key={cso.id || cso.nik || idx} className="hover:bg-slate-50/80 transition-colors">
                          <td className="py-2.5 px-3.5 font-semibold text-slate-900">
                            <div>{cso.agent_name}</div>
                          </td>
                          <td className="py-2.5 px-3.5 font-mono text-slate-500 text-[11px]">{cso.nik}</td>
                          <td className="py-2.5 px-3.5">
                            <div className="flex items-center gap-1 flex-wrap">
                              <span className="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-slate-100 text-slate-700">
                                {cso.channel}
                              </span>
                              {cso.service_group && (
                                <span className="px-1.5 py-0.5 rounded text-[9.5px] font-bold bg-blue-50 text-blue-700">
                                  {cso.service_group}
                                </span>
                              )}
                            </div>
                          </td>
                          <td className="py-2.5 px-3 text-center bg-blue-50/20">
                            <div className="flex flex-col items-center gap-0.5">
                              <span className={`px-2 py-0.5 rounded text-[10.5px] font-mono font-bold border ${t1Actual >= t1Quota
                                ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                : t1Slot >= t1Quota
                                  ? 'bg-blue-50 text-blue-800 border-blue-200'
                                  : t1Slot > 0
                                    ? 'bg-indigo-50 text-indigo-800 border-indigo-200'
                                    : 'bg-amber-50 text-amber-800 border-amber-200'
                                }`}>
                                {t1Slot}/{t1Quota} {cso.target_1_locked ? '🔒' : ''}
                              </span>
                              <span className="text-[9.5px] text-slate-500">
                                {t1Actual > 0 ? `${t1Actual} selesai` : (t1Slot > 0 ? 'Terisi (Melekat)' : '0 Belum')}
                              </span>
                            </div>
                          </td>
                          <td className="py-2.5 px-2.5 text-center bg-cyan-50/20">
                            {isDigiliveCso ? (
                              isSupervisor ? (
                                <select
                                  value={s1Val}
                                  disabled={savingDigiliveLockId === `${cso.agent_id}:s1_locked_service`}
                                  onChange={(e) => handleUpdateDigiliveLock(cso.agent_id, 's1_locked_service', e.target.value)}
                                  className={`w-full max-w-[140px] px-2 py-1 rounded-lg border text-[10.5px] font-bold cursor-pointer focus:outline-none focus:ring-1 focus:ring-cyan-500 ${s1Val !== 'ALL'
                                    ? 'bg-cyan-50 text-cyan-900 border-cyan-300'
                                    : 'bg-white text-slate-600 border-slate-300'
                                    }`}
                                >
                                  {ICHAT_LOCK_OPTIONS.map(opt => (
                                    <option key={opt.value} value={opt.value}>{opt.value === 'ALL' ? 'Semua iChat' : opt.value}</option>
                                  ))}
                                </select>
                              ) : (
                                <span className={`px-2 py-0.5 rounded-md text-[10px] font-bold border ${s1Val !== 'ALL' ? 'bg-cyan-50 text-cyan-900 border-cyan-300' : 'bg-slate-100 text-slate-600 border-slate-200'}`}>
                                  {s1Val === 'ALL' ? 'Semua iChat' : s1Val}
                                </span>
                              )
                            ) : (
                              <span className="text-[10px] text-slate-400 font-medium">{cso.channel || '-'}</span>
                            )}
                          </td>
                          <td className="py-2.5 px-3 text-center bg-emerald-50/20">
                            <div className="flex flex-col items-center gap-0.5">
                              <span className={`px-2 py-0.5 rounded text-[10.5px] font-mono font-bold border ${t2Actual >= t2Quota
                                ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                : t2Slot >= t2Quota
                                  ? 'bg-blue-50 text-blue-800 border-blue-200'
                                  : t2Slot > 0
                                    ? 'bg-indigo-50 text-indigo-800 border-indigo-200'
                                    : 'bg-slate-100 text-slate-600 border-slate-200'
                                }`}>
                                {t2Slot}/{t2Quota} {cso.target_2_locked ? '🔒' : ''}
                              </span>
                              <span className="text-[9.5px] text-slate-500">
                                {t2Actual > 0 ? `${t2Actual} selesai` : (t2Slot > 0 ? 'Terisi (Melekat)' : '0 Belum')}
                              </span>
                            </div>
                          </td>
                          <td className="py-2.5 px-2.5 text-center bg-teal-50/20">
                            {isDigiliveCso ? (
                              isSupervisor ? (
                                <select
                                  value={s2Val}
                                  disabled={savingDigiliveLockId === `${cso.agent_id}:s2_locked_service`}
                                  onChange={(e) => handleUpdateDigiliveLock(cso.agent_id, 's2_locked_service', e.target.value)}
                                  className={`w-full max-w-[140px] px-2 py-1 rounded-lg border text-[10.5px] font-bold cursor-pointer focus:outline-none focus:ring-1 focus:ring-teal-500 ${s2Val !== 'ALL'
                                    ? 'bg-teal-50 text-teal-900 border-teal-300'
                                    : 'bg-white text-slate-600 border-slate-300'
                                    }`}
                                >
                                  {ICHAT_LOCK_OPTIONS.map(opt => (
                                    <option key={opt.value} value={opt.value}>{opt.value === 'ALL' ? 'Semua iChat' : opt.value}</option>
                                  ))}
                                </select>
                              ) : (
                                <span className={`px-2 py-0.5 rounded-md text-[10px] font-bold border ${s2Val !== 'ALL' ? 'bg-teal-50 text-teal-900 border-teal-300' : 'bg-slate-100 text-slate-600 border-slate-200'}`}>
                                  {s2Val === 'ALL' ? 'Semua iChat' : s2Val}
                                </span>
                              )
                            ) : (
                              <span className="text-[10px] text-slate-400 font-medium">{cso.channel || '-'}</span>
                            )}
                          </td>
                          <td className="py-2.5 px-3.5 text-center font-mono font-semibold text-slate-800">
                            {completedSessions}/{targetSessions}
                          </td>
                          <td className="py-2.5 px-3.5 text-center font-mono font-semibold text-slate-800">
                            {avgCaText}
                          </td>
                          <td className="py-2.5 px-3.5 text-center">
                            <span className={`px-2 py-0.5 rounded text-[10px] font-semibold ${statusText === 'COMPLETED'
                              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                              : statusText === 'TERISI PENUH'
                                ? 'bg-blue-50 text-blue-700 border border-blue-200'
                                : 'bg-slate-100 text-slate-600 border border-slate-200'
                              }`}>
                              {statusText}
                            </span>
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

      {/* =================================================================== */}
      {/* TAB 2C: PENGUNCIAN CSO DIGILIVE (SPV DROPDOWN S.1 & S.2 iCHAT)      */}
      {/* =================================================================== */}
      {activeTab === 'digilive_lock' && (() => {
        const subServiceOptions = Array.from(new Set(
          (digiliveLockRows || [])
            .map(r => String(r.sub_channel || '').trim())
            .filter(v => v && v !== '-')
        )).sort();

        const filteredLocks = (digiliveLockRows || []).filter(row => {
          const term = digiliveLockSearch.trim().toLowerCase();
          const matchSearch = !term ||
            String(row.agent_name || '').toLowerCase().includes(term) ||
            String(row.nik || '').toLowerCase().includes(term);
          const subVal = String(row.sub_channel || '-').trim();
          const matchSub = digiliveLockFilterSub === 'ALL' || subVal === digiliveLockFilterSub;
          const s1 = row.s1_locked_service || 'ALL';
          const s2 = row.s2_locked_service || 'ALL';
          const matchS1 = digiliveLockFilterS1 === 'ALL_FILTER' || s1 === digiliveLockFilterS1;
          const matchS2 = digiliveLockFilterS2 === 'ALL_FILTER' || s2 === digiliveLockFilterS2;
          return matchSearch && matchSub && matchS1 && matchS2;
        });

        const hasActiveFilter = digiliveLockSearch.trim() !== '' || digiliveLockFilterSub !== 'ALL' || digiliveLockFilterS1 !== 'ALL_FILTER' || digiliveLockFilterS2 !== 'ALL_FILTER';
        const s1Counts = digiliveLockSummary?.summary_s1 || {};
        const s2Counts = digiliveLockSummary?.summary_s2 || {};

        return (
          <div className="space-y-4">
            {/* Banner Penjelasan Fitur Penguncian */}
            <div className="bg-white border border-slate-200 rounded-xl p-4 shadow-xs space-y-3">
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div className="flex items-start gap-2.5">
                  <div className="w-9 h-9 rounded-xl bg-cyan-50 border border-cyan-200 flex items-center justify-center text-cyan-700 shrink-0">
                    <Lock className="w-4 h-4" />
                  </div>
                  <div>
                    <h3 className="text-sm font-black text-slate-900">
                      Penguncian Layanan iChat — CSO Digilive NAKER ({(digiliveLockRows || []).length} CSO • Periode {selectedMonth})
                    </h3>
                    <p className="text-xs text-slate-500 mt-0.5">
                      Menampilkan khusus <strong>CSO Digilive aktif sesuai Master NAKER</strong>. Supervisor mengunci saluran iChat untuk <strong>S.1 (Tgl 1–15)</strong> &amp; <strong>S.2 (Tgl 16–Akhir)</strong> dan langsung tersinkron ke Matriks Target &amp; Auto Distribution.
                    </p>
                  </div>
                </div>
                <button
                  type="button"
                  onClick={() => fetchDigiliveLocks()}
                  disabled={loadingDigiliveLocks}
                  className="px-3.5 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs flex items-center gap-1.5 cursor-pointer shrink-0 disabled:opacity-50 whitespace-nowrap"
                >
                  <RefreshCw className={`w-3.5 h-3.5 ${loadingDigiliveLocks ? 'animate-spin' : ''}`} />
                  <span>Refresh Data NAKER</span>
                </button>
              </div>

              {/* Ringkasan 4 Kanal iChat (Klik untuk filter cepat S.1) */}
              <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 text-xs">
                {[
                  { key: 'ALL', label: 'Semua iChat', badge: 'bg-slate-100 text-slate-700 border-slate-200 hover:border-slate-400', activeRing: 'ring-2 ring-slate-500 border-slate-400' },
                  { key: 'I-Chat', label: 'I-Chat', badge: 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:border-emerald-400', activeRing: 'ring-2 ring-emerald-500 border-emerald-400' },
                  { key: 'Layanan DM', label: 'Layanan DM', badge: 'bg-cyan-50 text-cyan-800 border-cyan-200 hover:border-cyan-400', activeRing: 'ring-2 ring-cyan-500 border-cyan-400' },
                  { key: 'Comment Instagram', label: 'Comment IG', badge: 'bg-pink-50 text-pink-800 border-pink-200 hover:border-pink-400', activeRing: 'ring-2 ring-pink-500 border-pink-400' },
                  { key: 'Google Play', label: 'Google Play', badge: 'bg-amber-50 text-amber-800 border-amber-200 hover:border-amber-400', activeRing: 'ring-2 ring-amber-500 border-amber-400' },
                ].map(item => {
                  const isCardActive = digiliveLockFilterS1 === item.key;
                  return (
                    <button
                      key={item.key}
                      type="button"
                      onClick={() => setDigiliveLockFilterS1(prev => (prev === item.key ? 'ALL_FILTER' : item.key))}
                      className={`p-2.5 rounded-xl border text-left transition cursor-pointer ${item.badge} ${isCardActive ? item.activeRing : ''}`}
                      title={`Klik untuk memfilter S.1 = ${item.label}`}
                    >
                      <span className="text-[10px] font-bold uppercase block">{item.label}</span>
                      <div className="mt-1 flex items-center justify-between font-mono text-[11px] font-bold">
                        <span>S.1: {s1Counts[item.key] ?? 0}</span>
                        <span>S.2: {s2Counts[item.key] ?? 0}</span>
                      </div>
                    </button>
                  );
                })}
              </div>

              {/* Baris 1: Pencarian & Filter */}
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 pt-2 border-t border-slate-100">
                <div className="relative">
                  <Search className="w-3.5 h-3.5 absolute left-3 top-2.5 text-slate-400" />
                  <input
                    type="text"
                    placeholder="Cari nama CSO / NIK..."
                    value={digiliveLockSearch}
                    onChange={(e) => setDigiliveLockSearch(e.target.value)}
                    className="w-full pl-8 pr-3 py-2 bg-white border border-slate-300 rounded-lg text-xs text-slate-900 focus:outline-none focus:ring-1 focus:ring-cyan-500"
                  />
                </div>
                <select
                  value={digiliveLockFilterSub}
                  onChange={(e) => setDigiliveLockFilterSub(e.target.value)}
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-semibold text-slate-700 cursor-pointer focus:outline-none focus:ring-1 focus:ring-cyan-500"
                >
                  <option value="ALL">Sub-Layanan NAKER: Semua</option>
                  {subServiceOptions.map(sub => (
                    <option key={sub} value={sub}>{sub}</option>
                  ))}
                </select>
                <select
                  value={digiliveLockFilterS1}
                  onChange={(e) => setDigiliveLockFilterS1(e.target.value)}
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-semibold text-slate-700 cursor-pointer focus:outline-none focus:ring-1 focus:ring-cyan-500"
                >
                  <option value="ALL_FILTER">Filter S.1 (1–15): Semua Status</option>
                  {ICHAT_LOCK_OPTIONS.map(o => <option key={o.value} value={o.value}>S.1: {o.label}</option>)}
                </select>
                <select
                  value={digiliveLockFilterS2}
                  onChange={(e) => setDigiliveLockFilterS2(e.target.value)}
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-semibold text-slate-700 cursor-pointer focus:outline-none focus:ring-1 focus:ring-teal-500"
                >
                  <option value="ALL_FILTER">Filter S.2 (16–Akhir): Semua Status</option>
                  {ICHAT_LOCK_OPTIONS.map(o => <option key={o.value} value={o.value}>S.2: {o.label}</option>)}
                </select>
              </div>

              {/* Baris 2: Counter Tampil + Kontrol Penguncian Massal 1-Baris Sejajar */}
              <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5 bg-slate-50/80 border border-slate-200/80 px-3 py-2 rounded-xl">
                <div className="flex items-center gap-2 text-xs text-slate-600 flex-wrap">
                  <span>
                    Menampilkan <strong className="font-mono text-slate-900">{filteredLocks.length}</strong> dari{' '}
                    <strong className="font-mono text-slate-900">{(digiliveLockRows || []).length}</strong> CSO Digilive NAKER
                  </span>
                  {hasActiveFilter && (
                    <button
                      type="button"
                      onClick={() => {
                        setDigiliveLockSearch('');
                        setDigiliveLockFilterSub('ALL');
                        setDigiliveLockFilterS1('ALL_FILTER');
                        setDigiliveLockFilterS2('ALL_FILTER');
                      }}
                      className="px-2 py-0.5 rounded-md bg-white border border-slate-300 hover:bg-slate-100 text-[11px] font-bold text-slate-700 cursor-pointer"
                    >
                      Reset Filter
                    </button>
                  )}
                </div>

                {isSupervisor && (
                  <div className="flex items-center gap-2 flex-wrap sm:flex-nowrap bg-cyan-50/90 border border-cyan-200 px-3 py-1.5 rounded-xl">
                    <span className="text-[11px] font-bold text-cyan-950 whitespace-nowrap shrink-0">
                      Set Massal ({filteredLocks.length} CSO):
                    </span>
                    <select
                      value={bulkLockTargetHalf}
                      onChange={(e) => setBulkLockTargetHalf(e.target.value)}
                      className="px-2.5 py-1.5 bg-white border border-cyan-300 rounded-lg text-xs font-bold text-slate-800 cursor-pointer shrink-0"
                    >
                      <option value="S1">Hanya S.1 (1–15)</option>
                      <option value="S2">Hanya S.2 (16–Akhir)</option>
                      <option value="BOTH">Keduanya (S.1 &amp; S.2)</option>
                    </select>
                    <select
                      value={bulkLockValue}
                      onChange={(e) => setBulkLockValue(e.target.value)}
                      className="px-2.5 py-1.5 bg-white border border-cyan-300 rounded-lg text-xs font-bold text-slate-800 cursor-pointer min-w-[165px]"
                    >
                      {ICHAT_LOCK_OPTIONS.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
                    </select>
                    <button
                      type="button"
                      disabled={bulkSavingDigiliveLocks || filteredLocks.length === 0}
                      onClick={() => handleBulkSaveDigiliveLocks(filteredLocks)}
                      className="px-3.5 py-1.5 rounded-lg bg-cyan-700 hover:bg-cyan-800 text-white font-bold text-xs cursor-pointer disabled:opacity-50 flex items-center gap-1.5 whitespace-nowrap shrink-0 shadow-2xs"
                    >
                      {bulkSavingDigiliveLocks ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Save className="w-3.5 h-3.5" />}
                      <span>Terapkan Massal</span>
                    </button>
                  </div>
                )}
              </div>
            </div>

            {/* Tabel Penguncian CSO Digilive */}
            <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
              <div className="overflow-x-auto">
                <table className="w-full text-left text-xs border-collapse min-w-[1040px]">
                  <thead>
                    <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 uppercase tracking-wider font-bold text-[10px]">
                      <th className="py-2.5 px-3 text-center w-12">No</th>
                      <th className="py-2.5 px-3.5 min-w-[220px]">Nama CSO Digilive</th>
                      <th className="py-2.5 px-3.5 min-w-[140px]">ID SIP / NIK</th>
                      <th className="py-2.5 px-3.5 min-w-[210px]">Sub-Layanan NAKER</th>
                      <th className="py-2.5 px-3.5 bg-cyan-50/70 text-cyan-950 min-w-[265px]">
                        S.1 — Kunci SPV (Target 1: Tgl 1–15)
                      </th>
                      <th className="py-2.5 px-3.5 bg-teal-50/70 text-teal-950 min-w-[265px]">
                        S.2 — Kunci SPV (Target 2: Tgl 16–Akhir)
                      </th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {loadingDigiliveLocks && filteredLocks.length === 0 ? (
                      <tr>
                        <td colSpan="6" className="py-10 text-center text-slate-500">
                          <RefreshCw className="w-4 h-4 text-cyan-600 animate-spin mx-auto mb-1" />
                          <span>Memuat daftar CSO Digilive...</span>
                        </td>
                      </tr>
                    ) : filteredLocks.length === 0 ? (
                      <tr>
                        <td colSpan="6" className="py-8 text-center text-slate-400">
                          Tidak ditemukan CSO Digilive sesuai filter.
                        </td>
                      </tr>
                    ) : (
                      filteredLocks.map((row, idx) => {
                        const s1Val = row.s1_locked_service || 'ALL';
                        const s2Val = row.s2_locked_service || 'ALL';
                        const subLabel = (row.sub_channel && row.sub_channel !== '-') ? row.sub_channel : (row.channel || 'Digilive');
                        return (
                          <tr key={row.agent_id || idx} className="hover:bg-slate-50/80 transition">
                            <td className="py-2.5 px-3 text-center font-mono text-slate-400">{idx + 1}</td>
                            <td className="py-2.5 px-3.5 font-bold text-slate-900 whitespace-nowrap">{row.agent_name}</td>
                            <td className="py-2.5 px-3.5 font-mono text-slate-500 text-[11px] whitespace-nowrap">{row.nik || '-'}</td>
                            <td className="py-2.5 px-3.5 whitespace-nowrap">
                              <span className="inline-flex items-center px-2.5 py-0.5 rounded-md bg-blue-50 text-blue-800 border border-blue-200 text-[10px] font-bold">
                                {subLabel}
                              </span>
                            </td>
                            <td className="py-2.5 px-3.5 bg-cyan-50/20">
                              <div className="flex items-center gap-2">
                                {isSupervisor ? (
                                  <select
                                    value={s1Val}
                                    disabled={savingDigiliveLockId === `${row.agent_id}:s1_locked_service`}
                                    onChange={(e) => handleUpdateDigiliveLock(row.agent_id, 's1_locked_service', e.target.value)}
                                    className={`flex-1 min-w-[180px] px-2.5 py-1.5 rounded-lg border text-xs font-bold cursor-pointer focus:outline-none focus:ring-1 focus:ring-cyan-500 ${s1Val !== 'ALL'
                                      ? 'bg-cyan-50 text-cyan-900 border-cyan-300'
                                      : 'bg-white text-slate-700 border-slate-300'
                                      }`}
                                  >
                                    {ICHAT_LOCK_OPTIONS.map(opt => (
                                      <option key={opt.value} value={opt.value}>{opt.label}</option>
                                    ))}
                                  </select>
                                ) : (
                                  <span className="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs">{s1Val}</span>
                                )}
                                <span className="px-2 py-1 rounded-md bg-white border border-slate-200 text-[10px] font-mono font-bold text-slate-600 shrink-0 whitespace-nowrap">
                                  {row.target_1_slot ?? 0}/{row.target_1_quota ?? 1}
                                </span>
                              </div>
                            </td>
                            <td className="py-2.5 px-3.5 bg-teal-50/20">
                              <div className="flex items-center gap-2">
                                {isSupervisor ? (
                                  <select
                                    value={s2Val}
                                    disabled={savingDigiliveLockId === `${row.agent_id}:s2_locked_service`}
                                    onChange={(e) => handleUpdateDigiliveLock(row.agent_id, 's2_locked_service', e.target.value)}
                                    className={`flex-1 min-w-[180px] px-2.5 py-1.5 rounded-lg border text-xs font-bold cursor-pointer focus:outline-none focus:ring-1 focus:ring-teal-500 ${s2Val !== 'ALL'
                                      ? 'bg-teal-50 text-teal-900 border-teal-300'
                                      : 'bg-white text-slate-700 border-slate-300'
                                      }`}
                                  >
                                    {ICHAT_LOCK_OPTIONS.map(opt => (
                                      <option key={opt.value} value={opt.value}>{opt.label}</option>
                                    ))}
                                  </select>
                                ) : (
                                  <span className="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 font-bold text-xs">{s2Val}</span>
                                )}
                                <span className="px-2 py-1 rounded-md bg-white border border-slate-200 text-[10px] font-mono font-bold text-slate-600 shrink-0 whitespace-nowrap">
                                  {row.target_2_slot ?? 0}/{row.target_2_quota ?? 1}
                                </span>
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
        );
      })()}

      {/* =================================================================== */}
      {/* TAB 2B: REPORT SUB-KATEGORI WAJIB & KLASTERING A-D MASTER NAKER     */}
      {/* =================================================================== */}
      {activeTab === 'sub_category_report' && (
        <div className="space-y-4">
          {/* Sub-Navigation Pills */}
          <div className="bg-white border border-slate-200 rounded-xl p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-xs">
            <div className="flex items-center gap-2 flex-wrap">
              <button
                type="button"
                onClick={() => setReportSubTab('matrix')}
                className={`px-3.5 py-2 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${reportSubTab === 'matrix'
                  ? 'bg-indigo-600 text-white shadow-xs'
                  : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  }`}
              >
                <BarChart2 className="w-3.5 h-3.5" />
                <span>Report Matriks Kategori & Sub-Kategori QA</span>
              </button>
              <button
                type="button"
                onClick={() => setReportSubTab('clusters')}
                className={`px-3.5 py-2 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${reportSubTab === 'clusters'
                  ? 'bg-emerald-600 text-white shadow-xs'
                  : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  }`}
              >
                <Users className="w-3.5 h-3.5" />
                <span>Under-Team 145 Q-Apps & 2-Week ({clusterData.under_team_count || clusterData.total_cso || 0} CSO)</span>
              </button>
            </div>

            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => {
                  fetchSubCategoryReport();
                  fetchCsoClusters();
                }}
                className="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
              >
                <RefreshCw className={`w-3.5 h-3.5 ${(loadingSubCatReport || loadingClusters) ? 'animate-spin' : ''}`} />
                <span>Refresh Data</span>
              </button>
              {reportSubTab === 'matrix' && (
                <button
                  type="button"
                  onClick={handleExportSubCategoryReportExcel}
                  className="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
                >
                  <Download className="w-3.5 h-3.5" />
                  <span>Ekspor Excel</span>
                </button>
              )}
            </div>
          </div>

          {reportSubTab === 'matrix' ? (
            <div className="space-y-4">
              {/* TABEL UTAMA REFERENSI: KATEGORI TIKET SAMPLING QUALITY ASSURANCE */}
              {(() => {
                const refMat = subCategoryReport.reference_matrix;
                const channelCols = refMat?.channels || [
                  { key: 'DIGILIVE', label: 'DIGILIVE' },
                  { key: 'EMAIL', label: 'EMAIL' },
                  { key: 'BACK_OFFICE', label: 'BACK OFFICE' },
                  { key: 'INBOUND', label: 'INBOUND' },
                  { key: 'SOSMED', label: 'SOSMED' },
                  { key: 'OUTBOUND', label: 'OUTBOUND' },
                  { key: 'EMAIL_OB', label: 'EMAIL OB' },
                ];
                const evaluatorOptions = refMat?.evaluators || (subCategoryReport.qa_matrix || []).map(q => q.evaluator_name);
                const scopeData = refMat?.[refMatrixScope] || refMat?.completed || {};
                const activeView = refMatrixQaFilter === 'all'
                  ? (scopeData.all || { total_sampling: 0, column_totals: {}, rows: {} })
                  : (scopeData.by_qa?.[refMatrixQaFilter] || { total_sampling: 0, column_totals: {}, rows: {} });
                const allCats = refMat?.categories || [];
                const searchUpper = refMatrixCatSearch.trim().toUpperCase();
                const filteredCats = allCats.filter((cat) => {
                  if (searchUpper && !String(cat.label || '').toUpperCase().includes(searchUpper)) return false;
                  if (refMatrixOnlyNonZero) {
                    const jml = Number(activeView.rows?.[cat.key]?.JUMLAH || 0);
                    if (jml <= 0) return false;
                  }
                  return true;
                });

                return (
                  <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
                    {/* Corporate Dark Navy Sheet Title Bar */}
                    <div className="bg-[#0F2744] text-white px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div>
                        <h3 className="text-sm sm:text-base font-black tracking-wide uppercase">
                          KATEGORI TIKET SAMPLING QUALITY ASSURANCE
                        </h3>
                        <p className="text-[11px] text-slate-300">
                          Matriks realisasi per sub-kategori &amp; 7 saluran layanan • Periode {selectedMonth}
                          {refMat?.external_qsf_count > 0 ? ` • Termasuk ${refMat.external_qsf_count} tiket QSF matang luar Q-Apps` : ''}
                        </p>
                      </div>
                      <div className="flex items-center gap-1.5 bg-slate-900/50 border border-white/15 rounded-lg p-1 self-start sm:self-auto">
                        <button
                          type="button"
                          onClick={() => setRefMatrixScope('completed')}
                          className={`px-2.5 py-1 rounded-md text-[11px] font-bold transition cursor-pointer ${refMatrixScope === 'completed'
                            ? 'bg-emerald-500 text-white shadow-2xs'
                            : 'text-slate-200 hover:bg-white/10'
                            }`}
                        >
                          ✓ Completed + QSF (Matang)
                        </button>
                        <button
                          type="button"
                          onClick={() => setRefMatrixScope('bucket')}
                          className={`px-2.5 py-1 rounded-md text-[11px] font-bold transition cursor-pointer ${refMatrixScope === 'bucket'
                            ? 'bg-indigo-500 text-white shadow-2xs'
                            : 'text-slate-200 hover:bg-white/10'
                            }`}
                        >
                          Semua Bucket (Assigned + Completed)
                        </button>
                      </div>
                    </div>

                    {/* Excel-Style Control Header Strip: QUALITY ASSURANCE | Filter | TOTAL SAMPLING */}
                    <div className="p-3 bg-slate-50 border-b border-slate-200 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                      <div className="flex flex-wrap items-center gap-2.5">
                        <div className="inline-flex items-stretch rounded-lg overflow-hidden border border-[#16417C] shadow-2xs">
                          <span className="px-3 py-1.5 bg-[#16417C] text-white text-[11px] font-black uppercase tracking-wider flex items-center">
                            QUALITY ASSURANCE
                          </span>
                          <select
                            value={refMatrixQaFilter}
                            onChange={(e) => setRefMatrixQaFilter(e.target.value)}
                            className="px-3 py-1.5 bg-white text-xs font-bold text-slate-900 focus:outline-none min-w-[200px]"
                          >
                            <option value="all">SEMUA QA (TOTAL SITE)</option>
                            {evaluatorOptions.map((qaName) => (
                              <option key={qaName} value={qaName}>{qaName}</option>
                            ))}
                          </select>
                        </div>

                        <div className="relative">
                          <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                          <input
                            type="text"
                            value={refMatrixCatSearch}
                            onChange={(e) => setRefMatrixCatSearch(e.target.value)}
                            placeholder="Cari KATEGORI..."
                            className="pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-[#16417C] w-52"
                          />
                        </div>

                        <label className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-xs font-semibold text-slate-700 cursor-pointer hover:bg-slate-50">
                          <input
                            type="checkbox"
                            checked={refMatrixOnlyNonZero}
                            onChange={(e) => setRefMatrixOnlyNonZero(e.target.checked)}
                            className="rounded accent-[#16417C]"
                          />
                          <span>Hanya Terisi (&gt; 0)</span>
                        </label>
                      </div>

                      <div className="inline-flex items-stretch rounded-lg overflow-hidden border border-[#16417C] shadow-2xs self-start lg:self-auto">
                        <span className="px-3.5 py-1.5 bg-[#16417C] text-white text-[11px] font-black uppercase tracking-wider flex items-center">
                          TOTAL SAMPLING
                        </span>
                        <span className="px-4 py-1.5 bg-white text-sm font-black font-mono text-slate-900 min-w-[70px] text-center flex items-center justify-center">
                          {(activeView.total_sampling || 0).toLocaleString('id-ID')}
                        </span>
                      </div>
                    </div>

                    {/* Excel-Style Matrix Table (KATEGORI x 7 Layanan + JUMLAH) */}
                    <div className="overflow-x-auto max-h-[640px] overflow-y-auto">
                      <table className="w-full text-left text-xs border-collapse min-w-[920px]">
                        <thead className="sticky top-0 z-20">
                          <tr className="bg-[#16417C] text-white text-[10.5px] uppercase font-black tracking-wider border-b border-slate-300">
                            <th className="py-2.5 px-3 sticky left-0 bg-[#16417C] z-30 border-r border-blue-800 min-w-[290px]">
                              KATEGORI
                            </th>
                            {channelCols.map((col) => (
                              <th key={col.key} className="py-2.5 px-2.5 text-center border-r border-blue-800 min-w-[92px]">
                                {col.label}
                              </th>
                            ))}
                            <th className="py-2.5 px-3 text-center bg-[#0F2744] min-w-[88px]">
                              JUMLAH
                            </th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-200">
                          {loadingSubCatReport && allCats.length === 0 ? (
                            <tr>
                              <td colSpan={9} className="py-12 text-center text-slate-500">
                                <RefreshCw className="w-5 h-5 text-[#16417C] animate-spin mx-auto mb-1.5" />
                                <span>Memuat matriks kategori tiket sampling QA...</span>
                              </td>
                            </tr>
                          ) : filteredCats.length === 0 ? (
                            <tr>
                              <td colSpan={9} className="py-10 text-center text-slate-500 font-medium">
                                Tidak ada kategori yang cocok dengan filter ({allCats.length} total kategori).
                              </td>
                            </tr>
                          ) : filteredCats.map((catDef) => {
                            const rData = activeView.rows?.[catDef.key] || {};
                            const rowTotal = Number(rData.JUMLAH || 0);
                            const catDotClass =
                              catDef.category === 'PERMOHONAN' ? 'bg-emerald-500'
                              : catDef.category === 'KELUHAN' ? 'bg-purple-500'
                              : catDef.category === 'GANGGUAN' ? 'bg-rose-500'
                              : 'bg-indigo-500';
                            return (
                              <tr key={catDef.key} className="hover:bg-blue-50/40 transition-colors">
                                <td className="py-1.5 px-3 font-semibold text-slate-900 sticky left-0 bg-white z-10 border-r border-slate-200 whitespace-nowrap text-[11px]">
                                  <div className="flex items-center gap-2">
                                    <span className={`w-1.5 h-1.5 rounded-full shrink-0 ${catDotClass}`}></span>
                                    <span>{catDef.label}</span>
                                    {!catDef.is_canonical && (
                                      <span className="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[9px] font-bold">Extra</span>
                                    )}
                                  </div>
                                </td>
                                {channelCols.map((col) => {
                                  const val = Number(rData[col.key] || 0);
                                  return (
                                    <td
                                      key={col.key}
                                      className={`py-1.5 px-2.5 text-center font-mono text-[11px] border-r border-slate-100 ${val > 0
                                        ? 'font-bold text-slate-900 bg-blue-50/30'
                                        : 'text-slate-400'
                                        }`}
                                    >
                                      {val}
                                    </td>
                                  );
                                })}
                                <td className={`py-1.5 px-3 text-center font-mono text-[11px] border-l border-rose-200 ${rowTotal > 0
                                  ? 'bg-rose-100/90 text-rose-950 font-black'
                                  : 'bg-rose-50/70 text-rose-900/70 font-semibold'
                                  }`}>
                                  {rowTotal}
                                </td>
                              </tr>
                            );
                          })}
                        </tbody>
                        {filteredCats.length > 0 && (
                          <tfoot className="sticky bottom-0 z-20">
                            <tr className="bg-slate-100 text-slate-900 font-black text-[11px] border-t-2 border-slate-300">
                              <td className="py-2 px-3 sticky left-0 bg-slate-100 z-30 border-r border-slate-300 uppercase">
                                TOTAL ({filteredCats.length} Kategori)
                              </td>
                              {channelCols.map((col) => (
                                <td key={col.key} className="py-2 px-2.5 text-center font-mono border-r border-slate-200">
                                  {Number(activeView.column_totals?.[col.key] || 0).toLocaleString('id-ID')}
                                </td>
                              ))}
                              <td className="py-2 px-3 text-center font-mono bg-rose-200/80 text-rose-950 border-l border-rose-300">
                                {(activeView.total_sampling || 0).toLocaleString('id-ID')}
                              </td>
                            </tr>
                          </tfoot>
                        )}
                      </table>
                    </div>
                  </div>
                );
              })()}

              {/* COLLAPSIBLE SECTION: PENGATURAN ACUAN WAJIB & MATRIKS NON-ACHIEVE QA */}
              <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
                <button
                  type="button"
                  onClick={() => setShowWajibConfigSection(prev => !prev)}
                  className="w-full p-3.5 bg-slate-50/80 hover:bg-slate-100/80 transition flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-left cursor-pointer"
                >
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-xs font-black text-slate-900">
                      Acuan Wajib Sampling &amp; Matriks Non-Achieve QA (Untuk Prioritas Distribusi)
                    </span>
                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-200 text-slate-800">
                      {subCategoryReport.summary?.total_qa || 0} QA
                    </span>
                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">
                      {subCategoryReport.summary?.fully_achieved_qa || 0} Full Achieve
                    </span>
                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800">
                      {subCategoryReport.summary?.unachieved_qa_count || 0} Belum Achieve
                    </span>
                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-100 text-indigo-800">
                      {subCategoryReport.summary?.total_required_items || 0} Acuan Wajib
                    </span>
                  </div>
                  <span className="inline-flex items-center gap-1 text-xs font-bold text-indigo-700 shrink-0">
                    <span>{showWajibConfigSection ? 'Tutup Pengaturan' : 'Buka Acuan Wajib & Custom QA'}</span>
                    {showWajibConfigSection ? <ChevronUp className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
                  </span>
                </button>

                {showWajibConfigSection && (
                  <div className="p-4 border-t border-slate-200 space-y-4">
                    {/* Config Daftar Sub-Kategori Wajib */}
                    {isSupervisor && (
                      <div className="bg-slate-50/60 border border-slate-200 rounded-xl p-4 space-y-3">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-200 pb-2.5">
                          <div>
                            <h4 className="text-xs font-black text-slate-900">Daftar Kategori &amp; Sub-Kategori Wajib Sampling (Acuan Achieve QA)</h4>
                            <p className="text-[11px] text-slate-500">Atur sub-kategori wajib dan batas minimal sampling per QA (default: 5 sampling/QA).</p>
                          </div>
                          <button
                            type="button"
                            onClick={() => handleSaveRequiredSubTargets(requiredSubCategoryTargets)}
                            disabled={savingSubCatRules}
                            className="px-3.5 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs flex items-center gap-1.5 cursor-pointer disabled:opacity-50 shrink-0"
                          >
                            <Save className="w-3.5 h-3.5" />
                            <span>{savingSubCatRules ? 'Menyimpan...' : 'Simpan Target Sub-Kategori'}</span>
                          </button>
                        </div>

                        <div className="flex flex-wrap gap-2">
                          {requiredSubCategoryTargets.map((rt, rIdx) => (
                            <div key={rt.key || rIdx} className="flex items-center gap-2 px-2.5 py-1.5 rounded-xl border border-slate-200 bg-white text-xs">
                              <span className={`px-1.5 py-0.5 rounded text-[9px] font-bold ${rt.category === 'KELUHAN' ? 'bg-purple-100 text-purple-800' : rt.category === 'GANGGUAN' ? 'bg-rose-100 text-rose-800' : 'bg-indigo-100 text-indigo-800'}`}>
                                {rt.category}
                              </span>
                              <span className="font-bold text-slate-800">{rt.label}</span>
                              <div className="flex items-center gap-1 ml-1">
                                <span className="text-[10px] text-slate-500">Min:</span>
                                <input
                                  type="number"
                                  min="1"
                                  max="50"
                                  value={rt.min_target || 5}
                                  onChange={(e) => {
                                    const val = Math.max(1, parseInt(e.target.value, 10) || 1);
                                    setRequiredSubCategoryTargets(prev => prev.map((item, i) => i === rIdx ? { ...item, min_target: val } : item));
                                  }}
                                  className="w-11 p-0.5 text-center bg-white border border-slate-300 rounded font-mono font-bold text-[11px]"
                                />
                              </div>
                              <button
                                type="button"
                                onClick={() => setRequiredSubCategoryTargets(prev => prev.filter((_, i) => i !== rIdx))}
                                className="text-slate-400 hover:text-rose-600 cursor-pointer ml-0.5"
                                title="Hapus item"
                              >
                                <X className="w-3.5 h-3.5" />
                              </button>
                            </div>
                          ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-200 text-xs">
                          <select
                            value={newReqSubCategory}
                            onChange={(e) => setNewReqSubCategory(e.target.value)}
                            className="p-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-800"
                          >
                            <option value="INFORMASI">INFORMASI</option>
                            <option value="KELUHAN">KELUHAN</option>
                            <option value="GANGGUAN">GANGGUAN</option>
                            <option value="PERMOHONAN">PERMOHONAN</option>
                          </select>
                          <input
                            type="text"
                            placeholder="Tambah Sub-Kategori Baru (misal: Informasi Tagihan)..."
                            value={newReqSubLabel}
                            onChange={(e) => setNewReqSubLabel(e.target.value)}
                            className="flex-1 min-w-[200px] p-1.5 bg-white border border-slate-300 rounded-lg text-xs"
                          />
                          <input
                            type="number"
                            min="1"
                            max="50"
                            value={newReqSubMin}
                            onChange={(e) => setNewReqSubMin(Math.max(1, parseInt(e.target.value, 10) || 5))}
                            className="w-16 p-1.5 text-center bg-white border border-slate-300 rounded-lg text-xs font-mono font-bold"
                            title="Target Minimal per QA"
                          />
                          <button
                            type="button"
                            onClick={() => {
                              const lbl = newReqSubLabel.trim();
                              if (!lbl) return;
                              const kw = lbl.replace(/^(INFORMASI|KELUHAN|GANGGUAN|PERMOHONAN)\s*[-:]?\s*/i, '').toUpperCase().trim();
                              const key = `${newReqSubCategory}_${kw.replace(/[^A-Z0-9]+/g, '_')}`;
                              setRequiredSubCategoryTargets(prev => [
                                ...prev,
                                { key, label: lbl, category: newReqSubCategory, min_target: newReqSubMin, keywords: [kw || lbl.toUpperCase()], enabled: true }
                              ]);
                              setNewReqSubLabel('');
                            }}
                            className="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-900 text-white font-bold text-xs cursor-pointer"
                          >
                            + Tambah
                          </button>
                        </div>
                      </div>
                    )}

                    {/* QA Sub-Category Achievement Matrix Table */}
                    <div className="border border-slate-200 rounded-xl overflow-hidden">
                      <div className="p-3 border-b border-slate-200 bg-slate-50/70 flex items-center justify-between flex-wrap gap-2">
                        <div>
                          <h4 className="text-xs font-black text-slate-900">Matriks Pencapaian Acuan Wajib per QA Evaluator</h4>
                          <p className="text-[11px] text-slate-500">Klik tombol <strong>Custom / Pengecualian</strong> pada QA yang belum achieve untuk mengatur prioritas distribusi khusus.</p>
                        </div>
                      </div>

                      <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs border-collapse min-w-[950px]">
                          <thead>
                            <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 text-[10px] uppercase font-bold">
                              <th className="py-2.5 px-3 sticky left-0 bg-slate-50 z-10 border-r border-slate-200">QA Evaluator</th>
                              <th className="py-2.5 px-2 text-center">Total<br />(Done/All)</th>
                              <th className="py-2.5 px-2 text-center bg-indigo-50/50">Info</th>
                              <th className="py-2.5 px-2 text-center bg-purple-50/50">Keluhan</th>
                              <th className="py-2.5 px-2 text-center bg-rose-50/50">Gangguan</th>
                              <th className="py-2.5 px-2 text-center bg-emerald-50/50">Permoh.</th>
                              {(subCategoryReport.required_sub_category_targets || []).map((rt, idx) => (
                                <th key={rt.key || idx} className="py-2.5 px-2 text-center min-w-[95px] border-l border-slate-100">
                                  <span className="block truncate max-w-[110px] mx-auto" title={rt.label}>{rt.label}</span>
                                  <span className="text-[9px] text-slate-400 font-normal">Min {rt.min_target || 5}</span>
                                </th>
                              ))}
                              <th className="py-2.5 px-3 text-center border-l border-slate-200">Status &amp; Aksi</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-100">
                            {loadingSubCatReport && (subCategoryReport.qa_matrix || []).length === 0 ? (
                              <tr>
                                <td colSpan="15" className="py-10 text-center text-slate-500">
                                  <RefreshCw className="w-4 h-4 text-indigo-600 animate-spin mx-auto mb-1" />
                                  <span>Memuat matriks sub-kategori QA...</span>
                                </td>
                              </tr>
                            ) : (subCategoryReport.qa_matrix || []).map((qaRow) => (
                              <tr key={qaRow.evaluator_name} className="hover:bg-slate-50/70">
                                <td className="py-2.5 px-3 font-bold text-slate-900 sticky left-0 bg-white z-10 border-r border-slate-200 whitespace-nowrap">
                                  <div>{qaRow.evaluator_name}</div>
                                  {qaRow.custom_rule?.exclude_from_default && (
                                    <span className="inline-flex items-center gap-1 mt-0.5 px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 text-[9px] font-bold">
                                      ⚡ Pengecualian Aktif
                                    </span>
                                  )}
                                </td>
                                <td className="py-2.5 px-2 text-center font-mono font-bold text-slate-800">
                                  {qaRow.total_completed}/{qaRow.total_assigned}
                                </td>
                                <td className="py-2.5 px-2 text-center font-mono font-semibold text-indigo-700 bg-indigo-50/20">
                                  {qaRow.category_counts?.INFORMASI?.total || 0}
                                </td>
                                <td className="py-2.5 px-2 text-center font-mono font-semibold text-purple-700 bg-purple-50/20">
                                  {qaRow.category_counts?.KELUHAN?.total || 0}
                                </td>
                                <td className="py-2.5 px-2 text-center font-mono font-semibold text-rose-700 bg-rose-50/20">
                                  {qaRow.category_counts?.GANGGUAN?.total || 0}
                                </td>
                                <td className="py-2.5 px-2 text-center font-mono font-semibold text-emerald-700 bg-emerald-50/20">
                                  {qaRow.category_counts?.PERMOHONAN?.total || 0}
                                </td>
                                {(subCategoryReport.required_sub_category_targets || []).map((rt, idx) => {
                                  const k = rt.key || rt.label;
                                  const cell = qaRow.sub_categories?.[k];
                                  const actual = cell?.actual_total || 0;
                                  const minT = cell?.min_target || rt.min_target || 5;
                                  const achieved = actual >= minT;
                                  return (
                                    <td key={k || idx} className="py-2.5 px-2 text-center border-l border-slate-100">
                                      <span className={`inline-block px-2 py-0.5 rounded font-mono text-[10.5px] font-bold ${achieved
                                        ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                        : actual > 0
                                          ? 'bg-amber-50 text-amber-800 border border-amber-200'
                                          : 'bg-rose-50 text-rose-700 border border-rose-200'
                                        }`}>
                                        {actual}/{minT}
                                      </span>
                                    </td>
                                  );
                                })}
                                <td className="py-2.5 px-3 text-center border-l border-slate-200">
                                  <div className="flex flex-col items-center gap-1">
                                    <span className={`px-2 py-0.5 rounded text-[9.5px] font-bold ${qaRow.is_all_achieved
                                      ? 'bg-emerald-100 text-emerald-800'
                                      : 'bg-rose-100 text-rose-800'
                                      }`}>
                                      {qaRow.is_all_achieved ? '✓ ACHIEVE' : `⚠ Kurang ${qaRow.unachieved_count} Item`}
                                    </span>
                                    {isSupervisor && (
                                      <button
                                        type="button"
                                        onClick={() => setCustomQaModal({
                                          evaluator_name: qaRow.evaluator_name,
                                          exclude_from_default: Boolean(qaRow.custom_rule?.exclude_from_default),
                                          custom_categories: qaRow.custom_rule?.custom_categories || { INFORMASI: 5, KELUHAN: 5, GANGGUAN: 0, PERMOHONAN: 0 },
                                          custom_sub_categories: qaRow.custom_rule?.custom_sub_categories || [],
                                          unachieved_items: qaRow.unachieved_items || [],
                                        })}
                                        className="px-2 py-1 rounded-md bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 text-[10px] font-bold cursor-pointer transition"
                                      >
                                        Custom / Pengecualian
                                      </button>
                                    )}
                                  </div>
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </div>
                )}
              </div>
            </div>
          ) : (
            /* SUB-TAB 2: UNDER-TEAM Q-APPS (~145 CSO/QA • 2 WEEK AWAL vs 2 WEEK AKHIR) + KOMPATIBILITAS KLASTER */
            <div className="space-y-4">
              {/* Under-Team Q-Apps 145 & 2-Week Compliance Card */}
              <div className="bg-white border border-slate-200 rounded-xl p-4 shadow-xs space-y-3">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-2.5">
                  <div>
                    <h4 className="text-xs font-black text-slate-900">
                      Under-Team Q-Apps per QA ({clusterData.under_team_count || 145} CSO • 2 Week Awal & Akhir • 11 HK/Periode)
                    </h4>
                    <p className="text-[11px] text-slate-500">
                      Total CSO aktif: <strong>{clusterData.total_cso || 147}</strong> (Semua CSO operasional 2x/bulan: Digilive All 4 kanal iChat + Non-Digilive Inbound, Email &amp; Outbound Call; Back Office dihapus).
                      Distribusi otomatis mengutamakan CSO <strong>0x (Belum Disampling)</strong> di periode 2-Week terpilih.
                    </p>
                  </div>
                  <div className="flex items-center gap-2 shrink-0 flex-wrap">
                    <div className="inline-flex rounded-lg bg-slate-100 p-0.5 text-[11px] font-bold">
                      <button
                        type="button"
                        onClick={() => setSelectedHalfView('2w_awal')}
                        className={`px-2.5 py-1 rounded-md cursor-pointer transition ${selectedHalfView === '2w_awal' ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                      >
                        2 Week Awal (Tgl 1–15 • S.1)
                      </button>
                      <button
                        type="button"
                        onClick={() => setSelectedHalfView('2w_akhir')}
                        className={`px-2.5 py-1 rounded-md cursor-pointer transition ${selectedHalfView === '2w_akhir' ? 'bg-purple-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                      >
                        2 Week Akhir (Tgl 16–Akhir • S.2)
                      </button>
                    </div>
                    {isSupervisor && (
                      <button
                        type="button"
                        onClick={handleRebuildClusters}
                        disabled={rebuildingClusters}
                        className="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center gap-1.5 cursor-pointer disabled:opacity-50 shrink-0"
                      >
                        <RefreshCw className={`w-3.5 h-3.5 ${rebuildingClusters ? 'animate-spin' : ''}`} />
                        <span>Sync Under-Team NAKER</span>
                      </button>
                    )}
                  </div>
                </div>

                {/* Per-QA Under-Team Progress Table for selected 2-Week Half */}
                <div className="overflow-x-auto">
                  <table className="w-full text-xs text-left border-collapse">
                    <thead>
                      <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 text-[10px] uppercase font-bold">
                        <th className="py-2 px-3">Nama QA Evaluator</th>
                        <th className="py-2 px-3 text-center">Under-Team ({selectedHalfView === '2w_awal' ? '2W Awal' : '2W Akhir'})</th>
                        <th className="py-2 px-3 text-center">Belum (0x)</th>
                        <th className="py-2 px-3 text-center">Digilive</th>
                        <th className="py-2 px-3 text-center">Inbound</th>
                        <th className="py-2 px-3 text-center">DM / Sosmed</th>
                        <th className="py-2 px-3 text-center">Email (Kondisional)</th>
                        <th className="py-2 px-3 text-center">BO/OB (Luar Team)</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {(clusterData.under_team?.per_qa_summary || []).length === 0 ? (
                        <tr>
                          <td colSpan="8" className="py-6 text-center text-slate-400 text-xs">
                            Klik "Refresh Data" atau "Sync Under-Team NAKER" untuk memuat progres 145 Under-Team per QA.
                          </td>
                        </tr>
                      ) : (clusterData.under_team?.per_qa_summary || []).map((row) => {
                        const halfStats = row?.[selectedHalfView] || {};
                        const svcStats = halfStats.by_service || {};
                        const sampled = halfStats.sampled_count || 0;
                        const totalUt = halfStats.under_team_total || 145;
                        const unsampled = halfStats.unsampled_count ?? Math.max(0, totalUt - sampled);
                        const pct = halfStats.completion_pct ?? 0;
                        return (
                          <tr key={row.evaluator_name} className="hover:bg-slate-50/70">
                            <td className="py-2 px-3 font-bold text-slate-900">
                              <button
                                type="button"
                                onClick={() => setClusterQaFilter(row.evaluator_name)}
                                className="text-left hover:text-blue-700 hover:underline cursor-pointer"
                                title="Klik untuk memfilter daftar CSO di bawah sesuai QA ini"
                              >
                                {row.evaluator_name}
                              </button>
                            </td>
                            <td className="py-2 px-3 text-center font-mono">
                              <span className={`px-2 py-0.5 rounded-full text-[10.5px] font-black ${pct >= 100 ? 'bg-emerald-100 text-emerald-800' : 'bg-blue-50 text-blue-800'}`}>
                                {sampled}/{totalUt} ({pct}%)
                              </span>
                            </td>
                            <td className="py-2 px-3 text-center font-mono">
                              <span className={`px-2 py-0.5 rounded text-[10.5px] font-bold ${unsampled === 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'}`}>
                                {unsampled} CSO
                              </span>
                            </td>
                            <td className="py-2 px-3 text-center font-mono text-[11px]">{svcStats.DIGILIVE?.sampled || 0}/{svcStats.DIGILIVE?.total || 0}</td>
                            <td className="py-2 px-3 text-center font-mono text-[11px]">{svcStats.INBOUND?.sampled || 0}/{svcStats.INBOUND?.total || 0}</td>
                            <td className="py-2 px-3 text-center font-mono text-[11px]">{svcStats.DM_SOSMED?.sampled || 0}/{svcStats.DM_SOSMED?.total || 0}</td>
                            <td className="py-2 px-3 text-center font-mono text-[11px]">{svcStats.EMAIL?.sampled || 0}/{svcStats.EMAIL?.total || 0}</td>
                            <td className="py-2 px-3 text-center font-mono text-[11px] text-slate-500">{halfStats.external_sampled || 0}/{halfStats.external_total || 0}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>

              {/* Under-Team Member Explorer (Filter Sisa Belum Ter-sampling per QA & per 2-Week) */}
              <div className="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
                <div className="p-3 border-b border-slate-200 bg-slate-50/70 flex flex-col sm:flex-row sm:items-center justify-between gap-2 flex-wrap">
                  <div className="flex items-center gap-1.5 flex-wrap">
                    <button
                      type="button"
                      onClick={() => setUnderTeamGroupFilter('UNDER_TEAM')}
                      className={`px-3 py-1.5 rounded-lg text-xs font-bold cursor-pointer transition ${underTeamGroupFilter === 'UNDER_TEAM' ? 'bg-slate-900 text-white shadow-2xs' : 'bg-white border border-slate-300 text-slate-700 hover:bg-slate-100'}`}
                    >
                      CSO Operasional 2x ({clusterData.under_team?.total_under_team || 147})
                    </button>
                    <div className="inline-flex rounded-lg bg-white border border-slate-300 p-0.5 text-[11px] font-bold ml-1">
                      {[
                        { id: 'all', label: 'Semua' },
                        { id: 'unsampled', label: 'Belum (0x)' },
                        { id: 'sampled', label: 'Sudah (1x+)' },
                      ].map(f => (
                        <button
                          key={f.id}
                          type="button"
                          onClick={() => setUnderTeamStatusFilter(f.id)}
                          className={`px-2 py-1 rounded-md cursor-pointer transition ${underTeamStatusFilter === f.id ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:text-slate-900'}`}
                        >
                          {f.label}
                        </button>
                      ))}
                    </div>
                  </div>
                  <div className="w-full sm:w-56">
                    <CustomSelect
                      value={clusterQaFilter}
                      onChange={(e) => setClusterQaFilter(e.target.value)}
                      options={qaEvaluatorOptions}
                      icon={Users}
                    />
                  </div>
                </div>

                <div className="overflow-x-auto max-h-96">
                  <table className="w-full text-left text-xs border-collapse">
                    <thead className="sticky top-0 bg-slate-50 z-10 border-b border-slate-200">
                      <tr className="text-[10px] uppercase font-bold text-slate-600">
                        <th className="py-2 px-3">No</th>
                        <th className="py-2 px-3">Nama CSO (Master NAKER)</th>
                        <th className="py-2 px-3">NIK / ID</th>
                        <th className="py-2 px-3">Saluran & Layanan</th>
                        <th className="py-2 px-3 text-center">Status {selectedHalfView === '2w_awal' ? '2W Awal' : '2W Akhir'} ({clusterQaFilter === 'all' ? 'Semua QA' : clusterQaFilter})</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {(() => {
                        const sourceList = underTeamGroupFilter === 'EXTERNAL'
                          ? (clusterData.under_team?.external_agents || [])
                          : (clusterData.under_team?.under_team_agents || []);
                        const halfMap = clusterData.under_team?.per_qa_half_counts?.[selectedHalfView] || {};
                        const rowsWithCount = sourceList.map(cso => {
                          let cnt = 0;
                          if (clusterQaFilter === 'all') {
                            Object.values(halfMap).forEach(qaMap => {
                              cnt += (qaMap?.[cso.agent_id] || 0);
                            });
                          } else {
                            cnt = halfMap?.[clusterQaFilter]?.[cso.agent_id] || 0;
                          }
                          return { ...cso, cnt };
                        }).filter(item => {
                          if (underTeamStatusFilter === 'unsampled') return item.cnt === 0;
                          if (underTeamStatusFilter === 'sampled') return item.cnt >= 1;
                          return true;
                        });

                        return rowsWithCount.map((cso, i) => (
                          <tr key={cso.agent_id || i} className="hover:bg-slate-50">
                            <td className="py-2 px-3 font-mono text-slate-400">{i + 1}</td>
                            <td className="py-2 px-3 font-bold text-slate-900">{cso.name}</td>
                            <td className="py-2 px-3 font-mono text-slate-500 text-[11px]">{cso.nik}</td>
                            <td className="py-2 px-3">
                              <span className="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[10px] font-semibold mr-1">{cso.channel}</span>
                              <span className="px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 text-[9.5px] font-bold">{cso.service_group}</span>
                            </td>
                            <td className="py-2 px-3 text-center">
                              {clusterQaFilter === 'all' ? (
                                <span className={`px-2 py-0.5 rounded font-mono font-bold text-[10px] ${cso.cnt === 0 ? 'bg-amber-50 text-amber-800' : 'bg-blue-50 text-blue-800'}`}>
                                  {cso.cnt} Sesi ({selectedHalfView === '2w_awal' ? '2W Awal' : '2W Akhir'})
                                </span>
                              ) : cso.cnt >= 1 ? (
                                <span className="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold text-[10px]">✓ {cso.cnt}x Sudah Disampling</span>
                              ) : (
                                <span className="px-2 py-0.5 rounded bg-amber-50 text-amber-800 font-bold text-[10px]">0x Belum Disampling (Prioritas)</span>
                              )}
                            </td>
                          </tr>
                        ));
                      })()}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}
        </div>
      )}

      {/* =================================================================== */}
      {/* TAB 3: LOG REASSIGNMENT */}
      {/* =================================================================== */}
      {activeTab === 'reassign_logs' && (
        <div className="bg-white border border-slate-200 rounded-xl shadow-xs p-4 space-y-3">
          <div className="font-bold text-xs text-slate-900 border-b border-slate-100 pb-2">
            Histori Audit Reassignment Tiket Antar QA
          </div>

          {loadingLogs && (!reassignmentLogs || reassignmentLogs.length === 0) ? (
            <div className="py-10 text-center text-slate-500">
              <RefreshCw className="w-4 h-4 text-purple-600 animate-spin mx-auto mb-1" />
              <span className="text-xs">Memuat log...</span>
            </div>
          ) : reassignmentLogs.length === 0 ? (
            <div className="py-10 text-center text-slate-400 space-y-1">
              <History className="w-6 h-6 text-slate-300 mx-auto" />
              <p className="text-xs font-semibold text-slate-600">Belum ada aktivitas pemindahan tiket</p>
              <p className="text-[11px] text-slate-400">Semua tiket masih sesuai antrean awal.</p>
            </div>
          ) : (
            <div className="space-y-2">
              {reassignmentLogs.map((log) => (
                <div key={log.id} className="p-3 bg-slate-50/70 rounded-lg border border-slate-200 text-xs space-y-1">
                  <div className="flex items-center justify-between text-slate-500 text-[11px]">
                    <span className="font-mono font-bold text-purple-900 bg-purple-50 px-1.5 py-0.5 rounded border border-purple-200">
                      Tiket #{log.ticket_id}
                    </span>
                    <span>{log.created_at}</span>
                  </div>
                  <div className="flex items-center gap-2 text-slate-700 font-medium">
                    <span className="px-1.5 py-0.5 rounded bg-white border border-slate-200 font-mono text-[10px]">{log.from_evaluator}</span>
                    <ArrowRight className="w-3 h-3 text-slate-400" />
                    <span className="px-1.5 py-0.5 rounded bg-purple-50 text-purple-800 border border-purple-200 font-mono text-[10px]">{log.to_evaluator}</span>
                    <span className="text-[10px] text-slate-400">• oleh {log.reassigned_by}</span>
                  </div>
                  <p className="text-[11px] text-slate-600 italic">
                    "{log.reason}"
                  </p>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* =================================================================== */}
      {/* TAB 4: AUDIT & TIKET ABANDONED (> 7 HARI SLA TIMEOUT) */}
      {/* =================================================================== */}
      {activeTab === 'audit_abandoned' && (
        <div className="space-y-4">
          {/* 1. Header SLA Banner & Interactive Simulation Box */}
          <div className="corp-card p-4 sm:p-5 bg-gradient-to-r from-[#0F2744] via-[#162E4D] to-[#0A192F] text-white rounded-2xl border border-slate-700/80 shadow-sm">
            <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
              <div className="space-y-1.5 max-w-3xl">
                <div className="flex items-center gap-2 flex-wrap">
                  <span className="px-2.5 py-0.5 rounded-lg text-[10px] font-black bg-rose-500/20 text-rose-300 border border-rose-500/40 uppercase tracking-wider flex items-center gap-1.5">
                    <ShieldAlert className="w-3.5 h-3.5 text-rose-400" />
                    Siklus Hidup & Aturan SLA 7 Hari
                  </span>
                  <span className="text-slate-400 text-xs">•</span>
                  <span className="text-xs font-mono text-rose-200">Periode: <strong>{selectedMonth}</strong></span>
                </div>
                <h2 className="text-base sm:text-lg font-black text-white tracking-tight">
                  Monitoring Tiket Abandoned & Kedisiplinan QA Evaluator
                </h2>
                <p className="text-xs text-slate-300 leading-relaxed">
                  Tiket yang telah didistribusikan memiliki masa berlaku <strong>7 hari (1 minggu)</strong>. Jika tidak diselesaikan dalam 7 hari, status tiket <strong>otomatis beralih ke ABANDONED</strong>, tercatat pada riwayat pengerjaan QA, dan masuk ke monitoring penilaian disiplin Supervisor. Supervisor dapat melakukan <em>Reopen</em> atau <em>Reassign</em> tiket ke QA lain.
                </p>
              </div>

              <div className="flex items-center gap-2.5 shrink-0 flex-wrap">
                <button
                  type="button"
                  onClick={handleExportAbandonedExcel}
                  className="px-3.5 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 text-white border border-white/20 font-bold text-xs shadow-xs flex items-center gap-2 transition cursor-pointer"
                  title="Ekspor Laporan Audit Tiket Abandoned ke Excel"
                >
                  <Download className="w-4 h-4 text-white" />
                  <span>Ekspor Abandoned</span>
                </button>
                <button
                  type="button"
                  onClick={handleSimulateExpireStale}
                  disabled={simulatingAbandon}
                  className="px-4 py-2.5 rounded-xl bg-rose-900/80 hover:bg-rose-800 text-rose-100 border border-rose-700/60 font-bold text-xs shadow-xs flex items-center gap-2 transition cursor-pointer disabled:opacity-50"
                  title="Simulasikan tiket yang belum di-handle > 7 hari agar beralih ke ABANDONED"
                >
                  <Sparkles className={`w-4 h-4 ${simulatingAbandon ? 'animate-spin' : ''}`} />
                  <span>{simulatingAbandon ? 'Menjalankan Simulasi...' : '⚡ Simulasikan Kedaluwarsa SLA (> 7 Hari)'}</span>
                </button>
              </div>
            </div>
          </div>

          {/* 2. KPI Cards Strip */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div className="corp-card p-3.5 bg-white border border-rose-200 rounded-2xl shadow-xs">
              <div className="flex items-center justify-between text-slate-500 text-xs mb-1">
                <span className="font-bold text-slate-700 uppercase tracking-wider text-[10px]">Total Tiket Abandoned</span>
                <AlertCircle className="w-4 h-4 text-rose-600" />
              </div>
              <div className="text-2xl font-black text-rose-950 font-mono">
                {monitoringData?.summary?.total_abandoned_tickets || 0}
              </div>
              <div className="text-[11px] text-rose-700 font-semibold mt-0.5">
                Melewati batas waktu pengerjaan 7 hari
              </div>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-2xl shadow-xs">
              <div className="flex items-center justify-between text-slate-500 text-xs mb-1">
                <span className="font-bold text-slate-700 uppercase tracking-wider text-[10px]">Tingkat Abandon (% SLA)</span>
                <TrendingUp className="w-4 h-4 text-amber-600" />
              </div>
              <div className="text-2xl font-black text-amber-950 font-mono">
                {monitoringData?.summary?.abandon_rate_pct || 0}%
              </div>
              <div className="text-[11px] text-slate-500 mt-0.5">
                Dari total {monitoringData?.summary?.total_distributed_tickets || 0} tiket terdistribusi
              </div>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-2xl shadow-xs">
              <div className="flex items-center justify-between text-slate-500 text-xs mb-1">
                <span className="font-bold text-slate-700 uppercase tracking-wider text-[10px]">QA Perlu Perhatian</span>
                <Users className="w-4 h-4 text-purple-600" />
              </div>
              <div className="text-sm font-black text-slate-900 truncate mt-1">
                {(() => {
                  const evals = monitoringData?.evaluators || [];
                  const highest = [...evals].sort((a, b) => (b.abandoned_count || 0) - (a.abandoned_count || 0))[0];
                  return (highest && (highest.abandoned_count || 0) > 0) ? `${highest.evaluator_name} (${highest.abandoned_count} tiket)` : 'Nihil (Semua Disiplin)';
                })()}
              </div>
              <div className="text-[11px] text-slate-500 mt-0.5">
                Jumlah abandon terbanyak
              </div>
            </div>

            <div className="corp-card p-3.5 bg-white border border-slate-200 rounded-2xl shadow-xs">
              <div className="flex items-center justify-between text-slate-500 text-xs mb-1">
                <span className="font-bold text-slate-700 uppercase tracking-wider text-[10px]">Status Kedisiplinan Tim</span>
                <ShieldCheck className="w-4 h-4 text-emerald-600" />
              </div>
              <div className="text-2xl font-black font-mono mt-0.5 text-emerald-700">
                {(monitoringData?.summary?.total_abandoned_tickets || 0) === 0 ? '100% DISIPLIN' : 'AUDIT AKTIF'}
              </div>
              <div className="text-[11px] text-slate-500 mt-0.5">
                {(monitoringData?.summary?.total_abandoned_tickets || 0) === 0 ? 'Tidak ada tiket kadaluwarsa' : 'Terdeteksi tiket terlewat batas waktu'}
              </div>
            </div>
          </div>

          {/* 3. Evaluators Discipline & Abandon Tracking Matrix Cards */}
          <div className="bg-white border border-slate-200 rounded-2xl p-4 shadow-xs space-y-3">
            <div className="flex items-center justify-between border-b border-slate-100 pb-2.5">
              <div>
                <h3 className="text-xs font-bold text-slate-900 uppercase tracking-wider">
                  Matriks Kedisiplinan & Penanganan Per QA Evaluator
                </h3>
                <p className="text-[11px] text-slate-500">
                  Ringkasan kuota, penyelesaian, dan tiket yang terbengkalai (&gt; 7 hari)
                </p>
              </div>
              <span className="text-[11px] font-mono font-bold text-slate-600 bg-slate-100 px-2.5 py-1 rounded-lg">
                8 Evaluator Resmi
              </span>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              {(monitoringData?.evaluators || []).map((ev) => {
                const abandonCount = ev.abandoned_count || 0;
                const hasAbandon = abandonCount > 0;
                const isSelected = abandonedQaFilter === ev.evaluator_name;

                return (
                  <div
                    key={ev.evaluator_name}
                    onClick={() => setAbandonedQaFilter(isSelected ? 'all' : ev.evaluator_name)}
                    className={`p-3.5 rounded-2xl border transition-all cursor-pointer ${isSelected
                      ? 'border-rose-500 bg-rose-50/60 ring-2 ring-rose-500/20'
                      : hasAbandon
                        ? 'border-rose-200 bg-rose-50/20 hover:bg-rose-50/40'
                        : 'border-slate-200 bg-white hover:bg-slate-50'
                      }`}
                  >
                    <div className="flex items-center justify-between gap-2 mb-2">
                      <div className="font-black text-xs text-slate-900 truncate" title={ev.evaluator_name}>
                        {ev.evaluator_name}
                      </div>
                      <span className={`px-2 py-0.5 rounded-full text-[9px] font-black uppercase shrink-0 ${hasAbandon
                        ? 'bg-rose-100 text-rose-800 border border-rose-200'
                        : 'bg-emerald-100 text-emerald-800 border border-emerald-200'
                        }`}>
                        {hasAbandon ? `⚠️ ${abandonCount} Abandon` : '✓ Disiplin'}
                      </span>
                    </div>

                    <div className="grid grid-cols-3 gap-1.5 text-center text-[10px] bg-slate-50 p-2 rounded-xl border border-slate-200/70 mb-2">
                      <div>
                        <span className="text-slate-400 block font-medium">Antrean</span>
                        <span className="font-bold text-slate-800 font-mono">{ev.total_bucket || 0}</span>
                      </div>
                      <div>
                        <span className="text-slate-400 block font-medium">Selesai</span>
                        <span className="font-bold text-emerald-700 font-mono">{ev.completed_count || 0}</span>
                      </div>
                      <div>
                        <span className="text-slate-400 block font-medium">Abandon</span>
                        <span className={`font-bold font-mono ${hasAbandon ? 'text-rose-600' : 'text-slate-500'}`}>
                          {abandonCount}
                        </span>
                      </div>
                    </div>

                    <div className="flex items-center justify-between text-[10px]">
                      <span className="text-slate-500">Pencapaian Kuota:</span>
                      <strong className="text-slate-800 font-mono">{ev.achievement_pct || 0}%</strong>
                    </div>
                  </div>
                );
              })}
            </div>
          </div>

          {/* 4. Detailed Table of Abandoned Tickets */}
          <div className="bg-white border border-slate-200 rounded-2xl shadow-xs overflow-hidden">
            {/* Filter Toolbar */}
            <div className="p-3.5 border-b border-slate-200 bg-slate-50/80 flex flex-col md:flex-row md:items-center justify-between gap-3">
              <div className="flex items-center gap-2 flex-wrap">
                <span className="font-bold text-xs text-slate-900 flex items-center gap-1.5">
                  <AlertCircle className="w-4 h-4 text-rose-600" />
                  Daftar Tiket Abandoned (&gt; 7 Hari Tidak Dihandle)
                </span>
                <span className="px-2 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-800 border border-rose-200 font-mono">
                  {(() => {
                    const tickets = monitoringData?.abandoned_tickets || [];
                    const filtered = tickets.filter(t => {
                      const matchQa = abandonedQaFilter === 'all' || t.evaluator_name === abandonedQaFilter;
                      const matchCh = abandonedChannelFilter === 'all' || t.channel === abandonedChannelFilter;
                      const matchSr = !abandonedSearch || t.ticket_id.includes(abandonedSearch) || t.agent_name.toLowerCase().includes(abandonedSearch.toLowerCase()) || t.agent_nik.includes(abandonedSearch);
                      return matchQa && matchCh && matchSr;
                    });
                    return filtered.length;
                  })()} Tiket
                </span>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 w-full md:w-auto">
                <div className="relative">
                  <Search className="w-3.5 h-3.5 absolute left-3 top-2.5 text-slate-400" />
                  <input
                    type="text"
                    placeholder="Cari ID / CSO / NIK..."
                    value={abandonedSearch}
                    onChange={(e) => setAbandonedSearch(e.target.value)}
                    className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:outline-none focus:ring-1 focus:ring-rose-500"
                  />
                </div>

                <CustomSelect
                  value={abandonedQaFilter}
                  onChange={(e) => setAbandonedQaFilter(e.target.value)}
                  options={qaEvaluatorOptions}
                  icon={Users}
                />

                <CustomSelect
                  value={abandonedChannelFilter}
                  onChange={(e) => setAbandonedChannelFilter(e.target.value)}
                  options={CANONICAL_CHANNEL_OPTIONS}
                  icon={Filter}
                />
              </div>
            </div>

            {/* Table Content */}
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs border-collapse min-w-[900px]">
                <thead>
                  <tr className="bg-slate-100 text-slate-700 border-b border-slate-200 uppercase tracking-wider font-bold text-[10px]">
                    <th className="py-2.5 px-3.5">ID Tiket</th>
                    <th className="py-2.5 px-3.5">Evaluator QA</th>
                    <th className="py-2.5 px-3.5">Nama CSO & NIK</th>
                    <th className="py-2.5 px-3.5">Saluran & Kategori</th>
                    <th className="py-2.5 px-3.5">Tgl Ditugaskan</th>
                    <th className="py-2.5 px-3.5">Waktu Abandoned</th>
                    <th className="py-2.5 px-3.5">Durasi Terlewat</th>
                    <th className="py-2.5 px-3.5 text-center">Aksi Supervisor</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {loadingMonitoring && (!monitoringData || !monitoringData.abandoned_tickets) ? (
                    <tr>
                      <td colSpan="8" className="py-12 text-center text-slate-500">
                        <RefreshCw className="w-5 h-5 text-rose-600 animate-spin mx-auto mb-2" />
                        <span className="text-xs font-semibold">Memuat audit tiket abandoned...</span>
                      </td>
                    </tr>
                  ) : (() => {
                    const allAbandons = monitoringData?.abandoned_tickets || [];
                    const filtered = allAbandons.filter(t => {
                      const matchQa = abandonedQaFilter === 'all' || t.evaluator_name === abandonedQaFilter;
                      const matchCh = abandonedChannelFilter === 'all' || t.channel === abandonedChannelFilter;
                      const matchSr = !abandonedSearch || t.ticket_id.includes(abandonedSearch) || t.agent_name.toLowerCase().includes(abandonedSearch.toLowerCase()) || t.agent_nik.includes(abandonedSearch);
                      return matchQa && matchCh && matchSr;
                    });

                    if (filtered.length === 0) {
                      return (
                        <tr>
                          <td colSpan="8" className="py-12 text-center text-slate-400">
                            <CheckCircle2 className="w-8 h-8 text-emerald-500 mx-auto mb-2" />
                            <p className="text-xs font-bold text-slate-700">Tidak ada tiket abandoned yang ditemukan</p>
                            <p className="text-[11px] text-slate-400 mt-0.5">Semua tiket sampling aktif berada dalam batas waktu pengerjaan SLA 7 hari.</p>
                          </td>
                        </tr>
                      );
                    }

                    return filtered.map((t) => {
                      const channelBadge = getChannelBadge(t.channel);
                      const ChannelIcon = channelBadge.icon;

                      return (
                        <tr key={t.id} className="hover:bg-rose-50/30 transition-colors">
                          <td className="py-2.5 px-3.5">
                            <div className="flex items-center gap-1.5">
                              <span className="font-mono font-bold text-slate-900 text-xs">
                                #{t.ticket_id}
                              </span>
                              <button
                                type="button"
                                onClick={() => copyToClipboard(t.ticket_id, t.id)}
                                className="p-1 rounded hover:bg-slate-200 text-slate-400 hover:text-slate-700 transition"
                                title="Salin ID Tiket"
                              >
                                {copiedId === t.id ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
                              </button>
                            </div>
                            <span className="text-[10px] text-slate-400 font-mono block">
                              {t.assignment_type || 'MANDATORY'}
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5">
                            <div className="font-bold text-slate-900 text-xs">{t.evaluator_name}</div>
                            <span className="text-[10px] text-rose-600 font-semibold flex items-center gap-1">
                              <AlertCircle className="w-3 h-3" /> SLA Terlewati
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5">
                            <div className="font-semibold text-slate-900 text-xs">{t.agent_name}</div>
                            <span className="text-[10px] font-mono text-slate-500">NIK: {t.agent_nik}</span>
                          </td>

                          <td className="py-2.5 px-3.5">
                            <div className="flex items-center gap-1.5 mb-0.5">
                              <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold border ${channelBadge.bg}`}>
                                <ChannelIcon className="w-3 h-3" />
                                {channelBadge.label}
                              </span>
                            </div>
                            <span className="text-[10px] text-slate-500 font-medium">
                              {t.category_name}
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5 text-slate-600 text-[11px] font-mono">
                            {t.assigned_date_formatted || '-'}
                          </td>

                          <td className="py-2.5 px-3.5 text-slate-700 text-[11px] font-mono">
                            {t.abandoned_time_display || '-'}
                          </td>

                          <td className="py-2.5 px-3.5">
                            <span className="px-2 py-0.5 rounded-lg text-[10px] font-bold bg-rose-100 text-rose-800 border border-rose-200">
                              {t.days_unhandled || 7} Hari (SLA 7 Hari)
                            </span>
                          </td>

                          <td className="py-2.5 px-3.5 text-center">
                            <div className="flex items-center justify-center gap-1.5">
                              <button
                                type="button"
                                onClick={() => handleReopenAbandoned(t)}
                                disabled={reopeningId === t.id}
                                className="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-300 font-bold text-[11px] flex items-center gap-1 shadow-2xs transition cursor-pointer disabled:opacity-50"
                                title="Buka kembali tiket ke antrean aktif QA"
                              >
                                {reopeningId === t.id ? <RefreshCw className="w-3 h-3 animate-spin" /> : <RotateCcw className="w-3 h-3" />}
                                <span>Reopen</span>
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  setReassignForm({
                                    to_evaluator: '',
                                    reason: 'Reassign tiket abandoned (> 7 hari tidak dikerjakan)',
                                    reassigned_by: 'Supervisor QA'
                                  });
                                  setActionModal({ type: 'reassign', ticket: t });
                                }}
                                className="px-2.5 py-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-800 border border-purple-300 font-bold text-[11px] flex items-center gap-1 shadow-2xs transition cursor-pointer"
                                title="Alihkan tiket ke QA Evaluator lain"
                              >
                                <ArrowRightLeft className="w-3 h-3" />
                                <span>Reassign</span>
                              </button>
                            </div>
                          </td>
                        </tr>
                      );
                    });
                  })()}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}


      {/* =================================================================== */}
      {/* TAB 5: QA WORK READINESS & MONTHLY ROSTER TRACKING (RULE 2) */}
      {/* =================================================================== */}
      {activeTab === 'qa_roster' && (
        <div className="space-y-3 sm:space-y-4 animate-in fade-in duration-200">
          {/* KPI Cards Row - Sleek Responsive Executive Strip */}
          <div className="grid grid-cols-5 gap-1.5 sm:gap-2">
            {/* Total QA */}
            <div className="p-2 sm:p-3 bg-white rounded-xl border border-slate-200/80 shadow-xs flex flex-col justify-between text-center sm:text-left transition">
              <span className="text-[8px] sm:text-[10px] uppercase font-extrabold text-slate-500 truncate block tracking-tight">
                <span className="sm:hidden">Total</span>
                <span className="hidden sm:inline">Total Tim QA</span>
              </span>
              <div className="flex sm:items-baseline justify-center sm:justify-start gap-1 mt-0.5 sm:mt-1">
                <strong className="text-sm sm:text-lg font-black text-slate-900 font-mono">
                  {qaRosterData?.summary?.total_qa_evaluators || 8}
                </strong>
                <span className="hidden sm:inline text-[10.5px] sm:text-xs text-slate-500 font-medium">Evaluator</span>
              </div>
            </div>

            {/* On Duty */}
            <div className="p-2 sm:p-3 bg-emerald-50/70 rounded-xl border border-emerald-200 shadow-xs flex flex-col justify-between text-center sm:text-left transition">
              <span className="text-[8px] sm:text-[10px] uppercase font-extrabold text-emerald-800 truncate block tracking-tight">
                <span className="sm:hidden">🟢 Duty</span>
                <span className="hidden sm:inline">🟢 On Duty (Ready)</span>
              </span>
              <div className="flex sm:items-baseline justify-center sm:justify-start gap-1 mt-0.5 sm:mt-1">
                <strong className="text-sm sm:text-lg font-black text-emerald-800 font-mono">
                  {qaRosterData?.summary?.active_duty_qas_count ?? 0}
                </strong>
                <span className="hidden sm:inline text-[10.5px] sm:text-xs text-emerald-700 font-medium">Aktif</span>
              </div>
            </div>

            {/* Standby */}
            <div className="p-2 sm:p-3 bg-amber-50/70 rounded-xl border border-amber-200 shadow-xs flex flex-col justify-between text-center sm:text-left transition">
              <span className="text-[8px] sm:text-[10px] uppercase font-extrabold text-amber-800 truncate block tracking-tight">
                <span className="sm:hidden">⏳ Standby</span>
                <span className="hidden sm:inline">⏳ Standby (Login)</span>
              </span>
              <div className="flex sm:items-baseline justify-center sm:justify-start gap-1 mt-0.5 sm:mt-1">
                <strong className="text-sm sm:text-lg font-black text-amber-800 font-mono">
                  {qaRosterData?.summary?.standby_qas_count ?? 0}
                </strong>
                <span className="hidden sm:inline text-[10.5px] sm:text-xs text-amber-700 font-medium">Belum Ready</span>
              </div>
            </div>

            {/* End Shift */}
            <div className="p-2 sm:p-3 bg-purple-50/70 rounded-xl border border-purple-200 shadow-xs flex flex-col justify-between text-center sm:text-left transition">
              <span className="text-[8px] sm:text-[10px] uppercase font-extrabold text-purple-800 truncate block tracking-tight">
                <span className="sm:hidden">🏁 End</span>
                <span className="hidden sm:inline">🏁 End Shift</span>
              </span>
              <div className="flex sm:items-baseline justify-center sm:justify-start gap-1 mt-0.5 sm:mt-1">
                <strong className="text-sm sm:text-lg font-black text-purple-800 font-mono">
                  {qaRosterData?.summary?.end_shift_qas_count ?? 0}
                </strong>
                <span className="hidden sm:inline text-[10.5px] sm:text-xs text-purple-700 font-medium">Selesai</span>
              </div>
            </div>

            {/* Off Day / Cuti */}
            <div className="p-2 sm:p-3 bg-slate-100/70 rounded-xl border border-slate-200 shadow-xs flex flex-col justify-between text-center sm:text-left transition">
              <span className="text-[8px] sm:text-[10px] uppercase font-extrabold text-slate-600 truncate block tracking-tight">
                <span className="sm:hidden">⚪ Off</span>
                <span className="hidden sm:inline">⚪ Off Day / Cuti</span>
              </span>
              <div className="flex sm:items-baseline justify-center sm:justify-start gap-1 mt-0.5 sm:mt-1">
                <strong className="text-sm sm:text-lg font-black text-slate-700 font-mono">
                  {qaRosterData?.summary?.off_duty_qas_count ?? 0}
                </strong>
                <span className="hidden sm:inline text-[10.5px] sm:text-xs text-slate-500 font-medium">Bebas SLA</span>
              </div>
            </div>
          </div>

          {/* 2. Roster Views */}
          {loadingRoster ? (
            <div className="bg-white border border-slate-200 rounded-2xl p-12 text-center text-slate-500">
              <RefreshCw className="w-6 h-6 animate-spin text-emerald-600 mx-auto mb-2" />
              <p className="text-xs font-bold text-slate-700">Memuat Jadwal & Kesiapan Roster QA...</p>
            </div>
          ) : rosterViewMode === 'matrix' ? (
            /* Matrix View (Table of Days 1..31) */
            <div className="bg-white border border-slate-200 rounded-2xl shadow-xs overflow-hidden">
              <div className="p-2.5 sm:p-3.5 bg-slate-50/80 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div className="flex items-center justify-between gap-2">
                  <div className="flex items-center gap-1.5">
                    <Calendar className="w-3.5 h-3.5 sm:w-4 sm:h-4 text-emerald-700 shrink-0" />
                    <span className="text-[11.5px] sm:text-xs font-bold text-slate-800">
                      Matriks Hari Kerja Bulanan <span className="hidden sm:inline">(Klik tanggal untuk toggle status QA):</span>
                    </span>
                  </div>
                  {/* Mobile swipe gesture hint badge */}
                  <span className="sm:hidden text-[9px] font-mono font-bold bg-blue-50 text-blue-800 px-1.5 py-0.5 rounded-md border border-blue-200 shrink-0 flex items-center gap-1">
                    <span>👉 Geser 1 - 31</span>
                  </span>
                </div>

                {/* Legend - Sleek horizontally scrollable on mobile */}
                <div className="flex items-center gap-1 sm:gap-1.5 text-[9px] sm:text-[10px] font-bold overflow-x-auto no-scrollbar py-0.5 -mx-1 px-1 sm:mx-0 sm:px-0">
                  <button
                    type="button"
                    onClick={handleExportRosterExcel}
                    className="px-2 py-1 rounded-md bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-bold text-[10px] shadow-2xs flex items-center gap-1 shrink-0 cursor-pointer mr-1"
                    title="Ekspor Jadwal & Kesiapan QA ke Excel"
                  >
                    <Download className="w-3 h-3 text-slate-600" />
                    <span>Ekspor Roster</span>
                  </button>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-emerald-500"></span> Duty (D)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-amber-400"></span> Standby (ST)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-purple-600"></span> End Shift (ES)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-slate-300"></span> Off (O)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-amber-500"></span> Cuti (C)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-rose-500"></span> Sakit (S)</span>
                  <span className="px-1.5 py-0.5 rounded-md bg-white border border-slate-200 shadow-2xs flex items-center gap-1 shrink-0"><span className="w-2 h-2 rounded-full bg-indigo-500"></span> Training (T)</span>
                </div>
              </div>

              <div className="overflow-x-auto scrollbar-thin overscroll-x-contain">
                <table className="w-full text-left text-xs border-collapse">
                  <thead>
                    <tr className="bg-slate-100 text-slate-700 font-bold border-b border-slate-200 text-[10px] sm:text-[11px]">
                      <th className="py-2 px-2 sm:py-2.5 sm:px-3 sticky left-0 bg-slate-100 z-20 min-w-[125px] sm:min-w-[190px] shadow-[2px_0_5px_rgba(0,0,0,0.06)] border-r border-slate-200">
                        Evaluator QA & Shift
                      </th>
                      <th className="py-2 px-1 sm:py-2.5 sm:px-2 text-center min-w-[50px] sm:min-w-[75px]">Hari Kerja</th>
                      <th className="py-2 px-1 sm:py-2.5 sm:px-2 text-center min-w-[50px] sm:min-w-[70px]">Hari Libur</th>
                      {/* Day Columns */}
                      {Array.from({ length: qaRosterData?.days_in_month || 31 }, (_, i) => i + 1).map((day) => {
                        const dateStr = `${selectedMonth}-${String(day).padStart(2, '0')}`;
                        const isToday = dateStr === rosterSelectedDate;
                        return (
                          <th
                            key={day}
                            className={`py-1.5 sm:py-2 px-0.5 text-center font-mono min-w-[28px] sm:min-w-[32px] cursor-pointer hover:bg-slate-200 transition ${isToday ? 'bg-blue-100 text-blue-900 font-black ring-1 ring-blue-400' : ''
                              }`}
                            title={`Tanggal ${day} ${selectedMonth}`}
                          >
                            <span className="block text-[10px] sm:text-[11px]">{day}</span>
                          </th>
                        );
                      })}
                      <th className="py-2 px-2 sm:py-2.5 sm:px-3 text-right min-w-[75px] sm:min-w-[90px]">Tiket Masuk</th>
                      <th className="py-2 px-2 sm:py-2.5 sm:px-3 text-right min-w-[70px] sm:min-w-[90px]">Selesai</th>
                      <th className="py-2 px-2 sm:py-2.5 sm:px-3 text-right min-w-[70px] sm:min-w-[90px]">Progress</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 text-[10px] sm:text-[11px]">
                    {(qaRosterData?.evaluators || []).map((evaluator) => (
                      <tr key={evaluator.evaluator_name} className="hover:bg-slate-50/80 transition">
                        {/* QA Name & Shift */}
                        <td className="py-2 px-2 sm:py-2.5 sm:px-3 sticky left-0 bg-white hover:bg-slate-50 z-20 border-r border-slate-200 font-bold text-slate-900 shadow-[2px_0_5px_rgba(0,0,0,0.06)]">
                          <div className="flex items-center gap-1.5 sm:gap-2">
                            <div className="w-5 h-5 sm:w-6 sm:h-6 rounded-full bg-[#0F2744] text-white flex items-center justify-center text-[9px] sm:text-[10px] font-black shrink-0">
                              {evaluator.avatar_letter || evaluator.evaluator_name.charAt(0)}
                            </div>
                            <div className="min-w-0">
                              <span className="truncate block max-w-[85px] sm:max-w-none text-[10.5px] sm:text-xs">{evaluator.evaluator_name}</span>
                              <span className="text-[8.5px] sm:text-[9px] font-semibold text-slate-400 block">
                                {evaluator.shift === 'Pagi' ? '🌅 Pagi' : evaluator.shift === 'Siang' ? '☀️ Siang' : '🏢 Normal'}
                              </span>
                            </div>
                          </div>
                        </td>

                        {/* Work Days & Off Days */}
                        <td className="py-2 px-1 sm:py-2.5 sm:px-2 text-center font-mono font-bold text-emerald-700 bg-emerald-50/20">
                          <span className="sm:hidden">{evaluator.total_duty_days}H</span>
                          <span className="hidden sm:inline">{evaluator.total_duty_days} Hari</span>
                        </td>
                        <td className="py-2 px-1 sm:py-2.5 sm:px-2 text-center font-mono font-bold text-slate-500 bg-slate-50/30">
                          <span className="sm:hidden">{evaluator.total_off_days}H</span>
                          <span className="hidden sm:inline">{evaluator.total_off_days} Hari</span>
                        </td>

                        {/* 1..31 Day Badges */}
                        {Array.from({ length: qaRosterData?.days_in_month || 31 }, (_, i) => i + 1).map((day) => {
                          const dateStr = `${selectedMonth}-${String(day).padStart(2, '0')}`;
                          const dayInfo = evaluator.daily_matrix?.[dateStr];
                          const status = dayInfo?.status || 'STANDBY';
                          const isUpdating = togglingQaReadiness === evaluator.evaluator_name;

                          let badgeClass = 'bg-emerald-500 text-white hover:bg-emerald-600';
                          let badgeText = 'D';
                          if (status === 'OFF_DAY') {
                            badgeClass = 'bg-slate-200 text-slate-600 hover:bg-slate-300';
                            badgeText = 'O';
                          } else if (status === 'LEAVE') {
                            badgeClass = 'bg-amber-400 text-amber-950 hover:bg-amber-500';
                            badgeText = 'C';
                          } else if (status === 'SICK') {
                            badgeClass = 'bg-rose-500 text-white hover:bg-rose-600';
                            badgeText = 'S';
                          } else if (status === 'TRAINING') {
                            badgeClass = 'bg-indigo-500 text-white hover:bg-indigo-600';
                            badgeText = 'T';
                          } else if (status === 'STANDBY') {
                            badgeClass = 'bg-amber-100 text-amber-900 border border-amber-300 hover:bg-amber-200';
                            badgeText = 'ST';
                          } else if (status === 'END_SHIFT') {
                            badgeClass = 'bg-purple-600 text-white hover:bg-purple-700';
                            badgeText = 'ES';
                          }

                          return (
                            <td key={day} className="py-1 px-0.5 text-center">
                              <button
                                type="button"
                                onClick={() => handleToggleQaReadiness(evaluator.evaluator_name, status, dateStr)}
                                disabled={isUpdating}
                                className={`w-5.5 h-5.5 sm:w-6 sm:h-6 rounded-md font-mono text-[8.5px] sm:text-[9px] font-black transition cursor-pointer flex items-center justify-center mx-auto shadow-2xs ${badgeClass} ${isUpdating ? 'opacity-50' : ''
                                  }`}
                                title={`${evaluator.evaluator_name} - Tgl ${day}: ${status} (Klik untuk toggle Duty / End Shift / Off)`}
                              >
                                {badgeText}
                              </button>
                            </td>
                          );
                        })}

                        {/* Summary Metrics */}
                        <td className="py-2 px-2 sm:py-2.5 sm:px-3 text-right font-mono font-bold text-slate-800">
                          {evaluator.total_distributed}
                        </td>
                        <td className="py-2 px-2 sm:py-2.5 sm:px-3 text-right font-mono font-bold text-emerald-700">
                          {evaluator.total_completed}
                        </td>
                        <td className="py-2 px-2 sm:py-2.5 sm:px-3 text-right">
                          <span className={`px-1.5 sm:px-2 py-0.5 rounded-full text-[9px] sm:text-[10px] font-mono font-bold ${evaluator.completion_rate_pct >= 90
                            ? 'bg-emerald-100 text-emerald-800'
                            : evaluator.completion_rate_pct >= 50
                              ? 'bg-blue-100 text-blue-800'
                              : 'bg-slate-100 text-slate-700'
                            }`}>
                            {evaluator.completion_rate_pct}%
                          </span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          ) : (
            /* Cards View (Detail Per QA dengan Shift Lifecycle & Audit Timestamps) */
            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3.5">
              {(qaRosterData?.evaluators || []).map((evaluator) => {
                const selectedDayMatrix = evaluator.daily_matrix?.[rosterSelectedDate];
                const status = selectedDayMatrix?.status || evaluator.today_status || 'STANDBY';
                const isDuty = (selectedDayMatrix?.is_ready ?? evaluator.today_is_ready) && (status === 'ON_DUTY');
                const isStandby = status === 'STANDBY';
                const isEndShift = status === 'END_SHIFT';
                const isToggling = togglingQaReadiness === evaluator.evaluator_name;
                const shift = selectedDayMatrix?.shift || evaluator.shift || 'Normal';
                const dayTicketsAssigned = selectedDayMatrix?.tickets_assigned || 0;

                return (
                  <div
                    key={evaluator.evaluator_name}
                    className={`corp-card p-4 rounded-2xl border transition shadow-xs flex flex-col justify-between gap-3 ${isDuty
                      ? 'bg-white border-emerald-300 ring-1 ring-emerald-500/15'
                      : isStandby
                        ? 'bg-amber-50/30 border-amber-300 ring-1 ring-amber-500/10'
                        : isEndShift
                          ? 'bg-purple-50/30 border-purple-300 ring-1 ring-purple-500/10'
                          : status === 'LEAVE'
                            ? 'bg-amber-50/40 border-amber-300'
                            : status === 'SICK'
                              ? 'bg-rose-50/40 border-rose-300'
                              : 'bg-slate-50 border-slate-300 opacity-95'
                      }`}
                  >
                    <div className="space-y-2.5">
                      {/* QA Identity & Status Badges */}
                      <div className="flex items-start justify-between gap-2">
                        <div className="flex items-center gap-2.5 min-w-0">
                          <div className={`w-10 h-10 rounded-xl flex items-center justify-center font-black text-xs shrink-0 shadow-2xs ${isDuty
                            ? 'bg-emerald-700 text-white'
                            : isStandby
                              ? 'bg-amber-500 text-slate-950'
                              : isEndShift
                                ? 'bg-purple-700 text-white'
                                : 'bg-slate-200 text-slate-700'
                            }`}>
                            {evaluator.avatar_letter || evaluator.evaluator_name.charAt(0)}
                          </div>
                          <div className="min-w-0">
                            <h4 className="text-xs font-extrabold text-slate-900 truncate">
                              {evaluator.evaluator_name}
                            </h4>
                            <div className="flex items-center gap-1.5 flex-wrap mt-0.5">
                              {/* Shift Badge */}
                              <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-700 border border-slate-200 flex items-center gap-1">
                                {shift === 'Pagi' ? <Sun className="w-2.5 h-2.5 text-amber-500" /> : shift === 'Siang' ? <Moon className="w-2.5 h-2.5 text-indigo-500" /> : <Clock className="w-2.5 h-2.5 text-slate-500" />}
                                <span>{shift === 'Pagi' ? 'Pagi' : shift === 'Siang' ? 'Siang' : 'Normal'}</span>
                              </span>

                              {/* Status Badge */}
                              <span className={`inline-flex items-center gap-1 text-[9.5px] font-bold px-2 py-0.5 rounded-full ${isDuty
                                ? 'bg-emerald-100 text-emerald-800'
                                : isStandby
                                  ? 'bg-amber-100 text-amber-900'
                                  : isEndShift
                                    ? 'bg-purple-100 text-purple-900'
                                    : status === 'LEAVE'
                                      ? 'bg-amber-100 text-amber-900'
                                      : status === 'SICK'
                                        ? 'bg-rose-100 text-rose-900'
                                        : 'bg-slate-200 text-slate-700'
                                }`}>
                                <span className={`w-1.5 h-1.5 rounded-full ${isDuty ? 'bg-emerald-500 animate-pulse' : isStandby ? 'bg-amber-500' : isEndShift ? 'bg-purple-600' : 'bg-slate-400'}`}></span>
                                {isDuty ? 'ON DUTY' : isStandby ? 'STANDBY' : isEndShift ? 'END SHIFT' : status}
                              </span>
                            </div>
                          </div>
                        </div>

                        {/* Interactive Main Duty Toggle */}
                        <button
                          type="button"
                          onClick={() => handleToggleQaReadiness(evaluator.evaluator_name, evaluator.today_status, rosterSelectedDate)}
                          disabled={isToggling}
                          className={`p-1.5 px-2 rounded-xl border transition cursor-pointer flex items-center gap-1 text-[10.5px] font-bold shadow-2xs active:scale-95 ${isDuty
                            ? 'bg-emerald-600 text-white border-emerald-700 hover:bg-emerald-700'
                            : isEndShift
                              ? 'bg-purple-600 text-white border-purple-700 hover:bg-purple-700'
                              : isStandby
                                ? 'bg-amber-500 text-slate-950 border-amber-600 hover:bg-amber-600'
                                : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-100'
                            } disabled:opacity-50`}
                          title={isDuty ? 'Klik untuk End Shift' : isEndShift ? 'Klik untuk Off Day' : 'Klik untuk Ready (On Duty)'}
                        >
                          {isToggling ? (
                            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                          ) : isDuty ? (
                            <ToggleRight className="w-4 h-4" />
                          ) : (
                            <ToggleLeft className="w-4 h-4" />
                          )}
                          <span>{isDuty ? 'DUTY' : isEndShift ? 'END' : isStandby ? 'READY?' : 'OFF'}</span>
                        </button>
                      </div>

                      {/* Shift Audit Timestamps Strip for Supervisor */}
                      <div className="p-2 rounded-xl bg-slate-50/90 border border-slate-200 text-[10px] space-y-1">
                        <div className="flex items-center justify-between text-slate-600">
                          <span className="flex items-center gap-1 font-semibold">
                            <span>🔑</span> Login:
                          </span>
                          <span className="font-mono font-bold text-slate-900">
                            {selectedDayMatrix?.login_time || evaluator.login_time ? `${selectedDayMatrix?.login_time || evaluator.login_time} WIB` : '-'}
                          </span>
                        </div>
                        <div className="flex items-center justify-between text-slate-600">
                          <span className="flex items-center gap-1 font-semibold">
                            <span>🟢</span> Ready (On Duty):
                          </span>
                          <span className="font-mono font-bold text-emerald-700">
                            {selectedDayMatrix?.ready_time || evaluator.ready_time ? `${selectedDayMatrix?.ready_time || evaluator.ready_time} WIB` : '-'}
                          </span>
                        </div>
                        <div className="flex items-center justify-between text-slate-600">
                          <span className="flex items-center gap-1 font-semibold">
                            <span>🏁</span> End Shift:
                          </span>
                          <span className="font-mono font-bold text-purple-700">
                            {selectedDayMatrix?.end_shift_time || evaluator.end_shift_time ? `${selectedDayMatrix?.end_shift_time || evaluator.end_shift_time} WIB` : '-'}
                          </span>
                        </div>
                      </div>

                      {/* Quick Status Setter Segment (Duty / Standby / End Shift / Off / Cuti) */}
                      <div className="pt-2 border-t border-slate-200/80">
                        <span className="text-[10px] font-bold text-slate-400 block mb-1">Set Status Cepat:</span>
                        <div className="grid grid-cols-5 gap-1">
                          <button
                            type="button"
                            disabled={isToggling}
                            onClick={() => handleSetSpecificQaStatus(evaluator.evaluator_name, 'ON_DUTY', rosterSelectedDate, 'On Duty Bertugas')}
                            className={`py-1 text-[9px] font-bold rounded-lg border transition text-center cursor-pointer ${isDuty ? 'bg-emerald-600 text-white border-emerald-700' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
                            title="Set Ready / On Duty (JIT Auto-Pull)"
                          >
                            Duty
                          </button>
                          <button
                            type="button"
                            disabled={isToggling}
                            onClick={() => handleSetSpecificQaStatus(evaluator.evaluator_name, 'STANDBY', rosterSelectedDate, 'Standby Login')}
                            className={`py-1 text-[9px] font-bold rounded-lg border transition text-center cursor-pointer ${isStandby ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
                            title="Set Standby (Baru Login)"
                          >
                            Standby
                          </button>
                          <button
                            type="button"
                            disabled={isToggling}
                            onClick={() => handleSetSpecificQaStatus(evaluator.evaluator_name, 'END_SHIFT', rosterSelectedDate, 'Shift Selesai (End Shift)')}
                            className={`py-1 text-[9px] font-bold rounded-lg border transition text-center cursor-pointer ${isEndShift ? 'bg-purple-600 text-white border-purple-700' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
                            title="Set Selesai Shift"
                          >
                            End
                          </button>
                          <button
                            type="button"
                            disabled={isToggling}
                            onClick={() => handleSetSpecificQaStatus(evaluator.evaluator_name, 'OFF_DAY', rosterSelectedDate, 'Libur / Off Day')}
                            className={`py-1 text-[9px] font-bold rounded-lg border transition text-center cursor-pointer ${status === 'OFF_DAY' ? 'bg-slate-700 text-white border-slate-800' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
                            title="Set Off Day"
                          >
                            Off
                          </button>
                          <button
                            type="button"
                            disabled={isToggling}
                            onClick={() => handleSetSpecificQaStatus(evaluator.evaluator_name, 'LEAVE', rosterSelectedDate, 'Cuti / Izin Kerja')}
                            className={`py-1 text-[9px] font-bold rounded-lg border transition text-center cursor-pointer ${status === 'LEAVE' ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
                            title="Set Cuti"
                          >
                            Cuti
                          </button>
                        </div>
                      </div>
                    </div>

                    {/* Footer Metrics */}
                    <div className="space-y-1.5 pt-2 border-t border-slate-200 text-[11px]">
                      <div className="flex items-center justify-between">
                        <span className="text-slate-500">Tiket Hari Ini ({rosterSelectedDate}):</span>
                        <strong className={`font-mono ${(selectedDayMatrix?.tickets_assigned || 0) >= (bucketData?.stats?.single_daily_target || dailyTotalPerQa || 20) ? 'text-emerald-700 font-bold' : (selectedDayMatrix?.tickets_assigned || 0) > 0 ? 'text-blue-700 font-bold' : 'text-slate-500'}`}>
                          {selectedDayMatrix?.tickets_assigned || 0} / {bucketData?.stats?.single_daily_target || dailyTotalPerQa || 20} Tiket
                        </strong>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-slate-500">Total Masuk (Bulan Ini):</span>
                        <strong className="text-slate-900 font-mono">{evaluator.total_distributed} Tiket</strong>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-slate-500">Hari Kerja Bulanan:</span>
                        <strong className="text-slate-900 font-mono">{evaluator.total_duty_days} Hari</strong>
                      </div>
                      <div className="flex items-center justify-between">
                        <span className="text-slate-500">Penyelesaian:</span>
                        <strong className="text-emerald-700 font-mono">{evaluator.total_completed} Selesai ({evaluator.completion_rate_pct}%)</strong>
                      </div>
                    </div>
                  </div>
                );
              })}
            </div>
          )}
        </div>
      )}

      {/* =================================================================== */}
      {/* MODALS - OPTIMIZED FOR ANDROID WEBVIEW / MOBILE TOUCH */}
      {/* 1. Modal Import, 3-Slot Upload & Eliminasi (iCRM Non-Digilive + iChat Digilive All + Bad Rating iChat) */}
      {importModalOpen && createPortal(
        <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
          <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-4xl w-full max-h-[94dvh] sm:max-h-[92vh] shadow-2xl border border-slate-200 flex flex-col overflow-hidden">
            {/* Modal Header */}
            <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
              <div className="flex items-center gap-3">
                <div className="w-9 h-9 rounded-xl bg-slate-100 flex items-center justify-center text-slate-700 shrink-0">
                  <FileSpreadsheet className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="font-semibold text-slate-900 text-sm sm:text-base">
                    Setor &amp; Pemrosesan Tiket 2027 (iCRM &amp; iChat)
                  </h3>
                  <p className="text-xs text-slate-500 mt-0.5">
                    iCRM untuk Non-Digilive • iChat untuk Digilive All (I-Chat, Layanan DM, Comment IG, Google Play) + Bad Rating iChat &amp; Real Monit.
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setImportModalOpen(false)}
                disabled={importing}
                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer disabled:opacity-40 transition"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Modal Body (Scrollable) */}
            <div className="p-4 sm:p-5 overflow-y-auto space-y-3 flex-1">

              {/* Hidden File Inputs */}
              <input
                ref={icrmFileInputRef}
                type="file"
                accept=".xlsx, .xls, .csv"
                onClick={(e) => { e.target.value = null; }}
                onChange={(e) => e.target.files?.[0] && handleIcrmFile(e.target.files[0])}
                className="hidden"
              />
              <input
                ref={ichatFileInputRef}
                type="file"
                accept=".xlsx, .xls, .csv"
                onClick={(e) => { e.target.value = null; }}
                onChange={(e) => e.target.files?.[0] && handleIchatFile(e.target.files[0])}
                className="hidden"
              />

              {/* Unified Drag-and-Drop Area */}
              <div
                onDragOver={handleDragOver}
                onDragEnter={handleDragEnter}
                onDragLeave={handleDragLeave}
                onDrop={handleDrop}
                onClick={() => fileInputRef.current?.click()}
                className={`py-4 px-4 rounded-xl border border-dashed transition-all cursor-pointer text-center ${isDragging
                  ? 'border-blue-500 bg-blue-50/40'
                  : 'border-slate-300 hover:border-slate-400 bg-slate-50/50 hover:bg-slate-50'
                  }`}
              >
                <input
                  ref={fileInputRef}
                  type="file"
                  multiple
                  accept=".xlsx, .xls, .csv"
                  onChange={handleFileChange}
                  className="hidden"
                />
                <Upload className="w-4 h-4 mx-auto mb-1 text-slate-400" />
                <p className="text-xs font-semibold text-slate-700">
                  Tarik &amp; lepas berkas ke sini, atau <span className="text-blue-600 underline">pilih dari perangkat</span>
                </p>
                <p className="text-[11px] text-slate-400 mt-0.5">
                  Format .xlsx, .xls, atau .csv (Ticket iCRM Non-Digilive &amp; Ticket iChat Digilive All)
                </p>
              </div>

              {/* Structured 2-Slot Kelengkapan Berkas List (Bad Rating diambil via Monitoring Bad Rating Spreadsheet) */}
              {(() => {
                const uploadedFilesCount = [icrmFile, ichatFile].filter(Boolean).length;
                const uploadPercent = Math.round((uploadedFilesCount / 2) * 100);

                const slotItems = [
                  {
                    slotNum: 1,
                    title: 'Ticket iCRM (Non-Digilive)',
                    desc: 'ListTicketingRetail — Inbound, Email, Outbound Call (Tanpa Back Office)',
                    file: icrmFile,
                    fileName: icrmFileName,
                    fileSizeText: icrmFileSizeText,
                    rows: icrmRows,
                    inputRef: icrmFileInputRef,
                    onRemove: () => {
                      setIcrmFile(null);
                      setIcrmFileName('');
                      setIcrmFileSizeText('');
                      setIcrmRows([]);
                      executeTriMatching([], ichatRows, [], realMonitEliminationKeys);
                    }
                  },
                  {
                    slotNum: 2,
                    title: 'Ticket iChat (Digilive All)',
                    desc: 'report-conversation — I-Chat, Layanan DM, Comment Instagram, Google Play',
                    file: ichatFile,
                    fileName: ichatFileName,
                    fileSizeText: ichatFileSizeText,
                    rows: ichatRows,
                    inputRef: ichatFileInputRef,
                    onRemove: () => {
                      setIchatFile(null);
                      setIchatFileName('');
                      setIchatFileSizeText('');
                      setIchatRows([]);
                      executeTriMatching(icrmRows, [], [], realMonitEliminationKeys);
                    }
                  }
                ];

                return (
                  <div className="border border-slate-200 rounded-xl bg-white overflow-hidden shadow-2xs">
                    <div className="px-4 py-2 bg-slate-50 border-b border-slate-200 flex items-center justify-between text-xs">
                      <div className="flex items-center gap-2">
                        <span className="font-semibold text-slate-800">Daftar Berkas Tarikan 2027</span>
                        <span className="text-slate-400">•</span>
                        <span className="text-slate-500 font-medium">{uploadedFilesCount} dari 2 berkas terunggah</span>
                      </div>
                      {uploadedFilesCount > 0 && (
                        <div className="flex items-center gap-2">
                          <span className="text-[11px] text-slate-500 font-semibold">{uploadPercent}%</span>
                          <div className="w-16 h-1.5 bg-slate-200 rounded-full overflow-hidden">
                            <div
                              className="h-full bg-slate-800 rounded-full transition-all duration-300"
                              style={{ width: `${uploadPercent}%` }}
                            />
                          </div>
                        </div>
                      )}
                    </div>

                    <div className="divide-y divide-slate-100 text-xs">
                      {slotItems.map((slot) => (
                        <div key={slot.slotNum} className="p-3 sm:px-4 sm:py-2.5 flex items-center justify-between gap-3 hover:bg-slate-50/60 transition">
                          <div className="flex items-center gap-3 min-w-0">
                            <div className={`w-5 h-5 rounded-md flex items-center justify-center shrink-0 border ${slot.file ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-slate-50 border-slate-200 text-slate-400'
                              }`}>
                              {slot.file ? <Check className="w-3 h-3 text-emerald-600" /> : <div className="w-1.5 h-1.5 rounded-full bg-slate-300" />}
                            </div>
                            <div className="min-w-0">
                              <span className="font-semibold text-slate-900 truncate block text-xs">{slot.title}</span>
                              {slot.file ? (
                                <p className="text-[11px] text-slate-500 truncate mt-0.5">
                                  <span className="font-medium text-slate-800">{slot.fileName}</span> • {slot.fileSizeText} • <span className="text-slate-700 font-medium">{slot.rows.length.toLocaleString('id-ID')} baris</span>
                                </p>
                              ) : (
                                <p className="text-[11px] text-slate-400 truncate mt-0.5">{slot.desc}</p>
                              )}
                            </div>
                          </div>

                          <div className="flex items-center gap-1.5 shrink-0">
                            {slot.file ? (
                              <>
                                <button
                                  type="button"
                                  onClick={() => slot.inputRef.current?.click()}
                                  className="px-2.5 py-1 rounded-md text-slate-600 hover:text-slate-900 hover:bg-slate-100 text-[11px] font-semibold cursor-pointer transition"
                                >
                                  Ganti
                                </button>
                                <button
                                  type="button"
                                  onClick={slot.onRemove}
                                  className="p-1 rounded-md text-slate-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer transition"
                                  title="Hapus berkas"
                                >
                                  <Trash2 className="w-3.5 h-3.5" />
                                </button>
                              </>
                            ) : (
                              <button
                                type="button"
                                onClick={() => slot.inputRef.current?.click()}
                                className="px-2.5 py-1 rounded-lg bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-[11px] font-semibold cursor-pointer shadow-2xs transition flex items-center gap-1"
                              >
                                <Upload className="w-3 h-3 text-slate-400" />
                                <span>Pilih File</span>
                              </button>
                            )}
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                );
              })()}

              {/* Matching & Elimination KPI Strip (Clean Cards — Bad Rating diolah via Monitoring Bad Rating Sheet) */}
              {(icrmFile || ichatFile) && (
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2 text-xs">
                  <div className="p-2.5 bg-slate-50 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider block">iCRM Non-Digilive</span>
                    <div className="text-sm font-black text-slate-900 mt-0.5">{matchingResult.otherChannelsCount.toLocaleString('id-ID')}</div>
                    <span className="text-[9.5px] text-slate-400">Dari {matchingResult.totalIcrm.toLocaleString('id-ID')} baris iCRM</span>
                  </div>

                  <div className="p-2.5 bg-emerald-50/70 rounded-xl border border-emerald-200">
                    <span className="text-[10px] font-bold text-emerald-800 uppercase tracking-wider block">iChat Digilive All</span>
                    <div className="text-sm font-black text-emerald-950 mt-0.5">{matchingResult.ichatPelangganCount.toLocaleString('id-ID')}</div>
                    <span className="text-[9px] text-emerald-800 block truncate" title="I-Chat • Layanan DM • Comment IG • Google Play">
                      I:{matchingResult.ichatSubServiceCounts?.['I-Chat'] || 0} DM:{matchingResult.ichatSubServiceCounts?.['Layanan DM'] || 0} C:{matchingResult.ichatSubServiceCounts?.['Comment Instagram'] || 0} GP:{matchingResult.ichatSubServiceCounts?.['Google Play'] || 0}
                    </span>
                  </div>

                  <div className="p-2.5 bg-slate-50 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider block">Bad Rating iChat</span>
                    <div className="text-sm font-black text-slate-900 mt-0.5">{matchingResult.eliminatedBadRatingCount.toLocaleString('id-ID')}</div>
                    <span className="text-[9.5px] text-slate-400">Dieliminasi</span>
                  </div>

                  <div className="p-2.5 bg-slate-50 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-slate-500 uppercase tracking-wider block">Real Monit</span>
                    <div className="text-sm font-black text-slate-900 mt-0.5">{matchingResult.eliminatedRealMonitCount.toLocaleString('id-ID')}</div>
                    <span className="text-[9.5px] text-slate-400">Dieliminasi</span>
                  </div>

                  <div className="p-2.5 bg-slate-50 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-amber-700 uppercase tracking-wider block">Alarm / Tgl ≥ Ini</span>
                    <div className="text-sm font-black text-amber-800 mt-0.5">
                      {(matchingResult.eliminatedAlarmCount + matchingResult.eliminatedSameDayOrFutureCount).toLocaleString('id-ID')}
                    </div>
                    <span className="text-[9.5px] text-amber-600 font-semibold">NGAOSS &amp; Non H-1</span>
                  </div>

                  <div className="p-2.5 bg-blue-50/70 rounded-xl border border-blue-200">
                    <span className="text-[10px] font-bold text-blue-800 uppercase tracking-wider block">Siap Injeksi</span>
                    <div className="text-sm font-black text-blue-950 mt-0.5">{(matchingResult.sopBalanced?.length || 0).toLocaleString('id-ID')}</div>
                    <span className="text-[9.5px] text-blue-700 font-semibold">Siap Distribusi 2027</span>
                  </div>
                </div>
              )}

              {/* Review & Preview Tab Table */}
              {(matchingResult.matched.length > 0 || matchingResult.unmatchedSmg.length > 0 || matchingResult.nonSmgRows.length > 0 || matchingResult.noResponseRows.length > 0 || matchingResult.eliminatedBadRatingCount > 0 || matchingResult.eliminatedRealMonitCount > 0 || matchingResult.eliminatedAlarmCount > 0 || matchingResult.eliminatedSameDayOrFutureCount > 0) && (
                <div className="space-y-2.5 p-3.5 bg-slate-50/80 rounded-2xl border border-slate-200">
                  {/* Table Toolbar */}
                  <div className="space-y-2.5">
                    {/* Top Row: Primary Data Tabs & Search Input */}
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                      {/* Primary Dataset Navigation */}
                      <div className="flex items-center gap-1.5 overflow-x-auto pb-1 sm:pb-0 scrollbar-none">
                        <button
                          type="button"
                          onClick={() => setPreviewFilterTab('sop_balanced')}
                          className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap shadow-2xs ${previewFilterTab === 'sop_balanced'
                            ? 'bg-slate-900 text-white ring-1 ring-slate-900'
                            : 'bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-900 border border-slate-200'
                            }`}
                        >
                          <span>🎯 Pool Siap Distribusi</span>
                          <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'sop_balanced'
                            ? 'bg-emerald-500 text-white'
                            : 'bg-slate-100 text-slate-600'
                            }`}>
                            {(matchingResult.sopBalanced?.length || 0).toLocaleString('id-ID')}
                          </span>
                        </button>

                        <button
                          type="button"
                          onClick={() => setPreviewFilterTab('matched')}
                          className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap ${previewFilterTab === 'matched'
                            ? 'bg-slate-800 text-white shadow-xs'
                            : 'bg-white text-slate-700 hover:bg-slate-100 border border-slate-200'
                            }`}
                        >
                          <span>Semua Valid</span>
                          <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'matched' ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-600'
                            }`}>
                            {matchingResult.matched.length.toLocaleString('id-ID')}
                          </span>
                        </button>

                        <button
                          type="button"
                          onClick={() => setPreviewFilterTab('unmatched')}
                          className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap ${previewFilterTab === 'unmatched'
                            ? 'bg-slate-800 text-white shadow-xs'
                            : 'bg-white text-slate-700 hover:bg-slate-100 border border-slate-200'
                            }`}
                        >
                          <span>Dikecualikan (BO/Dialihkan)</span>
                          <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'unmatched' ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-600'
                            }`}>
                            {matchingResult.unmatchedSmg.length.toLocaleString('id-ID')}
                          </span>
                        </button>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('non_smg')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap ${previewFilterTab === 'non_smg'
                                  ? 'bg-slate-800 text-white shadow-xs'
                                  : 'bg-white text-slate-700 hover:bg-slate-100 border border-slate-200'
                                  }`}
                              >
                                <span>Non-SMG</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'non_smg' ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-600'
                                  }`}>
                                  {matchingResult.nonSmgCount.toLocaleString('id-ID')}
                                </span>
                              </button>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('no_response')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap ${previewFilterTab === 'no_response'
                                  ? 'bg-slate-800 text-white shadow-xs'
                                  : 'bg-white text-slate-700 hover:bg-slate-100 border border-slate-200'
                                  }`}
                              >
                                <span>No Respon</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'no_response' ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-600'
                                  }`}>
                                  {matchingResult.noResponseCount.toLocaleString('id-ID')}
                                </span>
                              </button>

                              {(matchingResult.weakMatchCount > 0 || matchingResult.conflictCount > 0) && (
                                <button
                                  type="button"
                                  onClick={() => setPreviewFilterTab('weak_or_conflict')}
                                  className={`inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition-all cursor-pointer whitespace-nowrap ${previewFilterTab === 'weak_or_conflict'
                                    ? 'bg-amber-700 text-white shadow-xs'
                                    : 'bg-amber-50 text-amber-800 hover:bg-amber-100 border border-amber-200'
                                    }`}
                                  title="Tiket dengan status WEAK (fallback CSO/IDPEL) atau CONFLICT (ditolak karena beda CSO/IDPEL)"
                                >
                                  <span>Cek Ulang / Conflict</span>
                                  <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'weak_or_conflict' ? 'bg-amber-900 text-amber-100' : 'bg-amber-200/80 text-amber-900'
                                    }`}>
                                    {((matchingResult.weakMatchCount || 0) + (matchingResult.conflictCount || 0)).toLocaleString('id-ID')}
                                  </span>
                                </button>
                              )}
                            </div>

                            {/* Search Box - Aligned to the Right */}
                            <div className="relative shrink-0 w-full sm:w-56">
                              <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
                              <input
                                type="text"
                                placeholder="Cari tiket / agent / idpel..."
                                value={previewSearchTerm}
                                onChange={(e) => setPreviewSearchTerm(e.target.value)}
                                className="w-full pl-8 pr-3 py-1.5 bg-white border border-slate-200 rounded-lg text-xs focus:ring-2 focus:ring-slate-900/10 focus:border-slate-400 focus:outline-hidden transition"
                              />
                            </div>
                          </div>

                          {/* Bottom Sub-Row: Audit Eliminasi & Status Description */}
                          <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/80 text-xs">
                            {/* Left: Elimination Tabs */}
                            <div className="flex items-center gap-1.5 flex-wrap">
                              <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider flex items-center gap-1 mr-1">
                                <ShieldAlert className="w-3.5 h-3.5 text-amber-500" />
                                Audit Eliminasi:
                              </span>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('eliminated_bad_rating')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold transition cursor-pointer ${previewFilterTab === 'eliminated_bad_rating'
                                  ? 'bg-amber-700 text-white shadow-xs'
                                  : 'bg-amber-50/80 text-amber-800 hover:bg-amber-100 border border-amber-200/90'
                                  }`}
                              >
                                <span className={`w-1.5 h-1.5 rounded-full ${previewFilterTab === 'eliminated_bad_rating' ? 'bg-amber-300' : 'bg-amber-500'}`} />
                                <span>Bad Rating (CSAT 1 - 2)</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'eliminated_bad_rating' ? 'bg-amber-800 text-amber-100' : 'bg-amber-200/80 text-amber-900'
                                  }`}>
                                  {matchingResult.eliminatedBadRatingCount.toLocaleString('id-ID')}
                                </span>
                              </button>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('eliminated_real_monit')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold transition cursor-pointer ${previewFilterTab === 'eliminated_real_monit'
                                  ? 'bg-indigo-700 text-white shadow-xs'
                                  : 'bg-indigo-50/80 text-indigo-800 hover:bg-indigo-100 border border-indigo-200/90'
                                  }`}
                              >
                                <span className={`w-1.5 h-1.5 rounded-full ${previewFilterTab === 'eliminated_real_monit' ? 'bg-indigo-300' : 'bg-indigo-500'}`} />
                                <span>Real Monitoring</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'eliminated_real_monit' ? 'bg-indigo-800 text-indigo-100' : 'bg-indigo-200/80 text-indigo-900'
                                  }`}>
                                  {matchingResult.eliminatedRealMonitCount.toLocaleString('id-ID')}
                                </span>
                              </button>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('eliminated_alarm')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold transition cursor-pointer ${previewFilterTab === 'eliminated_alarm'
                                  ? 'bg-rose-700 text-white shadow-xs'
                                  : 'bg-rose-50/80 text-rose-800 hover:bg-rose-100 border border-rose-200/90'
                                  }`}
                              >
                                <span className={`w-1.5 h-1.5 rounded-full ${previewFilterTab === 'eliminated_alarm' ? 'bg-rose-300' : 'bg-rose-500'}`} />
                                <span>Non-CSO / NGAOSS (A...)</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'eliminated_alarm' ? 'bg-rose-800 text-rose-100' : 'bg-rose-200/80 text-rose-900'
                                  }`}>
                                  {matchingResult.eliminatedAlarmCount.toLocaleString('id-ID')}
                                </span>
                              </button>

                              <button
                                type="button"
                                onClick={() => setPreviewFilterTab('eliminated_date')}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold transition cursor-pointer ${previewFilterTab === 'eliminated_date'
                                  ? 'bg-amber-800 text-white shadow-xs'
                                  : 'bg-amber-50/80 text-amber-800 hover:bg-amber-100 border border-amber-300'
                                  }`}
                              >
                                <span className={`w-1.5 h-1.5 rounded-full ${previewFilterTab === 'eliminated_date' ? 'bg-amber-300' : 'bg-amber-600'}`} />
                                <span>Tgl ≥ Hari Ini</span>
                                <span className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${previewFilterTab === 'eliminated_date' ? 'bg-amber-900 text-amber-100' : 'bg-amber-200/80 text-amber-900'
                                  }`}>
                                  {matchingResult.eliminatedSameDayOrFutureCount.toLocaleString('id-ID')}
                                </span>
                              </button>
                            </div>

                            {/* Right: Current Active Context Label */}
                            <div className="text-[11px] text-slate-500 font-medium">
                              {previewFilterTab === 'sop_balanced' && (
                                <span className="text-emerald-700 font-semibold flex items-center gap-1">
                                  <CheckCircle2 className="w-3.5 h-3.5" />
                                  Siap Injeksi Pool Bersama (iCRM Non-Digilive &amp; iChat Digilive All)
                                </span>
                              )}
                              {previewFilterTab === 'eliminated_bad_rating' && (
                                <span className="text-amber-700 font-semibold">
                                  ⚠️ Dieliminasi dari Sampling (Sudah Disampling QA / Non-Pelayanan CSO)
                                </span>
                              )}
                              {previewFilterTab === 'eliminated_real_monit' && (
                                <span className="text-indigo-700 font-semibold">
                                  👁️ Dieliminasi dari Sampling karena sudah diobservasi Real Monitoring
                                </span>
                              )}
                              {previewFilterTab === 'eliminated_alarm' && (
                                <span className="text-rose-700 font-semibold">
                                  🚨 Dieliminasi dari Sampling: Tiket NGAOSS/Alarm iCRM / Bot tidak di-handle oleh CSO
                                </span>
                              )}
                              {previewFilterTab === 'eliminated_date' && (
                                <span className="text-amber-800 font-semibold">
                                  📅 Dieliminasi dari Sampling: Tanggal transaksi bertanggal sama atau melebihi hari sampling ({dailyTargetDate}) - Wajib H-1 atau sebelumnya
                                </span>
                              )}
                              {previewFilterTab === 'matched' && (
                                <span>Menampilkan seluruh tiket yang berhasil dipasangkan</span>
                              )}
                              {previewFilterTab === 'unmatched' && (
                                <span className="text-slate-500">Tiket SMG iCRM tanpa interaksi Live Chat</span>
                              )}
                              {previewFilterTab === 'non_smg' && (
                                <span className="text-slate-500">Tiket non-SMG dari iCRM</span>
                              )}
                              {previewFilterTab === 'no_response' && (
                                <span className="text-rose-600 font-medium">Tiket pelanggan tidak merespons (No Respon)</span>
                              )}
                              {previewFilterTab === 'weak_or_conflict' && (
                                <span className="text-amber-800 font-semibold">
                                  ⚠️ Audit Confidence Matching: EXACT ({matchingResult.exactMatchCount || 0}) • WEAK ({matchingResult.weakMatchCount || 0}) • CONFLICT ({matchingResult.conflictCount || 0})
                                </span>
                              )}
                            </div>
                          </div>

                          {/* Paket D: Ringkasan Validasi & Highlight Filter iChat / Omni / Confidence Sebelum Injeksi */}
                          <div className="flex items-center justify-between gap-2 flex-wrap text-[10px] pt-0.5">
                            <div className="flex items-center gap-1.5 flex-wrap">
                              <button
                                type="button"
                                onClick={() => {
                                  const next = previewBakuFilter === 'ICHAT' ? 'ALL' : 'ICHAT';
                                  setPreviewBakuFilter(next);
                                  setPreviewRowLimit(100);
                                  if (next === 'ICHAT' && previewFilterTab === 'sop_balanced' && (matchingResult.ichatPelangganCount || 0) > 0) {
                                    setPreviewFilterTab('matched');
                                  }
                                }}
                                className={`px-2.5 py-1 rounded-md border font-bold transition cursor-pointer flex items-center gap-1 ${previewBakuFilter === 'ICHAT'
                                  ? 'bg-emerald-600 text-white border-emerald-700 shadow-xs ring-2 ring-emerald-300'
                                  : 'bg-emerald-50 text-emerald-800 border-emerald-300 hover:bg-emerald-100'
                                  }`}
                                title="Filter & tampilkan seluruh tiket iChat Digilive All (4 sub-layanan)"
                              >
                                <span className={`w-1.5 h-1.5 rounded-full ${previewBakuFilter === 'ICHAT' ? 'bg-white' : 'bg-emerald-500 animate-pulse'}`} />
                                <span>Tiket iChat: {matchingResult.ichatPelangganCount.toLocaleString('id-ID')}</span>
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  setPreviewBakuFilter(prev => prev === 'ICRM' ? 'ALL' : 'ICRM');
                                  setPreviewRowLimit(100);
                                }}
                                className={`px-2 py-1 rounded-md border font-bold transition cursor-pointer ${previewBakuFilter === 'ICRM'
                                  ? 'bg-blue-600 text-white border-blue-700 shadow-xs'
                                  : 'bg-blue-50 text-blue-800 border-blue-200 hover:bg-blue-100'
                                  }`}
                                title="Filter hanya tiket non-Digilive iCRM"
                              >
                                iCRM Lain: {(matchingResult.otherChannelsCount || 0).toLocaleString('id-ID')}
                              </button>

                              <span className="text-slate-300 mx-0.5">|</span>

                              <button
                                type="button"
                                onClick={() => {
                                  setPreviewConfidenceFilter(prev => prev === 'EXACT_ID' ? 'ALL' : 'EXACT_ID');
                                  setPreviewRowLimit(100);
                                }}
                                className={`px-2 py-1 rounded-md border font-bold transition cursor-pointer ${previewConfidenceFilter === 'EXACT_ID'
                                  ? 'bg-emerald-700 text-white border-emerald-800 shadow-xs'
                                  : 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100'
                                  }`}
                              >
                                EXACT ID: {(matchingResult.exactMatchCount ?? matchingResult.matched.length).toLocaleString('id-ID')}
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  setPreviewConfidenceFilter(prev => prev === 'WEAK' ? 'ALL' : 'WEAK');
                                  setPreviewRowLimit(100);
                                }}
                                className={`px-2 py-1 rounded-md border font-bold transition cursor-pointer ${previewConfidenceFilter === 'WEAK'
                                  ? 'bg-amber-600 text-white border-amber-700 shadow-xs'
                                  : 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100'
                                  }`}
                              >
                                WEAK / CEK ULANG: {(matchingResult.weakMatchCount || 0).toLocaleString('id-ID')}
                              </button>

                              <button
                                type="button"
                                onClick={() => {
                                  const next = previewConfidenceFilter === 'CONFLICT' ? 'ALL' : 'CONFLICT';
                                  setPreviewConfidenceFilter(next);
                                  setPreviewRowLimit(100);
                                  if (next === 'CONFLICT' && previewFilterTab !== 'weak_or_conflict') {
                                    setPreviewFilterTab('weak_or_conflict');
                                  }
                                }}
                                className={`px-2 py-1 rounded-md border font-bold transition cursor-pointer ${previewConfidenceFilter === 'CONFLICT'
                                  ? 'bg-rose-600 text-white border-rose-700 shadow-xs'
                                  : 'bg-rose-50 text-rose-800 border-rose-200 hover:bg-rose-100'
                                  }`}
                              >
                                CONFLICT (Ditolak): {(matchingResult.conflictCount || 0).toLocaleString('id-ID')}
                              </button>
                            </div>

                            <div className="flex items-center gap-1.5">
                              <button
                                type="button"
                                onClick={() => setHighlightIchat(v => !v)}
                                className={`px-2 py-1 rounded-md border font-bold transition cursor-pointer ${highlightIchat
                                  ? 'bg-emerald-600/10 text-emerald-800 border-emerald-400'
                                  : 'bg-white text-slate-500 border-slate-200 hover:bg-slate-100'
                                  }`}
                                title="Sorot baris tiket iChat dengan warna hijau agar langsung terlihat"
                              >
                                {highlightIchat ? '✨ Highlight iChat: Aktif' : 'Highlight iChat: Nonaktif'}
                              </button>
                              {(previewBakuFilter !== 'ALL' || previewConfidenceFilter !== 'ALL') && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    setPreviewBakuFilter('ALL');
                                    setPreviewConfidenceFilter('ALL');
                                    setPreviewRowLimit(100);
                                  }}
                                  className="px-2 py-1 rounded-md bg-slate-200 hover:bg-slate-300 text-slate-700 font-bold cursor-pointer transition"
                                >
                                  Reset Filter
                                </button>
                              )}
                            </div>
                          </div>
                        </div>

                        {/* Table Content + Footer Computed Cleanly */}
                        {(() => {
                          let displayList = [];
                          if (previewFilterTab === 'sop_balanced') {
                            displayList = (matchingResult.sopBalanced && matchingResult.sopBalanced.length > 0)
                              ? matchingResult.sopBalanced
                              : (matchingResult.matched || []);
                          }
                          else if (previewFilterTab === 'eliminated_bad_rating') displayList = matchingResult.eliminatedBadRating || [];
                          else if (previewFilterTab === 'eliminated_real_monit') displayList = matchingResult.eliminatedRealMonit || [];
                          else if (previewFilterTab === 'eliminated_alarm') displayList = matchingResult.eliminatedAlarm || [];
                          else if (previewFilterTab === 'eliminated_date') displayList = matchingResult.eliminatedSameDayOrFuture || [];
                          else if (previewFilterTab === 'matched') displayList = matchingResult.matched;
                          else if (previewFilterTab === 'unmatched') displayList = matchingResult.unmatchedSmg;
                          else if (previewFilterTab === 'non_smg') displayList = matchingResult.nonSmgRows;
                          else if (previewFilterTab === 'no_response') displayList = matchingResult.noResponseRows;
                          else if (previewFilterTab === 'weak_or_conflict') {
                            displayList = [
                              ...(matchingResult.conflictRows || []),
                              ...(matchingResult.matched || []).filter(r => r.match_confidence === 'WEAK'),
                            ];
                          }
                          else displayList = matchingResult.sopBalanced || matchingResult.matched;

                          if (previewBakuFilter !== 'ALL') {
                            displayList = displayList.filter(item => {
                              const m = getTicketSourceMetadata(item);
                              return m.bakuType === previewBakuFilter;
                            });
                          }

                          if (previewConfidenceFilter !== 'ALL') {
                            displayList = displayList.filter(item => {
                              const conf = item.match_confidence || (item.is_matched ? 'EXACT_ID' : '');
                              return conf === previewConfidenceFilter;
                            });
                          }

                          if (previewSearchTerm) {
                            const term = previewSearchTerm.toLowerCase();
                            displayList = displayList.filter(item =>
                              String(item.ticket_id || '').toLowerCase().includes(term) ||
                              String(item.icrm_ticket_id || '').toLowerCase().includes(term) ||
                              String(item.agent_name || '').toLowerCase().includes(term) ||
                              String(item.source_ca || '').toLowerCase().includes(term) ||
                              String(item.channel || '').toLowerCase().includes(term) ||
                              String(item.sub_category || '').toLowerCase().includes(term) ||
                              String(item.customer_name || '').toLowerCase().includes(term) ||
                              String(item.customer_idpel || '').toLowerCase().includes(term)
                            );
                          }

                          if (highlightIchat && previewBakuFilter === 'ALL') {
                            // Pin baris iChat di urutan teratas bila highlight aktif agar langsung tampak pada preview
                            const ichatFirst = [];
                            const others = [];
                            for (const it of displayList) {
                              if (getTicketSourceMetadata(it).bakuType === 'ICHAT') ichatFirst.push(it);
                              else others.push(it);
                            }
                            displayList = [...ichatFirst, ...others];
                          }

                          const visibleRows = displayList.slice(0, previewRowLimit);
                          const ichatInViewCount = displayList.filter(it => getTicketSourceMetadata(it).bakuType === 'ICHAT').length;

                          return (
                            <>
                              <div className="bg-white rounded-xl border border-slate-200 max-h-60 overflow-y-auto overflow-x-auto shadow-2xs relative">
                                <table className="w-full text-[11px] text-left border-collapse">
                                  <thead className="bg-slate-100 text-slate-800 sticky top-0 z-20 font-bold border-b border-slate-200">
                                    <tr>
                                      <th className="py-2.5 px-3 text-center whitespace-nowrap w-10">No</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[110px]">Tipe Baku</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[140px]">ID Tiket Baku</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[130px]">Ref Silang</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[150px]">Nama CSO (Agent)</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[130px]">Kanal & Tipe</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[140px]">Kategori & Kondisi</th>
                                      <th className="py-2.5 px-3 whitespace-nowrap min-w-[130px]">Pelanggan / IDPEL</th>
                                      <th className="py-2.5 px-3 text-center whitespace-nowrap min-w-[130px]">Status Validasi</th>
                                    </tr>
                                  </thead>
                                  <tbody className="divide-y divide-slate-100 font-medium bg-white">
                                    {displayList.length === 0 ? (
                                      <tr>
                                        <td colSpan="9" className="py-8 text-center text-slate-400 font-medium">
                                          Tidak ada data untuk filter yang dipilih.
                                        </td>
                                      </tr>
                                    ) : (
                                      visibleRows.map((row, idx) => {
                                        const meta = getTicketSourceMetadata(row);
                                        const isIchatRow = meta.bakuType === 'ICHAT';
                                        return (
                                          <tr
                                            key={idx}
                                            className={`transition ${isIchatRow && highlightIchat
                                              ? 'bg-emerald-50/75 hover:bg-emerald-100/80 border-l-4 border-l-emerald-500'
                                              : 'hover:bg-slate-50'
                                              }`}
                                          >
                                            <td className="py-2 px-3 text-center text-slate-400 whitespace-nowrap">{idx + 1}</td>
                                            <td className="py-2 px-3 whitespace-nowrap">
                                              <span className={`font-mono text-[10px] font-bold px-1.5 py-0.5 rounded border ${isIchatRow
                                                ? (highlightIchat ? 'bg-emerald-600 text-white border-emerald-700 shadow-2xs' : 'bg-emerald-100 text-emerald-800 border-emerald-200')
                                                : 'bg-blue-100 text-blue-800 border-blue-200'
                                                }`}>
                                                {isIchatRow && highlightIchat ? '★ ' : ''}{meta.bakuLabel || meta.source || 'iCRM'}
                                              </span>
                                            </td>
                                            <td className={`py-2 px-3 font-mono font-bold whitespace-nowrap ${isIchatRow && highlightIchat ? 'text-emerald-950' : 'text-slate-900'}`}>
                                              #{meta.bakuId || row.ticket_id || '-'}
                                            </td>
                                            <td className="py-2 px-3 whitespace-nowrap font-mono text-[10.5px]">
                                              {meta.isDigilive ? (
                                                <div className="flex flex-col gap-0.5">
                                                  {meta.icrmId ? (
                                                    <span className={`font-mono font-bold ${isIchatRow && highlightIchat ? 'px-1.5 py-0.5 rounded bg-blue-100/90 text-blue-900 border border-blue-200 w-fit' : 'text-blue-700'}`}>
                                                      iCRM: #{meta.icrmId}
                                                    </span>
                                                  ) : (
                                                    <span className="text-slate-400 font-mono">-</span>
                                                  )}
                                                  {meta.ichatSubService && <span className="text-emerald-700 font-semibold">{meta.ichatSubService}</span>}
                                                </div>
                                              ) : (
                                                meta.icrmId && meta.icrmId !== (meta.bakuId || row.ticket_id) ? (
                                                  <span className="text-blue-700 font-mono font-bold">iCRM: #{meta.icrmId}</span>
                                                ) : (
                                                  <span className="text-slate-400 font-mono">-</span>
                                                )
                                              )}
                                            </td>
                                            <td className="py-2 px-3 whitespace-nowrap">
                                              <div className="font-bold text-slate-800">{row.agent_name}</div>
                                            </td>
                                            <td className="py-2 px-3 whitespace-nowrap">
                                              <span className={`px-1.5 py-0.5 rounded text-[10px] font-semibold ${isIchatRow && highlightIchat ? 'bg-emerald-100/80 text-emerald-900 border border-emerald-200' : 'bg-slate-100 text-slate-700'}`}>
                                                {row.channel || 'Digilive'} {meta.isPelanggan ? '• Pelanggan' : '• Non-Pel'}
                                              </span>
                                            </td>
                                            <td className="py-2 px-3 min-w-[160px]">
                                              <div className="flex items-center gap-1.5 mb-0.5">
                                                <span className={`px-1.5 py-0.2 rounded text-[9.5px] font-bold uppercase font-mono border ${
                                                  row.category === 'INFORMASI' ? 'bg-blue-50 text-blue-800 border-blue-200' :
                                                  row.category === 'GANGGUAN' ? 'bg-rose-50 text-rose-800 border-rose-200' :
                                                  row.category === 'KELUHAN' ? 'bg-amber-50 text-amber-800 border-amber-200' :
                                                  'bg-purple-50 text-purple-800 border-purple-200'
                                                }`}>
                                                  {row.category || 'GANGGUAN'}
                                                </span>
                                                {Number(row.transaction_duration_seconds) > 0 && (
                                                  <span className="text-[9.5px] text-slate-500 font-mono">
                                                    {Math.floor(row.transaction_duration_seconds / 60)}m {String(row.transaction_duration_seconds % 60).padStart(2, '0')}s
                                                  </span>
                                                )}
                                              </div>
                                              <div className="truncate max-w-[180px] text-slate-700 font-semibold text-[11px]" title={row.sub_category}>
                                                {row.sub_category || '-'}
                                              </div>
                                            </td>
                                            <td className="py-2 px-3 text-slate-600 truncate max-w-[130px] whitespace-nowrap">
                                              <div className="truncate" title={row.customer_name}>{row.customer_name || '-'}</div>
                                              {meta.idpel && <div className="text-[9px] text-slate-400 font-mono">IDPEL: {meta.idpel}</div>}
                                            </td>
                                            <td className="py-2 px-3 text-center whitespace-nowrap">
                                              {row.is_bad_rating ? (
                                                <span className={`px-2 py-0.5 rounded-full text-[9px] font-bold border ${row.is_eliminated ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-rose-100 text-rose-800 border-rose-300'}`}>
                                                  {row.is_eliminated ? 'Dieliminasi: Bad Rating' : 'Prioritas Bad Rating'}
                                                </span>
                                              ) : row.is_real_monit ? (
                                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-indigo-100 text-indigo-900 border border-indigo-300">
                                                  Dieliminasi: Real Monit
                                                </span>
                                              ) : row.is_non_cso ? (
                                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-rose-100 text-rose-900 border border-rose-300">
                                                  Dieliminasi: Non-CSO (A14)
                                                </span>
                                              ) : row.is_same_or_future_date ? (
                                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-amber-100 text-amber-900 border border-amber-300">
                                                  Dieliminasi: Tgl ≥ Hari Ini
                                                </span>
                                              ) : row.match_confidence === 'CONFLICT' ? (
                                                <span
                                                  className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-rose-100 text-rose-800 border border-rose-300"
                                                  title={row.match_reason || row.reason || 'Konflik CSO/IDPEL'}
                                                >
                                                  CONFLICT
                                                </span>
                                              ) : row.is_matched ? (
                                                row.match_confidence === 'WEAK' ? (
                                                  <span
                                                    className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-amber-100 text-amber-800 border border-amber-300"
                                                    title={row.match_reason || 'Fallback multi-kriteria — cek ulang'}
                                                  >
                                                    WEAK / CEK ULANG
                                                  </span>
                                                ) : (
                                                  <span
                                                    className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200"
                                                    title={row.match_reason || 'Exact ID + CSO + IDPEL'}
                                                  >
                                                    EXACT ID
                                                  </span>
                                                )
                                              ) : row.reason?.includes('RESPON') ? (
                                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-rose-100 text-rose-800 border border-rose-200">
                                                  No Respon
                                                </span>
                                              ) : (
                                                <span className="px-2 py-0.5 rounded-full text-[9px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
                                                  {row.reason?.includes('Non-SMG') ? 'Non-SMG' : 'Unmatched'}
                                                </span>
                                              )}
                                            </td>
                                          </tr>
                                        );
                                      })
                                    )}
                                  </tbody>
                                </table>
                              </div>
                              <div className="text-[10px] text-slate-400 flex items-center justify-between gap-2 flex-wrap">
                                <span>
                                  Menampilkan <strong className="text-slate-600">{visibleRows.length.toLocaleString('id-ID')}</strong> dari <strong className="text-slate-600">{displayList.length.toLocaleString('id-ID')}</strong> baris terfilter
                                  {ichatInViewCount > 0 && (
                                    <span className="text-emerald-700 font-semibold"> • {ichatInViewCount.toLocaleString('id-ID')} tiket iChat disorot hijau</span>
                                  )}
                                </span>
                                <div className="flex items-center gap-2">
                                  {displayList.length > previewRowLimit && (
                                    <button
                                      type="button"
                                      onClick={() => setPreviewRowLimit(prev => prev + 200)}
                                      className="px-2 py-0.5 rounded bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold cursor-pointer transition"
                                    >
                                      + Muat 200 Baris Lagi
                                    </button>
                                  )}
                                  <span className="font-semibold text-slate-600">Total data: {(matchingResult.matched.length + matchingResult.unmatchedSmg.length + matchingResult.eliminatedBadRatingCount + matchingResult.eliminatedRealMonitCount + matchingResult.eliminatedAlarmCount + matchingResult.eliminatedSameDayOrFutureCount).toLocaleString('id-ID')} baris</span>
                                </div>
                              </div>
                            </>
                          );
                        })()}
                      </div>
                    )}

                    {/* Ingestion Target Selection & Configuration (With Compact Mode / Hide Feature) */}
                    {!showAdvancedInjectSettings ? (
                      <div className="p-3.5 bg-gradient-to-r from-emerald-50/70 via-slate-50 to-slate-50 rounded-2xl border border-emerald-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs transition shadow-2xs">
                        <div className="flex items-start sm:items-center gap-2.5">
                          <div className="w-8 h-8 rounded-xl bg-emerald-100 border border-emerald-200 text-emerald-800 flex items-center justify-center shrink-0">
                            <Sliders className="w-4 h-4" />
                          </div>
                          <div>
                            <div className="flex items-center gap-1.5 flex-wrap">
                              <span className="font-bold text-slate-800">Target Injeksi:</span>
                              <span className="inline-flex items-center gap-1 font-bold text-emerald-800 bg-emerald-100/90 border border-emerald-300 px-2 py-0.5 rounded-md text-[11px]">
                                <CheckCircle2 className="w-3 h-3 text-emerald-600" />
                                {injectSelection === 'sop_digilive_balanced' ? 'SOP Digilive 50/50 Seimbang' : injectSelection === 'matched_only' ? 'Semua Tiket Matched' : 'Seluruh Tiket SMG'}
                              </span>
                              <span className="text-[10.5px] font-semibold text-slate-600 bg-white border border-slate-200 px-1.5 py-0.5 rounded">
                                Saluran: {selectedChannel}
                              </span>
                              <span className="text-[10.5px] font-semibold text-slate-600 bg-white border border-slate-200 px-1.5 py-0.5 rounded">
                                Metode: {importMode === 'upsert' ? 'Upsert (Update & Insert)' : 'Append'}
                              </span>
                            </div>
                            <p className="text-[11px] text-slate-500 mt-1">
                              ✅ Konfigurasi optimal aktif. Siap menginjeksi <strong>{(injectSelection === 'sop_digilive_balanced' ? (matchingResult.sopBalanced?.length || 0) : injectSelection === 'matched_only' ? matchingResult.matched.length : (matchingResult.totalOmniSmg || parsedRows.length)).toLocaleString('id-ID')} tiket</strong> matang yang telah lolos seluruh audit SOP.
                            </p>
                          </div>
                        </div>

                        <button
                          type="button"
                          onClick={() => setShowAdvancedInjectSettings(true)}
                          className="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 font-bold text-xs shrink-0 transition flex items-center justify-center gap-1.5 shadow-2xs cursor-pointer self-start sm:self-center"
                          title="Buka pengaturan target injeksi dan metode manual"
                        >
                          <SlidersHorizontal className="w-3.5 h-3.5 text-slate-500" />
                          <span>Ubah / Opsi Lanjutan</span>
                          <ChevronDown className="w-3.5 h-3.5 text-slate-400" />
                        </button>
                      </div>
                    ) : (
                      <div className="p-4 bg-slate-50/90 rounded-2xl border border-slate-200 space-y-3 text-xs transition animate-in fade-in duration-200">
                        <div className="flex items-center justify-between pb-2 border-b border-slate-200">
                          <div className="flex items-center gap-2">
                            <SlidersHorizontal className="w-4 h-4 text-slate-700" />
                            <span className="font-bold text-slate-900 text-xs">Pilihan Target Tiket yang Diinjeksi & Konfigurasi Lanjutan</span>
                          </div>
                          <button
                            type="button"
                            onClick={() => setShowAdvancedInjectSettings(false)}
                            className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 font-bold text-[11px] flex items-center gap-1 transition cursor-pointer"
                            title="Sembunyikan panel opsi lanjutan"
                          >
                            <span>Sembunyikan Opsi (Hide)</span>
                            <ChevronUp className="w-3.5 h-3.5" />
                          </button>
                        </div>

                        <div className="space-y-1.5">
                          <label className="block font-semibold text-slate-800">
                            Pilihan Target Tiket yang Diinjeksi:
                          </label>
                          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <button
                              type="button"
                              onClick={() => setInjectSelection('sop_digilive_balanced')}
                              className={`p-3 rounded-xl border text-left transition cursor-pointer ${injectSelection === 'sop_digilive_balanced'
                                ? 'bg-white border-slate-900 ring-1 ring-slate-900 shadow-2xs'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="font-semibold text-slate-900 flex items-center gap-1.5">
                                <CheckCircle2 className="w-4 h-4 text-emerald-600" />
                                Pool Unified 2027 (iChat + iCRM)
                              </div>
                              <p className="text-[10.5px] text-slate-500 mt-1">
                                Menginjeksi <strong>{(matchingResult.sopBalanced?.length || 0).toLocaleString('id-ID')} tiket</strong> (iChat Digilive All 4 kanal + iCRM Non-Digilive tanpa Back Office). Tiket Bad Rating, Real Monit &amp; Non-CSO Alarm (A...) telah dieliminasi.
                              </p>
                            </button>

                            <button
                              type="button"
                              onClick={() => setInjectSelection('matched_only')}
                              className={`p-3 rounded-xl border text-left transition cursor-pointer ${injectSelection === 'matched_only'
                                ? 'bg-white border-slate-900 ring-1 ring-slate-900 shadow-2xs'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="font-semibold text-slate-900 flex items-center gap-1.5">
                                <Check className="w-4 h-4 text-slate-700" />
                                Semua Tiket Matched
                              </div>
                              <p className="text-[10.5px] text-slate-500 mt-1">
                                Menginjeksi seluruh <strong>{matchingResult.matched.length.toLocaleString('id-ID')} tiket</strong> yang berhasil ter-match tanpa pembatasan kuota 50/50.
                              </p>
                            </button>

                            <button
                              type="button"
                              onClick={() => setInjectSelection('all_smg')}
                              className={`p-3 rounded-xl border text-left transition cursor-pointer ${injectSelection === 'all_smg'
                                ? 'bg-white border-slate-900 ring-1 ring-slate-900 shadow-2xs'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="font-semibold text-slate-900 flex items-center gap-1.5">
                                <Layers className="w-4 h-4 text-slate-600" />
                                Seluruh Tiket SMG
                              </div>
                              <p className="text-[10.5px] text-slate-500 mt-1">
                                Menginjeksi seluruh <strong>{(matchingResult.matched.length + matchingResult.unmatchedSmg.length).toLocaleString('id-ID')} tiket</strong> agen SMG (termasuk yang belum match).
                              </p>
                            </button>
                          </div>
                        </div>

                        {/* Channel & Mode Configuration */}
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-200">
                          <div className="space-y-1.5">
                            <label className="block font-bold text-slate-800">
                              Saluran Pelayanan (Channel Routing):
                            </label>
                            <select
                              value={selectedChannel}
                              onChange={(e) => setSelectedChannel(e.target.value)}
                              className="w-full p-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold focus:ring-1 focus:ring-slate-400 focus:outline-hidden"
                            >
                              <option value="Auto">Auto (Semua Saluran CRM / Multi-Channel Detect)</option>
                              <optgroup label="── Override Manual (Paksa 1 Saluran) ──">
                                <option value="Inbound">Inbound (Voice / Telepon)</option>
                                <option value="Digilive">Digilive All (iChat 4 Sub-Layanan)</option>
                                <option value="Email">Email (Email Inbound)</option>
                                <option value="Email Outbound">Email Outbound</option>
                                <option value="Outbound Call">Outbound Call</option>
                              </optgroup>
                            </select>
                          </div>

                          <div className="space-y-1.5">
                            <label className="block font-bold text-slate-800">
                              Metode Injeksi Data:
                            </label>
                            <div className="grid grid-cols-2 gap-2">
                              <button
                                type="button"
                                onClick={() => setImportMode('upsert')}
                                className={`p-2 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 transition cursor-pointer ${importMode === 'upsert'
                                  ? 'bg-slate-900 text-white border-slate-900 shadow-2xs'
                                  : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                                  }`}
                              >
                                <Check className="w-3.5 h-3.5" />
                                <span>Upsert (Update & Insert)</span>
                              </button>
                              <button
                                type="button"
                                onClick={() => setImportMode('append')}
                                className={`p-2 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 transition cursor-pointer ${importMode === 'append'
                                  ? 'bg-slate-900 text-white border-slate-900 shadow-2xs'
                                  : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                                  }`}
                              >
                                <Layers className="w-3.5 h-3.5" />
                                <span>Append (Tambah Baru)</span>
                              </button>
                            </div>
                          </div>
                        </div>

                        <div className="pt-1 flex justify-end">
                          <button
                            type="button"
                            onClick={() => setShowAdvancedInjectSettings(false)}
                            className="px-3 py-1.5 rounded-xl border border-emerald-300 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 font-bold text-xs flex items-center gap-1.5 transition cursor-pointer"
                          >
                            <Check className="w-3.5 h-3.5 text-emerald-600" />
                            <span>Selesai & Sembunyikan Opsi</span>
                          </button>
                        </div>
                      </div>
                    )}

                    {/* Progress Bar during Import */}
                    {importProgress && (
                      <div className="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
                        <div className="flex items-center justify-between text-xs font-bold text-slate-800">
                          <span className="flex items-center gap-2">
                            <RefreshCw className="w-4 h-4 animate-spin text-slate-700" />
                            {importProgress.statusText}
                          </span>
                          <span>{importProgress.percent}%</span>
                        </div>
                        <div className="w-full h-1.5 bg-slate-200 rounded-full overflow-hidden">
                          <div
                            className="h-full bg-slate-800 rounded-full transition-all duration-300"
                            style={{ width: `${importProgress.percent}%` }}
                          />
                        </div>
                      </div>
                    )}

                    {/* Status Notice */}
                    {importStatus.message && (
                      <div
                        className={`p-3 rounded-xl text-xs font-semibold flex items-center gap-2.5 ${importStatus.type === 'error'
                          ? 'bg-rose-50 text-rose-800 border border-rose-200'
                          : 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                          }`}
                      >
                        {importStatus.type === 'error' ? (
                          <XCircle className="w-4 h-4 text-rose-600 shrink-0" />
                        ) : (
                          <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
                        )}
                        <span>{importStatus.message}</span>
                      </div>
                    )}

                  </div>

                  {/* Modal Actions (Sticky Footer) */}
                  <div className="p-4 sm:p-5 border-t border-slate-100 flex items-center justify-between gap-2.5 shrink-0 bg-white">
                    <button
                      type="button"
                      onClick={resetImport}
                      disabled={importing || (!icrmFile && !ichatFile)}
                      className="px-3 py-2 rounded-xl text-xs font-bold text-slate-500 hover:text-rose-600 hover:bg-slate-100 cursor-pointer disabled:opacity-30 transition flex items-center gap-1.5"
                    >
                      <RotateCcw className="w-3.5 h-3.5" />
                      <span>Reset Berkas</span>
                    </button>

                    <div className="flex items-center gap-2.5">
                      <button
                        type="button"
                        onClick={() => setImportModalOpen(false)}
                        disabled={importing}
                        className="px-4 py-2.5 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer disabled:opacity-40 transition"
                      >
                        Tutup
                      </button>
                      <button
                        type="button"
                        onClick={submitImport}
                        disabled={
                          importing ||
                          (injectSelection === 'sop_digilive_balanced'
                            ? (matchingResult.sopBalanced?.length || 0) === 0
                            : injectSelection === 'matched_only'
                              ? matchingResult.matched.length === 0
                              : (matchingResult.matched.length === 0 && parsedRows.length === 0))
                        }
                        className="px-5 py-2.5 rounded-xl bg-[#0F2744] hover:bg-[#1A365D] text-white font-bold text-xs cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-1.5 shadow-xs transition"
                      >
                        {importing ? (
                          <>
                            <RefreshCw className="w-4 h-4 animate-spin" />
                            <span>Menginjeksi...</span>
                          </>
                        ) : (
                          <>
                            <FileUp className="w-4 h-4" />
                            <span>
                              {(() => {
                                const count = injectSelection === 'sop_digilive_balanced'
                                  ? (matchingResult.sopBalanced?.length || 0)
                                  : injectSelection === 'matched_only'
                                    ? matchingResult.matched.length
                                    : (matchingResult.matched.length || parsedRows.length);
                                const label = injectSelection === 'sop_digilive_balanced'
                                  ? 'Unified 2027'
                                  : injectSelection === 'matched_only'
                                    ? 'Valid'
                                    : 'Semua SMG';
                                return count > 0
                                  ? `Injeksi ${count.toLocaleString('id-ID')} Tiket (${label})`
                                  : 'Mulai Injeksi';
                              })()}
                            </span>
                          </>
                        )}
                      </button>
                    </div>
                  </div>
                </div>
              </div>,
              document.body
            )}

            {/* 1.1 Modal SPV: Monitoring Bad Rating (Google Spreadsheet Scraper & Validasi Pool Digilive) */}
            {spvBadRatingModalOpen && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-6xl w-full max-h-[94dvh] sm:max-h-[92vh] shadow-2xl border border-slate-200 flex flex-col overflow-hidden">
                  {/* Modal Header */}
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3 shrink-0 bg-white">
                    <div className="flex items-center gap-2.5 min-w-0">
                      <div className="p-2.5 rounded-2xl bg-amber-50 text-amber-800 border border-amber-200 shadow-2xs shrink-0">
                        <FileSpreadsheet className="w-5 h-5 text-amber-700" />
                      </div>
                      <div className="min-w-0">
                        <div className="flex items-center gap-2 flex-wrap">
                          <h3 className="font-bold text-slate-900 text-sm sm:text-base truncate">
                            Monitoring Bad Rating — Scraper Spreadsheet
                          </h3>
                          <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 border border-amber-300">
                            Supervisor Mutu
                          </span>
                          {brSheetYesterdayDate && (
                            <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-blue-50 text-blue-800 border border-blue-200">
                              Tanggal Wajib H-1: {brSheetYesterdayDate}
                            </span>
                          )}
                        </div>
                        <p className="text-[11px] text-slate-500 mt-0.5 truncate">
                          Filter otomatis: Tanggal Kemaren ({brSheetYesterdayDate || 'H-1'}) • Status Advice &quot;Pelayanan CSO&quot; • QA Sampling Kosong → Didahulukan di Digilive.
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setSpvBadRatingModalOpen(false)}
                      className="p-2 rounded-xl text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer transition shrink-0"
                    >
                      <X className="w-5 h-5" />
                    </button>
                  </div>

                  {/* Modal Body */}
                  <div className="p-4 sm:p-5 overflow-y-auto space-y-3.5 flex-1 bg-slate-50/50">
                    {/* Action & Controls Bar */}
                    <div className="flex flex-wrap items-center justify-between gap-2.5 p-3 bg-white rounded-2xl border border-slate-200 shadow-2xs">
                      <div className="flex flex-wrap items-center gap-2">
                        <button
                          type="button"
                          onClick={() => setBrSheetShowConfig(prev => !prev)}
                          className={`px-3 py-1.5 rounded-xl border text-xs font-bold cursor-pointer transition flex items-center gap-1.5 shadow-2xs ${brSheetShowConfig
                            ? 'bg-slate-900 text-white border-slate-900'
                            : 'bg-white hover:bg-slate-50 text-slate-800 border-slate-200'
                            }`}
                        >
                          <Sliders className="w-3.5 h-3.5" />
                          <span>{brSheetConfigured ? 'Setting Link & Sheet' : 'Hubungkan Link Spreadsheet'}</span>
                        </button>

                        <button
                          type="button"
                          onClick={handleRefreshBadRatingSheet}
                          disabled={!brSheetConfigured || spvBadRatingLoading}
                          className="px-3 py-1.5 rounded-xl bg-white hover:bg-slate-50 disabled:opacity-50 text-slate-800 border border-slate-200 text-xs font-bold cursor-pointer transition flex items-center gap-1.5 shadow-2xs"
                        >
                          <RefreshCw className={`w-3.5 h-3.5 ${spvBadRatingLoading ? 'animate-spin text-blue-600' : 'text-blue-600'}`} />
                          <span>{spvBadRatingLoading ? 'Scraping...' : 'Refresh'}</span>
                        </button>

                        <button
                          type="button"
                          onClick={handleSyncBadRatingToPool}
                          disabled={!brSheetConfigured || brSheetSyncingPool || spvBadRatingLoading}
                          className="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-xs font-bold cursor-pointer transition flex items-center gap-1.5 shadow-xs"
                          title="Validasi tiket Bad Rating terhadap pool iChat yang sudah diupload & injek ke pool prioritas Digilive"
                        >
                          {brSheetSyncingPool ? (
                            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                          ) : (
                            <Database className="w-3.5 h-3.5" />
                          )}
                          <span>{brSheetSyncingPool ? 'Memvalidasi Pool...' : 'Validasi & Injek ke Pool'}</span>
                        </button>
                      </div>

                      <div className="relative flex-1 sm:flex-initial">
                        <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2" />
                        <input
                          type="text"
                          placeholder="Cari ID Chat / iCRM / CSO / Kondisi..."
                          value={spvBadRatingSearch}
                          onChange={(e) => setSpvBadRatingSearch(e.target.value)}
                          className="pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:ring-1 focus:ring-blue-500 focus:bg-white focus:outline-hidden w-full sm:w-64"
                        />
                      </div>
                    </div>

                    {/* Error Alert */}
                    {brSheetError && (
                      <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-start gap-2">
                        <AlertCircle className="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
                        <span className="font-medium">{brSheetError}</span>
                      </div>
                    )}

                    {/* Customise Link & Sheet Selector Panel (SPV Only) */}
                    {brSheetShowConfig && (
                      <div className="p-4 bg-white rounded-2xl border border-slate-200 shadow-xs space-y-3">
                        <div className="flex items-center justify-between gap-2">
                          <div className="flex items-center gap-2">
                            <Link2 className="w-4 h-4 text-blue-600" />
                            <h4 className="text-xs font-bold text-slate-900">
                              Kustomisasi Link Google Spreadsheet &amp; Pemilihan Sheet Bad Rating
                            </h4>
                          </div>
                          {brSheetConfigured && (
                            <button
                              type="button"
                              onClick={handleDisconnectBadRatingSheet}
                              className="text-[11px] font-semibold text-rose-600 hover:text-rose-700 hover:bg-rose-50 px-2.5 py-1 rounded-lg cursor-pointer transition flex items-center gap-1"
                            >
                              <Trash2 className="w-3 h-3" />
                              <span>Putuskan Link</span>
                            </button>
                          )}
                        </div>

                        <div className="flex flex-col sm:flex-row gap-2">
                          <input
                            type="text"
                            value={brSheetUrlInput}
                            onChange={(e) => setBrSheetUrlInput(e.target.value)}
                            placeholder="https://docs.google.com/spreadsheets/d/.../edit?gid=..."
                            className="flex-1 px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 focus:bg-white text-xs focus:ring-1 focus:ring-blue-500 focus:outline-hidden font-mono"
                          />
                          <select
                            value={brSheetAuthMode}
                            onChange={(e) => setBrSheetAuthMode(e.target.value)}
                            className="px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-700 focus:ring-1 focus:ring-blue-500 focus:outline-hidden"
                          >
                            <option value="public_link">Share Link (CSV / XLSX Otomatis)</option>
                            <option value="api_key">Google Sheets API Key</option>
                            <option value="service_account">Service Account JSON</option>
                            <option value="apps_script_json">Apps Script JSON URL</option>
                          </select>
                          <button
                            type="button"
                            onClick={handleDetectBadRatingSheets}
                            disabled={brSheetDetecting}
                            className="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white text-xs font-bold cursor-pointer transition flex items-center justify-center gap-1.5 whitespace-nowrap shadow-2xs"
                          >
                            {brSheetDetecting ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Sparkles className="w-3.5 h-3.5" />}
                            <span>{brSheetDetecting ? 'Mendeteksi...' : 'Deteksi Sheet'}</span>
                          </button>
                        </div>

                        {brSheetAuthMode === 'api_key' && (
                          <input
                            type="password"
                            value={brSheetApiKey}
                            onChange={(e) => setBrSheetApiKey(e.target.value)}
                            placeholder={brSheetHasApiKey ? 'API Key tersimpan (kosongkan jika tidak mengubah)' : 'Masukkan Google Sheets API Key...'}
                            className="w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 text-xs focus:ring-1 focus:ring-blue-500 focus:outline-hidden"
                          />
                        )}

                        {brSheetAuthMode === 'service_account' && (
                          <textarea
                            rows={3}
                            value={brSheetSaJson}
                            onChange={(e) => setBrSheetSaJson(e.target.value)}
                            placeholder={brSheetHasSaJson ? 'Service Account JSON tersimpan (kosongkan jika tidak mengubah)' : 'Tempel JSON Service Account Google Cloud...'}
                            className="w-full px-3 py-2 rounded-xl border border-slate-200 bg-slate-50 text-xs font-mono focus:ring-1 focus:ring-blue-500 focus:outline-hidden"
                          />
                        )}

                        {/* Sheet Selector */}
                        {brSheetTabs.length > 0 && (
                          <div className="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
                            <div className="flex items-center justify-between gap-2">
                              <span className="text-[11px] font-bold text-slate-700">
                                Pilih Sheet untuk Discraping ({brSheetWorkbookTitle || 'Workbook'} • {brSheetSelectedSlugs.length} dipilih):
                              </span>
                              <span className="text-[10px] text-slate-500">
                                Centang sheet berisi data Bad Rating (mis. SMG)
                              </span>
                            </div>
                            <div className="flex flex-wrap gap-2">
                              {brSheetTabs.map((tab) => {
                                const isChecked = brSheetSelectedSlugs.includes(tab.sheet_slug);
                                return (
                                  <button
                                    key={tab.sheet_slug}
                                    type="button"
                                    onClick={() => {
                                      setBrSheetSelectedSlugs(prev =>
                                        prev.includes(tab.sheet_slug)
                                          ? prev.filter(s => s !== tab.sheet_slug)
                                          : [...prev, tab.sheet_slug]
                                      );
                                    }}
                                    className={`px-3 py-1.5 rounded-xl border text-xs font-semibold cursor-pointer transition flex items-center gap-1.5 ${isChecked
                                      ? 'bg-blue-600 text-white border-blue-600 shadow-2xs'
                                      : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100'
                                      }`}
                                  >
                                    {isChecked && <Check className="w-3 h-3" />}
                                    <span>{tab.sheet_name}</span>
                                    {tab.gid && <span className={`text-[10px] font-mono ${isChecked ? 'text-blue-100' : 'text-slate-400'}`}>#{tab.gid}</span>}
                                  </button>
                                );
                              })}
                            </div>
                          </div>
                        )}

                        <div className="flex items-center justify-end gap-2 pt-1">
                          <button
                            type="button"
                            onClick={() => setBrSheetShowConfig(false)}
                            className="px-3.5 py-1.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 text-xs font-semibold cursor-pointer transition"
                          >
                            Tutup Setting
                          </button>
                          <button
                            type="button"
                            onClick={handleSaveAndScrapeBadRating}
                            disabled={brSheetSaving || !brSheetUrlInput.trim()}
                            className="px-4 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 disabled:opacity-50 text-white text-xs font-bold cursor-pointer transition flex items-center gap-1.5 shadow-2xs"
                          >
                            {brSheetSaving && <RefreshCw className="w-3.5 h-3.5 animate-spin" />}
                            <span>{brSheetSaving ? 'Menyimpan & Scraping...' : 'Simpan & Scraping Sekarang'}</span>
                          </button>
                        </div>
                      </div>
                    )}

                    {/* Compact Info & Scraping Summary Strip */}
                    {brSheetConfigured && (
                      <div className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 bg-white rounded-xl border border-slate-200 text-[11px]">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-bold text-slate-800">{brSheetWorkbookTitle || 'Google Spreadsheet'}</span>
                          <span className="text-slate-300">•</span>
                          <span className="text-slate-600">
                            Sheet: <strong className="text-slate-900">{brSheetTabs.filter(t => brSheetSelectedSlugs.includes(t.sheet_slug)).map(t => t.sheet_name).join(', ') || '-'}</strong>
                          </span>
                          {brSheetSummary && (
                            <>
                              <span className="text-slate-300">•</span>
                              <span className="px-2 py-0.5 rounded-md bg-amber-50 text-amber-900 border border-amber-200 font-bold">
                                Lolos Pelayanan CSO &amp; QA Kosong: {brSheetSummary.eligible_pelayanan_cso || 0}
                              </span>
                              <span className="px-2 py-0.5 rounded-md bg-slate-100 text-slate-700 font-medium">
                                Sudah QA Sampling (Diblokir): {brSheetSummary.yesterday_already_sampled || 0}
                              </span>
                              <span className="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 font-medium">
                                Non-Pelayanan CSO: {brSheetSummary.non_pelayanan_cso || 0}
                              </span>
                            </>
                          )}
                        </div>
                        <div className="flex items-center gap-2 text-slate-500">
                          {brSheetLastPoolSync?.counts && (
                            <span className="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-800 border border-emerald-200 font-semibold">
                              Pool Validated: {(brSheetLastPoolSync.counts.matched_ichat_pool || 0) + (brSheetLastPoolSync.counts.injected_new_pool || 0)} siap Digilive
                            </span>
                          )}
                          {brSheetLastSyncedAt && (
                            <span>Sync: {new Date(brSheetLastSyncedAt).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })} WIB</span>
                          )}
                        </div>
                      </div>
                    )}

                    {/* Scraped Data Table — STRICT 10 REQUESTED COLUMNS ONLY */}
                    {(() => {
                      const q = spvBadRatingSearch.trim().toLowerCase();
                      const filteredRows = q
                        ? brSheetScrapedRows.filter(r =>
                          [
                            r.id_chat, r.id_tiket_crm, r.tanggal, r.id_pelanggan,
                            r.nama_pengguna, r.nama_agent, r.keluhan, r.nama_kondisi, r.via
                          ].some(v => String(v || '').toLowerCase().includes(q))
                        )
                        : brSheetScrapedRows;

                      return (
                        <div className="bg-white rounded-2xl border border-slate-200 max-h-[46vh] overflow-y-auto overflow-x-auto shadow-2xs">
                          <table className="w-full text-[11px] text-left border-collapse">
                            <thead className="bg-slate-100 text-slate-800 sticky top-0 z-20 font-bold border-b border-slate-300">
                              <tr>
                                <th className="py-2.5 px-3 whitespace-nowrap">ID Chat</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">ID Tiket CRM</th>
                                <th className="py-2.5 px-3 text-center whitespace-nowrap">rating</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Tanggal</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">ID Pelanggan</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Nama Pengguna</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Nama Agent</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Keluhan</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Nama Kondisi</th>
                                <th className="py-2.5 px-3 whitespace-nowrap">Via</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 font-medium bg-white">
                              {spvBadRatingLoading ? (
                                <tr>
                                  <td colSpan="10" className="py-12 text-center text-slate-400">
                                    <RefreshCw className="w-5 h-5 animate-spin mx-auto mb-1.5 text-blue-600" />
                                    <span>Menarik &amp; memfilter data Google Spreadsheet (Tanggal H-1 • Pelayanan CSO • QA Kosong)...</span>
                                  </td>
                                </tr>
                              ) : !brSheetConfigured ? (
                                <tr>
                                  <td colSpan="10" className="py-12 text-center text-slate-400">
                                    Klik <strong>Hubungkan Link Spreadsheet</strong> di atas untuk mengatur link Google Spreadsheet dan memilih sheet yang akan discraping.
                                  </td>
                                </tr>
                              ) : filteredRows.length === 0 ? (
                                <tr>
                                  <td colSpan="10" className="py-10 text-center text-slate-400">
                                    Tidak ada tiket Bad Rating tanggal kemaren ({brSheetYesterdayDate || 'H-1'}) dengan Status Advice &quot;Pelayanan CSO&quot; dan QA Sampling kosong.
                                  </td>
                                </tr>
                              ) : (
                                filteredRows.map((item, idx) => (
                                  <tr key={`${item.id_chat || idx}-${idx}`} className="hover:bg-amber-50/40 transition">
                                    <td className="py-2 px-3 font-mono font-bold text-slate-900 whitespace-nowrap">
                                      {item.id_chat || '-'}
                                    </td>
                                    <td className="py-2 px-3 font-mono text-slate-700 whitespace-nowrap">
                                      {item.id_tiket_crm || '-'}
                                    </td>
                                    <td className="py-2 px-3 text-center whitespace-nowrap">
                                      <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800 border border-rose-300">
                                        {item.rating ?? 1}
                                      </span>
                                    </td>
                                    <td className="py-2 px-3 whitespace-nowrap text-slate-700">
                                      {item.tanggal || '-'}
                                    </td>
                                    <td className="py-2 px-3 font-mono text-slate-700 whitespace-nowrap">
                                      {item.id_pelanggan || '-'}
                                    </td>
                                    <td className="py-2 px-3 text-slate-800 whitespace-nowrap">
                                      {item.nama_pengguna || '-'}
                                    </td>
                                    <td className="py-2 px-3 font-bold text-slate-900 whitespace-nowrap">
                                      {item.nama_agent || '-'}
                                    </td>
                                    <td className="py-2 px-3 whitespace-nowrap text-slate-700">
                                      {item.keluhan || '-'}
                                    </td>
                                    <td className="py-2 px-3 whitespace-nowrap text-slate-700">
                                      {item.nama_kondisi || '-'}
                                    </td>
                                    <td className="py-2 px-3 whitespace-nowrap">
                                      <span className="px-2 py-0.5 rounded-md text-[10px] font-semibold bg-sky-50 text-sky-800 border border-sky-200">
                                        {item.via || '-'}
                                      </span>
                                    </td>
                                  </tr>
                                ))
                              )}
                            </tbody>
                          </table>
                        </div>
                      );
                    })()}
                  </div>

                  {/* Modal Footer */}
                  <div className="p-4 sm:p-5 border-t border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <span className="text-xs text-slate-500">
                      Menampilkan <strong>{brSheetScrapedRows.length}</strong> tiket Bad Rating siap injek &amp; prioritas Digilive (H-1: <strong>{brSheetYesterdayDate || '-'}</strong>)
                    </span>
                    <button
                      type="button"
                      onClick={() => setSpvBadRatingModalOpen(false)}
                      className="btn-primary px-5 py-2 rounded-xl text-xs font-bold cursor-pointer"
                    >
                      Tutup
                    </button>
                  </div>
                </div>
              </div>,
              document.body
            )}

            {/* 2. Modal Selesaikan Penilaian (Complete Modal) */}
            {actionModal?.type === 'complete' && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-md w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92dvh] sm:max-h-[90vh]">
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div>
                      <span className="text-[10px] font-bold text-emerald-700 uppercase tracking-wider">Input Observasi Mutu</span>
                      <h3 className="font-black text-slate-900 text-sm">
                        Penilaian Tiket #{actionModal.ticket.ticket_id}
                      </h3>
                    </div>
                    <button
                      type="button"
                      onClick={() => setActionModal(null)}
                      className="p-1 rounded-lg text-slate-400 hover:text-slate-600 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <form onSubmit={handleCompleteSubmit} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-3.5">
                    <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200 text-xs space-y-1">
                      <div className="flex justify-between">
                        <span className="text-slate-500">CSO:</span>
                        <strong className="text-slate-900">{actionModal.ticket.agent_name} (NIK: {actionModal.ticket.agent_nik})</strong>
                      </div>
                      <div className="flex justify-between">
                        <span className="text-slate-500">Saluran:</span>
                        <strong className="text-slate-900">{actionModal.ticket.channel}</strong>
                      </div>
                    </div>

                    <div>
                      <div className="flex items-center justify-between mb-1">
                        <label className="text-xs font-bold text-slate-800">
                          Skor CA (Customer Assurance):
                        </label>
                        <div className="flex items-center gap-1">
                          <input
                            type="number"
                            min="0"
                            max="100"
                            step="0.5"
                            value={completeForm.score_ca}
                            onChange={(e) => setCompleteForm({ ...completeForm, score_ca: parseFloat(e.target.value) || 0 })}
                            className="w-16 p-1 text-right font-black text-xs text-blue-700 border border-slate-300 rounded-lg focus:ring-1 focus:ring-blue-600"
                          />
                          <span className="text-xs font-bold text-slate-600">%</span>
                        </div>
                      </div>
                      <input
                        type="range"
                        min="0"
                        max="100"
                        step="0.5"
                        value={completeForm.score_ca}
                        onChange={(e) => setCompleteForm({ ...completeForm, score_ca: parseFloat(e.target.value) || 0 })}
                        className="w-full accent-emerald-600 cursor-pointer"
                      />
                      <div className="flex justify-between text-[10px] text-slate-500 font-semibold mt-0.5">
                        <span>0%</span>
                        <span className="text-emerald-700 font-bold">Target Mutu: 85.0%</span>
                        <span>100%</span>
                      </div>
                    </div>

                    <div>
                      <label className="block text-xs font-bold text-slate-800 mb-1">
                        First Contact Resolution (FCR) - Target: 100%
                      </label>
                      <div className="grid grid-cols-2 gap-2">
                        <button
                          type="button"
                          onClick={() => setCompleteForm({ ...completeForm, fcr: 'YA' })}
                          className={`py-2 px-3 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer ${completeForm.fcr === 'YA'
                            ? 'bg-emerald-50 border-emerald-500 text-emerald-900 ring-2 ring-emerald-500/20'
                            : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                          <Check className="w-3.5 h-3.5 text-emerald-600" />
                          <span>YA (Tuntas)</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => setCompleteForm({ ...completeForm, fcr: 'TIDAK' })}
                          className={`py-2 px-3 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer ${completeForm.fcr === 'TIDAK'
                            ? 'bg-rose-50 border-rose-500 text-rose-900 ring-2 ring-rose-500/20'
                            : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                          <XCircle className="w-3.5 h-3.5 text-rose-600" />
                          <span>TIDAK (Follow Up)</span>
                        </button>
                      </div>
                    </div>

                    <div>
                      <label className="block text-xs font-bold text-slate-800 mb-1">
                        Catatan Evaluasi / Feedback Mutu (Opsional)
                      </label>
                      <textarea
                        rows="2"
                        placeholder="Keterangan interaksi atau area perbaikan..."
                        value={completeForm.notes}
                        onChange={(e) => setCompleteForm({ ...completeForm, notes: e.target.value })}
                        className="w-full p-2.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-emerald-500 focus:outline-none"
                      ></textarea>
                    </div>

                    <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                      <button
                        type="button"
                        onClick={() => setActionModal(null)}
                        className="px-3 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={submittingAction}
                        className="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black shadow-md flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                      >
                        {submittingAction ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <Check className="w-3.5 h-3.5" />}
                        <span>Simpan Penilaian</span>
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* 3. Modal Skip Tiket */}
            {actionModal?.type === 'skip' && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-md w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92dvh] sm:max-h-[90vh]">
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div>
                      <span className="text-[10px] font-bold text-amber-700 uppercase tracking-wider">Skip Workflow</span>
                      <h3 className="font-extrabold text-slate-900 text-sm">
                        Lewati Tiket #{actionModal.ticket.ticket_id}
                      </h3>
                    </div>
                    <button
                      type="button"
                      onClick={() => setActionModal(null)}
                      className="p-1 rounded-lg text-slate-400 hover:text-slate-600 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <form onSubmit={handleSkipSubmit} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-3.5">
                    <p className="text-xs text-slate-600 leading-relaxed">
                      Pilih alasan kenapa tiket ini tidak dapat dievaluasi secara valid:
                    </p>

                    <div className="space-y-2">
                      {[
                        'Recording Kosong / Silent Call',
                        'Salah Routing Saluran Mutu / Non-Evaluable',
                        'Duplikasi Tiket / Repeated Sampling',
                        'Durasi Call < 10 Detik / Abandoned',
                        'Lainnya'
                      ].map((reason) => (
                        <label
                          key={reason}
                          className={`flex items-center gap-2.5 p-2.5 rounded-xl border text-xs font-semibold cursor-pointer transition ${skipReason === reason
                            ? 'bg-amber-50 border-amber-400 text-slate-900 ring-1 ring-amber-400'
                            : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                          <input
                            type="radio"
                            name="skip_reason"
                            value={reason}
                            checked={skipReason === reason}
                            onChange={() => setSkipReason(reason)}
                            className="accent-amber-600"
                          />
                          <span>{reason}</span>
                        </label>
                      ))}
                    </div>

                    {skipReason === 'Lainnya' && (
                      <input
                        type="text"
                        placeholder="Tuliskan alasan lainnya..."
                        value={customSkipReason}
                        onChange={(e) => setCustomSkipReason(e.target.value)}
                        className="w-full p-2.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none"
                      />
                    )}

                    <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                      <button
                        type="button"
                        onClick={() => setActionModal(null)}
                        className="px-3 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={submittingAction}
                        className="px-4 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-black shadow-md flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                      >
                        {submittingAction ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : null}
                        <span>Konfirmasi Skip</span>
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* 4. Modal Reassign Tiket */}
            {actionModal?.type === 'reassign' && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-md w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92dvh] sm:max-h-[90vh]">
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div>
                      <span className="text-[10px] font-bold text-purple-700 uppercase tracking-wider">Supervisor Action</span>
                      <h3 className="font-extrabold text-slate-900 text-sm">
                        Pindahkan Tiket #{actionModal.ticket.ticket_id}
                      </h3>
                    </div>
                    <button
                      type="button"
                      onClick={() => setActionModal(null)}
                      className="p-1 rounded-lg text-slate-400 hover:text-slate-600 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <form onSubmit={handleReassignSubmit} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-3.5">
                    <div className="p-3 bg-purple-50/50 rounded-2xl border border-purple-200 text-xs space-y-1">
                      <div className="flex justify-between">
                        <span className="text-slate-500">Evaluator Saat Ini:</span>
                        <strong className="text-purple-900">{actionModal.ticket.evaluator_name}</strong>
                      </div>
                    </div>

                    <div>
                      <label className="block text-xs font-bold text-slate-800 mb-1">
                        Pindahkan ke Evaluator Tujuan:
                      </label>
                      <select
                        value={reassignForm.to_evaluator}
                        onChange={(e) => setReassignForm({ ...reassignForm, to_evaluator: e.target.value })}
                        className="w-full p-2.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-purple-500 focus:outline-none"
                        required
                      >
                        <option value="">-- Pilih QA Evaluator --</option>
                        {qaEvaluatorOptions.filter(o => o.value !== 'all' && o.value !== actionModal.ticket.evaluator_name).map(o => (
                          <option key={o.value} value={o.value}>{o.label}</option>
                        ))}
                      </select>
                    </div>

                    <div>
                      <label className="block text-xs font-bold text-slate-800 mb-1">
                        Alasan Pemindahan / Catatan Supervisor:
                      </label>
                      <textarea
                        rows="2"
                        placeholder="Kelebihan beban kerja, perataan kuota, cuti..."
                        value={reassignForm.reason}
                        onChange={(e) => setReassignForm({ ...reassignForm, reason: e.target.value })}
                        className="w-full p-2.5 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-purple-500 focus:outline-none"
                        required
                      ></textarea>
                    </div>

                    <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                      <button
                        type="button"
                        onClick={() => setActionModal(null)}
                        className="px-3 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={submittingAction}
                        className="px-4 py-2 rounded-xl bg-purple-700 hover:bg-purple-800 text-white text-xs font-black shadow-md flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                      >
                        {submittingAction ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <ArrowRightLeft className="w-3.5 h-3.5" />}
                        <span>Pindahkan Tiket</span>
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* 5. Modal Penarikan & Rollback Data (Recall & Rollback Modal - Supervisor Only) */}
            {recallModalOpen && isSupervisor && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-2xl w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92dvh] sm:max-h-[90vh]">
                  {/* Modal Header */}
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div className="flex items-center gap-2.5">
                      <div className="w-8 h-8 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center border border-rose-200 shrink-0">
                        <RotateCcw className="w-4 h-4" />
                      </div>
                      <div>
                        <h3 className="font-extrabold text-slate-900 text-sm sm:text-base">
                          Tarik Antrean & Rollback Data
                        </h3>
                        <p className="text-[11px] text-slate-500">
                          Kelola penarikan tiket dari antrean QA Evaluator atau rollback berkas impor Excel
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setRecallModalOpen(false)}
                      className="p-1 rounded-lg text-slate-400 hover:text-slate-600 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  {/* Modal Sub-Tabs */}
                  <div className="flex border-b border-slate-200 bg-slate-50 px-4 sm:px-5 shrink-0">
                    <button
                      type="button"
                      onClick={() => setRecallActiveTab('recall_queue')}
                      className={`py-2.5 px-3 text-xs font-bold border-b-2 flex items-center gap-1.5 transition cursor-pointer ${recallActiveTab === 'recall_queue'
                        ? 'border-rose-600 text-rose-700 bg-white'
                        : 'border-transparent text-slate-500 hover:text-slate-800'
                        }`}
                    >
                      <RotateCcw className="w-3.5 h-3.5" />
                      <span>Tarik Antrean Sampling</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        setRecallActiveTab('import_batches');
                        fetchImportBatches();
                      }}
                      className={`py-2.5 px-3 text-xs font-bold border-b-2 flex items-center gap-1.5 transition cursor-pointer ${recallActiveTab === 'import_batches'
                        ? 'border-rose-600 text-rose-700 bg-white'
                        : 'border-transparent text-slate-500 hover:text-slate-800'
                        }`}
                    >
                      <History className="w-3.5 h-3.5" />
                      <span>Riwayat Berkas & Rollback Batch</span>
                      {importBatchesList.length > 0 && (
                        <span className="px-1.5 py-0.2 rounded-full text-[10px] bg-rose-100 text-rose-800 font-mono">
                          {importBatchesList.length}
                        </span>
                      )}
                    </button>
                  </div>

                  {/* Modal Body */}
                  <div className="flex-1 overflow-y-auto p-4 sm:p-5">
                    {recallActiveTab === 'recall_queue' ? (
                      <form onSubmit={handleRecallQueueSubmit} className="space-y-4">
                        <div>
                          <label className="block text-xs font-bold text-slate-800 mb-2">
                            Pilih Mode Penarikan Data (Periode {selectedMonth}):
                          </label>

                          <div className="space-y-2.5">
                            {/* Option 1: Assigned Only */}
                            <label
                              className={`block p-3 rounded-2xl border transition cursor-pointer ${recallMode === 'assigned_only'
                                ? 'bg-blue-50/70 border-blue-500 ring-2 ring-blue-500/20'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="flex items-start gap-2.5">
                                <input
                                  type="radio"
                                  name="recall_mode"
                                  value="assigned_only"
                                  checked={recallMode === 'assigned_only'}
                                  onChange={() => setRecallMode('assigned_only')}
                                  className="mt-0.5 accent-blue-600"
                                />
                                <div className="space-y-1">
                                  <div className="flex items-center gap-2 flex-wrap">
                                    <strong className="text-xs font-bold text-slate-900">
                                      Tarik Tiket Belum Dinilai Saja (ASSIGNED / IN PROGRESS)
                                    </strong>
                                    <span className="px-1.5 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800">
                                      Rekomendasi
                                    </span>
                                  </div>
                                  <p className="text-[11px] text-slate-500 leading-relaxed">
                                    Menarik kembali tiket yang belum selesai dinilai dari antrean QA Evaluator. Tiket yang sudah selesai dinilai (COMPLETED) <strong>tetap aman dan tersimpan</strong>.
                                  </p>
                                </div>
                              </div>
                            </label>

                            {/* Option 2: All Sampling */}
                            <label
                              className={`block p-3 rounded-2xl border transition cursor-pointer ${recallMode === 'all_sampling'
                                ? 'bg-amber-50/70 border-amber-500 ring-2 ring-amber-500/20'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="flex items-start gap-2.5">
                                <input
                                  type="radio"
                                  name="recall_mode"
                                  value="all_sampling"
                                  checked={recallMode === 'all_sampling'}
                                  onChange={() => setRecallMode('all_sampling')}
                                  className="mt-0.5 accent-amber-600"
                                />
                                <div className="space-y-1">
                                  <div className="flex items-center gap-2 flex-wrap">
                                    <strong className="text-xs font-bold text-slate-900">
                                      Kosongkan Antrean Belum Dinilai Periode Ini
                                    </strong>
                                    <span className="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800">
                                      Reset Antrean Aktif
                                    </span>
                                  </div>
                                  <p className="text-[11px] text-slate-500 leading-relaxed">
                                    Menarik seluruh tiket yang belum selesai dinilai untuk bulan {selectedMonth}. Seluruh tiket yang sudah dinilai QA (COMPLETED) <strong>tetap aman dan tersimpan</strong>.
                                  </p>
                                </div>
                              </div>
                            </label>

                            {/* Option 3: Wipe Raw + Sampling */}
                            <label
                              className={`block p-3 rounded-2xl border transition cursor-pointer ${recallMode === 'wipe_imported_data'
                                ? 'bg-rose-50/70 border-rose-500 ring-2 ring-rose-500/20'
                                : 'bg-white border-slate-200 hover:bg-slate-50'
                                }`}
                            >
                              <div className="flex items-start gap-2.5">
                                <input
                                  type="radio"
                                  name="recall_mode"
                                  value="wipe_imported_data"
                                  checked={recallMode === 'wipe_imported_data'}
                                  onChange={() => setRecallMode('wipe_imported_data')}
                                  className="mt-0.5 accent-rose-600"
                                />
                                <div className="space-y-1">
                                  <div className="flex items-center gap-2 flex-wrap">
                                    <strong className="text-xs font-bold text-slate-900">
                                      Tarik Antrean & Bersihkan Cadangan Mentah Impor
                                    </strong>
                                    <span className="px-1.5 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-800">
                                      Bersihkan Cadangan Mentah
                                    </span>
                                  </div>
                                  <p className="text-[11px] text-slate-500 leading-relaxed">
                                    Menarik tiket yang belum dinilai dan membersihkan pool cadangan mentah CRM periode {selectedMonth}. Seluruh histori pengerjaan QA (COMPLETED) dan skor evaluasi <strong>tidak akan pernah terhapus</strong>.
                                  </p>
                                </div>
                              </div>
                            </label>
                          </div>
                        </div>

                        {/* Additional Scope Filter */}
                        <div className="p-3.5 bg-slate-50 border border-slate-200 rounded-2xl space-y-3">
                          <span className="text-[11px] font-bold text-slate-700 block">
                            Batasi Cakupan Penarikan (Opsional):
                          </span>
                          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                              <label className="block text-[11px] text-slate-500 mb-1">Filter Saluran:</label>
                              <select
                                value={recallChannel}
                                onChange={(e) => setRecallChannel(e.target.value)}
                                className="w-full p-2 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-rose-500 focus:outline-none"
                              >
                                {CANONICAL_CHANNEL_OPTIONS.map((o) => (
                                  <option key={o.value} value={o.value}>{o.label}</option>
                                ))}
                              </select>
                            </div>

                            <div>
                              <label className="block text-[11px] text-slate-500 mb-1">Filter QA Evaluator:</label>
                              <select
                                value={recallEvaluator}
                                onChange={(e) => setRecallEvaluator(e.target.value)}
                                className="w-full p-2 bg-white border border-slate-300 rounded-xl text-xs text-slate-900 focus:ring-2 focus:ring-rose-500 focus:outline-none"
                              >
                                {qaEvaluatorOptions.map((o) => (
                                  <option key={o.value} value={o.value}>{o.label}</option>
                                ))}
                              </select>
                            </div>
                          </div>
                        </div>

                        {/* Perlindungan Sticky Lock Target CSO saat Tarik Data / Reset */}
                        <div className="p-3.5 bg-indigo-50/60 border border-indigo-200 rounded-2xl space-y-2">
                          <span className="text-[11px] font-bold text-indigo-950 block">
                            🔒 Kebijakan Slot Target CSO (Target 1 &amp; Target 2):
                          </span>
                          <div className="space-y-1.5 text-[11px]">
                            <label className="flex items-start gap-2 cursor-pointer">
                              <input
                                type="radio"
                                name="recall_sticky_policy"
                                checked={!recallReleaseUncompletedLock}
                                onChange={() => setRecallReleaseUncompletedLock(false)}
                                className="mt-0.5 accent-indigo-600"
                              />
                              <div>
                                <strong className="text-slate-900">Pertahankan Lock CSO Melekat (Rekomendasi Default)</strong>
                                <p className="text-[10px] text-slate-600">Nama CSO yang sudah masuk Target 1/2 tetap terkunci <strong>1 (tidak ter-reset ke 0)</strong> &amp; tidak didistribusikan ulang saat reset.</p>
                              </div>
                            </label>
                            <label className="flex items-start gap-2 cursor-pointer">
                              <input
                                type="radio"
                                name="recall_sticky_policy"
                                checked={recallReleaseUncompletedLock}
                                onChange={() => setRecallReleaseUncompletedLock(true)}
                                className="mt-0.5 accent-amber-600"
                              />
                              <div>
                                <strong className="text-slate-900">Tarik &amp; Buka Kunci Slot Tiket Belum Dinilai (Cari Pengganti)</strong>
                                <p className="text-[10px] text-slate-600">Khusus tiket belum selesai (<em>ASSIGNED</em>/error) dibuka lagi ke <strong>0</strong> agar mendapat tiket pengganti; tiket <strong>COMPLETED tetap melekat 1</strong>.</p>
                              </div>
                            </label>
                          </div>
                        </div>

                        <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                          <button
                            type="button"
                            onClick={() => setRecallModalOpen(false)}
                            className="px-3.5 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
                          >
                            Batal
                          </button>
                          <button
                            type="submit"
                            disabled={recallingQueue}
                            className="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-black shadow-md flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                          >
                            {recallingQueue ? <RefreshCw className="w-3.5 h-3.5 animate-spin" /> : <RotateCcw className="w-3.5 h-3.5" />}
                            <span>Konfirmasi Tarik Data</span>
                          </button>
                        </div>
                      </form>
                    ) : (
                      <div className="space-y-3">
                        <div className="p-3 bg-slate-50 border border-slate-200 rounded-2xl text-xs text-slate-600 leading-relaxed">
                          Setiap berkas Excel (<em>ListTicketingRetail</em> / <em>QSF</em>) yang disetor oleh Supervisor tercatat di bawah ini. Anda dapat menarik dan menghapus satu berkas tertentu beserta tiket sampling yang dibentuk darinya.
                        </div>

                        {loadingBatches ? (
                          <div className="py-12 text-center text-slate-500">
                            <RefreshCw className="w-5 h-5 text-rose-600 animate-spin mx-auto mb-2" />
                            <p className="text-xs font-semibold">Memuat riwayat berkas impor...</p>
                          </div>
                        ) : importBatchesList.length === 0 ? (
                          <div className="py-12 text-center text-slate-400">
                            <FileSpreadsheet className="w-8 h-8 text-slate-300 mx-auto mb-2" />
                            <p className="text-xs font-bold text-slate-700">Belum ada riwayat berkas impor</p>
                            <p className="text-[11px] text-slate-400">Berkas yang disetor oleh Supervisor akan muncul di sini.</p>
                          </div>
                        ) : (
                          <div className="space-y-2.5">
                            {importBatchesList.map((batch) => (
                              <div
                                key={batch.id}
                                className="p-3.5 bg-white border border-slate-200 rounded-2xl shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:border-slate-300 transition"
                              >
                                <div className="space-y-1 min-w-0 flex-1">
                                  <div className="flex items-center gap-2 flex-wrap">
                                    <FileSpreadsheet className="w-4 h-4 text-emerald-600 shrink-0" />
                                    <strong className="text-xs font-bold text-slate-900 truncate">
                                      {batch.file_name}
                                    </strong>
                                    <span className="px-1.5 py-0.5 rounded text-[10px] font-bold bg-slate-100 text-slate-700 border border-slate-200">
                                      {batch.channel || 'Inbound'}
                                    </span>
                                  </div>

                                  <div className="flex items-center gap-3 text-[11px] text-slate-500 flex-wrap">
                                    <span>Waktu: <strong>{batch.created_at}</strong></span>
                                    <span>•</span>
                                    <span>Uploader: <strong>{batch.uploader_name}</strong></span>
                                    <span>•</span>
                                    <span>Total Baris: <strong>{batch.total_rows}</strong></span>
                                    <span>•</span>
                                    <span className="text-emerald-700 font-semibold">Asesmen: {batch.assessment_count}</span>
                                  </div>
                                </div>

                                <button
                                  type="button"
                                  onClick={() => handleRollbackBatch(batch)}
                                  disabled={rollingBackBatchId === batch.id}
                                  className="px-3 py-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs border border-rose-200 flex items-center justify-center gap-1.5 transition cursor-pointer shrink-0 disabled:opacity-50"
                                  title="Tarik & Rollback Berkas Ini"
                                >
                                  {rollingBackBatchId === batch.id ? (
                                    <RefreshCw className="w-3.5 h-3.5 animate-spin text-rose-600" />
                                  ) : (
                                    <Trash2 className="w-3.5 h-3.5" />
                                  )}
                                  <span>Tarik Berkas Ini</span>
                                </button>
                              </div>
                            ))}
                          </div>
                        )}

                        <div className="flex justify-end pt-3 border-t border-slate-100">
                          <button
                            type="button"
                            onClick={() => setRecallModalOpen(false)}
                            className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
                          >
                            Tutup
                          </button>
                        </div>
                      </div>
                    )}
                  </div>
                </div>
              </div>,
              document.body
            )}

            {/* 5. MODAL TAMBAH TIKET SPV (RULE 1 & RULE 3: BATAS WAKTU 1 HARI) */}
            {showExtraQuotaModal && isSupervisor && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-3xl max-w-xl w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92vh]">
                  {/* Header */}
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div className="flex items-center gap-2.5">
                      <div className="w-9 h-9 rounded-xl bg-amber-100 text-amber-900 flex items-center justify-center flex-shrink-0">
                        <Sparkles className="w-5 h-5 text-amber-600" />
                      </div>
                      <div>
                        <h3 className="font-black text-slate-900 text-sm">
                          Akses Tambah Tiket Supervisor
                        </h3>
                        <p className="text-[11px] text-slate-500">
                          Batas Waktu: <strong>1 Hari (24 Jam)</strong> • Periode: <strong className="font-mono">{selectedMonth}</strong>
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setShowExtraQuotaModal(false)}
                      className="p-1 rounded-lg text-slate-400 hover:text-slate-600 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  {/* Sub-tab Switcher */}
                  <div className="flex items-center gap-1 border-b border-slate-200 bg-slate-50 px-4 pt-2 shrink-0">
                    <button
                      type="button"
                      onClick={() => setExtraQuotaActiveTab('requests')}
                      className={`px-3 py-2 text-xs font-bold border-b-2 transition flex items-center gap-1.5 cursor-pointer ${extraQuotaActiveTab === 'requests'
                        ? 'border-amber-500 text-amber-900 bg-white rounded-t-lg'
                        : 'border-transparent text-slate-500 hover:text-slate-800'
                        }`}
                    >
                      <Inbox className="w-3.5 h-3.5" />
                      <span>Permintaan QA</span>
                      <span className="px-1.5 py-0.2 rounded text-[10px] bg-amber-100 text-amber-900 font-mono font-bold">
                        {pendingQuotaRequests.filter(r => r.status === 'PENDING').length}
                      </span>
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        setExtraQuotaActiveTab('manual');
                        fetchDeficitAnalysis(extraQuotaTargetQa || undefined);
                      }}
                      className={`px-3 py-2 text-xs font-bold border-b-2 transition flex items-center gap-1.5 cursor-pointer ${extraQuotaActiveTab === 'manual'
                        ? 'border-amber-500 text-amber-900 bg-white rounded-t-lg'
                        : 'border-transparent text-slate-500 hover:text-slate-800'
                        }`}
                    >
                      <Sparkles className="w-3.5 h-3.5" />
                      <span>Beri Kuota Manual</span>
                    </button>
                  </div>

                  {/* Content Area */}
                  <div className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-4">
                    {/* Alert 1-Day Validity Notice */}
                    <div className="p-3 bg-amber-50 border border-amber-200 rounded-2xl space-y-1">
                      <div className="text-[11px] font-bold text-amber-950 flex items-center gap-1.5">
                        <Clock className="w-3.5 h-3.5 text-amber-600 flex-shrink-0" />
                        <span>Ketentuan Masa Berlaku:</span>
                      </div>
                      <p className="text-[10px] text-amber-900 leading-relaxed">
                        Tiket tambahan yang diberikan memiliki masa aktif <strong>1 hari (24 Jam)</strong>. Jika tidak selesai dinilai dalam 24 jam, tiket tambahan yang berlebih akan kedaluwarsa.
                      </p>
                    </div>

                    {/* Live Raw Pool Status in Extra Quota Modal */}
                    <div className="p-3 bg-slate-50 border border-slate-200 rounded-2xl flex items-center justify-between text-xs">
                      <div className="flex items-center gap-2">
                        <Database className="w-4 h-4 text-blue-700" />
                        <span className="text-slate-700 font-medium">Sisa Tiket Mentah Cadangan (Pool):</span>
                      </div>
                      <div className="flex items-center gap-2">
                        <span className="font-mono font-black text-emerald-800 bg-emerald-100 px-2 py-0.5 rounded-md border border-emerald-200 text-xs">
                          {(deficitAnalysis?.total_pool_available ?? bucketData?.stats?.raw_buffer_remaining ?? 0).toLocaleString('id-ID')} Tiket
                        </span>
                        <span className="text-[10px] text-slate-400">
                          (Total: {(bucketData?.stats?.raw_total_imported || 0).toLocaleString('id-ID')})
                        </span>
                      </div>
                    </div>

                    {extraQuotaActiveTab === 'requests' ? (
                      <div className="space-y-3">
                        {loadingQuotaRequests ? (
                          <div className="py-10 text-center text-slate-500 space-y-2">
                            <RefreshCw className="w-5 h-5 text-amber-600 animate-spin mx-auto" />
                            <p className="text-xs">Memuat daftar permintaan kuota...</p>
                          </div>
                        ) : pendingQuotaRequests.length === 0 ? (
                          <div className="py-10 text-center text-slate-400 space-y-1">
                            <Inbox className="w-8 h-8 text-slate-300 mx-auto" />
                            <p className="text-xs font-bold text-slate-700">Tidak ada permintaan tambahan kuota</p>
                            <p className="text-[11px] text-slate-400">
                              Evaluator QA dapat mengajukan penambahan tiket dari lembar kerja sampling.
                            </p>
                          </div>
                        ) : (
                          <div className="space-y-2.5">
                            {pendingQuotaRequests.map((req) => (
                              <div
                                key={req.id}
                                className="p-3.5 bg-white border border-slate-200 rounded-2xl shadow-2xs space-y-2"
                              >
                                <div className="flex items-center justify-between gap-2">
                                  <div className="flex items-center gap-2">
                                    <span className="font-bold text-slate-900 text-xs">{req.evaluator_name}</span>
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-amber-100 text-amber-900 font-mono">
                                      +{req.requested_count} Tiket
                                    </span>
                                  </div>
                                  <span className={`px-2 py-0.5 rounded text-[10px] font-bold ${req.status === 'APPROVED'
                                    ? 'bg-emerald-100 text-emerald-800'
                                    : req.status === 'REJECTED'
                                      ? 'bg-rose-100 text-rose-800'
                                      : 'bg-amber-100 text-amber-800 animate-pulse'
                                    }`}>
                                    {req.status}
                                  </span>
                                </div>

                                <p className="text-xs text-slate-600 bg-slate-50 p-2 rounded-xl">
                                  "{req.reason}"
                                </p>

                                <div className="flex items-center justify-between gap-2 pt-1 border-t border-slate-100 text-[11px] text-slate-400">
                                  <span>Diajukan: {req.created_at}</span>
                                  {req.status === 'PENDING' && (
                                    <button
                                      type="button"
                                      onClick={() => handleApproveQuotaRequest(req)}
                                      disabled={grantingQuota}
                                      className="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center gap-1 cursor-pointer transition active:scale-95 disabled:opacity-50"
                                    >
                                      {grantingQuota ? <RefreshCw className="w-3 h-3 animate-spin" /> : <Check className="w-3 h-3" />}
                                      <span>Setujui (+{req.requested_count} Tiket)</span>
                                    </button>
                                  )}
                                </div>
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    ) : (
                      <form onSubmit={handleGrantExtraQuotaSubmit} className="space-y-3.5 text-xs">
                        {/* 1. Select QA Evaluator */}
                        <div>
                          <label className="block font-bold text-slate-800 mb-1">
                            Pilih QA Evaluator Penerima:
                          </label>
                          <CustomSelect
                            value={extraQuotaTargetQa}
                            onChange={(e) => handleSelectTargetQa(e.target.value)}
                            options={qaEvaluatorOptions.filter(o => o.value !== 'all')}
                            className="w-full"
                            buttonClassName="bg-white border-slate-300 py-2 text-xs font-bold"
                            placeholder="-- Pilih QA Evaluator --"
                          />
                        </div>

                        {/* 2. Live Deficit & Balance Breakdown for Selected QA */}
                        {(() => {
                          if (!extraQuotaTargetQa) return null;
                          const currentQaDeficit = deficitAnalysis?.evaluators?.find(
                              (e) => e.evaluator_name?.toUpperCase() === extraQuotaTargetQa?.toUpperCase()
                            ) || deficitAnalysis?.selected_qa_analysis;

                          if (!currentQaDeficit) return null;

                          return (
                            <div className="p-3 bg-slate-50 border border-slate-200 rounded-2xl space-y-2.5">
                              <div className="flex items-center justify-between flex-wrap gap-2">
                                <div className="flex items-center gap-2">
                                  <span className="font-black text-slate-900 text-xs">
                                    {currentQaDeficit.evaluator_name}
                                  </span>
                                  {currentQaDeficit.is_deficit ? (
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-rose-100 text-rose-800 border border-rose-200 flex items-center gap-1 font-mono">
                                      <AlertCircle className="w-3 h-3 text-rose-600 shrink-0" />
                                      Defisit {currentQaDeficit.deficit_count} Tiket ({currentQaDeficit.total_today}/{currentQaDeficit.target_today})
                                    </span>
                                  ) : (
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200 flex items-center gap-1">
                                      <CheckCircle2 className="w-3 h-3 text-emerald-600 shrink-0" />
                                      Kuota Seimbang ({currentQaDeficit.total_today}/{currentQaDeficit.target_today})
                                    </span>
                                  )}
                                </div>

                                {currentQaDeficit.is_deficit && currentQaDeficit.recommended_category && (
                                  <button
                                    type="button"
                                    onClick={() => handleApplyDeficitMitigation(currentQaDeficit)}
                                    className="px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-600 text-slate-950 font-black text-[11px] shadow-2xs transition cursor-pointer flex items-center gap-1 active:scale-95"
                                    title="Satu klik isi otomatis kategori & kuota rekomendasi"
                                  >
                                    <Zap className="w-3.5 h-3.5 text-slate-950 fill-current shrink-0" />
                                    <span>⚡ Auto-Set: +{currentQaDeficit.recommended_count} {currentQaDeficit.recommended_category}</span>
                                  </button>
                                )}
                              </div>

                              {/* Progress per Category */}
                              <div className="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
                                {[
                                  { key: 'INFORMASI', label: 'Informasi', color: 'indigo' },
                                  { key: 'GANGGUAN', label: 'Gangguan', color: 'rose' },
                                  { key: 'KELUHAN', label: 'Keluhan', color: 'purple' },
                                  { key: 'PERMOHONAN', label: 'Permohonan', color: 'emerald' },
                                ].map(cat => {
                                  const curr = currentQaDeficit.current_categories?.[cat.key] || 0;
                                  const tgt = currentQaDeficit.target_categories?.[cat.key] || 0;
                                  const isShort = curr < tgt;
                                  const poolCount = deficitAnalysis?.pool_availability?.[cat.key] ?? 0;
                                  return (
                                    <div
                                      key={cat.key}
                                      className={`p-2 rounded-xl border text-[11px] transition ${isShort
                                        ? 'bg-amber-50/80 border-amber-300 ring-1 ring-amber-300/40'
                                        : 'bg-white border-slate-200'
                                        }`}
                                    >
                                      <div className="flex items-center justify-between font-bold">
                                        <span className="text-slate-700">{cat.label}</span>
                                        <span className={`font-mono text-xs ${isShort ? 'text-amber-900 font-black' : 'text-slate-800'}`}>
                                          {curr} / {tgt}
                                        </span>
                                      </div>
                                      <div className="flex items-center justify-between text-[10px] mt-1 pt-1 border-t border-slate-100 text-slate-500">
                                        <span>Pool:</span>
                                        <span className={`font-mono font-semibold ${poolCount === 0 ? 'text-rose-600 font-bold' : 'text-emerald-700'}`}>
                                          {poolCount.toLocaleString('id-ID')}
                                        </span>
                                      </div>
                                    </div>
                                  );
                                })}
                              </div>

                              {currentQaDeficit.explanation && (
                                <div className="text-[10px] text-slate-600 bg-white p-2 rounded-xl border border-slate-200 leading-relaxed">
                                  💡 <strong>Analisis Sistem:</strong> {currentQaDeficit.explanation}
                                </div>
                              )}
                            </div>
                          );
                        })()}

                        {/* 4. Target Kategori Tiket (Mitigasi Presisi Tiket Dummy & Defisit) */}
                        <div>
                          <div className="flex items-center justify-between mb-1.5">
                            <label className="block font-bold text-slate-800">
                              Target Kategori Tiket (Bisa Ceklis Multi-Kategori):
                            </label>
                            <span className="text-[10px] text-blue-700 bg-blue-50 px-2 py-0.5 rounded-full border border-blue-200 font-bold flex items-center gap-1">
                              <Check className="w-3 h-3 text-blue-600" />
                              <span>Multi-Kategori Aktif</span>
                            </span>
                          </div>

                          <div className="grid grid-cols-2 sm:grid-cols-3 gap-1.5 mb-1.5">
                            {[
                              { id: 'all', label: '🌐 Semua Kategori', desc: 'Otomatis berimbang', activeBg: 'bg-slate-100 text-slate-900 border-slate-700' },
                              { id: 'INFORMASI', label: '🟣 Informasi', desc: 'Produk, tagihan, info', activeBg: 'bg-indigo-50 text-indigo-950 border-indigo-600' },
                              { id: 'GANGGUAN', label: '🔴 Gangguan', desc: 'LOS, teknis, lambat', activeBg: 'bg-rose-50 text-rose-950 border-rose-600' },
                              { id: 'KELUHAN', label: '🟣 Keluhan', desc: 'Komplain, SLA lambat', activeBg: 'bg-purple-50 text-purple-950 border-purple-600' },
                              { id: 'PERMOHONAN', label: '🟢 Permohonan', desc: 'Pasang baru, mutasi', activeBg: 'bg-emerald-50 text-emerald-950 border-emerald-600' },
                            ].map((cat) => {
                              const currentQa = extraQuotaTargetQa ? (
                                deficitAnalysis?.evaluators?.find(
                                  (e) => e.evaluator_name?.toUpperCase() === extraQuotaTargetQa?.toUpperCase()
                                ) || deficitAnalysis?.selected_qa_analysis
                              ) : null;
                              const curr = currentQa?.current_categories?.[cat.id];
                              const tgt = currentQa?.target_categories?.[cat.id];
                              const isDeficitCat = curr !== undefined && tgt !== undefined && curr < tgt;
                              const isRecommended = currentQa?.recommended_category === cat.id;
                              const isSelected = extraQuotaCategories.includes(cat.id);
                              const poolCount = cat.id === 'all'
                                ? (deficitAnalysis?.total_pool_available ?? deficitAnalysis?.pool_availability?.TOTAL ?? bucketData?.stats?.raw_buffer_remaining ?? 0)
                                : (deficitAnalysis?.pool_availability?.[cat.id] ?? deficitAnalysis?.pool_availability?.[cat.id?.toUpperCase()] ?? 0);

                              return (
                                <button
                                  key={cat.id}
                                  type="button"
                                  onClick={() => handleToggleCategory(cat.id)}
                                  className={`p-2 rounded-xl text-left border transition cursor-pointer flex flex-col justify-between relative ${isSelected
                                    ? `${cat.activeBg} ring-2 ring-blue-500/40 shadow-xs font-black`
                                    : 'bg-white border-slate-200 hover:bg-slate-50 text-slate-700'
                                    }`}
                                >
                                  {isRecommended && (
                                    <span className="absolute -top-1.5 -right-1.5 px-1.5 py-0.2 bg-amber-500 text-slate-950 font-black text-[9px] rounded-full shadow-2xs">
                                      ⚡ Rekomendasi
                                    </span>
                                  )}
                                  <div>
                                    <div className="flex items-center justify-between gap-1 mb-0.5">
                                      <div className="flex items-center gap-1.5 min-w-0">
                                        <div className={`w-4 h-4 rounded border flex items-center justify-center transition shrink-0 ${
                                          isSelected
                                            ? 'bg-blue-600 border-blue-600 text-white shadow-2xs'
                                            : 'border-slate-300 bg-white hover:border-slate-400'
                                        }`}>
                                          {isSelected && <Check className="w-3 h-3 stroke-[3]" />}
                                        </div>
                                        <span className="font-bold text-xs leading-tight truncate">{cat.label}</span>
                                      </div>
                                      {curr !== undefined && tgt !== undefined && (
                                        <span className={`font-mono text-[10px] px-1 py-0.2 rounded font-bold shrink-0 ${isDeficitCat ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-slate-100 text-slate-600'
                                          }`}>
                                          {curr}/{tgt}
                                        </span>
                                      )}
                                    </div>
                                    <span className="text-[10px] text-slate-500 block truncate pl-5 mt-0.5">{cat.desc}</span>
                                  </div>

                                  <div className="mt-1 pt-1 border-t border-slate-100 flex items-center justify-between text-[9px] pl-5">
                                    <span className="text-slate-400">Stok Pool:</span>
                                    <span className={`font-mono font-bold ${loadingDeficitAnalysis ? 'text-slate-400 animate-pulse text-[10px]' : poolCount === 0 ? 'text-rose-600' : 'text-emerald-700'}`}>
                                      {loadingDeficitAnalysis ? 'Memuat...' : poolCount === 0 ? '0 (Habis)' : poolCount.toLocaleString('id-ID')}
                                    </span>
                                  </div>
                                </button>
                              );
                            })}
                          </div>

                          <p className="text-[10px] text-slate-500 leading-relaxed">
                            {!extraQuotaCategories.includes('all') ? (
                              <span className="text-blue-700 font-medium">
                                ✓ Tiket yang dialokasikan dipastikan <strong>hanya berkategori: {extraQuotaCategories.join(', ')}</strong> dari pool cadangan ({extraQuotaCategories.length > 1 ? `dialokasikan seimbang per kategori: ±${Math.floor((parseInt(extraQuotaCount, 10) || 1) / extraQuotaCategories.length)} tiket/kategori` : 'dialokasikan 100% presisi'}, otomatis memfilter dan mengecualikan tiket dummy).
                              </span>
                            ) : (
                              <span>✓ Tiket akan dialokasikan secara berimbang dari seluruh kategori transaksi mentah cadangan.</span>
                            )}
                          </p>
                        </div>

                        <div>
                          <label className="block font-bold text-slate-800 mb-1">
                            Jumlah Tambahan Tiket:
                          </label>
                          <div className="grid grid-cols-3 sm:grid-cols-6 gap-1.5 mb-2">
                            {[1, 2, 5, 10, 15, 20].map((num) => (
                              <button
                                key={num}
                                type="button"
                                onClick={() => setExtraQuotaCount(num)}
                                className={`py-1.5 rounded-lg font-mono font-bold text-xs border transition cursor-pointer ${extraQuotaCount === num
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
                            value={extraQuotaCount}
                            onChange={(e) => setExtraQuotaCount(e.target.value)}
                            className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold"
                            placeholder="Atau ketik jumlah tiket..."
                            required
                          />
                        </div>

                        <div>
                          <label className="block font-bold text-slate-800 mb-1">
                            Alasan Tambahan Kuota:
                          </label>
                          <textarea
                            value={extraQuotaReason}
                            onChange={(e) => setExtraQuotaReason(e.target.value)}
                            placeholder="Ketik alasan pemberian kuota sampling ekstra..."
                            rows={2}
                            className="w-full p-2.5 bg-slate-50 border border-slate-300 rounded-xl text-xs"
                            required
                          />
                        </div>

                        <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                          <button
                            type="button"
                            onClick={() => setShowExtraQuotaModal(false)}
                            className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
                          >
                            Batal
                          </button>
                          <button
                            type="submit"
                            disabled={grantingQuota || !extraQuotaTargetQa || extraQuotaCount <= 0}
                            className="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5 border border-amber-600 disabled:opacity-50"
                          >
                            {grantingQuota ? (
                              <>
                                <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                                <span>Memproses...</span>
                              </>
                            ) : (
                              <>
                                <Sparkles className="w-3.5 h-3.5" />
                                <span>
                                  {!extraQuotaCategories.includes('all')
                                    ? `Beri +${extraQuotaCount} Tiket (${extraQuotaCategories.join(' & ')}) (Valid 24 Jam)`
                                    : `Beri +${extraQuotaCount} Tiket (Valid 24 Jam)`}
                                </span>
                              </>
                            )}
                          </button>
                        </div>
                      </form>
                    )}
                  </div>
                </div>
              </div>,
              document.body
            )}
            {/* 6. MODAL DISTRIBUSI HARIAN & KUSTOMISASI KOMPOSISI PER BULAN */}
            {showDailyDistModal && isSupervisor && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150">
                <div className="bg-white rounded-t-3xl sm:rounded-3xl max-w-2xl w-full shadow-2xl border border-slate-200 flex flex-col overflow-hidden max-h-[92dvh] sm:max-h-[90vh]">
                  {/* Modal Header */}
                  <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between shrink-0 bg-white">
                    <div className="flex items-center gap-2.5">
                      <div className="w-9 h-9 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center border border-blue-200 shrink-0">
                        <SlidersHorizontal className="w-5 h-5 text-blue-600" />
                      </div>
                      <div>
                        <div className="flex items-center gap-2">
                          <h3 className="font-extrabold text-slate-900 text-sm sm:text-base">
                            Distribusi Sampling Harian ({dailyTotalPerQa} Tiket / QA)
                          </h3>
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-blue-100 text-blue-800 border border-blue-200">
                            {compositionTab === 'kategori' ? '4 Kategori' : compositionTab === 'non_achieve' ? 'Non Achieve' : '7 Layanan Baku'}
                          </span>
                        </div>
                        <p className="text-[11px] text-slate-500">
                          Kustomisasi komposisi 7 Layanan & 4 Kategori per QA • Periode <strong className="font-mono">{selectedMonth}</strong>
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setShowDailyDistModal(false)}
                      disabled={distributingDaily}
                      className="p-1.5 rounded-xl text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer disabled:opacity-40"
                    >
                      <X className="w-5 h-5" />
                    </button>
                  </div>

                  {/* Modal Body */}
                  <form onSubmit={handleExecuteDailyDistribution} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-4">
                    {/* Info Card Banner */}
                    <div className="p-3 bg-blue-50/70 border border-blue-200 rounded-2xl flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div className="flex items-start gap-2 text-xs text-blue-950 font-medium">
                        <Info className="w-4 h-4 text-blue-600 shrink-0 mt-0.5" />
                        <div>
                          <span>
                            <strong>Formula 2027 (Merata 2x/CSO • Tanpa Back Office):</strong> Digilive All bersumber dari <strong>iChat</strong> (<strong>I-Chat</strong>, <strong>Layanan DM</strong>, <strong>Comment Instagram</strong>, <strong>Google Play</strong> — patuh kunci SPV S.1/S.2).
                          </span>
                          <span className="block text-[10.5px] text-blue-800/80 mt-0.5">
                            Non-Digilive bersumber dari <strong>iCRM</strong> (<strong>Inbound</strong>, <strong>Email</strong>, <strong>Outbound Call</strong>). Setiap CSO wajib 1x Tgl 1–15 (S.1) &amp; 1x Tgl 16–31 (S.2).
                          </span>
                        </div>
                      </div>
                      <button
                        type="button"
                        onClick={handleResetCompositionToDefault}
                        className="px-2.5 py-1 rounded-lg bg-white hover:bg-blue-100/50 text-blue-800 border border-blue-200 text-[11px] font-bold shrink-0 transition cursor-pointer shadow-2xs self-end sm:self-center"
                        title="Kembalikan ke Standar Formula 2027 (14 Bucket: I-Chat, Layanan DM, Comment IG, Google Play + Inbound)"
                      >
                        Reset Standar (14)
                      </button>
                    </div>

                    {/* Preset Cepat Pilihan SPV */}
                    <div className="p-3 rounded-2xl bg-slate-50/80 border border-slate-200/80 space-y-2">
                      <div className="flex items-center justify-between">
                        <span className="text-[11px] font-bold text-slate-700">Preset Cepat:</span>
                        {compositionSaving ? (
                          <span className="text-[10px] text-blue-600 font-semibold flex items-center gap-1 animate-pulse">
                            <RefreshCw className="w-3 h-3 animate-spin" /> Menyimpan...
                          </span>
                        ) : (
                          <span className="text-[10px] text-emerald-600 font-semibold flex items-center gap-1">
                            <Check className="w-3 h-3" /> Tersimpan Otomatis
                          </span>
                        )}
                      </div>

                      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        {[
                          { total: 14, title: '⭐ 14 Tiket', sub: 'Default 2027 (4 iChat + IB)' },
                          { total: 13, title: '13 Tiket Base', sub: '10 Digilive + 3 Inbound' },
                          { total: 15, title: '15 Tiket', sub: 'Target Ekstra 2027' },
                          { total: 20, title: '20 Tiket', sub: 'Volume Maksimal' },
                        ].map((preset) => {
                          const isActive = dailyTotalPerQa === preset.total;
                          return (
                            <button
                              key={preset.total}
                              type="button"
                              onClick={() => handleApplyPresetQuota(preset.total)}
                              className={`px-3 py-2 rounded-xl text-left cursor-pointer transition border flex flex-col justify-center ${
                                isActive
                                  ? 'bg-blue-600 text-white border-blue-600 shadow-sm ring-2 ring-blue-300/70'
                                  : 'bg-white hover:bg-slate-100/80 text-slate-700 border-slate-200 hover:border-slate-300'
                              }`}
                            >
                              <span className="text-xs font-extrabold leading-tight">{preset.title}</span>
                              <span className={`text-[10px] mt-0.5 leading-snug ${isActive ? 'text-blue-100 font-semibold' : 'text-slate-500 font-medium'}`}>
                                {preset.sub}
                              </span>
                            </button>
                          );
                        })}
                      </div>
                    </div>

                    {/* Sub-tab: 7 Layanan vs 4 Kategori vs Non Achieve */}
                    <div className="space-y-2.5 pt-1">
                      <div className="flex items-center border-b border-slate-200 overflow-x-auto scrollbar-none gap-1">
                        <button
                          type="button"
                          onClick={() => setCompositionTab('layanan')}
                          className={`pb-2 px-2.5 text-[11.5px] font-bold transition border-b-2 flex items-center gap-1 cursor-pointer whitespace-nowrap shrink-0 ${compositionTab === 'layanan'
                            ? 'border-blue-600 text-blue-700'
                            : 'border-transparent text-slate-500 hover:text-slate-700'
                            }`}
                        >
                          <Globe className="w-3.5 h-3.5 shrink-0" />
                          <span>7 Layanan ({dailyServiceTotal} Tiket)</span>
                          <span className="px-1.5 py-0.5 rounded-full text-[9px] bg-blue-100 text-blue-700 font-mono font-extrabold">Default</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => setCompositionTab('kategori')}
                          className={`pb-2 px-2.5 text-[11.5px] font-bold transition border-b-2 flex items-center gap-1 cursor-pointer whitespace-nowrap shrink-0 ${compositionTab === 'kategori'
                            ? 'border-indigo-600 text-indigo-700'
                            : 'border-transparent text-slate-500 hover:text-slate-700'
                            }`}
                        >
                          <Tag className="w-3.5 h-3.5 shrink-0" />
                          <span>4 Kategori ({dailyCategoryTotal} Tiket)</span>
                          {totalSelectedSubCount > 0 && (
                            <span className="px-1.5 py-0.5 rounded-full text-[9px] bg-indigo-100 text-indigo-700 font-mono font-extrabold">
                              {totalSelectedSubCount} Sub
                            </span>
                          )}
                        </button>
                        <button
                          type="button"
                          onClick={() => setCompositionTab('non_achieve')}
                          className={`pb-2 px-2.5 text-[11.5px] font-bold transition border-b-2 flex items-center gap-1 cursor-pointer whitespace-nowrap shrink-0 ${compositionTab === 'non_achieve'
                            ? 'border-amber-600 text-amber-800 bg-amber-50/40'
                            : 'border-transparent text-slate-500 hover:text-slate-700'
                            }`}
                        >
                          <AlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                          <span>Non Achieve</span>
                          <span className={`px-1.5 py-0.5 rounded-full text-[9px] font-mono font-extrabold ${qaExceptionsInDist.length > 0
                            ? 'bg-amber-500 text-white'
                            : 'bg-amber-100 text-amber-800'
                            }`}>
                            {qaExceptionsInDist.length > 0 ? `${qaExceptionsInDist.length} Dipilih` : `${(subCategoryReport?.summary?.unachieved_qa_count || 0)} QA`}
                          </span>
                        </button>
                      </div>

                      {compositionTab !== 'non_achieve' && dailyServiceTotal !== dailyCategoryTotal && (
                        <div className="p-2.5 rounded-xl bg-amber-50 border border-amber-200 flex items-center justify-between gap-2 text-xs">
                          <div className="flex items-center gap-1.5 text-amber-900 font-medium">
                            <AlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0" />
                            <span>Total 7 Layanan ({dailyServiceTotal} tiket) berbeda dengan Total 4 Kategori ({dailyCategoryTotal} tiket).</span>
                          </div>
                          <button
                            type="button"
                            onClick={() => {
                              if (compositionTab === 'kategori') {
                                setDailyServiceComposition(prev => harmonizeServiceComposition(dailyCategoryTotal, prev));
                                showToast(`7 Layanan disinkronkan ke ${dailyCategoryTotal} tiket.`);
                              } else {
                                setDailyComposition(prev => harmonizeCategoryComposition(dailyServiceTotal, prev));
                                showToast(`4 Kategori disinkronkan ke ${dailyServiceTotal} tiket.`);
                              }
                            }}
                            className="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-bold text-[11px] transition cursor-pointer shadow-2xs shrink-0"
                          >
                            {compositionTab === 'kategori' ? `Sinkronkan 7 Layanan (${dailyCategoryTotal} Tiket)` : `Sinkronkan 4 Kategori (${dailyServiceTotal} Tiket)`}
                          </button>
                        </div>
                      )}

                      {compositionTab === 'layanan' ? (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                          {/* 1. I-CHAT (MyIconnet) */}
                          <div className="p-3 rounded-2xl border border-emerald-200 bg-emerald-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-emerald-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">1. I-CHAT</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-emerald-100 text-emerald-800 shrink-0">MyIconnet</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">Digilive iChat • Mengacu S.1/S.2</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('I-CHAT', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition['I-CHAT'] ?? 7}
                                  onChange={(e) => handleServiceChange('I-CHAT', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-emerald-300 rounded-lg focus:ring-1 focus:ring-emerald-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('I-CHAT', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 2. LAYANAN DM (Instagram) */}
                          <div className="p-3 rounded-2xl border border-cyan-200 bg-cyan-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-cyan-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">2. LAYANAN DM</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-cyan-100 text-cyan-800 shrink-0">Instagram</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">DM Instagram • Mengacu S.1/S.2</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('LAYANAN DM', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition['LAYANAN DM'] ?? 2}
                                  onChange={(e) => handleServiceChange('LAYANAN DM', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-cyan-300 rounded-lg focus:ring-1 focus:ring-cyan-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('LAYANAN DM', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 3. COMMENT INSTAGRAM */}
                          <div className="p-3 rounded-2xl border border-pink-200 bg-pink-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-pink-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">3. COMMENT INSTAGRAM</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-pink-100 text-pink-800 shrink-0">Instagram Comment</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">Comment IG • Mengacu S.1/S.2</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('COMMENT INSTAGRAM', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition['COMMENT INSTAGRAM'] ?? 1}
                                  onChange={(e) => handleServiceChange('COMMENT INSTAGRAM', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-pink-300 rounded-lg focus:ring-1 focus:ring-pink-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('COMMENT INSTAGRAM', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 4. GOOGLE PLAY (Play Store Review) */}
                          <div className="p-3 rounded-2xl border border-indigo-200 bg-indigo-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-indigo-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">4. GOOGLE PLAY</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-indigo-100 text-indigo-800 shrink-0">Play Store</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">Play Store Review • Mengacu S.1/S.2</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('GOOGLE PLAY', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition['GOOGLE PLAY'] ?? 1}
                                  onChange={(e) => handleServiceChange('GOOGLE PLAY', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-indigo-300 rounded-lg focus:ring-1 focus:ring-indigo-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('GOOGLE PLAY', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 5. INBOUND */}
                          <div className="p-3 rounded-2xl border border-sky-200 bg-sky-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-sky-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">5. INBOUND</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-sky-100 text-sky-800 shrink-0">Non-Digilive</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">iCRM • Telepon 123</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('INBOUND', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition.INBOUND ?? 3}
                                  onChange={(e) => handleServiceChange('INBOUND', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-sky-300 rounded-lg focus:ring-1 focus:ring-sky-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('INBOUND', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 6. EMAIL */}
                          <div className="p-3 rounded-2xl border border-violet-200 bg-violet-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-violet-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">6. EMAIL</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-violet-100 text-violet-800 shrink-0">Non-Digilive</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">Email Inbound &amp; Outbound (iCRM)</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('EMAIL', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition.EMAIL ?? 0}
                                  onChange={(e) => handleServiceChange('EMAIL', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-violet-300 rounded-lg focus:ring-1 focus:ring-violet-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('EMAIL', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* 7. OUTBOND */}
                          <div className="p-3 rounded-2xl border border-amber-200 bg-amber-50/40 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                              <div className="flex items-center gap-1.5 min-w-0">
                                <span className="w-2 h-2 rounded-full bg-amber-500 shrink-0"></span>
                                <strong className="text-xs font-bold text-slate-900">7. OUTBOND</strong>
                              </div>
                              <span className="px-2 py-0.5 rounded-md text-[9.5px] font-bold bg-amber-100 text-amber-800 shrink-0">Non-Digilive</span>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                              <p className="text-[10.5px] text-slate-600 leading-tight">Outbound Call / OBC (iCRM)</p>
                              <div className="flex items-center gap-1 shrink-0">
                                <button
                                  type="button"
                                  onClick={() => handleStepService('OUTBOND', -1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  -
                                </button>
                                <input
                                  type="number"
                                  min="0"
                                  max="50"
                                  value={dailyServiceComposition.OUTBOND ?? 0}
                                  onChange={(e) => handleServiceChange('OUTBOND', e.target.value)}
                                  className="w-11 h-7 text-center font-mono font-bold text-xs bg-white border border-amber-300 rounded-lg focus:ring-1 focus:ring-amber-500 focus:outline-none"
                                />
                                <button
                                  type="button"
                                  onClick={() => handleStepService('OUTBOND', 1)}
                                  className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                >
                                  +
                                </button>
                              </div>
                            </div>
                          </div>

                          {/* Ringkasan Total 7 Layanan (Penyeimbang Grid 4x2) */}
                          <div className="p-3 rounded-2xl border border-dashed border-slate-300 bg-slate-50/80 flex items-center justify-between gap-2">
                            <div className="min-w-0">
                              <div className="flex items-center gap-1.5">
                                <span className={`w-2 h-2 rounded-full shrink-0 ${dailyServiceTotal === dailyCategoryTotal ? 'bg-emerald-500' : 'bg-amber-500'}`}></span>
                                <strong className="text-xs font-bold text-slate-800">Total 7 Layanan</strong>
                              </div>
                              <p className="text-[10.5px] text-slate-600 leading-tight mt-0.5">
                                {dailyServiceTotal === dailyCategoryTotal
                                  ? 'Sinkron dengan 4 Kategori'
                                  : `Selisih dgn 4 Kategori (${dailyCategoryTotal})`}
                              </p>
                            </div>
                            <span className={`px-3 py-1.5 rounded-xl font-mono font-extrabold text-xs border shrink-0 ${dailyServiceTotal === dailyCategoryTotal
                              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                              : 'bg-amber-50 text-amber-700 border-amber-200'
                              }`}>
                              {dailyServiceTotal} Tiket
                            </span>
                          </div>
                        </div>
                      ) : compositionTab === 'kategori' ? (
                        <div className="space-y-2.5">
                          <div className="flex items-center justify-between px-1 text-[10.5px] text-slate-500 flex-wrap gap-1.5">
                            <span>💡 Klik pada kartu kategori di bawah untuk membuka <strong>pop-up ceklis Sub-Kategori</strong> (terisolasi per kategori).</span>
                            {totalSelectedSubCount > 0 && (
                              <button
                                type="button"
                                onClick={() => setSelectedSubCategories({ ...EMPTY_SUB_CAT_MAP })}
                                className="text-rose-600 font-bold hover:underline cursor-pointer shrink-0 ml-2"
                              >
                                Reset Semua ({totalSelectedSubCount})
                              </button>
                            )}
                          </div>

                          {/* Kontrol Mode Filter Sub-Kategori & Cakupan Layanan */}
                          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <div className="p-2 rounded-xl bg-indigo-50/70 border border-indigo-200 flex items-center justify-between gap-2">
                              <span className="text-[10.5px] font-bold text-indigo-950 shrink-0">Filter Sub-Kat:</span>
                              <div className="inline-flex rounded-lg bg-white border border-indigo-200 p-0.5 text-[10px] font-bold">
                                <button
                                  type="button"
                                  onClick={() => setStrictSubCategory(true)}
                                  className={`px-2 py-0.5 rounded-md transition cursor-pointer ${strictSubCategory ? 'bg-indigo-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                                  title="Hanya ambil tiket yang sub-kategorinya dicentang"
                                >
                                  Ketat
                                </button>
                                <button
                                  type="button"
                                  onClick={() => setStrictSubCategory(false)}
                                  className={`px-2 py-0.5 rounded-md transition cursor-pointer ${!strictSubCategory ? 'bg-indigo-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                                  title="Utamakan ceklis dulu, isi sisa jika sub-kat tercentang habis"
                                >
                                  Prioritas
                                </button>
                              </div>
                            </div>
                            <div className="p-2 rounded-xl bg-blue-50/70 border border-blue-200 flex items-center justify-between gap-2">
                              <span className="text-[10.5px] font-bold text-blue-950 shrink-0">Cakupan Layanan:</span>
                              <div className="inline-flex rounded-lg bg-white border border-blue-200 p-0.5 text-[10px] font-bold">
                                <button
                                  type="button"
                                  onClick={() => setRespectServiceInCategory(true)}
                                  className={`px-2 py-0.5 rounded-md transition cursor-pointer ${respectServiceInCategory ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                                  title="Patuhi batas kuota pada tab 7 Layanan (I-Chat, Layanan DM, Comment IG, Google Play, Inbound, Email, Outbond)"
                                >
                                  Ikuti 7 Layanan
                                </button>
                                <button
                                  type="button"
                                  onClick={() => setRespectServiceInCategory(false)}
                                  className={`px-2 py-0.5 rounded-md transition cursor-pointer ${!respectServiceInCategory ? 'bg-blue-600 text-white shadow-2xs' : 'text-slate-600 hover:text-slate-900'}`}
                                  title="Buka semua 7 layanan aktif 2027 (tanpa Back Office) untuk memenuhi kategori & sub-kategori"
                                >
                                  Semua Layanan
                                </button>
                              </div>
                            </div>
                          </div>
                          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            {[
                              {
                                key: 'INFORMASI',
                                label: 'Informasi',
                                desc: 'Produk, tagihan, info',
                                dot: 'bg-indigo-500',
                                box: 'border-indigo-200 bg-indigo-50/30 hover:border-indigo-400 hover:bg-indigo-50/60',
                                inputBorder: 'border-indigo-300 focus:ring-indigo-500',
                                badge: 'bg-indigo-100 text-indigo-800',
                                chip: 'bg-indigo-600/10 text-indigo-800 border-indigo-200',
                              },
                              {
                                key: 'GANGGUAN',
                                label: 'Gangguan',
                                desc: 'LOS, lambat, teknis',
                                dot: 'bg-rose-500',
                                box: 'border-rose-200 bg-rose-50/30 hover:border-rose-400 hover:bg-rose-50/60',
                                inputBorder: 'border-rose-300 focus:ring-rose-500',
                                badge: 'bg-rose-100 text-rose-800',
                                chip: 'bg-rose-600/10 text-rose-800 border-rose-200',
                              },
                              {
                                key: 'KELUHAN',
                                label: 'Keluhan',
                                desc: 'Komplain, SLA lambat',
                                dot: 'bg-purple-500',
                                box: 'border-purple-200 bg-purple-50/30 hover:border-purple-400 hover:bg-purple-50/60',
                                inputBorder: 'border-purple-300 focus:ring-purple-500',
                                badge: 'bg-purple-100 text-purple-800',
                                chip: 'bg-purple-600/10 text-purple-800 border-purple-200',
                              },
                              {
                                key: 'PERMOHONAN',
                                label: 'Permohonan',
                                desc: 'Pasang baru, mutasi',
                                dot: 'bg-emerald-500',
                                box: 'border-emerald-200 bg-emerald-50/30 hover:border-emerald-400 hover:bg-emerald-50/60',
                                inputBorder: 'border-emerald-300 focus:ring-emerald-500',
                                badge: 'bg-emerald-100 text-emerald-800',
                                chip: 'bg-emerald-600/10 text-emerald-800 border-emerald-200',
                              },
                            ].map((cat) => {
                              const checkedList = selectedSubCategories[cat.key] || [];
                              const checkedInCat = checkedList.length;
                              return (
                                <div
                                  key={cat.key}
                                  onClick={() => {
                                    setSubCatChecklistFilter('');
                                    setSubCategoryPopupCat(cat.key);
                                  }}
                                  className={`p-3 rounded-2xl border ${cat.box} flex flex-col justify-between gap-2 cursor-pointer transition shadow-2xs`}
                                  title={`Klik untuk pilih sub-kategori ${cat.label}`}
                                >
                                  <div className="flex items-center justify-between gap-2">
                                    <div className="min-w-0">
                                      <div className="flex items-center gap-1.5">
                                        <span className={`w-2.5 h-2.5 rounded-full ${cat.dot} shrink-0`}></span>
                                        <strong className="text-xs font-bold text-slate-900">{cat.label}</strong>
                                      </div>
                                      <p className="text-[10px] text-slate-500 mt-0.5">{cat.desc}</p>
                                    </div>
                                    <div className="flex items-center gap-1 shrink-0" onClick={(e) => e.stopPropagation()}>
                                      <button
                                        type="button"
                                        onClick={() => handleStepComposition(cat.key, -1)}
                                        className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                      >
                                        -
                                      </button>
                                      <input
                                        type="number"
                                        min="0"
                                        max="50"
                                        value={dailyComposition[cat.key]}
                                        onChange={(e) => handleCompositionChange(cat.key, e.target.value)}
                                        className={`w-12 h-7 text-center font-mono font-bold text-xs bg-white border ${cat.inputBorder} rounded-lg focus:ring-1 focus:outline-none`}
                                      />
                                      <button
                                        type="button"
                                        onClick={() => handleStepComposition(cat.key, 1)}
                                        className="w-7 h-7 rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-100 flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs"
                                      >
                                        +
                                      </button>
                                    </div>
                                  </div>

                                  <div className="flex items-center gap-1 flex-wrap pt-1 border-t border-slate-200/60">
                                    <span className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9.5px] font-bold ${checkedInCat > 0 ? cat.badge : 'bg-white/80 text-slate-600 border border-slate-200'}`}>
                                      {checkedInCat > 0 ? `✓ ${checkedInCat} Sub-Kat Dipilih` : 'Pilih Sub-Kategori ▾'}
                                    </span>
                                    {(Number(dailyComposition[cat.key]) || 0) === 0 && checkedInCat > 0 && (
                                      <span className="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[9px] font-bold">
                                        Kuota 0 (Diabaikan)
                                      </span>
                                    )}
                                    {checkedList.slice(0, 2).map((subItem) => (
                                      <span key={subItem} className={`px-1.5 py-0.5 rounded border text-[9px] font-semibold truncate max-w-[95px] ${cat.chip}`} title={subItem}>
                                        {subItem}
                                      </span>
                                    ))}
                                    {checkedInCat > 2 && (
                                      <span className="text-[9px] font-bold text-slate-500">+{checkedInCat - 2}</span>
                                    )}
                                  </div>
                                </div>
                              );
                            })}
                          </div>
                        </div>
                      ) : (
                        /* TAB 3: NON ACHIEVE (Pengecualian Distribusi QA Belum Achieve) */
                        <div className="p-3.5 bg-amber-50/60 border border-amber-200 rounded-2xl space-y-3">
                          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                            <div>
                              <label className="text-xs font-bold text-amber-950 flex items-center gap-1.5">
                                <AlertTriangle className="w-3.5 h-3.5 text-amber-600" />
                                <span>Pengecualian Distribusi QA (Belum Achieve Kategori)</span>
                              </label>
                              <span className="text-[10px] text-amber-900 block">
                                Centang QA yang belum achieve agar sistem memprioritaskan sub-kategori yang masih kurang untuk QA tersebut.
                              </span>
                            </div>
                            <div className="flex items-center gap-1.5 shrink-0">
                              <button
                                type="button"
                                onClick={() => {
                                  const list = (subCategoryReport?.qa_matrix || [])
                                    .filter(m => !m.is_all_achieved)
                                    .map(m => m.evaluator_name);
                                  setQaExceptionsInDist(list);
                                }}
                                className="px-2 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[10px] font-bold cursor-pointer"
                              >
                                Centang Belum Achieve
                              </button>
                              <button
                                type="button"
                                onClick={() => setQaExceptionsInDist([])}
                                className="px-2 py-1 rounded-lg bg-white border border-amber-300 text-amber-900 text-[10px] font-bold hover:bg-amber-100 cursor-pointer"
                              >
                                Reset
                              </button>
                            </div>
                          </div>

                          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-60 overflow-y-auto pr-1">
                            {((subCategoryReport?.qa_matrix || []).length > 0
                              ? subCategoryReport.qa_matrix
                              : (qaRosterData?.evaluators || []).map(ev => ({ evaluator_name: ev.evaluator_name, unachieved_count: 0, unachieved_items: [], is_all_achieved: true }))
                            ).map((qaItem) => {
                              const qaName = qaItem.evaluator_name;
                              const unachievedCount = qaItem.unachieved_count || 0;
                              const isEx = qaExceptionsInDist.includes(qaName);
                              const missingLabels = (qaItem.unachieved_items || []).slice(0, 3).map(u => `${u.label} (-${u.gap})`).join(', ');
                              return (
                                <label
                                  key={qaName}
                                  className={`flex items-start gap-2 p-2.5 rounded-xl border text-[10.5px] cursor-pointer transition ${isEx
                                    ? 'bg-amber-600 text-white border-amber-700 shadow-2xs'
                                    : 'bg-white text-slate-800 border-amber-200 hover:bg-amber-50'
                                    }`}
                                >
                                  <input
                                    type="checkbox"
                                    checked={isEx}
                                    onChange={() => setQaExceptionsInDist(prev => isEx ? prev.filter(x => x !== qaName) : [...prev, qaName])}
                                    className="mt-0.5 rounded accent-amber-700 shrink-0"
                                  />
                                  <div className="min-w-0 leading-tight flex-1">
                                    <div className="flex items-center justify-between gap-1">
                                      <span className="truncate font-bold">{qaName}</span>
                                      <span className={`text-[9.5px] shrink-0 font-bold px-1.5 py-0.5 rounded ${isEx
                                        ? 'bg-amber-700 text-amber-50'
                                        : unachievedCount > 0
                                          ? 'bg-rose-100 text-rose-700'
                                          : 'bg-emerald-100 text-emerald-700'
                                        }`}>
                                        {unachievedCount > 0 ? `Kurang ${unachievedCount} Sub-Kat` : '✓ Achieve'}
                                      </span>
                                    </div>
                                    {missingLabels && (
                                      <span className={`text-[9.5px] block mt-1 truncate ${isEx ? 'text-amber-100' : 'text-slate-500'}`} title={missingLabels}>
                                        {missingLabels}{qaItem.unachieved_items.length > 3 ? ` +${qaItem.unachieved_items.length - 3} lagi` : ''}
                                      </span>
                                    )}
                                  </div>
                                </label>
                              );
                            })}
                          </div>
                        </div>
                      )}
                    </div>

                    {/* Filter Lanjutan Distribusi (CSO Cap, Klaster, Mode Sub-Kategori Aktif) */}
                    <div className="p-3 bg-slate-50/90 border border-slate-200 rounded-2xl space-y-2.5">
                      <div className="flex items-center justify-between flex-wrap gap-2">
                        <span className="text-[11px] font-bold text-slate-800 flex items-center gap-1.5">
                          <SlidersHorizontal className="w-3.5 h-3.5 text-blue-600" />
                          Filter Kontrol Distribusi
                        </span>
                        {totalSelectedSubCount > 0 && (
                          <div className="flex items-center gap-1.5 text-[10px]">
                            <span className="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800 font-bold">
                              {totalSelectedSubCount} Sub-Kat Aktif
                            </span>
                            <button
                              type="button"
                              onClick={() => setStrictSubCategory(prev => !prev)}
                              className={`px-2 py-0.5 rounded-full font-bold cursor-pointer border transition ${strictSubCategory
                                ? 'bg-indigo-600 text-white border-indigo-700'
                                : 'bg-amber-50 text-amber-900 border-amber-300'
                                }`}
                              title="Klik untuk ganti antara Mode Ketat (hanya sub-kat tercentang) atau Prioritas"
                            >
                              {strictSubCategory ? 'Mode: Ketat (Wajib Ceklis)' : 'Mode: Prioritas (Isi Sisa)'}
                            </button>
                          </div>
                        )}
                      </div>

                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[10.5px]">
                        <div className="flex items-center justify-between gap-2 bg-white border border-slate-200 rounded-xl px-2.5 py-1.5">
                          <span className="font-semibold text-slate-700">Maks CSO/QA:</span>
                          <span className="px-2 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-[10px] font-bold text-emerald-800">
                            Strict 0x Only (Anti-Dobel T1/T2)
                          </span>
                        </div>
                        <div className="flex items-center justify-between gap-2 bg-white border border-slate-200 rounded-xl px-2.5 py-1.5">
                          <span className="font-semibold text-slate-700">Klaster QA:</span>
                          <select
                            value={strictCluster ? 'strict' : 'priority'}
                            onChange={(e) => setStrictCluster(e.target.value === 'strict')}
                            className="bg-slate-50 border border-slate-300 rounded-lg px-2 py-1 text-[10.5px] font-bold text-slate-800 focus:outline-none focus:ring-1 focus:ring-blue-500"
                          >
                            <option value="priority">Prioritas Klaster (Fleksibel)</option>
                            <option value="strict">Ketat Klaster QA Saja</option>
                          </select>
                        </div>
                      </div>
                    </div>

                    {/* QA Readiness Switcher Panel (Rule 2: Shift Lifecycle Tracking) */}
                    <div className="p-3.5 bg-slate-50 border border-slate-200 rounded-2xl space-y-2.5">
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2">
                          <UserCheck className="w-4 h-4 text-emerald-700" />
                          <label className="text-xs font-bold text-slate-900">
                            Kesiapan QA Bertugas ({dailyTargetDate}):
                          </label>
                        </div>
                        <div className="flex items-center gap-1.5 flex-wrap">
                          <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">
                            {activeDutyCount} Ready (On Duty)
                          </span>
                          {(qaRosterData?.summary?.standby_qas_count ?? 0) > 0 && (
                            <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-100 text-amber-900">
                              {qaRosterData.summary.standby_qas_count} Standby
                            </span>
                          )}
                          {(qaRosterData?.summary?.end_shift_qas_count ?? 0) > 0 && (
                            <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-purple-100 text-purple-900">
                              {qaRosterData.summary.end_shift_qas_count} End Shift
                            </span>
                          )}
                        </div>
                      </div>

                      {/* 8 QA Mini Toggle Buttons */}
                      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        {(qaRosterData?.evaluators || []).map((evaluator) => {
                          const status = evaluator.today_status || 'STANDBY';
                          const isDuty = evaluator.today_is_ready && (status === 'ON_DUTY');
                          const isStandby = status === 'STANDBY';
                          const isEndShift = status === 'END_SHIFT';
                          const isToggling = togglingQaReadiness === evaluator.evaluator_name;

                          let statusLabel = '⚪ Off Day';
                          let labelClass = 'text-slate-400';
                          let buttonClass = 'bg-white border-slate-200 text-slate-500 hover:bg-slate-100 opacity-70';

                          if (isDuty) {
                            statusLabel = '🟢 On Duty';
                            labelClass = 'text-emerald-700';
                            buttonClass = 'bg-emerald-50/90 border-emerald-300 text-emerald-950 ring-1 ring-emerald-500/20';
                          } else if (isStandby) {
                            statusLabel = '⏳ Standby';
                            labelClass = 'text-amber-700';
                            buttonClass = 'bg-amber-50/70 border-amber-300 text-amber-950 ring-1 ring-amber-500/20';
                          } else if (isEndShift) {
                            statusLabel = '🏁 End Shift';
                            labelClass = 'text-purple-700';
                            buttonClass = 'bg-purple-50/70 border-purple-300 text-purple-950 ring-1 ring-purple-500/20';
                          }

                        return (
                        <button
                          key={evaluator.evaluator_name}
                          type="button"
                          onClick={() => handleToggleQaReadiness(evaluator.evaluator_name, evaluator.today_status, dailyTargetDate)}
                          disabled={isToggling}
                          className={`p-2 rounded-xl border text-left transition cursor-pointer flex items-center justify-between gap-1 shadow-2xs ${buttonClass}`}
                          title={`Klik untuk ubah status ${evaluator.evaluator_name}`}
                        >
                          <div className="min-w-0 pr-1">
                            <span className="text-[10px] font-bold block truncate">{evaluator.evaluator_name.split(' ')[0]}</span>
                            <span className={`text-[9px] font-semibold block ${labelClass}`}>
                              {statusLabel}
                            </span>
                          </div>
                          {isToggling ? (
                            <RefreshCw className="w-3 h-3 animate-spin shrink-0 text-slate-400" />
                          ) : isDuty ? (
                            <ToggleRight className="w-4 h-4 text-emerald-600 shrink-0" />
                          ) : (
                            <ToggleLeft className="w-4 h-4 text-slate-400 shrink-0" />
                          )}
                        </button>
                        );
                  })}
                      </div>

                      <div className={`p-2.5 rounded-xl text-[10.5px] leading-relaxed border ${activeDutyCount < (qaRosterData?.summary?.total_qa_evaluators || 8)
                        ? 'bg-amber-50/90 border-amber-200 text-amber-950'
                        : 'bg-emerald-50/90 border-emerald-200 text-emerald-950'
                        }`}>
                        {activeDutyCount < (qaRosterData?.summary?.total_qa_evaluators || 8) ? (
                          <span>
                            💡 <strong>Logic JIT Aktif:</strong> Saat ini tiket HANYA dialokasikan ke <strong>{activeDutyCount} QA On Duty</strong> ({activeDutyCount} × {dailyTotalPerQa} = <strong>{dailyTotalSite} Tiket</strong>). QA yang berstatus Standby / Shift Siang <strong>tidak dipaksakan menerima tiket sekarang</strong>. Saat mereka bertugas dan On Duty di jam shift-nya, sistem otomatis mengalokasikan {dailyTotalPerQa} tiket secara Just-In-Time.
                          </span>
                        ) : (
                          <span>
                            ✓ <strong>Seluruh QA On Duty ({activeDutyCount} Orang):</strong> Sebanyak <strong>{dailyTotalSite} Tiket</strong> akan dibagi rata ke semua evaluator ({dailyTotalPerQa} tiket/QA).
                          </span>
                        )}
                      </div>
                    </div>

                    {/* Total Summary Row */}
                    <div className="p-3.5 bg-slate-50 border border-slate-200 rounded-2xl flex items-center justify-between flex-wrap gap-2 text-xs">
                      <div className="space-y-0.5">
                        <span className="text-slate-500 text-[11px] block">Kalkulasi Alokasi Tiket Hari Ini:</span>
                        <div className="flex items-center gap-2 flex-wrap">
                          <strong className="text-sm font-black text-slate-900 font-mono">
                            {dailyTotalPerQa} Tiket / QA
                          </strong>
                          <span className="text-slate-400">×</span>
                          <strong className="text-xs font-bold text-emerald-700 font-mono">
                            {activeDutyCount} QA On Duty
                          </strong>
                          <span className="text-slate-400">=</span>
                          <strong className="text-sm font-black text-blue-700 font-mono">
                            {dailyTotalSite} Tiket Site Hari Ini
                          </strong>
                        </div>
                      </div>
                      <div className="text-right text-[11px] text-slate-500">
                        <span>Target Tanggal: <strong className="font-mono">{dailyTargetDate}</strong></span>
                      </div>
                    </div>

                    {/* Target Date & Clear Options */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-100">
                      <div>
                        <label className="block text-xs font-bold text-slate-800 mb-1">
                          Target Tanggal Distribusi:
                        </label>
                        <input
                          type="date"
                          value={dailyTargetDate}
                          onChange={(e) => {
                            const newDate = e.target.value;
                            setDailyTargetDate(newDate);
                            fetchQaRoster(newDate);
                            if (icrmRows.length > 0 || ichatRows.length > 0) {
                              executeTriMatching(icrmRows, ichatRows, [], realMonitEliminationKeys, newDate);
                            }
                          }}
                          className="w-full p-2 bg-slate-50 border border-slate-300 rounded-xl text-xs font-mono font-bold text-slate-900 focus:ring-1 focus:ring-blue-500 focus:outline-none"
                          required
                        />
                        {siteSummary?.latest_pool_transaction_date && (
                          <div className="mt-1.5 flex items-center justify-between gap-1 text-[10.5px] text-blue-800 bg-blue-50/80 p-2 rounded-xl border border-blue-200">
                            <span className="truncate">📦 Transaksi Pool: <strong>{siteSummary.latest_pool_transaction_date}</strong></span>
                            {siteSummary?.suggested_distribution_date && dailyTargetDate !== siteSummary.suggested_distribution_date && (
                              <button
                                type="button"
                                onClick={() => {
                                  setDailyTargetDate(siteSummary.suggested_distribution_date);
                                  fetchQaRoster(siteSummary.suggested_distribution_date);
                                }}
                                className="px-2 py-0.5 rounded-md bg-blue-600 hover:bg-blue-700 text-white font-bold text-[10px] shrink-0 cursor-pointer shadow-2xs"
                              >
                                Sinkron H-1 ({siteSummary.suggested_distribution_date})
                              </button>
                            )}
                          </div>
                        )}
                        <span className="text-[10px] text-slate-500 block mt-1 leading-snug">
                          📅 <strong>Aturan Baku KETAT H-1:</strong> Transaksi wajib bertanggal H-1 (Senin toleransi Jumat H-3, Sabtu H-2, Minggu H-1). Transaksi hari ini atau terpaut lampau otomatis dieliminasi.
                        </span>
                      </div>

                      <div className="space-y-1.5">
                        <label className="flex items-start gap-2 p-2 bg-slate-50/70 border border-slate-200 rounded-xl cursor-pointer w-full hover:bg-slate-50 transition">
                          <input
                            type="checkbox"
                            checked={dailyClearExisting}
                            onChange={(e) => {
                              setDailyClearExisting(e.target.checked);
                              if (!e.target.checked) setDailyReleaseUncompletedLock(false);
                            }}
                            className="mt-0.5 rounded text-blue-600 accent-blue-600"
                          />
                          <div className="text-[11px] leading-tight">
                            <strong className="text-slate-900 block font-semibold">Timpa Antrean Hari Ini</strong>
                            <span className="text-slate-500 text-[10px]">Bersihkan tiket ASSIGNED pada tanggal ini (slot CSO tetap melekat).</span>
                          </div>
                        </label>
                        {dailyClearExisting && (
                          <label className="flex items-start gap-2 p-2 bg-amber-50/70 border border-amber-200 rounded-xl cursor-pointer w-full hover:bg-amber-50 transition">
                            <input
                              type="checkbox"
                              checked={dailyReleaseUncompletedLock}
                              onChange={(e) => setDailyReleaseUncompletedLock(e.target.checked)}
                              className="mt-0.5 rounded text-amber-600 accent-amber-600"
                            />
                            <div className="text-[10.5px] leading-tight">
                              <strong className="text-amber-900 block font-semibold">Buka Kunci Slot CSO ASSIGNED Hari Ini Saja</strong>
                              <span className="text-amber-800/80 text-[10px]">Centang hanya jika ingin mengizinkan CSO yang tiket hari ininya dibatalkan ikut dibagi ulang (COMPLETED tetap terkunci).</span>
                            </div>
                          </label>
                        )}
                      </div>
                    </div>

                    {/* Rolling 30 Days Rule Notice */}
                    <div className="p-3 bg-slate-100/70 border border-slate-200 rounded-2xl text-[10.5px] text-slate-600 space-y-1">
                      <div className="font-bold text-slate-800 flex items-center gap-1.5">
                        <Check className="w-3.5 h-3.5 text-emerald-600 shrink-0" />
                        <span>Aturan Distribusi Otomatis yang Diterapkan:</span>
                      </div>
                      <ul className="list-disc list-inside space-y-0.5 text-slate-600 pl-1">
                        <li><strong>Kebijakan CSO:</strong> 1x Wajib, 2x Opsional (jika mode week diizinkan), <strong>3x Mutlak Dilarang</strong>.</li>
                        <li><strong>Klastering A, B, C, D per Week:</strong> CSO yang sudah achieve di kluster QA tersebut otomatis <strong>di-ignore</strong>.</li>
                        <li>Anti-duplikasi ID Tiket & sinkronisasi 7 Layanan Baku tetap menjadi acuan.</li>
                      </ul>
                    </div>

                    {/* Action Buttons */}
                    <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-100 flex-wrap">
                      <button
                        type="button"
                        onClick={() => setShowDailyDistModal(false)}
                        disabled={distributingDaily}
                        className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer disabled:opacity-50"
                        title="Tutup jendela (komposisi tetap tersimpan otomatis)"
                      >
                        Tutup
                      </button>
                      <button
                        type="button"
                        onClick={async () => {
                          try {
                            localStorage.setItem(`digiqa_daily_comp_${selectedMonth}`, JSON.stringify(dailyComposition));
                            localStorage.setItem(`digiqa_daily_svc_comp_${selectedMonth}`, JSON.stringify(dailyServiceComposition));
                            await api.saveSamplingComposition(selectedMonth, dailyComposition, dailyServiceComposition, selectedSubCategories, getCompExtraOptions());
                            showToast(`Komposisi ${dailyTotalPerQa} tiket/QA (7 Layanan Baku) periode ${selectedMonth} berhasil disimpan.`);
                          } catch (e) {
                            showToast(`Komposisi ${dailyTotalPerQa} tiket/QA tersimpan.`);
                          }
                          setShowDailyDistModal(false);
                        }}
                        disabled={distributingDaily}
                        className="px-3.5 py-2 rounded-xl border border-blue-200 bg-blue-50 hover:bg-blue-100 text-blue-700 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer shadow-2xs"
                        title="Simpan komposisi kuota tanpa menjalankan distribusi sekarang"
                      >
                        <Save className="w-3.5 h-3.5" />
                        <span>Simpan Komposisi</span>
                      </button>
                      <button
                        type="submit"
                        disabled={distributingDaily || dailyTotalPerQa <= 0}
                        className="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-black text-xs shadow-md flex items-center justify-center gap-2 cursor-pointer transition active:scale-95 disabled:opacity-50"
                      >
                        {distributingDaily ? (
                          <>
                            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                            <span>Memproses Distribusi...</span>
                          </>
                        ) : (
                          <>
                            <Play className="w-3.5 h-3.5 fill-white" />
                            <span>Jalankan Distribusi ({dailyTotalPerQa} Tiket/QA)</span>
                          </>
                        )}
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* =================================================================== */}
            {/* MODAL UPLOAD BAD RATING / LOW CSAT (Revision Item 8)               */}
            {/* =================================================================== */}
            {showBadRatingModal && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
                <div className="corp-card w-full max-w-2xl p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95 bg-white shadow-2xl max-h-[92vh] overflow-y-auto">
                  <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div className="flex items-center gap-2.5">
                      <div className="w-10 h-10 rounded-xl bg-rose-100 text-rose-700 border border-rose-300 flex items-center justify-center flex-shrink-0">
                        <Star className="w-5 h-5 fill-rose-600 text-rose-600" />
                      </div>
                      <div>
                        <h3 className="text-sm font-black text-slate-900">
                          Upload & Distribusi Data Bad Rating (Low CSAT)
                        </h3>
                        <p className="text-[11px] text-slate-500">
                          Periode: <strong className="text-slate-800">{selectedMonth}</strong> • Distribusi Prioritas Tinggi ke Antrean QA
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setShowBadRatingModal(false)}
                      className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  {/* Template Download & Column Guide Box */}
                  <div className="p-3.5 bg-slate-50 border border-slate-200 rounded-xl space-y-2.5">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div>
                        <div className="text-[11.5px] font-bold text-slate-900 flex items-center gap-1.5">
                          <FileSpreadsheet className="w-4 h-4 text-emerald-600 flex-shrink-0" />
                          <span>Format Acuan Template Excel:</span>
                        </div>
                        <p className="text-[10.5px] text-slate-500 mt-0.5">
                          Gunakan template standar dengan kolom: <code className="bg-slate-200/80 px-1 py-0.5 rounded text-[10px] font-bold text-slate-800">User, Agent, Rating, Channel, Advice, Ticket Number, Date</code>
                        </p>
                      </div>
                      <button
                        type="button"
                        onClick={handleDownloadBadRatingTemplate}
                        className="px-3.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 shadow-2xs cursor-pointer transition flex-shrink-0"
                      >
                        <Download className="w-3.5 h-3.5" />
                        <span>Unduh Template (.xlsx)</span>
                      </button>
                    </div>

                    <div className="flex flex-wrap items-center gap-1.5 text-[9.5px]">
                      <span className="font-semibold text-slate-500">Struktur Kolom:</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-slate-700">User</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-slate-700">Agent</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-rose-700">Rating (1-5)</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-slate-700">Channel</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-slate-700">Advice (Keluhan)</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-blue-700">Ticket Number</span>
                      <span className="px-1.5 py-0.5 bg-white border border-slate-200 rounded font-mono font-bold text-slate-700">Date</span>
                    </div>
                  </div>

                  <form onSubmit={handleUploadBadRatingSubmit} className="space-y-4 text-xs">
                    {/* File Dropzone */}
                    <div>
                      <label className="block font-bold text-slate-800 mb-1.5">
                        Pilih File Data Bad Rating:
                      </label>
                      <input
                        type="file"
                        ref={badRatingFileInputRef}
                        onChange={handleBadRatingFileChange}
                        accept=".xlsx,.xls,.csv"
                        className="hidden"
                      />
                      <div
                        onClick={() => badRatingFileInputRef.current?.click()}
                        className={`border-2 border-dashed rounded-xl p-5 text-center cursor-pointer transition ${badRatingFile ? 'border-emerald-400 bg-emerald-50/20' : 'border-slate-300 hover:border-slate-400 bg-slate-50/50'
                          }`}
                      >
                        <Upload className="w-7 h-7 text-slate-400 mx-auto mb-1.5" />
                        {badRatingFileName ? (
                          <div className="space-y-1">
                            <p className="font-black text-slate-900 text-xs">{badRatingFileName}</p>
                            <p className="text-[10px] text-emerald-700 font-bold">✓ File terpilih dan siap dianalisis</p>
                          </div>
                        ) : (
                          <div className="space-y-0.5">
                            <p className="font-bold text-slate-800 text-xs">Klik untuk memilih file Excel (.xlsx / .csv)</p>
                            <p className="text-[10px] text-slate-400">File akan otomatis dipetakan sesuai template DATA BADRATTING</p>
                          </div>
                        )}
                      </div>
                    </div>

                    {/* Summary Stats Badges */}
                    {badRatingStats.total > 0 && (
                      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        <div className="p-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center">
                          <span className="text-[10px] text-slate-500 block font-semibold uppercase">Total Baris</span>
                          <strong className="text-sm font-black text-slate-800 font-mono">{badRatingStats.total}</strong>
                        </div>
                        <div className="p-2.5 bg-rose-50 border border-rose-200 rounded-xl text-center">
                          <span className="text-[10px] text-rose-700 block font-semibold uppercase">Rating 1 - 2 (Bad)</span>
                          <strong className="text-sm font-black text-rose-700 font-mono">{badRatingStats.bad}</strong>
                        </div>
                        <div className="p-2.5 bg-amber-50 border border-amber-200 rounded-xl text-center">
                          <span className="text-[10px] text-amber-700 block font-semibold uppercase">Rating 3 (Neutral)</span>
                          <strong className="text-sm font-black text-amber-700 font-mono">{badRatingStats.neutral}</strong>
                        </div>
                        <div className="p-2.5 bg-emerald-50 border border-emerald-200 rounded-xl text-center">
                          <span className="text-[10px] text-emerald-700 block font-semibold uppercase">Rating 4 - 5 (Good)</span>
                          <strong className="text-sm font-black text-emerald-700 font-mono">{badRatingStats.good}</strong>
                        </div>
                      </div>
                    )}

                    {/* Import Options & Filtering */}
                    {badRatingParsedRows.length > 0 && (
                      <div className="p-3 bg-slate-50/80 border border-slate-200 rounded-xl space-y-2.5">
                        <div className="font-bold text-slate-800 text-[11px]">Opsi Impor &amp; Distribusi:</div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                          <label className={`flex items-start gap-2 p-2.5 rounded-lg border cursor-pointer transition ${badRatingFilter === 'low_only' ? 'bg-rose-50/70 border-rose-300' : 'bg-white border-slate-200'}`}>
                            <input
                              type="radio"
                              name="bad_rating_filter"
                              value="low_only"
                              checked={badRatingFilter === 'low_only'}
                              onChange={(e) => setBadRatingFilter(e.target.value)}
                              className="mt-0.5 text-rose-600 accent-rose-600"
                            />
                            <div className="text-[10.5px] leading-tight">
                              <strong className="text-slate-900 block font-bold">Hanya Bad Rating (Rating 1 - 2)</strong>
                              <span className="text-slate-500 text-[9.5px]">Filter otomatis hanya {badRatingStats.bad + badRatingStats.neutral} transaksi bermasalah (Rekomendasi QA).</span>
                            </div>
                          </label>

                          <label className={`flex items-start gap-2 p-2.5 rounded-lg border cursor-pointer transition ${badRatingFilter === 'all' ? 'bg-blue-50/70 border-blue-300' : 'bg-white border-slate-200'}`}>
                            <input
                              type="radio"
                              name="bad_rating_filter"
                              value="all"
                              checked={badRatingFilter === 'all'}
                              onChange={(e) => setBadRatingFilter(e.target.value)}
                              className="mt-0.5 text-blue-600 accent-blue-600"
                            />
                            <div className="text-[10.5px] leading-tight">
                              <strong className="text-slate-900 block font-bold">Impor Semua ({badRatingStats.total} Baris)</strong>
                              <span className="text-slate-500 text-[9.5px]">Termasuk transaksi rating 4-5 yang ada di file.</span>
                            </div>
                          </label>
                        </div>

                        <div className="flex items-center gap-2 pt-1">
                          <label className="flex items-center gap-2 cursor-pointer select-none">
                            <input
                              type="checkbox"
                              checked={badRatingAutoDistribute}
                              onChange={(e) => setBadRatingAutoDistribute(e.target.checked)}
                              className="rounded text-rose-600 accent-rose-600"
                            />
                            <span className="text-[11px] font-semibold text-slate-700">
                              Distribusikan otomatis secara seimbang ke antrean QA yang aktif/standby
                            </span>
                          </label>
                        </div>
                      </div>
                    )}

                    {/* Preview Rows */}
                    {badRatingParsedRows.length > 0 && (
                      <div className="space-y-1.5">
                        <div className="flex items-center justify-between text-[11px]">
                          <span className="font-bold text-slate-700">Preview Data ({Math.min(5, badRatingParsedRows.length)} dari {badRatingParsedRows.length} baris):</span>
                        </div>
                        <div className="border border-slate-200 rounded-xl overflow-x-auto max-h-48">
                          <table className="w-full text-[10px] text-left">
                            <thead className="bg-slate-100 text-slate-700 font-bold uppercase sticky top-0">
                              <tr>
                                <th className="p-2 border-b border-slate-200">No. Tiket</th>
                                <th className="p-2 border-b border-slate-200">Pelanggan (User)</th>
                                <th className="p-2 border-b border-slate-200">Agent</th>
                                <th className="p-2 border-b border-slate-200 text-center">Rating</th>
                                <th className="p-2 border-b border-slate-200">Kanal</th>
                                <th className="p-2 border-b border-slate-200">Saran / Keluhan</th>
                                <th className="p-2 border-b border-slate-200">Tanggal</th>
                              </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 font-sans">
                              {badRatingParsedRows.slice(0, 5).map((row, rIdx) => (
                                <tr key={rIdx} className="hover:bg-slate-50/50">
                                  <td className="p-2 text-blue-700 font-mono font-bold">{row['Ticket Number']}</td>
                                  <td className="p-2 text-slate-800 font-medium max-w-[120px] truncate">{row['User']}</td>
                                  <td className="p-2 text-slate-900 font-semibold max-w-[140px] truncate">{row['Agent']}</td>
                                  <td className="p-2 text-center">
                                    <span className={`inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded text-[9px] font-bold ${row.Rating <= 2 ? 'bg-rose-100 text-rose-700' : (row.Rating === 3 ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700')
                                      }`}>
                                      <Star className="w-2.5 h-2.5 fill-current" />
                                      <span>{row.Rating}</span>
                                    </span>
                                  </td>
                                  <td className="p-2 text-slate-600">{row['Channel']}</td>
                                  <td className="p-2 text-slate-600 max-w-[160px] truncate" title={row['Advice']}>{row['Advice'] || '-'}</td>
                                  <td className="p-2 text-slate-500 font-mono text-[9px]">{row['Date']}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {/* Action Buttons */}
                    <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                      <button
                        type="button"
                        onClick={() => setShowBadRatingModal(false)}
                        className="btn-secondary py-2 px-4 text-xs cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={badRatingUploading || badRatingParsedRows.length === 0}
                        className="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5 disabled:opacity-50"
                      >
                        {badRatingUploading ? (
                          <>
                            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                            <span>Mengunggah & Mendistribusikan...</span>
                          </>
                        ) : (
                          <>
                            <Zap className="w-3.5 h-3.5 fill-white" />
                            <span>Upload & Distribusikan ({badRatingFilter === 'low_only' ? badRatingStats.bad + badRatingStats.neutral : badRatingStats.total} Tiket)</span>
                          </>
                        )}
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* =================================================================== */}
            {/* MODAL SETTING TARGET KUOTA MINGGUAN W1-W5 + KOMPOSISI CSO & AKUMULASI */}
            {/* =================================================================== */}
            {showWeeklyTargetsModal && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
                <div className="corp-card w-full max-w-2xl p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95 bg-white shadow-2xl max-h-[92vh] overflow-y-auto">
                  <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div className="flex items-center gap-2.5">
                      <div className="w-9 h-9 rounded-xl bg-purple-100 text-purple-700 border border-purple-300 flex items-center justify-center flex-shrink-0">
                        <SlidersHorizontal className="w-5 h-5" />
                      </div>
                      <div>
                        <h3 className="text-sm font-black text-slate-900">
                          Setting Target Mingguan (W1–W4/W5), Komposisi CSO & Akumulasi
                        </h3>
                        <p className="text-[11px] text-slate-500">
                          Periode: <strong className="text-slate-800">{selectedMonth}</strong> • Target Q-Apps: <strong className="text-slate-900 font-mono">{weeklyCsoPolicy?.target_per_qa || 290} Tiket / QA</strong> ({weeklyCsoPolicy?.under_team_per_2w || 145} Under-Team × 2)
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setShowWeeklyTargetsModal(false)}
                      className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <form onSubmit={handleSaveWeeklyTargets} className="space-y-4 text-xs">
                    {/* Kebijakan Sampling Per CSO & Skema Under-Team 145 */}
                    <div className="p-3 bg-purple-50 border border-purple-200 rounded-xl space-y-2">
                      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                          <div className="text-[11px] font-bold text-purple-950 flex items-center gap-1.5">
                          <Target className="w-3.5 h-3.5 text-purple-600 flex-shrink-0" />
                          <span>Skema Pemerataan Formula 2027 (2x / CSO Aktif: Target 1 S.1 + Target 2 S.2)</span>
                        </div>
                        <div className="flex items-center gap-1.5 flex-wrap">
                          <button
                            type="button"
                            onClick={() => {
                              setWeeklyTargets({ w1: 75, w2: 70, w3: 75, w4: 70, w5: 0, cso_modes: { w1: 1, w2: 1, w3: 1, w4: 1, w5: 1 } });
                              setWeeklyCsoPolicy(p => ({ ...p, target_per_qa: 290, under_team_per_2w: 145, mandatory_per_cso: 1, optional_max_per_cso: 2, forbid_third: true }));
                            }}
                            className="px-2.5 py-1 rounded-lg bg-purple-600 text-white font-bold text-[10px] hover:bg-purple-700 cursor-pointer shrink-0"
                          >
                            ⭐ Preset Default 290 (145 × 2)
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setWeeklyTargets({ w1: 81, w2: 80, w3: 81, w4: 80, w5: 0, cso_modes: { w1: 1, w2: 1, w3: 1, w4: 1, w5: 1 } });
                              setWeeklyCsoPolicy(p => ({ ...p, target_per_qa: 322, under_team_per_2w: 145, mandatory_per_cso: 1, optional_max_per_cso: 2, forbid_third: true }));
                            }}
                            className="px-2.5 py-1 rounded-lg bg-white border border-purple-300 text-purple-800 font-bold text-[10px] hover:bg-purple-100 cursor-pointer shrink-0"
                          >
                            Preset Full 322 (161 × 2)
                          </button>
                        </div>
                      </div>
                      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[10.5px]">
                        <div className="p-2 bg-white rounded-lg border border-emerald-200 text-emerald-900 font-semibold text-center">
                          <strong>DIGILIVE: 10/hr</strong><br />
                          <span className="text-[9.5px] text-emerald-700">104 CSO × 1x/2-Week</span>
                        </div>
                        <div className="p-2 bg-white rounded-lg border border-sky-200 text-sky-900 font-semibold text-center">
                          <strong>INBOUND: 3/hr</strong><br />
                          <span className="text-[9.5px] text-sky-700">28 CSO × 1x/2-Week</span>
                        </div>
                        <div className="p-2 bg-white rounded-lg border border-pink-200 text-pink-900 font-semibold text-center">
                          <strong>4 KANAL iCHAT</strong><br />
                          <span className="text-[9.5px] text-pink-700">I-Chat • DM • Comment IG • GPlay</span>
                        </div>
                        <div className="p-2 bg-white rounded-lg border border-amber-200 text-amber-900 font-semibold text-center">
                          <strong>INBOUND / EMAIL / OBC</strong><br />
                          <span className="text-[9.5px] text-amber-700">Non-Digilive (Tanpa BO) • 2x/CSO</span>
                        </div>
                      </div>
                    </div>

                    {/* Tabel W1-W5 dengan Mode CSO & Kolom Akumulasi */}
                    <div className="border border-slate-200 rounded-xl overflow-hidden">
                      <table className="w-full text-left text-xs border-collapse">
                        <thead>
                          <tr className="bg-slate-50 text-slate-600 border-b border-slate-200 text-[10px] uppercase font-bold">
                            <th className="py-2 px-3">Pekan</th>
                            <th className="py-2 px-3">Komposisi Sampling / CSO</th>
                            <th className="py-2 px-3 text-center">Target Week</th>
                            <th className="py-2 px-3 text-center bg-purple-50/50">Akumulasi Target</th>
                            <th className="py-2 px-3 text-center bg-emerald-50/50">Realisasi / Akumulasi</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {(() => {
                            const weeks = [
                              { key: 'w1', label: 'Week 1 (W1)', range: 'Tgl 1–7 • Target 1' },
                              { key: 'w2', label: 'Week 2 (W2)', range: 'Tgl 8–15 • Target 1' },
                              { key: 'w3', label: 'Week 3 (W3)', range: 'Tgl 16–22 • Target 2' },
                              { key: 'w4', label: 'Week 4 (W4)', range: 'Tgl 23–28 • Target 2' },
                              { key: 'w5', label: 'Week 5 (W5)', range: 'Tgl 29–Akhir • Target 2' },
                            ];
                            let runningTarget = 0;
                            let runningActual = 0;
                            return weeks.map(({ key, label, range }) => {
                              const tVal = Number(weeklyTargets[key]) || 0;
                              const aVal = Number(weeklyActuals[key]) || 0;
                              runningTarget += tVal;
                              runningActual += aVal;
                              const csoMode = Number(weeklyTargets.cso_modes?.[key] ?? (key === 'w1' || key === 'w2' ? 1 : 2));
                              return (
                                <tr key={key} className="hover:bg-slate-50/60">
                                  <td className="py-2 px-3">
                                    <strong className="text-slate-900 block">{label}</strong>
                                    <span className="text-[10px] text-slate-400">{range}</span>
                                  </td>
                                  <td className="py-2 px-3">
                                    <span className="inline-block w-full p-1.5 bg-emerald-50 border border-emerald-200 rounded-lg text-[10.5px] font-bold text-emerald-800 text-center">
                                      Strict 1x / CSO (Anti-Dobel T1/T2)
                                    </span>
                                  </td>
                                  <td className="py-2 px-3 text-center">
                                    <div className="inline-flex items-center gap-1">
                                      <button
                                        type="button"
                                        onClick={() => setWeeklyTargets(prev => ({ ...prev, [key]: Math.max(0, (Number(prev[key]) || 0) - 5) }))}
                                        className="w-6 h-7 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-700 cursor-pointer"
                                      >
                                        -
                                      </button>
                                      <input
                                        type="number"
                                        min="0"
                                        max="500"
                                        value={tVal}
                                        onChange={(e) => {
                                          const val = Math.max(0, parseInt(e.target.value, 10) || 0);
                                          setWeeklyTargets(prev => ({ ...prev, [key]: val }));
                                        }}
                                        className="w-14 p-1.5 bg-slate-50 border border-slate-300 rounded-lg text-xs font-mono font-black text-center text-slate-900 focus:bg-white focus:ring-1 focus:ring-purple-600 focus:outline-none"
                                      />
                                      <button
                                        type="button"
                                        onClick={() => setWeeklyTargets(prev => ({ ...prev, [key]: (Number(prev[key]) || 0) + 5 }))}
                                        className="w-6 h-7 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-700 cursor-pointer"
                                      >
                                        +
                                      </button>
                                    </div>
                                  </td>
                                  <td className="py-2 px-3 text-center bg-purple-50/30 font-mono font-black text-purple-900">
                                    {runningTarget} Tiket
                                  </td>
                                  <td className="py-2 px-3 text-center bg-emerald-50/30 font-mono">
                                    <span className="font-bold text-emerald-800">{aVal}</span>
                                    <span className="text-slate-400 text-[10px] block">Akum: {runningActual} / {runningTarget}</span>
                                  </td>
                                </tr>
                              );
                            });
                          })()}
                        </tbody>
                      </table>
                    </div>

                    {/* Total Calculation & Validation */}
                    {(() => {
                      const totalCalculated = (Number(weeklyTargets.w1) || 0) +
                        (Number(weeklyTargets.w2) || 0) +
                        (Number(weeklyTargets.w3) || 0) +
                        (Number(weeklyTargets.w4) || 0) +
                        (Number(weeklyTargets.w5) || 0);
                      const underTeamCount = Number(weeklyCsoPolicy?.under_team_per_2w || siteSummary?.under_team_cso_count || csoSummary?.under_team_count || 145);
                      const underTeamMonthlyTarget = underTeamCount * 2;
                      const externalMonthlyTarget = Number(siteSummary?.external_bo_ob_count ?? csoSummary?.external_count ?? 16) * 2;
                      const fullSiteTarget = underTeamMonthlyTarget + externalMonthlyTarget;
                      const targetGoal = Number(weeklyCsoPolicy?.target_per_qa) || underTeamMonthlyTarget;
                      const isExactGoal = totalCalculated === underTeamMonthlyTarget || totalCalculated === 290 || totalCalculated === fullSiteTarget || totalCalculated === underTeamCount || totalCalculated === targetGoal;
                      const externalCount = totalCalculated <= fullSiteTarget ? Math.max(0, fullSiteTarget - totalCalculated) : 0;

                      return (
                        <div className={`p-3 rounded-xl border flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs font-bold ${isExactGoal ? 'bg-emerald-50 border-emerald-300 text-emerald-950' : 'bg-amber-50 border-amber-300 text-amber-950'
                          }`}>
                          <div className="flex items-center gap-1.5">
                            {isExactGoal ? <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" /> : <AlertCircle className="w-4 h-4 text-amber-600 shrink-0" />}
                            <div>
                              <span>Akumulasi Target Q-Apps W1–W5: <strong>{totalCalculated}</strong> / {targetGoal} Tiket</span>
                              <span className="text-[10px] font-normal block">
                                CSO Operasional 2027: <strong>{underTeamCount}</strong> (S.1 Tgl 1–15) + <strong>{underTeamCount}</strong> (S.2 Tgl 16–Akhir) = <strong>{underTeamMonthlyTarget}</strong> (Merata 2x/CSO • Tanpa BO)
                              </span>
                            </div>
                          </div>
                          <div className="font-mono text-sm shrink-0">
                            <strong>{totalCalculated}</strong> Tiket/QA
                          </div>
                        </div>
                      );
                    })()}

                    {/* Action Buttons */}
                    <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                      <button
                        type="button"
                        onClick={() => setShowWeeklyTargetsModal(false)}
                        className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={savingWeeklyTargets}
                        className="px-5 py-2 rounded-xl bg-purple-600 hover:bg-purple-700 text-white font-bold text-xs transition cursor-pointer active:scale-95 shadow-2xs flex items-center gap-1.5 disabled:opacity-50"
                      >
                        {savingWeeklyTargets ? (
                          <>
                            <RefreshCw className="w-3.5 h-3.5 animate-spin" />
                            <span>Menyimpan...</span>
                          </>
                        ) : (
                          <>
                            <Save className="w-3.5 h-3.5" />
                            <span>Simpan Target Mingguan</span>
                          </>
                        )}
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* =================================================================== */}
            {/* MODAL CUSTOM KATEGORI & PENGECUALIAN DISTRIBUSI PER QA              */}
            {/* =================================================================== */}
            {customQaModal && createPortal(
              <div className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[99999] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
                <div className="corp-card w-full max-w-lg p-5 sm:p-6 space-y-4 animate-in fade-in zoom-in-95 bg-white shadow-2xl max-h-[90vh] overflow-y-auto">
                  <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div>
                      <h3 className="text-sm font-black text-slate-900">
                        Custom Kategori & Pengecualian Distribusi QA
                      </h3>
                      <p className="text-[11px] text-slate-500">
                        QA Evaluator: <strong className="text-indigo-700">{customQaModal.evaluator_name}</strong>
                      </p>
                    </div>
                    <button
                      type="button"
                      onClick={() => setCustomQaModal(null)}
                      className="p-1 rounded text-slate-400 hover:text-slate-700 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  <form onSubmit={handleSaveCustomQaRule} className="space-y-4 text-xs">
                    <label className="flex items-start gap-2.5 p-3 rounded-xl border border-amber-300 bg-amber-50/70 cursor-pointer">
                      <input
                        type="checkbox"
                        checked={customQaModal.exclude_from_default}
                        onChange={(e) => setCustomQaModal(prev => ({ ...prev, exclude_from_default: e.target.checked }))}
                        className="mt-0.5 rounded accent-amber-600"
                      />
                      <div>
                        <strong className="text-amber-950 block">Aktifkan Pengecualian Distribusi (Mode Kejar Kategori Belum Achieve)</strong>
                        <span className="text-[10.5px] text-amber-900">Jika dicentang, distribusi harian akan mengabaikan komposisi standar 5+5 untuk QA ini dan fokus mengejar kategori/sub-kategori di bawah ini.</span>
                      </div>
                    </label>

                    {/* Unachieved Suggestions */}
                    {(customQaModal.unachieved_items || []).length > 0 && (
                      <div className="p-3 rounded-xl bg-rose-50/60 border border-rose-200 space-y-2">
                        <div className="flex items-center justify-between">
                          <span className="text-[11px] font-bold text-rose-900">Sub-Kategori Belum Achieve ({customQaModal.unachieved_items.length}):</span>
                          <button
                            type="button"
                            onClick={() => {
                              const kws = customQaModal.unachieved_items.map(u => u.keyword);
                              setCustomQaModal(prev => ({
                                ...prev,
                                exclude_from_default: true,
                                custom_sub_categories: Array.from(new Set(kws)),
                              }));
                            }}
                            className="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-bold text-[10px] cursor-pointer"
                          >
                            ⚡ Auto-Isi Semua Yang Kurang
                          </button>
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                          {customQaModal.unachieved_items.map((u, idx) => (
                            <span key={idx} className="px-2 py-0.5 rounded bg-white border border-rose-200 text-rose-800 text-[10px] font-semibold">
                              {u.label} (Kurang {u.gap})
                            </span>
                          ))}
                        </div>
                      </div>
                    )}

                    {/* Pilih Sub-Kategori Custom */}
                    <div className="space-y-1.5">
                      <label className="font-bold text-slate-800 block">Sub-Kategori Target Custom untuk QA Ini:</label>
                      <div className="max-h-40 overflow-y-auto p-2.5 border border-slate-200 rounded-xl bg-slate-50 flex flex-wrap gap-1.5">
                        {Array.from(new Set([
                          ...(subCategoryOptions.INFORMASI || []),
                          ...(subCategoryOptions.KELUHAN || []),
                          ...(customQaModal.unachieved_items || []).map(u => u.keyword),
                        ])).map((subName) => {
                          const selected = (customQaModal.custom_sub_categories || []).includes(subName);
                          return (
                            <label
                              key={subName}
                              className={`inline-flex items-center gap-1 px-2 py-1 rounded-lg border text-[10.5px] font-semibold cursor-pointer ${selected
                                ? 'bg-indigo-600 text-white border-indigo-600'
                                : 'bg-white text-slate-700 border-slate-200'
                                }`}
                            >
                              <input
                                type="checkbox"
                                checked={selected}
                                onChange={() => setCustomQaModal(prev => ({
                                  ...prev,
                                  custom_sub_categories: selected
                                    ? (prev.custom_sub_categories || []).filter(s => s !== subName)
                                    : [...(prev.custom_sub_categories || []), subName],
                                }))}
                                className="hidden"
                              />
                              <span>{selected ? '✓ ' : ''}{subName}</span>
                            </label>
                          );
                        })}
                      </div>
                    </div>

                    <div className="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                      <button
                        type="button"
                        onClick={() => setCustomQaModal(null)}
                        className="btn-secondary py-1.5 px-4 text-xs cursor-pointer"
                      >
                        Batal
                      </button>
                      <button
                        type="submit"
                        disabled={savingSubCatRules}
                        className="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                      >
                        <Save className="w-3.5 h-3.5" />
                        <span>{savingSubCatRules ? 'Menyimpan...' : 'Simpan Pengecualian QA'}</span>
                      </button>
                    </div>
                  </form>
                </div>
              </div>,
              document.body
            )}

            {/* =================================================================== */}
            {/* POP-UP PILIH SUB-KATEGORI (SAAT KARTU KATEGORI DIKLIK)              */}
            {/* =================================================================== */}
            {subCategoryPopupCat && createPortal(
              <div
                className="fixed inset-0 top-0 left-0 right-0 bottom-0 w-screen h-screen min-h-[100dvh] z-[100000] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs animate-in fade-in duration-150"
                onClick={() => setSubCategoryPopupCat(null)}
              >
                <div
                  className="bg-white rounded-2xl w-full max-w-lg p-5 space-y-4 shadow-2xl border border-slate-200 max-h-[88vh] flex flex-col"
                  onClick={(e) => e.stopPropagation()}
                >
                  <div className="flex items-center justify-between border-b border-slate-200 pb-3 shrink-0">
                    <div className="flex items-center gap-2.5">
                      <div className={`w-9 h-9 rounded-xl flex items-center justify-center border shrink-0 ${subCategoryPopupCat === 'INFORMASI'
                        ? 'bg-indigo-50 text-indigo-700 border-indigo-200'
                        : subCategoryPopupCat === 'KELUHAN'
                          ? 'bg-purple-50 text-purple-700 border-purple-200'
                          : subCategoryPopupCat === 'GANGGUAN'
                            ? 'bg-rose-50 text-rose-700 border-rose-200'
                            : 'bg-emerald-50 text-emerald-700 border-emerald-200'
                        }`}>
                        <Tag className="w-4 h-4" />
                      </div>
                      <div>
                        <h3 className="text-sm font-black text-slate-900">
                          Ceklis Sub-Kategori: {subCategoryPopupCat}
                        </h3>
                        <p className="text-[11px] text-slate-500">
                          Pilih sub-kategori yang akan diprioritaskan saat distribusi kategori {subCategoryPopupCat}.
                        </p>
                      </div>
                    </div>
                    <button
                      type="button"
                      onClick={() => setSubCategoryPopupCat(null)}
                      className="p-1.5 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer"
                    >
                      <X className="w-4 h-4" />
                    </button>
                  </div>

                  {/* Quick Actions & Search */}
                  <div className="space-y-2.5 shrink-0">
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <div className="flex items-center gap-1.5 flex-wrap">
                        {subCategoryPopupCat === 'INFORMASI' && (
                          <button
                            type="button"
                            onClick={() => {
                              const wajib = ['UBAH DATA', 'UPGRADE', 'DOWNGRADE', 'GANTI PASSWORD', 'GANTI NAMA SSID'];
                              setSelectedSubCategories(prev => ({
                                ...prev,
                                INFORMASI: Array.from(new Set([...(prev.INFORMASI || []), ...wajib])),
                              }));
                            }}
                            className="px-2.5 py-1 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-[10.5px] font-bold cursor-pointer"
                          >
                            ⭐ Pilih Wajib Info (5)
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => {
                            const catItems = subCategoryOptions[subCategoryPopupCat] || [];
                            setSelectedSubCategories(prev => ({
                              ...prev,
                              [subCategoryPopupCat]: Array.from(new Set([...(prev[subCategoryPopupCat] || []), ...catItems])),
                            }));
                          }}
                          className="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 text-[10.5px] font-bold cursor-pointer"
                        >
                          Pilih Semua {subCategoryPopupCat}
                        </button>
                        <button
                          type="button"
                          onClick={() => {
                            setSelectedSubCategories(prev => ({
                              ...prev,
                              [subCategoryPopupCat]: [],
                            }));
                          }}
                          className="px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 text-[10.5px] font-bold cursor-pointer"
                        >
                          Reset {subCategoryPopupCat}
                        </button>
                      </div>
                    </div>

                    <input
                      type="text"
                      placeholder={`Cari sub-kategori ${subCategoryPopupCat}...`}
                      value={subCatChecklistFilter}
                      onChange={(e) => setSubCatChecklistFilter(e.target.value)}
                      className="w-full px-3 py-2 bg-slate-50 border border-slate-300 rounded-xl text-xs focus:bg-white focus:outline-none focus:ring-1 focus:ring-indigo-500"
                    />
                  </div>

                  {/* Checklist Items (Clean 2-Column Grid) */}
                  <div className="flex-1 overflow-y-auto p-3 bg-slate-50 border border-slate-200 rounded-xl">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                      {(subCategoryOptions[subCategoryPopupCat] || [])
                        .filter(s => !subCatChecklistFilter || s.toLowerCase().includes(subCatChecklistFilter.toLowerCase()))
                        .map((subName) => {
                          const currentCatSelections = selectedSubCategories[subCategoryPopupCat] || [];
                          const isChecked = currentCatSelections.includes(subName);
                          const isWajibInfo = subCategoryPopupCat === 'INFORMASI' && ['UBAH DATA', 'UPGRADE', 'DOWNGRADE', 'GANTI PASSWORD', 'GANTI NAMA SSID'].includes(subName);
                          return (
                            <label
                              key={`${subCategoryPopupCat}_${subName}`}
                              className={`flex items-center justify-between gap-2 px-3 py-2 rounded-xl border text-[11px] font-semibold cursor-pointer transition ${isChecked
                                ? 'bg-indigo-600 text-white border-indigo-600 shadow-2xs'
                                : isWajibInfo
                                  ? 'bg-indigo-50/60 text-indigo-950 border-indigo-200 hover:border-indigo-400'
                                  : 'bg-white text-slate-700 border-slate-200 hover:border-indigo-300'
                                }`}
                            >
                              <input
                                type="checkbox"
                                checked={isChecked}
                                onChange={() => setSelectedSubCategories(prev => {
                                  const cur = prev[subCategoryPopupCat] || [];
                                  return {
                                    ...prev,
                                    [subCategoryPopupCat]: isChecked ? cur.filter(x => x !== subName) : [...cur, subName],
                                  };
                                })}
                                className="hidden"
                              />
                              <div className="flex items-center gap-2 min-w-0">
                                <span className={`w-4 h-4 rounded flex items-center justify-center border shrink-0 text-[10px] font-black ${isChecked
                                  ? 'bg-white text-indigo-600 border-white'
                                  : 'bg-white text-transparent border-slate-300'
                                  }`}>
                                  ✓
                                </span>
                                <span className="truncate" title={subName}>{subName}</span>
                              </div>
                              {isWajibInfo && (
                                <span className={`px-1.5 py-0.5 rounded text-[9px] font-bold shrink-0 ${isChecked
                                  ? 'bg-indigo-500 text-white'
                                  : 'bg-indigo-100 text-indigo-700'
                                  }`}>
                                  Wajib
                                </span>
                              )}
                            </label>
                          );
                        })}
                    </div>
                    {(subCategoryOptions[subCategoryPopupCat] || []).filter(s => !subCatChecklistFilter || s.toLowerCase().includes(subCatChecklistFilter.toLowerCase())).length === 0 && (
                      <p className="text-xs text-slate-400 py-6 text-center w-full">Tidak ada sub-kategori yang cocok.</p>
                    )}
                  </div>

                  {/* Strict Toggle & Footer */}
                  <div className="space-y-3 shrink-0">
                    <label className="flex items-center gap-2 text-[11px] text-slate-800 font-semibold cursor-pointer p-2.5 rounded-xl bg-indigo-50/70 border border-indigo-200">
                      <input
                        type="checkbox"
                        checked={strictSubCategory}
                        onChange={(e) => setStrictSubCategory(e.target.checked)}
                        className="rounded text-indigo-600 accent-indigo-600"
                      />
                      <span>Mode Ketat: Hanya ambil tiket yang cocok dengan ceklis sub-kategori di atas (terisolasi per kategori yang tercentang).</span>
                    </label>

                    <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                      <span className="text-[11px] text-slate-500 font-semibold">
                        Dipilih di {subCategoryPopupCat}: <strong className="text-indigo-700 font-mono">{(selectedSubCategories[subCategoryPopupCat] || []).length}</strong>
                        <span className="text-slate-400 mx-1.5">•</span>
                        Total semua kategori: <strong className="text-slate-800 font-mono">{totalSelectedSubCount}</strong>
                      </span>
                      <button
                        type="button"
                        onClick={() => setSubCategoryPopupCat(null)}
                        className="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-2xs cursor-pointer transition"
                      >
                        Selesai & Terapkan
                      </button>
                    </div>
                  </div>
                </div>
              </div>,
              document.body
            )}
    </div>
  );
};