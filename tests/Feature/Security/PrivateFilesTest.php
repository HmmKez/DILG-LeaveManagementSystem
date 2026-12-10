<?php

namespace Tests\Feature\Security;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Task 1.9 / flaws S4, C8: attachments and signatures are behind login and policy. */
class PrivateFilesTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    private User $owner;
    private Leave $sickLeave;
    private Leave $vacationLeave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();

        $this->owner = $this->employee();

        Storage::disk('local')->put('leave_files/medcert.pdf', '%PDF-1.4 medical');
        Storage::disk('local')->put('signatures/owner.png', 'png-bytes');
        Storage::disk('local')->put('leave_files/itinerary.pdf', '%PDF-1.4 travel');

        $this->sickLeave = Leave::factory()->for($this->owner)->create([
            'leave_type' => 'Sick Leave',
            'leave_files' => json_encode(['leave_files/medcert.pdf']),
            'signature' => 'signatures/owner.png',
        ]);

        $this->vacationLeave = Leave::factory()->for($this->owner)->create([
            'leave_type' => 'Vacation Leave',
            'leave_files' => json_encode(['leave_files/itinerary.pdf']),
        ]);
    }

    private function attachmentUrl(Leave $leave): string
    {
        return route('files.leave.attachment', [$leave, 0]);
    }

    public function test_logged_out_request_is_sent_to_log_in(): void
    {
        $this->get($this->attachmentUrl($this->sickLeave))->assertRedirect('/');
        $this->get(route('files.leave.signature', $this->sickLeave))->assertRedirect('/');
    }

    public function test_another_employee_gets_403(): void
    {
        $other = $this->employee();

        $this->actingAs($other)->get($this->attachmentUrl($this->sickLeave))->assertForbidden();
        $this->actingAs($other)->get($this->attachmentUrl($this->vacationLeave))->assertForbidden();
        $this->actingAs($other)->get(route('files.leave.signature', $this->sickLeave))->assertForbidden();
    }

    public function test_owner_can_download(): void
    {
        $response = $this->actingAs($this->owner)->get($this->attachmentUrl($this->sickLeave));

        $response->assertOk();
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->actingAs($this->owner)->get(route('files.leave.signature', $this->sickLeave))->assertOk();
    }

    public function test_medical_attachments_are_owner_and_hr_only(): void
    {
        $hr = User::factory()->hr()->create();
        $admin = User::factory()->admin()->create();
        $supervisor = User::factory()->supervisor()->create();

        $this->actingAs($hr)->get($this->attachmentUrl($this->sickLeave))->assertOk();
        $this->actingAs($admin)->get($this->attachmentUrl($this->sickLeave))->assertForbidden();
        $this->actingAs($supervisor)->get($this->attachmentUrl($this->sickLeave))->assertForbidden();
    }

    public function test_reviewers_can_open_non_medical_attachments(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get($this->attachmentUrl($this->vacationLeave))->assertOk();
    }

    public function test_missing_index_is_404(): void
    {
        $this->actingAs($this->owner)
            ->get(route('files.leave.attachment', [$this->sickLeave, 5]))
            ->assertNotFound();
    }

    public function test_files_still_on_the_public_disk_are_served_through_the_route(): void
    {
        Storage::disk('public')->put('leave_files/old.pdf', '%PDF-1.4 old');
        $legacy = Leave::factory()->for($this->owner)->create([
            'leave_type' => 'Sick Leave',
            'leave_files' => json_encode(['leave_files/old.pdf']),
        ]);

        $this->actingAs($this->owner)->get($this->attachmentUrl($legacy))->assertOk();
    }

    public function test_path_traversal_is_rejected(): void
    {
        $leave = Leave::factory()->for($this->owner)->create([
            'leave_files' => json_encode(['../../.env']),
        ]);

        $this->actingAs($this->owner)->get($this->attachmentUrl($leave))->assertNotFound();
    }

    public function test_own_signature_preview_route(): void
    {
        $this->owner->update(['signature_path' => 'signatures/owner.png']);

        $this->actingAs($this->owner)->get(route('files.my-signature'))->assertOk();
    }
}
