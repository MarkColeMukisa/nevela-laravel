<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Auth\Challenges;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Backup\BackupFailed;
use Nevela\Laravel\Backup\Backups;
use Nevela\Laravel\Backup\Schedule;
use Nevela\Laravel\Console\DeployCheckCommand;
use Nevela\Laravel\Notices\Announce;
use Nevela\Laravel\Support\Settings;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The dashboard's Backups page: the copies of the database there are, a new one now, a
 * download, putting one back and removing one. Administrators only: a backup is everything.
 *
 * Downloading, restoring and removing each ask the administrator to confirm it's them
 * (Auth\Confirmation), and restoring and removing name the backup again in ?confirm=, so a
 * stray click or a replayed request can't do it. A download is a ticket first, for one GET
 * by the same person within five minutes, since a browser follows a link with GET, and a
 * GET is never asked to confirm.
 */
final class BackupsController extends Controller
{
    private const TICKET = 'backup-download';

    /** GET _nevela/backups */
    public function index(Request $request): JsonResponse
    {
        $this->allowed($request);
        $problem = Backups::problem();

        return response()->json([
            'data' => Backups::all(),
            'disk' => Backups::diskName(),
            'keep' => Backups::keep(),
            'schedule' => Backups::scheduled() ? Backups::at() : null,
            'driver' => Backups::driver(),
            'problem' => $problem,
            'mayRestore' => Backups::restoreFromDashboard(),
            'automatic' => $this->automatic(),
        ]);
    }

    /**
     * PUT _nevela/backups/schedule: when the automatic backup is made, and how many are kept.
     * Asks the administrator to confirm it's them, and tells the others: turning it off, or
     * keeping fewer, is what someone covering their tracks would do.
     */
    public function schedule(Request $request): JsonResponse
    {
        $this->allowed($request);
        abort_unless(Settings::ready(), 503, 'Run php nevela migrate first: the table the schedule is kept in is missing.');
        $plan = Schedule::validated($request->only(['enabled', 'frequency', 'time', 'weekday', 'day', 'keep']));
        Confirmation::requireForRequest($request);
        $before = Schedule::current();
        Schedule::save($plan, $request->user());
        if ($plan !== $before) {
            Announce::backupScheduleChanged($before, $plan, $request->user());
        }

        return response()->json(['automatic' => $this->automatic()]);
    }

    /** @return array<string, mixed> The plan, when it next runs, and how the last scheduled run went. */
    private function automatic(): array
    {
        $plan = Schedule::current();
        $next = Schedule::nextRun();
        $row = Settings::ready() ? Settings::row(Schedule::KEY) : ['updatedAt' => null, 'updatedBy' => null];
        $by = null;
        if ($row['updatedBy'] !== null) {
            $model = config('auth.providers.users.model');
            $person = is_string($model) && class_exists($model) ? $model::query()->find($row['updatedBy']) : null;
            $by = $person?->name ?? $person?->email ?? null;
        }

        $ran = Cache::get(DeployCheckCommand::HEARTBEAT);

        return $plan + [
            'timezone' => (string) config('app.timezone', 'UTC'),
            'now' => now()->toIso8601String(),
            'nextRun' => $next?->toIso8601String(),
            // Waiting for the scheduler: none has been made since the latest time the plan names.
            'due' => $plan['enabled'] && Schedule::due(),
            // When the scheduler last ran (each five minutes), or null if never: without it, nothing is automatic.
            'schedulerRanAt' => is_int($ran) ? Carbon::createFromTimestamp($ran)->toIso8601String() : null,
            'last' => Schedule::last(),
            'saved' => Schedule::saved(),
            'updatedAt' => $row['updatedAt'],
            'updatedBy' => $by,
            'mayChange' => Settings::ready(),
            'maxKeep' => Schedule::MAX_KEEP,
        ];
    }

    /** POST _nevela/backups: one now. */
    public function store(Request $request): JsonResponse
    {
        $this->allowed($request);

        return response()->json(['data' => $this->attempt(fn () => Backups::make('manual'))], 201);
    }

    /** POST _nevela/backups/{name}/download: after confirming, a ticket for one GET of the file. */
    public function ticket(Request $request, string $name): JsonResponse
    {
        $this->allowed($request);
        $this->found($name);
        Confirmation::requireForRequest($request);
        $ticket = Challenges::start(self::TICKET, ['name' => $name, 'user' => (string) $request->user()->getAuthIdentifier()], 300);

        return response()->json(['path' => "_nevela/backups/{$name}/file?ticket={$ticket}"]);
    }

    /** GET _nevela/backups/{name}/file?ticket=…: the file, once. */
    public function file(Request $request, string $name): StreamedResponse
    {
        $this->allowed($request);
        $ticket = Challenges::take(self::TICKET, (string) $request->query('ticket', ''));
        abort_unless($ticket !== null && $ticket['name'] === $name && $ticket['user'] === (string) $request->user()->getAuthIdentifier(), 403, 'That download link has been used or has run out. Download it again from Backups.');
        $this->found($name);
        Announce::backupDownloaded($name, $request->user());

        return Backups::disk()->download(Backups::path($name), $name, ['Content-Type' => 'application/gzip']);
    }

    /** POST _nevela/backups/{name}/restore?confirm={name} */
    public function restore(Request $request, string $name): JsonResponse
    {
        $this->allowed($request);
        abort_unless(Backups::restoreFromDashboard(), 403, 'This app restores backups only on the server: php nevela backup:restore '.$name);
        $this->found($name);
        abort_unless($request->query('confirm') === $name, 422, 'Name the backup to put back in ?confirm=, to show it is the one meant.');
        Confirmation::requireForRequest($request);
        $safety = $this->attempt(fn () => Backups::restore($name));
        // The person who asked may not be in the copy: they are told with the others, by
        // name taken before, and the answer goes out whatever happened to their token.
        Announce::backupRestored($name, $safety, $request->user());

        return response()->json(['restored' => $name, 'safety' => $safety]);
    }

    /** DELETE _nevela/backups/{name}?confirm={name} */
    public function destroy(Request $request, string $name): JsonResponse
    {
        $this->allowed($request);
        $this->found($name);
        abort_unless($request->query('confirm') === $name, 422, 'Name the backup to remove in ?confirm=, to show it is the one meant.');
        Confirmation::requireForRequest($request);
        $this->attempt(fn () => Backups::delete($name));

        return response()->json(['removed' => $name]);
    }

    private function allowed(Request $request): void
    {
        abort_unless(Access::isAdmin($request->user()), 403, 'Backups are for administrators.');
    }

    private function found(string $name): void
    {
        abort_unless(Backups::exists($name), 404, 'There is no such backup.');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function attempt(callable $work): mixed
    {
        try {
            return $work();
        } catch (BackupFailed $e) {
            abort(str_contains($e->getMessage(), 'already running') ? 409 : 500, $e->getMessage());
        }
    }
}
