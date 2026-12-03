import PublicLayout from '@/components/ems/public-layout';

interface Props {
    event: { name: string; slug: string; starts_at: string };
    reference: string;
    status: string;
    /** group registrations: everyone the one group ticket admits */
    group: { name: string; seat: string | null }[] | null;
    tickets: {
        name: string;
        url: string;
        gate: string | null;
        seat: string | null;
        sent_to: { channel: 'email' | 'sms'; destination_masked: string } | null;
    }[];
}

export default function Done({ event, reference, status, group, tickets }: Props) {
    const destinations = [...new Set(tickets.map((t) => t.sent_to?.destination_masked).filter(Boolean))];

    return (
        <PublicLayout title="Registered">
            <h1 className="text-2xl font-bold">
                {status === 'approved' ? "You're registered!" : status === 'waitlisted' ? "You're on the waitlist" : 'Registration received'}
            </h1>
            <p className="mt-2">
                {event.name} — reference <span className="font-mono font-semibold">{reference}</span>
            </p>
            {status === 'approved' && (
                <>
                    <p className="mt-4">
                        {destinations.length > 0 ? (
                            <>
                                Your ticket(s) are also being sent to <strong>{destinations.join(', ')}</strong>.{' '}
                            </>
                        ) : (
                            <>We have no email or phone number to send your ticket(s) to, so save them now. </>
                        )}
                        Open each ticket and take a screenshot — mobile data may not work inside the arena.
                    </p>
                    <ul className="mt-4 space-y-2">
                        {tickets.map((t) => (
                            <li key={t.url}>
                                <a href={t.url} className="block rounded-lg border bg-white p-3 underline-offset-4 hover:underline">
                                    <span className="font-medium">
                                        {group ? `Group ticket (${group.length} people) →` : `Ticket for ${t.name} →`}
                                    </span>
                                    {t.seat && <span className="block text-sm font-semibold">Seat {t.seat}</span>}
                                    {t.gate && <span className="block text-sm text-neutral-600">Enter at gate {t.gate}</span>}
                                </a>
                            </li>
                        ))}
                    </ul>
                    {group && (
                        <div className="mt-4 rounded-lg border bg-white p-3">
                            <p className="text-sm font-semibold">This one ticket admits your whole group:</p>
                            <ul className="mt-2 divide-y text-sm">
                                {group.map((m, i) => (
                                    <li key={i} className="flex justify-between py-1">
                                        <span>{m.name}</span>
                                        {m.seat && <span className="font-semibold">Seat {m.seat}</span>}
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 text-sm text-neutral-600">Arrive together and bring a valid ID for each person.</p>
                        </div>
                    )}
                </>
            )}
            {status === 'waitlisted' && (
                <p className="mt-4">
                    The section is full right now. We will email your ticket (or text it, if you gave no email) if a place opens up.
                </p>
            )}
            {status === 'pending' && (
                <p className="mt-4">
                    The organizers will review your registration. You will receive your ticket by email (or by SMS if you gave no email) once it is
                    approved.
                </p>
            )}
        </PublicLayout>
    );
}
