<?php

namespace App\Services;

use App\Models\Ballot;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Events\VotingUpdated;
use App\Support\SafeBroadcast;

class BallotReviewService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Devices that cast many ballots. Online votes are flagged sooner. At a venue many phones share one
     * network, so the bar is higher. A flag is advice for the administrator, never an automatic block.
     *
     * @return array{threshold: int, clusters: list<array<string, mixed>>}
     */
    public function clusters(Event $event): array
    {
        $voting = EventVoting::where('event_id', $event->id)->first();
        $threshold = ($voting?->mode ?? 'in_person') === 'online' ? 3 : 15;

        $groups = Ballot::where('event_id', $event->id)->where('status', 'valid')
            ->select('device_hash', DB::raw('count(*) as total'), DB::raw('min(created_at) as first_at'), DB::raw('max(created_at) as last_at'))
            ->groupBy('device_hash')
            ->havingRaw('count(*) >= ?', [$threshold])
            ->orderByDesc('total')
            ->get();

        $ids = Ballot::where('event_id', $event->id)->where('status', 'valid')
            ->whereIn('device_hash', $groups->pluck('device_hash'))->get(['id', 'device_hash'])->groupBy('device_hash');

        return [
            'threshold' => $threshold,
            'clusters' => $groups->map(fn ($g) => [
                'device' => substr($g->device_hash, 0, 8),
                'count' => (int) $g->total,
                'first_at' => $g->first_at,
                'last_at' => $g->last_at,
                'ballot_ids' => ($ids->get($g->device_hash) ?? collect())->pluck('id')->all(),
            ])->values()->all(),
        ];
    }

    /** @param list<int> $ids */
    public function invalidate(Event $event, array $ids, string $reason, User $actor): int
    {
        return $this->change($event, $ids, 'invalid', $reason, $actor);
    }

    /** @param list<int> $ids */
    public function restore(Event $event, array $ids, User $actor): int
    {
        return $this->change($event, $ids, 'valid', null, $actor);
    }

    /** @param list<int> $ids */
    private function change(Event $event, array $ids, string $to, ?string $reason, User $actor): int
    {
        return DB::transaction(function () use ($event, $ids, $to, $reason, $actor) {
            $count = Ballot::where('event_id', $event->id)->whereIn('id', $ids)
                ->where('status', $to === 'invalid' ? 'valid' : 'invalid')
                ->update(['status' => $to, 'invalid_reason' => $reason]);

            if ($count > 0) {
                $this->audit->log($to === 'invalid' ? 'voting.ballots_invalidated' : 'voting.ballots_restored', $event, [
                    'event' => $event->code, 'count' => $count, 'reason' => $reason,
                ], $actor);
                SafeBroadcast::afterCommit(new VotingUpdated($event->id));
            }

            return $count;
        });
    }

        /** The votes taken out of the count, newest first. They can be restored. @return list<array<string, mixed>> */
    public function removed(Event $event): array
    {
        return Ballot::where('event_id', $event->id)->where('status', 'invalid')->orderByDesc('id')->limit(200)->get()
            ->map(fn (Ballot $b) => [
                'id' => $b->id,
                'voter_type' => $b->voter_type,
                'device' => substr($b->device_hash, 0, 8),
                'reason' => $b->invalid_reason,
                'removed_at' => $b->updated_at?->toIso8601String(),
            ])->values()->all();
    }
}