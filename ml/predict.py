"""
4CESO predictions with the active (deployed) model. CLAUDE.md §12.

  python ml/predict.py --model DIR --input DIR --out predictions.json [--expected-sha256 HEX] [--xai]
                       [--task classify|forecast]

--task forecast: early forecast for rows with is_target=1 (other rows are earlier runs of the same program);
each prediction carries its pre-activity feature snapshot ("features").

DIR (model) holds model.joblib + meta.json written by train.py. The artifact hash is verified before the
pickle is loaded (joblib/pickle = code execution; never load files that train.py did not write).
Exit codes: 0 ok, 3 integrity or feature-set mismatch.
"""
import argparse
import hashlib
import json
import os
import sys

import numpy as np
import pandas as pd

from common.features import build_feature_table, score_comments
from common.nlp import SentimentAnalyzer


class PredictError(Exception):
    pass


def sha256_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def load_model(model_dir, expected_sha=None):
    model_path = os.path.join(model_dir, "model.joblib")
    meta_path = os.path.join(model_dir, "meta.json")
    if not (os.path.isfile(model_path) and os.path.isfile(meta_path)):
        raise PredictError(f"model.joblib/meta.json not found in {model_dir}")
    with open(meta_path, encoding="utf-8") as fh:
        meta = json.load(fh)
    actual = sha256_file(model_path)
    if actual != meta.get("artifact_sha256") or (expected_sha and actual != expected_sha):
        raise PredictError("Model artifact integrity check failed (SHA-256 mismatch); refusing to load it.")
    import joblib

    return joblib.load(model_path), meta


def top_factors(pipeline, X, reference, classes_idx, n=3):
    """Per-activity occlusion: change in the predicted-class probability when a feature is set to its
    training reference value (median / mode). Positive = the feature pushed toward the predicted class."""
    base = pipeline.predict_proba(X)
    rows = np.arange(len(X))
    contrib = {}
    for col in X.columns:
        X_mod = X.copy()
        X_mod[col] = reference[col]
        contrib[col] = base[rows, classes_idx] - pipeline.predict_proba(X_mod)[rows, classes_idx]
    out = []
    for r in rows:
        items = sorted(((c, float(v[r])) for c, v in contrib.items()), key=lambda t: -abs(t[1]))[:n]
        out.append([{"feature": c, "contribution": round(v, 4),
                     "value": (None if pd.isna(X.iloc[r][c]) else
                               (round(float(X.iloc[r][c]), 4) if isinstance(X.iloc[r][c], (int, float, np.number))
                                else str(X.iloc[r][c])))} for c, v in items])
    return out


def _json_value(v):
    if v is None or (isinstance(v, float) and np.isnan(v)):
        return None
    if isinstance(v, (np.integer, int)):
        return int(v)
    if isinstance(v, (np.floating, float)):
        return round(float(v), 6)
    return str(v)


def run_forecast(args, bundle, meta, activities, comments):
    """Early forecast for the rows flagged is_target=1. The other rows are earlier activities of the same programs
    (history only); build_pre_features uses strictly earlier activities, so later rows can never matter."""
    result = {"model": {"algorithm": meta["algorithm"], "version": meta["version"], "run_id": meta.get("run_id"),
                        "task": "forecast"}, "predictions": []}
    targets = pd.to_numeric(activities.get("is_target", pd.Series(1, index=activities.index)), errors="coerce").fillna(0) == 1
    if not targets.any():
        return result
    scored = score_comments(comments, SentimentAnalyzer()) if len(comments) else None
    X_all = build_feature_table(activities, scored, None, feature_set="pre")
    if list(X_all.columns) != list(meta["feature_list"]) or list(X_all.columns) != list(bundle["feature_list"]):
        raise PredictError("Feature set mismatch between the forecast export and the trained forecast model "
                           f"(expected {meta['feature_list']}, got {list(X_all.columns)}). Retrain the forecast model.")
    X = X_all[targets.values]
    pipe = bundle["pipeline"]
    proba = pipe.predict_proba(X)
    classes = list(pipe.classes_)
    for i, code in enumerate(X.index):
        k = int(proba[i].argmax())
        result["predictions"].append({
            "activity_code": str(code),
            "predicted_class": classes[k],
            "probabilities": {c: round(float(proba[i, classes.index(c)]), 4) for c in meta["classes"]},
            "features": {c: _json_value(X.iloc[i][c]) for c in X.columns},
        })
    return result


def run(args):
    bundle, meta = load_model(args.model, args.expected_sha256)
    task = meta.get("task", "classify")
    if task != args.task:
        raise PredictError(f"The model at {args.model} is a '{task}' model, not a '{args.task}' model.")
    activities = pd.read_csv(os.path.join(args.input, "activities.csv"), keep_default_na=True, na_values=[""])
    com_path = os.path.join(args.input, "comments.csv")
    comments = (pd.read_csv(com_path, dtype={"comment": str}, keep_default_na=False) if os.path.exists(com_path)
                else pd.DataFrame(columns=["activity_code", "comment"]))
    if args.task == "forecast":
        return run_forecast(args, bundle, meta, activities, comments)
    result = {"model": {"algorithm": meta["algorithm"], "version": meta["version"], "run_id": meta.get("run_id")},
              "predictions": []}
    if len(activities) == 0:
        return result
    scored = score_comments(comments, SentimentAnalyzer())
    X = build_feature_table(activities, scored, bundle["topic_model"])
    if list(X.columns) != list(meta["feature_list"]) or list(X.columns) != list(bundle["feature_list"]):
        raise PredictError("Feature set mismatch between the prediction export and the trained model "
                           f"(expected {meta['feature_list']}, got {list(X.columns)}). Retrain the model.")
    pipe = bundle["pipeline"]
    proba = pipe.predict_proba(X)
    classes = list(pipe.classes_)
    pred_idx = proba.argmax(axis=1)
    factors = top_factors(pipe, X, bundle["reference"], pred_idx) if args.xai else [None] * len(X)
    for i, code in enumerate(X.index):
        result["predictions"].append({
            "activity_code": str(code),
            "predicted_class": classes[pred_idx[i]],
            "probabilities": {c: round(float(proba[i, classes.index(c)]), 4) for c in meta["classes"]},
            "top_factors": factors[i],
        })
    return result


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--model", required=True)
    ap.add_argument("--input", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--expected-sha256")
    ap.add_argument("--xai", action="store_true")
    ap.add_argument("--task", choices=["classify", "forecast"], default="classify")
    args = ap.parse_args(argv)
    try:
        result = run(args)
    except PredictError as exc:
        print(str(exc), file=sys.stderr)
        return 3
    with open(args.out, "w", encoding="utf-8") as fh:
        json.dump(result, fh)
    print(json.dumps({"predicted": len(result["predictions"])}))
    return 0


if __name__ == "__main__":
    sys.exit(main())
