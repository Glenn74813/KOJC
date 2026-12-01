import EventLayout from '@/components/ems/event-layout';
import { Field } from '@/components/ems/field';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { fmtDate, useCan, useTz } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Reg {
    id: string;
    reference_code: string;
    type: string;
    channel: string;
    status: string;
    waitlist_position: number | null;
    created_at: string;
    attendees_count: number;
    leader: { first_name: string; last_name: string } | null;
}
interface Paginated<T> {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
}

export default function Registrations({
    event,
    registrations,
    filters,
    counts,
    canRegister,
}: {
    event: { id: string; name: string };
    registrations: Paginated<Reg>;
    filters: { q: string; status: string | null };
    counts: Record<string, number>;
    canRegister: boolean;
}) {
    const tz = useTz();
    const can = useCan();
    const [q, setQ] = useState(filters.q ?? '');
    const [adding, setAdding] = useState(false);
    const add = useForm({ first_name: '', last_name: '', phone: '', email: '' });
    const base = `/events/${event.id}/registrations`;
    const go = (params: Record<string, string | null>) => router.get(base, { ...filters, ...params }, { preserveState: true, replace: true });

    return (
        <EventLayout
            event={event}
            title="Registrations"
            actions={
                can('registrations.manage') && (
                    <>
                        <Button variant="outline" onClick={() => router.post(`${base}/promote-waitlist`, {}, { preserveScroll: true })}>
                            Promote waitlist
                        </Button>
                        <Button onClick={() => setAdding(!adding)}>{adding ? 'Close' : 'Add registration'}</Button>
                    </>
                )
            }
        >
            {adding && !canRegister && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                    Tickets can't be issued yet: add a ticket type with a default seat group under{' '}
                    <a href={`/events/${event.id}/setup`} className="underline">
                        Gates &amp; seat groups
                    </a>{' '}
                    first.
                </p>
            )}
            {adding && canRegister && (
                <Section
                    title="Manual registration"
                    description="For help-desk / phone registrations. Tickets are issued immediately if capacity allows."
                >
                    <form
                        className="ems-form grid gap-3 md:grid-cols-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            add.post(base);
                        }}
                    >
                        <Field
                            label="First name"
                            id="a_fn"
                            required
                            value={add.data.first_name}
                            error={add.errors.first_name}
                            onChange={(v) => add.setData('first_name', v)}
                        />
                        <Field
                            label="Last name"
                            id="a_ln"
                            required
                            value={add.data.last_name}
                            error={add.errors.last_name}
                            onChange={(v) => add.setData('last_name', v)}
                        />
                        <Field
                            label="Mobile"
                            id="a_ph"
                            required
                            value={add.data.phone}
                            error={add.errors.phone}
                            onChange={(v) => add.setData('phone', v)}
                            placeholder="09XXXXXXXXX"
                        />
                        <Field label="Email" id="a_em" value={add.data.email} error={add.errors.email} onChange={(v) => add.setData('email', v)} />
                        <Button disabled={add.processing}>Register</Button>
                    </form>
                </Section>
            )}
            <div className="flex flex-wrap items-center gap-2">
                {['', 'pending', 'waitlisted', 'approved', 'rejected', 'cancelled'].map((s) => (
                    <Button
                        key={s || 'all'}
                        size="sm"
                        variant={(filters.status ?? '') === s ? 'default' : 'outline'}
                        onClick={() => go({ status: s || null })}
                    >
                        {s || 'all'} {s && counts[s] ? `(${counts[s]})` : ''}
                    </Button>
                ))}
                <form
                    className="ml-auto flex gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        go({ q });
                    }}
                >
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder="Name, mobile, email, reference or ticket code"
                        className="w-80"
                    />
                    <Button variant="outline">Search</Button>
                </form>
            </div>
            <Table head={['Reference', 'Leader', 'People', 'Type', 'Channel', 'Status', 'Submitted']} empty={registrations.data.length === 0}>
                {registrations.data.map((r) => (
                    <tr key={r.id}>
                        <td>
                            <Link href={`${base}/${r.id}`} className="font-mono font-semibold underline-offset-4 hover:underline">
                                {r.reference_code}
                            </Link>
                        </td>
                        <td>{r.leader ? `${r.leader.first_name} ${r.leader.last_name}` : '—'}</td>
                        <td>{r.attendees_count}</td>
                        <td>{r.type}</td>
                        <td>{r.channel}</td>
                        <td>
                            <StatusBadge status={r.status} />
                            {r.waitlist_position && <span className="text-muted-foreground ml-1 text-xs">#{r.waitlist_position}</span>}
                        </td>
                        <td>{fmtDate(r.created_at, tz)}</td>
                    </tr>
                ))}
            </Table>
            <div className="flex flex-wrap gap-1">
                {registrations.links.map((l, i) => (
                    <Button
                        key={i}
                        size="sm"
                        variant={l.active ? 'default' : 'ghost'}
                        disabled={!l.url}
                        onClick={() => l.url && router.get(l.url, {}, { preserveState: true })}
                    >
                        <span dangerouslySetInnerHTML={{ __html: l.label }} />
                    </Button>
                ))}
            </div>
        </EventLayout>
    );
}
