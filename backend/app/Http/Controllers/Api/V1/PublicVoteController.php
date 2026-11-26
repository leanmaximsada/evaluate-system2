<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use App\Services\BallotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Services\TallyService;

class PublicVoteController extends Controller
{
    public function __construct(private readonly BallotService $ballots, private readonly TallyService $tally) {}

    public function show(string $eventCode): JsonResponse
    {
        [$event, $voting] = $this->find($eventCode);
        $status = $voting->publicStatus();
        $totals = ($voting->show_live_totals && $status === 'open') ? $this->tally->rankedRows($event) : null;

        return response()->json(['data' => [
            'event' => ['name' => $event->name, 'code' => $event->code],
            'mode' => $voting->mode,
            'style' => $voting->style,
            'max_picks' => (int) $voting->max_picks,
            'status' => $status,
            'closes_at' => $voting->closes_at?->toIso8601String(),
            // Only when the administrator chose to show running totals, and only while voting is open.
            'totals' => $totals === null ? null : ['style' => $voting->style, 'rows' => $totals],
            // Candidates are only listed while voting is open.
            'participants' => $status === 'open'
                ? Participant::where('event_id', $event->id)->where('status', 'registered')->orderBy('presentation_order')
                    ->get(['id', 'number', 'name', 'team_name'])->map(fn (Participant $p) => [
                        'id' => $p->id, 'number' => $p->number, 'name' => $p->name, 'team_name' => $p->team_name,
                    ])->values()
                : [],
        ]])->header('Cache-Control', 'no-store');
    }

    public function requestEmailCode(Request $request, string $eventCode): JsonResponse
    {
        [$event] = $this->find($eventCode);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:190'], 'turnstile_token' => ['nullable', 'string', 'max:2048']]);

        $this->ballots->requestEmailCode($event, $data['email'], $data['turnstile_token'] ?? null, $request);

        return response()->json(['message' => __('A code has been sent to your email.')], 202);
    }

    public function cast(Request $request, string $eventCode): JsonResponse
    {
        [$event] = $this->find($eventCode);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.participant_id' => ['required', 'integer'],
            'items.*.value' => ['nullable', 'integer', 'between:1,5'],
            'code' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'string', 'max:190'],
            'email_code' => ['nullable', 'string', 'max:10'],
        ]);

        $this->ballots->cast($event, $data, $request);

        // Nothing identifying comes back: no ballot id and no totals.
        return response()->json(['data' => ['recorded' => true]], 201);
    }

    /** Same answer for "no such event" and "voting is not used", so event codes cannot be probed. */
    private function find(string $eventCode): array
    {
        $event = Event::query()->where('code', Str::upper($eventCode))->first();
        $voting = $event ? EventVoting::where('event_id', $event->id)->first() : null;

        abort_if(! $voting || ! $voting->enabled, 404, __('Voting is not available.'));

        return [$event, $voting];
    }
}