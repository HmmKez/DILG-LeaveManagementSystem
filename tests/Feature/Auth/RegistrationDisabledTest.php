<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Flaw S2: accounts are created only by HR, never by self-registration. */
class RegistrationDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_page_is_not_found(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_posting_to_register_does_not_create_an_account(): void
    {
        $this->post('/register', [
            'first_name' => 'Out',
            'last_name' => 'Sider',
            'email' => 'outsider@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertSame(0, User::where('email', 'outsider@example.com')->count());
    }
}
