<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventVoting;

/**
 * The ranking people see: the judges' ranking, or the judges mixed with audience votes when the event
 * asks for it. Also builds the separate People's Choice list. Read-only: nothing is saved here.
 */
class DisplayRankingService
{
    public function __construct(
        private readonly ResultService $results,
        private readonly TallyService $tally,
        private readonly RankingService $ranking,
        private readonly ScoringService $scoring,
    ) {}

    public function voting(Event $event): ?EventVoting
    {
        return EventVoting::where('event_id', $event->id)->where('enabled', true)->first();
    }

    public function mixPercent(Event $event): int
    {
        $voting = $this->voting($event);

        return $voting ? (int) $voting->mix_audience_percent : 0;
    }

    /** @return array{enabled: bool, open: bool, valid_ballots: int, mix: int} */
    public function votingState(Event $event): array
    {
        $voting = $this->voting($event);

        return [
            'enabled' => $voting !== null,
            'open' => $voting?->isRunning() ?? false,
            'valid_ballots' => $voting ? $this->tally->validBallots($event) : 0,
            'mix' => $voting ? (int) $voting->mix_audience_percent : 0,
        ];
    }

    /**
     * One row per participant, best rank first, in the shape ResultService::rows() uses. With a mix, the
     * score is: judges x (100 - mix) / 100 + audience share x mix / 100, rounded to the event's precision.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(Event $event): array
    {
        $rows = $this->results->rows($event);
        $mix = $this->mixPercent($event);

        if ($mix === 0) {
            return $rows;
        }

        $percent = $this->tally->percentages($event);
        $policy = $this->results->policyFor($event);
        $precision = max(0, min(2, (int) $policy['score_precision']));

        $entries = [];
        $mixed = [];
        foreach ($rows as $row) {
            $id = (int) $row['participant_id'];
            $judge = $row['participant_status'] === 'registered' ? $row['aggregate_score'] : null;
            $score = null;

            if ($judge !== null) {
                $weighted = bcadd(
                    bcmul((string) (100 - $mix), (string) $judge, ScoringService::SCALE),
                    bcmul((string) $mix, $percent[$id] ?? '0', ScoringService::SCALE),
                    ScoringService::SCALE,
                );
                $score = $this->scoring->round(bcdiv($weighted, '100', ScoringService::SCALE), $precision);
            }

            $entries[] = ['id' => $id, 'score' => $score, 'order' => (int) $row['presentation_order']];
            $mixed[$id] = $score;
        }

        $placed = collect($this->ranking->rank($entries, (string) $policy['tie_policy']))->keyBy('id');

        foreach ($rows as &$row) {
            $id = (int) $row['participant_id'];
            $placing = $placed->get($id);

            $row['judge_score'] = $row['aggregate_score'];
            $row['audience_percent'] = isset($percent[$id]) ? $this->scoring->decimal($percent[$id]) : null;
            $row['aggregate_score'] = $mixed[$id] === null ? null : $this->scoring->decimal($mixed[$id]);
            $row['rank'] = $placing['rank'] ?? null;
            $row['is_tied'] = $placing['tied'] ?? false;
        }
        unset($row);

        usort($rows, fn (array $a, array $b) => (($a['rank'] ?? PHP_INT_MAX) <=> ($b['rank'] ?? PHP_INT_MAX))
            ?: ($a['presentation_order'] <=> $b['presentation_order']));

        return $rows;
    }

    /**
     * The People's Choice list: the top places of the audience vote. Public fields only. Null when
     * audience voting is off or has no valid votes.
     *
     * @return array{style: string, top: int, rows: list<array<string, mixed>>}|null
     */
    public function audience(Event $event, string $visibility): ?array
    {
        $voting = $this->voting($event);
        if (! $voting) {
            return null;
        }

        $ranked = $this->tally->rankedRows($event);
        if ($ranked === null) {
            return null;
        }

        $top = (int) $voting->people_choice_top;
        $out = [];
        foreach ($ranked as $row) {
            if ($row['rank'] > $top) {
                continue;
            }

            $item = ['number' => $row['number'], 'name' => $row['name'], 'team_name' => $row['team_name'], 'rank' => $row['rank'], 'tied' => $row['tied']];
            if ($visibility === 'rank_and_score') {
                $item['score'] = $row['score'];
            }
            $out[] = $item;
        }

        return $out === [] ? null : ['style' => $voting->style, 'top' => $top, 'rows' => $out];
    }
}