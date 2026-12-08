<?php

namespace Tests\Feature;

use App\Models\AcademicUnit;
use App\Models\Concern;
use App\Models\ConcernPriorityEscalation;
use App\Models\Department;
use App\Models\PcoApprovalRequest;
use App\Models\User;
use App\Services\ConcernSlaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SlaPriorityEscalationTest extends TestCase
{
    use RefreshDatabase;

    private AcademicUnit $ccsUnit;
    private AcademicUnit $engUnit;
    private Department $pcoDept;
    private Department $edpDept;
    private Department $saoDept;
    private User $ccsDean;
    private User $engDean;
    private User $ccsChair;
    private User $pcoStaff;
    private User $edpStaff;
    private User $saoUser;
    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sla.enabled' => true,
            'sla.targets_hours' => [
                'critical' => 24,
                'high'     => 72,
                'medium'   => 120,
                'low'      => 168,
            ],
            'sla.priority_escalation.enabled' => true,
            'sla.priority_escalation.thresholds_hours' => [
                'low'    => 48,
                'medium' => 24,
                'high'   => 12,
            ],
        ]);

        $this->ccsUnit = AcademicUnit::create(['name' => 'Computer Studies']);
        $this->engUnit = AcademicUnit::create(['name' => 'Engineering']);

        $this->pcoDept = Department::create(['name' => 'PCO']);
        $this->edpDept = Department::create(['name' => 'EDP']);
        $this->saoDept = Department::create(['name' => 'SAO']);

        $this->ccsDean = User::create([
            'name' => 'CCS Dean',
            'email' => 'dean.ccs@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $this->engDean = User::create([
            'name' => 'Engineering Dean',
            'email' => 'dean.eng@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dean',
            'academic_unit_id' => $this->engUnit->id,
        ]);

        $this->ccsChair = User::create([
            'name' => 'CCS Chairperson',
            'email' => 'chair.ccs@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);

        $this->pcoStaff = User::create([
            'name' => 'PCO Staff',
            'email' => 'staff.pco@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'dept_id' => $this->pcoDept->id,
        ]);

        $this->edpStaff = User::create([
            'name' => 'EDP Staff',
            'email' => 'staff.edp@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'dept_staff',
            'dept_id' => $this->edpDept->id,
        ]);

        $this->saoUser = User::create([
            'name' => 'SAO Officer',
            'email' => 'sao@uclm.edu.ph',
            'password' => Hash::make('Password123!'),
            'role' => 'sao',
            'dept_id' => $this->saoDept->id,
        ]);

        $this->student = User::create([
            'name' => 'BSIT Student',
            'email' => 'student@uclm.edu.ph',
            'student_id_number' => '20265555',
            'password' => Hash::make('Password123!'),
            'role' => 'student',
            'academic_unit_id' => $this->ccsUnit->id,
        ]);
    }

    private function createConcern(array $overrides = []): Concern
    {
        return Concern::create(array_merge([
            'student_id'              => $this->student->id,
            'academic_unit_id'        => $this->ccsUnit->id,
            'dept_id'                 => $this->edpDept->id,
            'target_type'             => 'department',
            'workflow_type'           => 'non_academic',
            'title'                   => 'Overdue Test Concern',
            'description'             => 'Synthetic concern for SLA priority escalation verification.',
            'category'                => 'edp',
            'status'                  => 'pending',
            'priority'                => 'low',
            'effective_priority'      => 'low',
            'ai_priority'             => 'low',
            'ai_priority_explanation' => 'Initial AI priority assessment.',
            'submitted_at'            => Carbon::now()->subHours(220),
            'last_updated'            => Carbon::now()->subHours(220),
        ], $overrides));
    }

    /** H1: Low priority escalates to Medium after 48 hours overdue. */
    public function test_h01_low_priority_escalates_to_medium_after_48_hours_overdue(): void
    {
        // Low SLA target = 168h; 48h overdue => submitted 216h ago
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 48),
        ]);

        $stats = app(ConcernSlaService::class)->process($now);
        $this->assertSame(1, $stats['priority_escalations']);

        $concern->refresh();
        $this->assertSame('low', $concern->ai_priority);
        $this->assertSame('low', $concern->priority);
        $this->assertSame('medium', $concern->effective_priority);
        $this->assertTrue($concern->is_sla_priority_escalated);
        $this->assertFalse($concern->is_critical_sla_escalated);
        $this->assertSame('low_to_medium', $concern->sla_priority_escalation_stage);
        $this->assertEquals(48.0, (float) $concern->sla_priority_overdue_hours);
    }

    /** H2: Medium priority escalates to High after 24 hours overdue. */
    public function test_h02_medium_priority_escalates_to_high_after_24_hours_overdue(): void
    {
        // Medium SLA target = 120h; 24h overdue => submitted 144h ago
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $now->copy()->subHours(120 + 24),
        ]);

        app(ConcernSlaService::class)->process($now);
        $concern->refresh();

        $this->assertSame('medium', $concern->ai_priority);
        $this->assertSame('high', $concern->effective_priority);
        $this->assertTrue($concern->is_sla_priority_escalated);
        $this->assertFalse($concern->is_critical_sla_escalated);
        $this->assertSame('medium_to_high', $concern->sla_priority_escalation_stage);
    }

    /** H3: High priority escalates to CRITICAL - SLA ESCALATED after 12 hours overdue. */
    public function test_h03_high_priority_escalates_to_critical_sla_escalated_after_12_hours_overdue(): void
    {
        // High SLA target = 72h; 12h overdue => submitted 84h ago
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 12),
        ]);

        app(ConcernSlaService::class)->process($now);
        $concern->refresh();

        $this->assertSame('high', $concern->ai_priority);
        $this->assertSame('high', $concern->priority);
        $this->assertSame('critical', $concern->effective_priority);
        $this->assertTrue($concern->is_sla_priority_escalated);
        $this->assertTrue($concern->is_critical_sla_escalated);
        $this->assertSame('high_to_critical_sla', $concern->sla_priority_escalation_stage);

        $sla = app(ConcernSlaService::class)->describe($concern, $now);
        $this->assertSame('CRITICAL – SLA ESCALATED', $sla['effective_priority_label']);
    }

    /** H4: Priority does not escalate before its configured threshold. */
    public function test_h04_priority_does_not_escalate_before_configured_threshold(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $low = $this->createConcern(['priority' => 'low', 'effective_priority' => 'low', 'ai_priority' => 'low', 'submitted_at' => $now->copy()->subHours(168 + 47)]);
        $med = $this->createConcern(['priority' => 'medium', 'effective_priority' => 'medium', 'ai_priority' => 'medium', 'submitted_at' => $now->copy()->subHours(120 + 23)]);
        $high = $this->createConcern(['priority' => 'high', 'effective_priority' => 'high', 'ai_priority' => 'high', 'submitted_at' => $now->copy()->subHours(72 + 11)]);

        $stats = app(ConcernSlaService::class)->process($now);
        $this->assertSame(0, $stats['priority_escalations']);

        $this->assertFalse($low->fresh()->is_sla_priority_escalated);
        $this->assertFalse($med->fresh()->is_sla_priority_escalated);
        $this->assertFalse($high->fresh()->is_sla_priority_escalated);
    }

    /** H5: Genuinely Critical concerns remain Critical without being marked SLA-escalated. */
    public function test_h05_genuinely_critical_concerns_remain_critical(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $critical = $this->createConcern([
            'priority' => 'critical',
            'effective_priority' => 'critical',
            'ai_priority' => 'critical',
            'submitted_at' => $now->copy()->subHours(24 + 50),
        ]);

        app(ConcernSlaService::class)->process($now);
        $critical->refresh();

        $this->assertSame('critical', $critical->priority);
        $this->assertSame('critical', $critical->effective_priority);
        $this->assertFalse($critical->is_sla_priority_escalated);
        $this->assertFalse($critical->is_critical_sla_escalated);
        $this->assertSame(0, ConcernPriorityEscalation::where('concern_id', $critical->concern_id)->count());
    }

    /** H6: Resolved concerns no longer escalate. */
    public function test_h06_resolved_concerns_no_longer_escalate(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $resolved = $this->createConcern([
            'status' => 'resolved',
            'resolved_at' => $now->copy()->subHours(5),
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 30),
        ]);

        $stats = app(ConcernSlaService::class)->process($now);
        $this->assertSame(0, $stats['priority_escalations']);
        $this->assertFalse($resolved->fresh()->is_sla_priority_escalated);
    }

    /** H7 & I11: Duplicate scheduler executions do not create duplicate escalation events or notifications. */
    public function test_h07_and_i11_duplicate_scheduler_executions_do_not_duplicate_events_or_notifications(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $concern = $this->createConcern([
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 15),
        ]);

        Artisan::call('concerns:process-sla');
        $eventsAfterFirst = ConcernPriorityEscalation::where('concern_id', $concern->concern_id)->count();
        $staffNotifsAfterFirst = DB::table('notifications')->where('notifiable_id', $this->edpStaff->id)->count();
        $saoNotifsAfterFirst = DB::table('notifications')->where('notifiable_id', $this->saoUser->id)->count();

        Artisan::call('concerns:process-sla');
        Artisan::call('concerns:process-sla');

        $this->assertSame(1, $eventsAfterFirst);
        $this->assertSame(1, ConcernPriorityEscalation::where('concern_id', $concern->concern_id)->count());
        $this->assertSame($staffNotifsAfterFirst, DB::table('notifications')->where('notifiable_id', $this->edpStaff->id)->count());
        $this->assertSame($saoNotifsAfterFirst, DB::table('notifications')->where('notifiable_id', $this->saoUser->id)->count());

        Carbon::setTestNow();
    }

    /** H8: Original AI priority remains preserved after escalation. */
    public function test_h08_original_priority_remains_preserved(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 60),
        ]);

        app(ConcernSlaService::class)->process($now);
        $concern->refresh();

        $this->assertSame('low', $concern->ai_priority);
        $this->assertSame('low', $concern->priority);
        $this->assertSame('medium', $concern->effective_priority);

        $log = ConcernPriorityEscalation::where('concern_id', $concern->concern_id)->first();
        $this->assertNotNull($log);
        $this->assertSame('low', $log->original_priority);
        $this->assertSame('low', $log->previous_effective_priority);
        $this->assertSame('medium', $log->new_effective_priority);
        $this->assertTrue($log->is_automatic);
    }

    /** H9: Authorized manual priority overrides remain respected. */
    public function test_h09_authorized_manual_priority_overrides_remain_respected(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'dept_id' => $this->saoDept->id,
            'category' => 'sao',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 50),
        ]);

        app(ConcernSlaService::class)->process($now);
        $this->assertSame('medium', $concern->fresh()->effective_priority);

        // Authorized SAO manually overrides to High
        $this->actingAs($this->saoUser, 'sanctum')
            ->postJson("/api/sao/concerns/{$concern->concern_id}/priority-override", [
                'priority' => 'high',
                'reason' => 'SAO verified administrative urgency.',
            ])
            ->assertOk()
            ->assertJsonPath('concern.priority', 'high')
            ->assertJsonPath('concern.effective_priority', 'high')
            ->assertJsonPath('concern.ai_priority', 'low')
            ->assertJsonPath('concern.is_priority_overridden', true);

        // Subsequent SLA scheduler runs far in the future must never silently overwrite the manual override
        $statsAfterOverride = app(ConcernSlaService::class)->process($now->copy()->addHours(200));
        $this->assertSame(0, $statsAfterOverride['priority_escalations']);

        $fresh = $concern->fresh();
        $this->assertSame('high', $fresh->priority);
        $this->assertSame('high', $fresh->effective_priority);
        $this->assertTrue($fresh->is_priority_overridden);
        $this->assertFalse($fresh->is_sla_priority_escalated);
        $this->assertFalse($fresh->is_critical_sla_escalated);
    }

    /** H10, I7, I8, I9: Assigned staff, authorized academic Dean, and SAO receive proper notifications. */
    public function test_h10_and_i07_i08_i09_appropriate_notifications_reach_staff_dean_and_sao(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');

        // Academic High-priority concern 15h overdue -> triggers staff (CCS chair), CCS Dean (NOT Eng Dean), and SAO!
        $acadConcern = $this->createConcern([
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => null,
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 15),
        ]);

        app(ConcernSlaService::class)->process($now);

        $this->assertGreaterThanOrEqual(
            1,
            DB::table('notifications')
                ->where('notifiable_id', $this->ccsChair->id)
                ->where('data', 'like', '%sla_priority_escalated%')
                ->count()
        );

        $this->assertGreaterThanOrEqual(
            1,
            DB::table('notifications')
                ->where('notifiable_id', $this->ccsDean->id)
                ->where('data', 'like', '%sla_priority_escalated%')
                ->count()
        );

        // Engineering Dean must NEVER receive notifications for CCS academic concerns
        $this->assertSame(
            0,
            DB::table('notifications')->where('notifiable_id', $this->engDean->id)->count()
        );

        // SAO receives critical SLA escalation notification
        $this->assertGreaterThanOrEqual(
            1,
            DB::table('notifications')
                ->where('notifiable_id', $this->saoUser->id)
                ->where('data', 'like', '%sla_critical_priority_escalated%')
                ->count()
        );
    }

    /** H11: Student privacy remains intact. */
    public function test_h11_student_privacy_remains_intact(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $concern = $this->createConcern([
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 15),
        ]);

        app(ConcernSlaService::class)->process($now);

        $res = $this->actingAs($this->student, 'sanctum')
            ->getJson("/api/concerns/{$concern->concern_id}")
            ->assertOk();

        $payload = $res->json('concern');
        $this->assertArrayNotHasKey('effective_priority', $payload);
        $this->assertArrayNotHasKey('is_sla_priority_escalated', $payload);
        $this->assertArrayNotHasKey('is_critical_sla_escalated', $payload);
        $this->assertArrayNotHasKey('sla_priority_escalation_reason', $payload);
        $this->assertArrayNotHasKey('ai_priority_explanation', $payload);

        $actions = collect($payload['routing_history'] ?? [])->pluck('action')->all();
        $this->assertNotContains(ConcernSlaService::ACTION_PRIORITY_ESCALATED, $actions);
    }

    /** H12 & I12: CAD and PCO workflow restrictions remain enforced after automatic SLA priority escalation. */
    public function test_h12_and_i12_cad_and_pco_restrictions_remain_enforced_after_escalation(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        $pcoConcern = $this->createConcern([
            'dept_id' => $this->pcoDept->id,
            'category' => 'pco',
            'status' => 'in_progress',
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 15),
        ]);

        PcoApprovalRequest::create([
            'concern_id'                => $pcoConcern->concern_id,
            'requesting_dept_id'        => $this->pcoDept->id,
            'requesting_office_name'    => 'PCO',
            'requested_by'              => $this->pcoStaff->id,
            'requested_by_name'         => $this->pcoStaff->name,
            'approving_dept_id'         => $this->edpDept->id,
            'approving_office_name'     => 'EDP',
            'approval_reason'           => 'Electrical work authorization required.',
            'proposed_work_description' => 'Replace damaged electrical outlet.',
            'work_scope'                => 'Room 302 outlet replacement',
            'status'                    => 'pending',
        ]);

        app(ConcernSlaService::class)->process($now);
        $this->assertTrue($pcoConcern->fresh()->is_critical_sla_escalated);

        // PCO still cannot resolve while PCO approval is pending
        $this->actingAs($this->pcoStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$pcoConcern->concern_id}/resolve", [
                'resolution_summary' => 'Attempted premature resolve.',
            ])
            ->assertStatus(422);

        // CAD-submitted concern still cannot resolve while awaiting CAD decision
        $cadConcern = $this->createConcern([
            'dept_id' => $this->edpDept->id,
            'status' => 'escalated',
            'cad_status' => 'awaiting_decision',
            'forwarded_to_cad_at' => $now->copy()->subHours(20),
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 15),
        ]);

        app(ConcernSlaService::class)->process($now);
        $this->assertTrue($cadConcern->fresh()->is_critical_sla_escalated);

        $this->actingAs($this->edpStaff, 'sanctum')
            ->postJson("/api/dept-staff/concerns/{$cadConcern->concern_id}/resolve", [
                'resolution_summary' => 'Attempted resolve bypassing CAD.',
            ])
            ->assertStatus(422);
    }

    /** I1 & I10: Department Staff sees overdue concerns assigned to their department and retains primary ownership. */
    public function test_i01_and_i10_dept_staff_sees_own_overdue_concerns_and_ownership_is_unchanged(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $edpConcern = $this->createConcern([
            'dept_id' => $this->edpDept->id,
            'title' => 'EDP Overdue Server Ticket',
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $now->copy()->subHours(120 + 26),
        ]);

        $pcoConcern = $this->createConcern([
            'dept_id' => $this->pcoDept->id,
            'title' => 'PCO Overdue Maintenance Ticket',
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $now->copy()->subHours(120 + 26),
        ]);

        app(ConcernSlaService::class)->process($now);

        // Ownership never changes on automatic escalation
        $this->assertSame($this->edpDept->id, $edpConcern->fresh()->dept_id);
        $this->assertSame('department', $edpConcern->fresh()->target_type);

        $res = $this->actingAs($this->edpStaff, 'sanctum')
            ->getJson('/api/dept-staff/overdue-concerns?escalated_only=1')
            ->assertOk();

        $ids = collect($res->json('overdue_concerns'))->pluck('concern_id')->all();
        $this->assertContains($edpConcern->concern_id, $ids);
        $this->assertNotContains($pcoConcern->concern_id, $ids);
        $this->assertSame('medium', $res->json('overdue_concerns.0.original_priority'));
        $this->assertSame('high', $res->json('overdue_concerns.0.effective_priority'));

        Carbon::setTestNow();
    }

    /** I2 & I3: Dean sees overdue academic concerns within their unit and cannot view another unit's overdue concerns. */
    public function test_i02_and_i03_dean_sees_own_unit_overdue_concerns_only(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $ccsAcad = $this->createConcern([
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => null,
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'title' => 'CCS Overdue Lab Concern',
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $now->copy()->subHours(120 + 30),
        ]);

        $engAcad = $this->createConcern([
            'academic_unit_id' => $this->engUnit->id,
            'dept_id' => null,
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'title' => 'Engineering Overdue Concern',
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $now->copy()->subHours(120 + 30),
        ]);

        app(ConcernSlaService::class)->process($now);

        $ccsRes = $this->actingAs($this->ccsDean, 'sanctum')
            ->getJson('/api/dean/overdue-concerns')
            ->assertOk();

        $ccsIds = collect($ccsRes->json('overdue_concerns'))->pluck('concern_id')->all();
        $this->assertContains($ccsAcad->concern_id, $ccsIds);
        $this->assertNotContains($engAcad->concern_id, $ccsIds);

        // Engineering Dean cannot open CCS individual concern
        $this->actingAs($this->engDean, 'sanctum')
            ->getJson("/api/dean/concerns/{$ccsAcad->concern_id}")
            ->assertStatus(404);

        Carbon::setTestNow();
    }

    /** I4, I5, I6: SAO sees aggregate overdue metrics, cannot open unrelated concerns outside Option A, and can open authorized ones. */
    public function test_i04_i05_i06_sao_overdue_oversight_aggregates_and_option_a_enforcement(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        $unrelatedEdp = $this->createConcern([
            'dept_id' => $this->edpDept->id,
            'title' => 'Confidential Unrelated EDP Ticket',
            'description' => 'Private student detail that SAO must not read.',
            'priority' => 'high',
            'effective_priority' => 'high',
            'ai_priority' => 'high',
            'submitted_at' => $now->copy()->subHours(72 + 16),
        ]);

        $saoAssigned = $this->createConcern([
            'dept_id' => $this->saoDept->id,
            'category' => 'sao',
            'title' => 'Authorized SAO Assigned Overdue Ticket',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 50),
        ]);

        app(ConcernSlaService::class)->process($now);

        // I4: SAO Oversight returns institution-wide aggregate overdue metrics
        $oversightRes = $this->actingAs($this->saoUser, 'sanctum')
            ->getJson('/api/sao/oversight')
            ->assertOk();

        $oversightRes->assertJsonPath('overdue_oversight.total_overdue', 2)
            ->assertJsonPath('overdue_oversight.automatically_escalated_count', 2)
            ->assertJsonPath('overdue_oversight.critical_sla_escalated_count', 1)
            ->assertJsonPath('overdue_oversight.original_priority_distribution.high', 1)
            ->assertJsonPath('overdue_oversight.original_priority_distribution.low', 1)
            ->assertJsonPath('overdue_oversight.effective_priority_distribution.critical_sla_escalated', 1)
            ->assertJsonPath('overdue_oversight.effective_priority_distribution.medium', 1);

        // Ensure aggregate payload never leaks student names or private descriptions
        $rawJson = json_encode($oversightRes->json('overdue_oversight'));
        $this->assertStringNotContainsString('Private student detail', $rawJson);
        $this->assertStringNotContainsString('BSIT Student', $rawJson);

        // I5: SAO cannot access unrelated individual overdue concern outside Option A
        $this->actingAs($this->saoUser, 'sanctum')
            ->getJson("/api/sao/concerns/{$unrelatedEdp->concern_id}")
            ->assertForbidden();

        // I6: SAO CAN access individually authorized overdue concern assigned to SAO
        $this->actingAs($this->saoUser, 'sanctum')
            ->getJson("/api/sao/concerns/{$saoAssigned->concern_id}")
            ->assertOk()
            ->assertJsonPath('concern.effective_priority', 'medium')
            ->assertJsonPath('concern.is_sla_priority_escalated', true);

        Carbon::setTestNow();
    }

    /** E1 & E5: Originally Low concern progresses Low -> Medium (48h) -> High (72h) -> Critical SLA (84h) and never before threshold. */
    public function test_e01_low_priority_progresses_cumulatively_through_all_three_stages_with_threshold_guards(): void
    {
        $submitted = Carbon::parse('2026-11-01 00:00:00');
        // Low target = 168h => deadline = 2026-11-08 00:00:00
        $deadline = $submitted->copy()->addHours(168);

        $concern = $this->createConcern([
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $submitted,
        ]);

        $sla = app(ConcernSlaService::class);

        // 47h overdue -> still Low
        $sla->process($deadline->copy()->addHours(47));
        $this->assertSame('low', $concern->fresh()->effective_priority);
        $this->assertFalse($concern->fresh()->is_sla_priority_escalated);

        // 48h overdue -> Medium (stage 1)
        $sla->process($deadline->copy()->addHours(48));
        $c = $concern->fresh();
        $this->assertSame('medium', $c->effective_priority);
        $this->assertSame('low_to_medium', $c->sla_priority_escalation_stage);
        $this->assertFalse($c->is_critical_sla_escalated);

        // 71h overdue -> still Medium (23h after stage 1, < 24h)
        $sla->process($deadline->copy()->addHours(71));
        $this->assertSame('medium', $concern->fresh()->effective_priority);

        // 72h overdue -> High (stage 2: +24h)
        $sla->process($deadline->copy()->addHours(72));
        $c = $concern->fresh();
        $this->assertSame('high', $c->effective_priority);
        $this->assertSame('medium_to_high', $c->sla_priority_escalation_stage);
        $this->assertFalse($c->is_critical_sla_escalated);

        // 83h overdue -> still High (11h after stage 2, < 12h)
        $sla->process($deadline->copy()->addHours(83));
        $this->assertSame('high', $concern->fresh()->effective_priority);

        // 84h overdue -> CRITICAL - SLA ESCALATED (stage 3: +12h)
        $sla->process($deadline->copy()->addHours(84));
        $c = $concern->fresh();
        $this->assertSame('low', $c->ai_priority);
        $this->assertSame('low', $c->priority);
        $this->assertSame('critical', $c->effective_priority);
        $this->assertTrue($c->is_sla_priority_escalated);
        $this->assertTrue($c->is_critical_sla_escalated);
        $this->assertSame('high_to_critical_sla', $c->sla_priority_escalation_stage);

        $stages = ConcernPriorityEscalation::where('concern_id', $concern->concern_id)
            ->orderBy('id')
            ->pluck('escalation_stage')
            ->all();
        $this->assertSame(['low_to_medium', 'medium_to_high', 'high_to_critical_sla'], $stages);
    }

    /** E2 & E5: Originally Medium concern progresses Medium -> High (24h) -> Critical SLA (36h). */
    public function test_e02_medium_priority_progresses_cumulatively_through_high_and_critical_sla(): void
    {
        $submitted = Carbon::parse('2026-11-01 00:00:00');
        // Medium target = 120h
        $deadline = $submitted->copy()->addHours(120);

        $concern = $this->createConcern([
            'priority' => 'medium',
            'effective_priority' => 'medium',
            'ai_priority' => 'medium',
            'submitted_at' => $submitted,
        ]);

        $sla = app(ConcernSlaService::class);

        // 23h overdue -> still Medium
        $sla->process($deadline->copy()->addHours(23));
        $this->assertSame('medium', $concern->fresh()->effective_priority);

        // 24h overdue -> High
        $sla->process($deadline->copy()->addHours(24));
        $this->assertSame('high', $concern->fresh()->effective_priority);
        $this->assertSame('medium_to_high', $concern->fresh()->sla_priority_escalation_stage);

        // 35h overdue -> still High
        $sla->process($deadline->copy()->addHours(35));
        $this->assertSame('high', $concern->fresh()->effective_priority);

        // 36h overdue -> CRITICAL - SLA ESCALATED
        $sla->process($deadline->copy()->addHours(36));
        $c = $concern->fresh();
        $this->assertSame('medium', $c->ai_priority);
        $this->assertSame('medium', $c->priority);
        $this->assertSame('critical', $c->effective_priority);
        $this->assertTrue($c->is_sla_priority_escalated);
        $this->assertTrue($c->is_critical_sla_escalated);
        $this->assertSame('high_to_critical_sla', $c->sla_priority_escalation_stage);

        $stages = ConcernPriorityEscalation::where('concern_id', $concern->concern_id)
            ->orderBy('id')
            ->pluck('escalation_stage')
            ->all();
        $this->assertSame(['medium_to_high', 'high_to_critical_sla'], $stages);
    }

    /** E6 & E7: Far-overdue concern advances through all eligible stages in one run and repeated Artisan runs are strictly idempotent. */
    public function test_e03_far_overdue_concern_catches_up_all_eligible_stages_in_one_run_and_is_idempotent(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        // Low concern 100h past its 168h deadline (qualifies for 48h, 72h, and 84h)
        $concern = $this->createConcern([
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 100),
        ]);

        $exit1 = Artisan::call('concerns:process-sla');
        $this->assertSame(0, $exit1);

        $c = $concern->fresh();
        $this->assertSame('critical', $c->effective_priority);
        $this->assertTrue($c->is_sla_priority_escalated);
        $this->assertTrue($c->is_critical_sla_escalated);
        $this->assertSame('high_to_critical_sla', $c->sla_priority_escalation_stage);

        $logsAfterFirst = ConcernPriorityEscalation::where('concern_id', $concern->concern_id)
            ->orderBy('id')
            ->pluck('escalation_stage')
            ->all();
        $this->assertSame(['low_to_medium', 'medium_to_high', 'high_to_critical_sla'], $logsAfterFirst);

        $staffNotifsAfterFirst = DB::table('notifications')->where('notifiable_id', $this->edpStaff->id)->count();
        $saoNotifsAfterFirst = DB::table('notifications')->where('notifiable_id', $this->saoUser->id)->count();

        // Repeated executions must produce zero duplicate rows and zero duplicate notifications
        $this->assertSame(0, Artisan::call('concerns:process-sla'));
        $this->assertSame(0, Artisan::call('concerns:process-sla'));

        $this->assertSame(3, ConcernPriorityEscalation::where('concern_id', $concern->concern_id)->count());
        $this->assertSame($staffNotifsAfterFirst, DB::table('notifications')->where('notifiable_id', $this->edpStaff->id)->count());
        $this->assertSame($saoNotifsAfterFirst, DB::table('notifications')->where('notifiable_id', $this->saoUser->id)->count());

        Carbon::setTestNow();
    }

    /** E10 & E11: Priority escalation preserves non-academic status/ownership while academic deadline routing still escalates to Dean. */
    public function test_e04_priority_escalation_preserves_workflow_status_separately_from_academic_deadline_routing(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');

        $nonAcademic = $this->createConcern([
            'workflow_type' => 'non_academic',
            'dept_id' => $this->edpDept->id,
            'status' => 'pending',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 100),
        ]);

        $academic = $this->createConcern([
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => null,
            'status' => 'pending',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 100),
        ]);

        app(ConcernSlaService::class)->process($now);

        // Non-academic: priority escalated to Critical-SLA, but status & ownership strictly preserved
        $nonAcademic->refresh();
        $this->assertSame('pending', $nonAcademic->status);
        $this->assertSame($this->edpDept->id, $nonAcademic->dept_id);
        $this->assertNull($nonAcademic->resolved_at);
        $this->assertSame('critical', $nonAcademic->effective_priority);
        $this->assertTrue($nonAcademic->is_critical_sla_escalated);

        // Academic: existing handleDeadline() transitioned pending -> escalated AND priority escalated
        $academic->refresh();
        $this->assertSame('escalated', $academic->status);
        $this->assertSame($this->ccsUnit->id, $academic->academic_unit_id);
        $this->assertSame('critical', $academic->effective_priority);
        $this->assertTrue($academic->is_critical_sla_escalated);
    }

    /** E13, E14, E15: Dean/DeptStaff reports, SAO assigned concerns, and Recurring Incident Details reflect effective priority. */
    public function test_e05_reports_sao_assigned_queue_and_recurring_incidents_expose_and_filter_by_effective_priority(): void
    {
        $now = Carbon::parse('2026-12-08 12:00:00');
        Carbon::setTestNow($now);

        // Academic Low concern 100h overdue -> effective_priority = critical (SLA escalated)
        $acadConcern = $this->createConcern([
            'workflow_type' => 'academic',
            'category' => 'academic_units',
            'academic_unit_id' => $this->ccsUnit->id,
            'dept_id' => null,
            'title' => 'Severely Overdue Academic Concern',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 100),
        ]);

        // SAO-assigned Low concern 100h overdue -> effective_priority = critical (SLA escalated)
        $saoConcern = $this->createConcern([
            'workflow_type' => 'non_academic',
            'category' => 'sao',
            'dept_id' => $this->saoDept->id,
            'title' => 'Severely Overdue SAO Concern',
            'priority' => 'low',
            'effective_priority' => 'low',
            'ai_priority' => 'low',
            'submitted_at' => $now->copy()->subHours(168 + 100),
        ]);

        // Link SAO concern to an SAO recurring incident
        $incident = \App\Models\RecurringIncident::create([
            'incident_code' => 'RI-2026-9999',
            'title' => 'Recurring SAO Overdue Pattern',
            'workflow_type' => 'non_academic',
            'dept_id' => $this->saoDept->id,
            'status' => 'open',
            'priority' => 'high',
            'recurrence_tier' => 'high',
            'unique_students_count' => 10,
            'total_reports_count' => 1,
            'first_reported_at' => $now->copy()->subDays(10),
            'latest_reported_at' => $now->copy()->subDay(),
        ]);
        $saoConcern->update(['recurring_incident_id' => $incident->id]);

        app(ConcernSlaService::class)->process($now);

        // 1. Dean Report filtered by priority=critical finds the escalated Low->Critical concern
        $deanReport = $this->actingAs($this->ccsDean, 'sanctum')
            ->getJson('/api/dean/reports?priority=critical')
            ->assertOk();

        $deanReport->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.critical', 1)
            ->assertJsonPath('summary.critical_unresolved', 1)
            ->assertJsonPath('by_priority.critical', 1)
            ->assertJsonPath('by_original_priority.low', 1);

        $deanAttention = collect($deanReport->json('attention_required.items'))
            ->firstWhere('concern_id', $acadConcern->concern_id);
        $this->assertNotNull($deanAttention);
        $this->assertSame('low', $deanAttention['priority']);
        $this->assertSame('low', $deanAttention['ai_priority']);
        $this->assertSame('critical', $deanAttention['effective_priority']);
        $this->assertTrue($deanAttention['is_sla_priority_escalated']);
        $this->assertTrue($deanAttention['is_critical_sla_escalated']);

        // 2. Dept Staff Report filtered by priority=critical finds the escalated Low->Critical concern
        $staffReport = $this->actingAs($this->ccsChair, 'sanctum')
            ->getJson('/api/dept-staff/reports?priority=critical')
            ->assertOk();

        $staffReport->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.critical', 1)
            ->assertJsonPath('by_priority.critical', 1)
            ->assertJsonPath('by_original_priority.low', 1);

        $staffAttention = collect($staffReport->json('attention_required.items'))
            ->firstWhere('concern_id', $acadConcern->concern_id);
        $this->assertNotNull($staffAttention);
        $this->assertSame('critical', $staffAttention['effective_priority']);
        $this->assertTrue($staffAttention['is_critical_sla_escalated']);

        // 3. SAO Assigned Concerns filtered by priority=critical finds the escalated SAO concern
        $saoQueue = $this->actingAs($this->saoUser, 'sanctum')
            ->getJson('/api/sao/assigned-concerns?priority=critical')
            ->assertOk();

        $saoIds = collect($saoQueue->json('concerns.data'))->pluck('concern_id')->all();
        $this->assertContains($saoConcern->concern_id, $saoIds);
        $this->assertNotContains($acadConcern->concern_id, $saoIds);

        // 4. SAO Recurring Incident Details includes effective_priority & SLA flags without leaking student identity
        $saoIncident = $this->actingAs($this->saoUser, 'sanctum')
            ->getJson("/api/sao/recurring-incidents/{$incident->id}")
            ->assertOk();

        $linked = collect($saoIncident->json('data.concerns'))->firstWhere('concern_id', $saoConcern->concern_id);
        $this->assertNotNull($linked);
        $this->assertSame('low', $linked['priority']);
        $this->assertSame('low', $linked['ai_priority']);
        $this->assertSame('critical', $linked['effective_priority']);
        $this->assertTrue($linked['is_sla_priority_escalated']);
        $this->assertTrue($linked['is_critical_sla_escalated']);
        $this->assertArrayNotHasKey('student', $linked);

        Carbon::setTestNow();
    }
}
