# 4CESO — Machine-Learning Decision Support for Outreach Programs

4CESO is the CESO Laravel application extended with an ML + NLP decision-support module
(no LLM / external AI API). Python (scikit-learn) runs as command-line scripts in `ml/`;
Laravel calls them with the `Process` facade and stores every result in the database.

> Decision support only. Final decisions remain with the CESO Outreach Coordinator and authorized users.

## Run it (Windows)

Double-click **`run-web.bat`** (website at http://127.0.0.1:8000) and **`run-queue.bat`** (background worker for
training, feedback analysis and predictions). Keep both windows open. The scripts hide PHP start-up warnings from a
broken `intl` extension and PHP 8.5 deprecation notices, which otherwise make every page return HTTP 500.

## 4CESO setup

Requirements: PHP 8.2+, Composer, Node 18+, Python 3.11–3.14.

```bash
composer install
cp .env.example .env && php artisan key:generate
npm install && npm run build            # Bootstrap pages + Chart.js bundle (resources/js/ml-charts.js)

# Python environment for NLP/ML
python -m venv ml/.venv
ml/.venv/bin/pip install -r ml/requirements.txt          # Windows: ml\.venv\Scripts\pip install -r ml\requirements.txt
# set ML_PYTHON_BIN in .env (Windows/XAMPP: ml\.venv\Scripts\python.exe)
php artisan ml:health

php artisan migrate --seed               # with ML_ALLOW_SYNTHETIC=true this loads the synthetic demo
php artisan queue:work --timeout=0       # training, NLP and predictions run as queued jobs
```

Set `DB_QUEUE_RETRY_AFTER=1200` (or higher than `ML_TIMEOUT`) so a long training job is not retried while running.

### Demo with synthetic data

```bash
php artisan ml:import-synthetic          # 520 activities, ~6,300 comments, two simulated raters (skip if seeded)
php artisan ml:analyze-feedback          # lexicon sentiment + topics for every consented comment
php artisan ml:train --synthetic         # RF / SVM / Naive Bayes / KNN, nested CV (~5 minutes)
# IT: activate the model on /it/ml, then CESO: "Classify activities" on /ceso/ml/predictions (or php artisan ml:predict)
php artisan ml:purge-synthetic           # remove every synthetic record before using real data
```

Synthetic results are always shown with the banner *"Demonstration results — synthetic data, not real outreach records."*

### Real data

1. IT imports historical records on `/it/ml` (or `php artisan ml:import activities.csv comments.csv`); a validation preview is shown first.
2. Two CESO raters label each completed activity with rubric v1 on `/ceso/labeling` (agreement or consensus; Cohen's κ is reported).
3. IT trains with "Real records only" once every class has at least `ML_MIN_LABELS_PER_CLASS` labels, then activates the best model.

### Artisan commands

`ml:health`, `ml:import-synthetic`, `ml:purge-synthetic`, `ml:import {activities.csv} {comments.csv?}`, `ml:analyze-feedback`,
`ml:export {run?}`, `ml:train [--synthetic] [--allow-mixed]`, `ml:predict [--include-labeled]`, `ml:cleanup` (scheduled daily).

### Tests

```bash
php artisan test                          # Laravel (SQLite in memory)
cd ml && .venv/bin/python -m pytest -q    # feature builder, no-leakage, results.json schema, refusals, predict integrity
```

### Backup

Back up the database **and** `storage/app/ml` (model artifacts and their SHA-256 hashes are needed to keep predicting).
Exports in `storage/app/ml/runs/*/input` are deleted after `ML_RETENTION_DAYS`.

See `PROJECT_SUMMARY_4CESO.md` for the architecture, data model and traceability to the panel comments.

### Deployment and open concerns

- **Server (Hostinger KVM 2 / Ubuntu 24.04):** [DEPLOYMENT_HOSTINGER_KVM2.md](DEPLOYMENT_HOSTINGER_KVM2.md), config files in `deploy/`.
- **Concerns and status:** [PROJECT_CONCERNS.md](PROJECT_CONCERNS.md).
- **Locked out of every account?** Use the **Locked out?** link on the login page (one-time link to the maintainer set in
  `RECOVERY_EMAIL`), or run `php artisan access:recover` on the server.
- **No email server?** Set `AUTH_EMAIL_VERIFICATION=false`; emails are then written to `storage/logs`.

---

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
