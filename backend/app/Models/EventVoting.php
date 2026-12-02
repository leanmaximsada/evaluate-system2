<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventVoting extends Model
{
    protected $table = 'event_votings';

    protected $attributes = [
        'enabled' => false, 'mode' => 'in_person', 'style' => 'pick', 'max_picks' => 1, 'status' => 'not_started',
        'show_live_totals' => false, 'mix_audience_percent' => 0, 'people_choice_top' => 3,
        'ranking_method' => 'judges',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'max_picks' => 'integer',
            'show_live_totals' => 'boolean',
            'mix_audience_percent' => 'integer',
            'people_choice_top' => 'integer',
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'settings_locked_at' => 'datetime',
        ];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    /** Armed by an administrator and inside the optional time window. */
    public function isOpen(): bool
    {
        if (! $this->enabled || $this->status !== 'open') {
            return false;
        }

        $now = now();
        if ($this->opens_at && $now->lt($this->opens_at)) {
            return false;
        }
        if ($this->closes_at && $now->gte($this->closes_at)) {
            return false;
        }

        return true;
    }

    /** Opened by an administrator and not past its closing time. It may still be waiting for its opening time. */
    public function isRunning(): bool
    {
        return $this->enabled && $this->status === 'open' && $this->publicStatus() !== 'closed';
    }

    /** @return 'open'|'closed'|'not_started' */
    public function publicStatus(): string
    {
        if ($this->isOpen()) {
            return 'open';
        }
        if ($this->status === 'closed' || ($this->status === 'open' && $this->closes_at && now()->gte($this->closes_at))) {
            return 'closed';
        }

        return 'not_started';
    }

    /** @return 'judges'|'audience'|'combined' */
    public function method(): string
    {
        if ($this->ranking_method === 'audience') {
            return 'audience';
        }

        // An audience share above zero always means "combined", even on older rows.
        if ($this->ranking_method === 'combined' || (int) $this->mix_audience_percent > 0) {
            return 'combined';
        }

        return 'judges';
    }
}