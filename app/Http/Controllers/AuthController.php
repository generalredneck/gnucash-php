<?php

namespace App\Http\Controllers;

use App\Gnucash\Auth\Gatekeeper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function __construct(private Gatekeeper $gate) {}

    public function show(Request $request): View|RedirectResponse
    {
        if (! $this->gate->enabled() || $this->gate->isLoggedIn($request->session())) {
            return redirect('/');
        }
        if (! $this->gate->configured()) {
            return view('auth.not-configured');
        }

        return view('auth.login');
    }

    public function attempt(Request $request): RedirectResponse
    {
        if (! $this->gate->enabled() || ! $this->gate->configured()) {
            return redirect()->route('login');
        }
        $key = 'login:'.$request->ip();
        $max = (int) config('gnucash.auth.attempts_per_minute');
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return back()->withErrors(['password' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }

        $password = $request->input('password');
        if (! is_string($password) || ! $this->gate->check($password)) {
            RateLimiter::hit($key, 60);

            return back()->withErrors(['password' => 'That password is not right.']);
        }

        RateLimiter::clear($key);
        $intended = Gatekeeper::safeIntended($request->session()->pull('url.intended'));
        $this->gate->logIn($request->session());

        return redirect($intended);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->gate->logOut($request->session());

        return redirect()->route('login')->with('status', 'You are logged out.');
    }
}
