import { Section } from '@/components/ems/ui';
import { Button } from '@/components/ui/button';
import { router, useForm } from '@inertiajs/react';
import { useRef } from 'react';

/** Event -> Overview: the event's own poster, shown on the public landing page and its registration page. */
export function PosterUpload({
    eventId,
    posterUrl,
    publicUrl,
    editable,
}: {
    eventId: string;
    posterUrl: string | null;
    publicUrl: string;
    editable: boolean;
}) {
    const form = useForm<{ poster: File | null }>({ poster: null });
    const input = useRef<HTMLInputElement>(null);
    const upload = (file: File | undefined) => {
        if (!file) return;
        form.setData('poster', file);
        form.transform(() => ({ poster: file }));
        form.post(`/events/${eventId}/poster`, {
            preserveScroll: true,
            forceFormData: true,
            onFinish: () => input.current && (input.current.value = ''),
        });
    };

    return (
        <Section
            title="Poster"
            description={
                <>
                    Shown on the{' '}
                    <a href="/" target="_blank" rel="noreferrer" className="underline">
                        public landing page
                    </a>{' '}
                    and the event's{' '}
                    <a href={publicUrl} target="_blank" rel="noreferrer" className="underline">
                        registration page
                    </a>
                    , and when its link is shared. JPG, PNG or WebP, up to 8 MB; a portrait poster (4:5) looks best.
                </>
            }
        >
            <div className="flex flex-wrap items-start gap-4">
                <div className="bg-muted flex aspect-[4/5] w-48 items-center justify-center overflow-hidden rounded-lg border">
                    {posterUrl ? (
                        <img src={posterUrl} alt="Event poster" className="size-full object-cover" />
                    ) : (
                        <span className="text-muted-foreground p-4 text-center text-sm">No poster yet</span>
                    )}
                </div>
                {editable && (
                    <div className="flex flex-col gap-2">
                        <input
                            ref={input}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="hidden"
                            onChange={(e) => upload(e.target.files?.[0])}
                        />
                        <Button type="button" disabled={form.processing} onClick={() => input.current?.click()}>
                            {form.processing ? `Uploading… ${form.progress?.percentage ?? 0}%` : posterUrl ? 'Replace poster' : 'Upload poster'}
                        </Button>
                        {posterUrl && (
                            <Button
                                type="button"
                                variant="ghost"
                                className="text-red-600 hover:text-red-700"
                                onClick={() =>
                                    confirm('Remove the poster from the public pages?') &&
                                    router.delete(`/events/${eventId}/poster`, { preserveScroll: true })
                                }
                            >
                                Remove poster
                            </Button>
                        )}
                        {form.errors.poster && <p className="max-w-64 text-sm text-red-600">{form.errors.poster}</p>}
                    </div>
                )}
            </div>
        </Section>
    );
}
