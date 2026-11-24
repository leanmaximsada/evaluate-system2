<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoteEmailChallenge extends Model
{
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'attempts' => 'integer'];
    }
}