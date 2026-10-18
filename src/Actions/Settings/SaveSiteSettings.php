<?php

declare(strict_types=1);

namespace Sunrice\Actions\Settings;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Sunrice\Models\Comment;
use Sunrice\Models\EntryTranslation;
use Sunrice\Models\Setting;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\Branding;
use Sunrice\Support\Locales;
use Sunrice\Support\SiteSettings;

/**
 * Validates and stores the site settings (see SiteSettings) and the
 * homepage entry.
 */
class SaveSiteSettings
{
    public const LOCALE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/';

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function handle(array $input): void
    {
        $validated = validator($input, [
            ...static::seoRules(),
            ...static::commentRules(),
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'timezone' => ['required', 'timezone:all'],
            'homepage_entry_id' => ['nullable', 'integer', Rule::exists('sunrice_entries', 'id')],
            'locales' => ['required', 'array'],
            'locales.main' => ['required', 'string', 'regex:'.self::LOCALE_PATTERN],
            'locales.available' => ['required', 'array', 'min:1'],
            'locales.available.*' => ['required', 'string', 'distinct', 'regex:'.self::LOCALE_PATTERN],
            'locales.names' => ['array'],
            'locales.names.*' => ['nullable', 'string', 'max:100'],
            'branding' => ['array'],
            'branding.name' => ['nullable', 'string', 'max:60'],
            'branding.tagline' => ['nullable', 'string', 'max:80'],
            'branding.logo' => ['nullable', 'integer', Rule::exists('sunrice_assets', 'id')],
            'branding.font' => ['nullable', Rule::in(array_keys(Branding::FONTS))],
            'branding.color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.login' => ['array'],
            'branding.login.layout' => ['nullable', Rule::in(Branding::LOGIN_LAYOUTS)],
            'branding.login.eyebrow' => ['nullable', 'string', 'max:60'],
            'branding.login.headline' => ['nullable', 'string', 'max:120'],
            'branding.login.text' => ['nullable', 'string', 'max:300'],
            'branding.login.footer' => ['nullable', 'string', 'max:120'],
            'branding.login.image' => ['nullable', 'integer', Rule::exists('sunrice_assets', 'id')],
            'branding.login.title' => ['nullable', 'string', 'max:80'],
            'branding.login.intro' => ['nullable', 'string', 'max:200'],
            'code' => ['array'],
            'code.head' => ['nullable', 'string', 'max:20000'],
            'code.body_start' => ['nullable', 'string', 'max:20000'],
            'code.body_end' => ['nullable', 'string', 'max:20000'],
            'security' => ['array'],
            'security.two_factor' => ['boolean'],
            'security.alerts' => ['boolean'],
            'security.alert_roles' => ['array'],
            'security.alert_roles.*' => ['string', Rule::exists((string) config('permission.table_names.roles', 'roles'), 'name')],
            'security.alert_emails' => ['array', 'max:20'],
            'security.alert_emails.*' => ['email', 'max:255'],
        ], [
            'locales.*.regex' => 'Use a language code such as "en", "id" or "pt-BR".',
            'locales.available.*.regex' => 'Use a language code such as "en", "id" or "pt-BR".',
        ])->validate();

        $locales = $validated['locales'];
        $available = array_values(array_unique([$locales['main'], ...$locales['available']]));
        $names = array_filter(
            array_intersect_key((array) ($locales['names'] ?? []), array_flip($available)),
            fn ($name) => is_string($name) && trim($name) !== '',
        );

        // Content is stored per language code: switching the main language
        // after content exists would orphan it.
        if ($locales['main'] !== Locales::main() && EntryTranslation::query()->exists()) {
            throw ValidationException::withMessages([
                'locales.main' => 'The main language can\'t be changed once content exists.',
            ]);
        }

        $before = [
            'two_factor' => (bool) config('sunrice.auth.two_factor'),
            'code' => array_map(fn (string $key) => (string) config("sunrice.code.{$key}"), ['head' => 'head', 'body_start' => 'body_start', 'body_end' => 'body_end']),
        ];

        SiteSettings::save([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'timezone' => $validated['timezone'],
            'locales' => ['main' => $locales['main'], 'available' => $available, 'names' => $names],
            // Edited on Settings → SEO: kept as they are when not sent.
            'seo' => array_key_exists('seo', $input) ? static::seo((array) ($validated['seo'] ?? [])) : (array) (SiteSettings::current()['seo'] ?? []),
            'branding' => [
                'name' => trim((string) ($validated['branding']['name'] ?? '')) ?: Branding::DEFAULT_NAME,
                'tagline' => trim((string) ($validated['branding']['tagline'] ?? '')),
                'logo' => $validated['branding']['logo'] ?? null,
                'font' => $validated['branding']['font'] ?? 'instrument-sans',
                'color' => isset($validated['branding']['color']) ? strtolower($validated['branding']['color']) : null,
                // Kept as they are when not sent (e.g. an older admin page).
                'login' => array_key_exists('login', (array) ($input['branding'] ?? []))
                    ? static::login((array) ($validated['branding']['login'] ?? []))
                    : (array) (SiteSettings::current()['branding']['login'] ?? []),
            ],
            'code' => [
                'head' => $validated['code']['head'] ?? null,
                'body_start' => $validated['code']['body_start'] ?? null,
                'body_end' => $validated['code']['body_end'] ?? null,
            ],
            'security' => [
                'two_factor' => (bool) ($validated['security']['two_factor'] ?? false),
                // Kept as they are when not sent (e.g. an older admin page).
                ...(array_key_exists('alerts', (array) ($input['security'] ?? [])) ? [
                    'alerts' => (bool) $validated['security']['alerts'],
                    'alert_roles' => array_values(array_unique((array) ($validated['security']['alert_roles'] ?? []))),
                    'alert_emails' => array_values(array_unique(array_map(fn ($email) => mb_strtolower(trim((string) $email)), (array) ($validated['security']['alert_emails'] ?? [])))),
                ] : [
                    'alerts' => (bool) config('sunrice.security.alerts.enabled', true),
                    'alert_roles' => (array) config('sunrice.security.alerts.roles', []),
                    'alert_emails' => (array) config('sunrice.security.alerts.emails', []),
                ]),
            ],
            // Kept as they are when not sent (e.g. an older admin page).
            'comments' => array_key_exists('comments', $input) ? static::comments((array) ($validated['comments'] ?? [])) : (array) (SiteSettings::current()['comments'] ?? []),
        ]);

        Setting::set('homepage_entry_id', $validated['homepage_entry_id'] ?? null);

        static::recordSecurityChanges($before);
    }

    /**
     * Security events for changes that weaken the admin or touch every
     * page: two-factor login turned on or off, code snippets changed
     * (they are printed as-is, so a snippet can run script on the site).
     *
     * @param  array{two_factor: bool, code: array<string, string>}  $before
     */
    protected static function recordSecurityChanges(array $before): void
    {
        $security = app(SecurityLog::class);
        $twoFactor = (bool) config('sunrice.auth.two_factor');
        if ($twoFactor !== $before['two_factor']) {
            $security->record($twoFactor ? 'two-factor turned on' : 'two-factor turned off', null, null, [
                'note' => $twoFactor ? 'every login now needs an emailed code' : 'logins no longer need an emailed code',
            ]);
        }

        $changed = array_keys(array_filter(
            $before['code'],
            fn (string $old, string $key) => $old !== (string) config("sunrice.code.{$key}"),
            ARRAY_FILTER_USE_BOTH,
        ));
        if ($changed !== []) {
            $security->record('code snippets changed', null, null, [
                'note' => implode(', ', array_map(fn (string $key) => str_replace('_', ' ', $key), $changed)),
            ]);
        }
    }

    /**
     * Login page texts: trimmed, and empty ones stored as null so the
     * built-in wording shows.
     *
     * @param  array<string, mixed>  $login
     * @return array<string, mixed>
     */
    protected static function login(array $login): array
    {
        $text = fn (string $key) => trim((string) ($login[$key] ?? '')) ?: null;

        return [
            'layout' => $login['layout'] ?? 'split',
            'eyebrow' => $text('eyebrow'),
            'headline' => $text('headline'),
            'text' => $text('text'),
            'footer' => $text('footer'),
            'image' => $login['image'] ?? null,
            'title' => $text('title'),
            'intro' => $text('intro'),
        ];
    }

    /** @return array<string, mixed> */
    public static function seoRules(): array
    {
        return [
            'seo' => ['array'],
            'seo.noindex' => ['boolean'],
            'seo.twitter_site' => ['nullable', 'string', 'max:50', 'regex:/^@?\w+$/'],
            'seo.image' => ['nullable', 'integer', Rule::exists('sunrice_assets', 'id')],
            'seo.title_suffix' => ['boolean'],
            'seo.title_separator' => ['nullable', 'string', 'max:5'],
        ];
    }

    /** @return array<string, mixed> */
    public static function commentRules(): array
    {
        return [
            'comments' => ['array'],
            'comments.moderation' => ['nullable', Rule::in(Comment::MODERATION)],
            'comments.require_login' => ['boolean'],
            'comments.captcha' => ['boolean'],
            'comments.rate_limit' => ['array'],
            'comments.rate_limit.attempts' => ['nullable', 'integer', 'min:1', 'max:100'],
            'comments.rate_limit.per_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'comments.close_after_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'comments.max_depth' => ['nullable', 'integer', 'min:1', 'max:10'],
            'comments.notify' => ['boolean'],
            'comments.notify_roles' => ['array'],
            'comments.notify_roles.*' => ['string', Rule::exists((string) config('permission.table_names.roles', 'roles'), 'name')],
            'comments.notify_emails' => ['array'],
            'comments.notify_emails.*' => ['email', 'max:255'],
            'comments.reply_notifications' => ['boolean'],
        ];
    }

    /**
     * Comment settings from validated input.
     *
     * @param  array<string, mixed>  $comments
     * @return array<string, mixed>
     */
    public static function comments(array $comments): array
    {
        return [
            'moderation' => $comments['moderation'] ?? 'first_time',
            'require_login' => (bool) ($comments['require_login'] ?? false),
            'captcha' => (bool) ($comments['captcha'] ?? false),
            'rate_limit' => [
                'attempts' => (int) ($comments['rate_limit']['attempts'] ?? 3),
                'per_minutes' => (int) ($comments['rate_limit']['per_minutes'] ?? 1),
            ],
            'close_after_days' => isset($comments['close_after_days']) ? (int) $comments['close_after_days'] : null,
            'max_depth' => (int) ($comments['max_depth'] ?? 3),
            'notify' => (bool) ($comments['notify'] ?? false),
            'notify_roles' => array_values(array_unique((array) ($comments['notify_roles'] ?? []))),
            'notify_emails' => array_values(array_unique(array_map('mb_strtolower', (array) ($comments['notify_emails'] ?? [])))),
            'reply_notifications' => (bool) ($comments['reply_notifications'] ?? false),
        ];
    }

    /**
     * The site-wide search engine and sharing settings, from validated input.
     *
     * @param  array<string, mixed>  $seo
     * @return array<string, mixed>
     */
    public static function seo(array $seo): array
    {
        return [
            'noindex' => (bool) ($seo['noindex'] ?? false),
            'twitter_site' => $seo['twitter_site'] ?? null,
            'image' => $seo['image'] ?? null,
            'title_suffix' => (bool) ($seo['title_suffix'] ?? false),
            'title_separator' => trim((string) ($seo['title_separator'] ?? '')) ?: '|',
        ];
    }
}
