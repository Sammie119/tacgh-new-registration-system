<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Both login pages have an eye button to show / hide the password or token. */
class LoginPasswordToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_registrant_login_has_a_show_hide_button_for_the_token(): void
    {
        $this->get(route('registrant_login'))->assertOk()
            ->assertSee('bootstrap-icons.css', false)
            ->assertSee('class="btn btn-outline-secondary password-toggle" data-target="password"', false)
            ->assertSee('bi bi-eye', false);
    }

    public function test_admin_login_has_a_show_hide_button_for_the_password(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('data-target="yourPassword"', false)
            ->assertSee('Show password', false);
    }
}
