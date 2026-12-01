<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Reports\EventStats;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LiveController extends Controller
{
    public function show(Request $request, Event $event, EventStats $stats)
    {
        abort_unless($request->user()->can('dashboard.view'), 403);

        return Inertia::render('events/live', [
            'event' => $event->only(['id', 'name', 'slug', 'approved_capacity']),
            'initial' => $stats->live($event),
        ]);
    }

    public function data(Request $request, Event $event, EventStats $stats)
    {
        abort_unless($request->user()->can('dashboard.view'), 403);

        return response()->json($stats->live($event));
    }
}
