<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConcernPriorityEscalation extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'concern_id',
        'clock_cycle_started_at',
        'escalation_stage',
        'original_priority',
        'previous_effective_priority',
        'new_effective_priority',
        'is_critical_sla_escalated',
        'is_automatic',
        'overdue_hours',
        'sla_deadline_at',
        'reason',
        'escalated_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'clock_cycle_started_at'    => 'datetime',
            'sla_deadline_at'           => 'datetime',
            'escalated_at'              => 'datetime',
            'created_at'                => 'datetime',
            'is_critical_sla_escalated' => 'boolean',
            'is_automatic'              => 'boolean',
            'overdue_hours'             => 'float',
        ];
    }

    public function concern(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'concern_id', 'concern_id');
    }
}
