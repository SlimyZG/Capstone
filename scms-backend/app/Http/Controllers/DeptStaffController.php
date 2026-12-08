<?php

namespace App\Http\Controllers;

use App\Models\Concern;
use App\Models\ConcernCollaboration;
use App\Models\ConcernInternalMessage;
use App\Models\ConcernRouting;
use App\Models\ConcernTransferRequest;
use App\Models\Message;
use App\Models\PcoApprovalRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DeptStaffController extends Controller
{
    /**
     * Helper to scope concerns to the dept_staff user.
     * Fixes AND/OR logic bug: matches user's department OR academic unit.
     */
    private function scopeForStaff($query, User $user)
    {
        return $query->where(function ($q) use ($user) {
            $hasCondition = false;
            if ($user->dept_id) {
                $q->where('dept_id', $user->dept_id);
                $hasCondition = true;
            }
            if ($user->academic_unit_id) {
                $acadClause = function ($sub) use ($user) {
                    $sub->where('academic_unit_id', $user->academic_unit_id)
                        ->where(function ($w) {
                            $w->where('workflow_type', 'academic')
                              ->orWhere(function ($w2) {
                                  $w2->where('category', 'academic_units')
                                     ->whereNull('dept_id');
                              });
                        });
                };

                if ($hasCondition) {
                    $q->orWhere($acadClause);
                } else {
                    $q->where($acadClause);
                }
                $hasCondition = true;
            }
            // Fail-closed: a staff account with no dept or unit assignment
            // cannot match any concern. Using whereRaw('1 = 0') ensures zero
            // records are returned without altering the SQL for assigned staff.
            if (!$hasCondition) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Get the queue of concerns routed to this staff's department or academic unit,
     * plus concerns where this department is an invited/accepted/completed collaborator,
     * a pending transfer target, or a designated PCO approving department.
     */
    public function queue(Request $request)
    {
        $user = $request->user();

        $query = Concern::query();
        $this->scopeForStaffWithCoordination($query, $user);

        $sla = app(\App\Services\ConcernSlaService::class);
        $predictor = app(\App\Services\ResolutionPredictionService::class);
        $dataset = $predictor->getCleanHistoricalDataset();

        $concerns = $query->where('target_type', 'department')
            ->whereIn('status', ['pending', 'in_progress', 'approved', 'rejected', 'returned', 'resolved', 'escalated'])
            ->with(['student' => function ($q) {
                $q->select('id', 'name', 'student_id_number', 'academic_unit_id');
            }, 'academicUnit', 'department', 'routingHistory.performer', 'priorityEscalations'])
            ->orderBy('submitted_at', 'desc')
            ->get()
            ->map(function ($concern) use ($user, $sla, $predictor, $dataset) {
                if ($concern->is_anonymous && $concern->student) {
                    $concern->student->name = 'Anonymous';
                    $concern->student->student_id_number = '********';
                }
                // Read-only resolution-target status, historical prediction, and coordination access mode
                $concern->sla = $sla->describe($concern);
                $concern->prediction = $predictor->predict($concern, $dataset);
                $concern->access_mode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
                $concern->is_primary_owner = $concern->access_mode === 'primary';
                return $concern;
            });

        $userDeptId = InterdepartmentalCoordinationController::resolveUserDeptId($user);
        $userUnitId = $user->academic_unit_id ? (int) $user->academic_unit_id : null;

        $incomingTransfers = $userDeptId
            ? ConcernTransferRequest::where('to_dept_id', $userDeptId)
                ->where('status', 'pending')
                ->with('concern:concern_id,title,priority,status,submitted_at')
                ->orderByDesc('created_at')
                ->get()
            : collect();

        $incomingCollaborations = $userDeptId
            ? ConcernCollaboration::where('collaborator_dept_id', $userDeptId)
                ->whereIn('status', ['pending', 'accepted'])
                ->with('concern:concern_id,title,priority,status,submitted_at')
                ->orderByDesc('created_at')
                ->get()
            : collect();

        $pendingPcoApprovals = PcoApprovalRequest::whereIn('status', ['pending', 'clarification_requested'])
            ->where(function ($q) use ($userDeptId, $userUnitId) {
                $matched = false;
                if ($userDeptId) {
                    $q->where('approving_dept_id', $userDeptId);
                    $matched = true;
                }
                if ($userUnitId) {
                    if ($matched) {
                        $q->orWhere('approving_academic_unit_id', $userUnitId);
                    } else {
                        $q->where('approving_academic_unit_id', $userUnitId);
                        $matched = true;
                    }
                }
                if (!$matched) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->with('concern:concern_id,title,priority,status,submitted_at')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'concerns' => $concerns,
            'incoming_transfers' => $incomingTransfers,
            'incoming_collaborations' => $incomingCollaborations,
            'pending_pco_approvals' => $pendingPcoApprovals,
        ]);
    }

    /**
     * Get overdue and SLA-escalated concerns assigned to this staff member's department or academic unit.
     * Supports filtering by original_priority, effective_priority, status, min_overdue_hours, and escalated_only.
     */
    public function overdueConcerns(Request $request)
    {
        $user = $request->user();
        $sla = app(\App\Services\ConcernSlaService::class);

        $query = Concern::query();
        $this->scopeForStaff($query, $user);

        $unresolved = $query
            ->whereNotIn('status', ['resolved', 'closed', 'rejected', 'withdrawn'])
            ->whereNotNull('submitted_at')
            ->with([
                'student' => fn ($q) => $q->select('id', 'name', 'student_id_number', 'academic_unit_id'),
                'academicUnit:id,name',
                'department:id,name',
                'routingHistory',
                'priorityEscalations',
            ])
            ->orderBy('submitted_at', 'asc')
            ->get();

        $origFilter = strtolower(trim((string) $request->input('original_priority', '')));
        $effFilter = strtolower(trim((string) $request->input('effective_priority', '')));
        $statusFilter = strtolower(trim((string) $request->input('status', '')));
        $minOverdueHours = $request->filled('min_overdue_hours') ? (float) $request->input('min_overdue_hours') : null;
        $escalatedOnly = filter_var($request->input('escalated_only', false), FILTER_VALIDATE_BOOLEAN);

        $items = [];
        foreach ($unresolved as $concern) {
            $slaInfo = $sla->describe($concern);
            if (($slaInfo['overdue_hours'] ?? 0) <= 0) {
                continue;
            }

            $originalPriority = strtolower((string) ($concern->ai_priority ?: $concern->priority ?: 'medium'));
            $effectivePriority = strtolower((string) ($concern->effective_priority ?: $concern->priority ?: 'medium'));

            if ($origFilter !== '' && $originalPriority !== $origFilter) {
                continue;
            }
            if ($effFilter !== '' && $effectivePriority !== $effFilter) {
                continue;
            }
            if ($statusFilter !== '' && strtolower((string) $concern->status) !== $statusFilter) {
                continue;
            }
            if ($minOverdueHours !== null && (float) $slaInfo['overdue_hours'] < $minOverdueHours) {
                continue;
            }
            if ($escalatedOnly && !$concern->is_sla_priority_escalated) {
                continue;
            }

            $items[] = [
                'concern_id'                     => $concern->concern_id,
                'title'                          => $concern->title,
                'status'                         => $concern->status,
                'workflow_type'                  => $concern->workflow_type,
                'original_priority'              => $originalPriority,
                'base_priority'                  => $concern->priority,
                'effective_priority'             => $effectivePriority,
                'effective_priority_label'       => $slaInfo['effective_priority_label'],
                'is_priority_overridden'         => (bool) $concern->is_priority_overridden,
                'is_sla_priority_escalated'      => (bool) $concern->is_sla_priority_escalated,
                'is_critical_sla_escalated'      => (bool) $concern->is_critical_sla_escalated,
                'sla_deadline_at'                => $slaInfo['deadline_at'],
                'overdue_hours'                  => $slaInfo['overdue_hours'],
                'overdue_duration_label'         => $slaInfo['overdue_duration_label'],
                'escalation_stage'               => $concern->sla_priority_escalation_stage,
                'escalation_reason'              => $concern->sla_priority_escalation_reason,
                'escalated_at'                   => $concern->sla_priority_escalated_at?->toIso8601String(),
                'department_name'                => $concern->department?->name,
                'academic_unit_name'             => $concern->academicUnit?->name,
                'is_primary_owner'               => InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern),
                'priority_escalations'           => $concern->priorityEscalations->values(),
            ];
        }

        usort($items, fn ($a, $b) => $b['overdue_hours'] <=> $a['overdue_hours']);

        return response()->json([
            'overdue_concerns' => $items,
            'summary' => [
                'total_overdue'             => count($items),
                'automatically_escalated'   => count(array_filter($items, fn ($i) => $i['is_sla_priority_escalated'])),
                'critical_sla_escalated'    => count(array_filter($items, fn ($i) => $i['is_critical_sla_escalated'])),
            ],
        ]);
    }

    /**
     * Scope query to include primary owned concerns AND active/historical coordination concerns
     * (pending transfer target, pending/accepted/completed collaborator, or PCO approving office).
     */
    private function scopeForStaffWithCoordination($query, User $user)
    {
        return $query->where(function ($outer) use ($user) {
            $this->scopeForStaff($outer, $user);

            $userDeptId = InterdepartmentalCoordinationController::resolveUserDeptId($user);
            $userUnitId = $user->academic_unit_id ? (int) $user->academic_unit_id : null;

            if ($userDeptId) {
                $outer->orWhereHas('transferRequests', function ($tr) use ($userDeptId) {
                    $tr->where('to_dept_id', $userDeptId)->where('status', 'pending');
                });

                $outer->orWhereHas('collaborations', function ($col) use ($userDeptId) {
                    $col->where('collaborator_dept_id', $userDeptId)
                        ->whereIn('status', ['pending', 'accepted', 'completed']);
                });

                $outer->orWhereHas('pcoApprovalRequests', function ($pco) use ($userDeptId) {
                    $pco->where('approving_dept_id', $userDeptId)
                        ->whereIn('status', ['pending', 'clarification_requested', 'approved', 'rejected', 'superseded']);
                });
            }

            if ($userUnitId) {
                $outer->orWhereHas('pcoApprovalRequests', function ($pco) use ($userUnitId) {
                    $pco->where('approving_academic_unit_id', $userUnitId)
                        ->whereIn('status', ['pending', 'clarification_requested', 'approved', 'rejected', 'superseded']);
                });
            }
        });
    }

    /**
     * Reply to a concern (send a message to the student — Primary Owner only).
     */
    public function reply(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may send student-facing replies. Collaborating or approving departments must use the Internal Department Channel.',
            ], 403);
        }

        $validated = $request->validate([
            'body' => 'required|string',
            'is_internal' => 'boolean',
        ]);

        $message = Message::create([
            'concern_id' => $concern->concern_id,
            'sender_id' => $user->id,
            'body' => $validated['body'],
            'is_internal' => $validated['is_internal'] ?? false,
        ]);

        // Update status to in_progress if still pending
        if ($concern->status === 'pending') {
            $concern->update([
                'status' => 'in_progress',
                'last_updated' => now(),
            ]);
        } else {
            $concern->update(['last_updated' => now()]);
        }

        // Dispatch in-app notifications to authorized concern participants
        \App\Notifications\ConcernWorkflowNotification::sendNewMessageNotification(
            $concern,
            $message,
            $user
        );

        return response()->json([
            'message' => 'Reply sent successfully.',
            'data' => $message->load('sender'),
        ], 201);
    }

    /**
     * Resolve a concern directly (Primary Owner only; blocked if PCO work authorization is pending/rejected).
     */
    public function resolve(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may resolve this concern.',
            ], 403);
        }

        if (!in_array($concern->status, ['pending', 'in_progress', 'approved', 'returned'], true)) {
            return response()->json([
                'message' => 'This concern cannot be resolved from its current status (' . $concern->status . ').',
            ], 422);
        }

        if (!empty($concern->cad_status) && $concern->cad_status !== 'approved') {
            return response()->json([
                'message' => "Cannot resolve concern while CAD administrative approval is '{$concern->cad_status}'. Complete the mandatory CAD approval workflow and upload the signed CAD determination before resolving this concern.",
                'cad_status' => $concern->cad_status,
            ], 422);
        }

        if ($blockingPco = InterdepartmentalCoordinationController::hasBlockingPcoApproval($concern)) {
            return response()->json([
                'message' => "Cannot resolve concern while PCO Department Approval from {$blockingPco->approving_office_name} is '{$blockingPco->status}'. Formal departmental approval must be granted before PCO can perform and complete work requiring authorization.",
                'pco_approval_status' => $blockingPco->status,
            ], 422);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        $concern->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'last_updated' => now(),
        ]);

        // Automatically close out any remaining pending transfer requests or active collaborations on resolution
        ConcernTransferRequest::where('concern_id', $concern->concern_id)
            ->where('status', 'pending')
            ->update([
                'status' => 'cancelled',
                'decided_by' => $user->id,
                'decided_by_name' => $user->name,
                'decision_notes' => 'Concern resolved by primary department.',
                'decided_at' => now(),
            ]);

        ConcernCollaboration::where('concern_id', $concern->concern_id)
            ->where('status', 'accepted')
            ->update([
                'status' => 'completed',
                'responded_by' => $user->id,
                'responded_by_name' => $user->name,
                'response_notes' => 'Concern resolved by primary department.',
                'completed_at' => now(),
            ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'resolved',
            'performed_by' => $user->id,
            'notes' => $validated['notes'] ?? 'Resolved by department staff.',
        ]);

        \App\Jobs\GenerateResolutionSummary::dispatch($concern);

        // Notify student that their concern has been resolved
        try {
            if ($concern->student) {
                $concern->student->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'Concern Resolved',
                    "Your concern '{$concern->title}' has been resolved by the department staff.",
                    'resolved',
                    $concern->workflow_type ?? 'academic',
                    "/student/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            \Illuminate\Support\Facades\Log::warning('Failed sending resolution notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => 'Concern resolved successfully.',
            'concern' => $concern->fresh(['academicUnit', 'department']),
        ]);
    }

    /**
     * Update the status of a concern (pending, in_progress, resolved — Primary Owner only).
     */
    public function updateStatus(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may update the concern status.',
            ], 403);
        }

        if (!in_array($concern->status, ['pending', 'in_progress', 'approved', 'returned'], true)) {
            return response()->json([
                'message' => 'This concern status cannot be updated from its current status (' . $concern->status . ').',
            ], 422);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,resolved',
            'notes' => 'nullable|string',
        ]);

        if ($validated['status'] === 'resolved' && !empty($concern->cad_status) && $concern->cad_status !== 'approved') {
            return response()->json([
                'message' => "Cannot resolve concern while CAD administrative approval is '{$concern->cad_status}'. Complete the mandatory CAD approval workflow and upload the signed CAD determination before resolving this concern.",
                'cad_status' => $concern->cad_status,
            ], 422);
        }

        if ($validated['status'] === 'resolved' && ($blockingPco = InterdepartmentalCoordinationController::hasBlockingPcoApproval($concern))) {
            return response()->json([
                'message' => "Cannot resolve concern while PCO Department Approval from {$blockingPco->approving_office_name} is '{$blockingPco->status}'. Formal departmental approval must be granted first.",
                'pco_approval_status' => $blockingPco->status,
            ], 422);
        }

        $updateData = [
            'status' => $validated['status'],
            'last_updated' => now(),
        ];
        
        if ($validated['status'] === 'resolved') {
            $updateData['resolved_at'] = now();
        }

        $concern->update($updateData);

        $notesText = 'Status changed to ' . str_replace('_', ' ', $validated['status']) . '.';
        if (!empty($validated['notes'])) {
            $notesText .= ' Notes: ' . $validated['notes'];
        }

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'status_changed',
            'performed_by' => $user->id,
            'notes' => $notesText,
        ]);

        if ($validated['status'] === 'resolved') {
            \App\Jobs\GenerateResolutionSummary::dispatch($concern);
        }

        return response()->json([
            'message' => 'Concern status updated successfully.',
            'concern' => $concern->fresh(['academicUnit', 'department']),
        ]);
    }

    /**
     * Escalate a concern (for Academic: to Dean; or standard escalation — Primary Owner only).
     */
    public function escalate(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may escalate this concern.',
            ], 403);
        }

        if (!in_array($concern->status, ['pending', 'in_progress', 'returned'], true)) {
            return response()->json([
                'message' => 'This concern cannot be escalated from its current status.',
            ], 422);
        }

        if ($blockingPco = InterdepartmentalCoordinationController::hasBlockingPcoApproval($concern)) {
            return response()->json([
                'message' => "Cannot escalate concern while PCO Department Approval from {$blockingPco->approving_office_name} is '{$blockingPco->status}'.",
                'pco_approval_status' => $blockingPco->status,
            ], 422);
        }

        $validated = $request->validate([
            'notes' => 'nullable|string',
        ]);

        $isAcademic = ($concern->workflow_type === 'academic' || $concern->category === 'academic_units');
        $action = $isAcademic ? 'forwarded_to_dean' : 'escalated_to_dean';
        $note = $validated['notes'] ?? ($isAcademic ? 'Reviewed by Chairperson/Dept Staff and forwarded to Dean.' : 'Escalated to Dean for review.');

        $concern->update([
            'status' => 'escalated',
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => $action,
            'performed_by' => $user->id,
            'notes' => $note,
        ]);

        // Notify Dean and Student about the escalation/forwarding
        try {
            $dean = \App\Models\User::where('role', 'dean')
                ->where('academic_unit_id', $concern->academic_unit_id)
                ->first();
            if ($dean) {
                $dean->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'Academic Concern Forwarded to Dean',
                    "Concern '{$concern->title}' has been reviewed by department staff and forwarded to your office.",
                    'forwarded_to_dean',
                    $concern->workflow_type ?? 'academic',
                    "/dean/concerns/{$concern->concern_id}"
                ));
            }

            if ($concern->student) {
                $concern->student->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'Concern Forwarded to Dean',
                    "Your concern '{$concern->title}' has been reviewed by department staff and forwarded to the Dean.",
                    'forwarded_to_dean',
                    $concern->workflow_type ?? 'academic',
                    "/student/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            \Illuminate\Support\Facades\Log::warning('Failed sending dean forward notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => $isAcademic ? 'Concern forwarded to Dean successfully.' : 'Concern escalated to Dean successfully.',
            'concern' => $concern->fresh(['academicUnit', 'department']),
        ]);
    }

    /**
     * Legacy forward Non-Academic concern to CAD.
     * Direct automated forwarding has been disabled in favor of the conditional physical document workflow.
     */
    public function forwardToCad(Request $request, int $id)
    {
        return response()->json([
            'message' => 'Direct automated forwarding to CAD is disabled. Non-academic concerns requiring CAD approval must use the conditional physical document workflow (generate document, record physical submission, and upload signed determination).',
        ], 410);
    }

    /**
     * Transfer a concern to a different department.
     * Direct unilateral ownership updates are disabled; all operational transfers must go through
     * the handshake transfer lifecycle (initiateTransfer -> acceptTransfer).
     */
    public function transfer(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        if (!InterdepartmentalCoordinationController::isPrimaryOwner($user, $concern)) {
            return response()->json([
                'message' => 'Unauthorized. Only the current primary owner department may initiate a concern transfer.',
            ], 403);
        }

        // Delegate valid handshake transfer payloads to InterdepartmentalCoordinationController@initiateTransfer
        if ($request->filled('to_dept_id') && $request->filled('transfer_reason') && $request->filled('handoff_summary')) {
            return app(InterdepartmentalCoordinationController::class)->initiateTransfer($request, $id);
        }

        return response()->json([
            'message' => 'Direct unilateral concern transfers are disabled. All department transfers must use the handshake transfer workflow (to_dept_id, transfer_reason, and handoff_summary) and require explicit acceptance by the receiving department before ownership changes.',
            'errors' => [
                'to_dept_id' => ['The receiving department (to_dept_id), transfer_reason, and handoff_summary are required for handshake transfers.'],
            ],
        ], 422);
    }

    /**
     * Get a specific concern's full details for authorized department staff.
     * Supports primary owners, collaborators, PCO approving departments, and limited preview for pending transfer targets.
     */
    public function show(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::with([
            'academicUnit',
            'department',
            'cadSubmittedBy:id,name,email',
            'cadDecisionBy:id,name,email',
            'routingHistory.performer',
            'messages.sender',
            'student' => function ($q) {
                $q->select('id', 'name', 'student_id_number', 'academic_unit_id', 'email');
            }
        ])->find($id);

        if (!$concern) {
            return response()->json(['message' => 'Concern not found.'], 404);
        }

        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
        if (!$accessMode) {
            return response()->json([
                'message' => 'Concern not found in your department queue.',
            ], 404);
        }

        if ($concern->is_anonymous && $concern->student) {
            $concern->student->name = 'Anonymous';
            $concern->student->student_id_number = '********';
            $concern->student->email = 'anonymous@university.edu';
        }

        // Pending transfer targets and pending collaborators receive LIMITED preview + handoff/invitation context only
        if (in_array($accessMode, ['pending_transfer_target', 'pending_collaborator'], true)) {
            $concern->setRelation('messages', collect());
            $concern->attachments = [];
        }

        $concern->sla = app(\App\Services\ConcernSlaService::class)->describe($concern);
        $concern->prediction = app(\App\Services\ResolutionPredictionService::class)->predict($concern);
        $concern->coordination = InterdepartmentalCoordinationController::buildCoordinationPayload($user, $concern);

        return response()->json([
            'concern' => $concern,
        ]);
    }

    /**
     * Get messages for a specific concern (Student-facing thread).
     * Hidden from pending transfer targets until they accept the transfer.
     */
    public function getMessages(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);

        if (!in_array($accessMode, ['primary', 'active_collaborator', 'completed_collaborator', 'pco_approver', 'pco_approver_readonly'], true)) {
            return response()->json([
                'message' => 'Unauthorized. Pending transfer targets and pending collaborators only receive limited preview context until accepted.',
            ], 403);
        }

        $messages = Message::where('concern_id', $concern->concern_id)
            ->with('sender:id,name,role')
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'messages' => $messages,
        ]);
    }

    // ── Staff Reports ─────────────────────────────────────────────────────────

    /**
     * Return concern-management report data for department staff.
     * Strictly scoped to the staff member's assigned department / academic unit.
     */
    public function getReport(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
            'status'    => 'nullable|in:pending,in_progress,escalated,approved,rejected,returned,resolved,closed,withdrawn',
            'priority'  => 'nullable|in:critical,high,medium,low',
            'category'  => 'nullable|string|max:120',
        ]);

        $scopeBase = Concern::query();
        $this->scopeForStaff($scopeBase, $user);

        // Available categories in staff's scope for filter dropdown
        $availableCategories = (clone $scopeBase)
            ->select(\Illuminate\Support\Facades\DB::raw("COALESCE(NULLIF(TRIM(issue_category), ''), NULLIF(TRIM(category), '')) as cat"))
            ->whereRaw("COALESCE(NULLIF(TRIM(issue_category), ''), NULLIF(TRIM(category), '')) IS NOT NULL")
            ->distinct()
            ->pluck('cat')
            ->filter()
            ->map(fn ($cat) => match ($cat) {
                'academic_units'          => 'Academic Concerns',
                'operational_departments' => 'Operational Departments',
                default                   => $cat,
            })
            ->unique()
            ->values();

        $base = clone $scopeBase;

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
            $base->whereRaw('COALESCE(effective_priority, priority) = ?', [$validated['priority']]);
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

        $unresolvedStatuses = ['pending', 'in_progress', 'escalated', 'approved', 'returned'];

        $totalConcerns   = (clone $base)->count();
        $pendingCount    = (clone $base)->whereIn('status', ['pending', 'in_progress'])->count();
        $unresolvedCount = (clone $base)->whereIn('status', $unresolvedStatuses)->count();
        $resolvedCount   = (clone $base)->where('status', 'resolved')->count();
        $escalatedCount  = (clone $base)->where('status', 'escalated')->count();
        $criticalCount   = (clone $base)->whereRaw("COALESCE(effective_priority, priority) = 'critical'")->count();
        $highCount       = (clone $base)->whereRaw("COALESCE(effective_priority, priority) = 'high'")->count();

        $criticalUnresolvedCount = (clone $base)
            ->whereRaw("COALESCE(effective_priority, priority) = 'critical'")
            ->whereIn('status', $unresolvedStatuses)
            ->count();
        $highUnresolvedCount = (clone $base)
            ->whereRaw("COALESCE(effective_priority, priority) = 'high'")
            ->whereIn('status', $unresolvedStatuses)
            ->count();

        $resolutionRate = $totalConcerns > 0
            ? round(($resolvedCount / $totalConcerns) * 100, 1)
            : 0;

        // SLA evaluation across open concerns in filtered scope
        $slaService = app(\App\Services\ConcernSlaService::class);
        $openConcernsForSla = (clone $base)
            ->whereIn('status', $unresolvedStatuses)
            ->with(['routingHistory', 'student:id,name,student_id_number', 'academicUnit:id,name', 'department:id,name'])
            ->orderBy('submitted_at', 'asc')
            ->get();

        $overdueCount      = 0;
        $approachingCount  = 0;
        $followupSentCount = 0;
        $attentionItems    = [];

        foreach ($openConcernsForSla as $openConcern) {
            $slaDesc = $slaService->describe($openConcern);
            $state   = $slaDesc['state'] ?? 'normal';
            if ($state === 'overdue') {
                $overdueCount++;
            } elseif ($state === 'followup_sent') {
                $followupSentCount++;
                $approachingCount++;
            } elseif ($state === 'approaching') {
                $approachingCount++;
            }

            $effPriority = $openConcern->resolvedEffectivePriority();
            $reasons = [];
            if ($effPriority === 'critical') {
                $reasons[] = $openConcern->is_critical_sla_escalated ? 'Critical – SLA Escalated' : 'Critical Priority';
            } elseif ($effPriority === 'high') {
                $reasons[] = $openConcern->is_sla_priority_escalated ? 'High Priority (SLA Escalated)' : 'High Priority';
            }
            if ($state === 'overdue') {
                $reasons[] = 'Overdue Target';
            } elseif ($state === 'followup_sent' || $state === 'approaching') {
                $reasons[] = 'Approaching Target (≥75%)';
            }
            if ($openConcern->status === 'escalated') {
                $reasons[] = 'Escalated';
            }

            if (!empty($reasons)) {
                $attentionItems[] = [
                    'concern_id'                => $openConcern->concern_id,
                    'title'                     => $openConcern->title,
                    'status'                    => $openConcern->status,
                    'priority'                  => $openConcern->priority,
                    'ai_priority'               => $openConcern->ai_priority,
                    'effective_priority'        => $effPriority,
                    'is_priority_overridden'    => (bool) $openConcern->is_priority_overridden,
                    'is_sla_priority_escalated' => (bool) $openConcern->is_sla_priority_escalated,
                    'is_critical_sla_escalated' => (bool) $openConcern->is_critical_sla_escalated,
                    'category'                  => $openConcern->issue_category ?: ($openConcern->category ?: 'General'),
                    'unit_name'                 => $openConcern->department->name ?? $openConcern->academicUnit->name ?? 'Assigned Unit',
                    'student_name'              => $openConcern->is_anonymous ? 'Anonymous' : ($openConcern->student->name ?? '—'),
                    'submitted_at'              => $openConcern->submitted_at,
                    'sla_state'                 => $state,
                    'target_hours'              => $slaDesc['target_hours'] ?? null,
                    'elapsed_hours'             => isset($slaDesc['elapsed_seconds']) ? round($slaDesc['elapsed_seconds'] / 3600, 1) : null,
                    'reasons'                   => $reasons,
                    'urgency_rank'              => ($effPriority === 'critical' ? 100 : ($effPriority === 'high' ? 50 : 10))
                        + ($state === 'overdue' ? 80 : ($state === 'followup_sent' ? 30 : 0))
                        + ($openConcern->status === 'escalated' ? 20 : 0),
                ];
            }
        }

        usort($attentionItems, fn ($a, $b) => $b['urgency_rank'] <=> $a['urgency_rank']);
        $attentionItems = array_slice($attentionItems, 0, 10);

        // Previous period comparison (either matching custom date range length or last 30 days vs prior 30 days)
        $periodDays = 30;
        if (!empty($validated['date_from']) && !empty($validated['date_to'])) {
            $currStart = \Carbon\Carbon::parse($validated['date_from'])->startOfDay();
            $currEnd   = \Carbon\Carbon::parse($validated['date_to'])->endOfDay();
            $periodDays = max(1, (int) $currStart->diffInDays($currEnd) + 1);
            $prevEnd   = $currStart->copy()->subSecond();
            $prevStart = $prevEnd->copy()->subDays($periodDays - 1)->startOfDay();
            $periodLabel = 'vs. previous ' . $periodDays . '-day period';
        } else {
            $currEnd   = now()->endOfDay();
            $currStart = now()->subDays(29)->startOfDay();
            $prevEnd   = $currStart->copy()->subSecond();
            $prevStart = $prevEnd->copy()->subDays(29)->startOfDay();
            $periodLabel = 'vs. previous 30 days';
        }

        $prevQuery = clone $scopeBase;
        if (!empty($validated['status'])) {
            $prevQuery->where('status', $validated['status']);
        }
        if (!empty($validated['priority'])) {
            $prevQuery->whereRaw('COALESCE(effective_priority, priority) = ?', [$validated['priority']]);
        }
        if (!empty($validated['category'])) {
            $catFilter = $validated['category'];
            $prevQuery->where(function ($q) use ($catFilter) {
                $q->where('issue_category', $catFilter)->orWhere('category', $catFilter);
            });
        }

        $currWindowQuery = (clone $prevQuery)->whereBetween('submitted_at', [$currStart, $currEnd]);
        $prevWindowQuery = (clone $prevQuery)->whereBetween('submitted_at', [$prevStart, $prevEnd]);

        $currWindowTotal      = (clone $currWindowQuery)->count();
        $prevWindowTotal      = (clone $prevWindowQuery)->count();
        $currWindowResolved   = (clone $currWindowQuery)->where('status', 'resolved')->count();
        $prevWindowResolved   = (clone $prevWindowQuery)->where('status', 'resolved')->count();
        $currWindowUnresolved = (clone $currWindowQuery)->whereIn('status', $unresolvedStatuses)->count();
        $prevWindowUnresolved = (clone $prevWindowQuery)->whereIn('status', $unresolvedStatuses)->count();

        $previousPeriod = [
            'label'             => $periodLabel,
            'current_total'     => $currWindowTotal,
            'previous_total'    => $prevWindowTotal,
            'total_delta'       => $currWindowTotal - $prevWindowTotal,
            'current_resolved'  => $currWindowResolved,
            'previous_resolved' => $prevWindowResolved,
            'resolved_delta'    => $currWindowResolved - $prevWindowResolved,
            'current_unresolved'  => $currWindowUnresolved,
            'previous_unresolved' => $prevWindowUnresolved,
            'unresolved_delta'    => $currWindowUnresolved - $prevWindowUnresolved,
        ];

        $byStatus = (clone $base)
            ->select('status', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $byPriority = (clone $base)
            ->select(\Illuminate\Support\Facades\DB::raw('COALESCE(effective_priority, priority) as eff_priority'), \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('eff_priority')
            ->pluck('count', 'eff_priority');

        $byOriginalPriority = (clone $base)
            ->select(\Illuminate\Support\Facades\DB::raw('COALESCE(ai_priority, priority) as orig_priority'), \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('orig_priority')
            ->pluck('count', 'orig_priority');

        // Category breakdown (issue_category fallback to category, merged by normalized display name)
        $byCategoryRows = (clone $base)
            ->select(
                \Illuminate\Support\Facades\DB::raw("COALESCE(NULLIF(TRIM(issue_category), ''), NULLIF(TRIM(category), ''), 'Uncategorized') as category_label"),
                \Illuminate\Support\Facades\DB::raw('count(*) as count')
            )
            ->groupBy('category_label')
            ->get()
            ->map(function ($row) {
                $label = match ($row->category_label) {
                    'academic_units'          => 'Academic Concerns',
                    'operational_departments' => 'Operational Departments',
                    default                   => $row->category_label,
                };
                return [
                    'category' => $label,
                    'count'    => (int) $row->count,
                ];
            })
            ->groupBy('category')
            ->map(function ($group, $label) use ($totalConcerns) {
                $sum = (int) $group->sum('count');
                return [
                    'category'     => $label,
                    'raw_category' => $label,
                    'count'        => $sum,
                    'percentage'   => $totalConcerns > 0 ? round(($sum / $totalConcerns) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('count')
            ->values();

        // Daily submission trend (preserved for backward compatibility)
        $trendQuery = clone $base;
        if (empty($validated['date_from'])) {
            $trendQuery->where('submitted_at', '>=', now()->subDays(29)->startOfDay());
        }
        $trend = $trendQuery
            ->select(\Illuminate\Support\Facades\DB::raw('DATE(submitted_at) as date'), \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get();

        // Combined Activity Trend: Submitted vs Resolved & Unresolved Backlog Change
        $resolvedTrendQuery = clone $base;
        $resolvedTrendQuery->whereNotNull('resolved_at')->where('status', 'resolved');
        if (empty($validated['date_from'])) {
            $resolvedTrendQuery->where('resolved_at', '>=', now()->subDays(29)->startOfDay());
        }
        $resolvedByDate = $resolvedTrendQuery
            ->select(\Illuminate\Support\Facades\DB::raw('DATE(resolved_at) as date'), \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('date')
            ->pluck('count', 'date');

        $submittedByDate = $trend->pluck('count', 'date');
        $allDates = $submittedByDate->keys()->merge($resolvedByDate->keys())->unique()->sort()->values();

        $runningBacklogDelta = 0;
        $periodSubmittedTotal = 0;
        $periodResolvedTotal  = 0;
        $activityTrend = [];

        foreach ($allDates as $d) {
            $subCount = (int) ($submittedByDate[$d] ?? 0);
            $resCount = (int) ($resolvedByDate[$d] ?? 0);
            $netDelta = $subCount - $resCount;
            $runningBacklogDelta += $netDelta;
            $periodSubmittedTotal += $subCount;
            $periodResolvedTotal  += $resCount;

            $activityTrend[] = [
                'date'                      => $d,
                'submitted'                 => $subCount,
                'resolved'                  => $resCount,
                'net_change'                => $netDelta,
                'cumulative_backlog_change' => $runningBacklogDelta,
            ];
        }

        if ($periodSubmittedTotal === 0 && $periodResolvedTotal === 0) {
            $activityExplanation = 'No concern submissions or resolutions were recorded during this reporting window.';
        } elseif ($periodSubmittedTotal > $periodResolvedTotal) {
            $diff = $periodSubmittedTotal - $periodResolvedTotal;
            $activityExplanation = "More concerns were submitted ({$periodSubmittedTotal}) than resolved ({$periodResolvedTotal}) during this period, increasing the unresolved backlog by {$diff}.";
        } elseif ($periodResolvedTotal > $periodSubmittedTotal) {
            $diff = $periodResolvedTotal - $periodSubmittedTotal;
            $activityExplanation = "More concerns were resolved ({$periodResolvedTotal}) than submitted ({$periodSubmittedTotal}) during this period, reducing the unresolved backlog by {$diff}.";
        } else {
            $activityExplanation = "Concern submissions ({$periodSubmittedTotal}) and resolutions ({$periodResolvedTotal}) were balanced during this period, keeping the backlog steady.";
        }

        $user->loadMissing(['department', 'academicUnit']);
        $assignedScopeName = $user->department?->name
            ?? ($user->academicUnit?->name ? $user->academicUnit->name . ' (Academic Unit)' : 'Assigned Department / Unit');

        $concerns = (clone $base)
            ->with(['student:id,name,student_id_number', 'academicUnit', 'department', 'routingHistory'])
            ->orderBy('submitted_at', 'desc')
            ->take(500)
            ->get()
            ->map(function ($c) {
                if ($c->is_anonymous && $c->student) {
                    $c->student->name              = 'Anonymous';
                    $c->student->student_id_number = '********';
                }
                $c->resolution_notes = \App\Support\CsvExportHelper::extractResolutionDetails($c);
                return $c;
            });

        $resolutionAnalytics = app(\App\Services\ResolutionPredictionService::class)->buildAnalytics(
            function (array $row) use ($user, $validated) {
                $matchesScope = false;
                if ($user->dept_id && (int) ($row['dept_id'] ?? 0) === (int) $user->dept_id) {
                    $matchesScope = true;
                }
                if ($user->academic_unit_id && (int) ($row['academic_unit_id'] ?? 0) === (int) $user->academic_unit_id) {
                    $matchesScope = true;
                }
                if (!$matchesScope) {
                    return false;
                }
                if (!empty($validated['priority']) && ($row['priority'] ?? '') !== $validated['priority']) {
                    return false;
                }
                if (!empty($validated['category'])) {
                    $cat = $validated['category'];
                    if (($row['issue_category'] ?? '') !== $cat && ($row['org_category'] ?? '') !== $cat) {
                        return false;
                    }
                }
                return true;
            }
        );

        $medianHours = $resolutionAnalytics['summary']['median_resolution_hours'] ?? null;
        $meanHours   = $resolutionAnalytics['summary']['mean_resolution_hours'] ?? null;
        $sampleSize  = $resolutionAnalytics['summary']['sample_size'] ?? 0;

        // Generate data-backed plain-language insights
        $insights = [];
        if ($totalConcerns === 0) {
            $insights[] = [
                'type' => 'neutral',
                'text' => 'No concerns match the selected filters in your assigned department/unit scope.',
            ];
        } else {
            if ($periodSubmittedTotal > $periodResolvedTotal) {
                $insights[] = [
                    'type' => 'warning',
                    'text' => "Submissions ({$periodSubmittedTotal}) exceeded resolutions ({$periodResolvedTotal}) in the activity window, adding " . ($periodSubmittedTotal - $periodResolvedTotal) . " concern(s) to the active backlog.",
                ];
            } elseif ($periodResolvedTotal > $periodSubmittedTotal && $periodResolvedTotal > 0) {
                $insights[] = [
                    'type' => 'positive',
                    'text' => "Resolutions ({$periodResolvedTotal}) outpaced new submissions ({$periodSubmittedTotal}) in the activity window, reducing the active backlog.",
                ];
            }

            if ($byCategoryRows->isNotEmpty()) {
                $topCat = $byCategoryRows->first();
                $insights[] = [
                    'type' => 'info',
                    'text' => "{$topCat['category']} is the most common category in this report, accounting for {$topCat['count']} of {$totalConcerns} concern(s) ({$topCat['percentage']}%).",
                ];
            }

            if ($criticalUnresolvedCount > 0 || $overdueCount > 0) {
                $insights[] = [
                    'type' => 'critical',
                    'text' => "Immediate attention required: {$criticalUnresolvedCount} critical unresolved concern(s) and {$overdueCount} overdue concern(s) are currently open in your scope.",
                ];
            } else {
                $insights[] = [
                    'type' => 'positive',
                    'text' => 'There are currently 0 critical unresolved concerns and 0 overdue concerns in your assigned scope.',
                ];
            }

            if ($sampleSize > 0 && $medianHours !== null) {
                $caution = $sampleSize < 3 ? ' (limited sample size — interpret with caution)' : '';
                $insights[] = [
                    'type' => 'info',
                    'text' => "Based on {$sampleSize} completed historical case(s), the typical resolution time is {$medianHours}h (average {$meanHours}h){$caution}.",
                ];
            }
        }

        return response()->json([
            'summary' => [
                'total'                   => $totalConcerns,
                'pending'                 => $pendingCount,
                'unresolved'              => $unresolvedCount,
                'resolved'                => $resolvedCount,
                'escalated'               => $escalatedCount,
                'critical'                => $criticalCount,
                'high'                    => $highCount,
                'critical_unresolved'     => $criticalUnresolvedCount,
                'high_unresolved'         => $highUnresolvedCount,
                'overdue'                 => $overdueCount,
                'approaching_deadline'    => $approachingCount,
                'followup_sent'           => $followupSentCount,
                'resolution_rate'         => $resolutionRate,
                'median_resolution_hours' => $medianHours,
                'mean_resolution_hours'   => $meanHours,
                'previous_period'         => $previousPeriod,
            ],
            'by_status'            => $byStatus,
            'by_priority'          => $byPriority,
            'by_original_priority' => $byOriginalPriority,
            'by_category'          => $byCategoryRows,
            'available_categories' => $availableCategories,
            'trend'                => $trend,
            'activity_trend'       => $activityTrend,
            'activity_summary'     => [
                'period_submitted'   => $periodSubmittedTotal,
                'period_resolved'    => $periodResolvedTotal,
                'net_backlog_change' => $periodSubmittedTotal - $periodResolvedTotal,
                'explanation'        => $activityExplanation,
            ],
            'attention_required'   => [
                'critical_unresolved_count' => $criticalUnresolvedCount,
                'high_unresolved_count'     => $highUnresolvedCount,
                'overdue_count'             => $overdueCount,
                'approaching_count'         => $approachingCount,
                'escalated_count'           => $escalatedCount,
                'items'                     => $attentionItems,
            ],
            'sla_summary'          => [
                'enabled'            => $slaService->isEnabled(),
                'targets_hours'      => (array) config('sla.targets_hours', []),
                'followup_threshold' => (float) config('sla.followup_threshold', 0.75),
                'overdue_count'      => $overdueCount,
                'approaching_count'  => $approachingCount,
                'followup_sent_count'=> $followupSentCount,
            ],
            'insights'             => $insights,
            'concerns'             => $concerns,
            'resolution_analytics' => $resolutionAnalytics,
            'report_metadata'      => [
                'institution_name'   => 'University of Cebu Lapu-Lapu and Mandaue',
                'system_name'        => 'Student Concern Management System',
                'report_title'       => 'Department Concern Report',
                'assigned_scope'     => $assignedScopeName,
                'department_name'    => $user->department?->name,
                'academic_unit_name' => $user->academicUnit?->name,
                'generated_by'       => $user->name,
                'generated_by_role'  => 'Department Staff',
            ],
            'generated_at'         => now()->toISOString(),
            'filters_applied'      => array_filter($validated),
        ]);
    }

    /**
     * Export the staff's report as a CSV download.
     */
    public function exportCsv(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
            'status'    => 'nullable|in:pending,in_progress,escalated,approved,rejected,returned,resolved,closed,withdrawn',
            'priority'  => 'nullable|in:critical,high,medium,low',
            'category'  => 'nullable|string|max:120',
        ]);

        $base = Concern::query();
        $this->scopeForStaff($base, $user);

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
            $base->whereRaw('COALESCE(effective_priority, priority) = ?', [$validated['priority']]);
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
            'staff_report_' . now()->format('Y-m-d') . '.csv'
        );
    }

    /**
     * Generate or initiate CAD approval document for non-academic concern.
     */
    public function generateCadDocument(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
        if (!$accessMode) {
            return response()->json(['message' => 'Concern not found in your department scope.'], 404);
        }
        if ($accessMode !== 'primary') {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may generate CAD approval documents.',
            ], 403);
        }

        // CAD approval workflow strictly applies to non-academic / operational concerns
        if ($concern->workflow_type === 'academic' || $concern->category === 'academic_units') {
            return response()->json([
                'message' => 'CAD approval workflow applies only to operational and non-academic concerns.',
            ], 422);
        }

        $validated = $request->validate([
            'department_notes' => 'nullable|string|max:2000',
        ]);

        if ($closed = $this->cadClosedResponse($concern)) {
            return $closed;
        }
        if ($concern->cad_status === 'approved') {
            return response()->json([
                'message' => 'CAD approval has already been recorded for this concern.',
            ], 409);
        }

        $deptNotes = $validated['department_notes'] ?? $concern->cad_department_notes;

        $update = [
            'cad_status' => $concern->cad_status ?: 'awaiting_submission',
            'cad_document_generated_at' => now(),
            'cad_department_notes' => $deptNotes,
            'last_updated' => now(),
        ];

        // Re-generating after a rejected / returned decision starts a fresh physical round.
        // Earlier decisions stay in the audit history (concern_routing).
        if (in_array($concern->cad_status, ['rejected', 'returned'], true)) {
            $update = array_merge($update, [
                'cad_status' => 'awaiting_submission',
                'cad_submitted_at' => null,
                'cad_submitted_by' => null,
                'cad_submission_notes' => null,
                'cad_decision' => null,
                'cad_decision_at' => null,
                'cad_decision_by' => null,
                'cad_decision_notes' => null,
            ]);
        }

        $concern->update($update);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'cad_document_generated',
            'performed_by' => $user->id,
            'notes' => 'Generated official CAD approval request document.' . (!empty($deptNotes) ? ' Department Assessment: ' . $deptNotes : ''),
        ]);

        $freshConcern = $concern->fresh(['student.academicUnit', 'department', 'cadSubmittedBy', 'cadDecisionBy']);

        return response()->json([
            'message' => 'CAD approval document generated successfully.',
            'concern' => $freshConcern,
            'document_data' => $this->buildCadDocumentPayload($freshConcern, $user),
        ]);
    }

    /**
     * Get document metadata and printable structure for CAD Approval.
     */
    public function getCadDocument(Request $request, int $id)
    {
        $user = $request->user();

        $query = Concern::where('concern_id', $id);
        $this->scopeForStaff($query, $user);
        $concern = $query->with(['student.academicUnit', 'department', 'cadSubmittedBy', 'cadDecisionBy'])->firstOrFail();

        if ($concern->workflow_type === 'academic' || $concern->category === 'academic_units') {
            return response()->json([
                'message' => 'CAD approval workflow applies only to operational and non-academic concerns.',
            ], 422);
        }

        return response()->json([
            'document_data' => $this->buildCadDocumentPayload($concern, $user),
        ]);
    }

    /**
     * Record physical submission of document to CAD.
     */
    public function recordCadSubmission(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
        if (!$accessMode) {
            return response()->json(['message' => 'Concern not found in your department scope.'], 404);
        }
        if ($accessMode !== 'primary') {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may generate CAD approval documents.',
            ], 403);
        }

        if ($concern->workflow_type === 'academic' || $concern->category === 'academic_units') {
            return response()->json([
                'message' => 'CAD approval workflow applies only to operational and non-academic concerns.',
            ], 422);
        }

        if ($closed = $this->cadClosedResponse($concern)) {
            return $closed;
        }
        if ($concern->cad_status !== 'awaiting_submission') {
            return response()->json([
                'message' => 'A CAD approval document must be generated before physical submission can be recorded.',
            ], 409);
        }

        $validated = $request->validate([
            'submission_notes' => 'nullable|string|max:1000',
        ]);

        $notes = $validated['submission_notes'] ?? 'Document physically submitted to Campus Administrator for review.';

        $concern->update([
            'cad_status' => 'awaiting_decision',
            'cad_submitted_at' => now(),
            'cad_submitted_by' => $user->id,
            'cad_submission_notes' => $notes,
            'status' => 'in_progress',
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'cad_submitted_physically',
            'performed_by' => $user->id,
            'notes' => $notes,
        ]);

        // In-app notification to student
        try {
            if ($concern->student) {
                $concern->student->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    'Endorsed to Campus Administration',
                    "Your concern '{$concern->title}' has been submitted to the Campus Administrator's Office (CAD) for administrative approval.",
                    'cad_submitted',
                    'non_academic',
                    "/student/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            Log::warning('Failed sending student CAD submission notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => 'Physical submission to CAD recorded successfully.',
            'concern' => $concern->fresh(['academicUnit', 'department', 'cadSubmittedBy', 'cadDecisionBy']),
        ]);
    }

    /**
     * Upload signed CAD document and record physical decision (Approved, Rejected, Returned).
     */
    public function uploadCadDecision(Request $request, int $id)
    {
        $user = $request->user();

        $concern = Concern::findOrFail($id);
        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
        if (!$accessMode) {
            return response()->json(['message' => 'Concern not found in your department scope.'], 404);
        }
        if ($accessMode !== 'primary') {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may generate CAD approval documents.',
            ], 403);
        }

        if ($concern->workflow_type === 'academic' || $concern->category === 'academic_units') {
            return response()->json([
                'message' => 'CAD approval workflow applies only to operational and non-academic concerns.',
            ], 422);
        }

        if ($closed = $this->cadClosedResponse($concern)) {
            return $closed;
        }
        if ($concern->cad_status !== 'awaiting_decision') {
            return response()->json([
                'message' => 'A CAD decision can only be recorded after the document has been physically submitted.',
            ], 409);
        }

        $validated = $request->validate([
            'decision' => 'required|in:approved,rejected,returned',
            'signed_document' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'decision_notes' => 'nullable|string|max:2000',
            'decision_date' => 'nullable|date',
        ]);

        $diskName = config('filesystems.cad_disk', 'local');
        $file = $request->file('signed_document');
        $filename = 'cad_doc_' . $concern->concern_id . '_' . time() . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs("cad_documents/{$concern->concern_id}", $filename, $diskName);

        $decision = $validated['decision'];
        $decisionDate = !empty($validated['decision_date']) ? Carbon::parse($validated['decision_date']) : now();
        $notes = $validated['decision_notes'] ?? null;

        // CAD approval alone does NOT auto-resolve; concern remains in_progress for department staff to finalize.
        // Rejected or returned leaves concern open for departmental handling/revision.
        $newStatus = ($decision === 'returned') ? 'returned' : 'in_progress';

        $concern->update([
            'cad_status' => $decision,
            'cad_decision' => $decision,
            'cad_decision_at' => $decisionDate,
            'cad_decision_by' => $user->id,
            'cad_decision_notes' => $notes,
            'cad_signed_document_path' => $path,
            'status' => $newStatus,
            'last_updated' => now(),
        ]);

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'cad_' . $decision,
            'performed_by' => $user->id,
            'notes' => "CAD Physical Decision: " . strtoupper($decision) . ". Signed document uploaded by " . $user->name . "." . (!empty($notes) ? " Directives/Notes: {$notes}" : ""),
        ]);

        // Student Notification
        try {
            if ($concern->student) {
                $notificationTitles = [
                    'approved' => 'Administrative Approval Granted',
                    'rejected' => 'Campus Administration Decision Recorded',
                    'returned' => 'Concern Returned for Revision',
                ];
                $notificationMessages = [
                    'approved' => "Campus Administration has approved the administrative action for '{$concern->title}'. The department will proceed with implementation.",
                    'rejected' => "Campus Administration has reviewed '{$concern->title}' and rendered a determination. Department staff is assessing next steps.",
                    'returned' => "Your concern '{$concern->title}' has been returned by Campus Administration for additional departmental information.",
                ];

                $concern->student->notify(new \App\Notifications\ConcernWorkflowNotification(
                    $concern->concern_id,
                    $notificationTitles[$decision],
                    $notificationMessages[$decision],
                    'cad_' . $decision,
                    'non_academic',
                    "/student/concerns/{$concern->concern_id}"
                ));
            }
        } catch (\Throwable $ne) {
            Log::warning('Failed sending student CAD decision notification: ' . $ne->getMessage());
        }

        return response()->json([
            'message' => "CAD decision '{$decision}' and signed document recorded successfully.",
            'concern' => $concern->fresh(['academicUnit', 'department', 'cadSubmittedBy', 'cadDecisionBy']),
        ]);
    }

    /**
     * Download or stream the signed CAD document securely.
     * Accessible by authorized department staff only.
     */
    public function downloadCadSignedDocument(Request $request, int $id)
    {
        $user = $request->user();

        // Scope to staff department
        $concern = Concern::findOrFail($id);
        $accessMode = InterdepartmentalCoordinationController::resolveAccessMode($user, $concern);
        if (!$accessMode) {
            return response()->json(['message' => 'Concern not found in your department scope.'], 404);
        }
        if ($accessMode !== 'primary') {
            return response()->json([
                'message' => 'Unauthorized. Only the primary responsible department may generate CAD approval documents.',
            ], 403);
        }

        $diskName = config('filesystems.cad_disk', 'local');
        $disk = Storage::disk($diskName);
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
     * CAD actions must never touch a concern that is already closed out.
     */
    private function cadClosedResponse(Concern $concern)
    {
        if (in_array($concern->status, ['resolved', 'closed', 'withdrawn'], true)) {
            return response()->json([
                'message' => 'This concern is already ' . $concern->status . '; CAD actions are no longer available.',
            ], 409);
        }

        return null;
    }

    /**
     * Build structured printable CAD document payload.
     */
    private function buildCadDocumentPayload(Concern $concern, User $currentUser): array
    {
        $student = $concern->student;
        $yearLevel = $student?->year_level ? "Year " . $student->year_level : "Undergraduate";
        $program = $student?->academicUnit?->name ?? 'General Studies';

        $studentInfo = [
            'name' => $concern->is_anonymous ? 'CONFIDENTIAL (Identity Masked)' : ($student?->name ?? 'N/A'),
            'student_id' => $concern->is_anonymous ? '********' : ($student?->student_id_number ?? 'N/A'),
            'program_unit' => $concern->is_anonymous ? 'Protected Program' : "{$program} ({$yearLevel})",
            'is_anonymous' => (bool) $concern->is_anonymous,
        ];

        return [
            'institution' => [
                'name' => 'UNIVERSITY OF CEBU - LAPU-LAPU AND MANDAUE',
                'campus' => 'Student Concern Management System (SCMS) — Generated Record',
                'office' => "CAMPUS ADMINISTRATOR'S OFFICE (CAD)",
                'form_title' => 'SCMS Administrative Approval Request',
                'provisional_notice' => 'Provisional SCMS-generated routing document pending institutional template confirmation.',
            ],
            'reference_number' => 'REQ-' . date('Y', strtotime($concern->submitted_at ?: 'now')) . '-' . str_pad($concern->concern_id, 4, '0', STR_PAD_LEFT),
            'generated_at' => $concern->cad_document_generated_at ? $concern->cad_document_generated_at->toIso8601String() : now()->toIso8601String(),
            'generated_by_staff' => [
                'id' => $currentUser->id,
                'name' => $currentUser->name,
                'department' => $concern->department?->name ?? 'Department Staff',
            ],
            'student' => $studentInfo,
            'concern' => [
                'concern_id' => $concern->concern_id,
                'title' => $concern->title,
                'description' => $concern->description,
                'category' => $concern->issue_category ?? $concern->category ?? 'Operational Department',
                'subcategory' => $concern->issue_subcategory ?? 'General Concern',
                'priority' => $concern->priority,
                'ai_priority' => $concern->ai_priority,
                'priority_label' => ucfirst($concern->priority ?? 'normal') . ($concern->ai_priority ? " (AI Recommendation: " . ucfirst($concern->ai_priority) . " - Staff Confirmed)" : " (Staff Confirmed)"),
                'submitted_at' => $concern->submitted_at ? $concern->submitted_at->toIso8601String() : null,
                'department_name' => $concern->department?->name ?? 'Operational Department',
            ],
            'department_assessment' => $concern->cad_department_notes ?? 'Administrative approval requested for urgent/critical campus action.',
            'cad_status' => $concern->cad_status ?? 'awaiting_submission',
            'cad_decision' => $concern->cad_decision,
            'cad_decision_notes' => $concern->cad_decision_notes,
        ];
    }
}
