"""
4CESO model training and comparison (CRISP-DM modeling + evaluation + deployment). CLAUDE.md §10-11.

  python ml/train.py --input DIR --out DIR --seed 42 [--synthetic] [--allow-mixed] [--run-id UUID]
                     [--min-per-class 10] [--k 6] [--no-xai] [--quick] [--task classify|forecast]

--task forecast trains the early forecast (pre-activity model, §23 A3) with the same protocol plus
majority-class and stratified-random baselines; results go under "forecast" in results.json.

DIR/activities.csv + DIR/comments.csv (+ optional DIR/manifest.json with rater_kappa) are written by Laravel.
Writes OUT/results.json, OUT/model.joblib, OUT/meta.json. Exit code 0 on success, 2 when training is refused.

--quick shrinks the CV protocol for automated tests only; never use it for reported results.
"""
import argparse
import hashlib
import json
import os
import sys
import time
import warnings
from datetime import datetime, timezone

# Quiet library deprecation noise in this process and in the joblib worker processes it starts.
os.environ.setdefault("PYTHONWARNINGS", "ignore::FutureWarning,ignore::UserWarning,ignore::RuntimeWarning")

import joblib
import numpy as np
import pandas as pd
import sklearn
from scipy.stats import friedmanchisquare, wilcoxon
from sklearn.base import clone
from sklearn.dummy import DummyClassifier
from sklearn.ensemble import RandomForestClassifier
from sklearn.inspection import permutation_importance
from sklearn.metrics import (accuracy_score, confusion_matrix, f1_score, precision_recall_fscore_support,
                             precision_score, recall_score)
from sklearn.model_selection import (GridSearchCV, RepeatedStratifiedKFold, StratifiedKFold, cross_val_score,
                                     learning_curve, train_test_split)
from sklearn.naive_bayes import GaussianNB
from sklearn.neighbors import KNeighborsClassifier
from sklearn.pipeline import Pipeline
from sklearn.svm import SVC

from common.features import (CLASSES, PRE_CATEGORICAL, PRE_NUMERIC, assert_no_leakage, build_feature_table,
                             feature_groups, feature_list, make_preprocessor, missing_report, pre_feature_list,
                             score_comments)
from common.nlp import LEXICON_VERSION, SentimentAnalyzer, TopicModel

warnings.filterwarnings("ignore", category=UserWarning)
warnings.filterwarnings("ignore", category=RuntimeWarning)
warnings.filterwarnings("ignore", category=FutureWarning)

MODEL_VERSION = "4ceso-ml-1.0"
LEAKAGE_F1 = 0.97

NAMES = {"random_forest": "Random Forest", "svm": "SVM", "naive_bayes": "Naïve Bayes", "knn": "KNN"}


def algorithms(seed, quick=False):
    grids = {
        "random_forest": {"clf__n_estimators": [200, 400], "clf__max_depth": [None, 10], "clf__min_samples_leaf": [1, 3]},
        "svm": {"clf__C": [0.1, 1, 10], "clf__gamma": ["scale", 0.01, 0.1]},
        "naive_bayes": {"clf__var_smoothing": [1e-9, 1e-8, 1e-7]},
        "knn": {"clf__n_neighbors": [5, 7, 11, 15], "clf__weights": ["uniform", "distance"]},
    }
    if quick:
        grids["random_forest"] = {"clf__n_estimators": [50], "clf__max_depth": [None], "clf__min_samples_leaf": [1]}
        grids["svm"] = {"clf__C": [1], "clf__gamma": ["scale"]}
        grids["knn"] = {"clf__n_neighbors": [5], "clf__weights": ["distance"]}
    return {
        "random_forest": (RandomForestClassifier(class_weight="balanced", random_state=seed, n_jobs=1), grids["random_forest"]),
        "svm": (SVC(kernel="rbf", class_weight="balanced", probability=True, random_state=seed), grids["svm"]),
        "naive_bayes": (GaussianNB(), grids["naive_bayes"]),
        "knn": (KNeighborsClassifier(), grids["knn"]),
    }


class Refused(Exception):
    """Training refused for a data reason the IT user can fix (exit code 2)."""


def log(msg):
    print(f"[{datetime.now().strftime('%H:%M:%S')}] {msg}", flush=True)


def sha256_files(paths):
    h = hashlib.sha256()
    for p in paths:
        if os.path.exists(p):
            with open(p, "rb") as fh:
                for chunk in iter(lambda: fh.read(1 << 20), b""):
                    h.update(chunk)
    return h.hexdigest()


def sha256_file(path):
    return sha256_files([path])


def mean_sd(values):
    values = np.asarray(values, dtype=float)
    return [round(float(values.mean()), 4), round(float(values.std(ddof=1)) if len(values) > 1 else 0.0, 4)]


def to_jsonable(obj):
    if isinstance(obj, dict):
        return {str(k): to_jsonable(v) for k, v in obj.items()}
    if isinstance(obj, (list, tuple)):
        return [to_jsonable(v) for v in obj]
    if isinstance(obj, (np.integer,)):
        return int(obj)
    if isinstance(obj, (np.floating, float)):
        f = float(obj)
        if np.isnan(f):
            return None
        # keep tiny hyperparameters (e.g. var_smoothing=1e-9) instead of rounding them to 0
        return round(f, 6) if f == 0 or abs(f) >= 1e-4 else float(f"{f:.4g}")
    if isinstance(obj, np.ndarray):
        return to_jsonable(obj.tolist())
    return obj


def make_pipeline(estimator, numeric, categorical):
    return Pipeline([("pre", make_preprocessor(numeric, categorical)), ("clf", clone(estimator))])


def fold_metrics(y_true, y_pred):
    per_class = recall_score(y_true, y_pred, labels=CLASSES, average=None, zero_division=0)
    return {
        "accuracy": accuracy_score(y_true, y_pred),
        "precision_macro": precision_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0),
        "recall_macro": recall_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0),
        "f1_macro": f1_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0),
        "recall_per_class": dict(zip(CLASSES, per_class)),
    }


def holm(pvalues):
    """Holm step-down adjustment; returns adjusted p-values in the original order."""
    m = len(pvalues)
    order = np.argsort(pvalues)
    adjusted = np.empty(m)
    running = 0.0
    for rank, idx in enumerate(order):
        running = max(running, min(1.0, (m - rank) * pvalues[idx]))
        adjusted[idx] = running
    return adjusted.tolist()


def load_inputs(input_dir):
    act_path = os.path.join(input_dir, "activities.csv")
    com_path = os.path.join(input_dir, "comments.csv")
    if not os.path.exists(act_path):
        raise Refused(f"activities.csv not found in {input_dir}")
    activities = pd.read_csv(act_path, keep_default_na=True, na_values=[""])
    comments = (pd.read_csv(com_path, dtype={"comment": str}, keep_default_na=False)
                if os.path.exists(com_path) else pd.DataFrame(columns=["activity_code", "comment"]))
    manifest = {}
    man_path = os.path.join(input_dir, "manifest.json")
    if os.path.exists(man_path):
        with open(man_path, encoding="utf-8") as fh:
            manifest = json.load(fh)
    return activities, comments, manifest, sha256_files([act_path, com_path])


def select_best(models, stats, n_folds):
    """Selection rules of CLAUDE.md §11, applied in order. Returns (best, rule, ranking, significant)."""
    by_f1 = sorted(models, key=lambda a: -models[a]["cv"]["f1_macro"][0])
    top, runner = by_f1[0], by_f1[1]
    p_pair = next((p["p_holm"] for p in stats["pairwise"] if {p["a"], p["b"]} == {top, runner}), None)
    significant = stats["friedman"]["p"] is not None and stats["friedman"]["p"] < 0.05 and p_pair is not None and p_pair < 0.05
    chosen, rule = top, "highest_mean_f1"
    if not significant:
        low_t = models[top]["cv"]["recall_per_class"]["LOW"][0]
        low_r = models[runner]["cv"]["recall_per_class"]["LOW"][0]
        sd_t, sd_r = models[top]["cv"]["f1_macro"][1], models[runner]["cv"]["f1_macro"][1]
        if abs(low_t - low_r) >= 0.01:
            chosen, rule = (top if low_t > low_r else runner), "tie_low_recall"
        elif abs(sd_t - sd_r) >= 0.01:
            chosen, rule = (top if sd_t < sd_r else runner), "tie_stability"
        else:
            sp_t, sp_r = models[top]["predict_ms_per_100"], models[runner]["predict_ms_per_100"]
            chosen, rule = (top if sp_t <= sp_r else runner), "tie_speed"
    ranking = [chosen] + [a for a in by_f1 if a != chosen]
    return chosen, rule, ranking, significant, top, runner, p_pair


def selection_reasons(models, stats, chosen, rule, top, runner, p_pair, n_folds, importance):
    m = models[chosen]
    f1, sd = m["cv"]["f1_macro"]
    reasons = []
    other = runner if chosen == top else top
    if rule == "highest_mean_f1":
        reasons.append(f"Highest mean macro-F1 across {n_folds} cross-validation folds: {f1:.2f} ± {sd:.2f} "
                       f"(runner-up {NAMES[runner]}: {models[runner]['cv']['f1_macro'][0]:.2f}).")
    else:
        reasons.append(f"Mean macro-F1 across {n_folds} cross-validation folds: {f1:.2f} ± {sd:.2f} "
                       f"({NAMES[other]}: {models[other]['cv']['f1_macro'][0]:.2f}).")
    fp = stats["friedman"]["p"]
    rule_text = {
        "tie_low_recall": "the higher recall on LOW (programs requiring intervention)",
        "tie_stability": "the lower standard deviation of macro-F1 (more stable)",
        "tie_speed": "the faster prediction time",
    }
    if rule == "highest_mean_f1":
        reasons.append(f"Differences among the four models are statistically significant (Friedman p = {fp:.3g}); "
                       f"{NAMES[chosen]} vs {NAMES[runner]}: Holm-adjusted Wilcoxon p = {p_pair:.3g}.")
    else:
        if fp is not None and fp < 0.05 and p_pair is not None:
            detail = (f"the four models differ (Friedman p = {fp:.3g}), but the top two are not significantly "
                      f"different (Holm-adjusted Wilcoxon p = {p_pair:.2f})")
        else:
            detail = f"differences among the four models are not significant (Friedman p = {fp:.2f})" if fp is not None \
                else "the statistical test could not be computed"
        reasons.append(f"The top two models are statistically tied: {detail}; the tie was broken by {rule_text[rule]}.")
    ho = m["holdout"]
    low_n = ho["per_class"]["LOW"]["support"]
    low_k = int(round(ho["per_class"]["LOW"]["recall"] * low_n))
    reasons.append(f"Recall on LOW (programs requiring intervention): {ho['per_class']['LOW']['recall']:.2f} — "
                   f"{low_k} of {low_n} LOW activities in the holdout set were identified.")
    reasons.append(f"Holdout test macro-F1: {ho['f1_macro']:.2f}; accuracy {ho['accuracy']:.2f}.")
    if importance:
        top3 = ", ".join(i["feature"] for i in importance[:3])
        reasons.append(f"Most influential features: {top3}.")
    return reasons


def why_lower(models, stats, chosen, ranking):
    """Data-driven 'why the others ranked lower' bullets."""
    best = models[chosen]
    others = [a for a in ranking if a != chosen]
    lows = {a: models[a]["cv"]["recall_per_class"]["LOW"][0] for a in models}
    sds = {a: models[a]["cv"]["f1_macro"][1] for a in models}
    pmap = {}
    for p in stats["pairwise"]:
        if chosen in (p["a"], p["b"]):
            pmap[p["b"] if p["a"] == chosen else p["a"]] = p["p_holm"]
    out = {}
    for a in others:
        f1 = models[a]["cv"]["f1_macro"][0]
        parts = [f"macro-F1 {f1:.2f} ({f1 - best['cv']['f1_macro'][0]:+.2f} vs best)"]
        lr = lows[a]
        if lr == min(lows.values()):
            parts.append(f"lowest LOW recall ({lr:.2f})")
        else:
            parts.append(f"LOW recall {lr:.2f} ({lr - lows[chosen]:+.2f})")
        if sds[a] == max(sds.values()):
            parts.append(f"least stable across folds (SD {sds[a]:.2f})")
        else:
            parts.append(f"SD {sds[a]:.2f}")
        if a in pmap:
            parts.append(("significantly lower" if pmap[a] < 0.05 else "not significantly different")
                         + f" (Holm p = {pmap[a]:.3g})")
        out[a] = f"{NAMES[a]}: " + "; ".join(parts)
    return out


def check_labeled(activities, args, warnings_out):
    """Step 1: labeled rows only; refuse mixed synthetic/real data (unless --allow-mixed) and tiny classes."""
    activities["effectiveness_class"] = activities.get("effectiveness_class", pd.Series(dtype=str))
    activities["effectiveness_class"] = activities["effectiveness_class"].fillna("").astype(str).str.upper()
    labeled = activities[activities["effectiveness_class"].isin(CLASSES)].reset_index(drop=True)
    syn = pd.to_numeric(labeled.get("is_synthetic", pd.Series(0, index=labeled.index)), errors="coerce").fillna(0).astype(int)
    mixed = syn.nunique() > 1
    if mixed and not args.allow_mixed:
        raise Refused("Training refused: the export mixes synthetic and real records. "
                      "Purge synthetic data or pass --allow-mixed (recorded in the run).")
    uses_synthetic = bool(syn.max()) if len(syn) else False
    if args.synthetic and not uses_synthetic:
        raise Refused("Training refused: --synthetic was requested but the export contains no synthetic records.")
    if mixed:
        warnings_out.append("Mixed synthetic and real records were used (--allow-mixed).")
    dist = {c: int((labeled["effectiveness_class"] == c).sum()) for c in CLASSES}
    short = {c: n for c, n in dist.items() if n < args.min_per_class}
    if short:
        detail = ", ".join(f"{c} has {n}" for c, n in short.items())
        raise Refused(f"Training refused: too few labeled activities per class ({detail}; minimum "
                      f"{args.min_per_class} per class). Label more activities in the Labeling module.")
    return labeled, uses_synthetic, dist


def compare_models(X_tr, y_tr, X_ho, y_ho, num, cat, seed, quick, warnings_out):
    """Steps 4-6 of CLAUDE.md §10: nested repeated stratified CV of the four algorithms on the training set,
    Friedman + Holm-corrected Wilcoxon on the fold macro-F1 vectors, and one holdout evaluation each."""
    n_splits, n_repeats = (3, 1) if quick else (5, 5)
    outer = RepeatedStratifiedKFold(n_splits=n_splits, n_repeats=n_repeats, random_state=seed)
    splits = list(outer.split(X_tr, y_tr))
    inner = StratifiedKFold(n_splits=3, shuffle=True, random_state=seed)
    algos = algorithms(seed, quick)
    models = {}
    fitted_holdout = {}
    for algo, (estimator, grid) in algos.items():
        log(f"Nested CV: {NAMES[algo]} ({len(splits)} outer folds)")
        folds = []
        for tr, te in splits:
            gs = GridSearchCV(make_pipeline(estimator, num, cat), grid, cv=inner, scoring="f1_macro", n_jobs=-1)
            t0 = time.time()
            gs.fit(X_tr.iloc[tr], y_tr.iloc[tr])
            fit_t = time.time() - t0
            t0 = time.time()
            pred = gs.predict(X_tr.iloc[te])
            pred_t = time.time() - t0
            fm = fold_metrics(y_tr.iloc[te], pred)
            fm["fit_seconds"], fm["predict_seconds"] = fit_t, pred_t
            folds.append(fm)
        cv = {key: mean_sd([f[key] for f in folds]) for key in ("accuracy", "precision_macro", "recall_macro", "f1_macro")}
        cv["recall_per_class"] = {c: mean_sd([f["recall_per_class"][c] for f in folds]) for c in CLASSES}
        cv["fold_f1"] = [round(float(f["f1_macro"]), 4) for f in folds]

        # 6. Holdout test: refit with GridSearchCV on the full 80%, evaluate once on the 20%
        gs = GridSearchCV(make_pipeline(estimator, num, cat), grid, cv=inner, scoring="f1_macro", n_jobs=-1)
        t0 = time.time()
        gs.fit(X_tr, y_tr)
        fit_seconds = time.time() - t0
        pred = gs.predict(X_ho)
        p, r, f, s = precision_recall_fscore_support(y_ho, pred, labels=CLASSES, zero_division=0)
        X100 = X_ho.iloc[np.resize(np.arange(len(X_ho)), 100)]
        t0 = time.time()
        gs.predict(X100)
        predict_ms = (time.time() - t0) * 1000
        models[algo] = {
            "algorithm": algo,
            "best_params": {kk.replace("clf__", ""): vv for kk, vv in gs.best_params_.items()},
            "cv": cv,
            "holdout": {
                "accuracy": round(float(accuracy_score(y_ho, pred)), 4),
                "precision_macro": round(float(precision_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "recall_macro": round(float(recall_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "f1_macro": round(float(f1_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "per_class": {c: {"precision": round(float(p[i]), 4), "recall": round(float(r[i]), 4),
                                  "f1": round(float(f[i]), 4), "support": int(s[i])} for i, c in enumerate(CLASSES)},
                "confusion_matrix": confusion_matrix(y_ho, pred, labels=CLASSES).tolist(),
            },
            "fit_seconds": round(fit_seconds, 3),
            "cv_fit_seconds_mean": round(float(np.mean([f["fit_seconds"] for f in folds])), 3),
            "predict_ms_per_100": round(predict_ms, 3),
        }
        fitted_holdout[algo] = gs
        log(f"  {NAMES[algo]}: CV macro-F1 {cv['f1_macro'][0]:.3f} ± {cv['f1_macro'][1]:.3f}; "
            f"holdout macro-F1 {models[algo]['holdout']['f1_macro']:.3f}")
        if models[algo]["holdout"]["f1_macro"] > LEAKAGE_F1:
            warnings_out.append(f"possible leakage: {NAMES[algo]} holdout macro-F1 is "
                                f"{models[algo]['holdout']['f1_macro']:.3f} (> {LEAKAGE_F1}). Check that no label "
                                f"evidence (objectives_achieved, rater scores) entered the features.")

    # 5. Statistical comparison: Friedman, then Wilcoxon (best vs others) with Holm correction
    names = list(models)
    vectors = [models[a]["cv"]["fold_f1"] for a in names]
    try:
        fr = friedmanchisquare(*vectors)
        friedman = {"statistic": float(fr.statistic), "p": float(fr.pvalue)}
    except ValueError:
        friedman = {"statistic": None, "p": None}
    pairwise = []
    top_f1 = max(names, key=lambda a: models[a]["cv"]["f1_macro"][0])
    if friedman["p"] is not None and friedman["p"] < 0.05:
        raw = []
        others = [a for a in names if a != top_f1]
        for a in others:
            diff = np.array(models[top_f1]["cv"]["fold_f1"]) - np.array(models[a]["cv"]["fold_f1"])
            try:
                raw.append(float(wilcoxon(diff).pvalue) if np.any(diff != 0) else 1.0)
            except ValueError:
                raw.append(1.0)
        for a, p_raw, p_adj in zip(others, raw, holm(raw)):
            pairwise.append({"a": top_f1, "b": a, "p": p_raw, "p_holm": p_adj})
    stats = {"friedman": friedman, "pairwise": pairwise,
             "note": "CV folds are not fully independent, so p-values are indicative."}

    return models, fitted_holdout, stats, splits, algos, (n_splits, n_repeats)


def run(args):
    t_start = time.time()
    seed = args.seed
    np.random.seed(seed)
    activities, comments, manifest, dataset_sha = load_inputs(args.input)
    k = int(manifest.get("k", args.k))
    enable_xai = bool(manifest.get("enable_xai", not args.no_xai)) and not args.no_xai
    warnings_out = []

    # 1. Load, check for mixed synthetic/real data and the class minimum
    labeled, uses_synthetic, dist = check_labeled(activities, args, warnings_out)
    log(f"Loaded {len(labeled)} labeled activities {dist}, {len(comments)} comments, synthetic={uses_synthetic}")

    labeled["activity_code"] = labeled["activity_code"].astype(str)
    y = labeled["effectiveness_class"].reset_index(drop=True)

    # 2. Stratified 80/20 split (holdout touched only in step 6)
    idx_tr, idx_ho = train_test_split(np.arange(len(labeled)), test_size=0.2, stratify=y, random_state=seed)
    codes_tr = set(labeled.loc[idx_tr, "activity_code"])

    # 3. NLP: sentiment per comment; topics fitted on TRAINING comments only
    analyzer = SentimentAnalyzer()
    scored = score_comments(comments, analyzer) if len(comments) else score_comments(
        pd.DataFrame({"activity_code": [], "comment": []}), analyzer)
    topic_model = TopicModel(k=k, seed=seed).fit(scored.loc[scored["activity_code"].isin(codes_tr), "comment"].tolist())
    if not topic_model.fitted:
        warnings_out.append("Topic model could not be fitted (too few comments); topic features are zero.")
    X_all = build_feature_table(labeled, scored, topic_model).reset_index(drop=True)
    features = feature_list(k)
    assert_no_leakage(features)
    X_tr, X_ho = X_all.iloc[idx_tr].reset_index(drop=True), X_all.iloc[idx_ho].reset_index(drop=True)
    y_tr, y_ho = y.iloc[idx_tr].reset_index(drop=True), y.iloc[idx_ho].reset_index(drop=True)
    groups = feature_groups(k)
    num, cat = groups["combined"]["numeric"], groups["combined"]["categorical"]

    # 4-6. Nested CV comparison, statistical tests and the holdout test (shared with the early forecast)
    models, fitted_holdout, stats, splits, algos, (n_splits, n_repeats) = compare_models(
        X_tr, y_tr, X_ho, y_ho, num, cat, seed, args.quick, warnings_out)

    chosen, rule, ranking, significant, top, runner, p_pair = select_best(models, stats, len(splits))
    best_gs = fitted_holdout[chosen]
    best_estimator, _ = algos[chosen]
    best_params = best_gs.best_params_
    log(f"Selected {NAMES[chosen]} (rule: {rule})")

    def fixed_pipeline(numeric, categorical):
        return make_pipeline(best_estimator, numeric, categorical).set_params(**best_params)

    # 7. Ablation for the best algorithm: structured-only vs NLP-only vs combined
    abl_cv = RepeatedStratifiedKFold(n_splits=n_splits, n_repeats=n_repeats, random_state=seed)
    ablation = {}
    for name in ("structured_only", "nlp_only", "combined"):
        g = groups[name]
        cols = g["numeric"] + g["categorical"]
        scores = cross_val_score(fixed_pipeline(g["numeric"], g["categorical"]), X_tr[cols], y_tr,
                                 cv=abl_cv, scoring="f1_macro", n_jobs=-1)
        ablation[name] = mean_sd(scores)
    log(f"Ablation: {ablation}")

    # 8. Leave-one-institution-out (when >= 2 institutions each have all 3 classes)
    loio = []
    if "institution_code" in labeled.columns:
        inst = labeled["institution_code"].astype(str).reset_index(drop=True)
        qualified = [i for i in sorted(inst.unique()) if set(y[inst == i]) >= set(CLASSES)]
        if len(qualified) >= 2:
            for school in qualified:
                test_mask = (inst == school).values
                pipe = fixed_pipeline(num, cat).fit(X_all[~test_mask], y[~test_mask])
                pred = pipe.predict(X_all[test_mask])
                loio.append({"institution": school, "n_test": int(test_mask.sum()),
                             "f1_macro": round(float(f1_score(y[test_mask], pred, labels=CLASSES,
                                                              average="macro", zero_division=0)), 4)})
        else:
            warnings_out.append("Leave-one-institution-out not computed: fewer than 2 institutions have all 3 classes.")

    # 9. Learning curve for the best algorithm
    sizes, _, test_scores = learning_curve(
        fixed_pipeline(num, cat), X_tr, y_tr, train_sizes=[0.2, 0.4, 0.6, 0.8, 1.0],
        cv=StratifiedKFold(n_splits=5 if not args.quick else 3, shuffle=True, random_state=seed),
        scoring="f1_macro", n_jobs=-1)
    curve = [{"train_size": int(sz), "f1_mean": round(float(row.mean()), 4), "f1_sd": round(float(row.std(ddof=1)), 4)}
             for sz, row in zip(sizes, test_scores)]
    reading = "still_rising" if len(curve) >= 2 and curve[-1]["f1_mean"] - curve[-2]["f1_mean"] > 0.01 else "flattening"

    # 10. Feature contribution (optional XAI): permutation importance on the holdout set
    importance = []
    if enable_xai:
        pi = permutation_importance(best_gs.best_estimator_, X_ho, y_ho, scoring="f1_macro",
                                    n_repeats=10, random_state=seed, n_jobs=-1)
        order = np.argsort(pi.importances_mean)[::-1][:15]
        importance = [{"feature": features[i], "mean": round(float(pi.importances_mean[i]), 4),
                       "sd": round(float(pi.importances_std[i]), 4)} for i in order]

    reasons = selection_reasons(models, stats, chosen, rule, top, runner, p_pair, len(splits), importance)
    others = why_lower(models, stats, chosen, ranking)

    # Out-of-sample predictions of the selected model (fitted on the 80% only) for every holdout activity:
    # used by the expert-validation profiles (§23 B3), which are drawn from the holdout set.
    ho_codes = labeled["activity_code"].iloc[idx_ho].tolist()
    ho_pred = best_gs.predict(X_ho)
    ho_proba = best_gs.predict_proba(X_ho) if hasattr(best_gs, "predict_proba") else None
    proba_classes = list(best_gs.classes_)
    holdout_predictions = [{
        "activity_code": str(code), "actual": str(actual), "predicted": str(pred),
        "probabilities": ({c: round(float(ho_proba[i][proba_classes.index(c)]), 4) for c in CLASSES if c in proba_classes}
                          if ho_proba is not None else None),
    } for i, (code, actual, pred) in enumerate(zip(ho_codes, y_ho, ho_pred))]

    # 11. Deployment artifact: refit the best pipeline on 100% of labeled data
    os.makedirs(args.out, exist_ok=True)
    deploy_topics = TopicModel(k=k, seed=seed).fit(scored.loc[scored["activity_code"].isin(set(labeled["activity_code"])), "comment"].tolist())
    X_full = build_feature_table(labeled, scored, deploy_topics).reset_index(drop=True)
    final = fixed_pipeline(num, cat).fit(X_full, y)
    reference = {c: (float(X_full[c].median()) if c in num else str(X_full[c].mode().iloc[0])) for c in features}
    model_path = os.path.join(args.out, "model.joblib")
    joblib.dump({"pipeline": final, "topic_model": deploy_topics, "feature_list": features, "numeric": num,
                 "categorical": cat, "classes": CLASSES, "reference": reference, "algorithm": chosen}, model_path)
    trained_at = datetime.now(timezone.utc).isoformat()
    meta = {
        "algorithm": chosen, "version": MODEL_VERSION, "classes": CLASSES, "feature_list": features, "k": k,
        "sklearn_version": sklearn.__version__, "dataset_sha256": dataset_sha, "trained_at": trained_at,
        "seed": seed, "lexicon_version": LEXICON_VERSION, "best_params": models[chosen]["best_params"],
        "artifact_sha256": sha256_file(model_path), "run_id": args.run_id, "uses_synthetic": uses_synthetic,
        "topics": deploy_topics.top_terms(),
    }
    with open(os.path.join(args.out, "meta.json"), "w", encoding="utf-8") as fh:
        json.dump(to_jsonable(meta), fh, indent=2)

    # 12. results.json
    counts = scored.groupby("activity_code").size().reindex(labeled["activity_code"]).fillna(0) if len(scored) else pd.Series([0])
    results = {
        "run_id": args.run_id, "seed": seed, "uses_synthetic": uses_synthetic, "allow_mixed": bool(args.allow_mixed),
        "quick": bool(args.quick), "sklearn_version": sklearn.__version__, "lexicon_version": LEXICON_VERSION,
        "dataset_sha256": dataset_sha,
        "data": {
            "n": int(len(labeled)), "n_train": int(len(idx_tr)), "n_holdout": int(len(idx_ho)),
            "n_comments": int(len(scored)), "class_distribution": dist,
            "rater_kappa": manifest.get("rater_kappa"), "missing": missing_report(labeled),
            "comments_per_activity": {"mean": float(counts.mean()), "median": float(counts.median()),
                                      "min": int(counts.min()), "max": int(counts.max())},
            "feature_list": features, "k_topics": k,
            "institutions": sorted(labeled["institution_code"].astype(str).unique().tolist())
            if "institution_code" in labeled.columns else [],
        },
        "cv_protocol": {"outer": f"RepeatedStratifiedKFold(n_splits={n_splits}, n_repeats={n_repeats})",
                        "inner": "StratifiedKFold(3) GridSearchCV scoring=f1_macro", "n_folds": len(splits)},
        "models": [models[a] for a in ranking],
        "stats": stats,
        "selection": {"best": chosen, "rule_applied": rule, "reasons": reasons, "ranking": ranking,
                      "others": others, "significant": bool(significant)},
        "ablation": ablation,
        "loio": loio,
        "learning_curve": curve,
        "learning_curve_reading": reading,
        "importance": importance,
        "holdout_predictions": {"algorithm": chosen, "items": holdout_predictions},
        "topics": topic_model.top_terms(),
        "warnings": warnings_out,
        "elapsed_seconds": round(time.time() - t_start, 1),
    }
    with open(os.path.join(args.out, "results.json"), "w", encoding="utf-8") as fh:
        json.dump(to_jsonable(results), fh, indent=2, ensure_ascii=False)
    log(f"Done in {results['elapsed_seconds']} s. Best: {NAMES[chosen]}")
    return results


FORECAST_LABEL = "Early forecast — exploratory, low confidence"


def baseline_results(X_tr, y_tr, X_ho, y_ho, splits, seed):
    """Majority-class and stratified-random baselines (DummyClassifier), same folds and holdout as the models."""
    out = []
    for name, strategy in (("majority", "most_frequent"), ("stratified_random", "stratified")):
        folds = []
        for tr, te in splits:
            clf = DummyClassifier(strategy=strategy, random_state=seed).fit(X_tr.iloc[tr], y_tr.iloc[tr])
            folds.append(fold_metrics(y_tr.iloc[te], clf.predict(X_tr.iloc[te])))
        cv = {key: mean_sd([f[key] for f in folds]) for key in ("accuracy", "precision_macro", "recall_macro", "f1_macro")}
        cv["recall_per_class"] = {c: mean_sd([f["recall_per_class"][c] for f in folds]) for c in CLASSES}
        cv["fold_f1"] = [round(float(f["f1_macro"]), 4) for f in folds]
        clf = DummyClassifier(strategy=strategy, random_state=seed).fit(X_tr, y_tr)
        pred = clf.predict(X_ho)
        p, r, f, s = precision_recall_fscore_support(y_ho, pred, labels=CLASSES, zero_division=0)
        out.append({
            "name": name, "strategy": strategy,
            "description": ("always predicts the most frequent class" if strategy == "most_frequent"
                            else "predicts at random in proportion to the training class distribution"),
            "cv": cv,
            "holdout": {
                "accuracy": round(float(accuracy_score(y_ho, pred)), 4),
                "precision_macro": round(float(precision_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "recall_macro": round(float(recall_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "f1_macro": round(float(f1_score(y_ho, pred, labels=CLASSES, average="macro", zero_division=0)), 4),
                "per_class": {c: {"precision": round(float(p[i]), 4), "recall": round(float(r[i]), 4),
                                  "f1": round(float(f[i]), 4), "support": int(s[i])} for i, c in enumerate(CLASSES)},
                "confusion_matrix": confusion_matrix(y_ho, pred, labels=CLASSES).tolist(),
            },
        })
    return out


def run_forecast(args):
    """Early forecast (pre-activity model, CLAUDE.md §23 A3): the §10 protocol on pre-activity features only,
    plus majority-class and stratified-random baselines. Results go under "forecast" in results.json."""
    t_start = time.time()
    seed = args.seed
    np.random.seed(seed)
    activities, comments, manifest, dataset_sha = load_inputs(args.input)
    warnings_out = []
    labeled, uses_synthetic, dist = check_labeled(activities, args, warnings_out)
    log(f"Early forecast: {len(labeled)} labeled activities {dist}, synthetic={uses_synthetic}")
    labeled["activity_code"] = labeled["activity_code"].astype(str)
    y = labeled["effectiveness_class"].reset_index(drop=True)

    # history features from earlier activities only; the comments give the previous run's sentiment
    scored = score_comments(comments, SentimentAnalyzer()) if len(comments) else None
    X_all = build_feature_table(labeled, scored, None, feature_set="pre").reset_index(drop=True)
    features = pre_feature_list()
    assert_no_leakage(features, "pre")
    num, cat = list(PRE_NUMERIC), list(PRE_CATEGORICAL)

    idx_tr, idx_ho = train_test_split(np.arange(len(labeled)), test_size=0.2, stratify=y, random_state=seed)
    X_tr, X_ho = X_all.iloc[idx_tr].reset_index(drop=True), X_all.iloc[idx_ho].reset_index(drop=True)
    y_tr, y_ho = y.iloc[idx_tr].reset_index(drop=True), y.iloc[idx_ho].reset_index(drop=True)

    models, fitted_holdout, stats, splits, algos, (n_splits, n_repeats) = compare_models(
        X_tr, y_tr, X_ho, y_ho, num, cat, seed, args.quick, warnings_out)
    baselines = baseline_results(X_tr, y_tr, X_ho, y_ho, splits, seed)
    chosen, rule, ranking, significant, top, runner, p_pair = select_best(models, stats, len(splits))
    reasons = selection_reasons(models, stats, chosen, rule, top, runner, p_pair, len(splits), [])
    majority = next(b for b in baselines if b["name"] == "majority")
    chance = next(b for b in baselines if b["name"] == "stratified_random")
    gain = models[chosen]["holdout"]["f1_macro"] - majority["holdout"]["f1_macro"]
    reasons.append(f"Compared with the always-{y_tr.mode().iloc[0]} baseline (holdout macro-F1 "
                   f"{majority['holdout']['f1_macro']:.2f}), the early forecast changes macro-F1 by {gain:+.2f}.")
    chance_gap = models[chosen]["cv"]["f1_macro"][0] - chance["cv"]["f1_macro"][0]
    reasons.append(f"Compared with the stratified-random baseline (chance level for this class mix, CV macro-F1 "
                   f"{chance['cv']['f1_macro'][0]:.2f}), the difference is {chance_gap:+.2f}.")
    if gain < 0.05 or chance_gap < 0.05:
        warnings_out.append(f"The early forecast is close to a baseline (majority {gain:+.2f}, stratified random "
                            f"{chance_gap:+.2f} macro-F1): information available before an activity predicts its "
                            "effectiveness only weakly. Treat the forecast as exploratory only.")
    others = why_lower(models, stats, chosen, ranking)
    log(f"Selected {NAMES[chosen]} (rule: {rule}); baseline majority holdout macro-F1 {majority['holdout']['f1_macro']:.3f}")

    # deployment artifact: refit the best pipeline on 100% of labeled data
    os.makedirs(args.out, exist_ok=True)
    best_estimator, _ = algos[chosen]
    final = make_pipeline(best_estimator, num, cat).set_params(**fitted_holdout[chosen].best_params_).fit(X_all, y)
    reference = {c: (float(X_all[c].median()) if c in num else str(X_all[c].mode().iloc[0])) for c in features}
    model_path = os.path.join(args.out, "model.joblib")
    joblib.dump({"task": "forecast", "pipeline": final, "feature_list": features, "numeric": num, "categorical": cat,
                 "classes": CLASSES, "reference": reference, "algorithm": chosen}, model_path)
    meta = {
        "task": "forecast", "algorithm": chosen, "version": MODEL_VERSION + "-forecast", "classes": CLASSES,
        "feature_list": features, "feature_set": "pre", "sklearn_version": sklearn.__version__,
        "dataset_sha256": dataset_sha, "trained_at": datetime.now(timezone.utc).isoformat(), "seed": seed,
        "lexicon_version": LEXICON_VERSION, "best_params": models[chosen]["best_params"],
        "artifact_sha256": sha256_file(model_path), "run_id": args.run_id, "uses_synthetic": uses_synthetic,
    }
    with open(os.path.join(args.out, "meta.json"), "w", encoding="utf-8") as fh:
        json.dump(to_jsonable(meta), fh, indent=2)

    results = {
        "task": "forecast", "run_id": args.run_id, "seed": seed, "uses_synthetic": uses_synthetic,
        "allow_mixed": bool(args.allow_mixed), "quick": bool(args.quick), "sklearn_version": sklearn.__version__,
        "lexicon_version": LEXICON_VERSION, "dataset_sha256": dataset_sha,
        "data": {
            "n": int(len(labeled)), "n_train": int(len(idx_tr)), "n_holdout": int(len(idx_ho)),
            "class_distribution": dist, "rater_kappa": manifest.get("rater_kappa"),
            "missing": {c: int(X_all[c].isna().sum()) for c in features}, "feature_list": features,
            "with_history": int((X_all["n_prev_runs"] > 0).sum()),
        },
        "cv_protocol": {"outer": f"RepeatedStratifiedKFold(n_splits={n_splits}, n_repeats={n_repeats})",
                        "inner": "StratifiedKFold(3) GridSearchCV scoring=f1_macro", "n_folds": len(splits)},
        "forecast": {
            "label": FORECAST_LABEL,
            "feature_list": features,
            "models": [models[a] for a in ranking],
            "baselines": baselines,
            "stats": stats,
            "selection": {"best": chosen, "rule_applied": rule, "reasons": reasons, "ranking": ranking,
                          "others": others, "significant": bool(significant)},
        },
        "warnings": warnings_out,
        "elapsed_seconds": round(time.time() - t_start, 1),
    }
    with open(os.path.join(args.out, "results.json"), "w", encoding="utf-8") as fh:
        json.dump(to_jsonable(results), fh, indent=2, ensure_ascii=False)
    log(f"Done in {results['elapsed_seconds']} s. Early forecast best: {NAMES[chosen]}")
    return results


def parse_args(argv=None):
    ap = argparse.ArgumentParser(description="4CESO model training and comparison")
    ap.add_argument("--input", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--synthetic", action="store_true")
    ap.add_argument("--allow-mixed", action="store_true")
    ap.add_argument("--run-id", default=None)
    ap.add_argument("--min-per-class", type=int, default=10)
    ap.add_argument("--k", type=int, default=6)
    ap.add_argument("--no-xai", action="store_true")
    ap.add_argument("--quick", action="store_true", help="tiny CV protocol for automated tests only")
    ap.add_argument("--task", choices=["classify", "forecast"], default="classify",
                    help="classify = effectiveness classifier (default); forecast = early forecast (pre-activity)")
    return ap.parse_args(argv)


def main(argv=None):
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
        sys.stderr.reconfigure(encoding="utf-8")
    args = parse_args(argv)
    try:
        run_forecast(args) if args.task == "forecast" else run(args)
    except Refused as exc:
        print(str(exc), file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
