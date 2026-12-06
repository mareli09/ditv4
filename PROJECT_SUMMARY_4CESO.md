# 4CESO — Implementation Summary

4CESO keeps every CESO feature (landing page/CMS, announcements, projects, activities, entry codes, participants,
feedback, role dashboards, auth) and replaces the former LLM integration with a machine-learning + NLP
decision-support module for the dissertation of Jenelyn M. Aranas (DIT, Angeles University Foundation).
See `PROJECT_SUMMARY.md` for the original CESO modules 1–8.

**Decision support only. Final decisions remain with the CESO Outreach Coordinator and authorized users.**

## What changed from CESO

| Area | CESO | 4CESO |
|---|---|---|
| AI | OpenAI (GPT-3.5 dashboard insights, GPT-4.1 sentiment) | Removed. `InsightService` (deterministic rules) + Python scikit-learn/VADER |
| Config | `OPENAI_API_KEY` | `ML_PYTHON_BIN`, `ML_PATH`, `ML_TIMEOUT`, `ML_INSTITUTION_CODE`, `ML_ALLOW_SYNTHETIC`, `ML_MIN_LABELS_PER_CLASS`, `ML_ENABLE_XAI`, `ML_RETENTION_DAYS` (`config/ml.php`) |
| Activities | event fields | + program (`project_id`), institution, college, program type, partner community type, beneficiary group, city, academic year, target participants, objectives achieved (label evidence only), data source, `is_synthetic` |
| Feedback | rating + comment | + opt-in research-consent checkbox; lexicon sentiment per consented comment |
| CESO dashboard | "AI insights" | "ML Insights" (same panel keys) + class donut, intervention table, participation trend, sentiment by month, recurring concerns |
| Roles | inline checks | `role:` middleware alias + gates `ml.view` (CESO, IT), `ml.label` (CESO), `ml.manage` (IT) |

## New modules

| # | Module | Pages / commands |
|---|---|---|
| 9 | Outreach record fields + historical import | activity forms; `/it/ml` CSV upload with validation preview; `ml:import` |
| 10 | NLP feedback analysis | `/ceso/feedback-analysis` (sentiment by program type, anonymized comments, topic browser + naming, sentiment validation); `ml:analyze-feedback` |
| 11 | Effectiveness labeling | `/ceso/labeling` (Queue / My ratings / Disagreements, rubric v1, two raters, consensus, Cohen's κ) |
| 12 | ML training & comparison | `/it/ml` train + 5 s status polling, run logs, delete; `ml:train` |
| 13 | Predictions | `/ceso/ml/predictions`, activity-detail prediction card; `ml:predict` |
| 14 | ML results dashboard | `/ceso/ml` — all 17 sections of CLAUDE.md §14.2, PNG export per chart, JSON/CSV/dataset downloads |
| 15 | Rule-based insights | `App\Services\InsightService` |

## Architecture

```
Laravel ── MlExportService (anonymized CSV: "A{id}", no names/titles/dates/user ids, PII-stripped comments)
   │          └─► storage/app/ml/runs/{run}/input/{activities,comments}.csv + manifest.json (κ, k, XAI)
   │  MlService: Process::path(ml)->timeout()->run([python, script, ...])   (array arguments only)
   ▼
ml/train.py ─► storage/app/ml/models/{run}/results.json, model.joblib, meta.json
   │
TrainingService::import ─► ml_runs, ml_model_results, ml_models (+ SHA-256), nlp_topic_sets/nlp_topics
PredictionService ─► verifies path + SHA-256 ─► ml/predict.py ─► ml_predictions
NlpAnalysisService ─► ml/nlp_analyze.py ─► feedback_sentiments, nlp_topics, activity_topic_weights
```

Jobs: `AnalyzeFeedbackSentimentJob` (on consented feedback save, or full batch), `TrainModelsJob`, `PredictActivitiesJob`.

### Python (`ml/`)

| File | Role |
|---|---|
| `common/nlp.py` | PII stripping, light vs full cleaning, English + Filipino stop words, VADER + `lexicon/tl_lexicon.tsv`, TF-IDF (min_df=3) + NMF topics |
| `common/features.py` | the single feature builder for train and predict; leakage guard (`FORBIDDEN_FEATURES`); rating-scale harmonization |
| `train.py` | CLAUDE.md §10 steps 1–12; selection rules §11; writes `results.json` |
| `predict.py` | verifies artifact SHA-256, refuses feature-set mismatch, per-activity top factors (occlusion) |
| `nlp_analyze.py`, `healthcheck.py` | per-comment sentiment + analysis topics; versions as JSON |
| `generate_synthetic.py`, `prototype_check.py`, `data/`, `lexicon/` | provided kit (unchanged) |
| `tests/` | pytest: harmonization, leakage guard, train/predict feature identity, results schema, class-minimum and mixed-data refusals, integrity check |

### Feature table

Structured: `program_type`, `partner_community_type`, `beneficiary_group`, `previous_class` (one-hot), `is_repeat`,
`attendance_rate`, `log_participants`, `response_rate`, `rating_scaled`, `satisfaction_scaled`.
NLP: `sentiment_mean`, `pct_positive`, `pct_negative`, `n_comments`, `topic_0…topic_5`.
Never used: `objectives_achieved`, rater scores, the label, institution code, activity code, dates, titles, user ids.

Implementation notes:
- Numeric features are median-imputed before scaling (real records can have a missing target or rating).
- System-native activities have only one rating question, so `satisfaction_scaled` equals `rating_scaled` for them.
- `previous_class` = final label (else latest prediction) of the previous run of the same program at the same
  institution, ordered by academic year, start date and id.
- Topics are fitted once on the training 80% (not per fold) — a documented minor simplification.
- `SVC(probability=True)` is deprecated in scikit-learn 1.9 (removal in 1.11); `requirements.txt` pins `<1.11`.

## Data model (new migrations `2026_11_01_*`)

`activities` (+ outreach fields, `activity_code` for imported codes), `activity_feedback` (+ `consent_research`, `is_synthetic`),
`activity_evaluation_summaries`, `feedback_sentiments` (+ dominant `nlp_topic_id`), `sentiment_validations`
(manual tags and synthetic generator polarity), `nlp_topic_sets`, `nlp_topics`, `activity_topic_weights`,
`activity_label_ratings`, `activity_labels`, `ml_runs` (+ `allow_mixed`), `ml_model_results`, `ml_models`, `ml_predictions`, `audit_logs`.

## Synthetic demonstration results (seed 42, verified on this build)

| | |
|---|---|
| Records | 520 activities, 6,284 comments, 4 schools (SCH-C on a 1–4 scale) |
| Rater agreement | Cohen's κ = 0.69 (substantial) |
| Lexicon vs generator polarity | 71% agreement |
| CV macro-F1 (25 folds) | RF ≈ 0.70, SVM ≈ 0.68–0.70, KNN ≈ 0.64–0.69, NB ≈ 0.66; Friedman p < 0.01 |
| Selection | Random Forest; RF and SVM not significantly different (Holm p > 0.05), tie broken by higher LOW recall |
| Ablation (RF) | structured-only ≈ 0.64–0.65 → combined ≈ 0.70–0.71 |
| Runtime | 4–7 minutes on a laptop |

The best model and every reason are computed from each run's numbers; real data may favor another algorithm.

## Security, privacy (RA 10173) and CIA

- Confidentiality: anonymized exports; comments shown without authors; ML pages behind login + role + gate;
  `storage/app/ml` is not publicly linked; public pages show aggregate counts only (synthetic records excluded).
- Integrity: dataset SHA-256 computed in PHP and Python (stored per run); model SHA-256 checked before activation and
  before every prediction (PHP and Python); models load only from `storage/app/ml/models`; CSV header whitelist and
  row validation; audit log for import, train, activate, label, consensus, purge, download, topic edits.
- Availability: queued jobs with timeouts; dashboards read stored results; `ml:health` + IT health card.
- Consent: unchecked research-consent checkbox on every feedback form; privacy notice in the footer (CMS key `privacy_notice`).
- Retention: `ml:cleanup` (daily) removes exports older than `ML_RETENTION_DAYS`.
- Existing `/setup` and `/create-test-table` schema endpoints are now restricted to IT.

## Open decisions (CLAUDE.md §21) — not built, waiting for the researcher

1. Planned-activity "early forecast" model. 2. Expert validation of rubric v1. 3. Label wording in manuscript §4.4.4.
4. Management read-only role. 5. Institution list and codes for real data. 6. XAI on/off for the defense (`ML_ENABLE_XAI`, currently on).

## Traceability to the panel comments

| Panel comment | Where |
|---|---|
| Target variable and labels | `config/ml.php` classes; Labeling module; data summary on `/ceso/ml` |
| How NLP feeds ML (Castro) | `common/features.py`; ablation chart |
| Justify algorithms (Castro, Yap) | algorithm notes + computed comparison and reasons |
| P/R/F1 not accuracy alone (Castro) | macro-F1 selection rule; comparison table; per-class table |
| ML validation separate from ISO 25010 / TAM | `/ceso/ml` covers ML only |
| Dataset adequacy (J. Esquivel, Yap) | learning curve; class-minimum guard; historical import |
| Repository, sentiment, prediction, dashboard | modules 9–15 |
| Dataset description and sample data (Aviles) | data summary; anonymized dataset CSV download |
| Role of ML, NLP, XAI (Aviles) | NLP pipeline, training protocol, optional permutation importance + per-activity top factors |
| Decision support, not automation | disclaimer on every ML page; recommendations are suggestions only |
