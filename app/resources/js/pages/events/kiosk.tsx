import EventLayout from '@/components/ems/event-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, useCan, useTz } from '@/lib/ems';
import { Link, useForm } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { useEffect, useRef } from 'react';

interface ShownTicket {
    id: string;
    name: string;
    short_code: string;
    status: string;
    seat_group: string;
    seat: string | null;
    gate: string | null;
    qr_svg: string;
    barcode: string;
}
interface Props {
    event: { id: string; name: string };
    seatGroups: { id: string; name: string; capacity: number; allocated_count: number; numbered: boolean }[];
    printer: { host?: string; port?: number } | null;
    canSign: boolean;
    last: { ticket_id: string; short_code: string; name: string; printed: true | string | null } | null;
    ticket: ShownTicket | null;
    recent: { id: string; short_code: string; name: string; seat_group: string; seat: string | null; issued_at: string; status: string }[];
}

/** Fast walk-in registration for staff at on-site kiosks. Minimal fields, big buttons. */
export default function Kiosk({ event, seatGroups, printer, canSign, last, ticket, recent }: Props) {
    const can = useCan();
    const tz = useTz();
    const first = useRef<HTMLInputElement>(null);
    const form = useForm({
        first_name: '',
        last_name: '',
        phone: '',
        seat_group_id: seatGroups[0]?.id ?? '',
        print: printer?.host ? 'escpos' : 'none',
    });
    const base = `/events/${event.id}/kiosk`;
    const printHtml = (id: string) => window.open(`${base}/tickets/${id}/print?mode=html`, '_blank', 'width=420,height=760');

    useEffect(() => first.current?.focus(), [last]);

    return (
        <EventLayout event={event} title="Walk-in kiosk">
            {!canSign && (
                <p className="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900">
                    This server has no walk-in signing key. Run <code>php artisan ems:keys:generate walkin</code> on the on-site server.
                </p>
            )}

            <div className="grid gap-4 xl:grid-cols-[1fr_auto]">
                <Section title="New walk-in">
                    <form
                        className="grid gap-4 md:grid-cols-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(base, { onSuccess: () => form.reset('first_name', 'last_name', 'phone') });
                        }}
                    >
                        <Field label="First name" id="k_fn" required error={form.errors.first_name}>
                            <input
                                ref={first}
                                id="k_fn"
                                className="border-input h-14 rounded-md border bg-transparent px-3 text-xl"
                                value={form.data.first_name}
                                onChange={(e) => form.setData('first_name', e.target.value)}
                                autoComplete="off"
                                required
                            />
                        </Field>
                        <Field label="Last name" id="k_ln" required error={form.errors.last_name}>
                            <input
                                id="k_ln"
                                className="border-input h-14 rounded-md border bg-transparent px-3 text-xl"
                                value={form.data.last_name}
                                onChange={(e) => form.setData('last_name', e.target.value)}
                                autoComplete="off"
                                required
                            />
                        </Field>
                        <Field label="Mobile (optional)" id="k_ph" error={form.errors.phone}>
                            <input
                                id="k_ph"
                                inputMode="tel"
                                className="border-input h-14 rounded-md border bg-transparent px-3 text-xl"
                                value={form.data.phone}
                                onChange={(e) => form.setData('phone', e.target.value)}
                                placeholder="09XXXXXXXXX"
                            />
                        </Field>
                        <Field label="Zone" id="k_sg" error={form.errors.seat_group_id}>
                            <NativeSelect
                                id="k_sg"
                                className="h-14 text-lg"
                                value={form.data.seat_group_id}
                                onChange={(v) => form.setData('seat_group_id', v)}
                                options={seatGroups.map((s) => ({
                                    value: s.id,
                                    label: `${s.name} — ${n(s.capacity - s.allocated_count)} left${s.numbered ? ' (numbered seats)' : ''}`,
                                }))}
                            />
                        </Field>
                        <Button className="h-14 text-lg md:col-span-2" disabled={form.processing || !canSign || seatGroups.length === 0}>
                            Issue walk-in ticket {form.data.print === 'escpos' ? '& print' : ''}
                        </Button>
                        {seatGroups.length === 0 && (
                            <p className="text-sm text-amber-700 md:col-span-2">
                                No zone sells walk-ins yet. Tick "Walk-ins" for a zone on the{' '}
                                <a href={`/events/${event.id}/setup`} className="underline">
                                    Seating tab
                                </a>
                                .
                            </p>
                        )}
                    </form>
                </Section>

                {/* The ticket, large enough to scan straight from the screen */}
                {ticket && (
                    <section
                        className="flex w-full flex-col items-center rounded-xl border-2 border-t-8 border-[#0800b5] border-t-[#fdfb02] bg-white p-4 text-center text-black xl:w-96"
                        aria-label="Walk-in ticket"
                    >
                        {last?.ticket_id === ticket.id && (
                            <p className="mb-2 w-full rounded bg-emerald-100 px-2 py-1 text-sm text-emerald-900">
                                Ticket issued{last.printed === true ? ' and printed' : ''}.
                                {typeof last.printed === 'string' && <span className="block text-xs">{last.printed}</span>}
                            </p>
                        )}
                        <img src="/kjc-logo.png" alt="KJC" className="size-12" />
                        <div className="mt-1 text-sm font-semibold text-[#0800b5]">{event.name}</div>
                        {ticket.status !== 'active' && <div className="mt-2 font-bold text-[#d80100]">{ticket.status.toUpperCase()} — NOT VALID</div>}
                        <div className="my-2 w-64 [&_svg]:h-auto [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: ticket.qr_svg }} />
                        <div className="text-lg font-bold">{ticket.name}</div>
                        <div className="mt-1 w-full rounded-lg border-2 border-[#0800b5] p-2">
                            <div className="text-xs text-slate-600 uppercase">Zone</div>
                            <div className="font-bold text-[#0800b5]">{ticket.seat_group}</div>
                            <div className="mt-1 text-xs text-slate-600 uppercase">Seat</div>
                            <div className="text-xl font-black text-[#0800b5]">{ticket.seat ?? 'Free seating'}</div>
                            {ticket.gate && (
                                <>
                                    <div className="mt-1 text-xs text-slate-600 uppercase">Enter at</div>
                                    <div className="font-bold text-[#0800b5]">{ticket.gate}</div>
                                </>
                            )}
                        </div>
                        <img src={ticket.barcode} alt={`Barcode ${ticket.short_code}`} className="mt-3 h-12 w-64 [image-rendering:pixelated]" />
                        <div className="font-mono text-lg tracking-wider">{ticket.short_code}</div>
                        <div className="mt-3 flex flex-wrap justify-center gap-2">
                            <Button onClick={() => printHtml(ticket.id)}>
                                <Printer /> Print ticket
                            </Button>
                            <Button asChild variant="outline">
                                <a href={`${base}/tickets/${ticket.id}/print`} target="_blank" rel="noreferrer">
                                    PDF
                                </a>
                            </Button>
                            {printer?.host && (
                                <Button asChild variant="outline">
                                    <a href={`${base}/tickets/${ticket.id}/print?mode=escpos`}>Thermal</a>
                                </Button>
                            )}
                        </div>
                        <p className="mt-2 text-xs text-slate-500">Scan the QR or the barcode directly from this screen to test a scanner.</p>
                    </section>
                )}
            </div>

            {recent.length > 0 && (
                <Section title="Recent walk-ins">
                    <Table head={['Issued', 'Name', 'Zone', 'Seat', 'Code', 'Status', '']}>
                        {recent.map((r) => (
                            <tr key={r.id} className={ticket?.id === r.id ? 'bg-accent' : undefined}>
                                <td>{fmtDate(r.issued_at, tz)}</td>
                                <td>{r.name}</td>
                                <td>{r.seat_group}</td>
                                <td className="font-mono">{r.seat ?? '—'}</td>
                                <td className="font-mono">{r.short_code}</td>
                                <td>
                                    <StatusBadge status={r.status} />
                                </td>
                                <td className="text-right whitespace-nowrap">
                                    <Button asChild size="sm" variant="ghost">
                                        <Link href={`${base}?ticket=${r.id}`} preserveScroll>
                                            Show
                                        </Link>
                                    </Button>
                                    <Button size="sm" variant="ghost" onClick={() => printHtml(r.id)}>
                                        Print
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </Table>
                </Section>
            )}

            <p className="text-muted-foreground text-sm">
                Thermal printer: {printer?.host ? `${printer.host}:${printer.port}` : 'none — use "Print ticket" (browser) or PDF'}.{' '}
                {can('settings.manage') && (
                    <a href="/config/settings" className="underline">
                        Change in Configuration → System settings
                    </a>
                )}
            </p>
        </EventLayout>
    );
}
