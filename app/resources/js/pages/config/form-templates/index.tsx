import ConfigLayout from '@/components/ems/config-layout';
import { Field } from '@/components/ems/field';
import { RowActions } from '@/components/ems/seating-layout';
import { Section, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { Link, router, useForm } from '@inertiajs/react';

interface Template {
    id: string;
    name: string;
    max_group_size: number;
    requires_approval: boolean;
    fields_count: number;
    events: number;
}

export default function FormTemplates({ templates }: { templates: Template[] }) {
    const form = useForm({ name: '' });
    const remove = (t: Template) => {
        const used = t.events
            ? ` ${t.events} event(s) used it; they keep their own copy of the form, so their registration pages do not change.`
            : '';
        if (confirm(`Delete the form template "${t.name}"?${used}`)) router.delete(`/config/forms/${t.id}`, { preserveScroll: true });
    };
    return (
        <ConfigLayout
            title="Registration forms"
            description="Reusable registration forms: privacy notice, settings and custom questions. An event copies one on its Registration form tab (or when it is created) and can still adjust its own copy."
        >
            <Section title="New form template">
                <form
                    className="ems-form grid gap-3 md:grid-cols-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/config/forms');
                    }}
                >
                    <Field
                        label="Name"
                        id="ft_name"
                        required
                        value={form.data.name}
                        error={form.errors.name}
                        onChange={(v) => form.setData('name', v)}
                        placeholder="Standard registration"
                    />
                    <div className="ems-action">
                        <Button disabled={form.processing}>Create template</Button>
                    </div>
                </form>
            </Section>
            <Table head={['Template', 'Questions', 'Group size', 'Approval', 'Used by events', '']} empty={templates.length === 0}>
                {templates.map((t) => (
                    <tr key={t.id}>
                        <td>
                            <Link href={`/config/forms/${t.id}`} className="font-medium underline-offset-4 hover:underline">
                                {t.name}
                            </Link>
                        </td>
                        <td className="tabular-nums">{t.fields_count}</td>
                        <td className="tabular-nums">{t.max_group_size}</td>
                        <td>{t.requires_approval ? 'Required' : 'Not required'}</td>
                        <td className="tabular-nums">{t.events}</td>
                        <td>
                            <RowActions onEdit={() => router.visit(`/config/forms/${t.id}`)} onDelete={() => remove(t)} />
                        </td>
                    </tr>
                ))}
            </Table>
        </ConfigLayout>
    );
}
