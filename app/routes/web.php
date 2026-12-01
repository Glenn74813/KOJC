<?php

use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\ConfigurationController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\FormTemplateController;
use App\Http\Controllers\Admin\GateSetupController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\KioskController;
use App\Http\Controllers\Admin\LiveController;
use App\Http\Controllers\Admin\RegistrationController;
use App\Http\Controllers\Admin\RegistrationFormController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SeatingPlanController;
use App\Http\Controllers\Admin\SyncController;
use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VenueController;
use App\Http\Controllers\Public\PublicRegistrationController;
use App\Models\Event;
use Illuminate\Support\Facades\Route;

/*
| Public (attendee-facing) pages
*/
Route::get('/', [PublicRegistrationController::class, 'home'])->name('home');
Route::get('e/{event:slug}', [PublicRegistrationController::class, 'show'])->name('public.register');
Route::post('e/{event:slug}', [PublicRegistrationController::class, 'store'])->middleware('throttle:public-registration')->name('public.register.store');
Route::get('e/{event:slug}/done/{registration}', [PublicRegistrationController::class, 'done'])->middleware('signed')->name('public.done');
Route::get('e/{event:slug}/resend', [PublicRegistrationController::class, 'resendForm'])->name('public.resend');
Route::post('e/{event:slug}/resend', [PublicRegistrationController::class, 'resend'])->middleware('throttle:ticket-resend')->name('public.resend.store');
Route::get('t/{ticket}', [PublicRegistrationController::class, 'ticket'])->middleware('signed')->name('tickets.public');

/*
| Staff admin
*/
Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Configuration module (system-wide settings; event setup stays inside each event)
    Route::prefix('config')->group(function () {
        Route::redirect('/', '/config/settings');
        Route::get('settings', [ConfigurationController::class, 'settings'])->name('config.settings');
        Route::put('settings', [ConfigurationController::class, 'updateSettings'])->name('config.settings.update');
        Route::get('roles', [ConfigurationController::class, 'roles'])->name('config.roles');

        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');

        Route::get('venues', [VenueController::class, 'index'])->name('venues.index');
        Route::post('venues', [VenueController::class, 'store'])->name('venues.store');
        Route::put('venues/{venue}', [VenueController::class, 'update'])->name('venues.update');
        Route::post('venues/{venue}/zones', [VenueController::class, 'storeZone'])->name('venues.zones.store');
        Route::put('venues/{venue}/zones/{zone}', [VenueController::class, 'updateZone'])->name('venues.zones.update');
        Route::delete('venues/{venue}/zones/{zone}', [VenueController::class, 'destroyZone'])->name('venues.zones.destroy');

        // Gates belong to the venue
        Route::post('venues/{venue}/gates', [VenueController::class, 'storeGate'])->name('venues.gates.store');
        Route::put('venues/{venue}/gates/{gate}', [VenueController::class, 'updateGate'])->name('venues.gates.update');
        Route::delete('venues/{venue}/gates/{gate}', [VenueController::class, 'destroyGate'])->name('venues.gates.destroy');

        // Seating plans (reusable seat groups + gate mapping + ticket types)
        Route::get('seating-plans', [SeatingPlanController::class, 'index'])->name('config.seating-plans.index');
        Route::post('seating-plans', [SeatingPlanController::class, 'store'])->name('config.seating-plans.store');
        Route::get('seating-plans/{plan}', [SeatingPlanController::class, 'show'])->name('config.seating-plans.show');
        Route::put('seating-plans/{plan}', [SeatingPlanController::class, 'update'])->name('config.seating-plans.update');
        Route::delete('seating-plans/{plan}', [SeatingPlanController::class, 'destroy'])->name('config.seating-plans.destroy');
        Route::post('seating-plans/{plan}/groups', [SeatingPlanController::class, 'storeGroup']);
        Route::post('seating-plans/{plan}/groups/from-zones', [SeatingPlanController::class, 'groupsFromZones']);
        Route::put('seating-plans/{plan}/groups/{group}', [SeatingPlanController::class, 'updateGroup']);
        Route::delete('seating-plans/{plan}/groups/{group}', [SeatingPlanController::class, 'destroyGroup']);
        Route::post('seating-plans/{plan}/groups/{group}/gates', [SeatingPlanController::class, 'storeGate']);
        Route::delete('seating-plans/{plan}/gates/{gate}', [SeatingPlanController::class, 'destroyGate']);
        Route::post('seating-plans/{plan}/ticket-types', [SeatingPlanController::class, 'storeType']);
        Route::put('seating-plans/{plan}/ticket-types/{type}', [SeatingPlanController::class, 'updateType']);
        Route::delete('seating-plans/{plan}/ticket-types/{type}', [SeatingPlanController::class, 'destroyType']);

        // Registration form templates
        Route::get('forms', [FormTemplateController::class, 'index'])->name('config.form-templates.index');
        Route::post('forms', [FormTemplateController::class, 'store'])->name('config.form-templates.store');
        Route::get('forms/{template}', [FormTemplateController::class, 'show'])->name('config.form-templates.show');
        Route::put('forms/{template}', [FormTemplateController::class, 'update'])->name('config.form-templates.update');
        Route::delete('forms/{template}', [FormTemplateController::class, 'destroy'])->name('config.form-templates.destroy');
        Route::post('forms/{template}/fields', [FormTemplateController::class, 'storeField']);
        Route::put('forms/{template}/fields/{field}', [FormTemplateController::class, 'updateField']);
        Route::delete('forms/{template}/fields/{field}', [FormTemplateController::class, 'destroyField']);

        // Scanner phones and kiosks
        Route::get('devices', [DeviceController::class, 'index'])->name('config.devices');
        Route::post('devices/invitations', [DeviceController::class, 'invite'])->name('devices.invite-unassigned');
        Route::delete('devices/invitations/{token}', [DeviceController::class, 'revokeInvitation'])->name('devices.invitations.revoke');
        Route::post('devices/{event}/invitations', [DeviceController::class, 'invite'])->name('devices.invite');
        Route::post('devices/{event}/assign-waiting', [DeviceController::class, 'assignWaiting'])->name('devices.assign-waiting');

        Route::get('sync', [SyncController::class, 'index'])->name('sync.index');
        Route::get('sync/export/{event}', [SyncController::class, 'export'])->name('sync.export');
        Route::post('sync/import', [SyncController::class, 'import'])->name('sync.import');
    });
    // Old addresses keep working.
    Route::redirect('users', '/config/users');
    Route::redirect('venues', '/config/venues');
    Route::redirect('sync', '/config/sync');

    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');

    Route::get('devices/{device}', [DeviceController::class, 'show'])->name('devices.show');
    Route::put('devices/{device}/status', [DeviceController::class, 'status'])->name('devices.status');
    Route::put('devices/{device}/assignment', [DeviceController::class, 'assign'])->name('devices.assign');
    Route::post('devices/{device}/force-sync', [DeviceController::class, 'forceSync'])->name('devices.force-sync');
    Route::post('devices/{device}/rotate', [DeviceController::class, 'rotate'])->name('devices.rotate');

    Route::get('imports/template.csv', [ImportController::class, 'template'])->name('imports.template');

    Route::get('events', [EventController::class, 'index'])->name('events.index');
    Route::post('events', [EventController::class, 'store'])->name('events.store');

    Route::prefix('events/{event}')->name('events.')->group(function () {
        Route::get('/', [EventController::class, 'show'])->name('show');
        Route::put('/', [EventController::class, 'update'])->name('update');
        Route::post('sessions', [EventController::class, 'storeSession'])->name('sessions.store');
        Route::delete('sessions/{session}', [EventController::class, 'destroySession'])->name('sessions.destroy');

        // Gates, seat groups, access mapping, ticket types
        Route::get('setup', [GateSetupController::class, 'index'])->name('setup');
        Route::put('gates/{gate}/status', [GateSetupController::class, 'toggleGate'])->name('gates.toggle');
        Route::post('seating-plan', [GateSetupController::class, 'applyPlan'])->name('seating-plan.apply');
        Route::post('seat-groups', [GateSetupController::class, 'storeSeatGroup'])->name('seat-groups.store');
        Route::post('seat-groups/from-zones', [GateSetupController::class, 'seatGroupsFromZones'])->name('seat-groups.from-zones');
        Route::put('seat-groups/{seatGroup}', [GateSetupController::class, 'updateSeatGroup'])->name('seat-groups.update')->scopeBindings();
        Route::post('access', [GateSetupController::class, 'grantAccess'])->name('access.store');
        Route::delete('access/{access}', [GateSetupController::class, 'endAccess'])->name('access.end');
        Route::post('ticket-types', [GateSetupController::class, 'storeTicketType'])->name('ticket-types.store');
        Route::put('ticket-types/{ticketType}', [GateSetupController::class, 'updateTicketType'])->name('ticket-types.update');

        // Registration form builder
        Route::get('form', [RegistrationFormController::class, 'edit'])->name('form.edit');
        Route::post('form/template', [RegistrationFormController::class, 'applyTemplate'])->name('form.template');
        Route::put('form/{form}', [RegistrationFormController::class, 'update'])->name('form.update');
        Route::post('form/{form}/fields', [RegistrationFormController::class, 'storeField'])->name('form.fields.store');
        Route::put('form/{form}/fields/{field}', [RegistrationFormController::class, 'updateField'])->name('form.fields.update');
        Route::delete('form/{form}/fields/{field}', [RegistrationFormController::class, 'destroyField'])->name('form.fields.destroy');

        // Registrations & tickets
        Route::get('registrations', [RegistrationController::class, 'index'])->name('registrations.index');
        Route::post('registrations', [RegistrationController::class, 'store'])->name('registrations.store');
        Route::post('registrations/promote-waitlist', [RegistrationController::class, 'promoteWaitlist'])->name('registrations.promote');
        Route::get('registrations/{registration}', [RegistrationController::class, 'show'])->name('registrations.show');
        Route::post('registrations/{registration}/approve', [RegistrationController::class, 'approve'])->name('registrations.approve');
        Route::post('registrations/{registration}/reject', [RegistrationController::class, 'reject'])->name('registrations.reject');
        Route::post('registrations/{registration}/cancel', [RegistrationController::class, 'cancel'])->name('registrations.cancel');
        Route::post('tickets/{ticket}/status', [TicketController::class, 'status'])->name('tickets.status');
        Route::post('tickets/{ticket}/reissue', [TicketController::class, 'reissue'])->name('tickets.reissue');
        Route::post('tickets/{ticket}/resend', [TicketController::class, 'resend'])->name('tickets.resend');
        Route::post('tickets/{ticket}/move', [TicketController::class, 'move'])->name('tickets.move');
        Route::get('tickets/{ticket}/pdf', [TicketController::class, 'pdf'])->name('tickets.pdf');
        Route::get('tickets-pdf', [TicketController::class, 'batchPdf'])->name('tickets.batch-pdf');

        // CSV import
        Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('imports', [ImportController::class, 'store'])->name('imports.store');
        Route::post('imports/{batch}/commit', [ImportController::class, 'commit'])->name('imports.commit');
        Route::get('imports/{batch}/report', [ImportController::class, 'report'])->name('imports.report');

        // Devices
        Route::get('devices', fn (Event $event) => redirect('/config/devices?event='.$event->id))->name('devices.index');

        // Operations
        Route::get('live', [LiveController::class, 'show'])->name('live');
        Route::get('live/data', [LiveController::class, 'data'])->name('live.data');
        Route::get('reports', [ReportController::class, 'index'])->name('reports');
        Route::get('reports/export/{type}', [ReportController::class, 'export'])->name('reports.export');
        Route::post('conflicts/{conflict}', [ReportController::class, 'reviewConflict'])->name('conflicts.review');

        // Walk-in kiosk
        Route::get('kiosk', [KioskController::class, 'show'])->name('kiosk');
        Route::post('kiosk', [KioskController::class, 'store'])->name('kiosk.store');
        Route::get('kiosk/tickets/{ticket}/print', [KioskController::class, 'print'])->name('kiosk.print');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
