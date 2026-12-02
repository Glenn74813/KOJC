import { Flash } from '@/components/ems/ui';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/ems';
import { Head, usePage } from '@inertiajs/react';
import { type ReactNode } from 'react';

/** Shell for the Configuration pages (listed in the sidebar): title, description, flash messages. */
export default function ConfigLayout({
    title,
    description,
    children,
    actions,
}: {
    title: string;
    description?: ReactNode;
    children: ReactNode;
    actions?: ReactNode;
}) {
    const can = useCan();
    const path = usePage().url.split('?')[0];
    // The sidebar lists the Configuration pages; the breadcrumb points at the first one this user may open.
    const first = [
        ['/config/venues', 'events.manage'],
        ['/config/gates', 'gates.manage'],
        ['/config/devices', 'devices.view'],
        ['/config/users', 'users.manage'],
        ['/config/settings', 'settings.manage'],
        ['/config/sync', 'sync.manage'],
    ].find(([, perm]) => can(perm))?.[0];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Configuration', href: first ?? '/config' },
                { title, href: path },
            ]}
        >
            <Head title={`${title} · Configuration`} />
            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p className="text-muted-foreground text-sm">Configuration</p>
                        <h1 className="text-2xl font-semibold">{title}</h1>
                        {description && <p className="text-muted-foreground mt-1 max-w-3xl text-sm">{description}</p>}
                    </div>
                    {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
                </div>
                <Flash />
                {children}
            </div>
        </AppLayout>
    );
}
