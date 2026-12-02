<?php

use App\Broadcasting\ResultsChannel;
use Illuminate\Support\Facades\Broadcast;
use App\Broadcasting\VotingChannel;

// Admin-only live updates. Public screens use the public-results.{code} channel, which carries no scores.
Broadcast::channel('events.{eventId}.results', ResultsChannel::class);

Broadcast::channel('events.{eventId}.voting', VotingChannel::class);