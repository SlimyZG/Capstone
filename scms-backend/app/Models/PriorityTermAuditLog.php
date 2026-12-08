<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriorityTermAuditLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'priority_term_id',
        'action',
        'performed_by',
        'performed_by_name',
        'performed_by_role',
        'old_values',
        'new_values',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function priorityTerm(): BelongsTo
    {
        return $this->belongsTo(PriorityTerm::class, 'priority_term_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
