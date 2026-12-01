import EventLayout from '@/components/ems/event-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Section } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { n, useCan } from '@/lib/ems';
import { useForm } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

interface Props {
    event: { id: string; name: string };
    seatGroups: { id: string; name: string; capacity: number; allocated_count: number }[];
    printer: { host?: string; port?: number } | null;
    canSign: boolean;
    last: { ticket_id: string; short_code: string; name: string; printed: true | string | null } | null;
}

/** Fast walk-in registration for staff at on-site kiosks. Minimal fields, big buttons. */
export default function Kiosk({ event, seatGroups, printer, canSign, last }: Props) {
    const can = useCan();
    const first = useRef<HTMLInputElement>(null);
    const form = useForm({ first_name: '', last_name: '', phone: '', seat_group_id: seatGroups[0]?.id ?? '', print: printer?.host ? 'escpos' : 'none' });
    const printerForm = useForm({ host: printer?.host ?? '', port: printer?.port ?? 9100 });
    const base = `/events/${event.id}/kiosk`;

    useEffect(() => first.current?.focus(), [last]);

    return (
        <EventLayout event={event} title="Walk-in kiosk">
            {!canSign && (
                <p className="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900">
                    This server has no walk-in signing key. Run <code>php artisan ems:keys:generate walkin</code> on the on-site server.
                </p>
            )}
            {last && (
                <div className="rounded-xl border-2 border-emerald-500 bg-emerald-50 p-4 dark:bg-emerald-950">
                    <p className="text-lg font-semibold">
                        Ticket issued for {last.name} — code <span className="font-mono">{last.short_code}</span>
                    </p>
                    <p className="text-sm">{last.printed === true ? 'Printed on the thermal printer.' : (last.printed ?? 'Not printed.')}</p>
                    <div className="mt-2 flex gap-2">
                        <Button asChild variant="outline">
                            <a href={`${base}/tickets/${last.ticket_id}/print`} target="_blank" rel="noreferrer">
                                Print PDF
                            </a>
                        </Button>
                        {printer?.host && (
                            <Button asChild variant="outline">
                                <a href={`${base}/tickets/${last.ticket_id}/print?mode=escpos`}>Reprint thermal</a>
                            </Button>
                        )}
                    </div>
                </div>
            )}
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
                        <input id="k_ln" className="border-input h-14 rounded-md border bg-transparent px-3 text-xl" value={form.data.last_name} onChange={(e) => form.setData('last_name', e.target.value)} autoComplete="off" required />
                    </Field>
                    <Field label="Mobile (optional)" id="k_ph" error={form.errors.phone}>
                        <input id="k_ph" inputMode="tel" className="border-input h-14 rounded-md border bg-transparent px-3 text-xl" value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} placeholder="09XXXXXXXXX" />
                    </Field>
                    <Field label="Seat group" id="k_sg" error={form.errors.seat_group_id}>
                        <NativeSelect
                            id="k_sg"
                            className="h-14 text-lg"
                            value={form.data.seat_group_id}
                            onChange={(v) => form.setData('seat_group_id', v)}
                            options={seatGroups.map((s) => ({ value: s.id, label: `${s.name} — ${n(s.capacity - s.allocated_count)} left` }))}
                        />
                    </Field>
                    <Button className="h-14 text-lg md:col-span-2" disabled={form.processing || !canSign || seatGroups.length === 0}>
                        Issue walk-in ticket {form.data.print === 'escpos' ? '& print' : ''}
                    </Button>
                    {seatGroups.length === 0 && <p className="text-sm text-amber-700 md:col-span-2">No seat group allows walk-ins. Enable it under Gates & seat groups.</p>}
                </form>
            </Section>
            {can('events.manage') && (
                <Section title="Thermal printer (ESC/POS over network)" description="Raw TCP printing, usually port 9100. Leave the host empty to print PDFs from the browser instead.">
                    <form
                        className="flex flex-wrap items-end gap-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            printerForm.put(`${base}/printer`, { preserveScroll: true });
                        }}
                    >
                        <Field label="Printer IP / host" id="p_host" value={printerForm.data.host} onChange={(v) => printerForm.setData('host', v)} placeholder="192.168.10.50" />
                        <Field label="Port" id="p_port" type="number" value={printerForm.data.port} onChange={(v) => printerForm.setData('port', Number(v))} />
                        <Button variant="outline" disabled={printerForm.processing}>
                            Save printer
                        </Button>
                    </form>
                </Section>
            )}
        </EventLayout>
    );
}
