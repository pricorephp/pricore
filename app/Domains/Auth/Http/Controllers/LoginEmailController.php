<?php

namespace App\Domains\Auth\Http\Controllers;

use App\Domains\Auth\Contracts\Interfaces\LoginRedirectorInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first step of the login form when it asks for the email address before
 * the password.
 */
class LoginEmailController extends Controller
{
    public function __construct(
        protected LoginRedirectorInterface $loginRedirector,
    ) {}

    public function __invoke(Request $request): Response
    {
        abort_unless($this->loginRedirector->asksForEmailFirst(), 404);

        /** @var array{email: string} $validated */
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $url = $this->loginRedirector->redirectFor($validated['email'], $request);

        if ($url !== null) {
            return Inertia::location($url);
        }

        return to_route('login')->with('login_email', $validated['email']);
    }
}
