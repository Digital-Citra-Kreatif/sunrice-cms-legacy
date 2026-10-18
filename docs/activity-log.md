# Activity log

**Manage → Activity log** shows who created, changed or deleted what in the
admin, and when:

| Date | User | Source | Action | Activity | Details |
| --- | --- | --- | --- | --- | --- |
| 9 Oct 2026, 10:42 | Rina | Admin | published | Published entry “About us (Pages)” | title (en), data.body (en) |
| 9 Oct 2026, 10:41 | Rina | AI agent · Claude Desktop | updated | Updated entry “About us (Pages)” | title (en, draft) |
| 9 Oct 2026, 09:15 | Admin | Admin | updated | Updated setting “Site settings” | name, timezone |
| 8 Oct 2026, 17:02 | System | System | updated | Updated entry “Launch (News)” | title (id, draft) |

## What's recorded

- **Content**: entries (created, updated, published, unpublished, trashed,
  restored, deleted), terms, menus and their items, globals, assets and
  folders, forms and deleted submissions.
- **Structure**: collections, taxonomies, blueprints and fieldsets.
- **People**: users (and their roles), roles (and their permissions), AI
  access tokens.
- **Settings**: site settings and the homepage. A person's own table
  preferences (columns, rows per page) aren't recorded.
- **Resources**: created, updated, deleted, and their
  [actions](resources.md#actions) ("Mark as paid").
- **Reordering** a collection's entries, a taxonomy's terms, a menu or the
  collections list: one line each time.

Each line keeps the user's name as it was, so it still reads well after the
user is deleted. **Details** lists what changed: field names, with the
language for translated fields (`title (en)`), and `draft` for changes
saved as a draft. Values aren't stored, only which fields changed.

- Several changes to one thing in one save become one line: saving an entry
  and its translation is one "updated", and creating an entry with its
  first translation is one "created".
- **Source** says where a change came from:
  - **Admin**: someone working in the admin.
  - **AI agent**: an [AI agent](ai-agents.md), with the name of the access
    token it used (`AI agent · Claude Desktop`). The user is the token's
    owner. A local agent started with `php artisan mcp:start` shows as
    `AI agent · local (mcp:start)`.
  - **System**: the console or the queue (`sunrice:translate`, an import
    command).
  - **Security**: a [security event](#security-events).
- Visitors aren't recorded: a form submission isn't admin activity.

## Security events

Lines with the source **Security** record what matters for spotting a
break-in, including attempts by people who aren't signed in yet:

| Action | When |
| --- | --- |
| `logged in`, `logged out` | An admin login (with `with a login code` when two-factor is on) and logout. |
| `login failed` | A wrong password. The user is the account of the email typed, or the email itself when no account has it. |
| `login blocked` | Too many attempts (one line a minute per email and IP), or too many wrong login codes. |
| `account locked` | An account reached the limit of wrong passwords from any IP (`auth.throttle.per_account`). |
| `login code failed` | A wrong two-factor login code. |
| `password reset requested`, `password reset` | The forgot-password form (also for emails without an account), and a completed reset. |
| `token used from new IP` | An AI access token used from a different IP than the last time. |
| `upload blocked` | A script or executable (`.php`, `.exe`…) or an SVG with scripts uploaded to the media library. |
| `exported` | A CSV export of a table or of a form's submissions (personal data). |
| `two-factor turned on`, `two-factor turned off` | In Settings → Security or with `sunrice:two-factor`. |
| `code snippets changed` | Settings → Code snippets, which are printed on every page. |
| `roles changed`, `permissions changed` | A user's roles or a role's permissions changed (with what was added and removed). |
| `token created` | A new AI access token. |
| `many pages refused` | One person was refused many admin pages in a short time. |
| `alert sent` | A [security alert](security.md) was emailed. |
| `signed out everywhere`, `tokens revoked` | An administrator ended an account's sessions or deleted its AI tokens (Users → a user → Security). |
| `account locked by admin`, `account unlocked` | An administrator locked or unlocked an account (or `sunrice:unlock`). |

**Details** shows the reason and the IP; the browser's user agent is kept
in the line's properties. They also drive the email alerts: see
[Security monitoring](security.md). New users are ordinary lines (source Admin).

- **To a log file too:** set `SUNRICE_SECURITY_LOG_CHANNEL` (config
  `sunrice.security.log_channel`) to a log channel, e.g. `daily`, to also
  write each event there, for tools such as fail2ban or a log service.
- **In code:** every event fires `Sunrice\Events\SecurityEventRecorded`
  (`action`, `user`, `label`, `properties`, `ip`, and the activity log
  `line`, null when the log is off). Record your own with
  `app(\Sunrice\Security\SecurityLog::class)->record('vpn login', $user, null, ['note' => '…'])`.
- Security events are kept and pruned like other lines. With the activity
  log turned off they still go to the log channel and fire the event.

## Filtering

Filter by **period** (last 24 hours, 7, 30 or 90 days), **source** (Admin,
AI agent, System, Security), **action**, **type** (entry, term, setting…) and **user**
(or System), and search by the name of what changed, the user's name or the
AI access token's name.

## Permissions

| Permission | |
| --- | --- |
| `sunrice.activity.view` | See the activity log. |
| `sunrice.activity.prune` | Delete old entries with the Prune button. |

Super admins and the Administrator role have both. Give them to other roles
in **Users → Roles**.

## Keeping it small

The log grows with every save. Delete old entries:

- In the admin: **Prune** at the top of the log, with the age in days
  (180 by default).
- From the command line:

  ```bash
  php artisan sunrice:prune-activity            # older than 180 days
  php artisan sunrice:prune-activity --days=30  # older than 30 days
  ```

- Every day, by scheduling the command in `routes/console.php`:

  ```php
  Schedule::command('sunrice:prune-activity')->daily();
  ```

The default age is `sunrice.activity.prune_days` (180). Each prune adds a
line of its own: "Pruned activity log", with how many entries were deleted.

## Turning it off, and imports

Set `SUNRICE_ACTIVITY_LOG=false` in `.env` to stop recording. To leave a
bulk import out of the log, wrap it:

```php
app(\Sunrice\Activity\ActivityLogger::class)->withoutLogging(function () {
    // create thousands of entries…
});
```

`sunrice:demo-content` does this already.

## Recording your own activity

A package or app can add lines, e.g. for its own models:

```php
app(\Sunrice\Activity\ActivityLogger::class)->record('refunded', $order, ['changes' => ['status']], 'order');
```

The arguments are the action, the model (or a text for things without
one), extra details (`changes`: a list of what changed; `note`: a text) and
the type shown in the log.

To mark changes with a source, e.g. an AI feature of your own:

```php
app(\Sunrice\Activity\ActivityLogger::class)->withSource('ai', 'Dashboard chat', function () {
    // tool calls made for the chat…
});
```

