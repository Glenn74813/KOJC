export interface ZoneAvailability {
    name: string;
    code: string;
    total: number;
    left: number;
    numbered: boolean;
    walkin: boolean;
    online: boolean;
}

const fmt = (v: number) => v.toLocaleString('en-PH');

/** Public event page: seats still available in each zone. */
export function SeatAvailability({ zones }: { zones: ZoneAvailability[] }) {
    if (zones.length === 0) return null;
    const left = zones.reduce((t, z) => t + z.left, 0);

    return (
        <section className="mt-6" aria-label="Seats available">
            <div className="flex items-baseline justify-between gap-2">
                <h2 className="font-semibold">Seats available</h2>
                <span className="text-sm text-slate-600">{left > 0 ? `${fmt(left)} seats left` : 'Fully booked'}</span>
            </div>
            <ul className="mt-2 space-y-2">
                {zones.map((z) => {
                    const pct = z.total ? z.left / z.total : 0;
                    const tone = z.left === 0 ? 'bg-red-600' : pct <= 0.2 ? 'bg-amber-500' : 'bg-emerald-600';
                    return (
                        <li key={z.code} className={`rounded-xl border bg-white p-3 ${z.online ? 'border-brand ring-brand/30 ring-2' : ''}`}>
                            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                <span className="font-medium">{z.name}</span>
                                <span
                                    className={`text-sm font-semibold ${z.left === 0 ? 'text-red-700' : pct <= 0.2 ? 'text-amber-700' : 'text-emerald-700'}`}
                                >
                                    {z.left === 0 ? 'Full' : `${fmt(z.left)} of ${fmt(z.total)} left`}
                                </span>
                            </div>
                            <div
                                className="mt-2 h-2 overflow-hidden rounded-full bg-slate-200"
                                role="meter"
                                aria-valuemin={0}
                                aria-valuemax={z.total}
                                aria-valuenow={z.left}
                                aria-label={`${z.name}: seats left`}
                            >
                                <div className={`h-full ${tone}`} style={{ width: `${Math.round(pct * 100)}%` }} />
                            </div>
                            <div className="mt-2 flex flex-wrap gap-1.5 text-xs">
                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">
                                    {z.numbered ? 'Numbered seats' : 'Free seating'}
                                </span>
                                {z.online && <span className="bg-brand rounded-full px-2 py-0.5 text-white">Online registration seats you here</span>}
                                {z.walkin && <span className="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">Walk-ins at the venue</span>}
                            </div>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
