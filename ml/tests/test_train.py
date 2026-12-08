import json
import os

import numpy as np
import pandas as pd
import pytest

import predict
import train
from conftest import write_export


@pytest.fixture(scope="module")
def trained(tmp_path_factory, synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:240]
    comments = comments[comments.activity_code.isin(acts.activity_code)]
    base = tmp_path_factory.mktemp("run")
    inp = write_export(base / "input", acts, comments)
    out = str(base / "out")
    assert train.main(["--input", inp, "--out", out, "--quick", "--run-id", "test-run", "--synthetic"]) == 0
    with open(os.path.join(out, "results.json"), encoding="utf-8") as fh:
        return json.load(fh), out, inp


def test_results_schema(trained):
    results, out, _ = trained
    for key in ("run_id", "seed", "uses_synthetic", "data", "models", "stats", "selection", "ablation", "loio",
                "learning_curve", "importance", "topics", "warnings"):
        assert key in results
    assert results["run_id"] == "test-run" and results["uses_synthetic"] is True
    data = results["data"]
    assert data["n"] == data["n_train"] + data["n_holdout"]
    assert set(data["class_distribution"]) == {"HIGH", "MODERATE", "LOW"}
    assert {m["algorithm"] for m in results["models"]} == {"random_forest", "svm", "naive_bayes", "knn"}
    for m in results["models"]:
        for metric in ("accuracy", "precision_macro", "recall_macro", "f1_macro"):
            assert len(m["cv"][metric]) == 2
        assert set(m["cv"]["recall_per_class"]) == {"HIGH", "MODERATE", "LOW"}
        cm = np.array(m["holdout"]["confusion_matrix"])
        assert cm.shape == (3, 3) and cm.sum() == data["n_holdout"]
        assert set(m["holdout"]["per_class"]) == {"HIGH", "MODERATE", "LOW"}
        assert m["fit_seconds"] >= 0 and m["predict_ms_per_100"] >= 0
    sel = results["selection"]
    assert sel["best"] == sel["ranking"][0]
    assert sel["rule_applied"] in {"highest_mean_f1", "tie_low_recall", "tie_stability", "tie_speed"}
    assert len(sel["reasons"]) >= 3 and all(isinstance(r, str) for r in sel["reasons"])
    assert set(results["ablation"]) == {"structured_only", "nlp_only", "combined"}
    assert {"friedman", "pairwise"} <= set(results["stats"])
    assert os.path.exists(os.path.join(out, "model.joblib")) and os.path.exists(os.path.join(out, "meta.json"))


def test_holdout_predictions_match_the_best_models_confusion_matrix(trained, synthetic):
    results, _, _ = trained
    hp = results["holdout_predictions"]
    assert hp["algorithm"] == results["selection"]["best"]
    items = hp["items"]
    assert len(items) == results["data"]["n_holdout"]
    acts = synthetic[0].iloc[:240].set_index("activity_code")
    for it in items:
        assert acts.loc[it["activity_code"], "effectiveness_class"] == it["actual"]   # holdout rows, true labels
        assert abs(sum(it["probabilities"].values()) - 1) < 0.01
    classes = ["HIGH", "MODERATE", "LOW"]
    cm = np.zeros((3, 3), dtype=int)
    for it in items:
        cm[classes.index(it["actual"]), classes.index(it["predicted"])] += 1
    best = next(m for m in results["models"] if m["algorithm"] == hp["algorithm"])
    assert cm.tolist() == best["holdout"]["confusion_matrix"]


def test_reasons_are_computed_from_numbers(trained):
    results, _, _ = trained
    best = next(m for m in results["models"] if m["algorithm"] == results["selection"]["best"])
    assert f"{best['holdout']['f1_macro']:.2f}" in " ".join(results["selection"]["reasons"])


def test_meta_and_features(trained):
    results, out, _ = trained
    with open(os.path.join(out, "meta.json"), encoding="utf-8") as fh:
        meta = json.load(fh)
    for key in ("algorithm", "version", "classes", "feature_list", "sklearn_version", "dataset_sha256",
                "trained_at", "seed", "artifact_sha256"):
        assert key in meta
    assert meta["feature_list"] == results["data"]["feature_list"]
    assert meta["dataset_sha256"] == results["dataset_sha256"]


def test_refuses_tiny_classes(tmp_path, synthetic, capsys):
    acts, comments = synthetic
    small = pd.concat([acts[acts.effectiveness_class == "HIGH"].head(30),
                       acts[acts.effectiveness_class == "MODERATE"].head(30),
                       acts[acts.effectiveness_class == "LOW"].head(4)])
    inp = write_export(tmp_path / "input", small, comments[comments.activity_code.isin(small.activity_code)])
    assert train.main(["--input", inp, "--out", str(tmp_path / "out"), "--quick"]) == 2
    assert "too few labeled activities" in capsys.readouterr().err


def test_refuses_mixed_synthetic_and_real(tmp_path, synthetic, capsys):
    acts, comments = synthetic
    acts = acts.iloc[:200].copy()
    acts.loc[acts.index[:20], "is_synthetic"] = 0
    inp = write_export(tmp_path / "input", acts, comments[comments.activity_code.isin(acts.activity_code)])
    assert train.main(["--input", inp, "--out", str(tmp_path / "out"), "--quick"]) == 2
    assert "mixes synthetic and real" in capsys.readouterr().err


def test_predict_and_integrity_check(trained, tmp_path, synthetic):
    _, out, _ = trained
    acts, comments = synthetic
    unlabeled = acts.iloc[400:410].copy()
    unlabeled["effectiveness_class"] = ""
    inp = write_export(tmp_path / "pred", unlabeled, comments[comments.activity_code.isin(unlabeled.activity_code)])
    target = str(tmp_path / "predictions.json")
    assert predict.main(["--model", out, "--input", inp, "--out", target, "--xai"]) == 0
    with open(target, encoding="utf-8") as fh:
        preds = json.load(fh)["predictions"]
    assert len(preds) == 10
    for p in preds:
        assert p["predicted_class"] in {"HIGH", "MODERATE", "LOW"}
        assert sum(p["probabilities"].values()) == pytest.approx(1.0, abs=1e-3)
        assert len(p["top_factors"]) == 3
    assert predict.main(["--model", out, "--input", inp, "--out", target, "--expected-sha256", "0" * 64]) == 3
