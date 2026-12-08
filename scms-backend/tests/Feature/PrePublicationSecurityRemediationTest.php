<?php

namespace Tests\Feature;

use App\Models\AcademicUnit;
use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Department;
use App\Models\RecurringIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrePublicationSecurityRemediationTest extends TestCase
{
    use RefreshDatabase;

    private AcademicUnit $ccsUnit;
    private Department $edpDept;
    private Department $saoDept;
    private User $adminUser;
    private User $saoUser;
    private User $ccsDean;
    private User $edpStaff;
    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ccsUnit = AcademicUnit::create(['name' => 'Computer Studies']);
        $this->edpDept = Department::create(['name' => 'EDP']);
        $this->saoDept = Department::create(['name' => 'SAO']);

        $this->adminUser = User::create([
            'name' => 'System Admin',
            'email' => 'admin.sec@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
        ]);

        $this->saoUser = User::create([
            'name' => 'SAO Officer',
            'email' => 'sao.sec@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'sao',
            'dept_id' => $this->saoDept->id,
        ]);

        $this->ccsDean = User::create([
            'name' => 'CCS Dean',
            'email' => 'dean.sec@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $this->edpStaff = User::create([
            'name' => 'EDP Staff',
            'email' => 'edp.sec@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'dept_id' => $this->edpDept->id,
        ]);

        $this->student = User::create([
            'name' => 'Secret Student Name',
            'email' => 'secret.student@uclm.edu.ph',
            'student_id_number' => '20269991',
            'password' => Hash::make('Password123!'),
            'role' => 'student',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);
    }

    private function makeConcern(array $overrides = []): Concern
    {
        return Concern::create(array_merge([
            'student_id' => $this->student->id,
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => $this->edpDept->id,
            'target_type' => 'department',
            'workflow_type' => 'non_academic',
            'title' => 'Security Remediation Concern',
            'description' => 'Synthetic test concern for pre-publication security audit.',
            'category' => 'edp',
            'status' => 'pending',
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => now()->subHours(2),
            'last_updated' => now()->subHours(2),
        ], $overrides));
    }

    /** Part 3B: Prove PHPUnit runs exclusively against SQLite :memory:, never scms_db. */
    public function test_01_phpunit_database_is_isolated_to_sqlite_in_memory(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    /** Part 2A: Dept Staff cannot bypass CAD approval gate or resolve terminal/escalated concerns. */
    public function test_02_dept_staff_cannot_bypass_cad_approval_gate_via_resolve_or_update_status(): void
    {
        $cadPending = $this->makeConcern([
            'status' => 'in_progress',
            'cad_status' => 'awaiting_decision',
        ]);

        // Blocked on resolve()
        $this->actingAs($this->edpStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$cadPending->concern_id}/resolve")
            ->assertStatus(422)
            ->assertJsonPath('cad_status', 'awaiting_decision');

        // Blocked on updateStatus(resolved)
        $this->actingAs($this->edpStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$cadPending->concern_id}/status", [
                'status' => 'resolved',
            ])
            ->assertStatus(422)
            ->assertJsonPath('cad_status', 'awaiting_decision');

        // Cannot force status update on already-escalated or withdrawn concern
        $escalated = $this->makeConcern(['status' => 'escalated']);
        $this->actingAs($this->edpStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$escalated->concern_id}/status", [
                'status' => 'resolved',
            ])
            ->assertStatus(422);

        // Once CAD is approved, legitimate resolution succeeds
        $cadPending->update(['cad_status' => 'approved']);
        $this->actingAs($this->edpStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$cadPending->concern_id}/resolve")
            ->assertOk()
            ->assertJsonPath('concern.status', 'resolved');
    }

    /** Part 2B: Student routingHistory hides internal priority_overridden and CAD notes while preserving student status updates. */
    public function test_03_student_routing_history_hides_priority_override_and_cad_internal_notes(): void
    {
        $concern = $this->makeConcern();

        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'status_changed',
            'performed_by' => $this->edpStaff->id,
            'notes' => 'Status changed to in progress.',
        ]);
        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'priority_overridden',
            'performed_by' => $this->ccsDean->id,
            'notes' => 'CONFIDENTIAL_OVERRIDE_REASON: internal dean justification',
        ]);
        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'cad_document_generated',
            'performed_by' => $this->edpStaff->id,
            'notes' => 'CONFIDENTIAL_CAD_DEPT_NOTES',
        ]);
        ConcernRouting::create([
            'concern_id' => $concern->concern_id,
            'action' => 'cad_approved',
            'performed_by' => $this->edpStaff->id,
            'notes' => 'CONFIDENTIAL_CAD_DECISION_NOTES',
        ]);

        $res = $this->actingAs($this->student, 'sanctum')
            ->getJson("/api/concerns/{$concern->concern_id}")
            ->assertOk();

        $actions = collect($res->json('concern.routing_history'))->pluck('action')->all();
        $raw = json_encode($res->json('concern.routing_history'));

        $this->assertContains('status_changed', $actions);
        $this->assertNotContains('priority_overridden', $actions);
        $this->assertNotContains('cad_document_generated', $actions);
        $this->assertNotContains('cad_approved', $actions);
        $this->assertStringNotContainsString('CONFIDENTIAL_OVERRIDE_REASON', $raw);
        $this->assertStringNotContainsString('CONFIDENTIAL_CAD_DEPT_NOTES', $raw);
        $this->assertStringNotContainsString('CONFIDENTIAL_CAD_DECISION_NOTES', $raw);
    }

    /** Part 2C: Anonymous student email and PII are masked in Dean inbox and Recurring Incident detail endpoints. */
    public function test_04_anonymous_student_email_and_pii_are_masked_in_dean_inbox_and_recurring_incidents(): void
    {
        $anonDeanConcern = $this->makeConcern([
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'dept_id' => null,
            'target_type' => 'dean',
            'status' => 'pending',
            'is_anonymous' => true,
        ]);

        $deanInbox = $this->actingAs($this->ccsDean, 'sanctum')
            ->getJson('/api/dean/inbox')
            ->assertOk();

        $directItem = collect($deanInbox->json('direct'))->firstWhere('concern_id', $anonDeanConcern->concern_id);
        $this->assertNotNull($directItem);
        $this->assertSame('Anonymous', $directItem['student']['name']);
        $this->assertSame('********', $directItem['student']['student_id_number']);
        $this->assertNull($directItem['student']['email']);

        // Recurring incident (academic for Dean, non-academic for Dept Staff)
        $acadIncident = RecurringIncident::create([
            'incident_code' => 'RI-2026-8801',
            'title' => 'Academic Recurring Pattern',
            'workflow_type' => 'academic',
            'academic_unit_id' => $this->ccsUnit->id,
            'status' => 'open',
            'priority' => 'high',
            'recurrence_tier' => 'high',
            'unique_students_count' => 10,
            'total_reports_count' => 1,
            'first_reported_at' => now()->subDays(2),
            'latest_reported_at' => now()->subHour(),
        ]);
        $anonDeanConcern->update(['recurring_incident_id' => $acadIncident->id]);

        $deanIncRes = $this->actingAs($this->ccsDean, 'sanctum')
            ->getJson("/api/dean/recurring-incidents/{$acadIncident->id}")
            ->assertOk();

        $linkedDean = collect($deanIncRes->json('data.concerns'))->firstWhere('concern_id', $anonDeanConcern->concern_id);
        $this->assertSame('Anonymous', $linkedDean['student']['name']);
        $this->assertSame('********', $linkedDean['student']['student_id_number']);
        $this->assertArrayNotHasKey('email', $linkedDean['student']);

        $edpIncident = RecurringIncident::create([
            'incident_code' => 'RI-2026-8802',
            'title' => 'EDP Recurring Pattern',
            'workflow_type' => 'non_academic',
            'dept_id' => $this->edpDept->id,
            'status' => 'open',
            'priority' => 'high',
            'recurrence_tier' => 'high',
            'unique_students_count' => 10,
            'total_reports_count' => 1,
            'first_reported_at' => now()->subDays(2),
            'latest_reported_at' => now()->subHour(),
        ]);
        $anonEdpConcern = $this->makeConcern([
            'is_anonymous' => true,
            'recurring_incident_id' => $edpIncident->id,
        ]);

        $staffIncRes = $this->actingAs($this->edpStaff, 'sanctum')
            ->getJson("/api/dept-staff/recurring-incidents/{$edpIncident->id}")
            ->assertOk();

        $linkedStaff = collect($staffIncRes->json('data.concerns'))->firstWhere('concern_id', $anonEdpConcern->concern_id);
        $this->assertSame('Anonymous', $linkedStaff['student']['name']);
        $this->assertSame('********', $linkedStaff['student']['student_id_number']);
        $this->assertArrayNotHasKey('email', $linkedStaff['student']);
    }

    /** Part 2D: SAO user management fails closed on unauthorized roles and cannot edit/deactivate students or admins. */
    public function test_05_sao_user_management_enforces_role_boundaries_on_index_deactivate_and_admin_update(): void
    {
        // SaoUserController::index() fails closed on ?role=student or ?role=admin
        $this->actingAs($this->saoUser, 'sanctum')
            ->getJson('/api/sao/users?role=student')
            ->assertOk()
            ->assertJsonCount(0, 'users');

        $this->actingAs($this->saoUser, 'sanctum')
            ->getJson('/api/sao/users?role=admin')
            ->assertOk()
            ->assertJsonCount(0, 'users');

        // SaoUserController::deactivate() rejects student and admin accounts with 403
        $this->actingAs($this->saoUser, 'sanctum')
            ->postJson("/api/sao/users/{$this->student->id}/deactivate")
            ->assertForbidden();

        $this->actingAs($this->saoUser, 'sanctum')
            ->postJson("/api/sao/users/{$this->adminUser->id}/deactivate")
            ->assertForbidden();

        // AdminController::updateAccount() rejects SAO modifying a student account
        $this->actingAs($this->saoUser, 'sanctum')
            ->putJson("/api/admin/users/{$this->student->id}", [
                'name' => 'Tampered Student Name',
            ])
            ->assertForbidden();

        // Legitimate SAO update of a Dean account still succeeds
        $this->actingAs($this->saoUser, 'sanctum')
            ->putJson("/api/admin/users/{$this->ccsDean->id}", [
                'name' => 'Updated CCS Dean',
            ])
            ->assertOk();
    }

    /** Part 2E: SAO sentiment analytics enforces Option A without free-text routingHistory leaks. */
    public function test_06_sao_sentiment_analytics_enforces_option_a_without_free_text_routing_leak(): void
    {
        $unrelatedEdp = $this->makeConcern([
            'dept_id' => $this->edpDept->id,
            'title' => 'Private Unrelated EDP Critical Ticket',
            'priority' => 'critical',
            'effective_priority' => 'critical',
            'sentiment_label' => 'urgent',
            'sentiment_score' => -0.9,
        ]);

        ConcernRouting::create([
            'concern_id' => $unrelatedEdp->concern_id,
            'action' => 'status_changed',
            'performed_by' => $this->edpStaff->id,
            'notes' => 'Staff note mentioning SAO and Student Affairs in passing.',
        ]);

        $saoAssigned = $this->makeConcern([
            'dept_id' => $this->saoDept->id,
            'category' => 'sao',
            'title' => 'Authorized SAO Assigned Critical Ticket',
            'priority' => 'critical',
            'effective_priority' => 'critical',
            'sentiment_label' => 'urgent',
            'sentiment_score' => -0.85,
        ]);

        $res = $this->actingAs($this->saoUser, 'sanctum')
            ->getJson('/api/analytics/sentiment')
            ->assertOk()
            ->assertJsonPath('flagged_summary.total_scope_flagged', 2)
            ->assertJsonPath('flagged_summary.shown_count', 1)
            ->assertJsonPath('flagged_summary.sao_privacy_restricted', true);

        $flaggedIds = collect($res->json('flagged'))->pluck('concern_id')->all();
        $this->assertContains($saoAssigned->concern_id, $flaggedIds);
        $this->assertNotContains($unrelatedEdp->concern_id, $flaggedIds);
    }

    /** Part 2F: Student withdraw() blocks terminal/escalated statuses, and reopen() resets SLA priority escalation fields. */
    public function test_07_student_withdraw_rejects_terminal_states_and_reopen_resets_sla_escalation_fields(): void
    {
        foreach (['resolved', 'rejected', 'escalated'] as $blockedStatus) {
            $blocked = $this->makeConcern(['status' => $blockedStatus]);
            $this->actingAs($this->student, 'sanctum')
                ->postJson("/api/concerns/{$blocked->concern_id}/withdraw")
                ->assertStatus(422);
        }

        // Legitimate pending concern with prior SLA priority escalation can be withdrawn & reopened cleanly
        $openConcern = $this->makeConcern([
            'status' => 'pending',
            'priority' => 'low',
            'effective_priority' => 'critical',
            'is_sla_priority_escalated' => true,
            'is_critical_sla_escalated' => true,
            'sla_priority_escalation_stage' => 'high_to_critical_sla',
        ]);

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/concerns/{$openConcern->concern_id}/withdraw")
            ->assertOk()
            ->assertJsonPath('concern.status', 'withdrawn');

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/concerns/{$openConcern->concern_id}/reopen")
            ->assertOk()
            ->assertJsonPath('concern.status', 'pending');

        $reopened = $openConcern->fresh();
        $this->assertSame('low', $reopened->effective_priority);
        $this->assertFalse($reopened->is_sla_priority_escalated);
        $this->assertFalse($reopened->is_critical_sla_escalated);
        $this->assertNull($reopened->sla_priority_escalation_stage);
    }
}
