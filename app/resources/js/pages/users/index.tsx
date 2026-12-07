import ConfigLayout from '@/components/ems/config-layout';
import { Field, NativeSelect } from '@/components/ems/field';
import { RowActions } from '@/components/ems/seating-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, useCan, useTz } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useState } from 'react';

interface U {
    id: string;
    name: string;
    email: string;
    phone: string | null;
    status: string;
    last_login_at: string | null;
    roles: string[];
    has_pin: boolean;
}

export default function Users({ users, roles }: { users: U[]; roles: string[] }) {
    const tz = useTz();
    const can = useCan();
    const [editing, setEditing] = useState<U | null>(null);
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '', email: '', phone: '', status: 'active', roles: [] as string[], password: '', scanner_pin: '' });

    const start = (u: U | null) => {
        setEditing(u);
        setOpen(true);
        form.clearErrors();
        form.setData(
            u
                ? { name: u.name, email: u.email, phone: u.phone ?? '', status: u.status, roles: u.roles, password: '', scanner_pin: '' }
                : { name: '', email: '', phone: '', status: 'active', roles: [], password: '', scanner_pin: '' },
        );
    };
    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (editing) form.put(`/config/users/${editing.id}`, opts);
        else form.post('/config/users', opts);
    };

    return (
        <ConfigLayout
            title="Users"
            description="Staff accounts, their roles and scanner override PINs."
            actions={<Button onClick={() => start(null)}>New user</Button>}
        >
            {open && (
                <Section title={editing ? `Edit ${editing.name}` : 'New staff account'}>
                    <form onSubmit={submit} className="grid gap-4 md:grid-cols-3">
                        <Field
                            label="Name"
                            id="u_name"
                            required
                            value={form.data.name}
                            error={form.errors.name}
                            onChange={(v) => form.setData('name', v)}
                        />
                        <Field
                            label="Email (login)"
                            id="u_email"
                            required
                            value={form.data.email}
                            error={form.errors.email}
                            onChange={(v) => form.setData('email', v)}
                        />
                        <Field
                            label="Phone"
                            id="u_phone"
                            value={form.data.phone}
                            error={form.errors.phone}
                            onChange={(v) => form.setData('phone', v)}
                        />
                        <Field
                            label={editing ? 'New password (leave blank to keep)' : 'Password'}
                            id="u_pw"
                            type="password"
                            value={form.data.password}
                            error={form.errors.password}
                            onChange={(v) => form.setData('password', v)}
                        />
                        <Field label="Status" id="u_status">
                            <NativeSelect
                                id="u_status"
                                value={form.data.status}
                                onChange={(v) => form.setData('status', v)}
                                options={[
                                    { value: 'active', label: 'Active' },
                                    { value: 'disabled', label: 'Disabled (cannot log in)' },
                                ]}
                            />
                        </Field>
                        <Field
                            label="Scanner override PIN (6–12 digits; 8+ recommended)"
                            id="u_pin"
                            type="password"
                            value={form.data.scanner_pin}
                            error={form.errors.scanner_pin}
                            onChange={(v) => form.setData('scanner_pin', v)}
                            hint={
                                editing?.has_pin
                                    ? 'A PIN is set. Enter a new one to change it.'
                                    : 'Gate Supervisors need a PIN to authorize overrides offline.'
                            }
                        />
                        <fieldset className="md:col-span-3">
                            <legend className="mb-1 text-sm font-medium">Roles</legend>
                            <div className="flex flex-wrap gap-4">
                                {roles.map((r) => (
                                    <label key={r} className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={form.data.roles.includes(r)}
                                            onChange={(e) =>
                                                form.setData(
                                                    'roles',
                                                    e.target.checked ? [...form.data.roles, r] : form.data.roles.filter((x) => x !== r),
                                                )
                                            }
                                        />
                                        {r}
                                    </label>
                                ))}
                            </div>
                            {Object.entries(form.errors)
                                .filter(([k]) => k === 'roles' || k.startsWith('roles.'))
                                .map(([k, m]) => (
                                    <p key={k} className="text-sm text-red-600">
                                        {m}
                                    </p>
                                ))}
                        </fieldset>
                        <div className="flex gap-2 md:col-span-3">
                            <Button disabled={form.processing}>Save</Button>
                            <Button type="button" variant="ghost" onClick={() => setOpen(false)}>
                                Cancel
                            </Button>
                        </div>
                    </form>
                </Section>
            )}
            <Table head={['Name', 'Email', 'Roles', 'PIN', 'Status', 'Last login', '']}>
                {users.map((u) => (
                    <tr key={u.id}>
                        <td className="font-medium">{u.name}</td>
                        <td>{u.email}</td>
                        <td className="text-xs">{u.roles.join(', ')}</td>
                        <td>{u.has_pin ? '✓' : ''}</td>
                        <td>
                            <StatusBadge status={u.status} />
                        </td>
                        <td>{fmtDate(u.last_login_at, tz)}</td>
                        <td>
                            <RowActions
                                onEdit={() => start(u)}
                                onDelete={() =>
                                    confirm(
                                        `Delete ${u.name}? Only accounts that never did anything can be deleted; otherwise set the status to Inactive.`,
                                    ) && router.delete(`/config/users/${u.id}`, { preserveScroll: true })
                                }
                            >
                                {can('audit.view') && (
                                    <Button
                                        size="icon"
                                        variant="ghost"
                                        className="size-8"
                                        asChild
                                        title="Sign-in history"
                                        aria-label="Sign-in history"
                                    >
                                        <a href={`/sign-ins?user=${u.id}`}>
                                            <History className="size-4" />
                                        </a>
                                    </Button>
                                )}
                            </RowActions>
                        </td>
                    </tr>
                ))}
            </Table>
        </ConfigLayout>
    );
}
