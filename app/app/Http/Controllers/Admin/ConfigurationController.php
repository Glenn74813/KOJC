<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Support\Permissions;
use App\Support\SystemSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;

/** Configuration module: system settings and the roles/permissions overview. */
class ConfigurationController extends Controller
{
    public function settings(Request $request)
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $groups = [];
        foreach (SystemSettings::definitions() as $key => $d) {
            [, $group, $label, $type, $rules, $help] = $d;
            $groups[$group][] = [
                'key' => $key, 'label' => $label, 'type' => $type, 'help' => $help, 'options' => $d[6] ?? null,
                'required' => in_array('required', $rules, true),
            ];
        }

        return Inertia::render('config/settings', [
            'groups' => $groups,
            'values' => SystemSettings::current(),
            'environment' => [
                'origin' => config('ems.origin'),
                'sms_api_key_set' => (bool) config('services.semaphore.key'),
                'mailer' => config('mail.default'),
                'sync_secret_set' => (bool) config('ems.sync.secret'),
                'cloud_url' => config('ems.sync.cloud_url'),
            ],
        ]);
    }

    public function updateSettings(Request $request, AuditLogger $audit)
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        $rules = collect(SystemSettings::definitions())->mapWithKeys(fn ($d, $key) => [$key => $d[4]])->all();
        $changed = SystemSettings::save($request->validate($rules), $request->user()->id);
        if ($changed) {
            $audit->log('settings.updated', null,
                array_map(fn ($c) => $c['from'], $changed), array_map(fn ($c) => $c['to'], $changed));
        }

        return back()->with('success', $changed ? count($changed).' setting(s) saved.' : 'Nothing changed.');
    }

    public function roles(Request $request)
    {
        abort_unless($request->user()->can('users.manage'), 403);
        $roles = Role::with('permissions:id,name')->withCount('users')->orderBy('id')->get();

        return Inertia::render('config/roles', [
            'permissions' => Permissions::ALL,
            'roles' => $roles->map(fn ($r) => [
                'name' => $r->name,
                'users' => $r->users_count,
                'permissions' => $r->name === Permissions::SUPER_ADMIN ? Permissions::ALL : $r->permissions->pluck('name'),
            ]),
        ]);
    }
}
