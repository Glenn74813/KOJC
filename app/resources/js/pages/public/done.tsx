import PublicLayout from '@/components/ems/public-layout';

interface Props {
    event: { name: string; slug: string; starts_at: string };
    reference: string;
    status: string;
    tickets: { name: string; url: string }[];
}

export default function Done({ event, reference, status, tickets }: Props) {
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
                        Your ticket(s) are also being sent by SMS{tickets.length > 1 ? '' : ''}. Open each ticket and take a screenshot — mobile data
                        may not work inside the arena.
                    </p>
                    <ul className="mt-4 space-y-2">
                        {tickets.map((t) => (
                            <li key={t.url}>
                                <a href={t.url} className="block rounded-lg border bg-white p-3 font-medium underline">
                                    Ticket for {t.name} →
                                </a>
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {status === 'waitlisted' && <p className="mt-4">The section is full right now. We will send your ticket by SMS if a place opens up.</p>}
            {status === 'pending' && (
                <p className="mt-4">The organizers will review your registration. You will receive your ticket by SMS once it is approved.</p>
            )}
        </PublicLayout>
    );
}
