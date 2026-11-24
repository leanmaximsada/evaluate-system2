<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventVoting extends Model
{
    protected $table = 'event_votings';

    protected $attributes = ['enabled' => false, 'mode' => 'in_person', 'style' => 'pick', 'max_picks' => 1, 'status' => 'not_started'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'max_picks' => 'integer',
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
}