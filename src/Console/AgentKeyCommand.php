<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Mcp\AgentKeys;

/**
 * An agent key from the terminal, for someone with access to the server: to connect an AI agent
 * on the same machine, or a check that runs the MCP server. People make theirs under
 * Account → AI agents. The key is printed once.
 */
final class AgentKeyCommand extends Command
{
    protected $signature = 'nevela:agent-key {email : Whose key it is: it acts as them}
        {--name=Agent : What the key is called}
        {--writes : It may create, change and delete records}
        {--days= : How many days it lasts (at most what config/nevela.php allows)}';

    protected $description = 'Make a key an AI agent connects to the MCP server with';

    public function handle(): int
    {
        if (! AgentKeys::enabled()) {
            $this->error('The MCP server is switched off (NEVELA_MCP=false).');

            return self::FAILURE;
        }
        $user = Account::findByEmail((string) $this->argument('email'));
        if ($user === null) {
            $this->error('Nobody has that email.');

            return self::FAILURE;
        }
        if (! AgentKeys::mayHave($user)) {
            $this->error('AI agents are for staff, and this account is a customer\'s.');

            return self::FAILURE;
        }
        $days = $this->option('days');
        $made = AgentKeys::create($user, (string) $this->option('name'), (bool) $this->option('writes'), is_numeric($days) ? (int) $days : null);

        $this->line($made['secret']);
        $this->newLine();
        $this->line('<fg=gray>'.($made['key']['writes'] ? 'It may change records.' : 'It may only read.')
            .($made['key']['expiresAt'] ? " It ends {$made['key']['expiresAt']}." : '')
            .' The server is at '.url(trim((string) config('nevela.prefix', 'api'), '/').'/mcp').'</>');

        return self::SUCCESS;
    }
}
