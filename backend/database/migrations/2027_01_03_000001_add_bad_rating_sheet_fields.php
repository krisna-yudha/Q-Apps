<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bad_rating_tickets')) {
            Schema::table('bad_rating_tickets', function (Blueprint $table) {
                if (!Schema::hasColumn('bad_rating_tickets', 'ichat_ticket_id')) {
                    $table->string('ichat_ticket_id', 100)->nullable()->after('no_transaksi')->index();
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'icrm_ticket_id')) {
                    $table->string('icrm_ticket_id', 100)->nullable()->after('ichat_ticket_id')->index();
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'customer_idpel')) {
                    $table->string('customer_idpel', 80)->nullable()->after('customer_phone')->index();
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'keluhan')) {
                    $table->string('keluhan', 100)->nullable()->after('agent_name');
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'nama_kondisi')) {
                    $table->string('nama_kondisi', 180)->nullable()->after('keluhan');
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'status_advice')) {
                    $table->string('status_advice', 120)->nullable()->after('nama_kondisi')->index();
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'via_channel')) {
                    $table->string('via_channel', 80)->nullable()->after('status_advice');
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'qa_sampling_sheet')) {
                    $table->string('qa_sampling_sheet', 120)->nullable()->after('via_channel');
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'source_sheet_name')) {
                    $table->string('source_sheet_name', 120)->nullable()->after('file_name');
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'is_priority_bad_rating')) {
                    $table->boolean('is_priority_bad_rating')->default(false)->after('is_matched_sampling')->index();
                }
                if (!Schema::hasColumn('bad_rating_tickets', 'is_eliminated_only')) {
                    $table->boolean('is_eliminated_only')->default(false)->after('is_priority_bad_rating')->index();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bad_rating_tickets')) {
            Schema::table('bad_rating_tickets', function (Blueprint $table) {
                $cols = [
                    'ichat_ticket_id',
                    'icrm_ticket_id',
                    'customer_idpel',
                    'keluhan',
                    'nama_kondisi',
                    'status_advice',
                    'via_channel',
                    'qa_sampling_sheet',
                    'source_sheet_name',
                    'is_priority_bad_rating',
                    'is_eliminated_only',
                ];
                $existing = array_filter($cols, fn ($c) => Schema::hasColumn('bad_rating_tickets', $c));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });
        }
    }
};
