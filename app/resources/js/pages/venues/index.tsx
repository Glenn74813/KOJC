import ConfigLayout from '@/components/ems/config-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Meter, Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Zone {
    id: string;
    code: string;
    name: string;
    description: string | null;
    capacity: number;
    /** highest number of seats any single event's seat groups use in this zone */
    used: number;
    gates: number;
}
interface VenueGateRow {
    id: string;
    gate_code: string;
    name: string;
    location_description: string | null;
    gate_type: string;
    status: string;
    venue_zone_id: string;
    zone: string | null;
    events: number;
}
interface Venue {
    id: string;
    name: string;
    address: string | null;
    approved_capacity: number;
    allocated: number;
    zones: Zone[];
    gates: VenueGateRow[];
}

export default function Venues({ venues, gateTypes }: { venues: Venue[]; gateTypes: string[] }) {
    const form = useForm({ name: '', address: '', approved_capacity: 75000 });
    return (
        <ConfigLayout
            title="Venues, zones & gates"
            description="Each venue is divided into zones. A zone has its seats and the gates that admit it. Every event at the venue uses these zones and gates; its seat groups can't exceed a zone's seats."
        >
            <Section title="New venue">
                <form
                    className="ems-form grid gap-3 md:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/config/venues', { onSuccess: () => form.reset() });
                    }}
                >
                    <Field
                        label="Name"
                        id="v_name"
                        required
                        value={form.data.name}
                        error={form.errors.name}
                        onChange={(v) => form.setData('name', v)}
                    />
                    <Field label="Address" id="v_addr" value={form.data.address} onChange={(v) => form.setData('address', v)} />
                    <Field
                        label="Approved capacity"
                        id="v_cap"
                        type="number"
                        value={form.data.approved_capacity}
                        error={form.errors.approved_capacity}
                        onChange={(v) => form.setData('approved_capacity', Number(v))}
                    />
                    <Button disabled={form.processing}>Create venue</Button>
                </form>
            </Section>
            {venues.map((v) => (
                <VenueCard key={v.id} venue={v} gateTypes={gateTypes} />
            ))}
        </ConfigLayout>
    );
}

function VenueCard({ venue, gateTypes }: { venue: Venue; gateTypes: string[] }) {
    const zone = useForm({ code: '', name: '', description: '', capacity: 0 });
    const edit = useForm({ code: '', name: '', description: '', capacity: 0 });
    const venueForm = useForm({ name: venue.name, address: venue.address ?? '', approved_capacity: venue.approved_capacity });
    const [editingId, setEditingId] = useState<string | null>(null);
    const [editingVenue, setEditingVenue] = useState(false);
    const left = venue.approved_capacity - venue.allocated;

    const startEdit = (z: Zone) => {
        edit.clearErrors();
        edit.setData({ code: z.code, name: z.name, description: z.description ?? '', capacity: z.capacity });
        setEditingId(z.id);
    };
    const saveEdit = (z: Zone) => edit.put(`/config/venues/${venue.id}/zones/${z.id}`, { preserveScroll: true, onSuccess: () => setEditingId(null) });
    const remove = (z: Zone) => {
        if (confirm(`Delete zone ${z.code} – ${z.name}? This cannot be undone.`)) {
            router.delete(`/config/venues/${venue.id}/zones/${z.id}`, { preserveScroll: true });
        }
    };

    return (
        <Section
            title={venue.name}
            description={`${venue.address ?? ''} · approved capacity ${n(venue.approved_capacity)}`}
            actions={
                !editingVenue && (
                    <Button size="sm" variant="ghost" onClick={() => setEditingVenue(true)}>
                        Edit venue
                    </Button>
                )
            }
        >
            {editingVenue && (
                <form
                    className="ems-form bg-muted/40 mb-4 grid gap-3 rounded-lg p-3 md:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        venueForm.put(`/config/venues/${venue.id}`, { preserveScroll: true, onSuccess: () => setEditingVenue(false) });
                    }}
                >
                    <Field
                        label="Name"
                        id={`ve_name_${venue.id}`}
                        value={venueForm.data.name}
                        error={venueForm.errors.name}
                        onChange={(v) => venueForm.setData('name', v)}
                    />
                    <Field
                        label="Address"
                        id={`ve_addr_${venue.id}`}
                        value={venueForm.data.address}
                        error={venueForm.errors.address}
                        onChange={(v) => venueForm.setData('address', v)}
                    />
                    <Field
                        label="Approved capacity"
                        id={`ve_cap_${venue.id}`}
                        type="number"
                        value={venueForm.data.approved_capacity}
                        error={venueForm.errors.approved_capacity}
                        onChange={(v) => venueForm.setData('approved_capacity', Number(v))}
                    />
                    <div className="ems-action flex gap-2">
                        <Button disabled={venueForm.processing}>Save venue</Button>
                        <Button type="button" variant="ghost" onClick={() => setEditingVenue(false)}>
                            Cancel
                        </Button>
                    </div>
                </form>
            )}

            <div className="mb-3 text-sm">
                <div className="flex flex-wrap justify-between gap-2">
                    <span>
                        Seats given to zones: <strong className="tabular-nums">{n(venue.allocated)}</strong> of {n(venue.approved_capacity)}
                    </span>
                    <span className={left === 0 ? 'text-muted-foreground' : 'text-amber-600'}>
                        {left === 0 ? 'All approved seats are assigned to zones.' : `${n(left)} approved seats not yet in any zone.`}
                    </span>
                </div>
                <Meter goal value={venue.allocated} max={venue.approved_capacity} className="mt-1" />
            </div>

            {venue.zones.length === 0 && (
                <p className="text-muted-foreground rounded-lg border p-4 text-sm">No zones yet. Add the first zone below.</p>
            )}
            <div className="space-y-3">
                {venue.zones.map((z) => (
                    <div key={z.id} className="rounded-lg border">
                        {editingId === z.id ? (
                            <div className="ems-form bg-muted/40 grid gap-3 p-3 md:grid-cols-5">
                                <Field
                                    label="Zone code"
                                    id={`ze_code_${z.id}`}
                                    value={edit.data.code}
                                    error={edit.errors.code}
                                    onChange={(v) => edit.setData('code', v)}
                                />
                                <Field
                                    label="Name"
                                    id={`ze_name_${z.id}`}
                                    value={edit.data.name}
                                    error={edit.errors.name}
                                    onChange={(v) => edit.setData('name', v)}
                                />
                                <Field
                                    label="Seats"
                                    id={`ze_cap_${z.id}`}
                                    type="number"
                                    min={z.used}
                                    value={edit.data.capacity}
                                    error={edit.errors.capacity}
                                    onChange={(v) => edit.setData('capacity', Number(v))}
                                    hint={`Between ${n(z.used)} (used by seat groups) and ${n(left + z.capacity)} (left in the venue).`}
                                />
                                <Field
                                    label="Description"
                                    id={`ze_desc_${z.id}`}
                                    value={edit.data.description}
                                    error={edit.errors.description}
                                    onChange={(v) => edit.setData('description', v)}
                                />
                                <div className="ems-action flex gap-2">
                                    <Button size="sm" onClick={() => saveEdit(z)} disabled={edit.processing}>
                                        Save zone
                                    </Button>
                                    <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>
                                        Cancel
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b p-3">
                                <div className="min-w-48">
                                    <div className="font-semibold">
                                        <span className="font-mono">{z.code}</span> · {z.name}
                                    </div>
                                    {z.description && <div className="text-muted-foreground text-xs">{z.description}</div>}
                                </div>
                                <div className="text-sm">
                                    <div className="text-muted-foreground text-xs uppercase">Seats</div>
                                    <div className="text-lg font-semibold tabular-nums">{n(z.capacity)}</div>
                                </div>
                                <div className="w-48 text-sm">
                                    <div className="text-muted-foreground text-xs uppercase">Used by seat groups (busiest event)</div>
                                    <span className={z.used > z.capacity ? 'font-semibold text-red-600' : 'tabular-nums'}>{n(z.used)}</span>
                                    <Meter goal value={z.used} max={Math.max(1, z.capacity)} className="mt-1" />
                                </div>
                                <div className="text-sm">
                                    <div className="text-muted-foreground text-xs uppercase">Gates</div>
                                    <div className="text-lg font-semibold tabular-nums">
                                        {venue.gates.filter((g) => g.venue_zone_id === z.id).length}
                                    </div>
                                </div>
                                <div className="ml-auto whitespace-nowrap">
                                    <Button size="sm" variant="ghost" onClick={() => startEdit(z)}>
                                        Edit zone
                                    </Button>
                                    <Button size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => remove(z)}>
                                        Delete
                                    </Button>
                                </div>
                            </div>
                        )}
                        <ZoneGates venue={venue} zone={z} gateTypes={gateTypes} />
                    </div>
                ))}
            </div>
            <h3 className="mt-5 font-semibold">Add a zone</h3>
            <form
                className="ems-form mt-2 grid gap-3 md:grid-cols-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    zone.post(`/config/venues/${venue.id}/zones`, { preserveScroll: true, onSuccess: () => zone.reset() });
                }}
            >
                <Field
                    label="Zone code"
                    id={`z_code_${venue.id}`}
                    value={zone.data.code}
                    error={zone.errors.code}
                    onChange={(v) => zone.setData('code', v)}
                />
                <Field
                    label="Zone name"
                    id={`z_name_${venue.id}`}
                    value={zone.data.name}
                    error={zone.errors.name}
                    onChange={(v) => zone.setData('name', v)}
                />
                <Field
                    label="Seats"
                    id={`z_cap_${venue.id}`}
                    type="number"
                    min={0}
                    max={left}
                    value={zone.data.capacity}
                    error={zone.errors.capacity}
                    onChange={(v) => zone.setData('capacity', Number(v))}
                    hint={`Up to ${n(left)} left`}
                />
                <Field label="Description" id={`z_desc_${venue.id}`} value={zone.data.description} onChange={(v) => zone.setData('description', v)} />
                <Button variant="outline" disabled={zone.processing}>
                    Add zone
                </Button>
            </form>
        </Section>
    );
}

const gateTypeLabel: Record<string, string> = {
    entry: 'Entry',
    exit: 'Exit',
    entry_exit: 'Entry + exit',
    internal_checkpoint: 'Internal checkpoint',
};

/** The gates of one zone. Every event at the venue uses them (an event can switch a gate off for itself). */
function ZoneGates({ venue, zone, gateTypes }: { venue: Venue; zone: Zone; gateTypes: string[] }) {
    const gates = venue.gates.filter((g) => g.venue_zone_id === zone.id);
    const blank = { gate_code: '', name: '', location_description: '', gate_type: 'entry', status: 'active', venue_zone_id: zone.id };
    const form = useForm(blank);
    const [editing, setEditing] = useState<VenueGateRow | null>(null);
    const [open, setOpen] = useState(false);
    const zoneOptions = venue.zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }));
    const start = (g: VenueGateRow | null) => {
        setEditing(g);
        setOpen(true);
        form.clearErrors();
        form.setData(
            g
                ? {
                      gate_code: g.gate_code,
                      name: g.name,
                      location_description: g.location_description ?? '',
                      gate_type: g.gate_type,
                      status: g.status,
                      venue_zone_id: g.venue_zone_id,
                  }
                : blank,
        );
        window.setTimeout(() => document.getElementById(`vg_code_${zone.id}`)?.focus(), 50);
    };
    const close = () => {
        setEditing(null);
        setOpen(false);
        form.setData(blank);
    };
    const save = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: close };
        if (editing) form.put(`/config/venues/${venue.id}/gates/${editing.id}`, opts);
        else form.post(`/config/venues/${venue.id}/gates`, opts);
    };
    const remove = (g: VenueGateRow) => {
        if (confirm(`Delete gate ${g.gate_code}? Gates already used by events can only be switched off.`)) {
            router.delete(`/config/venues/${venue.id}/gates/${g.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="p-3">
            {gates.length === 0 ? (
                <p className="text-sm text-amber-700">No gates yet: tickets of this zone have no entrance. Add one below.</p>
            ) : (
                <Table head={['Gate', 'Type', 'Location', 'Status', 'Events', '']}>
                    {gates.map((g) => (
                        <tr key={g.id} className={editing?.id === g.id ? 'bg-accent' : undefined}>
                            <td>
                                <span className="font-mono font-semibold">{g.gate_code}</span> {g.name}
                            </td>
                            <td>{gateTypeLabel[g.gate_type] ?? g.gate_type}</td>
                            <td className="text-muted-foreground">{g.location_description}</td>
                            <td>
                                <StatusBadge status={g.status} />
                            </td>
                            <td className="tabular-nums">{g.events}</td>
                            <td className="text-right whitespace-nowrap">
                                <Button size="sm" variant="ghost" onClick={() => start(g)}>
                                    Edit
                                </Button>
                                <Button size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => remove(g)}>
                                    Delete
                                </Button>
                            </td>
                        </tr>
                    ))}
                </Table>
            )}
            {open ? (
                <form onSubmit={save} className="ems-form bg-muted/40 mt-3 grid gap-3 rounded-lg p-3 md:grid-cols-4">
                    <Field
                        label="Gate code"
                        id={`vg_code_${zone.id}`}
                        required
                        value={form.data.gate_code}
                        error={form.errors.gate_code}
                        onChange={(v) => form.setData('gate_code', v)}
                        placeholder="G1"
                    />
                    <Field
                        label="Name"
                        id={`vg_name_${zone.id}`}
                        required
                        value={form.data.name}
                        error={form.errors.name}
                        onChange={(v) => form.setData('name', v)}
                        placeholder="Gate 1 – North"
                    />
                    <Field label="Type" id={`vg_type_${zone.id}`} error={form.errors.gate_type}>
                        <NativeSelect
                            id={`vg_type_${zone.id}`}
                            value={form.data.gate_type}
                            onChange={(v) => form.setData('gate_type', v)}
                            options={gateTypes.map((t) => ({ value: t, label: gateTypeLabel[t] ?? t }))}
                        />
                    </Field>
                    <Field
                        label="Location"
                        id={`vg_loc_${zone.id}`}
                        value={form.data.location_description}
                        error={form.errors.location_description}
                        onChange={(v) => form.setData('location_description', v)}
                        placeholder="South side"
                    />
                    <Field label="Status" id={`vg_status_${zone.id}`} error={form.errors.status} hint="Inactive = off for every event here.">
                        <NativeSelect
                            id={`vg_status_${zone.id}`}
                            value={form.data.status}
                            onChange={(v) => form.setData('status', v)}
                            options={[
                                { value: 'active', label: 'Active' },
                                { value: 'inactive', label: 'Inactive' },
                            ]}
                        />
                    </Field>
                    {editing && (
                        <Field label="Zone" id={`vg_zone_${zone.id}`} error={form.errors.venue_zone_id} hint="Move this gate to another zone.">
                            <NativeSelect
                                id={`vg_zone_${zone.id}`}
                                value={form.data.venue_zone_id}
                                onChange={(v) => form.setData('venue_zone_id', v)}
                                options={zoneOptions}
                            />
                        </Field>
                    )}
                    <div className="ems-action flex gap-2 md:col-span-2">
                        <Button disabled={form.processing}>{editing ? `Save gate ${editing.gate_code}` : `Add gate to ${zone.code}`}</Button>
                        <Button type="button" variant="ghost" onClick={close}>
                            Cancel
                        </Button>
                    </div>
                </form>
            ) : (
                <Button size="sm" variant="outline" className="mt-3" onClick={() => start(null)}>
                    + Add gate to {zone.code}
                </Button>
            )}
        </div>
    );
}
