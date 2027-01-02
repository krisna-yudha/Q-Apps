<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sampling_assignments') || !Schema::hasColumn('sampling_assignments', 'assignment_type')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `sampling_assignments` MODIFY COLUMN `assignment_type` VARCHAR(50) NOT NULL DEFAULT 'MANDATORY'");
        } else {
            Schema::table('sampling_assignments', function (Blueprint $table) {
                $table->string('assignment_type', 50)->default('MANDATORY')->change();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('sampling_assignments') || !Schema::hasColumn('sampling_assignments', 'assignment_type')) {
            return;
        }

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::table('sampling_assignments')
                ->whereNotIn('assignment_type', ['MANDATORY', 'ADDITIONAL'])
                ->update(['assignment_type' => 'ADDITIONAL']);
            DB::statement("ALTER TABLE `sampling_assignments` MODIFY COLUMN `assignment_type` ENUM('MANDATORY', 'ADDITIONAL') NOT NULL DEFAULT 'MANDATORY'");
        }
    }
};
