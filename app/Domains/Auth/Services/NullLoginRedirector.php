<?php

namespace App\Domains\Auth\Services;

use App\Domains\Auth\Contracts\Interfaces\LoginRedirectorInterface;
use Illuminate\Http\Request;

class NullLoginRedirector implements LoginRedirectorInterface
{
    public function asksForEmailFirst(): bool
    {
        return false;
    }

    public function redirectFor(string $email, Request $request): ?string
    {
        return null;
    }
}
