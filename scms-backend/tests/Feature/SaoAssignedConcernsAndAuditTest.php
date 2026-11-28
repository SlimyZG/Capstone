<?php

namespace Tests\Feature;

use App\Models\AcademicUnit;
use App\Models\Concern;
use App\Models\ConcernRouting;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Phase 5.1 — SAO Override Interface & Audit History Hardening Test Suite
 *
 * Covers:
 * 1. SAO can see concerns assigned to its department in /api/sao/assigned-concerns.
 * 2. SAO cannot see other departments' concerns in /api/sao/assigned-concerns.
 * 3. SAO can open an authorized individual concern (/api/sao/concerns/{id}).
 * 4. SAO cannot open an unauthorized individual concern from another department (403).
 * 5. SAO can override an authorized concern's priority.
 * 6. SAO cannot override an unassigned concern (403).
 * 7. Non-SAO roles (student, dean, dept_staff, admin) cannot access /api/sao/assigned-concerns (403).
 * 8. Deleting a user preserves their routing history (performed_by becomes null, record remains).
 * 9. Historical actor name is preserved via performed_by_name snapshot after user deletion.
 * 10. ConcernRouting::create automatically snapshots performer's name into performed_by_name.
 */
class SaoAssignedConcernsAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $sao;
    private User $admin;
    private User $dean;
    private User $staff;
    private User $student;
    private AcademicUnit $unit;
    private Department $saoDept;
    private Department $cashierDept;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = AcademicUnit::create(['name' => 'College of Computer Studies']);

        $this->saoDept = Department::create(['name' => 'SAO ( Student Affairs Office )']);
        $this->cashierDept = Department::create(['name' => 'Cashier']);

        $this->sao = User::create([
            'name'     => 'SAO Director',
            'email'    => 'sao@admin.com',
            'password' => Hash::make('password123'),
            'role'     => 'sao',
        ]);

        $this->admin = User::create([
            'name'     => 'System Admin',
            'email'    => 'admin@scms.local',
            'password' => Hash::make('password123'),
            'role'     => 'admin',
        ]);

        $this->dean = User::create([
            'name'             => 'CCS Dean',
            'email'            => 'dean@scms.local',
            'password'         => Hash::make('password123'),
            'role'             => 'dean',
            'academic_unit_id' => $this->unit->id,
        ]);

        $this->staff = User::create([
            'name'     => 'Cashier Staff',
            'email'    => 'staff@scms.local',
            'password' => Hash::make('password123'),
            'role'     => 'dept_staff',
            'dept_id'  => $this->cashierDept->id,
        ]);

        $this->student = User::create([
            'name'              => 'Student User',
            'email'             => 'student@scms.local',
            'student_id_number' => '12345678',
            'password'          => Hash::make('password123'),
            'role'              => 'student',
            'academic_unit_id'  => $this->unit->id,
        ]);
    }

    /** 1. SAO can see concerns assigned to its department in /api/sao/assigned-concerns */
    public function test_sao_can_see_concerns_assigned_to_its_department(): void
    {
        // Concern assigned to SAO
        $saoConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Student Council Election Permit',
            'description'      => 'Need approval for campaign permits',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'ai_priority'      => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)->getJson('/api/sao/assigned-concerns');

        $response->assertStatus(200);
        $concerns = $response->json('concerns.data');
        $this->assertNotEmpty($concerns);
        $this->assertEquals($saoConcern->concern_id, $concerns[0]['concern_id']);
        $this->assertEquals('Student Council Election Permit', $concerns[0]['title']);
    }

    /** 2. SAO cannot see other departments' concerns in /api/sao/assigned-concerns */
    public function test_sao_cannot_see_other_departments_concerns(): void
    {
        // Concern assigned to Cashier
        $cashierConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Tuition Refund Overpayment',
            'description'      => 'Cashier department payment issue',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'medium',
            'ai_priority'      => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)->getJson('/api/sao/assigned-concerns');

        $response->assertStatus(200);
        $concerns = $response->json('concerns.data');
        $ids = array_column($concerns, 'concern_id');
        $this->assertNotContains($cashierConcern->concern_id, $ids);
    }

    /** 3. SAO can open an authorized individual concern */
    public function test_sao_can_open_authorized_individual_concern(): void
    {
        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Club Accreditation',
            'description'      => 'SAO approval required for campus club',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'ai_priority'      => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)->getJson("/api/sao/concerns/{$concern->concern_id}");

        $response->assertStatus(200)
            ->assertJson([
                'concern' => [
                    'concern_id' => $concern->concern_id,
                    'title'      => 'Club Accreditation',
                ],
            ]);
    }

    /** 4. SAO cannot open an unauthorized individual concern from another department (403) */
    public function test_sao_cannot_open_unauthorized_individual_concern(): void
    {
        $cashierConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Cashier Refund',
            'description'      => 'Not assigned to SAO',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)->getJson("/api/sao/concerns/{$cashierConcern->concern_id}");

        $response->assertStatus(403);
    }

    /** 5. SAO can override an authorized concern's priority */
    public function test_sao_can_override_authorized_concern_priority(): void
    {
        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Campus Security Escort Request',
            'description'      => 'Night shift student organization safety concern',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'ai_priority'      => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/priority-override", [
                'priority' => 'critical',
                'reason'   => 'Immediate student night travel security threat.',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Priority overridden successfully.',
                'concern' => [
                    'priority'               => 'critical',
                    'is_priority_overridden' => true,
                    'priority_override_reason' => 'Immediate student night travel security threat.',
                ],
            ]);

        $this->assertDatabaseHas('concerns', [
            'concern_id'             => $concern->concern_id,
            'priority'               => 'critical',
            'is_priority_overridden' => true,
            'priority_overridden_by' => $this->sao->id,
        ]);
    }

    /** 6. SAO cannot override an unassigned concern (403) */
    public function test_sao_cannot_override_unassigned_concern(): void
    {
        $cashierConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Cashier Receipt',
            'description'      => 'Not for SAO',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $response = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$cashierConcern->concern_id}/priority-override", [
                'priority' => 'critical',
                'reason'   => 'Attempted override on non-SAO concern.',
            ]);

        $response->assertStatus(403);
    }

    /** 7. Non-SAO roles cannot access /api/sao/assigned-concerns (403) */
    public function test_non_sao_roles_cannot_access_sao_assigned_concerns(): void
    {
        // Student
        $this->actingAs($this->student)->getJson('/api/sao/assigned-concerns')->assertStatus(403);
        // Dean
        $this->actingAs($this->dean)->getJson('/api/sao/assigned-concerns')->assertStatus(403);
        // Dept Staff
        $this->actingAs($this->staff)->getJson('/api/sao/assigned-concerns')->assertStatus(403);
        // Admin
        $this->actingAs($this->admin)->getJson('/api/sao/assigned-concerns')->assertStatus(403);
    }

    /** 8. Deleting a user preserves their routing history (performed_by becomes null, record remains) */
    public function test_deleting_user_preserves_routing_history_records(): void
    {
        $temporaryStaff = User::create([
            'name'     => 'Temporary Staff Member',
            'email'    => 'temp.staff@scms.local',
            'password' => Hash::make('password123'),
            'role'     => 'dept_staff',
            'dept_id'  => $this->cashierDept->id,
        ]);

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Audit Preservation Test Concern',
            'description'      => 'Testing that routing records survive actor deletion',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'in_progress',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $routing = ConcernRouting::create([
            'concern_id'        => $concern->concern_id,
            'action'            => 'status_changed',
            'performed_by'      => $temporaryStaff->id,
            'performed_by_name' => 'Temporary Staff Member',
            'notes'             => 'Initial investigation started by temporary staff.',
        ]);

        $routingId = $routing->id;

        // Delete the temporary staff user
        $temporaryStaff->delete();

        // The routing record MUST still exist in database
        $this->assertDatabaseHas('concern_routing', [
            'id'                 => $routingId,
            'concern_id'         => $concern->concern_id,
            'performed_by'       => null,
            'performed_by_name'  => 'Temporary Staff Member',
            'notes'              => 'Initial investigation started by temporary staff.',
        ]);
    }

    /** 9. Historical actor name is preserved via performed_by_name snapshot after user deletion */
    public function test_historical_actor_name_is_preserved_via_performed_by_name_snapshot(): void
    {
        $formerOfficer = User::create([
            'name'     => 'Director Jane Doe',
            'email'    => 'jane.doe@scms.local',
            'password' => Hash::make('password123'),
            'role'     => 'sao',
        ]);

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Snapshot Field Integrity Test',
            'description'      => 'Testing snapshot accessor',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $routing = ConcernRouting::create([
            'concern_id'        => $concern->concern_id,
            'action'            => 'priority_overridden',
            'performed_by'      => $formerOfficer->id,
            'performed_by_name' => 'Director Jane Doe',
            'notes'             => "Priority overridden from 'low' to 'critical'.",
        ]);

        // Delete user
        $formerOfficer->delete();

        $freshRouting = ConcernRouting::find($routing->id);
        $this->assertNull($freshRouting->performed_by);
        $this->assertEquals('Director Jane Doe', $freshRouting->performed_by_name);
        $this->assertEquals('Director Jane Doe', $freshRouting->actor_name);
    }

    /** 10. ConcernRouting::create automatically snapshots performer name into performed_by_name */
    public function test_concern_routing_create_automatically_snapshots_performer_name(): void
    {
        $officer = User::create([
            'name'     => 'Active Officer Smith',
            'email'    => 'smith@scms.local',
            'password' => Hash::make('password123'),
            'role'     => 'sao',
        ]);

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Automatic Snapshot Test',
            'description'      => 'Model boot event check',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        // Create without passing performed_by_name explicitly
        $routing = ConcernRouting::create([
            'concern_id'   => $concern->concern_id,
            'action'       => 'approved',
            'performed_by' => $officer->id,
            'notes'        => 'Action taken.',
        ]);

        $this->assertEquals('Active Officer Smith', $routing->performed_by_name);
        $this->assertDatabaseHas('concern_routing', [
            'id'                => $routing->id,
            'performed_by_name' => 'Active Officer Smith',
        ]);
    }

    /** 11. SAO can update status and resolve a concern assigned to SAO when resolution is permitted */
    public function test_sao_can_update_status_and_resolve_assigned_concern_when_permitted(): void
    {
        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Lost School ID Replacement Assistance',
            'description'      => 'Requesting SAO assistance for lost school ID affidavit validation.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        // 1. SAO updates status to in_progress
        $statusRes = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/status", [
                'status' => 'in_progress',
                'notes'  => 'Reviewing student affidavit and ID replacement request.',
            ]);

        $statusRes->assertStatus(200)
            ->assertJsonPath('concern.status', 'in_progress');

        $this->assertDatabaseHas('concern_routing', [
            'concern_id'   => $concern->concern_id,
            'action'       => 'status_changed',
            'performed_by' => $this->sao->id,
        ]);

        // 2. Resolution without required resolution remarks is rejected (422)
        $emptyResolve = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => '',
            ]);
        $emptyResolve->assertStatus(422);
        $this->assertEquals('in_progress', $concern->fresh()->status);

        // 3. SAO resolves the concern with valid resolution remarks
        $resolveRes = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'Verified student affidavit and issued temporary campus pass and ID replacement endorsement.',
            ]);

        $resolveRes->assertStatus(200)
            ->assertJsonPath('message', 'Concern resolved successfully.')
            ->assertJsonPath('concern.status', 'resolved');

        $fresh = $concern->fresh();
        $this->assertEquals('resolved', $fresh->status);
        $this->assertNotNull($fresh->resolved_at);
    }

    /** 12. SAO cannot resolve a concern assigned to an unrelated department or where SAO is not the primary owner */
    public function test_sao_cannot_resolve_concern_assigned_to_unrelated_department_or_non_primary_role(): void
    {
        $cashierConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Tuition Payment Posting Inquiry',
            'description'      => 'Assigned to Cashier, not SAO.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        // Unrelated department -> 403 Forbidden
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$cashierConcern->concern_id}/resolve", [
                'notes' => 'Attempted unauthorized resolution.',
            ])
            ->assertStatus(403);

        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$cashierConcern->concern_id}/status", [
                'status' => 'in_progress',
            ])
            ->assertStatus(403);

        // Even when SAO is an active accepted collaborator on a Cashier concern, SAO cannot resolve it
        \App\Models\ConcernCollaboration::create([
            'concern_id'              => $cashierConcern->concern_id,
            'primary_dept_id'         => $this->cashierDept->id,
            'primary_office_name'     => 'Cashier',
            'collaborator_dept_id'    => $this->saoDept->id,
            'collaborator_office_name'=> $this->saoDept->name,
            'requested_by'            => $this->staff->id,
            'requested_by_name'       => $this->staff->name,
            'collaboration_reason'    => 'Requesting SAO verification of scholarship clearance.',
            'requested_assistance'    => 'Verify student scholarship status.',
            'status'                  => 'accepted',
        ]);

        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$cashierConcern->concern_id}/resolve", [
                'notes' => 'Collaborator attempting primary owner resolution.',
            ])
            ->assertStatus(403);

        $this->assertEquals('pending', $cashierConcern->fresh()->status);
    }

    /** 13. SAO cannot bypass mandatory CAD approval */
    public function test_sao_cannot_bypass_mandatory_cad_approval(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Major Campus Event Security & Budget Authorization',
            'description'      => 'Requires Campus Administrator physical approval before resolution.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'in_progress',
            'priority'         => 'high',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        // 1. SAO initiates CAD approval document
        $genRes = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/cad/generate-document", [
                'department_notes' => 'Requires CAD approval for campus-wide student assembly.',
            ]);
        $genRes->assertStatus(200);
        $this->assertEquals('awaiting_submission', $concern->fresh()->cad_status);

        // 2. Attempting to resolve while cad_status = 'awaiting_submission' is blocked (422)
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'Attempting to resolve before CAD submission.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('cad_status', 'awaiting_submission');

        // Also blocked via /status endpoint with status='resolved'
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/status", [
                'status' => 'resolved',
                'notes'  => 'Attempting to bypass CAD via status update.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('cad_status', 'awaiting_submission');

        // 3. Record physical submission -> cad_status = 'awaiting_decision'; resolution still blocked
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/cad/record-submission", [
                'submission_notes' => 'Delivered to CAD office.',
            ])
            ->assertStatus(200);

        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'Attempting to resolve while awaiting CAD decision.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('cad_status', 'awaiting_decision');

        // 4. Upload signed CAD approval decision -> cad_status = 'approved'
        $signedPdf = \Illuminate\Http\UploadedFile::fake()->create('cad_signed_sao.pdf', 120, 'application/pdf');
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/cad/upload-decision", [
                'decision'        => 'approved',
                'decision_notes'  => 'Approved by Campus Administrator.',
                'signed_document' => $signedPdf,
            ])
            ->assertStatus(200);

        $this->assertEquals('approved', $concern->fresh()->cad_status);

        // 5. Now SAO can finalize and resolve the concern
        $finalResolve = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'CAD approval received and student assembly permit issued by SAO.',
            ]);

        $finalResolve->assertStatus(200)
            ->assertJsonPath('concern.status', 'resolved');
    }

    /** 14. SAO cannot bypass mandatory PCO approval */
    public function test_sao_cannot_bypass_mandatory_pco_approval(): void
    {
        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Student Activity Center Facility Modification',
            'description'      => 'Requires PCO department work approval before completion.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'in_progress',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $pcoReq = \App\Models\PcoApprovalRequest::create([
            'concern_id'               => $concern->concern_id,
            'requesting_dept_id'       => $this->saoDept->id,
            'requesting_office_name'   => $this->saoDept->name,
            'requested_by'             => $this->sao->id,
            'requested_by_name'        => $this->sao->name,
            'approving_dept_id'        => $this->cashierDept->id,
            'approving_office_name'    => 'Cashier',
            'approval_reason'          => 'Budget clearance required.',
            'proposed_work_description'=> 'Install partition panels.',
            'work_scope'               => 'Student Center Room 101',
            'status'                   => 'pending',
            'is_work_authorized'       => false,
        ]);

        // Blocked while PCO approval is pending (422)
        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'Attempting to resolve while PCO approval is pending.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('pco_approval_status', 'pending');

        // Once PCO approval is granted, SAO can resolve
        $pcoReq->update([
            'status'             => 'approved',
            'is_work_authorized' => true,
        ]);

        $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => 'Department approval granted and facility modification completed.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('concern.status', 'resolved');
    }

    /** 15. Student, Department Staff, and Dean permissions remain unchanged */
    public function test_student_dept_staff_and_dean_permissions_remain_unchanged(): void
    {
        $saoConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'SAO Student Handbook Inquiry',
            'description'      => 'Assigned to SAO.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'pending',
            'priority'         => 'low',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        // Student, Dept Staff, and Dean cannot invoke SAO resolution endpoints (403)
        foreach ([$this->student, $this->staff, $this->dean] as $nonSaoUser) {
            $this->actingAs($nonSaoUser)
                ->postJson("/api/sao/concerns/{$saoConcern->concern_id}/resolve", [
                    'notes' => 'Unauthorized role attempt.',
                ])
                ->assertStatus(403);
        }

        // Dept Staff can still resolve their own Cashier concern
        $cashierConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->cashierDept->id,
            'target_type'      => 'department',
            'title'            => 'Cashier Official Receipt Verification',
            'description'      => 'Assigned to Cashier.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'in_progress',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $this->actingAs($this->staff)
            ->postJson("/api/dept-staff/concerns/{$cashierConcern->concern_id}/resolve", [
                'notes' => 'Resolved by Cashier staff.',
            ])
            ->assertStatus(200);
        $this->assertEquals('resolved', $cashierConcern->fresh()->status);

        // Dean can still resolve an escalated academic concern in their academic unit
        $academicConcern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => null,
            'target_type'      => 'dean',
            'title'            => 'Academic Grade Appeal',
            'description'      => 'Escalated to CCS Dean.',
            'category'         => 'academic_units',
            'workflow_type'    => 'academic',
            'status'           => 'escalated',
            'priority'         => 'high',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $this->actingAs($this->dean)
            ->postJson("/api/dean/concerns/{$academicConcern->concern_id}/resolve")
            ->assertStatus(200);
        $this->assertEquals('resolved', $academicConcern->fresh()->status);
    }

    /** 16 & 17. Authorized SAO resolution records timeline event and triggers student notification */
    public function test_authorized_sao_resolution_records_timeline_event_and_triggers_student_notification(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $concern = Concern::create([
            'student_id'       => $this->student->id,
            'academic_unit_id' => $this->unit->id,
            'dept_id'          => $this->saoDept->id,
            'target_type'      => 'department',
            'title'            => 'Student Organization Event Clearance',
            'description'      => 'Requesting final SAO sign-off for organization seminar.',
            'category'         => 'operational_departments',
            'workflow_type'    => 'non_academic',
            'status'           => 'in_progress',
            'priority'         => 'medium',
            'submitted_at'     => now(),
            'last_updated'     => now(),
        ]);

        $remarks = 'SAO reviewed all required safety waivers and issued final event clearance permit #SAO-2026-089.';

        $response = $this->actingAs($this->sao)
            ->postJson("/api/sao/concerns/{$concern->concern_id}/resolve", [
                'notes' => $remarks,
            ]);

        $response->assertStatus(200);

        // Verify immutable timeline record in concern_routing
        $this->assertDatabaseHas('concern_routing', [
            'concern_id'        => $concern->concern_id,
            'action'            => 'resolved',
            'performed_by'      => $this->sao->id,
            'performed_by_name' => 'SAO Director',
            'notes'             => $remarks,
        ]);

        // Verify student notification triggered
        \Illuminate\Support\Facades\Notification::assertSentTo(
            $this->student,
            \App\Notifications\ConcernWorkflowNotification::class,
            function ($notification) use ($concern) {
                $payload = $notification->toArray($this->student);
                return ($payload['concern_id'] ?? null) === $concern->concern_id
                    && ($payload['event'] ?? null) === 'resolved'
                    && ($payload['title'] ?? null) === 'Concern Resolved'
                    && ($payload['action_url'] ?? null) === "/student/concerns/{$concern->concern_id}";
            }
        );
    }
}
