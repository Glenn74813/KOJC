import { DeviceFlags } from '@/components/ems/device-flags';
import EventLayout from '@/components/ems/event-layout';
import { Meter, Section, StatCard, StatusBadge, Table } from '@/components/ems/ui';
import { echo } from '@/lib/echo';
import { n, timeAgo, useTz } from '@/lib/ems';
import { useCallback, useEffect, useRef, useState } from 'react';

interface Live {
    generated_at: string;
    capacity: number;
    inside: number;
    unique_admitted: number;
    tickets_active: number;
    scans_last_minute: number;
    gates: {
        id: string;
        gate_code: string;
        name: string;
        gate_type: string;
        status: string;
        admitted: number | null;
        exits: number | null;
        wrong_gate: number | null;
        duplicates: number | null;
        denied: number | null;
        overrides: number | null;
        last30: number | null;
    }[];
    seat_groups: {
        id: string;
        name: string;
        color: string | null;
        capacity: number;
        allocated: number;
        issued: number;
        checked_in: number;
        inside: number;
        remaining: number;
    }[];
    per_minute: { minute: string; scans: number; admitted: number }[];
    open_conflicts: number;
    devices: {
        total: number;
        online: number;
        pending_uploads: number;
        attention: { id: string; name: string; gate: { label: string } | null; flags: string[]; last_seen_at: string | null }[];
    };
}

export default function LiveDashboard({ event, initial }: { event: { id: string; name: string; approved_capacity: number }; initial: Live }) {
    const tz = useTz();
    const [data, setData] = useState<Live>(initial);
    const [live, setLive] = useState<'websocket' | 'polling'>('polling');
    const pending = useRef(false);

    const refresh = useCallback(async () => {
        if (pending.current) return;
        pending.current = true;
        try {
            const res = await fetch(`/events/${event.id}/live/data`, { headers: { Accept: 'application/json' } });
            if (res.ok) setData(await res.json());
        } finally {
            pending.current = false;
        }
    }, [event.id]);

    useEffect(() => {
        const timer = setInterval(refresh, 10000);
        const e = echo();
        let debounce: ReturnType<typeof setTimeout> | undefined;
        if (e) {
            const channel = e.private(`events.${event.id}.live`);
            channel.listen('.checkins.recorded', () => {
                clearTimeout(debounce);
                debounce = setTimeout(refresh, 750);
            });
            e.connector.pusher.connection.bind('state_change', (s: { current: string }) =>
                setLive(s.current === 'connected' ? 'websocket' : 'polling'),
            );
        }
        return () => {
            clearInterval(timer);
            clearTimeout(debounce);
            e?.leave(`events.${event.id}.live`);
        };
    }, [event.id, refresh]);

    const maxScans = Math.max(1, ...data.per_minute.map((p) => p.scans));

    return (
        <EventLayout
            event={event}
            title="Live dashboard"
            actions={
                <span className="text-muted-foreground text-sm">
                    {live === 'websocket' ? '● live' : '○ refreshing every 10 s'} · updated {timeAgo(data.generated_at)}
                </span>
            }
        >
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <StatCard
                    label="Inside now"
                    value={n(data.inside)}
                    sub={`of ${n(data.capacity)} capacity`}
                    tone={data.inside >= data.capacity ? 'bad' : undefined}
                />
                <StatCard label="Unique admitted" value={n(data.unique_admitted)} sub={`${n(data.tickets_active)} active tickets`} />
                <StatCard label="Scans last minute" value={n(data.scans_last_minute)} sub="target ≈ 417/min" />
                <StatCard
                    label="Devices online"
                    value={`${data.devices.online}/${data.devices.total}`}
                    sub={`${n(data.devices.pending_uploads)} scans waiting to upload`}
                    tone={data.devices.pending_uploads > 0 ? 'warn' : undefined}
                />
                <StatCard
                    label="Open conflicts"
                    value={data.open_conflicts}
                    tone={data.open_conflicts ? 'bad' : 'good'}
                    sub="duplicate admissions to review"
                />
            </div>
            <Meter value={data.inside} max={data.capacity} />

            <Section title="Scans per minute (last 30 min)">
                {data.per_minute.length === 0 ? (
                    <p className="text-muted-foreground text-sm">No scans yet.</p>
                ) : (
                    <div className="flex h-32 items-end gap-1" role="img" aria-label="Bar chart of scans per minute">
                        {data.per_minute.map((p) => (
                            <div
                                key={p.minute}
                                className="group relative flex h-full flex-1 flex-col justify-end"
                                title={`${new Date(p.minute).toLocaleTimeString('en-PH', { timeZone: tz, hour: 'numeric', minute: '2-digit' })}: ${p.scans} scans, ${p.admitted} admitted`}
                            >
                                <div className="bg-primary/30 w-full rounded-t" style={{ height: `${((p.scans - p.admitted) / maxScans) * 100}%` }} />
                                <div className="bg-primary w-full" style={{ height: `${(p.admitted / maxScans) * 100}%` }} />
                            </div>
                        ))}
                    </div>
                )}
                <p className="text-muted-foreground mt-2 text-xs">Dark = admitted, light = other results. Times are device scan times.</p>
            </Section>

            <div className="grid gap-4 xl:grid-cols-2">
                <Section title="Entries by gate">
                    <Table head={['Gate', 'Admitted', 'Last 30 min', 'Exits', 'Wrong gate', 'Duplicate', 'Denied', 'Overrides']}>
                        {data.gates.map((g) => (
                            <tr key={g.id}>
                                <td>
                                    <span className="font-mono font-semibold">{g.gate_code}</span> {g.name}{' '}
                                    {g.status !== 'active' && <StatusBadge status={g.status} />}
                                </td>
                                <td className="tabular-nums">{n(g.admitted)}</td>
                                <td className="tabular-nums">{n(g.last30)}</td>
                                <td className="tabular-nums">{n(g.exits)}</td>
                                <td className="text-amber-700 tabular-nums">{n(g.wrong_gate)}</td>
                                <td className="text-orange-700 tabular-nums">{n(g.duplicates)}</td>
                                <td className="text-red-700 tabular-nums">{n(g.denied)}</td>
                                <td className="tabular-nums">{n(g.overrides)}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
                <Section title="Seat groups">
                    <Table head={['Seat group', 'Inside', 'Checked in', 'Issued', 'Capacity', '']}>
                        {data.seat_groups.map((s) => (
                            <tr key={s.id}>
                                <td>
                                    <span className="mr-2 inline-block size-3 rounded-full" style={{ background: s.color ?? '#94a3b8' }} />
                                    {s.name}
                                </td>
                                <td className="tabular-nums">{n(s.inside)}</td>
                                <td className="tabular-nums">{n(s.checked_in)}</td>
                                <td className="tabular-nums">{n(s.issued)}</td>
                                <td className="tabular-nums">{n(s.capacity)}</td>
                                <td className="w-32">
                                    <Meter goal value={s.checked_in} max={Math.max(1, s.issued)} />
                                </td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            </div>

            {data.devices.attention.length > 0 && (
                <Section title="Devices needing attention">
                    <Table head={['Device', 'Gate', 'Issues', 'Last seen']}>
                        {data.devices.attention.map((d) => (
                            <tr key={d.id}>
                                <td>
                                    <a href={`/devices/${d.id}`} className="underline">
                                        {d.name}
                                    </a>
                                </td>
                                <td>{d.gate?.label ?? '—'}</td>
                                <td>
                                    <DeviceFlags flags={d.flags} />
                                </td>
                                <td>{timeAgo(d.last_seen_at)}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            )}
        </EventLayout>
    );
}
