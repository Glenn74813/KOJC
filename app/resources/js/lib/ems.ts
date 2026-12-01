import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/** Format a UTC ISO timestamp in the event display timezone (Asia/Manila by default). */
export function fmtDate(value: string | null | undefined, tz = 'Asia/Manila', withTime = true): string {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return String(value);
    return d.toLocaleString('en-PH', {
        timeZone: tz,
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        ...(withTime ? { hour: 'numeric', minute: '2-digit' } : {}),
    });
}

/** "2026-12-20T10:00" for <input type="datetime-local"> in the display timezone. */
export function toLocalInput(value: string | null | undefined, tz = 'Asia/Manila'): string {
    if (!value) return '';
    const d = new Date(value);
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: tz,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    }).formatToParts(d);
    const get = (t: string) => parts.find((p) => p.type === t)?.value ?? '00';
    return `${get('year')}-${get('month')}-${get('day')}T${get('hour') === '24' ? '00' : get('hour')}:${get('minute')}`;
}

/** Convert a datetime-local value entered in Manila time to an ISO string with offset. */
export function fromLocalInput(value: string): string | null {
    if (!value) return null;
    return `${value}:00+08:00`;
}

export function n(value: number | string | null | undefined): string {
    return Number(value ?? 0).toLocaleString('en-PH');
}

export function timeAgo(value: string | null | undefined): string {
    if (!value) return 'never';
    const s = Math.round((Date.now() - new Date(value).getTime()) / 1000);
    if (s < 60) return `${s}s ago`;
    if (s < 3600) return `${Math.round(s / 60)}m ago`;
    if (s < 86400) return `${Math.round(s / 3600)}h ago`;
    return `${Math.round(s / 86400)}d ago`;
}

export function useCan() {
    const { auth } = usePage<SharedData>().props;
    return (permission: string) => auth.can.includes(permission);
}

export function useTz() {
    return usePage<SharedData>().props.tz ?? 'Asia/Manila';
}

/**
 * Ask for a mandatory reason. Re-asks when left blank (instead of silently doing nothing);
 * returns null only when the user presses Cancel.
 */
export function askReason(question: string): string | null {
    for (;;) {
        const answer = window.prompt(`${question}\n\nReason (required, recorded in the audit log):`);
        if (answer === null) return null;
        if (answer.trim() !== '') return answer.trim();
        window.alert('A reason is required.');
    }
}
