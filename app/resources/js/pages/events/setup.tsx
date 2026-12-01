import EventLayout from '@/components/ems/event-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { Meter, Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, fromLocalInput, n, useCan, useTz } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Gate {
    id: string;
    gate_code: string;
    name: string;
    location_description: string | null;
    gate_type: string;
    status: string;
    venue_zone_id: string | null;
    assignments: { id: string; device: { id: string; name: string; status: string } | null; staff: { name: string } | null }[];
    /** seat groups that use this gate now; empty = free */
    used_by: { id: string; name: string }[];
}
interface Access {
    id: string;
    gate_id: string;
    gate: { gate_code: string; name: string; status: string };
    is_primary: boolean;
    effective_from: string | null;
    effective_until: string | null;
    reason: string | null;
    active: boolean;
    temporary: boolean;
}
interface SeatGroup {
    id: string;
    code: string;
    name: string;
    color: string | null;
    capacity: number;
    allocated_count: number;
    issued: number;
    voided: number;
    checked_in: number;
    remaining: number;
    allow_walkin: boolean;
    status: string;
    venue_zone_id: string | null;
    access: Access[];
}
interface TicketType {
    id: string;
    code: string;
    name: string;
    is_walkin: boolean;
    reentry_allowed: boolean | null;
    max_per_registration: number;
    default_seat_group_id: string | null;
    default_seat_group: { name: string } | null;
}
interface Props {
    event: { id: string; name: string; approved_capacity: number; config_version: number; capacity_override: boolean; status: string };
    gates: Gate[];
    seatGroups: SeatGroup[];
    ticketTypes: TicketType[];
    zones: { id: string; code: string; name: string; capacity: number; used: number }[];
    venue: { id: string; name: string; approved_capacity: number };
    gateTypes: string[];
    plans: { id: string; name: string }[];
    currentPlan: { id: string; name: string } | null;
    hasTickets: boolean;
    configuredCapacity: number;
}

const gateTypeLabel: Record<string, string> = {
    entry: 'Entry',
    exit: 'Exit',
    entry_exit: 'Entry + exit',
    internal_checkpoint: 'Internal checkpoint',
};

export default function Setup({ event, gates, seatGroups, ticketTypes, zones, venue, configuredCapacity, plans, currentPlan, hasTickets }: Props) {
    const can = useCan();
    const tz = useTz();
    const editable = can('gates.manage') && event.status !== 'archived';
    const base = `/events/${event.id}`;
    const zoneOptions = zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }));
    const zoneById = (id: string | null) => zones.find((z) => z.id === id);
    // Zones that have seats left and no seat group in this event yet.
    const zonesWithoutGroup = zones.filter((z) => z.capacity - z.used > 0 && !seatGroups.some((g) => g.venue_zone_id === z.id));
    const zoneLabel = (id: string | null) => {
        const z = zoneById(id);
        return z ? `${z.code} – ${z.name}` : null;
    };

    const onlyZone = zones.length === 1 ? zones[0].id : '';
    // Gates are configured on the venue; here a gate can only be switched on/off for this event.
    const toggleGate = (g: Gate) =>
        router.put(`${base}/gates/${g.id}/status`, { status: g.status === 'active' ? 'inactive' : 'active' }, { preserveScroll: true });
    const [planId, setPlanId] = useState(currentPlan?.id ?? '');
    const applyPlan = () => {
        const p = plans.find((x) => x.id === planId);
        if (
            p &&
            confirm(`Copy seating plan "${p.name}" into this event?\n\nThis replaces the event's current seat groups, gate mapping and ticket types.`)
        ) {
            router.post(`${base}/seating-plan`, { seating_plan_id: p.id }, { preserveScroll: true });
        }
    };

    const [editingGroup, setEditingGroup] = useState<SeatGroup | null>(null);
    const [showGroupForm, setShowGroupForm] = useState(false);
    const groupForm = useForm<{
        code: string;
        name: string;
        color: string;
        capacity: number;
        allow_walkin: boolean;
        status: string;
        venue_zone_id: string;
    }>({
        code: '',
        name: '',
        color: '#2563eb',
        capacity: 0,
        allow_walkin: false,
        status: 'active',
        venue_zone_id: '',
    });
    const startGroupEdit = (g: SeatGroup | null) => {
        setEditingGroup(g);
        setShowGroupForm(true);
        revealForm('seat-group-form', 'sg_code');
        groupForm.clearErrors();
        groupForm.setData(
            g
                ? {
                      code: g.code,
                      name: g.name,
                      color: g.color ?? '#2563eb',
                      capacity: g.capacity,
                      allow_walkin: g.allow_walkin,
                      status: g.status,
                      venue_zone_id: g.venue_zone_id ?? '',
                  }
                : { code: '', name: '', color: '#2563eb', capacity: 0, allow_walkin: false, status: 'active', venue_zone_id: onlyZone },
        );
    };
    const closeGroupForm = () => {
        setShowGroupForm(false);
        setEditingGroup(null);
        groupForm.clearErrors();
    };
    const saveGroup = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: closeGroupForm };
        if (editingGroup) groupForm.put(`${base}/seat-groups/${editingGroup.id}`, opts);
        else groupForm.post(`${base}/seat-groups`, opts);
    };

    const accessForm = useForm<{
        seat_group_id: string;
        gate_id: string;
        is_primary: boolean;
        temporary: boolean;
        effective_from: string;
        effective_until: string;
        reason: string;
    }>({
        seat_group_id: '',
        gate_id: '',
        is_primary: false,
        temporary: false,
        effective_from: '',
        effective_until: '',
        reason: '',
    });
    const saveAccess = (e: React.FormEvent) => {
        e.preventDefault();
        accessForm.transform((d) => ({
            seat_group_id: d.seat_group_id,
            gate_id: d.gate_id,
            is_primary: d.is_primary,
            effective_from: d.temporary ? fromLocalInput(d.effective_from) : null,
            effective_until: d.temporary ? fromLocalInput(d.effective_until) : null,
            reason: d.reason || null,
        }));
        accessForm.post(`${base}/access`, { preserveScroll: true, onSuccess: () => accessForm.reset() });
    };
    const endAccess = (a: Access) => {
        const reason = window.prompt(`End access of ${a.gate.gate_code}? Reason (optional):`);
        if (reason === null) return;
        router.delete(`${base}/access/${a.id}`, { data: { reason }, preserveScroll: true });
    };

    const typeForm = useForm<{
        code: string;
        name: string;
        default_seat_group_id: string;
        is_walkin: boolean;
        reentry_allowed: '' | '1' | '0';
        max_per_registration: number;
    }>({
        code: '',
        name: '',
        default_seat_group_id: '',
        is_walkin: false,
        reentry_allowed: '',
        max_per_registration: 10,
    });
    const [editingType, setEditingType] = useState<TicketType | null>(null);
    const saveType = (e: React.FormEvent) => {
        e.preventDefault();
        typeForm.transform((d) => ({ ...d, reentry_allowed: d.reentry_allowed === '' ? null : d.reentry_allowed === '1' }));
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                setEditingType(null);
                typeForm.reset();
            },
        };
        if (editingType) typeForm.put(`${base}/ticket-types/${editingType.id}`, opts);
        else typeForm.post(`${base}/ticket-types`, opts);
    };

    const mismatch = configuredCapacity !== event.approved_capacity;

    return (
        <EventLayout
            event={event}
            title="Seating & gates"
            actions={<span className="text-muted-foreground text-sm">Scanner config version {event.config_version}</span>}
        >
            {/* Pre-created seating plan */}
            {editable && (
                <Section
                    title="Seating plan"
                    description={
                        <>
                            Copy a pre-made plan (seat groups, gate mapping, ticket types) from{' '}
                            <a href="/config/seating-plans" className="underline">
                                Configuration → Seating plans
                            </a>
                            . The event keeps its own copy, which you can adjust below.
                            {currentPlan && (
                                <>
                                    {' '}
                                    Currently based on <strong>{currentPlan.name}</strong>.
                                </>
                            )}
                        </>
                    }
                >
                    {hasTickets ? (
                        <p className="text-muted-foreground text-sm">
                            Tickets have been issued, so the seating plan can no longer be replaced. Adjust the seat groups below instead.
                        </p>
                    ) : plans.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            No seating plans for {venue.name} yet.{' '}
                            <a href="/config/seating-plans" className="underline">
                                Create one
                            </a>{' '}
                            or set up seat groups below.
                        </p>
                    ) : (
                        <div className="flex flex-wrap items-center gap-2">
                            <NativeSelect
                                id="sp_pick"
                                className="w-72"
                                value={planId}
                                onChange={setPlanId}
                                options={plans.map((p) => ({ value: p.id, label: p.name }))}
                                placeholder="Choose a seating plan…"
                            />
                            <Button variant="outline" disabled={!planId} onClick={applyPlan}>
                                Copy into this event
                            </Button>
                        </div>
                    )}
                </Section>
            )}

            {/* Zones (seats are set on the Venues page) */}
            <Section
                title={`Zones of ${venue.name}`}
                description={
                    <>
                        Each seat group sits in one zone, and a zone's seat groups cannot exceed its seats. Gates only admit seat groups of their own
                        zone. Change zone seats on the{' '}
                        <a href="/config/venues" className="underline">
                            Venues page
                        </a>
                        .
                    </>
                }
            >
                {zones.length === 0 ? (
                    <p className="text-sm text-amber-700">
                        This venue has no zones yet.{' '}
                        <a href="/config/venues" className="underline">
                            Add zones with their seats
                        </a>{' '}
                        before creating seat groups and gates.
                    </p>
                ) : (
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        {zones.map((z) => (
                            <div key={z.id} className="rounded-lg border p-3 text-sm">
                                <div className="font-medium">
                                    <span className="font-mono">{z.code}</span> {z.name}
                                </div>
                                <div className={`tabular-nums ${z.used > z.capacity ? 'font-semibold text-red-600' : 'text-muted-foreground'}`}>
                                    {n(z.used)} of {n(z.capacity)} seats in seat groups
                                </div>
                                <Meter goal value={z.used} max={Math.max(1, z.capacity)} className="mt-1" />
                            </div>
                        ))}
                    </div>
                )}
            </Section>

            {/* Seat groups */}
            <Section
                title="Seat groups & capacity"
                description={
                    <>
                        Capacity-controlled sections (not individually assigned seats). Configured total {n(configuredCapacity)} of approved{' '}
                        {n(event.approved_capacity)}.
                        {mismatch && !event.capacity_override && <span className="ml-1 font-medium text-amber-700">Totals do not reconcile.</span>}
                    </>
                }
                actions={
                    editable && (
                        <>
                            {zonesWithoutGroup.length > 0 && (
                                <Button
                                    size="sm"
                                    onClick={() =>
                                        confirm(
                                            `Create a seat group for each zone without one?\n\n${zonesWithoutGroup.map((z) => `• ${z.code} – ${z.name}: ${n(z.capacity - z.used)} seats`).join('\n')}`,
                                        ) && router.post(`${base}/seat-groups/from-zones`, {}, { preserveScroll: true })
                                    }
                                >
                                    Create seat groups from zones ({zonesWithoutGroup.length})
                                </Button>
                            )}
                            <Button size="sm" variant="outline" onClick={() => startGroupEdit(null)}>
                                New seat group
                            </Button>
                        </>
                    )
                }
            >
                <Table
                    head={['Seat group', 'Zone', 'Capacity', 'Allocated', 'Issued', 'Checked in', 'Remaining', 'Cancelled/void', 'Gates', '']}
                    empty={seatGroups.length === 0}
                >
                    {seatGroups.map((g) => (
                        <tr key={g.id}>
                            <td>
                                <div className="flex items-center gap-2 font-medium">
                                    <span className="inline-block size-3 rounded-full" style={{ background: g.color ?? '#94a3b8' }} />
                                    {g.name}
                                </div>
                                <div className="text-muted-foreground text-xs">
                                    {g.code} {g.allow_walkin && '· walk-ins allowed'} {g.status !== 'active' && <StatusBadge status={g.status} />}
                                </div>
                            </td>
                            <td className="whitespace-nowrap">{zoneLabel(g.venue_zone_id) ?? <span className="text-red-600">no zone!</span>}</td>
                            <td className="tabular-nums">{n(g.capacity)}</td>
                            <td className="w-40 tabular-nums">
                                {n(g.allocated_count)}
                                <Meter goal value={g.allocated_count} max={g.capacity} className="mt-1" />
                            </td>
                            <td className="tabular-nums">{n(g.issued)}</td>
                            <td className="tabular-nums">{n(g.checked_in)}</td>
                            <td className="tabular-nums">{n(g.remaining)}</td>
                            <td className="tabular-nums">{n(g.voided)}</td>
                            <td>
                                <div className="flex flex-wrap gap-1">
                                    {g.access
                                        .filter((a) => a.active)
                                        .map((a) => (
                                            <span
                                                key={a.id}
                                                title={
                                                    a.temporary ? `Temporary until ${fmtDate(a.effective_until, tz)}: ${a.reason ?? ''}` : undefined
                                                }
                                                className={`rounded border px-1.5 py-0.5 text-xs ${a.is_primary ? 'border-primary font-semibold' : ''} ${a.temporary ? 'border-dashed border-amber-500' : ''}`}
                                            >
                                                {a.gate.gate_code}
                                                {a.is_primary && ' ★'}
                                                {a.temporary && ' ⏱'}
                                                {editable && (
                                                    <button
                                                        className="text-muted-foreground ml-1 hover:text-red-600"
                                                        onClick={() => endAccess(a)}
                                                        aria-label={`End access ${a.gate.gate_code}`}
                                                    >
                                                        ×
                                                    </button>
                                                )}
                                            </span>
                                        ))}
                                    {g.access.filter((a) => a.active).length === 0 && <span className="text-xs text-red-600">no gate!</span>}
                                </div>
                            </td>
                            <td className="text-right">
                                {editable && (
                                    <Button size="sm" variant="ghost" onClick={() => startGroupEdit(g)}>
                                        Edit
                                    </Button>
                                )}
                            </td>
                        </tr>
                    ))}
                </Table>
                {editable && showGroupForm && (
                    <form id="seat-group-form" onSubmit={saveGroup} className="ems-form bg-muted/40 mt-4 grid gap-3 rounded-lg p-3 md:grid-cols-4">
                        <Field
                            label="Code"
                            id="sg_code"
                            required
                            value={groupForm.data.code}
                            error={groupForm.errors.code}
                            onChange={(v) => groupForm.setData('code', v)}
                        />
                        <Field
                            label="Name"
                            id="sg_name"
                            required
                            value={groupForm.data.name}
                            error={groupForm.errors.name}
                            onChange={(v) => groupForm.setData('name', v)}
                        />
                        <Field
                            label="Capacity"
                            id="sg_cap"
                            type="number"
                            required
                            value={groupForm.data.capacity}
                            error={groupForm.errors.capacity}
                            onChange={(v) => groupForm.setData('capacity', Number(v))}
                            hint={(() => {
                                const z = zoneById(groupForm.data.venue_zone_id);
                                if (!z) return 'Choose a zone first.';
                                const own = editingGroup?.venue_zone_id === z.id && editingGroup.status === 'active' ? editingGroup.capacity : 0;
                                return `Up to ${n(z.capacity - z.used + own)} seats left in zone ${z.code}.`;
                            })()}
                        />
                        <Field
                            label="Color"
                            id="sg_color"
                            type="color"
                            error={groupForm.errors.color}
                            value={groupForm.data.color}
                            onChange={(v) => groupForm.setData('color', v)}
                        />
                        <Field label="Zone" id="sg_zone" required error={groupForm.errors.venue_zone_id}>
                            <NativeSelect
                                id="sg_zone"
                                value={groupForm.data.venue_zone_id}
                                onChange={(v) => groupForm.setData('venue_zone_id', v)}
                                options={zoneOptions}
                                placeholder="Choose zone…"
                            />
                        </Field>
                        <Field label="Status" id="sg_status" error={groupForm.errors.status}>
                            <NativeSelect
                                id="sg_status"
                                value={groupForm.data.status}
                                onChange={(v) => groupForm.setData('status', v)}
                                options={[
                                    { value: 'active', label: 'Active' },
                                    { value: 'inactive', label: 'Inactive' },
                                ]}
                            />
                        </Field>
                        <div className="ems-action flex items-start">
                            <CheckboxField
                                id="sg_walkin"
                                label="Allow walk-in tickets"
                                checked={groupForm.data.allow_walkin}
                                onChange={(v) => groupForm.setData('allow_walkin', v)}
                            />
                        </div>
                        <div className="ems-action flex items-start gap-2">
                            <Button disabled={groupForm.processing}>{editingGroup ? 'Save seat group' : 'Create seat group'}</Button>
                            <Button type="button" variant="ghost" onClick={closeGroupForm}>
                                Cancel
                            </Button>
                        </div>
                    </form>
                )}
            </Section>

            {/* Gates (configured on the venue) */}
            <Section
                title="Gates"
                description={
                    <>
                        The gates of {venue.name}. Add, rename or move gates between zones in{' '}
                        <a href="/config/venues" className="underline">
                            Configuration → Venues, zones &amp; gates
                        </a>
                        ; here you can switch a gate off for this event only.
                    </>
                }
            >
                <Table head={['Gate', 'Zone', 'Seat groups', 'Type', 'Location', 'This event', 'Devices / staff']} empty={gates.length === 0}>
                    {gates.map((g) => (
                        <tr key={g.id}>
                            <td>
                                <span className="font-mono font-semibold">{g.gate_code}</span> {g.name}
                            </td>
                            <td className="whitespace-nowrap">{zoneLabel(g.venue_zone_id) ?? <span className="text-red-600">no zone!</span>}</td>
                            <td>
                                {g.used_by.length === 0 ? (
                                    <span
                                        className="rounded border border-dashed border-amber-500 px-1.5 py-0.5 text-xs text-amber-600"
                                        title="Not used by any seat group. Add it in Gate access mapping."
                                    >
                                        unassigned
                                    </span>
                                ) : (
                                    <span className="text-xs">{g.used_by.map((u) => u.name).join(', ')}</span>
                                )}
                            </td>
                            <td>{gateTypeLabel[g.gate_type] ?? g.gate_type}</td>
                            <td className="text-muted-foreground">{g.location_description}</td>
                            <td className="whitespace-nowrap">
                                <StatusBadge
                                    status={g.status === 'active' ? 'on' : 'off'}
                                    className={g.status === 'active' ? 'bg-emerald-100 text-emerald-800' : ''}
                                />
                                {editable && (
                                    <Button size="sm" variant="ghost" onClick={() => toggleGate(g)}>
                                        {g.status === 'active' ? 'Switch off' : 'Switch on'}
                                    </Button>
                                )}
                            </td>
                            <td className="text-xs">
                                {g.assignments.length === 0
                                    ? '—'
                                    : g.assignments.map((a) => (
                                          <div key={a.id}>
                                              {a.device?.name} {a.staff && `· ${a.staff.name}`}
                                          </div>
                                      ))}
                            </td>
                        </tr>
                    ))}
                </Table>
                {gates.length === 0 && (
                    <p className="mt-2 text-sm">
                        This venue has no gates yet.{' '}
                        <a href="/config/venues" className="underline">
                            Add gates to {venue.name}
                        </a>
                        .
                    </p>
                )}
            </Section>

            {/* Gate access mapping */}
            {editable && (
                <Section
                    title="Gate access mapping"
                    description="Which gates admit each seat group. ★ = primary gate printed on tickets. Temporary reassignments need a time window and reason, and are audited."
                >
                    {seatGroups.length === 0 || gates.length === 0 ? (
                        <div className="rounded-lg border border-dashed p-4 text-sm">
                            <p className="font-medium">Before mapping, this event needs:</p>
                            <ul className="mt-1 list-disc pl-5">
                                <li className={seatGroups.length ? 'text-muted-foreground line-through' : ''}>
                                    at least one seat group ({seatGroups.length} now)
                                </li>
                                <li className={gates.length ? 'text-muted-foreground line-through' : ''}>at least one gate ({gates.length} now)</li>
                            </ul>
                            <div className="mt-3 flex flex-wrap gap-2">
                                {seatGroups.length === 0 && zonesWithoutGroup.length > 0 && (
                                    <Button size="sm" onClick={() => router.post(`${base}/seat-groups/from-zones`, {}, { preserveScroll: true })}>
                                        Create seat groups from zones
                                    </Button>
                                )}
                                {seatGroups.length === 0 && (
                                    <Button size="sm" variant="outline" onClick={() => startGroupEdit(null)}>
                                        New seat group
                                    </Button>
                                )}
                                {gates.length === 0 && (
                                    <Button asChild size="sm" variant="outline">
                                        <a href="/config/venues">Add gates to the venue</a>
                                    </Button>
                                )}
                            </div>
                        </div>
                    ) : (
                        <form onSubmit={saveAccess} className="ems-form grid gap-3 md:grid-cols-4">
                            <Field label="Seat group" id="ac_sg" error={accessForm.errors.seat_group_id}>
                                <NativeSelect
                                    id="ac_sg"
                                    value={accessForm.data.seat_group_id}
                                    onChange={(v) => accessForm.setData((d) => ({ ...d, seat_group_id: v, gate_id: '' }))}
                                    options={seatGroups.map((g) => ({
                                        value: g.id,
                                        label: `${g.name}${zoneById(g.venue_zone_id) ? ` (${zoneById(g.venue_zone_id)!.code})` : ''}`,
                                    }))}
                                    placeholder="Choose…"
                                />
                            </Field>
                            <Field label="Gate" id="ac_gate" error={accessForm.errors.gate_id}>
                                <GatePicker
                                    gates={gates}
                                    seatGroup={seatGroups.find((x) => x.id === accessForm.data.seat_group_id) ?? null}
                                    zoneLabel={zoneLabel}
                                    value={accessForm.data.gate_id}
                                    onChange={(v) => accessForm.setData('gate_id', v)}
                                />
                            </Field>
                            <div className="ems-action flex flex-col gap-2">
                                <CheckboxField
                                    id="ac_primary"
                                    label="Primary gate"
                                    checked={accessForm.data.is_primary}
                                    onChange={(v) => accessForm.setData('is_primary', v)}
                                />
                                <CheckboxField
                                    id="ac_temp"
                                    label="Temporary (emergency / operational)"
                                    checked={accessForm.data.temporary}
                                    onChange={(v) => accessForm.setData('temporary', v)}
                                />
                            </div>
                            <div className="ems-action flex items-start">
                                <Button disabled={accessForm.processing}>Add gate access</Button>
                            </div>
                            {accessForm.data.temporary && (
                                <>
                                    <Field
                                        label="From"
                                        id="ac_from"
                                        type="datetime-local"
                                        error={accessForm.errors.effective_from}
                                        value={accessForm.data.effective_from}
                                        onChange={(v) => accessForm.setData('effective_from', v)}
                                    />
                                    <Field
                                        label="Until"
                                        id="ac_until"
                                        type="datetime-local"
                                        required
                                        value={accessForm.data.effective_until}
                                        error={accessForm.errors.effective_until}
                                        onChange={(v) => accessForm.setData('effective_until', v)}
                                    />
                                    <Field
                                        label="Reason"
                                        id="ac_reason"
                                        className="md:col-span-2"
                                        required
                                        value={accessForm.data.reason}
                                        error={accessForm.errors.reason}
                                        onChange={(v) => accessForm.setData('reason', v)}
                                    />
                                </>
                            )}
                        </form>
                    )}
                </Section>
            )}

            {/* Ticket types */}
            <Section title="Ticket types" description="Each type issues tickets into a default seat group. The walk-in type is used by the kiosk.">
                <Table
                    head={['Code', 'Name', 'Default seat group', 'Walk-in', 'Re-entry', 'Max per registration', '']}
                    empty={ticketTypes.length === 0}
                >
                    {ticketTypes.map((t) => (
                        <tr key={t.id}>
                            <td className="font-mono">{t.code}</td>
                            <td>{t.name}</td>
                            <td>{t.default_seat_group?.name}</td>
                            <td>{t.is_walkin ? 'yes' : ''}</td>
                            <td>{t.reentry_allowed === null ? 'event default' : t.reentry_allowed ? 'allowed' : 'not allowed'}</td>
                            <td>{t.max_per_registration}</td>
                            <td className="text-right">
                                {editable && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => {
                                            setEditingType(t);
                                            typeForm.setData({
                                                code: t.code,
                                                name: t.name,
                                                default_seat_group_id: t.default_seat_group_id ?? '',
                                                is_walkin: t.is_walkin,
                                                reentry_allowed: t.reentry_allowed === null ? '' : t.reentry_allowed ? '1' : '0',
                                                max_per_registration: t.max_per_registration,
                                            });
                                        }}
                                    >
                                        Edit
                                    </Button>
                                )}
                            </td>
                        </tr>
                    ))}
                </Table>
                {editable && (
                    <form onSubmit={saveType} className="ems-form mt-4 grid gap-3 md:grid-cols-6">
                        <Field
                            label="Code"
                            id="tt_code"
                            required
                            value={typeForm.data.code}
                            error={typeForm.errors.code}
                            onChange={(v) => typeForm.setData('code', v)}
                        />
                        <Field
                            label="Name"
                            id="tt_name"
                            required
                            value={typeForm.data.name}
                            error={typeForm.errors.name}
                            onChange={(v) => typeForm.setData('name', v)}
                        />
                        <Field
                            label="Default seat group"
                            id="tt_sg"
                            error={typeForm.errors.default_seat_group_id}
                            hint={seatGroups.length === 0 ? 'Create a seat group first (above).' : undefined}
                        >
                            <NativeSelect
                                id="tt_sg"
                                value={typeForm.data.default_seat_group_id}
                                onChange={(v) => typeForm.setData('default_seat_group_id', v)}
                                options={seatGroups.map((g) => ({ value: g.id, label: g.name }))}
                                placeholder="Choose…"
                            />
                        </Field>
                        <Field label="Re-entry" id="tt_re">
                            <NativeSelect
                                id="tt_re"
                                value={typeForm.data.reentry_allowed}
                                onChange={(v) => typeForm.setData('reentry_allowed', v as '' | '1' | '0')}
                                options={[
                                    { value: '', label: 'Event default' },
                                    { value: '1', label: 'Allowed' },
                                    { value: '0', label: 'Not allowed' },
                                ]}
                            />
                        </Field>
                        <Field
                            label="Max / registration"
                            id="tt_max"
                            type="number"
                            error={typeForm.errors.max_per_registration}
                            value={typeForm.data.max_per_registration}
                            onChange={(v) => typeForm.setData('max_per_registration', Number(v))}
                        />
                        <div className="ems-action flex flex-col gap-2">
                            <CheckboxField
                                id="tt_walkin"
                                label="Walk-in type"
                                checked={typeForm.data.is_walkin}
                                onChange={(v) => typeForm.setData('is_walkin', v)}
                            />
                            <Button disabled={typeForm.processing}>{editingType ? 'Save type' : 'Add type'}</Button>
                            {editingType && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setEditingType(null);
                                        typeForm.reset();
                                        typeForm.clearErrors();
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

/**
 * Gate choices for a seat group, grouped:
 *  - gates of the seat group's zone
 *  - free gates of other zones (picking one moves the gate into this zone)
 *  - gates used by another zone's seat groups (shown, but not selectable)
 */
function GatePicker({
    gates,
    seatGroup,
    zoneLabel,
    value,
    onChange,
}: {
    gates: Gate[];
    seatGroup: SeatGroup | null;
    zoneLabel: (id: string | null) => string | null;
    value: string;
    onChange: (v: string) => void;
}) {
    const cls =
        'border-input bg-background ring-offset-background focus-visible:ring-ring flex h-9 w-full rounded-md border px-3 py-1 text-sm shadow-xs focus-visible:ring-2 focus-visible:outline-none';
    if (!seatGroup) {
        return (
            <select id="ac_gate" className={cls} disabled value="">
                <option value="">← choose the seat group first</option>
            </select>
        );
    }
    const label = (g: Gate) => `${g.gate_code} – ${g.name}`;
    const sameZone = gates.filter((g) => g.venue_zone_id === seatGroup.venue_zone_id);
    const otherZones = gates.filter((g) => g.venue_zone_id !== seatGroup.venue_zone_id);

    return (
        <select id="ac_gate" className={cls} value={value} onChange={(e) => onChange(e.target.value)}>
            <option value="">{sameZone.length === 0 ? 'No gate in this zone — add one in Configuration → Venues' : 'Choose…'}</option>
            {sameZone.length > 0 && (
                <optgroup label={`Zone ${zoneLabel(seatGroup.venue_zone_id) ?? ''}`}>
                    {sameZone.map((g) => (
                        <option key={g.id} value={g.id}>
                            {label(g)}
                            {g.used_by.length === 0 ? ' (free)' : ` — ${g.used_by.map((u) => u.name).join(', ')}`}
                        </option>
                    ))}
                </optgroup>
            )}
            {otherZones.length > 0 && (
                <optgroup label="Other zones (change a gate's zone in Configuration → Venues)">
                    {otherZones.map((g) => (
                        <option key={g.id} value={g.id} disabled>
                            {label(g)} — zone {zoneLabel(g.venue_zone_id) ?? '?'}
                            {g.used_by.length > 0 ? ` · ${g.used_by.map((u) => u.name).join(', ')}` : ' · free'}
                        </option>
                    ))}
                </optgroup>
            )}
        </select>
    );
}

/** Opened forms can be far down a long page: scroll to them and focus the first field. */
function revealForm(formId: string, focusId: string) {
    window.setTimeout(() => {
        document.getElementById(formId)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        (document.getElementById(focusId) as HTMLInputElement | null)?.focus({ preventScroll: true });
    }, 50);
}
