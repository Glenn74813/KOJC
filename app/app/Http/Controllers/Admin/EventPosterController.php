<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Each event's own poster (Event -> Overview), shown on the public landing and registration pages. */
class EventPosterController extends Controller
{
    public function store(Request $request, Event $event, AuditLogger $audit)
    {
        $this->authorize('update', $event);
        $file = $request->validate([
            'poster' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:min_width=300,min_height=300,max_width=8000,max_height=8000'],
        ], [
            'poster.mimes' => 'Upload a JPG, PNG or WebP image.',
            'poster.max' => 'The poster can be at most 8 MB.',
            'poster.dimensions' => 'The poster must be at least 300 × 300 pixels.',
        ])['poster'];
        $old = $event->poster_path;
        $path = $file->storeAs('posters', $event->id.'-'.Str::lower(Str::random(8)).'.'.strtolower($file->extension()));
        $event->update(['poster_path' => $path]);
        if ($old) {
            Storage::delete($old);
        }
        $audit->log('event.poster_uploaded', $event, ['poster' => $old], ['poster' => $path], null, $event->id);

        return back()->with('success', 'Poster uploaded. It now shows on the public pages.');
    }

    public function destroy(Event $event, AuditLogger $audit)
    {
        $this->authorize('update', $event);
        if ($event->poster_path) {
            Storage::delete($event->poster_path);
            $audit->log('event.poster_removed', $event, ['poster' => $event->poster_path], [], null, $event->id);
            $event->update(['poster_path' => null]);
        }

        return back()->with('success', 'Poster removed.');
    }

    /** Public: the image itself. Long-cached; the URL changes with every upload. */
    public function show(Event $event)
    {
        abort_unless($event->poster_path && Storage::exists($event->poster_path), 404);

        return Storage::response($event->poster_path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
