<?php

use App\Http\Controllers\Api\AgentRecapController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupSettingController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EvaluatorSamplingController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OverAhtAnevController;
use App\Http\Controllers\Api\PolicyDiscussionController;
use App\Http\Controllers\Api\RealMonitoringController;
use App\Http\Controllers\Api\SamplingDistributionController;
use App\Http\Controllers\Api\SamplingTargetController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// System Health Check
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'server_time' => now()->toIso8601String(),
        'app' => 'digiQA Enterprise'
    ]);
});

// Public Auth Routes
Route::post('/login', [AuthController::class, 'login']);

// Protected API Routes (Sanctum Authentication Mandatory)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/user/heartbeat', [AuthController::class, 'heartbeat']);

    // User Profile & Password Updates
    Route::post('/user/profile', [AuthController::class, 'updateProfile']);
    Route::post('/user/password', [AuthController::class, 'updatePassword']);

    // Dashboard Endpoints
    Route::get('/dashboard/global', [DashboardController::class, 'globalDashboard']);
    Route::get('/dashboard/anev', [DashboardController::class, 'anevRanking']);
    Route::get('/dashboard/parameters-low', [DashboardController::class, 'parameterFailures']);

// Agent Recap & Excel Import / Clear Endpoints (View 5)
Route::get('/agents/recap', [AgentRecapController::class, 'index']);
Route::post('/agents/preview-excel', [AgentRecapController::class, 'previewExcel']);
Route::post('/agents/import-excel', [AgentRecapController::class, 'importExcel']);
Route::post('/agents/store-manual', [AgentRecapController::class, 'storeManual']);
Route::post('/agents/clear-data', [AgentRecapController::class, 'clearData']);

// Assessment Details & Master Parameters
Route::get('/assessments/{id}/scores', [AgentRecapController::class, 'assessmentScores']);
Route::get('/services/parameters', [AgentRecapController::class, 'getServicesParameters']);

// Supervisor Hub Endpoints
Route::get('/supervisor/channel-summary', [AgentRecapController::class, 'getChannelSummary']);
Route::post('/system/reset-data', [AgentRecapController::class, 'clearData']);

// Evaluator Sampling (View 6)
Route::get('/evaluators/sampling', [EvaluatorSamplingController::class, 'index']);

// Segment 2-D: Penjabaran Target Site, QA & CSO Endpoints
Route::get('/sampling/periods', [SamplingTargetController::class, 'periods']);
Route::post('/sampling/periods', [SamplingTargetController::class, 'storePeriod']);
Route::post('/sampling/periods/{period}/generate-target', [SamplingTargetController::class, 'generateTarget']);
Route::get('/sampling/targets/site', [SamplingTargetController::class, 'siteSummary']);
Route::get('/sampling/targets/evaluators', [SamplingTargetController::class, 'evaluators']);
Route::get('/sampling/targets/cso', [SamplingTargetController::class, 'csoTargets']);
Route::post('/sampling/targets/cso/unlock', [SamplingTargetController::class, 'unlockCsoTargets']);
Route::get('/sampling/targets/digilive-locks', [SamplingTargetController::class, 'digiliveLocks']);
Route::post('/sampling/targets/digilive-locks', [SamplingTargetController::class, 'saveDigiliveLocks']);
Route::post('/sampling/targets/digilive-locks/bulk', [SamplingTargetController::class, 'bulkSaveDigiliveLocks']);

// Segment 2-C: Auto Distribution Ticket & QA Bucket Endpoints
Route::post('/sampling/periods/{period}/distribute', [SamplingDistributionController::class, 'distribute']);
Route::post('/sampling/periods/{period}/distribute-daily', [SamplingDistributionController::class, 'distributeDaily']);
Route::post('/sampling/periods/{period}/composition', [SamplingDistributionController::class, 'updateComposition']);
Route::get('/sampling/monitoring/qa-handling', [SamplingDistributionController::class, 'monitoringQaHandling']);
Route::get('/sampling/monitoring/audit-performance', [SamplingDistributionController::class, 'auditQaPerformance']);
Route::get('/sampling/bucket/tickets', [SamplingDistributionController::class, 'bucketTickets']);
Route::get('/sampling/quota-requests', [SamplingDistributionController::class, 'quotaRequests']);
Route::post('/sampling/quota-requests', [SamplingDistributionController::class, 'storeQuotaRequest']);
Route::get('/sampling/extra-quota/deficit-analysis', [SamplingDistributionController::class, 'getDeficitAnalysis']);
Route::post('/sampling/extra-quota/grant', [SamplingDistributionController::class, 'grantExtraQuota']);
Route::post('/sampling/assignments/{id}/start', [SamplingDistributionController::class, 'start']);
Route::post('/sampling/assignments/{id}/hold', [SamplingDistributionController::class, 'hold']);
Route::post('/sampling/assignments/{id}/abandon', [SamplingDistributionController::class, 'abandon']);
Route::post('/sampling/assignments/{id}/complete', [SamplingDistributionController::class, 'complete']);
Route::post('/sampling/assignments/{id}/uncomplete', [SamplingDistributionController::class, 'uncomplete']);
Route::post('/sampling/assignments/{id}/skip', [SamplingDistributionController::class, 'skip']);
Route::post('/sampling/assignments/{id}/reopen', [SamplingDistributionController::class, 'reopenTicket']);
Route::post('/sampling/ticket/{id}/reopen', [SamplingDistributionController::class, 'reopenTicket']);
Route::post('/sampling/assignments/{id}/reassign', [SamplingDistributionController::class, 'reassign']);
Route::post('/sampling/simulate/expire-stale', [SamplingDistributionController::class, 'simulateExpireStale']);
Route::delete('/sampling/assignments/{id}', [SamplingDistributionController::class, 'destroyAssignment']);
Route::post('/sampling/assignments/bulk-delete', [SamplingDistributionController::class, 'bulkDeleteAssignments']);
Route::get('/sampling/reassignment-logs', [SamplingDistributionController::class, 'reassignmentLogs']);
Route::get('/sampling/roster', [SamplingDistributionController::class, 'getQaRoster']);
Route::post('/sampling/roster/readiness', [SamplingDistributionController::class, 'setQaReadiness']);
Route::post('/sampling/roster/bulk-update', [SamplingDistributionController::class, 'bulkUpdateQaRoster']);
Route::post('/sampling/roster/cutoff-sweep', [SamplingDistributionController::class, 'cutoffSweep']);
Route::get('/sampling/my-status', [SamplingDistributionController::class, 'getMyReadiness']);
Route::post('/sampling/my-readiness', [SamplingDistributionController::class, 'setMyReadiness']);
Route::get('/sampling/import-readiness-status', [SamplingDistributionController::class, 'getImportReadinessStatus']);
Route::post('/sampling/bucket/clear', [SamplingDistributionController::class, 'clearBucket']);
Route::post('/sampling/bucket/recall', [SamplingDistributionController::class, 'recallTickets']);
Route::get('/sampling/import-batches', [SamplingDistributionController::class, 'importBatches']);
Route::post('/sampling/batches/{batchId}/rollback', [SamplingDistributionController::class, 'rollbackBatch']);
Route::post('/sampling/upload-badrating', [SamplingDistributionController::class, 'uploadBadRating']);
Route::post('/sampling/sync-badrating-elimination', [SamplingDistributionController::class, 'syncBadRatingElimination']);
Route::get('/sampling/badrating-tickets', [SamplingDistributionController::class, 'getBadRatingTickets']);
Route::get('/sampling/badrating-elimination-keys', [SamplingDistributionController::class, 'getBadRatingEliminationKeys']);
// Monitoring Bad Rating Google Spreadsheet Scraper & Pool Validation (SPV/Admin ONLY)
Route::get('/sampling/badrating-sheet/settings', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'settings']);
Route::post('/sampling/badrating-sheet/detect-sheets', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'detectSheets']);
Route::post('/sampling/badrating-sheet/settings', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'saveSettings']);
Route::post('/sampling/badrating-sheet/refresh', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'refresh']);
Route::post('/sampling/badrating-sheet/sync-to-pool', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'syncToPool']);
Route::delete('/sampling/badrating-sheet/settings', [\App\Http\Controllers\Api\BadRatingSheetController::class, 'disconnect']);
Route::get('/sampling/weekly-targets', [SamplingDistributionController::class, 'getWeeklyTargets']);
Route::post('/sampling/weekly-targets', [SamplingDistributionController::class, 'saveWeeklyTargets']);
Route::post('/sampling/sync-baku-tickets', [SamplingDistributionController::class, 'syncBakuTickets']);
Route::post('/sampling/lookup-icrm-refs', [SamplingDistributionController::class, 'lookupIcrmRefs']);
Route::get('/sampling/sub-categories/options', [SamplingDistributionController::class, 'getSubCategoryOptions']);
Route::get('/sampling/monitoring/sub-category-report', [SamplingDistributionController::class, 'getSubCategoryReport']);
Route::post('/sampling/periods/{period}/sub-category-rules', [SamplingDistributionController::class, 'saveSubCategoryRules']);
Route::get('/sampling/clusters', [SamplingDistributionController::class, 'getCsoClusters']);
Route::post('/sampling/clusters/rebuild', [SamplingDistributionController::class, 'rebuildCsoClusters']);
Route::post('/system/sync-evaluation-counts', [DashboardController::class, 'syncAllEvaluationCounts']);

// Real Monitoring Engine (QA Direct Observation & Auto Distribution Elimination)
Route::get('/real-monitoring', [RealMonitoringController::class, 'index']);
Route::post('/real-monitoring', [RealMonitoringController::class, 'store']);
Route::get('/real-monitoring/stats', [RealMonitoringController::class, 'stats']);
Route::get('/real-monitoring/active-agents', [RealMonitoringController::class, 'activeAgents']);
Route::get('/real-monitoring/elimination-keys', [RealMonitoringController::class, 'eliminationKeys']);
Route::get('/real-monitoring/{id}', [RealMonitoringController::class, 'show']);
Route::put('/real-monitoring/{id}', [RealMonitoringController::class, 'update']);
Route::delete('/real-monitoring/{id}', [RealMonitoringController::class, 'destroy']);

// Policy Discussions (View 7)
Route::get('/policy-discussions', [PolicyDiscussionController::class, 'index']);
Route::post('/policy-discussions', [PolicyDiscussionController::class, 'store']);
Route::get('/policy-discussions/{id}/download', [PolicyDiscussionController::class, 'download']);
Route::patch('/policy-discussions/{id}/toggle', [PolicyDiscussionController::class, 'toggleStatus']);
Route::delete('/policy-discussions/{id}', [PolicyDiscussionController::class, 'destroy']);

// Master Data Tenaga Kerja (NAKER) Endpoints
Route::get('/employees', [EmployeeController::class, 'index']);
Route::post('/employees', [EmployeeController::class, 'store']);
Route::get('/employees/{id}', [EmployeeController::class, 'show']);
Route::delete('/employees/{id}', [EmployeeController::class, 'destroy']);
Route::get('/naker', [EmployeeController::class, 'index']);

// User Management & NAKER Account Injection Endpoints
Route::get('/users', [UserController::class, 'index']);
Route::get('/users/naker-candidates', [UserController::class, 'nakerCandidates']);
Route::post('/users/sync-from-naker', [UserController::class, 'syncFromNaker']);
Route::post('/users', [UserController::class, 'store']);
Route::put('/users/{id}', [UserController::class, 'update']);
Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
Route::post('/users/{id}/toggle-status', [UserController::class, 'toggleStatus']);
Route::delete('/users/{id}', [UserController::class, 'destroy']);

// Import Profile Engine & NAKER / QSF Multi-Upload Endpoints
Route::get('/import-profiles', [ImportController::class, 'getProfiles']);
Route::post('/imports/preview', [ImportController::class, 'preview']);
Route::post('/imports/process', [ImportController::class, 'process']);
Route::get('/imports/history', [ImportController::class, 'getHistory']);
Route::delete('/imports/history/{id}', [ImportController::class, 'deleteHistory']);
Route::get('/imports/{id}/errors', [ImportController::class, 'getErrors']);

// Agent Management (Satuan)
Route::delete('/agents/{id}', [AgentRecapController::class, 'destroyAgent']);

// Export Endpoints — Roadmap V2: export data dari database ke JSON rows (frontend generate XLSX)
// GET /api/exports/naker?search=&service=&gender=
// GET /api/exports/qsf?channel=Inbound&period=2026-08
Route::get('/exports/naker', [ImportController::class, 'exportNaker']);
Route::get('/exports/qsf', [ImportController::class, 'exportQsf']);

// Notifications & Real-Time SSE Live Sync
Route::get('/realtime/stream', [NotificationController::class, 'stream']);
Route::get('/notifications', [NotificationController::class, 'index']);
Route::post('/notifications/mark-read', [NotificationController::class, 'markRead']);
Route::post('/notifications/clear-all', [NotificationController::class, 'clearAll']);
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
Route::get('/system/sync-status', [NotificationController::class, 'syncStatus']);

// Dynamic Backup Engine Integration (V1.3 Google Drive)
Route::get('/backup-settings', [BackupSettingController::class, 'index']);
Route::post('/backup-settings/save', [BackupSettingController::class, 'save']);
Route::post('/backup-settings/reset', [BackupSettingController::class, 'resetSettings']);
Route::get('/backup-settings/logs', [BackupSettingController::class, 'logs']);
Route::post('/backup-settings/clear-logs', [BackupSettingController::class, 'clearLogs']);
Route::post('/backup-settings/test-connection', [BackupSettingController::class, 'testConnection']);
Route::post('/backup-settings/trigger-manual', [BackupSettingController::class, 'triggerManual']);
Route::post('/backup-settings/oauth/auth-url', [BackupSettingController::class, 'getOAuthUrl']);
Route::post('/backup-settings/oauth/exchange-code', [BackupSettingController::class, 'exchangeOAuthCode']);
Route::post('/backup-settings/verify-auth', [BackupSettingController::class, 'verifyAuth']);

    // Over AHT & Anev Layanan (1-Link Multi-Sheet Google Spreadsheet + Strict SPV Config RBAC)
    Route::get('/over-aht-anev/data', [OverAhtAnevController::class, 'data']);
    Route::get('/over-aht-anev/settings', [OverAhtAnevController::class, 'settings']);
    Route::post('/over-aht-anev/settings', [OverAhtAnevController::class, 'saveSettings']);
    Route::post('/over-aht-anev/detect-sheets', [OverAhtAnevController::class, 'detectSheets']);
    Route::post('/over-aht-anev/test-connection', [OverAhtAnevController::class, 'detectSheets']);
    Route::post('/over-aht-anev/sync', [OverAhtAnevController::class, 'syncNow']);
    Route::delete('/over-aht-anev/settings/{tabKey?}', [OverAhtAnevController::class, 'disconnect']);
});
