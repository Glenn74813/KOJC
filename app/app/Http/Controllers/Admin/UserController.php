<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Devices\ConfigBundleBuilder;
use App\Support\Permissions;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', User::class);

        return Inertia::render('users/index', [
            'users' => User::with('roles:id,name')->orderBy('name')->get()->map(fn (User $u) => $u->only(['id', 'name', 'email', 'phone', 'status', 'last_login_at']) + [
                'roles' => $u->roles->pluck('name'), 'has_pin' => $u->hasScannerPin(),
            ]),
            'roles' => array_values(array_filter(array_keys(Permissions::ROLES),
                fn ($r) => $r !== Permissions::SUPER_ADMIN || auth()->user()->hasRole(Permissions::SUPER_ADMIN))),
        ]);
    }

    public function store(UserRequest $request, AuditLogger $audit)
    {
        $data = $request->validated();
        $user = User::create(collect($data)->only(['name', 'email', 'phone', 'status', 'password'])->all() + ['email_verified_at' => now()]);
        $this->applyRolesAndPin($user, $data);
        $audit->log('user.created', $user, [], ['email' => $user->email, 'roles' => $data['roles'] ?? []]);

        return back()->with('success', "User {$user->name} created.");
    }

    public function update(UserRequest $request, User $user, AuditLogger $audit)
    {
        $data = $request->validated();
        $fields = collect($data)->only(['name', 'email', 'phone', 'status'])->all();
        if (! empty($data['password'])) {
            $fields['password'] = $data['password'];
        }
        $oldRoles = $user->getRoleNames()->all();
        $audit->update($user, $fields, 'user.updated');
        $this->applyRolesAndPin($user, $data);
        if ($oldRoles != ($data['roles'] ?? [])) {
            $audit->log('user.roles_changed', $user, ['roles' => $oldRoles], ['roles' => $data['roles'] ?? []]);
        }

        return back()->with('success', "User {$user->name} saved.");
    }

    private function applyRolesAndPin(User $user, array $data): void
    {
        $user->syncRoles($data['roles'] ?? []);
        if (! empty($data['scanner_pin'])) {
            $salt = bin2hex(random_bytes(16));
            $user->forceFill([
                'scanner_pin_salt' => $salt,
                'scanner_pin_hash' => ConfigBundleBuilder::hashPin($data['scanner_pin'], $salt),
            ])->save();
            app(AuditLogger::class)->log('user.scanner_pin_set', $user);
        }
    }
}
