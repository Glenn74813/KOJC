import ConfigLayout from '@/components/ems/config-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n } from '@/lib/ems';
import { Link, useForm } from '@inertiajs/react';

interface Plan {
    id: string;
    name: string;
    description: string | null;
    venue: string;
    groups_count: number;
    ticket_types_count: number;
    events_count: number;
    seats: number;
}

export default function SeatingPlans({ plans, venues }: { plans: Plan[]; venues: { id: string; name: string; approved_capacity: number }[] }) {
    const form = useForm<{ venue_id: string; name: string; description: string; from_zones: boolean }>({
        venue_id: venues[0]?.id ?? '',
        name: '',
        description: '',
        from_zones: true,
    });

    return (
        <ConfigLayout
            title="Seating plans"
            description="Reusable seat groups, gate mapping and ticket types for a venue. Choose a plan when creating an event (or on its Seating & gates tab); the event gets its own copy that you can still adjust."
        >
            <Section title="New seating plan">
                {venues.length === 0 ? (
                    <p className="text-sm text-amber-700">
                        Create a venue with zones and gates first (
                        <Link href="/config/venues" className="underline">
                            Venues, zones &amp; gates
                        </Link>
                        ).
                    </p>
                ) : (
                    <form
                        className="ems-form grid gap-3 md:grid-cols-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/config/seating-plans');
                        }}
                    >
                        <Field label="Venue" id="sp_venue" error={form.errors.venue_id}>
                            <NativeSelect
                                id="sp_venue"
                                value={form.data.venue_id}
                                onChange={(v) => form.setData('venue_id', v)}
                                options={venues.map((v) => ({ value: v.id, label: v.name }))}
                            />
                        </Field>
                        <Field
                            label="Plan name"
                            id="sp_name"
                            required
                            value={form.data.name}
                            error={form.errors.name}
                            onChange={(v) => form.setData('name', v)}
                            placeholder="Standard concert layout"
                        />
                        <Field label="Description" id="sp_desc" value={form.data.description} onChange={(v) => form.setData('description', v)} />
                        <div className="ems-action flex flex-col gap-2">
                            <CheckboxField
                                id="sp_zones"
                                label="Start with one seat group per zone (with its gates)"
                                checked={form.data.from_zones}
                                onChange={(v) => form.setData('from_zones', v)}
                            />
                            <Button disabled={form.processing}>Create plan</Button>
                        </div>
                    </form>
                )}
            </Section>
            <Table head={['Plan', 'Venue', 'Seat groups', 'Seats', 'Ticket types', 'Used by events', '']} empty={plans.length === 0}>
                {plans.map((p) => (
                    <tr key={p.id}>
                        <td>
                            <Link href={`/config/seating-plans/${p.id}`} className="font-medium underline-offset-4 hover:underline">
                                {p.name}
                            </Link>
                            {p.description && <div className="text-muted-foreground text-xs">{p.description}</div>}
                        </td>
                        <td>{p.venue}</td>
                        <td className="tabular-nums">{p.groups_count}</td>
                        <td className="tabular-nums">{n(p.seats)}</td>
                        <td className="tabular-nums">{p.ticket_types_count}</td>
                        <td className="tabular-nums">{p.events_count}</td>
                        <td className="text-right">
                            <Button asChild size="sm" variant="ghost">
                                <Link href={`/config/seating-plans/${p.id}`}>Edit</Link>
                            </Button>
                        </td>
                    </tr>
                ))}
            </Table>
        </ConfigLayout>
    );
}
