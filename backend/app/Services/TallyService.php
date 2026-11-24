<?php

namespace App\Services;

use App\Models\Ballot;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use Illuminate\Support\Facades\DB;

/** Counts valid ballots only. Ties follow the same policy as judge results. */
class TallyService
{
    public function __construct(
        private readonly RankingService $ranking,
        private readonly ScoringService $scoring,
        private readonly ResultService $results,
    ) {}

    /** @return array<string, mixed> */
    public function tally(Event $event): array
    {
        $voting = EventVoting::where('event_id', $event->id)->first();
        $style = $voting?->style ?? 'pick';

        $people = Participant::where('event_id', $event->id)->where('status', 'registered')->orderBy('presentation_order')->get();
        $sums = DB::table('ballot_items')
            ->join('ballots', 'ballots.id', '=', 'ballot_items.ballot_id')
            ->where('ballots.event_id', $event->id)->where('ballots.status', 'valid')
            ->groupBy('ballot_items.participant_id')
            ->selectRaw('ballot_items.participant_id as pid, sum(ballot_items.value) as total, count(*) as n')
            ->get()->keyBy('pid');

        $valid = Ballot::where('event_id', $event->id)->where('status', 'valid')->count();
        $invalid = Ballot::where('event_id', $event->id)->where('status', 'invalid')->count();

        $entries = [];
        $meta = [];

        foreach ($people as $person) {
            $row = $sums->get($person->id);
            $n = (int) ($row->n ?? 0);
            $total = (string) ($row->total ?? 0);

            $score = null;
            if ($valid > 0) {
                $score = $style === 'stars'
                    ? ($n > 0 ? $this->scoring->round(bcdiv($total, (string) $n, ScoringService::SCALE), 2) : null)
                    : bcadd($total, '0', 2);
            }

            $entries[] = ['id' => $person->id, 'score' => $score, 'order' => (int) $person->presentation_order];
            $meta[$person->id] = ['person' => $person, 'votes' => $n, 'score' => $score];
        }

        $policy = $this->results->policyFor($event);
        $rows = [];
        foreach ($this->ranking->rank($entries, (string) $policy['tie_policy']) as $placing) {
            $info = $meta[$placing['id']];
            $rows[] = [
                'participant_id' => $placing['id'],
                'number' => $info['person']->number,
                'name' => $info['person']->name,
                'team_name' => $info['person']->team_name,
                'votes' => $info['votes'],
                'score' => $info['score'],
                'rank' => $placing['rank'],
                'tied' => $placing['tied'],
            ];
        }

        return [
            'style' => $style,
            'summary' => ['valid_ballots' => $valid, 'invalid_ballots' => $invalid],
            'rows' => $rows,
        ];
    }
}