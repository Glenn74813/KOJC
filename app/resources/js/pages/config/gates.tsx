import ConfigLayout from '@/components/ems/config-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { RowActions, SidePanel } from '@/components/ems/seating-layout';
import { Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Gate {
    id: string;
    code: string;
    name: string;
    gate_type: string;
    description: string | null;
    venues: string[];
}
type GateForm = { code: string; name: string; gate_type: string; description: string };

const typeLabel: Record<string, string> = { entry: 'Entry', exit: 'Exit only', entry_exit: 'Entry + exit', internal_checkpoint: 'Checkpoint inside' };

/** Configuration -> Gates: the list of gates venues assign to their zones. */
export default function Gates({ gates, gateTypes }: { gates: Gate[]; gateTypes: string[] }) {
    const blank: GateForm = { code: '', name: '', gate_type: 'entry', description: '' };
    const form = useForm<GateForm>(blank);
    const [editing, setEditing] = useState<Gate | null>(null);
    const [open, setOpen] = useState(false);

    const start = (g: Gate | null) => {
        setEditing(g);
        form.clearErrors();
        form.setData(g ? { code: g.code, name: g.name, gate_type: g.gate_type, description: g.description ?? '' } : blank);
        setOpen(true);
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/config/gates/${editing.id}`, opts);
        else form.post('/config/gates', opts);
    };
    const remove = (g: Gate) => {
        const msg = g.venues.length
            ? `Delete gate ${g.code}? It is also removed from ${g.venues.join(', ')}, and tickets that show it get another gate of their zone. ` +
              'Gates with scan records or assigned phones cannot be deleted (switch them off instead).'
            : `Delete gate ${g.code} from the gate list?`;
        if (confirm(msg)) router.delete(`/config/gates/${g.id}`, { preserveScroll: true });
    };

    return (
        <ConfigLayout
            title="Gates"
            description={
                <>
                    The list of gates. Venues use only these: in{' '}
                    <Link href="/config/gate-assignments" className="underline">
                        Venues & seating → Gate assignment
                    </Link>{' '}
                    each venue assigns gates from this list to its zones. Renaming a gate here renames it at every venue.
                </>
            }
            actions={<Button onClick={() => start(null)}>+ Add gate</Button>}
        >
            <Table head={['Gate', 'Type', 'Description', 'Assigned at', '']} empty={gates.length === 0}>
                {gates.map((g) => (
                    <tr key={g.id}>
                        <td>
                            <span className="font-mono font-semibold">{g.code}</span> {g.name}
                        </td>
                        <td>{typeLabel[g.gate_type] ?? g.gate_type}</td>
                        <td className="text-muted-foreground">{g.description}</td>
                        <td className="text-sm">
                            {g.venues.length ? g.venues.join(', ') : <span className="text-muted-foreground">not assigned yet</span>}
                        </td>
                        <td>
                            <RowActions onEdit={() => start(g)} onDelete={() => remove(g)} />
                        </td>
                    </tr>
                ))}
            </Table>

            <SidePanel
                open={open}
                onClose={() => setOpen(false)}
                title={editing ? `Edit gate ${editing.code}` : 'Add gate'}
                description="Then assign it to a venue zone in Venues & seating → Gate assignment."
                onSubmit={save}
                submitLabel={editing ? 'Save gate' : 'Add gate'}
                processing={form.processing}
            >
                <div className="grid grid-cols-2 gap-3">
                    <Field
                        label="Code"
                        id="gt_code"
                        required
                        value={form.data.code}
                        error={form.errors.code}
                        onChange={(v) => form.setData('code', v.toUpperCase())}
                        placeholder="G1"
                    />
                    <Field
                        label="Name"
                        id="gt_name"
                        required
                        value={form.data.name}
                        error={form.errors.name}
                        onChange={(v) => form.setData('name', v)}
                        placeholder="Gate 1 – North"
                    />
                </div>
                <Field label="Type" id="gt_type" error={form.errors.gate_type}>
                    <NativeSelect
                        id="gt_type"
                        value={form.data.gate_type}
                        onChange={(v) => form.setData('gate_type', v)}
                        options={gateTypes.map((t) => ({ value: t, label: typeLabel[t] ?? t }))}
                    />
                </Field>
                <Field
                    label="Description"
                    id="gt_desc"
                    value={form.data.description}
                    error={form.errors.description}
                    onChange={(v) => form.setData('description', v)}
                />
            </SidePanel>
        </ConfigLayout>
    );
}
