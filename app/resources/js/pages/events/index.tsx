import { EventFormFields, emptyEvent, eventPayload } from '@/components/ems/event-form';
import { PageShell } from '@/components/ems/event-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, useCan, useTz } from '@/lib/ems';
import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface EventRow {
    id: string;
    name: string;
    slug: string;
    status: string;
    starts_at: string;
    approved_capacity: number;
    active_tickets: number;
    venue: { name: string } | null;
}

interface Props {
    events: EventRow[];
    venues: { id: string; name: string; approved_capacity: number }[];
    statuses: string[];
    policies: string[];
    defaults: { reentry_policy: string; duplicate_window_seconds: number; device_lease_hours: number };
}

export default function EventsIndex({ events, venues, statuses, policies, defaults }: Props) {
    const tz = useTz();
    const can = useCan();
    const [open, setOpen] = useState(false);
    const form = useForm({ ...emptyEvent(venues[0]?.id ?? '', venues[0]?.approved_capacity ?? 75000), ...defaults });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform(eventPayload);
        form.post('/events');
    };

    return (
        <PageShell
            title="Events"
            breadcrumbs={[{ title: 'Events', href: '/events' }]}
            actions={can('events.manage') && venues.length > 0 && <Button onClick={() => setOpen(!open)}>{open ? 'Close' : 'New event'}</Button>}
        >
            {venues.length === 0 && can('events.manage') && (
                <p className="text-sm">
                    First{' '}
                    <Link href="/config/venues" className="underline">
                        create a venue
                    </Link>
                    , then create events in it.
                </p>
            )}
            {open && (
                <Section title="New event">
                    <form onSubmit={submit} className="grid gap-4 md:grid-cols-2">
                        <EventFormFields form={form} venues={venues} statuses={statuses} policies={policies} autoSlug />
                        <div className="md:col-span-2">
                            <Button disabled={form.processing}>Create event</Button>
                        </div>
                    </form>
                </Section>
            )}
            <Table head={['Event', 'Venue', 'Starts', 'Status', 'Active tickets']} empty={events.length === 0}>
                {events.map((e) => (
                    <tr key={e.id}>
                        <td>
                            <Link href={`/events/${e.id}`} className="font-medium underline-offset-4 hover:underline">
                                {e.name}
                            </Link>
                            <div className="text-muted-foreground text-xs">/e/{e.slug}</div>
                        </td>
                        <td>{e.venue?.name}</td>
                        <td>{fmtDate(e.starts_at, tz)}</td>
                        <td>
                            <StatusBadge status={e.status} />
                        </td>
                        <td className="tabular-nums">
                            {n(e.active_tickets)} / {n(e.approved_capacity)}
                        </td>
                    </tr>
                ))}
            </Table>
        </PageShell>
    );
}
