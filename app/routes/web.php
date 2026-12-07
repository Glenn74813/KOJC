<?php

use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\ConfigurationController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\EventPosterController;
use App\Http\Controllers\Admin\FormTemplateController;
use App\Http\Controllers\Admin\GateAssignmentController;
use App\Http\Controllers\Admin\GateCatalogController;
use App\Http\Controllers\Admin\GateSetupController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\KioskController;
use App\Http\Controllers\Admin\LiveController;
use App\Http\Controllers\Admin\RegistrationController;
use App\Http\Controllers\Admin\RegistrationFormController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SeatController;
use App\Http\Controllers\Admin\SignInHistoryController;
use App\Http\Controllers\Admin\SyncController;
use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VenueController;
use App\Http\Controllers\Admin\ZoneController;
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
Route::get('e/{event:slug}/poster', [EventPosterController::class, 'show'])->name('public.poster');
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
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');

        // Venues & seating: venues -> zones (numbered seats or free seating) -> seats -> gate assignment
        Route::get('venues', [VenueController::class, 'index'])->name('venues.index');
        Route::post('venues', [VenueController::class, 'store'])->name('venues.store');
        Route::put('venues/{venue}', [VenueController::class, 'update'])->name('venues.update');
        Route::delete('venues/{venue}', [VenueController::class, 'destroy'])->name('venues.destroy');
        Route::get('zones', [ZoneController::class, 'index'])->name('config.zones');
        Route::post('zones', [ZoneController::class, 'store'])->name('zones.store');
        Route::put('zones/{zone}', [ZoneController::class, 'update'])->name('zones.update');
        Route::delete('zones/{zone}', [ZoneController::class, 'destroy'])->name('zones.destroy');
        Route::get('seats', [SeatController::class, 'index'])->name('config.seats');
        Route::post('seats', [SeatController::class, 'store'])->name('seats.store');
        Route::post('seats/bulk', [SeatController::class, 'bulk'])->name('seats.bulk');
        Route::put('seats/{seat}', [SeatController::class, 'update'])->name('seats.update');
        Route::delete('seats/{seat}', [SeatController::class, 'destroy'])->name('seats.destroy');
        Route::get('gate-assignments', [GateAssignmentController::class, 'index'])->name('config.gate-assignments');
        Route::post('gate-assignments', [GateAssignmentController::class, 'store'])->name('venue-gates.store');
        Route::put('gate-assignments/{gate}', [GateAssignmentController::class, 'update'])->name('venue-gates.update');
        Route::delete('gate-assignments/{gate}', [GateAssignmentController::class, 'destroy'])->name('venue-gates.destroy');

        // Gates: the master list venues assign from
        Route::get('gates', [GateCatalogController::class, 'index'])->name('config.gates');
        Route::post('gates', [GateCatalogController::class, 'store'])->name('gates.store');
        Route::put('gates/{gate}', [GateCatalogController::class, 'update'])->name('gates.update');
        Route::delete('gates/{gate}', [GateCatalogController::class, 'destroy'])->name('gates.destroy');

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
    Route::get('sign-ins', [SignInHistoryController::class, 'index'])->name('sign-ins.index');
    Route::get('sign-ins/export', [SignInHistoryController::class, 'export'])->name('sign-ins.export');

    Route::delete('devices/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');
    Route::get('devices/{device}', [DeviceController::class, 'show'])->name('devices.show');
    Route::put('devices/{device}/status', [DeviceController::class, 'status'])->name('devices.status');
    Route::put('devices/{device}/assignment', [DeviceController::class, 'assign'])->name('devices.assign');
    Route::post('devices/{device}/force-sync', [DeviceController::class, 'forceSync'])->name('devices.force-sync');
    Route::post('devices/{device}/rotate', [DeviceController::class, 'rotate'])->name('devices.rotate');
    Route::post('devices/{device}/renew', [DeviceController::class, 'renew'])->name('devices.renew');

    Route::get('imports/template.csv', [ImportController::class, 'template'])->name('imports.template');

    Route::get('events', [EventController::class, 'index'])->name('events.index');
    Route::post('events', [EventController::class, 'store'])->name('events.store');

    Route::prefix('events/{event}')->name('events.')->group(function () {
        Route::get('/', [EventController::class, 'show'])->name('show');
        Route::delete('/', [EventController::class, 'destroy'])->name('events.destroy');
        Route::put('/', [EventController::class, 'update'])->name('update');
        Route::post('sessions', [EventController::class, 'storeSession'])->name('sessions.store');
        Route::put('sessions/{session}', [EventController::class, 'updateSession'])->name('events.sessions.update');
        Route::delete('sessions/{session}', [EventController::class, 'destroySession'])->name('sessions.destroy');

        // Seating: the venue's zones and gates for this event (seats, walk-ins, gate on/off, emergency gate changes)
        Route::get('setup', [GateSetupController::class, 'index'])->name('setup');
        Route::put('seating/{seatGroup}', [GateSetupController::class, 'updateZone'])->name('seating.update')->scopeBindings();
        Route::put('gates/{gate}/status', [GateSetupController::class, 'toggleGate'])->name('gates.toggle');
        Route::post('emergency-access', [GateSetupController::class, 'grantEmergency'])->name('emergency.store');
        Route::delete('emergency-access/{access}', [GateSetupController::class, 'endEmergency'])->name('emergency.end');

        // Poster shown on the public pages
        Route::post('poster', [EventPosterController::class, 'store'])->name('poster.store');
        Route::delete('poster', [EventPosterController::class, 'destroy'])->name('poster.destroy');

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
        Route::get('attendees/{attendee}/selfie', [RegistrationController::class, 'selfie'])->name('attendees.selfie');
        Route::post('registrations/{registration}/approve', [RegistrationController::class, 'approve'])->name('registrations.approve');
        Route::post('registrations/{registration}/reject', [RegistrationController::class, 'reject'])->name('registrations.reject');
        Route::post('registrations/{registration}/cancel', [RegistrationController::class, 'cancel'])->name('registrations.cancel');
        Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
        Route::post('tickets/bulk-move', [TicketController::class, 'bulkMove'])->name('tickets.bulk-move');
        Route::post('tickets/bulk-gate', [TicketController::class, 'bulkGate'])->name('tickets.bulk-gate');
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
