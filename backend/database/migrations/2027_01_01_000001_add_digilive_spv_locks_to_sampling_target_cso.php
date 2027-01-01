<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sampling_target_cso')) {
            return;
        }

        Schema::table('sampling_target_cso', function (Blueprint $table) {
            if (!Schema::hasColumn('sampling_target_cso', 's1_locked_service')) {
                $table->string('s1_locked_service', 60)->nullable()->after('target_1_locked_at');
            }
            if (!Schema::hasColumn('sampling_target_cso', 's1_service_locked_by')) {
                $table->string('s1_service_locked_by', 120)->nullable()->after('s1_locked_service');
            }
            if (!Schema::hasColumn('sampling_target_cso', 's1_service_locked_at')) {
                $table->timestamp('s1_service_locked_at')->nullable()->after('s1_service_locked_by');
            }
            if (!Schema::hasColumn('sampling_target_cso', 's2_locked_service')) {
                $table->string('s2_locked_service', 60)->nullable()->after('target_2_locked_at');
            }
            if (!Schema::hasColumn('sampling_target_cso', 's2_service_locked_by')) {
                $table->string('s2_service_locked_by', 120)->nullable()->after('s2_locked_service');
            }
            if (!Schema::hasColumn('sampling_target_cso', 's2_service_locked_at')) {
                $table->timestamp('s2_service_locked_at')->nullable()->after('s2_service_locked_by');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('sampling_target_cso')) {
            return;
        }

        Schema::table('sampling_target_cso', function (Blueprint $table) {
            $cols = [];
            foreach ([
                's1_locked_service',
                's1_service_locked_by',
                's1_service_locked_at',
                's2_locked_service',
                's2_service_locked_by',
                's2_service_locked_at',
            ] as $col) {
                if (Schema::hasColumn('sampling_target_cso', $col)) {
                    $cols[] = $col;
                }
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
