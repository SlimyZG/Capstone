<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriorityTerm extends Model
{
    use HasFactory;

    public const ALLOWED_PRIORITIES = ['low', 'medium', 'high', 'critical'];

    public const ALLOWED_CATEGORIES = [
        'IT and Technology',
        'Academic Concerns',
        'Non-Academic Concerns',
        'Other / Needs Review',
    ];

    protected $fillable = [
        'term',
        'normalized_term',
        'issue_category',
        'recommended_priority',
        'description',
        'scope_type',
        'academic_unit_id',
        'dept_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public static function normalizeTerm(string $term): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $term)));
    }

    public function academicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'dept_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(PriorityTermAuditLog::class, 'priority_term_id')->orderByDesc('created_at');
    }

    /**
     * Retrieve active priority terms applicable to a concern's routed academic unit and/or department.
     *
     * @return Collection<int, PriorityTerm>
     */
    public static function activeForScope(?int $academicUnitId, ?int $deptId): Collection
    {
        if (!$academicUnitId && !$deptId) {
            return new Collection();
        }

        return self::query()
            ->where('is_active', true)
            ->where(function ($query) use ($academicUnitId, $deptId) {
                if ($academicUnitId) {
                    $query->orWhere(function ($q) use ($academicUnitId) {
                        $q->where('scope_type', 'academic_unit')
                            ->where('academic_unit_id', $academicUnitId);
                    });
                }
                if ($deptId) {
                    $query->orWhere(function ($q) use ($deptId) {
                        $q->where('scope_type', 'department')
                            ->where('dept_id', $deptId);
                    });
                }
            })
            ->orderBy('id')
            ->get();
    }
}
