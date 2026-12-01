import { PageShell } from '@/components/ems/event-layout';
import { Field } from '@/components/ems/field';
import { Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n } from '@/lib/ems';
import { useForm } from '@inertiajs/react';

interface Venue {
    id: string;
    name: string;
    address: string | null;
    approved_capacity: number;
    zones: { id: string; code: string; name: string; description: string | null }[];
}

export default function Venues({ venues }: { venues: Venue[] }) {
    const form = useForm({ name: '', address: '', approved_capacity: 75000 });
    return (
        <PageShell title="Venues" breadcrumbs={[{ title: 'Venues', href: '/venues' }]}>
            <Section title="New venue">
                <form
                    className="grid items-end gap-3 md:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/venues', { onSuccess: () => form.reset() });
                    }}
                >
                    <Field label="Name" id="v_name" required value={form.data.name} error={form.errors.name} onChange={(v) => form.setData('name', v)} />
                    <Field label="Address" id="v_addr" value={form.data.address} onChange={(v) => form.setData('address', v)} />
                    <Field label="Approved capacity" id="v_cap" type="number" value={form.data.approved_capacity} error={form.errors.approved_capacity} onChange={(v) => form.setData('approved_capacity', Number(v))} />
                    <Button disabled={form.processing}>Create venue</Button>
                </form>
            </Section>
            {venues.map((v) => (
                <VenueCard key={v.id} venue={v} />
            ))}
        </PageShell>
    );
}

function VenueCard({ venue }: { venue: Venue }) {
    const zone = useForm({ code: '', name: '', description: '' });
    return (
        <Section title={venue.name} description={`${venue.address ?? ''} · approved capacity ${n(venue.approved_capacity)}`}>
            <Table head={['Zone code', 'Name', 'Description']} empty={venue.zones.length === 0}>
                {venue.zones.map((z) => (
                    <tr key={z.id}>
                        <td className="font-mono">{z.code}</td>
                        <td>{z.name}</td>
                        <td className="text-muted-foreground">{z.description}</td>
                    </tr>
                ))}
            </Table>
            <form
                className="mt-3 grid items-end gap-3 md:grid-cols-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    zone.post(`/venues/${venue.id}/zones`, { preserveScroll: true, onSuccess: () => zone.reset() });
                }}
            >
                <Field label="Zone code" id={`z_code_${venue.id}`} value={zone.data.code} error={zone.errors.code} onChange={(v) => zone.setData('code', v)} />
                <Field label="Zone name" id={`z_name_${venue.id}`} value={zone.data.name} error={zone.errors.name} onChange={(v) => zone.setData('name', v)} />
                <Field label="Description" id={`z_desc_${venue.id}`} value={zone.data.description} onChange={(v) => zone.setData('description', v)} />
                <Button variant="outline" disabled={zone.processing}>
                    Add zone
                </Button>
            </form>
        </Section>
    );
}
