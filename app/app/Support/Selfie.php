<?php

namespace App\Support;

use App\Models\Attendee;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Selfies taken at registration. A face photo is personal data (RA 10173), so it is:
 * - re-drawn as a fresh JPEG (max 800 px): this drops hidden data such as the phone's GPS location, and
 *   keeps 75,000 photos at roughly 60–120 KB each;
 * - encrypted with the app key before it is written (private disk, never a public URL);
 * - shown only to staff who may see personal details, through an audited route.
 */
final class Selfie
{
    public const MAX_SIDE = 800;

    /** Largest photo accepted (a 48-megapixel phone photo); bigger images are refused before decoding (memory). */
    public const MAX_PIXELS = 48_000_000;

    /** Validation rules for the upload when the form asks for a selfie. */
    public static function rules(): array
    {
        return ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'];
    }

    /** The cleaned JPEG bytes, or a validation error when the file is not a usable photo. */
    public static function prepare(UploadedFile $file): string
    {
        $bad = ValidationException::withMessages(['selfie' => 'That photo could not be read. Please take the selfie again.']);
        // A small file can still be a huge picture (a plain-colour PNG compresses to almost nothing): check the
        // dimensions first, decoding would need width × height × 4 bytes of memory.
        $size = @getimagesize($file->getRealPath());
        if (! $size || $size[0] < 1 || $size[1] < 1) {
            throw $bad;
        }
        if ($size[0] * $size[1] > self::MAX_PIXELS || max($size[0], $size[1]) > 12000) {
            throw ValidationException::withMessages(['selfie' => 'The photo is too large. Please take the selfie again with the phone camera.']);
        }
        $src = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($src === false) {
            throw $bad;
        }
        // Phones store portrait photos sideways plus an "orientation" tag; turn the pixels upright before it is dropped.
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($file->getRealPath())['Orientation'] ?? 1) : 1;
        $src = match ((int) $orientation) {
            3 => imagerotate($src, 180, 0),
            6 => imagerotate($src, -90, 0),
            8 => imagerotate($src, 90, 0),
            default => $src,
        };
        [$w, $h] = [imagesx($src), imagesy($src)];
        if ($w < 120 || $h < 120) {
            throw ValidationException::withMessages(['selfie' => 'The photo is too small. Please take the selfie again.']);
        }
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $out = imagecreatetruecolor((int) round($w * $scale), (int) round($h * $scale));
        imagecopyresampled($out, $src, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start();
        imagejpeg($out, null, 82);

        return (string) ob_get_clean();
    }

    public static function store(Attendee $attendee, string $jpeg): void
    {
        $path = "selfies/{$attendee->event_id}/{$attendee->id}.jpg.enc";
        Storage::disk('local')->put($path, Crypt::encryptString($jpeg));
        $attendee->forceFill(['selfie_path' => $path])->saveQuietly();
    }

    public static function read(Attendee $attendee): ?string
    {
        if (! $attendee->selfie_path || ! Storage::disk('local')->exists($attendee->selfie_path)) {
            return null;
        }

        return Crypt::decryptString(Storage::disk('local')->get($attendee->selfie_path));
    }
}
