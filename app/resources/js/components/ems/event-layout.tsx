import { Flash } from '@/components/ems/ui';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/ems';
import { cn } from '@/lib/utils';
import { Head, Link, usePage } from '@inertiajs/react';
import { type ReactNode } from 'react';

interface EventRef {
    id: string;
    name: string;
    slug?: string;
    status?: string;
}

/** Shell for every event page: breadcrumbs, tabs, flash messages. */
export default function EventLayout({
    event,
    title,
    children,
    actions,
}: {
    event: EventRef;
    title: string;
    children: ReactNode;
    actions?: ReactNode;
}) {
    const can = useCan();
    const { url } = usePage();
    const base = `/events/${event.id}`;
    const tabs = [
        { href: base, label: 'Overview', show: true },
        { href: `${base}/setup`, label: 'Seating', show: can('events.view') },
        // An archived event can no longer be changed, so its form editor is not offered.
        { href: `${base}/form`, label: 'Registration form', show: can('events.manage') && event.status !== 'archived' },
        { href: `${base}/registrations`, label: 'Registrations', show: can('registrations.view') },
        { href: `${base}/imports`, label: 'CSV import', show: can('imports.manage') },
        { href: `${base}/live`, label: 'Live', show: can('dashboard.view') },
        { href: `${base}/reports`, label: 'Reports', show: can('reports.view') },
        { href: `${base}/kiosk`, label: 'Walk-in kiosk', show: can('kiosk.use') },
    ];
    const path = url.split('?')[0];

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Events', href: '/events' },
                { title: event.name, href: base },
                { title, href: path },
            ]}
        >
            <Head title={`${title} · ${event.name}`} />
            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p className="text-muted-foreground text-sm">{event.name}</p>
                        <h1 className="text-2xl font-semibold">{title}</h1>
                    </div>
                    {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
                </div>
                <nav className="flex flex-wrap gap-1 border-b" aria-label="Event sections">
                    {tabs
                        .filter((t) => t.show)
                        .map((t) => {
                            const active = t.href === base ? path === base : path.startsWith(t.href);
                            return (
                                <Link
                                    key={t.href}
                                    href={t.href}
                                    className={cn(
                                        '-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap',
                                        active ? 'border-primary font-medium' : 'text-muted-foreground hover:text-foreground border-transparent',
                                    )}
                                >
                                    {t.label}
                                </Link>
                            );
                        })}
                </nav>
                <Flash />
                {children}
            </div>
        </AppLayout>
    );
}

export function PageShell({
    title,
    children,
    actions,
    breadcrumbs,
}: {
    title: string;
    children: ReactNode;
    actions?: ReactNode;
    breadcrumbs?: { title: string; href: string }[];
}) {
    return (
        <AppLayout breadcrumbs={breadcrumbs ?? [{ title, href: '#' }]}>
            <Head title={title} />
            <div className="flex flex-col gap-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <h1 className="text-2xl font-semibold">{title}</h1>
                    {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
                </div>
                <Flash />
                {children}
            </div>
        </AppLayout>
    );
}
