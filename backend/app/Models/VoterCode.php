<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoterCode extends Model
{
    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}