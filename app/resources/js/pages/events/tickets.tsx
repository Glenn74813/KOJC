import EventLayout from '@/components/ems/event-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { RegistrationsSwitch } from '@/components/ems/registrations-switch';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { askReason, n } from '@/lib/ems';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

interface Row {
    id: string;
    short_code: string;
    status: string;
    seat: string | null;
    name: string;
    registration_id: string | null;
    reference: string | null;
    zone: string | null;
    zone_id: string;
    gate: string | null;
}
interface Zone {
    id: string;
    code: string;
    name: string;
    capacity: number;
    allocated_count: number;
    numbered: boolean;
    status: string;
    tickets: number;
    gates: { id: string; gate_code: string; name: string }[];
}
interface Props {
    event: { id: string; name: string; slug: string };
    tickets: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number; from: number | null; to: number | null };
    filters: { zone: string | null; status: string; q: string };
    zones: Zone[];
    canManage: boolean;
}

/** Event -> Registrations -> Tickets: filter by zone, select people, move them to another zone or gate. */
export default function Tickets({ event, tickets, filters, zones, canManage }: Props) {
    const base = `/events/${event.id}`;
    const [q, setQ] = useState(filters.q);
    const [picked, setPicked] = useState<Set<string>>(new Set());
    const [toZone, setToZone] = useState('');
    const [gate, setGate] = useState('');
    const [notify, setNotify] = useState(true);
    const zone = zones.find((z) => z.id === filters.zone) ?? null;
    const go = (params: Record<string, string | undefined>) => {
        setPicked(new Set());
        router.get(
            `${base}/tickets`,
            { zone: filters.zone ?? undefined, status: filters.status, q: filters.q || undefined, ...params },
            { preserveState: true },
        );
    };
    const active = tickets.data.filter((t) => t.status === 'active');
    const allPicked = active.length > 0 && active.every((t) => picked.has(t.id));
    const toggle = (id: string) =>
        setPicked((p) => {
            const s = new Set(p);
            if (s.has(id)) s.delete(id);
            else s.add(id);
            return s;
        });
    const target = zones.find((z) => z.id === toZone);

    const submit = (url: string, body: Record<string, unknown>, what: string) => {
        const reason = askReason(what);
        if (!reason) return;
        router.post(url, { ...body, reason, notify }, { preserveScroll: true, onSuccess: () => setPicked(new Set()) });
    };
    const move = (scope: 'selected' | 'zone') => {
        if (!target) return;
        const count = scope === 'zone' ? (zone?.tickets ?? 0) : picked.size;
        submit(
            `${base}/tickets/bulk-move`,
            { scope, ticket_ids: [...picked], zone_id: zone?.id, to_zone_id: target.id },
            `Move ${n(count)} ticket(s) to ${target.name}? Each gets a new QR code${target.numbered ? ' and seat' : ''}; old QR codes stop working.`,
        );
    };
    const setGateFor = (scope: 'selected' | 'zone') => {
        const g = zone?.gates.find((x) => x.id === gate);
        if (!g) return;
        const count = scope === 'zone' ? (zone?.tickets ?? 0) : picked.size;
        submit(
            `${base}/tickets/bulk-gate`,
            { scope, ticket_ids: [...picked], zone_id: zone?.id, gate_id: g.id },
            `Print gate ${g.gate_code} on ${n(count)} ticket(s)?`,
        );
    };

    return (
        <EventLayout event={event} title="Registrations">
            <RegistrationsSwitch base={base} current="tickets" />

            <div className="flex flex-wrap items-end gap-3">
                <Field label="Zone" id="t_zone">
                    <NativeSelect
                        id="t_zone"
                        className="w-72"
                        value={filters.zone ?? ''}
                        onChange={(v) => go({ zone: v || undefined, page: undefined })}
                        options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name} (${n(z.tickets)})` }))}
                        placeholder="All zones"
                    />
                </Field>
                <Field label="Status" id="t_status">
                    <NativeSelect
                        id="t_status"
                        className="w-44"
                        value={filters.status}
                        onChange={(v) => go({ status: v, page: undefined })}
                        options={['active', 'cancelled', 'refunded', 'voided', 'revoked', 'all'].map((s) => ({ value: s, label: s }))}
                    />
                </Field>
                <form
                    className="flex items-end gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        go({ q: q || undefined, page: undefined });
                    }}
                >
                    <Field label="Search" id="t_q" value={q} onChange={setQ} placeholder="Name, ticket code, seat or reference" />
                    <Button variant="outline">Search</Button>
                </form>
            </div>

            {canManage && (
                <Section
                    title={picked.size ? `${n(picked.size)} selected` : 'Move or re-gate tickets'}
                    description={
                        zone
                            ? `Tick people below, or act on everyone in ${zone.name} (${n(zone.tickets)} active tickets).`
                            : 'Tick people below. Filter by a zone to act on the whole zone or to change gates.'
                    }
                >
                    <div className="grid gap-4 lg:grid-cols-2">
                        <div className="flex flex-col gap-2 rounded-lg border p-3">
                            <div className="text-sm font-medium">Move to another zone</div>
                            <NativeSelect
                                id="t_to"
                                value={toZone}
                                onChange={setToZone}
                                options={zones
                                    .filter((z) => z.status === 'active' && z.id !== filters.zone)
                                    .map((z) => ({ value: z.id, label: `${z.code} – ${z.name} (${n(z.capacity - z.allocated_count)} seats left)` }))}
                                placeholder="Choose the new zone…"
                            />
                            <div className="flex flex-wrap gap-2">
                                <Button size="sm" disabled={!target || picked.size === 0} onClick={() => move('selected')}>
                                    Move selected ({n(picked.size)})
                                </Button>
                                {zone && (
                                    <Button size="sm" variant="outline" disabled={!target || zone.tickets === 0} onClick={() => move('zone')}>
                                        Move everyone in {zone.code} ({n(zone.tickets)})
                                    </Button>
                                )}
                            </div>
                            <p className="text-muted-foreground text-xs">
                                Each moved ticket gets a new QR code (and a new seat in a numbered zone); the old QR stops working.
                            </p>
                        </div>
                        <div className="flex flex-col gap-2 rounded-lg border p-3">
                            <div className="text-sm font-medium">Change the gate printed on the ticket</div>
                            {zone ? (
                                <>
                                    <NativeSelect
                                        id="t_gate"
                                        value={gate}
                                        onChange={setGate}
                                        options={zone.gates.map((g) => ({ value: g.id, label: `${g.gate_code} – ${g.name}` }))}
                                        placeholder={`Choose a gate of ${zone.name}…`}
                                    />
                                    <div className="flex flex-wrap gap-2">
                                        <Button size="sm" disabled={!gate || picked.size === 0} onClick={() => setGateFor('selected')}>
                                            Set gate for selected ({n(picked.size)})
                                        </Button>
                                        <Button size="sm" variant="outline" disabled={!gate || zone.tickets === 0} onClick={() => setGateFor('zone')}>
                                            Set gate for everyone in {zone.code}
                                        </Button>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        Only gates of this zone: a gate admits one zone. To use another zone's gate, move the tickets to that zone.
                                    </p>
                                </>
                            ) : (
                                <p className="text-muted-foreground text-sm">Filter by a zone first: each gate admits one zone.</p>
                            )}
                        </div>
                    </div>
                    <div className="mt-3">
                        <CheckboxField
                            id="t_notify"
                            label="Send the updated tickets to the attendees (email, or SMS when there is no email)"
                            checked={notify}
                            onChange={setNotify}
                        />
                    </div>
                </Section>
            )}

            <Table
                head={[
                    canManage ? (
                        <input
                            key="all"
                            type="checkbox"
                            aria-label="Select all on this page"
                            checked={allPicked}
                            onChange={() => setPicked(allPicked ? new Set() : new Set(active.map((t) => t.id)))}
                        />
                    ) : (
                        ''
                    ),
                    'Ticket',
                    'Name',
                    'Zone',
                    'Seat',
                    'Gate',
                    'Status',
                ]}
                empty={tickets.data.length === 0}
            >
                {tickets.data.map((t) => (
                    <tr key={t.id} className={picked.has(t.id) ? 'bg-accent' : undefined}>
                        <td>
                            {canManage && t.status === 'active' && (
                                <input type="checkbox" aria-label={`Select ${t.name}`} checked={picked.has(t.id)} onChange={() => toggle(t.id)} />
                            )}
                        </td>
                        <td className="font-mono">{t.short_code}</td>
                        <td>
                            {t.registration_id ? (
                                <Link href={`${base}/registrations/${t.registration_id}`} className="underline-offset-4 hover:underline">
                                    {t.name}
                                </Link>
                            ) : (
                                t.name
                            )}
                            {t.reference && <div className="text-muted-foreground text-xs">{t.reference}</div>}
                        </td>
                        <td>{t.zone}</td>
                        <td className="font-mono">{t.seat ?? <span className="text-muted-foreground font-sans text-xs">free seating</span>}</td>
                        <td>{t.gate ?? '—'}</td>
                        <td>
                            <StatusBadge status={t.status} />
                        </td>
                    </tr>
                ))}
            </Table>
            {tickets.total > 0 && (
                <div className="flex flex-wrap items-center gap-1">
                    <span className="text-muted-foreground mr-2 text-sm">
                        {n(tickets.from ?? 0)}–{n(tickets.to ?? 0)} of {n(tickets.total)}
                    </span>
                    {tickets.links.map((l, i) => (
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
            )}
        </EventLayout>
    );
}
