<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NoActiveEventTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $name, int $active = 1): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => $active,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function userWithoutEvent(RolesEnum $role = RolesEnum::SUPERADMIN): User
    {
        $user = User::factory()->create(['event_id' => null]);
        $user->assignRole(Role::firstOrCreate(['name' => $role->value]));

        return $user;
    }

    public function test_a_page_that_needs_an_event_redirects_to_choose_one_instead_of_crashing(): void
    {
        $user = $this->userWithoutEvent();

        $this->actingAs($user)->get(route('financial_report', ['report' => 1]))
            ->assertRedirect(route('event.choose'));
    }

    public function test_choose_page_lists_active_events_only(): void
    {
        $this->event('Campmeeting 2026');
        $this->event('Old Retreat', 0);
        $user = $this->userWithoutEvent(RolesEnum::FINANCE);

        $this->actingAs($user)->get(route('event.choose'))
            ->assertOk()
            ->assertSee('Choose an event')
            ->assertSee('Campmeeting 2026')
            ->assertDontSee('Old Retreat');
    }

    public function test_choosing_an_event_saves_it_and_returns_to_the_page_wanted(): void
    {
        $event = $this->event('Campmeeting 2026');
        $user = $this->userWithoutEvent(RolesEnum::FINANCE);

        $this->actingAs($user)->get(route('payments'))->assertRedirect(route('event.choose'));

        $this->actingAs($user)->post(route('event.choose.store'), ['event_id' => $event->id])
            ->assertRedirect(route('payments'));

        $this->assertSame($event->id, (int) $user->fresh()->event_id);
        $this->actingAs($user)->get(route('payments'))->assertOk();
    }

    public function test_an_inactive_event_cannot_be_chosen(): void
    {
        $old = $this->event('Old Retreat', 0);
        $user = $this->userWithoutEvent();

        $this->actingAs($user)->post(route('event.choose.store'), ['event_id' => $old->id])
            ->assertSessionHasErrors('event_id');

        $this->assertNull($user->fresh()->event_id);
    }

    public function test_choose_page_sends_users_who_already_have_an_event_to_the_dashboard(): void
    {
        $event = $this->event('Campmeeting 2026');
        $user = User::factory()->create(['event_id' => $event->id]);

        $this->actingAs($user)->get(route('event.choose'))->assertRedirect(route('dashboard'));
    }

    public function test_popups_get_a_409_instead_of_a_redirect(): void
    {
        $user = $this->userWithoutEvent(RolesEnum::FINANCE);

        $this->actingAs($user)
            ->getJson('/execute_form/view/payment_history/1')
            ->assertStatus(409)
            ->assertJson(['message' => 'Please choose an event first.']);
    }

    public function test_choosing_an_event_requires_signing_in(): void
    {
        $this->get(route('event.choose'))->assertRedirect(route('login'));
    }

    public function test_logging_out_keeps_the_event_so_other_sessions_keep_working(): void
    {
        $event = $this->event('Campmeeting 2026');
        $user = User::factory()->create(['event_id' => $event->id]);

        $this->actingAs($user)->post(route('logout'))->assertRedirect('/login');

        $this->assertSame($event->id, (int) $user->fresh()->event_id);
    }
}
