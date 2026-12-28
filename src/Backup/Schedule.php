<?php

namespace Nevela\Laravel\Backup;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Nevela\Laravel\Support\Settings;
use Throwable;

/**
 * When the automatic backup is made, and how many backups are kept.
 *
 * An administrator sets it on the dashboard's Backups page, and it is kept in nevela_settings.
 * Until someone does, it is what config/nevela.php's backups settings say (NEVELA_BACKUP_*):
 * each day at 03:30, keeping 14.
 *
 * The scheduler asks every minute whether one is due (due()): a run is due once the latest
 * time the plan names has passed and there hasn't been a scheduled attempt since. So a run
 * missed while the server was down is made as soon as it is back, and a failed one isn't
 * tried again until the next. Times are the app's timezone (config app.timezone).
 */
final class Schedule
{
    public const KEY = 'backups.schedule';

    /** The latest scheduled attempt: when, whether it worked, and what it made or why not. */
    public const LAST = 'backups.last_scheduled';

    public const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly'];

    /** Days of a month every month has. */
    public const LAST_DAY = 28;

    public const MAX_KEEP = 365;

    /**
     * The plan.
     *
     * @return array{enabled: bool, frequency: string, time: string, weekday: int, day: int, keep: int}
     */
    public static function current(): array
    {
        $plan = self::defaults();
        $saved = self::read(self::KEY);
        if (is_array($saved)) {
            try {
                $plan = self::validated($saved + $plan);
            } catch (ValidationException) {
                // A plan saved by an older or newer version: the defaults rather than nothing.
            }
        }

        return $plan;
    }

    /** @return array{enabled: bool, frequency: string, time: string, weekday: int, day: int, keep: int} */
    public static function defaults(): array
    {
        $time = (string) config('nevela.backups.at', '03:30');

        return [
            'enabled' => filter_var(config('nevela.backups.schedule', true), FILTER_VALIDATE_BOOLEAN),
            'frequency' => 'daily',
            'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : '03:30',
            'weekday' => 0,
            'day' => 1,
            // As the server says, even above MAX_KEEP: only a plan saved on the page is held to that.
            'keep' => max(1, (int) config('nevela.backups.keep', 14)),
        ];
    }

    /** Whether it was set on the dashboard, rather than coming from the config. */
    public static function saved(): bool
    {
        return is_array(self::read(self::KEY));
    }

    /**
     * Check a plan. Throws ValidationException, field by field.
     *
     * @param  array<string, mixed>  $plan
     * @return array{enabled: bool, frequency: string, time: string, weekday: int, day: int, keep: int}
     */
    public static function validated(array $plan): array
    {
        $values = Validator::make($plan, [
            'enabled' => ['required', 'boolean'],
            'frequency' => ['required', 'string', 'in:'.implode(',', self::FREQUENCIES)],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'day' => ['required', 'integer', 'between:1,'.self::LAST_DAY],
            'keep' => ['required', 'integer', 'between:1,'.self::MAX_KEEP],
        ], [
            'time.regex' => 'The time is hours and minutes, such as 02:00.',
            'day.between' => 'The day of the month is from the 1st to the '.self::LAST_DAY.'th, which every month has.',
        ])->validate();

        return [
            'enabled' => filter_var($values['enabled'], FILTER_VALIDATE_BOOLEAN),
            'frequency' => (string) $values['frequency'],
            'time' => (string) $values['time'],
            'weekday' => (int) $values['weekday'],
            'day' => (int) $values['day'],
            'keep' => (int) $values['keep'],
        ];
    }

    /**
     * Save a plan, as the person who changed it. A new time is counted from now: changing it
     * doesn't make one straight away for a time that has already gone. Changing only how many
     * are kept leaves a run that is waiting where it was.
     *
     * @param  array<string, mixed>  $plan
     * @return array{enabled: bool, frequency: string, time: string, weekday: int, day: int, keep: int}
     */
    public static function save(array $plan, mixed $by = null): array
    {
        $plan = self::validated($plan);
        $before = self::current();
        $saved = self::read(self::KEY);
        $timing = ['enabled', 'frequency', 'time', 'weekday', 'day'];
        $sameTiming = array_intersect_key($plan, array_flip($timing)) == array_intersect_key($before, array_flip($timing));
        $since = $sameTiming ? (is_array($saved) && isset($saved['since']) ? $saved['since'] : null) : now()->toAtomString();
        Settings::put(self::KEY, json_encode($plan + ($since === null ? [] : ['since' => $since]), JSON_THROW_ON_ERROR), $by);

        return $plan;
    }

    /** The plan in words: "each Sunday at 02:00, keeping 14". */
    public static function describe(array $plan): string
    {
        if (! $plan['enabled']) {
            return 'off, keeping '.$plan['keep'];
        }
        $day = $plan['day'];
        $ordinal = $day.(in_array($day % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th'));
        $when = match ($plan['frequency']) {
            'weekly' => 'each '.['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$plan['weekday']],
            'monthly' => "on the {$ordinal} of each month",
            'yearly' => 'on 1 January',
            default => 'each day',
        };

        return "{$when} at {$plan['time']}, keeping {$plan['keep']}";
    }

    /** The latest time the plan names, at or before `now`. */
    public static function previous(array $plan, ?Carbon $now = null): Carbon
    {
        $now = ($now ?? now())->copy()->setTimezone(config('app.timezone', 'UTC'));

        return self::at($plan, self::previousDay($plan, $now));
    }

    /** The first time the plan names after `now`. */
    public static function following(array $plan, ?Carbon $now = null): Carbon
    {
        $now = ($now ?? now())->copy()->setTimezone(config('app.timezone', 'UTC'));

        return self::at($plan, self::step($plan, self::previousDay($plan, $now), 1));
    }

    /**
     * The date of the latest run at or before `now`. Each run is worked out from its own date,
     * never carried across from another: a time a daylight-saving change skips runs as late
     * as the clock went forward (02:30 at 03:30) that day only, and a time it repeats runs
     * the first time round.
     */
    private static function previousDay(array $plan, Carbon $now): Carbon
    {
        $today = $now->copy()->startOfDay();
        $day = match ($plan['frequency']) {
            'weekly' => $today->subDays(($now->dayOfWeek - $plan['weekday'] + 7) % 7),
            'monthly' => $today->setDay($plan['day']),
            'yearly' => $today->setDate($now->year, 1, 1),
            default => $today,
        };

        return self::at($plan, $day)->greaterThan($now) ? self::step($plan, $day, -1) : $day;
    }

    private static function step(array $plan, Carbon $day, int $by): Carbon
    {
        $day = $day->copy();

        return match ($plan['frequency']) {
            'weekly' => $day->addWeeks($by),
            'monthly' => $day->addMonthsNoOverflow($by),
            'yearly' => $day->addYears($by),
            default => $day->addDays($by),
        };
    }

    private static function at(array $plan, Carbon $day): Carbon
    {
        [$hour, $minute] = array_map('intval', explode(':', $plan['time']));

        return $day->copy()->setTime($hour, $minute);
    }

    /** Whether the scheduler should make one now. */
    public static function due(?Carbon $now = null): bool
    {
        $plan = self::current();
        if (! $plan['enabled']) {
            return false;
        }
        $previous = self::previous($plan, $now);
        $since = self::since();

        return $since === null || $previous->greaterThan($since);
    }

    /**
     * When the next one is made: the next time the plan names, or now when one is due. Null
     * when the automatic backup is off.
     */
    public static function nextRun(?Carbon $now = null): ?Carbon
    {
        $plan = self::current();
        if (! $plan['enabled']) {
            return null;
        }

        return self::due($now) ? ($now ?? now())->copy() : self::following($plan, $now);
    }

    /** Write down a scheduled attempt. */
    public static function attempted(bool $ok, ?string $name = null, ?string $error = null): void
    {
        $value = json_encode(['at' => now()->toAtomString(), 'ok' => $ok, 'name' => $name, 'error' => $error], JSON_THROW_ON_ERROR);
        if (Settings::ready()) {
            Settings::put(self::LAST, $value);
        } else {
            Cache::forever('nevela:'.self::LAST, $value);
        }
    }

    /**
     * The latest scheduled attempt, or null when there hasn't been one.
     *
     * @return array{at: string, ok: bool, name: ?string, error: ?string}|null
     */
    public static function last(): ?array
    {
        $last = self::read(self::LAST);
        if (! is_array($last) || ! isset($last['at'])) {
            // From before attempts were written down: the latest scheduled backup there is.
            $made = self::latestScheduledBackup();

            return $made === null ? null : ['at' => $made['createdAt'], 'ok' => true, 'name' => $made['name'], 'error' => null];
        }

        return ['at' => (string) $last['at'], 'ok' => (bool) ($last['ok'] ?? false), 'name' => $last['name'] ?? null, 'error' => $last['error'] ?? null];
    }

    /** What the latest run is measured from: the last attempt, or when the plan was saved, whichever is later. */
    private static function since(): ?Carbon
    {
        $times = [];
        if (($last = self::last()) !== null) {
            $times[] = Carbon::parse($last['at']);
        }
        $saved = self::read(self::KEY);
        if (is_array($saved) && isset($saved['since'])) {
            $times[] = Carbon::parse((string) $saved['since']);
        }
        if ($times === []) {
            return null;
        }
        usort($times, fn (Carbon $a, Carbon $b) => $b <=> $a);

        return $times[0];
    }

    /** @return array{name: string, createdAt: string}|null */
    private static function latestScheduledBackup(): ?array
    {
        try {
            foreach (Backups::all() as $backup) {
                if ($backup['reason'] === 'scheduled') {
                    return $backup;
                }
            }
        } catch (Throwable) {
            // A disk that can't be listed: as if there were none.
        }

        return null;
    }

    private static function read(string $key): mixed
    {
        try {
            // While there is no table (a restore of a backup from before it, until the next
            // migrate), and after, until the value is saved to it, it is in the cache.
            $value = (Settings::ready() ? Settings::get($key) : null) ?? Cache::get('nevela:'.$key);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) ? json_decode($value, true) : null;
    }
}
