import EventLayout from '@/components/ems/event-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface FormField {
    id: string;
    key: string;
    label: string;
    type: string;
    options: string[] | null;
    is_required: boolean;
    is_sensitive: boolean;
    applies_to: string;
}
interface Props {
    event: { id: string; name: string; slug: string; status: string };
    form: {
        id: string;
        name: string;
        status: string;
        ticket_type_id: string | null;
        requires_approval: boolean;
        waitlist_enabled: boolean;
        email_required: boolean;
        max_group_size: number;
        consent_text: string;
        consent_version: string;
        fields: FormField[];
    };
    ticketTypes: { id: string; name: string }[];
    fieldTypes: string[];
    publicUrl: string;
}

export default function RegistrationFormPage({ event, form, ticketTypes, fieldTypes, publicUrl }: Props) {
    const settings = useForm({
        name: form.name,
        status: form.status,
        ticket_type_id: form.ticket_type_id ?? '',
        requires_approval: form.requires_approval,
        waitlist_enabled: form.waitlist_enabled,
        email_required: form.email_required,
        max_group_size: form.max_group_size,
        consent_text: form.consent_text,
        consent_version: form.consent_version,
    });
    const [editing, setEditing] = useState<FormField | null>(null);
    const field = useForm<{
        key: string;
        label: string;
        type: string;
        options: string;
        is_required: boolean;
        is_sensitive: boolean;
        applies_to: string;
    }>({
        key: '',
        label: '',
        type: 'text',
        options: '',
        is_required: false,
        is_sensitive: false,
        applies_to: 'each_attendee',
    });
    const base = `/events/${event.id}/form/${form.id}`;

    const saveField = (e: React.FormEvent) => {
        e.preventDefault();
        field.transform((d) => ({
            ...d,
            options:
                d.type === 'select'
                    ? d.options
                          .split(',')
                          .map((s) => s.trim())
                          .filter(Boolean)
                    : null,
        }));
        const opts = {
            preserveScroll: true,
            onSuccess: () => {
                field.reset();
                setEditing(null);
            },
        };
        if (editing) field.put(`${base}/fields/${editing.id}`, opts);
        else field.post(`${base}/fields`, opts);
    };

    return (
        <EventLayout
            event={event}
            title="Registration form"
            actions={
                <a href={publicUrl} target="_blank" rel="noreferrer" className="text-sm underline">
                    Open public form ↗
                </a>
            }
        >
            {event.status === 'archived' && (
                <p className="rounded-lg border p-3 text-sm">This event is archived: its registration form is read-only.</p>
            )}
            <fieldset disabled={event.status === 'archived'} className="contents">
                <Section title="Settings">
                    <form
                        className="grid gap-4 md:grid-cols-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            settings.put(base, { preserveScroll: true });
                        }}
                    >
                        <Field
                            label="Form name"
                            id="f_name"
                            value={settings.data.name}
                            error={settings.errors.name}
                            onChange={(v) => settings.setData('name', v)}
                        />
                        <Field label="Status" id="f_status" error={settings.errors.status}>
                            <NativeSelect
                                id="f_status"
                                value={settings.data.status}
                                onChange={(v) => settings.setData('status', v)}
                                options={[
                                    { value: 'active', label: 'Accepting registrations' },
                                    { value: 'closed', label: 'Closed' },
                                ]}
                            />
                        </Field>
                        <Field label="Ticket type issued" id="f_tt" error={settings.errors.ticket_type_id}>
                            <NativeSelect
                                id="f_tt"
                                value={settings.data.ticket_type_id}
                                onChange={(v) => settings.setData('ticket_type_id', v)}
                                options={ticketTypes.map((t) => ({ value: t.id, label: t.name }))}
                                placeholder="First ticket type"
                            />
                        </Field>
                        <Field
                            label="Max group size"
                            id="f_group"
                            type="number"
                            value={settings.data.max_group_size}
                            error={settings.errors.max_group_size}
                            onChange={(v) => settings.setData('max_group_size', Number(v))}
                            hint="1 = individuals only. More = a leader can register a delegation."
                        />
                        <div className="flex flex-col gap-2 md:col-span-2">
                            <CheckboxField
                                id="f_approval"
                                label="Require staff approval before tickets are issued"
                                checked={settings.data.requires_approval}
                                onChange={(v) => settings.setData('requires_approval', v)}
                            />
                            <CheckboxField
                                id="f_wait"
                                label="Waitlist when the seat group is full"
                                checked={settings.data.waitlist_enabled}
                                onChange={(v) => settings.setData('waitlist_enabled', v)}
                            />
                            <CheckboxField
                                id="f_email"
                                label="Email address is required"
                                checked={settings.data.email_required}
                                onChange={(v) => settings.setData('email_required', v)}
                            />
                        </div>
                        <Field
                            label="Privacy notice / consent text (RA 10173)"
                            id="f_consent"
                            className="md:col-span-2"
                            error={settings.errors.consent_text}
                        >
                            <textarea
                                id="f_consent"
                                className="border-input min-h-28 rounded-md border bg-transparent px-3 py-2 text-sm"
                                value={settings.data.consent_text}
                                onChange={(e) => settings.setData('consent_text', e.target.value)}
                            />
                        </Field>
                        <Field
                            label="Consent version"
                            id="f_cv"
                            error={settings.errors.consent_version}
                            value={settings.data.consent_version}
                            onChange={(v) => settings.setData('consent_version', v)}
                            hint="Bump when the text changes; stored with each registration."
                        />
                        <div className="md:col-span-3">
                            <Button disabled={settings.processing}>Save settings</Button>
                        </div>
                    </form>
                </Section>

                <Section
                    title="Custom fields"
                    description="Always collected: first name, last name, mobile number (and email if required). Collect only what you need (data minimization)."
                >
                    <Table head={['Key', 'Label', 'Type', 'Required', 'Sensitive', 'Asked for', '']} empty={form.fields.length === 0}>
                        {form.fields.map((f) => (
                            <tr key={f.id}>
                                <td className="font-mono text-xs">{f.key}</td>
                                <td>{f.label}</td>
                                <td>
                                    {f.type}
                                    {f.options && <span className="text-muted-foreground text-xs"> ({f.options.join(', ')})</span>}
                                </td>
                                <td>{f.is_required ? 'yes' : ''}</td>
                                <td>{f.is_sensitive ? 'yes' : ''}</td>
                                <td>{f.applies_to === 'leader' ? 'leader only' : 'every attendee'}</td>
                                <td className="text-right whitespace-nowrap">
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => {
                                            setEditing(f);
                                            field.setData({
                                                key: f.key,
                                                label: f.label,
                                                type: f.type,
                                                options: (f.options ?? []).join(', '),
                                                is_required: f.is_required,
                                                is_sensitive: f.is_sensitive,
                                                applies_to: f.applies_to,
                                            });
                                        }}
                                    >
                                        Edit
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            confirm(`Remove field ${f.label}?`) && router.delete(`${base}/fields/${f.id}`, { preserveScroll: true })
                                        }
                                    >
                                        Remove
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </Table>
                    <form onSubmit={saveField} className="ems-form bg-muted/40 mt-4 grid gap-3 rounded-lg p-3 md:grid-cols-4">
                        <Field
                            label="Key"
                            id="ff_key"
                            required
                            value={field.data.key}
                            error={field.errors.key}
                            onChange={(v) => field.setData('key', v)}
                            hint="lowercase_with_underscores"
                        />
                        <Field
                            label="Label"
                            id="ff_label"
                            required
                            value={field.data.label}
                            error={field.errors.label}
                            onChange={(v) => field.setData('label', v)}
                        />
                        <Field label="Type" id="ff_type">
                            <NativeSelect
                                id="ff_type"
                                value={field.data.type}
                                onChange={(v) => field.setData('type', v)}
                                options={fieldTypes.map((t) => ({ value: t, label: t }))}
                            />
                        </Field>
                        <Field label="Ask" id="ff_applies">
                            <NativeSelect
                                id="ff_applies"
                                value={field.data.applies_to}
                                onChange={(v) => field.setData('applies_to', v)}
                                options={[
                                    { value: 'each_attendee', label: 'Every attendee' },
                                    { value: 'leader', label: 'Leader only' },
                                ]}
                            />
                        </Field>
                        {field.data.type === 'select' && (
                            <Field
                                label="Options (comma separated)"
                                id="ff_opts"
                                className="md:col-span-2"
                                value={field.data.options}
                                error={field.errors.options}
                                onChange={(v) => field.setData('options', v)}
                            />
                        )}
                        <div className="ems-action flex flex-col gap-2">
                            <CheckboxField
                                id="ff_req"
                                label="Required"
                                checked={field.data.is_required}
                                onChange={(v) => field.setData('is_required', v)}
                            />
                            <CheckboxField
                                id="ff_sens"
                                label="Sensitive (restricted)"
                                checked={field.data.is_sensitive}
                                onChange={(v) => field.setData('is_sensitive', v)}
                            />
                        </div>
                        <div className="ems-action flex items-start gap-2">
                            <Button disabled={field.processing}>{editing ? 'Save field' : 'Add field'}</Button>
                            {editing && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setEditing(null);
                                        field.reset();
                                    }}
                                >
                                    Cancel
                                </Button>
                            )}
                        </div>
                    </form>
                </Section>
            </fieldset>
        </EventLayout>
    );
}
