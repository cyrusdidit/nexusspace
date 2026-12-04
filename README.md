# NexusSpace

NexusSpace is a PHP and MySQL social website for profiles, posts, comments, friends, and direct messages. Spotify and Steam connections are optional.

## Run locally with Laragon

1. Place the project in Laragon's `www` directory (for example, `C:\laragon\www\nexusspace`). Start Apache and MySQL from Laragon.
2. For a new installation only, import [`database/fresh-install.sql`](database/fresh-install.sql) into MySQL. It creates the `nexusspace` database and its tables. Do not import it over an existing database.
3. Copy `.env.example` to `.env` and set the database host, port, database name, username, and password for your local MySQL setup. Keep `.env` private; it is excluded from Git. A dedicated MySQL account limited to this database is recommended. Use an administrator account when applying SQL migrations.
4. Set `NEXUSSPACE_URL` to the URL you use to open the site, such as `http://localhost/nexusspace`. Configure `SPOTIFY_CLIENT_ID`, `SPOTIFY_REDIRECT_URI`, and `STEAM_WEB_API_KEY` only if you want to use those integrations. Provider callback URLs must match the URLs registered with Spotify and Steam.
5. Open `http://localhost/nexusspace` in a browser. Register an account through the site.

To enable post moderation, set `NEXUSSPACE_ADMIN_USER_IDS` in `.env` to a comma-separated list of trusted account IDs (find IDs in the `users` table), for example `1,4`. Apply [`database/20261127_soft_delete_admin_posts.sql`](database/20261127_soft_delete_admin_posts.sql) to an existing database; new installs already include the moderation tables. Admins can remove posts, review appeals, and restore removed posts at `pages/post-moderation.php`. The appeal review target is seven days. Posts are purged after 30 days unless an appeal is pending.

## Existing database upgrades

Do not run `fresh-install.sql` on a database that already contains data. Instead, review the unapplied dated SQL files in [`database/`](database/) and apply each required migration once, in chronological order, using a MySQL administrator account. Back up the database first. The fresh-install schema already contains many changes represented by historical migrations, so do not replay those migrations on a fresh installation.

The local development database may have migrations applied that are not yet applied to another copy. Check the migration files and the project's upgrade notes before deploying changes to another environment.

For databases upgraded with message editing, apply [`database/20261204_add_messages_changes_index.sql`](database/20261204_add_messages_changes_index.sql) once. Fresh installations already include this index.

Schedule `php scripts/purge-admin-removed-posts.php` to run daily from the project root (for Laragon on Windows, use Task Scheduler with the selected Laragon `php.exe`). It permanently deletes admin-removed posts older than 30 days, including their comments, appeal records, and uploaded media. Pending appeals are excluded until reviewed.

## Configuration and troubleshooting

- Database credentials and integration secrets belong in `.env`, never in committed source files. `.env.example` is a template, not a working secrets file.
- If the site displays “The application is temporarily unavailable,” confirm that MySQL is running, the database exists, and the values in `.env` let PHP connect to it. Check the PHP and Apache error logs for the server-side detail.
- If Spotify or Steam linking fails, verify the API credentials, public callback URL, and provider-side callback registration.
- Upload size limits are configured in `.user.ini`; PHP or Apache may need to be restarted after changing PHP settings.
- The app uses the `mysqli` PHP extension. Ensure it is enabled in the PHP version selected by Laragon.

## Development data

The SQL files named `dev_seed_*` and `dev_remove_*` create and remove temporary dashboard-pin test friends. Use them only against a local development database, and run the matching removal script when finished.
