import { Flash } from '@/components/ems/ui';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/ems';
import { cn } from '@/lib/utils';
import { Head, Link, usePage } from '@inertiajs/react';
import { type ReactNode } from 'react';

/** Shell for the Configuration module: one place for every system-wide setting. */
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
    const tabs = [
        { href: '/config/settings', label: 'System settings', show: can('settings.manage'), match: [] as string[] },
        { href: '/config/venues', label: 'Venues & seating', show: can('events.manage'), match: ['/config/zones', '/config/seats', '/config/gates'] },
        { href: '/config/forms', label: 'Registration forms', show: can('events.manage') },
        { href: '/config/devices', label: 'Devices', show: can('devices.view') },
        { href: '/config/users', label: 'Users', show: can('users.manage') },
        { href: '/config/roles', label: 'Roles & permissions', show: can('users.manage') },
        { href: '/config/sync', label: 'Cloud ↔ on-site sync', show: can('sync.manage') },
    ].filter((t) => t.show);

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Configuration', href: tabs[0]?.href ?? '/config' },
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
                <nav className="flex flex-wrap gap-1 border-b" aria-label="Configuration sections">
                    {tabs.map((t) => (
                        <Link
                            key={t.href}
                            href={t.href}
                            className={cn(
                                '-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap',
                                [t.href, ...(t.match ?? [])].some((h) => path.startsWith(h))
                                    ? 'border-primary font-medium'
                                    : 'text-muted-foreground hover:text-foreground border-transparent',
                            )}
                        >
                            {t.label}
                        </Link>
                    ))}
                </nav>
                <Flash />
                {children}
            </div>
        </AppLayout>
    );
}
