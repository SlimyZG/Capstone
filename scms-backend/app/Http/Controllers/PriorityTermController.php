<?php

namespace App\Http\Controllers;

use App\Models\PriorityTerm;
use App\Models\PriorityTermAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PriorityTermController extends Controller
{
    /**
     * Resolve the authorized scope (scope_type, academic_unit_id, dept_id, scope_label)
     * for the authenticated Dean or Department Staff user.
     *
     * @return array{scope_type: string, academic_unit_id: ?int, dept_id: ?int, scope_label: string}|null
     */
    private function resolveUserScope(User $user): ?array
    {
        if ($user->role === 'dean' && $user->academic_unit_id) {
            $unitName = $user->academicUnit?->name ?? 'Assigned Academic Unit';
            return [
                'scope_type'       => 'academic_unit',
                'academic_unit_id' => (int) $user->academic_unit_id,
                'dept_id'          => null,
                'scope_label'      => $unitName,
            ];
        }

        if ($user->role === 'dept_staff') {
            if ($user->dept_id) {
                $deptName = $user->department?->name ?? 'Assigned Operational Department';
                return [
                    'scope_type'       => 'department',
                    'academic_unit_id' => null,
                    'dept_id'          => (int) $user->dept_id,
                    'scope_label'      => $deptName,
                ];
            }

            if ($user->academic_unit_id) {
                $unitName = $user->academicUnit?->name ?? 'Assigned Academic Unit';
                return [
                    'scope_type'       => 'academic_unit',
                    'academic_unit_id' => (int) $user->academic_unit_id,
                    'dept_id'          => null,
                    'scope_label'      => $unitName,
                ];
            }
        }

        return null;
    }

    /**
     * Check whether a PriorityTerm belongs to the resolved scope.
     */
    private function isTermInScope(PriorityTerm $term, array $scope): bool
    {
        if ($term->scope_type !== $scope['scope_type']) {
            return false;
        }

        if ($scope['scope_type'] === 'academic_unit') {
            return (int) $term->academic_unit_id === (int) $scope['academic_unit_id'];
        }

        return (int) $term->dept_id === (int) $scope['dept_id'];
    }

    /**
     * Record an audit log entry for priority terminology changes.
     */
    private function recordAudit(
        PriorityTerm $term,
        string $action,
        User $actor,
        ?array $oldValues,
        ?array $newValues
    ): void {
        PriorityTermAuditLog::create([
            'priority_term_id'  => $term->id,
            'action'            => $action,
            'performed_by'      => $actor->id,
            'performed_by_name' => $actor->name,
            'performed_by_role' => $actor->role,
            'old_values'        => $oldValues,
            'new_values'        => $newValues,
            'created_at'        => now(),
        ]);
    }

    /**
     * List all priority terms within the authenticated Dean's academic unit
     * or Department Staff member's assigned department/unit, along with recent audit logs.
     */
    public function index(Request $request)
    {
        $user = $request->user()->load(['academicUnit', 'department']);
        $scope = $this->resolveUserScope($user);

        if (!$scope) {
            return response()->json([
                'message' => 'Your account is not assigned to an Academic Unit or Operational Department.',
            ], 403);
        }

        $query = PriorityTerm::with(['creator:id,name,role', 'updater:id,name,role', 'academicUnit:id,name', 'department:id,name'])
            ->where('scope_type', $scope['scope_type']);

        if ($scope['scope_type'] === 'academic_unit') {
            $query->where('academic_unit_id', $scope['academic_unit_id']);
        } else {
            $query->where('dept_id', $scope['dept_id']);
        }

        $terms = $query->orderByDesc('is_active')
            ->orderBy('term')
            ->get();

        $termIds = $terms->pluck('id')->all();
        $auditLogs = empty($termIds)
            ? []
            : PriorityTermAuditLog::with('priorityTerm:id,term')
                ->whereIn('priority_term_id', $termIds)
                ->orderByDesc('created_at')
                ->limit(50)
                ->get();

        return response()->json([
            'scope'      => $scope,
            'terms'      => $terms,
            'audit_logs' => $auditLogs,
            'categories' => PriorityTerm::ALLOWED_CATEGORIES,
            'priorities' => PriorityTerm::ALLOWED_PRIORITIES,
        ]);
    }

    /**
     * Create a new scoped priority term.
     */
    public function store(Request $request)
    {
        $user = $request->user()->load(['academicUnit', 'department']);
        $scope = $this->resolveUserScope($user);

        if (!$scope) {
            return response()->json([
                'message' => 'Your account is not assigned to an Academic Unit or Operational Department.',
            ], 403);
        }

        $validated = $request->validate([
            'term'                 => 'required|string|min:2|max:120',
            'issue_category'       => ['nullable', 'string', Rule::in(PriorityTerm::ALLOWED_CATEGORIES)],
            'recommended_priority' => ['required', 'string', Rule::in(PriorityTerm::ALLOWED_PRIORITIES)],
            'description'          => 'nullable|string|max:500',
            'is_active'            => 'sometimes|boolean',
        ]);

        $cleanTerm = trim(preg_replace('/\s+/', ' ', $validated['term']));
        $normalizedTerm = PriorityTerm::normalizeTerm($cleanTerm);

        // Enforce uniqueness within the user's scope
        $duplicateQuery = PriorityTerm::where('scope_type', $scope['scope_type'])
            ->where('normalized_term', $normalizedTerm);

        if ($scope['scope_type'] === 'academic_unit') {
            $duplicateQuery->where('academic_unit_id', $scope['academic_unit_id']);
        } else {
            $duplicateQuery->where('dept_id', $scope['dept_id']);
        }

        if ($duplicateQuery->exists()) {
            return response()->json([
                'message' => 'This priority term already exists in your assigned scope.',
                'errors'  => [
                    'term' => ['This priority term already exists in your assigned scope.'],
                ],
            ], 422);
        }

        $term = PriorityTerm::create([
            'term'                 => $cleanTerm,
            'normalized_term'      => $normalizedTerm,
            'issue_category'       => $validated['issue_category'] ?? null,
            'recommended_priority' => strtolower($validated['recommended_priority']),
            'description'          => isset($validated['description']) ? trim($validated['description']) : null,
            'scope_type'           => $scope['scope_type'],
            'academic_unit_id'     => $scope['academic_unit_id'],
            'dept_id'              => $scope['dept_id'],
            'is_active'            => $validated['is_active'] ?? true,
            'created_by'           => $user->id,
            'updated_by'           => $user->id,
        ]);

        $this->recordAudit($term, 'created', $user, null, [
            'term'                 => $term->term,
            'issue_category'       => $term->issue_category,
            'recommended_priority' => $term->recommended_priority,
            'description'          => $term->description,
            'is_active'            => $term->is_active,
        ]);

        return response()->json([
            'message' => 'Priority term created successfully.',
            'term'    => $term->load(['creator:id,name,role', 'updater:id,name,role', 'academicUnit:id,name', 'department:id,name']),
        ], 201);
    }

    /**
     * Update an existing priority term within the user's authorized scope.
     */
    public function update(Request $request, int $id)
    {
        $user = $request->user()->load(['academicUnit', 'department']);
        $scope = $this->resolveUserScope($user);

        if (!$scope) {
            return response()->json([
                'message' => 'Your account is not assigned to an Academic Unit or Operational Department.',
            ], 403);
        }

        $term = PriorityTerm::findOrFail($id);

        if (!$this->isTermInScope($term, $scope)) {
            return response()->json([
                'message' => 'You are not authorized to modify priority terms outside your assigned scope.',
            ], 403);
        }

        $validated = $request->validate([
            'term'                 => 'required|string|min:2|max:120',
            'issue_category'       => ['nullable', 'string', Rule::in(PriorityTerm::ALLOWED_CATEGORIES)],
            'recommended_priority' => ['required', 'string', Rule::in(PriorityTerm::ALLOWED_PRIORITIES)],
            'description'          => 'nullable|string|max:500',
            'is_active'            => 'sometimes|boolean',
        ]);

        $cleanTerm = trim(preg_replace('/\s+/', ' ', $validated['term']));
        $normalizedTerm = PriorityTerm::normalizeTerm($cleanTerm);

        $duplicateQuery = PriorityTerm::where('scope_type', $scope['scope_type'])
            ->where('normalized_term', $normalizedTerm)
            ->where('id', '!=', $term->id);

        if ($scope['scope_type'] === 'academic_unit') {
            $duplicateQuery->where('academic_unit_id', $scope['academic_unit_id']);
        } else {
            $duplicateQuery->where('dept_id', $scope['dept_id']);
        }

        if ($duplicateQuery->exists()) {
            return response()->json([
                'message' => 'Another priority term with this exact phrase already exists in your scope.',
                'errors'  => [
                    'term' => ['Another priority term with this exact phrase already exists in your scope.'],
                ],
            ], 422);
        }

        $oldValues = [
            'term'                 => $term->term,
            'issue_category'       => $term->issue_category,
            'recommended_priority' => $term->recommended_priority,
            'description'          => $term->description,
            'is_active'            => $term->is_active,
        ];

        $term->update([
            'term'                 => $cleanTerm,
            'normalized_term'      => $normalizedTerm,
            'issue_category'       => $validated['issue_category'] ?? null,
            'recommended_priority' => strtolower($validated['recommended_priority']),
            'description'          => isset($validated['description']) ? trim($validated['description']) : null,
            'is_active'            => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $term->is_active,
            'updated_by'           => $user->id,
        ]);

        $this->recordAudit($term, 'updated', $user, $oldValues, [
            'term'                 => $term->term,
            'issue_category'       => $term->issue_category,
            'recommended_priority' => $term->recommended_priority,
            'description'          => $term->description,
            'is_active'            => $term->is_active,
        ]);

        return response()->json([
            'message' => 'Priority term updated successfully.',
            'term'    => $term->fresh(['creator:id,name,role', 'updater:id,name,role', 'academicUnit:id,name', 'department:id,name']),
        ]);
    }

    /**
     * Activate or deactivate a priority term within the user's authorized scope.
     */
    public function toggle(Request $request, int $id)
    {
        $user = $request->user()->load(['academicUnit', 'department']);
        $scope = $this->resolveUserScope($user);

        if (!$scope) {
            return response()->json([
                'message' => 'Your account is not assigned to an Academic Unit or Operational Department.',
            ], 403);
        }

        $term = PriorityTerm::findOrFail($id);

        if (!$this->isTermInScope($term, $scope)) {
            return response()->json([
                'message' => 'You are not authorized to modify priority terms outside your assigned scope.',
            ], 403);
        }

        $oldActive = (bool) $term->is_active;
        $newActive = !$oldActive;

        $term->update([
            'is_active'  => $newActive,
            'updated_by' => $user->id,
        ]);

        $action = $newActive ? 'activated' : 'deactivated';
        $this->recordAudit($term, $action, $user, ['is_active' => $oldActive], ['is_active' => $newActive]);

        return response()->json([
            'message' => $newActive ? 'Priority term activated.' : 'Priority term deactivated.',
            'term'    => $term->fresh(['creator:id,name,role', 'updater:id,name,role', 'academicUnit:id,name', 'department:id,name']),
        ]);
    }
}
