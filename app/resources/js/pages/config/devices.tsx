import ConfigLayout from '@/components/ems/config-layout';
import { Battery, DeviceFlags } from '@/components/ems/device-flags';
import { Field, NativeSelect } from '@/components/ems/field';
import { RowActions } from '@/components/ems/seating-layout';
import { Section, StatCard, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, timeAgo, useTz } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';
import { KeyRound, RotateCw } from 'lucide-react';
import { useState } from 'react';

interface Device {
    id: string;
    name: string;
    device_uuid: string;
    status: string;
    platform: string | null;
    app_version: string | null;
    battery_level: number | null;
    battery_charging: boolean | null;
    pending_queue_count: number;
    local_ticket_count: number | null;
    config_version: number | null;
    last_seen_at: string | null;
    last_sync_at: string | null;
    gate: { id: string; label: string } | null;
    staff: string | null;
    flags: string[];
    event: string | null;
    key_expires_at: string | null;
}
interface Invitation {
    id: string;
    label: string | null;
    device_type: string;
    expires_at: string;
    used_at: string | null;
    failed_attempts: number;
    state: string;
    gate: string | null;
    code_hint: string;
}
interface Props {
    events: { id: string; name: string; status: string }[];
    event: { id: string; name: string; config_version: number } | null;
    waitingMode: boolean;
    waiting: { id: string; name: string; device_type: string; last_seen_at: string | null }[];
    scope: 'event' | 'all';
    devices: Device[];
    invitations: Invitation[];
    gates: { id: string; gate_code: string; name: string; status: string }[];
    staff: { id: string; name: string }[];
    canManage: boolean;
    canEnroll: boolean;
    pairing: { code: string; qr: string; expires_at: string; label: string | null } | null;
}

export default function Devices({
    events,
    event,
    waitingMode,
    waiting,
    scope,
    devices,
    invitations,
    gates,
    staff,
    canManage,
    canEnroll,
    pairing,
}: Props) {
    const tz = useTz();
    const base = event ? `/config/devices/${event.id}` : '/config/devices';
    const eventParam = event?.id ?? (waitingMode ? 'none' : '');
    const go = (params: Record<string, string>) => router.get('/config/devices', { event: eventParam, scope, ...params }, { preserveState: false });
    const [waitGate, setWaitGate] = useState<Record<string, string>>({});
    const assignWaiting = (ids: string[], gateId = '') =>
        router.post(`${base}/assign-waiting`, { device_ids: ids, gate_id: gateId || null }, { preserveScroll: true });
    const invite = useForm({ gate_id: '', staff_user_id: '', label: '', ttl_minutes: 30, device_type: 'scanner' });
    const attention = devices.filter((d) => d.flags.length > 0);

    return (
        <ConfigLayout
            title="Devices"
            description="Every scanner phone and kiosk: enroll them with a pairing code, assign them to an event gate and operator, and watch their health."
            actions={
                <Button variant="outline" onClick={() => router.reload()}>
                    Refresh
                </Button>
            }
        >
            <div className="flex flex-wrap items-end gap-3">
                <Field label="Event" id="d_event">
                    <NativeSelect
                        id="d_event"
                        className="w-72"
                        value={eventParam}
                        onChange={(v) => go({ event: v })}
                        options={[
                            ...events.map((e) => ({ value: e.id, label: e.name })),
                            { value: 'none', label: 'No event yet — phones set up in advance' },
                        ]}
                    />
                </Field>
                <div className="flex gap-1">
                    <Button size="sm" variant={scope === 'event' ? 'default' : 'outline'} onClick={() => go({ scope: 'event' })}>
                        At this event
                    </Button>
                    <Button size="sm" variant={scope === 'all' ? 'default' : 'outline'} onClick={() => go({ scope: 'all' })}>
                        All devices
                    </Button>
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-4">
                <StatCard label="Registered phones" value={devices.length} />
                <StatCard label="Need attention" value={attention.length} tone={attention.length ? 'warn' : 'good'} />
                <StatCard
                    label="Unsynced scans on phones"
                    value={n(devices.reduce((s, d) => s + d.pending_queue_count, 0))}
                    tone={devices.some((d) => d.pending_queue_count) ? 'warn' : undefined}
                />
                <StatCard label="Current config version" value={event?.config_version ?? '—'} sub="Phones below this are stale" />
            </div>

            {pairing && (
                <div className="flex flex-wrap items-center gap-6 rounded-xl border-2 border-emerald-500 p-4">
                    <div className="size-40 bg-white p-1 [&_svg]:size-full" dangerouslySetInnerHTML={{ __html: pairing.qr }} />
                    <div>
                        <p className="text-sm">Pairing code {pairing.label && `for ${pairing.label}`} — shown once, single use:</p>
                        <p className="my-2 font-mono text-4xl font-bold tracking-widest">{pairing.code}</p>
                        <p className="text-muted-foreground text-sm">
                            Expires {fmtDate(pairing.expires_at, tz)}. On the phone: open the scanner app → Enroll → type or scan this code.
                        </p>
                    </div>
                </div>
            )}

            {waitingMode && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                    {events.length === 0 ? 'This server has no events yet. ' : ''}
                    Phones enrolled here are ready but don't scan yet: once the event exists (created here or imported from a sync bundle), choose it
                    above and assign the waiting phones to it. They then download its tickets on their next sync.
                </p>
            )}

            {event && canManage && waiting.length > 0 && (
                <Section
                    title={`Phones waiting for an event (${waiting.length})`}
                    description={`Enrolled ahead of time. Assign them to ${event.name}; the gate can also be set later per phone.`}
                    actions={
                        <Button size="sm" onClick={() => assignWaiting(waiting.map((w) => w.id))}>
                            Assign all to {event.name}
                        </Button>
                    }
                >
                    <Table head={['Device', 'Type', 'Last seen', 'Gate', '']}>
                        {waiting.map((w) => (
                            <tr key={w.id}>
                                <td>
                                    <Link href={`/devices/${w.id}`} className="font-medium underline-offset-4 hover:underline">
                                        {w.name}
                                    </Link>
                                </td>
                                <td>{w.device_type}</td>
                                <td title={fmtDate(w.last_seen_at, tz)}>{timeAgo(w.last_seen_at)}</td>
                                <td>
                                    <NativeSelect
                                        id={`wg_${w.id}`}
                                        className="w-56"
                                        value={waitGate[w.id] ?? ''}
                                        onChange={(v) => setWaitGate({ ...waitGate, [w.id]: v })}
                                        options={gates.map((g) => ({ value: g.id, label: `${g.gate_code} – ${g.name}` }))}
                                        placeholder="Assign gate later"
                                    />
                                </td>
                                <td className="text-right">
                                    <Button size="sm" variant="outline" onClick={() => assignWaiting([w.id], waitGate[w.id])}>
                                        Assign
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            )}

            {canEnroll && (event || waitingMode) && (
                <Section
                    title={event ? `Enroll a phone for ${event.name}` : 'Enroll a phone now, assign it to an event later'}
                    description="Creates a single-use, time-limited pairing code. Staff login alone never authorizes an unknown phone."
                >
                    <form
                        className="ems-form grid gap-3 md:grid-cols-6"
                        onSubmit={(e) => {
                            e.preventDefault();
                            invite.post(`${base}/invitations`, { preserveScroll: true });
                        }}
                    >
                        <Field
                            label="Device name"
                            id="i_label"
                            error={invite.errors.label}
                            value={invite.data.label}
                            onChange={(v) => invite.setData('label', v)}
                            placeholder="Gate 1 – Lane 3"
                        />
                        <Field label="Gate" id="i_gate" error={invite.errors.gate_id}>
                            <NativeSelect
                                id="i_gate"
                                value={invite.data.gate_id}
                                onChange={(v) => invite.setData('gate_id', v)}
                                options={gates.map((g) => ({ value: g.id, label: `${g.gate_code} – ${g.name}` }))}
                                placeholder={event ? 'Assign later' : 'After the event is assigned'}
                                disabled={!event}
                            />
                        </Field>
                        <Field label="Operator" id="i_staff" error={invite.errors.staff_user_id}>
                            <NativeSelect
                                id="i_staff"
                                value={invite.data.staff_user_id}
                                onChange={(v) => invite.setData('staff_user_id', v)}
                                options={staff.map((s) => ({ value: s.id, label: s.name }))}
                                placeholder="—"
                            />
                        </Field>
                        <Field
                            label="Valid for (minutes)"
                            id="i_ttl"
                            type="number"
                            error={invite.errors.ttl_minutes}
                            hint="5 to 1,440"
                            value={invite.data.ttl_minutes}
                            onChange={(v) => invite.setData('ttl_minutes', Number(v))}
                        />
                        <Field label="Type" id="i_type">
                            <NativeSelect
                                id="i_type"
                                value={invite.data.device_type}
                                onChange={(v) => invite.setData('device_type', v)}
                                options={[
                                    { value: 'scanner', label: 'Scanner' },
                                    { value: 'kiosk', label: 'Kiosk' },
                                ]}
                            />
                        </Field>
                        <Button disabled={invite.processing}>Create pairing code</Button>
                    </form>
                </Section>
            )}

            <Section title={scope === 'all' ? 'All devices' : event ? `Devices at ${event.name}` : 'Phones waiting for an event'}>
                <Table
                    head={['Device', 'Gate / operator', 'Status', 'Health', 'Battery', 'Queue', 'Tickets', 'Config', 'Last seen', 'Last sync', '']}
                    empty={devices.length === 0}
                >
                    {devices.map((d) => (
                        <tr key={d.id}>
                            <td>
                                <Link href={`/devices/${d.id}`} className="font-medium underline-offset-4 hover:underline">
                                    {d.name}
                                </Link>
                                <div className="text-muted-foreground font-mono text-xs">{d.id.slice(-8)}</div>
                                <div className="text-muted-foreground max-w-56 truncate text-xs" title={d.platform ?? undefined}>
                                    {d.platform ?? 'platform unavailable'} · v{d.app_version ?? '?'}
                                </div>
                            </td>
                            <td>
                                {d.event && <div className="text-muted-foreground text-xs">{d.event}</div>}
                                {d.gate?.label ?? <span className="text-amber-700">no gate</span>}
                                {d.staff && <div className="text-muted-foreground text-xs">{d.staff}</div>}
                            </td>
                            <td>
                                <StatusBadge status={d.status} />
                            </td>
                            <td>
                                <DeviceFlags flags={d.flags} />
                            </td>
                            <td>
                                <Battery level={d.battery_level} charging={d.battery_charging} />
                            </td>
                            <td className={d.pending_queue_count ? 'font-semibold text-orange-600' : ''}>{d.pending_queue_count}</td>
                            <td className="tabular-nums">{d.local_ticket_count === null ? '—' : n(d.local_ticket_count)}</td>
                            <td>{d.config_version ?? '—'}</td>
                            <td title={fmtDate(d.last_seen_at, tz)}>{timeAgo(d.last_seen_at)}</td>
                            <td title={fmtDate(d.last_sync_at, tz)}>{timeAgo(d.last_sync_at)}</td>
                            <td>
                                <RowActions
                                    onEdit={() => router.visit(`/devices/${d.id}`)}
                                    editLabel="Open device"
                                    onDelete={
                                        canManage
                                            ? () =>
                                                  confirm(
                                                      `Delete ${d.name}? Its credential stops working. Phones with scan records cannot be deleted; retire them instead.`,
                                                  ) && router.delete(`/devices/${d.id}`, { preserveScroll: true })
                                            : undefined
                                    }
                                >
                                    {canManage && !['revoked', 'lost'].includes(d.status) && (
                                        <>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                className="size-8"
                                                disabled={d.flags.includes('key_expired')}
                                                title={
                                                    d.flags.includes('key_expired')
                                                        ? 'Rotate key: not possible, the key has expired (use Renew expired key)'
                                                        : `Rotate key: the phone swaps its key for a new one when it next connects${d.key_expires_at ? ` (current key expires ${fmtDate(d.key_expires_at, tz)})` : ''}`
                                                }
                                                aria-label="Rotate key"
                                                onClick={() => router.post(`/devices/${d.id}/rotate`, {}, { preserveScroll: true })}
                                            >
                                                <RotateCw className="size-4" />
                                            </Button>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                className={`size-8 ${d.flags.includes('key_expired') ? 'text-red-600' : ''}`}
                                                disabled={!d.flags.includes('key_expired')}
                                                title={
                                                    d.flags.includes('key_expired')
                                                        ? 'Renew expired key: the phone gets a new key when it next connects, no new pairing code needed'
                                                        : 'Renew expired key: only needed once the key has expired'
                                                }
                                                aria-label="Renew expired key"
                                                onClick={() => router.post(`/devices/${d.id}/renew`, {}, { preserveScroll: true })}
                                            >
                                                <KeyRound className="size-4" />
                                            </Button>
                                        </>
                                    )}
                                </RowActions>
                            </td>
                        </tr>
                    ))}
                </Table>
            </Section>

            {(event || waitingMode) && (
                <Section title={event ? `Recent pairing codes for ${event.name}` : 'Recent pairing codes (no event)'}>
                    <Table head={['Code', 'Label', 'Gate', 'Type', 'State', 'Failed tries', 'Expires', '']} empty={invitations.length === 0}>
                        {invitations.map((i) => (
                            <tr key={i.id}>
                                <td className="font-mono">{i.code_hint}</td>
                                <td>{i.label}</td>
                                <td>{i.gate}</td>
                                <td>{i.device_type}</td>
                                <td>
                                    <StatusBadge status={i.state} />
                                </td>
                                <td>{i.failed_attempts}</td>
                                <td>{fmtDate(i.expires_at, tz)}</td>
                                <td className="text-right">
                                    {i.state === 'open' && canEnroll && (
                                        <RowActions
                                            deleteLabel="Revoke pairing code"
                                            onDelete={() => router.delete(`/config/devices/invitations/${i.id}`, { preserveScroll: true })}
                                        />
                                    )}
                                </td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            )}
        </ConfigLayout>
    );
}
