<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExternalSpreadsheetSource extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'header_row' => 'integer',
        'auto_sync_minutes' => 'integer',
        'aht_threshold_minutes' => 'integer',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
        'row_count' => 'integer',
        'cached_headers' => 'array',
        'cached_rows' => 'array',
        'cached_summary' => 'array',
    ];

    protected $hidden = [
        'spreadsheet_url',
        'spreadsheet_id',
        'gid',
        'sheet_name',
        'api_key_encrypted',
        'service_account_json_encrypted',
    ];

    public function sheets()
    {
        return $this->hasMany(ExternalSpreadsheetSheet::class, 'source_id')->orderBy('sheet_index', 'asc');
    }
}
