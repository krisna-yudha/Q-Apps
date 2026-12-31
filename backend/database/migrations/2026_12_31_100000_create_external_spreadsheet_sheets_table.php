<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_spreadsheet_sources', function (Blueprint $table) {
            if (!Schema::hasColumn('external_spreadsheet_sources', 'workbook_title')) {
                $table->string('workbook_title', 180)->nullable()->after('title');
            }
            if (!Schema::hasColumn('external_spreadsheet_sources', 'aht_threshold_minutes')) {
                $table->unsignedSmallInteger('aht_threshold_minutes')->default(10)->after('auto_sync_minutes');
            }
        });

        Schema::create('external_spreadsheet_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('external_spreadsheet_sources')->cascadeOnDelete();
            $table->unsignedSmallInteger('sheet_index')->default(0);
            $table->string('gid', 40)->nullable();
            $table->string('sheet_name', 150);
            $table->string('sheet_slug', 160);
            $table->string('sheet_category', 40)->default('GENERAL');
            $table->boolean('is_visible')->default(true);
            $table->boolean('is_qa_restricted')->default(false);
            $table->unsignedSmallInteger('header_row')->default(0);
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedSmallInteger('col_count')->default(0);
            $table->json('cached_headers')->nullable();
            $table->longText('cached_rows')->nullable();
            $table->longText('processed_payload')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['source_id', 'sheet_slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_spreadsheet_sheets');
        Schema::table('external_spreadsheet_sources', function (Blueprint $table) {
            if (Schema::hasColumn('external_spreadsheet_sources', 'workbook_title')) {
                $table->dropColumn('workbook_title');
            }
            if (Schema::hasColumn('external_spreadsheet_sources', 'aht_threshold_minutes')) {
                $table->dropColumn('aht_threshold_minutes');
            }
        });
    }
};
