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

export default function Audit({
    logs,
    filters,
    actions,
}: {
    logs: { data: Log[]; links: { url: string | null; label: string; active: boolean }[] };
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
                {logs.data.map((l) => (
                    <tr key={l.id}>
                        <td className="whitespace-nowrap">{fmtDate(l.created_at, tz)}</td>
                        <td className="font-mono text-xs">{l.action}</td>
                        <td>{l.user?.name ?? (l.device_id ? `device …${l.device_id.slice(-6)}` : 'system')}</td>
                        <td className="text-xs">
                            {l.subject_type} {l.subject_id && <span className="text-muted-foreground font-mono">…{l.subject_id.slice(-6)}</span>}
                        </td>
                        <td className="text-xs">{l.reason}</td>
                        <td className="max-w-96 font-mono text-xs break-all">
                            {l.old_values && <div className="text-red-700">− {JSON.stringify(l.old_values)}</div>}
                            {l.new_values && <div className="text-emerald-700">+ {JSON.stringify(l.new_values)}</div>}
                        </td>
                        <td className="text-xs">{l.origin}</td>
                    </tr>
                ))}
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
