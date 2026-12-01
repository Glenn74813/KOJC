import ConfigLayout from '@/components/ems/config-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { Meter, Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Zone {
    id: string;
    code: string;
    name: string;
    capacity: number;
    used: number;
}
interface Gate {
    id: string;
    gate_code: string;
    name: string;
    status: string;
    venue_zone_id: string;
    zone: string | null;
}
interface Group {
    id: string;
    code: string;
    name: string;
    color: string | null;
    capacity: number;
    allow_walkin: boolean;
    venue_zone_id: string;
    zone: string | null;
    gates: { id: string; gate_id: string; code: string; is_primary: boolean }[];
}
interface TType {
    id: string;
    code: string;
    name: string;
    is_walkin: boolean;
    reentry_allowed: boolean | null;
    max_per_registration: number;
    default_group_id: string | null;
    default_group: string | null;
}
interface Props {
    plan: { id: string; name: string; description: string | null; venue: { id: string; name: string; approved_capacity: number } };
    zones: Zone[];
    gates: Gate[];
    groups: Group[];
    ticketTypes: TType[];
    events: { id: string; name: string; status: string }[];
}

type GroupForm = { code: string; name: string; color: string; capacity: number; allow_walkin: boolean; venue_zone_id: string };
type TypeForm = {
    code: string;
    name: string;
    default_group_id: string;
    is_walkin: boolean;
    reentry_allowed: '' | '1' | '0';
    max_per_registration: number;
};

export default function SeatingPlanShow({ plan, zones, gates, groups, ticketTypes, events }: Props) {
    const base = `/config/seating-plans/${plan.id}`;
    const details = useForm({ name: plan.name, description: plan.description ?? '' });

    const blankGroup: GroupForm = {
        code: '',
        name: '',
        color: '#0800b5',
        capacity: 0,
        allow_walkin: false,
        venue_zone_id: zones.length === 1 ? zones[0].id : '',
    };
    const groupForm = useForm<GroupForm>(blankGroup);
    const [editingGroup, setEditingGroup] = useState<Group | null>(null);
    const startGroup = (g: Group | null) => {
        setEditingGroup(g);
        groupForm.clearErrors();
        groupForm.setData(
            g
                ? {
                      code: g.code,
                      name: g.name,
                      color: g.color ?? '#0800b5',
                      capacity: g.capacity,
                      allow_walkin: g.allow_walkin,
                      venue_zone_id: g.venue_zone_id,
                  }
                : blankGroup,
        );
        window.setTimeout(() => document.getElementById('pg_code')?.focus(), 50);
    };
    const saveGroup = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => startGroup(null) };
        if (editingGroup) groupForm.put(`${base}/groups/${editingGroup.id}`, opts);
        else groupForm.post(`${base}/groups`, opts);
    };

    const blankType: TypeForm = {
        code: '',
        name: '',
        default_group_id: groups[0]?.id ?? '',
        is_walkin: false,
        reentry_allowed: '',
        max_per_registration: 10,
    };
    const typeForm = useForm<TypeForm>(blankType);
    const [editingType, setEditingType] = useState<TType | null>(null);
    const startType = (t: TType | null) => {
        setEditingType(t);
        typeForm.clearErrors();
        typeForm.setData(
            t
                ? {
                      code: t.code,
                      name: t.name,
                      default_group_id: t.default_group_id ?? '',
                      is_walkin: t.is_walkin,
                      reentry_allowed: t.reentry_allowed === null ? '' : t.reentry_allowed ? '1' : '0',
                      max_per_registration: t.max_per_registration,
                  }
                : blankType,
        );
    };
    const saveType = (e: React.FormEvent) => {
        e.preventDefault();
        typeForm.transform((d) => ({ ...d, reentry_allowed: d.reentry_allowed === '' ? null : d.reentry_allowed === '1' }));
        const opts = { preserveScroll: true, onSuccess: () => startType(null) };
        if (editingType) typeForm.put(`${base}/ticket-types/${editingType.id}`, opts);
        else typeForm.post(`${base}/ticket-types`, opts);
    };

    const zoneById = (id: string) => zones.find((z) => z.id === id);
    const zonesWithoutGroup = zones.filter((z) => z.capacity - z.used > 0 && !groups.some((g) => g.venue_zone_id === z.id));

    return (
        <ConfigLayout
            title={plan.name}
            description={
                <>
                    Seating plan for <strong>{plan.venue.name}</strong>. Events copy this plan when it is chosen; editing it later does not change
                    events that already used it.{' '}
                    <Link href="/config/seating-plans" className="underline">
                        All plans
                    </Link>
                </>
            }
            actions={
                <Button
                    variant="destructive"
                    size="sm"
                    onClick={() => confirm(`Delete seating plan "${plan.name}"? Events keep their own copies.`) && router.delete(base)}
                >
                    Delete plan
                </Button>
            }
        >
            <Section title="Plan details">
                <form
                    className="ems-form grid gap-3 md:grid-cols-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        details.put(base, { preserveScroll: true, onSuccess: () => details.setDefaults() });
                    }}
                >
                    <Field
                        label="Name"
                        id="p_name"
                        required
                        value={details.data.name}
                        error={details.errors.name}
                        onChange={(v) => details.setData('name', v)}
                    />
                    <Field
                        label="Description"
                        id="p_desc"
                        value={details.data.description}
                        error={details.errors.description}
                        onChange={(v) => details.setData('description', v)}
                    />
                    <div className="ems-action">
                        <Button disabled={details.processing || !details.isDirty}>Save details</Button>
                    </div>
                </form>
                {events.length > 0 && (
                    <p className="text-muted-foreground mt-3 text-sm">
                        Copied into:{' '}
                        {events.map((e, i) => (
                            <span key={e.id}>
                                {i > 0 && ', '}
                                <Link href={`/events/${e.id}/setup`} className="underline">
                                    {e.name}
                                </Link>
                            </span>
                        ))}
                    </p>
                )}
            </Section>

            <Section
                title="Zones of the venue"
                description="Seat groups in a zone can't exceed its seats. Zone seats and gates are set in Venues, zones & gates."
            >
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {zones.map((z) => (
                        <div key={z.id} className="rounded-lg border p-3 text-sm">
                            <div className="font-medium">
                                <span className="font-mono">{z.code}</span> {z.name}
                            </div>
                            <div className="text-muted-foreground tabular-nums">
                                {n(z.used)} of {n(z.capacity)} seats in this plan
                            </div>
                            <Meter goal value={z.used} max={Math.max(1, z.capacity)} className="mt-1" />
                        </div>
                    ))}
                </div>
            </Section>

            <Section
                title="Seat groups & gates"
                description="Each seat group sits in one zone and enters through gates of that zone. ★ = primary gate printed on tickets."
                actions={
                    <>
                        {zonesWithoutGroup.length > 0 && (
                            <Button size="sm" onClick={() => router.post(`${base}/groups/from-zones`, {}, { preserveScroll: true })}>
                                Create from zones ({zonesWithoutGroup.length})
                            </Button>
                        )}
                        <Button size="sm" variant="outline" onClick={() => startGroup(null)}>
                            New seat group
                        </Button>
                    </>
                }
            >
                <Table head={['Seat group', 'Zone', 'Seats', 'Walk-ins', 'Gates', '']} empty={groups.length === 0}>
                    {groups.map((g) => (
                        <tr key={g.id} className={editingGroup?.id === g.id ? 'bg-accent' : undefined}>
                            <td>
                                <span className="mr-2 inline-block size-3 rounded-full align-middle" style={{ background: g.color ?? '#94a3b8' }} />
                                <span className="font-medium">{g.name}</span>{' '}
                                <span className="text-muted-foreground font-mono text-xs">{g.code}</span>
                            </td>
                            <td>{g.zone}</td>
                            <td className="tabular-nums">{n(g.capacity)}</td>
                            <td>{g.allow_walkin ? 'yes' : ''}</td>
                            <td>
                                <GroupGates planBase={base} group={g} gates={gates.filter((x) => x.venue_zone_id === g.venue_zone_id)} />
                            </td>
                            <td className="text-right whitespace-nowrap">
                                <Button size="sm" variant="ghost" onClick={() => startGroup(g)}>
                                    Edit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-red-600"
                                    onClick={() =>
                                        confirm(`Remove seat group ${g.name} from this plan?`) &&
                                        router.delete(`${base}/groups/${g.id}`, { preserveScroll: true })
                                    }
                                >
                                    Remove
                                </Button>
                            </td>
                        </tr>
                    ))}
                </Table>
                <form onSubmit={saveGroup} className="ems-form bg-muted/40 mt-4 grid gap-3 rounded-lg p-3 md:grid-cols-4">
                    <Field
                        label="Code"
                        id="pg_code"
                        required
                        value={groupForm.data.code}
                        error={groupForm.errors.code}
                        onChange={(v) => groupForm.setData('code', v)}
                    />
                    <Field
                        label="Name"
                        id="pg_name"
                        required
                        value={groupForm.data.name}
                        error={groupForm.errors.name}
                        onChange={(v) => groupForm.setData('name', v)}
                    />
                    <Field
                        label="Zone"
                        id="pg_zone"
                        required
                        error={groupForm.errors.venue_zone_id}
                        hint={editingGroup ? 'Changing the zone removes its gates.' : undefined}
                    >
                        <NativeSelect
                            id="pg_zone"
                            value={groupForm.data.venue_zone_id}
                            onChange={(v) => groupForm.setData('venue_zone_id', v)}
                            options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                            placeholder="Choose zone…"
                        />
                    </Field>
                    <Field
                        label="Seats"
                        id="pg_cap"
                        type="number"
                        required
                        value={groupForm.data.capacity}
                        error={groupForm.errors.capacity}
                        onChange={(v) => groupForm.setData('capacity', Number(v))}
                        hint={(() => {
                            const z = zoneById(groupForm.data.venue_zone_id);
                            if (!z) return 'Choose a zone first.';
                            const own = editingGroup?.venue_zone_id === z.id ? editingGroup.capacity : 0;
                            return `Up to ${n(z.capacity - z.used + own)} left in zone ${z.code}.`;
                        })()}
                    />
                    <Field
                        label="Color"
                        id="pg_color"
                        type="color"
                        value={groupForm.data.color}
                        error={groupForm.errors.color}
                        onChange={(v) => groupForm.setData('color', v)}
                    />
                    <div className="ems-action">
                        <CheckboxField
                            id="pg_walkin"
                            label="Allow walk-in tickets"
                            checked={groupForm.data.allow_walkin}
                            onChange={(v) => groupForm.setData('allow_walkin', v)}
                        />
                    </div>
                    <div className="ems-action flex gap-2 md:col-span-2">
                        <Button disabled={groupForm.processing}>{editingGroup ? `Save ${editingGroup.name}` : 'Add seat group'}</Button>
                        {editingGroup && (
                            <Button type="button" variant="ghost" onClick={() => startGroup(null)}>
                                Cancel
                            </Button>
                        )}
                    </div>
                </form>
            </Section>

            <Section
                title="Ticket types"
                description="What a ticket is sold or issued as, and which seat group it goes into. A walk-in type is needed for the kiosk."
            >
                <Table head={['Code', 'Name', 'Seat group', 'Walk-in', 'Re-entry', 'Max / registration', '']} empty={ticketTypes.length === 0}>
                    {ticketTypes.map((t) => (
                        <tr key={t.id} className={editingType?.id === t.id ? 'bg-accent' : undefined}>
                            <td className="font-mono">{t.code}</td>
                            <td>{t.name}</td>
                            <td>{t.default_group}</td>
                            <td>{t.is_walkin ? 'yes' : ''}</td>
                            <td>{t.reentry_allowed === null ? 'event default' : t.reentry_allowed ? 'allowed' : 'not allowed'}</td>
                            <td>{t.max_per_registration}</td>
                            <td className="text-right whitespace-nowrap">
                                <Button size="sm" variant="ghost" onClick={() => startType(t)}>
                                    Edit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-red-600"
                                    onClick={() =>
                                        confirm(`Remove ticket type ${t.name}?`) &&
                                        router.delete(`${base}/ticket-types/${t.id}`, { preserveScroll: true })
                                    }
                                >
                                    Remove
                                </Button>
                            </td>
                        </tr>
                    ))}
                </Table>
                {groups.length === 0 ? (
                    <p className="text-muted-foreground mt-3 text-sm">Add a seat group first — every ticket type issues into a seat group.</p>
                ) : (
                    <form onSubmit={saveType} className="ems-form mt-4 grid gap-3 md:grid-cols-6">
                        <Field
                            label="Code"
                            id="pt_code"
                            required
                            value={typeForm.data.code}
                            error={typeForm.errors.code}
                            onChange={(v) => typeForm.setData('code', v)}
                            placeholder="REG"
                        />
                        <Field
                            label="Name"
                            id="pt_name"
                            required
                            value={typeForm.data.name}
                            error={typeForm.errors.name}
                            onChange={(v) => typeForm.setData('name', v)}
                            placeholder="Regular"
                        />
                        <Field label="Seat group" id="pt_group" required error={typeForm.errors.default_group_id}>
                            <NativeSelect
                                id="pt_group"
                                value={typeForm.data.default_group_id}
                                onChange={(v) => typeForm.setData('default_group_id', v)}
                                options={groups.map((g) => ({ value: g.id, label: g.name }))}
                                placeholder="Choose…"
                            />
                        </Field>
                        <Field label="Re-entry" id="pt_re" error={typeForm.errors.reentry_allowed}>
                            <NativeSelect
                                id="pt_re"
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
                            id="pt_max"
                            type="number"
                            value={typeForm.data.max_per_registration}
                            error={typeForm.errors.max_per_registration}
                            onChange={(v) => typeForm.setData('max_per_registration', Number(v))}
                        />
                        <div className="ems-action flex flex-col gap-2">
                            <CheckboxField
                                id="pt_walkin"
                                label="Walk-in type"
                                checked={typeForm.data.is_walkin}
                                onChange={(v) => typeForm.setData('is_walkin', v)}
                            />
                            <div className="flex gap-2">
                                <Button disabled={typeForm.processing}>{editingType ? 'Save type' : 'Add type'}</Button>
                                {editingType && (
                                    <Button type="button" variant="ghost" onClick={() => startType(null)}>
                                        Cancel
                                    </Button>
                                )}
                            </div>
                        </div>
                    </form>
                )}
            </Section>
        </ConfigLayout>
    );
}

/** Gates of a plan seat group: chips with ✕, plus a picker of the zone's remaining gates. */
function GroupGates({ planBase, group, gates }: { planBase: string; group: Group; gates: Gate[] }) {
    const [gateId, setGateId] = useState('');
    const available = gates.filter((g) => !group.gates.some((x) => x.gate_id === g.id));
    const add = (primary: boolean) =>
        router.post(
            `${planBase}/groups/${group.id}/gates`,
            { venue_gate_id: gateId, is_primary: primary },
            { preserveScroll: true, onSuccess: () => setGateId('') },
        );

    return (
        <div className="flex flex-wrap items-center gap-1">
            {group.gates.map((g) => (
                <span key={g.id} className={`rounded border px-1.5 py-0.5 text-xs ${g.is_primary ? 'border-primary font-semibold' : ''}`}>
                    {g.code}
                    {g.is_primary && ' ★'}
                    <button
                        className="text-muted-foreground ml-1 hover:text-red-600"
                        aria-label={`Remove gate ${g.code}`}
                        onClick={() => router.delete(`${planBase}/gates/${g.id}`, { preserveScroll: true })}
                    >
                        ×
                    </button>
                </span>
            ))}
            {group.gates.length === 0 && <span className="text-xs text-red-600">no gate</span>}
            {gates.length === 0 ? (
                <span className="text-muted-foreground text-xs">
                    (zone has no gates —{' '}
                    <Link href="/config/venues" className="underline">
                        add one
                    </Link>
                    )
                </span>
            ) : available.length > 0 ? (
                <span className="flex items-center gap-1">
                    <select
                        aria-label={`Add a gate to ${group.name}`}
                        className="border-input h-7 rounded border bg-transparent px-1 text-xs"
                        value={gateId}
                        onChange={(e) => setGateId(e.target.value)}
                    >
                        <option value="">+ gate…</option>
                        {available.map((g) => (
                            <option key={g.id} value={g.id}>
                                {g.gate_code} – {g.name}
                                {g.status !== 'active' ? ' (inactive)' : ''}
                            </option>
                        ))}
                    </select>
                    {gateId && (
                        <>
                            <Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => add(group.gates.length === 0)}>
                                Add
                            </Button>
                            {group.gates.length > 0 && (
                                <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => add(true)}>
                                    Add as ★
                                </Button>
                            )}
                        </>
                    )}
                </span>
            ) : null}
        </div>
    );
}
