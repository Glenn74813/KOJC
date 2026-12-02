<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    /** Deletes an account that never acted. Anyone with a history (audit entries, scans, overrides) is kept: set them Inactive. */
    public function destroy(Request $request, User $user, AuditLogger $audit)
    {
        $this->authorize('update', $user);
        if ($user->is($request->user())) {
            return back()->with('error', 'You cannot delete your own account.');
        }
        if ($user->hasRole(Permissions::SUPER_ADMIN) && User::role(Permissions::SUPER_ADMIN)->count() === 1) {
            return back()->with('error', 'This is the only Super Admin, so it cannot be deleted.');
        }
        $history = DB::table('audit_logs')->where('user_id', $user->id)->exists()
            || DB::table('checkin_events')->where('operator_user_id', $user->id)->orWhere('override_by', $user->id)->exists();
        if ($history) {
            return back()->with('error', "{$user->name} has done things that are in the records, so the account was not deleted. Set its status to Inactive instead; they can no longer sign in.");
        }
        $audit->log('user.deleted', $user, ['name' => $user->name, 'roles' => $user->getRoleNames()->all()]);
        $user->syncRoles([]);
        $user->delete();

        return back()->with('success', "User {$user->name} deleted.");
    }

    private function applyRolesAndPin(User $user, array $data): void
    {
        $user->syncRoles($data['roles'] ?? []);
        if (! empty($data['scanner_pin'])) {
            $user->setScannerPin($data['scanner_pin']);
            app(AuditLogger::class)->log('user.scanner_pin_set', $user);
        }
    }
}
