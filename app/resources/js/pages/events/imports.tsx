import EventLayout from '@/components/ems/event-layout';
import { Section, StatusBadge, Table } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { fmtDate, n, useTz } from '@/lib/ems';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';

interface Batch {
    id: string;
    original_filename: string;
    status: string;
    total_rows: number;
    valid_rows: number;
    invalid_rows: number;
    committed_rows: number;
    error: string | null;
    created_at: string;
    report_path: string | null;
}

export default function Imports({
    event,
    batches,
    columns,
    seatGroups,
    ticketTypes,
}: {
    event: { id: string; name: string };
    batches: Batch[];
    columns: string[];
    seatGroups: string[];
    ticketTypes: string[];
}) {
    const tz = useTz();
    const upload = useForm<{ file: File | null }>({ file: null });
    // Changing the key re-creates the file input, so its shown file name clears with the form.
    const [pickerKey, setPickerKey] = useState(0);
    const base = `/events/${event.id}/imports`;

    return (
        <EventLayout
            event={event}
            title="CSV import"
            actions={
                <Button variant="outline" onClick={() => router.reload()}>
                    Refresh
                </Button>
            }
        >
            <Section
                title="Upload attendees"
                description={
                    <>
                        Columns: <code className="text-xs">{columns.join(', ')}</code>. Rows with the same <code>group_ref</code> become one group
                        (first row = leader). Seat group codes: {seatGroups.join(', ') || '—'}. Ticket type codes: {ticketTypes.join(', ') || '—'}.{' '}
                        <a href="/imports/template.csv" className="underline">
                            Download template
                        </a>
                    </>
                }
            >
                <form
                    className="flex flex-wrap items-center gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        upload.post(base, {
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
                        accept=".csv,text/csv"
                        onChange={(e) => upload.setData('file', e.target.files?.[0] ?? null)}
                        className="text-sm"
                    />
                    <Button disabled={!upload.data.file || upload.processing}>Upload & validate</Button>
                    {upload.errors.file && <span className="text-sm text-red-600">{upload.errors.file}</span>}
                </form>
                <p className="text-muted-foreground mt-2 text-xs">
                    Step 1 validates every row and produces a report. Step 2 (Import) registers and tickets only the valid rows.
                </p>
            </Section>
            <Table head={['File', 'Uploaded', 'Status', 'Rows', 'Valid', 'Invalid', 'Imported', '']} empty={batches.length === 0}>
                {batches.map((b) => (
                    <tr key={b.id}>
                        <td>{b.original_filename}</td>
                        <td>{fmtDate(b.created_at, tz)}</td>
                        <td>
                            <StatusBadge status={b.status} />
                            {b.error && <div className="text-xs text-red-600">{b.error}</div>}
                        </td>
                        <td className="tabular-nums">{n(b.total_rows)}</td>
                        <td className="tabular-nums">{n(b.valid_rows)}</td>
                        <td className="text-red-600 tabular-nums">{n(b.invalid_rows)}</td>
                        <td className="tabular-nums">{n(b.committed_rows)}</td>
                        <td className="text-right whitespace-nowrap">
                            {b.report_path && (
                                <a className="mr-3 text-xs underline" href={`${base}/${b.id}/report`}>
                                    Validation report
                                </a>
                            )}
                            {b.status === 'committed' && (
                                <a className="mr-3 text-xs underline" href={`${base}/${b.id}/report?which=commit`}>
                                    Import results
                                </a>
                            )}
                            {b.status === 'validated' && b.valid_rows > 0 && (
                                <Button
                                    size="sm"
                                    onClick={() => confirm(`Import ${b.valid_rows} valid rows?`) && router.post(`${base}/${b.id}/commit`)}
                                >
                                    Import {n(b.valid_rows)} rows
                                </Button>
                            )}
                        </td>
                    </tr>
                ))}
            </Table>
        </EventLayout>
    );
}
