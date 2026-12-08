# 4CESO — System Documentation

**A Web-Based Decision Support System for the Outreach Programs**
Machine-learning and NLP decision support for the Community Extension Services Office (CESO).
Dissertation of Jenelyn M. Aranas, Doctor in Information Technology, Angeles University Foundation.
Version: 4CESO ML 2.0 (Phase 2: pilot and validation) · Documentation date: December 2026

> **Decision support only.** Final decisions remain with the CESO Outreach Coordinator and authorized users.
> The system classifies and summarizes; it never approves, cancels, budgets or allocates anything on its own.

---

## Contents

1. [What 4CESO is](#1-what-4ceso-is)
2. [Scope: what the manuscript and panel required, and where it is met](#2-scope-requirements-and-where-they-are-met)
3. [Users and roles](#3-users-and-roles)
4. [Features](#4-features)
5. [Technologies used](#5-technologies-used)
6. [System architecture](#6-system-architecture)
7. [Data](#7-data)
8. [NLP pipeline (how feedback becomes numbers)](#8-nlp-pipeline)
9. [Feature table (the model's inputs)](#9-feature-table)
10. [Labeling: how historical data becomes training data](#10-labeling)
11. [How the machine learning works (CRISP-DM)](#11-how-the-machine-learning-works)
12. [Choosing the best model and explaining why](#12-choosing-the-best-model)
13. [Results on the synthetic demonstration data](#13-results-on-the-synthetic-demonstration-data)
14. [Predictions and decision support](#14-predictions-and-decision-support)
15. [Dashboards and pages](#15-dashboards-and-pages)
16. [Security, privacy (RA 10173) and CIA](#16-security-privacy-and-cia)
17. [Novelty and contributions](#17-novelty-and-contributions)
18. [Testing and acceptance criteria](#18-testing-and-acceptance-criteria)
19. [Limitations and open decisions](#19-limitations-and-open-decisions)
20. [Traceability to the panel comments](#20-traceability-to-the-panel-comments)
21. [Running and operating the system](#21-running-and-operating-the-system)
22. [Phase 2 — pilot and validation](#22-phase-2--pilot-and-validation)

---

## 1. What 4CESO is

CESO already had a web system for its day-to-day work: a public website with a content manager, announcements,
projects, activities with entry codes, participant lists, feedback forms and role-based dashboards.

4CESO keeps all of that and adds a **decision-support module** that answers three questions for the Outreach Coordinator:

1. **How effective was each outreach activity?** Every completed activity is classified as **HIGH**, **MODERATE** or **LOW** effectiveness.
2. **What are participants saying?** Feedback comments are analysed for sentiment and recurring themes.
3. **What should we look at next?** A dashboard flags activities that need intervention, trends and recurring concerns, with plain-language suggestions.

The earlier version called a commercial large-language-model API (OpenAI). **That integration was removed completely.**
4CESO uses transparent, reproducible methods instead: a lexicon for sentiment, TF-IDF + NMF for topics, and four
classical classifiers compared under a fixed protocol.

### The three effectiveness classes

| Class | Full name | Meaning for the coordinator |
|---|---|---|
| **HIGH** | High Effectiveness / High Impact | Objectives met with evidence; keep or replicate |
| **MODERATE** | Moderate Effectiveness / Needs Improvement | Partly effective; adjust specific aspects |
| **LOW** | Low Effectiveness / Requires Intervention | Review before running again |

---

## 2. Scope: requirements and where they are met

| Requirement | Source | Where it is met in 4CESO |
|---|---|---|
| Centralized repository of outreach program/activity records | Specific Objective 2.2.2; Dr. J. Esquivel | Activities with outreach fields (§7.2), programs, evaluation summaries, CSV import of historical records |
| NLP feedback analysis: preprocessing → lexicon sentiment (label + score) → keyword/topic extraction → features | Manuscript §4.4.3; Castro | NLP pipeline (§8); Feedback Analysis page |
| NLP outputs become **inputs** to the ML model | Castro | Sentiment and topic features in the feature table (§9); ablation test proves their contribution (§13.4) |
| 3-class classification of outreach effectiveness | Manuscript §2, §4.4; all panelists | HIGH / MODERATE / LOW (§1) |
| Compare Random Forest, SVM, Naïve Bayes, KNN | Manuscript; Castro, Yap | Training protocol (§11) |
| Accuracy, Precision, Recall, F1 + confusion matrix, emphasis on P/R/F1 | Manuscript §4.4.5; Castro | Macro-F1 is the primary selection metric; all four metrics, per-class results and confusion matrices are reported |
| Stratified train-test split / cross-validation | Manuscript §5 | Stratified 80/20 holdout + nested repeated stratified 5×5 CV |
| Labeling procedure defined before training and applied consistently | Castro | Rubric v1, two independent raters, consensus, Cohen's κ (§10) |
| Dashboard: classifications, participation, sentiment, recurring concerns, improvement insights | Manuscript §4.4.4; J. Esquivel | CESO dashboard and ML Results page (§15) |
| XAI optional | Aviles | Permutation importance + per-activity "top factors", behind `ML_ENABLE_XAI` |
| ML validation separate from ISO/IEC 25010 and TAM | Castro | The ML Results page covers ML only; ISO 25010 and TAM remain questionnaires outside the app |
| DSR for the artifact, CRISP-DM for the ML workflow | Manuscript §4.1 | CRISP-DM stepper and protocol (§11) |

**Deliberately not built (non-goals):** predicting future community needs, optimization, automatic resource allocation,
automatic decisions, deep learning/transformers/LLMs, and ML classes on public pages.

---

## 3. Users and roles

| Role | Who (manuscript meaning) | What they can do |
|---|---|---|
| **CESO** | Outreach Coordinator and program implementers (primary decision-makers) | Everything CESO did before, plus: ML dashboard and results, predictions, rubric labeling, naming NLP topics, feedback analysis, sentiment validation |
| **IT** | System administrator | Everything IT did before, plus: Python health check, historical CSV import, synthetic demo data, feedback analysis batch, training, run logs, model activation, deleting runs; can view ML results |
| **Community** | Community beneficiaries and partners | Join activities, give feedback (with an optional research-consent checkbox) |
| **Student / Faculty / Staff** | Volunteers and participants | Join activities, give feedback (same consent checkbox) |
| **Researcher** (Phase 2) | The researcher (and the adviser, read-only) | Views everything CESO and IT can view, the pilot tracker, every validation page and export (§22). Cannot train or activate models |
| **Partner coordinator / rater** (Phase 2) | CESO role + a partner institution (PHEI-1…3) | Scoped to their own institution: register pilot activities, QR and paper feedback, attendance, rubric rating. No ML pages, no other institution, no synthetic data |

Access control has three layers: a `role:` route middleware; a `host` middleware and a global Eloquent scope that
confine partner users to their own institution; and authorization gates — `ml.view` (host CESO, IT, Researcher),
`ml.label` (CESO), `ml.manage` (IT), `research.view` (Researcher, host IT). Only IT can train or activate models.
Two different CESO users (of the same institution, for pilot activities) are needed to label one activity.

---

## 4. Features

### 4.1 Existing CESO features (kept)

| # | Module | Summary |
|---|---|---|
| 1 | Public website + CMS | Landing page; CESO edits hero images and captions, about, mission/vision, news, call to action, contact, footer and privacy notice |
| 2 | Announcements | Create, draft/publish, archive; public announcement pages |
| 3 | Projects (programs) | CRUD and team members; a project is an outreach **program** whose runs are activities |
| 4 | Activities | CRUD, schedule, venue, invited participants, archive/restore |
| 5 | Entry codes | Participants join activities with a 6-character code |
| 6 | Feedback | 1–5 rating and comment from every role |
| 7 | Role dashboards | Separate portals for CESO, IT, Community, Student, Faculty, Staff |
| 8 | Authentication and users | Login, e-mail verification, password reset, IT user management and CSV user import |

### 4.2 New 4CESO features

| # | Module | Who | What it does |
|---|---|---|---|
| 9 | Outreach record fields + historical import | CESO (fields), IT (import) | Program, institution, college, program type, partner community type, beneficiary group, city, academic year, target participants, objectives achieved; CSV import of past activities and comments with a row-by-row validation preview |
| 10 | NLP feedback analysis | System; CESO views | Sentiment score and label per consented comment; 6 topics; activity-level NLP features; topic naming; sentiment validation page |
| 11 | Effectiveness labeling | CESO | Rubric v1, two independent raters, automatic agreement, consensus for disagreements, Cohen's κ |
| 12 | ML training and model comparison | IT runs; CESO and IT view | Random Forest, SVM, Naïve Bayes, KNN; nested CV; holdout test; Friedman/Wilcoxon tests; ablation; leave-one-institution-out; learning curve; feature importance; computed best model and reasons |
| 13 | Predictions | CESO | Classifies completed activities with the active model; class probabilities and top factors |
| 14 | ML results dashboard | CESO, IT | 17 sections (§15.2) with PNG export of every chart and CSV/JSON downloads |
| 15 | Rule-based insights | CESO dashboard | Executive summary, alerts, highlights, recurring concerns, recommendations, next steps — deterministic rules over stored results |
| — | Public impact summary | Everyone | Landing page totals, impact rings and two aggregate charts (no classifications, no comments) |
| — | Audit log | System | Records imports, training, activation, labeling, consensus, purge, downloads and topic edits |
| — | Branding and color palettes | Everyone; CESO (site) | 4CESO emblem as logo and browser icon on every page; six palettes (Black & Yellow, Teal & Navy, CESO Classic Blue, Forest Green, Maroon & Gold, Royal Purple). CESO sets the site palette in the Website CMS; every user can pick a personal palette in Profile Settings or keep the site default |

---

## 5. Technologies used

| Layer | Technology | Purpose |
|---|---|---|
| Web framework | **Laravel 11** (PHP 8.2+) | Application, routing, authentication, authorization, queues, scheduling |
| Database | **MySQL/MariaDB** (XAMPP) or **SQLite** | Records, labels, results; tests use SQLite in memory |
| Front end | **Blade**, **Bootstrap 5.3**, Font Awesome 6, Google Fonts (Montserrat on the landing page) | Pages and responsive layout |
| Charts | **Chart.js 4.4** bundled with **Vite 7** | Dashboards, manuscript-ready PNG export |
| ML / NLP runtime | **Python 3.11–3.14** in a virtual environment (`ml/.venv`) | Runs as command-line scripts; no second web server |
| Machine learning | **scikit-learn** (1.4 – 1.10) | Pipelines, classifiers, grid search, cross-validation, metrics, permutation importance |
| Data handling | **pandas**, **NumPy** | Feature engineering |
| Statistics | **SciPy** | Friedman and Wilcoxon signed-rank tests |
| Sentiment | **vaderSentiment 3.3.2** + `ml/lexicon/tl_lexicon.tsv` | Lexicon-based sentiment with Filipino/Taglish additions |
| Topics | scikit-learn **TF-IDF** + **NMF** | Keyword/topic extraction |
| Model storage | **joblib** + SHA-256 hashes | Saved deployment model with an integrity check |
| Integration | Laravel **Process** facade + **queue jobs** | Laravel runs the Python scripts with a timeout and stores their output |
| Testing | **PHPUnit 11** (40 tests), **pytest** (13 tests) | Automated verification |

**Methodologies:** Design Science Research (DSR) for building the artifact; **CRISP-DM** for the ML workflow.

---

## 6. System architecture

Laravel remains the whole application. Python performs only the NLP and ML computations, launched as short-lived
command-line processes. Results are written to files, imported into the database, and every dashboard reads the
stored results — so dashboards keep working even when Python is unavailable.

```
 Browser (CESO / IT / Community / public)
        │
        ▼
 Laravel 11 ──────────────────────────────────────────────────────────────────────┐
  • auth, roles, gates          • CMS, activities, feedback, labeling             │
  • InsightService (rules)      • dashboards (Blade + Chart.js)                    │
        │                                                                          │
        │ MlExportService: anonymized CSV (codes "A{id}", no names/titles/dates)   │
        ▼                                                                          │
 storage/app/ml/runs/{run}/input/  activities.csv · comments.csv · manifest.json   │
        │                                                                          │
        │ MlService → Process::timeout(..)->run([python, script, args...])         │
        ▼          (queued jobs: TrainModelsJob, AnalyzeFeedbackSentimentJob,      │
 ml/  (Python)               PredictActivitiesJob)                                 │
  • nlp_analyze.py → sentiments.csv, topics.json                                   │
  • train.py       → results.json, model.joblib, meta.json (storage/app/ml/models) │
  • predict.py     → predictions.json (after SHA-256 check)                        │
        │                                                                          │
        ▼                                                                          │
 Database: feedback_sentiments · nlp_topics · ml_runs · ml_model_results ·         │
           ml_models · ml_predictions · activity_labels · audit_logs  ─────────────┘
```

### Python scripts (`ml/`)

| File | Role |
|---|---|
| `common/nlp.py` | Text cleaning, privacy stripping, stop words, VADER + Filipino lexicon, TF-IDF + NMF topic model |
| `common/features.py` | The single feature builder used by both training and prediction; leakage guard |
| `nlp_analyze.py` | Sentiment for each consented comment + feedback-analysis topics |
| `train.py` | The full training and evaluation protocol (§11) |
| `predict.py` | Classifies activities with the active model |
| `healthcheck.py` | Reports Python and library versions |
| `generate_synthetic.py`, `prototype_check.py`, `data/`, `lexicon/` | Provided research kit (unchanged) |
| `tests/` | pytest suite |

---

## 7. Data

### 7.1 Unit of analysis

**One outreach activity** (one run of a program, e.g. "Literacy Program 3, SCH-A, March 2024") is one row for the model.
Comments and participants are aggregated up to the activity.

### 7.2 Records stored per activity

| Field | Example | Used as |
|---|---|---|
| Program (project) | Literacy Program 6 (SCH-A) | Determines repeats and the previous result |
| Institution code | SCH-A | Leave-one-institution-out test only — **not a feature** |
| College, city | College of Education, Manila | Display (city level only, never a street address) |
| Program type | Literacy, Health, Livelihood, Environment, Digital Literacy, Disaster Preparedness, Other | Feature |
| Partner community type | Barangay, Public School, NGO / Foundation, Parish, LGU Office, Other | Feature |
| Beneficiary group | Youth, Women, Senior Citizens, Out-of-School Youth, Parents, Teachers, Other | Feature |
| Academic year | 2024-2025 | Ordering of runs — **not a feature** |
| Target / actual participants | 40 / 31 | Attendance rate, participant count |
| Evaluation responses, rating scale, mean rating, mean satisfaction | 22, 1–5, 4.1, 4.0 | Response rate, harmonized ratings |
| Objectives achieved | Fully / Partly / Not | **Label evidence for raters only — never a feature** |
| Data source / synthetic flag | system, import, synthetic | Keeps synthetic records separate and labeled |

### 7.3 Three data sources

| Source | How it enters | Labels |
|---|---|---|
| **System** | Activities created in 4CESO; participants from the participant list; ratings and comments from the feedback forms | Produced by two CESO raters |
| **Historical import** | CSV upload by IT (`activities.csv` + `comments.csv`), validated row by row before anything is saved | Produced by two CESO raters (labels are **not** imported) |
| **Synthetic demonstration** | Provided generator, for demonstration and defense only | Two simulated raters (allowed for synthetic data only) |

Historical import columns: `activity_code, institution_code, college, program_title, program_type, academic_year,
month, year, partner_community_type, city, beneficiary_group, target_participants, actual_participants,
evaluation_responses, rating_scale_max, mean_rating, mean_satisfaction, objectives_achieved` and
`comments.csv: activity_code, comment`. The validator checks the header whitelist, types, allowed values and ranges
(e.g. responses cannot exceed participants; ratings must lie within the scale; city must not look like a street address).

### 7.4 Synthetic demonstration data (how it avoids a circular demo)

`ml/generate_synthetic.py --n 520 --seed 42` produces **520 activities** from **4 coded schools (SCH-A…SCH-D)**,
AY 2021-2022 to 2025-2026, with **6,284 English/Taglish comments**. Classes are deliberately imbalanced:
**HIGH 242, MODERATE 158, LOW 120**. **SCH-C uses a 1–4 rating scale** (the others 1–5) to demonstrate harmonization.

Every activity has a hidden quality score. The observable data (attendance, ratings, comments) are *noisy signals*
of that score, while the label comes from a *simulated expert rubric* (quality + objectives achieved + rater noise) —
not from thresholds on the model's own inputs. This is why the results are realistic (macro-F1 ≈ 0.70) rather
than perfect.

Rules: synthetic records are always shown with the yellow banner *"Demonstration results — synthetic data, not real
outreach records."*; a training run may not mix synthetic and real records unless `--allow-mixed` is passed and
recorded; `php artisan ml:purge-synthetic` deletes every synthetic row before switching to real data.

### 7.5 Data model (new tables)

| Table | Holds |
|---|---|
| `activity_evaluation_summaries` | Aggregates for imported/synthetic activities (participants, responses, scale, mean ratings) |
| `feedback_sentiments` | Sentiment score, label, lexicon version and dominant topic for each analysed comment |
| `sentiment_validations` | Manual sentiment tags by CESO (and the generator's intended polarity for synthetic comments) |
| `nlp_topic_sets`, `nlp_topics`, `activity_topic_weights` | Topics, their top terms, CESO-given names and concern categories |
| `activity_label_ratings` | One rubric rating per rater per activity |
| `activity_labels` | The final ground-truth class (agreement or consensus) |
| `ml_runs`, `ml_model_results` | Every training run, its full results, and per-algorithm metrics |
| `ml_models` | Saved models, their SHA-256 hashes and which one is active |
| `ml_predictions` | Predicted class, probabilities and top factors per activity |
| `audit_logs` | Who did what and when |

---

## 8. NLP pipeline

Implemented in `ml/common/nlp.py`, following manuscript §4.4.3 in this exact order.

**Step 1 — Preprocessing.** Lowercase; remove URLs, e-mail addresses, phone numbers and @mentions (privacy);
remove non-letters except *ñ*; tokenize; remove English and Filipino stop words (*ang, sa, at, na, ng, mga, ko,
kami, sila, ito, lang, po, yung* …); drop tokens shorter than 3 characters.
Sentiment uses the *lightly cleaned* text (keeps negations and punctuation, which VADER needs);
topics use the fully cleaned tokens.

**Step 2 — Lexicon-based sentiment.** VADER, extended with `lexicon/tl_lexicon.tsv` (Filipino/Taglish words such as
*maganda* +2.0, *magaling* +2.2, *salamat* +1.5, *magulo* −1.8, *kulang* −1.5, *mainit* −1.2).
Each comment gets a **compound score** from −1 to +1 and a label:
positive if ≥ 0.05, negative if ≤ −0.05, otherwise neutral.

**Step 3 — Keyword/topic extraction.** TF-IDF (terms appearing in at least 3 comments) + **NMF** with *k* = 6 topics
(configurable 4–10). The top 8 terms of each topic are stored; CESO names each topic and assigns a concern category
(time, venue, materials, facilitators, relevance, organization, food, other).

**Step 4 — Activity-level features.** For each activity: `sentiment_mean`, `pct_positive`, `pct_negative`,
`n_comments` and `topic_0 … topic_5` (mean normalized topic weight of its comments).

**Step 5 — Feature integration.** Merged with the structured features in `common/features.py` (§9).

**When it runs:** when a participant saves feedback *with research consent*, a background job scores that comment;
IT can also run the full batch (sentiment + topic refit) from the IT page or `php artisan ml:analyze-feedback`.
Only consented or approved-import comments are ever analysed.

**Topics found in the synthetic comments (training run):**

| Topic | Top terms | Suggested concern category |
|---|---|---|
| 0 | materials, malinaw, salamat, useful, handouts, magpaliwanag, facilitator, maganda | materials |
| 1 | registration, assist, pag, maayos, disorganized, walang, magulo, pila | organization |
| 2 | venue, comfortable, clean, kulang, mainit, upuan, crowded, hot | venue |
| 3 | magturo, magaling, masaya, speakers, organized, tulong, napakalaking | facilitators |
| 4 | topic, life, daily, helpful, relevant, needs, planned, schedule | relevance |
| 5 | oras, sakto, nakakapagod, mas, mahaba, planned, schedule | time |

**Known limitation (shown on the Feedback Analysis page):** VADER is English-based and the Filipino lexicon is a
starter list. On the synthetic data the lexicon agrees with the generator's intended polarity **70.7%** of the time.
With real data the researcher hand-labels a sample of about 200 comments on the *Sentiment validation* panel, and the
page reports the agreement percentage.

---

## 9. Feature table

One row per activity. Built by **one** function used by both training and prediction, so the transformations are identical.

| Feature | Type | How it is computed |
|---|---|---|
| `program_type` | categorical (one-hot) | Activity record |
| `partner_community_type` | categorical | Activity record |
| `beneficiary_group` | categorical | Activity record |
| `previous_class` | categorical: HIGH / MODERATE / LOW / NONE | Final label (else latest prediction) of the previous run of the same program at the same institution |
| `is_repeat` | 0/1 | The program ran before |
| `attendance_rate` | 0–1 | actual ÷ target participants |
| `log_participants` | number | ln(1 + actual participants) |
| `response_rate` | 0–1 | evaluation responses ÷ actual participants |
| `rating_scaled` | 0–1 | (mean rating − 1) ÷ (scale max − 1) — **harmonizes 1–4 and 1–5 scales across schools** |
| `satisfaction_scaled` | 0–1 | Same formula for satisfaction |
| `sentiment_mean`, `pct_positive`, `pct_negative`, `n_comments` | numbers | NLP step 4 |
| `topic_0 … topic_5` | 0–1 | NLP step 4 |

Preprocessing inside each model pipeline: median imputation + standardization for numeric features; one-hot encoding
(unknown categories ignored) for categorical features. For activities created in the system, participants come from the
participant list, ratings from the feedback forms (1–5), and `satisfaction_scaled` equals `rating_scaled` because the
form asks one rating question.

### Leakage rules (enforced by an automated test)

These are **never** model inputs: `objectives_achieved`, rater scores, the label itself, institution code, activity
code, dates, titles and user ids. Objectives achieved and the rubric are *label evidence*; using them as inputs would
make the model relearn its own label — the circularity the panel warned about. If any model scores a holdout macro-F1
above 0.97, `train.py` writes a "possible leakage" warning that the dashboard displays in red.

---

## 10. Labeling

**This is how historical activities become labeled training examples.** The procedure is fixed before training and
applied to every activity in the same way.

### Rubric v1

Each criterion is scored 1–4 from the activity's narrative or terminal report and documents:

| Criterion | 1 | 4 |
|---|---|---|
| Objectives achieved | None met | All met, with evidence |
| Beneficiary outcomes | No evidence of benefit | Clear documented benefit (skills, outputs, follow-up requests) |
| Implementation quality | Major deviations from plan | Delivered as planned (schedule, resources, partners) |
| Sustainability | No continuation | Partner commits to continue / follow-up scheduled |

Total 4–16 → **HIGH 13–16 · MODERATE 9–12 · LOW 4–8.** Stored with `rubric_version = v1`.
The rubric is a proposal; it must be content-validated by experts before real use.

### Workflow

1. A completed activity appears in the CESO **Labeling queue**.
2. Two different CESO users rate it independently. A rater cannot see the other rating until both have submitted.
   Raters see the record, objectives, narrative and documents — **not** the ML prediction, to avoid anchoring.
3. Same class from both → final label with method **agreement**.
   Different classes → the activity moves to **Disagreements**, where a consensus decision is recorded (method **consensus**, with who decided).
4. The page shows **Cohen's kappa** between rater 1 and rater 2 with the Landis & Koch reading
   (0.41–0.60 moderate, 0.61–0.80 substantial, > 0.80 almost perfect).
   Synthetic data: **κ = 0.69 (substantial)** over 520 double-rated activities.

---

## 11. How the machine learning works

### 11.1 CRISP-DM phases (shown as a stepper on the ML Results page)

| Phase | What 4CESO does |
|---|---|
| Business understanding | Target = effectiveness class; purpose = decision support for the coordinator |
| Data understanding | Number of activities, class distribution, missing values, comments per activity, rater κ |
| Data preparation | Anonymized export, rating-scale harmonization, NLP features, one-hot encoding, scaling |
| Modeling | Four algorithms, nested cross-validation with hyperparameter grids |
| Evaluation | CV comparison, statistical tests, holdout test, ablation, leave-one-institution-out, learning curve |
| Deployment | Best model refit and saved; IT activates it; predictions appear on the dashboards |

### 11.2 Training steps (`ml/train.py`, fixed random seed 42)

1. **Load and check.** Refuse to train if any class has fewer than `ML_MIN_LABELS_PER_CLASS` (default 10) labeled
   activities, or if synthetic and real records are mixed without permission.
2. **Stratified 80/20 split** into a training set and a **holdout test set**. The holdout is used only in step 6.
3. **Fit the topic model on training comments only**; transform the holdout comments with it.
   (Topics are fitted once on the 80%, not per fold — a documented minor simplification.)
4. **Model comparison on the 80%** with **nested cross-validation**: `RepeatedStratifiedKFold(5 splits × 5 repeats)`
   = **25 outer folds**; inside each, `GridSearchCV` with 3-fold stratified CV, scoring macro-F1, tunes the
   hyperparameters. Each model is a pipeline of preprocessing + classifier.

   | Algorithm | Estimator | Hyperparameter grid |
   |---|---|---|
   | Random Forest | `RandomForestClassifier(class_weight="balanced")` | trees 200/400; max depth none/10; min samples per leaf 1/3 |
   | SVM | `SVC(kernel="rbf", class_weight="balanced", probability=True)` | C 0.1/1/10; gamma scale/0.01/0.1 |
   | Naïve Bayes | `GaussianNB()` | var_smoothing 1e-9/1e-8/1e-7 |
   | KNN | `KNeighborsClassifier()` | neighbors 5/7/11/15; weights uniform/distance |

   Recorded per fold: accuracy, macro precision, macro recall, macro-F1, recall per class, fit and prediction time.
5. **Statistical comparison.** Friedman test on the four 25-fold macro-F1 vectors; if p < 0.05, Wilcoxon signed-rank
   tests (best vs each other) with Holm correction. Because CV folds share data, p-values are indicative.
6. **Holdout test.** Each algorithm is re-tuned on the full 80% and evaluated **once** on the 20%: confusion matrix
   (rows = actual, columns = predicted) and per-class report. **These holdout numbers are the final reported results.**
7. **Ablation** for the best algorithm: macro-F1 with structured features only, NLP features only, and combined.
8. **Leave-one-institution-out** (when at least 2 schools have all 3 classes): train on all schools but one, test on it.
9. **Learning curve:** 20/40/60/80/100% of the training set, 5-fold CV. Flattening = enough data; still rising = a limitation.
10. **Feature contribution (optional XAI):** permutation importance on the holdout set (macro-F1, 10 repeats), top 15.
11. **Deployment artifact:** the best pipeline is refit on 100% of the labeled data and saved as `model.joblib` with
    `meta.json` (algorithm, version, classes, feature list, scikit-learn version, dataset SHA-256, training time, seed).
12. Everything is written to `results.json`, which Laravel imports.

### 11.3 Metrics

| Metric | Why it is reported |
|---|---|
| **Macro-F1** (primary) | Classes are imbalanced and each class matters equally; it balances precision and recall across HIGH, MODERATE and LOW |
| Macro precision | Of the activities predicted as a class, how many truly are |
| Macro recall | Of the activities truly in a class, how many were found |
| **Recall on LOW** | Missing a program that requires intervention is the costliest error for the coordinator |
| Accuracy | Reported for completeness, never used alone |
| Confusion matrix | Shows exactly which classes are confused |

---

## 12. Choosing the best model

The "best model" is **never hard-coded**. It is computed from each run's numbers by these rules, applied in order:

1. **Highest mean CV macro-F1.**
2. If the best and the runner-up are **not significantly different** (Holm-adjusted Wilcoxon p ≥ 0.05):
   choose the one with the higher mean **recall on LOW**.
3. Still tied (difference < 0.01): the **lower standard deviation** of macro-F1 (more stable).
4. Still tied: the **faster prediction**.

The "why" text is generated from the actual numbers (templates such as *"Recall on LOW: {r} — {k} of {n} LOW
activities in the holdout set were identified"*), and every other model gets a data-driven bullet explaining why it
ranked lower. Changing the data changes the reasons. Each model also has a fixed note from the manuscript's rationale:

- **Random Forest:** an ensemble of decision trees that handles many mixed predictors and non-linear relationships, and is robust to noise.
- **SVM:** a boundary-based classifier that contrasts with tree methods and works in high-dimensional feature spaces.
- **Naïve Bayes:** a simple probabilistic baseline that assumes independent features; fast and interpretable.
- **KNN:** a similarity-based baseline that classifies by the nearest past activities; sensitive to scaling and irrelevant features.

---

## 13. Results on the synthetic demonstration data

> **Demonstration results — synthetic data, not real outreach records.** These numbers show that the pipeline works
> and is honest; they are not findings about real CESO programs.
> Run `a31e8974`, seed 42, 520 activities (416 train / 104 holdout), 6,284 comments, 6 minutes on a laptop.

### 13.1 Model comparison

| Rank | Algorithm | CV Accuracy | CV Precision (macro) | CV Recall (macro) | CV **F1 (macro)** | CV LOW recall | **Holdout F1** | Holdout accuracy |
|---|---|---|---|---|---|---|---|---|
| 1 | **Random Forest** | 0.715 ± 0.052 | 0.697 ± 0.058 | 0.697 ± 0.058 | **0.693 ± 0.058** | 0.70 | **0.721** | 0.721 |
| 2 | SVM | 0.705 ± 0.050 | 0.686 ± 0.058 | 0.682 ± 0.056 | 0.679 ± 0.057 | 0.66 | 0.694 | 0.702 |
| 3 | Naïve Bayes | 0.690 ± 0.056 | 0.662 ± 0.065 | 0.662 ± 0.060 | 0.659 ± 0.063 | 0.64 | 0.670 | 0.692 |
| 4 | KNN | 0.688 ± 0.037 | 0.660 ± 0.047 | 0.647 ± 0.040 | 0.648 ± 0.042 | 0.57 | 0.688 | 0.712 |

Tuned hyperparameters: RF 400 trees, max depth 10, min 3 per leaf; SVM C = 0.1, gamma = scale; NB var_smoothing = 1e-9; KNN 15 neighbors, uniform.

### 13.2 Statistical tests

- Friedman χ² = 13.77, **p = 0.0032** → the four models do not perform equally.
- Wilcoxon (Holm-adjusted): RF vs SVM p = 0.137 (not significant); RF vs Naïve Bayes p = 0.0026; RF vs KNN p = 0.0013 (significant).

### 13.3 Selected model and the generated reasons

**Random Forest**, by rule 2 (statistical tie with SVM, broken by higher recall on LOW):

- Mean macro-F1 across 25 cross-validation folds: 0.69 ± 0.06 (SVM: 0.68).
- The top two models are statistically tied: the four models differ (Friedman p = 0.00323), but the top two are not significantly different (Holm-adjusted Wilcoxon p = 0.14); the tie was broken by the higher recall on LOW.
- Recall on LOW: 0.75 — 18 of 24 LOW activities in the holdout set were identified.
- Holdout test macro-F1: 0.72; accuracy 0.72.
- Most influential features: satisfaction_scaled, sentiment_mean, pct_positive.

Random Forest holdout per class: HIGH P 0.88 / R 0.73 / F1 0.80 (n = 48) · MODERATE 0.54 / 0.69 / 0.60 (n = 32) · LOW 0.78 / 0.75 / 0.77 (n = 24).

Confusion matrix (rows actual, columns predicted; HIGH, MODERATE, LOW): `[35 13 0] [5 22 5] [0 6 18]` — total 104.
No HIGH activity was predicted LOW and no LOW activity was predicted HIGH; errors are between neighbouring classes.

### 13.4 Ablation — does NLP help?

| Feature set (Random Forest) | Macro-F1 (25-fold CV) |
|---|---|
| Structured features only | 0.649 ± 0.046 |
| NLP features only | 0.623 ± 0.056 |
| **Combined** | **0.695 ± 0.053** |

Adding the NLP features raised macro-F1 by **+0.05** over structured features alone. This is the evidence that the
NLP outputs are genuine model inputs, not just descriptive charts.

### 13.5 Generalization and data adequacy

- **Leave-one-institution-out** macro-F1: SCH-A 0.69 · SCH-B 0.70 · SCH-C 0.63 (the 1–4 scale school) · SCH-D 0.74.
- **Learning curve:** 66 → 332 training activities: 0.69, 0.67, 0.70, 0.69, 0.70 — **flattening**, so 400+ labeled
  activities are adequate for this model on data of this kind.
- **Permutation importance (top 5):** satisfaction_scaled, sentiment_mean, pct_positive, attendance_rate, pct_negative.
- No leakage warning (all holdout macro-F1 ≤ 0.97).

---

## 14. Predictions and decision support

### 14.1 Predictions

- IT activates **one** saved model at a time (audit-logged). Activation verifies the model file's SHA-256.
- CESO clicks **Classify activities** (or IT runs `php artisan ml:predict`). The system exports features for completed
  activities that have no final label and runs `predict.py`, which:
  - verifies the artifact hash again before loading it;
  - refuses to predict if the feature set differs from training;
  - returns the class, probabilities for HIGH/MODERATE/LOW, and (with XAI on) the **top 3 factors** —
    the change in the predicted-class probability when each feature is set to its typical training value.
- The activity page (CESO only) shows the predicted class, probability bars, top factors, the disclaimer, and — when a
  final label exists — actual vs predicted.

### 14.2 Rule-based ML Insights (replaces the former LLM panel)

Every item is a deterministic rule over stored data; there are no network calls and each rule has a unit test.

| Section | Rule |
|---|---|
| Executive summary | "{n} activities analysed; {h}% HIGH, {m}% MODERATE, {l}% LOW. Average sentiment {s}. Active model: {algorithm} (macro-F1 {f1})." |
| Alerts | Activities labeled or predicted LOW in the last 90 days; a concern category whose negative share rose ≥ 10 points vs the previous quarter; activities with evaluation response rate < 30% (data quality) |
| Highlights | Program types with the highest HIGH rate (minimum 5 activities); quarter-over-quarter improvement in average sentiment |
| Recurring concerns | Concern categories ranked by share of negative comments |
| Recommendations | For each LOW/MODERATE activity, its most negative concern → fixed suggestion: time → "Review session length and start time"; venue → "Check venue capacity and ventilation"; materials → "Prepare materials for 110% of target participants"; facilitators → "Brief or coach facilitators; use local language"; relevance → "Validate topic with the partner community before planning"; organization → "Assign registration and assistance staff" |
| Next steps | Completed activities needing labels; new labels since the last training (retrain recommended); unnamed NLP topics |

Recommendations are **suggestions** for the coordinator, never automatic actions.

---

## 15. Dashboards and pages

### 15.1 CESO dashboard (`/ceso/dashboard`)

Existing quick statistics, project/activity overviews and recent lists, plus: the **ML Insights** panel (§14.2), a
class-distribution donut (final labels / predictions toggle), the "Activities needing intervention" table, a
participation trend (participants and attendance rate by month), sentiment by month (stacked bars) and top recurring
concerns.

### 15.2 ML Results (`/ceso/ml`, CESO and IT) — "which models are best and why"

1. Synthetic banner, run picker, decision-support disclaimer
2. CRISP-DM stepper
3. Data summary cards (n, train/holdout, class distribution, κ, features)
4. Best-model card with the computed reasons and "why the others ranked lower"
5. Comparison table (CV mean ± SD, LOW recall, holdout F1, fit time; best row highlighted, best value per column bold)
6. Grouped bar chart of the four metrics with SD error bars
7. Strip chart of the 25 fold macro-F1 values per model
8. Statistical test panel with a plain-language reading
9. Four confusion-matrix heatmaps (tooltip = row %)
10. Per-class precision/recall/F1 of the best model
11. Ablation chart with a one-sentence reading
12. Leave-one-institution-out chart
13. Learning curve with SD band and reading
14. Feature contribution, labeled "Explainability (optional)"
15. Algorithm notes
16. NLP topics table (CESO can name and categorize)
17. Downloads: `results.json`, comparison CSV, anonymized dataset CSV; PNG export button on every chart

### 15.3 Other pages

| Page | Role | Content |
|---|---|---|
| `/ceso/ml/predictions` | CESO | Filterable table: activity, program type, predicted class, probabilities, final label, match ✓/✗; **Classify activities** button |
| `/ceso/labeling` | CESO | Queue / My ratings / Disagreements, rubric form, κ cards |
| `/ceso/feedback-analysis` | CESO | Sentiment by program type, lowest-sentiment activities, topic browser, anonymized comment list, sentiment validation |
| `/it/ml` | IT | Python health, data status, synthetic load/purge, CSV import with preview, analyze feedback, train (5-second status polling), runs history with logs, activate, delete |
| `/` (public) | Everyone | Redesigned landing page (below) |

### 15.4 Public landing page — what is safe to show

The landing page has a dark hero carousel (CMS images and captions), a yellow *Our Services* band, six program-area
circles with activity counts, a dark strip with totals, *About Us* with mission/vision and impact rings, two charts,
news and call to action, a contact form, and a dark footer with the privacy notice.

Only **aggregates over completed activities** are published:

| Shown publicly | Never shown publicly |
|---|---|
| Activities held, participants served, communities reached, number of programs | Effectiveness classes (HIGH/MODERATE/LOW), predictions, labels, rater scores |
| Activities per program area | Individual comments or their sentiment |
| Participants per academic year | Names, user ids, contact details of participants |
| Attendance rate, evaluation response rate, average satisfaction (harmonized 0–100%) | Per-activity results or rankings |

Synthetic records are excluded from public figures unless `ML_PUBLIC_DEMO_STATS=true` (for demonstrations), in which
case the page displays the synthetic-data banner.

---

## 16. Security, privacy and CIA

The design follows the **Data Privacy Act of 2012 (RA 10173)** principles of transparency, legitimate purpose and
proportionality, and the Confidentiality–Integrity–Availability triad.

| Control | Implementation |
|---|---|
| **Confidentiality** | Exports to Python contain no names, e-mails, user ids, titles, dates or IP addresses (activities are "A{id}"); comments pass a PII-stripping filter before export; ML files live in `storage/app/ml`, which is never publicly linked; ML pages require login + role + gate; comments are shown without authors; no ML classes on public pages |
| **Integrity** | SHA-256 of every export (computed in PHP and Python and compared) and of every model file (checked at activation and before each prediction); models load only from `storage/app/ml/models` files written by `train.py` (uploaded model files are never accepted, because loading a pickle can execute code); CSV header whitelist and row validation; audit log of imports, training, activation, labeling, consensus, purge, downloads and topic edits |
| **Availability** | Training, NLP and predictions run as queued jobs with timeouts; dashboards read stored results and keep working if Python is down; `ml:health` and an IT health card; back up the database and `storage/app/ml` |
| **Consent and purpose** | An optional research-consent checkbox (unchecked by default) on every feedback form; only consented or approved-import comments enter NLP/ML; privacy notice in the landing-page footer (editable CMS key `privacy_notice`) |
| **Process safety** | Python is called with array arguments only (no shell strings); arguments contain only app-generated UUIDs, paths and numbers |
| **Retention** | `ml:cleanup` runs daily and deletes exports older than `ML_RETENTION_DAYS` (default 30) |
| **Hardening** | The legacy `/setup` and `/create-test-table` schema endpoints are restricted to IT |

---

## 17. Novelty and contributions

The individual techniques (VADER, TF-IDF/NMF, Random Forest, SVM, Naïve Bayes, KNN) are established. The contribution
of 4CESO is how they are **combined, validated and governed for higher-education community outreach**, a domain
whose evaluation is usually descriptive (attendance counts and satisfaction means):

1. **NLP outputs as model inputs, with proof.** Lexicon sentiment and topic weights from participant comments are
   features of the effectiveness classifier, and the built-in ablation quantifies their contribution
   (structured-only 0.65 → combined 0.70 macro-F1 on the demonstration data).
2. **Bilingual (English/Taglish) lexicon sentiment** — VADER extended with a Filipino lexicon, with an in-app
   validation workflow that measures lexicon accuracy against human tags instead of assuming it.
3. **A defined, auditable path from records to ground truth.** Rubric-based labeling by two independent raters,
   blinded to each other and to the model, with consensus and Cohen's κ — answering *how historical data become
   labeled training instances*.
4. **Leakage-aware design.** Label evidence (objectives achieved, rubric scores) is structurally excluded from the
   features and guarded by an automated test, plus a run-time warning for suspiciously high scores.
5. **Cross-institution harmonization and transfer test.** Rating scales of different schools (1–4 vs 1–5) are mapped
   to a common 0–1 scale, and leave-one-institution-out evaluation measures how the model transfers to a new school.
6. **Rigorous, reproducible model comparison.** Nested repeated stratified CV, an untouched holdout, Friedman and
   Holm-corrected Wilcoxon tests, learning curve and fixed seeds, with the dataset hash stored for every run.
7. **Computed, explainable model selection.** The best model and the reasons for choosing it — including a
   cost-sensitive tie-break favoring recall on programs that require intervention — are generated from each run's
   numbers rather than asserted.
8. **Decision support, not automation.** Predictions feed transparent, rule-based alerts and recommendations mapped
   from named concern categories; every ML page states that decisions stay with the coordinator.
9. **Privacy by design** under RA 10173: opt-in research consent, anonymized exports, integrity-checked models,
   aggregate-only public reporting and an audit trail.
10. **No dependency on commercial AI APIs.** All analysis runs locally with open-source libraries, making the system
    affordable for a university office and its results reproducible.

---

## 18. Testing and acceptance criteria

### 18.1 Automated tests

| Suite | Count | Covers |
|---|---|---|
| PHPUnit (Laravel) | 40 tests | 403 for Community on every ML/labeling/IT route; role separation; empty states; two-rater agreement, consensus, blinding, rubric validation; results import; computed reasons follow the data; leakage warning display; downloads; tampered-model refusal; each InsightService rule; synthetic import/purge counts and κ; CSV validation errors; import preview; export anonymization and previous-class; opt-in consent; public page shows aggregates only; no LLM references |
| pytest (Python) | 13 tests | Rating-scale harmonization; forbidden features; train/predict feature identity; PII stripping and stop words; lexicon labels; results.json schema; confusion matrices sum to holdout size; refusal for tiny classes and mixed data; prediction output; integrity check |

These were the Phase 1 counts. The current counts, including all Phase 2 tests, are in the test-run record (§22.6).

### 18.2 Acceptance criteria (CLAUDE.md §20)

| Criterion | Status |
|---|---|
| Fresh install with `migrate --seed` and synthetic data → 520 activities, labels, ~6,300 comments | ✅ 520 activities, 520 labels, 6,284 comments |
| `ml:analyze-feedback` fills sentiments for every consented comment | ✅ 6,284 analysed |
| `ml:train --synthetic` under 15 minutes; four models; RF macro-F1 0.65–0.75, not ≥ 0.97 | ✅ ~6 minutes; RF CV 0.69, holdout 0.72 |
| Best-model card shows computed reasons; changing the data changes them | ✅ (tested) |
| Ablation shows combined > structured-only | ✅ 0.695 vs 0.649 |
| Confusion matrices sum to the holdout size; κ ≈ 0.69 displayed | ✅ 104; κ = 0.69 |
| Predictions for unlabeled completed activities; disclaimer visible | ✅ |
| Community users cannot open `/ceso/ml*`, `/ceso/labeling*`, `/it/*` (403) | ✅ (tested) |
| No `openai` string in app, config, resources, routes, tests; existing tests pass | ✅ (tested) |
| Public pages show no ML classes and no individual comments | ✅ (tested) |
| Each chart can be exported as PNG | ✅ |

---

## 19. Limitations and open decisions

### Limitations

- **Demonstration results are synthetic.** Real performance must be established with real, rubric-labeled records.
- **Lexicon sentiment** is English-based with a starter Filipino lexicon (≈ 71% agreement on synthetic data); it misses
  sarcasm and context. Report the hand-labeled agreement on real comments. Lexicon v2 neutralises the politeness
  marker "po", which VADER's English lexicon scores as negative slang.
- **Topic fitting** is done once on the training 80% rather than inside every CV fold.
- **CV p-values are indicative**, because folds share training data.
- **MODERATE is the hardest class** (holdout F1 ≈ 0.60): it sits between the other two and is confused with both.
- **System-native activities** have a single rating question, so satisfaction equals rating for them.
- **Predictions for labeled activities** (optional comparison mode) are in-sample and optimistic; the holdout results are the evaluation.
- **Labels depend on the rubric**, which still needs expert content validation.

### Open decisions for the researcher (CLAUDE.md §21 — not built)

1. **Early forecast for planned programs** (requested by Dr. J. Esquivel): **built in Phase 2** (§22.3, A3) as a
   separate pre-activity model, shown as "Early forecast — exploratory, low confidence".
2. **Expert validation of rubric v1** (criteria and thresholds): content validity (I-CVI, S-CVI/Ave) is computed by the
   researcher in a spreadsheet; the app supports the expert labeling study (§22.4, B3).
3. **Label wording:** manuscript §4.4.4 still says "High/Moderate/Low Engagement".
4. **Management role** (read-only dashboards for administrators).
5. **Institution list and codes** for real data.
6. **XAI on or off** for the final defense (`ML_ENABLE_XAI`, currently on).

---

## 20. Traceability to the panel comments

| Panel comment | Where it is answered |
|---|---|
| Define the target variable and labels (all panelists) | §1 classes; §10 labeling; data summary on the ML Results page |
| How NLP feeds ML (Castro) | §8 steps 4–5; §9; ablation §13.4 |
| Justify the algorithms (Castro, Yap) | §12 algorithm notes + computed comparison §13 |
| Precision/Recall/F1, not accuracy alone (Castro) | §11.3; macro-F1 is the primary selection rule |
| ML validation separate from ISO 25010 / TAM (Castro) | The ML Results page covers ML only; ISO/TAM are questionnaires outside the app |
| Dataset size / sample sufficiency (J. Esquivel, Yap) | Learning curve §13.5; class-minimum guard; historical import |
| Four capabilities: repository, sentiment, prediction, dashboard (J. Esquivel) | Modules 9–15 (§4.2) |
| Dataset description and sample data (Aviles) | §7; data summary; anonymized dataset CSV download |
| Role of ML, NLP, XAI (Aviles) | §8 NLP, §11 ML, optional XAI (§11.2 step 10, §14.1) |
| Decision support, not automation (Yap, Castro) | Disclaimer on every ML page; §14.2 recommendations are suggestions only |

---

## 21. Running and operating the system

### Start (Windows, this installation)

Double-click **`run-web.bat`** (website at http://127.0.0.1:8000) and **`run-queue.bat`** (background worker).
Keep both windows open. Demo accounts: CESO `ceso@test.com` / `cesoPass123`; IT `itadmin@test.com` / `password123`;
Community `community@test.com` / `password1234`.

### Typical workflow

| Step | Who | Where |
|---|---|---|
| 1. Import historical records (or load the synthetic demo) | IT | `/it/ml` |
| 2. Analyze feedback | IT | `/it/ml` → Analyze feedback |
| 3. Name topics and assign concern categories | CESO | `/ceso/feedback-analysis` |
| 4. Label completed activities (two raters) | CESO | `/ceso/labeling` |
| 5. Train and compare models | IT | `/it/ml` → Train |
| 6. Review results and activate the best model | IT | `/ceso/ml`, then `/it/ml` → Activate |
| 7. Classify activities | CESO | `/ceso/ml/predictions` |
| 8. Act on insights | CESO | `/ceso/dashboard` |

### Commands

| Command | Purpose |
|---|---|
| `php artisan ml:health` | Check Python and libraries |
| `php artisan ml:import-synthetic` / `ml:purge-synthetic` | Load / remove the synthetic demo |
| `php artisan ml:import activities.csv comments.csv` | Import historical records |
| `php artisan ml:analyze-feedback` | Sentiment + topics for all consented comments |
| `php artisan ml:export {run?}` | Write the anonymized feature-input export |
| `php artisan ml:train [--synthetic] [--allow-mixed]` | Train and compare the four models |
| `php artisan ml:predict [--include-labeled]` | Classify completed activities with the active model |
| `php artisan ml:cleanup` | Delete exports older than the retention period (scheduled daily) |
| `php artisan ml:train --synthetic --task=forecast` | Train the early-forecast (pre-activity) model (§22.3) |
| `php artisan ml:forecast-sweep` | Record missed forecasts for pilot activities that started without one (scheduled) |
| `php artisan ml:sensitivity [--seeds=42-46]` | Sensitivity analysis on the synthetic generator (§22.5) |
| `php artisan ml:make-profiles [--force]` | Build the 45 expert validation profiles from the holdout set (§22.4) |
| `php artisan ml:evaluate-pilot` | External validation on completed, two-rater-labeled pilot activities (§22.4) |
| `php artisan ml:test-report` | Run PHPUnit and pytest and write the test-run record (development copy only) |
| `php artisan access:recover [--link]` | Restore an IT recovery account when nobody can log in |

### Configuration (`.env`)

| Key | Default | Meaning |
|---|---|---|
| `ML_PYTHON_BIN` | `ml/.venv/bin/python` (Windows: `ml\.venv\Scripts\python.exe`) | Python interpreter |
| `ML_PATH` | `ml` | Python scripts folder |
| `ML_TIMEOUT` | 900 | Seconds before a Python process is stopped |
| `ML_INSTITUTION_CODE` | SCH-A | Default institution for new activities |
| `ML_ALLOW_SYNTHETIC` | true (false in production) | Allow synthetic demo data |
| `ML_MIN_LABELS_PER_CLASS` | 10 | Minimum labels per class before training |
| `ML_ENABLE_XAI` | true | Feature importance and top factors |
| `ML_RETENTION_DAYS` | 30 | Export retention |
| `ML_PUBLIC_DEMO_STATS` | false | Show synthetic aggregates on the landing page (with banner) |
| `DB_QUEUE_RETRY_AFTER` | 1200 | Must exceed `ML_TIMEOUT` so long jobs are not retried |
| `ML_PILOT_MODE` | true | Partner scoping, public QR feedback, forecasts on registration |
| `ML_PILOT_BLIND` | true | Hide forecasts and predictions of pilot activities from everyone except Researcher and IT |
| `ML_FEEDBACK_WINDOW_DAYS` | 14 | Public feedback form closes this many days after the activity |
| `ML_FEEDBACK_RATE_LIMIT` | 10 | Public form submissions per minute per client |
| `ML_PILOT_MIN_ACTIVITIES` | 15 | Pilot target; below it, external validation is descriptive only |
| `ML_ATTENDANCE_DUE_DAYS` / `ML_RATING_DUE_DAYS` | 3 / 7 | Reminder deadlines after the activity |
| `ML_ANNOTATION_SAMPLE` | 300 | Default size of a sentiment-annotation set |
| `ML_PILOT_BOOTSTRAP` | 2000 | Bootstrap resamples for the external-validation CIs |
| `ML_SENSITIVITY_TIMEOUT` | 3600 | Seconds allowed for `ml:sensitivity` |

Color palettes are defined in `config/themes.php` (default `black_yellow`). The site palette is the CMS key `site_theme`; a user's personal choice is `users.theme` (empty = site default).

### Backup

Back up the **database** and **`storage/app/ml`** together: saved models and their SHA-256 hashes are needed to keep
making predictions.

---

## 22. Phase 2 — pilot and validation

Phase 2 validates 4CESO with three partner higher-education institutions (coded **PHEI-1, PHEI-2, PHEI-3**; their
names appear only on the IT partner page). It answers the panel's main remaining concern — that the Phase 1
results come only from synthetic data — in two ways: a **live pilot** with real outreach activities (Part A), and
**validation and analysis features** that test the models and the NLP against human judgement and against controls
(Part B).

### 22.1 Pilot rules (enforced in code and covered by tests)

| Rule | What it means | How it is enforced |
|---|---|---|
| Pilot data is never training data | Pilot activities are used only to *evaluate* models | The training export excludes `data_source = pilot`; the external-validation module never refits a model |
| Locked forecasts are immutable | The early forecast made at registration cannot be changed | `MlForecast` throws and writes an audit entry on any update or delete; no route changes forecasts |
| Research use needs consent **and** age 18+ | Only comments with both checkboxes ticked enter NLP, ML, annotation or exports | `researchEligible()` scope used by every export and sample |
| Partner isolation | A partner user sees only their own institution, never synthetic data, never ML pages | Global Eloquent scope + `host` middleware; tests prove cross-institution 404s |
| Blinding | Forecasts and predictions of pilot activities are hidden from coordinators and raters | `ML_PILOT_BLIND=true` until the pilot closes; raters never see forecasts, predictions or the other rater |

### 22.2 Pilot workflow (Pilot Protocol)

| Step | Who | Where |
|---|---|---|
| 1. Register an upcoming activity (before its start date) → an early forecast is made and **locked** | Partner coordinator | Activities → New activity |
| 2. Participants give feedback by QR code / link (no login) or on paper | Participants; coordinator encodes paper forms | `/f/{token}`; `/ceso/activities/{id}/qr`; `/ceso/activities/{id}/paper-feedback` |
| 3. Enter the attendance count within 3 days | Partner coordinator | Activity page → Attendance |
| 4. Two raters score the activity with rubric v1 within 7 days, blind | Two partner raters of the same institution | Rubric Rating |
| 5. Follow progress per institution | Researcher, IT (coordinators: own row) | `/research/pilot` |
| 6. Validate (Part B) and download the validation bundle | Researcher | `/research/...` pages below |

### 22.3 Part A — pilot features

| Item | Feature | Notes |
|---|---|---|
| A1 | Partner institutions and accounts (`/it/partners`) | IT creates coordinator and rater accounts linked to PHEI-1…3; every change audit-logged |
| A2 | Pilot activity registration | Scoped to the coordinator's institution; refused when the start date has passed; creates a feedback token |
| A3 | **Early forecast** (pre-activity model) | Uses only information available before the activity (program type, community, beneficiaries, target size, repeat, previous class and earlier runs' results, month). Trained with `ml:train --task=forecast` using the same four algorithms and protocol, beside majority-class and stratified-random baselines. Shown as "Early forecast — exploratory, low confidence". Locked at registration with a SHA-256 of its feature snapshot; marked *missed* if it could not be made before the start date |
| A4 | Public feedback form (QR / link) | No login; two consent checkboxes unchecked by default; closes 14 days after the activity; rate-limited, honeypot, no IP or user-agent stored; printable QR poster |
| A5 | Paper-form encoding | Coordinator enters paper forms with the ticked consent boxes; audit-logged |
| A6 | Attendance entry | Overrides the participant-table count in the features; reminder after 3 days |
| A7 | Pilot rubric rating | Queue limited to the rater's institution; blind; reminder after 7 days; consensus as in §10 |
| A8 | Pilot tracker (`/research/pilot`) | Registered, forecasts locked/missed, attendance, feedback (total / eligible), ratings, consensus, κ, program-type mix, progress toward 15 |
| A9 | Deployment hardening | HTTPS/HSTS, production settings, queue worker, scheduler, encrypted daily backups with a restore test, password policy, login throttling (`DEPLOYMENT.md`) |

### 22.4 Part B — validation and analysis features

| Item | Page / command | What it produces |
|---|---|---|
| **B1 External validation** | `/research/pilot/validation`, `ml:evaluate-pilot` | On completed, two-rater-labeled pilot activities: the active classifier vs the consensus label and the locked early forecast vs the consensus label — agreement, macro-F1, per-class recall, confusion matrix, **95% bootstrap CIs** (2,000 resamples, seed 42), and the gain over a majority-class baseline taken from the model's own training data. Rater Cohen's κ per institution and overall; counts and program types. Below 15 activities the page states "descriptive only — too few activities for stable estimates". Missing classifier predictions are made with the active model using research-eligible feedback only. JSON and CSV downloads |
| **B2 Sentiment annotation** | `/research/annotation` (manage), `/research/annotate` (annotators) | The researcher draws a seeded random sample of research-eligible pilot comments, stratified by institution (optionally topped up with synthetic comments, flagged and reported separately) and assigns two annotators. Each annotator labels comments positive/neutral/negative, blind to the other annotator and to the lexicon. A consensus screen resolves disagreements. Report: annotator Cohen's κ, and **lexicon vs human label** accuracy, macro-F1 and confusion matrix — separately for real and synthetic comments. This replaces the generator-only agreement figure (≈ 71%) with a real-data figure |
| **B3 Expert validation profiles** | `/research/profiles`, `ml:make-profiles` | 45 synthetic **holdout** activities (15 per simulated class, seed 42) turned into readable profile cards (printable, one per page) with no class, prediction or rater label shown; a CSV rating sheet per expert (E1–E3); validated import; report with Fleiss' κ among experts, expert consensus vs simulated label, and expert consensus vs model prediction. Because the profiles come from the holdout set, model-vs-expert results are **out-of-sample** |
| **B4 Sensitivity analysis** | ML Results section 18, `ml:sensitivity` | See §22.5 |
| **B5 Validation bundle** | `/research/pilot` → Download validation bundle | A dated ZIP with the latest classifier and forecast results, `sensitivity.json`, `pilot_results.json`, annotation and expert reports and the test-run record, plus `manifest.json` listing the SHA-256 and size of every file and anything still missing |
| **B6 Test-run record** | `ml:test-report` | Runs PHPUnit and pytest (on a development copy, never in production) and writes `test-report.json` with date, environment, versions and passed/failed/skipped per suite (§22.6) |

### 22.5 Sensitivity analysis results (synthetic generator, 5 seeds × 6 conditions)

Random Forest and SVM with the hyperparameters chosen in the main training run, seeds 42–46, n = 520 activities per
seed; macro-F1 mean over seeds (5-fold stratified CV). Chance = a stratified random classifier.

| Condition | What changes | RF structured-only | RF NLP-only | RF combined | RF NLP text only* | Chance |
|---|---|---|---|---|---|---|
| Standard | — | 0.65 | 0.63 | **0.69** | 0.62 | 0.33 |
| Null signal | Comments no longer depend on activity quality | 0.65 | 0.39 | **0.64** | 0.36 | 0.33 |
| Rater noise ×1.5 | Simulated raters disagree more (κ 0.53) | 0.63 | 0.62 | 0.67 | 0.61 | 0.32 |
| Rater noise ×2.0 | Simulated raters disagree more (κ 0.41) | 0.64 | 0.63 | 0.67 | 0.62 | 0.33 |
| Final labels flipped 10% | Ground truth randomly wrong for 10% | 0.58 | 0.58 | 0.62 | 0.57 | 0.33 |
| Final labels flipped 20% | Ground truth randomly wrong for 20% | 0.53 | 0.53 | 0.57 | 0.53 | 0.33 |

\* NLP text only = sentiment and topic features without the comment count.

SVM follows the same pattern (standard combined 0.68; null-signal NLP-only 0.32; combined with 20% flipped labels 0.51).

Readings (generated from the numbers by `ml/sensitivity.py`):
- **Standard:** combined features beat structured-only by about +0.05 macro-F1 — the NLP features add information.
- **Null signal:** when comments carry no information about quality, the comment *text* features fall to chance
  (0.36 vs 0.33) and combined ≈ structured-only (0.64 vs 0.65): **the pipeline does not manufacture value from
  the comments.** The small excess of NLP-only (0.39) comes from the comment count, which follows attendance.
- **Rater noise:** scores barely move, because the generator's final label is a consensus of the simulated raters.
- **Final-label noise:** scores fall steadily (0.69 → 0.62 → 0.57) as the ground truth gets noisier — the expected
  behaviour, and a reason why the two-rater rubric and κ matter.

### 22.6 Test-run record

`php artisan ml:test-report`, 8 December 2026, code commit `d394446` (all Phase 2 items built):

| Suite | Tests | Passed | Failed | Errors | Skipped | Time |
|---|---|---|---|---|---|---|
| PHPUnit (Laravel) | 150 | 150 | 0 | 0 | 0 | 152.5 s |
| pytest (Python) | 39 | 39 | 0 | 0 | 0 | 43.1 s |
| **Total** | **189** | **189** | 0 | 0 | 0 | 206.3 s |

Environment: PHP 8.5.0, Laravel 11.48.0, PHPUnit 11.5.55, Python 3.14.7 (in-memory SQLite test database).
Phase 2 tests cover partner scoping (cross-institution 404s, synthetic data invisible), forecast immutability and
"earlier activities only", public-form defaults and rate limits, consent + age eligibility, rater blinding, the
tracker counts, byte-identical generator defaults, the null-signal and label-noise controls, holdout predictions,
expert-profile blinding and import validation, annotation sampling and blinding, bootstrap CIs, and the bundle
manifest hashes. The full record is `storage/app/ml/test-report.json` (also inside the validation bundle).

### 22.7 Evaluation checklist for the final defense

1. IT trains the classifier and the early forecast on the synthetic data (`/it/ml` → Train; task *classify*, then
   *forecast*) and activates both. The new classifier run records its holdout predictions, which B3 needs.
2. `php artisan ml:sensitivity` (about 20 minutes) → ML Results section 18.
3. `php artisan ml:make-profiles` → print the cards from `/research/profiles`, send the rating sheets to E1–E3,
   import the returned sheets → Fleiss' κ and model-vs-expert results.
4. During the pilot: follow `/research/pilot`; create an annotation set at `/research/annotation` once comments
   arrive, and let the two annotators label them at `/research/annotate`.
5. After the pilot: `php artisan ml:evaluate-pilot` (or the button on `/research/pilot/validation`).
6. On a development copy: `php artisan ml:test-report`.
7. Download the validation bundle from `/research/pilot` and cite its manifest in the Results chapter.

### 22.8 Phase 2 limitations

- With 15 or fewer pilot activities, the external-validation figures are descriptive; the bootstrap CIs show how wide
  the uncertainty is.
- The early forecast is exploratory: on synthetic data it is only modestly above its baselines, because program quality
  does not persist strongly across runs.
- The expert profiles are synthetic activities; they test whether experts and the model read the same evidence the same
  way, not real-world performance.
- Sensitivity analysis tests the pipeline on the generator; it does not replace real data.
