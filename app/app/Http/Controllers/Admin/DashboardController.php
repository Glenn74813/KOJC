<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        // Every signed-in user lands here. Events are listed only for those who may open them; the numbers
        // (inside, conflicts…) only for those with dashboard.view.
        $user = $request->user();
        $stats = $user->can('dashboard.view');
        $events = ! $user->can('events.view') ? collect() : Event::whereNotIn('status', ['archived'])->orderBy('starts_at')->get()
            ->map(fn (Event $e) => $e->only(['id', 'name', 'slug', 'status', 'starts_at', 'approved_capacity']) + ($stats ? [
                'tickets' => DB::table('tickets')->where('event_id', $e->id)->where('status', 'active')->count(),
                'inside' => DB::table('ticket_admissions')->where('event_id', $e->id)->where('state', 'inside')->count(),
                'pending' => DB::table('registrations')->where('event_id', $e->id)->where('status', 'pending')->count(),
                'open_conflicts' => DB::table('admission_conflicts')->where('event_id', $e->id)->where('status', 'open')->count(),
            ] : []));

        return Inertia::render('dashboard', ['events' => $events]);
    }
}
