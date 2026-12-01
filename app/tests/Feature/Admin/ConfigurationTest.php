<?php

use App\Jobs\DeliverTicketCredential;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Messaging\LogSmsGateway;
use App\Support\SystemSettings;
use Tests\Support\Scenario;

function validSettings(array $o = []): array
{
    return $o + SystemSettings::current() + ['kiosk_printer_host' => ''];
}

it('saves system settings, applies them immediately and audits the change', function () {
    $admin = Scenario::admin();
    $this->actingAs($admin)->put('/config/settings', validSettings([
        'organization_name' => 'KOJC Davao', 'ticket_expiry_grace_hours' => 2, 'default_device_lease_hours' => 8,
    ]))->assertSessionHasNoErrors();

    expect(config('ems.organization_name'))->toBe('KOJC Davao')
        ->and(Setting::whereNull('event_id')->where('key', 'ticket_expiry_grace_hours')->value('value'))->toBe(2)
        ->and(AuditLog::where('action', 'settings.updated')->first()->new_values)->toMatchArray(['organization_name' => 'KOJC Davao']);

    // A fresh boot reads them back from the database.
    config(['ems.organization_name' => 'reset']);
    SystemSettings::forgetCache();
    SystemSettings::apply();
    expect(config('ems.organization_name'))->toBe('KOJC Davao')
        ->and(config('ems.events.default_device_lease_hours'))->toBe(8);
});

it('validates settings', function () {
    $admin = Scenario::admin();
    $this->actingAs($admin)->put('/config/settings', validSettings(['sms_ticket_template' => 'no link here', 'sms_driver' => 'pigeon', 'display_timezone' => 'Mars/Base']))
        ->assertSessionHasErrors(['sms_ticket_template', 'sms_driver', 'display_timezone']);
});

it('uses the configured SMS template and ticket grace period', function () {
    LogSmsGateway::$sent = [];
    $s = Scenario::make();
    $admin = Scenario::admin();
    $this->actingAs($admin)->put('/config/settings', validSettings(['sms_ticket_template' => 'Hi {name}! {event} ticket {code}: {url}', 'ticket_expiry_grace_hours' => 1]))
        ->assertSessionHasNoErrors();

    $t = $s->ticket(attendee: ['first_name' => 'Lito', 'phone' => '09171234567']);
    DeliverTicketCredential::queueFor($t->load('attendee'), ['sms']);

    expect(LogSmsGateway::$sent[0]['message'])->toStartWith("Hi Lito! {$s->event->name} ticket {$t->short_code}: http")
        ->and($t->expires_at->equalTo($s->event->ends_at->copy()->addHour()))->toBeTrue();
});

it('restricts configuration pages by permission and keeps old links working', function () {
    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->get('/config/settings')->assertForbidden();
    $this->actingAs($staff)->put('/config/settings', validSettings())->assertForbidden();
    $this->actingAs($staff)->get('/config/roles')->assertForbidden();

    $this->actingAs(Scenario::admin())->get('/venues')->assertRedirect('/config/venues');
    $this->actingAs(Scenario::admin())->get('/users')->assertRedirect('/config/users');
    $this->actingAs(Scenario::admin())->get('/config')->assertRedirect('/config/settings');
});
