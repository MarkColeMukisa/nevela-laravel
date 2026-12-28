<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Nevela\Laravel\Backup\BackupFailed;
use Nevela\Laravel\Backup\Backups;
use Nevela\Laravel\Backup\Schedule;
use Nevela\Laravel\Notices\Announce;
use Throwable;

/**
 * php nevela backup: a copy of the whole database, now. --list shows the ones there are.
 * The scheduler runs it with --scheduled when the plan on the Backups page says (Backup\Schedule),
 * writes down how it went, and tells the administrators when it fails.
 */
final class BackupCommand extends Command
{
    protected $signature = 'nevela:backup
        {--list : Show the backups there are, instead of making one}
        {--scheduled : Made by the scheduler (the name says so, and a failure is told to the administrators)}';

    protected $description = 'Back up the database now: a gzipped copy on the backups disk (nevela.backups)';

    public function handle(): int
    {
        if ($this->option('list')) {
            return $this->list();
        }

        $scheduled = (bool) $this->option('scheduled');
        // Asked again as it starts: the schedule may have been turned off or moved since the scheduler asked.
        if ($scheduled && ! Schedule::due()) {
            $this->components->info('No backup is due on the schedule.');

            return self::SUCCESS;
        }
        try {
            $made = Backups::make($scheduled ? 'scheduled' : 'cli');
        } catch (Throwable $e) {
            if (! $e instanceof BackupFailed && ! $scheduled) {
                throw $e;
            }
            $this->components->error($e->getMessage());
            // Another backup or a restore was running: the scheduler asks again in a minute.
            if ($scheduled && ! ($e instanceof BackupFailed && Backups::busy($e))) {
                if (! $e instanceof BackupFailed) {
                    report($e);
                }
                Schedule::attempted(false, error: $e->getMessage());
                Announce::backupFailed($e->getMessage());
            }

            return self::FAILURE;
        }
        if ($scheduled) {
            Schedule::attempted(true, $made['name']);
        }

        $this->components->info("Backed up to {$made['name']} (".self::size($made['size']).') on the '.Backups::diskName().' disk. Keeping the latest '.Backups::keep().'.');

        return self::SUCCESS;
    }

    private function list(): int
    {
        $all = Backups::all();
        if ($all === []) {
            $this->components->info('No backups yet. Make one with: php nevela backup');

            return self::SUCCESS;
        }
        $this->table(['Name', 'Size', 'Made'], array_map(fn (array $b) => [$b['name'], self::size($b['size']), $b['createdAt']], $all));
        $this->line('  On the '.Backups::diskName().' disk, in '.Backups::folder().'/. Put one back with: php nevela backup:restore <name>');

        return self::SUCCESS;
    }

    public static function size(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($bytes < 1024 || $unit === 'GB') {
                return ($unit === 'B' ? $bytes : number_format($bytes, 1))." {$unit}";
            }
            $bytes /= 1024;
        }

        return "{$bytes} B";
    }
}
