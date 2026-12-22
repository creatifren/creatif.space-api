<?php

namespace App\Actions\Auth;

/**
 * Who Google (or Apple: `provider`) says is signing in, whichever way the answer arrived: the
 * Socialite redirect callback on the web, or a verified ID token from the
 * Android app's Credential Manager or the iPhone app's Sign in with Apple.
 */
final readonly class GoogleIdentity
{
    public function __construct(
        /** The provider's stable account id (`sub`). */
        public string $id,
        public string $email,
        public ?string $name = null,
        public ?string $avatar = null,
        /** google | apple: the account's {provider}_id column. */
        public string $provider = 'google',
    ) {}
}
