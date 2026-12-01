import { type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { type ReactNode } from 'react';

export default function PublicLayout({
    title,
    children,
    wide,
    image,
}: {
    title: string;
    children: ReactNode;
    wide?: boolean;
    image?: string | null;
}) {
    const { organization } = usePage<SharedData>().props;
    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title={title}>
                {/* how the link looks when shared (Facebook, Messenger, Viber) */}
                <meta property="og:title" content={title} />
                {image && <meta property="og:image" content={image} />}
            </Head>
            <header className="bg-brand border-brand-yellow border-b-4 px-4 py-3 text-white">
                <a href="/" className="flex items-center gap-2 font-semibold">
                    <img src="/kjc-logo.png" alt="KJC" className="size-9" />
                    {organization}
                </a>
            </header>
            <main className={`mx-auto p-4 ${wide ? 'max-w-5xl' : 'max-w-2xl'}`}>{children}</main>
            <footer className={`mx-auto p-4 text-xs text-slate-500 ${wide ? 'max-w-5xl' : 'max-w-2xl'}`}>
                Your personal data is processed under the Data Privacy Act of 2012 (RA 10173).
            </footer>
        </div>
    );
}
