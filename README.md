# TBDev Yuna Scatari Edition

Run this version on PHP 8.5 with UTF-8 web output and a MySQL-compatible database using `utf8mb4`. Enable `mysqli`, `mbstring`, `iconv`, and `openssl`. Enable `gd` with PNG support for CAPTCHA output and JPEG support for the bundled CAPTCHA backgrounds. If no background can be loaded, the challenge is drawn on a plain background.

## Local setup

1. For a fresh installation, create an empty database with `CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`, then import `install/database.sql`. The file contains `DROP TABLE` statements and is for empty databases only.
2. Set `$mysql_host`, `$mysql_user`, `$mysql_pass` and `$mysql_db` in `include/secrets.local.php`. For a Unix socket use `localhost:/path/to/mysql.sock`. The connection uses `utf8mb4`. Remove any old `$mysql_charset` override from the local configuration.
3. Set a random `$_COOKIE_SALT` and `$site_url = 'http://127.0.0.1:8585';` in `include/config.local.php`. Give the PHP process write access to `torrents/`.
4. Start the local server from the checkout with `php -S 127.0.0.1:8585 -t . dev/router.php`.

## Upgrade an existing CP1251 tracker

1. Rehearse on a restored database backup and a copy of `torrents/`. Stage the new checkout separately and point its `include/secrets.local.php` at that copy. Keep the existing site's `$_COOKIE_SALT` when upgrading.
2. Run the CLI migration from the new checkout. The default invocation prints the migration plan and makes no changes. Supply `--apply` to execute the plan.

   ```sh
   php migrations/2026-utf8mb4.php
   php migrations/2026-utf8mb4.php --apply
   php migrations/2026-utf8mb4.php
   ```

3. The final preview should report `No changes required.` Check representative Cyrillic titles and file paths, login with a legacy password, download an existing torrent and compare its info hash. Verify peer IDs and traffic totals. Legacy uploads copied metainfo names directly into `files.filename` and `torrents.save_as`. For these two CP1251 columns the migration keeps valid UTF-8 byte sequences and converts the remaining names from CP1251. Other text columns follow their declared encoding. Inspect any other mislabelled data separately on the copy before cutover.
4. For cutover, pause writes from the web application, tracker endpoints and scheduled jobs. Back up the database (including MyISAM tables), local configuration and `torrents/`. Run the same migration against the live database, deploy the matching UTF-8 code, verify it, then resume writes. DDL commits per statement. If interrupted, inspect the error and rerun the preview. To roll back, restore the matching pre-upgrade backup and code before reopening the site.

The script first preserves `peers.peer_id` and the two user secret fields as raw bytes. It converts the text columns of installed TBDev tables, sets their default collation and updates the database default. Custom tables are outside the installer table list. The migration leaves stored torrent files and binary info hashes intact.

## Compatibility check

Use a dedicated MariaDB instance and an empty CP1251 database named `tbdev_legacy` loaded from the upstream schema at `46c3c6c`. When loading that schema, use client charset `cp1251` and session SQL mode `NO_ENGINE_SUBSTITUTION`. Point the local PHP server at that database. The MariaDB client in the test connects as the current local user through its Unix socket.

```sh
python3 tests/legacy_tracker.py prepare --socket /path/to/mysql.sock
php migrations/2026-utf8mb4.php --apply
python3 tests/legacy_tracker.py verify --socket /path/to/mysql.sock
```

The test writes fixture data. It checks login, exact info bytes on legacy downloads (including 30,000 files with unsorted info keys), peer updates, traffic accounting in three download modes, legacy torrent names and a four-byte Unicode title through upload and RSS, the RSS link form, site log, uploader list, smiley picker and CAPTCHA images. Use a PHP memory limit of 64 MiB to exercise the large download under a bounded heap. To exercise concurrent passkey initialization, serve the same checkout and database with at least two PHP-FPM workers. The test signs in twice to obtain independent sessions.
