import ConfigLayout from '@/components/ems/config-layout';
import { Field } from '@/components/ems/field';
import { Meter, Section, Table } from '@/components/ems/ui';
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
interface Venue {
    id: string;
    name: string;
    address: string | null;
    approved_capacity: number;
    allocated: number;
    zones: Zone[];
}

export default function Venues({ venues }: { venues: Venue[] }) {
    const form = useForm({ name: '', address: '', approved_capacity: 75000 });
    return (
        <ConfigLayout
            title="Venues & zones"
            description="Venues, their zones and the seats in each zone. Seat groups and gates of every event are capped by these zones."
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
                <VenueCard key={v.id} venue={v} />
            ))}
        </ConfigLayout>
    );
}

function VenueCard({ venue }: { venue: Venue }) {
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

            <Table head={['Zone code', 'Name', 'Seats', 'Used by seat groups', 'Gates', 'Description', '']} empty={venue.zones.length === 0}>
                {venue.zones.map((z) =>
                    editingId === z.id ? (
                        <tr key={z.id}>
                            <td>
                                <Field
                                    label="Zone code"
                                    id={`ze_code_${z.id}`}
                                    value={edit.data.code}
                                    error={edit.errors.code}
                                    onChange={(v) => edit.setData('code', v)}
                                />
                            </td>
                            <td>
                                <Field
                                    label="Name"
                                    id={`ze_name_${z.id}`}
                                    value={edit.data.name}
                                    error={edit.errors.name}
                                    onChange={(v) => edit.setData('name', v)}
                                />
                            </td>
                            <td colSpan={3}>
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
                            </td>
                            <td>
                                <Field
                                    label="Description"
                                    id={`ze_desc_${z.id}`}
                                    value={edit.data.description}
                                    error={edit.errors.description}
                                    onChange={(v) => edit.setData('description', v)}
                                />
                            </td>
                            <td className="text-right whitespace-nowrap md:!pt-7">
                                <Button size="sm" onClick={() => saveEdit(z)} disabled={edit.processing}>
                                    Save
                                </Button>
                                <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>
                                    Cancel
                                </Button>
                            </td>
                        </tr>
                    ) : (
                        <tr key={z.id}>
                            <td className="font-mono">{z.code}</td>
                            <td>{z.name}</td>
                            <td className="tabular-nums">{n(z.capacity)}</td>
                            <td className="w-40 tabular-nums">
                                <span className={z.used > z.capacity ? 'font-semibold text-red-600' : ''}>{n(z.used)}</span>
                                <Meter goal value={z.used} max={Math.max(1, z.capacity)} className="mt-1" />
                            </td>
                            <td className="tabular-nums">{z.gates}</td>
                            <td className="text-muted-foreground">{z.description}</td>
                            <td className="text-right whitespace-nowrap">
                                <Button size="sm" variant="ghost" onClick={() => startEdit(z)}>
                                    Edit
                                </Button>
                                <Button size="sm" variant="ghost" className="text-red-600 hover:text-red-700" onClick={() => remove(z)}>
                                    Delete
                                </Button>
                            </td>
                        </tr>
                    ),
                )}
            </Table>
            <form
                className="ems-form mt-3 grid gap-3 md:grid-cols-5"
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
