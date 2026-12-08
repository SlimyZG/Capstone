<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassList extends Model
{
    protected $fillable = [
        'student_id_number',
        'academic_unit_id',
        'program_id',
        'last_name',
        'first_name',
        'middle_initial',
        'course',
        'year_level',
        'academic_term',
    ];

    protected function casts(): array
    {
        return [
            'year_level' => 'integer',
        ];
    }

    public function academicUnit()
    {
        return $this->belongsTo(AcademicUnit::class);
    }

    public function program()
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * Build a human-readable full name from the roster fields ("FIRST_NAME M. LAST_NAME"),
     * or return null for legacy records where first_name and last_name are not populated.
     */
    public function getFullNameAttribute(): ?string
    {
        $first = trim((string) ($this->first_name ?? ''));
        $last = trim((string) ($this->last_name ?? ''));
        $mi = trim((string) ($this->middle_initial ?? ''), " .");

        if ($first === '' && $last === '') {
            return null;
        }

        $parts = [];
        if ($first !== '') {
            $parts[] = $first;
        }
        if ($mi !== '') {
            $parts[] = $mi . '.';
        }
        if ($last !== '') {
            $parts[] = $last;
        }

        return implode(' ', $parts);
    }

    /**
     * Build a formal roster display name ("LAST_NAME, FIRST_NAME M."),
     * or return null for legacy ID-only records.
     */
    public function getFormalNameAttribute(): ?string
    {
        $first = trim((string) ($this->first_name ?? ''));
        $last = trim((string) ($this->last_name ?? ''));
        $mi = trim((string) ($this->middle_initial ?? ''), " .");

        if ($first === '' && $last === '') {
            return null;
        }

        if ($last !== '' && $first !== '') {
            $suffix = $mi !== '' ? (' ' . $mi . '.') : '';
            return "{$last}, {$first}{$suffix}";
        }

        return $last !== '' ? $last : $first;
    }
}
