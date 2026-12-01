import { Battery, DeviceFlags } from '@/components/ems/device-flags';
import EventLayout from '@/components/ems/event-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Section, StatCard, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, timeAgo, useTz } from '@/lib/ems';
import { Link, router, useForm } from '@inertiajs/react';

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
    event: { id: string; name: string; config_version: number };
    devices: Device[];
    invitations: Invitation[];
    gates: { id: string; gate_code: string; name: string; status: string }[];
    staff: { id: string; name: string }[];
    canManage: boolean;
    canEnroll: boolean;
    pairing: { code: string; qr: string; expires_at: string; label: string | null } | null;
}

export default function Devices({ event, devices, invitations, gates, staff, canEnroll, pairing }: Props) {
    const tz = useTz();
    const base = `/events/${event.id}/devices`;
    const invite = useForm({ gate_id: '', staff_user_id: '', label: '', ttl_minutes: 30, device_type: 'scanner' });
    const attention = devices.filter((d) => d.flags.length > 0);

    return (
        <EventLayout
            event={event}
            title="Devices"
            actions={
                <Button variant="outline" onClick={() => router.reload()}>
                    Refresh
                </Button>
            }
        >
            <div className="grid gap-3 sm:grid-cols-4">
                <StatCard label="Registered phones" value={devices.length} />
                <StatCard label="Need attention" value={attention.length} tone={attention.length ? 'warn' : 'good'} />
                <StatCard
                    label="Unsynced scans on phones"
                    value={n(devices.reduce((s, d) => s + d.pending_queue_count, 0))}
                    tone={devices.some((d) => d.pending_queue_count) ? 'warn' : undefined}
                />
                <StatCard label="Current config version" value={event.config_version} sub="Phones below this are stale" />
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

            {canEnroll && (
                <Section
                    title="Enroll a phone"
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
                                placeholder="Assign later"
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

            <Section title="Registered phones">
                <Table
                    head={['Device', 'Gate / operator', 'Status', 'Health', 'Battery', 'Queue', 'Tickets', 'Config', 'Last seen', 'Last sync']}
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
                        </tr>
                    ))}
                </Table>
            </Section>

            <Section title="Recent pairing codes">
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
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => router.delete(`${base}/invitations/${i.id}`, { preserveScroll: true })}
                                    >
                                        Revoke
                                    </Button>
                                )}
                            </td>
                        </tr>
                    ))}
                </Table>
            </Section>
        </EventLayout>
    );
}
