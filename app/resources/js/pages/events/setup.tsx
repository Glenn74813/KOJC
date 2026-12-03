import EventLayout from '@/components/ems/event-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { RowActions, SeatingBadge } from '@/components/ems/seating-layout';
import { Meter, Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, fromLocalInput, n, useCan, useTz } from '@/lib/ems';
import { cn } from '@/lib/utils';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface ZoneGate {
    id: string;
    code: string;
    name: string;
    type: string;
    status: string;
    venue_off: boolean;
    devices: string[];
}
interface Zone {
    id: string;
    code: string;
    name: string;
    color: string | null;
    status: 'active' | 'inactive';
    capacity: number;
    follows_zone: boolean;
    numbered: boolean;
    allow_walkin: boolean;
    allow_online: boolean;
    allocated_count: number;
    zone_seats: number;
    zone_numbering: 'numbered' | 'free' | null;
    issued: number;
    voided: number;
    checked_in: number;
    remaining: number;
    venue_zone_id: string | null;
    gates: ZoneGate[];
}
interface Emergency {
    id: string;
    zone: string;
    gate: string;
    from: string | null;
    until: string;
    reason: string | null;
    active: boolean;
}
interface Props {
    event: { id: string; name: string; slug: string; approved_capacity: number; config_version: number; status: string };
    venue: { id: string; name: string };
    zones: Zone[];
    emergency: Emergency[];
    allGates: { id: string; label: string; zone_id: string | null }[];
    configuredCapacity: number;
}

const typeLabel: Record<string, string> = { entry: 'entry', exit: 'exit only', entry_exit: 'entry + exit', internal_checkpoint: 'checkpoint' };

/** Event -> Seating: the venue's zones and gates as this event uses them. */
export default function Seating({ event, venue, zones, emergency, allGates, configuredCapacity }: Props) {
    const can = useCan();
    const tz = useTz();
    const editable = can('gates.manage') && event.status !== 'archived';
    const base = `/events/${event.id}`;
    const totals = zones.reduce(
        (t, z) => ({ issued: t.issued + z.issued, checked: t.checked + z.checked_in, left: t.left + (z.status === 'active' ? z.remaining : 0) }),
        { issued: 0, checked: 0, left: 0 },
    );

    return (
        <EventLayout
            event={event}
            title="Seating"
            actions={<span className="text-muted-foreground text-sm">Scanner config version {event.config_version}</span>}
        >
            <p className="text-sm">
                Zones, seats and gates come from <strong>{venue.name}</strong> (
                <Link href={`/config/zones?venue=${venue.id}`} className="underline">
                    Configuration → Venues & seating
                </Link>
                ). For this event you only decide which zones are on, how many of their seats to use, where walk-ins are sold and which gates are
                open.
            </p>

            <div className="grid gap-3 sm:grid-cols-4">
                <Stat
                    label="Seats for this event"
                    value={n(configuredCapacity)}
                    sub={`approved capacity ${n(event.approved_capacity)}`}
                    warn={configuredCapacity > event.approved_capacity}
                />
                <Stat label="Tickets issued" value={n(totals.issued)} />
                <Stat label="Checked in" value={n(totals.checked)} />
                <Stat label="Seats left" value={n(totals.left)} />
            </div>
            {configuredCapacity > event.approved_capacity && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                    The zones that are on hold {n(configuredCapacity)} seats, more than the event's approved capacity of {n(event.approved_capacity)}.
                    Use fewer seats in a zone below, or raise the approved capacity on the Overview tab.
                </p>
            )}

            {zones.length === 0 ? (
                <p className="rounded-lg border p-4 text-sm">
                    {venue.name} has no zones yet.{' '}
                    <Link href={`/config/zones?venue=${venue.id}`} className="underline">
                        Add zones
                    </Link>{' '}
                    and they appear here.
                </p>
            ) : (
                <div className="space-y-3">
                    {zones.map((z) => (
                        <ZoneCard key={z.id} zone={z} base={base} editable={editable} />
                    ))}
                </div>
            )}

            <EmergencySection zones={zones} gates={allGates} emergency={emergency} base={base} editable={editable} tz={tz} />
        </EventLayout>
    );
}

function Stat({ label, value, sub, warn }: { label: string; value: string; sub?: string; warn?: boolean }) {
    return (
        <div className={cn('rounded-xl border p-3', warn && 'border-amber-400')}>
            <div className="text-muted-foreground text-xs uppercase">{label}</div>
            <div className="text-2xl font-semibold tabular-nums">{value}</div>
            {sub && <div className="text-muted-foreground text-xs">{sub}</div>}
        </div>
    );
}

function ZoneCard({ zone: z, base, editable }: { zone: Zone; base: string; editable: boolean }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        status: z.status,
        follows_zone: z.follows_zone,
        capacity: z.capacity,
        allow_walkin: z.allow_walkin,
        allow_online: z.allow_online,
    });
    const on = z.status === 'active';
    const save = (data?: Partial<typeof form.data>) => {
        if (data) {
            router.put(`${base}/seating/${z.id}`, { ...form.data, ...data }, { preserveScroll: true });
            return;
        }
        form.put(`${base}/seating/${z.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const toggleGate = (g: ZoneGate) =>
        router.put(`${base}/gates/${g.id}/status`, { status: g.status === 'active' ? 'inactive' : 'active' }, { preserveScroll: true });
    const entryGates = z.gates.filter((g) => g.type !== 'exit');

    return (
        <section className={cn('rounded-xl border', !on && 'opacity-70')}>
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b p-3">
                <div className="flex min-w-56 items-center gap-2">
                    <span className="size-3 rounded-full" style={{ background: z.color ?? '#0800b5' }} />
                    <div>
                        <div className="font-semibold">
                            <span className="font-mono">{z.code}</span> · {z.name}
                        </div>
                        <div className="mt-0.5 flex items-center gap-2">
                            <SeatingBadge mode={z.numbered ? 'numbered' : 'free'} />
                            {z.zone_numbering && (z.zone_numbering === 'numbered') !== z.numbered && (
                                <span className="text-muted-foreground text-xs" title="The zone changed after this event issued tickets">
                                    (venue now: {z.zone_numbering === 'numbered' ? 'numbered' : 'free'})
                                </span>
                            )}
                        </div>
                    </div>
                </div>
                <div className="text-sm">
                    <div className="text-muted-foreground text-xs uppercase">Seats for this event</div>
                    <div className="font-semibold tabular-nums">
                        {n(z.capacity)} <span className="text-muted-foreground font-normal">of {n(z.zone_seats)}</span>
                    </div>
                </div>
                <div className="w-56 text-sm">
                    <div className="text-muted-foreground text-xs uppercase">
                        Issued {n(z.issued)} · in {n(z.checked_in)} · left {n(z.remaining)}
                    </div>
                    <Meter value={z.allocated_count} max={Math.max(1, z.capacity)} className="mt-1" />
                    {z.voided > 0 && <div className="text-muted-foreground text-xs">{n(z.voided)} cancelled / void</div>}
                </div>
                <div className="text-sm">
                    <div className="text-muted-foreground text-xs uppercase">Online registration</div>
                    <div className={cn('font-medium', !z.allow_online && 'text-muted-foreground')}>{z.allow_online ? 'Open' : 'No'}</div>
                </div>
                <div className="text-sm">
                    <div className="text-muted-foreground text-xs uppercase">Walk-ins</div>
                    <div className="font-medium">{z.allow_walkin ? 'Sold here' : 'No'}</div>
                </div>
                <div className="ml-auto flex items-center gap-2">
                    <StatusBadge status={on ? 'active' : 'inactive'} />
                    {editable && !editing && (
                        <>
                            <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                                Edit
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => save({ status: on ? 'inactive' : 'active' })}
                                disabled={on && z.allocated_count > 0}
                                title={on && z.allocated_count > 0 ? 'This zone has tickets' : undefined}
                            >
                                {on ? 'Turn off' : 'Turn on'}
                            </Button>
                        </>
                    )}
                </div>
            </div>

            {editing && (
                <form
                    className="ems-form bg-muted/40 grid gap-3 border-b p-3 md:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        save();
                    }}
                >
                    <div className="flex flex-col gap-2 md:col-span-2">
                        <CheckboxField
                            id={`fz_${z.id}`}
                            label={`Use all of the zone's seats (${n(z.zone_seats)}), also when the venue changes them`}
                            checked={form.data.follows_zone}
                            onChange={(v) => form.setData({ ...form.data, follows_zone: v, capacity: v ? z.zone_seats : form.data.capacity })}
                        />
                        {!form.data.follows_zone && (
                            <Field
                                label="Seats for this event"
                                id={`cap_${z.id}`}
                                type="number"
                                min={z.allocated_count}
                                max={z.zone_seats}
                                value={form.data.capacity}
                                error={form.errors.capacity}
                                onChange={(v) => form.setData('capacity', Number(v))}
                                hint={`${n(z.allocated_count)} – ${n(z.zone_seats)}.${z.numbered ? ' Numbered seats are given out from the lowest number.' : ''}`}
                            />
                        )}
                    </div>
                    <div className="flex flex-col gap-2">
                        <CheckboxField
                            id={`on_${z.id}`}
                            label="Attendees can choose this zone when registering online"
                            checked={form.data.allow_online}
                            onChange={(v) => form.setData('allow_online', v)}
                        />
                        <CheckboxField
                            id={`wi_${z.id}`}
                            label="Sell walk-in tickets in this zone (kiosk)"
                            checked={form.data.allow_walkin}
                            onChange={(v) => form.setData('allow_walkin', v)}
                        />
                    </div>
                    <div className="ems-action flex gap-2">
                        <Button disabled={form.processing}>Save</Button>
                        <Button type="button" variant="ghost" onClick={() => setEditing(false)}>
                            Cancel
                        </Button>
                    </div>
                    {form.errors.status && <p className="text-sm text-red-600 md:col-span-4">{form.errors.status}</p>}
                </form>
            )}

            <div className="p-3">
                <div className="text-muted-foreground mb-2 text-xs uppercase">
                    Gates of this zone {editable && '· click a gate to switch it on or off for this event'}
                </div>
                {z.gates.length === 0 ? (
                    <p className="text-sm text-amber-700">No gate admits this zone. Add one on Configuration → Venues & seating → Gates.</p>
                ) : (
                    <div className="flex flex-wrap gap-2">
                        {z.gates.map((g) => {
                            const gOn = g.status === 'active';
                            return (
                                <button
                                    key={g.id}
                                    type="button"
                                    disabled={!editable || (g.venue_off && !gOn)}
                                    onClick={() => toggleGate(g)}
                                    className={cn(
                                        'flex min-w-36 flex-col items-start rounded-lg border px-3 py-2 text-left text-sm disabled:cursor-not-allowed',
                                        gOn ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950' : 'bg-muted text-muted-foreground line-through',
                                    )}
                                    title={
                                        g.venue_off
                                            ? 'Switched off for the whole venue'
                                            : gOn
                                              ? 'On — click to switch off for this event'
                                              : 'Off — click to switch on'
                                    }
                                >
                                    <span className="font-semibold">
                                        <span className="font-mono">{g.code}</span> {g.name}
                                    </span>
                                    <span className="text-xs no-underline">
                                        {typeLabel[g.type] ?? g.type} · {g.venue_off ? 'off at venue' : gOn ? 'on' : 'off'}
                                        {g.devices.length > 0 && ` · ${g.devices.length} device${g.devices.length > 1 ? 's' : ''}`}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                )}
                {z.gates.length > 0 && entryGates.every((g) => g.status !== 'active') && (
                    <p className="mt-2 text-sm text-amber-700">
                        All gates of this zone are off: its tickets can only enter through an emergency gate change.
                    </p>
                )}
            </div>
        </section>
    );
}

function EmergencySection({
    zones,
    gates,
    emergency,
    base,
    editable,
    tz,
}: {
    zones: Zone[];
    gates: Props['allGates'];
    emergency: Emergency[];
    base: string;
    editable: boolean;
    tz: string;
}) {
    const form = useForm({ seat_group_id: '', gate_id: '', effective_from: '', effective_until: '', reason: '' });
    const zone = zones.find((z) => z.id === form.data.seat_group_id);
    const own = gates.filter((g) => zone && g.zone_id === zone.venue_zone_id);
    const other = gates.filter((g) => !zone || g.zone_id !== zone.venue_zone_id);

    return (
        <Section
            title="Emergency gate change"
            description="For a set time, let a zone's tickets in through another gate (e.g. a gate is blocked). Needs a reason; recorded in the audit log; scanners get it on their next sync."
        >
            <Table head={['Zone', 'May also enter at', 'From', 'Until', 'Reason', '']} empty={emergency.length === 0}>
                {emergency.map((a) => (
                    <tr key={a.id}>
                        <td>{a.zone}</td>
                        <td className="font-medium">{a.gate}</td>
                        <td>{a.from ? fmtDate(a.from, tz) : 'now'}</td>
                        <td>{fmtDate(a.until, tz)}</td>
                        <td className="text-muted-foreground">{a.reason}</td>
                        <td className="text-right">
                            <div className="flex items-center justify-end gap-2">
                                {a.active ? <StatusBadge status="active" /> : <span className="text-muted-foreground text-xs">upcoming</span>}
                                {editable && (
                                    <RowActions
                                        deleteLabel="End now"
                                        onDelete={() => router.delete(`${base}/emergency-access/${a.id}`, { preserveScroll: true })}
                                    />
                                )}
                            </div>
                        </td>
                    </tr>
                ))}
            </Table>
            {editable && (
                <form
                    className="ems-form mt-3 grid gap-3 md:grid-cols-6"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((d) => ({
                            ...d,
                            effective_from: fromLocalInput(d.effective_from, tz),
                            effective_until: fromLocalInput(d.effective_until, tz),
                        }));
                        form.post(`${base}/emergency-access`, { preserveScroll: true, onSuccess: () => form.reset() });
                    }}
                >
                    <Field label="Zone" id="em_zone" error={form.errors.seat_group_id}>
                        <NativeSelect
                            id="em_zone"
                            value={form.data.seat_group_id}
                            onChange={(v) => form.setData({ ...form.data, seat_group_id: v, gate_id: '' })}
                            options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                            placeholder="Choose…"
                        />
                    </Field>
                    <Field label="Also enter at gate" id="em_gate" error={form.errors.gate_id}>
                        <select
                            id="em_gate"
                            className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                            value={form.data.gate_id}
                            onChange={(e) => form.setData('gate_id', e.target.value)}
                        >
                            <option value="">Choose…</option>
                            {other.length > 0 && (
                                <optgroup label="Gates of other zones">
                                    {other.map((g) => (
                                        <option key={g.id} value={g.id}>
                                            {g.label}
                                        </option>
                                    ))}
                                </optgroup>
                            )}
                            {own.length > 0 && (
                                <optgroup label="Its own gates (e.g. switched off)">
                                    {own.map((g) => (
                                        <option key={g.id} value={g.id}>
                                            {g.label}
                                        </option>
                                    ))}
                                </optgroup>
                            )}
                        </select>
                    </Field>
                    <Field label="From" id="em_from" hint="Blank = now" error={form.errors.effective_from}>
                        <input
                            id="em_from"
                            type="datetime-local"
                            className="border-input h-9 rounded-md border bg-transparent px-2 text-sm"
                            value={form.data.effective_from}
                            onChange={(e) => form.setData('effective_from', e.target.value)}
                        />
                    </Field>
                    <Field label="Until" id="em_until" error={form.errors.effective_until}>
                        <input
                            id="em_until"
                            type="datetime-local"
                            required
                            className="border-input h-9 rounded-md border bg-transparent px-2 text-sm"
                            value={form.data.effective_until}
                            onChange={(e) => form.setData('effective_until', e.target.value)}
                        />
                    </Field>
                    <Field
                        label="Reason"
                        id="em_reason"
                        required
                        value={form.data.reason}
                        error={form.errors.reason}
                        onChange={(v) => form.setData('reason', v)}
                        placeholder="Gate 7 blocked"
                    />
                    <div className="ems-action">
                        <Button disabled={form.processing || !form.data.seat_group_id || !form.data.gate_id}>Save change</Button>
                    </div>
                </form>
            )}
        </Section>
    );
}
