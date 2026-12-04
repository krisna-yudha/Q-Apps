<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('ca_assessments')) {
            Schema::table('ca_assessments', function (Blueprint $table) {
                if (!Schema::hasColumn('ca_assessments', 'icrm_ticket_id')) {
                    $table->string('icrm_ticket_id', 100)->nullable()->index()->after('ticket_id');
                }
                if (!Schema::hasColumn('ca_assessments', 'ichat_ticket_id')) {
                    $table->string('ichat_ticket_id', 100)->nullable()->index()->after('icrm_ticket_id');
                }
                if (!Schema::hasColumn('ca_assessments', 'omni_ticket_id')) {
                    $table->string('omni_ticket_id', 100)->nullable()->index()->after('ichat_ticket_id');
                }
                if (!Schema::hasColumn('ca_assessments', 'customer_type')) {
                    $table->string('customer_type', 30)->nullable()->after('customer_name');
                }
                if (!Schema::hasColumn('ca_assessments', 'customer_idpel')) {
                    $table->string('customer_idpel', 50)->nullable()->index()->after('customer_type');
                }
                if (!Schema::hasColumn('ca_assessments', 'customer_phone')) {
                    $table->string('customer_phone', 50)->nullable()->after('customer_idpel');
                }
            });
        }

        if (Schema::hasTable('sampling_assignments')) {
            Schema::table('sampling_assignments', function (Blueprint $table) {
                if (!Schema::hasColumn('sampling_assignments', 'icrm_ticket_id')) {
                    $table->string('icrm_ticket_id', 100)->nullable()->index()->after('ticket_id');
                }
                if (!Schema::hasColumn('sampling_assignments', 'ichat_ticket_id')) {
                    $table->string('ichat_ticket_id', 100)->nullable()->after('icrm_ticket_id');
                }
                if (!Schema::hasColumn('sampling_assignments', 'omni_ticket_id')) {
                    $table->string('omni_ticket_id', 100)->nullable()->after('ichat_ticket_id');
                }
                if (!Schema::hasColumn('sampling_assignments', 'customer_type')) {
                    $table->string('customer_type', 30)->nullable()->after('customer_name');
                }
                if (!Schema::hasColumn('sampling_assignments', 'customer_idpel')) {
                    $table->string('customer_idpel', 50)->nullable()->after('customer_type');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('ca_assessments')) {
            Schema::table('ca_assessments', function (Blueprint $table) {
                foreach (['icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'customer_type', 'customer_idpel', 'customer_phone'] as $col) {
                    if (Schema::hasColumn('ca_assessments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('sampling_assignments')) {
            Schema::table('sampling_assignments', function (Blueprint $table) {
                foreach (['icrm_ticket_id', 'ichat_ticket_id', 'omni_ticket_id', 'customer_type', 'customer_idpel'] as $col) {
                    if (Schema::hasColumn('sampling_assignments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
