<?php

namespace Tests\Concerns;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use App\Models\User;
use App\Services\VotingService;
use Illuminate\Support\Collection;

trait CreatesVotingFixtures
{
    /** @return array{0: Event, 1: Collection, 2: User} event, participants, admin */
    protected function votingEvent(string $mode = 'in_person', string $style = 'pick', int $participants = 3, int $maxPicks = 1, bool $open = true): array
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->withStatus(EventStatus::InProgress)->create(['created_by' => $admin->id]);

        $people = collect(range(1, $participants))->map(fn (int $i) => Participant::factory()->create([
            'event_id' => $event->id, 'number' => (string) $i, 'presentation_order' => $i,
        ]));

        $voting = new EventVoting();
        $voting->event_id = $event->id;
        $voting->enabled = true;
        $voting->mode = $mode;
        $voting->style = $style;
        $voting->max_picks = $maxPicks;
        $voting->status = $open ? 'open' : 'not_started';
        $voting->settings_locked_at = $open ? now() : null;
        $voting->save();

        return [$event, $people, $admin];
    }

    /** @return list<array{label: string, code: string}> */
    protected function makeCodes(Event $event, User $admin, int $count = 3): array
    {
        return app(VotingService::class)->generateCodes($event, $count, 'Test', $admin);
    }

    protected function voteUrl(Event $event): string
    {
        return "/api/v1/public/events/{$event->code}/vote";
    }

    protected function votingUrl(Event $event, string $path = ''): string
    {
        return "/api/v1/events/{$event->id}/voting{$path}";
    }
}