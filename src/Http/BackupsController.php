<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Auth\Challenges;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Backup\BackupFailed;
use Nevela\Laravel\Backup\Backups;
use Nevela\Laravel\Notices\Announce;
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
        ]);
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
