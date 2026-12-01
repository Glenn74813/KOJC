import PublicLayout from '@/components/ems/public-layout';
import { fmtDate } from '@/lib/ems';

interface E {
    id: string;
    name: string;
    slug: string;
    starts_at: string;
    open: boolean;
    poster_url: string | null;
    venue: string | null;
}

export default function Home({ events }: { events: E[] }) {
    return (
        <PublicLayout title="Events" wide>
            <h1 className="mb-4 text-2xl font-bold">Upcoming events</h1>
            {events.length === 0 && <p className="text-slate-600">No events are open right now.</p>}
            <ul className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                {events.map((e) => (
                    <li key={e.id} className="flex flex-col overflow-hidden rounded-xl border bg-white shadow-sm">
                        <a href={`/e/${e.slug}`} className="block" aria-label={e.name}>
                            {e.poster_url ? (
                                <img src={e.poster_url} alt={`${e.name} poster`} className="aspect-[4/5] w-full object-cover" loading="lazy" />
                            ) : (
                                <div className="bg-brand flex aspect-[4/5] w-full flex-col items-center justify-center gap-3 p-6 text-center text-white">
                                    <img src="/kjc-logo.png" alt="" className="size-20" />
                                    <span className="text-xl font-bold">{e.name}</span>
                                </div>
                            )}
                        </a>
                        <div className="flex flex-1 flex-col p-4">
                            <div className="font-semibold">{e.name}</div>
                            <div className="text-sm text-slate-600">
                                {fmtDate(e.starts_at)}
                                {e.venue && ` · ${e.venue}`}
                            </div>
                            <div className="mt-auto flex flex-wrap items-center gap-3 pt-3 text-sm">
                                {e.open ? (
                                    <a
                                        href={`/e/${e.slug}?register=1`}
                                        className="bg-brand hover:bg-brand-dark rounded-lg px-4 py-2 font-medium text-white"
                                    >
                                        Register
                                    </a>
                                ) : (
                                    <span className="text-slate-500">Registration closed</span>
                                )}
                                <a href={`/e/${e.slug}/resend`} className="py-2 underline">
                                    Lost your ticket?
                                </a>
                            </div>
                        </div>
                    </li>
                ))}
            </ul>
        </PublicLayout>
    );
}
