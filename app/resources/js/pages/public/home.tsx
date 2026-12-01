import PublicLayout from '@/components/ems/public-layout';
import { fmtDate } from '@/lib/ems';

interface E {
    id: string;
    name: string;
    slug: string;
    starts_at: string;
    open: boolean;
}

export default function Home({ events }: { events: E[] }) {
    return (
        <PublicLayout title="Events">
            <h1 className="mb-4 text-2xl font-bold">Upcoming events</h1>
            {events.length === 0 && <p className="text-slate-600">No events are open right now.</p>}
            <ul className="space-y-3">
                {events.map((e) => (
                    <li key={e.id} className="rounded-xl border bg-white p-4">
                        <div className="font-semibold">{e.name}</div>
                        <div className="text-sm text-slate-600">{fmtDate(e.starts_at)}</div>
                        <div className="mt-3 flex gap-3 text-sm">
                            {e.open ? (
                                <a href={`/e/${e.slug}`} className="bg-brand hover:bg-brand-dark rounded-lg px-4 py-2 text-white">
                                    Register
                                </a>
                            ) : (
                                <span className="text-slate-500">Registration closed</span>
                            )}
                            <a href={`/e/${e.slug}/resend`} className="px-2 py-2 underline">
                                Lost your ticket?
                            </a>
                        </div>
                    </li>
                ))}
            </ul>
            <p className="mt-8 text-xs text-slate-500">
                Staff?{' '}
                <a href="/login" className="underline">
                    Log in
                </a>
            </p>
        </PublicLayout>
    );
}
