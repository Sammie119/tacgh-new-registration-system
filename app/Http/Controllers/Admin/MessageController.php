<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\Utils;
use App\Http\Controllers\Controller;
use App\Models\BatchLog;
use App\Models\MessageCampaign;
use App\Models\MessageCampaignRecipient;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\MessageAudienceService;
use App\Services\Messaging\MessageTemplate;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Messages: staff send their own SMS / WhatsApp to registrants. */
class MessageController extends Controller
{
    public const MAX_LENGTH = 1000;

    public function __construct(private MessageAudienceService $audience, private CampaignService $campaigns) {}

    public function index()
    {
        $campaigns = MessageCampaign::with('sender')->where('event_id', get_logged_in_user_event_id())
            ->orderByDesc('id')->paginate(25);
        $campaigns->getCollection()->each(fn ($c) => $c->counts = $c->statusCounts());

        return view('admin.messages.index', ['campaigns' => $campaigns]);
    }

    public function create()
    {
        $eventId = get_logged_in_user_event_id();

        return view('admin.messages.create', [
            'filterOptions' => MessageAudienceService::FILTER_OPTIONS,
            'genders' => Utils::getLookups(2),
            'batches' => BatchLog::where('event_id', $eventId)->orderByDesc('id')->get(['id', 'batch_no', 'email', 'phone_number']),
            'tags' => MessageTemplate::TAGS,
            'channels' => MessageCampaign::CHANNELS,
            'maxLength' => self::MAX_LENGTH,
        ]);
    }

    /** "Pick people" search on the compose page. */
    public function people(Request $request)
    {
        return response()->json($this->audience->search(get_logged_in_user_event_id(), $request->query('search')));
    }

    /** How many will get it, and what a few of them will receive. */
    public function preview(Request $request)
    {
        [$channel, $body, $audience] = $this->validated($request);
        $rows = $this->audience->messages(get_logged_in_user_event_id(), $audience, $channel, $body);
        $toSend = $rows->where('status', MessageCampaignRecipient::PENDING);

        return response()->json([
            'people' => $rows->map(fn ($r) => ($r['stage_id'] ?? 'b'.$r['batch_log_id']))->unique()->count(),
            'channels' => collect($channel === 'both' ? ['sms', 'whatsapp'] : [$channel])->mapWithKeys(fn ($ch) => [$ch => [
                'send' => $toSend->where('channel', $ch)->count(),
                'skipped' => $rows->where('channel', $ch)->where('status', MessageCampaignRecipient::SKIPPED)->count(),
            ]]),
            'samples' => $toSend->take(5)->map(fn ($r) => ['name' => $r['name'], 'channel' => $r['channel'], 'phone' => $r['phone'], 'message' => $r['message']])->values(),
            'skipped_samples' => $rows->where('status', MessageCampaignRecipient::SKIPPED)->take(5)->map(fn ($r) => ['name' => $r['name'], 'channel' => $r['channel'], 'note' => $r['note']])->values(),
        ]);
    }

    public function store(Request $request)
    {
        [$channel, $body, $audience] = $this->validated($request);
        $eventId = get_logged_in_user_event_id();

        if ($this->audience->messages($eventId, $audience, $channel, $body)->where('status', MessageCampaignRecipient::PENDING)->isEmpty()) {
            throw ValidationException::withMessages(['audience' => 'Nobody can be reached with these choices. Check the filters or the channel.']);
        }

        $campaign = $this->campaigns->create($eventId, $channel, $body, $audience, auth()->id());

        return redirect()->route('messages.show', $campaign)->with('success', 'Message saved. Sending has started - keep this page open until it finishes.');
    }

    public function show(Request $request, $campaign)
    {
        $campaign = $this->campaign($campaign);
        $status = in_array($request->query('status'), MessageCampaignRecipient::STATUSES, true) ? $request->query('status') : null;

        return view('admin.messages.show', [
            'campaign' => $campaign->load('sender'),
            'progress' => $this->campaigns->progress($campaign),
            'recipients' => $campaign->recipients()->when($status, fn ($q) => $q->where('status', $status))->orderBy('id')->paginate(50)->withQueryString(),
            'status' => $status,
        ]);
    }

    public function sendNext($campaign)
    {
        return response()->json($this->campaigns->sendNext($this->campaign($campaign)));
    }

    public function retryFailed($campaign)
    {
        $count = $this->campaigns->retryFailed($this->campaign($campaign));

        return back()->with($count ? 'success' : 'warning', $count ? "{$count} failed ".str('message')->plural($count).' will be sent again.' : 'There are no failed messages to retry.');
    }

    public function cancel($campaign)
    {
        $campaign = $this->campaign($campaign);
        if ($campaign->status !== MessageCampaign::SENDING) {
            return back()->with('warning', 'This message is no longer sending.');
        }
        $count = $this->campaigns->cancel($campaign);

        return back()->with('success', "Sending stopped. {$count} ".str('message')->plural($count).' were not sent.');
    }

    /** Only this event's campaigns. */
    private function campaign($id): MessageCampaign
    {
        return MessageCampaign::where('event_id', get_logged_in_user_event_id())->findOrFail($id);
    }

    /** @return array{0: string, 1: string, 2: array} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'channel' => ['required', Rule::in(array_keys(MessageCampaign::CHANNELS))],
            'body' => ['required', 'string', 'max:'.self::MAX_LENGTH],
            'audience_type' => ['required', Rule::in(MessageAudienceService::TYPES)],
            'filters' => ['nullable', 'array'],
            'filters.*' => ['nullable', 'string', 'max:30'],
            'stage_ids' => [Rule::requiredIf($request->input('audience_type') === 'picked'), 'array'],
            'stage_ids.*' => ['integer'],
            'leaders' => ['nullable', Rule::in(['all', 'picked'])],
            'batch_ids' => [Rule::requiredIf($request->input('audience_type') === 'leaders' && $request->input('leaders') === 'picked'), 'array'],
            'batch_ids.*' => ['integer'],
        ], [
            'stage_ids.required' => 'Pick at least one person.',
            'batch_ids.required' => 'Pick at least one batch.',
        ], ['body' => 'message']);

        if ($unknown = MessageTemplate::unknownTags($data['body'])) {
            throw ValidationException::withMessages(['body' => 'Unknown placeholder: {'.implode('}, {', $unknown).'}.']);
        }

        $audience = match ($data['audience_type']) {
            'filters' => ['type' => 'filters', 'filters' => array_filter((array) ($data['filters'] ?? []), fn ($v) => $v !== null && $v !== '')],
            'picked' => ['type' => 'picked', 'stage_ids' => array_values(array_unique(array_map('intval', $data['stage_ids'] ?? [])))],
            'leaders' => ['type' => 'leaders', 'batch_ids' => ($data['leaders'] ?? 'all') === 'picked' ? array_values(array_unique(array_map('intval', $data['batch_ids'] ?? []))) : 'all'],
        };

        return [$data['channel'], $data['body'], $audience];
    }
}
