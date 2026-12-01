<?php

namespace App\Support;

/** Single source of truth for roles and permissions (seeded by RolesAndPermissionsSeeder). */
final class Permissions
{
    public const SUPER_ADMIN = 'Super Admin';

    public const ALL = [
        'users.manage',
        'events.view',
        'events.manage',
        'gates.manage',
        'registrations.view',
        'registrations.manage',
        'attendees.view_pii',
        'attendees.export',
        'imports.manage',
        'tickets.manage',
        'devices.view',
        'devices.manage',
        'devices.enroll',
        'checkins.override',
        'dashboard.view',
        'reports.view',
        'audit.view',
        'kiosk.use',
        'sync.manage',
        'settings.manage',
    ];

    public const ROLES = [
        self::SUPER_ADMIN => ['*'],
        'Event Admin' => [
            'events.view', 'events.manage', 'gates.manage', 'registrations.view', 'registrations.manage',
            'attendees.view_pii', 'attendees.export', 'imports.manage', 'tickets.manage', 'devices.view',
            'devices.manage', 'devices.enroll', 'checkins.override', 'dashboard.view', 'reports.view',
            'audit.view', 'kiosk.use', 'sync.manage',
        ],
        'Registration Staff' => [
            'events.view', 'registrations.view', 'registrations.manage', 'attendees.view_pii', 'imports.manage',
            'tickets.manage', 'kiosk.use',
        ],
        'Gate Supervisor' => [
            'events.view', 'devices.view', 'devices.enroll', 'checkins.override', 'dashboard.view', 'reports.view',
        ],
        'Gate Scanner' => ['events.view'],
        'Vendor' => [],
        'Volunteer' => ['events.view'],
    ];
}
