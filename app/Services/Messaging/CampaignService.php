<?php

namespace App\Services\Messaging;

use App\Models\MessageCampaign;
use App\Models\MessageCampaignRecipient as Recipient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Creating and sending custom messages. Sending has no queue worker: the
 * campaign page asks for the next few messages again and again (sendNext)
 * until none are left, so it can be paused and resumed any time.
 */
class CampaignService
{
    /** Messages sent per sendNext() call: each can take up to ~10s. */
    public const CHUNK = 4;

    /** A message claimed this long ago but never finished (tab closed mid-chunk) is tried again. */
    public const STALE_MINUTES = 5;

    public function __construct(private MessageAudienceService $audience, private MessageGateway $gateway) {}

    public function create(int $eventId, string $channel, string $body, array $audience, ?int $userId): MessageCampaign
    {
        $rows = $this->audience->messages($eventId, $audience, $channel, $body);

        $campaign = DB::transaction(function () use ($eventId, $channel, $body, $audience, $userId, $rows) {
            $campaign = MessageCampaign::create([
                'event_id' => $eventId,
                'channel' => $channel,
                'body' => $body,
                'audience' => $audience,
                'status' => MessageCampaign::SENDING,
                'created_by' => $userId,
            ]);

            $now = now();
            foreach ($rows->chunk(500) as $chunk) {
                Recipient::insert($chunk->map(fn ($r) => $r + ['message_campaign_id' => $campaign->id, 'created_at' => $now, 'updated_at' => $now])->values()->all());
            }

            return $campaign;
        });

        $this->finishIfDone($campaign);

        activity('messaging')
            ->causedBy(auth()->user())
            ->performedOn($campaign)
            ->withProperties(['channel' => $channel, 'audience' => $audience, 'messages' => $rows->where('status', Recipient::PENDING)->count(), 'skipped' => $rows->where('status', Recipient::SKIPPED)->count()])
            ->log('Custom message created');

        return $campaign;
    }

    /** Send the next few pending messages. @return array{counts: array, done: bool, status: string} */
    public function sendNext(MessageCampaign $campaign): array
    {
        try {
            Cache::lock('message-campaign:'.$campaign->id, 120)->block(0, function () use ($campaign) {
                $campaign->refresh();
                if ($campaign->status !== MessageCampaign::SENDING) {
                    return;
                }

                // Claimed by a request that never finished: try again.
                $campaign->recipients()->where('status', Recipient::SENDING)
                    ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
                    ->update(['status' => Recipient::PENDING]);

                $batch = $campaign->recipients()->where('status', Recipient::PENDING)->orderBy('id')->limit(self::CHUNK)->get();
                if ($batch->isEmpty()) {
                    return;
                }
                Recipient::whereIn('id', $batch->pluck('id'))->update(['status' => Recipient::SENDING, 'updated_at' => now()]);

                foreach ($batch as $recipient) {
                    $result = $this->gateway->send($recipient->channel, (string) $recipient->phone, $recipient->message, $recipient->stage_id, (int) $campaign->event_id);
                    $recipient->update([
                        'status' => $result['ok'] ? Recipient::SENT : Recipient::FAILED,
                        'note' => $result['note'],
                        'sent_at' => $result['ok'] ? now() : null,
                    ]);
                }
            });
        } catch (LockTimeoutException) {
            // Another tab is sending this campaign right now; report progress only.
        }

        $this->finishIfDone($campaign);

        return $this->progress($campaign->refresh());
    }

    /** Failed messages go back in the queue; sent ones are never sent again. */
    public function retryFailed(MessageCampaign $campaign): int
    {
        $count = $campaign->recipients()->where('status', Recipient::FAILED)->update(['status' => Recipient::PENDING, 'note' => null]);
        if ($count > 0 && $campaign->status !== MessageCampaign::CANCELLED) {
            $campaign->update(['status' => MessageCampaign::SENDING]);
        }

        return $count;
    }

    public function cancel(MessageCampaign $campaign): int
    {
        $count = $campaign->recipients()->where('status', Recipient::PENDING)
            ->update(['status' => Recipient::SKIPPED, 'note' => 'Cancelled before sending']);
        $campaign->update(['status' => MessageCampaign::CANCELLED]);

        activity('messaging')->causedBy(auth()->user())->performedOn($campaign)
            ->withProperties(['not_sent' => $count])->log('Custom message cancelled');

        return $count;
    }

    public function progress(MessageCampaign $campaign): array
    {
        $counts = $campaign->statusCounts();
        $toSend = $counts[Recipient::PENDING] + $counts[Recipient::SENDING] + $counts[Recipient::SENT] + $counts[Recipient::FAILED];

        return [
            'counts' => $counts,
            'to_send' => $toSend,
            'percent' => $toSend > 0 ? (int) floor(($counts[Recipient::SENT] + $counts[Recipient::FAILED]) * 100 / $toSend) : 100,
            'done' => $campaign->status !== MessageCampaign::SENDING,
            'status' => $campaign->status,
        ];
    }

    private function finishIfDone(MessageCampaign $campaign): void
    {
        if ($campaign->status === MessageCampaign::SENDING
            && ! $campaign->recipients()->whereIn('status', [Recipient::PENDING, Recipient::SENDING])->exists()) {
            $campaign->update(['status' => MessageCampaign::DONE]);
        }
    }
}
