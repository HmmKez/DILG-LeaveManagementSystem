<?php

namespace Tests\Feature\Support;

use App\Models\CocLog;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Shared set-up for leave/CTO feature tests.
 *
 * fileVacationLeave() goes through the real filing route, so the days are held
 * exactly as in production. The other helpers create rows directly and mirror
 * what filing does to the balance.
 */
trait LeaveTestHelpers
{
    protected function setUpLeaveTests(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Carbon::setTestNow('2026-12-01 09:00:00'); // a Tuesday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function employee(array $attributes = []): User
    {
        return User::factory()->withBalances()->create($attributes);
    }

    /** First Monday at least 10 days ahead, so advance-filing rules pass. */
    protected function nextMonday(): Carbon
    {
        return now()->addDays(10)->next(Carbon::MONDAY)->startOfDay();
    }

    /** File a Vacation Leave of $days working days (Mon..) through the employee route. */
    protected function fileVacationLeave(User $user, int $days = 2): Leave
    {
        $start = $this->nextMonday();
        $end = $start->copy()->addDays($days - 1);

        $this->actingAs($user)->post(route('request.leave'), [
            'leave_type' => 'Vacation Leave',
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days_applied' => $days,
            'commutation' => 0,
            'within_philippines' => 'Tagbilaran City',
            'signature' => UploadedFile::fake()->image('signature.png'),
        ])->assertSessionHasNoErrors();

        return Leave::where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    /** A leave whose days are already taken from the balance, as filing does. */
    protected function heldLeave(User $user, string $type = 'Vacation Leave', float $days = 2, array $attributes = []): Leave
    {
        $leave = Leave::factory()->for($user)->create(array_merge([
            'leave_type' => $type,
            'days_applied' => $days,
        ], $attributes));

        $columns = [
            'Vacation Leave' => ['vacation_leave_balance'],
            'Mandatory Leave' => ['vacation_leave_balance', 'mandatory_leave_balance'],
            'Sick Leave' => ['sick_leave_balance'],
            'Special Privilege Leave' => ['special_privilege_leave'],
            'Wellness Leave' => ['wellness_leave_balance'],
        ][$type] ?? [];

        foreach ($columns as $column) {
            $user->{$column} = (float) $user->{$column} - $days;
        }
        $user->save();

        return $leave;
    }

    /**
     * A CTO whose hours are already taken from a COC entry, as filing does.
     * The user ends with overtime_balance = $extraHours.
     */
    protected function heldCto(User $user, int $hours = 8, array $attributes = [], float $extraHours = 0): OvertimeRequest
    {
        CocLog::factory()->for($user)->create([
            'coc_earned' => $extraHours,
            'consumed' => $hours,
        ]);

        $user->update(['overtime_balance' => $extraHours]);

        return OvertimeRequest::factory()->for($user)->create(array_merge([
            'working_hours_applied' => $hours,
        ], $attributes));
    }

    protected function balance(User $user, string $column = 'vacation_leave_balance'): float
    {
        return (float) $user->fresh()->{$column};
    }
}
