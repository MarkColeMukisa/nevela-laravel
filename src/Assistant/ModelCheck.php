<?php

namespace Nevela\Laravel\Assistant;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * The smallest question the assistant's model can be asked: the dashboard's "Test" button, to
 * show the provider, the key and the model work before anyone finds out by asking something.
 * No tools, no conversation, nothing of the app's sent.
 */
final class ModelCheck implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are being tested to see that you answer. Reply with the single word OK.';
    }
}
