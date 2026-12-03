import EventLayout from '@/components/ems/event-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { askReason, fmtDate, useTz } from '@/lib/ems';
import { router } from '@inertiajs/react';

interface Ticket {
    id: string;
    short_code: string;
    status: string;
    credential_version: number;
    seat_group: string | null;
    seat_group_id: string;
    seat: string | null;
    gate: string | null;
    deliveries: { channel: string; status: string; destination_masked: string | null; sent_at: string | null; last_error: string | null }[];
}
interface Attendee {
    id: string;
    name: string;
    phone: string | null;
    email: string | null;
    custom: Record<string, unknown> | null;
    is_leader: boolean;
    tickets: Ticket[];
    /** only for staff who may see personal details */
    selfie_url: string | null;
}
interface Props {
    event: { id: string; name: string };
    registration: {
        id: string;
        reference_code: string;
        type: string;
        channel: string;
        status: string;
        waitlist_position: number | null;
        consent_at: string | null;
        consent_version: string | null;
        created_at: string;
        approved_at: string | null;
        rejected_reason: string | null;
    };
    fields: { key: string; label: string }[];
    attendees: Attendee[];
    seatGroups: { id: string; name: string; numbered: boolean }[];
    canManage: boolean;
    canTickets: boolean;
}

export default function RegistrationShow({ event, registration: r, fields, attendees, seatGroups, canManage, canTickets }: Props) {
    const tz = useTz();
    const base = `/events/${event.id}`;
    const post = (url: string, data: Record<string, string | string[]> = {}) => router.post(url, data, { preserveScroll: true });
    const withReason = (label: string, cb: (reason: string) => void) => {
        const reason = askReason(label);
        if (reason) cb(reason);
    };

    return (
        <EventLayout event={event} title={`Registration ${r.reference_code}`}>
            <Section
                title="Registration"
                actions={
                    canManage && (
                        <>
                            {['pending', 'waitlisted'].includes(r.status) && (
                                <Button onClick={() => post(`${base}/registrations/${r.id}/approve`)}>Approve & issue tickets</Button>
                            )}
                            {r.status === 'pending' && (
                                <Button
                                    variant="outline"
                                    onClick={() => withReason('Reject', (reason) => post(`${base}/registrations/${r.id}/reject`, { reason }))}
                                >
                                    Reject
                                </Button>
                            )}
                            {!['cancelled', 'rejected'].includes(r.status) && (
                                <Button
                                    variant="destructive"
                                    onClick={() =>
                                        withReason('Cancel registration and all its tickets', (reason) =>
                                            post(`${base}/registrations/${r.id}/cancel`, { reason }),
                                        )
                                    }
                                >
                                    Cancel
                                </Button>
                            )}
                        </>
                    )
                }
            >
                <dl className="grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
                    <div>
                        <dt className="text-muted-foreground text-xs">Status</dt>
                        <dd>
                            <StatusBadge status={r.status} /> {r.waitlist_position && `#${r.waitlist_position}`}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Type / channel</dt>
                        <dd>
                            {r.type} · {r.channel}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Submitted</dt>
                        <dd>{fmtDate(r.created_at, tz)}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Approved</dt>
                        <dd>{fmtDate(r.approved_at, tz)}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Consent</dt>
                        <dd>{r.consent_at ? `v${r.consent_version} · ${fmtDate(r.consent_at, tz)}` : '—'}</dd>
                    </div>
                    {r.rejected_reason && (
                        <div>
                            <dt className="text-muted-foreground text-xs">Rejected because</dt>
                            <dd>{r.rejected_reason}</dd>
                        </div>
                    )}
                </dl>
            </Section>

            {attendees.map((a) => (
                <Section key={a.id} title={`${a.name}${a.is_leader ? ' (leader)' : ''}`} description={[a.phone, a.email].filter(Boolean).join(' · ')}>
                    {a.selfie_url && (
                        <a href={a.selfie_url} target="_blank" rel="noreferrer" className="mb-3 inline-block" title="Selfie taken at registration">
                            <img src={a.selfie_url} alt={`Selfie of ${a.name}`} className="h-32 w-32 rounded-lg border object-cover" />
                        </a>
                    )}
                    {a.custom && Object.keys(a.custom).length > 0 && (
                        <dl className="mb-3 grid gap-2 text-sm sm:grid-cols-3">
                            {Object.entries(a.custom).map(([k, v]) => (
                                <div key={k}>
                                    <dt className="text-muted-foreground text-xs">{fields.find((f) => f.key === k)?.label ?? k}</dt>
                                    <dd>{String(v)}</dd>
                                </div>
                            ))}
                        </dl>
                    )}
                    <Table head={['Ticket', 'Zone', 'Seat', 'Gate', 'Status', 'Delivery', '']} empty={a.tickets.length === 0}>
                        {a.tickets.map((t) => (
                            <tr key={t.id}>
                                <td className="font-mono">
                                    {t.short_code}
                                    <span className="text-muted-foreground text-xs"> v{t.credential_version}</span>
                                </td>
                                <td>{t.seat_group}</td>
                                <td className="font-mono">
                                    {t.seat ?? <span className="text-muted-foreground font-sans text-xs">free seating</span>}
                                </td>
                                <td>{t.gate}</td>
                                <td>
                                    <StatusBadge status={t.status} />
                                </td>
                                <td className="text-xs">
                                    {t.deliveries.map((d, i) => (
                                        <div key={i} title={d.last_error ?? undefined}>
                                            {d.channel} → {d.destination_masked}: <StatusBadge status={d.status} />
                                        </div>
                                    ))}
                                </td>
                                <td className="text-right whitespace-nowrap">
                                    {canTickets && (
                                        <>
                                            <a className="mr-2 text-xs underline" href={`${base}/tickets/${t.id}/pdf`}>
                                                PDF
                                            </a>
                                            <a className="mr-2 text-xs underline" href={`${base}/tickets/${t.id}/pdf?format=badge`}>
                                                Badge
                                            </a>
                                            <a className="mr-2 text-xs underline" href={`${base}/tickets/${t.id}/pdf?format=wristband`}>
                                                Wristband
                                            </a>
                                        </>
                                    )}
                                    {canTickets && t.status === 'active' && (
                                        <>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() => post(`${base}/tickets/${t.id}/resend`, { channels: ['sms', 'email'] })}
                                            >
                                                Resend
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    confirm('Issue a new QR? The old QR will stop working.') &&
                                                    post(`${base}/tickets/${t.id}/reissue`)
                                                }
                                            >
                                                Reissue
                                            </Button>
                                            <select
                                                aria-label="Move to another zone"
                                                className="border-input h-8 rounded-md border bg-transparent px-1 text-xs"
                                                value=""
                                                onChange={(e) => {
                                                    const sg = e.target.value;
                                                    if (sg)
                                                        withReason(
                                                            'Move to another zone (a new QR is issued; numbered zones give a new seat)',
                                                            (reason) => post(`${base}/tickets/${t.id}/move`, { seat_group_id: sg, reason }),
                                                        );
                                                }}
                                            >
                                                <option value="">Move…</option>
                                                {seatGroups
                                                    .filter((g) => g.id !== t.seat_group_id)
                                                    .map((g) => (
                                                        <option key={g.id} value={g.id}>
                                                            {g.name}
                                                        </option>
                                                    ))}
                                            </select>
                                            <select
                                                aria-label="Change ticket status"
                                                className="border-input ml-1 h-8 rounded-md border bg-transparent px-1 text-xs"
                                                value=""
                                                onChange={(e) => {
                                                    const status = e.target.value;
                                                    if (status)
                                                        withReason(`Mark ticket ${status}`, (reason) =>
                                                            post(`${base}/tickets/${t.id}/status`, { status, reason }),
                                                        );
                                                }}
                                            >
                                                <option value="">Void…</option>
                                                {['cancelled', 'refunded', 'voided', 'revoked'].map((s) => (
                                                    <option key={s} value={s}>
                                                        {s}
                                                    </option>
                                                ))}
                                            </select>
                                        </>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            ))}
        </EventLayout>
    );
}
