# 4CESO — Project concerns and status

Last updated: 2026-11-03. **Status key:** ✅ resolved · ⏸ deferred by decision · ⚠ open, needs action · 📌 research decision (owner: researcher / panel)

## 1. Resolved

| # | Concern | Resolution |
|---|---|---|
| R1 | OpenAI/LLM dependency | Removed; replaced by the ML + NLP module and rule-based `InsightService` |
| R2 | IT "Python not ready" (WinError 10106) under the web server | `MlService` passes the Windows environment to Python explicitly |
| R3 | Endless scroll on the CESO activity page (sentiment chart) | Chart placed in a fixed-height container |
| R4 | Polite Filipino comments scored negative: VADER's English lexicon rates **"po"** −2.6 (slang) | Lexicon `tl-v2`: `po`/`opo` neutral, added *mahusay, mabait, mabunga, nakakatuwa*. Synthetic demo results unchanged (no "po" in them) |
| R5 | Public **Announcements** page crashed for visitors who are not logged in | Layout shows a Login link to guests |
| R6 | Fresh install (e.g. the VPS): seeded demo accounts were unverified, so with no email they were stuck on "verify your email" | Seeder marks demo accounts verified; `AUTH_EMAIL_VERIFICATION=false` switch for servers without email |
| R7 | No way back in if every IT/CESO account is locked out | **Emergency access**: "Locked out?" link sends a one-time 30-minute link to the maintainer (`RECOVERY_EMAIL`, only in `.env`, always shown masked); SSH fallback `php artisan access:recover` works without email. Rate-limited and audit-logged |
| R8 | Community registration gave everyone the shared password `default123`, shown only once, so new users could not log in; leaving "Previously joined?" blank crashed the save and left a half-saved account | Form now asks for the user's own password (min. 8, confirmed); account saved in one step; redirects to login. Accounts registered before 2026-11-06 keep `default123` until changed in Profile |
| R9 | On the VPS the root and www-data crontabs were empty after deployment, so nightly backups and the scheduler did not run 2026-11-03 to 11-05 | Both entries installed 2026-11-06. After any server setup, confirm with `sudo crontab -l` and `sudo crontab -u www-data -l` |
| R10 | Any logged-in user could rate any activity without joining; entry codes were printed on the Activities page, and a join route skipped the code | Feedback now requires participation on every feedback route; codes hidden from the list; code-less join routes removed. Fixed in code 2026-11-06, **live deployment pending** |

## 2. Deferred by decision

| # | Concern | Current behaviour | When needed |
|---|---|---|---|
| D1 | **Email is not set up** (`MAIL_MAILER=log`) | Forgot-password, verification and emergency-link emails are written to `storage/logs`, not sent | For real use after the defense. **No database migration is needed**: the `password_reset_tokens` table already exists. Only `.env` SMTP settings (Gmail App Password); see *Optional: real email* in [DEPLOYMENT_HOSTINGER_KVM2.md](DEPLOYMENT_HOSTINGER_KVM2.md) |
| D2 | Emergency link without email | Link lands in the server log, so use `access:recover` over SSH | Solved by D1 |
| D3 | Open decisions in CLAUDE.md §21 (early forecast for planned programs, Management role) | Not built | Only if the researcher or panel asks |

## 3. Open — action needed before sharing the live link

| # | Concern | Action |
|---|---|---|
| O1 | Demo accounts use **published passwords** (README, manual) | On the server: create real accounts, then deactivate or re-password the demo accounts ([deployment §12](DEPLOYMENT_HOSTINGER_KVM2.md)) |
| O2 | Project is **not under version control** (no git repository in the folder) | `git init` + a **private** repository, so changes can be tracked and rolled back. Never commit `.env` or `sampleactualdata/` |
| O3 | Local `.env` holds the maintainer address and keys | Do not share the `.env` or zip the folder with it (the deployment zip command excludes it) |
| O4 | MySQL not tested locally (development uses SQLite) | Run `migrate --seed` on the VPS. If anything fails, SQLite works for the demo (fallback in deployment §7) |
| O5 | One server, backups on the same server | Nightly backup (deployment §13) **plus** copy backups to the laptop regularly; hPanel snapshot before updates |
| O6 | Local machine: PHP 8.5 (Herd) has a broken `intl` extension and Laravel 11 deprecation notices | Local only; `run-web.bat` hides them. The VPS uses PHP 8.3 with no such issue |
| O7 | After using emergency access | Deactivate `recovery@4ceso.local` again in User Management |

## 4. Data and research concerns

| # | Concern | Status / recommendation |
|---|---|---|
| 📌 M1 | ML results come from **synthetic** data | Declare it in Chapter 3 with the refusal letters as evidence; limit claims to technical feasibility (artificial evaluation, Hevner et al. 2004; Venable et al. 2016) |
| 📌 M2 | Real CCS sample reports are **not CESO-approved** | Draft mapping only, in `sampleactualdata/draft_import/` — do not import or upload to the server |
| 📌 M3 | Real data quality | The 4 Web Design session reports repeat one evaluation; one mean miscomputed (4.53 vs 5.27); form lacks target participants, partner type, beneficiary group (see `sampleactualdata/draft_import/README_DRAFT.md`) |
| 📌 M4 | Real dataset size: CCS has ~30 activities (2020–2025) | Too few for a credible 3-class model (≥ 10 per class minimum, 30+ preferred). Pool colleges/years; use real data for NLP validation and the labeling pilot |
| 📌 M5 | Filipino sentiment still weak (many Tagalog comments neutral) | Hand-tag ~200 real comments on the *Sentiment validation* page; extend `ml/lexicon/tl_lexicon.tsv` |
| 📌 M6 | Rubric v1 not yet expert-validated | Content validation before real labeling |
| 📌 M7 | Program-type list misses common CCS programs | Consider *ICT Systems / Technical Assistance*, *Relief / Gift Giving*, *School Support (Brigada Eskwela)* |
| 📌 M8 | Personal data in source reports (names, signatures, photos) | Never exported to ML; keep the originals off the public server (RA 10173) |
