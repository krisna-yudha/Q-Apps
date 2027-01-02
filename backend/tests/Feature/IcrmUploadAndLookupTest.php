<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SamplingDistributionController;
use App\Models\CaAssessment;
use App\Models\SamplingAssignment;
use App\Models\Service;
use App\Models\Site;
use App\Services\QsfImportService;
use App\Services\Sampling\SamplingTargetEngineService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IcrmUploadAndLookupTest extends TestCase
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
                if (count($args) < 2) {
                    return 0;
                }
                $needle = (string) ($args[0] ?? '');
                for ($i = 1; $i < count($args); $i++) {
                    if ($needle === (string) ($args[$i] ?? '')) {
                        return $i;
                    }
                }
                return 0;
            });
        }

        $this->buildTestingSchema();
    }

    private function asSupervisorRequest(array $params = [], string $method = 'GET'): Request
    {
        $spv = \App\Models\User::firstOrCreate(
            ['username' => 'spv_phpunit'],
            ['name' => 'Supervisor PHPUnit', 'email' => 'spv_phpunit@digiqa.id', 'role' => 'supervisor', 'status' => 'active']
        );
        $req = Request::create('/api/test', $method, $params);
        $req->setUserResolver(static fn () => $spv);
        return $req;
    }

    private function buildTestingSchema(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('source_ca_label')->nullable();
            $table->string('source_layanan_label')->nullable();
            $table->text('description')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('role')->default('supervisor');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('team_leaders', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('trainers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('sip_id')->nullable();
            $table->string('gender')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable();
            $table->foreignId('service_id')->nullable();
            $table->string('sub_service')->nullable();
            $table->foreignId('team_leader_id')->nullable();
            $table->foreignId('trainer_id')->nullable();
            $table->foreignId('site_id')->nullable();
            $table->string('period_month')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('nik')->nullable();
            $table->string('channel')->nullable();
            $table->string('period_month')->nullable();
            $table->foreignId('team_leader_id')->nullable();
            $table->foreignId('trainer_id')->nullable();
            $table->foreignId('site_id')->nullable();
            $table->string('cso_classification')->nullable();
            $table->boolean('is_naker_verified')->default(false);
            $table->decimal('ca_score', 5, 2)->default(90);
            $table->decimal('fcr_score', 5, 2)->default(100);
            $table->integer('evaluation_count')->default(0);
            $table->string('status')->nullable();
            $table->string('source_role')->nullable();
            $table->string('imported_by')->nullable();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('sub_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('platforms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('ca_parameters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('weight', 10, 4)->default(1);
            $table->integer('sequence')->default(1);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('sip_imports', function (Blueprint $table) {
            $table->id();
            $table->string('file_name')->nullable();
            $table->string('import_type')->nullable();
            $table->foreignId('service_id')->nullable();
            $table->foreignId('imported_by')->nullable();
            $table->integer('total_rows')->default(0);
            $table->integer('success_rows')->default(0);
            $table->integer('failed_rows')->default(0);
            $table->string('status')->default('processing');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sip_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id');
            $table->integer('row_number')->nullable();
            $table->text('raw_data')->nullable();
            $table->string('status')->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::create('ca_assessments', function (Blueprint $table) {
            $table->id();
            $table->string('idca')->nullable();
            $table->string('ticket_id')->nullable();
            $table->string('icrm_ticket_id')->nullable();
            $table->string('ichat_ticket_id')->nullable();
            $table->string('omni_ticket_id')->nullable();
            $table->foreignId('sip_import_id')->nullable();
            $table->foreignId('agent_id')->nullable();
            $table->string('agent_name')->nullable();
            $table->string('raw_agent_name')->nullable();
            $table->string('employee_id')->nullable();
            $table->string('cso_classification')->nullable();
            $table->boolean('is_naker_verified')->default(false);
            $table->foreignId('service_id')->nullable();
            $table->foreignId('site_id')->nullable();
            $table->foreignId('team_leader_id')->nullable();
            $table->foreignId('trainer_id')->nullable();
            $table->foreignId('category_id')->nullable();
            $table->foreignId('sub_category_id')->nullable();
            $table->foreignId('platform_id')->nullable();
            $table->foreignId('qa_id')->nullable();
            $table->foreignId('qa_user_id')->nullable();
            $table->string('qa_name')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_type')->nullable();
            $table->string('customer_idpel')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('source')->default('QSF');
            $table->string('source_system')->nullable();
            $table->string('source_file')->nullable();
            $table->string('source_ca')->nullable();
            $table->string('source_layanan')->nullable();
            $table->string('hashtag')->nullable();
            $table->boolean('ever_changed')->default(false);
            $table->decimal('score_ca', 8, 2)->nullable();
            $table->string('fcr')->nullable();
            $table->text('fcr_note')->nullable();
            $table->text('summary')->nullable();
            $table->text('recommendation')->nullable();
            $table->text('recommendation_note')->nullable();
            $table->integer('transaction_duration_seconds')->nullable();
            $table->integer('sampling_duration_seconds')->nullable();
            $table->timestamp('transaction_at')->nullable();
            $table->timestamp('measurement_at')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->boolean('is_bad_rating')->default(false);
            $table->integer('csat_rating')->nullable();
            $table->text('bad_rating_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('ca_assessment_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id');
            $table->foreignId('parameter_id');
            $table->integer('score')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['assessment_id', 'parameter_id']);
        });

        Schema::create('sampling_periods', function (Blueprint $table) {
            $table->id();
            $table->integer('year')->default(2026);
            $table->integer('month')->default(12);
            $table->string('period_code')->unique();
            $table->string('name')->nullable();
            $table->decimal('target_ca', 5, 2)->default(90);
            $table->decimal('target_fcr', 5, 2)->default(100);
            $table->string('status')->default('OPEN');
            $table->text('daily_category_composition')->nullable();
            $table->text('daily_service_composition')->nullable();
            $table->text('selected_sub_categories')->nullable();
            $table->text('required_sub_category_targets')->nullable();
            $table->text('qa_custom_category_rules')->nullable();
            $table->text('weekly_quota_targets')->nullable();
            $table->text('cso_sampling_policy')->nullable();
            $table->text('cso_clusters')->nullable();
            $table->timestamps();
        });

        Schema::create('sampling_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sampling_period_id');
            $table->string('evaluator_name');
            $table->foreignId('evaluator_id')->nullable();
            $table->string('type')->default('QA');
            $table->integer('target_total')->default(197);
            $table->integer('mandatory_per_cso')->default(1);
            $table->integer('cso_count')->default(0);
            $table->integer('mandatory_total')->default(0);
            $table->integer('additional_target')->default(0);
            $table->text('weekly_quota_targets')->nullable();
            $table->integer('actual_completed')->default(0);
            $table->decimal('achievement_pct', 5, 2)->default(0);
            $table->decimal('avg_score', 5, 2)->default(0);
            $table->string('status')->default('BELUM');
            $table->timestamps();
        });

        Schema::create('sampling_target_cso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sampling_target_id');
            $table->foreignId('agent_id');
            $table->boolean('is_under_team')->default(true);
            $table->string('service_group', 50)->nullable();
            $table->unsignedInteger('target_sampling')->default(2);
            $table->unsignedInteger('actual_sampling')->default(0);
            $table->unsignedInteger('target_1_quota')->default(1);
            $table->unsignedInteger('target_1_slot')->default(0);
            $table->unsignedInteger('target_1_actual')->default(0);
            $table->boolean('target_1_locked')->default(false);
            $table->timestamp('target_1_locked_at')->nullable();
            $table->unsignedInteger('target_2_quota')->default(1);
            $table->unsignedInteger('target_2_slot')->default(0);
            $table->unsignedInteger('target_2_actual')->default(0);
            $table->boolean('target_2_locked')->default(false);
            $table->timestamp('target_2_locked_at')->nullable();
            $table->string('s1_locked_service', 50)->nullable();
            $table->string('s1_service_locked_by', 100)->nullable();
            $table->timestamp('s1_service_locked_at')->nullable();
            $table->string('s2_locked_service', 50)->nullable();
            $table->string('s2_service_locked_by', 100)->nullable();
            $table->timestamp('s2_service_locked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('real_monitorings', function (Blueprint $table) {
            $table->id();
            $table->date('monitoring_date')->nullable();
            $table->time('monitoring_time')->nullable();
            $table->string('no_icrm')->nullable();
            $table->string('no_transaksi')->nullable();
            $table->string('no_omni')->nullable();
            $table->string('no_ichat')->nullable();
            $table->string('nama_agent')->nullable();
            $table->string('layanan')->nullable();
            $table->foreignId('qa_user_id')->nullable();
            $table->string('qa_name')->nullable();
            $table->boolean('is_eliminated')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('evaluator_samplings', function (Blueprint $table) {
            $table->id();
            $table->string('evaluator_name');
            $table->string('type')->default('QA');
            $table->integer('quota')->default(197);
            $table->integer('actual')->default(0);
            $table->decimal('avg_score', 5, 2)->default(90.00);
            $table->string('status')->default('Aktif');
            $table->string('period_month')->default('2026-12');
            $table->timestamps();
        });

        Schema::create('sampling_qa_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sampling_period_id');
            $table->string('evaluator_name');
            $table->foreignId('evaluator_id')->nullable();
            $table->date('work_date');
            $table->string('status')->default('STANDBY');
            $table->boolean('is_ready')->default(false);
            $table->string('shift')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('login_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('end_shift_at')->nullable();
            $table->integer('tickets_distributed_count')->default(0);
            $table->integer('tickets_completed_count')->default(0);
            $table->timestamps();
        });

        Schema::create('sampling_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sampling_period_id');
            $table->string('ticket_id')->nullable();
            $table->string('icrm_ticket_id')->nullable();
            $table->string('ichat_ticket_id')->nullable();
            $table->string('omni_ticket_id')->nullable();
            $table->foreignId('assessment_id')->nullable();
            $table->foreignId('agent_id')->nullable();
            $table->foreignId('qa_user_id')->nullable();
            $table->foreignId('service_id')->nullable();
            $table->foreignId('site_id')->nullable();
            $table->string('channel')->nullable();
            $table->string('category_name')->nullable();
            $table->string('sub_category_name')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_type')->nullable();
            $table->string('customer_idpel')->nullable();
            $table->string('customer_phone')->nullable();
            $table->string('cso_classification')->nullable();
            $table->boolean('is_naker_verified')->default(false);
            $table->string('evaluator_name')->nullable();
            $table->string('assignment_type')->nullable();
            $table->string('status')->default('ASSIGNED');
            $table->decimal('score_ca', 5, 2)->nullable();
            $table->string('fcr')->nullable();
            $table->text('notes')->nullable();
            $table->text('skip_reason')->nullable();
            $table->string('reassigned_from')->nullable();
            $table->boolean('is_extra_quota')->default(false);
            $table->boolean('is_bad_rating')->default(false);
            $table->integer('csat_rating')->nullable();
            $table->text('bad_rating_reason')->nullable();
            $table->foreignId('quota_request_id')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('hold_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('title');
            $table->text('message')->nullable();
            $table->string('type')->nullable();
            $table->string('action_url')->nullable();
            $table->string('target_role')->nullable();
            $table->foreignId('target_user_id')->nullable();
            $table->text('data')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamps();
        });

        Schema::create('bad_rating_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_id', 100)->index();
            $table->string('no_transaksi', 100)->nullable()->index();
            $table->string('source_channel', 50)->index();
            $table->string('customer_name', 150)->nullable();
            $table->string('customer_phone', 50)->nullable();
            $table->string('agent_name', 150)->nullable()->index();
            $table->tinyInteger('csat_rating')->nullable();
            $table->text('bad_rating_reason')->nullable();
            $table->datetime('transaction_date')->nullable();
            $table->foreignId('sampling_assignment_id')->nullable();
            $table->boolean('is_matched_sampling')->default(false)->index();
            $table->string('matched_qa_name', 150)->nullable()->index();
            $table->string('file_name', 255)->nullable();
            $table->string('period_month', 20)->nullable()->index();
            $table->timestamps();
        });

        Schema::create('monthly_trends', function (Blueprint $table) {
            $table->id();
            $table->string('month_name');
            $table->integer('month_num');
            $table->integer('year')->default(2026);
            $table->decimal('ca_score', 5, 2)->default(0);
            $table->decimal('fcr_score', 5, 2)->default(0);
            $table->decimal('target_ca', 5, 2)->default(85.00);
            $table->decimal('target_fcr', 5, 2)->default(100.00);
            $table->integer('total_calls')->default(0);
            $table->timestamps();
        });
    }

    public function test_qsf_import_preview_and_process_follow_icrm_nama_kelompok_and_nama_kondisi(): void
    {
        Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);

        $svc = new QsfImportService();
        $rows = [
            [
                'idTiket' => 'RPHKF2G5',
                'namaKelompok' => 'INFORMASI',
                'namaKondisi' => 'PEMASANGAN',
                'category' => 'KELUHAN',
                'sub_category' => 'LAIN-LAIN',
                'idPelanggan' => '',
                'namaPelanggan' => 'LADY HANIFAH',
                'penerimaLaporan' => 'SUGENG RIYADI',
                'isiLaporan' => 'USER MENANYAKAN PROSES PENGAJUAN BERLANGGANAN',
                'namaSumber' => 'MYICON',
                'waktuLapor' => '2026-12-08 17:39:35',
            ],
            [
                'idTiket' => 'RPHJHK9Z',
                'namaKelompok' => 'KELUHAN',
                'namaKondisi' => 'PEMASANGAN',
                'idPelanggan' => '141300079974',
                'namaPelanggan' => 'BUDI SANTOSO',
                'penerimaLaporan' => 'SUGENG RIYADI',
                'isiLaporan' => 'MOHON PELEPASAN PEMASANGAN ICONNET',
                'namaSumber' => 'MYICON',
                'waktuLapor' => '2026-12-08 17:39:35',
            ],
            [
                'idTiket' => 'RPHPRE01',
                'namaKelompok' => '',
                'namaKondisi' => 'KELUHAN - PETUGAS GANGGUAN',
                'idPelanggan' => '121200301821',
                'namaPelanggan' => 'SITI',
                'penerimaLaporan' => 'SUGENG RIYADI',
                'isiLaporan' => 'PETUGAS BELUM DATANG',
                'namaSumber' => 'MYICON',
                'waktuLapor' => '2026-12-08 17:39:35',
            ],
        ];

        $preview = $svc->preview($rows, 'Auto', 'ListTicketingRetail_test.xls', 'CRM_RAW');
        $this->assertTrue($preview['success']);
        $this->assertSame('INFORMASI', $preview['items'][0]['category']);
        $this->assertSame('PEMASANGAN', $preview['items'][0]['sub_category']);
        $this->assertSame('KELUHAN', $preview['items'][1]['category']);
        $this->assertSame('PEMASANGAN', $preview['items'][1]['sub_category']);
        $this->assertSame('KELUHAN', $preview['items'][2]['category']);

        $svc->import($rows, 'Auto', 'ListTicketingRetail_test.xls', 'upsert', null, [
            'import_type' => 'CRM_RAW',
            'is_first_batch' => true,
            'is_last_batch' => false,
        ]);

        $infoPem = CaAssessment::with(['category', 'subCategory'])->where('ticket_id', 'RPHKF2G5')->first();
        $this->assertNotNull($infoPem);
        $this->assertSame('INFORMASI', $infoPem->category->name);
        $this->assertSame('PEMASANGAN', $infoPem->subCategory->name);
        $this->assertSame('NON_PELANGGAN', $infoPem->customer_type);
        $this->assertNull($infoPem->customer_idpel);

        $kelPem = CaAssessment::with(['category', 'subCategory'])->where('ticket_id', 'RPHJHK9Z')->first();
        $this->assertNotNull($kelPem);
        $this->assertSame('KELUHAN', $kelPem->category->name);
        $this->assertSame('PEMASANGAN', $kelPem->subCategory->name);
        $this->assertSame('PELANGGAN', $kelPem->customer_type);
        $this->assertSame('141300079974', $kelPem->customer_idpel);

        $prefKel = CaAssessment::with(['category', 'subCategory'])->where('ticket_id', 'RPHPRE01')->first();
        $this->assertNotNull($prefKel);
        $this->assertSame('KELUHAN', $prefKel->category->name);
        $this->assertSame('KELUHAN - PETUGAS GANGGUAN', $prefKel->subCategory->name);

        $ctrl = app(SamplingDistributionController::class);
        $optResp = json_decode($ctrl->getSubCategoryOptions($this->asSupervisorRequest(['period' => '2026-12']))->getContent(), true);
        $this->assertContains('PEMASANGAN', $optResp['options_by_category']['INFORMASI']);
        $this->assertContains('PEMASANGAN', $optResp['options_by_category']['KELUHAN']);
    }

    public function test_lookup_icrm_refs_and_bucket_tickets_prioritize_authoritative_icrm_row(): void
    {
        Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);

        $svc = new QsfImportService();
        $svc->import([
            [
                'idTiket' => 'RPHKF2G5',
                'namaKelompok' => 'INFORMASI',
                'namaKondisi' => 'PEMASANGAN',
                'idPelanggan' => '141300079974',
                'namaPelanggan' => 'LADY HANIFAH',
                'penerimaLaporan' => 'SUGENG RIYADI',
                'isiLaporan' => 'USER MENANYAKAN PROSES PENGAJUAN BERLANGGANAN',
                'namaSumber' => 'MYICON',
                'waktuLapor' => '2026-12-08 17:39:35',
            ],
        ], 'Auto', 'ListTicketingRetail_test.xls', 'upsert', null, [
            'import_type' => 'CRM_RAW',
            'is_first_batch' => true,
            'is_last_batch' => false,
        ]);

        $svc->import([
            [
                'ticket_id' => '276029',
                'ichat_ticket_id' => '276029',
                'icrm_ticket_id' => 'RPHKF2G5',
                'category' => 'KELUHAN',
                'sub_category' => 'MyIcon+ LiveChat',
                'customer_name' => 'LADY HANIFAH',
                'customer_type' => 'NON_PELANGGAN',
                'customer_idpel' => '',
                'hashtag' => '#ICHAT:276029 #ICRM:RPHKF2G5 #NON_PELANGGAN',
                'penerimaLaporan' => 'SUGENG RIYADI',
                'namaSumber' => 'MYICON',
                'waktuLapor' => '2026-12-08 17:39:35',
            ],
        ], 'Auto', 'report-conversation-2026-12-08.xlsx', 'upsert', null, [
            'import_type' => 'CRM_RAW',
            'is_first_batch' => false,
            'is_last_batch' => false,
        ]);

        $ctrl = app(SamplingDistributionController::class);
        $lookup = json_decode($ctrl->lookupIcrmRefs($this->asSupervisorRequest(['refs' => ['RPHKF2G5']], 'POST'))->getContent(), true);
        $this->assertSame('INFORMASI', $lookup['matches']['RPHKF2G5']['category_name']);
        $this->assertSame('PEMASANGAN', $lookup['matches']['RPHKF2G5']['sub_category_name']);
        $this->assertSame('PELANGGAN', $lookup['matches']['RPHKF2G5']['customer_type']);
        $this->assertSame('141300079974', $lookup['matches']['RPHKF2G5']['customer_idpel']);

        $ichatCa = CaAssessment::where('ticket_id', '276029')->first();
        $period = SamplingTargetEngineService::getOrCreatePeriod('2026-12');
        SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => '276029',
            'icrm_ticket_id' => 'RPHKF2G5',
            'ichat_ticket_id' => '276029',
            'assessment_id' => $ichatCa->id,
            'agent_id' => $ichatCa->agent_id ?: 1,
            'service_id' => $digilive->id,
            'channel' => 'Digilive',
            'category_name' => 'KELUHAN',
            'sub_category_name' => 'PEMASANGAN',
            'customer_type' => 'NON_PELANGGAN',
            'customer_idpel' => null,
            'evaluator_name' => 'AULIA AYU FERNANDA',
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);

        $bucket = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'search' => '276029']))->getContent(), true);
        $this->assertCount(1, $bucket['data']);
        $ticket = $bucket['data'][0];
        $this->assertSame('INFORMASI', $ticket['category_name']);
        $this->assertSame('PEMASANGAN', $ticket['sub_category_name']);
        $this->assertSame('PELANGGAN', $ticket['customer_type']);
        $this->assertSame('141300079974', $ticket['customer_idpel']);
    }

    public function test_sub_category_report_scopes_shared_sub_categories_by_category(): void
    {
        Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);
        $period = SamplingTargetEngineService::getOrCreatePeriod('2026-12');
        \App\Models\User::create([
            'name' => 'QA TEST',
            'username' => 'qa_test',
            'email' => 'qa_test@digiqa.id',
            'role' => 'quality_assurance',
            'status' => 'active',
        ]);
        $period->required_sub_category_targets = [
            ['key' => 'INFO_PEMASANGAN', 'label' => 'PEMASANGAN (Informasi)', 'category' => 'INFORMASI', 'min_target' => 2, 'keywords' => ['PEMASANGAN'], 'enabled' => true],
            ['key' => 'KEL_PEMASANGAN', 'label' => 'PEMASANGAN (Keluhan)', 'category' => 'KELUHAN', 'min_target' => 2, 'keywords' => ['PEMASANGAN'], 'enabled' => true],
        ];
        $period->save();

        SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => 'RINFO01',
            'service_id' => $digilive->id,
            'channel' => 'Digilive',
            'category_name' => 'INFORMASI',
            'sub_category_name' => 'PEMASANGAN',
            'evaluator_name' => 'QA TEST',
            'status' => 'COMPLETED',
            'assigned_at' => now(),
        ]);

        $ctrl = app(SamplingDistributionController::class);
        $report = json_decode($ctrl->getSubCategoryReport($this->asSupervisorRequest(['period' => '2026-12']))->getContent(), true);
        $this->assertTrue($report['success']);
        $qaRow = $report['qa_matrix'][0];
        $this->assertSame(1, $qaRow['sub_categories']['INFO_PEMASANGAN']['actual_total']);
        $this->assertSame(0, $qaRow['sub_categories']['KEL_PEMASANGAN']['actual_total']);
    }

    public function test_ichat_keluhan_nama_kondisi_and_via_mapping_and_bad_rating_sync(): void
    {
        Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);

        $svc = new QsfImportService();

        // 1. iChat report-conversation format: explicit keluhan + namaKondisi + 4 via mappings preserved,
        // and TIDAK ADA RESPON must be filtered out.
        $ichatRes = $svc->import([
            [
                'idTiket' => '306779',
                'ichat_ticket_id' => '306779',
                'icrm_ticket_id' => 'RPHKJYFA',
                'via' => 'Instagram',
                'idVia' => '5',
                'keluhan' => 'INFORMASI',
                'namaKondisi' => 'ONT OFFLINE',
                'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                'namaPengguna' => 'BUDI SANTOSO',
                'idPengguna' => '231100012345',
                'handlingTime' => '00:08:30',
                'tanggalSelesai' => '2026-12-09 14:20:00',
                'hashtag' => '#ICHAT:306779 #ICRM:RPHKJYFA #PELANGGAN:231100012345',
                'channel' => 'Digilive',
            ],
            [
                'idTiket' => '306781',
                'ichat_ticket_id' => '306781',
                'via' => 'Instagram Comment',
                'idVia' => '10',
                'keluhan' => 'KELUHAN',
                'namaKondisi' => 'RESPON LAMBAT',
                'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                'namaPengguna' => 'SITI COMMENT',
                'handlingTime' => '00:03:15',
                'tanggalSelesai' => '2026-12-09 14:22:00',
                'channel' => 'Digilive',
            ],
            [
                'idTiket' => '306782',
                'ichat_ticket_id' => '306782',
                'via' => 'Myiconnet',
                'idVia' => '6',
                'keluhan' => 'GANGGUAN',
                'namaKondisi' => 'LINK LOSS',
                'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                'namaPengguna' => 'EKO MYICONNET',
                'handlingTime' => '00:04:00',
                'tanggalSelesai' => '2026-12-09 14:23:00',
                'channel' => 'Digilive',
            ],
            [
                'idTiket' => '306783',
                'ichat_ticket_id' => '306783',
                'via' => 'Play Store Review',
                'keluhan' => 'KELUHAN',
                'namaKondisi' => 'APLIKASI ERROR',
                'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                'namaPengguna' => 'RINA PLAY',
                'handlingTime' => '00:05:00',
                'tanggalSelesai' => '2026-12-09 14:24:00',
                'channel' => 'Digilive',
            ],
            [
                'idTiket' => '306780',
                'ichat_ticket_id' => '306780',
                'icrm_ticket_id' => 'RPHKZZZ1',
                'keluhan' => 'GANGGUAN',
                'namaKondisi' => 'TIDAK ADA RESPON',
                'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                'namaPengguna' => 'NO RESPON USER',
                'handlingTime' => '00:02:00',
                'tanggalSelesai' => '2026-12-09 14:25:00',
                'channel' => 'Digilive',
            ],
        ], 'Auto', 'report-conversation-2027-01-01.xlsx', 'upsert', null, [
            'import_type' => 'CRM_RAW',
            'is_first_batch' => true,
            'is_last_batch' => true,
        ]);

        $this->assertTrue($ichatRes['success']);
        $this->assertSame(4, $ichatRes['batch_success_rows']);
        $this->assertSame(1, $ichatRes['batch_failed_rows']);

        $ichatCa = CaAssessment::with(['category', 'subCategory'])->where('ticket_id', '306779')->first();
        $this->assertNotNull($ichatCa);
        $this->assertSame('INFORMASI', $ichatCa->category->name);
        $this->assertSame('ONT OFFLINE', $ichatCa->subCategory->name);
        $this->assertSame('Layanan DM', $ichatCa->source_layanan);
        $this->assertSame(510, (int)$ichatCa->transaction_duration_seconds);
        $this->assertNull(CaAssessment::where('ticket_id', '306780')->first());

        $this->assertSame('Comment Instagram', CaAssessment::where('ticket_id', '306781')->value('source_layanan'));
        $this->assertSame('I-Chat', CaAssessment::where('ticket_id', '306782')->value('source_layanan'));
        $this->assertSame('Google Play', CaAssessment::where('ticket_id', '306783')->value('source_layanan'));

        // 2. bucketTickets hides placeholder sub-category when underlying CaAssessment has ONT OFFLINE
        // and exposes canonical ichat_sub_service without any omni_ticket_id
        $period = SamplingTargetEngineService::getOrCreatePeriod('2026-12');
        $ichatAssign = SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => '306779',
            'icrm_ticket_id' => 'RPHKJYFA',
            'ichat_ticket_id' => '306779',
            'assessment_id' => $ichatCa->id,
            'agent_id' => $ichatCa->agent_id ?: 1,
            'service_id' => $digilive->id,
            'channel' => 'Digilive',
            'category_name' => 'INFORMASI',
            'sub_category_name' => 'MyIcon+ LiveChat',
            'evaluator_name' => 'AULIA AYU FERNANDA',
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);

        $ctrl = app(SamplingDistributionController::class);
        $bucket = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'search' => '306779']))->getContent(), true);
        $this->assertCount(1, $bucket['data']);
        $this->assertSame('ONT OFFLINE', $bucket['data'][0]['sub_category_name']);
        $this->assertSame('Layanan DM', $bucket['data'][0]['ichat_sub_service']);
        $this->assertNull($bucket['data'][0]['omni_ticket_id']);

        // 3. syncBadRatingElimination accurately stores report-satisfaction as iChat (zero Omni in 2027)
        $syncRes = json_decode($ctrl->syncBadRatingElimination($this->asSupervisorRequest([
            'period' => '2026-12',
            'file_name_ichat' => 'report-satisfaction-2027-01-01.xlsx',
            'ichat_bad_ratings' => [
                [
                    'idRating' => '999001',
                    'ID Chat' => '306779',
                    'ID Tiket CRM' => 'RPHKJYFA',
                    'keluhan' => 'INFORMASI',
                    'namaKondisi' => 'ONT OFFLINE',
                    'namaAgen' => 'Smg Ayu Anggi Pratiwi',
                    'Rating' => '1',
                    'comment' => 'Masih putus nyambung',
                ],
            ],
        ], 'POST'))->getContent(), true);

        $this->assertTrue($syncRes['success']);
        $this->assertSame(1, $syncRes['summary']['total_ichat']);
        $this->assertSame(1, $syncRes['summary']['matched_sampling_count']);

        $ichatAssign->refresh();
        $this->assertTrue((bool)$ichatAssign->is_bad_rating);
        $this->assertSame('Masih putus nyambung', $ichatAssign->bad_rating_reason);

        $this->assertDatabaseHas('bad_rating_tickets', [
            'ticket_id' => '306779',
            'source_channel' => 'iChat',
            'is_matched_sampling' => 1,
        ]);
    }

    public function test_daily_distribution_supports_non_sequential_ids_and_excludes_back_office(): void
    {
        // Create JKT first (id=1), placeholder (id=2), then SMG (id=3) to mirror shifted auto-increment IDs
        Site::create(['code' => 'JKT', 'name' => 'JAKARTA & BANTEN', 'status' => true]);
        Site::create(['code' => 'OTHER', 'name' => 'OTHER REGION', 'status' => true]);
        $smg = Site::create(['code' => 'SMG', 'name' => 'SEMARANG', 'status' => true]);
        $this->assertSame(3, (int)$smg->id);

        // Shift service IDs beyond legacy 1..7 range
        for ($i = 1; $i <= 6; $i++) {
            Service::create(['code' => "LEGACY_{$i}", 'name' => "Legacy {$i}", 'status' => false]);
        }
        $inbound = Service::create(['code' => 'INBOUND', 'name' => 'Inbound', 'status' => true]);
        $digilive = Service::create(['code' => 'DIGILIVE', 'name' => 'Digilive', 'status' => true]);
        $outboundCall = Service::create(['code' => 'OUTBOUND_CALL', 'name' => 'Outbound Call', 'status' => true]);
        $backOffice = Service::create(['code' => 'BACK_OFFICE', 'name' => 'Back Office', 'status' => true]);
        $this->assertGreaterThan(7, (int)$backOffice->id);

        \App\Models\User::create([
            'name' => 'QA NONSEQ',
            'username' => 'qa_nonseq',
            'email' => 'qa_nonseq@digiqa.id',
            'role' => 'quality_assurance',
            'status' => 'active',
        ]);

        $catInfo = \App\Models\Category::firstOrCreate(['service_id' => $inbound->id, 'name' => 'INFORMASI'], ['code' => 'INF', 'status' => true]);
        $catGangguan = \App\Models\Category::firstOrCreate(['service_id' => $digilive->id, 'name' => 'GANGGUAN'], ['code' => 'GGN', 'status' => true]);
        $catObc = \App\Models\Category::firstOrCreate(['service_id' => $outboundCall->id, 'name' => 'KELUHAN'], ['code' => 'KLH_OBC', 'status' => true]);
        $catBo = \App\Models\Category::firstOrCreate(['service_id' => $backOffice->id, 'name' => 'KELUHAN'], ['code' => 'KLH_BO', 'status' => true]);

        $empInb = \App\Models\Employee::create(['name' => 'ARIFAH FAJRIN', 'sip_id' => 'arifah.fajrin', 'status' => true]);
        $empIchat = \App\Models\Employee::create(['name' => 'NOVAN AKBAR FERIANTYO', 'sip_id' => 'novan.akbar', 'status' => true]);
        $empObc = \App\Models\Employee::create(['name' => 'FAJAR OUTBOUND', 'sip_id' => 'fajar.obc', 'status' => true]);
        $empBo = \App\Models\Employee::create(['name' => 'ENDAH TRI UTAMI SETIANINGSIH', 'sip_id' => 'endah.tri', 'status' => true]);

        \App\Models\EmployeeAssignment::create([
            'employee_id' => $empInb->id,
            'service_id' => $inbound->id,
            'sub_service' => 'CSO INBOUND',
            'site_id' => $smg->id,
            'status' => true,
        ]);
        \App\Models\EmployeeAssignment::create([
            'employee_id' => $empIchat->id,
            'service_id' => $digilive->id,
            'sub_service' => 'CSO DIGILIVE CHAT - MY ICON',
            'site_id' => $smg->id,
            'status' => true,
        ]);
        \App\Models\EmployeeAssignment::create([
            'employee_id' => $empObc->id,
            'service_id' => $outboundCall->id,
            'sub_service' => 'CSO OUTBOUND CALL',
            'site_id' => $smg->id,
            'status' => true,
        ]);
        \App\Models\EmployeeAssignment::create([
            'employee_id' => $empBo->id,
            'service_id' => $backOffice->id,
            'sub_service' => 'CSO BACK OFFICE',
            'site_id' => $smg->id,
            'status' => true,
        ]);

        \App\Services\Sampling\NakerVerificationService::syncAllAgentsFromNaker();

        $boCandidate = CaAssessment::create([
            'idca' => 'CA-RPHKH4PZ',
            'ticket_id' => 'RPHKH4PZ',
            'icrm_ticket_id' => 'RPHKH4PZ',
            'agent_name' => 'ENDAH TRI UTAMI SETIANINGSIH',
            'employee_id' => $empBo->id,
            'site_id' => $smg->id,
            'service_id' => $backOffice->id,
            'category_id' => $catBo->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Back Office',
            'source_ca' => 'RPHKH4PZ',
            'source_file' => 'ListTicketingRetail.xls',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Penanganan eskalasi keluhan pelanggan.',
            'transaction_at' => '2026-12-09 10:00:00',
            'measurement_at' => '2026-12-09 10:00:00',
        ]);

        $obcCandidate = CaAssessment::create([
            'idca' => 'CA-RPHOBC01',
            'ticket_id' => 'RPHOBC01',
            'icrm_ticket_id' => 'RPHOBC01',
            'agent_name' => 'FAJAR OUTBOUND',
            'employee_id' => $empObc->id,
            'site_id' => $smg->id,
            'service_id' => $outboundCall->id,
            'category_id' => $catObc->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Outbound Call',
            'source_ca' => 'RPHOBC01',
            'source_file' => 'ListTicketingRetail.xls',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Follow up outbound call keluhan pelanggan.',
            'transaction_at' => '2026-12-09 10:30:00',
            'measurement_at' => '2026-12-09 10:30:00',
        ]);

        CaAssessment::create([
            'idca' => 'CA-282334',
            'ticket_id' => '282334',
            'icrm_ticket_id' => 'RPHK9911',
            'ichat_ticket_id' => '282334',
            'agent_name' => 'NOVAN AKBAR FERIANTYO',
            'employee_id' => $empIchat->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catGangguan->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'I-Chat',
            'source_ca' => '282334',
            'hashtag' => '#ICHAT:282334 #ICHAT_VIA:I_CHAT #ICRM:RPHK9911 #PELANGGAN:111000222333',
            'source_file' => 'report-conversation-2026-12-10.xlsx',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Ref iCRM: RPHK9911 • LINK LOSS • [ALARM] ONT 48575443250ACFA8 : ONT TERDETEKSI OFFLINE.',
            'transaction_at' => '2026-12-09 11:00:00',
            'measurement_at' => '2026-12-09 11:00:00',
        ]);

        CaAssessment::create([
            'idca' => 'CA-RPHINB01',
            'ticket_id' => 'RPHINB01',
            'icrm_ticket_id' => 'RPHINB01',
            'agent_name' => 'ARIFAH FAJRIN',
            'employee_id' => $empInb->id,
            'site_id' => $smg->id,
            'service_id' => $inbound->id,
            'category_id' => $catInfo->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Inbound',
            'source_ca' => 'RPHINB01',
            'source_file' => 'ListTicketingRetail.xls',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Informasi tagihan pelanggan.',
            'transaction_at' => '2026-12-09 12:00:00',
            'measurement_at' => '2026-12-09 12:00:00',
        ]);

        // Back Office removed in Formula 2027 Point 10; Outbound Call & Inbound & iChat must succeed
        $this->assertFalse(\App\Services\Sampling\AutoDistributionEngineService::isValidHumanAgentTicket($boCandidate));
        $this->assertTrue(\App\Services\Sampling\AutoDistributionEngineService::isValidHumanAgentTicket($obcCandidate));

        $result = \App\Services\Sampling\AutoDistributionEngineService::runDailyDistribution(
            '2026-12',
            '2026-12-10',
            ['QA NONSEQ'],
            false,
            ['INFORMASI' => 1, 'GANGGUAN' => 1, 'KELUHAN' => 1, 'PERMOHONAN' => 0],
            ['INBOUND' => 1, 'I-CHAT' => 1, 'OUTBOND' => 1]
        );

        $this->assertSame(3, $result['total_inserted']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => 'RPHKH4PZ']);
        $this->assertDatabaseHas('sampling_assignments', [
            'ticket_id' => 'RPHOBC01',
            'service_id' => $outboundCall->id,
            'site_id' => $smg->id,
        ]);
        $this->assertDatabaseHas('sampling_assignments', [
            'ticket_id' => '282334',
            'service_id' => $digilive->id,
            'site_id' => $smg->id,
        ]);
    }

    public function test_daily_distribution_strict_sub_category_and_service_scope_filtering(): void
    {
        $smg = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::firstOrCreate(['code' => 'INBOUND'], ['name' => 'Inbound', 'status' => true]);
        $socmed = Service::firstOrCreate(['code' => 'SOCMED'], ['name' => 'Socmed', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);

        \App\Models\User::create([
            'name' => 'QA FILTER TEST',
            'username' => 'qa_filter',
            'email' => 'qa_filter@digiqa.id',
            'role' => 'quality_assurance',
            'status' => 'active',
        ]);

        $catInfo = \App\Models\Category::firstOrCreate(['service_id' => $inbound->id, 'name' => 'INFORMASI'], ['code' => 'INF', 'status' => true]);
        $catKeluhan = \App\Models\Category::firstOrCreate(['service_id' => $digilive->id, 'name' => 'KELUHAN'], ['code' => 'KLH', 'status' => true]);

        $subUbah = \App\Models\SubCategory::firstOrCreate(['category_id' => $catInfo->id, 'name' => 'UBAH DATA'], ['status' => true]);
        $subDeakt = \App\Models\SubCategory::firstOrCreate(['category_id' => $catInfo->id, 'name' => 'DEAKTIVASI'], ['status' => true]);
        $subPermDown = \App\Models\SubCategory::firstOrCreate(['category_id' => $catKeluhan->id, 'name' => 'PERMOHONAN DOWNGRADE'], ['status' => true]);
        $subDownOnly = \App\Models\SubCategory::firstOrCreate(['category_id' => $catKeluhan->id, 'name' => 'DOWNGRADE'], ['status' => true]);

        $empInb = \App\Models\Employee::create(['name' => 'CSO INB SATU', 'sip_id' => 'cso.inb1', 'status' => true]);
        $empSoc = \App\Models\Employee::create(['name' => 'CSO SOC SATU', 'sip_id' => 'cso.soc1', 'status' => true]);
        $empDig = \App\Models\Employee::create(['name' => 'CSO DIG SATU', 'sip_id' => 'cso.dig1', 'status' => true]);

        \App\Models\EmployeeAssignment::create(['employee_id' => $empInb->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO INBOUND', 'site_id' => $smg->id, 'status' => true]);
        \App\Models\EmployeeAssignment::create(['employee_id' => $empSoc->id, 'service_id' => $socmed->id, 'sub_service' => 'CSO SOCMED', 'site_id' => $smg->id, 'status' => true]);
        \App\Models\EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE', 'site_id' => $smg->id, 'status' => true]);
        \App\Services\Sampling\NakerVerificationService::syncAllAgentsFromNaker();

        // Explicit sub-category DEAKTIVASI whose summary happens to mention "ubah data" MUST NOT match "UBAH DATA"
        $deaktAsm = CaAssessment::create([
            'idca' => 'CA-DEAKT1',
            'ticket_id' => 'RDEAKT01',
            'icrm_ticket_id' => 'RDEAKT01',
            'agent_name' => 'CSO INB SATU',
            'employee_id' => $empInb->id,
            'site_id' => $smg->id,
            'service_id' => $inbound->id,
            'category_id' => $catInfo->id,
            'sub_category_id' => $subDeakt->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Inbound',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'User awalnya mau ubah data lalu minta DEAKTIVASI.',
            'transaction_at' => '2026-12-09 10:00:00',
        ]);
        $this->assertFalse(\App\Services\Sampling\AutoDistributionEngineService::matchesSubCategoryList($deaktAsm, ['UBAH DATA']));

        // Checklist "PERMOHONAN DOWNGRADE" MUST NOT strip "PERMOHONAN " down to "DOWNGRADE"
        $downOnlyAsm = CaAssessment::create([
            'idca' => 'CA-DOWN1',
            'ticket_id' => 'RDOWN01',
            'icrm_ticket_id' => 'RDOWN01',
            'agent_name' => 'CSO DIG SATU',
            'employee_id' => $empDig->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catKeluhan->id,
            'sub_category_id' => $subDownOnly->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Digilive',
            'hashtag' => '#ICHAT:400001 #ICRM:RDOWN01',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Down speed biasa.',
            'transaction_at' => '2026-12-09 10:05:00',
        ]);
        $this->assertFalse(\App\Services\Sampling\AutoDistributionEngineService::matchesSubCategoryList($downOnlyAsm, ['PERMOHONAN DOWNGRADE']));

        // Valid matching INFORMASI / UBAH DATA in iChat Layanan DM (when service targets have LAYANAN DM = 0)
        CaAssessment::create([
            'idca' => 'CA-SOCUBAH',
            'ticket_id' => '400003',
            'ichat_ticket_id' => '400003',
            'icrm_ticket_id' => 'RSOCUBAH1',
            'agent_name' => 'CSO SOC SATU',
            'employee_id' => $empSoc->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catInfo->id,
            'sub_category_id' => $subUbah->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Layanan DM',
            'hashtag' => '#ICHAT:400003 #ICHAT_VIA:LAYANAN_DM #ICRM:RSOCUBAH1',
            'source_file' => 'report-conversation-2026-12-10.xlsx',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Permintaan UBAH DATA email via DM.',
            'transaction_at' => '2026-12-09 10:15:00',
        ]);

        CaAssessment::create([
            'idca' => 'CA-PDOWN',
            'ticket_id' => '400002',
            'icrm_ticket_id' => 'RPDOWN1',
            'ichat_ticket_id' => '400002',
            'agent_name' => 'CSO DIG SATU',
            'employee_id' => $empDig->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catKeluhan->id,
            'sub_category_id' => $subPermDown->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'I-Chat',
            'hashtag' => '#ICHAT:400002 #ICHAT_VIA:I_CHAT #ICRM:RPDOWN1',
            'source_file' => 'report-conversation-2026-12-10.xlsx',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'PERMOHONAN DOWNGRADE layanan.',
            'transaction_at' => '2026-12-09 10:20:00',
        ]);

        // Strict mode + kategori + respect_service_targets = false unlocks LAYANAN DM, ignores DEAKTIVASI & plain DOWNGRADE
        $resStrictAllSvc = \App\Services\Sampling\AutoDistributionEngineService::runDailyDistribution(
            '2026-12',
            '2026-12-10',
            ['QA FILTER TEST'],
            true,
            ['INFORMASI' => 1, 'GANGGUAN' => 0, 'KELUHAN' => 1, 'PERMOHONAN' => 0],
            ['INBOUND' => 1, 'I-CHAT' => 1, 'LAYANAN DM' => 0],
            'kategori',
            [
                'selected_sub_categories' => [
                    'INFORMASI' => ['UBAH DATA'],
                    'KELUHAN' => ['PERMOHONAN DOWNGRADE'],
                ],
                'strict_sub_category' => true,
                'respect_service_targets' => false,
            ]
        );

        $this->assertSame(2, $resStrictAllSvc['total_inserted']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => '400003', 'sub_category_name' => 'UBAH DATA']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => '400002', 'sub_category_name' => 'PERMOHONAN DOWNGRADE']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => 'RDEAKT01']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => 'RDOWN01']);
    }

    public function test_eliminate_all_ngaoss_a_prefix_and_bad_rating_across_import_keys_and_distribution(): void
    {
        $smg = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::firstOrCreate(['code' => 'INBOUND'], ['name' => 'Inbound', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);
        $socmed = Service::firstOrCreate(['code' => 'SOCMED'], ['name' => 'Socmed', 'status' => true]);

        \App\Models\User::create([
            'name' => 'QA NGAOSS ELIM',
            'username' => 'qa_elim',
            'email' => 'qa_elim@digiqa.id',
            'role' => 'quality_assurance',
            'status' => 'active',
        ]);

        $catGgn = \App\Models\Category::firstOrCreate(['service_id' => $digilive->id, 'name' => 'GANGGUAN'], ['code' => 'GGN', 'status' => true]);
        \App\Models\Category::firstOrCreate(['service_id' => $inbound->id, 'name' => 'GANGGUAN'], ['code' => 'GGN_INB', 'status' => true]);
        \App\Models\Category::firstOrCreate(['service_id' => $socmed->id, 'name' => 'GANGGUAN'], ['code' => 'GGN_SOC', 'status' => true]);

        $empInb = \App\Models\Employee::create(['name' => 'IMAM OETOMO', 'sip_id' => 'CSO.02 IMAM', 'status' => true, 'site_id' => $smg->id]);
        $empDig = \App\Models\Employee::create(['name' => 'ANOM WIDODO', 'sip_id' => 'CSO.02 ANOM', 'status' => true, 'site_id' => $smg->id]);
        $empSoc = \App\Models\Employee::create(['name' => 'BERDIKA MADU', 'sip_id' => 'CSO.02 BERDIKA', 'status' => true, 'site_id' => $smg->id]);

        \App\Models\EmployeeAssignment::create(['employee_id' => $empInb->id, 'service_id' => $inbound->id, 'sub_service' => 'CSO INBOUND', 'site_id' => $smg->id, 'status' => true]);
        \App\Models\EmployeeAssignment::create(['employee_id' => $empDig->id, 'service_id' => $digilive->id, 'sub_service' => 'CSO DIGILIVE', 'site_id' => $smg->id, 'status' => true]);
        \App\Models\EmployeeAssignment::create(['employee_id' => $empSoc->id, 'service_id' => $socmed->id, 'sub_service' => 'CSO SOCMED', 'site_id' => $smg->id, 'status' => true]);
        \App\Services\Sampling\NakerVerificationService::syncAllAgentsFromNaker();

        $ctrl = app(SamplingDistributionController::class);

        // 1. Sync Bad Rating iChat (no literal SMG prefix & CS.02) & JKT row (must ignore JKT)
        $syncRes = json_decode($ctrl->syncBadRatingElimination($this->asSupervisorRequest([
            'period' => '2026-12',
            'ichat_bad_ratings' => [
                ['ID Chat' => '282902', 'ID Tiket CRM' => 'RPHBAD02', 'Rating' => '1', 'namaAgen' => 'BERDIKA MADU', 'comment' => 'Lambat respon'],
                ['ID Chat' => '282999', 'ID Tiket CRM' => 'RPHJKT01', 'Rating' => '1', 'namaAgen' => 'JKT ABI GALIH', 'comment' => 'Jkt skip'],
                ['ID Chat' => '282901', 'ID Tiket CRM' => 'RPHBAD01', 'Rating' => '2', 'namaAgen' => 'CSO.02 ANOM', 'comment' => 'Kurang jelas'],
            ],
        ], 'POST'))->getContent(), true);

        $this->assertTrue($syncRes['success']);
        $this->assertSame(2, $syncRes['summary']['total_ichat']);

        // 2. getBadRatingEliminationKeys must include CS.02 & clean NAKER SMG agent (not just literal %SMG%)
        $keysRes = json_decode($ctrl->getBadRatingEliminationKeys($this->asSupervisorRequest())->getContent(), true);
        $this->assertTrue($keysRes['success']);
        $this->assertContains('282902', $keysRes['bad_rating_keys']);
        $this->assertContains('282901', $keysRes['bad_rating_keys']);
        $this->assertContains('RPHBAD01', $keysRes['bad_rating_keys']);
        $this->assertNotContains('282999', $keysRes['bad_rating_keys']);

        // 3. Import CRM_RAW via QsfImportService:
        //    - Standalone NGAOSS A3435381 & alarm chat VIA NGAOSS must be blocked
        //    - Interactive Human CSO iChat with customer CRM ticket A5491308 MUST be allowed
        //    - DB Bad Rating (eliminated-only legacy sync) flagged
        $qsf = app(QsfImportService::class);
        $icrmRows = [
            ['ticket_id' => 'A3435381', 'agent_name' => 'IMAM OETOMO', 'channel' => 'Inbound', 'category' => 'GANGGUAN', 'sub_category' => 'LINK LOSS', 'transaction_at' => '2026-12-09 10:00:00'],
            ['ticket_id' => 'RPHVALID1', 'icrm_ticket_id' => 'RPHVALID1', 'agent_name' => 'IMAM OETOMO', 'channel' => 'Inbound', 'category' => 'GANGGUAN', 'sub_category' => 'LINK LOSS', 'transaction_at' => '2026-12-09 10:15:00'],
        ];
        $ichatRows = [
            ['ticket_id' => '282505', 'icrm_ticket_id' => 'A3431578', 'hashtag' => '#ICHAT:282505 #ICRM:A3431578', 'agent_name' => 'VIA NGAOSS', 'channel' => 'Digilive', 'via' => 'Myiconnet', 'category' => 'GANGGUAN', 'sub_category' => 'LINK LOSS', 'transaction_at' => '2026-12-09 10:05:00'],
            ['ticket_id' => '282901', 'icrm_ticket_id' => 'RPHBAD01', 'hashtag' => '#ICHAT:282901 #ICRM:RPHBAD01', 'agent_name' => 'ANOM WIDODO', 'channel' => 'Digilive', 'via' => 'Instagram', 'category' => 'GANGGUAN', 'sub_category' => 'LINK LOSS', 'transaction_at' => '2026-12-09 10:10:00'],
            ['ticket_id' => '362198', 'ichat_ticket_id' => '362198', 'icrm_ticket_id' => 'A5491308', 'hashtag' => '#ICHAT:362198 #ICHAT_VIA:I_CHAT #ICRM:A5491308', 'agent_name' => 'ANOM WIDODO', 'channel' => 'Digilive', 'via' => 'MyIconnet', 'category' => 'GANGGUAN', 'sub_category' => 'INTERNET DOWN/NO INTERNET', 'transaction_at' => '2026-12-09 10:20:00'],
        ];
        $prevIcrm = $qsf->preview($icrmRows, 'Auto', 'ListTicketingRetail.xlsx', 'CRM_RAW');
        $prevIchat = $qsf->preview($ichatRows, 'Auto', 'report-conversation-2026-12-09.xlsx', 'CRM_RAW');
        $this->assertFalse($prevIcrm['items'][0]['is_valid']);
        $this->assertTrue($prevIcrm['items'][1]['is_valid']);
        $this->assertFalse($prevIchat['items'][0]['is_valid']);
        $this->assertTrue($prevIchat['items'][2]['is_valid']);

        $impRes = $qsf->import($icrmRows, 'Auto', 'ListTicketingRetail.xlsx', 'upsert', null, ['import_type' => 'CRM_RAW']);
        $impIchat = $qsf->import($ichatRows, 'Auto', 'report-conversation-2026-12-09.xlsx', 'upsert', null, ['import_type' => 'CRM_RAW']);
        $this->assertTrue($impRes['success']);
        $this->assertTrue($impIchat['success']);
        $this->assertDatabaseMissing('ca_assessments', ['ticket_id' => 'A3435381']);
        $this->assertDatabaseMissing('ca_assessments', ['ticket_id' => '282505']);
        $this->assertDatabaseHas('ca_assessments', ['ticket_id' => '282901', 'is_bad_rating' => 1]);
        $this->assertDatabaseHas('ca_assessments', ['ticket_id' => 'RPHVALID1', 'is_bad_rating' => 0]);
        $this->assertDatabaseHas('ca_assessments', ['ticket_id' => '362198', 'icrm_ticket_id' => 'A5491308']);

        // 4. Directly seed already-leaked standalone NGAOSS (A09..., #ICRM:A...) & DB-matched Bad Rating into ca_assessments
        // AND an already-leaked untouched ASSIGNED NOC/NGAOSS assignment ("on monitoring")
        $leakedNgaoss = CaAssessment::create([
            'idca' => 'CA-LEAK-A',
            'ticket_id' => '8356550',
            'icrm_ticket_id' => 'A3433746',
            'ichat_ticket_id' => '8356550',
            'agent_name' => 'VIA NGAOSS',
            'employee_id' => $empSoc->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catGgn->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Layanan DM',
            'hashtag' => '#ICHAT:8356550 #ICRM:A3433746',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Ref iCRM: A3433746',
            'transaction_at' => '2026-12-09 11:00:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-LEAK-A09',
            'ticket_id' => 'A0999888',
            'icrm_ticket_id' => 'A0999888',
            'agent_name' => 'IMAM OETOMO',
            'employee_id' => $empInb->id,
            'site_id' => $smg->id,
            'service_id' => $inbound->id,
            'category_id' => $catGgn->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Inbound',
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Tiket awalan A09...',
            'transaction_at' => '2026-12-09 11:05:00',
        ]);
        CaAssessment::create([
            'idca' => 'CA-BR-ICHAT',
            'ticket_id' => '282902',
            'ichat_ticket_id' => '282902',
            'agent_name' => 'BERDIKA MADU',
            'employee_id' => $empSoc->id,
            'site_id' => $smg->id,
            'service_id' => $digilive->id,
            'category_id' => $catGgn->id,
            'source' => 'CRM_RAW',
            'source_layanan' => 'Layanan DM',
            'is_bad_rating' => false,
            'cso_classification' => 'VERIFIED_NAKER',
            'is_naker_verified' => true,
            'summary' => 'Bad rating iChat stored without flag',
            'transaction_at' => '2026-12-09 11:10:00',
        ]);

        // Pre-existing untouched ASSIGNED NGAOSS ticket already in Monitoring queue
        $period = \App\Services\Sampling\SamplingTargetEngineService::getOrCreatePeriod('2026-12');
        $staleNgaossSa = \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'assessment_id' => $leakedNgaoss->id,
            'ticket_id' => '8356550',
            'icrm_ticket_id' => 'A3433746',
            'ichat_ticket_id' => '8356550',
            'evaluator_name' => 'QA NGAOSS ELIM',
            'service_id' => $digilive->id,
            'site_id' => $smg->id,
            'channel' => 'Digilive',
            'assignment_type' => 'MANDATORY',
            'status' => 'ASSIGNED',
            'assigned_at' => '2026-12-10 09:00:00',
        ]);

        $distRes = \App\Services\Sampling\AutoDistributionEngineService::runDailyDistribution(
            '2026-12',
            '2026-12-10',
            ['QA NGAOSS ELIM'],
            false,
            ['INFORMASI' => 0, 'GANGGUAN' => 5, 'KELUHAN' => 0, 'PERMOHONAN' => 0],
            ['INBOUND' => 2, 'I-CHAT' => 2, 'LAYANAN DM' => 2]
        );

        // Leaked NGAOSS assignment was cancelled and NEVER sampled again; RPHVALID1 & human Digilive 362198 (A5491308) enter Monitoring
        $this->assertDatabaseHas('sampling_assignments', ['id' => $staleNgaossSa->id, 'status' => 'CANCELLED']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => '8356550', 'status' => 'ASSIGNED']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => 'A0999888']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => '282901']);
        $this->assertDatabaseMissing('sampling_assignments', ['ticket_id' => '282902']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => 'RPHVALID1', 'status' => 'ASSIGNED']);
        $this->assertDatabaseHas('sampling_assignments', ['ticket_id' => '362198', 'icrm_ticket_id' => 'A5491308', 'status' => 'ASSIGNED']);
        $this->assertSame(2, $distRes['total_inserted']);
    }

    public function test_bucket_tickets_filtering_across_status_category_and_channel(): void
    {
        $smg = Site::firstOrCreate(['code' => 'SMG'], ['name' => 'SEMARANG', 'status' => true]);
        $inbound = Service::firstOrCreate(['code' => 'INBOUND'], ['name' => 'Inbound', 'status' => true]);
        $digilive = Service::firstOrCreate(['code' => 'DIGILIVE'], ['name' => 'Digilive', 'status' => true]);

        $agent = \App\Models\Agent::create([
            'name' => 'MUKAROMAH',
            'nik' => 'mukaromah.mukaromah',
            'channel' => 'Inbound',
            'period_month' => '2026-12',
            'site_id' => $smg->id,
        ]);

        $period = \App\Services\Sampling\SamplingTargetEngineService::getOrCreatePeriod('2026-12');

        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => 'RPHKHQWD',
            'agent_id' => $agent->id,
            'evaluator_name' => 'HANI DWI SURYO',
            'service_id' => $inbound->id,
            'site_id' => $smg->id,
            'channel' => 'Inbound',
            'category_name' => 'Informasi ',
            'sub_category_name' => 'DOWNGRADE',
            'status' => 'IN_PROGRESS',
            'assigned_at' => now(),
        ]);

        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => '282061',
            'icrm_ticket_id' => 'RPHKJGQS',
            'ichat_ticket_id' => '282061',
            'agent_id' => $agent->id,
            'evaluator_name' => 'HANI DWI SURYO',
            'service_id' => $digilive->id,
            'site_id' => $smg->id,
            'channel' => 'Digilive',
            'category_name' => 'KELUHAN',
            'sub_category_name' => 'PERMOHONAN DOWNGRADE',
            'status' => 'ASSIGNED',
            'assigned_at' => now(),
        ]);

        \App\Models\SamplingAssignment::create([
            'sampling_period_id' => $period->id,
            'ticket_id' => 'RPHCANCEL1',
            'agent_id' => $agent->id,
            'evaluator_name' => 'HANI DWI SURYO',
            'service_id' => $inbound->id,
            'site_id' => $smg->id,
            'channel' => 'Inbound',
            'category_name' => 'INFORMASI',
            'status' => 'CANCELLED',
            'is_bad_rating' => true,
            'assigned_at' => now(),
        ]);

        $ctrl = app(SamplingDistributionController::class);

        $byStatus = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'status' => 'in_progress']))->getContent(), true);
        $this->assertCount(1, $byStatus['data']);
        $this->assertSame('RPHKHQWD', $byStatus['data'][0]['ticket_id']);

        $byCat = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'category' => 'INFORMASI']))->getContent(), true);
        $this->assertCount(1, $byCat['data']);
        $this->assertSame('RPHKHQWD', $byCat['data'][0]['ticket_id']);

        $byChan = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'channel' => 'Digilive']))->getContent(), true);
        $this->assertCount(1, $byChan['data']);
        $this->assertSame('282061', $byChan['data'][0]['ticket_id']);

        $byToday = json_decode($ctrl->bucketTickets($this->asSupervisorRequest(['period' => '2026-12', 'status' => 'today']))->getContent(), true);
        $this->assertCount(2, $byToday['data']);
    }
}
