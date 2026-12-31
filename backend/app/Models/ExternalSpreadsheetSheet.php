<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExternalSpreadsheetSheet extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'sheet_index' => 'integer',
        'is_visible' => 'boolean',
        'is_qa_restricted' => 'boolean',
        'header_row' => 'integer',
        'row_count' => 'integer',
        'col_count' => 'integer',
        'cached_headers' => 'array',
        'cached_rows' => 'array',
        'processed_payload' => 'array',
        'last_synced_at' => 'datetime',
    ];

    protected $hidden = [
        'gid',
    ];

    public function source()
    {
        return $this->belongsTo(ExternalSpreadsheetSource::class, 'source_id');
    }
}
