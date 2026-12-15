# Automatic deployment

A push to `main` tests (API) or builds (dashboard) the project and uploads it over SSH.
Do these steps once, in **both** repositories (`pocket_v2-backend`, `pocket_v2-dashboard`).

## 1. Hosting

Add the **public** key of `pocket_hosting_actions` under *SSH Keys* in the hosting panel and authorize it.

## 2. GitHub → Settings → Secrets and variables → Actions

**Secrets**

| Name | Value |
|---|---|
| `SSH_HOST` | `pocket.sd` |
| `SSH_USER` | the hosting account name |
| `SSH_PORT` | only if it is not 22 |
| `SSH_PRIVATE_KEY` | the whole `pocket_hosting_actions` private key file |
| `SSH_KNOWN_HOSTS` | output of `ssh-keyscan pocket.sd` |

**Variables**

| Name | API repository | Dashboard repository |
|---|---|---|
| `DEPLOY_PATH` | the folder that contains `artisan` | the `public_html` folder |
| `DEPLOY_ENABLED` | `true` when ready | `true` when ready |
| `PHP_VERSION` | PHP version of the server, default `8.3`, what the server runs | – |
| `SERVER_PHP_BIN` | full path if `php` on the server is another version | – |
| `RUN_MIGRATIONS` | `true` to migrate on every deploy | – |

## 3. First run

Actions → *Deploy* → *Run workflow* with **dry run** ticked lists the changes without making them.
When the list looks right, set `DEPLOY_ENABLED` to `true`.

## What a deploy leaves alone

`.env`, `storage/` (uploads, logs), `.htaccess` files and anything on the server that is not in the repository.
Each API deploy first saves the old code to `~/deploy-backups` (last five). Database migrations only run
when `RUN_MIGRATIONS` is `true`; back up the database before turning it on.

## Server settings that must exist

- Cron, every minute: `cd <DEPLOY_PATH> && php artisan schedule:run >> /dev/null 2>&1` (ends doctor suspensions).
- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `LOG_STACK=daily`.
