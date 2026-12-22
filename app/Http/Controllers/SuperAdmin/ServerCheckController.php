<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What decides how many people ShulePRO can serve at once, read from the
 * running website (the SSH command line has its own PHP settings, so
 * `php -i` there says nothing about OPcache for web pages). Read-only.
 *
 * Each check is [label, value, status, advice]: status ok, warn or bad.
 */
class ServerCheckController extends Controller
{
    public function index()
    {
        $started = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);

        $checks = array_merge(
            $this->opcache(),
            $this->laravel(),
            $this->php(),
            $this->sessions(),
            $this->database(),
        );

        return view('super_admin.server.index', [
            'checks' => $checks,
            'server' => [
                'Web server' => $_SERVER['SERVER_SOFTWARE'] ?? '—',
                'PHP' => PHP_VERSION.' ('.PHP_SAPI.')',
                'Processor cores seen' => $this->cores() ?? 'not readable',
            ],
            'pageMs' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }

    private function opcache(): array
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;

        if (! $status || empty($status['opcache_enabled'])) {
            return [[
                'OPcache', 'Off', 'bad',
                'PHP compiles about a thousand files again on every page, which makes each page several times slower. '
                .'Turn it on in cPanel → MultiPHP INI Editor (or Select PHP Version → Options) for PHP 8.3: opcache.enable = On, '
                .'opcache.memory_consumption = 128, opcache.max_accelerated_files = 20000. If the option is not there, ask the host.',
            ]];
        }

        $mem = $status['memory_usage'] ?? [];
        $used = (int) ($mem['used_memory'] ?? 0);
        $free = (int) ($mem['free_memory'] ?? 0);
        $stats = $status['opcache_statistics'] ?? [];
        $files = (int) ($stats['num_cached_scripts'] ?? 0);
        $maxFiles = (int) ini_get('opcache.max_accelerated_files');
        $hit = round((float) ($stats['opcache_hit_rate'] ?? 0), 1);
        $full = ! empty($status['cache_full']) || ($used + $free > 0 && $free / ($used + $free) < 0.05);

        return [
            ['OPcache', 'On', 'ok', null],
            [
                'OPcache memory',
                $this->mb($used).' used of '.$this->mb($used + $free),
                $full ? 'warn' : 'ok',
                $full ? 'Nearly full: some files are compiled again on every page. Raise opcache.memory_consumption to 128 or 256.' : null,
            ],
            [
                'OPcache files',
                number_format($files).' cached, room for '.number_format($maxFiles).', '.$hit.'% served from the cache',
                $maxFiles && $maxFiles < 10000 ? 'warn' : 'ok',
                $maxFiles && $maxFiles < 10000 ? 'ShulePRO and its libraries have more PHP files than this. Set opcache.max_accelerated_files = 20000.' : null,
            ],
        ];
    }

    private function laravel(): array
    {
        $deploy = 'Run deploy.sh again; it builds this cache.';

        return [
            ['Settings cache', app()->configurationIsCached() ? 'Built' : 'Not built', app()->configurationIsCached() ? 'ok' : 'bad', app()->configurationIsCached() ? null : $deploy],
            ['Routes cache', app()->routesAreCached() ? 'Built' : 'Not built', app()->routesAreCached() ? 'ok' : 'bad', app()->routesAreCached() ? null : $deploy],
            ['Events cache', app()->eventsAreCached() ? 'Built' : 'Not built', app()->eventsAreCached() ? 'ok' : 'warn', app()->eventsAreCached() ? null : $deploy],
            [
                'Debug mode',
                config('app.debug') ? 'On' : 'Off',
                config('app.debug') ? 'bad' : 'ok',
                config('app.debug') ? 'Set APP_DEBUG=false in .env: debug mode is slower and shows error details to visitors.' : null,
            ],
            [
                'Password cost (bcrypt)',
                (string) config('hashing.bcrypt.rounds', 12),
                'ok',
                'Each sign-in checks the password at this cost: about 0.25 s of server time at 12, 0.06 s at 10. '
                .'If thousands of parents sign in within minutes (for example after an SMS), BCRYPT_ROUNDS=10 in .env '
                .'lets the server keep up; passwords are saved at the new cost as people sign in. 10 is the lowest that is still considered safe.',
            ],
        ];
    }

    private function php(): array
    {
        $memory = (string) ini_get('memory_limit');
        $bytes = $this->bytes($memory);

        return [[
            'PHP memory per page',
            $memory,
            $bytes !== -1 && $bytes < 128 * 1024 * 1024 ? 'warn' : 'ok',
            $bytes !== -1 && $bytes < 128 * 1024 * 1024 ? 'Large reports and PDFs need 256M (memory_limit in the MultiPHP INI Editor).' : null,
        ]];
    }

    private function sessions(): array
    {
        $driver = config('session.driver');
        if ($driver !== 'file') {
            return [['Sessions', $driver, 'ok', null]];
        }

        $dir = config('session.files');
        $count = is_dir($dir) ? count(array_filter(@scandir($dir) ?: [], fn ($f) => $f[0] !== '.')) : 0;

        return [[
            'Session files',
            number_format($count),
            $count > 100000 ? 'warn' : 'ok',
            $count > 100000 ? 'Old sessions are cleaned on 1 in 1,000 page views; if this keeps growing, files older than a day in storage/framework/sessions can be deleted.' : null,
        ]];
    }

    private function database(): array
    {
        try {
            $t = microtime(true);
            DB::select('select 1');
            $ms = round((microtime(true) - $t) * 1000, 1);

            $vars = collect(DB::select("show variables where Variable_name in ('max_connections', 'max_user_connections', 'version')"))
                ->pluck('Value', 'Variable_name');
            $connected = optional(collect(DB::select("show status like 'Threads_connected'"))->first())->Value;
        } catch (Throwable $e) {
            return [['Database', 'Could not read: '.$e->getMessage(), 'warn', null]];
        }

        $userLimit = (int) ($vars['max_user_connections'] ?? 0);
        $limit = $userLimit ?: (int) ($vars['max_connections'] ?? 0);

        return [
            ['Database', ($vars['version'] ?? '?').', answers in '.$ms.' ms', $ms > 20 ? 'warn' : 'ok', $ms > 20 ? 'The database is slow to answer; ask the host whether the server is overloaded.' : null],
            [
                'Database connections allowed',
                ($limit ?: '?').($userLimit ? ' for this account' : ' in total').($connected !== null ? ', '.$connected.' open now' : ''),
                $limit && $limit < 50 ? 'warn' : 'ok',
                'Every page being made holds one connection. When more pages are made at the same time than this allows, '
                .'visitors get a "Too many connections" error, so this, together with the processes cPanel allows '
                .'(Resource Usage → Entry Processes), is how many people can be served at the same moment.',
            ],
        ];
    }

    private function cores(): ?int
    {
        $info = @file_get_contents('/proc/cpuinfo');

        return $info ? (substr_count($info, "\nprocessor") + (str_starts_with($info, 'processor') ? 1 : 0)) ?: null : null;
    }

    private function mb(int $bytes): string
    {
        return round($bytes / 1048576).' MB';
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $n = (int) $value;

        return match ($unit) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
