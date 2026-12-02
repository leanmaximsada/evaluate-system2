<?php

namespace App\Http\Requests\Events;

use App\Services\VotingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateVotingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('events.manage') ?? false;
    }

    public function rules(): array
    {
        $closes = ['nullable', 'date'];
        if ($this->filled('opens_at')) {
            $closes[] = 'after:opens_at';
        }

        return [
            'enabled' => ['required', 'boolean'],
            'mode' => ['required', Rule::in(VotingService::MODES)],
            'style' => ['required', Rule::in(VotingService::STYLES)],
            'max_picks' => ['required', 'integer', 'between:1,10'],
            'opens_at' => ['nullable', 'date'],
            'closes_at' => $closes,
            'show_live_totals' => ['sometimes', 'boolean'],
            'ranking_method' => ['sometimes', Rule::in(['judges', 'audience', 'combined'])],
            'mix_audience_percent' => ['sometimes', 'integer', 'between:0,99'],
            'people_choice_top' => ['sometimes', 'integer', 'between:1,10'],
        ];
    }
}