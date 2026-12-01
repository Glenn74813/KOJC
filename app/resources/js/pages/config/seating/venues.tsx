import { Field } from '@/components/ems/field';
import SeatingLayout, { RowActions, SidePanel } from '@/components/ems/seating-layout';
import { Meter, Table } from '@/components/ems/ui';
import { n } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Venue {
    id: string;
    name: string;
    address: string | null;
    approved_capacity: number;
    allocated: number;
    zones_count: number;
    gates_count: number;
    events_count: number;
}

export default function Venues({ venues }: { venues: Venue[] }) {
    const form = useForm({ name: '', address: '', approved_capacity: 75000 });
    const [editing, setEditing] = useState<Venue | null>(null);
    const [open, setOpen] = useState(false);

    const start = (v: Venue | null) => {
        setEditing(v);
        form.clearErrors();
        form.setData(
            v
                ? { name: v.name, address: v.address ?? '', approved_capacity: v.approved_capacity }
                : { name: '', address: '', approved_capacity: 75000 },
        );
        setOpen(true);
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/config/venues/${editing.id}`, opts);
        else form.post('/config/venues', opts);
    };
    const remove = (v: Venue) => {
        if (confirm(`Delete venue ${v.name} with its zones, seats and gates? This cannot be undone.`)) {
            router.delete(`/config/venues/${v.id}`, { preserveScroll: true });
        }
    };

    return (
        <SeatingLayout tab="venues" onAdd={() => start(null)} addLabel="Add venue">
            <Table head={['Venue', 'Approved capacity', 'Seats in zones', 'Zones', 'Gates', 'Events', '']} empty={venues.length === 0}>
                {venues.map((v) => (
                    <tr key={v.id}>
                        <td>
                            <div className="font-medium">{v.name}</div>
                            {v.address && <div className="text-muted-foreground text-xs">{v.address}</div>}
                        </td>
                        <td className="tabular-nums">{n(v.approved_capacity)}</td>
                        <td className="w-56">
                            <span className="tabular-nums">
                                {n(v.allocated)} of {n(v.approved_capacity)}
                            </span>
                            <Meter goal value={v.allocated} max={Math.max(1, v.approved_capacity)} className="mt-1" />
                        </td>
                        <td>
                            <Link href={`/config/zones?venue=${v.id}`} className="underline-offset-4 hover:underline">
                                {v.zones_count} zone{v.zones_count === 1 ? '' : 's'} →
                            </Link>
                        </td>
                        <td>
                            <Link href={`/config/gate-assignments?venue=${v.id}`} className="underline-offset-4 hover:underline">
                                {v.gates_count} gate{v.gates_count === 1 ? '' : 's'} →
                            </Link>
                        </td>
                        <td className="tabular-nums">{v.events_count}</td>
                        <td>
                            <RowActions onEdit={() => start(v)} onDelete={v.events_count === 0 ? () => remove(v) : undefined} />
                        </td>
                    </tr>
                ))}
            </Table>

            <SidePanel
                open={open}
                onClose={() => setOpen(false)}
                title={editing ? `Edit ${editing.name}` : 'Add venue'}
                description="The approved capacity caps the seats of all its zones together."
                onSubmit={save}
                submitLabel={editing ? 'Save venue' : 'Add venue'}
                processing={form.processing}
            >
                <Field label="Name" id="v_name" required value={form.data.name} error={form.errors.name} onChange={(v) => form.setData('name', v)} />
                <Field
                    label="Address"
                    id="v_addr"
                    value={form.data.address}
                    error={form.errors.address}
                    onChange={(v) => form.setData('address', v)}
                />
                <Field
                    label="Approved capacity"
                    id="v_cap"
                    type="number"
                    required
                    value={form.data.approved_capacity}
                    error={form.errors.approved_capacity}
                    onChange={(v) => form.setData('approved_capacity', Number(v))}
                    hint={editing ? `Its zones hold ${n(editing.allocated)} seats now.` : undefined}
                />
            </SidePanel>
        </SeatingLayout>
    );
}
