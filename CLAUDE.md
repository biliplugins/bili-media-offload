# Bili Plugins Media Offload

Free WordPress plugin for wordpress.org. Requires WordPress 6.6 and PHP 7.4. Text domain and slug: `bili-media-offload`.

## Commands

```bash
pnpm install && composer install --no-dev
pnpm run start        # watch, and sync build/ to assets/
pnpm run build        # build, then copy to assets/ and minify the CSS
pnpm run lint:js
pnpm run lint:css
phpcs                 # needs WPCS 3 and PHPCompatibilityWP installed globally
pnpm run plugin-zip   # ../bili-media-offload.zip, without the paths in .zipignore
```

There are no automated tests. PHP loads `assets/`, not `build/`: run `pnpm run build` before committing JS or CSS changes. `assets/admin.js` is written by hand.

## Structure

One flat file per feature, no subfolders. Classes load through a Composer classmap, so run `composer dump-autoload` after adding or renaming one.

| File | Contents |
|---|---|
| `src/class-offload.php` | Offload state, uploads, bulk tools, serving, URL replacement, jobs, REST, CLI |
| `src/class-amazon-s3.php`, `src/class-cloudflare-r2.php` | Providers; they never call each other |
| `src/class-admin.php` | Admin page, scripts, media library button |
| `src/class-utils.php` | Settings, permissions, queue, signed storage requests |
| `admin-ui/` | React source |


## Conventions

- Prefixes: `bilimo_` (options, meta, hooks, queue groups), `BILIMO_` (constants), `bilimo-` (handles, DOM IDs, CSS).
- Read and write settings only through `Utils`. The form in `admin-ui/index.js` auto-saves changed fields.
- Every REST route is POST, has a capability check and validated arguments. Library-wide actions need `manage_options`.
- Queue workers throw `\Exception` on failure, so Action Scheduler marks the task as failed.
- Full `WordPress` PHPCS ruleset. Use `phpcs:ignore` only for one sniff, with a reason.
- Keep comments to one short sentence.
- The version is in the plugin header, `BILIMO_VERSION`, `package.json` and the readme's stable tag.

## Rules to keep

- Never send credentials to the browser: list them in the provider's `SERVER_FIELDS`.
- Operations on an offloaded item use its stored record (`bilimo_offload_data`), never the current settings.
- URL replacement never changes attachment IDs.
- Storage requests are billed, so the UI never polls or refetches them.
- Provider methods return `WP_Error`; only queue workers throw.
- A new provider is a class with an `ID` and `Offload::PROVIDER_METHODS`, added with `bilimo_offload_providers` and the JS filter `bilimo_offload_provider_panels`.
- Bili Plugins Media Dedupler connects only through hooks: `bilimd_attachment_variant_url_sets`, `bilimd_attachment_stored_variant_urls`, `bilimd_protected_meta_keys`, `bilimo_protected_meta_keys`, `bilimo_local_files_restored`.
