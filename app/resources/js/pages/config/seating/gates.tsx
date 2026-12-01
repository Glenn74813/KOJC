import { Field, NativeSelect } from '@/components/ems/field';
import SeatingLayout, { RowActions, SidePanel } from '@/components/ems/seating-layout';
import { StatusBadge, Table } from '@/components/ems/ui';
import { n } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Gate {
    id: string;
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
interface Props {
    venues: { id: string; name: string }[];
    venueId: string | null;
    zones: { id: string; code: string; name: string }[];
    zoneId: string | null;
    gates: Gate[];
    gateTypes: string[];
}
type GateForm = {
    venue_id: string;
    gate_code: string;
    name: string;
    location_description: string;
    gate_type: string;
    status: string;
    venue_zone_id: string;
};

export const gateTypeLabel: Record<string, string> = {
    entry: 'Entry',
    exit: 'Exit only',
    entry_exit: 'Entry + exit',
    internal_checkpoint: 'Checkpoint inside',
};

export default function Gates({ venues, venueId, zones, zoneId, gates, gateTypes }: Props) {
    const blank: GateForm = {
        venue_id: venueId ?? '',
        gate_code: '',
        name: '',
        location_description: '',
        gate_type: 'entry',
        status: 'active',
        venue_zone_id: zoneId ?? (zones.length === 1 ? zones[0].id : ''),
    };
    const form = useForm<GateForm>(blank);
    const [editing, setEditing] = useState<Gate | null>(null);
    const [open, setOpen] = useState(false);

    const start = (g: Gate | null) => {
        setEditing(g);
        form.clearErrors();
        form.setData(
            g
                ? {
                      venue_id: venueId ?? '',
                      gate_code: g.gate_code,
                      name: g.name,
                      location_description: g.location_description ?? '',
                      gate_type: g.gate_type,
                      status: g.status,
                      venue_zone_id: g.venue_zone_id ?? '',
                  }
                : blank,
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
        if (editing) form.put(`/config/gates/${editing.id}`, opts);
        else form.post('/config/gates', opts);
    };
    const remove = (g: Gate) => {
        if (confirm(`Delete gate ${g.gate_code}? Gates that were used can only be switched off.`))
            router.delete(`/config/gates/${g.id}`, { preserveScroll: true });
    };

    return (
        <SeatingLayout
            tab="gates"
            venueId={venueId}
            onAdd={zones.length ? () => start(null) : undefined}
            addLabel="Add gate"
            toolbar={
                <>
                    <Field label="Venue" id="g_venue">
                        <NativeSelect
                            id="g_venue"
                            className="w-56"
                            value={venueId}
                            onChange={(v) => router.get('/config/gates', { venue: v })}
                            options={venues.map((v) => ({ value: v.id, label: v.name }))}
                        />
                    </Field>
                    <Field label="Zone" id="g_zone">
                        <NativeSelect
                            id="g_zone"
                            className="w-64"
                            value={zoneId ?? ''}
                            onChange={(v) => router.get('/config/gates', { venue: venueId ?? undefined, zone: v || undefined })}
                            options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                            placeholder="All zones"
                        />
                    </Field>
                </>
            }
        >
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
                title={editing ? `Edit gate ${editing.gate_code}` : 'Add gate'}
                description="A gate admits the tickets of one zone, in every open event at the venue. Exits and checkpoints are never printed on tickets."
                onSubmit={save}
                submitLabel={editing ? 'Save gate' : 'Add gate'}
                processing={form.processing}
            >
                <div className="grid grid-cols-2 gap-3">
                    <Field
                        label="Code"
                        id="g_code"
                        required
                        value={form.data.gate_code}
                        error={form.errors.gate_code}
                        onChange={(v) => form.setData('gate_code', v.toUpperCase())}
                        placeholder="G1"
                    />
                    <Field
                        label="Name"
                        id="g_name"
                        required
                        value={form.data.name}
                        error={form.errors.name}
                        onChange={(v) => form.setData('name', v)}
                        placeholder="Gate 1 – North"
                    />
                </div>
                <Field label="Admits zone" id="g_zone_f" required error={form.errors.venue_zone_id}>
                    <NativeSelect
                        id="g_zone_f"
                        value={form.data.venue_zone_id}
                        onChange={(v) => form.setData('venue_zone_id', v)}
                        options={zones.map((z) => ({ value: z.id, label: `${z.code} – ${z.name}` }))}
                        placeholder="Choose zone…"
                    />
                </Field>
                <Field label="Type" id="g_type" error={form.errors.gate_type}>
                    <NativeSelect
                        id="g_type"
                        value={form.data.gate_type}
                        onChange={(v) => form.setData('gate_type', v)}
                        options={gateTypes.map((t) => ({ value: t, label: gateTypeLabel[t] ?? t }))}
                    />
                </Field>
                <Field
                    label="Location"
                    id="g_loc"
                    value={form.data.location_description}
                    error={form.errors.location_description}
                    onChange={(v) => form.setData('location_description', v)}
                    placeholder="South side"
                />
                <Field label="Status" id="g_status" error={form.errors.status} hint="Inactive = off for every event at the venue.">
                    <NativeSelect
                        id="g_status"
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
