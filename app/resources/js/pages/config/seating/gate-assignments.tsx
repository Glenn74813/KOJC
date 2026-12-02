import { Field, NativeSelect } from '@/components/ems/field';
import SeatingLayout, { RowActions, SidePanel } from '@/components/ems/seating-layout';
import { StatusBadge, Table } from '@/components/ems/ui';
import { n } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Assignment {
    id: string;
    gate_id: string | null;
    gate_code: string;
    name: string;
    location_description: string | null;
    gate_type: string;
    status: string;
    venue_zone_id: string | null;
    zone: string | null;
    events: number;
    tickets: number;
}
interface CatalogGate {
    id: string;
    code: string;
    name: string;
    gate_type: string;
    assigned: boolean;
}
interface Props {
    venues: { id: string; name: string }[];
    venueId: string | null;
    zones: { id: string; code: string; name: string }[];
    zoneId: string | null;
    gates: Assignment[];
    catalog: CatalogGate[];
}
type AssignForm = { venue_id: string; gate_id: string; location_description: string; status: string; venue_zone_id: string };

export const gateTypeLabel: Record<string, string> = {
    entry: 'Entry',
    exit: 'Exit only',
    entry_exit: 'Entry + exit',
    internal_checkpoint: 'Checkpoint inside',
};

/** Venues & seating -> Gate assignment: which gates of the gate list this venue uses, and the zone each admits. */
export default function GateAssignments({ venues, venueId, zones, zoneId, gates, catalog }: Props) {
    const blank: AssignForm = {
        venue_id: venueId ?? '',
        gate_id: '',
        location_description: '',
        status: 'active',
        venue_zone_id: zoneId ?? (zones.length === 1 ? zones[0].id : ''),
    };
    const form = useForm<AssignForm>(blank);
    const [editing, setEditing] = useState<Assignment | null>(null);
    const [open, setOpen] = useState(false);
    const free = catalog.filter((g) => !g.assigned);

    const start = (g: Assignment | null) => {
        setEditing(g);
        form.clearErrors();
        form.setData(
            g
                ? {
                      venue_id: venueId ?? '',
                      gate_id: g.gate_id ?? '',
                      location_description: g.location_description ?? '',
                      status: g.status,
                      venue_zone_id: g.venue_zone_id ?? '',
                  }
                : { ...blank, gate_id: free.length === 1 ? free[0].id : '' },
        );
        setOpen(true);
    };
    const save = () => {
        if (editing && editing.tickets > 0) {
            const moving = form.data.venue_zone_id !== editing.venue_zone_id;
            const off = form.data.status !== 'active' && editing.status === 'active';
            if (
                (moving || off) &&
                !confirm(`${n(editing.tickets)} tickets show gate ${editing.gate_code}. They will show another gate of their zone instead. Continue?`)
            )
                return;
        }
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/config/gate-assignments/${editing.id}`, opts);
        else form.post('/config/gate-assignments', opts);
    };
    const remove = (g: Assignment) => {
        if (
            confirm(
                `Remove gate ${g.gate_code} from this venue? It stays in the gate list, and tickets that show it get another gate of their zone. Gates with scan records or assigned phones can only be switched off.`,
            )
        )
            router.delete(`/config/gate-assignments/${g.id}`, { preserveScroll: true });
    };

    return (
        <SeatingLayout
            tab="gate-assignments"
            venueId={venueId}
            onAdd={zones.length && free.length ? () => start(null) : undefined}
            addLabel="Assign a gate"
            toolbar={
                <>
                    <Field label="Venue" id="g_venue">
                        <NativeSelect
                            id="g_venue"
                            className="w-56"
                            value={venueId}
                            onChange={(v) => router.get('/config/gate-assignments', { venue: v })}
                            options={venues.map((v) => ({ value: v.id, label: v.name }))}
                        />
                    </Field>
                    <Field label="Zone" id="g_zone">
                        <NativeSelect
                            id="g_zone"
                            className="w-64"
                            value={zoneId ?? ''}
                            onChange={(v) => router.get('/config/gate-assignments', { venue: venueId ?? undefined, zone: v || undefined })}
                            options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                            placeholder="All zones"
                        />
                    </Field>
                </>
            }
        >
            <p className="text-muted-foreground text-sm">
                Gates come from the{' '}
                <Link href="/config/gates" className="underline">
                    gate list (Configuration → Gates)
                </Link>
                . Assign each one to the zone it lets in; a gate can be assigned once per venue.{' '}
                {catalog.length === 0 ? (
                    <span className="text-amber-700">The gate list is empty — add gates there first.</span>
                ) : free.length === 0 ? (
                    <span>Every gate of the list is assigned here.</span>
                ) : (
                    <span>
                        {free.length} gate{free.length === 1 ? '' : 's'} of the list not assigned here yet.
                    </span>
                )}
            </p>
            {zones.length === 0 ? (
                <p className="text-muted-foreground rounded-lg border p-4 text-sm">
                    Every gate admits one zone. Add a zone first on the{' '}
                    <Link href={`/config/zones?venue=${venueId}`} className="underline">
                        Zones
                    </Link>{' '}
                    tab.
                </p>
            ) : (
                <Table
                    head={['Gate', 'Admits zone', 'Type', 'Location', 'Status', 'Open events', 'Printed on tickets', '']}
                    empty={gates.length === 0}
                >
                    {gates.map((g) => (
                        <tr key={g.id}>
                            <td>
                                <span className="font-mono font-semibold">{g.gate_code}</span> {g.name}
                            </td>
                            <td>{g.zone ?? <span className="text-amber-700">no zone</span>}</td>
                            <td>{gateTypeLabel[g.gate_type] ?? g.gate_type}</td>
                            <td className="text-muted-foreground">{g.location_description}</td>
                            <td>
                                <StatusBadge status={g.status} />
                            </td>
                            <td className="tabular-nums">{g.events}</td>
                            <td className="tabular-nums">{n(g.tickets)}</td>
                            <td>
                                <RowActions onEdit={() => start(g)} onDelete={() => remove(g)} />
                            </td>
                        </tr>
                    ))}
                </Table>
            )}

            <SidePanel
                open={open}
                onClose={() => setOpen(false)}
                title={editing ? `Edit gate ${editing.gate_code} at this venue` : 'Assign a gate'}
                description="The gate admits the tickets of its zone in every open event at this venue. Exits and checkpoints are never printed on tickets."
                onSubmit={save}
                submitLabel={editing ? 'Save' : 'Assign gate'}
                processing={form.processing}
            >
                {editing ? (
                    <p className="rounded-lg border p-3 text-sm">
                        <span className="font-mono font-semibold">{editing.gate_code}</span> {editing.name} ·{' '}
                        {gateTypeLabel[editing.gate_type] ?? editing.gate_type}
                        <span className="text-muted-foreground block text-xs">Code, name and type are edited in Configuration → Gates.</span>
                    </p>
                ) : (
                    <Field label="Gate" id="ga_gate" required error={form.errors.gate_id}>
                        <NativeSelect
                            id="ga_gate"
                            value={form.data.gate_id}
                            onChange={(v) => form.setData('gate_id', v)}
                            options={free.map((g) => ({
                                value: g.id,
                                label: `${g.code} – ${g.name} (${gateTypeLabel[g.gate_type] ?? g.gate_type})`,
                            }))}
                            placeholder="Choose from the gate list…"
                        />
                    </Field>
                )}
                <Field label="Admits zone" id="ga_zone" required error={form.errors.venue_zone_id}>
                    <NativeSelect
                        id="ga_zone"
                        value={form.data.venue_zone_id}
                        onChange={(v) => form.setData('venue_zone_id', v)}
                        options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                        placeholder="Choose zone…"
                    />
                </Field>
                <Field
                    label="Location at this venue"
                    id="ga_loc"
                    value={form.data.location_description}
                    error={form.errors.location_description}
                    onChange={(v) => form.setData('location_description', v)}
                    placeholder="South side"
                />
                <Field label="Status" id="ga_status" error={form.errors.status} hint="Inactive = off for every event at this venue.">
                    <NativeSelect
                        id="ga_status"
                        value={form.data.status}
                        onChange={(v) => form.setData('status', v)}
                        options={[
                            { value: 'active', label: 'Active' },
                            { value: 'inactive', label: 'Inactive' },
                        ]}
                    />
                </Field>
            </SidePanel>
        </SeatingLayout>
    );
}
