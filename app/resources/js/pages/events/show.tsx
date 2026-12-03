import { EventFormFields, eventPayload, eventToForm } from '@/components/ems/event-form';
import EventLayout from '@/components/ems/event-layout';
import { Field } from '@/components/ems/field';
import { PosterUpload } from '@/components/ems/poster-upload';
import { RowActions } from '@/components/ems/seating-layout';
import { Section, StatCard, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, fromLocalInput, n, toLocalInput, useCan, useTz } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    event: Record<string, unknown> & {
        id: string;
        name: string;
        slug: string;
        approved_capacity: number;
        sessions: { id: string; name: string; starts_at: string; ends_at: string }[];
    };
    venues: { id: string; name: string }[];
    posterUrl: string | null;
    statuses: string[];
    policies: string[];
    summary: {
        configured_capacity: number;
        capacity_mismatch: boolean;
        gates: number;
        seat_groups: number;
        registrations: number;
        pending: number;
        waitlisted: number;
        tickets_active: number;
        tickets_inactive: number;
        checked_in: number;
        devices: number;
        public_url: string;
        registration_problems: string[];
        form_template: string | null;
    };
}

export default function EventShow({ event, venues, statuses, policies, summary, posterUrl }: Props) {
    const tz = useTz();
    const can = useCan();
    const form = useForm(eventToForm(event, tz));
    const session = useForm({ name: '', starts_at: '', ends_at: '' });
    const [editingSession, setEditingSession] = useState<string | null>(null);

    return (
        <EventLayout event={event} title="Overview">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard label="Active tickets" value={n(summary.tickets_active)} sub={`${n(summary.tickets_inactive)} cancelled/voided`} />
                <StatCard
                    label="Seats in zones"
                    value={n(summary.configured_capacity)}
                    sub={`approved: ${n(event.approved_capacity)}`}
                    tone={summary.capacity_mismatch && !event.capacity_override ? 'warn' : undefined}
                />
                <StatCard
                    label="Registrations"
                    value={n(summary.registrations)}
                    sub={`${n(summary.pending)} pending · ${n(summary.waitlisted)} waitlisted`}
                />
                <StatCard label="Checked in" value={n(summary.checked_in)} sub={`${summary.gates} gates · ${summary.devices} devices`} />
            </div>
            {summary.capacity_mismatch && !event.capacity_override && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                    The zones that are on hold {n(summary.configured_capacity)} seats but the approved venue capacity is {n(event.approved_capacity)}.
                    Adjust seats per zone on the Seating tab, or tick the authorized override below with a reason.
                </p>
            )}
            {summary.registration_problems.length > 0 ? (
                <div className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                    <p className="font-semibold">Online registration is not open yet:</p>
                    <ul className="mt-1 list-disc pl-5">
                        {summary.registration_problems.map((p) => (
                            <li key={p}>{p}</li>
                        ))}
                    </ul>
                </div>
            ) : (
                <p className="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100">
                    Online registration is open.
                </p>
            )}
            <p className="text-sm">
                Registration form template: <strong>{summary.form_template ?? 'none'}</strong> ·{' '}
                <a href={`/events/${event.id}/setup`} className="underline">
                    Seating
                </a>
            </p>
            <p className="text-sm">
                Public registration link:{' '}
                <a href={summary.public_url} className="font-mono underline" target="_blank" rel="noreferrer">
                    {summary.public_url}
                </a>
            </p>

            {event.status === 'archived' && (
                <p className="rounded-lg border p-3 text-sm">
                    This event is archived and read-only. Change its status from an un-archived copy, or ask a Super Admin.
                </p>
            )}
            <PosterUpload
                eventId={event.id}
                posterUrl={posterUrl}
                publicUrl={summary.public_url}
                editable={can('events.manage') && event.status !== 'archived'}
            />

            {can('events.manage') && event.status !== 'archived' && (
                <Section title="Event settings">
                    <form
                        className="grid gap-4 md:grid-cols-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.transform((d) => eventPayload(d, tz));
                            form.put(`/events/${event.id}`, { preserveScroll: true });
                        }}
                    >
                        <EventFormFields form={form} venues={venues} statuses={statuses} policies={policies} />
                        <div className="md:col-span-2">
                            <Button disabled={form.processing}>Save</Button>
                        </div>
                    </form>
                </Section>
            )}

            <Section title="Sessions / schedule">
                <Table head={['Session', 'Starts', 'Ends', '']} empty={event.sessions.length === 0}>
                    {event.sessions.map((s) => (
                        <tr key={s.id}>
                            <td>{s.name}</td>
                            <td>{fmtDate(s.starts_at, tz)}</td>
                            <td>{fmtDate(s.ends_at, tz)}</td>
                            <td>
                                {can('events.manage') && event.status !== 'archived' && (
                                    <RowActions
                                        onEdit={() => {
                                            setEditingSession(s.id);
                                            session.clearErrors();
                                            session.setData({
                                                name: s.name,
                                                starts_at: toLocalInput(s.starts_at, tz),
                                                ends_at: toLocalInput(s.ends_at, tz),
                                            });
                                        }}
                                        onDelete={() =>
                                            confirm(`Delete the session ${s.name}?`) &&
                                            router.delete(`/events/${event.id}/sessions/${s.id}`, { preserveScroll: true })
                                        }
                                    />
                                )}
                            </td>
                        </tr>
                    ))}
                </Table>
                {can('events.manage') && event.status !== 'archived' && (
                    <form
                        className="ems-form mt-3 grid gap-3 md:grid-cols-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            session.transform((d) => ({ ...d, starts_at: fromLocalInput(d.starts_at, tz), ends_at: fromLocalInput(d.ends_at, tz) }));
                            const done = { preserveScroll: true, onSuccess: () => (session.reset(), setEditingSession(null)) };
                            if (editingSession) session.put(`/events/${event.id}/sessions/${editingSession}`, done);
                            else session.post(`/events/${event.id}/sessions`, done);
                        }}
                    >
                        <Field
                            label="Name"
                            id="s_name"
                            value={session.data.name}
                            error={session.errors.name}
                            onChange={(v) => session.setData('name', v)}
                        />
                        <Field
                            label="Starts"
                            id="s_start"
                            type="datetime-local"
                            value={session.data.starts_at}
                            error={session.errors.starts_at}
                            onChange={(v) => session.setData('starts_at', v)}
                        />
                        <Field
                            label="Ends"
                            id="s_end"
                            type="datetime-local"
                            value={session.data.ends_at}
                            error={session.errors.ends_at}
                            onChange={(v) => session.setData('ends_at', v)}
                        />
                        <div className="flex items-end gap-2">
                            <Button variant="outline" disabled={session.processing}>
                                {editingSession ? 'Save session' : 'Add session'}
                            </Button>
                            {editingSession && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setEditingSession(null);
                                        session.reset();
                                    }}
                                >
                                    Cancel
                                </Button>
                            )}
                        </div>
                    </form>
                )}
            </Section>
        </EventLayout>
    );
}
