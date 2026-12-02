<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Models\Ballot;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use App\Models\User;
use App\Models\VoterCode;
use App\Support\VoteHash;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Events\VotingUpdated;
use App\Support\SafeBroadcast;

class VotingService
{
    public const MODES = ['in_person', 'online'];
    public const STYLES = ['pick', 'ranked', 'stars'];
    public const MAX_CODES_PER_EVENT = 5000;

    // No 0, O, 1, I or L, so printed codes are easy to read and type.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly AuditLogger $audit) {}

    public function settings(Event $event): EventVoting
    {
        return EventVoting::where('event_id', $event->id)->first() ?? tap(new EventVoting(), fn (EventVoting $v) => $v->event_id = $event->id);
    }

    /** @param array<string, mixed> $data */
    public function update(Event $event, array $data, User $actor): EventVoting
    {
        return DB::transaction(function () use ($event, $data, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $voting = $this->settings($event);

            $method = $data['ranking_method'] ?? null;
            $mixInput = array_key_exists('mix_audience_percent', $data) ? (int) $data['mix_audience_percent'] : null;

            if ($method === null) {
                $method = ($mixInput !== null && $mixInput > 0) ? 'combined' : $voting->method();
            }
            $mix = $method === 'combined' ? ($mixInput ?? (int) $voting->mix_audience_percent) : 0;

            if ($method === 'combined' && ($mix < 1 || $mix > 99)) {
                $this->fail('mix_audience_percent', __('Choose an audience share from 1% to 99%.'));
            }

            // An event that started with no judges and no form can only rank by the audience.
            if ($voting->method() === 'audience' && $method !== 'audience'
                && in_array($event->status, [EventStatus::InProgress, EventStatus::Completed], true)
                && (! $event->judges()->exists() || ! $event->evaluation_form_version_id)) {
                $this->fail('voting', __('This event has no judges or evaluation form, so it can only rank by audience voting.'));
            }

            $wanted = [
                'enabled' => (bool) $data['enabled'],
                'mode' => $data['mode'],
                'style' => $data['style'],
                'max_picks' => (int) $data['max_picks'],
                'show_live_totals' => array_key_exists('show_live_totals', $data) ? (bool) $data['show_live_totals'] : (bool) $voting->show_live_totals,
                'ranking_method' => $method,
                'mix_audience_percent' => $mix,
                'people_choice_top' => array_key_exists('people_choice_top', $data) ? (int) $data['people_choice_top'] : (int) $voting->people_choice_top,
            ];

            if ($voting->settings_locked_at !== null) {
                $current = [
                    'enabled' => (bool) $voting->enabled,
                    'mode' => $voting->mode,
                    'style' => $voting->style,
                    'max_picks' => (int) $voting->max_picks,
                    'show_live_totals' => (bool) $voting->show_live_totals,
                    'ranking_method' => $voting->method(),
                    'mix_audience_percent' => $voting->method() === 'combined' ? (int) $voting->mix_audience_percent : 0,
                    'people_choice_top' => (int) $voting->people_choice_top,
                ];

                foreach ($wanted as $field => $value) {
                    if ($current[$field] !== $value) {
                        $this->fail('voting', __('Voting rules cannot be changed after voting has opened. Only the closing time can change.'));
                    }
                }
            }

            foreach ($wanted as $field => $value) {
                $voting->{$field} = $value;
            }
            $voting->opens_at = $data['opens_at'] ?? null;
            $voting->closes_at = $data['closes_at'] ?? null;

            $changed = array_keys($voting->getDirty());
            $voting->save();

            if ($changed !== []) {
                $this->audit->log('voting.settings_updated', $event, ['event' => $event->code, 'fields' => $changed], $actor);
                $this->ping($event);
            }

            return $voting;
        });
    }

    public function open(Event $event, User $actor): EventVoting
    {
        return DB::transaction(function () use ($event, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $voting = EventVoting::where('event_id', $event->id)->lockForUpdate()->first();

            if (! $voting || ! $voting->enabled) {
                $this->fail('voting', __('Turn audience voting on and save the rules first.'));
            }
            if (! in_array($event->status, [EventStatus::Upcoming, EventStatus::InProgress], true)) {
                $this->fail('voting', __('Voting can only be opened while the event is upcoming or in progress.'));
            }
            if (Participant::where('event_id', $event->id)->where('status', 'registered')->count() < 2) {
                $this->fail('voting', __('At least two registered participants are needed to vote on.'));
            }
            if ($voting->mode === 'in_person' && ! VoterCode::where('event_id', $event->id)->where('status', 'unused')->exists()) {
                $this->fail('voting', __('Create voting codes before opening in-person voting.'));
            }
            if ($voting->closes_at && $voting->closes_at->isPast()) {
                $this->fail('voting', __('The closing time has already passed. Set a later closing time first.'));
            }

            $voting->status = 'open';
            if ($voting->settings_locked_at === null) {
                $voting->settings_locked_at = Carbon::now();
            }
            $voting->save();

            $this->audit->log('voting.opened', $event, ['event' => $event->code], $actor);
            $this->ping($event);

            return $voting;
        });
    }

    public function close(Event $event, User $actor): EventVoting
    {
        return DB::transaction(function () use ($event, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $voting = EventVoting::where('event_id', $event->id)->lockForUpdate()->first();

            if (! $voting || $voting->status !== 'open') {
                $this->fail('voting', __('Voting is not open, so it cannot be closed.'));
            }

            $voting->status = 'closed';
            $voting->save();

            $this->audit->log('voting.closed', $event, ['event' => $event->code], $actor);
            $this->ping($event);

            return $voting;
        });
    }

    /**
     * Creates single-use codes. The readable codes are returned once and never stored.
     *
     * @return list<array{label: string, code: string}>
     */
    public function generateCodes(Event $event, int $count, string $batch, User $actor): array
    {
        return DB::transaction(function () use ($event, $count, $batch, $actor) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $voting = EventVoting::where('event_id', $event->id)->first();

            if (! $voting || ! $voting->enabled || $voting->mode !== 'in_person') {
                $this->fail('voting', __('Voting codes are only used for in-person voting. Turn on in-person audience voting first.'));
            }

            $existing = VoterCode::where('event_id', $event->id)->count();
            if ($existing + $count > self::MAX_CODES_PER_EVENT) {
                $this->fail('count', __('An event can have at most 5000 voting codes.'));
            }

            $now = Carbon::now();
            $out = [];
            $rows = [];
            $seen = [];

            for ($i = 1; $i <= $count; $i++) {
                do {
                    $plain = $this->randomCode();
                    $hash = VoteHash::value($plain);
                } while (isset($seen[$hash]));
                $seen[$hash] = true;

                $label = 'V'.str_pad((string) ($existing + $i), 4, '0', STR_PAD_LEFT);
                $rows[] = [
                    'event_id' => $event->id, 'batch' => $batch, 'label' => $label, 'code_hash' => $hash,
                    'status' => 'unused', 'created_at' => $now, 'updated_at' => $now,
                ];
                $out[] = ['label' => $label, 'code' => substr($plain, 0, 5).'-'.substr($plain, 5)];
            }

            VoterCode::insert($rows);

            $this->audit->log('voting.codes_generated', $event, ['event' => $event->code, 'count' => $count, 'batch' => $batch], $actor);
            $this->ping($event);

            return $out;
        });
    }

    public function revokeCode(Event $event, VoterCode $code, User $actor): VoterCode
    {
        return DB::transaction(function () use ($event, $code, $actor) {
            $locked = VoterCode::query()->whereKey($code->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'used') {
                $this->fail('code', __('A code that was already used cannot be revoked. Invalidate its vote instead.'));
            }
            if ($locked->status === 'unused') {
                $this->ping($event);
                $locked->status = 'revoked';
                $locked->save();
                $this->audit->log('voting.code_revoked', $event, ['event' => $event->code, 'label' => $locked->label], $actor);
            }

            return $locked;
        });
    }

    /** @return array<string, mixed> */
    public function present(Event $event): array
    {
        $voting = $this->settings($event);
        $codes = VoterCode::where('event_id', $event->id)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $ballots = Ballot::where('event_id', $event->id)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $lastMinute = Ballot::where('event_id', $event->id)->where('status', 'valid')->where('created_at', '>=', now()->subMinute())->count();

        return [
            'enabled' => (bool) $voting->enabled,
            'mode' => $voting->mode,
            'style' => $voting->style,
            'max_picks' => (int) $voting->max_picks,
            'ranking_method' => $voting->method(),
            'mix_audience_percent' => $voting->method() === 'combined' ? (int) $voting->mix_audience_percent : 0,
            'people_choice_top' => (int) $voting->people_choice_top,
            'show_live_totals' => (bool) $voting->show_live_totals,
            'status' => $voting->status,
            'public_status' => $voting->publicStatus(),
            'opens_at' => $voting->opens_at?->toIso8601String(),
            'closes_at' => $voting->closes_at?->toIso8601String(),
            'rules_locked' => $voting->settings_locked_at !== null,
            'eligible_participants' => Participant::where('event_id', $event->id)->where('status', 'registered')->count(),
            'codes' => [
                'total' => (int) $codes->sum(),
                'unused' => (int) ($codes['unused'] ?? 0),
                'used' => (int) ($codes['used'] ?? 0),
                'revoked' => (int) ($codes['revoked'] ?? 0),
            ],
            'ballots' => [
                'valid' => (int) ($ballots['valid'] ?? 0),
                'invalid' => (int) ($ballots['invalid'] ?? 0),
                'last_minute' => $lastMinute,
            ],
        ];
    }

    private function randomCode(): string
    {
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }

        private function ping(Event $event): void
    {
        SafeBroadcast::afterCommit(new VotingUpdated($event->id));
    }
}