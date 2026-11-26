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

    /** @return array<string, mixed> For administrators. */
    public function tally(Event $event): array
    {
        $c = $this->compute($event);

        return [
            'style' => $c['style'],
            'summary' => ['valid_ballots' => $c['valid'], 'invalid_ballots' => $c['invalid']],
            'rows' => array_map(fn (array $r) => array_merge($r, [
                'percent' => $r['percent'] === null ? null : $this->scoring->decimal($r['percent']),
            ]), $c['rows']),
        ];
    }

    public function validBallots(Event $event): int
    {
        return Ballot::where('event_id', $event->id)->where('status', 'valid')->count();
    }

    /**
     * Each participant's audience score as a share of the leader (0 to 100, ten decimals). Empty without ballots.
     *
     * @return array<int, string>
     */
    public function percentages(Event $event): array
    {
        $map = [];
        foreach ($this->compute($event)['rows'] as $row) {
            if ($row['percent'] !== null) {
                $map[(int) $row['participant_id']] = $row['percent'];
            }
        }

        return $map;
    }

    /**
     * The ranked list that may be shown to people: no ids, no counts of ballots. Null without valid ballots.
     *
     * @return list<array<string, mixed>>|null
     */
    public function rankedRows(Event $event): ?array
    {
        $c = $this->compute($event);
        if ($c['valid'] === 0) {
            return null;
        }

        $rows = [];
        foreach ($c['rows'] as $r) {
            if ($r['rank'] === null) {
                continue;
            }
            $rows[] = [
                'number' => $r['number'],
                'name' => $r['name'],
                'team_name' => $r['team_name'],
                'rank' => $r['rank'],
                'tied' => $r['tied'],
                'score' => $this->format($c['style'], (string) $r['score']),
            ];
        }

        return $rows === [] ? null : $rows;
    }

    /** @return array{style: string, valid: int, invalid: int, rows: list<array<string, mixed>>} */
    private function compute(Event $event): array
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

        $valid = $this->validBallots($event);
        $invalid = Ballot::where('event_id', $event->id)->where('status', 'invalid')->count();

        $entries = [];
        $max = '0';
        foreach ($people as $person) {
            $row = $sums->get($person->id);
            $total = (string) ($row->total ?? 0);
            $entries[] = ['person' => $person, 'n' => (int) ($row->n ?? 0), 'total' => $total];
            if (bccomp($total, $max, 2) > 0) {
                $max = $total;
            }
        }

        $forRanking = [];
        $meta = [];
        foreach ($entries as $e) {
            $score = null;
            $percent = null;

            if ($valid > 0) {
                if ($style === 'stars') {
                    if ($e['n'] > 0) {
                        $average = bcdiv($e['total'], (string) $e['n'], ScoringService::SCALE);
                        $score = $this->scoring->round($average, 2);
                        $percent = bcmul($average, '20', ScoringService::SCALE);
                    } else {
                        $percent = '0';
                    }
                } else {
                    $score = bcadd($e['total'], '0', 2);
                    $percent = bccomp($max, '0', 2) > 0
                        ? bcdiv(bcmul($e['total'], '100', ScoringService::SCALE), $max, ScoringService::SCALE)
                        : '0';
                }
            }

            $forRanking[] = ['id' => $e['person']->id, 'score' => $score, 'order' => (int) $e['person']->presentation_order];
            $meta[$e['person']->id] = ['person' => $e['person'], 'votes' => $e['n'], 'score' => $score, 'percent' => $percent];
        }

        $policy = $this->results->policyFor($event);
        $rows = [];
        foreach ($this->ranking->rank($forRanking, (string) $policy['tie_policy']) as $placing) {
            $info = $meta[$placing['id']];
            $rows[] = [
                'participant_id' => $placing['id'],
                'number' => $info['person']->number,
                'name' => $info['person']->name,
                'team_name' => $info['person']->team_name,
                'votes' => $info['votes'],
                'score' => $info['score'],
                'percent' => $info['percent'],
                'rank' => $placing['rank'],
                'tied' => $placing['tied'],
            ];
        }

        return ['style' => $style, 'valid' => $valid, 'invalid' => $invalid, 'rows' => $rows];
    }

    /** Whole numbers for votes and points, two decimals for star averages. */
    private function format(string $style, string $score): string
    {
        return $style === 'stars' ? $score : rtrim(rtrim($score, '0'), '.');
    }
}