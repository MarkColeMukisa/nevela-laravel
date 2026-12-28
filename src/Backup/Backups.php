<?php

namespace Nevela\Laravel\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Nevela\Laravel\Support\SchemaFacts;
use Nevela\Laravel\Support\Settings;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Copies of the whole database, kept on a Laravel disk (nevela.backups): made on its schedule by
 * the scheduler, on demand by `php nevela backup` or the dashboard's Backups page, and put
 * back by `php nevela backup:restore` or that page.
 *
 * One file per copy, gzipped, named for when it was made and why:
 * `2026-12-26-033000-scheduled.sql.gz`. SQLite is copied with VACUUM INTO, which is safe
 * while the app is writing; MySQL and MariaDB with mysqldump (or mariadb-dump); Postgres with
 * pg_dump. Those two tools have to be on the server: deploy:check says when one isn't. The
 * password reaches them in the environment (MYSQL_PWD, PGPASSWORD), never on a command line
 * another user of the server could read.
 *
 * Putting one back replaces every table with the copy's. A copy of the database as it is
 * now is made first, `…-before-restore`, so a restore can itself be undone. On SQLite and
 * Postgres the restore is one transaction: it happens whole or not at all. MySQL can't undo
 * a dropped table, so the app is in maintenance mode meanwhile there.
 */
final class Backups
{
    /** A copy's name: when, why, and what kind of database it is of. */
    public const NAME = '/^\d{4}-\d{2}-\d{2}-\d{6}-[a-z]+(?:-[a-z]+)*\.(sql|sqlite)\.gz$/';

    /** Why a copy was made, as its name says. */
    public const REASONS = ['scheduled', 'manual', 'cli', 'before-restore'];

    private const LOCK = 'nevela:backups';

    /** The disk the copies are kept on. */
    public static function diskName(): string
    {
        return (string) config('nevela.backups.disk', 'local');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /** The folder on it. */
    public static function folder(): string
    {
        return trim((string) config('nevela.backups.folder', 'nevela-backups'), '/');
    }

    /** How many copies are kept: the oldest goes once there is one more. Set on the Backups page, or nevela.backups.keep. */
    public static function keep(): int
    {
        return Schedule::current()['keep'];
    }

    /** Whether the scheduler makes them (Schedule). */
    public static function scheduled(): bool
    {
        return Schedule::current()['enabled'];
    }

    /** The time of day it makes them, in the app's timezone. */
    public static function at(): string
    {
        return Schedule::current()['time'];
    }

    /** Whether an administrator may restore one from the dashboard. Off: only from the server, with backup:restore. */
    public static function restoreFromDashboard(): bool
    {
        return filter_var(config('nevela.backups.restore_from_dashboard', true), FILTER_VALIDATE_BOOLEAN);
    }

    public static function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    /** The program that makes a copy on this database, or null for SQLite, which needs none. */
    public static function dumpTool(): ?string
    {
        return match (self::driver()) {
            'pgsql' => 'pg_dump',
            'mysql' => 'mysqldump',
            'mariadb' => self::find('mariadb-dump') !== null ? 'mariadb-dump' : 'mysqldump',
            default => null,
        };
    }

    /** The program that loads one back, or null for SQLite. */
    public static function loadTool(): ?string
    {
        return match (self::driver()) {
            'pgsql' => 'psql',
            'mysql' => 'mysql',
            'mariadb' => self::find('mariadb') !== null ? 'mariadb' : 'mysql',
            default => null,
        };
    }

    /** Why a copy can't be made here, or null when it can. */
    public static function problem(): ?string
    {
        $driver = self::driver();
        if (! in_array($driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true)) {
            return "Backups work on SQLite, MySQL, MariaDB and Postgres. This database is {$driver}.";
        }
        foreach (array_filter([self::dumpTool(), self::loadTool()]) as $tool) {
            if (self::find($tool) === null) {
                return "{$tool} isn't installed on this server, and backups of a {$driver} database need it. Install the database's client tools (on Debian or Ubuntu: apt install ".($driver === 'pgsql' ? 'postgresql-client' : 'mariadb-client').'), or point nevela.backups.binaries at the folder it is in.';
            }
        }

        return null;
    }

    /**
     * The copies there are, the latest first.
     *
     * @return list<array{name: string, size: int, createdAt: string, reason: string, kind: string}>
     */
    public static function all(): array
    {
        $disk = self::disk();
        $entries = [];
        foreach ($disk->files(self::folder()) as $path) {
            $name = basename($path);
            if (preg_match(self::NAME, $name) !== 1) {
                continue;
            }
            $entries[] = self::describe($name);
        }
        usort($entries, fn (array $a, array $b) => strcmp($b['name'], $a['name']));

        return $entries;
    }

    /** @return array{name: string, size: int, createdAt: string, reason: string, kind: string} */
    public static function describe(string $name): array
    {
        $disk = self::disk();
        $path = self::path($name);
        preg_match('/^(\d{4})-(\d{2})-(\d{2})-(\d{2})(\d{2})(\d{2})-(.+)\.(sql|sqlite)\.gz$/', $name, $m);

        return [
            'name' => $name,
            'size' => (int) $disk->size($path),
            'createdAt' => Carbon::createFromTimestamp($disk->lastModified($path))->toAtomString(),
            'reason' => $m[7] ?? 'manual',
            'kind' => ($m[8] ?? 'sql') === 'sqlite' ? 'SQLite' : 'SQL',
        ];
    }

    /** Whether `name` is a copy that is there. Anything not shaped like one's name is not. */
    public static function exists(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && self::disk()->exists(self::path($name));
    }

    public static function path(string $name): string
    {
        return self::folder().'/'.basename($name);
    }

    /**
     * Make a copy now. `reason`: one of REASONS, which goes in its name.
     *
     * @return array{name: string, size: int, createdAt: string, reason: string, kind: string}
     */
    public static function make(string $reason = 'manual'): array
    {
        return self::locked(fn () => self::makeUnlocked($reason));
    }

    /**
     * Put a copy back: every table becomes what it was then. A copy of the database as it is
     * now is made first, and its name returned, so this can be undone.
     */
    public static function restore(string $name): string
    {
        if (! self::exists($name)) {
            throw new BackupFailed("There is no backup called {$name}.");
        }

        return self::locked(function () use ($name) {
            $driver = self::driver();
            $isSqlite = str_ends_with($name, '.sqlite.gz');
            if ($isSqlite !== ($driver === 'sqlite')) {
                throw new BackupFailed($isSqlite ? "{$name} is a copy of a SQLite database, and this one is {$driver}." : "{$name} is a copy of a {$driver} database's SQL, and this one is SQLite.");
            }
            // The one being put back is kept even if it is the oldest: the safety copy mustn't push it out.
            $safety = self::makeUnlocked('before-restore', $name)['name'];
            $schedule = self::scheduleRows();

            $raw = self::temp();
            try {
                self::gunzip($name, $raw);
                $down = false;
                if (in_array($driver, ['mysql', 'mariadb'], true) && ! app()->isDownForMaintenance()) {
                    Artisan::call('down', ['--retry' => 15]);
                    $down = true;
                }
                try {
                    match ($driver) {
                        'sqlite' => self::loadSqlite($raw),
                        'pgsql' => self::loadPostgres($raw),
                        default => self::loadMysql($raw),
                    };
                    self::keepSchedule($schedule);
                } finally {
                    if ($down) {
                        Artisan::call('up');
                    }
                }
            } finally {
                @unlink($raw);
            }

            return $safety;
        });
    }

    /** Remove one copy. */
    public static function delete(string $name): void
    {
        if (! self::exists($name)) {
            throw new BackupFailed("There is no backup called {$name}.");
        }
        self::disk()->delete(self::path($name));
    }

    /** Keep the newest `keep()`, and never `$just`, the one that was just made. Returns how many went. */
    public static function prune(?string $just = null, ?string $also = null): int
    {
        $removed = 0;
        foreach (array_slice(self::all(), self::keep()) as $old) {
            if ($old['name'] !== $just && $old['name'] !== $also) {
                self::disk()->delete(self::path($old['name']));
                $removed++;
            }
        }

        return $removed;
    }

    /** @return array{name: string, size: int, createdAt: string, reason: string, kind: string} */
    private static function makeUnlocked(string $reason, ?string $keepToo = null): array
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new BackupFailed("A backup's reason is one of: ".implode(', ', self::REASONS).'.');
        }
        if (($problem = self::problem()) !== null) {
            throw new BackupFailed($problem);
        }
        $driver = self::driver();
        $extension = $driver === 'sqlite' ? 'sqlite' : 'sql';
        // Names sort as they were made: never at or before the latest, even within one second.
        $when = now();
        $latest = self::all()[0]['name'] ?? null;
        if ($latest !== null) {
            $then = Carbon::createFromFormat('Y-m-d-His', substr($latest, 0, 17));
            if ($then !== null && $then->greaterThanOrEqualTo($when->copy()->startOfSecond())) {
                $when = $then->addSecond();
            }
        }
        do {
            $name = $when->format('Y-m-d-His')."-{$reason}.{$extension}.gz";
            $when = $when->addSecond();
        } while (self::disk()->exists(self::path($name)));

        $raw = self::temp();
        $packed = self::temp();
        try {
            match ($driver) {
                'sqlite' => DB::statement('VACUUM INTO '.DB::connection()->getPdo()->quote($raw)),
                'pgsql' => self::dumpPostgres($raw),
                default => self::dumpMysql($raw),
            };
            self::gzip($raw, $packed);
            $stream = fopen($packed, 'rb');
            try {
                if (! self::disk()->writeStream(self::path($name), $stream)) {
                    throw new BackupFailed("Couldn't write the backup to the ".self::diskName().' disk.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            @unlink($raw);
            @unlink($packed);
        }
        self::prune($name, $keepToo);

        return self::describe($name);
    }

    /**
     * The schedule and its last run, as they are before a restore. A restore puts every
     * table back, nevela_settings too: without this, putting back an old backup would quietly
     * bring back the schedule it had, which might be off, or keep fewer.
     *
     * @return list<array<string, mixed>>
     */
    private static function scheduleRows(): array
    {
        $rows = Settings::ready()
            ? DB::table(Settings::TABLE)->whereIn('key', [Schedule::KEY, Schedule::LAST])->get()->map(fn ($row) => (array) $row)->keyBy('key')->all()
            : [];
        // Kept in the cache by an earlier restore, before the table was there: still the schedule.
        foreach ([Schedule::KEY, Schedule::LAST] as $key) {
            if (! isset($rows[$key]) && is_string($value = Cache::get('nevela:'.$key))) {
                $rows[$key] = ['key' => $key, 'value' => $value, 'updated_by' => null, 'updated_at' => now()];
            }
        }

        return array_values($rows);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private static function keepSchedule(array $rows): void
    {
        // The restored database may be from before the table, and "it's there" is remembered.
        SchemaFacts::forget();
        $keys = [Schedule::KEY, Schedule::LAST];
        if (Settings::ready()) {
            DB::table(Settings::TABLE)->whereIn('key', $keys)->delete();
            if ($rows !== []) {
                DB::table(Settings::TABLE)->insert($rows);
            }
        } else {
            // No table to put them in until the next migrate: kept where Schedule reads them meanwhile.
            foreach ($rows as $row) {
                Cache::forever('nevela:'.$row['key'], $row['value']);
            }
        }
        foreach ($keys as $key) {
            Settings::forget($key);
        }
    }

    /** Whether a failure was only that another backup or a restore was running. */
    public static function busy(BackupFailed $e): bool
    {
        return $e->getMessage() === self::BUSY;
    }

    private const BUSY = 'A backup or a restore is already running. Try again when it has finished.';

    /** One backup or restore at a time, on every server the app runs on. */
    private static function locked(callable $work): mixed
    {
        $lock = Cache::lock(self::LOCK, 3600);
        if (! $lock->get()) {
            throw new BackupFailed(self::BUSY);
        }
        try {
            @set_time_limit(0);

            return $work();
        } finally {
            $lock->release();
        }
    }

    // ---- The database's own tools -------------------------------------------------------

    /** @return array<string, mixed> */
    private static function connection(): array
    {
        return DB::connection()->getConfig();
    }

    private static function dumpPostgres(string $to): void
    {
        $c = self::connection();
        self::run([
            self::find('pg_dump'), '--no-owner', '--no-privileges', '--clean', '--if-exists', '--format=plain', "--file={$to}",
            ...self::postgresTarget($c),
        ], self::postgresEnv($c));
    }

    private static function loadPostgres(string $from): void
    {
        $c = self::connection();
        // The tables the copy doesn't have (made by a later migration) go too, or the next
        // migrate would find them in its way. One transaction with the copy itself.
        $drop = self::temp();
        file_put_contents($drop, <<<'SQL'
        DO $$ DECLARE r record; BEGIN
          FOR r IN SELECT tablename FROM pg_tables WHERE schemaname = current_schema() LOOP
            EXECUTE 'DROP TABLE IF EXISTS ' || quote_ident(r.tablename) || ' CASCADE';
          END LOOP;
        END $$;

        SQL);
        $copy = self::forThisServer($from);
        try {
            self::run([
                self::find('psql'), '--quiet', '--no-psqlrc', '--single-transaction', '--set=ON_ERROR_STOP=1', "--file={$drop}", "--file={$copy}",
                ...self::postgresTarget($c),
            ], self::postgresEnv($c) + ['PGOPTIONS' => '-c client_min_messages=warning']);
        } finally {
            @unlink($drop);
            @unlink($copy);
        }
        DB::reconnect();
    }

    /**
     * The dump without the settings a server older than the pg_dump that made it doesn't know.
     * pg_dump 17 and later write SET transaction_timeout = 0 (the default) in every dump's
     * header, and Postgres 16 and earlier refuse it. Only the header is looked at.
     */
    private static function forThisServer(string $dump): string
    {
        $copy = self::temp();
        $in = fopen($dump, 'rb');
        $out = fopen($copy, 'wb');
        if ($in === false || $out === false) {
            throw new BackupFailed("Couldn't read the unpacked backup.");
        }
        try {
            for ($line = 0; $line < 64 && ($text = fgets($in)) !== false; $line++) {
                if (preg_match('/^SET transaction_timeout = \d+;\R?$/', $text) !== 1) {
                    fwrite($out, $text);
                }
            }
            stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }

        return $copy;
    }

    /** @return list<string> */
    private static function postgresTarget(array $c): array
    {
        return array_values(array_filter([
            isset($c['host']) && $c['host'] !== '' ? '--host='.(is_array($c['host']) ? $c['host'][0] : $c['host']) : null,
            isset($c['port']) && $c['port'] !== '' ? '--port='.$c['port'] : null,
            isset($c['username']) && $c['username'] !== '' ? '--username='.$c['username'] : null,
            '--dbname='.$c['database'],
        ]));
    }

    /** @return array<string, string> */
    private static function postgresEnv(array $c): array
    {
        return array_filter([
            'PGPASSWORD' => (string) ($c['password'] ?? ''),
            'PGSSLMODE' => (string) ($c['sslmode'] ?? ''),
        ], fn (string $value) => $value !== '');
    }

    private static function dumpMysql(string $to): void
    {
        $c = self::connection();
        self::run([
            self::find((string) self::dumpTool()), '--single-transaction', '--quick', '--routines', '--triggers', '--no-tablespaces', '--skip-comments', "--result-file={$to}",
            ...self::mysqlTarget($c), (string) $c['database'],
        ], self::mysqlEnv($c));
    }

    private static function loadMysql(string $from): void
    {
        $c = self::connection();
        // Every table goes first, as on Postgres: the copy then makes the ones it has.
        $drops = array_map(fn (string $table) => 'DROP TABLE IF EXISTS `'.str_replace('`', '``', $table).'`;', Schema::getTableListing(schemaQualified: false));
        $input = fopen('php://temp', 'w+b');
        fwrite($input, "SET FOREIGN_KEY_CHECKS=0;\n".implode("\n", $drops)."\n");
        $source = fopen($from, 'rb');
        stream_copy_to_stream($source, $input);
        fclose($source);
        fwrite($input, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        rewind($input);
        try {
            self::run([self::find((string) self::loadTool()), ...self::mysqlTarget($c), (string) $c['database']], self::mysqlEnv($c), $input);
        } finally {
            fclose($input);
        }
        DB::reconnect();
    }

    /** @return list<string> */
    private static function mysqlTarget(array $c): array
    {
        if (! empty($c['unix_socket'])) {
            return ['--socket='.$c['unix_socket'], '--user='.($c['username'] ?? '')];
        }

        return array_values(array_filter([
            '--host='.(is_array($c['host'] ?? null) ? $c['host'][0] : ($c['host'] ?? '127.0.0.1')),
            isset($c['port']) && $c['port'] !== '' ? '--port='.$c['port'] : null,
            '--user='.($c['username'] ?? ''),
        ]));
    }

    /** @return array<string, string> */
    private static function mysqlEnv(array $c): array
    {
        return ($c['password'] ?? '') !== '' ? ['MYSQL_PWD' => (string) $c['password']] : [];
    }

    /**
     * SQLite: the copy is attached, and in one transaction every table here is dropped and
     * made again from it, with its rows, then its indexes, triggers and views. The database
     * file itself is never swapped, so nothing else holding it open is left pointing at the
     * wrong file, which on Windows would be refused anyway.
     */
    private static function loadSqlite(string $from): void
    {
        $db = DB::connection();
        $pdo = $db->getPdo();
        $keys = (int) ($db->selectOne('PRAGMA foreign_keys')->foreign_keys ?? 0);
        $db->statement('ATTACH DATABASE '.$pdo->quote($from).' AS nevela_backup');
        try {
            $db->statement('PRAGMA foreign_keys = OFF');
            $db->transaction(function () use ($db) {
                $here = $db->select("SELECT type, name FROM main.sqlite_master WHERE name NOT LIKE 'sqlite_%' AND type IN ('view', 'trigger', 'table') ORDER BY CASE type WHEN 'table' THEN 1 ELSE 0 END");
                foreach ($here as $object) {
                    $db->statement('DROP '.strtoupper($object->type).' IF EXISTS main.'.self::quoteSqlite($object->name));
                }
                $there = $db->select("SELECT type, name, sql FROM nevela_backup.sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY CASE type WHEN 'table' THEN 0 WHEN 'index' THEN 1 ELSE 2 END");
                foreach ($there as $object) {
                    $db->statement($object->sql);
                    if ($object->type === 'table') {
                        $table = self::quoteSqlite($object->name);
                        $db->statement("INSERT INTO main.{$table} SELECT * FROM nevela_backup.{$table}");
                    }
                }
                // Where AUTOINCREMENT tables had got to, so a new row doesn't take an old id.
                if ($db->selectOne("SELECT 1 AS yes FROM nevela_backup.sqlite_master WHERE name = 'sqlite_sequence'") !== null
                    && $db->selectOne("SELECT 1 AS yes FROM main.sqlite_master WHERE name = 'sqlite_sequence'") !== null) {
                    $db->statement('DELETE FROM main.sqlite_sequence');
                    $db->statement('INSERT INTO main.sqlite_sequence SELECT * FROM nevela_backup.sqlite_sequence');
                }
            });
        } finally {
            $db->statement('PRAGMA foreign_keys = '.($keys === 1 ? 'ON' : 'OFF'));
            $db->statement('DETACH DATABASE nevela_backup');
        }
    }

    private static function quoteSqlite(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    // ---- Files and programs -------------------------------------------------------------

    /** Where a program is: nevela.backups.binaries first, then the PATH. */
    public static function find(string $program): ?string
    {
        $folder = trim((string) config('nevela.backups.binaries', ''));
        $finder = new ExecutableFinder;

        return $finder->find($program, null, $folder !== '' ? [$folder] : []);
    }

    /**
     * @param  list<string|null>  $command
     * @param  array<string, string>  $env
     * @param  resource|null  $input
     */
    private static function run(array $command, array $env, $input = null): void
    {
        if (in_array(null, $command, true)) {
            throw new BackupFailed((string) self::problem());
        }
        $process = new Process($command, base_path(), $env, $input, null);
        $process->run();
        if (! $process->isSuccessful()) {
            $said = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            foreach ($env as $secret) {
                $said = str_replace($secret, '••••', $said);
            }
            throw new BackupFailed(basename((string) $command[0]).' failed: '.mb_substr($said, -600));
        }
    }

    /** A path in the temporary folder that nothing is at yet. */
    private static function temp(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nevela-backup-');
        if ($path === false) {
            throw new BackupFailed("Couldn't make a file in the temporary folder.");
        }
        @unlink($path);

        return $path;
    }

    private static function gzip(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = gzopen($to, 'wb6');
        if ($in === false || $out === false) {
            throw new BackupFailed("Couldn't compress the backup.");
        }
        try {
            while (! feof($in)) {
                gzwrite($out, (string) fread($in, 1 << 20));
            }
        } finally {
            fclose($in);
            gzclose($out);
        }
    }

    /** A copy on the disk, unpacked to `to`. */
    private static function gunzip(string $name, string $to): void
    {
        $packed = self::temp();
        try {
            $from = self::disk()->readStream(self::path($name));
            $file = fopen($packed, 'wb');
            if (! is_resource($from) || $file === false) {
                throw new BackupFailed("Couldn't read {$name}.");
            }
            stream_copy_to_stream($from, $file);
            fclose($from);
            fclose($file);
            $in = gzopen($packed, 'rb');
            $out = fopen($to, 'wb');
            if ($in === false || $out === false) {
                throw new BackupFailed("Couldn't unpack {$name}.");
            }
            try {
                while (! gzeof($in)) {
                    $chunk = gzread($in, 1 << 20);
                    if ($chunk === false) {
                        throw new BackupFailed("{$name} is damaged: it doesn't unpack.");
                    }
                    fwrite($out, $chunk);
                }
            } finally {
                gzclose($in);
                fclose($out);
            }
        } catch (BackupFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BackupFailed("Couldn't read {$name}: ".$e->getMessage());
        } finally {
            @unlink($packed);
        }
    }
}
