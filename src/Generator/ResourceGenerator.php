<?php

namespace Nevela\Laravel\Generator;

use Nevela\Laravel\Support\Action;
use Nevela\Laravel\Support\Descriptor;
use Nevela\Laravel\Support\Field;
use Nevela\Laravel\Support\Naming;
use Nevela\Laravel\Support\Numbering;
use Nevela\Laravel\Support\Phone;
use Nevela\Laravel\Support\PublicAccess;

/**
 * Turns descriptors into files. Pure: no Laravel, no filesystem — Writer does the I/O.
 *
 * Laravel output is ordinary Laravel code (model, migration, form request, API resource,
 * controller, policy, routes). The web output is a Flare `.resource.ts` so JB's dashboard
 * renders the resource without knowing Laravel is behind it.
 */
final class ResourceGenerator
{
    /**
     * @param  string|null  $currency  The app's currency (nevela.currency), for a money field that names none
     */
    public function __construct(private readonly ?string $currency = null, private readonly ?string $phoneCountry = null)
    {
        if ($phoneCountry !== null && ! Phone::known($phoneCountry)) {
            throw new \InvalidArgumentException("NEVELA_PHONE_COUNTRY is \"{$phoneCountry}\", which is not a country with phone numbers. Use its two-letter code in capitals, such as UG.");
        }
        if ($currency !== null && ! Field::isCurrency($currency)) {
            throw new \InvalidArgumentException("NEVELA_CURRENCY is \"{$currency}\", which is not a currency. Use its three-letter ISO 4217 code, in capitals: UGX, USD, EUR.");
        }
    }

    /** The currency a money field is shown in: its own, or the app's. Null for any other field, or when neither says. */
    private function currencyOf(Field $f): ?string
    {
        return $f->kind === 'float' && $f->format === 'money' ? ($f->currency ?? $this->currency) : null;
    }

    private const M = '// '.Writer::START;

    private const E = '// '.Writer::END;

    /**
     * @param  list<Descriptor>  $all  Every resource in the app: a relation is written on both ends
     * @return list<GeneratedFile>
     */
    public function forResource(Descriptor $d, ?string $timestamp = null, array $all = []): array
    {
        $timestamp ??= date('Y_m_d_His');
        $api = GeneratedFile::TARGET_API;
        // An adopted table is already there, made by a migration of the app's own.
        $migration = $d->adopted ? [] : [
            new GeneratedFile($api, "database/migrations/{$timestamp}_create_{$d->table}_table.php", $this->migration($d, $all), GeneratedFile::MODE_ONCE, "database/migrations/*_create_{$d->table}_table.php"),
        ];

        return [
            new GeneratedFile($api, "app/Models/{$d->name}.php", $this->model($d, $all)),
            ...$migration,
            new GeneratedFile($api, "app/Http/Requests/Nevela/{$d->name}Request.php", $this->request($d, $all)),
            new GeneratedFile($api, "app/Http/Resources/Nevela/{$d->name}Resource.php", $this->resource($d, $all)),
            new GeneratedFile($api, "app/Http/Controllers/Api/{$d->name}Controller.php", $this->controller($d, $all)),
            new GeneratedFile($api, "app/Policies/{$d->name}Policy.php", $this->policy($d), GeneratedFile::MODE_ONCE),
            new GeneratedFile(GeneratedFile::TARGET_WEB, 'resources/'.Naming::kebab($d->name).'.resource.ts', $this->typescript($d, $all)),
            ...$this->pages($d),
            // One that only sets values ("set") is done by Nevela, with no class to write.
            ...array_values(array_map(fn (Action $action) => new GeneratedFile($api, "app/Nevela/Actions/{$d->name}/{$action->className()}.php", $this->action($d, $action), GeneratedFile::MODE_ONCE), array_filter($d->actions, fn (Action $action) => ! $action->sets()))),
        ];
    }

    /**
     * The class an action is written in: what happens when its button is pressed. Written
     * once and then the app's own, like a policy. Until someone fills it in it says so.
     */
    public function action(Descriptor $d, Action $action): string
    {
        $var = $d->variable();
        $class = $action->className();
        $path = "app/Nevela/Actions/{$d->name}/{$class}.php";
        $asks = $action->fields === [] ? 'It asks for nothing, so $input is empty.' : 'What the person filled in, checked: '.implode(', ', array_keys($action->fields)).'.';
        [$imports, $signature, $what] = $action->on === 'record'
            ? ["\nuse App\\Models\\{$d->name};\n", "{$d->name} \${$var}, array \$input", "on one {$this->lower($d->label)}"]
            : ['', 'array $input', "on {$this->lower($d->pluralLabel)} as a whole"];
        $permission = "{$d->table}.{$action->key()}";

        return <<<PHP
        <?php

        namespace App\Nevela\Actions\\{$d->name};
        {$imports}
        /**
         * {$action->label}, {$what}. Generated once — this file is yours.
         *
         * Nevela has done the rest by the time handle() runs: the route, the "{$permission}"
         * permission, the check that the action applies, and the validation of what was asked
         * for. It runs inside a database transaction, so throwing undoes what it changed, and
         * the person is told it didn't work. What it returns is the message they see.
         */
        class {$class}
        {
            /** @param array<string, mixed> \$input {$asks} */
            public function handle({$signature}): ?string
            {
                throw new \LogicException('{$action->label} does nothing yet. Write it in {$path}.');
            }
        }

        PHP;
    }

    /**
     * The resources that point at this one, each with the field that does it and the name
     * the relation gets here: a Category's Products are `products`. A second field from
     * the same resource is named after itself (`productsAsFeaturedCategory`), and a name
     * already taken by one of this resource's own fields is left out.
     *
     * @param  list<Descriptor>  $all
     * @return list<array{resource: Descriptor, field: Field, name: string}>
     */
    public function children(Descriptor $d, array $all): array
    {
        $taken = [];
        foreach ($d->fields as $field) {
            $taken[$field->name] = true;
            if ($field->kind === 'belongsTo') {
                $taken[$field->relation()] = true;
            }
        }
        $children = [];
        usort($all, fn (Descriptor $a, Descriptor $b) => strcmp($a->name, $b->name));
        foreach ($all as $other) {
            $plural = Naming::camel(Naming::plural($other->name));
            foreach ($other->fields as $field) {
                if ($field->kind !== 'belongsTo' || $field->target !== $d->name) {
                    continue;
                }
                $name = isset($taken[$plural]) ? $plural.'As'.ucfirst($field->relation()) : $plural;
                if (isset($taken[$name])) {
                    continue;
                }
                $taken[$name] = true;
                $children[] = ['resource' => $other, 'field' => $field, 'name' => $name];
            }
        }

        return $children;
    }

    /**
     * A resource's lines: the child its descriptor names in "items", with the field that
     * points back at it and the relation it is reached by (an Order's `orderItems`). Null
     * when it has none, or names one that doesn't belong to it.
     *
     * @param  list<Descriptor>  $all
     * @return array{resource: Descriptor, field: Field, name: string}|null
     */
    public function lineItems(Descriptor $d, array $all): ?array
    {
        if ($d->items === null) {
            return null;
        }
        foreach ($this->children($d, $all) as $child) {
            if ($child['resource']->name === $d->items) {
                return $child;
            }
        }

        return null;
    }

    /** @param list<Descriptor> $all */
    private function tableOf(string $name, Descriptor $d, array $all): string
    {
        foreach ([$d, ...$all] as $candidate) {
            if ($candidate->name === $name) {
                return $candidate->table;
            }
        }

        return Naming::snake(Naming::plural($name));
    }

    /**
     * Whether a resource's ids are integers. A relation's column, its validation and what
     * the API sends for it all follow the resource it points at, not the one it is on.
     *
     * @param  list<Descriptor>  $all
     */
    private function hasIntIds(string $name, Descriptor $d, array $all): bool
    {
        foreach ([$d, ...$all] as $candidate) {
            if ($candidate->name === $name) {
                return $candidate->idType === 'int';
            }
        }

        return false;
    }

    /**
     * The dashboard pages for a resource, in Flare's layout: list, new, detail and edit,
     * each with its loading skeleton. They only name the descriptor — Flare's components
     * render everything from it — so they are written once and are yours afterwards.
     *
     * @return list<GeneratedFile>
     */
    public function pages(Descriptor $d): array
    {
        $var = Naming::camel($d->name).'Resource';
        $import = "import {$var} from \"@/resources/".Naming::kebab($d->name).'.resource";';
        $fields = count($d->fields);
        $columns = min(6, $fields);
        $rows = $fields + 2;
        $formLoading = <<<TSX
        import { FormSkeleton, PageHeaderSkeleton } from "@/components/dashboard/skeletons";

        export default function Loading() {
          return (
            <>
              <PageHeaderSkeleton actions={0} />
              <FormSkeleton fields={{$fields}} />
            </>
          );
        }

        TSX;

        $pages = [
            'page.tsx' => <<<TSX
            import { PageHeader } from "@/components/dashboard/page-header";
            import { ResourceStats } from "@/components/dashboard/resource-stats";
            import { ResourceTable } from "@/components/dashboard/resource-table";
            import type { SearchParams } from "@/components/dashboard/query";
            {$import}

            export const metadata = { title: {$var}.pluralLabel };

            export default async function {$d->name}ListPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
              return (
                <>
                  <PageHeader title={{$var}.pluralLabel} crumbs={[{ label: "Dashboard", href: "/dashboard" }, { label: {$var}.pluralLabel }]} />
                  <ResourceStats resource={{$var}} />
                  <ResourceTable resource={{$var}} searchParams={await searchParams} />
                </>
              );
            }

            TSX,
            'loading.tsx' => <<<TSX
            import { ResourceListSkeleton } from "@/components/dashboard/skeletons";

            export default function Loading() {
              return <ResourceListSkeleton columns={{$columns}} />;
            }

            TSX,
            'new/page.tsx' => <<<TSX
            import { ResourceFormPage } from "@/components/dashboard/resource-form-page";
            {$import}

            export default function New{$d->name}Page() {
              return <ResourceFormPage resource={{$var}} />;
            }

            TSX,
            'new/loading.tsx' => $formLoading,
            '[id]/page.tsx' => <<<TSX
            import { RecordDetail } from "@/components/dashboard/record-detail";
            {$import}

            export default async function {$d->name}DetailPage({ params }: { params: Promise<{ id: string }> }) {
              return <RecordDetail resource={{$var}} id={(await params).id} />;
            }

            TSX,
            '[id]/loading.tsx' => <<<TSX
            import { DetailSkeleton, PageHeaderSkeleton } from "@/components/dashboard/skeletons";

            export default function Loading() {
              return (
                <>
                  <PageHeaderSkeleton />
                  <DetailSkeleton rows={{$rows}} />
                </>
              );
            }

            TSX,
            '[id]/edit/page.tsx' => <<<TSX
            import { ResourceFormPage } from "@/components/dashboard/resource-form-page";
            {$import}

            export default async function Edit{$d->name}Page({ params }: { params: Promise<{ id: string }> }) {
              return <ResourceFormPage resource={{$var}} id={(await params).id} />;
            }

            TSX,
            '[id]/edit/loading.tsx' => $formLoading,
        ];

        $files = [];
        foreach ($pages as $path => $contents) {
            $header = "// Generated once by Nevela for {$d->name}. This file is yours.\n";
            $files[] = new GeneratedFile(GeneratedFile::TARGET_WEB, "app/dashboard/{$d->slug}/{$path}", $header.$contents, GeneratedFile::MODE_ONCE);
        }

        return $files;
    }

    /**
     * `php nevela <command>` at the top of the project, so nobody has to `cd` into the
     * Laravel app first. It hands the command to artisan in the same process: the arguments
     * arrive exactly as they were typed, with no second round of shell quoting.
     *
     * @param  string  $api  The Laravel app's folder relative to the project root, e.g. "apps/api"
     */
    public function launcher(string $api): GeneratedFile
    {
        $api = trim(str_replace('\\', '/', $api), '/');
        $m = self::M;
        $e = self::E;

        return new GeneratedFile(GeneratedFile::TARGET_ROOT, 'nevela', <<<PHP
        #!/usr/bin/env php
        <?php

        // Run Nevela from the top of the project: php nevela <command>
        // Maintained by `php artisan nevela:generate`. Add your own shortcuts below the block.
        {$m}
        \$api = __DIR__.'/{$api}';
        \$args = array_slice(\$_SERVER['argv'], 1);
        \$name = array_shift(\$args) ?? 'help';

        // What you type => the artisan command it runs.
        // "update" is what upgrade was called before 0.3.0; it still works.
        \$nevela = ['resource', 'field', 'adopt', 'blog', 'generate', 'seed', 'user', 'upgrade', 'update', 'dev', 'share', 'status', 'version', 'trash', 'digest', 'disposable', 'countries', 'agent-key', 'publish', 'deploy:check', 'resource:remove', 'security', 'backup', 'backup:restore'];
        \$artisan = ['migrate', 'tinker', 'test', 'serve'];
        if (in_array(\$name, ['--version', '-v', '-V'], true)) {
            \$name = 'version';
        }

        if (in_array(\$name, \$nevela, true)) {
            // A new resource or field is no use until its column exists, so make it in the same step.
            if (in_array(\$name, ['resource', 'field'], true) && ! in_array('--no-migrate', \$args, true)) {
                \$args[] = '--migrate';
            }
            \$args = array_values(array_diff(\$args, ['--no-migrate']));
            \$command = ['nevela:'.\$name, ...\$args];
        } elseif (in_array(\$name, \$artisan, true)) {
            \$command = [\$name, ...\$args];
        } elseif (\$name === 'artisan') {
            \$command = \$args; // anything else: php nevela artisan route:list
        } else {
            echo <<<'HELP'

              Nevela, from the top of your project.

              php nevela dev                   run the API and the dashboard
              php nevela share                 the API on a public https address, for Telegram, Slack and AI apps
              php nevela status                check versions, migrations, users and the dashboard
              php nevela resource Product --fields="name:string, price:money" --seed
                                               add a resource, create its table, fill it
              php nevela field Product "weight:float?"
                                               add a field to a resource, and its column
              php nevela adopt posts           make a resource of a table you already have
              php nevela resource:remove Product   take a resource out again (shows what it would do; --force does it)
              php nevela blog                  give the site a blog: posts in the dashboard, /blog to read them
              php nevela generate              regenerate after editing a descriptor
              php nevela seed Product          fill a resource with records
              php nevela user                  create someone who can sign in
              php nevela trash                 remove deleted records whose time in the trash is up
              php nevela backup                back up the database now (--list shows the backups)
              php nevela backup:restore <name> put a backup back (a backup of now is made first)
              php nevela disposable            fetch the current list of throwaway email domains
              php nevela countries             fetch the country database for the sign-in checks
              php nevela agent-key you@example.com --name=Claude
                                               a key for an AI agent to reach the MCP server with
              php nevela publish               write config/nevela.php, to change settings that have no .env variable
              php nevela deploy:check          on the server: scheduler, queue worker, mail, the dashboard
              php nevela security blocked      the addresses turned away; security unblock <address> clears one
              php nevela upgrade               bring this app to the latest Nevela
              php nevela version               which Nevela this is

              php nevela migrate               php artisan migrate
              php nevela artisan <command>     any other artisan command


            HELP;
            exit(in_array(\$name, ['help', '--help', '-h'], true) ? 0 : 1);
        }

        if (! is_file(\$api.'/artisan')) {
            fwrite(STDERR, "There is no Laravel app at {\$api}.\\n");
            exit(1);
        }

        chdir(\$api);
        \$_SERVER['argv'] = \$argv = ['artisan', ...\$command];
        \$_SERVER['argc'] = \$argc = count(\$argv);

        require \$api.'/artisan';
        {$e}

        PHP);
    }

    /**
     * The web app's registry of every descriptor: what the dashboard's sidebar, home page
     * and stores are built from.
     *
     * @param  list<Descriptor>  $all
     */
    public function registry(array $all): GeneratedFile
    {
        usort($all, fn (Descriptor $a, Descriptor $b) => strcmp($a->name, $b->name));
        $imports = [];
        $names = [];
        foreach ($all as $d) {
            $var = Naming::camel($d->name).'Resource';
            $imports[] = "import {$var} from \"./".Naming::kebab($d->name).'.resource";';
            $names[] = $var;
        }
        $list = implode(', ', $names);
        // An app with no resources yet still needs the registry to exist and be empty.
        $body = $names === []
            ? 'export const resources = [] as const;'
            : implode("\n", $imports)."\n\nexport { {$list} };\nexport const resources = [{$list}] as const;";
        // What Flare's descriptor has no place for, by resource name: the actions a resource has.
        $extras = [];
        foreach ($all as $d) {
            if ($d->actions !== []) {
                $extras[$d->name]['actions'] = array_map(function (Action $a) use ($d) {
                    $action = ['permission' => "{$d->table}.{$a->key()}"] + $a->toArray();
                    foreach ($a->fields as $key => $field) {
                        if (($currency = $this->currencyOf($field)) !== null) {
                            $action['fields'][$key]['currency'] = $currency;
                        }
                    }

                    return $action;
                }, $d->actions);
            }
            // Not edited or deleted once made: the dashboard offers its actions instead.
            if ($d->fixed) {
                $extras[$d->name]['fixed'] = true;
            }
            // The field its records are published by, and where on the site they are a blog.
            if ($d->publish !== null) {
                $extras[$d->name]['publish'] = $d->publish;
            }
            if ($d->blog !== null) {
                $extras[$d->name]['blog'] = $d->blog;
            }
            // Its lines: the resource they are, and their field that points back at it.
            if (($lines = $this->lineItems($d, $all)) !== null) {
                $extras[$d->name]['items'] = ['resource' => $lines['resource']->name, 'field' => $lines['field']->name];
            }
            // What its public form checks, and the address it has proved.
            if ($d->public?->protect !== null || $d->public?->confirm !== null) {
                $extras[$d->name]['form'] = array_filter(['protect' => $d->public->toArray()['create']['protect'] ?? null, 'confirm' => $d->public->confirm], fn ($v) => $v !== null);
            }
        }
        $body .= "\n\n/** What a resource has beyond its fields. Read through lib/extras.ts. */\nexport const extras: Record<string, unknown> = ".($extras === [] ? '{}' : json_encode($extras, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).';';
        $m = self::M;
        $e = self::E;

        return new GeneratedFile(GeneratedFile::TARGET_WEB, 'resources/index.ts', <<<TS
        // Registry of every resource descriptor (maintained by `php artisan nevela:generate`).
        {$m}
        {$body}
        {$e}

        TS);
    }

    /**
     * How people sign in, for the dashboard's screens: which buttons to draw. The choices
     * are made in the Laravel app's config/nevela.php, which is also what enforces them.
     *
     * @param  array<string, mixed>  $auth  The "auth" section of config/nevela.php
     */
    public function authConfig(array $auth): GeneratedFile
    {
        $flag = fn (string $key, bool $default = true) => (bool) data_get($auth, $key, $default) ? 'true' : 'false';
        $m = self::M;
        $e = self::E;

        return new GeneratedFile(GeneratedFile::TARGET_WEB, 'lib/auth-config.ts', <<<TS
        /**
         * How people sign in to this app.
         *
         * Written by `php nevela generate` from the "auth" section of config/nevela.php in the
         * Laravel app. Change a setting there, then generate again: Laravel refuses a method
         * that is switched off, and this file keeps the screens from offering it.
         *
         * Email and password sign-in is always available.
         */
        export type SocialProvider = "google" | "github" | "apple" | "microsoft";

        {$m}
        export const authConfig = {
          /** People can create their own account at /sign-up. */
          registration: {$flag('registration', false)},
          /** A sign-in link by email. */
          magicLink: {$flag('magic_link')},
          /** A 6-digit sign-in code by email. */
          emailOtp: {$flag('email_code')},
          /** Face ID, Touch ID, Windows Hello or a security key. */
          passkeys: {$flag('passkeys')},
          twoFactor: {
            /** Codes from an authenticator app (TOTP), with backup codes. */
            authenticator: {$flag('two_factor.authenticator')},
            /** Codes by email as the second step. */
            email: {$flag('two_factor.email')},
          },
          /** Refuse password sign-in until the email address is verified. */
          requireEmailVerification: {$flag('require_email_verification', false)},
          /** Check new passwords against Have I Been Pwned's breach list. */
          checkBreachedPasswords: {$flag('check_breached_passwords')},
          /** People can close their own account, from the Account page. */
          closeAccount: {$flag('close_account')},
          /**
           * Always empty here. Which of Google and GitHub show is asked of Laravel on each
           * page, so SOCIAL_AUTH_ENABLED needs no generate or rebuild: see lib/social.ts.
           */
          social: [] as SocialProvider[],
        };
        {$e}

        /** Whether any second factor can be set up. */
        export const twoFactorAvailable = authConfig.twoFactor.authenticator || authConfig.twoFactor.email;

        /**
         * @deprecated Kept so a page written before 0.10 still builds. It shows no providers:
         * use `enabledSocialProviders` from "@/lib/social", which asks Laravel.
         */
        export function enabledSocialProviders(): SocialProvider[] {
          return authConfig.social;
        }

        TS);
    }

    /** @param list<Descriptor> $all */
    public function routes(array $all): GeneratedFile
    {
        usort($all, fn (Descriptor $a, Descriptor $b) => strcmp($a->slug, $b->slug));
        $lines = [];
        foreach ($all as $d) {
            $controller = "\\App\\Http\\Controllers\\Api\\{$d->name}Controller::class";
            $lines[] = "Route::get('{$d->slug}/_stats', [{$controller}, 'stats'])->name('{$d->slug}.stats');";
            $lines[] = "Route::get('{$d->slug}/_insights', [{$controller}, 'insights'])->name('{$d->slug}.insights');";
            $lines[] = "Route::post('{$d->slug}/_bulk', [{$controller}, 'bulk'])->name('{$d->slug}.bulk');";
            // An integer id is digits and nothing else: anything else in its place is no record's address.
            $where = $d->idType === 'int' ? "->where(['{$d->routeParameter()}' => '[0-9]{1,18}'])" : '';
            $lines[] = "Route::apiResource('{$d->slug}', {$controller}){$where};";
        }
        $body = implode("\n", $lines);
        $m = self::M;
        $e = self::E;

        return new GeneratedFile(GeneratedFile::TARGET_API, 'routes/nevela.php', <<<PHP
        <?php

        use Illuminate\Support\Facades\Route;

        // Loaded by Nevela under the prefix and middleware in config/nevela.php
        // (default: /api, auth:sanctum). Add your own routes below the generated block.
        {$m}
        {$body}
        {$e}

        PHP);
    }

    /**
     * The routes anyone can call: only for resources with a "public" section, and only
     * what each one's section opens. Loaded by Nevela under {prefix}/public with the api
     * middleware and no sign-in.
     *
     * @param  list<Descriptor>  $all
     */
    public function publicRoutes(array $all): GeneratedFile
    {
        usort($all, fn (Descriptor $a, Descriptor $b) => strcmp($a->slug, $b->slug));
        $controller = '\\Nevela\\Laravel\\Http\\PublicController::class';
        $lines = [];
        foreach ($all as $d) {
            $public = $d->public;
            if ($public === null) {
                continue;
            }
            $more = implode('', array_map(fn (string $name) => ", '{$name}'", $public->middleware));
            $for = "->defaults('resource', '{$d->name}')";
            // The third part names the count. Without it Laravel keeps one per visitor for every
            // throttled route there is, and reading a few pages would use up a form's allowance.
            // (nevela.throttle is Laravel's throttle, counting the visitor and not the web app's server: see PublicThrottle.)
            $throttle = fn (string $limit, string $what) => "'nevela.throttle:{$limit},{$d->slug}.{$what}:'";
            if ($public->read !== null) {
                $lines[] = "Route::get('{$d->slug}', [{$controller}, 'index']){$for}->middleware([{$throttle($public->readThrottle, 'read')}{$more}])->name('{$d->slug}.index');";
                $lines[] = "Route::get('{$d->slug}/{id}', [{$controller}, 'show']){$for}->middleware([{$throttle($public->readThrottle, 'read')}{$more}])->name('{$d->slug}.show');";
            }
            if ($public->create !== null) {
                $lines[] = "Route::post('{$d->slug}', [{$controller}, 'store']){$for}->middleware([{$throttle($public->createThrottle, 'create')}{$more}])->name('{$d->slug}.store');";
                foreach ($public->create as $field) {
                    if ($d->fields[$field]->kind === 'file') {
                        $lines[] = "Route::put('_nevela/uploads/{$d->name}/{$field}', [{$controller}, 'upload']){$for}->defaults('field', '{$field}')->middleware([{$throttle($public->createThrottle, 'upload')}{$more}])->name('{$d->slug}.upload.{$field}');";
                        // The same, beside the form's own address: a page knows the form by its slug, not by the resource's name.
                        $lines[] = "Route::put('{$d->slug}/_uploads/{$field}', [{$controller}, 'upload']){$for}->defaults('field', '{$field}')->middleware([{$throttle($public->createThrottle, 'upload')}{$more}])->name('{$d->slug}.upload.{$field}.here');";
                    }
                }
                // What a protected form asks for before it is shown, and after each attempt.
                if ($public->protected()) {
                    $lines[] = "Route::get('_nevela/form/{$d->slug}', [{$controller}, 'form']){$for}->middleware([{$throttle(PublicAccess::READ_THROTTLE, 'form')}])->name('{$d->slug}.form');";
                }
                // The link that proves an address.
                if ($public->confirm !== null) {
                    $lines[] = "Route::post('_nevela/confirm/{$d->slug}/{id}/{key}', [{$controller}, 'confirm']){$for}->middleware([{$throttle(PublicAccess::READ_THROTTLE, 'confirm')}])->name('{$d->slug}.confirm');";
                }
            }
        }
        $body = $lines === [] ? '// No resource has a "public" section, so nothing is open.' : implode("\n", $lines);
        $m = self::M;
        $e = self::E;

        return new GeneratedFile(GeneratedFile::TARGET_API, 'routes/nevela-public.php', <<<PHP
        <?php

        use Illuminate\Support\Facades\Route;

        // What anyone can call without signing in: {prefix}/public/… (default: /api/public).
        // Written from each resource's "public" section by `php artisan nevela:generate`.
        // A resource without one has no route here, and so nothing of it is open.
        {$m}
        {$body}
        {$e}

        PHP);
    }

    /** @param list<Descriptor> $all */
    public function model(Descriptor $d, array $all = []): string
    {
        $relations = [];
        foreach ($d->fields as $f) {
            if ($f->kind === 'belongsTo') {
                $relations[] = <<<PHP

            public function {$f->relation()}(): \Illuminate\Database\Eloquent\Relations\BelongsTo
            {
                return \$this->belongsTo({$f->target}::class, '{$f->column()}');
            }
        PHP;
            }
        }
        $lines = $this->lineItems($d, $all);
        foreach ($this->children($d, $all) as $child) {
            // Its lines, in the order they were added: their ids are made in that order.
            $order = $child === $lines ? "->orderBy('id')" : '';
            $relations[] = <<<PHP

            public function {$child['name']}(): \Illuminate\Database\Eloquent\Relations\HasMany
            {
                return \$this->hasMany({$child['resource']->name}::class, '{$child['field']->column()}'){$order};
            }
        PHP;
        }
        $relationBlock = $relations ? "\n".implode("\n", array_map(fn (string $r) => rtrim($r), $relations)) : '';
        $fillable = implode(', ', array_map(fn (Field $f) => "'{$f->column()}'", $d->fields));
        $casts = [];
        foreach ($d->fields as $f) {
            $cast = $f->multiple || $f->kind === 'json' ? 'array' : match ($f->kind) {
                'int' => 'integer',
                'float' => 'float',
                'boolean' => 'boolean',
                'date' => 'date:Y-m-d',
                'datetime' => 'datetime',
                default => null,
            };
            if ($cast) {
                $casts[] = "            '{$f->column()}' => '{$cast}',";
            }
        }
        $castBlock = $casts ? implode("\n", $casts) : '';
        // Written with the model, outside its generated block: which records are public is the app's to say.
        $published = $d->publish === null ? null : $d->fields[$d->publish]->column();
        $scope = match (true) {
            $d->public?->read === null => '',
            // A resource with a publish date has said it already: the ones whose time has come.
            $published !== null => <<<PHP


            /**
             * Which {$this->lower($d->pluralLabel)} anyone may read, signed in or not: the published ones. The
             * public list and the public page of one both go through here. A draft has no
             * {$published}, and a scheduled one has a time still to come, which this lets
             * through when it does, with nobody saving anything.
             */
            public function scopePublicQuery(\Illuminate\Database\Eloquent\Builder \$query): void
            {
                \$query->whereNotNull('{$published}')->where('{$published}', '<=', now());
            }
        PHP,
            default => <<<PHP


            /**
             * Which {$this->lower($d->pluralLabel)} anyone may read, signed in or not. The public list and
             * the public page of one both go through here. It lets nothing through until you
             * say what may be: for instance
             *
             *     \$query->whereNotNull('published_at')->where('published_at', '<=', now());
             */
            public function scopePublicQuery(\Illuminate\Database\Eloquent\Builder \$query): void
            {
                \$query->whereRaw('1 = 0');
            }
        PHP,
        };
        // An integer id is Eloquent's own default: the database numbers the records.
        [$import, $trait] = $d->idType === 'int' ? ['', ''] : ["use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;\n", "    use HasUuids;\n\n"];
        $confirmable = $d->public?->confirm === null ? '' : <<<'PHP'

            // Its public form asks for an address to be proved: Subscriber::confirmed() is who has.
            use \Nevela\Laravel\Concerns\Confirmable;
        PHP;
        $hasEnum = array_filter($d->fields, fn (Field $f) => $f->kind === 'enum') !== [];
        $confirmable .= ! $hasEnum ? '' : <<<'PHP'

            // $record->optionLabel('status'): what its value is called, in the dashboard's words.
            use \Nevela\Laravel\Concerns\OptionLabels;
        PHP;
        $numbered = implode(', ', array_map(fn (Field $f) => "'{$f->column()}' => '{$f->auto}'", array_filter($d->fields, fn (Field $f) => $f->auto !== null)));
        $confirmable .= $numbered === '' ? '' : <<<PHP

            // Numbered by Laravel when made without one: {$this->numberExample($d)}.
            use \Nevela\Laravel\Concerns\Numbered;

            protected function numbered(): array
            {
                return [{$numbered}];
            }
        PHP;
        $owned = $d->owner === null ? '' : <<<PHP

            // Each person sees their own: staff, who may edit {$d->pluralLabel}, see all of them.
            use \Nevela\Laravel\Concerns\Owned;

            protected function owner(): string
            {
                return '{$d->fields[$d->owner]->column()}';
            }
        PHP;
        $confirmable .= $owned;
        $copies = [];
        foreach ($d->fields as $f) {
            if ($f->from === null || ! str_contains($f->from, '.')) {
                continue;
            }
            [$relation, $source] = explode('.', $f->from);
            $key = $d->fields[$relation];
            $copies[] = "'{$f->column()}' => ['{$key->column()}', {$key->target}::class, '".Naming::snake($source)."']";
        }
        $copiesList = implode(', ', $copies);
        $confirmable .= $copies === [] ? '' : <<<PHP

            // Copied from the record it points at when it is made, and when it is pointed at another.
            use \Nevela\Laravel\Concerns\Copies;

            protected function copied(): array
            {
                return [{$copiesList}];
            }
        PHP;
        $m = self::M;
        $e = self::E;

        return <<<PHP
        <?php

        namespace App\Models;

        {$import}use Illuminate\Database\Eloquent\Model;

        class {$d->name} extends Model
        {
        {$trait}    protected \$table = '{$d->table}';

            {$m}
            // Deleted records go to the trash, where they can be restored for a while.
            use \Nevela\Laravel\Concerns\Trashable;{$confirmable}

            protected \$fillable = [{$fillable}];

            protected function casts(): array
            {
                return [
        {$castBlock}
                ];
            }{$relationBlock}
            {$e}

            // Your own relationships, scopes and accessors go here — outside the generated block.{$scope}
        }

        PHP;
    }

    /** "INV-0001, INV-0002": what a numbered field of the resource's is given. */
    private function numberExample(Descriptor $d): string
    {
        $prefix = (string) array_values(array_filter(array_map(fn (Field $f) => $f->auto, $d->fields)))[0];

        return Numbering::format($prefix, 1).', '.Numbering::format($prefix, 2);
    }

    /** @param list<Descriptor> $all */
    public function migration(Descriptor $d, array $all = []): string
    {
        $columns = array_map(fn (Field $f) => '            '.$this->column($f, $d, $all), array_values($d->fields));
        foreach ($d->unique as $set) {
            $columns[] = '            // '.ucfirst($this->togetherWords($d, $set)).' go together once only.';
            $columns[] = '            '.$this->uniqueIndex($d, $set).';';
        }
        if ($d->public?->confirm !== null) {
            $columns[] = '            // When the address was proved, by the link emailed to it. Empty until then.';
            $columns[] = "            \$table->timestamp('confirmed_at')->nullable()->index();";
        }
        $cols = implode("\n", $columns);
        $id = $d->idType === 'int' ? '$table->id();' : "\$table->uuid('id')->primary();";

        return <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        // Generated once by Nevela. Later descriptor changes need a new migration of your own.
        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('{$d->table}', function (Blueprint \$table) {
                    {$id}
        {$cols}
                    \$table->timestamps();
                    // When a record was deleted. Until it is removed for good it sits in the trash.
                    \$table->softDeletes();
                });
            }

            public function down(): void
            {
                Schema::dropIfExists('{$d->table}');
            }
        };

        PHP;
    }

    /**
     * The line of a migration that makes a field's column.
     *
     * A column added to a table that has records can't insist on a value they don't have,
     * so a required field's is nullable there, unless a default gives them one. Its rules
     * still ask for it, whenever a record is next saved through its form.
     *
     * @param  list<Descriptor>  $all
     */
    private function column(Field $f, Descriptor $d, array $all, bool $added = false): string
    {
        $c = $f->column();
        if ($f->kind === 'belongsTo') {
            // A required parent can't be deleted while it has children; an optional one lets go of them.
            $foreign = $this->hasIntIds((string) $f->target, $d, $all) ? 'foreignId' : 'foreignUuid';

            return "\$table->{$foreign}('{$c}')"
                .($f->required && ! $added ? '' : '->nullable()')
                .($f->unique ? '->unique()' : '->index()')
                ."->constrained('{$this->tableOf((string) $f->target, $d, $all)}')"
                .($f->required ? '' : '->nullOnDelete()').';';
        }
        $line = match (true) {
            // Several files: the list of their keys.
            $f->multiple || $f->kind === 'json' => "\$table->json('{$c}')",
            $f->kind === 'file' => "\$table->string('{$c}', 512)",
            // More than a text column holds on MySQL, or HTML, whose tags count against it too.
            $f->kind === 'text' && ($f->isRich() || $f->maxLength > 65535) => "\$table->longText('{$c}')",
            $f->kind === 'text' => "\$table->text('{$c}')",
            $f->kind === 'int' => "\$table->integer('{$c}')",
            $f->kind === 'float' && $f->format === 'money' => "\$table->decimal('{$c}', 12, 2)",
            $f->kind === 'float' => "\$table->double('{$c}')",
            $f->kind === 'boolean' => "\$table->boolean('{$c}')->default(false)",
            $f->kind === 'date' => "\$table->date('{$c}')",
            $f->kind === 'datetime' => "\$table->dateTime('{$c}')",
            $f->maxLength !== null => "\$table->string('{$c}', {$f->maxLength})",
            $f->format === 'url' => "\$table->string('{$c}', 2048)",
            $f->format === 'domain' => "\$table->string('{$c}', 253)",
            $f->format === 'country' => "\$table->string('{$c}', 2)",
            $f->format === 'time' => "\$table->string('{$c}', 5)",
            default => "\$table->string('{$c}')",
        };
        $hasNoValue = $added && $f->kind !== 'boolean' && ($f->default === null || $f->kind === 'text');
        if (! $f->alwaysRequired() || $hasNoValue) {
            $line .= '->nullable()';
        }
        if ($f->default !== null && $f->kind !== 'text') {
            // (A text column can't have one on MySQL; the request supplies it there.)
            $line = str_replace('->default(false)', '', $line).'->default('.var_export($f->default, true).')';
        }
        if ($f->unique) {
            $line .= '->unique()';
        } elseif ($f->kind === 'enum') {
            $line .= '->index()';
        }

        return "{$line};";
    }

    /**
     * The migration that adds fields to a table already made: what `nevela:field` writes.
     *
     * @param  list<Field>  $fields
     * @param  list<Descriptor>  $all
     */
    public function addFieldsMigration(Descriptor $d, array $fields, array $all = []): string
    {
        $up = implode("\n", array_map(fn (Field $f) => '            '.$this->column($f, $d, $all, true), $fields));
        $down = [];
        // An index goes before its column: SQLite won't drop a column that has one.
        foreach ($fields as $f) {
            $c = $f->column();
            if ($f->kind === 'belongsTo') {
                $down[] = "            \$table->dropForeign(['{$c}']);";
            }
            if ($f->unique) {
                $down[] = "            \$table->dropUnique(['{$c}']);";
            } elseif ($f->kind === 'belongsTo' || $f->kind === 'enum') {
                $down[] = "            \$table->dropIndex(['{$c}']);";
            }
            $down[] = "            \$table->dropColumn('{$c}');";
        }
        $down = implode("\n", $down);

        return <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        // Written once by `nevela field`.
        return new class extends Migration
        {
            public function up(): void
            {
                Schema::table('{$d->table}', function (Blueprint \$table) {
        {$up}
                });
            }

            public function down(): void
            {
                Schema::table('{$d->table}', function (Blueprint \$table) {
        {$down}
                });
            }
        };

        PHP;
    }

    /**
     * @param  list<Field>  $fields
     * @param  list<Descriptor>  $all
     */
    public function addFieldsMigrationFile(Descriptor $d, array $fields, string $timestamp, array $all = []): GeneratedFile
    {
        // Named after what it adds, while that fits in a file name.
        $names = count($fields) > 3 ? count($fields).'_fields' : implode('_and_', array_map(fn (Field $f) => $f->column(), $fields));

        return new GeneratedFile(GeneratedFile::TARGET_API, "database/migrations/{$timestamp}_add_{$names}_to_{$d->table}_table.php", $this->addFieldsMigration($d, $fields, $all), GeneratedFile::MODE_ONCE);
    }

    /**
     * For a table made before there was a trash: the column that gives it one.
     *
     * Written once, by `nevela:generate`, for a resource whose own migration doesn't
     * have the column. Until it is run, deleting a record removes it as before.
     */
    public function trashMigration(Descriptor $d): string
    {
        return <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        // Gives {$d->pluralLabel} a trash: a deleted record is kept, hidden, and can be restored
        // for a while (config/nevela.php, trash.days). Generated once by Nevela.
        return new class extends Migration
        {
            public function up(): void
            {
                if (Schema::hasTable('{$d->table}') && ! Schema::hasColumn('{$d->table}', 'deleted_at')) {
                    Schema::table('{$d->table}', function (Blueprint \$table) {
                        \$table->softDeletes();
                    });
                }
            }

            public function down(): void
            {
                if (Schema::hasColumn('{$d->table}', 'deleted_at')) {
                    Schema::table('{$d->table}', function (Blueprint \$table) {
                        \$table->dropSoftDeletes();
                    });
                }
            }
        };

        PHP;
    }

    /**
     * For a table made before its form asked for addresses to be proved: the column that
     * records it. The records already there are taken as proved. They were on the list
     * before anyone was asked, and asking now would empty it.
     */
    public function confirmMigration(Descriptor $d): string
    {
        return <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        // {$d->pluralLabel} now prove their address: a record made through the public form is
        // unconfirmed until the link emailed to it is followed. Generated once by Nevela.
        return new class extends Migration
        {
            public function up(): void
            {
                if (Schema::hasTable('{$d->table}') && ! Schema::hasColumn('{$d->table}', 'confirmed_at')) {
                    Schema::table('{$d->table}', function (Blueprint \$table) {
                        \$table->timestamp('confirmed_at')->nullable()->index();
                    });
                    // Whoever is on the list already stays on it.
                    DB::table('{$d->table}')->update(['confirmed_at' => now()]);
                }
            }

            public function down(): void
            {
                if (Schema::hasColumn('{$d->table}', 'confirmed_at')) {
                    Schema::table('{$d->table}', function (Blueprint \$table) {
                        \$table->dropIndex(['confirmed_at']);
                        \$table->dropColumn('confirmed_at');
                    });
                }
            }
        };

        PHP;
    }

    /**
     * For fields made unique together after their table was: the index that says so. It is
     * refused, with how many, while records already there share their values: the
     * database couldn't make it, and they are for someone to look at, not to lose.
     *
     * @param  list<string>  $set
     */
    public function uniqueMigration(Descriptor $d, array $set): string
    {
        $columns = implode(', ', array_map(fn (string $name) => "'{$d->fields[$name]->column()}'", $set));
        $words = $this->togetherWords($d, $set);
        $index = $this->uniqueIndex($d, $set);
        $plural = $this->lower($d->pluralLabel);

        return <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        // {$d->pluralLabel}: {$words} go together once only. Generated once by Nevela.
        return new class extends Migration
        {
            public function up(): void
            {
                // The trash's records count: the index is over every row.
                \$shared = DB::table('{$d->table}')->select({$columns})->groupBy({$columns})->havingRaw('count(*) > 1')->get()->count();
                if (\$shared > 0) {
                    throw new \RuntimeException("Some {$plural} have {$words} of another (".(\$shared === 1 ? 'one group' : "{\$shared} groups")."). Change or delete all but one of each, the trash's too, and migrate again.");
                }
                Schema::table('{$d->table}', function (Blueprint \$table) {
                    {$index};
                });
            }

            public function down(): void
            {
                Schema::table('{$d->table}', function (Blueprint \$table) {
                    \$table->dropUnique([{$columns}]);
                });
            }
        };

        PHP;
    }

    /**
     * The file `uniqueMigration()` goes in, once for each set, whatever its date.
     *
     * @param  list<string>  $set
     */
    public function uniqueMigrationFile(Descriptor $d, array $set, ?string $timestamp = null): GeneratedFile
    {
        $timestamp ??= date('Y_m_d_His');
        $name = 'add_unique_'.implode('_', array_map(fn (string $field) => $d->fields[$field]->column(), $set))."_to_{$d->table}_table";

        return new GeneratedFile(GeneratedFile::TARGET_API, "database/migrations/{$timestamp}_{$name}.php", $this->uniqueMigration($d, $set), GeneratedFile::MODE_ONCE, "database/migrations/*_{$name}.php");
    }

    /**
     * The line of a migration that makes a set unique: what a table's own migration has,
     * once the set was there when it was made.
     *
     * @param  list<string>  $set
     */
    public function uniqueIndex(Descriptor $d, array $set): string
    {
        return '$table->unique(['.implode(', ', array_map(fn (string $name) => "'{$d->fields[$name]->column()}'", $set)).'])';
    }

    /** @param list<string> $set "the student and course" */
    private function togetherWords(Descriptor $d, array $set): string
    {
        $words = array_map(fn (string $name) => $this->lower($d->fields[$name]->label()), $set);
        $last = array_pop($words);

        return 'the '.($words === [] ? $last : implode(', ', $words)." and {$last}");
    }

    /** @param list<string> $set "There is already an enrolment with this student and course." */
    private function togetherMessage(Descriptor $d, array $set): string
    {
        $label = $this->lower($d->label);
        $article = preg_match('/^[aeiou]/i', $label) ? 'an' : 'a';

        return "There is already {$article} {$label} with this ".substr($this->togetherWords($d, $set), strlen('the ')).'.';
    }

    /** What is said of a conditional field left empty where it applies: "Needed when the kind is Recurring." */
    private function whenMessage(Descriptor $d, Field $f): string
    {
        $on = $d->fields[array_key_first($f->when)];
        $values = $f->when[$on->name];
        if ($on->kind === 'boolean') {
            // "Needed when billed is on."
            return "Needed when {$this->lower($on->label())} is ".($values === [true] ? 'on' : ($values === [false] ? 'off' : 'on or off')).'.';
        }

        return "Needed when the {$this->lower($on->label())} is ".implode(' or ', array_map(fn ($value) => $on->optionLabel((string) $value), $values)).'.';
    }

    /** The file `confirmMigration()` goes in. Written once for a table, whatever its date. */
    public function confirmMigrationFile(Descriptor $d, ?string $timestamp = null): GeneratedFile
    {
        $timestamp ??= date('Y_m_d_His');

        return new GeneratedFile(GeneratedFile::TARGET_API, "database/migrations/{$timestamp}_add_confirmation_to_{$d->table}_table.php", $this->confirmMigration($d), GeneratedFile::MODE_ONCE, "database/migrations/*_add_confirmation_to_{$d->table}_table.php");
    }

    /** The file `trashMigration()` goes in. Not made again once one exists for the table, whatever its date. */
    public function trashMigrationFile(Descriptor $d, ?string $timestamp = null): GeneratedFile
    {
        $timestamp ??= date('Y_m_d_His');

        return new GeneratedFile(GeneratedFile::TARGET_API, "database/migrations/{$timestamp}_add_trash_to_{$d->table}_table.php", $this->trashMigration($d), GeneratedFile::MODE_ONCE, "database/migrations/*_add_trash_to_{$d->table}_table.php");
    }

    /** @param list<Descriptor> $all */
    public function request(Descriptor $d, array $all = []): string
    {
        $var = $d->variable();
        $param = $d->routeParameter();
        $rules = [];
        $columns = [];
        foreach ($d->fields as $f) {
            $rules[] = "            '{$f->name}' => [".implode(', ', $this->rules($d, $f, $all)).'],';
            if ($f->multiple) {
                // Each of them, as a field of one file is checked.
                $rules[] = "            '{$f->name}.*' => ['string', 'distinct', 'max:512', new \\Nevela\\Laravel\\Rules\\UploadKey('{$d->name}', '{$f->name}')],";
            }
            $columns[] = "'{$f->name}' => '{$f->column()}'";
        }
        $ruleLines = implode("\n", $rules);
        $columnMap = implode(', ', $columns);
        $defaults = implode(', ', array_map(fn (Field $f) => "'{$f->name}' => ".var_export($f->whenLeftOut(), true), array_filter($d->fields, fn (Field $f) => $f->whenLeftOut() !== null)));
        $defaultsBlock = $defaults === '' ? '' : <<<PHP


            /** What a field is when a create leaves it out. */
            protected function defaults(): array
            {
                return [{$defaults}];
            }
        PHP;
        $made = implode(', ', array_map(
            fn (Field $f) => "'{$f->name}' => ['from' => '{$f->from}', 'table' => '{$d->table}', 'column' => '{$f->column()}']",
            array_filter($d->fields, fn (Field $f) => $f->from !== null && ! str_contains($f->from, '.')),
        ));
        $copied = implode(', ', array_map(fn (Field $f) => "'{$f->name}'", array_filter($d->fields, fn (Field $f) => $f->from !== null && str_contains($f->from, '.'))));
        $madeBlock = $made === '' ? '' : <<<PHP


            /** Fields made from another when a create leaves them empty. They are never remade afterwards. */
            protected function made(): array
            {
                return [{$made}];
            }
        PHP;
        $madeBlock .= $copied === '' ? '' : <<<PHP


            /** Fields copied from a record it points at, by the model. What is sent for them is left out. */
            protected function copied(): array
            {
                return [{$copied}];
            }
        PHP;
        // Only where there is one: a resource without rich text has the request it always had.
        $rich = implode(', ', array_map(fn (Field $f) => "'{$f->name}'", array_filter($d->fields, fn (Field $f) => $f->isRich())));
        $richBlock = $rich === '' ? '' : <<<PHP


            /** Fields that hold HTML. It is cleaned before it is checked, so the length is that of what is kept. */
            protected function rich(): array
            {
                return [{$rich}];
            }
        PHP;
        $phones = implode(', ', array_map(fn (Field $f) => "'{$f->name}' => ".var_export($f->country, true), array_filter($d->fields, fn (Field $f) => $f->format === 'tel')));
        $richBlock .= $phones === '' ? '' : <<<PHP


            /** Phone fields, and the country each is held to, if any. A number is put in the form it is kept in, +256772123456, before it is checked. */
            protected function phones(): array
            {
                return [{$phones}];
            }
        PHP;
        $kept = implode(', ', array_map(fn (Field $f) => "'{$f->name}' => '".($f->format ?? $f->kind)."'", array_filter($d->fields, fn (Field $f) => in_array($f->format, Field::KEPT_IN_ONE_FORM, true) || $f->kind === 'json')));
        $richBlock .= $kept === '' ? '' : <<<PHP


            /** Fields kept in one form, by their format: an email in small letters, a colour as #aabbcc, a domain without its https://. Put in it before they are checked. */
            protected function kept(): array
            {
                return [{$kept}];
            }
        PHP;
        $together = implode(', ', array_map(fn (array $set) => '['
            ."'fields' => [".implode(', ', array_map(fn (string $name) => "'{$name}'", $set)).'], '
            ."'table' => '{$d->table}', "
            ."'message' => ".var_export($this->togetherMessage($d, $set), true).']', $d->unique));
        $madeBlock .= $together === '' ? '' : <<<PHP


            /** Fields whose values go together once only. Checked against the trash too, as the database's index is. */
            protected function together(): array
            {
                return [{$together}];
            }
        PHP;
        $conditions = implode(', ', array_map(fn (Field $f) => "'{$f->name}' => ["
            ."'on' => '".array_key_first($f->when)."', "
            ."'values' => [".implode(', ', array_map(fn ($value) => var_export($value, true), $f->when[array_key_first($f->when)])).'], '
            ."'required' => ".($f->required ? 'true' : 'false').', '
            ."'message' => ".var_export($this->whenMessage($d, $f), true).']', array_filter($d->fields, fn (Field $f) => $f->conditional())));
        $madeBlock .= $conditions === '' ? '' : <<<PHP


            /** Fields that apply for some values of another only. Elsewhere they are emptied; where they apply, a required one is needed. */
            protected function conditions(): array
            {
                return [{$conditions}];
            }
        PHP;
        $lines = $this->lineItems($d, $all);
        $linesBlock = $lines === null ? '' : <<<PHP


            /** Its lines, sent as "items": {$this->lower($lines['resource']->pluralLabel)}, checked by their own rules and saved with it. */
            protected function lineItems(): ?array
            {
                return ['request' => {$lines['resource']->name}Request::class, 'model' => \App\Models\\{$lines['resource']->name}::class, 'field' => '{$lines['field']->name}', 'column' => '{$lines['field']->column()}'];
            }
        PHP;
        $m = self::M;
        $e = self::E;

        return <<<PHP
        <?php

        namespace App\Http\Requests\Nevela;

        use App\Models\\{$d->name};
        use Illuminate\Support\Facades\Gate;
        use Illuminate\Validation\Rule;
        use Nevela\Laravel\Http\ResourceRequest;

        /**
         * Validation for creating (POST), replacing (PUT) and patching (PATCH) a {$d->label}.
         * PATCH makes every rule "sometimes"; PUT clears optional fields left out.
         */
        class {$d->name}Request extends ResourceRequest
        {
            public function authorize(): bool
            {
                \${$var} = \$this->route('{$param}');

                return \${$var} instanceof {$d->name}
                    ? Gate::allows('update', \${$var})
                    : Gate::allows('create', {$d->name}::class);
            }

            {$m}
            public function rules(): array
            {
                \${$var} = \$this->route('{$param}');

                return [
        {$ruleLines}
                ];
            }

            protected function columns(): array
            {
                return [{$columnMap}];
            }{$richBlock}{$defaultsBlock}{$madeBlock}{$linesBlock}
            {$e}
        }

        PHP;
    }

    /**
     * @param  list<Descriptor>  $all
     * @return list<string> PHP expressions
     */
    private function rules(Descriptor $d, Field $f, array $all = []): array
    {
        // A slug made from another field, a number, a copy and an owner may be left empty: they are filled in.
        $rules = [$f->alwaysRequired() && $f->from === null && $f->auto === null && $d->owner !== $f->name ? "'required'" : "'nullable'"];
        // With a default, leaving it out is saying "the usual". Sent, it is checked like any other.
        if ($f->whenLeftOut() !== null) {
            array_unshift($rules, "'sometimes'");
        }
        // A length of the field's own takes the place of the usual one.
        $max = fn (int $usual) => "'max:".($f->maxLength ?? $usual)."'";
        $type = match (true) {
            // An integer id is up to 18 digits, which is as many as always fit in the column.
            $f->kind === 'belongsTo' => [...($this->hasIntIds((string) $f->target, $d, $all) ? ["'integer'", "'digits_between:1,18'"] : ["'uuid'"]), "Rule::exists('{$this->tableOf((string) $f->target, $d, $all)}', 'id')"],
            // Several files: a list (not an object of keys), each checked under "gallery.*". Required is one at least.
            $f->multiple => ["'list'", "'max:".Field::MAX_FILES."'"],
            $f->kind === 'json' => ["'array'"],
            $f->format === 'domain' => ["'string'", "'regex:".Field::DOMAIN_PATTERN."'"],
            $f->format === 'country' => ["'string'", 'Rule::in(\\Nevela\\Laravel\\Support\\Countries::CODES)'],
            $f->format === 'time' => ["'string'", "'regex:".Field::TIME_PATTERN."'"],
            $f->kind === 'file' => ["'string'", "'max:512'", "new \\Nevela\\Laravel\\Rules\\UploadKey('{$d->name}', '{$f->name}')"],
            $f->format === 'email' => ["'email'", $max(255)],
            $f->format === 'url' => ["'url:http,https'", $max(2048)],
            $f->format === 'tel' && $f->country !== null => ["'string'", $max(32), "new \\Nevela\\Laravel\\Rules\\Phone('{$f->country}')"],
            $f->format === 'tel' => ["'string'", $max(32), 'new \\Nevela\\Laravel\\Rules\\Phone'],
            $f->format === 'slug' => ["'string'", "'alpha_dash'", $max(255)],
            $f->format === 'color' => ["'string'", "'regex:/^#[0-9a-fA-F]{6}$/'"],
            $f->kind === 'string' => ["'string'", $max(255)],
            $f->kind === 'text' => ["'string'", $max(65535)],
            $f->kind === 'int' && $f->format === 'percent' => ["'integer'", "'between:0,100'"],
            $f->kind === 'int' && $f->format === 'rating' => ["'integer'", "'between:1,{$f->mostStars()}'"],
            $f->kind === 'int' => ["'integer'"],
            $f->kind === 'float' && $f->format === 'percent' => ["'numeric'", "'between:0,100'"],
            $f->kind === 'float' && $f->format === 'rating' => ["'numeric'", "'between:1,{$f->mostStars()}'"],
            $f->kind === 'float' => ["'numeric'"],
            $f->kind === 'boolean' => ["'boolean'"],
            $f->kind === 'date' => ["'date_format:Y-m-d'"],
            $f->kind === 'datetime' => ["'date'"],
            $f->kind === 'enum' => ['Rule::in(['.implode(', ', array_map(fn ($o) => "'{$o}'", $f->options)).'])'],
        };
        $rules = [...$rules, ...$type];
        // How many of a thing a line has is at least one: a line of minus two would take money off an order. (Only a line's:
        // a product's own "quantity" is what is in stock, and may be none.)
        if (in_array($f->kind, ['int', 'float'], true) && preg_match('/^(quantity|qty)$/i', $f->name) && array_filter($all, fn (Descriptor $o) => $o->items === $d->name) !== []) {
            $rules[] = $f->kind === 'int' ? "'min:1'" : "'gt:0'";
        }
        if ($f->unique) {
            $rules[] = "Rule::unique('{$d->table}', '{$f->column()}')->ignore(\${$d->variable()})";
        }

        return $rules;
    }

    /** @param list<Descriptor> $all */
    public function resource(Descriptor $d, array $all = []): string
    {
        $lines = [];
        foreach ($d->fields as $f) {
            $value = match (true) {
                $f->kind === 'date' => "\$this->{$f->column()}?->format('Y-m-d')",
                $f->kind === 'datetime' => "\$this->{$f->column()}?->toJSON()",
                // Cleaned again on the way out: HTML can reach a table without passing a request.
                $f->isRich() => "\\Nevela\\Laravel\\Nevela::html(\$this->{$f->column()})",
                // An id is a string in the API whatever it is in the database.
                $f->kind === 'belongsTo' && $this->hasIntIds((string) $f->target, $d, $all) => "\$this->{$f->column()} === null ? null : (string) \$this->{$f->column()}",
                default => "\$this->{$f->column()}",
            };
            $lines[] = "            '{$f->name}' => {$value},";
            if ($f->multiple) {
                // Each file's details, in the order the keys are in.
                $lines[] = "            '{$f->name}Files' => array_map(fn (string \$key) => \\Nevela\\Laravel\\Nevela::file(\$key), \$this->{$f->column()} ?? []),";
            } elseif ($f->kind === 'file') {
                // The key is what a record stores; this is what a page needs to show it.
                $lines[] = $f->private
                    // A private file is fetched through its record, so its details say which record.
                    ? "            '{$f->name}File' => \\Nevela\\Laravel\\Nevela::privateFile(\$this->{$f->column()}, '{$d->slug}', \$this->getKey(), '{$f->name}'),"
                    : "            '{$f->name}File' => \\Nevela\\Laravel\\Nevela::file(\$this->{$f->column()}),";
            }
        }
        if (($items = $this->lineItems($d, $all)) !== null) {
            // A record's own page, and what a save answers, have them. A list leaves them out.
            $lines[] = "            'items' => \$this->whenLoaded('{$items['name']}', fn () => {$items['resource']->name}Resource::collection(\$this->{$items['name']})->resolve(\$request)),";
        }
        if ($d->public?->confirm !== null) {
            // Not a field: when the address was proved, for the dashboard to say "Not confirmed" until it is.
            $lines[] = "            'confirmedAt' => \$this->confirmed_at?->toJSON(),";
        }
        $body = implode("\n", $lines);
        $id = $d->idType === 'int' ? '(string) $this->id' : '$this->id';
        $m = self::M;
        $e = self::E;

        return <<<PHP
        <?php

        namespace App\Http\Resources\Nevela;

        use Illuminate\Http\Request;
        use Illuminate\Http\Resources\Json\JsonResource;

        /** A {$d->label} as Flare's client expects it: camelCase keys, unwrapped. */
        class {$d->name}Resource extends JsonResource
        {
            public static \$wrap = null;

            public function toArray(Request \$request): array
            {
                return [
                    'id' => {$id},
                    {$m}
        {$body}
                    {$e}
                    'createdAt' => \$this->created_at?->toJSON(),
                    'updatedAt' => \$this->updated_at?->toJSON(),
                ];
            }
        }

        PHP;
    }

    /** @param list<Descriptor> $all */
    public function controller(Descriptor $d, array $all = []): string
    {
        $var = $d->variable();
        $lines = $this->lineItems($d, $all);
        $guards = [];
        foreach ($this->children($d, $all) as $child) {
            if (! $child['field']->required || $child === $lines) {
                continue; // the database clears an optional link itself, and lines go with what they are lines of
            }
            $one = strtolower($child['resource']->label);
            $many = strtolower($child['resource']->pluralLabel);
            $parent = $this->lower($d->label);
            $guards[] = <<<PHP
                if ((\$count = \\App\\Models\\{$child['resource']->name}::query()->where('{$child['field']->column()}', \${$var}->getKey())->count()) > 0) {
                    return response()->json(['error' => \$count === 1
                        ? '1 {$one} belongs to this {$parent}. Move or delete it first.'
                        : "{\$count} {$many} belong to this {$parent}. Move or delete them first."], 409);
                }
        PHP;
        }
        $guardBlock = $guards ? "\n".implode("\n", array_map(fn (string $g) => rtrim($g), $guards)) : '';
        $destroyReturn = $guards ? 'Response|JsonResponse' : 'Response';
        // With lines, a save is the record and its lines together or neither, and one record
        // is answered with its lines.
        $store = "\${$var} = {$d->name}::create(\$request->values());";
        $update = "\${$var}->update(\$request->values());";
        $load = '';
        if ($lines !== null) {
            $store = <<<PHP
            \${$var} = \\Illuminate\\Support\\Facades\\DB::transaction(function () use (\$request) {
                        \${$var} = {$d->name}::create(\$request->values());
                        \$request->saveItems(\${$var});

                        return \${$var};
                    });
            PHP;
            $update = <<<PHP
            \\Illuminate\\Support\\Facades\\DB::transaction(function () use (\$request, \${$var}) {
                        \${$var}->update(\$request->values());
                        \$request->saveItems(\${$var});
                    });
            PHP;
            $load = "->load('{$lines['name']}')";
        }
        $m = self::M;
        $e = self::E;

        return <<<PHP
        <?php

        namespace App\Http\Controllers\Api;

        use App\Http\Controllers\Controller;
        use App\Http\Requests\Nevela\\{$d->name}Request;
        use App\Http\Resources\Nevela\\{$d->name}Resource;
        use App\Models\\{$d->name};
        use Illuminate\Http\JsonResponse;
        use Illuminate\Http\Request;
        use Illuminate\Http\Response;
        use Illuminate\Support\Facades\Gate;
        use Nevela\Laravel\Nevela;

        /**
         * {$d->pluralLabel} over Flare's REST contract:
         * GET /{$d->slug}?page&perPage&sort=-createdAt&q&filter[field] → { data, meta }.
         */
        class {$d->name}Controller extends Controller
        {
            {$m}
            public function index(Request \$request): JsonResponse
            {
                Gate::authorize('viewAny', {$d->name}::class);

                return Nevela::list({$d->name}::query(), '{$d->name}', \$request, {$d->name}Resource::class);
            }

            public function stats(Request \$request): JsonResponse
            {
                Gate::authorize('viewAny', {$d->name}::class);

                return Nevela::stats({$d->name}::query(), '{$d->name}', \$request);
            }

            public function insights(Request \$request): JsonResponse
            {
                Gate::authorize('viewAny', {$d->name}::class);

                return Nevela::insights({$d->name}::query(), '{$d->name}', \$request);
            }

            public function store({$d->name}Request \$request): JsonResponse
            {
                {$store}

                return (new {$d->name}Resource(\${$var}->refresh(){$load}))
                    ->response()
                    ->setStatusCode(201)
                    ->header('Location', \$request->url().'/'.\${$var}->getKey());
            }

            public function bulk(Request \$request): JsonResponse
            {
                Gate::authorize('create', {$d->name}::class);

                return Nevela::createMany({$d->name}::class, {$d->name}Request::class, {$d->name}Resource::class, \$request);
            }

            public function show({$d->name} \${$var}): {$d->name}Resource
            {
                Gate::authorize('view', \${$var});

                return new {$d->name}Resource(\${$var}{$load});
            }

            public function update({$d->name}Request \$request, {$d->name} \${$var}): {$d->name}Resource
            {
                {$update}

                return new {$d->name}Resource(\${$var}->refresh(){$load});
            }

            public function destroy({$d->name} \${$var}): {$destroyReturn}
            {
                Gate::authorize('delete', \${$var});{$guardBlock}
                \${$var}->delete();

                return response()->noContent();
            }
            {$e}
        }

        PHP;
    }

    private function lower(string $label): string
    {
        return strtolower($label);
    }

    public function policy(Descriptor $d): string
    {
        $var = $d->variable();

        return <<<PHP
        <?php

        namespace App\Policies;

        use App\Models\\{$d->name};
        use App\Models\User;

        /**
         * Who may do what with {$d->pluralLabel}. Generated once — this file is yours.
         *
         * Each action asks for a permission, which a person has through their roles
         * (the dashboard's Roles screen). Add your own conditions beside them, e.g.
         * `return \$user->can('{$d->table}.edit') && \${$var}->user_id === \$user->id;`.
         */
        class {$d->name}Policy
        {
            public function viewAny(User \$user): bool
            {
                return \$user->can('{$d->table}.view');
            }

            public function view(User \$user, {$d->name} \${$var}): bool
            {
                return \$user->can('{$d->table}.view');
            }

            public function create(User \$user): bool
            {
                return \$user->can('{$d->table}.create');
            }

            public function update(User \$user, {$d->name} \${$var}): bool
            {
                return \$user->can('{$d->table}.edit');
            }

            public function delete(User \$user, {$d->name} \${$var}): bool
            {
                return \$user->can('{$d->table}.delete');
            }

            /** Bring a deleted one back from the trash. */
            public function restore(User \$user, {$d->name} \${$var}): bool
            {
                return \$user->can('{$d->table}.delete');
            }

            /** Remove a deleted one from the trash, for good. */
            public function forceDelete(User \$user, {$d->name} \${$var}): bool
            {
                return \$user->can('{$d->table}.delete');
            }
        }

        PHP;
    }

    /** @param list<Descriptor> $all */
    public function typescript(Descriptor $d, array $all = []): string
    {
        $j = fn (mixed $v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $config = [
            "  name: {$j($d->name)},",
            "  table: {$j($d->table)},",
            "  slug: {$j($d->slug)},",
            "  label: {$j($d->label)},",
            "  pluralLabel: {$j($d->pluralLabel)},",
        ];
        if ($d->icon) {
            $config[] = "  icon: {$j($d->icon)},";
        }
        if ($d->group) {
            $config[] = "  group: {$j($d->group)},";
        }
        if ($d->titleField) {
            $config[] = "  titleField: {$j($d->titleField)},";
        }
        $fields = [];
        foreach ($d->fields as $f) {
            $options = array_filter([
                // (A slug made from another field is optional in the form: left empty, Laravel makes it.)
                'required' => $f->alwaysRequired() && $f->from === null && $f->auto === null && $d->owner !== $f->name ? null : 'false',
                'unique' => $f->unique ? 'true' : null,
                'label' => $f->label ? $j($f->label) : null,
                'format' => in_array($f->format, ['money', 'percent', 'rating'], true) ? $j($f->format) : null,
                'currency' => ($currency = $this->currencyOf($f)) !== null ? $j($currency) : null,
                'optionLabels' => $f->optionLabels !== [] ? $j($f->optionLabels) : null,
                'maxLength' => $f->maxLength !== null ? (string) $f->maxLength : null,
                'max' => $f->max !== null ? (string) $f->max : null,
                'placeholder' => $f->auto !== null ? $j("Left empty: the next {$f->auto}- number") : null,
                'default' => $f->whenLeftOut() !== null ? $j($f->whenLeftOut()) : null,
                // What the migration does when the parent goes: an optional link is cleared.
                'onDelete' => $f->kind === 'belongsTo' && ! $f->required ? '"set null"' : null,
                // In the table or not. A picture is worth a column; Flare leaves files out, so it is said.
                'list' => match ($f->listing()) {
                    'none' => 'false',
                    'auto' => $f->kind === 'file' ? 'true' : null,
                    default => 'true',
                },
            ]);
            $parts = array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($options), $options);
            if ($f->private) {
                $parts[] = '...({ private: true } as {})';
            }
            if ($f->from !== null) {
                $parts[] = '...({ from: '.$j($f->from).' } as {})';
            }
            if ($f->auto !== null) {
                $parts[] = '...({ auto: '.$j($f->auto).' } as {})';
            }
            if ($f->country !== null) {
                // The dashboard's phone field stays on that country rather than offering every one.
                $parts[] = '...({ country: '.$j($f->country).' } as {})';
            } elseif ($f->format === 'tel' && $this->phoneCountry !== null) {
                // And this one starts on the app's.
                $parts[] = '...({ startsAt: '.$j($this->phoneCountry).' } as {})';
            }
            if ($f->conditional()) {
                // Shown in the form only where it applies, and required there if it is required at all.
                $on = (string) array_key_first($f->when);
                $parts[] = '...({ when: '.$j(['field' => $on, 'values' => $f->when[$on], 'required' => $f->required]).' } as {})';
            }
            if (in_array($f->listing(), ['shown', 'hidden'], true)) {
                // Decided, not left to the dashboard: shown whatever else there is, or off until turned on.
                $parts[] = '...({ column: '.$j($f->listing()).' } as {})';
            }
            if ($f->isRich()) {
                // Flare has no word for it, so it is said in passing: the dashboard reads `rich` off the field.
                $parts[] = '...({ rich: true } as {})';
            }
            if ($f->format === 'time') {
                // Nor for this.
                $parts[] = '...({ time: true } as {})';
            }
            if ($f->multiple) {
                // Flare's file is one key, so several are its JSON: a list of keys, which the dashboard draws as files from `files`.
                $parts[] = 'sortable: false';
                $parts[] = '...({ files: '.$j($f->accept).' } as {})';
            }
            $opts = $parts ? '{ '.implode(', ', $parts).' }' : '';
            $call = match (true) {
                $f->multiple => "field.json({$opts})",
                $f->kind === 'belongsTo' => "field.belongsTo({$j($f->target)}".($opts ? ", {$opts}" : '').')',
                $f->kind === 'file' => "field.file({$j($f->accept)}".($opts ? ", {$opts}" : '').')',
                $f->kind === 'enum' => "field.enum({$j($f->options)}".($opts ? ", {$opts}" : '').')',
                $f->format === 'time' => "field.string({$opts})",
                $f->kind === 'string' && $f->format !== null => "field.{$f->format}({$opts})",
                default => "field.{$f->kind}({$opts})",
            };
            $fields[] = "    {$f->name}: {$call},";
        }
        foreach ($this->children($d, $all) as $child) {
            $fields[] = "    {$child['name']}: field.hasMany({$j($child['resource']->name)}, { foreignKey: {$j($child['field']->name)} }),";
        }
        $configLines = implode("\n", $config);
        $fieldLines = implode("\n", $fields);
        $file = Naming::kebab($d->name);
        $m = self::M;
        $e = self::E;

        return <<<TS
        // Generated by Nevela from nevela/resources/{$file}.json in the Laravel app.
        // Laravel owns validation, authorization and persistence; this descriptor tells the
        // Flare dashboard how to render the resource. Change fields in the JSON and run
        // `php artisan nevela:generate`. Display-only options may go below the block.
        import { defineResource, field } from "@flaredev/core";

        export default defineResource({
          {$m}
        {$configLines}
          fields: {
        {$fieldLines}
          },
          {$e}
        });

        TS;
    }
}
