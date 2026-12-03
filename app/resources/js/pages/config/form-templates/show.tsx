import ConfigLayout from '@/components/ems/config-layout';
import { CheckboxField, Field } from '@/components/ems/field';
import { FieldsEditor, type FormFieldRow } from '@/components/ems/fields-editor';
import { Section } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { Link, router, useForm } from '@inertiajs/react';

interface Props {
    template: {
        id: string;
        name: string;
        requires_approval: boolean;
        waitlist_enabled: boolean;
        email_required: boolean;
        selfie_required: boolean;
        max_group_size: number;
        consent_text: string;
        consent_version: string;
        fields: FormFieldRow[];
    };
    fieldTypes: string[];
    events: { id: string; name: string }[];
}

export default function FormTemplateShow({ template: t, fieldTypes, events }: Props) {
    const base = `/config/forms/${t.id}`;
    const settings = useForm({
        name: t.name,
        requires_approval: t.requires_approval,
        waitlist_enabled: t.waitlist_enabled,
        email_required: t.email_required,
        selfie_required: t.selfie_required,
        max_group_size: t.max_group_size,
        consent_text: t.consent_text,
        consent_version: t.consent_version,
    });

    return (
        <ConfigLayout
            title={t.name}
            description={
                <>
                    Registration form template. Events copy it; changes here don't affect events that already copied it.{' '}
                    <Link href="/config/forms" className="underline">
                        All templates
                    </Link>
                    {events.length > 0 && <> · Copied into: {events.map((e) => e.name).join(', ')}</>}
                </>
            }
            actions={
                <Button
                    variant="destructive"
                    size="sm"
                    onClick={() => confirm(`Delete template "${t.name}"? Events keep their own copies.`) && router.delete(base)}
                >
                    Delete template
                </Button>
            }
        >
            <Section title="Settings">
                <form
                    className="ems-form grid gap-4 md:grid-cols-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        settings.put(base, { preserveScroll: true, onSuccess: () => settings.setDefaults() });
                    }}
                >
                    <Field
                        label="Template name"
                        id="t_name"
                        required
                        value={settings.data.name}
                        error={settings.errors.name}
                        onChange={(v) => settings.setData('name', v)}
                    />
                    <Field
                        label="Max group size"
                        id="t_group"
                        type="number"
                        value={settings.data.max_group_size}
                        error={settings.errors.max_group_size}
                        onChange={(v) => settings.setData('max_group_size', Number(v))}
                        hint="1 = individuals only. More = a leader can register a delegation."
                    />
                    <div className="ems-action flex flex-col gap-2">
                        <CheckboxField
                            id="t_approval"
                            label="Require staff approval"
                            checked={settings.data.requires_approval}
                            onChange={(v) => settings.setData('requires_approval', v)}
                        />
                        <CheckboxField
                            id="t_wait"
                            label="Waitlist when full"
                            checked={settings.data.waitlist_enabled}
                            onChange={(v) => settings.setData('waitlist_enabled', v)}
                        />
                        <CheckboxField
                            id="t_email"
                            label="Email required"
                            checked={settings.data.email_required}
                            onChange={(v) => settings.setData('email_required', v)}
                        />
                        <CheckboxField
                            id="t_selfie"
                            label="Ask for a selfie"
                            checked={settings.data.selfie_required}
                            onChange={(v) => settings.setData('selfie_required', v)}
                        />
                    </div>
                    <Field
                        label="Privacy notice / consent text (RA 10173)"
                        id="t_consent"
                        className="md:col-span-2"
                        error={settings.errors.consent_text}
                    >
                        <textarea
                            id="t_consent"
                            className="border-input min-h-28 rounded-md border bg-transparent px-3 py-2 text-sm"
                            value={settings.data.consent_text}
                            onChange={(e) => settings.setData('consent_text', e.target.value)}
                        />
                    </Field>
                    <Field
                        label="Consent version"
                        id="t_cv"
                        value={settings.data.consent_version}
                        error={settings.errors.consent_version}
                        onChange={(v) => settings.setData('consent_version', v)}
                    />
                    <div className="md:col-span-3">
                        <Button disabled={settings.processing || !settings.isDirty}>Save settings</Button>
                    </div>
                </form>
            </Section>
            <FieldsEditor fields={t.fields} fieldTypes={fieldTypes} base={base} />
        </ConfigLayout>
    );
}
