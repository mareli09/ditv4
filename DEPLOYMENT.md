# 4CESO — Deploying the hosted pilot

This document covers what the pilot server needs beyond a basic install: production settings, the queue worker,
the scheduler, encrypted backups with a restore test, security hardening, the pilot's initial setup, and rollback
(CLAUDE.md §23 A9).

For the click-by-click server install (ordering the VPS, Nginx, certbot, uploading the project), follow
[DEPLOYMENT_HOSTINGER_KVM2.md](DEPLOYMENT_HOSTINGER_KVM2.md) first. Paths below assume that guide:
the app in `/var/www/4ceso`, the web/queue user `www-data`, PHP 8.3-FPM.

---

## 1. Server requirements

| Component | Version / size | Notes |
|---|---|---|
| OS | Ubuntu 24.04 LTS | Hostinger KVM 2 (2 vCPU, 8 GB RAM) is enough for the pilot |
| PHP | 8.3 with `mbstring, xml, curl, mysql, zip, bcmath, intl, gd` | PHP-FPM behind Nginx |
| Database | MySQL 8 (or MariaDB 10.6+) | database `db_4ceso`, its own user |
| Python | 3.11+ with `venv` | scikit-learn, pandas, vaderSentiment, segno (QR codes); `ml/requirements.txt` |
| Node.js | 20.19+ (22 recommended) | build step only (`npm run build`) |
| Web server | Nginx + Let's Encrypt (certbot) | `deploy/nginx-4ceso.conf` |
| Process manager | systemd | `deploy/4ceso-queue.service` (queue worker) |
| Backup tools | `mysqldump`, `openssl`, `rclone` or `rsync` | `deploy/backup.sh`, `deploy/restore.sh` |
| Disk | ~5 GB free | ML runs and backups grow over time; retention below |

## 2. Production environment (`.env`)

Start from `deploy/env.production.example` (copy to `/var/www/4ceso/.env`, fill every `<...>`, then
`php artisan key:generate`). The settings that matter for safety:

| Key | Pilot value | Why |
|---|---|---|
| `APP_ENV` | `production` | turns on HTTPS enforcement by default |
| `APP_DEBUG` | `false` | never show stack traces or settings to visitors |
| `APP_URL` | `https://<domain>` | QR codes and links use it |
| `APP_FORCE_HTTPS` | `true` | http → https redirect (301), HSTS header, https URLs |
| `HSTS_MAX_AGE` | `31536000` | one year |
| `TRUSTED_PROXIES` | empty | set only behind Cloudflare / a load balancer (their IPs) |
| `SESSION_SECURE_COOKIE` | `true` | session cookie only over HTTPS |
| `SESSION_ENCRYPT` | `true` | |
| `LOG_LEVEL` | `warning` | |
| `QUEUE_CONNECTION` | `database` | |
| `DB_QUEUE_RETRY_AFTER` | `1200` | must exceed the longest job (training: `ML_TIMEOUT` + 120 s) |
| `LOGIN_MAX_ATTEMPTS` / `LOGIN_DECAY_SECONDS` | `5` / `300` | login lockout per e-mail + client |
| `PASSWORD_MIN_LENGTH` | `10` | every password must have letters and numbers |
| `ML_PYTHON_BIN` | `ml/.venv/bin/python` | |
| `ML_ALLOW_SYNTHETIC` | `true` | allowed on the pilot server, see §8 |
| `ML_PILOT_MODE` / `ML_PILOT_BLIND` | `true` / `true` | registration, QR feedback, forecasts; blinding until the pilot closes |
| `ML_FEEDBACK_WINDOW_DAYS`, `ML_FEEDBACK_RATE_LIMIT` | `14`, `10` | public form window; submissions per minute per client |
| `ML_ATTENDANCE_DUE_DAYS`, `ML_RATING_DUE_DAYS` | `3`, `7` | reminders on the coordinator dashboard |
| `ML_RETENTION_DAYS` | `30` | ML exports deleted after this (`ml:cleanup`, daily) |

After every `.env` change: `php artisan config:cache && sudo systemctl restart 4ceso-queue`.

Check: `php artisan about` must show *Environment: production*, *Debug Mode: OFF*.

## 3. Python environment

```bash
cd /var/www/4ceso
python3 -m venv ml/.venv
ml/.venv/bin/pip install -r ml/requirements.txt
php artisan ml:health          # every library must show a version (segno included)
```

Re-run the `pip install` after each release (requirements may change). The IT → ML page shows the same health card.

## 4. Queue worker (systemd)

Training, NLP, predictions and the **early forecast at pilot registration** run as queued jobs. Without a running
worker, forecasts are not locked in time; the scheduler's `ml:forecast-sweep` (§5) is the safety net, and
records a forecast as *missed* once an activity has started.

```bash
sudo cp /var/www/4ceso/deploy/4ceso-queue.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now 4ceso-queue
sudo systemctl status 4ceso-queue            # active (running)
sudo journalctl -u 4ceso-queue -f            # logs
```

The unit restarts the worker automatically (`Restart=always`), recycles it hourly (`--max-time=3600`), and waits
up to 20 minutes on stop so that a running training job can finish (`TimeoutStopSec=1200`).
After every release: `php artisan queue:restart` (or `sudo systemctl restart 4ceso-queue`).

## 5. Scheduler (cron)

```bash
( sudo crontab -u www-data -l 2>/dev/null; echo "* * * * * cd /var/www/4ceso && php artisan schedule:run >> /dev/null 2>&1" ) | sudo crontab -u www-data -
php artisan schedule:list      # ml:cleanup (daily), ml:forecast-sweep (every 15 min)
```

## 6. HTTPS

Certbot installs the certificate and the http → https redirect (DEPLOYMENT_HOSTINGER_KVM2.md §10). The app
also enforces HTTPS itself when `APP_FORCE_HTTPS=true`: plain-http requests get a 301 to https, and https
responses carry `Strict-Transport-Security: max-age=31536000; includeSubDomains`, `X-Content-Type-Options`,
`X-Frame-Options` and `Referrer-Policy`.

Check from any computer:
```bash
curl -sI http://<domain>/login  | head -3          # 301 → https://<domain>/login
curl -sI https://<domain>/login | grep -i strict   # Strict-Transport-Security: max-age=31536000; includeSubDomains
```
Renewal is automatic (`sudo certbot renew --dry-run` to test).

## 7. Backups and the restore test

### 7.1 What is backed up
`deploy/backup.sh` (installed as `/usr/local/bin/4ceso-backup`, nightly at 02:30 from root's crontab) writes one
file per night, `/var/backups/4ceso/4ceso-<date>.tar.gz.enc`, containing:

- the full database dump (`mysqldump --single-transaction`),
- `storage/app/public` (CMS uploads) and `storage/app/ml` (training runs, deployed models, forecast inputs),
- `.env` (its `APP_KEY` is needed to read encrypted data on a new server),
- a `MANIFEST` with a SHA-256 checksum of each part.

The file is encrypted with AES-256 (`openssl enc -aes-256-cbc -pbkdf2 -iter 200000`) using the passphrase in
`/etc/4ceso/backup.pass`, and a `.sha256` file is written beside it. Local copies are kept 14 days
(`BACKUP_KEEP_DAYS`).

### 7.2 Passphrase
```bash
sudo mkdir -p /etc/4ceso
sudo sh -c 'openssl rand -base64 48 > /etc/4ceso/backup.pass' && sudo chmod 600 /etc/4ceso/backup.pass
sudo cat /etc/4ceso/backup.pass     # store it in a password manager, NOT on the server only
```
Without the passphrase no backup can be decrypted. Without the server, the passphrase in the password manager is
the only copy.

### 7.3 Second location
Configure `BACKUP_REMOTE` in `/etc/4ceso/backup.env` (chmod 600). Two options:

**rclone** (Google Drive, OneDrive, S3, Backblaze …):
```bash
sudo rclone config            # create a remote, e.g. "offsite" (OneDrive or Google Drive of the research account)
echo 'BACKUP_REMOTE="rclone:offsite:4ceso-backups"' | sudo tee /etc/4ceso/backup.env && sudo chmod 600 /etc/4ceso/backup.env
```
**rsync** to another server you control:
```bash
echo 'BACKUP_REMOTE="backup@<other-host>:/srv/4ceso-backups"' | sudo tee /etc/4ceso/backup.env
```
The files are encrypted before they leave the server, so the remote never sees the data. If `BACKUP_REMOTE` is not
set, the log says `WARNING: ... kept on this server only`.

### 7.4 Install and run
```bash
sudo apt -y install mysql-client rclone
sudo cp /var/www/4ceso/deploy/backup.sh /usr/local/bin/4ceso-backup && sudo chmod 700 /usr/local/bin/4ceso-backup
sudo /usr/local/bin/4ceso-backup                       # "backup ok: /var/backups/4ceso/4ceso-....tar.gz.enc"
( sudo crontab -l 2>/dev/null; echo "30 2 * * * /usr/local/bin/4ceso-backup >> /var/log/4ceso-backup.log 2>&1" ) | sudo crontab -
```

### 7.5 Restore test (do it once before the pilot starts, then monthly)
A backup that has never been restored is not a backup. The test restores into a **scratch database**; the live
database and files are not touched.
```bash
LATEST=$(ls -t /var/backups/4ceso/4ceso-*.tar.gz.enc | head -1)
sudo APP_DIR=/var/www/4ceso /var/www/4ceso/deploy/restore.sh "$LATEST" --test
```
The script verifies the outer and inner checksums, imports the dump into `db_4ceso_restore_test`, unpacks the
storage archive, and prints row counts (restored vs live) for users, activities, feedback, ratings, labels,
ML runs/models, forecasts and audit logs, plus the number of model artifacts and uploads. Pass = checksums OK,
counts equal (or live slightly higher when records were added after the backup), model artifacts > 0 after the first
training, `APP_KEY` present. Then drop the scratch database (`sudo mysql -e 'DROP DATABASE db_4ceso_restore_test'`).

Also test a backup **from the second location** at least once (download it with rclone/scp first): this proves the
off-server copy and the stored passphrase both work.

Restore-test log (keep it here or in the research log):

| Date | Backup file | Source (local / remote) | Checksums | Counts match | Done by |
|---|---|---|---|---|---|
| | | | | | |

### 7.6 Real restore
```bash
sudo /var/www/4ceso/deploy/restore.sh /var/backups/4ceso/4ceso-<date>.tar.gz.enc --live
```
It puts the app in maintenance mode, stops the queue, replaces the database and `storage/app/{public,ml}` (the
previous storage is kept in `storage/app/before-restore-<time>`), and writes the backed-up `.env` to
`.env.from-backup`. On a **new** server, copy `APP_KEY` from that file into `.env`, then `php artisan config:cache`.
Before a risky change, also take an hPanel VPS snapshot.

## 8. Security controls on the pilot server

| Control | Where |
|---|---|
| HTTPS only + HSTS + security headers | `APP_FORCE_HTTPS`, `app/Http/Middleware/SecurityHeaders.php`, Nginx |
| Login throttling | 5 failed attempts per e-mail + client → 5-minute lockout; lockouts audit-logged (e-mail stored only as a hash) |
| Password policy | at least 10 characters with letters and numbers, for every password set in the app (registration, reset, profile, IT users, partner accounts, emergency access) |
| Imported users (IT → Users → CSV) | get a random password; they set their own through *Forgot password* |
| Role-based access + partner isolation | partner users see only their institution (global scopes); ML/IT pages are host-only |
| Public feedback form | no login, rate-limited, honeypot, no IP address or user agent stored with feedback |
| Audit log | imports, training, activation, labels, consensus, forecasts, pilot registration, attendance, paper encoding, partner accounts, lockouts |
| Firewall / SSH | `ufw` (SSH + web only), `fail2ban` (DEPLOYMENT_HOSTINGER_KVM2.md §3) |
| Secrets | `.env` is chmod 640, never committed; Nginx denies dotfiles; `storage/app/ml` is never publicly linked |
| Encrypted backups | §7 |

**Why `ML_ALLOW_SYNTHETIC=true` is acceptable on the pilot server.** Synthetic records have no
`partner_institution_id`. Partner users only ever see records of their own institution, so synthetic activities,
programs, comments, ratings and predictions are invisible to them; the test
`tests/Feature/DeploymentHardeningTest.php::test_synthetic_records_are_invisible_to_partner_users` imports the full
synthetic set and proves it. Synthetic records remain labeled with the yellow banner for host users, and pilot
records are never used for training (rule 7). Switch to `false` (and run `php artisan ml:purge-synthetic`) when real
historical data replaces the demonstration data.

## 9. Pilot initial setup (once, before the first registration)

1. Log in as IT. **Partner Institutions**: create PHEI-1, PHEI-2, PHEI-3 (real names stay in the admin page only),
   then the coordinator and rater accounts for each (at least two raters per institution, CESO role).
2. Create the **Researcher** account (IT → Users, role Researcher).
3. Load the training data (synthetic demonstration set, or imported historical records + labels), then
   **IT → ML**:
   - Python health card all green,
   - *Analyze feedback*,
   - *Train and compare models* → **Effectiveness classifier** → activate the best model,
   - *Train and compare models* → **Early forecast** → activate it. **Without an active early-forecast model, pilot
     registrations cannot be forecast** (they are recorded as *missed* once the activity starts).
   - Sensitivity analysis (ML Results, section 18), over SSH, after the synthetic classifier run (15–30 minutes):
     `cd /var/www/4ceso && sudo -u www-data php artisan ml:sensitivity`. Rerun it after each new synthetic training run.
   - The test-run record for the manuscript (`php artisan ml:test-report`) runs on a **development copy** only: the
     server is installed without PHPUnit, and the command refuses to run in production.
4. Register one test activity as a partner coordinator (a date a few days ahead): the forecast must appear as
   *locked* for the Researcher within a minute (activity page → Pilot panel), and the coordinator must see
   *Blinded during the pilot*. Then delete nothing — archive the test activity, and note its id in the research log
   so it is excluded from the analysis.
5. Print the QR poster of a test activity and submit the public form from a phone over mobile data.
6. Run the restore test (§7.5) and fill in the first row of the log.
7. Check `/research/pilot`: all three institutions listed by code.

When the pilot closes: set `ML_PILOT_BLIND=false`, `php artisan config:cache`.

### 9.1 Validation features (Phase 2 Part B)

Run these as `www-data` from `/var/www/4ceso` (`sudo -u www-data php artisan …`):

| When | Command / page | Result |
|---|---|---|
| After a synthetic classifier run (it must be trained with the Phase 2 code, which records holdout predictions) | `ml:make-profiles` | 45 expert profiles on `/research/profiles` (cards, rating sheets E1–E3, import, Fleiss' κ) |
| After a synthetic classifier run | `ml:sensitivity` | Section 18 of ML Results (about 20 minutes for 5 seeds × 6 conditions) |
| When pilot comments exist | `/research/annotation` | Sentiment annotation set; the two annotators label at `/research/annotate` |
| After pilot activities are rated | `ml:evaluate-pilot` or `/research/pilot/validation` | External validation with bootstrap CIs |
| For the manuscript | `/research/pilot` → Download validation bundle | Dated ZIP + SHA-256 manifest |

The bundle includes `test-report.json` only if it exists in `storage/app/ml`: run `php artisan ml:test-report` on the
development copy and upload the file (`scp storage/app/ml/test-report.json root@<server>:/var/www/4ceso/storage/app/ml/`,
then `chown www-data:www-data` it).

## 10. Releases and rollback

### 10.1 Updating from git (branch `4ceso`)

The server is a git checkout of the `4ceso` branch of the project repository. Take an hPanel snapshot first, then:

```bash
cd /var/www/4ceso
sudo -u www-data php artisan down
sudo /usr/local/bin/4ceso-backup                     # database + storage, encrypted
git pull origin 4ceso
composer install --no-dev --optimize-autoloader
npm ci && npm run build
ml/.venv/bin/pip install -r ml/requirements.txt
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan config:cache && sudo -u www-data php artisan route:cache && sudo -u www-data php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
sudo systemctl restart 4ceso-queue
sudo -u www-data php artisan up
```

Rollback: `git checkout <previous commit>`, the same build steps, and — only if a migration must be undone —
restore the database backup taken above.

### 10.2 Zip releases

Releases are uploaded as a zip (DEPLOYMENT_HOSTINGER_KVM2.md §14). Before each release keep the previous code so
that rolling back does not depend on the upload:

```bash
cd /var/www
php 4ceso/artisan down
sudo /usr/local/bin/4ceso-backup                                  # database + storage, encrypted
sudo tar --exclude='4ceso/vendor' --exclude='4ceso/node_modules' --exclude='4ceso/ml/.venv' \
     --exclude='4ceso/storage' -czf /var/backups/4ceso/release-$(date +%F_%H%M).tgz 4ceso
# … then the update steps of DEPLOYMENT_HOSTINGER_KVM2.md §14 (unzip, composer, npm build, migrate, pip, caches)
php 4ceso/artisan ml:health && php 4ceso/artisan up
```

**Rollback** (the new release fails):
1. `php artisan down`.
2. Code: extract the previous `release-<date>.tgz` over `/var/www/4ceso`, then
   `composer install --no-dev --optimize-autoloader && npm ci && npm run build`.
3. Database: if the failed release ran migrations, restore the pre-release backup with
   `deploy/restore.sh <file> --live` (safer than `migrate:rollback`, which can drop columns holding pilot data).
4. `php artisan config:cache && php artisan route:cache && php artisan view:cache && sudo systemctl restart 4ceso-queue php8.3-fpm && php artisan up`.

Locked forecasts are immutable in the app; a database restore is the only operation that can change them, so
record every live restore in the research log.

## 11. Go-live checklist

- [ ] `php artisan about`: production, debug OFF; `curl` checks of §6 pass
- [ ] `php artisan ml:health` OK; classifier **and** early-forecast models active
- [ ] `systemctl status 4ceso-queue` active; `php artisan schedule:list` shows the sweep and cleanup
- [ ] Backup ran, copied to the second location; restore test logged (§7.5); passphrase in the password manager
- [ ] Partner institutions and accounts created; a PHEI-1 coordinator cannot open a PHEI-2 activity (404)
- [ ] Test registration locked a forecast; QR form works on a phone; both consent boxes start unchecked
- [ ] Researcher sees `/research/pilot` with PHEI-1…3
- [ ] `php artisan test` passed on the release that was deployed (115+ tests) and `ml/.venv/bin/python -m pytest ml/tests` passed
