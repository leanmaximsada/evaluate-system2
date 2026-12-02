<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Tells administrators that voting changed, so they re-fetch. Carries no counts, names or codes. */
class VotingUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly int $eventId) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("events.{$this->eventId}.voting")];
    }

    public function broadcastAs(): string
    {
        return 'voting.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['event_id' => $this->eventId, 'at' => now()->toIso8601String()];
    }
}