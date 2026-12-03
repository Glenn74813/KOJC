import { PageShell } from '@/components/ems/event-layout';
import { StatusBadge } from '@/components/ems/ui';
import { fmtDate, n, useCan, useTz } from '@/lib/ems';
import { Link } from '@inertiajs/react';

interface Row {
    id: string;
    name: string;
    slug: string;
    status: string;
    starts_at: string;
    approved_capacity: number;
    // only for users with dashboard.view
    tickets?: number;
    inside?: number;
    pending?: number;
    open_conflicts?: number;
}

export default function Dashboard({ events }: { events: Row[] }) {
    const tz = useTz();
    const can = useCan();
    return (
        <PageShell title="Dashboard" breadcrumbs={[{ title: 'Dashboard', href: '/dashboard' }]}>
            {events.length === 0 && !can('events.view') && (
                <p className="text-muted-foreground">Welcome. Your role has no event pages; use the menu on the left.</p>
            )}
            {events.length === 0 && can('events.view') && (
                <p className="text-muted-foreground">
                    No events yet.{' '}
                    {can('events.manage') && (
                        <Link href="/events" className="underline">
                            Create the first event
                        </Link>
                    )}
                </p>
            )}
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                {events.map((e) => (
                    <Link key={e.id} href={`/events/${e.id}`} className="hover:bg-muted/50 rounded-xl border p-4 transition">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <div className="font-semibold">{e.name}</div>
                                <div className="text-muted-foreground text-sm">{fmtDate(e.starts_at, tz)}</div>
                            </div>
                            <StatusBadge status={e.status} />
                        </div>
                        {e.tickets !== undefined && (
                            <dl className="mt-4 grid grid-cols-2 gap-2 text-sm">
                                <div>
                                    <dt className="text-muted-foreground text-xs">Active tickets</dt>
                                    <dd className="font-semibold tabular-nums">
                                        {n(e.tickets ?? 0)} / {n(e.approved_capacity)}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">Inside now</dt>
                                    <dd className="font-semibold tabular-nums">{n(e.inside ?? 0)}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">Pending approval</dt>
                                    <dd className="font-semibold tabular-nums">{n(e.pending ?? 0)}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">Open conflicts</dt>
                                    <dd className={e.open_conflicts ? 'font-semibold text-red-600' : 'font-semibold'}>{n(e.open_conflicts ?? 0)}</dd>
                                </div>
                            </dl>
                        )}
                    </Link>
                ))}
            </div>
        </PageShell>
    );
}
