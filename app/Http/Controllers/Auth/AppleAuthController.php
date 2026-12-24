<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\GoogleIdentity;
use App\Actions\Auth\ResolveGoogleUser;
use App\Exceptions\GoogleLoginRefused;
use App\Exceptions\InvalidAppleIdToken;
use App\Http\Controllers\Controller;
use App\Support\AppleIdToken;
use App\Support\AppleTokens;
use App\Support\SafePath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sign in with Apple in the iPhone app: the page inside the app posts the
 * ID token, exactly like the Android app's Google sign-in
 * (GoogleAuthController::native), and gets the same answers:
 *
 *     POST /auth/apple/native  {"id_token", "name"?, "next"?, "authorization_code"?}
 *   200 {"redirect"} · 422 invalid_token · 403 suspended | apple_not_linked
 *   429 throttled · 503 apple_unavailable
 *
 * Apple gives the person's name to the app only, and only the first time;
 * it is not in the token, so it is taken as typed text: used for a new
 * account's display name, never to find an account.
 */
class AppleAuthController extends Controller
{
    public function native(Request $request, AppleIdToken $tokens, ResolveGoogleUser $resolve): JsonResponse
    {
        $token = $request->input('id_token');
        $next = $request->input('next');
        $name = $request->input('name');

        try {
            if (! is_string($token) || $token === '' || strlen($token) > 8192) {
                throw new InvalidAppleIdToken('missing or oversized id_token');
            }
            $apple = $tokens->verify($token);
        } catch (InvalidAppleIdToken $e) {
            Log::info('auth.apple_native_invalid_token', ['reason' => $e->getMessage(), 'ip' => $request->ip()]);

            return response()->json(['message' => 'Apple sign-in could not be verified. Try again.', 'reason' => 'invalid_token'], 422);
        } catch (RuntimeException $e) {
            Log::warning('auth.apple_native_jwks_unavailable', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Apple sign-in is unavailable right now. Try again in a minute.', 'reason' => 'apple_unavailable'], 503);
        }

        $name = is_string($name) ? Str::limit(Str::squish(strip_tags($name)), 100, '') : '';

        try {
            $user = $resolve->handle(new GoogleIdentity(
                id: $apple->id,
                email: $apple->email,
                name: $name !== '' ? $name : null,
                provider: 'apple',
            ), $request, platform: 'ios_app');
        } catch (GoogleLoginRefused $e) {
            return response()->json([
                'message' => $e->reason === 'suspended'
                    ? 'This account is suspended.'
                    : 'This account cannot sign in with Apple until its Apple account is linked.',
                'reason' => $e->reason,
            ], 403);
        }

        AppleTokens::remember($user, $request->input('authorization_code'));

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        $path = SafePath::of(is_string($next) ? $next : null);

        return response()->json(['redirect' => config('app.frontend_url').($path !== '/'
            ? $path
            : ($user->wasRecentlyCreated ? '/onboarding' : '/home'))]);
    }
}
