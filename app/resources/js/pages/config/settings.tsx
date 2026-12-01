import ConfigLayout from '@/components/ems/config-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { Section } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';

interface Def {
    key: string;
    label: string;
    type: 'text' | 'number' | 'select' | 'textarea';
    help: string | null;
    options: string[] | null;
    required: boolean;
}
interface Props {
    groups: Record<string, Def[]>;
    values: Record<string, string | number | null>;
    environment: { origin: string; sms_api_key_set: boolean; mailer: string; sync_secret_set: boolean; cloud_url: string | null };
}

export default function Settings({ groups, values, environment }: Props) {
    const form = useForm<Record<string, string | number>>(Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v ?? ''])));
    const errors = form.errors as Record<string, string>;

    const input = (d: Def) => {
        const value = form.data[d.key] ?? '';
        if (d.type === 'select') {
            return (
                <NativeSelect
                    id={d.key}
                    value={String(value)}
                    onChange={(v) => form.setData(d.key, v)}
                    options={(d.options ?? []).map((o) => ({ value: o, label: o.replaceAll('_', ' ') }))}
                />
            );
        }
        if (d.type === 'textarea') {
            return (
                <textarea
                    id={d.key}
                    className="border-input min-h-24 rounded-md border bg-transparent px-3 py-2 text-sm"
                    value={String(value)}
                    onChange={(e) => form.setData(d.key, e.target.value)}
                />
            );
        }
        return undefined;
    };

    return (
        <ConfigLayout
            title="System settings"
            description="Settings for this server, applied immediately. Secrets (API keys, encryption and sync keys) stay in the server's .env file. Venues, zones, seats and gates are under Venues & seating; event-specific choices (seats per zone, walk-ins, registration form) are inside each event."
        >
            <form
                className="flex flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/config/settings', { preserveScroll: true, onSuccess: () => form.setDefaults() });
                }}
            >
                {Object.entries(groups).map(([group, defs]) => (
                    <Section key={group} title={group}>
                        <div className="ems-form grid gap-4 md:grid-cols-2">
                            {defs.map((d) => (
                                <Field
                                    key={d.key}
                                    id={d.key}
                                    label={d.label}
                                    required={d.required}
                                    type={d.type === 'number' ? 'number' : 'text'}
                                    value={form.data[d.key] as string | number}
                                    onChange={(v) => form.setData(d.key, d.type === 'number' ? Number(v) : v)}
                                    error={errors[d.key]}
                                    hint={d.help ?? undefined}
                                    className={d.type === 'textarea' ? 'md:col-span-2' : undefined}
                                >
                                    {input(d)}
                                </Field>
                            ))}
                        </div>
                    </Section>
                ))}
                <div className="bg-background/95 sticky bottom-0 flex items-center gap-3 border-t py-3">
                    <Button disabled={form.processing || !form.isDirty}>Save settings</Button>
                    {form.isDirty && <span className="text-muted-foreground text-sm">Unsaved changes</span>}
                </div>
            </form>

            <Section title="Server environment (read-only)" description="Set in the server's .env file by whoever installs the server.">
                <dl className="grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-5">
                    <Env label="This server" value={environment.origin} />
                    <Env label="SMS API key" value={environment.sms_api_key_set ? 'set' : 'not set'} bad={!environment.sms_api_key_set} />
                    <Env label="Email driver" value={environment.mailer} />
                    <Env label="Sync secret" value={environment.sync_secret_set ? 'set' : 'not set'} bad={!environment.sync_secret_set} />
                    <Env label="Cloud URL" value={environment.cloud_url || 'not set'} />
                </dl>
            </Section>
        </ConfigLayout>
    );
}

function Env({ label, value, bad }: { label: string; value: string; bad?: boolean }) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className={bad ? 'text-destructive font-medium' : 'font-mono'}>{value}</dd>
        </div>
    );
}
