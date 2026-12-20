<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\RequestListNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequestListNotificationTest extends TestCase
{
    use RefreshDatabase;

    public static function reviewRoles(): array
    {
        return [
            'admin' => ['admin', '/admin/my-leave-requests', '/admin/requests', ['status' => 'pending', 'admin_status' => 'pending'], ['status' => 'pending', 'admin_status' => 'pending']],
            'hr' => ['hr', '/hr/my-requests', '/hr/requests', ['status' => 'pending', 'admin_status' => 'approved'], ['status' => 'pending', 'admin_status' => 'Ready for Review']],
            'supervisor' => ['supervisor', '/supervisor-profile', '/supervisor/requests', ['status' => 'approved'], ['status' => 'approved']],
        ];
    }

    #[DataProvider('reviewRoles')]
    public function test_opening_request_list_clears_only_the_viewers_badges(
        string $role, string $otherPage, string $requestPage, array $leaveState, array $ctoState
    ): void {
        $viewer = User::factory()->create(['role' => $role]);
        $otherReviewer = User::factory()->create(['role' => $role]);
        $leave = Leave::factory()->create($leaveState);
        $cto = OvertimeRequest::factory()->create($ctoState);
        Leave::factory()->create(array_replace($leaveState, ['status' => 'cancelled']));
        OvertimeRequest::factory()->create(array_replace($ctoState, ['status' => 'cancelled']));
        $notifications = app(RequestListNotifications::class);

        $this->assertSame(2, $notifications->unreadCount($viewer));
        $this->actingAs($viewer)->get($otherPage)->assertOk()->assertSee('data-request-list-badge', false);

        $this->get($requestPage)->assertOk()->assertDontSee('data-request-list-badge', false);
        $this->assertSame(0, $notifications->unreadCount($viewer));
        $this->assertSame(2, $notifications->unreadCount($otherReviewer));
        $this->assertSame($leaveState['status'], $leave->fresh()->status);
        $this->assertSame($ctoState['status'], $cto->fresh()->status);

        $this->get($otherPage)->assertOk()->assertDontSee('data-request-list-badge', false);

        Leave::factory()->create($leaveState);
        $this->assertSame(1, $notifications->unreadCount($viewer));
        $this->get($otherPage)->assertOk()->assertSee('data-request-list-badge', false);
        $this->get($requestPage)->assertOk()->assertDontSee('data-request-list-badge', false);
        $this->assertSame(0, $notifications->unreadCount($viewer));
        $this->assertSame(3, $notifications->unreadCount($otherReviewer));

        // An updated request becomes unread again, even when its ID remains the same.
        $this->travel(1)->minutes();
        $leave->update(['reason' => 'Updated request']);
        $this->assertSame(1, $notifications->unreadCount($viewer));
    }
}
