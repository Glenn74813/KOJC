import { Head } from '@inertiajs/react';
import { type ReactNode } from 'react';

export default function PublicLayout({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title={title} />
            <header className="bg-slate-900 px-4 py-3 text-white">
                <a href="/" className="flex items-center gap-2 font-semibold">
                    <img src="/kjc-logo.png" alt="KJC" className="size-9" />
                    KOJC Events
                </a>
            </header>
            <main className="mx-auto max-w-2xl p-4">{children}</main>
            <footer className="mx-auto max-w-2xl p-4 text-xs text-slate-500">Your personal data is processed under the Data Privacy Act of 2012 (RA 10173).</footer>
        </div>
    );
}
