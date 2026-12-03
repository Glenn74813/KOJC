import { Camera, RotateCcw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

const MAX_SIDE = 1024;

/** Shrinks the photo on the phone before upload (a phone photo is 3–8 MB; this makes it ~150 KB). */
async function shrink(file: File): Promise<File> {
    try {
        const bitmap = await createImageBitmap(file); // applies the phone's rotation tag
        const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d')?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise<Blob | null>((r) => canvas.toBlob(r, 'image/jpeg', 0.85));
        return blob ? new File([blob], 'selfie.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file; // the server checks and cleans it either way
    }
}

/**
 * "Take a selfie": opens the front camera on phones (a file picker on computers), shows the photo, allows a retake.
 */
export function SelfieInput({ value, onChange }: { value: File | null; onChange: (file: File | null) => void }) {
    const input = useRef<HTMLInputElement>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!value) {
            setPreview(null);
            return;
        }
        const url = URL.createObjectURL(value);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [value]);

    return (
        <div className="flex items-center gap-4">
            {preview ? (
                <img src={preview} alt="Your selfie" className="size-24 shrink-0 rounded-xl border object-cover" />
            ) : (
                <div className="flex size-24 shrink-0 items-center justify-center rounded-xl border border-dashed bg-slate-50 text-slate-400">
                    <Camera className="size-8" />
                </div>
            )}
            <div className="space-y-1">
                <button
                    type="button"
                    className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 font-medium"
                    onClick={() => input.current?.click()}
                    disabled={busy}
                >
                    {value ? <RotateCcw className="size-4" /> : <Camera className="size-4" />}
                    {busy ? 'Preparing…' : value ? 'Retake selfie' : 'Take a selfie'}
                </button>
                <p className="text-xs text-slate-500">Face the camera, no sunglasses or face covering. Gate staff may compare it with you.</p>
            </div>
            <input
                ref={input}
                type="file"
                accept="image/*"
                capture="user"
                className="hidden"
                onChange={async (e) => {
                    const file = e.target.files?.[0];
                    e.target.value = '';
                    if (!file) return;
                    setBusy(true);
                    onChange(await shrink(file));
                    setBusy(false);
                }}
            />
        </div>
    );
}
