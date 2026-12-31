<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_spreadsheet_sources', function (Blueprint $table) {
            $table->id();
            $table->string('tab_key', 50)->unique(); // 'over_aht' | 'anev_layanan'
            $table->string('title', 120);
            $table->text('spreadsheet_url')->nullable();
            $table->string('spreadsheet_id', 160)->nullable();
            $table->string('gid', 40)->nullable();
            $table->string('sheet_name', 120)->nullable();
            $table->unsignedSmallInteger('header_row')->default(0); // 0 = auto-detect
            $table->string('auth_mode', 40)->default('public_link'); // 'public_link' | 'api_key' | 'service_account' | 'apps_script_json'
            $table->text('api_key_encrypted')->nullable();
            $table->longText('service_account_json_encrypted')->nullable();
            $table->unsignedSmallInteger('auto_sync_minutes')->default(5);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 30)->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->json('cached_headers')->nullable();
            $table->longText('cached_rows')->nullable();
            $table->json('cached_summary')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->string('updated_by_name', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_spreadsheet_sources');
    }
};
