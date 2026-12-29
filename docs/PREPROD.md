# Preprod and production

| | Preprod | Production |
| --- | --- | --- |
| Branch | `develop` | `main` |
| Site | https://preprod.chessopening.starbugstone.com | https://chessopening.starbugstone.com |
| Deployment root | `/home/ACCOUNT/apps/chess-openings-preprod` | `/home/ACCOUNT/apps/chess-openings` |
| Checkout | `/home/ACCOUNT/repositories/chess-openings-preprod` | the operator's existing checkout, `/home/ACCOUNT/repositories/chess-openings` by default |
| Document root | `<deployment root>/current/public` | `<deployment root>/current/public` |
| Database and user | their own, both with `preprod` in the name | unchanged |
| Email | none, or one test mailbox | real |
| Cron | deployment polling only | deployment polling, plus the weekly catalogue and daily privacy jobs |

## Current state

Checked on 29 December 2026:

- **Preprod is live** and follows `develop`. Its first deployment was `940737a`. `/api/health` returns 200 with the deployed commit in `X-Release-Id`, pages send `X-Robots-Tag: noindex, nofollow`, and the opening catalogue loads from preprod's own database. The every-minute cron job is fetching.
- **Email is off**, so nobody can register on preprod. Registration, account emails, sign-in and rollback have not been tested there.
- **Production is unchanged.** It still runs `main` at `5f3c9d0`. Promoting `develop` needs the owner's explicit approval.

## How changes move

Work goes into `develop` through a pull request. Promoting to production is a pull request from `develop` to `main`, merged with a merge commit. Nothing else goes to `main`.

Both targets use the same controller. Every minute it fetches its own branch and deploys the newest commit once the `ci.yml` **push** run for that exact commit **on that branch** has succeeded. `develop` and `main` can point at the same commit: each still needs its own run.

## What keeps them apart

- `scripts/o2switch/target.php` defines both targets. The root, checkout, token file, hooks, state, logs, sessions, backups and both locks (`poll.lock`, `deploy.lock`) all live in separate directories. The checkouts differ because each fetch overwrites `FETCH_HEAD`.
- `install-target.sh` stops before changing any file when a root belongs to the other target.
- Before the backup and migrations, `production.php` compares `shared/.env.local` with the target's branch. `develop` needs `SITE_STAGE=preprod`, the preprod URL, and a database and user with `preprod` in their names. `main` refuses `SITE_STAGE=preprod`.
- With `SITE_STAGE=preprod`, `PreprodMailSubscriber` sends every message to `PREPROD_MAIL_RECIPIENT` and adds `[preprod]` to the subject. With no recipient, it sends nothing.
- `backend/public/.htaccess` adds `X-Robots-Tag: noindex, nofollow` for host names starting with `preprod.`. Do not add a `robots.txt` block: crawlers would never see the header.
- Session and remember-me cookies have no `Domain` attribute, so each host only gets its own. Each target also has its own `APP_SECRET` and session directory.
- The catalogue lock name contains the database name, so the targets can share a MariaDB server.

There is no OAuth sign-in, analytics or advertising in this application.

## Install preprod

You need the subdomain with HTTPS, an empty MariaDB database with its own user, and a GitHub token that can read Actions for this repository. Use a separate token from production's, so either can be revoked alone.

```bash
PHP=/opt/alt/php83/usr/bin/php   # the CLI binary matching the site's PHP version
ROOT="$HOME/apps/chess-openings-preprod"
REPO="$HOME/repositories/chess-openings-preprod"

git clone --branch develop https://github.com/Starbugstone/chess-openings.git "$REPO"
bash "$REPO/scripts/deploy/install-target.sh" preprod "$ROOT" "$PHP"
```

Then complete these files, both with mode 600:

1. `$ROOT/shared/.env.local`: set `DATABASE_URL`. The installer has already generated `APP_SECRET`. Leave `MAILER_DSN="null://null"` unless you want to test account emails.
2. `$ROOT/shared/github-token`: the token alone on one line.

Check `composer_bin` and `node_bin_dir` in `$ROOT/control/config.json`. Point the subdomain's document root at `$ROOT/current/public`. Then:

```bash
"$PHP" "$ROOT/control/deploy.php" "$ROOT/control/config.json" check
bash "$ROOT/control/run.sh" "$PHP" deploy; tail -n 20 "$ROOT/logs/cron.log"
curl -sI https://preprod.chessopening.starbugstone.com/api/health   # X-Release-Id and X-Robots-Tag
bash "$ROOT/control/run.sh" "$PHP" enable
```

If `check` reports `Cannot start build command`, this PHP build looks for `node` in the caller's `PATH`. Run `export PATH=NODE_BIN_DIR:$PATH` first, and put `PATH=NODE_BIN_DIR:/usr/local/bin:/usr/bin:/bin` in front of `/bin/bash` in the cron line, using `node_bin_dir` from `config.json`.

`run.sh` writes to `logs/cron.log`, not to the terminal. The first deployment also imports the pinned opening catalogue. If a deployment fails, fix the cause and run the same command with `retry`: the controller never retries a commit by itself.

Add one cron job, every minute:

```cron
* * * * * /bin/bash /home/ACCOUNT/apps/chess-openings-preprod/control/run.sh /opt/alt/php83/usr/bin/php poll
```

Do not add the weekly catalogue job or the daily privacy job for preprod.

Do not password-protect the preprod site. The controller reads `/api/health` over public HTTPS, so a password would make every deployment fail.

## Test account emails on preprod

Registration needs a confirmation email, so nobody can sign up while mail is off. To turn it on, set a dedicated SMTP account in `MAILER_DSN` and one test mailbox in `PREPROD_MAIL_RECIPIENT`, then run `retry`. Preparation refuses SMTP without a recipient. The `To` header still shows the address the message was written for.

## Update the control files

A normal release does not update the installed controller and hooks. Disable polling, wait for a running deployment to finish, install from an up-to-date checkout, run `check` and enable polling again:

- preprod: `bash scripts/deploy/install-target.sh preprod ROOT PHP`
- production: `bash scripts/deploy/install.sh ROOT`, as before

Both keep the existing `config.json`, `.env.local`, token and polling state. Production needs no update for the split: its current controller already accepts only `main` runs.
