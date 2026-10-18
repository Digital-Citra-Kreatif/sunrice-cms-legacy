# Security monitoring

Sunrice watches the admin for signs of a break-in: it records security
events, and emails an alert when something looks wrong. It only sees what
happens through Sunrice: keep server-level protection (a firewall or
Cloudflare, fail2ban, backups off the server) as well.

## How it works

Everything happens **in real time, as part of the request** that causes it.
There is no scheduled job, daily check or command to run:

1. Something happens in the admin: a login, a wrong password, a role
   change, an upload, an export.
2. Sunrice records it as a [security event](activity-log.md#security-events)
   (an activity log line with the source **Security**) and fires
   `Sunrice\Events\SecurityEventRecorded`.
3. The alert rules (`Sunrice\Security\SecurityAlerts`) listen to that event,
   and to every activity log line, and decide on the spot whether it's worth
   an alert.
4. An alert is an email, queued like other Sunrice emails. It is recorded as
   an `alert sent` security event.

So alerts arrive within moments, as soon as the queue worker sends them.
Without a queue worker (`QUEUE_CONNECTION=sync`) they are sent during the
request itself. See [Mail](mail.md#queue-worker).

The rules that count things ("many deletes in 10 minutes") keep their
counts in the cache, in a window that starts with the first event. They
need a cache that is shared between requests: `database`, `redis` or
`file`, not `array`.

## The rules

| Alert | Fires when | Also tells the person |
| --- | --- | --- |
| Account locked after wrong passwords | An account reaches `auth.throttle.per_account` wrong passwords from any IP. | Yes |
| One address is trying many accounts | One IP reaches `auth.throttle.per_ip` failed logins across accounts (password spraying). | |
| An administrator logged in from a new place | A login from an IP this account hasn't logged in from before, for an account that can manage users, roles, settings, AI access or prune the log. | Yes ("New login to your account"), for every account |
| An account that wasn't used for a long time logged in | A login more than `dormant_days` (90) after the account's previous login. | |
| Someone was given admin powers | A user gets a role with any of the powerful permissions below, or the super admin role. | |
| A role was given admin powers | A role gains one of the powerful permissions below. | |
| Two-factor login was turned off | In Settings → Security or with `sunrice:two-factor off`. | |
| Code snippets were changed | Settings → Code snippets (printed on every page). | |
| A new AI access token was created | Under AI access or with `sunrice:mcp-token`. | |
| An AI token was used from a new place | A token used from a different IP than last time. | Yes |
| A dangerous file upload was blocked | A script or program (`.php`, `.exe`…) or an SVG with scripts. | |
| Many exports in a short time | One person makes `exports` (5) CSV exports within an hour. | |
| Many things removed in a short time | One person or AI agent deletes, trashes or unpublishes `mass_actions` (20) things within 10 minutes. | |
| Someone keeps opening pages they may not see | One person is refused `forbidden` (15) admin pages within 10 minutes. | |
| Old activity log entries were deleted | The activity log is pruned (it could hide what someone did). | |

Powerful permissions: managing users and roles (create, edit, delete),
`sunrice.settings.edit`, `sunrice.ai-access` and `sunrice.activity.prune`
(`SecurityAlerts::PRIVILEGED_PERMISSIONS`).

"New place" means a new IP address, compared with this account's earlier
logins in the activity log. A first login, or the first since this feature
was installed, never alerts. Pruning the log makes older addresses count as
new again.

## Not flooding your inbox

- The same alert (rule and account, or rule and IP) is sent at most once per
  `cooldown_minutes` (60), however often it fires.
- "Was this you?" emails are sent at most once per cooldown for the same
  account and IP.
- Blocked login attempts are recorded at most once a minute per email and IP.

## Who gets the alerts

Set in **Settings → Security → Email security alerts**: the users with the
ticked roles plus any extra addresses. With no role ticked: super admins and
everyone who can edit settings. The person whose account it is also gets a
"Was this you?" email for the rules marked above, with a link to reset their
password.

## Configuration

`config/sunrice.php`, under `security.alerts` (enabled, roles and emails are
also in Settings → Security):

| Key | Default | Meaning |
| --- | --- | --- |
| `enabled` | `env('SUNRICE_SECURITY_ALERTS', true)` | Send alerts at all. Security events are recorded either way. |
| `roles`, `emails` | `[]` | Who gets the alerts (see above). |
| `cooldown_minutes` | `60` | The same alert at most this often. |
| `dormant_days` | `90` | A login after this many days without one. `0` turns the rule off. |
| `mass_actions` | `20` | Removals by one person or AI agent in 10 minutes. `0` turns it off. |
| `exports` | `5` | CSV exports by one person in an hour. `0` turns it off. |
| `forbidden` | `15` | Refused admin pages for one person in 10 minutes. `0` turns it off. |

`security.log_channel` (`SUNRICE_SECURITY_LOG_CHANNEL`) also writes every
security event to a log channel, for tools like fail2ban or a log service.

## Responding

When an alert looks real, open **Users**, click the account and use its
**Security** card (needs the right to edit that user):

| Button | What it does |
| --- | --- |
| **Sign out everywhere** | Ends the account's sessions on every device: they are signed out on their next admin page, and "remember me" stops working. With the database session driver the sessions are also deleted right away. On your own account it's **Sign out other devices** and keeps this one. |
| **Revoke AI tokens** | Deletes the account's AI access tokens; agents using them stop working. |
| **Lock account** | Signs the account out everywhere, and until it's unlocked it can't log in (even with the right password), open the admin or use its AI tokens. Nothing is deleted. You can add a reason. You can't lock yourself, and only super admins can lock super admins. |
| **Unlock** | Lifts a lock, also one after too many wrong passwords. |

The card also shows the last login with its IP, the number of AI tokens and
the account's latest security events, with a link to all of them in the
activity log. Locked accounts have a **Locked** badge in the Users list.
Each action is recorded as a security event.

If every administrator is locked, unlock one from the server:

```bash
php artisan sunrice:unlock admin@example.com
```

AI agents with the "View the activity log" permission can read the security
events with the `get_activity` tool (`source: "security"`), for example to
answer "any suspicious logins this week?".

A good order when an account may be in the wrong hands: lock it, reset its
password (Users → the user → New password), check its latest events and the
activity log for what it changed, then unlock it and tell the owner.

## Your own rules

Listen to `SecurityEventRecorded` in your app to add rules or send alerts
elsewhere (Slack, SMS):

```php
use Illuminate\Support\Facades\Event;
use Sunrice\Events\SecurityEventRecorded;

Event::listen(function (SecurityEventRecorded $event) {
    if ($event->action === 'account locked') {
        // $event->user, $event->label, $event->ip, $event->properties, $event->line
    }
});
```

Record your own events with
`app(\Sunrice\Security\SecurityLog::class)->record('vpn login', $user, null, ['note' => '…'])`.
