# Upgrading

```bash
composer update sunrice/cms
php artisan sunrice:publish-assets
php artisan migrate
php artisan sunrice:sync-permissions
```

- `sunrice:publish-assets` republishes the compiled admin bundle to
  `public/vendor/sunrice` — no npm required in the host app.
- `sunrice:sync-permissions` adds permissions for new collections,
  taxonomies, forms and resources, and removes stale ones.

## Breaking changes

See `CHANGELOG.md`.

- **Managing users and roles needs more access than the target.** People
  with `sunrice.users.*` or `sunrice.roles.*` can now only manage users and
  roles with strictly fewer permissions than their own, and can't change
  their own roles ([Permissions](permissions.md#who-can-manage-whom)). An
  Administrator can no longer edit another Administrator or the
  Administrator role: a super admin does that. Check that the people who
  manage users hold every permission of the roles they hand out.
- **AI template writing is off by default** (`SUNRICE_MCP_TEMPLATES=true`
  turns it on). A published `config/sunrice.php` keeps its own value. The package follows semver; the 1.x public API is
the `Sunrice` facade/manager, the `sunrice_*` helpers, the Blade
components and the field-type/Resource extension points.
