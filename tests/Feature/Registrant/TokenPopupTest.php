<?php

namespace Tests\Feature\Registrant;

use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\BatchLog;
use App\Models\RegistrantStage;
use App\Services\Registrant\RegistrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** After registering, the login page shows the new token once, with whether SMS / WhatsApp went out. */
class TokenPopupTest extends TestCase
{
    use RefreshDatabase;

    private int $titleId;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->titleId = Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Mr.', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->addDays(10)->toDateString(), 'end_date' => now()->addDays(12)->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function register(array $overrides = [])
    {
        return $this->from(route('registrant.registration'))->post(route('registrant.store'), array_merge([
            'title' => [$this->titleId], 'first_name' => 'Kwame', 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '0541234567', 'whatsapp_number' => '0541234567',
            'email' => 'kwame@example.com', 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English',
            'need_accommodation' => 1, 'emergency_contacts_name' => 'Ama Mensah', 'emergency_contacts_phone_number' => '0541234568',
            'disability' => 0, 'special_needs' => 'None', 'is_student' => 0,
        ], $overrides));
    }

    public function test_an_individual_sees_their_token_and_that_whatsapp_was_sent(): void
    {
        config(['reg_notification.whatsapp_chatbotsafrica.api_key' => 'test-key', 'reg_notification.whatsapp_chatbotsafrica.base_url' => 'https://api.chatbotsafrica.com']);
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['status' => 'success'])]);

        $response = $this->register(); // outside Ghana: WhatsApp only
        $token = RegistrantStage::sole()->token;

        $response->assertRedirect(route('registrant_login'))
            ->assertSessionHas('new_token', ['token' => $token, 'kind' => 'individual', 'login' => '+233541234567',
                'delivery' => ['whatsapp' => 'sent', 'sms' => 'skipped']])
            ->assertSessionHas('success', 'Registration Successful!! Your login token is shown below and was also sent to your phone.');

        $this->get(route('registrant_login'))
            ->assertSee('newTokenModal', false)
            ->assertSee($token)
            ->assertSee('Sent by WhatsApp')
            ->assertDontSee('SMS could not be sent')
            ->assertSee('value="+233541234567"', false);

        // Flash is gone: refreshing doesn't show it again.
        $this->get(route('registrant_login'))->assertDontSee('newTokenModal', false)->assertDontSee($token);
    }

    public function test_failed_messages_are_shown_in_the_popup(): void
    {
        Bus::fake(); // nothing reports success

        $this->register(['residence_country_id' => 64])
            ->assertSessionHas('new_token.delivery', ['whatsapp' => 'failed', 'sms' => 'failed'])
            ->assertSessionHas('success', "Registration Successful!! Your login token is shown below. We couldn't send it to your phone, so please write it down.");

        $this->get(route('registrant_login'))
            ->assertSee('WhatsApp could not be sent')
            ->assertSee('SMS could not be sent')
            ->assertSee(RegistrantStage::sole()->token);
    }

    public function test_a_batch_upload_shows_the_batch_token(): void
    {
        Bus::fake();

        $headers = 'title,first_name,surname,other_names,gender,date_of_birth,marital_status,nationality,phone_number,whatsapp_number,email,address,position_held,profession,residence_country,languages_spoken,need_accommodation,emergency_contacts_name,emergency_contacts_relationship,emergency_contacts_phone_number,attendance_type,disability,special_needs';
        $row = 'Mr,John,Doe,,Male,1990-01-01,Single,Ghana,0500000001,,john@example.com,Address 1,Member,Engineer,Ghana,English,1,Jane Doe,Sister,,In-Person,0,None';
        $path = tempnam(sys_get_temp_dir(), 'batch').'.csv';
        file_put_contents($path, $headers."\n".$row."\n");

        $request = new Request;
        $request->merge(['email' => 'lead@example.com', 'phone_number' => '0541234567', 'whatsapp_number' => '', 'is_student' => 0]);
        $request->files->set('file', new UploadedFile($path, 'batch.csv', 'text/csv', null, true));

        (new RegistrantService)->batchImportRegistration($request);
        @unlink($path);

        $batch = BatchLog::sole();
        $this->assertSame(['token' => $batch->token, 'kind' => 'batch', 'login' => '+233541234567',
            'delivery' => ['whatsapp' => 'failed', 'sms' => 'failed']], session('new_token'));

        $this->withSession(['new_token' => session('new_token')])->get(route('registrant_login'))
            ->assertSee('Your batch login token')
            ->assertSee($batch->token);
    }

    public function test_resending_a_token_never_shows_it_on_screen(): void
    {
        Bus::fake();
        $this->register();
        $token = RegistrantStage::sole()->token;
        $this->flushSession();

        $this->register(); // duplicate
        $this->post(route('registrant.resend_token'))->assertSessionMissing('new_token');
        $this->get(route('registrant_login'))->assertDontSee($token)->assertDontSee('newTokenModal', false);
    }
}
