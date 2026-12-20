<?php

namespace Tests\Feature;

use App\Models\CocActivity;
use App\Models\CocLog;
use App\Models\User;
use App\Notifications\CocLogCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CocActivityIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private function createActivity(User $hr): CocActivity
    {
        return CocActivity::create([
            'created_by' => $hr->id,
            'activity_name' => 'Community consultation',
            'activity_date' => '2026-12-18',
            'issuance' => 'Memo 2026-12',
        ]);
    }

    public function test_hr_creates_activity_with_optional_private_attachments_without_issuing_credits(): void
    {
        Storage::fake('local');
        Notification::fake();
        $hr = User::factory()->hr()->create();
        $employee = User::factory()->create(['overtime_balance' => 0]);
        $this->actingAs($hr)->post('/coc-activities', [
            'activity_name' => 'Community consultation',
            'activity_date' => '2026-12-18',
            'issuance' => 'Memo 2026-12',
            'attachments' => [
                UploadedFile::fake()->create('memo.pdf', 20, 'application/pdf'),
                UploadedFile::fake()->create('attendance.pdf', 20, 'application/pdf'),
            ],
            // Untrusted input may not turn an activity into an issuance.
            'user_ids' => [$employee->id],
            'coc_earned' => 8,
        ])->assertRedirect(route('coc_logs.hr'));

        $activity = CocActivity::sole();
        $this->assertEquals($hr->id, $activity->created_by);
        $this->assertEquals('2026-12-18', $activity->activity_date->toDateString());
        $this->assertCount(2, $activity->attachments);
        Storage::disk('local')->assertExists(array_column($activity->attachments, 'path'));
        $this->assertDatabaseCount('coc_logs', 0);
        $this->assertEquals(0, $employee->fresh()->overtime_balance);
        Notification::assertNothingSent();

        $download = route('coc-activities.attachment', [$activity->id, 0]);
        $this->get($download)->assertDownload('memo.pdf');
        $this->actingAs(User::factory()->admin()->create())->get($download)->assertDownload('memo.pdf');
        $this->actingAs($employee)->get($download)->assertForbidden();

        $this->actingAs($hr)->get(route('coc_logs.hr'))->assertOk()
            ->assertSee('Create new activity for COC')
            ->assertSee('Community consultation')
            ->assertSee('memo.pdf')
            ->assertDontSee('name="user_ids[]"', false)
            ->assertDontSee('name="coc_earned"', false);

        $this->post('/coc-activities', [
            'activity_name' => 'No attachment activity',
            'activity_date' => '2026-12-19',
            'issuance' => 'Memo 2026-13',
        ])->assertRedirect(route('coc_logs.hr'));
        $this->assertSame([], CocActivity::where('activity_name', 'No attachment activity')->firstOrFail()->attachments);
    }

    public function test_admin_issues_same_hours_to_multiple_employees_from_hr_activity(): void
    {
        Notification::fake();
        $hr = User::factory()->hr()->create();
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create(['overtime_balance' => 2]);
        $second = User::factory()->create(['overtime_balance' => 4]);
        $activity = $this->createActivity($hr);

        $this->actingAs($admin)->get(route('coc_logs.admin'))->assertOk()
            ->assertSee('Employee Information')
            ->assertSee('Community consultation')
            ->assertSee('name="user_ids[]"', false)
            ->assertSee('data-date="2026-12-18"', false)
            ->assertSee('data-issuance="Memo 2026-12"', false);

        $payload = [
            'user_ids' => [$first->id, $second->id],
            'coc_activity_id' => $activity->id,
            'coc_earned' => 7.5,
            'activity_name' => 'Tampered',
            'activity_date' => '2026-01-01',
            'issuance' => 'Tampered',
        ];

        $this->post('/coc-logs/store', $payload)->assertRedirect(route('coc_logs.admin'));
        $this->assertEquals(9.5, $first->fresh()->overtime_balance);
        $this->assertEquals(11.5, $second->fresh()->overtime_balance);
        $this->assertDatabaseCount('coc_logs', 2);

        foreach ([$first, $second] as $employee) {
            $this->assertDatabaseHas('coc_logs', [
                'user_id' => $employee->id,
                'created_by' => $admin->id,
                'coc_activity_id' => $activity->id,
                'activity_name' => $activity->activity_name,
                'activity_date' => '2026-12-18',
                'issuance' => $activity->issuance,
                'coc_earned' => 7.5,
            ]);
            Notification::assertSentTo($employee, CocLogCreatedNotification::class);
        }

        $this->post('/coc-logs/store', $payload)
            ->assertSessionHasErrorsIn('createCocLog', 'user_ids');
        $third = User::factory()->create(['overtime_balance' => 0]);
        $this->post('/coc-logs/store', array_replace($payload, ['user_ids' => [$first->id, $third->id]]))
            ->assertSessionHasErrorsIn('createCocLog', 'user_ids');
        $this->assertEquals(9.5, $first->fresh()->overtime_balance);
        $this->assertEquals(11.5, $second->fresh()->overtime_balance);
        $this->assertEquals(0, $third->fresh()->overtime_balance);
        $this->assertDatabaseCount('coc_logs', 2);
    }

    public function test_role_boundaries_and_read_only_activity_fields_are_enforced(): void
    {
        Notification::fake();
        $hr = User::factory()->hr()->create();
        $admin = User::factory()->admin()->create();
        $employee = User::factory()->create(['overtime_balance' => 0]);
        $activity = $this->createActivity($hr);
        $activityPayload = ['activity_name' => 'Other', 'activity_date' => '2026-12-18', 'issuance' => 'Other memo'];
        $payload = ['user_ids' => [$employee->id], 'coc_activity_id' => $activity->id, 'coc_earned' => 8];

        $this->actingAs($employee)->post('/coc-activities', $activityPayload)->assertForbidden();
        $this->post('/coc-logs/store', $payload)->assertForbidden();
        $this->actingAs($admin)->post('/coc-activities', $activityPayload)->assertForbidden();
        $this->actingAs($hr)->post('/coc-logs/store', $payload)->assertForbidden();
        $this->assertDatabaseCount('coc_logs', 0);

        $this->actingAs($admin)->post('/coc-logs/store', $payload)->assertRedirect(route('coc_logs.admin'));
        $log = CocLog::sole();
        $update = ['coc_earned' => 10, 'activity_name' => 'Changed', 'activity_date' => '2026-01-01', 'issuance' => 'Changed'];
        $this->actingAs($hr)->put("/coc-logs/{$log->id}", $update)->assertForbidden();
        $this->delete("/coc-logs/{$log->id}")->assertForbidden();
        $this->get(route('coc_logs.hr'))->assertOk()->assertDontSee('name="coc_earned"', false)
            ->assertDontSee('openDeleteLogModal', false);
        $this->actingAs($admin)->put("/coc-logs/{$log->id}", $update)->assertSessionHasNoErrors();
        $log->refresh();
        $this->assertEquals(10, $log->coc_earned);
        $this->assertEquals(10, $employee->fresh()->overtime_balance);
        $this->assertEquals('Community consultation', $log->activity_name);
        $this->assertEquals('2026-12-18', $log->activity_date);
        $this->assertEquals('Memo 2026-12', $log->issuance);

        // Historical logs continue to work without a linked activity.
        $legacy = CocLog::factory()->for($employee)->create();
        $this->assertNull($legacy->coc_activity_id);
        $this->get(route('coc_logs.admin'))->assertOk()->assertSee($legacy->activity_name);
    }

    public function test_batch_validation_rejects_invalid_selection_before_any_credit(): void
    {
        Notification::fake();
        $hr = User::factory()->hr()->create();
        $admin = User::factory()->admin()->create();
        $employee = User::factory()->create(['overtime_balance' => 0]);
        $activity = $this->createActivity($hr);
        $this->actingAs($admin);

        $this->post('/coc-logs/store', [
            'user_ids' => [$employee->id, 999999],
            'coc_activity_id' => $activity->id,
            'coc_earned' => 8,
        ])->assertSessionHasErrorsIn('createCocLog', 'user_ids.1');
        $this->post('/coc-logs/store', [
            'user_ids' => [$employee->id, $employee->id],
            'coc_activity_id' => $activity->id,
            'coc_earned' => 8,
        ])->assertSessionHasErrorsIn('createCocLog', 'user_ids.0');
        $this->post('/coc-logs/store', [
            'user_ids' => [$employee->id],
            'coc_activity_id' => 999999,
            'coc_earned' => 8,
        ])->assertSessionHasErrorsIn('createCocLog', 'coc_activity_id');

        $this->assertDatabaseCount('coc_logs', 0);
        $this->assertEquals(0, $employee->fresh()->overtime_balance);
        Notification::assertNothingSent();
    }

    public function test_batch_rolls_back_if_a_later_credit_fails(): void
    {
        Notification::fake();
        $hr = User::factory()->hr()->create();
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create(['overtime_balance' => 2]);
        $second = User::factory()->create(['overtime_balance' => 4]);
        $activity = $this->createActivity($hr);

        \Illuminate\Support\Facades\DB::unprepared("
            CREATE TRIGGER coc_batch_failure
            BEFORE INSERT ON coc_logs WHEN NEW.user_id = {$second->id}
            BEGIN SELECT RAISE(ABORT, 'Simulated issuance failure'); END
        ");

        $this->actingAs($admin)->post('/coc-logs/store', [
            'user_ids' => [$first->id, $second->id],
            'coc_activity_id' => $activity->id,
            'coc_earned' => 8,
        ])->assertServerError();

        $this->assertDatabaseCount('coc_logs', 0);
        $this->assertEquals(2, $first->fresh()->overtime_balance);
        $this->assertEquals(4, $second->fresh()->overtime_balance);
        Notification::assertNothingSent();
    }
}
