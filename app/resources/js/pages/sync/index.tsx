import ConfigLayout from '@/components/ems/config-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, useTz } from '@/lib/ems';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Run {
    id: string;
    event_id: string | null;
    direction: string;
    mode: string;
    status: string;
    counts: Record<string, number> | null;
    error: string | null;
    started_at: string;
}

export default function Sync({
    origin,
    cloudUrl,
    configured,
    events,
    runs,
}: {
    origin: string;
    cloudUrl: string | null;
    configured: boolean;
    events: { id: string; name: string; slug: string }[];
    runs: Run[];
}) {
    const tz = useTz();
    const upload = useForm<{ file: File | null }>({ file: null });
    // Changing the key re-creates the file input, so its shown file name clears with the form.
    const [pickerKey, setPickerKey] = useState(0);
    return (
        <ConfigLayout title="Cloud ↔ on-site sync">
            <Section
                title="This server"
                description="Before the event the cloud is the master; during the event the on-site servers are; after the event, on-site data is pushed back to the cloud."
            >
                <dl className="grid gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <dt className="text-muted-foreground text-xs">Origin</dt>
                        <dd className="font-mono">{origin}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Cloud URL (for pull/push)</dt>
                        <dd className="font-mono">{cloudUrl ?? 'not set'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Sync secret</dt>
                        <dd>{configured ? 'configured' : <span className="text-red-600">EMS_SYNC_SECRET missing</span>}</dd>
                    </div>
                </dl>
                <p className="text-muted-foreground mt-3 text-xs">
                    Over the network: <code>php artisan ems:sync pull &lt;event&gt;</code> (on-site, before) and{' '}
                    <code>php artisan ems:sync push &lt;event&gt;</code> (on-site, after). Without internet, use the bundle files below on a USB
                    stick.
                </p>
            </Section>
            <div className="grid gap-4 lg:grid-cols-2">
                <Section
                    title="Export bundle (download)"
                    description="Encrypted, signed bundle (.kems) of everything for one event; only a server with the same EMS_SYNC_SECRET can open it. No private keys."
                >
                    <ul className="space-y-2">
                        {events.map((e) => (
                            <li key={e.id} className="flex items-center justify-between gap-2 text-sm">
                                {e.name}
                                <Button asChild size="sm" variant="outline">
                                    <a href={`/config/sync/export/${e.id}`}>Download</a>
                                </Button>
                            </li>
                        ))}
                    </ul>
                </Section>
                <Section
                    title="Import bundle"
                    description="Imports a bundle produced by the other side. Safe to repeat: existing rows are only replaced by newer versions."
                >
                    <form
                        className="flex flex-wrap items-center gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            upload.post('/config/sync/import', {
                                forceFormData: true,
                                onSuccess: () => {
                                    upload.reset();
                                    setPickerKey((k) => k + 1);
                                },
                            });
                        }}
                    >
                        <input
                            key={pickerKey}
                            type="file"
                            accept=".gz,.json"
                            onChange={(e) => upload.setData('file', e.target.files?.[0] ?? null)}
                            className="text-sm"
                        />
                        <Button disabled={!upload.data.file || upload.processing}>{upload.processing ? 'Importing…' : 'Import'}</Button>
                        {upload.errors.file && <span className="text-sm text-red-600">{upload.errors.file}</span>}
                    </form>
                </Section>
            </div>
            <Section title="Recent sync runs">
                <Table head={['Started', 'Direction', 'Mode', 'Status', 'Changed rows']} empty={runs.length === 0}>
                    {runs.map((r) => (
                        <tr key={r.id}>
                            <td>{fmtDate(r.started_at, tz)}</td>
                            <td>{r.direction.replaceAll('_', ' ')}</td>
                            <td>{r.mode.replaceAll('_', ' ')}</td>
                            <td>
                                <StatusBadge status={r.status} />
                                {r.error && <div className="text-xs text-red-600">{r.error}</div>}
                            </td>
                            <td className="text-xs">
                                {r.counts
                                    ? Object.entries(r.counts)
                                          .filter(([, v]) => v)
                                          .map(([k, v]) => `${k} ${v}`)
                                          .join(', ') || 'nothing new'
                                    : ''}
                            </td>
                        </tr>
                    ))}
                </Table>
            </Section>
        </ConfigLayout>
    );
}
