<?php

namespace Nevela\Laravel\Chat;

use Closure;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Auth\Web;

/**
 * Who the assistant answers in a chat app: a chat account connected to a member of staff
 * (Account → Chat apps), and only in a direct message unless channels are allowed. Anyone
 * else is told what to do, once per message they address to it, and nothing is run for them:
 * no model is asked, nothing in the app is looked at.
 */
final class OnlyConnectedStaff
{
    public function handle(BotEvent $event, Closure $next): mixed
    {
        // An app without all its keys isn't listened to; nothing from it is believed, or answered.
        if (! Chat::configured($event->thread()->connection())) {
            return null;
        }
        $asks = $event instanceof Message || $event instanceof Command || $event instanceof Action;
        $person = $event->account();
        $app = Chat::label($event->thread()->connection());

        $refusal = match (true) {
            // An app without a dashboard (a mobile app alone) connects from the phone's More → Chat apps.
            $person === null => "To ask me here, connect your {$app} account to ".config('app.name').' first: '
                .(Web::exists() ? 'open '.Web::urlFor(true, '/dashboard/account/chat') : 'open the app on your phone, go to More → Chat apps,')
                ." and press Connect next to {$app}.",
            ! Assistant::mayUse($person) => 'The assistant is for staff.',
            ! Assistant::configured() => "The assistant isn't set up yet: its model needs a key".(Assistant::keyVariable() ? ' ('.Assistant::keyVariable().')' : '').'.',
            ! $event->isDirectMessage() && ! Chat::channels() => 'I answer in direct messages, so what I find in '.config('app.name').' stays between us. Send me a direct message.',
            default => null,
        };
        if ($refusal === null) {
            return $next($event);
        }
        if ($asks) {
            $this->tell($event, $refusal);
        }

        return null;
    }

    /** Only to the person: privately where the app allows it, else in the chat they wrote in. */
    private function tell(BotEvent $event, string $text): void
    {
        $thread = $event->thread();
        if ($event->isDirectMessage()) {
            $thread->send($text);

            return;
        }
        try {
            $thread->sendEphemeral($text, $event->user());
        } catch (UnsupportedCapabilityException) {
            $thread->send($text);
        }
    }
}
