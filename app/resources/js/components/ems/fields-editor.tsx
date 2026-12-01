import { CheckboxField, Field, NativeSelect } from '@/components/ems/field';
import { Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

export interface FormFieldRow {
    id: string;
    key: string;
    label: string;
    type: string;
    options: string[] | null;
    is_required: boolean;
    is_sensitive: boolean;
    applies_to: string;
}

/**
 * Custom questions of a registration form. Used by an event's form and by form templates
 * (Configuration -> Registration forms); `base` is the URL that owns `/fields`.
 */
export function FieldsEditor({ fields, fieldTypes, base }: { fields: FormFieldRow[]; fieldTypes: string[]; base: string }) {
    const [editing, setEditing] = useState<FormFieldRow | null>(null);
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
        <Section
            title="Custom fields"
            description="Always collected: first name, last name, mobile number (and email if required). Collect only what you need (data minimization)."
        >
            <Table head={['Key', 'Label', 'Type', 'Required', 'Sensitive', 'Asked for', '']} empty={fields.length === 0}>
                {fields.map((f) => (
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
                    <CheckboxField id="ff_req" label="Required" checked={field.data.is_required} onChange={(v) => field.setData('is_required', v)} />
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
    );
}
