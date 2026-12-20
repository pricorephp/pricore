<?php

namespace App\Domains\Auth\Contracts\Interfaces;

use Illuminate\Http\Request;

/**
 * Lets an installed package send users elsewhere to sign in, based on their
 * email address, before they are asked for a password.
 *
 * This only steers the login form: the email step consults it, but password,
 * passkey and OAuth logins still work for every account. A package that must
 * keep users from reaching an organization another way enforces that after
 * login, e.g. with middleware in the `organization.access` group.
 */
interface LoginRedirectorInterface
{
    /**
     * Whether the login form asks for the email address before the password.
     */
    public function asksForEmailFirst(): bool;

    /**
     * A URL to send this user to instead of the password step, or null to
     * continue with the password. Advisory: it does not block other logins.
     */
    public function redirectFor(string $email, Request $request): ?string;
}
