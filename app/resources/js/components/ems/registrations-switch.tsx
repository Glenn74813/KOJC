import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';

/** Switch between the registrations list and the tickets list of an event. */
export function RegistrationsSwitch({ base, current }: { base: string; current: 'registrations' | 'tickets' }) {
    return (
        <div className="flex gap-1">
            {(
                [
                    ['registrations', 'Registrations'],
                    ['tickets', 'Tickets (zones, seats, gates)'],
                ] as const
            ).map(([key, label]) => (
                <Button key={key} asChild size="sm" variant={current === key ? 'default' : 'outline'}>
                    <Link href={`${base}/${key}`}>{label}</Link>
                </Button>
            ))}
        </div>
    );
}
