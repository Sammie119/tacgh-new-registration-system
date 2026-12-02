<?php

namespace Tests\Feature;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\BatchLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * main.js and style.css are loaded with ?v=<modified time>, so a deploy
 * reaches browsers immediately. Regression: the batch page's popups called
 * a function that only the new main.js has, while browsers kept an old
 * cached copy (same URL), leaving the Confirm popup empty.
 */
class VersionedAssetsTest extends TestCase
{
    use RefreshDatabase;

    private function versioned(string $path): string
    {
        return asset($path).'?v='.filemtime(public_path($path));
    }

    public function test_admin_pages_load_versioned_main_js_and_style_css(): void
    {
        $event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $admin = User::factory()->create(['event_id' => $event->id]);
        $admin->assignRole(Role::firstOrCreate(['name' => RolesEnum::SYSTEMADMIN->value]));

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->versioned('assets/js/main.js'), false)
            ->assertSee($this->versioned('assets/css/style.css'), false);
    }

    public function test_registrant_pages_and_login_load_versioned_assets(): void
    {
        $event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $batch = BatchLog::create(['batch_no' => 3, 'event_id' => $event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B3', 'total_registration_fees' => 0]);

        $this->withSession(['registrant' => $batch])->get(route('registrant_page_batch'))
            ->assertOk()
            ->assertSee($this->versioned('assets/js/main.js'), false)
            // The popup works even if an old main.js without the loader is cached.
            ->assertSee("typeof window.loadModalBody === 'function'", false);

        $this->get(route('login'))->assertOk()->assertSee($this->versioned('assets/js/main.js'), false);
    }
}
