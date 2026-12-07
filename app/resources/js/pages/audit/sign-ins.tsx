import { PageShell } from '@/components/ems/event-layout';
import { NativeSelect } from '@/components/ems/field';
import { Section, StatCard, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fmtDate, n, useTz } from '@/lib/ems';
import { router } from '@inertiajs/react';
import { Download } from 'lucide-react';

interface Row {
    id: string;
    at: string;
    action: string;
    result: string;
    user_id: string | null;
    person: string | null;
    email: string | null;
    account: string | null;
    ip: string | null;
    browser: string;
    reason: string | null;
    new_browser: boolean;
}
interface Filters {
    user: string | null;
    result: string | null;
    ip: string | null;
    from: string | null;
    to: string | null;
}
interface Props {
    rows: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] };
    filters: Filters;
    users: { id: string; name: string }[];
    counts: { success: number; failed: number; lockout: number; people: number };
    watch: {
        ips: { ip: string; failures: number; last_at: string }[];
        accounts: { user_id: string; name: string; failures: number; last_at: string }[];
    };
}

const RESULT_STYLE: Record<string, string> = {
    'auth.login': 'bg-emerald-100 text-emerald-900',
    'auth.login_failed': 'bg-red-100 text-red-900',
    'auth.lockout': 'bg-red-600 text-white',
    'auth.logout': 'bg-slate-100 text-slate-700',
    'auth.password_reset': 'bg-amber-100 text-amber-900',
};

/** The login trail: who signed in, from where, failed attempts, lockouts, and what deserves a look. */
export default function SignIns({ rows, filters, users, counts, watch }: Props) {
    const tz = useTz();
    const apply = (change: Partial<Filters>) => {
        const next = { ...filters, ...change };
        router.get('/sign-ins', Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, preserveScroll: true });
    };
    const query = new URLSearchParams(Object.entries(filters).filter(([, v]) => v) as [string, string][]).toString();
    const needsLook = watch.ips.length + watch.accounts.length;

    return (
        <PageShell title="Sign-ins" breadcrumbs={[{ title: 'Sign-ins', href: '/sign-ins' }]}>
            <p className="text-muted-foreground text-sm">
                Every sign-in to the admin site, failed attempt, lockout, sign-out and password reset, with the IP address and browser. Counts are for
                the last 24 hours.
            </p>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    label="Sign-ins (24 h)"
                    value={n(counts.success)}
                    sub={`${n(counts.people)} ${counts.people === 1 ? 'person' : 'people'}`}
                />
                <StatCard label="Failed attempts (24 h)" value={n(counts.failed)} tone={counts.failed ? 'warn' : undefined} />
                <StatCard label="Lockouts (24 h)" value={n(counts.lockout)} tone={counts.lockout ? 'bad' : undefined} />
                <StatCard
                    label="Needs a look"
                    value={n(needsLook)}
                    tone={needsLook ? 'bad' : 'good'}
                    sub={needsLook ? 'addresses or accounts with repeated failures' : 'no repeated failures'}
                />
            </div>

            {needsLook > 0 && (
                <Section
                    title="Needs a look"
                    description="Repeated failed sign-ins in the last 24 hours: 5 or more from one address, or 3 or more on one account. Someone may be guessing passwords."
                >
                    <div className="grid gap-4 md:grid-cols-2">
                        {watch.ips.length > 0 && (
                            <Table head={['IP address', 'Failed', 'Last', '']}>
                                {watch.ips.map((w) => (
                                    <tr key={w.ip}>
                                        <td className="font-mono">{w.ip}</td>
                                        <td className="font-semibold text-red-700">{n(w.failures)}</td>
                                        <td>{fmtDate(w.last_at, tz)}</td>
                                        <td className="text-right">
                                            <Button size="sm" variant="outline" onClick={() => apply({ ip: w.ip, user: null, result: null })}>
                                                Show
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </Table>
                        )}
                        {watch.accounts.length > 0 && (
                            <Table head={['Account', 'Failed', 'Last', '']}>
                                {watch.accounts.map((w) => (
                                    <tr key={w.user_id}>
                                        <td>{w.name}</td>
                                        <td className="font-semibold text-red-700">{n(w.failures)}</td>
                                        <td>{fmtDate(w.last_at, tz)}</td>
                                        <td className="text-right">
                                            <Button size="sm" variant="outline" onClick={() => apply({ user: w.user_id, ip: null, result: null })}>
                                                Show
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </Table>
                        )}
                    </div>
                </Section>
            )}

            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-1.5">
                    <Label htmlFor="f_user">Person</Label>
                    <NativeSelect
                        id="f_user"
                        className="w-52"
                        value={filters.user}
                        onChange={(v) => apply({ user: v || null })}
                        options={[{ value: '', label: 'Everyone' }, ...users.map((u) => ({ value: u.id, label: u.name }))]}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="f_result">Result</Label>
                    <NativeSelect
                        id="f_result"
                        className="w-44"
                        value={filters.result}
                        onChange={(v) => apply({ result: v || null })}
                        options={[
                            { value: '', label: 'All' },
                            { value: 'success', label: 'Signed in' },
                            { value: 'failed', label: 'Failed' },
                            { value: 'lockout', label: 'Locked out' },
                            { value: 'signout', label: 'Signed out' },
                            { value: 'reset', label: 'Password reset' },
                        ]}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="f_ip">IP address</Label>
                    <Input
                        id="f_ip"
                        className="w-40"
                        defaultValue={filters.ip ?? ''}
                        placeholder="any"
                        onKeyDown={(e) => e.key === 'Enter' && apply({ ip: (e.target as HTMLInputElement).value.trim() || null })}
                        onBlur={(e) => e.target.value.trim() !== (filters.ip ?? '') && apply({ ip: e.target.value.trim() || null })}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="f_from">From</Label>
                    <Input
                        id="f_from"
                        type="date"
                        className="w-40"
                        value={filters.from ?? ''}
                        onChange={(e) => apply({ from: e.target.value || null })}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="f_to">To</Label>
                    <Input id="f_to" type="date" className="w-40" value={filters.to ?? ''} onChange={(e) => apply({ to: e.target.value || null })} />
                </div>
                {Object.values(filters).some(Boolean) && (
                    <Button variant="ghost" onClick={() => router.get('/sign-ins')}>
                        Clear filters
                    </Button>
                )}
                <Button variant="outline" className="ml-auto" asChild>
                    <a href={`/sign-ins/export${query ? `?${query}` : ''}`}>
                        <Download className="size-4" /> Download CSV
                    </a>
                </Button>
            </div>

            <Table head={['When', 'Result', 'Person', 'IP address', 'Browser / device', 'Details']} empty={rows.data.length === 0}>
                {rows.data.map((r) => (
                    <tr key={r.id} className="align-top">
                        <td className="whitespace-nowrap">{fmtDate(r.at, tz)}</td>
                        <td>
                            <span className={`rounded px-1.5 py-0.5 text-xs whitespace-nowrap ${RESULT_STYLE[r.action] ?? 'bg-slate-100'}`}>
                                {r.result}
                            </span>
                        </td>
                        <td>
                            {r.person ? (
                                <button className="text-left underline-offset-2 hover:underline" onClick={() => apply({ user: r.user_id, ip: null })}>
                                    {r.person}
                                    {r.email && <span className="text-muted-foreground block text-xs">{r.email}</span>}
                                </button>
                            ) : (
                                <span className="text-muted-foreground">{r.account ? `unknown account: ${r.account}` : '—'}</span>
                            )}
                        </td>
                        <td>
                            {r.ip ? (
                                <button
                                    className="font-mono text-xs underline-offset-2 hover:underline"
                                    onClick={() => apply({ ip: r.ip, user: null })}
                                >
                                    {r.ip}
                                </button>
                            ) : (
                                '—'
                            )}
                        </td>
                        <td className="text-sm">
                            {r.browser || '—'}
                            {r.new_browser && (
                                <span
                                    className="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900"
                                    title="First sign-in from this browser or device"
                                >
                                    new for this person
                                </span>
                            )}
                        </td>
                        <td className="text-sm">{r.reason}</td>
                    </tr>
                ))}
            </Table>
            <div className="flex flex-wrap gap-1">
                {rows.links.map((l, i) => (
                    <Button
                        key={i}
                        size="sm"
                        variant={l.active ? 'default' : 'ghost'}
                        disabled={!l.url}
                        onClick={() => l.url && router.get(l.url, {}, { preserveState: true })}
                    >
                        <span dangerouslySetInnerHTML={{ __html: l.label }} />
                    </Button>
                ))}
            </div>
        </PageShell>
    );
}
