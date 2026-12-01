import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let instance: Echo<'reverb'> | null | undefined;

/** Reverb (WebSocket) client. Returns null when not configured — pages then fall back to polling. */
export function echo(): Echo<'reverb'> | null {
    if (instance !== undefined) return instance;
    const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined;
    if (!key) return (instance = null);
    try {
        (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;
        instance = new Echo({
            broadcaster: 'reverb',
            key,
            wsHost: import.meta.env.VITE_REVERB_HOST,
            wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 80),
            wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
            forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
            enabledTransports: ['ws', 'wss'],
        });
    } catch {
        instance = null;
    }
    return instance;
}
