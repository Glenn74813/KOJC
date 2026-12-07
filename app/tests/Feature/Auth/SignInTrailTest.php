<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditDescriber;
use Illuminate\Support\Collection;
use Tests\Support\Scenario;

function trail(): Collection
{
    return AuditLog::where('action', 'like', 'auth.%')->orderBy('created_at')->orderBy('id')->get();
}

it('records a successful sign-in and sign-out with IP and browser', function () {
    $user = Scenario::userWithRole('Event Admin');
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    $this->withHeaders(['User-Agent' => $ua])->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->post('/logout');

    [$in, $out] = trail()->all();
    expect($in->action)->toBe('auth.login')->and($in->user_id)->toBe($user->id)
        ->and($in->new_values['browser'])->toBe('Chrome on Windows')
        ->and($in->new_values['ip_address'])->toBe('127.0.0.1')
        ->and($out->action)->toBe('auth.logout');
});

it('records failed sign-ins, masking an email that belongs to no account', function () {
    $user = Scenario::userWithRole('Event Admin');
    $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
    $this->post('/login', ['email' => 'stranger@example.com', 'password' => 'x']);

    [$wrong, $unknown] = trail()->all();
    expect($wrong->action)->toBe('auth.login_failed')->and($wrong->user_id)->toBe($user->id)
        ->and($wrong->new_values['reason'])->toBe('wrong password')
        ->and($unknown->user_id)->toBeNull()
        ->and($unknown->new_values['reason'])->toBe('unknown account')
        ->and($unknown->new_values['account'])->toBe('st***@ex***.com');
});

it('never logs a password typed into the email field', function () {
    $this->post('/login', ['email' => 'MySecretPassw0rd!', 'password' => 'x']); // refused as "not an email" before any attempt

    expect(AuditLog::all()->contains(fn ($l) => str_contains(json_encode($l->new_values), 'MySecretPassw0rd')))->toBeFalse();
});

it('names the account when a disabled user tries to sign in', function () {
    $user = Scenario::userWithRole('Event Admin');
    $user->update(['status' => 'disabled']);
    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    expect(trail()->last()->user_id)->toBe($user->id)->and(trail()->last()->new_values['reason'])->toBe('account disabled');
});

it('records a lockout after too many failed sign-ins', function () {
    $user = Scenario::userWithRole('Event Admin');
    foreach (range(1, 6) as $i) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
    }
    expect(trail()->where('action', 'auth.lockout')->first()?->user_id)->toBe($user->id);
});

it('shows the trail in plain words on the audit log', function () {
    $user = Scenario::userWithRole('Event Admin');
    $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
    $log = trail()->last();
    $d = (new AuditDescriber)->describe(collect([$log]))[$log->id];

    expect($d['summary'])->toBe('Failed sign-in')
        ->and(collect($d['changes'])->pluck('label')->all())->toContain('IP address', 'Browser', 'Reason');
    $this->actingAs(Scenario::admin())->get('/audit?action=auth')->assertOk()
        ->assertInertia(fn ($p) => $p->where('actions', fn ($a) => collect($a)->contains('auth')));
});

// ---- Sign-ins page --------------------------------------------------------------------------------------------------

function signInAs(User $u, string $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36'): void
{
    test()->withHeaders(['User-Agent' => $ua])->post('/login', ['email' => $u->email, 'password' => 'password']);
    test()->post('/logout');
}

it('lists the trail with filters and is only for people who may read the audit log', function () {
    $ana = Scenario::userWithRole('Event Admin');
    $ben = Scenario::userWithRole('Registration Staff');
    signInAs($ana);
    $this->post('/login', ['email' => $ben->email, 'password' => 'wrong']);

    $this->actingAs($ben)->get('/sign-ins')->assertForbidden();
    $this->actingAs(Scenario::admin())->get('/sign-ins')->assertOk()
        ->assertInertia(fn ($p) => $p->component('audit/sign-ins', false)->has('rows.data', 3)
            ->where('counts.success', 1)->where('counts.failed', 1)->where('counts.people', 1));
    $this->get('/sign-ins?result=failed')->assertInertia(fn ($p) => $p->has('rows.data', 1)->where('rows.data.0.person', $ben->name));
    $this->get("/sign-ins?user={$ana->id}&result=success")->assertInertia(fn ($p) => $p->has('rows.data', 1)->where('rows.data.0.browser', 'Chrome on Windows'));
    $this->get('/sign-ins?from=2000-01-01&to=2000-01-02')->assertInertia(fn ($p) => $p->has('rows.data', 0));
    $this->get('/sign-ins?result=nonsense&from=bad')->assertOk()->assertInertia(fn ($p) => $p->where('filters.result', null)->where('filters.from', null));
});

it('flags repeated failures from one address and on one account', function () {
    $ana = Scenario::userWithRole('Event Admin');
    config(['ems.limits.registration_per_ip' => 1000]);
    foreach (range(1, 3) as $i) {
        $this->post('/login', ['email' => $ana->email, 'password' => "wrong{$i}"]);
    }
    foreach (range(1, 2) as $i) {
        $this->post('/login', ['email' => "nobody{$i}@example.com", 'password' => 'x']);
    }

    $this->actingAs(Scenario::admin())->get('/sign-ins')->assertInertia(fn ($p) => $p
        ->where('watch.ips.0.ip', '127.0.0.1')->where('watch.ips.0.failures', 5)
        ->where('watch.accounts.0.name', $ana->name)->where('watch.accounts.0.failures', 3)
        // a real UTC time (the page shows it in Manila time), not a bare "2026-12-07 01:22:00"
        ->where('watch.accounts.0.last_at', fn ($t) => str_ends_with($t, '+00:00')));
});

it('marks a sign-in from a browser the person never used before', function () {
    $ana = Scenario::userWithRole('Event Admin');
    signInAs($ana);
    $this->travel(1)->minutes();
    signInAs($ana); // same browser
    $this->travel(1)->minutes();
    signInAs($ana, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1');

    $rows = $this->actingAs(Scenario::admin())->get("/sign-ins?user={$ana->id}&result=success")->inertiaProps('rows.data');
    expect(collect($rows)->map(fn ($r) => [$r['browser'], $r['new_browser']])->all())->toBe([
        ['Safari on iPhone', true],      // newest first
        ['Chrome on Windows', false],
        ['Chrome on Windows', false],    // the very first sign-in is not "new"
    ]);
});

it('downloads the filtered trail as CSV', function () {
    $ana = Scenario::userWithRole('Event Admin');
    signInAs($ana);
    $csv = $this->actingAs(Scenario::admin())->get('/sign-ins/export?result=success')->assertOk()->streamedContent();

    expect($csv)->toContain('time,result,person,email')->toContain('Signed in')->toContain($ana->email)->not->toContain('Signed out');
});

it('says why someone was signed out by the system', function () {
    $ana = Scenario::userWithRole('Event Admin');
    $this->actingAs($ana)->get('/dashboard')->assertOk();
    $ana->update(['status' => 'disabled']);
    $this->get('/dashboard')->assertRedirect('/login');

    expect(trail()->last()->action)->toBe('auth.logout')
        ->and(trail()->last()->new_values['reason'])->toBe('signed out by the system: account disabled');
});
