<?php

namespace App\Http\Controllers;

use App\Models\AcademicUnit;
use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Department;
use App\Models\Message;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaoOversightController extends Controller
{
    /**
     * Get institution-wide concern oversight analytics and aggregates.
     * Accessible only by SAO role.
     * Enforces aggregate-only data without exposing unauthorized individual records.
     */
    public function getOversight(Request $request)
    {
        $validated = $request->validate([
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date|after_or_equal:date_from',
            'academic_unit_id' => 'nullable|exists:academic_units,id',
            'dept_id'          => 'nullable|exists:departments,id',
            'status'           => 'nullable|string',
            'priority'         => 'nullable|string',
        ]);

        $query = Concern::query();

        // Apply filters
        if (!empty($validated['date_from'])) {
            $query->whereDate('submitted_at', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('submitted_at', '<=', $validated['date_to']);
        }
        if (!empty($validated['academic_unit_id'])) {
            $query->where('academic_unit_id', $validated['academic_unit_id']);
        }
        if (!empty($validated['dept_id'])) {
            $query->where('dept_id', $validated['dept_id']);
        }
        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (!empty($validated['priority'])) {
            $query->where('priority', $validated['priority']);
        }

        // 1. Overall Aggregate KPIs
        $totalSubmitted = (clone $query)->count();
        $pending        = (clone $query)->where('status', 'pending')->count();
        $inProgress     = (clone $query)->where('status', 'in_progress')->count();
        $resolved       = (clone $query)->where('status', 'resolved')->count();
        $rejected       = (clone $query)->whereIn('status', ['rejected', 'returned'])->count();
        $escalated      = (clone $query)->where('status', 'escalated')->count();
        $critical       = (clone $query)->where('priority', 'critical')->count();
        $highPriority   = (clone $query)->where('priority', 'high')->count();

        // 2. Critical Concern Monitoring
        $activeCritical = (clone $query)
            ->where('priority', 'critical')
            ->whereNotIn('status', ['resolved', 'closed', 'withdrawn'])
            ->count();

        $recentCritical = (clone $query)
            ->where('priority', 'critical')
            ->where('submitted_at', '>=', now()->subDays(7))
            ->count();

        // Group active critical by unit / department (Aggregate Only)
        $criticalByUnit = (clone $query)
            ->where('priority', 'critical')
            ->whereNotIn('status', ['resolved', 'closed', 'withdrawn'])
            ->whereNotNull('academic_unit_id')
            ->select('academic_unit_id', DB::raw('count(*) as count'), DB::raw('MAX(submitted_at) as latest_submission'))
            ->groupBy('academic_unit_id')
            ->with('academicUnit:id,name')
            ->get()
            ->map(fn ($r) => [
                'type'              => 'academic_unit',
                'name'              => $r->academicUnit?->name ?? 'Unknown Unit',
                'count'             => (int) $r->count,
                'latest_submission' => $r->latest_submission,
            ]);

        $criticalByDept = (clone $query)
            ->where('priority', 'critical')
            ->whereNotIn('status', ['resolved', 'closed', 'withdrawn'])
            ->whereNotNull('dept_id')
            ->select('dept_id', DB::raw('count(*) as count'), DB::raw('MAX(submitted_at) as latest_submission'))
            ->groupBy('dept_id')
            ->with('department:id,name')
            ->get()
            ->map(fn ($r) => [
                'type'              => 'department',
                'name'              => $r->department?->name ?? 'Unknown Department',
                'count'             => (int) $r->count,
                'latest_submission' => $r->latest_submission,
            ]);

        $criticalBreakdown = $criticalByUnit->concat($criticalByDept);

        // 3. Escalation & Workflow Monitoring
        $awaitingDean = (clone $query)
            ->where('status', 'escalated')
            ->where('workflow_type', 'academic')
            ->count();

        $awaitingCad = (clone $query)
            ->where('status', 'escalated')
            ->whereNotNull('forwarded_to_cad_at')
            ->count();

        // Average Resolution Time Calculation (real DB calculation)
        $resolvedConcerns = (clone $query)
            ->whereNotNull('submitted_at')
            ->whereNotNull('resolved_at')
            ->where('status', 'resolved')
            ->select('submitted_at', 'resolved_at')
            ->get();

        $avgResolutionHours = null;
        $avgResolutionDays = null;
        if ($resolvedConcerns->isNotEmpty()) {
            $totalHours = $resolvedConcerns->reduce(function ($carry, $c) {
                $sub = Carbon::parse($c->submitted_at);
                $res = Carbon::parse($c->resolved_at);
                return $carry + $sub->diffInHours($res);
            }, 0);
            $avgResolutionHours = round($totalHours / $resolvedConcerns->count(), 1);
            $avgResolutionDays = round($avgResolutionHours / 24, 1);
        }

        // 4. Monitoring by Academic Unit
        $academicUnits = AcademicUnit::select('id', 'name')->get();
        $unitStats = [];
        foreach ($academicUnits as $unit) {
            $unitQuery = (clone $query)->where('academic_unit_id', $unit->id);
            $unitCount = (clone $unitQuery)->count();
            if ($unitCount > 0 || empty($validated['academic_unit_id'])) {
                $unitStats[] = [
                    'id'          => $unit->id,
                    'name'        => $unit->name,
                    'total'       => $unitCount,
                    'pending'     => (clone $unitQuery)->where('status', 'pending')->count(),
                    'in_progress' => (clone $unitQuery)->where('status', 'in_progress')->count(),
                    'escalated'   => (clone $unitQuery)->where('status', 'escalated')->count(),
                    'resolved'    => (clone $unitQuery)->where('status', 'resolved')->count(),
                    'critical'    => (clone $unitQuery)->where('priority', 'critical')->count(),
                ];
            }
        }

        // 5. Monitoring by Department
        $departments = Department::select('id', 'name')->get();
        $deptStats = [];
        foreach ($departments as $dept) {
            $deptQuery = (clone $query)->where('dept_id', $dept->id);
            $deptCount = (clone $deptQuery)->count();
            if ($deptCount > 0 || empty($validated['dept_id'])) {
                $deptStats[] = [
                    'id'          => $dept->id,
                    'name'        => $dept->name,
                    'total'       => $deptCount,
                    'pending'     => (clone $deptQuery)->where('status', 'pending')->count(),
                    'in_progress' => (clone $deptQuery)->where('status', 'in_progress')->count(),
                    'escalated'   => (clone $deptQuery)->where('status', 'escalated')->count(),
                    'resolved'    => (clone $deptQuery)->where('status', 'resolved')->count(),
                    'critical'    => (clone $deptQuery)->where('priority', 'critical')->count(),
                ];
            }
        }

        // 6. Category Breakdown (Organizational Routing)
        $categories = (clone $query)
            ->whereNotNull('category')
            ->select('category', DB::raw('count(*) as count'))
            ->groupBy('category')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => [
                'category'   => $r->category,
                'count'      => (int) $r->count,
                'percentage' => $totalSubmitted > 0 ? round(((int) $r->count / $totalSubmitted) * 100, 1) : 0,
            ]);

        // 6b. AI Issue Category Breakdown (Problem Domain)
        $issueCategories = (clone $query)
            ->whereNotNull('issue_category')
            ->select('issue_category', DB::raw('count(*) as count'))
            ->groupBy('issue_category')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => [
                'category'   => $r->issue_category,
                'count'      => (int) $r->count,
                'percentage' => $totalSubmitted > 0 ? round(((int) $r->count / $totalSubmitted) * 100, 1) : 0,
            ]);

        $issueSubcategories = (clone $query)
            ->whereNotNull('issue_subcategory')
            ->select('issue_category', 'issue_subcategory', DB::raw('count(*) as count'))
            ->groupBy('issue_category', 'issue_subcategory')
            ->orderByDesc('count')
            ->take(15)
            ->get()
            ->map(fn ($r) => [
                'category'    => $r->issue_category,
                'subcategory' => $r->issue_subcategory,
                'count'       => (int) $r->count,
            ]);

        // 7. Status Distribution
        $statusDistribution = (clone $query)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        // 8. Priority Distribution
        $priorityDistribution = (clone $query)
            ->select('priority', DB::raw('count(*) as count'))
            ->groupBy('priority')
            ->pluck('count', 'priority');

        // 9. Recurring Issue Patterns
        // Top categories per department/academic unit
        $recurringByDept = (clone $query)
            ->whereNotNull('dept_id')
            ->whereNotNull('category')
            ->select('dept_id', 'category', DB::raw('count(*) as occurrences'))
            ->groupBy('dept_id', 'category')
            ->having('occurrences', '>=', 2)
            ->orderByDesc('occurrences')
            ->with('department:id,name')
            ->take(10)
            ->get()
            ->map(fn ($r) => [
                'department'  => $r->department?->name ?? 'Unknown',
                'category'    => $r->category,
                'occurrences' => (int) $r->occurrences,
            ]);

        $recurringByUnit = (clone $query)
            ->whereNotNull('academic_unit_id')
            ->whereNotNull('category')
            ->select('academic_unit_id', 'category', DB::raw('count(*) as occurrences'))
            ->groupBy('academic_unit_id', 'category')
            ->having('occurrences', '>=', 2)
            ->orderByDesc('occurrences')
            ->with('academicUnit:id,name')
            ->take(10)
            ->get()
            ->map(fn ($r) => [
                'academic_unit' => $r->academicUnit?->name ?? 'Unknown',
                'category'      => $r->category,
                'occurrences'   => (int) $r->occurrences,
            ]);

        // 10. Volume Trend Over Time (Last 6 Months)
        $sixMonthsAgo = now()->subMonths(6)->startOfMonth();
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $monthExpr = $isSqlite ? "strftime('%Y-%m', submitted_at)" : "DATE_FORMAT(submitted_at, '%Y-%m')";

        $monthlyTrend = (clone $query)
            ->where('submitted_at', '>=', $sixMonthsAgo)
            ->select(
                DB::raw("{$monthExpr} as month"),
                DB::raw('count(*) as total'),
                DB::raw("SUM(CASE WHEN priority = 'critical' THEN 1 ELSE 0 END) as critical"),
                DB::raw("SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) as resolved")
            )
            ->groupBy('month')
            ->orderBy('month', 'asc')
            ->get()
            ->map(fn ($r) => [
                'month'    => (string) $r->month,
                'total'    => (int) $r->total,
                'critical' => (int) $r->critical,
                'resolved' => (int) $r->resolved,
            ]);

        $resolutionAnalytics = app(\App\Services\ResolutionPredictionService::class)->buildAnalytics(
            function (array $row) use ($validated) {
                if (!empty($validated['academic_unit_id']) && (int) ($row['academic_unit_id'] ?? 0) !== (int) $validated['academic_unit_id']) {
                    return false;
                }
                if (!empty($validated['dept_id']) && (int) ($row['dept_id'] ?? 0) !== (int) $validated['dept_id']) {
                    return false;
                }
                if (!empty($validated['priority']) && ($row['priority'] ?? '') !== $validated['priority']) {
                    return false;
                }
                return true;
            }
        );

        return response()->json([
            'summary' => [
                'total_submitted'         => $totalSubmitted,
                'pending'                 => $pending,
                'in_progress'             => $inProgress,
                'resolved'                => $resolved,
                'rejected'                => $rejected,
                'escalated'               => $escalated,
                'critical'                => $critical,
                'high_priority'           => $highPriority,
                'active_critical'         => $activeCritical,
                'recent_critical'         => $recentCritical,
                'awaiting_dean_review'    => $awaitingDean,
                'awaiting_cad_approval'   => $awaitingCad,
                'avg_resolution_hours'    => $avgResolutionHours,
                'avg_resolution_days'     => $avgResolutionDays,
                'median_resolution_hours' => $resolutionAnalytics['summary']['median_resolution_hours'] ?? null,
                'median_resolution_days'  => $resolutionAnalytics['summary']['median_resolution_days'] ?? null,
            ],
            'sla_monitoring'                 => $this->buildSlaMonitoring(clone $query),
            'overdue_oversight'              => $this->buildOverdueOversight(clone $query),
            'resolution_analytics'           => $resolutionAnalytics,
            'critical_breakdown'             => $criticalBreakdown,
            'academic_units'                 => $unitStats,
            'departments'                    => $deptStats,
            'categories'                     => $categories,
            'issue_categories'               => $issueCategories,
            'issue_subcategories'            => $issueSubcategories,
            'dual_distribution'              => [
                'by_organization' => [
                    'academic_units' => $unitStats,
                    'departments'    => $deptStats,
                ],
                'by_issue_category' => $issueCategories,
            ],
            'status_distribution'            => $statusDistribution,
            'priority_distribution'          => $priorityDistribution,
            'recurring_issues'           => [
                'by_department'          => $recurringByDept,
                'by_academic_unit'       => $recurringByUnit,
            ],
            'monthly_trend'              => $monthlyTrend,
            'filters_applied'            => array_filter($validated),
        ]);
    }

    /**
     * Institution-wide resolution-target aggregates (counts only — no
     * individual concern identifiers are returned, preserving Option A).
     *
     * @return array<string, mixed>
     */
    private function buildSlaMonitoring($query): array
    {
        $sla = app(\App\Services\ConcernSlaService::class);

        if (!$sla->isEnabled()) {
            return [
                'supported'         => false,
                'overdue_count'     => 0,
                'approaching_count' => 0,
                'followup_sent_count'    => 0,
                'auto_escalated_count'   => 0,
                'notice'            => 'Resolution-target monitoring is disabled (SLA_ENABLED=false).',
            ];
        }

        $open = (clone $query)
            ->whereIn('status', (array) config('sla.monitored_statuses', []))
            ->with('routingHistory')
            ->get();

        $overdue = 0;
        $approaching = 0;
        $followupSent = 0;
        foreach ($open as $concern) {
            $state = $sla->describe($concern)['state'];
            if ($state === 'overdue') {
                $overdue++;
            } elseif ($state === 'followup_sent') {
                $followupSent++;
                $approaching++;
            } elseif ($state === 'approaching') {
                $approaching++;
            }
        }

        $concernIds = (clone $query)->pluck('concern_id');
        $autoEscalated = ConcernRouting::whereIn('concern_id', $concernIds)
            ->where('action', 'forwarded_to_dean')
            ->whereNull('performed_by')
            ->where('performed_by_name', \App\Services\ConcernSlaService::SYSTEM_ACTOR)
            ->distinct()
            ->count('concern_id');

        $targets = collect((array) config('sla.targets_hours', []))
            ->map(fn ($h, $p) => ucfirst($p) . ' ' . rtrim(rtrim(number_format((float) $h, 2, '.', ''), '0'), '.') . 'h')
            ->implode(', ');

        return [
            'supported'            => true,
            'overdue_count'        => $overdue,
            'approaching_count'    => $approaching,
            'followup_sent_count'  => $followupSent,
            'auto_escalated_count' => $autoEscalated,
            'targets_hours'        => (array) config('sla.targets_hours', []),
            'followup_threshold'   => (float) config('sla.followup_threshold', 0.75),
            'notice'               => "Resolution targets in effect: {$targets}. Follow-up is sent at "
                . (int) round(((float) config('sla.followup_threshold', 0.75)) * 100)
                . '% of the target. Target values are configurable and pending institutional approval.',
        ];
    }

    /**
     * Build institution-wide aggregate-only overdue and priority escalation oversight
     * for SAO under Option A (strictly aggregate counts — zero student names, descriptions,
     * attachments, or unauthorized individual concern details).
     *
     * @return array<string, mixed>
     */
    private function buildOverdueOversight($query): array
    {
        $sla = app(\App\Services\ConcernSlaService::class);
        $allConcerns = (clone $query)
            ->with(['academicUnit:id,name', 'department:id,name', 'routingHistory'])
            ->get();

        $originalDist = ['low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0];
        $effectiveDist = ['low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0, 'critical_sla_escalated' => 0];
        $unitAgg = [];
        $deptAgg = [];
        $stageSummary = [
            'low_to_medium'        => 0,
            'medium_to_high'       => 0,
            'high_to_critical_sla' => 0,
        ];

        $totalOverdue = 0;
        $autoEscalatedCount = 0;
        $criticalSlaEscalatedCount = 0;

        foreach ($allConcerns as $concern) {
            $orig = strtolower((string) ($concern->ai_priority ?: $concern->priority ?: 'medium'));
            if (isset($originalDist[$orig])) {
                $originalDist[$orig]++;
            }

            $eff = strtolower((string) ($concern->effective_priority ?: $concern->priority ?: 'medium'));
            if ($concern->is_critical_sla_escalated) {
                $effectiveDist['critical_sla_escalated']++;
            } elseif (isset($effectiveDist[$eff])) {
                $effectiveDist[$eff]++;
            }

            if ($concern->is_sla_priority_escalated) {
                $autoEscalatedCount++;
                $stage = (string) ($concern->sla_priority_escalation_stage ?? '');
                if (isset($stageSummary[$stage])) {
                    $stageSummary[$stage]++;
                }
            }
            if ($concern->is_critical_sla_escalated) {
                $criticalSlaEscalatedCount++;
            }

            if (in_array($concern->status, ['resolved', 'closed', 'rejected', 'withdrawn'], true)) {
                continue;
            }

            $slaInfo = $sla->describe($concern);
            if (($slaInfo['overdue_hours'] ?? 0) <= 0) {
                continue;
            }

            $totalOverdue++;

            if ($concern->academic_unit_id) {
                $uid = (int) $concern->academic_unit_id;
                if (!isset($unitAgg[$uid])) {
                    $unitAgg[$uid] = [
                        'id'                 => $uid,
                        'name'               => $concern->academicUnit?->name ?? 'Unknown Academic Unit',
                        'overdue_count'      => 0,
                        'escalated_count'    => 0,
                        'critical_sla_count' => 0,
                    ];
                }
                $unitAgg[$uid]['overdue_count']++;
                if ($concern->is_sla_priority_escalated) {
                    $unitAgg[$uid]['escalated_count']++;
                }
                if ($concern->is_critical_sla_escalated) {
                    $unitAgg[$uid]['critical_sla_count']++;
                }
            }

            if ($concern->dept_id) {
                $did = (int) $concern->dept_id;
                if (!isset($deptAgg[$did])) {
                    $deptAgg[$did] = [
                        'id'                 => $did,
                        'name'               => $concern->department?->name ?? 'Unknown Department',
                        'overdue_count'      => 0,
                        'escalated_count'    => 0,
                        'critical_sla_count' => 0,
                    ];
                }
                $deptAgg[$did]['overdue_count']++;
                if ($concern->is_sla_priority_escalated) {
                    $deptAgg[$did]['escalated_count']++;
                }
                if ($concern->is_critical_sla_escalated) {
                    $deptAgg[$did]['critical_sla_count']++;
                }
            }
        }

        $byUnit = array_values($unitAgg);
        usort($byUnit, fn ($a, $b) => $b['overdue_count'] <=> $a['overdue_count']);

        $byDept = array_values($deptAgg);
        usort($byDept, fn ($a, $b) => $b['overdue_count'] <=> $a['overdue_count']);

        return [
            'total_overdue'                   => $totalOverdue,
            'automatically_escalated_count'   => $autoEscalatedCount,
            'critical_sla_escalated_count'    => $criticalSlaEscalatedCount,
            'by_academic_unit'                => $byUnit,
            'by_department'                   => $byDept,
            'original_priority_distribution'  => $originalDist,
            'effective_priority_distribution' => $effectiveDist,
            'escalation_history_summary'      => $stageSummary,
        ];
    }

    /**
     * Check if a concern is currently accessible to the Student Affairs Office (SAO) under Option A.
     * Uses structured, current relationship records (never historical free-text routing notes):
     * - SAO is the current primary assigned department ('primary'), OR
     * - SAO is a pending transfer target ('pending_transfer_target' — limited preview only), OR
     * - SAO is an invited/accepted/completed collaborator ('pending_collaborator', 'active_collaborator', 'completed_collaborator'), OR
     * - SAO is a designated PCO approving department on a non-cancelled PCO approval request ('pco_approver', 'pco_approver_readonly').
     */
    private function isAssignedToSao(Concern $concern): bool
    {
        $saoUser = auth('sanctum')->user() ?? auth()->user() ?? request()?->user();
        if ($saoUser instanceof \App\Models\User && $saoUser->role === 'sao') {
            return InterdepartmentalCoordinationController::resolveAccessMode($saoUser, $concern) !== null;
        }

        $saoDept = Department::where('name', 'like', '%SAO%')
            ->orWhere('name', 'like', '%Student Affairs%')
            ->first();

        $saoDeptId = $saoDept ? (int) $saoDept->id : null;
        if (!$saoDeptId) {
            return false;
        }

        if ((int) $concern->dept_id === $saoDeptId) {
            return true;
        }

        $inPendingTransfer = \App\Models\ConcernTransferRequest::where('concern_id', $concern->concern_id)
            ->where('to_dept_id', $saoDeptId)
            ->where('status', 'pending')
            ->exists();
        if ($inPendingTransfer) {
            return true;
        }

        $inCollab = \App\Models\ConcernCollaboration::where('concern_id', $concern->concern_id)
            ->where('collaborator_dept_id', $saoDeptId)
            ->whereIn('status', ['pending', 'accepted', 'completed'])
            ->exists();
        if ($inCollab) {
            return true;
        }

        $inPco = \App\Models\PcoApprovalRequest::where('concern_id', $concern->concern_id)
            ->where('approving_dept_id', $saoDeptId)
            ->whereIn('status', ['pending', 'clarification_requested', 'approved', 'rejected', 'superseded'])
            ->exists();

        return $inPco;
    }

    /**
     * Get list of concerns explicitly assigned to or involving the Student Affairs Office (SAO).
     * Strictly uses structured relationship records under Option A.
     */
    public function assignedConcerns(Request $request)
    {
        $saoDept = Department::where('name', 'like', '%SAO%')
            ->orWhere('name', 'like', '%Student Affairs%')
            ->first();

        $saoDeptId = $saoDept ? $saoDept->id : null;

        $query = Concern::query();

        if ($saoDeptId) {
            $query->where(function ($q) use ($saoDeptId) {
                $q->where('dept_id', $saoDeptId)
                  ->orWhereHas('transferRequests', function ($tr) use ($saoDeptId) {
                      $tr->where('to_dept_id', $saoDeptId)->where('status', 'pending');
                  })
                  ->orWhereHas('collaborations', function ($col) use ($saoDeptId) {
                      $col->where('collaborator_dept_id', $saoDeptId)->whereIn('status', ['pending', 'accepted', 'completed']);
                  })
                  ->orWhereHas('pcoApprovalRequests', function ($pco) use ($saoDeptId) {
                      $pco->where('approving_dept_id', $saoDeptId)->whereIn('status', ['pending', 'clarification_requested', 'approved', 'rejected', 'superseded']);
                  });
            });
        } else {
            $query->whereRaw('1 = 0');
        }

        // Optional filtering
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('priority')) {
            $query->whereRaw('COALESCE(effective_priority, priority) = ?', [$request->query('priority')]);
        }
        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $concerns = $query->with([
            'student' => function ($q) {
                $q->select('id', 'name', 'student_id_number', 'email');
            },
            'department:id,name',
            'academicUnit:id,name',
            'priorityOverriddenBy:id,name,role',
            'routingHistory',
        ])
        ->orderByRaw("CASE LOWER(COALESCE(effective_priority, priority, '')) WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 ELSE 4 END ASC")
        ->orderBy('submitted_at', 'desc')
        ->paginate(15);

        $sla = app(\App\Services\ConcernSlaService::class);
        $predictor = app(\App\Services\ResolutionPredictionService::class);
        $dataset = $predictor->getCleanHistoricalDataset();

        // Mask student identity if anonymous
        $concerns->getCollection()->transform(function ($concern) use ($sla, $predictor, $dataset) {
            if ($concern->is_anonymous && $concern->student) {
                $concern->student->name = 'Anonymous Student';
                $concern->student->student_id_number = '********';
                $concern->student->email = 'anonymous@scms.local';
            }
            $concern->sla = $sla->describe($concern);
            $concern->prediction = $predictor->predict($concern, $dataset);
            return $concern;
        });

        return response()->json([
            'concerns' => $concerns,
            'sao_department' => $saoDept,
        ]);
    }

    /**
     * Option A — Strict Individual Concern Access Guard for SAO.
     * SAO can view individual concern details ONLY when:
     * 1. The concern is assigned to the Student Affairs Office (dept_id = SAO department), OR
     * 2. The workflow explicitly involved/assigned SAO in routing history.
     *
     * Otherwise returns HTTP 403 Forbidden.
     */
    public function showConcern(Request $request, int $id)
    {
        $concern = Concern::with(['academicUnit', 'department', 'student'])->find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern)) {
            return response()->json([
                'message' => 'Unauthorized. In accordance with strict SAO oversight boundaries (Option A), SAO administrative oversight is restricted to institution-wide aggregate monitoring. Individual concern details and internal communications may only be viewed when the concern is explicitly assigned to the Student Affairs Office.',
            ], 403);
        }

        // If assigned to SAO, load routing, CAD actors, and messages
        $concern->load([
            'routingHistory.performer',
            'priorityEscalations',
            'priorityOverriddenBy:id,name,role',
            'cadSubmittedBy:id,name,email',
            'cadDecisionBy:id,name,email',
            'messages.sender:id,name,role',
        ]);

        // Mask student identity if anonymous
        if ($concern->is_anonymous && $concern->student) {
            $concern->student->name = 'Anonymous Student';
            $concern->student->student_id_number = '********';
            $concern->student->email = 'anonymous@scms.local';
        }

        // Resolution-target status and historical prediction (only reached for SAO-authorized concerns)
        $concern->sla = app(\App\Services\ConcernSlaService::class)->describe($concern);
        $concern->prediction = app(\App\Services\ResolutionPredictionService::class)->predict($concern);
        $concern->coordination = InterdepartmentalCoordinationController::buildCoordinationPayload($request->user(), $concern);
        if (in_array($concern->coordination['access_mode'] ?? null, ['pending_transfer_target', 'pending_collaborator'], true)) {
            $concern->setRelation('messages', collect());
            $concern->attachments = [];
        }

        return response()->json([
            'concern' => $concern,
        ]);
    }

    /**
     * Reply to an assigned concern (send a message as SAO).
     */
    public function reply(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern)) {
            return response()->json([
                'message' => 'Unauthorized action for this concern.',
            ], 403);
        }

        if (!InterdepartmentalCoordinationController::isPrimaryOwner($request->user(), $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may send student-facing replies. Collaborating or approving departments must use the Internal Department Channel.',
            ], 403);
        }

        $validated = $request->validate([
            'body' => 'required|string',
            'is_internal' => 'boolean',
        ]);

        $message = Message::create([
            'concern_id'  => $concern->concern_id,
            'sender_id'   => $request->user()->id,
            'body'        => $validated['body'],
            'is_internal' => $validated['is_internal'] ?? false,
        ]);

        if ($concern->status === 'pending') {
            $concern->update([
                'status'       => 'in_progress',
                'last_updated' => now(),
            ]);
        } else {
            $concern->update(['last_updated' => now()]);
        }

        try {
            \App\Notifications\ConcernWorkflowNotification::sendNewMessageNotification(
                $concern,
                $message,
                $request->user()
            );
        } catch (\Throwable $ne) {
            \Illuminate\Support\Facades\Log::warning('Failed sending SAO reply notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => 'Message sent successfully.',
            'data'    => $message->load('sender:id,name,role'),
        ], 201);
    }

    /**
     * Update the workflow status of an SAO-assigned concern (Primary Responsible Office only).
     * Preserves Option A scoping, CAD approval requirements, and PCO approval requirements.
     */
    public function updateStatus(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern)) {
            return response()->json([
                'message' => 'Unauthorized. In accordance with strict SAO oversight boundaries (Option A), SAO may only update status on concerns assigned to the Student Affairs Office.',
            ], 403);
        }

        $user = $request->user();
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may update the workflow status of this concern.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,resolved',
            'notes'  => 'nullable|string|max:2000',
        ]);

        if ($validated['status'] === 'resolved') {
            return $this->resolve($request, $id);
        }

        if (!in_array($concern->status, ['pending', 'in_progress', 'returned'], true)) {
            return response()->json([
                'message' => "This concern's status cannot be changed to '{$validated['status']}' from its current status ('{$concern->status}').",
            ], 422);
        }

        $oldStatus = $concern->status;
        $concern->update([
            'status'       => $validated['status'],
            'last_updated' => now(),
        ]);

        $statusLabel = str_replace('_', ' ', $validated['status']);
        $notesText = "Status updated from '" . str_replace('_', ' ', (string) $oldStatus) . "' to '{$statusLabel}' by Student Affairs Office (SAO).";
        if (!empty($validated['notes'])) {
            $notesText .= ' Notes: ' . trim($validated['notes']);
        }

        ConcernRouting::create([
            'concern_id'   => $concern->concern_id,
            'action'       => 'status_changed',
            'performed_by' => $user->id,
            'notes'        => $notesText,
        ]);

        return response()->json([
            'message' => 'Concern status updated successfully.',
            'concern' => $this->loadAuthorizedSaoConcern($user, $concern),
        ]);
    }

    /**
     * Resolve an SAO-assigned concern (Primary Responsible Office only).
     * Enforces:
     * 1. Option A SAO scope & Primary Responsible Office ownership.
     * 2. Valid resolvable status ('pending', 'in_progress', 'approved', 'returned').
     * 3. Mandatory CAD approval completion when CAD workflow has been initiated.
     * 4. Mandatory PCO work authorization completion when a PCO approval request is active.
     * 5. Required resolution remarks/summary logged to the workflow routing timeline.
     * 6. Student resolution notification and collaboration/transfer cleanup.
     */
    public function resolve(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern)) {
            return response()->json([
                'message' => 'Unauthorized. In accordance with strict SAO oversight boundaries (Option A), SAO may only resolve concerns assigned to the Student Affairs Office.',
            ], 403);
        }

        $user = $request->user();
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may resolve this concern.',
            ], 403);
        }

        if (!in_array($concern->status, ['pending', 'in_progress', 'approved', 'returned'], true)) {
            return response()->json([
                'message' => "This concern cannot be resolved from its current status ('{$concern->status}').",
            ], 422);
        }

        if (!empty($concern->cad_status) && $concern->cad_status !== 'approved') {
            return response()->json([
                'message'    => "Cannot resolve concern while CAD administrative approval is '{$concern->cad_status}'. Complete the mandatory CAD approval workflow and upload the signed CAD determination before resolving this concern.",
                'cad_status' => $concern->cad_status,
            ], 422);
        }

        if ($blockingPco = InterdepartmentalCoordinationController::hasBlockingPcoApproval($concern)) {
            return response()->json([
                'message'             => "Cannot resolve concern while PCO Department Approval from {$blockingPco->approving_office_name} is '{$blockingPco->status}'. Formal departmental approval must be granted before work requiring authorization can be completed.",
                'pco_approval_status' => $blockingPco->status,
            ], 422);
        }

        $rawNotes = $request->input('notes') ?? $request->input('resolution_notes') ?? $request->input('remarks');
        $request->merge([
            'notes' => is_string($rawNotes) ? trim($rawNotes) : $rawNotes,
        ]);

        $validated = $request->validate([
            'notes' => 'required|string|min:5|max:2000',
        ], [
            'notes.required' => 'Resolution remarks or a resolution summary is required to resolve an assigned concern.',
            'notes.min'      => 'Resolution remarks must be at least 5 characters.',
        ]);

        $resolutionNotes = trim($validated['notes']);

        $concern->update([
            'status'       => 'resolved',
            'resolved_at'  => now(),
            'last_updated' => now(),
        ]);

        // Close out any remaining pending transfer requests or active collaborations on resolution
        \App\Models\ConcernTransferRequest::where('concern_id', $concern->concern_id)
            ->where('status', 'pending')
            ->update([
                'status'          => 'cancelled',
                'decided_by'      => $user->id,
                'decided_by_name' => $user->name,
                'decision_notes'  => 'Concern resolved by Student Affairs Office (SAO).',
                'decided_at'      => now(),
            ]);

        \App\Models\ConcernCollaboration::where('concern_id', $concern->concern_id)
            ->where('status', 'accepted')
            ->update([
                'status'            => 'completed',
                'responded_by'      => $user->id,
                'responded_by_name' => $user->name,
                'response_notes'    => 'Concern resolved by Student Affairs Office (SAO).',
                'completed_at'      => now(),
            ]);

        ConcernRouting::create([
            'concern_id'   => $concern->concern_id,
            'action'       => 'resolved',
            'performed_by' => $user->id,
            'notes'        => $resolutionNotes,
        ]);

        try {
            \App\Jobs\GenerateResolutionSummary::dispatch($concern);
        } catch (\Throwable $je) {
            \Illuminate\Support\Facades\Log::warning('GenerateResolutionSummary dispatch warning: ' . $je->getMessage());
        }

        // Notify student that their concern has been resolved by SAO
        try {
            if ($concern->student) {
                $concern->student->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'Concern Resolved',
                    "Your concern '{$concern->title}' has been resolved by the Student Affairs Office (SAO).",
                    'resolved',
                    $concern->workflow_type ?? 'non_academic',
                    "/student/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            \Illuminate\Support\Facades\Log::warning('Failed sending SAO resolution notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => 'Concern resolved successfully.',
            'concern' => $this->loadAuthorizedSaoConcern($user, $concern),
        ]);
    }

    /**
     * Generate or initiate CAD approval document for an SAO-assigned non-academic concern (Primary Owner only).
     */
    public function generateCadDocument(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern) || !InterdepartmentalCoordinationController::isPrimaryOwner($request->user(), $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may generate CAD approval documents for this concern.',
            ], 403);
        }

        return app(DeptStaffController::class)->generateCadDocument($request, $id);
    }

    /**
     * Get printable CAD approval document metadata for an SAO-assigned concern.
     */
    public function getCadDocument(Request $request, int $id)
    {
        $concern = Concern::with(['student.academicUnit', 'department', 'cadSubmittedBy', 'cadDecisionBy'])->find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern) || !InterdepartmentalCoordinationController::isPrimaryOwner($request->user(), $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may access CAD approval document generation for this concern.',
            ], 403);
        }

        if ($concern->workflow_type === 'academic' || $concern->category === 'academic_units') {
            return response()->json([
                'message' => 'CAD approval workflow applies only to operational and non-academic concerns.',
            ], 422);
        }

        $ref = new \ReflectionMethod(DeptStaffController::class, 'buildCadDocumentPayload');
        $ref->setAccessible(true);
        $payload = $ref->invoke(app(DeptStaffController::class), $concern, $request->user());

        return response()->json([
            'document_data' => $payload,
        ]);
    }

    /**
     * Record physical submission of CAD document for an SAO-assigned concern (Primary Owner only).
     */
    public function recordCadSubmission(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern) || !InterdepartmentalCoordinationController::isPrimaryOwner($request->user(), $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may record physical CAD submission for this concern.',
            ], 403);
        }

        return app(DeptStaffController::class)->recordCadSubmission($request, $id);
    }

    /**
     * Upload signed CAD document and record physical CAD determination for an SAO-assigned concern (Primary Owner only).
     */
    public function uploadCadDecision(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        if (!$this->isAssignedToSao($concern) || !InterdepartmentalCoordinationController::isPrimaryOwner($request->user(), $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible office may record CAD decisions for this concern.',
            ], 403);
        }

        return app(DeptStaffController::class)->uploadCadDecision($request, $id);
    }

    /**
     * Reload an SAO-authorized concern with full detail relations, masking, SLA, prediction, and coordination metadata.
     */
    private function loadAuthorizedSaoConcern(\App\Models\User $user, Concern $concern): Concern
    {
        $fresh = $concern->fresh([
            'academicUnit',
            'department',
            'student',
            'routingHistory.performer',
            'priorityEscalations',
            'priorityOverriddenBy:id,name,role',
            'cadSubmittedBy:id,name,email',
            'cadDecisionBy:id,name,email',
            'messages.sender:id,name,role',
        ]);

        if ($fresh->is_anonymous && $fresh->student) {
            $fresh->student->name = 'Anonymous Student';
            $fresh->student->student_id_number = '********';
            $fresh->student->email = 'anonymous@scms.local';
        }

        $fresh->sla = app(\App\Services\ConcernSlaService::class)->describe($fresh);
        $fresh->prediction = app(\App\Services\ResolutionPredictionService::class)->predict($fresh);
        $fresh->coordination = InterdepartmentalCoordinationController::buildCoordinationPayload($user, $fresh);

        return $fresh;
    }

    /**
     * Override priority for a concern where SAO holds active Option A authorization.
     * Allowed when SAO is the primary owner ('primary'), an active accepted collaborator ('active_collaborator'),
     * or an active designated PCO approver ('pco_approver').
     * Pending transfer previews, pending collaboration invitations, and completed/stale relationships cannot mutate priority.
     */
    public function priorityOverride(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($request->user(), $concern);
        if (!in_array($accessMode, ['primary', 'active_collaborator', 'pco_approver'], true)) {
            return response()->json([
                'message' => 'Unauthorized. SAO priority override requires active Option A authorization on this concern (primary owner, active collaborator, or active PCO approver). Pending previews and historical records do not grant mutation privileges.',
            ], 403);
        }

        $validated = $request->validate([
            'priority' => 'required|in:low,medium,high,critical',
            'reason'   => 'required|string|min:5|max:1000',
        ]);

        $user = $request->user();

        DB::transaction(function () use ($concern, $validated, $user) {
            $oldPriority = $concern->priority;

            $concern->update([
                'priority'                       => $validated['priority'],
                'effective_priority'             => $validated['priority'],
                'is_sla_priority_escalated'      => false,
                'is_critical_sla_escalated'      => false,
                'sla_priority_escalation_reason' => null,
                'sla_priority_escalation_stage'  => null,
                'is_priority_overridden'         => true,
                'priority_override_reason'       => $validated['reason'],
                'priority_overridden_by'         => $user->id,
                'priority_overridden_at'         => now(),
                'last_updated'                   => now(),
            ]);

            ConcernRouting::create([
                'concern_id'   => $concern->concern_id,
                'action'       => 'priority_overridden',
                'performed_by' => $user->id,
                'notes'        => "Priority overridden from '{$oldPriority}' to '{$validated['priority']}'. Reason: {$validated['reason']}",
            ]);
        });

        if ($validated['priority'] === 'critical') {
            try {
                \App\Notifications\ConcernWorkflowNotification::sendCriticalConcernNotification(
                    $concern->fresh(),
                    'SAO Priority Override'
                );
            } catch (\Throwable $ce) {
                \Illuminate\Support\Facades\Log::warning('Critical concern notification failed on SAO override: ' . $ce->getMessage());
            }
        }

        $freshConcern = $concern->fresh([
            'academicUnit',
            'department',
            'priorityOverriddenBy:id,name,role',
            'routingHistory.performer:id,name,role',
        ]);
        $freshConcern->sla = app(\App\Services\ConcernSlaService::class)->describe($freshConcern);
        $freshConcern->prediction = app(\App\Services\ResolutionPredictionService::class)->predict($freshConcern);

        return response()->json([
            'message' => 'Priority overridden successfully.',
            'concern' => $freshConcern,
        ]);
    }

    /**
     * Download or stream signed CAD document for SAO if assigned to SAO (Option A).
     */
    public function downloadCadSignedDocument(Request $request, int $id)
    {
        $concern = Concern::find($id);
        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($request->user(), $concern);
        if (!in_array($accessMode, ['primary', 'active_collaborator', 'completed_collaborator'], true)) {
            return response()->json([
                'message' => 'Unauthorized. In accordance with strict SAO oversight boundaries (Option A), individual concern documents may only be accessed when the concern is explicitly assigned to or actively shared with the Student Affairs Office.',
            ], 403);
        }

        $diskName = config('filesystems.cad_disk', 'local');
        $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
        if (empty($concern->cad_signed_document_path) || !$disk->exists($concern->cad_signed_document_path)) {
            return response()->json(['message' => 'Signed CAD document not found.'], 404);
        }

        $extension = pathinfo($concern->cad_signed_document_path, PATHINFO_EXTENSION) ?: 'pdf';
        $filename = 'CAD_Signed_Document_' . $concern->concern_id . '.' . $extension;

        return $disk->response($concern->cad_signed_document_path, $filename, [
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ], 'inline');
    }

    /**
     * Export SAO authorized concerns as a CSV download.
     * Strictly enforces Option A: exports only concerns assigned to or involving the Student Affairs Office.
     */
    public function exportSaoCsv(Request $request)
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
            'status'    => 'nullable|in:pending,in_progress,escalated,approved,rejected,returned,resolved,closed,withdrawn',
            'priority'  => 'nullable|in:critical,high,medium,low',
            'category'  => 'nullable|string|max:120',
        ]);

        $saoDept = Department::where('name', 'like', '%SAO%')
            ->orWhere('name', 'like', '%Student Affairs%')
            ->first();

        if (!$saoDept) {
            $base = Concern::whereRaw('1 = 0');
        } else {
            $saoDeptId = (int) $saoDept->id;
            $base = Concern::where(function ($q) use ($saoDeptId) {
                $q->where('dept_id', $saoDeptId)
                  ->orWhereHas('collaborations', function ($col) use ($saoDeptId) {
                      $col->where('collaborator_dept_id', $saoDeptId)->whereIn('status', ['accepted', 'completed']);
                  })
                  ->orWhereHas('pcoApprovalRequests', function ($pco) use ($saoDeptId) {
                      $pco->where('approving_dept_id', $saoDeptId)->whereIn('status', ['pending', 'clarification_requested', 'approved', 'rejected', 'superseded']);
                  });
            });
        }

        if (!empty($validated['date_from'])) {
            $base->where('submitted_at', '>=', Carbon::parse($validated['date_from'])->startOfDay());
        }
        if (!empty($validated['date_to'])) {
            $base->where('submitted_at', '<=', Carbon::parse($validated['date_to'])->endOfDay());
        }
        if (!empty($validated['status'])) {
            $base->where('status', $validated['status']);
        }
        if (!empty($validated['priority'])) {
            $base->where('priority', $validated['priority']);
        }
        if (!empty($validated['category'])) {
            $catFilter = $validated['category'];
            $rawAliases = [$catFilter];
            if ($catFilter === 'Academic Concerns') {
                $rawAliases[] = 'academic_units';
            } elseif ($catFilter === 'Operational Departments') {
                $rawAliases[] = 'operational_departments';
            }
            $base->where(function ($q) use ($rawAliases) {
                $q->whereIn('issue_category', $rawAliases)
                  ->orWhereIn('category', $rawAliases);
            });
        }

        $concerns = $base
            ->with(['student:id,name,student_id_number', 'academicUnit', 'department', 'routingHistory'])
            ->orderBy('submitted_at', 'desc')
            ->get();

        return \App\Support\CsvExportHelper::streamConcernsCsv(
            $concerns,
            'sao_assigned_concerns_' . now()->format('Y-m-d') . '.csv'
        );
    }
}
