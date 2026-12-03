const FLAG_STYLE: Record<string, string> = {
    offline: 'bg-slate-200 text-slate-800',
    stale_config: 'bg-amber-100 text-amber-900',
    pending_uploads: 'bg-orange-100 text-orange-900',
    low_battery: 'bg-red-100 text-red-900',
    lease_expired: 'bg-red-100 text-red-900',
    key_expired: 'bg-red-100 text-red-900',
    key_renewal_pending: 'bg-sky-100 text-sky-900',
    key_rotation_pending: 'bg-sky-100 text-sky-900',
    revoked: 'bg-red-600 text-white',
    lost: 'bg-red-600 text-white',
    suspended: 'bg-orange-500 text-white',
};

export function DeviceFlags({ flags }: { flags: string[] }) {
    if (flags.length === 0) return <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-900">healthy</span>;
    return (
        <div className="flex flex-wrap gap-1">
            {flags.map((f) => (
                <span key={f} className={`rounded px-1.5 py-0.5 text-xs ${FLAG_STYLE[f] ?? 'bg-slate-100'}`}>
                    {f.replaceAll('_', ' ')}
                </span>
            ))}
        </div>
    );
}

export function Battery({ level, charging }: { level: number | null; charging: boolean | null }) {
    if (level === null) return <span className="text-muted-foreground text-xs">unavailable</span>;
    return (
        <span className={level < 20 && !charging ? 'font-semibold text-red-600' : ''}>
            {level}%{charging ? ' ⚡' : ''}
        </span>
    );
}
