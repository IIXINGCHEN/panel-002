<?php

namespace App\Support\Integrations\Cloudflare;

/**
 * The permissions a Cloudflare token needs, in one place: the link that opens
 * Cloudflare's create-token form with them filled in, the prompt for the
 * person's own AI agent, and the list to follow by hand all read from here,
 * so they cannot drift apart.
 *
 * Domains and cache are the base. Load balancers and serverless apps are
 * extras the person asks for, so the token holds nothing more than they want.
 *
 * A permission has a link key only where Cloudflare's docs name one. The
 * create-token page drops a key it doesn't know without a word, so a
 * permission with no documented key is left out of the link and listed as
 * one to add by hand.
 *
 * @phpstan-type Permission array{label: string, extra: string|null, key: string|null, type: string|null, source: string|null}
 * @phpstan-type Variant array{link: string, hint: string, prompt: string, permissions: list<string>, byHand: list<string>, account: bool}
 * @phpstan-type Guide array{extras: list<array{key: string, label: string}>, variants: array<string, Variant>}
 */
final class CloudflareTokenGuide
{
    public const string FORM = 'https://dash.cloudflare.com/profile/api-tokens';

    public const string NAME = 'ServerOS';

    public const string LOAD_BALANCERS = 'load_balancers';

    public const string SERVERLESS = 'serverless';

    /** Where each link key is documented. */
    private const string TEMPLATES = 'https://developers.cloudflare.com/fundamentals/api/how-to/account-owned-token-template/';

    /** Cloudflare's names for the permissions, to match a key to the one it fills in. */
    private const string REFERENCE = 'https://developers.cloudflare.com/fundamentals/api/reference/template/';

    /**
     * Every permission, in the order the person sees them.
     *
     * @return list<Permission>
     */
    public static function permissions(): array
    {
        return [
            ['label' => 'Zone › Zone › Read', 'extra' => null, 'key' => 'zone', 'type' => 'read', 'source' => self::TEMPLATES.' (key table: zone, "Zone management"; type read) and '.self::REFERENCE.' (Zone Read)'],
            ['label' => 'Zone › DNS › Edit', 'extra' => null, 'key' => 'dns', 'type' => 'edit', 'source' => self::TEMPLATES.' (DNS read/write example: dns, edit)'],
            ['label' => 'Zone › Cache Purge › Purge', 'extra' => null, 'key' => 'cache', 'type' => 'purge', 'source' => self::TEMPLATES.' (key table: cache, "Cache purging"; type purge)'],
            ['label' => 'Account › Load Balancing: Monitors and Pools › Edit', 'extra' => self::LOAD_BALANCERS, 'key' => null, 'type' => null, 'source' => null],
            ['label' => 'Zone › Load Balancers › Edit', 'extra' => self::LOAD_BALANCERS, 'key' => null, 'type' => null, 'source' => null],
            ['label' => 'Account › Workers Scripts › Edit', 'extra' => self::SERVERLESS, 'key' => 'workers_scripts', 'type' => 'edit', 'source' => self::TEMPLATES.' (Workers examples: workers_scripts, edit)'],
            ['label' => 'Zone › Workers Routes › Edit', 'extra' => self::SERVERLESS, 'key' => 'workers_routes', 'type' => 'edit', 'source' => self::TEMPLATES.' (Workers full access example: workers_routes, edit). Custom domains need it: https://developers.cloudflare.com/workers/authorization/workers/#routes-and-custom-domains'],
        ];
    }

    /**
     * The permissions for a set of extras, base first.
     *
     * @param  list<string>  $extras
     * @return list<Permission>
     */
    public static function for(array $extras): array
    {
        return array_values(array_filter(
            self::permissions(),
            fn (array $permission) => $permission['extra'] === null || in_array($permission['extra'], $extras, true),
        ));
    }

    /**
     * The link to Cloudflare's create-token form, with the name and every
     * permission that has a documented key filled in. Cloudflare's docs make
     * accountId and zoneId required for a user token link and name no value
     * but all accounts (*) and all zones (all), so the form starts there. The
     * person narrows it in Cloudflare, and hint() says so.
     *
     * @param  list<string>  $extras
     */
    public static function link(array $extras): string
    {
        $keys = [];
        foreach (self::for($extras) as $permission) {
            if ($permission['key'] !== null && $permission['type'] !== null) {
                $keys[] = ['key' => $permission['key'], 'type' => $permission['type']];
            }
        }

        return self::FORM.'?'.http_build_query([
            'permissionGroupKeys' => json_encode($keys, JSON_THROW_ON_ERROR),
            'accountId' => '*',
            'zoneId' => 'all',
            'name' => self::NAME,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Whether a permission is on the account, not on a zone. The link opens
     * the form for all accounts, so the person has to choose one then.
     *
     * @param  list<string>  $extras
     */
    public static function needsAccount(array $extras): bool
    {
        foreach (self::for($extras) as $permission) {
            if (str_starts_with($permission['label'], 'Account › ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the dialog says under the buttons, in the order the person acts:
     * the link fills in what it can, the permissions it can't are added by
     * hand (an account permission is what makes the account scope show up),
     * then the scope is narrowed (the form opens on all zones, and all
     * accounts with an account permission; Cloudflare's docs call that part
     * of the form Policies), then the token is created.
     *
     * @param  list<string>  $extras
     */
    public static function hint(array $extras): string
    {
        $byHand = self::byHand($extras);

        $sentences = array_filter([
            __('Cloudflare opens with the permissions filled in.'),
            $byHand === [] ? null : __('The link can’t fill in :permissions. Add them by hand in Cloudflare.', ['permissions' => implode(', ', $byHand)]),
            self::needsAccount($extras)
                ? __('The token is set to all accounts and all zones. Under Policies, set the scope to the account, and to only the zones ServerOS may change.')
                : __('The token is set to all zones. Under Policies, set the scope to only the zones ServerOS may change.'),
            __('Then create the token. Or copy a prompt for your own AI agent.'),
        ]);

        // Chinese and Japanese sentences end in a full-width mark that already leaves room, so no space follows it.
        $hint = '';
        foreach ($sentences as $sentence) {
            $hint .= ($hint === '' || preg_match('/[。！？]$/u', $hint) ? '' : ' ').$sentence;
        }

        return $hint;
    }

    /**
     * The permissions the link cannot fill in, for the person to add by hand.
     *
     * @param  list<string>  $extras
     * @return list<string>
     */
    public static function byHand(array $extras): array
    {
        return array_values(array_map(
            fn (array $permission) => $permission['label'],
            array_filter(self::for($extras), fn (array $permission) => $permission['key'] === null),
        ));
    }

    /**
     * What to give the person's own AI agent. It holds no secret and no
     * account, server or panel detail.
     *
     * @param  list<string>  $extras
     */
    public static function prompt(array $extras): string
    {
        $permissions = array_map(fn (array $permission) => '- '.$permission['label'], self::for($extras));

        return implode("\n", [
            __('Make me a Cloudflare API token for ServerOS, a server control panel. Use my Cloudflare dashboard or API access.'),
            '',
            __('It has to be a user API token (My Profile › API Tokens), named “:name”, with exactly these permissions:', ['name' => self::NAME]),
            ...$permissions,
            '',
            self::needsAccount($extras)
                ? __('Limit it to the zones ServerOS may change, and to the account they are in. Ask me which zones and which account if you don’t know.')
                : __('Limit it to the zones ServerOS may change. Ask me which zones if you don’t know.'),
            '',
            __('Before you create anything, show me the plan and wait for my OK.'),
            __('Show the token only to me, so I can paste it into ServerOS. Don’t share it anywhere else.'),
            __('Don’t ask me to paste an existing key or token into this chat.'),
        ]);
    }

    /**
     * Everything the dialog shows, for each combination of extras, so what it
     * hands over is built here and nowhere else. A variant is keyed by its
     * extras in the order of "extras", joined with a comma, and empty for
     * the base alone.
     *
     * @return Guide
     */
    public static function guide(): array
    {
        $extras = [self::LOAD_BALANCERS, self::SERVERLESS];
        $variants = [];
        foreach ([[], [self::LOAD_BALANCERS], [self::SERVERLESS], $extras] as $chosen) {
            $variants[implode(',', $chosen)] = [
                'link' => self::link($chosen),
                'hint' => self::hint($chosen),
                'prompt' => self::prompt($chosen),
                'permissions' => array_map(fn (array $permission) => $permission['label'], self::for($chosen)),
                'byHand' => self::byHand($chosen),
                'account' => self::needsAccount($chosen),
            ];
        }

        return [
            'extras' => [
                ['key' => self::LOAD_BALANCERS, 'label' => __('Load balancers')],
                ['key' => self::SERVERLESS, 'label' => __('Serverless apps')],
            ],
            'variants' => $variants,
        ];
    }
}
