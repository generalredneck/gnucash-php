<?php

namespace App\Http\Middleware;

use App\Gnucash\Auth\Gatekeeper;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Puts every page, form post, download and Livewire call behind the login (the login routes themselves excepted). */
class RequireLogin
{
    public function __construct(private Gatekeeper $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->gate->enabled() || $request->routeIs('login', 'login.attempt')) {
            return $next($request);
        }
        if (! $this->gate->configured()) {
            return response()->view('auth.not-configured', [], 503);
        }
        if ($this->gate->isLoggedIn($request->session())) {
            return $next($request);
        }

        // A Livewire call from a page whose login has expired: 419 makes Livewire offer a reload, which lands on the login page.
        if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
            return response('Your login has expired. Reload the page to sign in again.', 419);
        }
        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->getRequestUri());
        }

        return redirect()->route('login');
    }
}
