import { Battery, DeviceFlags } from '@/components/ems/device-flags';
import EventLayout from '@/components/ems/event-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { askReason, fmtDate, n, timeAgo, useCan, useTz } from '@/lib/ems';
import { router } from '@inertiajs/react';

type Count = { label: string; n: number };
interface Props {
    event: { id: string; name: string };
    seatGroups: {
        id: string;
        name: string;
        capacity: number;
        allocated: number;
        issued: number;
        voided: number;
        checked_in: number;
        remaining: number;
    }[];
    wrongGate: { by_gate: Count[]; by_seat_group: Count[]; by_hour: Count[] };
    exceptions: {
        id: string;
        result_code: string;
        device_scanned_at: string;
        received_at: string;
        override_reason: string | null;
        short_code: string | null;
        gate_code: string | null;
        device: string | null;
        override_by: string | null;
    }[];
    reconciliation: {
        by_device: { device: string | null; scans: number; uploaded_late: number; max_delay_seconds: number | null; last_received: string | null }[];
        conflicts: {
            id: string;
            type: string;
            status: string;
            checkin_ids: string;
            device_ids: string;
            notes: string | null;
            created_at: string;
            short_code: string | null;
        }[];
    };
    devices: {
        id: string;
        name: string;
        status: string;
        gate: { label: string } | null;
        flags: string[];
        battery_level: number | null;
        battery_charging: boolean | null;
        pending_queue_count: number;
        last_sync_at: string | null;
    }[];
}

export default function Reports({ event, seatGroups, wrongGate, exceptions, reconciliation, devices }: Props) {
    const tz = useTz();
    const can = useCan();
    const exp = (type: string) => `/events/${event.id}/reports/export/${type}`;
    const review = (id: string, status: string) => {
        const notes = askReason(`Mark this conflict ${status}.`);
        if (notes) router.post(`/events/${event.id}/conflicts/${id}`, { status, notes }, { preserveScroll: true });
    };
    const parse = (v: string) => {
        try {
            return (JSON.parse(v) as string[]).length;
        } catch {
            return 0;
        }
    };

    return (
        <EventLayout
            event={event}
            title="Reports"
            actions={
                <>
                    {can('reports.view') && (
                        <Button asChild variant="outline" size="sm">
                            <a href={exp('checkins')}>Export check-ins CSV</a>
                        </Button>
                    )}
                    {can('reports.view') && (
                        <Button asChild variant="outline" size="sm">
                            <a href={exp('exceptions')}>Export exceptions CSV</a>
                        </Button>
                    )}
                    {can('attendees.export') && (
                        <Button asChild variant="outline" size="sm">
                            <a href={exp('attendees')}>Export attendees CSV (PII)</a>
                        </Button>
                    )}
                    {can('audit.view') && (
                        <Button asChild variant="outline" size="sm">
                            <a href={exp('audit')}>Export audit CSV</a>
                        </Button>
                    )}
                </>
            }
        >
            <p className="text-muted-foreground text-xs">Every export is recorded in the audit log (RA 10173).</p>

            <Section title="Seat-group capacity">
                <Table head={['Seat group', 'Capacity', 'Allocated', 'Issued', 'Checked in', 'Remaining', 'Cancelled / refunded / void']}>
                    {seatGroups.map((s) => (
                        <tr key={s.id}>
                            <td>{s.name}</td>
                            <td className="tabular-nums">{n(s.capacity)}</td>
                            <td className="tabular-nums">{n(s.allocated)}</td>
                            <td className="tabular-nums">{n(s.issued)}</td>
                            <td className="tabular-nums">{n(s.checked_in)}</td>
                            <td className="tabular-nums">{n(s.remaining)}</td>
                            <td className="tabular-nums">{n(s.voided)}</td>
                        </tr>
                    ))}
                </Table>
            </Section>

            <Section
                title="Wrong-gate attempts"
                description="Genuine tickets scanned at a gate their seat group may not use. Not counted as admissions."
            >
                <div className="grid gap-4 lg:grid-cols-3">
                    {(
                        [
                            ['By gate', wrongGate.by_gate],
                            ['By seat group', wrongGate.by_seat_group],
                            ['By hour (UTC)', wrongGate.by_hour],
                        ] as [string, Count[]][]
                    ).map(([title, rows]) => (
                        <div key={title}>
                            <h3 className="mb-1 text-sm font-medium">{title}</h3>
                            <Table head={['', 'Count']} empty={rows.length === 0}>
                                {rows.map((r) => (
                                    <tr key={r.label}>
                                        <td>{r.label}</td>
                                        <td className="tabular-nums">{n(r.n)}</td>
                                    </tr>
                                ))}
                            </Table>
                        </div>
                    ))}
                </div>
            </Section>

            <Section
                title="Admission conflicts (offline reconciliation)"
                description="The same ticket admitted more than once (e.g. by two disconnected phones), or admitted after it was revoked."
            >
                <Table head={['Detected', 'Ticket', 'Type', 'Scans', 'Devices', 'Status', 'Notes', '']} empty={reconciliation.conflicts.length === 0}>
                    {reconciliation.conflicts.map((c) => (
                        <tr key={c.id}>
                            <td>{fmtDate(c.created_at, tz)}</td>
                            <td className="font-mono">{c.short_code}</td>
                            <td>{c.type.replaceAll('_', ' ')}</td>
                            <td>{parse(c.checkin_ids)}</td>
                            <td>{parse(c.device_ids)}</td>
                            <td>
                                <StatusBadge status={c.status} />
                            </td>
                            <td className="max-w-60 text-xs">{c.notes}</td>
                            <td className="text-right whitespace-nowrap">
                                {c.status === 'open' && can('checkins.override') && (
                                    <>
                                        <Button size="sm" variant="ghost" onClick={() => review(c.id, 'reviewed')}>
                                            Reviewed
                                        </Button>
                                        <Button size="sm" variant="ghost" onClick={() => review(c.id, 'dismissed')}>
                                            Dismiss
                                        </Button>
                                    </>
                                )}
                            </td>
                        </tr>
                    ))}
                </Table>
                <h3 className="mt-4 mb-1 text-sm font-medium">Upload delay per device</h3>
                <Table
                    head={['Device', 'Scans', 'Uploaded > 1 min late', 'Max delay', 'Last received']}
                    empty={reconciliation.by_device.length === 0}
                >
                    {reconciliation.by_device.map((d, i) => (
                        <tr key={i}>
                            <td>{d.device}</td>
                            <td className="tabular-nums">{n(d.scans)}</td>
                            <td className="tabular-nums">{n(d.uploaded_late)}</td>
                            <td className="tabular-nums">{d.max_delay_seconds === null ? '—' : `${Math.round(d.max_delay_seconds / 60)} min`}</td>
                            <td>{fmtDate(d.last_received, tz)}</td>
                        </tr>
                    ))}
                </Table>
            </Section>

            <Section title="Duplicates, overrides & wrong-gate scans (latest 300)">
                <Table head={['Scanned', 'Result', 'Ticket', 'Gate', 'Device', 'Override by', 'Reason']} empty={exceptions.length === 0}>
                    {exceptions.map((e) => (
                        <tr key={e.id}>
                            <td>{fmtDate(e.device_scanned_at, tz)}</td>
                            <td>{e.result_code.replaceAll('_', ' ')}</td>
                            <td className="font-mono">{e.short_code}</td>
                            <td>{e.gate_code}</td>
                            <td>{e.device}</td>
                            <td>{e.override_by}</td>
                            <td className="text-xs">{e.override_reason}</td>
                        </tr>
                    ))}
                </Table>
            </Section>

            <Section title="Device health">
                <Table head={['Device', 'Gate', 'Status', 'Issues', 'Battery', 'Unsynced', 'Last sync']} empty={devices.length === 0}>
                    {devices.map((d) => (
                        <tr key={d.id}>
                            <td>
                                <a href={`/devices/${d.id}`} className="underline">
                                    {d.name}
                                </a>
                            </td>
                            <td>{d.gate?.label ?? '—'}</td>
                            <td>
                                <StatusBadge status={d.status} />
                            </td>
                            <td>
                                <DeviceFlags flags={d.flags} />
                            </td>
                            <td>
                                <Battery level={d.battery_level} charging={d.battery_charging} />
                            </td>
                            <td>{d.pending_queue_count}</td>
                            <td>{timeAgo(d.last_sync_at)}</td>
                        </tr>
                    ))}
                </Table>
            </Section>
        </EventLayout>
    );
}
