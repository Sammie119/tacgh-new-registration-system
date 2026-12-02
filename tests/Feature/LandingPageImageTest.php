<?php

namespace Tests\Feature;

use App\Models\Admin\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LandingPageImageTest extends TestCase
{
    use RefreshDatabase;

    private const LOGO = 'assets/img/tac-gh-logo.png';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /** An event whose flyer is stored the way uploads are ("public/events/<file>"), with a real fake file unless $withFile is false. */
    private function event(string $name, string $status, ?string $flyer = null, array $extra = [], bool $withFile = true): Event
    {
        if ($flyer && $withFile) {
            Storage::disk('public')->put("events/{$flyer}", UploadedFile::fake()->image($flyer)->getContent());
        }

        return Event::create(array_merge([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => $status, 'active_flag' => 1,
            'flyer_path' => $flyer ? "public/events/{$flyer}" : null,
            'created_by' => 1, 'updated_by' => 1,
        ], $extra));
    }

    private function shows(string $url)
    {
        return $this->get('/')->assertOk()->assertSee('src="'.$url.'"', false);
    }

    public function test_a_completed_events_flyer_is_not_shown(): void
    {
        // Regression: the first enabled event was used whatever its status.
        $this->event('Last Year', 'Completed', 'old.png');

        $this->shows(asset(self::LOGO))->assertDontSee('old.png');
    }

    public function test_a_pending_events_flyer_is_shown(): void
    {
        $this->event('Last Year', 'Completed', 'old.png');
        $this->event('Next Camp', 'Pending', 'next.png');

        $this->shows(asset('storage/events/next.png'))->assertDontSee('old.png');
    }

    public function test_in_progress_wins_over_pending_and_sooner_wins_between_pending(): void
    {
        $this->event('Later', 'Pending', 'later.png', ['start_date' => now()->addMonths(3)->toDateString()]);
        $this->event('Sooner', 'Pending', 'sooner.png', ['start_date' => now()->addMonth()->toDateString()]);
        $this->shows(asset('storage/events/sooner.png'));

        $this->event('Running', 'In-Progress', 'running.png', ['start_date' => now()->subDay()->toDateString()]);
        $this->shows(asset('storage/events/running.png'));
    }

    public function test_disabled_and_deleted_events_are_ignored(): void
    {
        $this->event('Disabled', 'Pending', 'disabled.png', ['active_flag' => 0]);
        $this->event('Deleted', 'Pending', 'deleted.png')->delete();

        $this->shows(asset(self::LOGO));
    }

    public function test_no_flyer_or_a_missing_file_falls_back(): void
    {
        $this->event('No Flyer', 'Pending');
        $this->event('Lost File', 'In-Progress', 'gone.png', withFile: false);
        $this->shows(asset(self::LOGO))->assertDontSee('gone.png');

        // A missing file is skipped in favour of the next event that has one.
        $this->event('Has Flyer', 'Pending', 'ok.png');
        $this->shows(asset('storage/events/ok.png'));
    }

    public function test_no_events_shows_the_default_image(): void
    {
        $this->shows(asset(self::LOGO));
    }
}
