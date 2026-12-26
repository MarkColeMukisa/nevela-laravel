<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Nevela\Laravel\Backup\BackupFailed;
use Nevela\Laravel\Backup\Backups;
use Nevela\Laravel\Notices\Announce;

/**
 * php nevela backup:restore <name>: put a backup back. Every table becomes what it was then;
 * a backup of the database as it is now is made first, so this can be undone the same way.
 */
final class BackupRestoreCommand extends Command
{
    protected $signature = 'nevela:backup:restore
        {name? : The backup to put back, as php nevela backup --list shows it}
        {--latest : The latest backup}
        {--force : Don\'t ask first}';

    protected $description = 'Put a backup of the database back, replacing every table (a backup of now is made first)';

    public function handle(): int
    {
        $name = $this->argument('name');
        if ($this->option('latest')) {
            $name = Backups::all()[0]['name'] ?? null;
            if ($name === null) {
                $this->components->error('There are no backups yet.');

                return self::FAILURE;
            }
        }
        if (! is_string($name) || $name === '') {
            $this->components->error('Name the backup to put back, or use --latest. The backups: php nevela backup --list');

            return self::FAILURE;
        }
        if (! Backups::exists($name)) {
            $this->components->error("There is no backup called {$name}. The backups: php nevela backup --list");

            return self::FAILURE;
        }

        $this->components->warn("Every table in the database becomes what it was in {$name}. Anything changed since is replaced; a backup of now is made first.");
        if (! $this->option('force') && ! $this->confirm('Put it back?', false)) {
            $this->components->info('Nothing was changed.');

            return self::SUCCESS;
        }

        try {
            $safety = Backups::restore($name);
        } catch (BackupFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        Announce::backupRestored($name, $safety, null);
        $this->components->info("Restored {$name}. The database as it was just before is in {$safety}: php nevela backup:restore {$safety} puts it back.");

        return self::SUCCESS;
    }
}
