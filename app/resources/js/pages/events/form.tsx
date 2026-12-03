import EventLayout from '@/components/ems/event-layout';
import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { FieldsEditor, type FormFieldRow } from '@/components/ems/fields-editor';
import { Section } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    event: { id: string; name: string; slug: string; status: string };
    form: {
        id: string;
        name: string;
        status: string;
        requires_approval: boolean;
        waitlist_enabled: boolean;
        email_required: boolean;
        selfie_required: boolean;
        max_group_size: number;
        consent_text: string;
        consent_version: string;
        fields: FormFieldRow[];
    };
    onlineZones: { id: string; code: string; name: string; capacity: number; allocated_count: number }[];
    fieldTypes: string[];
    publicUrl: string;
    templates: { id: string; name: string }[];
    currentTemplate: { id: string; name: string } | null;
    hasRegistrations: boolean;
}

export default function RegistrationFormPage({
    event,
    form,
    onlineZones,
    fieldTypes,
    publicUrl,
    templates,
    currentTemplate,
    hasRegistrations,
}: Props) {
    const settings = useForm({
        name: form.name,
        status: form.status,
        requires_approval: form.requires_approval,
        waitlist_enabled: form.waitlist_enabled,
        email_required: form.email_required,
        selfie_required: form.selfie_required,
        max_group_size: form.max_group_size,
        consent_text: form.consent_text,
        consent_version: form.consent_version,
    });
    const base = `/events/${event.id}/form/${form.id}`;
    const [templateId, setTemplateId] = useState(currentTemplate?.id ?? '');
    const applyTemplate = () => {
        const t = templates.find((x) => x.id === templateId);
        if (!t) return;
        const warn = hasRegistrations ? '\n\nPeople have already registered: their answers are kept, but the questions change.' : '';
        if (confirm(`Replace this event's form with the "${t.name}" template?${warn}`)) {
            router.post(`/events/${event.id}/form/template`, { form_template_id: t.id }, { preserveScroll: true });
        }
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
                <Section
                    title="Start from a form template"
                    description={
                        <>
                            Copy a pre-made form (settings, privacy notice, questions) from{' '}
                            <a href="/config/forms" className="underline">
                                Configuration → Registration forms
                            </a>
                            . This event keeps its own copy, so you can still change it below.
                            {currentTemplate && (
                                <>
                                    {' '}
                                    Currently based on <strong>{currentTemplate.name}</strong>.
                                </>
                            )}
                        </>
                    }
                >
                    {templates.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            No templates yet.{' '}
                            <a href="/config/forms" className="underline">
                                Create one
                            </a>
                            .
                        </p>
                    ) : (
                        <div className="flex flex-wrap items-center gap-2">
                            <NativeSelect
                                id="f_template"
                                className="w-72"
                                value={templateId}
                                onChange={setTemplateId}
                                options={templates.map((t) => ({ value: t.id, label: t.name }))}
                                placeholder="Choose a template…"
                            />
                            <Button variant="outline" disabled={!templateId} onClick={applyTemplate}>
                                Copy into this event
                            </Button>
                        </div>
                    )}
                </Section>
                <Section title="Settings">
                    <form
                        className="grid gap-4 md:grid-cols-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            settings.put(base, { preserveScroll: true, onSuccess: () => settings.setDefaults() });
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
                        <div className="grid gap-1.5 text-sm">
                            <span className="font-medium">Zones attendees can choose</span>
                            <span>
                                {onlineZones.length ? (
                                    onlineZones.map((z) => z.name).join(', ')
                                ) : (
                                    <span className="text-amber-700">none — no one can register online</span>
                                )}
                            </span>
                            <a href={`/events/${event.id}/setup`} className="text-muted-foreground text-xs underline">
                                Change on the Seating tab (Online registration per zone)
                            </a>
                        </div>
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
                                label="Waitlist when the zone is full"
                                checked={settings.data.waitlist_enabled}
                                onChange={(v) => settings.setData('waitlist_enabled', v)}
                            />
                            <CheckboxField
                                id="f_email"
                                label="Email address is required"
                                checked={settings.data.email_required}
                                onChange={(v) => settings.setData('email_required', v)}
                            />
                            <CheckboxField
                                id="f_selfie"
                                label="Ask for a selfie (the person registering must take one)"
                                checked={settings.data.selfie_required}
                                onChange={(v) => settings.setData('selfie_required', v)}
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

                <FieldsEditor fields={form.fields} fieldTypes={fieldTypes} base={base} />
            </fieldset>
        </EventLayout>
    );
}
