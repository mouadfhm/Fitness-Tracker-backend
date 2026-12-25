<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/**
 * Remembers the language the app asks in (Accept-Language or ?lang=, the
 * same sources as SetLocale) on the signed-in user, so push notifications,
 * which are sent from scheduled runs with no request, can be written in it.
 *
 * One small write, and only when the language changes. Runs after
 * auth:sanctum, which is what makes $request->user() the token's user.
 */
class RememberLocale
{
    private const SUPPORTED = ['en', 'fr'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $lang = $request->query('lang') ?? $request->header('Accept-Language');
        $lang = $lang ? strtolower(substr($lang, 0, 2)) : null;

        if ($user instanceof User && in_array($lang, self::SUPPORTED, true) && $user->locale !== $lang) {
            // Through the query builder: bookkeeping, so updated_at stays put.
            User::whereKey($user->id)->toBase()->update(['locale' => $lang]);
            $user->setAttribute('locale', $lang);
            $user->syncOriginalAttribute('locale');
        }

        return $next($request);
    }
}
