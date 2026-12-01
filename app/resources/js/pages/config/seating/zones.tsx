import { Field, NativeSelect } from '@/components/ems/field';
import SeatingLayout, { RowActions, SeatingBadge, SidePanel } from '@/components/ems/seating-layout';
import { Meter, Table } from '@/components/ems/ui';
import { n } from '@/lib/ems';
import { cn } from '@/lib/utils';
import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';

interface Zone {
    id: string;
    venue_id: string;
    code: string;
    name: string;
    description: string | null;
    seat_numbering: 'numbered' | 'free';
    capacity: number;
    gates_count: number;
    seats_count: number;
    blocked_count: number;
    issued: number;
    events: number;
}
interface VenueOpt {
    id: string;
    name: string;
    approved_capacity: number;
    allocated: number;
}
type ZoneForm = { venue_id: string; code: string; name: string; description: string; seat_numbering: 'numbered' | 'free'; capacity: number };

export default function Zones({ venues, venueId, zones }: { venues: VenueOpt[]; venueId: string | null; zones: Zone[] }) {
    const venue = venues.find((v) => v.id === venueId) ?? null;
    const blank: ZoneForm = { venue_id: venueId ?? '', code: '', name: '', description: '', seat_numbering: 'numbered', capacity: 0 };
    const form = useForm<ZoneForm>(blank);
    const [editing, setEditing] = useState<Zone | null>(null);
    const [open, setOpen] = useState(false);
    // The panel slides in under the pointer: ignore a click that lands on it while it opens (or a touch ghost click).
    const openedAt = useRef(0);
    const left = venue ? venue.approved_capacity - venue.allocated : 0;

    const start = (z: Zone | null) => {
        setEditing(z);
        form.clearErrors();
        form.setData(
            z
                ? {
                      venue_id: z.venue_id,
                      code: z.code,
                      name: z.name,
                      description: z.description ?? '',
                      seat_numbering: z.seat_numbering,
                      capacity: z.capacity,
                  }
                : { ...blank, capacity: Math.max(0, left) },
        );
        openedAt.current = Date.now();
        setOpen(true);
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/config/zones/${editing.id}`, opts);
        else form.post('/config/zones', opts);
    };
    const remove = (z: Zone) => {
        if (confirm(`Delete zone ${z.code} – ${z.name}${z.seats_count ? ` and its ${n(z.seats_count)} seats` : ''}? This cannot be undone.`)) {
            router.delete(`/config/zones/${z.id}`, { preserveScroll: true });
        }
    };
    // Seats are typed here for new zones and free-seating zones; a numbered zone counts its seat records.
    const seatsFromRecords = editing?.seat_numbering === 'numbered' && form.data.seat_numbering === 'numbered';
    const maxSeats = left + (editing?.capacity ?? 0);

    return (
        <SeatingLayout
            tab="zones"
            venueId={venueId}
            onAdd={venue ? () => start(null) : undefined}
            addLabel="Add zone"
            toolbar={
                <Field label="Venue" id="z_venue">
                    <NativeSelect
                        id="z_venue"
                        className="w-72"
                        value={venueId}
                        onChange={(v) => router.get('/config/zones', { venue: v })}
                        options={venues.map((v) => ({ value: v.id, label: v.name }))}
                    />
                </Field>
            }
        >
            {!venue ? (
                <p className="text-muted-foreground rounded-lg border p-4 text-sm">
                    Add a venue first on the{' '}
                    <Link href="/config/venues" className="underline">
                        Venues
                    </Link>{' '}
                    tab.
                </p>
            ) : (
                <>
                    <div className="text-sm">
                        <div className="flex flex-wrap justify-between gap-2">
                            <span>
                                Seats in zones: <strong className="tabular-nums">{n(venue.allocated)}</strong> of {n(venue.approved_capacity)}{' '}
                                approved
                            </span>
                            <span className={left === 0 ? 'text-muted-foreground' : 'text-amber-600'}>
                                {left === 0 ? 'All approved seats are in zones.' : `${n(left)} approved seats not in any zone yet.`}
                            </span>
                        </div>
                        <Meter goal value={venue.allocated} max={Math.max(1, venue.approved_capacity)} className="mt-1" />
                    </div>
                    <Table head={['Zone', 'Seating', 'Seats', 'Gates', 'Open events', 'Most tickets issued', '']} empty={zones.length === 0}>
                        {zones.map((z) => (
                            <tr key={z.id}>
                                <td>
                                    <div className="font-medium">
                                        <span className="font-mono">{z.code}</span> · {z.name}
                                    </div>
                                    {z.description && <div className="text-muted-foreground text-xs">{z.description}</div>}
                                </td>
                                <td>
                                    <SeatingBadge mode={z.seat_numbering} />
                                </td>
                                <td className="tabular-nums">
                                    {n(z.capacity)}
                                    {z.seat_numbering === 'numbered' && (
                                        <Link
                                            href={`/config/seats?venue=${z.venue_id}&zone=${z.id}`}
                                            className="text-muted-foreground ml-2 text-xs underline"
                                        >
                                            {z.blocked_count ? `${n(z.blocked_count)} blocked · ` : ''}manage seats →
                                        </Link>
                                    )}
                                </td>
                                <td>
                                    <Link
                                        href={`/config/gate-assignments?venue=${z.venue_id}&zone=${z.id}`}
                                        className={cn('underline-offset-4 hover:underline', !z.gates_count && 'text-amber-700')}
                                    >
                                        {z.gates_count ? `${z.gates_count} gate${z.gates_count === 1 ? '' : 's'} →` : 'No gate yet →'}
                                    </Link>
                                </td>
                                <td className="tabular-nums">{z.events}</td>
                                <td className="tabular-nums">{n(z.issued)}</td>
                                <td>
                                    <RowActions onEdit={() => start(z)} onDelete={() => remove(z)} />
                                </td>
                            </tr>
                        ))}
                    </Table>
                </>
            )}

            <SidePanel
                open={open}
                onClose={() => setOpen(false)}
                title={editing ? `Edit zone ${editing.code}` : `Add a zone to ${venue?.name ?? ''}`}
                description="A zone is a seating section. Every open event at the venue gets it automatically."
                onSubmit={save}
                submitLabel={editing ? 'Save zone' : 'Add zone'}
                processing={form.processing}
            >
                <Field
                    label="Code"
                    id="z_code"
                    required
                    value={form.data.code}
                    error={form.errors.code}
                    onChange={(v) => form.setData('code', v.toUpperCase())}
                    placeholder="GA"
                    hint="Short; starts every seat label (GA-00012)."
                />
                <Field
                    label="Name"
                    id="z_name"
                    required
                    value={form.data.name}
                    error={form.errors.name}
                    onChange={(v) => form.setData('name', v)}
                    placeholder="General Admission"
                />
                <Field
                    label="Description"
                    id="z_desc"
                    value={form.data.description}
                    error={form.errors.description}
                    onChange={(v) => form.setData('description', v)}
                />
                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Seating</legend>
                    {(
                        [
                            [
                                'numbered',
                                'Numbered seats',
                                'Every ticket gets its own seat number (GA-00001, GA-00002, …). Seats can be blocked or renamed on the Seats tab.',
                            ],
                            ['free', 'Free seating', 'No seat numbers: people sit anywhere in the zone.'],
                        ] as const
                    ).map(([value, label, hint]) => (
                        <label
                            key={value}
                            className={cn(
                                'flex cursor-pointer gap-3 rounded-lg border p-3',
                                form.data.seat_numbering === value && 'border-primary bg-accent',
                            )}
                        >
                            <input
                                type="radio"
                                name="seat_numbering"
                                className="mt-1"
                                checked={form.data.seat_numbering === value}
                                onChange={() => Date.now() - openedAt.current > 400 && form.setData('seat_numbering', value)}
                            />
                            <span>
                                <span className="block text-sm font-medium">{label}</span>
                                <span className="text-muted-foreground block text-xs">{hint}</span>
                            </span>
                        </label>
                    ))}
                    {form.errors.seat_numbering && <p className="text-sm text-red-600">{form.errors.seat_numbering}</p>}
                </fieldset>
                {seatsFromRecords ? (
                    <p className="rounded-lg border p-3 text-sm">
                        <strong className="tabular-nums">{n(editing!.capacity)}</strong> numbered seats.{' '}
                        <Link href={`/config/seats?venue=${editing!.venue_id}&zone=${editing!.id}`} className="underline">
                            Add, block or delete seats on the Seats tab
                        </Link>
                        .
                    </p>
                ) : (
                    <Field
                        label="Seats"
                        id="z_cap"
                        type="number"
                        required
                        min={editing?.issued ?? 0}
                        max={maxSeats}
                        value={form.data.capacity}
                        error={form.errors.capacity}
                        onChange={(v) => form.setData('capacity', Number(v))}
                        hint={
                            form.data.seat_numbering === 'numbered'
                                ? `Creates seats 1 – ${n(form.data.capacity || 0)} (up to ${n(maxSeats)} left in the venue).`
                                : `Up to ${n(maxSeats)} (left in the venue).`
                        }
                    />
                )}
            </SidePanel>
        </SeatingLayout>
    );
}
