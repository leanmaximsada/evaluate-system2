<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class TurnstileVerifier
{
    /**
     * Without a configured secret the check is skipped in local and testing environments only.
     * Anywhere else it fails closed, so a missing key can never silently turn protection off.
     */
    public function passes(?string $token, ?string $ip): bool
    {
        $secret = config('services.turnstile.secret');

        if (! $secret) {
            return app()->environment('local', 'testing');
        }
        if (! $token) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]);

            return (bool) $response->json('success');
        } catch (Throwable) {
            return false;
        }
    }
}