import { EventFormFields, emptyEvent, eventPayload, type EventFormData } from '@/components/ems/event-form';
import { PageShell } from '@/components/ems/event-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { RowActions } from '@/components/ems/seating-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, useCan, useTz } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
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
    templates: { id: string; name: string }[];
}

export default function EventsIndex({ events, venues, statuses, policies, defaults, templates }: Props) {
    const tz = useTz();
    const can = useCan();
    const [open, setOpen] = useState(false);
    const form = useForm<EventFormData>({
        ...emptyEvent(venues[0]?.id ?? '', venues[0]?.approved_capacity ?? 75000),
        ...defaults,
        form_template_id: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => eventPayload(d, tz));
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
                        <div className="bg-muted/40 grid gap-4 rounded-lg p-3 md:col-span-2 md:grid-cols-2">
                            <p className="text-muted-foreground text-sm md:col-span-2">
                                Seating comes from the venue: every zone (with its seats and gates) is added to the event. Optionally start from a
                                pre-made registration form; the event gets its own copy.
                            </p>
                            <Field
                                label="Registration form"
                                id="form_template_id"
                                error={form.errors.form_template_id}
                                hint={
                                    templates.length === 0
                                        ? 'No form templates yet (Configuration → Registration forms).'
                                        : 'Privacy notice, settings and questions.'
                                }
                            >
                                <NativeSelect
                                    id="form_template_id"
                                    value={String(form.data.form_template_id)}
                                    onChange={(v) => form.setData('form_template_id', v)}
                                    options={templates.map((t) => ({ value: t.id, label: t.name }))}
                                    placeholder="None — default form"
                                />
                            </Field>
                        </div>
                        <div className="md:col-span-2">
                            <Button disabled={form.processing}>Create event</Button>
                        </div>
                    </form>
                </Section>
            )}
            <Table head={['Event', 'Venue', 'Starts', 'Status', 'Active tickets', '']} empty={events.length === 0}>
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
                        <td>
                            {can('events.manage') && (
                                <RowActions
                                    onEdit={() => router.visit(`/events/${e.id}`)}
                                    onDelete={() =>
                                        confirm(
                                            `Delete ${e.name}? Only events without registrations, tickets, scans or phones can be deleted; otherwise close or archive it.`,
                                        ) && router.delete(`/events/${e.id}`, { preserveScroll: true })
                                    }
                                />
                            )}
                        </td>
                    </tr>
                ))}
            </Table>
        </PageShell>
    );
}
