<?php

namespace App\Http\Controllers\Deploy;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /deploy/migrate — runs pending migrations and clears stale caches on hosts without SSH.
 * Authenticated by a bearer token (config app.deploy_token, env DEPLOY_TOKEN) compared in
 * constant time; disabled (404) while no token is configured.
 *
 * The JSON body must list the migration files shipped by the deploy
 * ({"migrations": ["<name>", ...]}). The request fails with 500 when any of them are missing
 * on disk (the FTP sync skipped or deleted them) or are still pending after `migrate`, so CI
 * never mistakes a silent no-op for a successful deploy.
 */
class MigrateController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $expected = (string) config('app.deploy_token');
        abort_if($expected === '', 404);

        if (! hash_equals($expected, (string) $request->bearerToken())) {
            Log::warning('Deploy migrate: rejected token', ['ip' => $request->ip()]);
            abort(403);
        }

        $shipped = $this->shippedMigrations($request);
        if ($shipped === null) {
            return $this->plain('Expected a JSON body {"migrations": ["<name>", ...]} listing the migration files shipped by this deploy.', 400);
        }

        // The migrator can only run files it can see: a migration lost by the FTP sync
        // makes `migrate` report "Nothing to migrate" and still succeed.
        $missing = array_values(array_diff($shipped, $this->migrationFilesOnDisk()));
        if ($missing !== []) {
            Log::error('Deploy migrate: migration files missing after FTP sync', ['missing' => $missing]);

            return $this->plain('FTP sync did not deliver migration file(s): '.implode(', ', $missing), 500);
        }

        // Overlapping deploys used to be able to POST at once, and the migrator has no
        // cross-process lock of its own. (The cache:clear below also drops this lock's row
        // for this run — acceptable: the workflow serializes deploys via a concurrency group.)
        $lock = Cache::lock('deploy:migrate', 300);
        if (! $lock->get()) {
            return $this->plain('Another deploy migration run is already in progress.', 409);
        }

        try {
            // Shared hosting often caps a web request at ~30s while backfill migrations take
            // longer; run to completion even if the client disconnects first.
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            ignore_user_abort(true);

            Artisan::call('migrate', ['--force' => true]);
            $output = Artisan::output();

            // Belt and braces: never claim success while migrations remain un-applied
            // (e.g. the migrator skipped a file, or the database rejected one silently).
            $pending = $this->pendingMigrations();
            if ($pending !== []) {
                Log::error('Deploy migrate: migrations still pending after run', ['pending' => $pending]);

                return $this->plain($output."\nFAILED: still pending after migrate: ".implode(', ', $pending), 500);
            }

            // Freshly-uploaded config/routes/views won't take effect while stale caches linger.
            foreach (['config:clear', 'cache:clear', 'route:clear', 'view:clear'] as $command) {
                Artisan::call($command);
                $output .= Artisan::output();
            }
        } finally {
            $lock->release();
        }

        Log::info('Deploy migrate: ran migrations and cleared caches', ['ip' => $request->ip()]);

        return $this->plain($output, 200);
    }

    /**
     * Migration names (file names without .php) the deploy claims to have shipped,
     * or null when the body is missing or malformed.
     *
     * @return list<string>|null
     */
    protected function shippedMigrations(Request $request): ?array
    {
        $shipped = $request->input('migrations');

        if (! is_array($shipped) || $shipped === []) {
            return null;
        }

        foreach ($shipped as $name) {
            if (! is_string($name) || preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
                return null;
            }
        }

        return array_values($shipped);
    }

    /**
     * Migration names of the files currently present in database/migrations.
     *
     * @return list<string>
     */
    protected function migrationFilesOnDisk(): array
    {
        return array_map(
            fn (string $file): string => basename($file, '.php'),
            glob(database_path('migrations/*.php')) ?: []
        );
    }

    /**
     * Migration names with no row in the migrations repository after `migrate` ran.
     *
     * @return list<string>
     */
    protected function pendingMigrations(): array
    {
        $migrator = app('migrator');
        $paths = array_unique(array_merge([database_path('migrations')], $migrator->paths()));

        $files = $migrator->getMigrationFiles($paths);

        return array_values(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    private function plain(string $body, int $status): Response
    {
        return response($body, $status)->header('Content-Type', 'text/plain');
    }
}
