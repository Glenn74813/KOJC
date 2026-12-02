<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AuditDescriber;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AuditController extends Controller
{
    public function index(Request $request, AuditDescriber $describer)
    {
        abort_unless($request->user()->can('audit.view'), 403);
        $action = $request->query('action');

        $logs = AuditLog::with('user:id,name')
            ->when($action, fn ($q) => $q->where('action', 'like', $action.'%'))
            ->latest('created_at')->paginate(50)->withQueryString();

        return Inertia::render('audit/index', [
            'logs' => $logs,
            'described' => $describer->describe($logs->getCollection()),
            'filters' => ['action' => $action],
            'actions' => AuditLog::query()->selectRaw("SUBSTRING_INDEX(action, '.', 1) as prefix")->distinct()->pluck('prefix'),
        ]);
    }
}
