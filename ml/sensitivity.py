"""
4CESO sensitivity analysis (CLAUDE.md §23 B4) — counters "the generator built the result".

  python ml/sensitivity.py --out DIR [--params results.json] [--seeds 42-46]
                           [--conditions standard,null_signal,label_noise_1.5,label_noise_2.0]
                           [--n 520] [--k 6] [--splits 5] [--repeats 5] [--quick]

For every seed x condition: generate the synthetic data (generate_synthetic.generate) -> the SAME feature
builder as train.py -> Random Forest and SVM with the hyperparameters chosen in the main run (taken from
--params, a classifier results.json; no nested search, to keep it fast) -> macro-F1 for structured-only,
NLP-only and combined features. The protocol mirrors train.py's ablation (step 7): stratified 80/20 split,
topics fitted on the training comments only, RepeatedStratifiedKFold on the 80%.

Conditions
  standard          the demonstration generator (comments carry a quality signal)
  null_signal       comment polarity unrelated to activity quality (--comment-signal off): NLP-only should fall
                    to about chance, and combined should be about structured-only
  label_noise_1.5   simulated rater noise x1.5
  label_noise_2.0   simulated rater noise x2.0 (the generator settles rater disagreements by a noise-free
                    consensus, so this mainly lowers rater agreement)
  label_flip_0.1    10% of the FINAL labels flipped to another class (noisier ground truth): scores should fall
  label_flip_0.2    20% of the final labels flipped

Writes DIR/sensitivity.json: mean +- SD over seeds per condition, per-seed values, a chance reference
(stratified-random DummyClassifier) and computed one-sentence readings. Exit code 0 on success.
Diagnostic feature set "nlp_text_only" = NLP features without n_comments: the comment COUNT follows attendance
and response rate (activity quality), so it is separated from what the comments SAY.
--quick shrinks the protocol for automated tests only; never use it for reported results.
"""
import argparse
import json
import os
import sys
import tempfile
import time
import warnings
from datetime import datetime, timezone

os.environ.setdefault("PYTHONWARNINGS", "ignore::FutureWarning,ignore::UserWarning,ignore::RuntimeWarning")

import numpy as np
import pandas as pd
import sklearn
from sklearn.dummy import DummyClassifier
from sklearn.metrics import cohen_kappa_score
from sklearn.model_selection import RepeatedStratifiedKFold, cross_val_score, train_test_split

from common.features import CLASSES, build_feature_table, feature_groups, score_comments
from common.nlp import LEXICON_VERSION, SentimentAnalyzer, TopicModel
from generate_synthetic import generate, write_csv
from train import NAMES, algorithms, make_pipeline, mean_sd, to_jsonable

warnings.filterwarnings("ignore")

CONDITIONS = {
    "standard": {"comment_signal": "on", "label_noise": 1.0, "label": "Standard"},
    "null_signal": {"comment_signal": "off", "label_noise": 1.0, "label": "Null signal (comments unrelated to quality)"},
    "label_noise_1.5": {"comment_signal": "on", "label_noise": 1.5, "label": "Label noise ×1.5"},
    "label_noise_2.0": {"comment_signal": "on", "label_noise": 2.0, "label": "Label noise ×2.0"},
    "label_flip_0.1": {"comment_signal": "on", "label_noise": 1.0, "label_flip": 0.1, "label": "Final labels flipped 10%"},
    "label_flip_0.2": {"comment_signal": "on", "label_noise": 1.0, "label_flip": 0.2, "label": "Final labels flipped 20%"},
}
ALGORITHMS = ["random_forest", "svm"]
FEATURE_SETS = ["structured_only", "nlp_only", "combined"]
# Diagnostic (not part of the main ablation): the NLP features WITHOUT n_comments. The comment count follows
# attendance and response rate, so it carries activity quality even when the comment TEXT carries none.
DIAGNOSTIC_SETS = ["nlp_text_only"]
DEFAULT_PARAMS = {
    "random_forest": {"clf__n_estimators": 200, "clf__max_depth": None, "clf__min_samples_leaf": 1},
    "svm": {"clf__C": 1, "clf__gamma": "scale"},
}
NEAR_CHANCE = 0.05     # NLP-only within this of chance = "about chance"
NEAR_EQUAL = 0.02      # combined within this of structured-only = "about equal"


def log(msg):
    print(f"[{datetime.now().strftime('%H:%M:%S')}] {msg}", flush=True)


def parse_seeds(text):
    seeds = []
    for part in str(text).split(","):
        part = part.strip()
        if "-" in part:
            lo, hi = part.split("-", 1)
            seeds.extend(range(int(lo), int(hi) + 1))
        elif part:
            seeds.append(int(part))
    if not seeds:
        raise ValueError("no seeds given")
    return seeds


def load_params(path):
    """Hyperparameters of the main run (a classifier results.json); defaults when absent."""
    params = {a: dict(p) for a, p in DEFAULT_PARAMS.items()}
    source = {"file": None, "run_id": None, "best": None, "per_algorithm": {a: "default" for a in ALGORITHMS}}
    if not path:
        return params, source
    with open(path, encoding="utf-8") as fh:
        results = json.load(fh)
    if "models" not in results:
        raise ValueError(f"{path} is not a classifier results.json (no 'models')")
    source.update(file=os.path.basename(path), run_id=results.get("run_id"),
                  best=(results.get("selection") or {}).get("best"))
    for model in results["models"]:
        algo = model.get("algorithm")
        if algo in params and model.get("best_params"):
            # results.json stores them without the pipeline prefix (e.g. "C"), the pipeline needs "clf__C"
            params[algo] = {(k if k.startswith("clf__") else f"clf__{k}"): v for k, v in model["best_params"].items()}
            source["per_algorithm"][algo] = "main run"
    return params, source


def generate_frames(n, seed, condition, workdir):
    """Generate one dataset and read it back exactly like train.py reads an export."""
    cfg = CONDITIONS[condition]
    activities, comments = generate(n, seed, cfg["comment_signal"], cfg["label_noise"], cfg.get("label_flip", 0.0))
    out = os.path.join(workdir, f"{condition}_{seed}")
    write_csv(out, activities, comments)
    acts = pd.read_csv(os.path.join(out, "synthetic_activities.csv"), keep_default_na=True, na_values=[""])
    coms = pd.read_csv(os.path.join(out, "synthetic_comments.csv"), dtype={"comment": str}, keep_default_na=False)
    return acts, coms


def evaluate(acts, coms, seed, params, k, splits, repeats, analyzer):
    acts = acts.copy()
    acts["activity_code"] = acts["activity_code"].astype(str)
    y = acts["effectiveness_class"].reset_index(drop=True)
    idx_tr, _ = train_test_split(np.arange(len(acts)), test_size=0.2, stratify=y, random_state=seed)
    codes_tr = set(acts.loc[idx_tr, "activity_code"])

    scored = score_comments(coms[["activity_code", "comment"]], analyzer)
    topics = TopicModel(k=k, seed=seed).fit(scored.loc[scored["activity_code"].isin(codes_tr), "comment"].tolist())
    X = build_feature_table(acts, scored, topics).reset_index(drop=True)
    X_tr, y_tr = X.iloc[idx_tr].reset_index(drop=True), y.iloc[idx_tr].reset_index(drop=True)

    cv = RepeatedStratifiedKFold(n_splits=splits, n_repeats=repeats, random_state=seed)
    groups = feature_groups(k)
    groups["nlp_text_only"] = {"numeric": [c for c in groups["nlp_only"]["numeric"] if c != "n_comments"], "categorical": []}
    estimators = algorithms(seed)
    scores = {}
    for algo in ALGORITHMS:
        scores[algo] = {}
        for fs in FEATURE_SETS + DIAGNOSTIC_SETS:
            g = groups[fs]
            cols = g["numeric"] + g["categorical"]
            pipe = make_pipeline(estimators[algo][0], g["numeric"], g["categorical"]).set_params(**params[algo])
            f1 = cross_val_score(pipe, X_tr[cols], y_tr, cv=cv, scoring="f1_macro", n_jobs=-1)
            scores[algo][fs] = float(np.mean(f1))
    chance = cross_val_score(DummyClassifier(strategy="stratified", random_state=seed), X_tr, y_tr, cv=cv,
                             scoring="f1_macro")

    per_activity = scored.groupby("activity_code")["compound"].mean()
    sentiment = acts.set_index("activity_code")["effectiveness_class"].to_frame().join(per_activity)
    by_class = sentiment.groupby("effectiveness_class")["compound"].mean()
    diagnostics = {
        "class_distribution": {c: int((y == c).sum()) for c in CLASSES},
        "rater_kappa": float(cohen_kappa_score(acts["label_rater_1"], acts["label_rater_2"]))
        if {"label_rater_1", "label_rater_2"} <= set(acts.columns) else None,
        "n_comments": int(len(scored)),
        # lexicon sentiment gap between HIGH and LOW activities: the comment signal the NLP features can use
        "sentiment_gap_high_low": float(by_class.get("HIGH", np.nan) - by_class.get("LOW", np.nan)),
    }
    return scores, float(np.mean(chance)), diagnostics


def fmt(pair):
    return f"{pair[0]:.2f} ± {pair[1]:.2f}"


def readings(summary, chance, ref, names, diagnostics=None):
    """One-sentence readings computed from the numbers (never fixed text about the outcome)."""
    out = []
    s = summary.get("standard", {}).get(ref)
    if s:
        d = s["combined"][0] - s["structured_only"][0]
        out.append(f"{names[ref]}, standard data: combined macro-F1 {fmt(s['combined'])} vs structured-only "
                   f"{fmt(s['structured_only'])} (NLP features add {d:+.2f}); NLP-only {fmt(s['nlp_only'])}.")
    z = summary.get("null_signal", {}).get(ref)
    if z:
        ch = chance["null_signal"]
        gap = z["nlp_only"][0] - ch[0]
        text = z.get("nlp_text_only")
        text_gap = text[0] - ch[0] if text else None
        d = z["combined"][0] - z["structured_only"][0]
        same = ("about equal to" if abs(d) <= NEAR_EQUAL else ("above" if d > 0 else "below"))
        if gap <= NEAR_CHANCE:
            verdict = "about chance: when comments carry no quality signal, the NLP features carry none either"
        elif text_gap is not None and text_gap <= NEAR_CHANCE:
            verdict = (f"above chance, but the comment TEXT features (sentiment and topics, without the comment count) "
                       f"score {fmt(text)}, about chance: the excess comes from n_comments, which follows attendance and "
                       f"response rate, not from what the comments say")
        else:
            verdict = "ABOVE chance although comments carry no quality signal: investigate before reporting"
        sentence = (f"Null-signal control ({names[ref]}): NLP-only macro-F1 {fmt(z['nlp_only'])} against chance "
                    f"{fmt(ch)} — {verdict}. Combined {fmt(z['combined'])} is {same} structured-only "
                    f"{fmt(z['structured_only'])} (difference {d:+.2f})")
        content_ok = gap <= NEAR_CHANCE or (text_gap is not None and text_gap <= NEAR_CHANCE)
        if content_ok and d <= NEAR_EQUAL:
            sentence += ", so the pipeline does not manufacture value from the comments"
        out.append(sentence + ".")
    noise = [c for c in ("standard", "label_noise_1.5", "label_noise_2.0") if ref in summary.get(c, {})]
    if len(noise) >= 2:
        vals = [summary[c][ref]["combined"][0] for c in noise]
        drop = vals[0] - vals[-1]
        trend = ("falls steadily" if all(b < a for a, b in zip(vals, vals[1:])) else "does not fall steadily")
        labels = {"standard": "×1.0", "label_noise_1.5": "×1.5", "label_noise_2.0": "×2.0"}
        kappas = [(diagnostics or {}).get(c, {}).get("rater_kappa") for c in noise]
        kappa_text = ("; rater κ " + ", ".join(f"{labels[c]} {k[0]:.2f}" for c, k in zip(noise, kappas))
                      if all(kappas) else "")
        out.append(f"Rater noise ({names[ref]}): combined macro-F1 " +
                   ", ".join(f"{labels[c]} {v:.2f}" for c, v in zip(noise, vals)) + kappa_text +
                   f" — macro-F1 {trend} (total change {-drop:+.2f}) while the simulated raters disagree more.")
    flips = [c for c in ("standard", "label_flip_0.1", "label_flip_0.2") if ref in summary.get(c, {})]
    if len(flips) >= 2:
        vals = [summary[c][ref]["combined"][0] for c in flips]
        trend = ("falls steadily" if all(b < a for a, b in zip(vals, vals[1:])) else "does not fall steadily")
        labels = {"standard": "0%", "label_flip_0.1": "10%", "label_flip_0.2": "20%"}
        out.append(f"Final-label noise ({names[ref]}): combined macro-F1 with " +
                   ", ".join(f"{labels[c]} flipped {v:.2f}" for c, v in zip(flips, vals)) +
                   f" — it {trend} (total change {vals[-1] - vals[0]:+.2f}) as the ground truth gets noisier.")
    return out


def run(args):
    t0 = time.time()
    seeds = parse_seeds(args.seeds)
    conditions = [c.strip() for c in args.conditions.split(",") if c.strip()]
    unknown = [c for c in conditions if c not in CONDITIONS]
    if unknown:
        raise ValueError(f"unknown condition(s): {unknown}; choose from {list(CONDITIONS)}")
    params, source = load_params(args.params)
    splits, repeats = (3, 1) if args.quick else (args.splits, args.repeats)
    if args.quick:
        params["random_forest"]["clf__n_estimators"] = 50
    ref = source["best"] if source["best"] in ALGORITHMS else "random_forest"

    analyzer = SentimentAnalyzer()
    per_seed = []
    with tempfile.TemporaryDirectory(prefix="4ceso-sensitivity-") as work:
        for condition in conditions:
            for seed in seeds:
                acts, coms = generate_frames(args.n, seed, condition, work)
                scores, chance, diag = evaluate(acts, coms, seed, params, args.k, splits, repeats, analyzer)
                for algo in ALGORITHMS:
                    per_seed.append({"condition": condition, "seed": seed, "algorithm": algo,
                                     **{fs: round(scores[algo][fs], 4) for fs in FEATURE_SETS + DIAGNOSTIC_SETS}})
                per_seed.append({"condition": condition, "seed": seed, "algorithm": "chance", "chance": round(chance, 4),
                                 **{k: (round(v, 4) if isinstance(v, float) else v) for k, v in diag.items()}})
                log(f"{condition} seed {seed}: " + "; ".join(
                    f"{algo} S {scores[algo]['structured_only']:.3f} N {scores[algo]['nlp_only']:.3f} "
                    f"C {scores[algo]['combined']:.3f}" for algo in ALGORITHMS) + f"; chance {chance:.3f}")

    df = pd.DataFrame(per_seed)
    summary, chance, diagnostics = {}, {}, {}
    for condition in conditions:
        rows = df[df["condition"] == condition]
        summary[condition] = {algo: {fs: mean_sd(rows[rows["algorithm"] == algo][fs]) for fs in FEATURE_SETS + DIAGNOSTIC_SETS}
                              for algo in ALGORITHMS}
        ch = rows[rows["algorithm"] == "chance"]
        chance[condition] = mean_sd(ch["chance"])
        diagnostics[condition] = {
            "rater_kappa": mean_sd(ch["rater_kappa"]) if ch["rater_kappa"].notna().all() else None,
            "sentiment_gap_high_low": mean_sd(ch["sentiment_gap_high_low"]),
            "n_comments": mean_sd(ch["n_comments"]),
            "class_distribution": {c: round(float(np.mean([d[c] for d in ch["class_distribution"]])), 1) for c in CLASSES},
        }

    result = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "seeds": seeds, "n": args.n, "k_topics": args.k, "quick": bool(args.quick),
        "sklearn_version": sklearn.__version__, "lexicon_version": LEXICON_VERSION,
        "conditions": [{"key": c, **CONDITIONS[c]} for c in conditions],
        "algorithms": ALGORITHMS, "feature_sets": FEATURE_SETS, "diagnostic_feature_sets": DIAGNOSTIC_SETS,
        "reference_algorithm": ref,
        "params": params, "params_source": source,
        "protocol": {
            "split": "stratified 80/20 (random_state = seed); only the 80% is used",
            "cv": f"RepeatedStratifiedKFold(n_splits={splits}, n_repeats={repeats})",
            "topics": "TF-IDF + NMF fitted on the training comments only (as train.py)",
            "hyperparameters": "fixed to the main run's choice (no nested search)",
            "chance": "DummyClassifier(strategy='stratified'), same folds",
            "nlp_text_only": "diagnostic: NLP features without n_comments (sentiment + topics only)",
            "aggregation": "mean ± SD over seeds of each seed's CV mean macro-F1",
        },
        "results": summary,
        "chance": chance,
        "diagnostics": diagnostics,
        "per_seed": per_seed,
        "readings": readings(summary, chance, ref, NAMES, diagnostics),
        "warnings": (["Quick protocol (automated tests only): not for reporting."] if args.quick else [])
        + (["Hyperparameters not taken from a main run (defaults used)."] if not args.params else []),
        "elapsed_seconds": round(time.time() - t0, 1),
    }
    os.makedirs(args.out, exist_ok=True)
    with open(os.path.join(args.out, "sensitivity.json"), "w", encoding="utf-8") as fh:
        json.dump(to_jsonable(result), fh, indent=2, ensure_ascii=False)
    for line in result["readings"]:
        log(line)
    log(f"Done in {result['elapsed_seconds']} s.")
    return result


def parse_args(argv=None):
    ap = argparse.ArgumentParser(description="4CESO sensitivity analysis (null-signal and label-noise controls)")
    ap.add_argument("--out", required=True)
    ap.add_argument("--params", default=None, help="classifier results.json of the main run (hyperparameters)")
    ap.add_argument("--seeds", default="42-46")
    ap.add_argument("--conditions", default=",".join(CONDITIONS))
    ap.add_argument("--n", type=int, default=520)
    ap.add_argument("--k", type=int, default=6)
    ap.add_argument("--splits", type=int, default=5)
    ap.add_argument("--repeats", type=int, default=5)
    ap.add_argument("--quick", action="store_true", help="tiny protocol for automated tests only")
    return ap.parse_args(argv)


def main(argv=None):
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
        sys.stderr.reconfigure(encoding="utf-8")
    try:
        run(parse_args(argv))
    except (ValueError, FileNotFoundError) as exc:
        print(str(exc), file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
