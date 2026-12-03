import PublicLayout from '@/components/ems/public-layout';
import { SeatAvailability, type ZoneAvailability } from '@/components/ems/seat-availability';
import { SelfieInput } from '@/components/ems/selfie-input';
import { HumanCheck } from '@/components/ems/turnstile';
import InputError from '@/components/input-error';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { fmtDate } from '@/lib/ems';
import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface FieldDef {
    key: string;
    label: string;
    type: string;
    options: string[] | null;
    is_required: boolean;
    applies_to: string;
}
type Person = {
    first_name: string;
    last_name: string;
    phone: string;
    email: string;
    custom: Record<string, string | boolean>;
};
type RegForm = {
    seat_group_id: string;
    leader: Person;
    members: Person[];
    consent: boolean;
    website: string;
    turnstile: string;
    human: boolean;
    selfie: File | null;
};
interface Props {
    event: {
        name: string;
        slug: string;
        description: string | null;
        starts_at: string;
        venue: string | null;
        registration_opens_at: string | null;
        registration_closes_at: string | null;
        poster_url: string | null;
    };
    open: boolean;
    notice: 'not_yet' | 'closed' | 'unavailable' | null;
    form: { max_group_size: number; email_required: boolean; selfie_required: boolean; consent_text: string; requires_approval: boolean } | null;
    fields: FieldDef[];
    zones: ZoneAvailability[];
    waitlist: boolean;
    turnstile_site_key: string | null;
}

const blank = (): Person => ({ first_name: '', last_name: '', phone: '', email: '', custom: {} });
const input = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-base';

export default function Register({ event, open, notice, form, fields, zones, waitlist, turnstile_site_key }: Props) {
    // Attendees choose among the zones open for online registration (Event → Seating). One zone = chosen for them.
    const online = zones.filter((z) => z.online);
    const f = useForm<RegForm>({
        seat_group_id: online.length === 1 ? online[0].id : '',
        leader: blank(),
        members: [],
        consent: false,
        website: '',
        turnstile: '',
        human: false,
        selfie: null,
    });
    // Turnstile tokens are single-use: a new check after every submit.
    const [humanCheck, setHumanCheck] = useState(0);
    const groupSize = f.data.members.length + 1;
    const chooseZone = (id: string) => {
        f.setData('seat_group_id', id);
        setModal(true);
    };
    const errors = f.errors as Record<string, string>;
    // The form opens in a modal: straight away when coming from "Register" on the events list (?register),
    // and it stays open while there are errors to fix.
    const [modal, setModal] = useState(() => typeof window !== 'undefined' && new URLSearchParams(window.location.search).has('register'));
    const hasErrors = Object.keys(f.errors).length > 0;
    useEffect(() => {
        if (hasErrors) setModal(true);
    }, [hasErrors]);

    if (!open || !form) {
        return (
            <PublicLayout title={event.name} image={event.poster_url} background={event.poster_url}>
                <div className={event.poster_url ? 'mt-[30vh] rounded-2xl bg-white/90 p-5 shadow-xl backdrop-blur' : ''}>
                    <h1 className="text-2xl font-bold">{event.name}</h1>
                    <p className="mt-4 rounded-lg bg-amber-100 p-4">
                        {notice === 'not_yet' && event.registration_opens_at
                            ? `Registration opens on ${fmtDate(event.registration_opens_at)}. Please come back then.`
                            : notice === 'closed'
                              ? 'Online registration is closed.'
                              : 'Online registration is not available yet. Please check back later.'}
                    </p>
                    <SeatAvailability zones={zones} />
                </div>
            </PublicLayout>
        );
    }

    const setPerson = (who: 'leader' | number, key: keyof Person, value: string) =>
        f.setData((d: RegForm) =>
            who === 'leader'
                ? { ...d, leader: { ...d.leader, [key]: value } }
                : { ...d, members: d.members.map((m, i) => (i === who ? { ...m, [key]: value } : m)) },
        );
    const setCustom = (who: 'leader' | number, key: string, value: string | boolean) =>
        f.setData((d: RegForm) =>
            who === 'leader'
                ? { ...d, leader: { ...d.leader, custom: { ...d.leader.custom, [key]: value } } }
                : { ...d, members: d.members.map((m, i) => (i === who ? { ...m, custom: { ...m.custom, [key]: value } } : m)) },
        );

    const personFields = (who: 'leader' | number) => {
        const p = who === 'leader' ? f.data.leader : f.data.members[who];
        const prefix = who === 'leader' ? 'leader' : `members.${who}`;
        const custom = fields.filter((x) => who === 'leader' || x.applies_to === 'each_attendee');
        return (
            <div className="grid gap-3 sm:grid-cols-2">
                <label className="grid gap-1 text-sm">
                    First name *
                    <input
                        className={input}
                        value={p.first_name}
                        onChange={(e) => setPerson(who, 'first_name', e.target.value)}
                        required
                        autoComplete={who === 'leader' ? 'given-name' : 'off'}
                    />
                    <InputError message={errors[`${prefix}.first_name`]} />
                </label>
                <label className="grid gap-1 text-sm">
                    Last name *
                    <input
                        className={input}
                        value={p.last_name}
                        onChange={(e) => setPerson(who, 'last_name', e.target.value)}
                        required
                        autoComplete={who === 'leader' ? 'family-name' : 'off'}
                    />
                    <InputError message={errors[`${prefix}.last_name`]} />
                </label>
                <label className="grid gap-1 text-sm">
                    Mobile number {who === 'leader' ? '*' : '(optional)'}
                    <input
                        className={input}
                        inputMode="tel"
                        placeholder="09XXXXXXXXX"
                        value={p.phone}
                        onChange={(e) => setPerson(who, 'phone', e.target.value)}
                        required={who === 'leader'}
                        autoComplete={who === 'leader' ? 'tel' : 'off'}
                    />
                    <InputError message={errors[`${prefix}.phone`]} />
                </label>
                <label className="grid gap-1 text-sm">
                    Email {who === 'leader' && form.email_required ? '*' : '(recommended — your ticket is emailed here)'}
                    <input
                        className={input}
                        type="email"
                        value={p.email}
                        onChange={(e) => setPerson(who, 'email', e.target.value)}
                        required={who === 'leader' && form.email_required}
                        autoComplete={who === 'leader' ? 'email' : 'off'}
                    />
                    <InputError message={errors[`${prefix}.email`]} />
                </label>
                {custom.map((c) => (
                    <label key={c.key} className={`grid gap-1 text-sm ${c.type === 'textarea' ? 'sm:col-span-2' : ''}`}>
                        {c.type !== 'checkbox' && `${c.label}${c.is_required ? ' *' : ''}`}
                        {c.type === 'select' ? (
                            <select
                                className={input}
                                value={String(p.custom[c.key] ?? '')}
                                onChange={(e) => setCustom(who, c.key, e.target.value)}
                                required={c.is_required}
                            >
                                <option value="">Choose…</option>
                                {(c.options ?? []).map((o) => (
                                    <option key={o}>{o}</option>
                                ))}
                            </select>
                        ) : c.type === 'textarea' ? (
                            <textarea
                                className={input}
                                value={String(p.custom[c.key] ?? '')}
                                onChange={(e) => setCustom(who, c.key, e.target.value)}
                                required={c.is_required}
                            />
                        ) : c.type === 'checkbox' ? (
                            <span className="flex items-center gap-2">
                                <input type="checkbox" checked={Boolean(p.custom[c.key])} onChange={(e) => setCustom(who, c.key, e.target.checked)} />{' '}
                                {c.label}
                            </span>
                        ) : (
                            <input
                                className={input}
                                type={c.type === 'number' ? 'number' : c.type === 'date' ? 'date' : 'text'}
                                value={String(p.custom[c.key] ?? '')}
                                onChange={(e) => setCustom(who, c.key, e.target.value)}
                                required={c.is_required}
                            />
                        )}
                        <InputError message={errors[`${prefix}.custom.${c.key}`]} />
                    </label>
                ))}
            </div>
        );
    };

    return (
        <PublicLayout title={`Register – ${event.name}`} image={event.poster_url} background={event.poster_url}>
            <div className={event.poster_url ? 'mt-[30vh] rounded-2xl bg-white/90 p-5 shadow-xl backdrop-blur' : ''}>
                <h1 className="text-2xl font-bold">{event.name}</h1>
                <p className="text-slate-600">
                    {fmtDate(event.starts_at)} {event.venue && `· ${event.venue}`}
                </p>
                {event.description && <p className="mt-2 whitespace-pre-line text-slate-700">{event.description}</p>}
                {event.registration_closes_at && (
                    <p className="mt-2 text-sm text-slate-600">Registration closes {fmtDate(event.registration_closes_at)}.</p>
                )}

                <SeatAvailability zones={zones} onChoose={open ? chooseZone : undefined} />

                <div className="mt-6 rounded-xl border bg-white p-5 text-center">
                    <p className="text-slate-700">
                        {form.max_group_size > 1
                            ? `Register yourself, or your group of up to ${form.max_group_size} people, in one go.`
                            : 'Register to get your ticket.'}
                    </p>
                    <button
                        type="button"
                        className="bg-brand hover:bg-brand-dark mt-4 w-full rounded-xl px-4 py-3 text-lg font-semibold text-white sm:w-auto sm:px-10"
                        onClick={() => setModal(true)}
                    >
                        Register now
                    </button>
                    <p className="mt-3 text-sm">
                        <a href={`/e/${event.slug}/resend`} className="text-slate-600 underline">
                            Already registered? Get your ticket again
                        </a>
                    </p>
                </div>
            </div>

            <Dialog open={modal} onOpenChange={(o) => !f.processing && setModal(o)}>
                <DialogContent className="h-[100dvh] max-w-none overflow-y-auto rounded-none bg-slate-50 p-4 text-slate-900 sm:h-auto sm:max-h-[92vh] sm:max-w-2xl sm:rounded-xl sm:p-6">
                    <DialogHeader>
                        <DialogTitle className="pr-6 text-xl">Register – {event.name}</DialogTitle>
                        <DialogDescription className="text-slate-600">
                            {fmtDate(event.starts_at)} {event.venue && `· ${event.venue}`}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        className="space-y-6"
                        onSubmit={(e) => {
                            e.preventDefault();
                            f.post(`/e/${event.slug}`, { onFinish: () => setHumanCheck((n) => n + 1) });
                        }}
                    >
                        <input
                            type="text"
                            name="website"
                            value={f.data.website}
                            onChange={(e) => f.setData('website', e.target.value)}
                            className="hidden"
                            tabIndex={-1}
                            autoComplete="off"
                            aria-hidden="true"
                        />
                        <fieldset className="rounded-xl border bg-white p-4">
                            <legend className="px-1 font-semibold">Where do you want to sit?</legend>
                            {online.length === 0 ? (
                                <p className="text-sm text-amber-800">No zone is open for online registration.</p>
                            ) : (
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {online.map((z) => {
                                        const full = z.left === 0;
                                        const short = !full && z.left < groupSize;
                                        const disabled = (full || short) && !waitlist;
                                        const selected = f.data.seat_group_id === z.id;
                                        return (
                                            <label
                                                key={z.id}
                                                className={`flex cursor-pointer items-start gap-3 rounded-lg border p-3 ${selected ? 'border-brand bg-brand/5 ring-brand/30 ring-2' : 'bg-white'} ${disabled ? 'cursor-not-allowed opacity-50' : ''}`}
                                            >
                                                <input
                                                    type="radio"
                                                    name="seat_group_id"
                                                    className="mt-1"
                                                    checked={selected}
                                                    disabled={disabled}
                                                    onChange={() => f.setData('seat_group_id', z.id)}
                                                />
                                                <span className="text-sm">
                                                    <span className="block font-medium">{z.name}</span>
                                                    <span className={full ? 'text-red-700' : short ? 'text-amber-700' : 'text-slate-600'}>
                                                        {full
                                                            ? waitlist
                                                                ? 'Full — you will be waitlisted'
                                                                : 'Full'
                                                            : short
                                                              ? `Only ${z.left.toLocaleString('en-PH')} left — not enough for ${groupSize}${waitlist ? '; you will be waitlisted' : ''}`
                                                              : `${z.left.toLocaleString('en-PH')} seats left`}
                                                    </span>
                                                    <span className="block text-xs text-slate-500">
                                                        {z.numbered ? 'Numbered seats: you get a seat number' : 'Free seating'}
                                                    </span>
                                                </span>
                                            </label>
                                        );
                                    })}
                                </div>
                            )}
                            {form.max_group_size > 1 && online.length > 1 && (
                                <p className="mt-2 text-xs text-slate-500">Your whole group sits in the zone you choose.</p>
                            )}
                            <InputError message={errors.seat_group_id} />
                        </fieldset>

                        <fieldset className="rounded-xl border bg-white p-4">
                            <legend className="px-1 font-semibold">{form.max_group_size > 1 ? 'Your details (group leader)' : 'Your details'}</legend>
                            {personFields('leader')}
                            {form.selfie_required && (
                                <div className="mt-4">
                                    <p className="mb-2 text-sm font-medium">Selfie *</p>
                                    <SelfieInput value={f.data.selfie} onChange={(file) => f.setData('selfie', file)} />
                                    <InputError message={errors.selfie} />
                                </div>
                            )}
                        </fieldset>

                        {f.data.members.map((_, i) => (
                            <fieldset key={i} className="rounded-xl border bg-white p-4">
                                <legend className="px-1 font-semibold">Group member {i + 2}</legend>
                                {personFields(i)}
                                <button
                                    type="button"
                                    className="mt-2 text-sm text-red-700 underline"
                                    onClick={() =>
                                        f.setData(
                                            'members',
                                            f.data.members.filter((__, j) => j !== i),
                                        )
                                    }
                                >
                                    Remove member
                                </button>
                            </fieldset>
                        ))}
                        {form.max_group_size > 1 && f.data.members.length < form.max_group_size - 1 && (
                            <button
                                type="button"
                                className="rounded-lg border border-slate-400 px-4 py-2 text-sm"
                                onClick={() => f.setData('members', [...f.data.members, blank()])}
                            >
                                + Add a group member ({f.data.members.length + 1}/{form.max_group_size})
                            </button>
                        )}
                        <InputError message={errors.members} />

                        <div className="rounded-xl border bg-white p-4">
                            <h2 className="font-semibold">Privacy notice</h2>
                            <p className="mt-1 text-sm whitespace-pre-line text-slate-700">{form.consent_text}</p>
                            <label className="mt-3 flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-1 size-4"
                                    checked={f.data.consent}
                                    onChange={(e) => f.setData('consent', e.target.checked)}
                                />
                                I have read the privacy notice and agree.
                            </label>
                            <InputError message={errors.consent} />
                        </div>

                        {form.requires_approval && (
                            <p className="text-sm text-slate-600">
                                Registrations are reviewed by the organizers. You will receive your ticket by email (or by SMS if you give no email)
                                once approved.
                            </p>
                        )}
                        {turnstile_site_key && (
                            <HumanCheck
                                siteKey={turnstile_site_key}
                                ticked={f.data.human}
                                onTick={(v) => f.setData('human', v)}
                                onToken={(t) => f.setData('turnstile', t)}
                                resetKey={humanCheck}
                                errors={[errors.human, errors.turnstile]}
                            />
                        )}
                        <button
                            className="bg-brand hover:bg-brand-dark w-full rounded-xl px-4 py-3 text-lg font-semibold text-white disabled:opacity-50"
                            disabled={
                                f.processing ||
                                !f.data.seat_group_id ||
                                (!!turnstile_site_key && (!f.data.turnstile || !f.data.human)) ||
                                (form.selfie_required && !f.data.selfie)
                            }
                        >
                            {f.processing
                                ? 'Submitting…'
                                : !f.data.seat_group_id
                                  ? 'Choose a zone first'
                                  : form.selfie_required && !f.data.selfie
                                    ? 'Take a selfie first'
                                    : turnstile_site_key && !f.data.human
                                      ? 'Tick "I\'m not a robot" first'
                                      : 'Register'}
                        </button>
                    </form>
                </DialogContent>
            </Dialog>
        </PublicLayout>
    );
}
