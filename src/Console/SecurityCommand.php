<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Nevela\Laravel\Security\Addresses;
use Nevela\Laravel\Security\SignIns;

/**
 * The block list from the command line (Security\Addresses): the way back in when a block
 * keeps an administrator out of the dashboard.
 *
 *   php nevela security blocked                       the blocks in force
 *   php nevela security unblock 203.0.113.7           clear an address's blocks
 *   php nevela security block 203.0.113.7 --minutes=60 --note="…"
 *   php nevela security sign-ins --days=7 --level=medium   sign-ins and how risky each looked
 */
final class SecurityCommand extends Command
{
    protected $signature = 'nevela:security
        {action : blocked, block, unblock or sign-ins}
        {address? : An address, such as 203.0.113.7, or an IPv6 address (blocked by its /64)}
        {--minutes= : How long a block lasts. Left out: until it is cleared}
        {--note= : Why, for whoever reads the list later}
        {--days=7 : sign-ins: how many days back}
        {--level= : sign-ins: medium (medium and high) or high only}';

    protected $description = 'See, add to and clear the list of blocked addresses, and see how risky sign-ins looked';

    public function handle(): int
    {
        if ($this->argument('action') === 'sign-ins') {
            return $this->signIns();
        }
        if (! Addresses::ready()) {
            $this->components->error('The block list needs a migration that has not been run: php nevela migrate');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'blocked' => $this->list(),
            'block' => $this->block(),
            'unblock' => $this->unblock(),
            default => $this->wrong(),
        };
    }

    private function list(): int
    {
        $blocks = Addresses::current();
        if ($blocks === []) {
            $this->components->info('No address is blocked.');

            return self::SUCCESS;
        }
        $this->table(['Address', 'Why', 'Until', 'Blocked', 'Note'], array_map(fn ($b) => [
            $b['address'], $b['reason'], $b['until'] ?? 'cleared by hand', $b['blockedAt'], $b['note'] ?? '',
        ], $blocks));

        return self::SUCCESS;
    }

    private function block(): int
    {
        $key = Addresses::parse((string) $this->argument('address'));
        if ($key === null) {
            $this->components->error('Name an address to block, such as: php nevela security block 203.0.113.7');

            return self::FAILURE;
        }
        if (Addresses::exempt($key)) {
            $this->components->error("{$key} is never blocked: it is this computer, or on the exempt list (nevela.security.exempt).");

            return self::FAILURE;
        }
        $minutes = (int) $this->option('minutes');
        Addresses::block($key, 'manual', $minutes > 0 ? $minutes : null, null, $this->option('note') ?: null);
        $this->components->info("{$key} is blocked".($minutes > 0 ? " for {$minutes} minutes." : ' until it is cleared.'));

        return self::SUCCESS;
    }

    private function unblock(): int
    {
        $key = Addresses::parse((string) $this->argument('address'));
        if ($key === null) {
            $this->components->error('Name the address to clear, such as: php nevela security unblock 203.0.113.7');

            return self::FAILURE;
        }
        $cleared = Addresses::unblock($key);
        $this->components->info($cleared > 0 ? "{$key} can reach the app again." : "{$key} wasn't blocked.");

        return self::SUCCESS;
    }

    private function signIns(): int
    {
        if (! SignIns::ready()) {
            $this->components->error(SignIns::mode() === 'off'
                ? 'Sign-ins are not recorded: NEVELA_SUSPICIOUS_SIGN_INS is off.'
                : 'Sign-ins need a migration that has not been run: php nevela migrate');

            return self::FAILURE;
        }
        $level = $this->option('level');
        $rows = SignIns::recent(max(1, (int) $this->option('days')), is_string($level) ? strtolower($level) : null);
        if ($rows === []) {
            $this->components->info('No sign-ins to show.');

            return self::SUCCESS;
        }
        // Asked: stopped for an emailed code (high, mode "on"). "not given" is one still waiting, or that never came.
        $this->table(['When', 'Who', 'How', 'Device', 'Address', 'Country', 'Score', 'Why', 'Code'], array_map(fn ($r) => [
            $r['at'], $r['email'] ?? '(deleted)', $r['method'], $r['device'], $r['address'] ?? '', $r['country'] ?? '',
            $r['score'].' '.$r['level'], implode(', ', $r['reasons']),
            match ($r['step']) { 'asked' => 'not given', 'passed' => 'given', default => '' },
        ], $rows));

        return self::SUCCESS;
    }

    private function wrong(): int
    {
        $this->components->error('Say what to do: blocked, block, unblock or sign-ins.');

        return self::FAILURE;
    }
}
