import { Field, NativeSelect } from '@/components/ems/field';
import SeatingLayout, { RowActions, SeatingBadge, SidePanel } from '@/components/ems/seating-layout';
import { StatCard, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Seat {
    id: string;
    number: number;
    label: string;
    status: 'available' | 'blocked';
    block_reason: string | null;
    held_by: string[];
}
interface ZoneInfo {
    id: string;
    code: string;
    name: string;
    seat_numbering: 'numbered' | 'free';
    capacity: number;
    total: number;
    blocked: number;
    max_number: number;
    left_in_venue: number;
}
interface Props {
    venues: { id: string; name: string }[];
    venueId: string | null;
    zones: { id: string; code: string; name: string; seat_numbering: 'numbered' | 'free' }[];
    zone: ZoneInfo | null;
    seats: {
        data: Seat[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
        from: number | null;
        to: number | null;
    } | null;
    filters: { q: string; status: string | null };
}
type Panel = 'add' | 'bulk' | 'edit' | null;

export default function Seats({ venues, venueId, zones, zone, seats, filters }: Props) {
    const [panel, setPanel] = useState<Panel>(null);
    const [editing, setEditing] = useState<Seat | null>(null);
    const [q, setQ] = useState(filters.q);
    const add = useForm({ zone_id: zone?.id ?? '', from: 1, to: 1 });
    const bulk = useForm({ zone_id: zone?.id ?? '', from: 1, to: 1, action: 'block', reason: '' });
    const edit = useForm({ label: '', status: 'available', block_reason: '' });
    const go = (params: Record<string, string | undefined>) =>
        router.get(
            '/config/seats',
            { venue: venueId ?? undefined, zone: zone?.id, q: filters.q || undefined, status: filters.status || undefined, ...params },
            { preserveState: true },
        );
    const close = () => setPanel(null);
    const opts = { preserveScroll: true, onSuccess: close };

    const openAdd = () => {
        const from = (zone?.max_number ?? 0) + 1;
        add.clearErrors();
        add.setData({ zone_id: zone!.id, from, to: from + Math.max(0, Math.min(zone!.left_in_venue, 1000) - 1) });
        setPanel('add');
    };
    const openBulk = () => {
        bulk.clearErrors();
        bulk.setData({ zone_id: zone!.id, from: 1, to: zone!.max_number || 1, action: 'block', reason: '' });
        setPanel('bulk');
    };
    const openEdit = (s: Seat) => {
        setEditing(s);
        edit.clearErrors();
        edit.setData({ label: s.label, status: s.status, block_reason: s.block_reason ?? '' });
        setPanel('edit');
    };
    const remove = (s: Seat) => {
        if (confirm(`Delete seat ${s.label}? This cannot be undone.`)) router.delete(`/config/seats/${s.id}`, { preserveScroll: true });
    };
    const numbered = zone?.seat_numbering === 'numbered';

    return (
        <SeatingLayout
            tab="seats"
            venueId={venueId}
            onAdd={numbered ? openAdd : undefined}
            addLabel="Add seats"
            toolbar={
                <>
                    <Field label="Venue" id="s_venue">
                        <NativeSelect
                            id="s_venue"
                            className="w-56"
                            value={venueId}
                            onChange={(v) => router.get('/config/seats', { venue: v })}
                            options={venues.map((v) => ({ value: v.id, label: v.name }))}
                        />
                    </Field>
                    <Field label="Zone" id="s_zone">
                        <NativeSelect
                            id="s_zone"
                            className="w-72"
                            value={zone?.id}
                            onChange={(v) => go({ zone: v, q: undefined, status: undefined, page: undefined })}
                            options={zones.map((z) => ({
                                value: z.id,
                                label: `${z.code} – ${z.name} (${z.seat_numbering === 'numbered' ? 'numbered' : 'free seating'})`,
                            }))}
                        />
                    </Field>
                    {numbered && (
                        <Button variant="outline" onClick={openBulk}>
                            Block / unblock / delete a range…
                        </Button>
                    )}
                </>
            }
        >
            {!zone ? (
                <p className="text-muted-foreground rounded-lg border p-4 text-sm">
                    This venue has no zones yet. Add one on the{' '}
                    <Link href={`/config/zones?venue=${venueId}`} className="underline">
                        Zones
                    </Link>{' '}
                    tab.
                </p>
            ) : !numbered ? (
                <div className="rounded-lg border p-4 text-sm">
                    <p>
                        <strong>
                            {zone.code} – {zone.name}
                        </strong>{' '}
                        is <SeatingBadge mode="free" /> with {n(zone.capacity)} seats: tickets don't get seat numbers.
                    </p>
                    <p className="text-muted-foreground mt-1">
                        To number its seats, edit the zone on the{' '}
                        <Link href={`/config/zones?venue=${venueId}`} className="underline">
                            Zones
                        </Link>{' '}
                        tab and choose "Numbered seats".
                    </p>
                </div>
            ) : (
                <>
                    <div className="grid gap-3 sm:grid-cols-4">
                        <StatCard label="Seats" value={n(zone.total)} sub={`numbers 1 – ${n(zone.max_number)}`} />
                        <StatCard label="Available" value={n(zone.total - zone.blocked)} tone="good" sub="sold in order, lowest first" />
                        <StatCard label="Blocked" value={n(zone.blocked)} tone={zone.blocked ? 'warn' : undefined} sub="never sold" />
                        <StatCard label="Room left in venue" value={n(zone.left_in_venue)} sub="approved seats not in a zone" />
                    </div>
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            go({ q: q || undefined, page: undefined });
                        }}
                    >
                        <Field label="Find a seat" id="s_q" value={q} onChange={setQ} placeholder={`1234 or ${zone.code}-01234`} />
                        <Button variant="outline">Search</Button>
                        <NativeSelect
                            id="s_status"
                            className="w-44"
                            value={filters.status ?? ''}
                            onChange={(v) => go({ status: v || undefined, page: undefined })}
                            options={[
                                { value: 'available', label: 'Available' },
                                { value: 'blocked', label: 'Blocked' },
                            ]}
                            placeholder="All seats"
                        />
                    </form>
                    <Table head={['Seat', 'Number', 'Status', 'On a ticket (open events)', '']} empty={!seats || seats.data.length === 0}>
                        {seats?.data.map((s) => (
                            <tr key={s.id}>
                                <td className="font-mono font-semibold">{s.label}</td>
                                <td className="tabular-nums">{s.number}</td>
                                <td>
                                    <StatusBadge status={s.status} />
                                    {s.block_reason && <div className="text-muted-foreground text-xs">{s.block_reason}</div>}
                                </td>
                                <td className="text-xs">
                                    {s.held_by.length ? s.held_by.join(', ') : <span className="text-muted-foreground">—</span>}
                                </td>
                                <td>
                                    <RowActions onEdit={() => openEdit(s)} onDelete={s.held_by.length ? undefined : () => remove(s)} />
                                </td>
                            </tr>
                        ))}
                    </Table>
                    {seats && seats.total > 0 && (
                        <div className="flex flex-wrap items-center gap-1">
                            <span className="text-muted-foreground mr-2 text-sm">
                                {n(seats.from ?? 0)}–{n(seats.to ?? 0)} of {n(seats.total)}
                            </span>
                            {seats.links.map((l, i) => (
                                <Button
                                    key={i}
                                    size="sm"
                                    variant={l.active ? 'default' : 'ghost'}
                                    disabled={!l.url}
                                    onClick={() => l.url && router.get(l.url, {}, { preserveState: true })}
                                >
                                    <span dangerouslySetInnerHTML={{ __html: l.label }} />
                                </Button>
                            ))}
                        </div>
                    )}
                </>
            )}

            {zone && (
                <>
                    <SidePanel
                        open={panel === 'add'}
                        onClose={close}
                        title={`Add seats to ${zone.code}`}
                        description="Creates every number in the range; numbers that already exist are skipped."
                        onSubmit={() => add.post('/config/seats', opts)}
                        submitLabel={`Add ${n(Math.max(0, add.data.to - add.data.from + 1))} seats`}
                        processing={add.processing}
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <Field
                                label="From number"
                                id="a_from"
                                type="number"
                                min={1}
                                value={add.data.from}
                                error={add.errors.from}
                                onChange={(v) => add.setData('from', Number(v))}
                            />
                            <Field
                                label="To number"
                                id="a_to"
                                type="number"
                                min={add.data.from}
                                value={add.data.to}
                                error={add.errors.to}
                                onChange={(v) => add.setData('to', Number(v))}
                            />
                        </div>
                        <p className="text-muted-foreground text-sm">
                            Labels look like{' '}
                            <span className="font-mono">
                                {zone.code}-{String(add.data.to || 1).padStart(String(Math.max(add.data.to, zone.max_number)).length, '0')}
                            </span>
                            . Up to {n(zone.left_in_venue)} more seats fit in the venue's approved capacity.
                        </p>
                    </SidePanel>

                    <SidePanel
                        open={panel === 'bulk'}
                        onClose={close}
                        title={`Change a range of seats in ${zone.code}`}
                        description="Seats on tickets of open events are skipped (move those tickets first)."
                        onSubmit={() => bulk.post('/config/seats/bulk', opts)}
                        submitLabel={bulk.data.action === 'delete' ? 'Delete seats' : bulk.data.action === 'block' ? 'Block seats' : 'Unblock seats'}
                        processing={bulk.processing}
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <Field
                                label="From number"
                                id="b_from"
                                type="number"
                                min={1}
                                value={bulk.data.from}
                                error={bulk.errors.from}
                                onChange={(v) => bulk.setData('from', Number(v))}
                            />
                            <Field
                                label="To number"
                                id="b_to"
                                type="number"
                                value={bulk.data.to}
                                error={bulk.errors.to}
                                onChange={(v) => bulk.setData('to', Number(v))}
                            />
                        </div>
                        <Field label="Action" id="b_action" error={bulk.errors.action}>
                            <NativeSelect
                                id="b_action"
                                value={bulk.data.action}
                                onChange={(v) => bulk.setData('action', v)}
                                options={[
                                    { value: 'block', label: 'Block (never sold)' },
                                    { value: 'unblock', label: 'Unblock (available again)' },
                                    { value: 'delete', label: 'Delete the seats' },
                                ]}
                            />
                        </Field>
                        {bulk.data.action === 'block' && (
                            <Field
                                label="Reason"
                                id="b_reason"
                                required
                                value={bulk.data.reason}
                                error={bulk.errors.reason}
                                onChange={(v) => bulk.setData('reason', v)}
                                placeholder="Camera platform"
                            />
                        )}
                    </SidePanel>

                    <SidePanel
                        open={panel === 'edit'}
                        onClose={close}
                        title={`Edit seat ${editing?.label ?? ''}`}
                        description={editing?.held_by.length ? `On a ticket: ${editing.held_by.join(', ')}.` : undefined}
                        onSubmit={() => editing && edit.put(`/config/seats/${editing.id}`, opts)}
                        submitLabel="Save seat"
                        processing={edit.processing}
                    >
                        <Field
                            label="Label"
                            id="e_label"
                            required
                            value={edit.data.label}
                            error={edit.errors.label}
                            onChange={(v) => edit.setData('label', v)}
                            hint="Printed on the ticket. New tickets use the new label."
                        />
                        <Field label="Status" id="e_status" error={edit.errors.status}>
                            <NativeSelect
                                id="e_status"
                                value={edit.data.status}
                                onChange={(v) => edit.setData('status', v)}
                                options={[
                                    { value: 'available', label: 'Available' },
                                    { value: 'blocked', label: 'Blocked (never sold)' },
                                ]}
                            />
                        </Field>
                        {edit.data.status === 'blocked' && (
                            <Field
                                label="Reason"
                                id="e_reason"
                                required
                                value={edit.data.block_reason}
                                error={edit.errors.block_reason}
                                onChange={(v) => edit.setData('block_reason', v)}
                                placeholder="Broken chair"
                            />
                        )}
                    </SidePanel>
                </>
            )}
        </SeatingLayout>
    );
}
