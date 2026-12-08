"""
4CESO external validation on the pilot (CLAUDE.md §23 B1).

  python ml/evaluate_pilot.py --input pilot.csv --out pilot_results.json [--seed 42] [--n-boot 2000] [--min-n 15]
                              [--classifier-majority HIGH] [--forecast-majority HIGH]

Input: one row per completed pilot activity with a final (two-rater) label. Columns:
  activity_code, institution, program_type, consensus_class, label_method, rater_1_class, rater_2_class,
  classifier_class, forecast_status, forecast_class
classifier_class = the active classifier's prediction; forecast_class = the early forecast locked at registration
(forecast_status locked | missed | empty).

Output (pilot_results.json):
  counts, classifier vs consensus and forecast vs consensus (agreement, macro-F1, per-class recall, confusion
  matrix, 95% percentile bootstrap CIs over activities), the majority-class baseline beside each (the majority
  class of the model's own training data, so the baseline never looks at the pilot labels), Cohen's kappa between
  the two raters per institution and overall, and warnings (n < --min-n: descriptive only).
Pilot activities are validation data only: nothing here trains or refits a model (CLAUDE.md rule 7).
"""
import argparse
import json
import math
import sys
from datetime import datetime, timezone

import numpy as np
import pandas as pd
from sklearn.metrics import accuracy_score, cohen_kappa_score, confusion_matrix, f1_score, precision_score, recall_score

CLASSES = ["HIGH", "MODERATE", "LOW"]
COLUMNS = ["activity_code", "institution", "program_type", "consensus_class", "label_method", "rater_1_class",
           "rater_2_class", "classifier_class", "forecast_status", "forecast_class"]
SMALL_N_WARNING = "descriptive only — too few activities for stable estimates"


def _r(v, d=4):
    return None if v is None or (isinstance(v, float) and math.isnan(v)) else round(float(v), d)


def point_metrics(y_true, y_pred):
    y_true, y_pred = list(y_true), list(y_pred)
    recall = recall_score(y_true, y_pred, labels=CLASSES, average=None, zero_division=0)
    present = set(y_true)
    return {
        "n": len(y_true),
        "accuracy": _r(accuracy_score(y_true, y_pred)),
        "precision_macro": _r(precision_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0)),
        "recall_macro": _r(recall_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0)),
        "f1_macro": _r(f1_score(y_true, y_pred, labels=CLASSES, average="macro", zero_division=0)),
        # recall is undefined for a class with no actual activities: null, not 0
        "recall_per_class": {c: (_r(recall[i]) if c in present else None) for i, c in enumerate(CLASSES)},
        "confusion_matrix": confusion_matrix(y_true, y_pred, labels=CLASSES).tolist(),
    }


def bootstrap(y_true, y_pred, n_boot, rng, baseline=None):
    """95% percentile CIs for accuracy, macro-F1 and per-class recall (and the macro-F1 gain over a baseline)."""
    y_true, y_pred = np.asarray(y_true), np.asarray(y_pred)
    n = len(y_true)
    acc, f1, gain = [], [], []
    rec = {c: [] for c in CLASSES}
    for _ in range(n_boot):
        idx = rng.integers(0, n, n)
        t, p = y_true[idx], y_pred[idx]
        acc.append(accuracy_score(t, p))
        f = f1_score(t, p, labels=CLASSES, average="macro", zero_division=0)
        f1.append(f)
        if baseline is not None:
            gain.append(f - f1_score(t, np.full(n, baseline), labels=CLASSES, average="macro", zero_division=0))
        for c in CLASSES:
            mask = t == c
            rec[c].append(float(np.mean(p[mask] == c)) if mask.any() else np.nan)

    def ci(values):
        arr = np.asarray(values, dtype=float)
        arr = arr[~np.isnan(arr)]
        if arr.size == 0:
            return None
        return [_r(np.percentile(arr, 2.5)), _r(np.percentile(arr, 97.5))]

    out = {"accuracy": ci(acc), "f1_macro": ci(f1), "recall_per_class": {c: ci(rec[c]) for c in CLASSES}}
    if baseline is not None:
        out["f1_gain_over_baseline"] = ci(gain)
    return out


def compare(df, col, majority, n_boot, rng):
    rows = df[df[col].isin(CLASSES)]
    if rows.empty:
        return None
    y, p = rows["consensus_class"].tolist(), rows[col].tolist()
    res = point_metrics(y, p)
    base_class = majority if majority in CLASSES else pd.Series(y).mode().iloc[0]
    baseline = point_metrics(y, [base_class] * len(y))
    res["baseline"] = {"class": base_class, "source": "training data" if majority in CLASSES else "pilot labels (fallback)",
                       "accuracy": baseline["accuracy"], "f1_macro": baseline["f1_macro"]}
    res["f1_gain_over_baseline"] = _r(res["f1_macro"] - baseline["f1_macro"])
    res["ci95"] = bootstrap(y, p, n_boot, rng, baseline=base_class) if len(y) >= 2 else None
    return res


def kappa(a, b):
    if len(a) < 2:
        return None
    if len(set(a) | set(b)) < 2:
        return 1.0   # every rating identical: perfect agreement
    return _r(cohen_kappa_score(a, b, labels=CLASSES))


def kappa_band(k):
    if k is None:
        return "n/a"
    if k < 0:
        return "Poor"
    for limit, name in [(0.20, "Slight"), (0.40, "Fair"), (0.60, "Moderate"), (0.80, "Substantial")]:
        if k <= limit:
            return name
    return "Almost perfect"


def evaluate(df, seed=42, n_boot=2000, min_n=15, classifier_majority=None, forecast_majority=None):
    for c in COLUMNS:
        if c not in df.columns:
            raise ValueError(f"missing column: {c}")
    df = df.fillna("").astype(str)
    df = df[df["consensus_class"].isin(CLASSES)].reset_index(drop=True)
    rng = np.random.default_rng(seed)
    n = len(df)
    warnings = []
    if n == 0:
        warnings.append("No completed, consensus-labeled pilot activities yet.")
    elif n < min_n:
        warnings.append(f"n = {n} < {min_n}: {SMALL_N_WARNING}.")

    both = df[df["rater_1_class"].isin(CLASSES) & df["rater_2_class"].isin(CLASSES)]
    rater = {"overall": {"n": len(both), "kappa": kappa(both["rater_1_class"].tolist(), both["rater_2_class"].tolist())},
             "by_institution": {}}
    rater["overall"]["band"] = kappa_band(rater["overall"]["kappa"])
    for inst, g in both.groupby("institution", sort=True):
        k = kappa(g["rater_1_class"].tolist(), g["rater_2_class"].tolist())
        rater["by_institution"][inst] = {"n": len(g), "kappa": k, "band": kappa_band(k)}

    classifier = compare(df, "classifier_class", classifier_majority, n_boot, rng)
    forecast = compare(df[df["forecast_status"] == "locked"], "forecast_class", forecast_majority, n_boot, rng)
    for name, res in [("Classifier", classifier), ("Forecast", forecast)]:
        if res is not None and 0 < res["n"] < min_n and n >= min_n:
            warnings.append(f"{name}: only {res['n']} activities have a {name.lower()} result — {SMALL_N_WARNING}.")

    counts = {
        "n": n,
        "by_institution": {k: int(v) for k, v in df["institution"].value_counts().sort_index().items()},
        "class_distribution": {c: int((df["consensus_class"] == c).sum()) for c in CLASSES},
        "label_method": {k: int(v) for k, v in df["label_method"].value_counts().sort_index().items()},
        "program_type": {k: int(v) for k, v in df["program_type"].replace("", "Not set").value_counts().sort_index().items()},
        "program_type_by_institution": {
            pt: {inst: int(v) for inst, v in g["institution"].value_counts().sort_index().items()}
            for pt, g in df.assign(program_type=df["program_type"].replace("", "Not set")).groupby("program_type", sort=True)},
        "with_classifier": int(df["classifier_class"].isin(CLASSES).sum()),
        "forecast_locked": int((df["forecast_status"] == "locked").sum()),
        "forecast_missed": int((df["forecast_status"] == "missed").sum()),
        "forecast_none": int((~df["forecast_status"].isin(["locked", "missed"])).sum()),
    }
    items = [{k: r[k] or None for k in ["activity_code", "institution", "program_type", "consensus_class", "label_method",
                                         "classifier_class", "forecast_status", "forecast_class"]}
             for _, r in df.iterrows()]

    return {
        "generated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "seed": seed, "n_boot": n_boot, "min_n": min_n, "classes": CLASSES,
        "counts": counts,
        "classifier": classifier,
        "forecast": forecast,
        "rater_agreement": rater,
        "items": items,
        "warnings": warnings,
        "notes": [
            "95% CIs are percentile bootstrap intervals over activities (resampled with replacement).",
            "Baseline = always predicting the majority class of the model's training data.",
            "Pilot activities are never used to train or refit a model.",
        ],
    }


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[1])
    ap.add_argument("--input", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--n-boot", type=int, default=2000)
    ap.add_argument("--min-n", type=int, default=15)
    ap.add_argument("--classifier-majority", default="")
    ap.add_argument("--forecast-majority", default="")
    args = ap.parse_args(argv)
    try:
        df = pd.read_csv(args.input, dtype=str, keep_default_na=False)
        result = evaluate(df, args.seed, args.n_boot, args.min_n, args.classifier_majority or None, args.forecast_majority or None)
    except (ValueError, OSError) as e:
        print(f"evaluate_pilot: {e}", file=sys.stderr)
        return 2
    with open(args.out, "w", encoding="utf-8") as fh:
        json.dump(result, fh, indent=2, ensure_ascii=False)
    print(f"Evaluated {result['counts']['n']} pilot activities -> {args.out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
