# Deploying 4CESO on a Hostinger KVM 2 VPS

This guide puts the whole system (Laravel web app, MySQL, Python machine learning, queue worker) on one Hostinger
**KVM 2** VPS (2 vCPU, 8 GB RAM) running **Ubuntu 24.04**, with a free HTTPS certificate.

- **Time needed:** about 1–2 hours the first time.
- **Notation:** `<your-domain>` means your domain, e.g. `4ceso.online`. `<VPS-IP>` is the IP address shown in hPanel.
- **Where commands run:**
  - lines starting with `PS>` run in **Windows PowerShell** on your laptop
  - every other command runs **on the server** over SSH

Files used by this guide are in [deploy/](deploy/):

| File | Purpose |
|---|---|
| `env.production.example` | the server `.env` template |
| `nginx-4ceso.conf` | web server site |
| `4ceso-queue.service` | background worker for NLP, training and predictions |
| `backup.sh` | nightly backup |

```
Browser ──HTTPS──► Nginx ──► PHP-FPM (Laravel) ──► MySQL
                                   │
                                   └─ jobs table ──► 4ceso-queue (php artisan queue:work)
                                                          └─► ml/.venv/bin/python train.py / predict.py / nlp_analyze.py
```

---

## 1. Order the VPS (hPanel)

1. **Plan:** KVM 2. **Location:** Malaysia (or Singapore if offered). **OS:** *Ubuntu 24.04* (plain OS, **no control panel**).
2. Set a strong **root password**. Better: add an **SSH key** (step 1a).
3. Skip the paid daily backup; step 13 sets up a free nightly backup.
4. In hPanel: turn on **2FA** for your Hostinger account.

### 1a. Create an SSH key on Windows (optional, recommended)
```powershell
PS> ssh-keygen -t ed25519 -C "4ceso-vps"
PS> Get-Content $env:USERPROFILE\.ssh\id_ed25519.pub
```
Paste the printed line into hPanel → VPS → **SSH keys**.

## 2. Point the domain to the VPS

In hPanel → **Domains → DNS / Nameservers**:

| Type | Name | Points to | TTL |
|---|---|---|---|
| A | `@` | `<VPS-IP>` | 300 |
| A | `www` | `<VPS-IP>` | 300 |

Delete any older A records for `@`/`www`. DNS usually works within 5–30 minutes. Check with `PS> nslookup <your-domain>`.

## 3. First login and basic security

```powershell
PS> ssh root@<VPS-IP>
```

```bash
apt update && apt -y upgrade
timedatectl set-timezone Asia/Manila

# a normal admin user (use it from now on instead of root)
adduser deploy
usermod -aG sudo deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy   # only if you added an SSH key

# firewall: SSH + web only
ufw allow OpenSSH
ufw allow 'Nginx Full' 2>/dev/null || { ufw allow 80; ufw allow 443; }
ufw --force enable

# block repeated wrong SSH passwords
apt -y install fail2ban
```

Log out (`exit`) and log back in as `deploy`: `PS> ssh deploy@<VPS-IP>`. Every command from here on runs as **deploy**, using `sudo` where shown.

## 4. Install the software

```bash
sudo apt -y install nginx mysql-server unzip git curl \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-sqlite3 php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-bcmath php8.3-intl php8.3-gd \
  python3 python3-venv python3-pip \
  certbot python3-certbot-nginx

# Composer (PHP packages)
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

# Node.js 22 (Vite 7 needs Node 20.19+; Ubuntu's own nodejs is too old)
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt -y install nodejs

php -v && composer -V && node -v && python3 --version
```

PHP upload and time limits (CSV import, CMS photos, Python health check):
```bash
sudo sed -i 's/^upload_max_filesize.*/upload_max_filesize = 20M/; s/^post_max_size.*/post_max_size = 25M/; s/^max_execution_time.*/max_execution_time = 120/' /etc/php/8.3/fpm/php.ini
sudo systemctl restart php8.3-fpm
```

## 5. Create the database

```bash
sudo mysql
```
```sql
CREATE DATABASE db_4ceso CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'fourceso'@'localhost' IDENTIFIED BY 'CHANGE-TO-A-LONG-PASSWORD';
GRANT ALL PRIVILEGES ON db_4ceso.* TO 'fourceso'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```
Write the password down; it goes into `.env` in step 7.

## 6. Upload the project

The project folder is not a git repository, so upload a zip from your laptop.

**Leave these out:**
- generated or local files: `vendor`, `node_modules`, `ml\.venv`, the local `.env`, the local SQLite database, logs
- **`sampleactualdata`**: real reports with names and photos, which must not go on a public server

```powershell
PS> cd "C:\Users\marel\OneDrive\Documents\projectaranas\ditv4-main\ditv4-main"
PS> tar -a -c -f "$env:USERPROFILE\Desktop\4ceso.zip" --exclude=vendor --exclude=node_modules --exclude=ml/.venv --exclude=.env --exclude=sampleactualdata --exclude=database/database.sqlite --exclude=storage/logs/*.log --exclude=public/storage --exclude=public/hot --exclude=*.pyc --exclude=__pycache__ --exclude=storage/app/ml --exclude=storage/app/public/* --exclude=storage/framework/sessions/* --exclude=storage/framework/views/*.php --exclude=storage/framework/cache/data --exclude=bootstrap/cache/*.php --exclude=.pytest_cache .
PS> scp "$env:USERPROFILE\Desktop\4ceso.zip" deploy@<VPS-IP>:/home/deploy/
```

On the server:
```bash
sudo mkdir -p /var/www/4ceso
sudo chown deploy:www-data /var/www/4ceso
unzip -q ~/4ceso.zip -d /var/www/4ceso
cd /var/www/4ceso && ls      # you should see app, artisan, ml, public, ...

# folders zipped from OneDrive arrive read-only: make them writable before building
sudo find /var/www/4ceso -type d -exec chmod 755 {} \;
sudo find /var/www/4ceso -type f -exec chmod 644 {} \;
```

## 7. Install the application

```bash
cd /var/www/4ceso

composer install --no-dev --optimize-autoloader
npm ci && npm run build          # creates public/build (CSS/JS)

cp deploy/env.production.example .env
nano .env
```

In `.env`, fill in:
- `APP_URL=https://<your-domain>`
- `DB_PASSWORD` (from step 5)
- `MAIL_FROM_ADDRESS`
- `RECOVERY_EMAIL`: the maintainer address. Type it **only here on the server**; the app always shows it masked (see §12).

Save with Ctrl+O, Enter, then exit with Ctrl+X.

```bash
php artisan key:generate --force
php artisan migrate --seed --force      # tables + demo accounts + 520 synthetic demo activities
php artisan storage:link

# permissions: the web server and queue worker (www-data) write to storage/ and bootstrap/cache/
sudo chown -R deploy:www-data /var/www/4ceso
sudo find /var/www/4ceso -type d -exec chmod 755 {} \;
sudo find /var/www/4ceso -type f -exec chmod 644 {} \;
sudo chmod -R ug+rwX storage bootstrap/cache
sudo chmod 640 .env

php artisan config:cache && php artisan route:cache && php artisan view:cache
```

> If `migrate` fails on MySQL, the demo also runs on SQLite. Set `DB_CONNECTION=sqlite`, delete the other `DB_*` lines,
> run `touch database/database.sqlite && sudo chown deploy:www-data database database/database.sqlite && sudo chmod 775 database && sudo chmod 664 database/database.sqlite`,
> then migrate again. Send me the error so the migration can be fixed for MySQL.

## 8. Python environment for the machine learning

```bash
cd /var/www/4ceso
python3 -m venv ml/.venv
ml/.venv/bin/pip install --upgrade pip
ml/.venv/bin/pip install -r ml/requirements.txt     # scikit-learn, pandas, scipy, vaderSentiment ... (~3 min)
php artisan ml:health                               # must list every library with a version
```

## 9. Web server (Nginx)

```bash
sudo cp deploy/nginx-4ceso.conf /etc/nginx/sites-available/4ceso
sudo sed -i 's/<your-domain>/YOURDOMAIN.COM/g' /etc/nginx/sites-available/4ceso   # put your real domain
sudo ln -s /etc/nginx/sites-available/4ceso /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```
Open `http://<your-domain>`. The landing page should load (without HTTPS for now).

## 10. HTTPS (free Let's Encrypt certificate)

```bash
sudo certbot --nginx -d <your-domain> -d www.<your-domain> --redirect -m <an email for expiry notices> --agree-tos
```
Renewal is automatic. Test it with `sudo certbot renew --dry-run`.

## 11. Background worker and scheduler

Training, NLP and predictions run as queued jobs, so the worker must always be running:
```bash
sudo cp deploy/4ceso-queue.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now 4ceso-queue
sudo systemctl status 4ceso-queue        # "active (running)"
```
Laravel scheduler (daily cleanup of old ML exports):
```bash
( sudo crontab -u www-data -l 2>/dev/null; echo "* * * * * cd /var/www/4ceso && php artisan schedule:run >> /dev/null 2>&1" ) | sudo crontab -u www-data -
```

## 12. Go-live checklist

**Accounts.** The seeded demo accounts have **public passwords** (they are written in the README). Before sharing the link:
1. Log in as `itadmin@test.com`. Go to **User Management** and create real accounts for yourself and the CESO users with strong passwords.
2. Deactivate the demo accounts you won't use in the defense. If you keep some for the panel demo, give them new passwords.
3. Keep `rater1@example.com` / `rater2@example.com`. They are the synthetic-data raters and have random passwords, so nobody can log in with them.

**Settings to confirm in `.env`** (run `php artisan config:cache` after any change):

| Key | Demo (defense) | Real use |
|---|---|---|
| `APP_DEBUG` | `false` | `false` |
| `ML_ALLOW_SYNTHETIC` | `true` | `false`, then `php artisan ml:purge-synthetic` |
| `ML_PUBLIC_DEMO_STATS` | `true` | `false` |
| `AUTH_EMAIL_VERIFICATION` | `false` (no email) | `true` once email works |

**Emergency access** (if nobody can log in):
- **Locked out? link** on the login page sends a one-time link to the maintainer. The page shows the address masked (e.g. `a•••••z@gmail.com`), and the full address is never shown.
  - The link expires in 30 minutes and works once. It sets the password of the IT account `recovery@4ceso.local`.
  - **Without email (the demo setup), the link is not sent anywhere.** It is written to `storage/logs/laravel-<date>.log` on the server, so use the SSH method below instead.
- **SSH method** (always works, no email needed):
  ```bash
  cd /var/www/4ceso && sudo -u www-data php artisan access:recover
  ```
  It prints the login for `recovery@4ceso.local` and a new password. Log in, repair the locked accounts, then deactivate the recovery account.

**First ML run** (log in as the IT account, menu **IT → ML**):
1. *Python health* card shows all libraries.
2. **Analyze feedback** (NLP for the 6,300 synthetic comments).
3. **Train models**. Status refreshes every 5 s; it takes about 6–10 minutes on KVM 2.
4. **Activate** the best model, then as CESO click **Run predictions**.
5. Check **CESO → ML Results**: four models, best-model reasons, charts.

## 13. Backups (free, nightly)

Backups are **encrypted** (AES-256) and should be copied to a second location automatically. Full details,
the second-location setup (rclone) and the **restore test** are in [DEPLOYMENT.md §7](DEPLOYMENT.md).

```bash
sudo apt -y install mysql-client rclone 2>/dev/null; true
# backup passphrase: store a copy in your password manager too — without it no backup can be decrypted
sudo mkdir -p /etc/4ceso && sudo sh -c 'openssl rand -base64 48 > /etc/4ceso/backup.pass' && sudo chmod 600 /etc/4ceso/backup.pass
sudo cat /etc/4ceso/backup.pass                   # copy it into your password manager now
sudo cp /var/www/4ceso/deploy/backup.sh /usr/local/bin/4ceso-backup
sudo chmod 700 /usr/local/bin/4ceso-backup
sudo /usr/local/bin/4ceso-backup                  # test now: "backup ok: /var/backups/4ceso/..."
( sudo crontab -l 2>/dev/null; echo "30 2 * * * /usr/local/bin/4ceso-backup >> /var/log/4ceso-backup.log 2>&1" ) | sudo crontab -
sudo crontab -l                                   # must show the 4ceso-backup line
sudo crontab -u www-data -l                       # must show the schedule:run line
```

Each backup is one encrypted file (`4ceso-<date>.tar.gz.enc`) holding the database, uploads, trained models and `.env`, and backups are kept for 14 days. Set `BACKUP_REMOTE` (DEPLOYMENT.md §7) so every backup is also copied off the server. Until then, **copy them to your laptop** now and then, because a backup on the same server doesn't protect against losing the server:
```powershell
PS> scp -r deploy@<VPS-IP>:/var/backups/4ceso "$env:USERPROFILE\Documents\4ceso-backups"
```
(If permission is denied, run `sudo chown -R deploy /var/backups/4ceso` once on the server.)

Before risky changes, also take a **snapshot** in hPanel → VPS → Snapshots.

## 14. Updating the app later

Upload the new zip (step 6), then:
```bash
cd /var/www/4ceso
php artisan down
sudo /usr/local/bin/4ceso-backup
unzip -oq ~/4ceso.zip -d /var/www/4ceso
sudo find /var/www/4ceso -path '*/node_modules' -prune -o -path '*/vendor' -prune -o -path '*/ml/.venv' -prune -o -type d -exec chmod 755 {} \;
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
ml/.venv/bin/pip install -r ml/requirements.txt
sudo chown -R deploy:www-data /var/www/4ceso && sudo chmod -R ug+rwX storage bootstrap/cache
php artisan config:cache && php artisan route:cache && php artisan view:cache
sudo systemctl restart 4ceso-queue php8.3-fpm
php artisan up
```

## 15. Troubleshooting

| Symptom | Check / fix |
|---|---|
| **500 error** | `tail -50 storage/logs/laravel-$(date +%F).log`. Usually permissions (rerun the `chown`/`chmod` lines in step 7) or a missing `php artisan config:cache` after editing `.env` |
| CSS/JS missing | `npm run build` not run, or `APP_URL` is not `https://...` |
| Training stays "queued" | `sudo systemctl status 4ceso-queue`; restart with `sudo systemctl restart 4ceso-queue` |
| Training "failed" | IT → ML → run log; `sudo journalctl -u 4ceso-queue -n 100` |
| Python health "not ready" | `php artisan ml:health` on the server; reinstall with step 8 |
| "verify your email" page | `AUTH_EMAIL_VERIFICATION=false` in `.env`, then `php artisan config:cache` |
| Upload too large | `client_max_body_size` (Nginx) and `upload_max_filesize` (step 4) |
| Site down after a reboot | `sudo systemctl status nginx php8.3-fpm mysql 4ceso-queue` |

## Optional: real email (not needed for the demo)

Email is currently written to the log. To send real email (password reset, verification, emergency link) later, the simplest route is a Gmail account with an **App Password** (Google Account → Security → 2-Step Verification → App passwords):
```
MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=<the gmail address>
MAIL_PASSWORD=<16-character app password>
MAIL_FROM_ADDRESS=<the same gmail address>
AUTH_EMAIL_VERIFICATION=true
```
Then run `php artisan config:cache`, and test with the **Locked out?** page (the email goes to `RECOVERY_EMAIL`).

## Cost reminder

The KVM 2 promo price applies to the first term only; it **renews at the regular price**. After the defense, either renew, or take a backup (step 13) and cancel. The whole system can be restored later from that backup on any Ubuntu server by following this guide.
