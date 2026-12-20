<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationReadTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            ['employee', '/my-requests', '/notifications/mark-as-read', 'notification-badge'],
            ['admin', '/admin/my-leave-requests', '/notifications/admin-mark-as-read', 'admin-notification-badge'],
            ['hr', '/hr/my-requests', '/notifications/hr-mark-as-read', 'hr-notification-badge'],
            ['supervisor', '/supervisor-profile', '/notifications/supervisor-mark-as-read', 'supervisor-notification-badge'],
        ];
    }

    private function createNotification(User $user, string $message)
    {
        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'TestNotification',
            'data' => ['message' => $message],
        ]);
    }

    #[DataProvider('roles')]
    public function test_mark_as_read_clears_own_badge_but_preserves_notifications(
        string $role, string $page, string $endpoint, string $badge
    ): void {
        $user = User::factory()->create(['role' => $role]);
        $other = User::factory()->create();
        $notification = $this->createNotification($user, 'New test notification');
        $this->createNotification($other, 'Other notification');

        $this->actingAs($user)->get($page)->assertOk()
            ->assertSee('id="' . $badge . '"', false)
            ->assertSee('New test notification');

        $this->postJson($endpoint)->assertOk()->assertJson(['success' => true]);
        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertEquals(0, $user->fresh()->unreadNotifications()->count());
        $this->assertEquals(1, $other->unreadNotifications()->count());
        $this->assertDatabaseCount('notifications', 2);

        $this->actingAs($user->fresh())->get($page)->assertOk()
            ->assertDontSee('id="' . $badge . '"', false)
            ->assertSee('New test notification');
    }
}
