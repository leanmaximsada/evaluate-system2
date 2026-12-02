<?php

namespace App\Services;

use App\Mail\VoteCodeMail;
use App\Models\Ballot;
use App\Models\BallotItem;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use App\Models\VoteEmailChallenge;
use App\Models\VoterCode;
use App\Support\VoteHash;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use App\Events\VotingUpdated;
use App\Support\SafeBroadcast;

/**
 * Records ballots. The server decides everything: the browser only sends a choice and a proof of identity
 * (a single-use code, or an emailed code). A ballot never stores a name or an email, only keyed hashes.
 */
class BallotService
{
    public const EMAIL_CODE_MINUTES = 10;
    public const MAX_EMAIL_ATTEMPTS = 5;

    public function __construct(private readonly TurnstileVerifier $turnstile) {}

    public function requestEmailCode(Event $event, string $email, ?string $turnstileToken, Request $request): void
    {
        $this->openVoting($event, 'online');

        // The human check guards the one step bots could abuse: making the system send email.
        if (! $this->turnstile->passes($turnstileToken, $request->ip())) {
            $this->fail('captcha', __('Complete the human check and try again.'));
        }

        $email = VoteHash::email($email);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $emailHash = VoteHash::value("email:{$event->id}:{$email}");

        DB::transaction(function () use ($event, $emailHash, $email, $code) {
            VoteEmailChallenge::where('event_id', $event->id)->where('email_hash', $emailHash)->delete();

            $challenge = new VoteEmailChallenge();
            $challenge->event_id = $event->id;
            $challenge->email_hash = $emailHash;
            $challenge->code_hash = VoteHash::value("otp:{$event->id}:{$email}:{$code}");
            $challenge->attempts = 0;
            $challenge->expires_at = Carbon::now()->addMinutes(self::EMAIL_CODE_MINUTES);
            $challenge->save();
        });

        Mail::to($email)->send(new VoteCodeMail($event->name, $code, self::EMAIL_CODE_MINUTES));
    }

    /** @param array<string, mixed> $input */
    public function cast(Event $event, array $input, Request $request): Ballot
    {
        $voting = $this->openVoting($event);
        $items = $this->items($voting, $event, $input['items'] ?? []);
        $device = VoteHash::device($request);

        try {
            return $voting->mode === 'in_person'
                ? $this->castWithCode($event, $items, (string) ($input['code'] ?? ''), $device)
                : $this->castWithEmail($event, $items, (string) ($input['email'] ?? ''), (string) ($input['email_code'] ?? ''), $device);
        } catch (UniqueConstraintViolationException) {
            $this->fail('voter', __('This vote was already recorded.'));
        }
    }

    private function openVoting(Event $event, ?string $mode = null): EventVoting
    {
        $voting = EventVoting::where('event_id', $event->id)->first();

        abort_if(! $voting || ! $voting->enabled, 404, __('Voting is not available.'));

        if (! $voting->isOpen()) {
            $this->fail('voting', __('Voting is not open for this event.'));
        }
        if ($mode !== null && $voting->mode !== $mode) {
            $this->fail('voting', __('This event does not use this way of voting.'));
        }

        return $voting;
    }

    /**
     * @param  list<array<string, mixed>>  $raw
     * @return list<array{participant_id: int, value: int}>
     */
    private function items(EventVoting $voting, Event $event, array $raw): array
    {
        $eligible = Participant::where('event_id', $event->id)->where('status', 'registered')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $clean = [];
        $seen = [];

        foreach ($raw as $item) {
            $id = (int) ($item['participant_id'] ?? 0);

            if (! in_array($id, $eligible, true)) {
                $this->fail('items', __('One of the choices is not available for voting.'));
            }
            if (isset($seen[$id])) {
                $this->fail('items', __('Choose each participant only once.'));
            }
            $seen[$id] = true;
            $clean[] = ['participant_id' => $id, 'value' => $item['value'] ?? null];
        }

        $count = count($clean);

        if ($voting->style === 'pick') {
            if ($count < 1 || $count > $voting->max_picks) {
                $this->fail('items', __('Choose between 1 and :max participants.', ['max' => $voting->max_picks]));
            }

            return array_map(fn (array $i) => ['participant_id' => $i['participant_id'], 'value' => 1], $clean);
        }

        if ($voting->style === 'ranked') {
            $max = min(3, count($eligible));
            if ($count < 1 || $count > $max) {
                $this->fail('items', __('Rank between 1 and :max participants.', ['max' => $max]));
            }

            // The first choice earns 3 points, the second 2 and the third 1.
            return array_map(fn (array $i, int $index) => ['participant_id' => $i['participant_id'], 'value' => 3 - $index], $clean, array_keys($clean));
        }

        if ($count < 1) {
            $this->fail('items', __('Give each chosen participant between 1 and 5 stars.'));
        }
        foreach ($clean as $item) {
            if (! is_numeric($item['value']) || (int) $item['value'] < 1 || (int) $item['value'] > 5) {
                $this->fail('items', __('Give each chosen participant between 1 and 5 stars.'));
            }
        }

        return array_map(fn (array $i) => ['participant_id' => $i['participant_id'], 'value' => (int) $i['value']], $clean);
    }

    /** @param list<array{participant_id: int, value: int}> $items */
    private function castWithCode(Event $event, array $items, string $code, string $device): Ballot
    {
        return DB::transaction(function () use ($event, $items, $code, $device) {
            $normalized = VoteHash::code($code);
            $row = $normalized === ''
                ? null
                : VoterCode::where('event_id', $event->id)->where('code_hash', VoteHash::value($normalized))->lockForUpdate()->first();

            if (! $row) {
                $this->fail('code', __('This voting code is not valid.'));
            }
            if ($row->status !== 'unused') {
                $this->fail('code', __('This voting code was already used or is no longer valid.'));
            }

            $ballot = $this->store($event, 'code', $row->id, VoteHash::value("code:{$event->id}:{$row->id}"), $device, $items);

            $row->status = 'used';
            $row->used_at = Carbon::now();
            $row->save();

            return $ballot;
        });
    }

    /** @param list<array{participant_id: int, value: int}> $items */
    private function castWithEmail(Event $event, array $items, string $email, string $code, string $device): Ballot
    {
        $email = VoteHash::email($email);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', __('Enter a valid email address.'));
        }

        $emailHash = VoteHash::value("email:{$event->id}:{$email}");
        $challenge = VoteEmailChallenge::where('event_id', $event->id)->where('email_hash', $emailHash)->latest('id')->first();

        if (! $challenge || $challenge->expires_at->isPast()) {
            $this->fail('email_code', __('This code has expired. Request a new one.'));
        }
        if ($challenge->attempts >= self::MAX_EMAIL_ATTEMPTS) {
            $challenge->delete();
            $this->fail('email_code', __('Too many wrong codes. Request a new one.'));
        }

        // Checked outside the transaction below, so a wrong attempt is counted even though the request fails.
        if (! hash_equals($challenge->code_hash, VoteHash::value("otp:{$event->id}:{$email}:".trim($code)))) {
            $challenge->increment('attempts');
            $this->fail('email_code', __('That code is not correct.'));
        }

        return DB::transaction(function () use ($event, $items, $email, $device, $challenge) {
            if (VoteEmailChallenge::whereKey($challenge->id)->delete() === 0) {
                $this->fail('email_code', __('This code has expired. Request a new one.'));
            }

            $voterKey = VoteHash::value("voter-email:{$event->id}:{$email}");
            if (Ballot::where('event_id', $event->id)->where('voter_key', $voterKey)->exists()) {
                $this->fail('voter', __('This email address has already voted.'));
            }

            return $this->store($event, 'email', null, $voterKey, $device, $items);
        });
    }

    /** @param list<array{participant_id: int, value: int}> $items */
    private function store(Event $event, string $type, ?int $codeId, string $voterKey, string $device, array $items): Ballot
    {
        $ballot = new Ballot();
        $ballot->event_id = $event->id;
        $ballot->voter_type = $type;
        $ballot->voter_code_id = $codeId;
        $ballot->voter_key = $voterKey;
        $ballot->device_hash = $device;
        $ballot->status = 'valid';
        $ballot->save();

        BallotItem::insert(array_map(fn (array $item) => [
            'ballot_id' => $ballot->id, 'participant_id' => $item['participant_id'], 'value' => $item['value'],
        ], $items));

        SafeBroadcast::afterCommit(new VotingUpdated($event->id));

        return $ballot;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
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