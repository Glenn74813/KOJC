<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AuditController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('audit.view'), 403);
        $action = $request->query('action');

        return Inertia::render('audit/index', [
            'logs' => AuditLog::with('user:id,name')
                ->when($action, fn ($q) => $q->where('action', 'like', $action.'%'))
                ->latest('created_at')->paginate(50)->withQueryString(),
            'filters' => ['action' => $action],
            'actions' => AuditLog::query()->selectRaw("SUBSTRING_INDEX(action, '.', 1) as prefix")->distinct()->pluck('prefix'),
        ]);
    }
}
