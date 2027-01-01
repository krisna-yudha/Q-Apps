<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SamplingTargetCso extends Model
{
    use HasFactory;

    protected $table = 'sampling_target_cso';
    protected $guarded = ['id'];

    protected $casts = [
        'is_under_team'        => 'boolean',
        'target_sampling'      => 'integer',
        'actual_sampling'      => 'integer',
        'target_1_quota'       => 'integer',
        'target_1_slot'        => 'integer',
        'target_1_actual'      => 'integer',
        'target_1_locked'      => 'boolean',
        'target_1_locked_at'   => 'datetime',
        's1_service_locked_at' => 'datetime',
        'target_2_quota'       => 'integer',
        'target_2_slot'        => 'integer',
        'target_2_actual'      => 'integer',
        'target_2_locked'      => 'boolean',
        'target_2_locked_at'   => 'datetime',
        's2_service_locked_at' => 'datetime',
    ];

    public function samplingTarget()
    {
        return $this->belongsTo(SamplingTarget::class, 'sampling_target_id');
    }

    public function agent()
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }
}
