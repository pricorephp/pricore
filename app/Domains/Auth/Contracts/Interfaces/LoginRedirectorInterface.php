<?php

namespace App\Domains\Auth\Contracts\Interfaces;

use Illuminate\Http\Request;

/**
 * Lets an installed package send users elsewhere to sign in, based on their
 * email address, before they are asked for a password.
 */
interface LoginRedirectorInterface
{
    /**
     * Whether the login form asks for the email address before the password.
     */
    public function asksForEmailFirst(): bool;

    /**
     * A URL to send this user to instead of the password step, or null to continue with the password.
     */
    public function redirectFor(string $email, Request $request): ?string;
}
