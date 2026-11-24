<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Keyed hashes, so codes, emails and devices are never stored in a readable form. */
class VoteHash
{
    public static function value(string $plain): string
    {
        return hash_hmac('sha256', $plain, (string) config('app.key'));
    }

    public static function code(string $input): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $input));
    }

    public static function email(string $input): string
    {
        return strtolower(trim($input));
    }

    public static function device(Request $request): string
    {
        return self::value('device:'.$request->ip().'|'.substr((string) $request->userAgent(), 0, 200));
    }
}