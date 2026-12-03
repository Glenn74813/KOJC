import PublicLayout from '@/components/ems/public-layout';
import { HumanCheck } from '@/components/ems/turnstile';
import InputError from '@/components/input-error';
import { type SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function Resend({ event, turnstile_site_key }: { event: { name: string; slug: string }; turnstile_site_key: string | null }) {
    const { flash } = usePage<SharedData>().props;
    const f = useForm<{ contact: string; turnstile: string; human: boolean }>({ contact: '', turnstile: '', human: false });
    const [humanCheck, setHumanCheck] = useState(0);
    return (
        <PublicLayout title="Resend ticket">
            <h1 className="text-2xl font-bold">Resend my ticket</h1>
            <p className="mt-1 text-slate-600">{event.name}</p>
            {flash?.success && <p className="mt-4 rounded-lg bg-emerald-100 p-3">{flash.success}</p>}
            <form
                className="mt-6 space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    f.post(`/e/${event.slug}/resend`, { onFinish: () => setHumanCheck((n) => n + 1) });
                }}
            >
                <label className="grid gap-1 text-sm">
                    Mobile number or email you registered with
                    <input
                        className="rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-base"
                        value={f.data.contact}
                        onChange={(e) => f.setData('contact', e.target.value)}
                        required
                    />
                </label>
                <InputError message={f.errors.contact} />
                {turnstile_site_key && (
                    <HumanCheck
                        siteKey={turnstile_site_key}
                        ticked={f.data.human}
                        onTick={(v) => f.setData('human', v)}
                        onToken={(t) => f.setData('turnstile', t)}
                        resetKey={humanCheck}
                        errors={[f.errors.human, f.errors.turnstile]}
                    />
                )}
                <button
                    className="bg-brand hover:bg-brand-dark rounded-xl px-4 py-2.5 font-semibold text-white disabled:opacity-50"
                    disabled={f.processing || (!!turnstile_site_key && (!f.data.turnstile || !f.data.human))}
                >
                    Resend
                </button>
            </form>
        </PublicLayout>
    );
}
