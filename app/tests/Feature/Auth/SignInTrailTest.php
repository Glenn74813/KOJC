<?php

use App\Models\AuditLog;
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
