<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return array_merge(parent::share($request), [
            'name' => config('app.name'),
            'origin' => config('ems.origin'),
            'organization' => config('ems.organization_name'),
            'tz' => config('ems.display_timezone'),
            'auth' => [
                'user' => $user?->only(['id', 'name', 'email']),
                'roles' => $user ? $user->getRoleNames() : [],
                'can' => $user
                    ? ($user->hasRole(Permissions::SUPER_ADMIN) ? Permissions::ALL : $user->getAllPermissions()->pluck('name'))
                    : [],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'secret' => fn () => $request->session()->get('secret'),
            ],
        ]);
    }
}
