<?php

namespace App\Auth;

use App\Models\SignIn;
use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;

/**
 * Remember-me tokens per sign-in (SignIn::$remember_hash) instead of
 * Laravel's one shared `users.remember_token`, so each browser can be
 * signed out on its own and a token is never stored in plain text.
 *
 * A cookie issued before sign-ins were kept still matches the shared
 * column, but only once: the match retires the column on the spot, and
 * SignIn::forRequest swaps the cookie for one of the sign-in's own. So no
 * copy of an old cookie outlives its first use, and none works at all
 * after LEGACY_FALLBACK_UNTIL. A token that ever belonged to a sign-in
 * never falls back.
 */
class SignInUserProvider extends EloquentUserProvider
{
    /**
     * Old shared-token cookies stop matching after this, used or not. By
     * then every browser that's been back has its own token; the rest
     * sign in again.
     */
    public const LEGACY_FALLBACK_UNTIL = '2027-03-31 00:00:00';

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        $signIn = SignIn::where('remember_hash', hash('sha256', $token))->first();

        if ($signIn !== null) {
            return (string) $signIn->user_id === (string) $identifier && $signIn->isActive()
                ? $this->retrieveById($identifier)
                : null;
        }

        if (now()->gte(Carbon::parse(self::LEGACY_FALLBACK_UNTIL, 'UTC'))) {
            return null;
        }

        $user = parent::retrieveByToken($identifier, $token);

        if ($user instanceof User) {
            SignIn::retireSharedToken($user, 'legacy_cookie_used');
        }

        return $user;
    }

    /**
     * The guard cycles the token on logout; with per-sign-in tokens that
     * must not sign every other browser out too, so nothing is saved.
     * (The Logout listener retires the old shared token itself.)
     */
    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token)
    {
        $user->setRememberToken($token);
    }
}
