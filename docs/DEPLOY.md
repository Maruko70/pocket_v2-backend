# Automatic deployment

1. A push to `main` tests (API) or builds (dashboard) the project on GitHub.
2. If that passes, GitHub publishes the finished build to the repository's `production` branch.
   Never edit that branch by hand; every build replaces it.
3. The server checks both `production` branches by cron and installs what is new, API first.

The server fetches because the hosting firewall blocks connections from GitHub.

## On the server: `~/pocket-deploy`

| Path | Purpose |
|---|---|
| `deploy.sh` | copy of `scripts/server-deploy.sh`; copy it again after changing it |
| `enabled` | automatic installs run only while this file exists |
| `config` | optional settings, for example `RUN_MIGRATIONS=true` |
| `keys/` | one read-only GitHub deploy key per repository |
| `deploy.log` | what was installed and when |

Cron jobs in the hosting panel:

```
*/5 * * * *  /bin/bash $HOME/pocket-deploy/deploy.sh >> $HOME/pocket-deploy/deploy.log 2>&1
* * * * *    cd $HOME/domains/pocket.sd/public_html/api && /usr/local/php83/bin/php artisan schedule:run >> /dev/null 2>&1
```

The second one ends doctor suspensions.

By hand: `deploy.sh --dry-run` lists the changes, `deploy.sh --now` installs them.
To stop automatic installs: `rm ~/pocket-deploy/enabled`.

## What a deploy does

- Leaves `.env`, `storage/`, uploads and `.htaccess` files alone.
- Saves the old version to `~/deploy-backups` (last five API, last three dashboard).
- Puts the previous API version back if the API answers with error 500, and does not try that build again.
- Runs database migrations only with `RUN_MIGRATIONS=true`; back up the database first.

`PHP_VERSION` is an optional repository variable for the PHP version used on GitHub (default `8.3`, like the server).
