<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;
use Nevela\Laravel\Security\Geo;
use Throwable;

/**
 * Fetch MaxMind's free GeoLite2 Country database, or a newer copy of it (Security\Geo).
 *
 * The scheduler runs it twice a week once the account ID and licence key are set: GeoLite's
 * licence asks for a copy to be replaced within 30 days of a new release. A quick check of the
 * date comes first, so an unchanged copy isn't downloaded again (GeoLite allows 30 downloads a
 * day). Where the disk doesn't last between deploys, run it in the build as well.
 */
final class CountriesCommand extends Command
{
    protected $signature = 'nevela:countries {--force : Download even when the copy here is current}';

    protected $description = 'Fetch the free country database the suspicious sign-in checks use (MaxMind GeoLite2 Country)';

    public function handle(): int
    {
        if (! Geo::canFetch()) {
            $this->components->error('Set MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY first: a free GeoLite account at maxmind.com gives both.');

            return self::FAILURE;
        }
        $path = Geo::path();
        $http = fn () => Http::withBasicAuth(Geo::account(), Geo::licenceKey())->timeout(120);

        if (! $this->option('force') && is_file($path)) {
            try {
                // A HEAD request doesn't count towards the day's downloads.
                $released = $http()->head(Geo::SOURCE)->header('Last-Modified');
                if ($released !== '' && Carbon::parse($released)->timestamp <= filemtime($path)) {
                    $this->components->info('The country database is current.');

                    return self::SUCCESS;
                }
            } catch (Throwable) {
                // Couldn't tell: download it.
            }
        }

        $work = storage_path('framework/cache/nevela-countries-'.bin2hex(random_bytes(4)));
        mkdir($work, 0775, true);
        try {
            $archive = $work.'/GeoLite2-Country.tar.gz';
            $response = $http()->sink($archive)->get(Geo::SOURCE);
            if (! $response->successful()) {
                $this->components->error(match ($response->status()) {
                    401, 403 => "MaxMind turned the download down ({$response->status()}): check MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY.",
                    429 => 'MaxMind says too many downloads today. The copy here is unchanged; try again tomorrow.',
                    default => "MaxMind answered {$response->status()}. The copy here is unchanged.",
                });

                return self::FAILURE;
            }
            $found = self::extract($archive, $work);
            if ($found === null) {
                $this->components->error("What came back isn't the country database. The copy here is unchanged.");

                return self::FAILURE;
            }
            is_dir(dirname($path)) || mkdir(dirname($path), 0775, true);
            // Beside the old one first, then swapped in, so a look-up never meets half a file.
            copy($found, $path.'.new');
            rename($path.'.new', $path);
            Geo::forget();
            $this->components->info('Country database updated, kept in '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $path).'.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error("Couldn't fetch the country database: ".$e->getMessage());

            return self::FAILURE;
        } finally {
            self::remove($work);
        }
    }

    /** The .mmdb in the archive, once it opens as a country database; null for anything else. */
    private static function extract(string $archive, string $work): ?string
    {
        $plain = substr($archive, 0, -strlen('.gz'));
        try {
            $gz = new \PharData($archive);
            $tar = $gz->decompress();
            $tar->extractTo($work.'/out', null, true);
        } catch (Throwable) {
            return null;
        } finally {
            // PHP keeps an archive it has opened open until it is let go of: on Windows the
            // folder couldn't be removed afterwards. unlinkArchive closes it as well as deleting it.
            unset($gz, $tar);
            foreach ([$plain, $archive] as $file) {
                try {
                    is_file($file) && \PharData::unlinkArchive($file);
                } catch (Throwable) {
                    // Not one PHP has open: the folder's removal deletes it.
                }
            }
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($work.'/out', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.mmdb')) {
                try {
                    $reader = new Reader($file->getPathname());
                    $type = $reader->metadata()->databaseType;
                    $reader->close();
                } catch (Throwable) {
                    return null;
                }

                return str_contains($type, 'Country') ? $file->getPathname() : null;
            }
        }

        return null;
    }

    /** The work folder goes, as far as it can: tidying up never fails an update that worked. */
    private static function remove(string $dir): void
    {
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
    }
}
