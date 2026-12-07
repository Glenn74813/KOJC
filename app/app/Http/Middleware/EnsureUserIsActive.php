<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Login only checks the status once. A user set to Disabled afterwards is signed out on their next request,
 * including one signed in through a "remember me" cookie.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->status !== 'active') {
            $request->attributes->set('signout_reason', 'account disabled'); // shown in the sign-in history
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->guest(route('login'))->withErrors(['email' => 'This account is disabled. Ask an administrator.']);
        }

        return $next($request);
    }
}
