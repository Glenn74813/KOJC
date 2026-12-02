import { PageShell } from '@/components/ems/event-layout';
import { Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, useTz } from '@/lib/ems';
import { router } from '@inertiajs/react';

interface Log {
    id: string;
    action: string;
    subject_type: string | null;
    subject_id: string | null;
    reason: string | null;
    old_values: Record<string, unknown> | null;
    new_values: Record<string, unknown> | null;
    origin: string;
    ip: string | null;
    created_at: string;
    user: { name: string } | null;
    device_id: string | null;
}

interface Change {
    label: string;
    from: string | null;
    to: string | null;
}
interface Described {
    summary: string;
    subject: string | null;
    changes: Change[];
}

/** One change in plain words: "Status: active → inactive", "Capacity: 5,000" (new) or "Name: X (removed)". */
function ChangeLine({ c }: { c: Change }) {
    return (
        <div>
            <span className="text-muted-foreground">{c.label}: </span>
            {c.from !== null && c.to !== null ? (
                <>
                    <span className="text-red-700 line-through decoration-red-700/40 dark:text-red-400">{c.from}</span>
                    <span className="text-muted-foreground"> → </span>
                    <span className="font-medium text-emerald-700 dark:text-emerald-400">{c.to}</span>
                </>
            ) : c.to !== null ? (
                <span className="font-medium">{c.to}</span>
            ) : (
                <span className="text-red-700 dark:text-red-400">{c.from} (removed)</span>
            )}
        </div>
    );
}

export default function Audit({
    logs,
    described,
    filters,
    actions,
}: {
    logs: { data: Log[]; links: { url: string | null; label: string; active: boolean }[] };
    described: Record<string, Described>;
    filters: { action: string | null };
    actions: string[];
}) {
    const tz = useTz();
    return (
        <PageShell title="Audit log" breadcrumbs={[{ title: 'Audit log', href: '/audit' }]}>
            <p className="text-muted-foreground text-sm">
                Append-only record of sensitive actions: enrollments, gate changes, overrides, exports and personal-data access.
            </p>
            <div className="flex flex-wrap gap-1">
                {['', ...actions].map((a) => (
                    <Button
                        key={a || 'all'}
                        size="sm"
                        variant={(filters.action ?? '') === a ? 'default' : 'outline'}
                        onClick={() => router.get('/audit', a ? { action: a } : {}, { preserveState: true })}
                    >
                        {a || 'all'}
                    </Button>
                ))}
            </div>
            <Table head={['When', 'Action', 'By', 'Subject', 'Reason', 'Details', 'Origin']} empty={logs.data.length === 0}>
                {logs.data.map((l) => {
                    const d = described[l.id];
                    return (
                        <tr key={l.id} className="align-top">
                            <td className="whitespace-nowrap">{fmtDate(l.created_at, tz)}</td>
                            <td>
                                <div>{d?.summary ?? l.action}</div>
                                <div className="text-muted-foreground font-mono text-[11px]">{l.action}</div>
                            </td>
                            <td>{l.user?.name ?? (l.device_id ? `device …${l.device_id.slice(-6)}` : 'system')}</td>
                            <td className="text-sm">{d?.subject ?? l.subject_type}</td>
                            <td className="text-sm">{l.reason}</td>
                            <td className="max-w-md text-sm">
                                {d?.changes.map((c, i) => <ChangeLine key={i} c={c} />)}
                                {(l.old_values || l.new_values) && (
                                    <details className="mt-1">
                                        <summary className="text-muted-foreground cursor-pointer text-xs select-none">raw</summary>
                                        <div className="font-mono text-xs break-all">
                                            {l.old_values && <div className="text-red-700">− {JSON.stringify(l.old_values)}</div>}
                                            {l.new_values && <div className="text-emerald-700">+ {JSON.stringify(l.new_values)}</div>}
                                        </div>
                                    </details>
                                )}
                            </td>
                            <td className="text-xs">{l.origin}</td>
                        </tr>
                    );
                })}
            </Table>
            <div className="flex flex-wrap gap-1">
                {logs.links.map((l, i) => (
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
