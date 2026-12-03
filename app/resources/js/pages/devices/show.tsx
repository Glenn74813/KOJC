import { Battery, DeviceFlags } from '@/components/ems/device-flags';
import { PageShell } from '@/components/ems/event-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { askReason, fmtDate, n, useTz } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';

interface Props {
    device: {
        id: string;
        name: string;
        device_uuid: string;
        device_type: string;
        status: string;
        platform: string | null;
        user_agent: string | null;
        app_version: string | null;
        battery_level: number | null;
        battery_charging: boolean | null;
        pending_queue_count: number;
        local_ticket_count: number | null;
        config_version: number | null;
        last_seen_at: string | null;
        last_sync_at: string | null;
        lease_expires_at: string | null;
        key_expires_at: string | null;
        renewal_allowed_until: string | null;
        rotation_requested_at: string | null;
        enrolled_at: string | null;
        force_sync_requested_at: string | null;
        gate: { id: string; label: string } | null;
        staff: string | null;
        staff_id: string | null;
        flags: string[];
        event: { id: string; name: string } | null;
    };
    assignments: {
        id: string;
        status: string;
        effective_from: string;
        effective_until: string | null;
        event: { name: string } | null;
        gate: { gate_code: string; name: string } | null;
        staff: { name: string } | null;
    }[];
    history: {
        id: string;
        from_status: string | null;
        to_status: string;
        reason: string | null;
        created_at: string;
        actor: { name: string } | null;
    }[];
    credentials: {
        id: string;
        scopes: string[];
        issued_at: string;
        expires_at: string;
        last_used_at: string | null;
        revoked_at: string | null;
        revoke_reason: string | null;
    }[];
    audit: { id: string; action: string; reason: string | null; created_at: string }[];
    scanStats: Record<string, number>;
    gates: { id: string; event_id: string; gate_code: string; name: string; status: string }[];
    events: { id: string; name: string }[];
    staff: { id: string; name: string }[];
    canManage: boolean;
}

export default function DeviceShow({ device: d, assignments, history, credentials, audit, scanStats, gates, events, staff, canManage }: Props) {
    const tz = useTz();
    const assign = useForm({ event_id: d.event?.id ?? '', gate_id: d.gate?.id ?? '', staff_user_id: d.staff_id ?? '', reason: '' });
    const eventGates = gates.filter((g) => g.event_id === assign.data.event_id);
    const setStatus = (status: string) => {
        const reason = status === 'active' ? '' : askReason(`Mark this device ${status}.`);
        if (status !== 'active' && !reason) return;
        router.put(`/devices/${d.id}/status`, { status, reason }, { preserveScroll: true });
    };

    return (
        <PageShell
            title={d.name}
            breadcrumbs={[
                ...(d.event
                    ? [
                          { title: d.event.name, href: `/events/${d.event.id}` },
                          { title: 'Devices', href: `/config/devices?event=${d.event.id}` },
                      ]
                    : []),
                { title: d.name, href: '#' },
            ]}
            actions={
                canManage && (
                    <>
                        <Button variant="outline" onClick={() => router.post(`/devices/${d.id}/force-sync`, {}, { preserveScroll: true })}>
                            Force re-sync
                        </Button>
                        <Button
                            variant="outline"
                            disabled={d.flags.includes('key_expired')}
                            title="The phone swaps its key for a new one when it next connects"
                            onClick={() => router.post(`/devices/${d.id}/rotate`, {}, { preserveScroll: true })}
                        >
                            Rotate key
                        </Button>
                        <Button
                            variant="outline"
                            disabled={!d.flags.includes('key_expired')}
                            title="Only for a phone whose key has expired: it gets a new key when it next connects, no new pairing code needed"
                            onClick={() => router.post(`/devices/${d.id}/renew`, {}, { preserveScroll: true })}
                        >
                            Renew expired key
                        </Button>
                        {d.status === 'active' && (
                            <Button variant="outline" onClick={() => setStatus('suspended')}>
                                Suspend
                            </Button>
                        )}
                        {d.status === 'suspended' && <Button onClick={() => setStatus('active')}>Re-activate</Button>}
                        {!['revoked', 'lost'].includes(d.status) && (
                            <>
                                <Button variant="destructive" onClick={() => setStatus('lost')}>
                                    Report lost
                                </Button>
                                <Button variant="destructive" onClick={() => setStatus('revoked')}>
                                    Revoke
                                </Button>
                            </>
                        )}
                    </>
                )
            }
        >
            <Section title="Device">
                <dl className="grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-4">
                    <Info label="Status" value={<StatusBadge status={d.status} />} />
                    <Info label="Health" value={<DeviceFlags flags={d.flags} />} />
                    <Info label="Device ID" value={<span className="font-mono text-xs">{d.id}</span>} />
                    <Info label="Device UUID" value={<span className="font-mono text-xs">{d.device_uuid}</span>} />
                    <Info label="Type" value={d.device_type} />
                    <Info label="Gate" value={d.gate?.label ?? '—'} />
                    <Info label="Operator" value={d.staff ?? '—'} />
                    <Info label="Battery" value={<Battery level={d.battery_level} charging={d.battery_charging} />} />
                    <Info label="Unsynced scans" value={d.pending_queue_count} />
                    <Info label="Tickets on phone" value={d.local_ticket_count === null ? '—' : n(d.local_ticket_count)} />
                    <Info label="Config version" value={d.config_version ?? '—'} />
                    <Info label="Offline lease until" value={fmtDate(d.lease_expires_at, tz)} />
                    <Info label="Key expires" value={fmtDate(d.key_expires_at, tz)} />
                    {d.renewal_allowed_until && <Info label="May renew its key until" value={fmtDate(d.renewal_allowed_until, tz)} />}
                    <Info label="Last seen" value={fmtDate(d.last_seen_at, tz)} />
                    <Info label="Last successful sync" value={fmtDate(d.last_sync_at, tz)} />
                    <Info label="Enrolled" value={fmtDate(d.enrolled_at, tz)} />
                    <Info label="Force sync pending" value={d.force_sync_requested_at ? fmtDate(d.force_sync_requested_at, tz) : 'no'} />
                    <Info label="App version" value={d.app_version ?? 'unavailable'} />
                    <Info label="Platform" value={d.platform ?? 'unavailable'} />
                    <Info label="Browser" value={<span className="text-xs">{d.user_agent ?? 'unavailable'}</span>} />
                </dl>
                <p className="text-muted-foreground mt-3 text-xs">
                    Remote actions take effect when the phone next connects. A disconnected phone keeps scanning until its lease expires — see
                    docs/offline-risk.md.
                </p>
            </Section>

            {canManage && (
                <Section title="Assign to event / gate / operator">
                    <form
                        className="ems-form grid gap-3 md:grid-cols-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            assign.put(`/devices/${d.id}/assignment`, { preserveScroll: true });
                        }}
                    >
                        <Field label="Event" id="as_event" error={assign.errors.event_id}>
                            <NativeSelect
                                id="as_event"
                                value={assign.data.event_id}
                                onChange={(v) => assign.setData((f) => ({ ...f, event_id: v, gate_id: '' }))}
                                options={events.map((e) => ({ value: e.id, label: e.name }))}
                                placeholder="Choose…"
                            />
                        </Field>
                        <Field
                            label="Gate"
                            id="as_gate"
                            error={assign.errors.gate_id}
                            hint={assign.data.event_id && eventGates.length === 0 ? 'This event has no gates yet (Seating & gates).' : undefined}
                        >
                            <NativeSelect
                                id="as_gate"
                                value={assign.data.gate_id}
                                onChange={(v) => assign.setData('gate_id', v)}
                                options={eventGates.map((g) => ({
                                    value: g.id,
                                    label: `${g.gate_code} – ${g.name}${g.status !== 'active' ? ' (inactive)' : ''}`,
                                }))}
                                placeholder="No gate"
                            />
                        </Field>
                        <Field label="Operator" id="as_staff" error={assign.errors.staff_user_id}>
                            <NativeSelect
                                id="as_staff"
                                value={assign.data.staff_user_id}
                                onChange={(v) => assign.setData('staff_user_id', v)}
                                options={staff.map((s) => ({ value: s.id, label: s.name }))}
                                placeholder="—"
                            />
                        </Field>
                        <Field
                            label="Reason"
                            id="as_reason"
                            value={assign.data.reason}
                            error={assign.errors.reason}
                            onChange={(v) => assign.setData('reason', v)}
                        />
                        <Button disabled={assign.processing}>Save assignment</Button>
                    </form>
                </Section>
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                <Section title="Scans by result">
                    <Table head={['Result', 'Count']} empty={Object.keys(scanStats).length === 0}>
                        {Object.entries(scanStats).map(([k, v]) => (
                            <tr key={k}>
                                <td>{k}</td>
                                <td className="tabular-nums">{n(v)}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
                <Section title="Assignment history">
                    <Table head={['Event', 'Gate', 'Operator', 'From', 'Until']} empty={assignments.length === 0}>
                        {assignments.map((a) => (
                            <tr key={a.id}>
                                <td>{a.event?.name}</td>
                                <td>{a.gate ? `${a.gate.gate_code} – ${a.gate.name}` : '—'}</td>
                                <td>{a.staff?.name ?? '—'}</td>
                                <td>{fmtDate(a.effective_from, tz)}</td>
                                <td>{a.effective_until ? fmtDate(a.effective_until, tz) : <StatusBadge status="active" />}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
                <Section title="Enrollment & status history">
                    <Table head={['When', 'Change', 'By', 'Reason']} empty={history.length === 0}>
                        {history.map((h) => (
                            <tr key={h.id}>
                                <td>{fmtDate(h.created_at, tz)}</td>
                                <td>
                                    {h.from_status ?? 'new'} → {h.to_status}
                                </td>
                                <td>{h.actor?.name ?? '—'}</td>
                                <td>{h.reason}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
                <Section
                    title="Keys"
                    description={
                        d.rotation_requested_at
                            ? `New key requested ${fmtDate(d.rotation_requested_at, tz)}. The server issues it when the phone next connects and asks for it; it then appears here (last seen ${fmtDate(d.last_seen_at, tz)}).`
                            : 'The access key the phone signs in with. Rotate key: the server issues a new one the next time the phone connects.'
                    }
                >
                    <Table head={['Issued', 'Expires', 'Last used', 'Revoked']} empty={credentials.length === 0}>
                        {credentials.map((c) => (
                            <tr key={c.id}>
                                <td>{fmtDate(c.issued_at, tz)}</td>
                                <td>{fmtDate(c.expires_at, tz)}</td>
                                <td>{fmtDate(c.last_used_at, tz)}</td>
                                <td>{c.revoked_at ? `${fmtDate(c.revoked_at, tz)} (${c.revoke_reason})` : <StatusBadge status="active" />}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            </div>
            <Section title="Audit trail">
                <Table head={['When', 'Action', 'Reason']} empty={audit.length === 0}>
                    {audit.map((a) => (
                        <tr key={a.id}>
                            <td>{fmtDate(a.created_at, tz)}</td>
                            <td className="font-mono text-xs">{a.action}</td>
                            <td>{a.reason}</td>
                        </tr>
                    ))}
                </Table>
            </Section>
        </PageShell>
    );
}

function Info({ label, value }: { label: string; value: React.ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd>{value}</dd>
        </div>
    );
}
