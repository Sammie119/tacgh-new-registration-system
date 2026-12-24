<?php

namespace Tests\Feature;

use App\Jobs\SmsNotificationJob;
use App\Jobs\WhatsappNotificationJob;
use App\Models\NotificationLog;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationLogTest extends TestCase
{
    use RefreshDatabase;

    // SMSNotify::sendSms() makes raw curl_exec() calls, which can't be
    // intercepted with Http::fake(). Partial-mocking the job lets us test
    // the logging logic in handle() without a real network call.

    public function test_sms_job_records_a_successful_notification_log(): void
    {
        $job = \Mockery::mock(SmsNotificationJob::class, ['+233541234567', 'Hello', 42])->makePartial();
        $job->shouldReceive('sendSms')->once()->andReturn([
            'status' => 'success', 'code' => '2000', 'message' => 'messages sent successfully',
        ]);

        $job->handle();

        $this->assertDatabaseHas('notification_logs', [
            'channel' => 'sms',
            'recipient' => '+233541234567',
            'success' => 1,
            'registrant_id' => 42,
        ]);
    }

    public function test_sms_job_records_a_failed_notification_log(): void
    {
        $job = \Mockery::mock(SmsNotificationJob::class, ['+233541234567', 'Hello', null])->makePartial();
        $job->shouldReceive('sendSms')->once()->andReturn([
            'code' => -99, 'message' => 'Sorry some error occurred',
        ]);

        $job->handle();

        $this->assertDatabaseHas('notification_logs', [
            'channel' => 'sms',
            'recipient' => '+233541234567',
            'success' => 0,
        ]);
    }

    public function test_sms_job_records_the_registrants_event_id(): void
    {
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => 'Ama', 'surname' => 'Mensah', 'gender' => 1,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => '+233541234567', 'email' => 'ama@example.com', 'address' => 'Address',
            'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => 7, 'disability' => 0, 'token' => 'TOK1',
        ]);

        $job = \Mockery::mock(SmsNotificationJob::class, [$stage->phone_number, 'Hello', $stage->id])->makePartial();
        $job->shouldReceive('sendSms')->once()->andReturn(['code' => '2000']);

        $job->handle();

        $this->assertDatabaseHas('notification_logs', [
            'registrant_id' => $stage->id,
            'event_id' => 7,
        ]);
    }

    // WhatsApp goes through ChatbotsAfrica with Laravel's Http client, so it is faked.

    private function chatbotsAfrica(): void
    {
        config(['reg_notification.whatsapp_chatbotsafrica' => ['api_key' => 'wa_live_test', 'base_url' => 'https://api.chatbotsafrica.com/api/v1.0']]);
    }

    public function test_whatsapp_job_sends_through_chatbotsafrica_and_logs_success(): void
    {
        $this->chatbotsAfrica();
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['status' => 'success', 'message_id' => 'wamid.HBgMMjMzNTQxMjM0NTY3FQIAERgS'])]);

        $this->assertTrue((new WhatsappNotificationJob('+233541234567', 'Hello', 42))->handle());

        Http::assertSent(fn ($request) => $request->url() === 'https://api.chatbotsafrica.com/api/v1.0/send/message'
            && $request['apikey'] === 'wa_live_test'
            && $request['destination'] === '233541234567'
            && $request['message'] === 'Hello');
        $this->assertDatabaseHas('notification_logs', ['channel' => 'whatsapp', 'success' => 1, 'registrant_id' => 42]);
        $this->assertStringContainsString('wamid.', NotificationLog::sole()->response);
    }

    public function test_whatsapp_local_number_is_sent_in_international_format(): void
    {
        $this->chatbotsAfrica();
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['status' => 'success'])]);

        (new WhatsappNotificationJob('0541234567', 'Hello'))->handle();

        Http::assertSent(fn ($request) => $request['destination'] === '233541234567');
    }

    public function test_whatsapp_job_keeps_chatbotsafricas_validation_errors(): void
    {
        $this->chatbotsAfrica();
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['errors' => ['The destination field is required.']], 422)]);

        $job = new WhatsappNotificationJob('+233541234567', 'Hello');

        $this->assertFalse($job->handle());
        $this->assertSame('The destination field is required.', $job->error());
        $this->assertDatabaseHas('notification_logs', ['channel' => 'whatsapp', 'success' => 0]);
    }

    public function test_whatsapp_job_reports_a_refusal_in_a_200_reply(): void
    {
        $this->chatbotsAfrica();
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['status' => 'error', 'message' => 'Outside the 24 hour window'])]);

        $job = new WhatsappNotificationJob('+233541234567', 'Hello');

        $this->assertFalse($job->handle());
        $this->assertSame('Outside the 24 hour window', $job->error());
    }

    public function test_whatsapp_job_treats_success_false_as_a_refusal(): void
    {
        $this->chatbotsAfrica();
        Http::fake(['api.chatbotsafrica.com/*' => Http::response(['success' => false, 'message' => 'Insufficient wallet balance'])]);

        $job = new WhatsappNotificationJob('+233541234567', 'Hello');

        $this->assertFalse($job->handle());
        $this->assertSame('Insufficient wallet balance', $job->error());
    }

    public function test_whatsapp_job_records_a_connection_failure(): void
    {
        $this->chatbotsAfrica();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Operation timed out'));

        $job = new WhatsappNotificationJob('+233541234567', 'Hello');

        $this->assertFalse($job->handle());
        $this->assertStringStartsWith('Could not reach ChatbotsAfrica: Operation timed out', NotificationLog::sole()->response);
    }

    public function test_whatsapp_without_an_api_key_sends_nothing(): void
    {
        config(['reg_notification.whatsapp_chatbotsafrica.api_key' => '']);
        Http::fake();

        $job = new WhatsappNotificationJob('+233541234567', 'Hello');

        $this->assertFalse($job->handle());
        $this->assertStringContainsString('CHATBOTSAFRICA_API_KEY', $job->error());
        Http::assertNothingSent();
    }
}
