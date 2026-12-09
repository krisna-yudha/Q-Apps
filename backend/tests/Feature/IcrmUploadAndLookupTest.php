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
            $table->string('sample_type')->nullable();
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
            $table->boolean('is_read')->default(false);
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
        $optResp = json_decode($ctrl->getSubCategoryOptions(new Request(['period' => '2026-12']))->getContent(), true);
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
        $lookup = json_decode($ctrl->lookupIcrmRefs(new Request(['refs' => ['RPHKF2G5']]))->getContent(), true);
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

        $bucket = json_decode($ctrl->bucketTickets(new Request(['period' => '2026-12', 'search' => '276029']))->getContent(), true);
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
        $report = json_decode($ctrl->getSubCategoryReport(new Request(['period' => '2026-12']))->getContent(), true);
        $this->assertTrue($report['success']);
        $qaRow = $report['qa_matrix'][0];
        $this->assertSame(1, $qaRow['sub_categories']['INFO_PEMASANGAN']['actual_total']);
        $this->assertSame(0, $qaRow['sub_categories']['KEL_PEMASANGAN']['actual_total']);
    }
}
