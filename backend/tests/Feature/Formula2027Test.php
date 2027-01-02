<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SamplingTargetController;
use App\Models\Agent;
use App\Models\CaAssessment;
use App\Models\Category;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Services\QsfImportService;
use App\Services\Sampling\AutoDistributionEngineService;
use App\Services\Sampling\NakerVerificationService;
use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Formula2027Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $pdo = DB::connection()->getPdo();
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('FIELD', static function (...$args) {
                if (count($args) < 2) return 0;
                $needle = (string) ($args[0] ?? '');
                for ($i = 1; $i < count($args); $i++) {
                    if ($needle === (string) ($args[$i] ?? '')) return $i;
                }
                return 0;
            });
        }

        $this->buildSchema();
    }

    private function buildSchema(): void
    {
        Schema::create('sites', fn (Blueprint $t) => [$t->id(), $t->string('code')->unique(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('services', fn (Blueprint $t) => [$t->id(), $t->string('code')->unique(), $t->string('name'), $t->string('source_ca_label')->nullable(), $t->string('source_layanan_label')->nullable(), $t->text('description')->nullable(), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('users', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('username')->nullable(), $t->string('email')->nullable(), $t->string('password')->nullable(), $t->string('role')->default('supervisor'), $t->string('status')->default('active'), $t->timestamps()]);
        Schema::create('team_leaders', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('code')->nullable(), $t->string('sip_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('trainers', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('code')->nullable(), $t->string('sip_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
        Schema::create('employees', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('nik')->nullable(), $t->string('sip_id')->nullable(), $t->string('sub_service')->nullable(), $t->string('email')->nullable(), $t->string('phone')->nullable(), $t->string('gender')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('status')->default('1'), $t->timestamps()]);
        Schema::create('import_profiles', fn (Blueprint $t) => [$t->id(), $t->string('code')->nullable(), $t->string('name')->nullable(), $t->string('import_type')->nullable(), $t->string('sheet_name')->nullable(), $t->integer('header_row')->default(1), $t->integer('data_start_row')->default(2), $t->string('version')->nullable(), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('import_batches', fn (Blueprint $t) => [$t->id(), $t->foreignId('import_profile_id')->nullable(), $t->foreignId('uploaded_by')->nullable(), $t->string('original_filename')->nullable(), $t->integer('total_rows')->default(0), $t->integer('success_rows')->default(0), $t->integer('failed_rows')->default(0), $t->string('status')->default('processing'), $t->timestamp('started_at')->nullable(), $t->timestamp('completed_at')->nullable(), $t->timestamps()]);
        Schema::create('import_rows', fn (Blueprint $t) => [$t->id(), $t->foreignId('import_batch_id'), $t->integer('row_number')->nullable(), $t->text('raw_data')->nullable(), $t->string('status')->default('pending'), $t->text('error_message')->nullable(), $t->timestamps()]);
        Schema::create('import_logs', fn (Blueprint $t) => [$t->id(), $t->foreignId('import_batch_id'), $t->string('action')->nullable(), $t->text('description')->nullable(), $t->foreignId('created_by')->nullable(), $t->timestamps()]);
        Schema::create('service_mappings', fn (Blueprint $t) => [$t->id(), $t->string('source_system')->nullable(), $t->string('source_value')->nullable(), $t->foreignId('service_id')->nullable(), $t->timestamps()]);
        Schema::create('employee_assignments', fn (Blueprint $t) => [$t->id(), $t->foreignId('employee_id')->nullable(), $t->foreignId('service_id')->nullable(), $t->string('sub_service')->nullable(), $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('period_month')->nullable(), $t->date('start_date')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('agents', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('nik')->nullable(), $t->string('channel')->nullable(), $t->string('period_month')->nullable(), $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false), $t->decimal('ca_score', 5, 2)->default(90), $t->decimal('fcr_score', 5, 2)->default(100), $t->integer('evaluation_count')->default(0), $t->string('status')->nullable(), $t->string('source_role')->nullable(), $t->string('imported_by')->nullable(), $t->timestamps()]);
        Schema::create('categories', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id')->nullable(), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('sub_categories', fn (Blueprint $t) => [$t->id(), $t->foreignId('category_id'), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('platforms', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id')->nullable(), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('ca_parameters', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id'), $t->string('code')->nullable(), $t->string('name'), $t->text('description')->nullable(), $t->decimal('weight', 10, 4)->default(1), $t->integer('sequence')->default(1), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('sip_imports', fn (Blueprint $t) => [$t->id(), $t->string('file_name')->nullable(), $t->string('import_type')->nullable(), $t->foreignId('service_id')->nullable(), $t->foreignId('imported_by')->nullable(), $t->integer('total_rows')->default(0), $t->integer('success_rows')->default(0), $t->integer('failed_rows')->default(0), $t->string('status')->default('processing'), $t->timestamp('started_at')->nullable(), $t->timestamp('completed_at')->nullable(), $t->timestamps()]);
        Schema::create('sip_import_rows', fn (Blueprint $t) => [$t->id(), $t->foreignId('import_id'), $t->integer('row_number')->nullable(), $t->text('raw_data')->nullable(), $t->string('status')->default('pending'), $t->text('error_message')->nullable(), $t->timestamps()]);
        Schema::create('ca_assessments', fn (Blueprint $t) => [
            $t->id(), $t->string('idca')->nullable(), $t->string('ticket_id')->nullable(), $t->string('icrm_ticket_id')->nullable(),
            $t->string('ichat_ticket_id')->nullable(), $t->string('omni_ticket_id')->nullable(), $t->foreignId('sip_import_id')->nullable(),
            $t->foreignId('agent_id')->nullable(), $t->string('agent_name')->nullable(), $t->string('raw_agent_name')->nullable(),
            $t->string('employee_id')->nullable(), $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false),
            $t->foreignId('service_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->foreignId('team_leader_id')->nullable(),
            $t->foreignId('trainer_id')->nullable(), $t->foreignId('category_id')->nullable(), $t->foreignId('sub_category_id')->nullable(),
            $t->foreignId('platform_id')->nullable(), $t->foreignId('qa_id')->nullable(), $t->foreignId('qa_user_id')->nullable(),
            $t->string('qa_name')->nullable(), $t->string('customer_name')->nullable(), $t->string('customer_type')->nullable(),
            $t->string('customer_idpel')->nullable(), $t->string('customer_phone')->nullable(), $t->string('source')->default('QSF'),
            $t->string('source_system')->nullable(), $t->string('source_file')->nullable(), $t->string('source_ca')->nullable(),
            $t->string('source_layanan')->nullable(), $t->string('hashtag')->nullable(), $t->boolean('ever_changed')->default(false),
            $t->decimal('score_ca', 8, 2)->nullable(), $t->string('fcr')->nullable(), $t->text('fcr_note')->nullable(),
            $t->text('summary')->nullable(), $t->text('recommendation')->nullable(), $t->text('recommendation_note')->nullable(),
            $t->integer('transaction_duration_seconds')->nullable(), $t->integer('sampling_duration_seconds')->nullable(),
            $t->timestamp('transaction_at')->nullable(), $t->timestamp('measurement_at')->nullable(), $t->timestamp('imported_at')->nullable(),
            $t->boolean('is_bad_rating')->default(false), $t->integer('csat_rating')->nullable(), $t->text('bad_rating_reason')->nullable(),
            $t->timestamps(),
        ]);
        Schema::create('ca_assessment_scores', fn (Blueprint $t) => [$t->id(), $t->foreignId('assessment_id'), $t->foreignId('parameter_id'), $t->integer('score')->nullable(), $t->text('note')->nullable(), $t->timestamps()]);
        Schema::create('sampling_periods', fn (Blueprint $t) => [
            $t->id(), $t->integer('year')->default(2027), $t->integer('month')->default(1), $t->string('period_code')->unique(),
            $t->string('name')->nullable(), $t->decimal('target_ca', 5, 2)->default(90), $t->decimal('target_fcr', 5, 2)->default(100),
            $t->string('status')->default('OPEN'), $t->text('daily_category_composition')->nullable(), $t->text('daily_service_composition')->nullable(),
            $t->text('selected_sub_categories')->nullable(), $t->text('required_sub_category_targets')->nullable(), $t->text('qa_custom_category_rules')->nullable(),
            $t->text('weekly_quota_targets')->nullable(), $t->text('cso_sampling_policy')->nullable(), $t->text('cso_clusters')->nullable(), $t->timestamps(),
        ]);
        Schema::create('sampling_targets', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_period_id'), $t->string('evaluator_name'), $t->foreignId('evaluator_id')->nullable(),
            $t->string('type')->default('QA'), $t->integer('target_total')->default(8), $t->integer('mandatory_per_cso')->default(1),
            $t->integer('cso_count')->default(0), $t->integer('mandatory_total')->default(0), $t->integer('additional_target')->default(0),
            $t->text('weekly_quota_targets')->nullable(), $t->integer('actual_completed')->default(0), $t->decimal('achievement_pct', 5, 2)->default(0),
            $t->decimal('avg_score', 5, 2)->default(0), $t->string('status')->default('BELUM'), $t->timestamps(),
        ]);
        Schema::create('sampling_target_cso', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_target_id'), $t->foreignId('agent_id'),
            $t->boolean('is_under_team')->default(true), $t->string('service_group', 50)->nullable(),
            $t->unsignedInteger('target_sampling')->default(2), $t->unsignedInteger('actual_sampling')->default(0),
            $t->unsignedInteger('target_1_quota')->default(1), $t->unsignedInteger('target_1_slot')->default(0), $t->unsignedInteger('target_1_actual')->default(0), $t->boolean('target_1_locked')->default(false), $t->timestamp('target_1_locked_at')->nullable(),
            $t->unsignedInteger('target_2_quota')->default(1), $t->unsignedInteger('target_2_slot')->default(0), $t->unsignedInteger('target_2_actual')->default(0), $t->boolean('target_2_locked')->default(false), $t->timestamp('target_2_locked_at')->nullable(),
            $t->string('s1_locked_service', 50)->nullable(), $t->string('s1_service_locked_by', 100)->nullable(), $t->timestamp('s1_service_locked_at')->nullable(),
            $t->string('s2_locked_service', 50)->nullable(), $t->string('s2_service_locked_by', 100)->nullable(), $t->timestamp('s2_service_locked_at')->nullable(),
            $t->timestamps(),
        ]);
        Schema::create('evaluator_samplings', fn (Blueprint $t) => [$t->id(), $t->string('evaluator_name'), $t->string('type')->default('QA'), $t->integer('quota')->default(8), $t->integer('actual')->default(0), $t->decimal('avg_score', 5, 2)->default(90), $t->string('status')->default('Aktif'), $t->string('period_month')->default('2027-01'), $t->timestamps()]);
        Schema::create('sampling_qa_attendances', fn (Blueprint $t) => [$t->id(), $t->foreignId('sampling_period_id'), $t->string('evaluator_name'), $t->foreignId('evaluator_id')->nullable(), $t->date('work_date'), $t->string('status')->default('STANDBY'), $t->boolean('is_ready')->default(false), $t->string('shift')->nullable(), $t->string('notes')->nullable(), $t->timestamp('login_at')->nullable(), $t->timestamp('ready_at')->nullable(), $t->timestamp('end_shift_at')->nullable(), $t->integer('tickets_distributed_count')->default(0), $t->integer('tickets_completed_count')->default(0), $t->timestamps()]);
        Schema::create('sampling_assignments', fn (Blueprint $t) => [$t->id(), $t->foreignId('sampling_period_id'), $t->string('ticket_id')->nullable(), $t->string('icrm_ticket_id')->nullable(), $t->string('ichat_ticket_id')->nullable(), $t->string('omni_ticket_id')->nullable(), $t->foreignId('assessment_id')->nullable(), $t->foreignId('agent_id')->nullable(), $t->foreignId('qa_user_id')->nullable(), $t->foreignId('service_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('channel')->nullable(), $t->string('category_name')->nullable(), $t->string('sub_category_name')->nullable(), $t->string('customer_name')->nullable(), $t->string('customer_type')->nullable(), $t->string('customer_idpel')->nullable(), $t->string('customer_phone')->nullable(), $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false), $t->string('evaluator_name')->nullable(), $t->string('assignment_type')->nullable(), $t->string('status')->default('ASSIGNED'), $t->decimal('score_ca', 5, 2)->nullable(), $t->string('fcr')->nullable(), $t->text('notes')->nullable(), $t->text('skip_reason')->nullable(), $t->string('reassigned_from')->nullable(), $t->boolean('is_extra_quota')->default(false), $t->boolean('is_bad_rating')->default(false), $t->integer('csat_rating')->nullable(), $t->text('bad_rating_reason')->nullable(), $t->foreignId('quota_request_id')->nullable(), $t->timestamp('assigned_at')->nullable(), $t->timestamp('valid_until')->nullable(), $t->timestamp('started_at')->nullable(), $t->timestamp('completed_at')->nullable(), $t->timestamp('hold_at')->nullable(), $t->timestamp('abandoned_at')->nullable(), $t->timestamps()]);
        Schema::create('notifications', fn (Blueprint $t) => [$t->id(), $t->foreignId('user_id')->nullable(), $t->string('title'), $t->text('message')->nullable(), $t->string('type')->nullable(), $t->string('action_url')->nullable(), $t->string('target_role')->nullable(), $t->foreignId('target_user_id')->nullable(), $t->text('data')->nullable(), $t->boolean('is_read')->default(false), $t->timestamps()]);
        Schema::create('bad_rating_tickets', fn (Blueprint $t) => [$t->id(), $t->string('ticket_id', 100), $t->string('no_transaksi', 100)->nullable(), $t->string('source_channel', 50), $t->string('customer_name', 150)->nullable(), $t->string('customer_phone', 50)->nullable(), $t->string('agent_name', 150)->nullable(), $t->tinyInteger('csat_rating')->nullable(), $t->text('bad_rating_reason')->nullable(), $t->datetime('transaction_date')->nullable(), $t->foreignId('sampling_assignment_id')->nullable(), $t->boolean('is_matched_sampling')->default(false), $t->string('matched_qa_name', 150)->nullable(), $t->string('file_name', 255)->nullable(), $t->string('period_month', 20)->nullable(), $t->timestamps()]);
        Schema::create('sampling_reassignment_logs', fn (Blueprint $t) => [$t->id(), $t->foreignId('assignment_id')->nullable(), $t->string('from_evaluator')->nullable(), $t->string('to_evaluator')->nullable(), $t->string('previous_evaluator')->nullable(), $t->string('new_evaluator')->nullable(), $t->text('reason')->nullable(), $t->string('reassigned_by')->nullable(), $t->timestamps()]);
        Schema::create('sampling_quota_requests', fn (Blueprint $t) => [$t->id(), $t->foreignId('sampling_period_id'), $t->string('evaluator_name'), $t->integer('requested_count')->default(10), $t->text('reason')->nullable(), $t->string('status')->default('PENDING'), $t->timestamps()]);
        Schema::create('real_monitorings', fn (Blueprint $t) => [$t->id(), $t->date('monitoring_date')->nullable(), $t->time('monitoring_time')->nullable(), $t->string('no_icrm')->nullable(), $t->string('no_transaksi')->nullable(), $t->string('no_omni')->nullable(), $t->string('no_ichat')->nullable(), $t->string('nama_agent')->nullable(), $t->string('layanan')->nullable(), $t->foreignId('qa_user_id')->nullable(), $t->string('qa_name')->nullable(), $t->boolean('is_eliminated')->default(false), $t->text('notes')->nullable(), $t->timestamps()]);
        Schema::create('monthly_trends', fn (Blueprint $t) => [$t->id(), $t->string('month_name'), $t->integer('month_num'), $t->integer('year')->default(2027), $t->decimal('ca_score', 5, 2)->default(0), $t->decimal('fcr_score', 5, 2)->default(0), $t->decimal('target_ca', 5, 2)->default(85), $t->decimal('target_fcr', 5, 2)->default(100), $t->integer('total_calls')->default(0), $t->timestamps()]);
    }

    public function test_equal_2x_target_excludes_back_office_and_spv_locks_enforce_ichat_sub_service(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $outboundCall = Service::create(['code' => 'OUTBOUND_CALL', 'name' => 'Outbound Call', 'status' => true]);
        $backOffice = Service::create(['code' => 'BACK_OFFICE', 'name' => 'Back Office', 'status' => true]);

        $spv = User::create(['name' => 'SPV AUDIT', 'username' => 'spv_audit', 'email' => 'spv@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        User::create(['name' => 'QA 2027 SATU', 'username' => 'qa_2027', 'email' => 'qa2027@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        $catInfo = Category::create(['service_id' => $digilive->id, 'code' => 'INF', 'name' => 'INFORMASI', 'status' => true]);
        Category::create(['service_id' => $inbound->id, 'code' => 'INF_INB', 'name' => 'INFORMASI', 'status' => true]);

        $empDig = Employee::create(['name' => 'DIGILIVE CSO SATU', 'sip_id' => 'digilive.satu', 'site_id' => $smg->id, 'status' => true]);
        $empInb = Employee::create(['name' => 'INBOUND CSO SATU', 'sip_id' => 'inbound.satu', 'site_id' => $smg->id, 'status' => true]);
        $empObc = Employee::create(['name' => 'OUTBOUND CSO SATU', 'sip_id' => 'outbound.satu', 'site_id' => $smg->id, 'status' => true]);
        $empBo  = Employee::create(['name' => 'BACK OFFICE CSO', 'sip_id' => 'bo.satu', 'site_id' => $smg->id, 'status' => true]);

        EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE ALL', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empInb->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO INBOUND', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empObc->id, 'service_id' => $outboundCall->id, 'sub_service' => 'CSO OUTBOUND CALL', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empBo->id, 'service_id' => $backOffice->id, 'sub_service' => 'CSO BACK OFFICE', 'site_id' => $smg->id, 'status' => true]);

        NakerVerificationService::syncAllAgentsFromNaker();

        // 1. Target Matrix: 3 active operational CSOs (Digilive + Inbound + Outbound Call), ZERO Back Office
        // Minimum monthly target per evaluator is floored at 300 (when 2x Under-Team CSO < 300)
        $summary = SamplingTargetEngineService::getSiteSummary('2027-01');
        $this->assertSame(3, $summary['under_team_cso_count']);
        $this->assertSame(6, $summary['mandatory_per_qa']);
        $this->assertSame(300, $summary['target_per_evaluator']);

        $digAgent = Agent::where('name', 'LIKE', '%DIGILIVE CSO SATU%')->firstOrFail();

        // 2. SPV locks Digilive CSO for S.1 (Tgl 1-15) to 'Comment Instagram' via SamplingTargetController
        $targetCtrl = app(SamplingTargetController::class);
        $lockReq = Request::create('/api/sampling/targets/digilive-locks', 'POST', [
            'period' => '2027-01',
            'agent_id' => $digAgent->id,
            's1_locked_service' => 'Comment Instagram',
            's2_locked_service' => 'Layanan DM',
        ]);
        $lockReq->setUserResolver(static fn () => $spv);
        $lockRes = json_decode($targetCtrl->saveDigiliveLocks($lockReq)->getContent(), true);
        $this->assertTrue($lockRes['success']);

        // Verify GET /digilive-locks & /cso reflect S.1 & S.2 locks
        $getLockReq = Request::create('/api/sampling/targets/digilive-locks', 'GET', ['period' => '2027-01']);
        $getLockReq->setUserResolver(static fn () => $spv);
        $locksList = json_decode($targetCtrl->digiliveLocks($getLockReq)->getContent(), true);
        $this->assertCount(1, $locksList['data']);
        $this->assertSame('Comment Instagram', $locksList['data'][0]['s1_locked_service']);
        $this->assertSame('Layanan DM', $locksList['data'][0]['s2_locked_service']);

        // 3. Seed 3 iChat tickets for DIGILIVE CSO SATU on 2027-01-01 (I-Chat, Layanan DM, Comment Instagram) WITHOUT any matching iCRM
        CaAssessment::create([
            'idca' => 'CA-ICHAT-1', 'ticket_id' => '900001', 'ichat_ticket_id' => '900001',
            'agent_id' => $digAgent->id, 'agent_name' => $digAgent->name, 'employee_id' => $empDig->id,
            'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfo->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:900001 #ICHAT_VIA:I_CHAT',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true,
            'summary' => 'Standalone iChat Myiconnet tanpa iCRM', 'transaction_at' => '2027-01-01 09:00:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-ICHAT-2', 'ticket_id' => '900002', 'ichat_ticket_id' => '900002',
            'agent_id' => $digAgent->id, 'agent_name' => $digAgent->name, 'employee_id' => $empDig->id,
            'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfo->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'Layanan DM', 'hashtag' => '#ICHAT:900002 #ICHAT_VIA:LAYANAN_DM',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true,
            'summary' => 'Standalone DM Instagram tanpa iCRM', 'transaction_at' => '2027-01-01 09:05:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-ICHAT-3', 'ticket_id' => '900003', 'ichat_ticket_id' => '900003',
            'agent_id' => $digAgent->id, 'agent_name' => $digAgent->name, 'employee_id' => $empDig->id,
            'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfo->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'Comment Instagram', 'hashtag' => '#ICHAT:900003 #ICHAT_VIA:COMMENT_INSTAGRAM',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true,
            'summary' => 'Standalone Comment IG tanpa iCRM', 'transaction_at' => '2027-01-01 09:10:00',
        ]);

        // 4. Distribute on 2027-01-02 (S.1: Tgl 1-15): strict S.1 lock must pick ONLY Comment Instagram (900003), even if respect_service_targets=false & I-CHAT asked!
        $distRes = AutoDistributionEngineService::runDailyDistribution(
            '2027-01',
            '2027-01-02',
            ['QA 2027 SATU'],
            false,
            ['INFORMASI' => 1, 'GANGGUAN' => 0, 'KELUHAN' => 0, 'PERMOHONAN' => 0],
            ['I-CHAT' => 1, 'LAYANAN DM' => 1, 'COMMENT INSTAGRAM' => 1, 'GOOGLE PLAY' => 0, 'INBOUND' => 0, 'EMAIL' => 0, 'OUTBOND' => 0],
            'kategori',
            ['respect_service_targets' => false]
        );

        $this->assertSame(1, $distRes['total_inserted']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => '900003']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => '900001']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => '900002']);
    }

    public function test_qsf_import_maps_four_ichat_vias_and_excludes_back_office_from_icrm(): void
    {
        Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        Service::create(['code' => 'BACK_OFFICE', 'name' => 'Back Office', 'status' => true]);

        $svc = app(QsfImportService::class);
        $icrmPreview = $svc->preview([
            ['idTiket' => 'E1111111', 'namaKelompok' => 'INTERNAL', 'namaKondisi' => 'ESKALASI', 'namaSumber' => 'BACK OFFICE', 'penerimaLaporan' => 'BO.02 TEST', 'waktuLapor' => '2027-01-01 10:00:00'],
            ['idTiket' => 'E2222222', 'namaKelompok' => 'INFORMASI', 'namaKondisi' => 'TAGIHAN', 'namaSumber' => 'PHONE', 'penerimaLaporan' => 'CSO.02 TEST', 'waktuLapor' => '2027-01-01 10:05:00'],
        ], 'Auto', 'ListTicketingRetail.xls', 'CRM_RAW');

        $this->assertFalse($icrmPreview['items'][0]['is_valid']);
        $this->assertTrue($icrmPreview['items'][1]['is_valid']);
        $this->assertSame('Inbound', $icrmPreview['items'][1]['channel']);

        $this->assertSame('Layanan DM', AutoDistributionEngineService::resolveIchatSubService((object)['via' => 'Instagram', 'idVia' => '5']));
        $this->assertSame('Comment Instagram', AutoDistributionEngineService::resolveIchatSubService((object)['via' => 'Instagram Comment', 'idVia' => '10']));
        $this->assertSame('I-Chat', AutoDistributionEngineService::resolveIchatSubService((object)['via' => 'Myiconnet', 'idVia' => '6']));
        $this->assertSame('Google Play', AutoDistributionEngineService::resolveIchatSubService((object)['via' => 'Play Store Review']));
    }

    public function test_naker_sip_uses_first_and_last_name_ignoring_plotting_column(): void
    {
        Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        Service::create(['code' => 'TEAM_LEADER', 'name' => 'Team Leader', 'status' => true]);
        Service::create(['code' => 'TRAINER', 'name' => 'Trainer', 'status' => true]);

        // 1. Verify generator rule for 1, 2, 3, and 4+ words
        $this->assertSame('musripah', \App\Services\NakerImportService::generateStandardSip('MUSRIPAH'));
        $this->assertSame('achmad.nurochim', \App\Services\NakerImportService::generateStandardSip('ACHMAD NUROCHIM'));
        $this->assertSame('achmad.anwar', \App\Services\NakerImportService::generateStandardSip('ACHMAD CHOERUL ANWAR'));
        $this->assertSame('afi.zein', \App\Services\NakerImportService::generateStandardSip('AFI FACHMI NOOR ZEIN'));
        $this->assertSame('adella.ahkam', \App\Services\NakerImportService::generateStandardSip('ADELLA SUVY FAHRIYATUL AHKAM'));

        // Seed existing employee with wrong shifted SIP from legacy plotting
        $existing = Employee::create(['name' => 'ACHMAD CHOERUL ANWAR', 'sip_id' => 'febrina.larasati', 'gender' => 'PRIA', 'status' => 'active']);

        $nakerSvc = app(\App\Services\NakerImportService::class);
        $rows = [
            ['NAMA' => 'ACHMAD CHOERUL ANWAR', 'ID SIP' => 'febrina.larasati', 'JK' => 'L', 'LAYANAN' => 'CSO INBOUND', 'TEAM TL' => 'AHMAD RINALDI', 'TEAM TRAINER' => 'ADELA SUVY AHKAM', 'SITE' => 'SMG'],
            ['NAMA' => 'AFI FACHMI NOOR ZEIN', 'ID SIP' => 'iqbal.ibrahim', 'JK' => 'L', 'LAYANAN' => 'CSO DIGILIVE CHAT - MY ICON+', 'TEAM TL' => 'AHMAD RINALDI', 'TEAM TRAINER' => 'ADELA SUVY AHKAM', 'SITE' => 'SMG'],
            ['NAMA' => 'MUSRIPAH', 'ID SIP' => 'orang.lain', 'JK' => 'P', 'LAYANAN' => 'CSO DIGILIVE CHAT - MY ICON+', 'TEAM TL' => 'AHMAD RINALDI', 'TEAM TRAINER' => 'ADELA SUVY AHKAM', 'SITE' => 'SMG'],
        ];

        $preview = $nakerSvc->preview($rows, 'PLOTTING_2027_01.xlsx');
        $this->assertSame('achmad.anwar', $preview['items'][0]['sip_id']);
        $this->assertSame('afi.zein', $preview['items'][1]['sip_id']);
        $this->assertSame('musripah', $preview['items'][2]['sip_id']);

        $importRes = $nakerSvc->import($rows, 'PLOTTING_2027_01.xlsx', 'upsert', null, ['period_month' => '2027-01']);
        $this->assertTrue($importRes['success']);
        $this->assertSame(0, $importRes['batch_failed_rows']);

        // Existing record updated in-place (zero duplicate), wrong SIP replaced with first.last
        $this->assertSame(1, Employee::where('name', 'ACHMAD CHOERUL ANWAR')->count());
        $this->assertSame('achmad.anwar', $existing->fresh()->sip_id);
        $this->assertDatabaseHas('employees', ['name' => 'AFI FACHMI NOOR ZEIN', 'sip_id' => 'afi.zein']);
        $this->assertDatabaseHas('employees', ['name' => 'MUSRIPAH', 'sip_id' => 'musripah']);
        $this->assertDatabaseHas('employees', ['name' => 'AHMAD RINALDI', 'sip_id' => 'ahmad.rinaldi']);
        $this->assertDatabaseHas('employees', ['name' => 'ADELA SUVY AHKAM', 'sip_id' => 'adela.ahkam']);
    }

    public function test_digilive_locks_overlay_naker_sub_service_and_exclude_moved_non_digilive_agents(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);

        // Active Digilive CSO whose Agent row has NULL sub_channel -> MUST overlay EmployeeAssignment.sub_service
        $empDig = Employee::create(['name' => 'ADELLA DINDA SAVIRA', 'sip_id' => 'adella.savira', 'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+', 'status' => 'active']);
        EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+', 'site_id' => $smg->id, 'period_month' => '2027-01', 'status' => true]);
        Agent::create(['name' => 'ADELLA DINDA SAVIRA', 'nik' => 'adella.savira', 'channel' => 'Digilive', 'site_id' => $smg->id, 'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true]);

        // Moved CSO: Agent row still has Inbound + stale Digilive sub_channel, but active NAKER is INBOUND -> MUST NOT appear in Digilive Locks
        $empInb = Employee::create(['name' => 'ARIEFA NAILA IZZATI', 'sip_id' => 'ariefa.izzati', 'sub_service' => 'CSO OUTBOUND - CX', 'status' => 'active']);
        EmployeeAssignment::create(['employee_id' => $empInb->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO OUTBOUND - CX', 'site_id' => $smg->id, 'period_month' => '2027-01', 'status' => true]);
        Agent::create(['name' => 'ARIEFA NAILA IZZATI', 'nik' => 'ariefa.izzati', 'channel' => 'Inbound', 'site_id' => $smg->id, 'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true]);

        $locks = SamplingTargetEngineService::getDigiliveLocksForPeriod('2027-01');
        $this->assertSame(1, $locks['total_digilive']);
        $this->assertSame('ADELLA DINDA SAVIRA', $locks['data'][0]['agent_name']);
        $this->assertSame('CSO DIGILIVE CHAT - MY ICON+', $locks['data'][0]['sub_channel']);
    }

    public function test_mixed_ichat_filename_does_not_poison_icrm_non_digilive_and_recognizes_outbound_cx(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $emailOut = Service::create(['code' => 'EMAIL_OUTBOUND', 'name' => 'Email Outbound', 'status' => true]);
        $outboundCall = Service::create(['code' => 'OUTBOUND_CALL', 'name' => 'Outbound Call', 'status' => true]);

        User::create(['name' => 'SPV AUDIT', 'username' => 'spv_audit', 'email' => 'spv@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        User::create(['name' => 'QA 2027 SATU', 'username' => 'qa_2027', 'email' => 'qa2027@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        Category::create(['service_id' => $digilive->id, 'code' => 'INF', 'name' => 'INFORMASI', 'status' => true]);
        Category::create(['service_id' => $inbound->id, 'code' => 'INF_INB', 'name' => 'INFORMASI', 'status' => true]);

        $empDig = Employee::create(['name' => 'DIGILIVE CSO SATU', 'sip_id' => 'digilive.satu', 'site_id' => $smg->id, 'status' => true]);
        $empInb = Employee::create(['name' => 'INBOUND CSO SATU', 'sip_id' => 'inbound.satu', 'site_id' => $smg->id, 'status' => true]);
        $empEml = Employee::create(['name' => 'EMAIL CSO SATU', 'sip_id' => 'email.satu', 'site_id' => $smg->id, 'status' => true]);
        $empObCx = Employee::create(['name' => 'OUTBOUND CX SATU', 'sip_id' => 'outbound.cx', 'site_id' => $smg->id, 'sub_service' => 'CSO OUTBOUND - CX', 'status' => true]);

        EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empInb->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO INBOUND', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empEml->id, 'service_id' => $emailOut->id, 'sub_service' => 'CSO EMAIL', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empObCx->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO OUTBOUND - CX', 'site_id' => $smg->id, 'status' => true]);

        NakerVerificationService::syncAllAgentsFromNaker();

        $mixedRows = [
            [
                'ticket_id' => '900101',
                'ichat_ticket_id' => '900101',
                'source_ca' => '900101',
                'agent_name' => 'DIGILIVE CSO SATU',
                'channel' => 'Digilive',
                'ichat_sub_service' => 'I-Chat',
                'hashtag' => '#ICHAT:900101 #ICHAT_VIA:I_CHAT',
                'category' => 'INFORMASI',
                'sub_category' => 'BILLING',
                'transaction_at' => '2027-01-01 10:00:00',
                'tarikan_source' => 'ICHAT',
                'source_file' => 'report-conversation-2027-01-01.xlsx',
            ],
            [
                'ticket_id' => 'ENAEJ101',
                'source_ca' => 'ENAEJ101',
                'agent_name' => 'INBOUND CSO SATU',
                'channel' => 'Inbound',
                'via' => 'Phone',
                'hashtag' => '#ICRM:ENAEJ101',
                'category' => 'INFORMASI',
                'sub_category' => 'TAGIHAN',
                'transaction_at' => '2027-01-01 10:05:00',
                'tarikan_source' => 'ICRM',
                'source_file' => 'ListTicketingRetail.xls',
            ],
            [
                'ticket_id' => 'ENAEJ102',
                'source_ca' => 'ENAEJ102',
                'agent_name' => 'EMAIL CSO SATU',
                'channel' => 'Email',
                'hashtag' => '#ICRM:ENAEJ102',
                'category' => 'KELUHAN',
                'sub_category' => 'DEAKTIVASI',
                'transaction_at' => '2027-01-01 10:10:00',
                'tarikan_source' => 'ICRM',
                'source_file' => 'ListTicketingRetail.xls',
            ],
            [
                'ticket_id' => 'ENAEJ103',
                'source_ca' => 'ENAEJ103',
                'agent_name' => 'OUTBOUND CX SATU',
                'channel' => 'Inbound',
                'hashtag' => '#ICRM:ENAEJ103',
                'category' => 'INFORMASI',
                'sub_category' => 'BILLING',
                'transaction_at' => '2027-01-01 10:15:00',
                'tarikan_source' => 'ICRM',
                'source_file' => 'ListTicketingRetail.xls',
            ],
        ];

        $svc = app(QsfImportService::class);

        // Even when batch file_name is 'report-conversation-2027-01-01.xlsx', ICRM rows MUST NOT become I-Chat
        $preview = $svc->preview($mixedRows, 'Auto', 'report-conversation-2027-01-01.xlsx', 'CRM_RAW');
        $this->assertTrue($preview['items'][1]['is_valid']);
        $this->assertSame('Inbound', $preview['items'][1]['source_layanan']);

        $importRes = $svc->import($mixedRows, 'Auto', 'report-conversation-2027-01-01.xlsx', 'upsert', null, [
            'import_type' => 'CRM_RAW',
        ]);
        $this->assertTrue($importRes['success']);

        $inbAsm = CaAssessment::where('ticket_id', 'ENAEJ101')->firstOrFail();
        $emlAsm = CaAssessment::where('ticket_id', 'ENAEJ102')->firstOrFail();
        $obCxAsm = CaAssessment::where('ticket_id', 'ENAEJ103')->firstOrFail();

        $this->assertSame($inbound->id, $inbAsm->service_id);
        $this->assertSame('Inbound', $inbAsm->source_layanan);
        $this->assertStringNotContainsString('#ICHAT', (string)$inbAsm->hashtag);

        $emailInboundSvc = Service::where('code', 'EMAIL_INBOUND')->first();
        $this->assertNotNull($emailInboundSvc);
        $this->assertSame($emailInboundSvc->id, $emlAsm->service_id);
        $this->assertNotSame($digilive->id, $emlAsm->service_id);
        $this->assertSame('Email', $emlAsm->source_layanan);
        $this->assertStringNotContainsString('#ICHAT', (string)$emlAsm->hashtag);

        $this->assertSame('OUTBOND', SamplingTargetEngineService::classifyAgentServiceGroup('Inbound', 'CSO OUTBOUND - CX'));
        [$okObCx, $obSvcId, $obCh, , , $obLay] = AutoDistributionEngineService::validateCandidateAgainstMasterNaker($obCxAsm->load('category', 'subCategory', 'service'));
        $this->assertTrue($okObCx);
        $this->assertSame($outboundCall->id, $obSvcId);
        $this->assertSame('OUTBOND', $obLay);

        $distRes = AutoDistributionEngineService::runDailyDistribution(
            '2027-01',
            '2027-01-02',
            ['QA 2027 SATU'],
            false,
            ['INFORMASI' => 2, 'GANGGUAN' => 0, 'KELUHAN' => 1, 'PERMOHONAN' => 0],
            ['I-CHAT' => 1, 'LAYANAN DM' => 0, 'COMMENT INSTAGRAM' => 0, 'GOOGLE PLAY' => 0, 'INBOUND' => 1, 'EMAIL' => 0, 'OUTBOND' => 0],
            'layanan'
        );

        $this->assertSame(4, $distRes['total_inserted']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => '900101', 'channel' => 'Digilive']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => 'ENAEJ101', 'channel' => 'Inbound']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => 'ENAEJ102', 'channel' => 'Email']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => 'ENAEJ103', 'channel' => 'Outbound Call']);
    }

    public function test_daily_target_14_backfills_missing_subservices_without_repeating_cso(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);

        User::create(['name' => 'QA BACKFILL 14', 'username' => 'qa_bf14', 'email' => 'qa_bf14@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        $catInfo = Category::create(['service_id' => $digilive->id, 'code' => 'INF', 'name' => 'INFORMASI', 'status' => true]);
        $catKel = Category::create(['service_id' => $digilive->id, 'code' => 'KLH', 'name' => 'KELUHAN', 'status' => true]);
        $catGgn = Category::create(['service_id' => $digilive->id, 'code' => 'GGN', 'name' => 'GANGGUAN', 'status' => true]);
        Category::create(['service_id' => $inbound->id, 'code' => 'INF_INB', 'name' => 'INFORMASI', 'status' => true]);

        // Seed 14 distinct Digilive CSOs with only I-Chat & Layanan DM tickets (Comment IG = 0, Google Play = 0, Inbound = 0)
        $csoSuffixes = ['ALFA', 'BETA', 'CITRA', 'DIANA', 'ERIKA', 'FANI', 'GITA', 'HANA', 'INDAH', 'JIHAN', 'KARINA', 'LESTARI', 'MAYA', 'NILA'];
        foreach ($csoSuffixes as $idx => $suffix) {
            $i = $idx + 1;
            $empName = "DIGILIVE {$suffix}";
            $sip = 'digilive.' . strtolower($suffix);
            $emp = Employee::create(['name' => $empName, 'sip_id' => $sip, 'site_id' => $smg->id, 'status' => true]);
            EmployeeAssignment::create([
                'employee_id' => $emp->id,
                'service_id' => $digilive->id,
                'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+',
                'site_id' => $smg->id,
                'status' => true,
            ]);
            NakerVerificationService::syncAllAgentsFromNaker();
            $ag = Agent::where('nik', $sip)->firstOrFail();

            $isDm = ($i <= 2);
            $catId = ($i <= 6) ? $catInfo->id : (($i <= 8) ? $catGgn->id : $catKel->id);
            CaAssessment::create([
                'idca' => "CA-BF-{$i}",
                'ticket_id' => (string)(910000 + $i),
                'ichat_ticket_id' => (string)(910000 + $i),
                'agent_id' => $ag->id,
                'agent_name' => $ag->name,
                'employee_id' => $emp->id,
                'site_id' => $smg->id,
                'service_id' => $digilive->id,
                'category_id' => $catId,
                'source' => 'CRM_RAW',
                'source_layanan' => $isDm ? 'Layanan DM' : 'I-Chat',
                'hashtag' => '#ICHAT:' . (910000 + $i) . ' #ICHAT_VIA:' . ($isDm ? 'LAYANAN_DM' : 'I_CHAT'),
                'source_file' => 'report-conversation-2027-01-01.xlsx',
                'cso_classification' => 'VERIFIED_NAKER',
                'is_naker_verified' => true,
                'summary' => "Tiket transaksi {$empName}",
                'transaction_at' => '2027-01-01 10:00:00',
            ]);
        }

        // Standard UI 14 preset: I-CHAT 7, LAYANAN DM 2, COMMENT INSTAGRAM 1, GOOGLE PLAY 1, INBOUND 3
        // Previously stopped at 9 (7 + 2). Must now backfill full 14/14 across distinct CSOs.
        $res = AutoDistributionEngineService::runDailyDistribution(
            '2027-01',
            '2027-01-02',
            ['QA BACKFILL 14'],
            false,
            ['INFORMASI' => 6, 'GANGGUAN' => 2, 'KELUHAN' => 6, 'PERMOHONAN' => 0],
            ['I-CHAT' => 7, 'LAYANAN DM' => 2, 'COMMENT INSTAGRAM' => 1, 'GOOGLE PLAY' => 1, 'INBOUND' => 3, 'EMAIL' => 0, 'OUTBOND' => 0],
            'layanan'
        );

        $this->assertSame(14, $res['total_inserted']);
        $this->assertSame(14, \App\Models\SamplingAssignment::where('evaluator_name', 'QA BACKFILL 14')->distinct('agent_id')->count('agent_id'));
    }

    public function test_recall_quota_requests_and_expire_stale_work_with_evaluator_filter(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $spv = User::create(['name' => 'SPV AUDIT', 'username' => 'spv_audit', 'email' => 'spv@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        $qa = User::create(['name' => 'HANI DWI SURYO', 'username' => 'hani.suryo', 'email' => 'hani@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        $period = SamplingTargetEngineService::getOrCreatePeriod('2027-01');
        $rawOpen = CaAssessment::create([
            'idca' => 'CA-RAW-OPEN',
            'ticket_id' => 'ENAEJ901',
            'agent_name' => 'INBOUND CSO ALFA',
            'site_id' => $smg->id,
            'service_id' => $inbound->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Inbound',
            'transaction_at' => '2027-01-01 10:00:00',
        ]);
        $rawDone = CaAssessment::create([
            'idca' => 'CA-RAW-DONE',
            'ticket_id' => 'ENAEJ902',
            'agent_name' => 'INBOUND CSO BETA',
            'site_id' => $smg->id,
            'service_id' => $inbound->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Inbound',
            'transaction_at' => '2027-01-01 10:05:00',
        ]);

        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'assessment_id' => $rawOpen->id,
            'ticket_id' => 'ENAEJ901',
            'evaluator_name' => $qa->name,
            'service_id' => $inbound->id,
            'site_id' => $smg->id,
            'channel' => 'Inbound',
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);
        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'assessment_id' => $rawDone->id,
            'ticket_id' => 'ENAEJ902',
            'evaluator_name' => $qa->name,
            'service_id' => $inbound->id,
            'site_id' => $smg->id,
            'channel' => 'Inbound',
            'status' => 'COMPLETED',
            'assigned_at' => now(),
            'completed_at' => now(),
        ]);
        \App\Models\SamplingQuotaRequest::create([
            'sampling_period_id' => $period->id,
            'evaluator_name' => $qa->name,
            'requested_count' => 5,
            'reason' => 'Test kuota',
            'status' => 'PENDING',
        ]);

        $ctrl = app(\App\Http\Controllers\Api\SamplingDistributionController::class);

        $qReq = Request::create('/api/sampling/quota-requests', 'GET', ['period' => '2027-01', 'evaluator' => $qa->name]);
        $qReq->setUserResolver(static fn () => $spv);
        $qRes = $ctrl->quotaRequests($qReq);
        $this->assertSame(200, $qRes->getStatusCode());
        $this->assertCount(1, json_decode($qRes->getContent(), true)['data']);

        $expReq = Request::create('/api/sampling/simulate/expire-stale', 'POST', [
            'period' => '2027-01',
            'evaluator' => $qa->name,
            'force_simulate' => true,
            'days_ago' => 9,
        ]);
        $expReq->setUserResolver(static fn () => $spv);
        $expRes = $ctrl->simulateExpireStale($expReq);
        $this->assertSame(200, $expRes->getStatusCode());

        $recReq = Request::create('/api/sampling/bucket/recall', 'POST', [
            'period' => '2027-01',
            'mode' => 'wipe_imported_data',
            'evaluator' => $qa->name,
            'channel' => 'all',
            'release_uncompleted_lock' => false,
        ]);
        $recReq->setUserResolver(static fn () => $spv);
        $recRes = $ctrl->recallTickets($recReq);
        $this->assertSame(200, $recRes->getStatusCode());
        $body = json_decode($recRes->getContent(), true);
        $this->assertTrue($body['success']);
        $this->assertDatabaseMissing('ca_assessments', ['id' => $rawOpen->id]);
        $this->assertDatabaseHas('ca_assessments', ['id' => $rawDone->id]);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => 'ENAEJ902', 'status' => 'COMPLETED']);
    }

    public function test_grant_extra_quota_and_deficit_analysis_align_with_2027_distribution_rules(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $outboundCall = Service::create(['code' => 'OUTBOUND_CALL', 'name' => 'Outbound Call', 'status' => true]);

        $spv = User::create(['name' => 'SPV AUDIT', 'username' => 'spv_audit', 'email' => 'spv@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        User::create(['name' => 'HANI DWI SURYO', 'username' => 'hani.suryo', 'email' => 'hani@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        $catInfoDig = Category::create(['service_id' => $digilive->id, 'code' => 'INF', 'name' => 'INFORMASI', 'status' => true]);
        $catKelDig = Category::create(['service_id' => $digilive->id, 'code' => 'KLH', 'name' => 'KELUHAN', 'status' => true]);
        $catInfoInb = Category::create(['service_id' => $inbound->id, 'code' => 'INF_INB', 'name' => 'INFORMASI', 'status' => true]);

        // Active NAKER Under-Team CSOs
        $empObCx = Employee::create(['name' => 'DEISSY NUR', 'sip_id' => 'deissy.nur', 'sub_service' => 'CSO OUTBOUND - CX', 'site_id' => $smg->id, 'status' => true]);
        $empDig = Employee::create(['name' => 'ERIKA SARI', 'sip_id' => 'erika.sari', 'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empObCx->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO OUTBOUND - CX', 'site_id' => $smg->id, 'status' => true]);
        EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE CHAT - MY ICON+', 'site_id' => $smg->id, 'status' => true]);
        NakerVerificationService::syncAllAgentsFromNaker();

        // Extra stale/non-Under-Team agent MUST be ignored by both getDeficitAnalysis and grantExtraQuota
        Agent::create(['name' => 'LEGACY GHOST', 'nik' => 'legacy.ghost', 'channel' => 'Digilive', 'site_id' => $smg->id, 'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true]);

        $agObCx = Agent::where('nik', 'deissy.nur')->firstOrFail();
        $agDig = Agent::where('nik', 'erika.sari')->firstOrFail();

        // 1. Valid H-1 Under-Team CSO OUTBOUND - CX ticket (INFORMASI)
        CaAssessment::create([
            'idca' => 'CA-EX-OB', 'ticket_id' => 'ENAEJ888', 'agent_id' => $agObCx->id, 'agent_name' => $agObCx->name,
            'employee_id' => $empObCx->id, 'site_id' => $smg->id, 'service_id' => $inbound->id, 'category_id' => $catInfoInb->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'Inbound', 'hashtag' => '#ICRM:ENAEJ888', 'source_file' => 'ListTicketingRetail.xls',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true, 'summary' => 'Info billing outbound CX',
            'transaction_at' => '2027-01-01 10:00:00',
        ]);
        // 2. Valid H-1 Under-Team Digilive ticket (KELUHAN)
        CaAssessment::create([
            'idca' => 'CA-EX-DIG', 'ticket_id' => '990101', 'ichat_ticket_id' => '990101', 'agent_id' => $agDig->id, 'agent_name' => $agDig->name,
            'employee_id' => $empDig->id, 'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catKelDig->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:990101 #ICHAT_VIA:I_CHAT', 'source_file' => 'report-conversation-2027-01-01.xlsx',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true, 'summary' => 'Keluhan iChat valid',
            'transaction_at' => '2027-01-01 10:05:00',
        ]);
        // 3. Invalid rows that MUST NOT inflate pool_availability or be granted: Bad Rating + Non-Under-Team + Stale Date
        CaAssessment::create([
            'idca' => 'CA-EX-BR', 'ticket_id' => '990102', 'ichat_ticket_id' => '990102', 'agent_id' => $agDig->id, 'agent_name' => $agDig->name,
            'employee_id' => $empDig->id, 'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfoDig->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:990102 #ICHAT_VIA:I_CHAT', 'is_bad_rating' => true,
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true, 'transaction_at' => '2027-01-01 10:10:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-EX-STALE', 'ticket_id' => '990103', 'ichat_ticket_id' => '990103', 'agent_id' => $agDig->id, 'agent_name' => $agDig->name,
            'employee_id' => $empDig->id, 'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfoDig->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:990103 #ICHAT_VIA:I_CHAT',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true, 'transaction_at' => '2026-12-20 10:10:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-EX-GHOST', 'ticket_id' => '990104', 'ichat_ticket_id' => '990104', 'agent_name' => 'LEGACY GHOST',
            'site_id' => $smg->id, 'service_id' => $digilive->id, 'category_id' => $catInfoDig->id,
            'source' => 'CRM_RAW', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:990104 #ICHAT_VIA:I_CHAT',
            'cso_classification' => 'VERIFIED_NAKER', 'is_naker_verified' => true, 'transaction_at' => '2027-01-01 10:15:00',
        ]);

        $ctrl = app(\App\Http\Controllers\Api\SamplingDistributionController::class);

        // getDeficitAnalysis must see ONLY the 2 eligible H-1 Under-Team tickets (1 INFORMASI + 1 KELUHAN)
        $defReq = Request::create('/api/sampling/extra-quota/deficit-analysis', 'GET', [
            'period' => '2027-01',
            'evaluator' => 'HANI.DWI.SURYO',
            'target_date' => '2027-01-02',
        ]);
        $defReq->setUserResolver(static fn () => $spv);
        $defData = json_decode($ctrl->getDeficitAnalysis($defReq)->getContent(), true);
        $this->assertTrue($defData['success']);
        $this->assertSame('2027-01-02', $defData['effective_target_date']);
        $this->assertSame(1, $defData['pool_availability']['INFORMASI']);
        $this->assertSame(1, $defData['pool_availability']['KELUHAN']);
        $this->assertSame(2, $defData['pool_availability']['TOTAL']);

        // Grant +2 extra quota using dot-formatted evaluator name ('HANI.DWI.SURYO') on target_date '2027-01-02'
        $grantReq = Request::create('/api/sampling/extra-quota/grant', 'POST', [
            'period' => '2027-01',
            'evaluator_name' => 'HANI.DWI.SURYO',
            'extra_count' => 2,
            'target_date' => '2027-01-02',
            'reason' => 'Uji keselarasan 2027',
        ]);
        $grantReq->setUserResolver(static fn () => $spv);
        $grantRes = $ctrl->grantExtraQuota($grantReq);
        $this->assertSame(200, $grantRes->getStatusCode());
        $grantJson = json_decode($grantRes->getContent(), true);
        $this->assertSame('HANI DWI SURYO', $grantJson['evaluator_name']);
        $this->assertSame(2, $grantJson['granted_count']);

        $this->assertDatabaseHas('sampling_assignments', [
            'ticket_id' => 'ENAEJ888',
            'service_id' => $outboundCall->id,
            'channel' => 'Outbound Call',
            'evaluator_name' => 'HANI DWI SURYO',
        ]);
        $this->assertDatabaseHas('sampling_assignments', [
            'ticket_id' => '990101',
            'service_id' => $digilive->id,
            'channel' => 'Digilive',
            'evaluator_name' => 'HANI DWI SURYO',
        ]);

        // All eligible Under-Team tickets exhausted -> second call MUST return 422 cleanly (never HTTP 500 or granted=0 success)
        $grantReq2 = Request::create('/api/sampling/extra-quota/grant', 'POST', [
            'period' => '2027-01',
            'evaluator_name' => 'HANI DWI SURYO',
            'extra_count' => 1,
            'target_date' => '2027-01-02',
        ]);
        $grantReq2->setUserResolver(static fn () => $spv);
        $grantRes2 = $ctrl->grantExtraQuota($grantReq2);
        $this->assertSame(422, $grantRes2->getStatusCode());
    }

    public function test_minimum_monthly_target_floor_is_300_and_scales_above_300_for_more_than_150_csos(): void
    {
        // Case 1: 145 CSO Under-Team (2 * 145 = 290 < 300) -> floored to 300
        $w145 = SamplingTargetEngineService::buildDefaultWeeklyTargetsForCount(145);
        $this->assertSame(300, $w145['total']);
        $this->assertSame(300, $w145['w1'] + $w145['w2'] + $w145['w3'] + $w145['w4']);

        // Case 2: 152 CSO Under-Team (2 * 152 = 304 > 300) -> scales to 304
        $w152 = SamplingTargetEngineService::buildDefaultWeeklyTargetsForCount(152);
        $this->assertSame(304, $w152['total']);
        $this->assertSame(304, $w152['w1'] + $w152['w2'] + $w152['w3'] + $w152['w4']);

        // Case 3: Legacy 370 / 290 period auto-upgrades cleanly via resolveEffectiveTargetPolicy
        $period145 = \App\Models\SamplingPeriod::create([
            'year' => 2027,
            'month' => 2,
            'period_code' => '2027-02',
            'name' => 'Februari 2027',
            'weekly_quota_targets' => ['w1' => 73, 'w2' => 72, 'w3' => 73, 'w4' => 72, 'w5' => 0, 'total' => 290],
            'cso_sampling_policy' => ['target_per_qa' => 370, 'under_team_per_2w' => 145, 'schema_mode' => 'LEGACY', 'is_custom_target' => false],
        ]);

        $res145 = SamplingTargetEngineService::resolveEffectiveTargetPolicy($period145, 145, true);
        $this->assertSame(300, $res145['target_total']);

        $res152 = SamplingTargetEngineService::resolveEffectiveTargetPolicy($period145->fresh(), 152, true);
        $this->assertSame(304, $res152['target_total']);

        // Bucket stats return single_monthly_target >= 300
        $spv = User::create(['name' => 'SPV MIN 300', 'username' => 'spv_300', 'email' => 'spv300@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        $qa = User::create(['name' => 'QA MIN 300', 'username' => 'qa_300', 'email' => 'qa300@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);
        $ctrl = app(\App\Http\Controllers\Api\SamplingDistributionController::class);
        $req = Request::create('/api/sampling/bucket', 'GET', ['period' => '2027-02', 'evaluator' => $qa->name]);
        $req->setUserResolver(static fn () => $spv);
        $json = json_decode($ctrl->bucketTickets($req)->getContent(), true);
        $this->assertGreaterThanOrEqual(300, (int)$json['stats']['target_quota']);
        $this->assertGreaterThanOrEqual(300, (int)$json['stats']['single_monthly_target']);
    }

    public function test_sub_category_reference_matrix_aggregates_7_channels_completed_qsf_and_bucket_without_double_count(): void
    {
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $inb = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $dig = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $emlIn = Service::create(['code' => 'EMAIL_INBOUND', 'name' => 'Email', 'status' => true]);
        $emlOut = Service::create(['code' => 'EMAIL_OUTBOUND', 'name' => 'Email Outbound', 'status' => true]);
        $obCall = Service::create(['code' => 'OUTBOUND_CALL', 'name' => 'Outbound Call', 'status' => true]);
        $bo = Service::create(['code' => 'BACK_OFFICE', 'name' => 'Back Office', 'status' => true]);

        $spv = User::create(['name' => 'SPV REF', 'username' => 'spv_ref', 'email' => 'spvref@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        $qa1 = User::create(['name' => 'AULIA AYU FERNANDA', 'username' => 'aulia.fernanda', 'email' => 'aulia@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);
        $qa2 = User::create(['name' => 'SIGIT HIMAWAN', 'username' => 'sigit.himawan', 'email' => 'sigit@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);
        $tl = User::create(['name' => 'TL BLIND', 'username' => 'tl_blind', 'email' => 'tlblind@digiqa.id', 'role' => 'team_leader', 'status' => 'active']);

        $period = SamplingTargetEngineService::getOrCreatePeriod('2027-01');
        $catKel = Category::create(['service_id' => $dig->id, 'code' => 'KLH', 'name' => 'KELUHAN', 'status' => true]);
        $catInf = Category::create(['service_id' => $inb->id, 'code' => 'INF', 'name' => 'INFORMASI', 'status' => true]);
        $catGgn = Category::create(['service_id' => $bo->id, 'code' => 'GGN', 'name' => 'GANGGUAN', 'status' => true]);
        $subIsolir = \App\Models\SubCategory::create(['category_id' => $catKel->id, 'code' => 'ISO', 'name' => 'ISOLIR', 'status' => true]);
        $subBilling = \App\Models\SubCategory::create(['category_id' => $catInf->id, 'code' => 'BIL', 'name' => 'BILLING', 'status' => true]);
        $subLos = \App\Models\SubCategory::create(['category_id' => $catGgn->id, 'code' => 'LOS', 'name' => 'LINK LOSS', 'status' => true]);

        // 1. COMPLETED Q-Apps assignment (Digilive I-Chat -> DIGILIVE, linked to CaAssessment so MUST NOT double count)
        $caLinked = CaAssessment::create([
            'idca' => 'CA-MAT-1', 'ticket_id' => '901001', 'ichat_ticket_id' => '901001',
            'site_id' => $smg->id, 'service_id' => $dig->id, 'category_id' => $catKel->id, 'sub_category_id' => $subIsolir->id,
            'qa_name' => $qa1->name, 'source' => 'QSF', 'source_layanan' => 'I-Chat', 'hashtag' => '#ICHAT:901001 #ICHAT_VIA:I_CHAT',
            'score_ca' => 95, 'measurement_at' => '2027-01-02 10:00:00',
        ]);
        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id, 'assessment_id' => $caLinked->id, 'ticket_id' => '901001', 'ichat_ticket_id' => '901001',
            'evaluator_name' => $qa1->name, 'service_id' => $dig->id, 'site_id' => $smg->id, 'channel' => 'Digilive',
            'category_name' => 'KELUHAN', 'sub_category_name' => 'ISOLIR', 'notes' => 'Layanan: I-CHAT',
            'status' => 'COMPLETED', 'score_ca' => 95, 'assigned_at' => '2027-01-02 09:00:00', 'completed_at' => '2027-01-02 10:00:00',
        ]);

        // 2. COMPLETED Q-Apps assignment (Digilive Layanan DM -> SOSMED)
        $caDm = CaAssessment::create([
            'idca' => 'CA-MAT-2', 'ticket_id' => '901002', 'ichat_ticket_id' => '901002',
            'site_id' => $smg->id, 'service_id' => $dig->id, 'category_id' => $catKel->id, 'sub_category_id' => $subIsolir->id,
            'qa_name' => $qa1->name, 'source' => 'QSF', 'source_layanan' => 'Layanan DM', 'hashtag' => '#ICHAT:901002 #ICHAT_VIA:LAYANAN_DM',
            'score_ca' => 100, 'measurement_at' => '2027-01-02 10:30:00',
        ]);
        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id, 'assessment_id' => $caDm->id, 'ticket_id' => '901002', 'ichat_ticket_id' => '901002',
            'evaluator_name' => $qa1->name, 'service_id' => $dig->id, 'site_id' => $smg->id, 'channel' => 'Digilive',
            'category_name' => 'KELUHAN', 'sub_category_name' => 'ISOLIR', 'notes' => 'Layanan: LAYANAN DM',
            'status' => 'COMPLETED', 'score_ca' => 100, 'assigned_at' => '2027-01-02 09:10:00', 'completed_at' => '2027-01-02 10:30:00',
        ]);

        // 3. ASSIGNED-only ticket for QA2 (Inbound Inform. Billing) -> ONLY in 'bucket', NOT in 'completed'
        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id, 'ticket_id' => 'ENAEJ777', 'icrm_ticket_id' => 'ENAEJ777',
            'evaluator_name' => $qa2->name, 'service_id' => $inb->id, 'site_id' => $smg->id, 'channel' => 'Inbound',
            'category_name' => 'INFORMASI', 'sub_category_name' => 'BILLING', 'notes' => 'Layanan: INBOUND',
            'status' => 'ASSIGNED', 'assigned_at' => '2027-01-02 09:20:00',
        ]);

        // 4. External QSF Matang outside Q-Apps (BACK OFFICE, EMAIL, OUTBOUND, EMAIL_OB)
        CaAssessment::create([
            'idca' => 'CA-QSF-BO', 'ticket_id' => 'RPHBO01', 'site_id' => $smg->id, 'service_id' => $bo->id,
            'category_id' => $catGgn->id, 'sub_category_id' => $subLos->id, 'qa_name' => $qa2->name,
            'source' => 'QSF', 'source_layanan' => 'Back Office', 'score_ca' => 92, 'measurement_at' => '2027-01-02 11:00:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-QSF-EOB', 'ticket_id' => 'RPHEOB01', 'site_id' => $smg->id, 'service_id' => $emlOut->id,
            'category_id' => $catInf->id, 'sub_category_id' => $subBilling->id, 'qa_name' => $qa2->name,
            'source' => 'QSF', 'source_layanan' => 'Email Outbound', 'score_ca' => 94, 'measurement_at' => '2027-01-02 11:15:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-QSF-EML', 'ticket_id' => 'RPHEML01', 'site_id' => $smg->id, 'service_id' => $emlIn->id,
            'category_id' => $catInf->id, 'sub_category_id' => $subBilling->id, 'qa_name' => $qa1->name,
            'source' => 'QSF', 'source_layanan' => 'Email', 'score_ca' => 96, 'measurement_at' => '2027-01-02 11:20:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-QSF-OB', 'ticket_id' => 'RPHOBC01', 'site_id' => $smg->id, 'service_id' => $obCall->id,
            'category_id' => $catKel->id, 'sub_category_id' => $subIsolir->id, 'qa_name' => $qa1->name,
            'source' => 'QSF', 'source_layanan' => 'Outbound Call', 'score_ca' => 91, 'measurement_at' => '2027-01-02 11:30:00',
        ]);

        $ctrl = app(\App\Http\Controllers\Api\SamplingDistributionController::class);

        // Blind Audit RBAC: Team Leader MUST be blocked (403)
        $tlReq = Request::create('/api/sampling/monitoring/sub-category-report', 'GET', ['period' => '2027-01']);
        $tlReq->setUserResolver(static fn () => $tl);
        $this->assertSame(403, $ctrl->getSubCategoryReport($tlReq)->getStatusCode());

        // Supervisor fetches report
        $spvReq = Request::create('/api/sampling/monitoring/sub-category-report', 'GET', ['period' => '2027-01']);
        $spvReq->setUserResolver(static fn () => $spv);
        $res = $ctrl->getSubCategoryReport($spvReq);
        $this->assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getContent(), true);

        $this->assertTrue($data['success']);
        $ref = $data['reference_matrix'];
        $this->assertSame('KATEGORI TIKET SAMPLING QUALITY ASSURANCE', $ref['title']);
        $this->assertSame(['DIGILIVE', 'EMAIL', 'BACK_OFFICE', 'INBOUND', 'SOSMED', 'OUTBOUND', 'EMAIL_OB'], array_column($ref['channels'], 'key'));

        // Completed scope (all QA): 6 unique completed/QSF items (NO double count on 901001/901002!)
        $compAll = $ref['completed']['all'];
        $this->assertSame(6, $compAll['total_sampling']);
        $this->assertSame(1, $compAll['rows']['KELUHAN_ISOLIR']['DIGILIVE']);
        $this->assertSame(1, $compAll['rows']['KELUHAN_ISOLIR']['SOSMED']);
        $this->assertSame(1, $compAll['rows']['KELUHAN_ISOLIR']['OUTBOUND']);
        $this->assertSame(3, $compAll['rows']['KELUHAN_ISOLIR']['JUMLAH']);
        $this->assertSame(1, $compAll['rows']['INFORMASI_BILLING']['EMAIL']);
        $this->assertSame(1, $compAll['rows']['INFORMASI_BILLING']['EMAIL_OB']);
        $this->assertSame(0, $compAll['rows']['INFORMASI_BILLING']['INBOUND']);
        $this->assertSame(1, $compAll['rows']['GANGGUAN_LINK_LOSS']['BACK_OFFICE']);

        // Bucket scope (all QA): includes ENAEJ777 ASSIGNED Inbound => total 7
        $buckAll = $ref['bucket']['all'];
        $this->assertSame(7, $buckAll['total_sampling']);
        $this->assertSame(1, $buckAll['rows']['INFORMASI_BILLING']['INBOUND']);
        $this->assertSame(3, $buckAll['rows']['INFORMASI_BILLING']['JUMLAH']);

        // Per-QA filter check: AULIA has 4 completed (I-Chat, DM, Email, Outbound); SIGIT has 2 completed (BO, Email OB) & 3 in bucket
        $this->assertSame(4, $ref['completed']['by_qa']['AULIA AYU FERNANDA']['total_sampling']);
        $this->assertSame(2, $ref['completed']['by_qa']['SIGIT HIMAWAN']['total_sampling']);
        $this->assertSame(3, $ref['bucket']['by_qa']['SIGIT HIMAWAN']['total_sampling']);
    }
}
