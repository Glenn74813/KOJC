import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { type ReactNode } from 'react';

const STATUS_COLORS: Record<string, string> = {
    active: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    approved: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    open: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100',
    pending: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100',
    waitlisted: 'bg-sky-100 text-sky-800 dark:bg-sky-900 dark:text-sky-100',
    validated: 'bg-sky-100 text-sky-800 dark:bg-sky-900 dark:text-sky-100',
    committed: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    completed: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    sent: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    queued: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
    inactive: 'bg-slate-200 text-slate-700 dark:bg-slate-800 dark:text-slate-300',
    suspended: 'bg-orange-100 text-orange-800',
    revoked: 'bg-red-100 text-red-800',
    lost: 'bg-red-100 text-red-800',
    failed: 'bg-red-100 text-red-800',
    rejected: 'bg-red-100 text-red-800',
    cancelled: 'bg-red-100 text-red-800',
    refunded: 'bg-red-100 text-red-800',
    voided: 'bg-red-100 text-red-800',
    expired: 'bg-slate-200 text-slate-700',
    used: 'bg-slate-200 text-slate-700',
};

export function StatusBadge({ status, className }: { status: string; className?: string }) {
    return (
        <Badge variant="outline" className={cn('border-transparent capitalize', STATUS_COLORS[status] ?? 'bg-slate-100 text-slate-700', className)}>
            {status.replaceAll('_', ' ')}
        </Badge>
    );
}

export function StatCard({ label, value, sub, tone }: { label: string; value: ReactNode; sub?: ReactNode; tone?: 'warn' | 'bad' | 'good' }) {
    return (
        <div
            className={cn(
                'rounded-xl border p-4',
                tone === 'warn' && 'border-amber-300 bg-amber-50 dark:bg-amber-950',
                tone === 'bad' && 'border-red-300 bg-red-50 dark:bg-red-950',
                tone === 'good' && 'border-emerald-300 bg-emerald-50 dark:bg-emerald-950',
            )}
        >
            <div className="text-muted-foreground text-xs font-medium uppercase">{label}</div>
            <div className="mt-1 text-2xl font-semibold tabular-nums">{value}</div>
            {sub && <div className="text-muted-foreground mt-1 text-xs">{sub}</div>}
        </div>
    );
}

export function Section({
    title,
    description,
    actions,
    children,
    className,
}: {
    title: string;
    description?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section className={cn('rounded-xl border p-4', className)}>
            <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-base font-semibold">{title}</h2>
                    {description && <p className="text-muted-foreground text-sm">{description}</p>}
                </div>
                {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
            </div>
            {children}
        </section>
    );
}

export function Table({ head, children, empty }: { head: ReactNode[]; children: ReactNode; empty?: boolean }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead>
                    <tr className="text-muted-foreground border-b text-left text-xs uppercase">
                        {head.map((h, i) => (
                            <th key={i} className="px-2 py-2 font-medium whitespace-nowrap">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="[&_td]:px-2 [&_td]:py-2 [&_td]:align-top [&>tr]:border-b [&>tr:last-child]:border-0">{children}</tbody>
            </table>
            {empty && <p className="text-muted-foreground py-6 text-center text-sm">Nothing here yet.</p>}
        </div>
    );
}

export function Flash() {
    const { flash } = usePage<SharedData>().props;
    if (!flash?.success && !flash?.error) return null;
    return (
        <div className="space-y-2">
            {flash.success && (
                <div
                    role="status"
                    className="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-2 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100"
                >
                    {flash.success}
                </div>
            )}
            {flash.error && (
                <div
                    role="alert"
                    className="rounded-lg border border-red-300 bg-red-50 px-4 py-2 text-sm text-red-900 dark:bg-red-950 dark:text-red-100"
                >
                    {flash.error}
                </div>
            )}
        </div>
    );
}

/**
 * Progress bar. `goal` = filling it is the aim (zone seats, allocation): brand blue up to 100%,
 * red only when over. Without `goal` it is a warning meter (amber at 90%, red when full).
 */
export function Meter({ value, max, className, goal = false }: { value: number; max: number; className?: string; goal?: boolean }) {
    const ratio = max > 0 ? value / max : 0;
    const pct = Math.min(100, ratio * 100);
    const color = goal
        ? ratio > 1
            ? 'bg-destructive'
            : 'bg-primary'
        : ratio >= 1
          ? 'bg-destructive'
          : ratio >= 0.9
            ? 'bg-amber-500'
            : 'bg-emerald-500';
    return (
        <div className={cn('bg-muted h-2 w-full overflow-hidden rounded-full', className)} role="meter" aria-valuenow={value} aria-valuemax={max}>
            <div className={cn('h-full rounded-full', color)} style={{ width: `${pct}%` }} />
        </div>
    );
}
