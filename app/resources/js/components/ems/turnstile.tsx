import { useEffect, useRef } from 'react';

type TurnstileApi = {
    render: (el: HTMLElement, opts: Record<string, unknown>) => string;
    reset: (id: string) => void;
    remove: (id: string) => void;
};

declare global {
    interface Window {
        turnstile?: TurnstileApi;
    }
}

const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let loading: Promise<TurnstileApi> | null = null;

function loadTurnstile(): Promise<TurnstileApi> {
    if (window.turnstile) return Promise.resolve(window.turnstile);
    loading ??= new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = SCRIPT;
        s.async = true;
        s.onload = () => (window.turnstile ? resolve(window.turnstile) : reject(new Error('Turnstile did not load')));
        s.onerror = () => {
            loading = null;
            reject(new Error('Turnstile did not load'));
        };
        document.head.appendChild(s);
    });
    return loading;
}

/**
 * Cloudflare Turnstile "Verify you are human" box. Calls onToken with the token, or '' when it expires or fails.
 * Tokens are single-use: change resetKey after each submit so a fresh one is issued.
 */
export function Turnstile({ siteKey, onToken, resetKey = 0 }: { siteKey: string; onToken: (token: string) => void; resetKey?: number }) {
    const el = useRef<HTMLDivElement>(null);
    const id = useRef<string | null>(null);
    const cb = useRef(onToken);
    cb.current = onToken;

    useEffect(() => {
        let gone = false;
        loadTurnstile()
            .then((t) => {
                if (gone || !el.current) return;
                id.current = t.render(el.current, {
                    sitekey: siteKey,
                    theme: 'light',
                    size: 'flexible',
                    callback: (token: string) => cb.current(token),
                    'expired-callback': () => cb.current(''),
                    'error-callback': () => cb.current(''),
                });
            })
            .catch(() => cb.current(''));
        return () => {
            gone = true;
            if (id.current && window.turnstile) window.turnstile.remove(id.current);
            id.current = null;
        };
    }, [siteKey]);

    useEffect(() => {
        if (resetKey && id.current && window.turnstile) {
            window.turnstile.reset(id.current);
            cb.current('');
        }
    }, [resetKey]);

    return <div ref={el} className="min-h-[65px]" />;
}

/**
 * The human check shown on the public forms: an "I'm not a robot" tick box. Ticking it starts the Cloudflare
 * check under it (until then nothing runs, so "Success" never shows for an unticked box); unticking clears it.
 * The server requires both the tick and a passed Cloudflare check.
 */
export function HumanCheck({
    siteKey,
    ticked,
    onTick,
    onToken,
    resetKey = 0,
    errors = [],
}: {
    siteKey: string;
    ticked: boolean;
    onTick: (ticked: boolean) => void;
    onToken: (token: string) => void;
    resetKey?: number;
    errors?: (string | undefined)[];
}) {
    return (
        <div className="space-y-2 rounded-xl border border-slate-300 bg-white p-3">
            <label className="flex cursor-pointer items-center gap-3 text-base font-medium select-none">
                <input
                    type="checkbox"
                    className="size-6 accent-current"
                    checked={ticked}
                    onChange={(e) => {
                        onTick(e.target.checked);
                        if (!e.target.checked) onToken('');
                    }}
                />
                I&apos;m not a robot
            </label>
            {ticked && <Turnstile siteKey={siteKey} resetKey={resetKey} onToken={onToken} />}
            {errors.filter(Boolean).map((e) => (
                <p key={e} className="text-sm text-red-600">
                    {e}
                </p>
            ))}
        </div>
    );
}
