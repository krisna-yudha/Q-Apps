<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AgentRecapController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\RealMonitoringController;
use App\Http\Controllers\Api\SamplingDistributionController;
use App\Http\Controllers\Api\SamplingTargetController;
use App\Http\Controllers\Api\UserController;
use App\Models\Agent;
use App\Models\CaAssessment;
use App\Models\Category;
use App\Models\RealMonitoring;
use App\Models\SamplingAssignment;
use App\Models\Service;
use App\Models\Site;
use App\Models\User;
use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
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
            $pdo->sqliteCreateFunction('LEFT', static fn ($str, $len) => mb_substr((string) ($str ?? ''), 0, max(0, (int) $len)));
            $pdo->sqliteCreateFunction('DATE_FORMAT', static fn ($str, $fmt) => $fmt === '%Y-%m' ? mb_substr((string) ($str ?? ''), 0, 7) : (string) $str);
        }

        $this->buildSecuritySchema();
    }

    private function buildSecuritySchema(): void
    {
        Schema::create('sites', fn (Blueprint $t) => [$t->id(), $t->string('code')->unique(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('services', fn (Blueprint $t) => [$t->id(), $t->string('code')->unique(), $t->string('name'), $t->string('source_ca_label')->nullable(), $t->string('source_layanan_label')->nullable(), $t->text('description')->nullable(), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('team_leaders', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->timestamps()]);
        Schema::create('trainers', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->timestamps()]);
        Schema::create('employees', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('sip_id')->nullable(), $t->string('gender')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
        Schema::create('employee_assignments', fn (Blueprint $t) => [$t->id(), $t->foreignId('employee_id')->nullable(), $t->foreignId('service_id')->nullable(), $t->string('sub_service')->nullable(), $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('period_month')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('users', fn (Blueprint $t) => [
            $t->id(), $t->string('name'), $t->string('username')->nullable(), $t->string('email')->nullable(),
            $t->string('password')->nullable(), $t->string('role')->default('supervisor'),
            $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(),
            $t->string('status')->default('active'),
            $t->boolean('is_online')->default(false),
            $t->timestamp('last_seen_at')->nullable(),
            $t->timestamp('last_login_at')->nullable(),
            $t->timestamp('last_activity_at')->nullable(),
            $t->string('current_login_ip')->nullable(),
            $t->string('current_login_device')->nullable(),
            $t->timestamps(),
        ]);
        Schema::create('personal_access_tokens', fn (Blueprint $t) => [
            $t->id(), $t->morphs('tokenable'), $t->string('name'), $t->string('token', 64)->unique(),
            $t->text('abilities')->nullable(), $t->timestamp('last_used_at')->nullable(), $t->timestamp('expires_at')->nullable(), $t->timestamps(),
        ]);
        Schema::create('agents', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('nik')->nullable(), $t->string('channel')->nullable(), $t->string('period_month')->nullable(), $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(), $t->foreignId('site_id')->nullable(), $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false), $t->decimal('ca_score', 5, 2)->default(90), $t->decimal('fcr_score', 5, 2)->default(100), $t->integer('evaluation_count')->default(0), $t->string('status')->nullable(), $t->timestamps()]);
        Schema::create('categories', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id')->nullable(), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('sub_categories', fn (Blueprint $t) => [$t->id(), $t->foreignId('category_id'), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('platforms', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id')->nullable(), $t->string('code')->nullable(), $t->string('name'), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('ca_parameters', fn (Blueprint $t) => [$t->id(), $t->foreignId('service_id')->nullable(), $t->string('code')->nullable(), $t->string('name'), $t->decimal('weight', 8, 2)->default(1), $t->integer('sequence')->default(1), $t->boolean('status')->default(true), $t->timestamps()]);
        Schema::create('ca_assessments', fn (Blueprint $t) => [
            $t->id(), $t->string('idca')->nullable(), $t->string('ticket_id')->nullable(), $t->string('icrm_ticket_id')->nullable(),
            $t->string('ichat_ticket_id')->nullable(), $t->string('omni_ticket_id')->nullable(), $t->foreignId('agent_id')->nullable(),
            $t->string('agent_name')->nullable(), $t->foreignId('employee_id')->nullable(), $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false),
            $t->foreignId('service_id')->nullable(), $t->foreignId('site_id')->nullable(),
            $t->foreignId('team_leader_id')->nullable(), $t->foreignId('trainer_id')->nullable(), $t->foreignId('category_id')->nullable(),
            $t->foreignId('sub_category_id')->nullable(), $t->foreignId('platform_id')->nullable(), $t->foreignId('qa_id')->nullable(),
            $t->foreignId('qa_user_id')->nullable(), $t->string('qa_name')->nullable(), $t->string('customer_name')->nullable(), $t->string('customer_type')->nullable(),
            $t->string('customer_idpel')->nullable(), $t->string('customer_phone')->nullable(), $t->string('source')->default('QSF'),
            $t->string('source_file')->nullable(), $t->string('source_ca')->nullable(), $t->string('source_layanan')->nullable(), $t->string('hashtag')->nullable(),
            $t->boolean('ever_changed')->default(false), $t->decimal('score_ca', 8, 2)->nullable(), $t->string('fcr')->nullable(), $t->text('fcr_note')->nullable(),
            $t->text('summary')->nullable(), $t->text('recommendation')->nullable(), $t->text('recommendation_note')->nullable(),
            $t->integer('transaction_duration_seconds')->nullable(), $t->integer('sampling_duration_seconds')->nullable(),
            $t->boolean('is_bad_rating')->default(false), $t->integer('csat_rating')->nullable(), $t->text('bad_rating_reason')->nullable(),
            $t->timestamp('transaction_at')->nullable(), $t->timestamp('measurement_at')->nullable(), $t->timestamps(),
        ]);
        Schema::create('ca_assessment_scores', fn (Blueprint $t) => [$t->id(), $t->foreignId('assessment_id'), $t->foreignId('parameter_id'), $t->integer('score')->nullable(), $t->text('note')->nullable(), $t->timestamps()]);
        Schema::create('evaluator_samplings', fn (Blueprint $t) => [$t->id(), $t->string('evaluator_name'), $t->string('type')->default('QA'), $t->integer('quota')->default(10), $t->integer('actual')->default(0), $t->string('period_month')->default('2027-01'), $t->timestamps()]);
        Schema::create('sampling_periods', fn (Blueprint $t) => [
            $t->id(), $t->integer('year')->default(2027), $t->integer('month')->default(1), $t->string('period_code')->unique(), $t->string('name')->nullable(),
            $t->decimal('target_ca', 5, 2)->default(85), $t->decimal('target_fcr', 5, 2)->default(100), $t->string('status')->default('OPEN'),
            $t->text('daily_category_composition')->nullable(), $t->text('daily_service_composition')->nullable(), $t->text('selected_sub_categories')->nullable(),
            $t->text('required_sub_category_targets')->nullable(), $t->text('qa_custom_category_rules')->nullable(), $t->text('weekly_quota_targets')->nullable(),
            $t->text('cso_sampling_policy')->nullable(), $t->text('cso_clusters')->nullable(), $t->timestamps(),
        ]);
        Schema::create('sampling_targets', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_period_id'), $t->string('evaluator_name'), $t->foreignId('evaluator_id')->nullable(),
            $t->string('type')->default('QA'), $t->integer('target_total')->default(312), $t->integer('mandatory_per_cso')->default(1),
            $t->integer('cso_count')->default(0), $t->integer('mandatory_total')->default(0), $t->integer('additional_target')->default(0),
            $t->text('weekly_quota_targets')->nullable(), $t->integer('actual_completed')->default(0), $t->decimal('achievement_pct', 5, 2)->default(0),
            $t->decimal('avg_score', 5, 2)->default(0), $t->string('status')->default('BELUM'), $t->timestamps(),
        ]);
        Schema::create('sampling_target_cso', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_target_id'), $t->foreignId('agent_id'), $t->boolean('is_under_team')->default(true),
            $t->string('service_group', 50)->nullable(), $t->unsignedInteger('target_sampling')->default(2), $t->unsignedInteger('actual_sampling')->default(0),
            $t->unsignedInteger('target_1_quota')->default(1), $t->unsignedInteger('target_1_slot')->default(0), $t->unsignedInteger('target_1_actual')->default(0), $t->boolean('target_1_locked')->default(false),
            $t->unsignedInteger('target_2_quota')->default(1), $t->unsignedInteger('target_2_slot')->default(0), $t->unsignedInteger('target_2_actual')->default(0), $t->boolean('target_2_locked')->default(false),
            $t->string('s1_locked_service', 50)->nullable(), $t->string('s1_service_locked_by', 100)->nullable(), $t->timestamp('s1_service_locked_at')->nullable(),
            $t->string('s2_locked_service', 50)->nullable(), $t->string('s2_service_locked_by', 100)->nullable(), $t->timestamp('s2_service_locked_at')->nullable(),
            $t->timestamps(),
        ]);
        Schema::create('sampling_assignments', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_period_id'), $t->string('ticket_id')->nullable(), $t->string('icrm_ticket_id')->nullable(),
            $t->string('ichat_ticket_id')->nullable(), $t->string('omni_ticket_id')->nullable(), $t->foreignId('assessment_id')->nullable(),
            $t->foreignId('agent_id')->nullable(), $t->foreignId('qa_user_id')->nullable(), $t->foreignId('service_id')->nullable(), $t->foreignId('site_id')->nullable(),
            $t->string('channel')->nullable(), $t->string('category_name')->nullable(), $t->string('sub_category_name')->nullable(),
            $t->string('customer_name')->nullable(), $t->string('customer_type')->nullable(), $t->string('customer_idpel')->nullable(), $t->string('customer_phone')->nullable(),
            $t->string('cso_classification')->nullable(), $t->boolean('is_naker_verified')->default(false),
            $t->string('evaluator_name')->nullable(), $t->string('assignment_type')->nullable(), $t->string('status')->default('ASSIGNED'),
            $t->text('notes')->nullable(), $t->text('skip_reason')->nullable(), $t->string('reassigned_from')->nullable(),
            $t->boolean('is_extra_quota')->default(false), $t->boolean('is_bad_rating')->default(false), $t->integer('csat_rating')->nullable(),
            $t->text('bad_rating_reason')->nullable(), $t->timestamp('assigned_at')->nullable(), $t->timestamp('valid_until')->nullable(), $t->timestamps(),
        ]);
        Schema::create('sampling_qa_attendances', fn (Blueprint $t) => [
            $t->id(), $t->foreignId('sampling_period_id'), $t->string('evaluator_name'), $t->foreignId('evaluator_id')->nullable(),
            $t->date('work_date'), $t->string('status')->default('STANDBY'), $t->boolean('is_ready')->default(false),
            $t->string('shift')->nullable(), $t->string('notes')->nullable(), $t->timestamp('login_at')->nullable(),
            $t->timestamp('ready_at')->nullable(), $t->timestamp('end_shift_at')->nullable(),
            $t->integer('tickets_distributed_count')->default(0), $t->integer('tickets_completed_count')->default(0), $t->timestamps(),
        ]);
        Schema::create('monthly_trends', fn (Blueprint $t) => [$t->id(), $t->integer('year'), $t->integer('month_num'), $t->decimal('ca_score', 5, 2)->nullable(), $t->decimal('fcr_score', 5, 2)->nullable(), $t->integer('total_calls')->default(0), $t->timestamps()]);
        Schema::create('external_spreadsheet_sources', fn (Blueprint $t) => [$t->id(), $t->string('tab_key', 50)->unique(), $t->string('title', 120), $t->string('workbook_title', 180)->nullable(), $t->text('spreadsheet_url')->nullable(), $t->string('spreadsheet_id', 160)->nullable(), $t->string('gid', 40)->nullable(), $t->string('sheet_name', 120)->nullable(), $t->unsignedSmallInteger('header_row')->default(0), $t->string('auth_mode', 40)->default('public_link'), $t->text('api_key_encrypted')->nullable(), $t->longText('service_account_json_encrypted')->nullable(), $t->unsignedSmallInteger('auto_sync_minutes')->default(5), $t->unsignedSmallInteger('aht_threshold_minutes')->default(10), $t->boolean('is_active')->default(true), $t->timestamp('last_synced_at')->nullable(), $t->string('last_sync_status', 30)->nullable(), $t->text('last_error')->nullable(), $t->unsignedInteger('row_count')->default(0), $t->json('cached_headers')->nullable(), $t->longText('cached_rows')->nullable(), $t->json('cached_summary')->nullable(), $t->unsignedBigInteger('updated_by')->nullable(), $t->string('updated_by_name', 150)->nullable(), $t->timestamps()]);
        Schema::create('external_spreadsheet_sheets', fn (Blueprint $t) => [$t->id(), $t->foreignId('source_id'), $t->unsignedSmallInteger('sheet_index')->default(0), $t->string('gid', 40)->nullable(), $t->string('shortcut_url', 500)->nullable(), $t->string('sheet_name', 150), $t->string('sheet_slug', 160), $t->string('sheet_category', 40)->default('GENERAL'), $t->boolean('is_visible')->default(true), $t->boolean('is_qa_restricted')->default(false), $t->unsignedSmallInteger('header_row')->default(0), $t->unsignedInteger('row_count')->default(0), $t->unsignedSmallInteger('col_count')->default(0), $t->json('cached_headers')->nullable(), $t->longText('cached_rows')->nullable(), $t->longText('processed_payload')->nullable(), $t->timestamp('last_synced_at')->nullable(), $t->timestamps()]);
        Schema::create('real_monitorings', fn (Blueprint $t) => [$t->id(), $t->date('monitoring_date')->nullable(), $t->time('monitoring_time')->nullable(), $t->string('no_icrm')->nullable(), $t->string('no_transaksi')->nullable(), $t->string('no_omni')->nullable(), $t->string('no_ichat')->nullable(), $t->string('nama_agent')->nullable(), $t->string('layanan')->nullable(), $t->foreignId('qa_user_id')->nullable(), $t->string('qa_name')->nullable(), $t->boolean('is_eliminated')->default(false), $t->text('notes')->nullable(), $t->timestamps()]);
    }

    public function test_login_rejects_hardcoded_password_backdoor_when_user_has_custom_password(): void
    {
        User::create([
            'name' => 'Custom Password User',
            'username' => 'custom_spv',
            'email' => 'custom@digiqa.id',
            'password' => Hash::make('MySecretStrong#2027'),
            'role' => 'supervisor',
            'status' => 'active',
        ]);

        // Pentest: literal 'password' backdoor MUST be rejected when custom password is set
        $this->postJson('/api/login', [
            'username' => 'custom_spv',
            'password' => 'password',
        ])->assertStatus(422);

        // Valid custom password succeeds
        $this->postJson('/api/login', [
            'username' => 'custom_spv',
            'password' => 'MySecretStrong#2027',
        ])->assertStatus(200)->assertJsonPath('success', true);
    }

    public function test_protected_routes_return_401_when_unauthenticated(): void
    {
        $this->getJson('/api/me')->assertStatus(401);
        $this->getJson('/api/sampling/targets/digilive-locks')->assertStatus(401);
        $this->postJson('/api/sampling/targets/digilive-locks', [])->assertStatus(401);
        $this->getJson('/api/real-monitoring')->assertStatus(401);
        $this->getJson('/api/users')->assertStatus(401);
        $this->getJson('/api/backup-settings')->assertStatus(401);
        $this->getJson('/api/over-aht-anev/settings')->assertStatus(401);
        $this->getJson('/api/over-aht-anev/data')->assertStatus(401);
    }

    public function test_rbac_blocks_tl_trainer_agent_from_spv_and_qa_endpoints_and_enforces_blind_audit(): void
    {
        Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $svc = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $tlModel = \App\Models\TeamLeader::create(['name' => 'TL ONE']);
        $agent = Agent::create(['name' => 'CSO BINAAN', 'nik' => 'cso.binaan', 'team_leader_id' => $tlModel->id, 'channel' => 'Inbound']);

        $qaSecretName = 'RAHMA SECRET EVALUATOR';
        $qaUser = User::create(['name' => $qaSecretName, 'username' => 'qa_rahma', 'email' => 'rahma@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);
        $tlUser = User::create(['name' => 'TL ONE', 'username' => 'tl_one', 'email' => 'tl@digiqa.id', 'role' => 'team_leader', 'team_leader_id' => $tlModel->id, 'status' => 'active']);

        $period = SamplingTargetEngineService::getOrCreatePeriod('2027-01');
        SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => 'E9988776',
            'agent_id' => $agent->id,
            'qa_user_id' => $qaUser->id,
            'service_id' => $svc->id,
            'channel' => 'Inbound',
            'evaluator_name' => $qaSecretName,
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);

        $qsfCa = CaAssessment::create([
            'idca' => 'CA-QSF-1',
            'ticket_id' => 'E7766554',
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'team_leader_id' => $tlModel->id,
            'service_id' => $svc->id,
            'qa_id' => $qaUser->id,
            'qa_user_id' => $qaUser->id,
            'qa_name' => $qaSecretName,
            'source' => 'QSF',
            'score_ca' => 92,
            'fcr' => 'YA',
            'transaction_at' => '2027-01-01 10:00:00',
            'measurement_at' => '2027-01-01 10:00:00',
        ]);

        // 1. TL cannot access SPV Digilive Lock mutations, UserController, RealMonitoring, or spoof role in Global Dashboard
        $this->actingAs($tlUser, 'sanctum')
            ->postJson('/api/sampling/targets/digilive-locks', ['period' => '2027-01', 'agent_id' => $agent->id, 's1_locked_service' => 'I-Chat'])
            ->assertStatus(403);
        $this->actingAs($tlUser, 'sanctum')->getJson('/api/users')->assertStatus(403);
        $this->actingAs($tlUser, 'sanctum')->getJson('/api/real-monitoring')->assertStatus(403);
        $this->actingAs($tlUser, 'sanctum')->getJson('/api/evaluators/sampling')->assertStatus(403);

        // 2. Blind Audit: TL querying Dashboard or Agent Recap even with spoofed user_role=supervisor MUST NOT receive QA evaluator identities
        $dashResp = $this->actingAs($tlUser, 'sanctum')
            ->getJson('/api/dashboard/global?period=2027-01&user_role=supervisor&user_name=FakeSpv')
            ->assertStatus(200);
        $this->assertStringNotContainsString($qaSecretName, $dashResp->getContent());

        $recapResp = $this->actingAs($tlUser, 'sanctum')
            ->getJson("/api/assessments/{$qsfCa->id}/scores?user_role=supervisor")
            ->assertStatus(200);
        $this->assertStringNotContainsString($qaSecretName, $recapResp->getContent());
        $this->assertStringContainsString('QA Evaluator (Terproteksi)', $recapResp->getContent());

        // 3. Blind Audit: TL calling bucketTickets receives masked QA Evaluator label, NEVER secret QA name
        $distCtrl = app(SamplingDistributionController::class);
        $tlBucketReq = Request::create('/api/sampling/bucket/tickets', 'GET', ['period' => '2027-01']);
        $tlBucketReq->setUserResolver(static fn () => $tlUser);
        $tlBucketJson = $distCtrl->bucketTickets($tlBucketReq)->getContent();
        $this->assertStringNotContainsString($qaSecretName, $tlBucketJson);
        $this->assertStringContainsString('QA Evaluator (Terproteksi)', $tlBucketJson);
    }

    public function test_qa_cannot_idor_mutate_another_qa_sampling_or_real_monitoring_record(): void
    {
        Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $svc = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $agent = Agent::create(['name' => 'CSO TARGET', 'nik' => 'cso.target', 'channel' => 'Inbound']);

        $qaA = User::create(['name' => 'QA ALPHA', 'username' => 'qa_alpha', 'email' => 'alpha@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);
        $qaB = User::create(['name' => 'QA BETA', 'username' => 'qa_beta', 'email' => 'beta@digiqa.id', 'role' => 'quality_assurance', 'status' => 'active']);

        $period = SamplingTargetEngineService::getOrCreatePeriod('2027-01');
        $assignB = SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => 'E5544332',
            'agent_id' => $agent->id,
            'qa_user_id' => $qaB->id,
            'service_id' => $svc->id,
            'channel' => 'Inbound',
            'evaluator_name' => 'QA BETA',
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);

        $rmB = RealMonitoring::create([
            'monitoring_date' => '2027-01-01',
            'monitoring_time' => '09:00:00',
            'no_icrm' => 'E1234567',
            'nama_agent' => 'CSO TARGET',
            'layanan' => 'Inbound',
            'qa_user_id' => $qaB->id,
            'qa_name' => 'QA BETA',
        ]);

        // QA A trying to start QA B's assignment OR access/edit QA B's Real Monitoring (even with X-User-Id header spoof) -> 403
        $this->actingAs($qaA, 'sanctum')
            ->postJson("/api/sampling/assignments/{$assignB->id}/start")
            ->assertStatus(403);

        $this->actingAs($qaA, 'sanctum')
            ->withHeaders(['X-User-Id' => (string)$qaB->id])
            ->getJson("/api/real-monitoring/{$rmB->id}")
            ->assertStatus(403);

        $this->actingAs($qaA, 'sanctum')
            ->withHeaders(['X-User-Id' => (string)$qaB->id])
            ->putJson("/api/real-monitoring/{$rmB->id}", ['layanan' => 'Email'])
            ->assertStatus(403);

        // QA B can access their own record
        $this->actingAs($qaB, 'sanctum')
            ->getJson("/api/real-monitoring/{$rmB->id}")
            ->assertStatus(200);
    }

    public function test_over_aht_anev_routes_exist_and_enforce_supervisor_only_settings_access(): void
    {
        $spv = User::create(['name' => 'SPV AHT', 'username' => 'spv_aht', 'email' => 'spv_aht@digiqa.id', 'role' => 'supervisor', 'status' => 'active']);
        $tl = User::create(['name' => 'TL AHT', 'username' => 'tl_aht', 'email' => 'tl_aht@digiqa.id', 'role' => 'team_leader', 'status' => 'active']);

        // TL gets 200 on read-only data (can_manage_settings = false) and 403 on settings config
        $this->actingAs($tl, 'sanctum')
            ->getJson('/api/over-aht-anev/data')
            ->assertStatus(200)
            ->assertJsonPath('data.can_manage_settings', false);

        $this->actingAs($tl, 'sanctum')
            ->getJson('/api/over-aht-anev/settings')
            ->assertStatus(403);

        // Supervisor gets 200 on GET /over-aht-anev/settings (previously 405) & /over-aht-anev/data
        $this->actingAs($spv, 'sanctum')
            ->getJson('/api/over-aht-anev/settings')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->actingAs($spv, 'sanctum')
            ->getJson('/api/over-aht-anev/data')
            ->assertStatus(200)
            ->assertJsonPath('data.can_manage_settings', true);
    }
}