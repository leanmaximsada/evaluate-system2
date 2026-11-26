<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\UpdateVotingRequest;
use App\Models\Event;
use App\Models\VoterCode;
use App\Services\BallotReviewService;
use App\Services\TallyService;
use App\Services\VotingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VotingController extends Controller
{
    public function __construct(
        private readonly VotingService $voting,
        private readonly TallyService $tally,
        private readonly BallotReviewService $review,
    ) {}

    public function show(Event $event): JsonResponse
    {
        return response()->json(['data' => $this->voting->present($event)])->header('Cache-Control', 'no-store');
    }

    public function update(UpdateVotingRequest $request, Event $event): JsonResponse
    {
        $this->voting->update($event, $request->validated(), $request->user());

        return $this->show($event);
    }

    public function open(Request $request, Event $event): JsonResponse
    {
        $this->voting->open($event, $request->user());

        return $this->show($event);
    }

    public function close(Request $request, Event $event): JsonResponse
    {
        $this->voting->close($event, $request->user());

        return $this->show($event);
    }

    public function codes(Event $event): JsonResponse
    {
        $page = VoterCode::where('event_id', $event->id)->orderBy('id')->paginate(50);

        return response()->json([
            'data' => $page->getCollection()->map(fn (VoterCode $c) => [
                'id' => $c->id, 'label' => $c->label, 'batch' => $c->batch, 'status' => $c->status, 'used_at' => $c->used_at?->toIso8601String(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** The readable codes are in this response only. They cannot be shown again. */
    public function generateCodes(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['count' => ['required', 'integer', 'between:1,500'], 'batch' => ['required', 'string', 'max:40']]);

        $codes = $this->voting->generateCodes($event, (int) $data['count'], $data['batch'], $request->user());

        return response()->json(['data' => ['batch' => $data['batch'], 'codes' => $codes]], 201)->header('Cache-Control', 'no-store');
    }

    public function revokeCode(Request $request, Event $event, VoterCode $voterCode): JsonResponse
    {
        abort_unless($voterCode->event_id === $event->id, 404);

        $code = $this->voting->revokeCode($event, $voterCode, $request->user());

        return response()->json(['data' => ['id' => $code->id, 'label' => $code->label, 'status' => $code->status]]);
    }

    public function tally(Event $event): JsonResponse
    {
        return response()->json(['data' => $this->tally->tally($event)])->header('Cache-Control', 'no-store');
    }

    public function review(Event $event): JsonResponse
    {
        return response()->json(['data' => $this->review->clusters($event)])->header('Cache-Control', 'no-store');
    }

    public function invalidate(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'ballot_ids' => ['required', 'array', 'min:1', 'max:500'],
            'ballot_ids.*' => ['integer'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $count = $this->review->invalidate($event, $data['ballot_ids'], $data['reason'], $request->user());

        return response()->json(['data' => ['changed' => $count]]);
    }

    public function restore(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['ballot_ids' => ['required', 'array', 'min:1', 'max:500'], 'ballot_ids.*' => ['integer']]);

        return response()->json(['data' => ['changed' => $this->review->restore($event, $data['ballot_ids'], $request->user())]]);
    }

    public function removed(Event $event): JsonResponse
    {
        return response()->json(['data' => $this->review->removed($event)])->header('Cache-Control', 'no-store');
    }
}