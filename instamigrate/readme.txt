=== InstaMigrate ===
Contributors: instawp
Tags: migration, migrate, move-wordpress, transfer, clone
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 5.6
Stable tag: 1.9.9
License: MIT
License URI: https://opensource.org/licenses/MIT

Move a WordPress site to a new host without SSH. Free when you move to InstaWP, a managed WordPress hosting provider.

== Description ==

InstaMigrate moves a whole WordPress site to a new host: the database, files, themes, plugins, media library, users and settings. It is the connector for InstaWP's migration service. You start a migration at https://migrate.instawp.io/start with your email address, the site you are moving from and the site you are moving to. You do not have to install anything first. When you click Connect, WordPress asks you to approve an application password for the site, and the service installs this plugin itself. An AI agent run by InstaWP then picks the transfer method, copies the site, rewrites URLs if the domain changes, fixes common problems where it can, and checks the result before it reports the migration as done.

**What it costs.** The plugin is free. Moving a site to [InstaWP](https://instawp.com/hosting/?utm_source=wordpress-org&utm_medium=directory&utm_campaign=owned-profiles-descriptor&utm_content=instamigrate-costs), a managed WordPress hosting provider, is free, with no limit. Moving a site between any two other hosts, or away from InstaWP, costs $2 per migration. Current prices are on https://instawp.com/pricing/.

**Hosting the site on InstaWP.** InstaWP runs the server, CDN, firewall and backups for each site, with SSH and WP-CLI on every plan. Each site has its own plan, priced by the day with no annual contract. [See InstaWP managed WordPress hosting](https://instawp.com/hosting/?utm_source=wordpress-org&utm_medium=directory&utm_campaign=owned-profiles-descriptor&utm_content=instamigrate-hosting)

**How it connects.** The service reaches your sites over SSH when it is available, over a WordPress application password, or through this plugin, so you do not need shell access. Sites behind Cloudflare or a firewall can use Bridge Mode, where the plugin connects out to the service instead of waiting for requests to come in. Bridge Mode is off until an administrator allows it in Settings > InstaMigrate.

**Before you start.** The destination site is replaced with a full copy of the source. Use a new or empty WordPress install as the destination. You decide when to point your domain at the new host.

**For developers.** The plugin exposes authenticated REST endpoints (API key header or WordPress application passwords) for database export and import, file archiving and transfer, and serialization-aware search-replace.

**Features:**

* Database export with binary-safe hex encoding (preserves serialized PHP data)
* Database import with streaming line-by-line parsing (handles large dumps)
* File upload, download, archiving (tar.gz/zip), and extraction
* Serialization-aware search-replace for domain migrations
* Dual authentication: API key header or WordPress Application Passwords
* WP-CLI detection (informational, reported in status endpoint)
* Admin UI showing API key and endpoint documentation

**Important:** This plugin grants full database and filesystem access through its REST API. Deactivate and delete it as soon as your migration is complete.

== External services ==

This plugin works with InstaWP's migration service at migrate.instawp.io. The service calls the plugin's REST endpoints to copy your site. The plugin also connects to outside services itself, in these cases:

* **Checking for a pending migration (migrate.instawp.io).** Only after an administrator has allowed Bridge Mode in Settings > InstaMigrate. Bridge Mode is off by default, and while it is off the plugin does not contact the service. Once allowed, the plugin asks the service every five minutes, and when an administrator opens Settings > InstaMigrate, whether a Bridge Mode migration has been assigned to this site. It sends the site's address, the plugin version and a SHA-256 fingerprint of the plugin's API key; the key itself is not sent. Bridge Mode turns itself off when the migration ends, after 24 hours in which no migration step ran, when an administrator turns it off, or when the plugin is deactivated.
* **Bridge Mode (migrate.instawp.io).** While a Bridge Mode migration runs, the plugin asks the service for its next step and sends back the result. It sends the migration ID, the bridge secret, the migration's progress, and the result of each step, which can include your site's files and database contents as they are copied. In Bridge Mode the plugin reads, writes and deletes files only inside this WordPress site, and downloads only into its own temporary folder.
* **File transfers.** During a migration the service can tell the plugin to download a file from, or upload a file to, an address it supplies: your other site or InstaWP's migration storage.
* **Updates from wordpress.org.** When the migration service asks the plugin to update itself, the plugin runs WordPress's own plugin update check against api.wordpress.org (it sends what WordPress sends for its regular update checks, including the installed plugins and their versions) and downloads the new version from downloads.wordpress.org only. When the service asks for a specific WordPress version, the plugin reads the version information from api.wordpress.org and sends only the version number. See the [WordPress.org Privacy Policy](https://wordpress.org/about/privacy/).

InstaWP [Terms of Service](https://instawp.com/legal/terms/) and [Privacy Policy](https://instawp.com/legal/privacy-policy/).

== Installation ==

1. To move a site, start at https://migrate.instawp.io/start. The service installs this plugin for you.
2. To install it by hand, upload the `instamigrate` folder to `/wp-content/plugins/` and activate it from the Plugins menu.
3. Go to Settings > InstaMigrate to find your API key.
4. Developers: send the API key in the `X-Insta-Key` header with each REST API request.
5. **Remove the plugin after the migration is complete.**

== Frequently Asked Questions ==

= Is InstaMigrate free? =

The plugin is free. Moving a site to InstaWP hosting is free, with no limit. Moving a site between any two other hosts, or away from InstaWP, costs $2 per migration. See https://instawp.com/pricing/ for current prices.

= Is InstaWP a hosting provider? =

Yes. InstaWP is a managed WordPress hosting provider. It runs the server, CDN, firewall and backups for each site, and you keep SSH and WP-CLI on every plan. [See hosting plans](https://instawp.com/hosting/?utm_source=wordpress-org&utm_medium=directory&utm_campaign=owned-profiles-descriptor&utm_content=instamigrate-faq).

= Do I need SSH or FTP access? =

No. The migration service connects over a WordPress application password or through this plugin, and uses SSH only when a site has it. That is why it works on hosts that do not give you a shell. If your site is behind Cloudflare or a firewall that blocks incoming requests, Bridge Mode lets the plugin connect out to the service instead. You switch Bridge Mode on yourself in Settings > InstaMigrate.

= Can it move a large site? =

Yes. Files are uploaded in chunks on hosts with small upload limits, and large media libraries can go straight from the old server to the new one. Before copying files, the service checks that the destination has enough free disk space, so a migration stops early with a clear message instead of failing halfway.

= Will my domain change? =

Only if you choose a different domain. If you keep the same domain and only change hosts, no URLs need rewriting. If the new site uses a new domain, the service rewrites every URL in the database, including serialized data and page builder content. You decide when to point your domain at the new host.

= What happens to the destination site? =

It is replaced. The destination becomes a full copy of the source, and anything already on it is overwritten. This cannot be undone, so use a new or empty WordPress install as the destination.

= Should I remove the plugin after the migration? =

Yes. The plugin gives full database and filesystem access through its REST API while it is active. Deactivate and delete it from both sites once the migration has finished.

= Where do I find my API key? =

Go to Settings > InstaMigrate in your WordPress admin. The API key is displayed there and can be regenerated if needed.

= Does it handle serialized data during search-replace? =

Yes. The search-replace engine correctly unserializes PHP data, performs replacements recursively, then re-serializes with updated byte counts.

= What authentication methods are supported? =

Two methods: (1) `X-Insta-Key` header with the plugin API key, or (2) WordPress Application Passwords via HTTP Basic Auth (requires admin privileges).

== Changelog ==

= 1.9.9 =
* Improved: if the old Bridge Mode files from versions before 1.9.8 cannot be deleted from `wp-content`, they are emptied, and the deletion is tried again in the plugin's regular cleanups.

= 1.9.8 =
* Changed: `wp-config.php` is never downloaded and is left out of every archive.
* Removed: the endpoint that installed a plugin from a URL. The plugin no longer installs other plugins.
* Changed: deleting plugins is limited to installed plugins, never this plugin, and never a network-activated plugin.
* Changed: self-update uses WordPress's own plugin updater and its backup (WordPress 6.3 or newer), with packages from downloads.wordpress.org only.
* Changed: Bridge Mode keeps its settings files in the plugin's protected temporary folder.
* Improved: the temporary folder also gets an `.htaccess` rule that denies web access, and a database export stops and removes its file when a write fails.
* Fixed: stricter path checks for uploads, extraction, folders, joining file parts and file search-replace. Extraction no longer writes through symbolic links that lead outside the site, and deleting a folder no longer follows symbolic links.
* Changed: the health check after an activation uses the site's recorded address instead of the request's Host header.

= 1.9.7 =
* New: a Bridge Mode setting in Settings > InstaMigrate. Bridge Mode is used only after an administrator turns it on, and it turns itself off when the migration ends or after 24 hours without activity.
* Improved: file and temporary-file handling in Bridge Mode.
* Improved: the check for a pending migration.
* Fixed: clearing the PHP opcode cache no longer reports a failure when a reset is already pending or the cache is switched off.

= 1.9.6 =
* Tested: WordPress 7.2.
* Improved: plugin description and documentation.

= 1.9.5 =
* New: API end point to self update plugin from wordpress.org
* Fix: cache clear now reports a cache folder it refused to touch

= 1.9.4 =
* Improved: migration file management

= 1.9.3 =
* Fix: the fix-prefix endpoint now renames only the settings WordPress ties to the table prefix (the user roles list and per-user settings). Other settings whose names happen to start with the old prefix are left as they are. Running it again, or with a new prefix that starts with the old one, no longer renames anything twice, and when a key already exists under the new prefix, the source site's value is used and the existing one is kept under a backup name instead of stopping the whole run. Multisite subsites' user roles are now renamed too. A database read that fails during the rename is now reported as an error, and on multisite a new prefix that is the old prefix plus a number is refused, because subsite settings could not be told apart.
* Improvement: database export is much faster on large tables and reads every table from one consistent snapshot, so rows written while the export runs can no longer be duplicated or missed. Rows are fetched in batches sized to the table's row size, which lowers memory use. The export file format is unchanged.

= 1.9.2 =
* Improvement: responses from the plugin's endpoints, including file downloads, are now marked so that server-side page caches do not store them.
* Improvement: database search-replace no longer rebuilds objects of other classes when it reads serialized values. Their text is updated in place, with lengths recalculated. A value it cannot read is left unchanged.
* Improvement: the delete-plugin endpoint now accepts only plugins that are installed on the site, and checks the whole list before changing anything. Plugins already missing from disk are deactivated and reported back as already absent.

= 1.9.1 =
* Fix: extracting a .tar or .tar.gz no longer loses files whose path is longer than 100 characters. Archives written in the common PAX format (Python, bsdtar, macOS tar) used to drop those files silently, and a plugin missing one of its files could take the whole site down. Every tar archive is now checked before anything is written, extracted, and verified file by file.
* Fix: an extraction that leaves any file missing now fails with the list of missing files instead of reporting success. This applies to zip archives too.
* Fix: archives that contain paths outside the destination folder are refused before anything is written.
* Improvement: archives created by the plugin now keep files with very long paths (over 255 characters) instead of leaving them out.
* New: a safe-activate endpoint that switches on a plugin, theme, must-use plugin or drop-in, checks the site still loads, and switches it off again automatically if it does not.
* Improvement: the status endpoint reports which archive formats the server supports.
* Fix: on PHP 8 hosts that disable set_time_limit, ini_set or ignore_user_abort, database and file routes no longer fail with a server error.

= 1.9.0 =
* Fix: migrations now work on sites that use a plugin to restrict the REST API to logged-in users.
* Improvement: bridge mode is more reliable on those sites.
* Improvement: better handling of malformed requests.

= 1.8.9 =
* Compatibility: now runs on PHP 5.6 and newer (was 7.0). Sites still on PHP 5.6 — common on older shared hosting — could not run the plugin at all, so they could not be migrated. Newer-PHP syntax was rewritten to its PHP 5.6 equivalent with identical behaviour on every version; error handling also catches ordinary exceptions on PHP 5.6, where the newer catch-all does not exist. Tested end to end on PHP 5.6 with WordPress 6.2, on PHP 7.0 with WordPress 6.5, and through the full release checks on current PHP.

= 1.8.8 =
* Compatibility: now runs on PHP 7.0 and newer (was 7.4). The plugin used nothing that needs 7.4, so sites on PHP 7.0–7.3 could not install it for no reason; it is now tested on PHP 7.0 with WordPress 6.5.
* Fix: Search-replace no longer rewrites email addresses when it is given a bare domain to replace. Replacing `old.com` with a new host used to also change every address ending in `@old.com` — contact addresses, the admin address, notification senders, addresses stored by payment plugins — because the domain reads the same whether it sits in a web address or an email address. Those addresses are now left alone by default, while web addresses, page text and page-builder content are rewritten exactly as before. If a move genuinely should carry the mailboxes to the new domain, send `rewrite_emails: true` with the request. The response now also reports `email_guard` (whether the protection applied) and `emails_protected` (how many addresses it left alone).

= 1.8.7 =
* Fix: `/disk-usage` reported a size that did not match the site. It delegated to WordPress core's Site Health size calculation, which caches each directory's size for ten years and only clears that cache on multisite installs — so on an ordinary single-site install the figure was measured once and then never changed again, however much the site grew. One site reported a 220 MB media library against a real 1.9 GB one. Sizes are now measured directly on every call, with our own one-hour cache and a `force=1` parameter to bypass it.
* Fix: a site too large to measure inside the time limit returned no size at all. It now returns the amount measured so far, flags the answer as `partial`, and lists the directories it did not reach, so a caller gets a usable floor instead of nothing.
* New: `exclude` accepts the same paths and patterns as `/files/archive`, so a caller that is skipping part of a site gets a size with those paths taken out, reported separately under `excluded`.
* New: `budget` caps how long the measurement may run (default 20 seconds).
* Scope is unchanged and deliberate: this is the whole install, `wp-admin` and `wp-includes` included, because those occupy disk. Only the paths a caller asks to exclude are left out.
* Robustness: an unreadable directory, a broken symlink, a symlink loop, or a file deleted while the site is being measured now skips that one entry and is reported under `unmeasured`, instead of failing the request or silently lowering the total.

= 1.8.6 =
* Fix (data integrity): `/search-replace` could overwrite every row sharing a `meta_key` with a single row's value. Rows were updated using only the LAST column MySQL reports as `PRI`, which is correct for standard WordPress (`postmeta` has `PRIMARY KEY (meta_id)`) but wrong wherever the primary key spans several columns. WP Engine ships `PRIMARY KEY (post_id, meta_key, meta_id)`, so the update matched on `meta_key` alone and applied one row's rewritten value to the whole group — silently, reporting success and a plausible change count.
* Updates are now matched on the complete primary key, with each value's type taken from the column definition rather than guessed from the value, so numeric-looking text keys can no longer mismatch a row. Sites with the standard single-column key are unaffected and behave exactly as before.
* Safeguard: any single update that would affect more than one row now aborts the request with a clear error instead of proceeding, so this class of problem cannot fail quietly again.
* The response now reports the key columns used per table, and any table skipped for having no primary key, making an unusual schema visible while the migration runs.

= 1.8.5 =
* New: `/cache/clear` clears the caches that still hold the OLD site's state after a migration, in one call — the object cache, page-builder caches, rewrite rules, and optionally expired transients, the PHP opcode cache, and plugin caches that hardcode the previous server's paths. Callers pick what to clear and get a per-target result back, so "this site has no object cache" is distinguishable from "the flush failed".
* Fix: page-builder caches are now reachable at all. A builder's generated CSS has the source site's domain baked into its asset URLs, and Divi keeps its copy in `wp-content/et-cache/` — outside the uploads folder, where the existing search-replace endpoint is confined. Migrated Divi sites could therefore serve the old domain's image URLs until each page was re-saved by hand. Divi, Elementor, Beaver Builder, WPBakery, Bricks and Breakdance are covered, each skipped cleanly when not installed.
* Each builder's own documented clear function is preferred over deleting files, with the file cleanup applied only to whatever the builder left behind. Cache deletion is confined to `wp-content` and refuses to follow symlinks out of it; the object cache is flushed through WordPress's own API, never by clearing a shared cache server wholesale.

= 1.8.4 =
* New: `/migration-details` records the migration on the destination site in the same place the InstaWP Connect plugin has always written it (`instawp_last_migration_details`) — the migration's id, the engine that ran it, and its status. Tools and dashboards built against the older migration flow keep working after a migration run by the newer engine, instead of finding no record at all. Written twice during a migration (when it starts, and again with the final outcome) and merged over any existing record, so nothing already stored is lost.

= 1.8.3 =
* Feature: New `/disk-probe` endpoint so a migration can check, before it starts copying files, whether the destination actually has room for the incoming site — including on hosts where a per-account disk quota isn't visible to the normal free-space check. It briefly writes and then deletes a test file sized to the incoming data; if it doesn't fit, the migration stops early and asks you to free space or move to a larger plan, instead of failing partway through the file copy. Bounded (time-limited, capped, always cleaned up) and authenticated like every other endpoint.

= 1.8.2 =
* Fix: `/files/extract` no longer unpacks into the site root when no destination is given. It used to fall back to the WordPress root silently, so an archive of `wp-content` could be scattered across the site root — over files like `wp-config.php` and `index.php` — with nothing in the response to show it. It now falls back to your `wp-content` folder instead, which is what the archives are for, and says so in the response. Existing calls that pass a destination are unaffected.
* Fix: `/files/extract` also accepts `extract_to` as a name for the destination. Sending that name previously did nothing — the value was ignored and the archive went to the site root instead.

= 1.8.1 =
* New: `/theme/activate` switches the active theme, installing it from wordpress.org first if it isn't present. Defaults to Twenty Twenty-One, which supports WordPress 5.3 and newer — a single theme that works across the whole supported range. This matters before a core change: WordPress ships a theme matched to each release, so the active theme is often newer than the core version being moved to, and it then calls functions that don't exist there and takes the whole site down. The response returns the previous theme so the change can be reversed. A request with no body at all does the whole step — it activates Twenty Twenty-One and installs it first if the site doesn't have it. On multisite it changes only the current site unless you ask for the whole network.
* New: `/core/update` updates WordPress core to a requested version. Intended for the case where the site you're copying from runs a newer WordPress than the site you're copying to — a migration replaces plugins, themes and the database, but not WordPress itself, so without this the destination keeps its older core and a plugin that needs the newer one can fatal on load. Raise-only by design: a request at or below the current version is reported as skipped and never downgrades. Multisite is refused outright — a network shares one copy of WordPress, so a core change there can't be limited to one site or undone per site. Hosts that require FTP/SSH credentials for filesystem writes return a distinct `fs_credentials_required` error rather than a generic failure.
* New: `/plugins/deactivate-plugin` deactivates plugins without deleting them, so the change can be undone — the response returns the previous active-plugin list as a restore point. Pass `all_except_self` to deactivate everything except InstaMigrate in one call (useful before a core update). Network-activated plugins are included on multisite. InstaMigrate refuses to deactivate itself, so a site is never left without a way back in.
* Fix: `/files/search-replace` no longer crashes the site when the `extensions` value is sent as plain text (for example `txt`) rather than a list. It previously produced a "critical error" page with no usable error message; it now accepts a list, a comma-separated string, or a JSON array, and always returns a proper error if something else goes wrong.
* Fix: `/files/mkdir` now keeps new directories inside `wp-content`, matching every other file endpoint. Previously it would create a directory anywhere the site's user could write. A path given relative to `wp-content` still works exactly as before — it is simply anchored there instead of to an undefined location — so existing callers are unaffected. Only a path pointing outside `wp-content` is now refused.
* Fix: the plugin-install, plugin-delete, plugin-deactivate, theme-activate, core-update and file-search-replace endpoints now always return a structured JSON error when something unexpected goes wrong. Previously an error raised outside the guarded section — including from another plugin's own activation or deactivation code — produced a bare HTTP 500 with no response body, which is indistinguishable from the site being down.

= 1.8.0 =
* New: skip files and folders during a migration. `/files/archive` now honors an `exclude` parameter (a JSON array or CSV of wp-content-relative paths/globs) — matched files and whole directories are left out of the archive. Default (no exclude) is byte-identical to before.
* New: `/files/list` endpoint lists a wp-content directory one level at a time, with file and directory sizes, so a migration UI can show what's on the site and let you choose what to skip. Confined to wp-content (no access outside it).
* Fix: archive and database-dump temp files now use a unique name (not just a per-second timestamp), so two exports of the same directory in the same second can't collide on one filename and have a CDN serve a stale copy.

= 1.7.9 =
* New: added a disk-usage endpoint that reports how much space the site uses (files plus database).
* New: the status endpoint now also returns the site's admin email address.

= 1.7.8 =
* Fix: `/files/archive` (tar.gz) no longer 500s on large `uploads/`/`plugins/` directories. It now streams a POSIX ustar tar straight into a gzip sink one file at a time (constant memory, single pass) instead of building the whole tar in memory and re-reading it to compress (two passes that OOM'd as an uncatchable PHP fatal). Output is unchanged on the wire (still a `.tar.gz`); long paths beyond ustar's 255-char limit are reported in a new `long_paths` field instead of producing an unextractable entry.
* Fix: archiving a directory that contains the plugin's own temp dir (e.g. `uploads/`, which holds `uploads/instamigrate/`) no longer self-includes the half-written archive — the temp dir is skipped during the walk. This removes a runaway-growth timeout and the long-standing silently-ignored `exclude` behaviour for the temp dir.

= 1.7.7 =
* Security: hardened the `source_url` SSRF guard. IP validation now normalizes addresses with inet_pton and tests an explicit CIDR denylist instead of PHP's range filter flags — closing bypasses via IPv4-mapped IPv6 (e.g. `::ffff:169.254.169.254`), NAT64 (`64:ff9b::/96`) and CGNAT (`100.64/10`). The host is resolved once, every returned address is validated, and the validated IP is pinned into the request (`CURLOPT_RESOLVE`) so DNS rebinding between check and connect can't reach an internal address.
* Fix: `/db/import` now deletes a `source_url`-pulled temp dump on every exit path (no orphaned gz left in `uploads/instamigrate/`), and guards the magic-byte read against an unreadable file (clean 500 instead of a fatal).
* Fix: `/db/export` `skip_regenerable` no longer over-matches — it uses a Wordfence allowlist (never skips `wfconfig`/`wfls_*` config + 2FA secrets) and skips only Elementor telemetry (`e_events`), never form submissions. `ignore_tables` now also accepts suffix-only table names.
* Improvement: `/files/fetch-probe` caps the body it buffers (origins that ignore Range can return a full body), avoiding a memory spike on large artifacts.

= 1.7.6 =
* New: Server-to-server pull. `/db/import` and `/files/extract` accept a `source_url` param and fetch the artifact directly from the source site (SSRF-guarded: http/https only, blocks loopback/private/reserved/link-local targets), so a destination can pull large archives straight from the source instead of routing every byte through a migration client. New `/files/fetch-probe` endpoint reports whether the destination can reach a given source URL, so callers can fall back to chunked upload when it can't.
* New: `/db/export` can skip the data of regenerable/log tables (opt-in via `skip_regenerable=1` and/or an explicit `ignore_tables` CSV) to shrink huge dumps — the DROP+CREATE schema is still emitted so dependent plugins don't fatal, only the rows are skipped. Default behavior is unchanged.
* New: `/files/extract` accepts `verify=1` to count any archive entries missing after extraction and report `complete:false` + `missing` — surfacing silent ZipArchive/Phar truncation on very large file trees instead of a false success.

= 1.7.5 =
* Performance: `/db/export` now compresses the SQL dump inline in a single pass at gzip level 1, instead of writing the full uncompressed dump to disk and then re-reading and re-compressing it at level 9. This removes a second full pass over the dump and the most CPU-intensive step of the export — on large databases the level-9 re-compression was the main cause of edge-timeout (HTTP 524) failures. The emitted SQL is byte-for-byte unchanged and the import side auto-detects gzip by magic bytes, so the compression level is fully transparent.

= 1.7.4 =
* New: `/insta-migrate/v1/plugins/install-activate-plugin` endpoint. Installs a plugin from a URL (or `.zip`) via WordPress's `Plugin_Upgrader` and activates it. Powers App-driven post-migration plugin actions, so an integrating App can request specific plugins be installed on the destination as part of the migration. Authenticated via `X-Insta-Key`.
* New: `/insta-migrate/v1/plugins/delete-plugin` endpoint. Accepts a `plugin_files` array, deactivates each plugin and removes it via `delete_plugins()`. InstaMigrate is filtered out of the request (both `instamigrate/insta-migrate.php` and `insta-migrate/insta-migrate.php` directory variants) so the endpoint cannot disable its own access. Authenticated via `X-Insta-Key`.

= 1.7.3 =
* New: Bridge auto-discover. Plugin polls the tracker every 5 minutes (and on every visit to the InstaMigrate admin page) to see if a bridge migration has been assigned to this site, and starts itself automatically. Removes the need for site owners to copy/paste tracker URL, migration ID, and shared secret. Discover URL is pinned (HTTPS, cert verification on); 60-second outbound rate limit with a manual "Check now" button to bypass.

= 1.7.2 =
* New: `push_file` bridge action. Source plugin can now multipart-POST a local file directly to a remote URL — typically the destination plugin's `/files/upload` or `/db/import` endpoint. Enables source-bridge inversion for sites where the source is firewalled (Imunify360 IP bans, custom WAFs) but the destination is reachable normally. The source plugin polls outbound, dest receives via its existing endpoints, no tracker upload sink required.

= 1.7.1 =
* Fix: Bridge self-trigger curl timeout raised from 500ms to 5s. On slow PHP-FPM hosts the original 500ms budget could abort before TCP connect + TLS handshake completed, breaking the bridge tick chain. WP-Cron is the safety net but can't fire on dead/CF-blocked sites.

= 1.7.0 =
* New: Bridge Mode. Plugin can run as an outbound-polling agent for sites where inbound REST is filtered (Cloudflare JS challenge, WAF blocking `/wp-json/`). The plugin POSTs to the tracker for the next command, dispatches it via the existing internal handlers, posts the result back, and self-triggers the next tick using `CURLOPT_RESOLVE` to the origin IP for CF bypass. WP-Cron `bridge_safety_tick` resumes the chain on the next admin pageview if a tick dies mid-flight.
* Admin UI: "Bridge Mode" card in Settings → InstaMigrate with Start / Stop / status fields.

= 1.6.0 =
* Performance: DB export now uses multi-row INSERT statements (10-50x faster imports)
* Performance: DB import streams gzip directly (no decompress-to-disk step)
* Performance: DB import uses transaction batching for legacy single-row dumps
* Performance: Added MySQL tuning flags (autocommit=0, unique_checks=0) during import/export
* Backward compatible: v1 single-row dumps still import correctly with auto-batched transactions

= 1.5.0 =
* Internal version alignment (header and constant now both report 1.5.0)
* No functional changes from 1.4.0

= 1.4.0 =
* Security: Permission callbacks now require `manage_network` (super admin) on multisite, instead of `manage_options` which subsite admins may have
* Security: File concat (`/files/concat`) output restricted to plugin temp directory only
* Security: File search-replace (`/files/search-replace`) restricted to uploads directory only
* Security: File upload (`/files/upload`) destination restricted to uploads directory only
* Security: File search-replace now uses WP_Filesystem for reads and writes instead of direct PHP file functions
* Change: Temp directory moved from `wp-content/insta-migrate-tmp/` to `wp-content/uploads/insta-migrate-tmp/` per wp.org guidelines

= 1.3.0 =
* Removed all exec()/shell_exec() calls per wp.org plugin guidelines
* Removed `/wp-cli` REST endpoint (required exec)
* Archive creation and extraction now use PharData/ZipArchive exclusively
* Binary detection (has_wp_cli) now uses hardcoded path checks only

= 1.2.0 =
* New: `/db/fix-prefix` endpoint — fixes usermeta meta_key and options option_name values after a migration where the table prefix changed. Prevents users losing roles/capabilities when the sed prefix-rewrite missed single-quoted values.

= 1.1.0 =
* New: `/files/concat` endpoint — concatenate chunked file uploads on the server (for large archives exceeding PHP upload limit)
* New: `/files/search-replace` endpoint — search-replace strings within static files on disk (CSS/JS/JSON), used for Elementor CSS domain replacement after DB search-replace
* Fix: Numeric columns (INT, BIGINT, DECIMAL, etc.) now exported as plain numbers, not hex-encoded. Prevents MySQL from misinterpreting hex literals as integers.

= 1.0.0 =
* Initial release
* Database export/import with hex encoding
* File upload, download, archive, extract
* Serialization-aware search-replace
* Dual authentication (API key + Application Passwords)
* WP-CLI detection in status endpoint
* Admin UI with API key management
