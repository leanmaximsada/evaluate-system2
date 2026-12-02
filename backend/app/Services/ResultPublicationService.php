<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Events\PublicResultsChanged;
use App\Models\Ballot;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\ResultPublication;
use App\Models\User;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publishing freezes a copy of the public ranking. A published snapshot is never edited:
 * changes go through unpublish and republish with a correction reason (a new revision).
 */
class ResultPublicationService
{
    public function __construct(
        private readonly ResultService $results,
        private readonly DisplayRankingService $display,
        private readonly AuditLogger $audit,
    ) {}

    public function active(Event $event): ?ResultPublication
    {
        return ResultPublication::where('event_id', $event->id)->where('status', 'published')->first();
    }

    /** @param array{visibility: string, correction_reason?: ?string, accept_incomplete?: bool, people_choice?: bool} $data */
    public function publish(Event $event, array $data, User $actor): ResultPublication
    {
        return DB::transaction(function () use ($event, $data, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if ($event->status !== EventStatus::Completed) {
                throw ValidationException::withMessages(['event' => [__('Results can only be published after the event is completed.')]]);
            }
            if ($this->active($event)) {
                throw ValidationException::withMessages(['publication' => [__('This event already has published results. Unpublish them first, then republish with a correction reason.')]]);
            }

            $voting = EventVoting::where('event_id', $event->id)->where('enabled', true)->first();
            $mix = $this->display->mixPercent($event);
            $audienceOnly = $this->display->method($event) === 'audience';
            $withChoice = ! empty($data['people_choice']);

            if ($withChoice && ! $voting) {
                throw ValidationException::withMessages(['people_choice' => [__('Audience voting is not turned on for this event.')]]);
            }
            if ($voting && ($mix > 0 || $withChoice)) {
                if ($voting->isRunning()) {
                    throw ValidationException::withMessages(['voting' => [__('Close audience voting before publishing results that include audience votes.')]]);
                }
                if (! Ballot::where('event_id', $event->id)->where('status', 'valid')->exists()) {
                    throw ValidationException::withMessages([($mix > 0 ? 'results' : 'people_choice') => [__('There are no valid audience votes to publish.')]]);
                }
            }

            $this->results->recalculate($event);
            $rows = $this->display->rows($event);

            if (array_filter($rows, fn (array $r) => $r['rank'] !== null) === []) {
                throw ValidationException::withMessages(['results' => [__('There are no ranked participants to publish.')]]);
            }

            $incomplete = $audienceOnly ? 0 : count(array_filter($rows, fn (array $r) => $r['participant_status'] === 'registered' && ! $r['is_complete']));
            if ($incomplete > 0 && empty($data['accept_incomplete'])) {
                throw ValidationException::withMessages(['results' => [__(':count participants have incomplete evaluations. Review them, or confirm to publish anyway.', ['count' => $incomplete])]]);
            }

            $previous = ResultPublication::where('event_id', $event->id)->max('revision');
            $reason = trim((string) ($data['correction_reason'] ?? ''));
            if ($previous !== null && $reason === '') {
                throw ValidationException::withMessages(['correction_reason' => [__('A correction reason is required when republishing.')]]);
            }

            $policy = $this->results->policyFor($event);

            $publication = new ResultPublication();
            $publication->event_id = $event->id;
            $publication->revision = (int) $previous + 1;
            $publication->status = 'published';
            $publication->snapshot = [
                'meta' => [
                    'is_final' => true,
                    'visibility' => $data['visibility'],
                    'tie_policy' => $policy['tie_policy'],
                    'score_precision' => $policy['score_precision'],
                    'event_name' => $event->name,
                    'event_code' => $event->code,
                    // Audience only is judges 0 / audience 100, so the public screen can label it.
                    'mix' => $mix > 0 ? ['judges' => 100 - $mix, 'audience' => $mix] : null,
                ],
                'rows' => $this->snapshotRows($rows, $data['visibility']),
                'audience' => $withChoice ? $this->display->audience($event, $data['visibility']) : null,
            ];
            $publication->reveal_enabled = ! empty($data['reveal']);
            $publication->reveal_top = (int) ($data['reveal_top'] ?? 3);
            $publication->revealed_count = 0;
            $publication->published_by = $actor->id;
            $publication->published_at = Carbon::now();
            $publication->correction_reason = $reason !== '' ? $reason : null;
            $publication->save();

            $this->audit->log('results.published', $event, [
                'event' => $event->code,
                'revision' => $publication->revision,
                'visibility' => $data['visibility'],
                'incomplete_accepted' => $incomplete,
                'correction_reason' => $publication->correction_reason,
                'people_choice' => $withChoice,
                'audience_mix' => $mix,
            ], $actor);

            SafeBroadcast::afterCommit(new PublicResultsChanged($event->code, 'published', $publication->revision));

            return $publication;
        });
    }

    public function unpublish(Event $event, ?string $reason, User $actor): ResultPublication
    {
        return DB::transaction(function () use ($event, $reason, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            $publication = ResultPublication::where('event_id', $event->id)->where('status', 'published')->lockForUpdate()->first();
            if (! $publication) {
                throw ValidationException::withMessages(['publication' => [__('These results are not currently published.')]]);
            }

            $publication->status = 'unpublished';
            $publication->unpublished_by = $actor->id;
            $publication->unpublished_at = Carbon::now();
            $publication->save();

            $this->audit->log('results.unpublished', $event, [
                'event' => $event->code,
                'revision' => $publication->revision,
                'reason' => $reason,
            ], $actor);

            SafeBroadcast::afterCommit(new PublicResultsChanged($event->code, 'unpublished', $publication->revision));

            return $publication;
        });
    }

    /**
     * Only public fields. Judge identities, per-criterion scores and unranked participants never appear.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function snapshotRows(array $rows, string $visibility): array
    {
        $out = [];

        foreach ($rows as $row) {
            if ($row['rank'] === null) {
                continue;
            }

            $item = [
                'number' => $row['number'],
                'name' => $row['name'],
                'team_name' => $row['team_name'],
                'rank' => $row['rank'],
                'tied' => $row['is_tied'],
            ];
            if ($visibility === 'rank_and_score') {
                $item['score'] = $row['aggregate_score'];
            }

            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the current ranking people would see
     * @return array<string, mixed>
     */
    public function summary(Event $event, array $rows): array
    {
        $latest = ResultPublication::where('event_id', $event->id)->with('publisher:id,name')->orderByDesc('revision')->first();

        if (! $latest) {
            return ['status' => 'none', 'revision' => null, 'visibility' => null, 'is_final' => false, 'published_at' => null,
                'published_by' => null, 'unpublished_at' => null, 'needs_republish' => false];
        }

        $visibility = $latest->snapshot['meta']['visibility'] ?? 'rank_and_score';
        $active = $latest->status === 'published';

        // Loose comparison on purpose: PostgreSQL jsonb does not keep key order.
        $rowsChanged = $active && $this->snapshotRows($rows, $visibility) != ($latest->snapshot['rows'] ?? []);

        $audienceChanged = false;
        $stored = $latest->snapshot['audience'] ?? null;
        if ($active && is_array($stored)) {
            $audienceChanged = ($this->display->audience($event, $visibility)['rows'] ?? []) != ($stored['rows'] ?? []);
        }

        return [
            'status' => $latest->status,
            'revision' => $latest->revision,
            'visibility' => $visibility,
            'is_final' => (bool) ($latest->snapshot['meta']['is_final'] ?? false),
            'published_at' => $latest->published_at?->toIso8601String(),
            'published_by' => $latest->publisher?->name,
            'unpublished_at' => $latest->unpublished_at?->toIso8601String(),
            'needs_republish' => $rowsChanged || $audienceChanged,
        ];
    }

    /** @return array<string, mixed> */
    public function present(ResultPublication $publication, bool $withRows = false): array
    {
        $publication->loadMissing('publisher:id,name');

        return array_filter([
            'revision' => $publication->revision,
            'status' => $publication->status,
            'visibility' => $publication->snapshot['meta']['visibility'] ?? null,
            'is_final' => (bool) ($publication->snapshot['meta']['is_final'] ?? false),
            'published_at' => $publication->published_at?->toIso8601String(),
            'published_by' => $publication->publisher?->name,
            'unpublished_at' => $publication->unpublished_at?->toIso8601String(),
            'correction_reason' => $publication->correction_reason,
            'people_choice' => ! empty($publication->snapshot['audience']['rows']),
            'mix' => $publication->snapshot['meta']['mix'] ?? null,
            'rows_count' => count($publication->snapshot['rows'] ?? []),
            'rows' => $withRows ? ($publication->snapshot['rows'] ?? []) : null,
        ], fn ($value) => $value !== null);
    }
}