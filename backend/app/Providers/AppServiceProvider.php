<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers());

        // Deactivated accounts are denied everything, regardless of role.
        Gate::before(fn (User $user) => $user->is_active ? null : false);

        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user) => $user->hasPermission($permission));
        }

        // Reset emails link to the Next.js app, not to Laravel.
        ResetPassword::createUrlUsing(function ($user, string $token) {
            return rtrim(config('app.frontend_url'), '/')
                .'/reset-password?token='.$token
                .'&email='.urlencode($user->getEmailForPasswordReset());
        });

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        RateLimiter::for('public-results', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('judge', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
                // Generous on purpose: a whole venue or campus shares one public IP address.
        RateLimiter::for('vote-info', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));
        RateLimiter::for('vote-cast', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));
        RateLimiter::for('vote-email-code', fn (Request $request) => [
            Limit::perMinute(1)->by('vote-mail:'.strtolower((string) $request->input('email')).'|'.$request->route('eventCode')),
            Limit::perHour(300)->by($request->ip()),
        ]);
    }
}