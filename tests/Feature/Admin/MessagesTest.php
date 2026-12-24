<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Http\Middleware\EnsureWriteAccess;
use App\Jobs\SmsNotificationJob;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\MessageCampaign;
use App\Models\MessageCampaignRecipient;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\MessageGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Messages: staff send custom SMS / WhatsApp to registrants. */
class MessagesTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $admin;

    private int $seq = 0;

    /** What the fake gateway was asked to send: [channel, to, text]. */
    private array $sent = [];

    /** Numbers the fake gateway fails for. */
    private array $failFor = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = $this->makeEvent('Campmeeting 2026');
        $this->admin = $this->userWith([RolesEnum::SUPERADMIN->value => null]);

        // No real SMS / WhatsApp: record what would be sent.
        $this->app->instance(MessageGateway::class, new class($this) extends MessageGateway
        {
            public function __construct(private MessagesTest $test) {}

            public function send(string $channel, string $to, string $text, ?int $stageId, ?int $eventId): array
            {
                return $this->test->fakeSend($channel, $to, $text);
            }
        });
    }

    public function fakeSend(string $channel, string $to, string $text): array
    {
        $this->sent[] = [$channel, $to, $text];
        $fail = in_array($to, $this->failFor, true);

        return ['ok' => ! $fail, 'note' => $fail ? 'Rejected' : null];
    }

    private function makeEvent(string $name): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function userWith(array $roles): User
    {
        $user = User::factory()->create(['event_id' => $this->event->id, 'name' => 'Admin Person']);
        foreach ($roles as $name => $access) {
            $role = Role::firstOrCreate(['name' => $name]);
            $user->assignRole($role);
            if ($access) {
                AssignPermissionToRole::create([
                    'user_id' => $user->id, 'role_id' => $role->id,
                    'permission_id' => Permission::firstOrCreate(['name' => $access])->id,
                    'created_by' => 1, 'updated_by' => 1,
                ]);
            }
        }

        return $user;
    }

    /** $fee null = not confirmed. */
    private function person(string $first, array $attrs = [], ?float $fee = 500, float $paid = 0, ?int $room = null, ?Event $event = null): RegistrantStage
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create($attrs + [
            'title' => 1, 'first_name' => $first, 'surname' => 'Mensah', 'gender' => 3, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'N/A', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 64, 'languages_spoken' => 'English',
            'need_accommodation' => 0, 'emergency_contacts_name' => 'N/A', 'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0,
            'token' => "TOK{$i}", 'batch_no' => 0,
        ]);
        if ($fee !== null) {
            Registrant::create(['registration_no' => "EV-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee, 'room_no' => $room]);
            if ($paid > 0) {
                OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'amount_paid' => $paid, 'amount_to_pay' => $fee, 'approved' => 1, 'payment_token' => "P{$i}"]);
            }
        }

        return $stage;
    }

    private function send(array $data)
    {
        return $this->actingAs($this->admin)->post(route('messages.store'), $data + ['channel' => 'sms', 'audience_type' => 'filters', 'body' => 'Hello {first_name}']);
    }

    private function campaign(): MessageCampaign
    {
        return MessageCampaign::latest('id')->firstOrFail();
    }

    private function sendAll(MessageCampaign $campaign): array
    {
        for ($i = 0; $i < 50; $i++) {
            $progress = $this->actingAs($this->admin)->postJson(route('messages.send_next', $campaign->id))->assertOk()->json();
            if ($progress['done']) {
                return $progress;
            }
        }
        $this->fail('Sending never finished');
    }

    // ---- Access ----

    public function test_only_system_admin_and_super_admin_can_use_messages(): void
    {
        $this->actingAs($this->admin)->get(route('messages'))->assertOk()->assertSee('New message');
        $this->actingAs($this->admin)->get(route('messages.create'))->assertOk();
        $this->actingAs($this->userWith([RolesEnum::SYSTEMADMIN->value => null]))->get(route('messages.create'))->assertOk();

        foreach ([RolesEnum::FINANCE, RolesEnum::REGISTRAR, RolesEnum::ROOMALLOCATOR] as $role) {
            $user = $this->userWith([$role->value => null]);
            $this->actingAs($user)->get(route('messages'))->assertForbidden();
            $this->actingAs($user)->post(route('messages.store'), ['channel' => 'sms', 'audience_type' => 'filters', 'body' => 'Hi'])->assertForbidden();
        }
        $this->assertSame(0, MessageCampaign::count());
    }

    public function test_a_read_only_admin_cannot_send(): void
    {
        $this->person('Kofi');
        $readOnly = $this->userWith([RolesEnum::SUPERADMIN->value => 'Read']);

        $this->actingAs($readOnly)->get(route('messages.create'))->assertOk();
        $this->actingAs($readOnly)->post(route('messages.store'), ['channel' => 'sms', 'audience_type' => 'filters', 'body' => 'Hi'])
            ->assertSessionHas('error', EnsureWriteAccess::MESSAGE);
        $this->assertSame(0, MessageCampaign::count());
    }

    public function test_the_sidebar_shows_messages_to_admins_only(): void
    {
        $this->actingAs($this->admin)->get(route('messages'))->assertSee(route('messages'), false);
        $finance = $this->userWith([RolesEnum::FINANCE->value => null]);
        $this->actingAs($finance)->get(route('payments'))->assertDontSee(route('messages').'"', false);
    }

    // ---- Recipients ----

    public function test_filters_pick_the_right_people_of_this_event_only(): void
    {
        $unpaid = $this->person('Unpaid', fee: 500);
        $part = $this->person('Part', fee: 500, paid: 100);
        $this->person('Paid', fee: 500, paid: 500);
        $this->person('Unconfirmed', fee: null);
        $this->person('Batchmember', ['batch_no' => 77], fee: 500);
        $this->person('Elsewhere', fee: 500, event: $this->makeEvent('Other event'));

        $this->send(['filters' => ['payment' => 'unpaid', 'registration' => 'individual']])->assertRedirect();
        $this->assertEqualsCanonicalizing([$unpaid->id], $this->campaign()->recipients()->pluck('stage_id')->all());

        $this->send(['filters' => ['payment' => 'partial']]);
        $this->assertEqualsCanonicalizing([$part->id], $this->campaign()->recipients()->pluck('stage_id')->all());

        $this->send(['filters' => ['confirmed' => 'no']]);
        $this->assertSame(['UNCONFIRMED MENSAH'], $this->campaign()->recipients()->pluck('name')->all());

        $this->send(['filters' => ['registration' => 'batch']]);
        $this->assertSame(['BATCHMEMBER MENSAH'], $this->campaign()->recipients()->pluck('name')->all());

        $this->send([]);
        $this->assertSame(5, $this->campaign()->recipients()->count()); // not the other event's person
    }

    public function test_room_filter_and_room_placeholder(): void
    {
        $this->person('Noroom', fee: 500);
        $this->person('Unconfirmed', fee: null);

        $this->send(['filters' => ['room' => 'no'], 'body' => 'Hi {first_name}, room: {room}.']);

        $this->assertSame(['Hi Noroom, room: .'], $this->campaign()->recipients()->pluck('message')->all());
    }

    public function test_hand_picked_people_from_another_event_are_ignored(): void
    {
        $kofi = $this->person('Kofi');
        $this->person('Ama');
        $stranger = $this->person('Stranger', event: $this->makeEvent('Other event'));

        $this->send(['audience_type' => 'picked', 'stage_ids' => [$kofi->id, $stranger->id]])->assertRedirect();

        $this->assertSame([$kofi->id], $this->campaign()->recipients()->pluck('stage_id')->all());
    }

    public function test_picking_nobody_is_refused(): void
    {
        $this->send(['audience_type' => 'picked'])->assertSessionHasErrors('stage_ids');
        $this->assertSame(0, MessageCampaign::count());
    }

    public function test_batch_leaders_get_it_on_their_own_numbers(): void
    {
        $a = BatchLog::create(['batch_no' => 11, 'event_id' => $this->event->id, 'email' => 'a@example.com', 'phone_number' => '0244000001', 'whatsapp_number' => '+233244000009', 'confirmed' => 'No', 'token' => 'BATCHA', 'total_registration_fees' => 0]);
        BatchLog::create(['batch_no' => 12, 'event_id' => $this->event->id, 'email' => 'b@example.com', 'phone_number' => '+233244000002', 'confirmed' => 'No', 'token' => 'BATCHB', 'total_registration_fees' => 0]);
        $this->person('Member', ['batch_no' => 11], fee: 300);

        $this->send(['audience_type' => 'leaders', 'leaders' => 'picked', 'batch_ids' => [$a->id], 'channel' => 'both',
            'body' => 'Batch {batch_no}: {members} members, balance GHS {balance}, token {token}.']);

        $rows = $this->campaign()->recipients()->orderBy('channel')->get();
        $this->assertSame(['sms', 'whatsapp'], $rows->pluck('channel')->all());
        $this->assertSame(['+233244000001', '+233244000009'], $rows->pluck('phone')->all());
        $this->assertSame('Batch 11: 1 members, balance GHS 300.00, token BATCHA.', $rows->first()->message);
        $this->assertSame($a->id, (int) $rows->first()->batch_log_id);

        $this->send(['audience_type' => 'leaders', 'leaders' => 'all']);
        $this->assertSame(2, $this->campaign()->recipients()->count());
    }

    // ---- Message text ----

    public function test_placeholders_are_filled_for_each_person(): void
    {
        $this->person('Kofi', fee: 500, paid: 150);
        $this->person('Esi', ['batch_no' => 5], fee: null);

        $this->send(['body' => 'Hello {first_name} ({reg_no}), {event}: fee {fee}, paid {paid}, balance {balance}. Token {token}.']);

        $messages = $this->campaign()->recipients()->orderBy('id')->pluck('message')->all();
        $this->assertSame('Hello Kofi (EV-26-1), Campmeeting 2026: fee 500.00, paid 150.00, balance 350.00. Token TOK1.', $messages[0]);
        // Not confirmed, and a batch member (signs in with the batch token): those values are empty.
        $this->assertSame('Hello Esi (), Campmeeting 2026: fee , paid , balance . Token .', $messages[1]);
    }

    public function test_an_unknown_placeholder_is_refused(): void
    {
        $this->person('Kofi');

        $this->send(['body' => 'Hello {firstname}'])->assertSessionHasErrors(['body' => 'Unknown placeholder: {firstname}.']);
        $this->assertSame(0, MessageCampaign::count());
    }

    public function test_preview_shows_counts_and_sample_messages_without_saving(): void
    {
        $this->person('Kofi');
        $this->person('Yaw', ['phone_number' => '+447700900123']);

        $this->actingAs($this->admin)->postJson(route('messages.preview'), ['channel' => 'both', 'audience_type' => 'filters', 'body' => 'Hi {first_name}'])
            ->assertOk()
            ->assertJsonPath('people', 2)
            ->assertJsonPath('channels.sms.send', 1)
            ->assertJsonPath('channels.sms.skipped', 1)
            ->assertJsonPath('channels.whatsapp.send', 2)
            ->assertJsonPath('samples.0.message', 'Hi Kofi')
            ->assertJsonPath('skipped_samples.0.note', 'SMS only goes to Ghana numbers');

        $this->assertSame(0, MessageCampaign::count());
    }

    // ---- Numbers ----

    public function test_numbers_sms_only_to_ghana_whatsapp_falls_back_to_phone(): void
    {
        $this->person('Local', ['phone_number' => '0244123456', 'whatsapp_number' => null]);
        $this->person('Abroad', ['phone_number' => '+447700900123', 'whatsapp_number' => '+447700900999']);

        $this->send(['channel' => 'both']);

        $rows = $this->campaign()->recipients()->get()->keyBy(fn ($r) => $r->name.'|'.$r->channel);
        $this->assertSame('+233244123456', $rows['LOCAL MENSAH|sms']->phone);
        $this->assertSame('+233244123456', $rows['LOCAL MENSAH|whatsapp']->phone);
        $this->assertSame('skipped', $rows['ABROAD MENSAH|sms']->status);
        $this->assertSame('+447700900999', $rows['ABROAD MENSAH|whatsapp']->phone);
        $this->assertSame('pending', $rows['ABROAD MENSAH|whatsapp']->status);
    }

    public function test_the_same_text_to_a_shared_phone_goes_once(): void
    {
        $this->person('Mum', ['phone_number' => '+233244000111']);
        $this->person('Child', ['phone_number' => '+233244000111']);

        $this->send(['body' => 'Camp starts Friday.']);
        $this->assertSame(1, $this->campaign()->recipients()->count());

        // Personalised: each gets their own.
        $this->send(['body' => 'Hi {first_name}, camp starts Friday.']);
        $this->assertSame(2, $this->campaign()->recipients()->count());
    }

    // ---- Sending ----

    public function test_sending_goes_in_chunks_until_finished_and_never_twice(): void
    {
        foreach (range(1, CampaignService::CHUNK + 2) as $i) {
            $this->person("P{$i}");
        }
        $this->failFor = ['+233540000002'];

        $this->send([])->assertRedirect(route('messages.show', $this->campaign()->id));
        $campaign = $this->campaign();

        $first = $this->actingAs($this->admin)->postJson(route('messages.send_next', $campaign->id))->assertOk()->json();
        $this->assertFalse($first['done']);
        $this->assertCount(CampaignService::CHUNK, $this->sent);

        $progress = $this->sendAll($campaign);
        $this->assertSame('done', $progress['status']);
        $this->assertSame(5, $progress['counts']['sent']);
        $this->assertSame(1, $progress['counts']['failed']);
        $this->assertCount(6, $this->sent);

        // Finished: asking again sends nothing.
        $this->actingAs($this->admin)->postJson(route('messages.send_next', $campaign->id))->assertOk();
        $this->assertCount(6, $this->sent);

        // Retry resends only the failed one.
        $this->failFor = [];
        $this->actingAs($this->admin)->post(route('messages.retry_failed', $campaign->id))->assertSessionHas('success');
        $this->sendAll($campaign->refresh());
        $this->assertCount(7, $this->sent);
        $this->assertSame('+233540000002', $this->sent[6][1]);
        $this->assertSame(6, $campaign->recipients()->where('status', 'sent')->count());

        $this->actingAs($this->admin)->get(route('messages.show', $campaign->id))->assertOk()->assertSee('Finished');
        $this->actingAs($this->admin)->get(route('messages'))->assertOk()->assertSee('Hello {first_name}');
    }

    public function test_stopping_leaves_the_rest_unsent(): void
    {
        foreach (range(1, CampaignService::CHUNK + 2) as $i) {
            $this->person("P{$i}");
        }
        $this->send([]);
        $campaign = $this->campaign();
        $this->actingAs($this->admin)->postJson(route('messages.send_next', $campaign->id));

        $this->actingAs($this->admin)->post(route('messages.cancel', $campaign->id))->assertSessionHas('success');

        $this->actingAs($this->admin)->postJson(route('messages.send_next', $campaign->id))->assertOk()->assertJsonPath('done', true);
        $this->assertCount(CampaignService::CHUNK, $this->sent);
        $this->assertSame(2, $campaign->recipients()->where('note', 'Cancelled before sending')->count());
    }

    public function test_a_message_stuck_mid_send_is_tried_again(): void
    {
        $this->person('Kofi');
        $this->send([]);
        $campaign = $this->campaign();
        $campaign->recipients()->update(['status' => MessageCampaignRecipient::SENDING, 'updated_at' => now()->subMinutes(10)]);

        $this->sendAll($campaign);

        $this->assertCount(1, $this->sent);
    }

    public function test_another_events_message_cannot_be_opened_or_sent(): void
    {
        $other = MessageCampaign::create(['event_id' => $this->makeEvent('Other')->id, 'channel' => 'sms', 'body' => 'x', 'status' => 'sending']);

        $this->actingAs($this->admin)->get(route('messages.show', $other->id))->assertNotFound();
        $this->actingAs($this->admin)->postJson(route('messages.send_next', $other->id))->assertNotFound();
    }

    public function test_pick_people_search(): void
    {
        $this->person('Kwabena');
        $this->person('Kwabena', event: $this->makeEvent('Other'));

        $this->actingAs($this->admin)->getJson(route('messages.people', ['search' => 'kwab']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'KWABENA MENSAH');
    }

    // ---- Jobs ----

    public function test_sms_job_reports_failure_when_the_provider_returns_an_error_string(): void
    {
        $job = \Mockery::mock(SmsNotificationJob::class, ['+233541234567', 'Hello', null, $this->event->id])->makePartial();
        $job->shouldReceive('sendSms')->once()->andReturn(json_encode(['code' => -99, 'message' => 'Sorry some error occurred']));

        $this->assertFalse($job->handle());
        $this->assertSame('Sorry some error occurred', $job->error());
        $this->assertDatabaseHas('notification_logs', ['channel' => 'sms', 'success' => 0, 'event_id' => $this->event->id]);
    }

    public function test_sms_job_keeps_mnotifys_reason_when_its_error_has_no_code(): void
    {
        $reason = 'this api key cannot be used from your ip address (154.161.61.90). add it to the key\'s allowed ip list on the developer page of your dashboard.';
        $job = \Mockery::mock(SmsNotificationJob::class, ['+233541234567', 'Hello', null, $this->event->id])->makePartial();
        $job->shouldReceive('sendSms')->once()->andReturn(['error' => $reason]);

        $this->assertFalse($job->handle());
        $this->assertSame($reason, $job->error());
        $this->assertStringContainsString('ip address', \App\Models\NotificationLog::sole()->response);
    }

    public function test_whatsapp_job_keeps_the_services_reason(): void
    {
        $job = \Mockery::mock(\App\Jobs\WhatsappNotificationJob::class, ['+233541234567', 'Hello'])->makePartial();
        $job->shouldReceive('sendWhatsApp')->once()->andReturn(['ok' => false, 'error' => 'Outside the 24 hour window', 'message_id' => null, 'raw' => '{"status":"error"}']);

        $this->assertFalse($job->handle());
        $this->assertSame('Outside the 24 hour window', $job->error());
    }

    public function test_a_failed_message_shows_the_services_reason(): void
    {
        $this->person('Kofi');
        $this->failFor = ['+233540000001'];
        $this->send([]);
        $campaign = $this->campaign();
        $this->sendAll($campaign);

        $this->actingAs($this->admin)->get(route('messages.show', [$campaign->id, 'status' => 'failed']))
            ->assertOk()->assertSee('Rejected');
    }
}
