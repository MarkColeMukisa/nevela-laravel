<?php

namespace Nevela\Laravel\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\Sessions;
use Nevela\Laravel\Chat\Chat;
use Nevela\Laravel\Push\Push;
use Nevela\Laravel\Support\Key;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * Accounts that were closed, and the emails that may not have a new one.
 *
 * A closed account is kept: its owner closed it, or someone deleted it from the Users
 * screen. It can't sign in, is signed out everywhere and is no longer among the users,
 * and it can be restored with everything it had. Removing it for good deletes the account
 * and leaves a fingerprint of its email behind, so that signing up again with the same
 * address is refused until someone allows it.
 *
 * The fingerprint is an HMAC of the address keyed with the app key: the address can't be
 * read back from it, and it is of no use to anyone holding only the database.
 */
final class ClosedAccounts
{
    public const BLOCKED = 'nevela_blocked_emails';

    /**
     * Whether the app has run the migration this needs. Until it has, deleting a user
     * removes them as it always did, and nothing here is offered.
     */
    public static function ready(): bool
    {
        $model = Account::model();
        if (! class_exists($model)) {
            return false;
        }

        // Only "yes" is remembered, across requests: the column can arrive at any time.
        return SchemaFacts::hasTable(self::BLOCKED) && SchemaFacts::hasColumn((new $model)->getTable(), 'closed_at');
    }

    /** For tests that add and drop the tables within one process. */
    public static function reset(): void
    {
        SchemaFacts::forget();
    }

    public static function isClosed(mixed $user): bool
    {
        $attributes = is_object($user) && method_exists($user, 'getAttributes') ? $user->getAttributes() : [];

        return isset($attributes['closed_at']);
    }

    /** The app's users, without the closed ones. */
    public static function open(): Builder
    {
        return Account::model()::query()->when(self::ready(), fn (Builder $query) => $query->whereNull('closed_at'));
    }

    /** Only the closed ones. Nobody, in an app that keeps none. */
    public static function closed(): Builder
    {
        return Account::model()::query()->when(self::ready(), fn (Builder $query) => $query->whereNotNull('closed_at'), fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    /** @return list<string> The ids of the closed accounts, as the roles table keeps ids: text. */
    public static function ids(): array
    {
        if (! self::ready()) {
            return [];
        }
        $model = Account::model();

        return self::closed()->pluck((new $model)->getKeyName())->map(fn ($id) => (string) $id)->all();
    }

    /**
     * An address as the person behind it, for telling whether two are the same mailbox:
     * lower case, without a "+tag", and for Gmail without the dots it ignores. So closing
     * mark@gmail.com also covers m.ark+new@gmail.com.
     */
    public static function canonical(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $plain = explode('+', $local, 2)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $plain = str_replace('.', '', $plain);
            $domain = 'gmail.com';
        }

        return ($plain !== '' ? $plain : $local).'@'.$domain;
    }

    public static function fingerprint(string $email): string
    {
        return hash_hmac('sha256', self::canonical($email), (string) config('app.key'));
    }

    /**
     * The fingerprint an email has now, and the ones it had under the app's earlier keys
     * (APP_PREVIOUS_KEYS). An email blocked before the key was rotated is still blocked.
     *
     * @return list<string>
     */
    public static function fingerprints(string $email): array
    {
        $canonical = self::canonical($email);
        $keys = [(string) config('app.key'), ...array_filter((array) config('app.previous_keys', []), 'is_string')];

        return array_values(array_unique(array_map(fn (string $key) => hash_hmac('sha256', $canonical, $key), $keys)));
    }

    /** "m•••@gmail.com": enough to recognise an address by, and not the address. */
    public static function hint(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');

        return $at === false || $at === 0 ? '•••' : mb_substr($email, 0, 1).'•••'.substr($email, $at);
    }

    /**
     * What stands in the way of a new account with this email: "closed" when a closed
     * account has it and could be restored, "blocked" when its account was removed for
     * good, and null when nothing does.
     *
     * @param  mixed  $except  An account whose own email this may be
     */
    public static function standing(string $email, mixed $except = null): ?string
    {
        if (! self::ready()) {
            return null;
        }
        // An entry for a closed account first: that one can be restored.
        $row = DB::table(self::BLOCKED)->whereIn('fingerprint', self::fingerprints($email))->orderByRaw('case when user_id is null then 1 else 0 end')->first();
        if (! $row || ($except !== null && $row->user_id !== null && $row->user_id === (string) $except->getAuthIdentifier())) {
            return null;
        }

        return $row->user_id !== null ? 'closed' : 'blocked';
    }

    /**
     * Close an account. It is signed out everywhere, and kept.
     *
     * @param  mixed  $by  Whoever is closing it: the account itself, or the person deleting it
     */
    public static function close(mixed $user, mixed $by = null): void
    {
        DB::transaction(function () use ($user, $by) {
            $user->forceFill(['closed_at' => now(), 'closed_by' => $by === null ? null : (string) $by->getAuthIdentifier()])->save();
            Account::revokeTokens($user);
            self::block((string) $user->email, (string) $user->getAuthIdentifier());
        });
        Access::forget();
    }

    /** Open a closed account again, as it was: its roles, its password, its second step. */
    public static function restore(mixed $user): void
    {
        DB::transaction(function () use ($user) {
            DB::table(self::BLOCKED)->where('user_id', (string) $user->getAuthIdentifier())->delete();
            $user->forceFill(['closed_at' => null, 'closed_by' => null])->save();
        });
        Access::forget();
    }

    /** Remove a closed account for good. Its email stays blocked until someone allows it. */
    public static function purge(mixed $user): void
    {
        $email = (string) $user->email;
        DB::transaction(function () use ($user, $email) {
            self::remove($user);
            self::block($email, null);
        });
    }

    /** Delete an account and what hangs off it. Nothing is kept. */
    public static function remove(mixed $user): void
    {
        $key = (string) $user->getAuthIdentifier();
        DB::transaction(function () use ($user, $key) {
            // Before revokeTokens, which disconnects its chat accounts: they are how its chat conversations are found.
            Chat::forget($user);
            Account::revokeTokens($user);
            DB::table('nevela_role_user')->where('user_id', $key)->delete();
            Push::forgetUser($key);
            if (SchemaFacts::hasTable(Sessions::SPENT)) {
                DB::table(Sessions::SPENT)->whereIn('session_id', DB::table(Sessions::TABLE)->where('user_id', $key)->select('id'))->delete();
            }
            foreach (['nevela_two_factor', 'nevela_passkeys', 'nevela_social_accounts', 'nevela_sessions'] as $table) {
                if (SchemaFacts::hasTable($table)) {
                    DB::table($table)->where('user_id', $key)->delete();
                }
            }
            Assistant::forget($user);
            $user->delete();
        });
        Access::forget();
    }

    /** Let an email whose account was removed for good be used again. False when there is no such entry. */
    public static function allow(string $id): bool
    {
        return Key::isUuid($id) && DB::table(self::BLOCKED)->where('id', $id)->whereNull('user_id')->delete() > 0;
    }

    /** Remember an email by its fingerprint: for a closed account, or with no account left. */
    private static function block(string $email, ?string $userId): void
    {
        // One entry per mailbox, under today's key: an entry made under an earlier key is brought up to date.
        $fingerprint = self::fingerprint($email);
        $values = ['fingerprint' => $fingerprint, 'hint' => self::hint($email), 'user_id' => $userId, 'blocked_at' => now()];
        $existing = DB::table(self::BLOCKED)->whereIn('fingerprint', self::fingerprints($email))->orderBy('blocked_at')->pluck('id')->all();
        if ($existing === []) {
            DB::table(self::BLOCKED)->insert(['id' => (string) Str::uuid()] + $values);

            return;
        }
        DB::table(self::BLOCKED)->whereIn('id', array_slice($existing, 1))->delete();
        DB::table(self::BLOCKED)->where('id', $existing[0])->update($values);
    }
}
