<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Sign-in history: the login trail (audit entries auth.*) as its own page, with filters, 24-hour counts, things worth
 * a look (repeated failures from one address or on one account, a sign-in from a browser the account never used) and
 * a CSV download.
 */
class SignInHistoryController extends Controller
{
    /** result filter => actions */
    private const RESULTS = [
        'success' => ['auth.login'],
        'failed' => ['auth.login_failed'],
        'lockout' => ['auth.lockout'],
        'signout' => ['auth.logout'],
        'reset' => ['auth.password_reset'],
    ];

    private const LABELS = [
        'auth.login' => 'Signed in',
        'auth.login_failed' => 'Failed',
        'auth.lockout' => 'Locked out',
        'auth.logout' => 'Signed out',
        'auth.password_reset' => 'Password reset',
    ];

    /** failed attempts in 24 hours that make an address or an account worth a look */
    public const IP_FAILURES = 5;

    public const ACCOUNT_FAILURES = 3;

    public function index(Request $request)
    {
        abort_unless($request->user()->can('audit.view'), 403);
        $filters = $this->filters($request);
        $logs = $this->query($filters)->with('user:id,name,email')->latest('created_at')->orderByDesc('id')->paginate(50)->withQueryString();
        $since = now()->subDay();
        $recent = AuditLog::where('action', 'like', 'auth.%')->where('created_at', '>=', $since);

        return Inertia::render('audit/sign-ins', [
            'rows' => $logs->through(fn (AuditLog $l) => $this->row($l)),
            'filters' => $filters,
            'users' => User::orderBy('name')->get(['id', 'name']),
            'counts' => [
                'success' => (clone $recent)->where('action', 'auth.login')->count(),
                'failed' => (clone $recent)->where('action', 'auth.login_failed')->count(),
                'lockout' => (clone $recent)->where('action', 'auth.lockout')->count(),
                'people' => (clone $recent)->where('action', 'auth.login')->distinct()->count('user_id'),
            ],
            'watch' => $this->watchList($since),
        ]);
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->can('audit.view'), 403);
        $filters = $this->filters($request);
        $tz = config('ems.display_timezone');

        return response()->streamDownload(function () use ($filters, $tz) {
            $out = fopen('php://output', 'w');
            Csv::put($out, ['time', 'result', 'person', 'email', 'account tried', 'ip', 'browser', 'reason', 'new browser for this person']);
            $this->query($filters)->with('user:id,name,email')->chunkById(1000, function ($logs) use ($out, $tz) {
                foreach ($logs as $l) {
                    $r = $this->row($l);
                    Csv::put($out, [CarbonImmutable::parse($r['at'])->setTimezone($tz)->format('Y-m-d H:i:s'), $r['result'], $r['person'], $r['email'],
                        $r['account'], $r['ip'], $r['browser'], $r['reason'], $r['new_browser'] ? 'yes' : '']);
                }
            });
            fclose($out);
        }, 'sign-ins-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** @return array{user: ?string, result: ?string, ip: ?string, from: ?string, to: ?string} */
    private function filters(Request $request): array
    {
        $str = fn (string $k) => is_string($request->query($k)) && $request->query($k) !== '' ? trim($request->query($k)) : null;
        $result = $str('result');

        return [
            'user' => $str('user'),
            'result' => isset(self::RESULTS[$result ?? '']) ? $result : null,
            'ip' => $str('ip'),
            'from' => $str('from') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $str('from')) ? $str('from') : null,
            'to' => $str('to') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $str('to')) ? $str('to') : null,
        ];
    }

    /** @return Builder<AuditLog> */
    private function query(array $f): Builder
    {
        $tz = config('ems.display_timezone');

        return AuditLog::query()
            ->whereIn('action', $f['result'] ? self::RESULTS[$f['result']] : array_keys(self::LABELS))
            ->when($f['user'], fn ($q) => $q->where('user_id', $f['user']))
            ->when($f['ip'], fn ($q) => $q->where('ip', $f['ip']))
            // dates are days in the display timezone (Manila), stored times are UTC
            ->when($f['from'], fn ($q) => $q->where('created_at', '>=', CarbonImmutable::parse($f['from'], $tz)->startOfDay()->utc()))
            ->when($f['to'], fn ($q) => $q->where('created_at', '<=', CarbonImmutable::parse($f['to'], $tz)->endOfDay()->utc()));
    }

    private function row(AuditLog $l): array
    {
        $v = (array) ($l->new_values ?? []);
        $browser = (string) ($v['browser'] ?? '');

        return [
            'id' => $l->id,
            'at' => $l->created_at,
            'action' => $l->action,
            'result' => self::LABELS[$l->action] ?? $l->action,
            'user_id' => $l->user_id,
            'person' => $l->user?->name,
            'email' => $l->user?->email,
            'account' => $v['account'] ?? null,
            'ip' => $v['ip_address'] ?? $l->ip,
            'browser' => $browser,
            'reason' => $v['reason'] ?? null,
            // a successful sign-in from a browser/device this person never signed in with before
            'new_browser' => $l->action === 'auth.login' && $l->user_id && $browser !== ''
                && ! AuditLog::where('action', 'auth.login')->where('user_id', $l->user_id)->where('created_at', '<', $l->created_at)
                    ->where('new_values->browser', $browser)->exists()
                && AuditLog::where('action', 'auth.login')->where('user_id', $l->user_id)->where('created_at', '<', $l->created_at)->exists(),
        ];
    }

    /** Repeated failures in the last 24 hours, by address and by account. */
    private function watchList(CarbonImmutable|Carbon $since): array
    {
        $failed = DB::table('audit_logs')->where('action', 'auth.login_failed')->where('created_at', '>=', $since);
        $byIp = (clone $failed)->whereNotNull('ip')->select('ip', DB::raw('COUNT(*) as n'), DB::raw('MAX(created_at) as last_at'))
            ->groupBy('ip')->havingRaw('COUNT(*) >= ?', [self::IP_FAILURES])->orderByDesc('n')->limit(20)->get();
        $byUser = (clone $failed)->whereNotNull('user_id')->select('user_id', DB::raw('COUNT(*) as n'), DB::raw('MAX(created_at) as last_at'))
            ->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [self::ACCOUNT_FAILURES])->orderByDesc('n')->limit(20)->get();
        $names = User::whereIn('id', $byUser->pluck('user_id'))->pluck('name', 'id');
        // MAX() comes back as plain text with no timezone; stored times are UTC
        $iso = fn (string $t) => CarbonImmutable::parse($t, 'UTC')->toIso8601String();

        return [
            'ips' => $byIp->map(fn ($r) => ['ip' => $r->ip, 'failures' => (int) $r->n, 'last_at' => $iso($r->last_at)])->all(),
            'accounts' => $byUser->map(fn ($r) => ['user_id' => $r->user_id, 'name' => $names[$r->user_id] ?? '(deleted)', 'failures' => (int) $r->n, 'last_at' => $iso($r->last_at)])->all(),
        ];
    }
}
