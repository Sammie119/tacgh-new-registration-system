<?php

namespace Tests\Feature\Registrant;

use App\Jobs\SmsNotificationJob;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Same first name + surname + date of birth + phone may register only once per event. */
class DuplicateRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private int $titleId;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
        $this->titleId = Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Mr.', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->addDays(10)->toDateString(), 'end_date' => now()->addDays(12)->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => [$this->titleId], 'first_name' => 'Kwame', 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '0541234567', 'whatsapp_number' => '0541234567',
            'email' => 'kwame@example.com', 'profession' => 1, 'residence_country_id' => 64, 'languages_spoken' => 'English',
            'need_accommodation' => 1, 'emergency_contacts_name' => 'Ama Mensah', 'emergency_contacts_phone_number' => '0541234568',
            'disability' => 0, 'special_needs' => 'None', 'is_student' => 0,
        ], $overrides);
    }

    private function register(array $overrides = [])
    {
        return $this->from(route('registrant.registration'))->post(route('registrant.store'), $this->payload($overrides));
    }

    private function sentTo(string $class, string $phone, string $needle): bool
    {
        return Bus::dispatched($class)->contains(fn ($job) => (fn () => $this->to)->call($job) === $phone && str_contains((fn () => $this->msg)->call($job), $needle));
    }

    public function test_the_same_person_cannot_register_twice_and_can_have_their_token_resent(): void
    {
        $this->register()->assertRedirect(route('registrant_login'));
        $original = RegistrantStage::sole();
        Bus::fake(); // forget the registration messages

        // Same person, typed a little differently: refused, nothing saved or overwritten.
        $this->register(['first_name' => '  kwame ', 'surname' => 'MENSAH', 'phone_number' => '+233541234567', 'gender' => 2])
            ->assertRedirect(route('registrant.registration'))
            ->assertSessionHas('duplicate_registration');
        $this->assertSame(1, RegistrantStage::count());
        $this->assertSame($original->token, $original->fresh()->token);
        Bus::assertNotDispatched(SmsNotificationJob::class);

        $this->get(route('registrant.registration'))
            ->assertSee("You're already registered for this event.", false)
            ->assertSee('Resend my login token');

        $this->post(route('registrant.resend_token'))
            ->assertRedirect(route('registrant_login'))
            ->assertSessionHas('success', "We've sent your login details to the phone number you registered with.");
        $this->assertTrue($this->sentTo(SmsNotificationJob::class, '+233541234567', 'Login token : '.$original->token));

        // Asking again within 10 minutes sends nothing more.
        $this->register();
        $this->post(route('registrant.resend_token'));
        Bus::assertDispatchedTimes(SmsNotificationJob::class, 1);
    }

    public function test_a_different_name_phone_or_event_is_a_different_person(): void
    {
        $this->register();
        $this->register(['first_name' => 'Kofi']);                     // twin: same phone, birthday and gender
        $this->register(['phone_number' => '0241112222']);            // different phone

        $this->assertSame(3, RegistrantStage::count());
        $this->assertSame(['Kwame', 'Kofi', 'Kwame'], RegistrantStage::orderBy('id')->pluck('first_name')->all());

        $this->event->update(['status' => 'Completed']);
        Event::create(['name' => 'Youth Camp', 'description' => 'd', 'code_prefix' => 'YC', 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->register()->assertRedirect(route('registrant_login'));
        $this->assertSame(4, RegistrantStage::count());
    }

    public function test_resend_needs_a_duplicate_found_in_this_session(): void
    {
        $this->register();
        Bus::fake();

        $this->post(route('registrant.resend_token'))->assertRedirect(route('registrant.registration'));
        Bus::assertNothingDispatched();
    }

    public function test_a_batch_member_is_pointed_to_their_batch_leader(): void
    {
        RegistrantStage::create(['title' => $this->titleId, 'first_name' => 'Kwame', 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '+233541234567', 'email' => 'lead@example.com', 'address' => 'N/A',
            'position_held' => 1, 'profession' => 1, 'residence_country_id' => 64, 'languages_spoken' => 'English', 'need_accommodation' => 0,
            'emergency_contacts_name' => 'N/A', 'event_id' => $this->event->id, 'disability' => 0, 'token' => 'MEMBER1', 'batch_no' => 77]);

        $this->register()->assertSessionHas('duplicate_registration');
        $this->post(route('registrant.resend_token'));

        $this->assertTrue($this->sentTo(SmsNotificationJob::class, '+233541234567', 'Please ask your batch leader'));
        $this->assertFalse(Bus::dispatched(SmsNotificationJob::class)->contains(fn ($job) => str_contains((fn () => $this->msg)->call($job), 'MEMBER1')));
    }

    private function upload(array $people)
    {
        $csv = "title,first_name,surname,gender,date_of_birth,marital_status,nationality,phone_number,position_held,profession,residence_country,languages_spoken,need_accommodation,disability,special_needs\n";
        foreach ($people as [$first, $surname, $dob, $phone]) {
            $csv .= "Mr.,{$first},{$surname},Male,{$dob},Single,Ghana,{$phone},Member,Teacher,Ghana,English,yes,no,None\n";
        }

        return $this->from(route('registrant.registration'))->post(route('registrant.batch'), [
            'email' => 'lead@example.com', 'phone_number' => '0249998888', 'is_student' => 0,
            'file' => UploadedFile::fake()->createWithContent('batch.csv', $csv),
        ]);
    }

    public function test_a_batch_keeps_already_registered_and_repeated_people_without_registering_them_again(): void
    {
        $this->register();
        $kwame = RegistrantStage::sole();

        $this->upload([
            ['Ama', 'Owusu', '1995-05-05', '0201111111'],
            ['kwame', 'mensah', '01/01/1990', '0541234567'],   // row 3: registered individually
            ['Yaw', 'Boateng', '2000-02-02', '0202222222'],
            ['AMA', 'OWUSU', '05/05/1995', '+233201111111'],    // row 5: row 2 again
        ])->assertRedirect(route('registrant_login'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '2 new members registered.')
                && str_contains($m, '1 already registered and 1 listed twice were not added again'));

        // Only the two new people were created; Kwame's own record is untouched.
        $batch = BatchLog::sole();
        $this->assertSame(3, RegistrantStage::count());
        $this->assertSame(['Ama', 'Yaw'], RegistrantStage::where('batch_no', $batch->batch_no)->orderBy('first_name')->pluck('first_name')->all());
        $this->assertSame(0, (int) $kwame->fresh()->batch_no);
        // No WhatsApp number given: falls back to the phone instead of crashing.
        $this->assertSame('+233249998888', $batch->whatsapp_number);

        $existing = BatchUploadMatch::where('kind', BatchUploadMatch::EXISTING)->sole();
        $this->assertSame([3, $kwame->id, $batch->id], [(int) $existing->row_no, (int) $existing->stage_id, (int) $existing->batch_log_id]);
        $repeat = BatchUploadMatch::where('kind', BatchUploadMatch::REPEAT)->sole();
        $this->assertSame([5, 2], [(int) $repeat->row_no, (int) $repeat->first_row]);
    }

    public function test_a_batch_of_people_who_are_all_already_registered_still_goes_through(): void
    {
        $this->register();

        $this->upload([['Kwame', 'Mensah', '1990-01-01', '0541234567']])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Everyone in your upload was already registered for this event'));

        $this->assertSame(1, RegistrantStage::count());
        $this->assertSame(1, BatchLog::count());
        $this->assertSame(1, BatchUploadMatch::count());
    }

    public function test_someone_in_an_earlier_batch_is_shown_as_existing_in_the_next(): void
    {
        $this->upload([['Yaw', 'Boateng', '2000-02-02', '0202222222']]);
        $this->upload([['Yaw', 'Boateng', '2000-02-02', '0202222222'], ['Esi', 'Arthur', '1999-09-09', '0203333333']])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 new member registered. 1 already registered was not added again'));

        $this->assertSame(1, RegistrantStage::where('first_name', 'Yaw')->count());
        $this->assertSame(2, BatchLog::count());
    }

    public function test_a_bad_row_still_rejects_the_whole_upload(): void
    {
        $this->upload([['Ama', 'Owusu', '31/02/1995', '0201111111']])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Batch upload failed - nothing was registered.'));

        $this->assertSame(0, BatchLog::count());
        $this->assertSame(0, BatchUploadMatch::count());
    }

    public function test_the_duplicates_report_lists_the_same_person_twice(): void
    {
        foreach ([0, 55] as $batch) {
            RegistrantStage::create(['title' => $this->titleId, 'first_name' => 'Sylvia', 'surname' => 'Aryeetey', 'gender' => 2, 'date_of_birth' => '2005-04-14',
                'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '+233270999004', 'email' => 's@example.com', 'address' => 'N/A',
                'position_held' => 1, 'profession' => 1, 'residence_country_id' => 64, 'languages_spoken' => 'English', 'need_accommodation' => 0,
                'emergency_contacts_name' => 'N/A', 'event_id' => $this->event->id, 'disability' => 0, 'token' => 'S'.$batch, 'batch_no' => $batch]);
        }

        $this->artisan('registrants:duplicates', ['--event' => $this->event->id])
            ->expectsOutputToContain('1 people registered more than once')
            ->assertSuccessful();
    }
}
