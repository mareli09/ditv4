"""Tests for ml/evaluate_pilot.py (CLAUDE.md §23 B1)."""
import json
import os
import sys

import pandas as pd
import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import evaluate_pilot as ep  # noqa: E402


def frame(n=30, classifier_wrong_every=5, forecast_every=1, rater_disagree_every=6):
    rows = []
    for i in range(n):
        c = ep.CLASSES[i % 3]
        wrong = ep.CLASSES[(i + 1) % 3]
        rows.append({
            "activity_code": f"A{i + 1}", "institution": f"PHEI-{i % 2 + 1}", "program_type": ["Health", "Literacy"][i % 2],
            "consensus_class": c, "label_method": "agreement",
            "rater_1_class": c, "rater_2_class": wrong if i % rater_disagree_every == 0 else c,
            "classifier_class": wrong if i % classifier_wrong_every == 0 else c,
            "forecast_status": "locked" if i % forecast_every == 0 else "missed",
            "forecast_class": "HIGH" if i % forecast_every == 0 else "",
        })
    return pd.DataFrame(rows)


def test_classifier_metrics_confusion_and_ci():
    r = ep.evaluate(frame(), n_boot=300, classifier_majority="HIGH", forecast_majority="HIGH")
    clf = r["classifier"]
    assert clf["n"] == 30
    assert clf["accuracy"] == pytest.approx(24 / 30, abs=1e-4)
    assert sum(map(sum, clf["confusion_matrix"])) == 30
    lo, hi = clf["ci95"]["f1_macro"]
    assert lo <= clf["f1_macro"] <= hi and hi - lo > 0
    assert clf["baseline"] == {"class": "HIGH", "source": "training data", "accuracy": pytest.approx(1 / 3, abs=1e-4),
                               "f1_macro": clf["baseline"]["f1_macro"]}
    assert clf["f1_gain_over_baseline"] > 0
    assert r["warnings"] == []


def test_forecast_vs_majority_baseline_counts_locked_only():
    r = ep.evaluate(frame(forecast_every=2), n_boot=200, forecast_majority="HIGH")
    f = r["forecast"]
    assert f["n"] == 15 and r["counts"]["forecast_locked"] == 15 and r["counts"]["forecast_missed"] == 15
    # always-HIGH forecast equals the always-HIGH baseline
    assert f["f1_macro"] == f["baseline"]["f1_macro"]
    assert f["f1_gain_over_baseline"] == 0
    assert f["recall_per_class"]["HIGH"] == 1.0 and f["recall_per_class"]["LOW"] == 0.0


def test_rater_kappa_per_institution_and_small_n_warning():
    r = ep.evaluate(frame(n=10), n_boot=100)
    assert r["counts"]["n"] == 10
    assert any("descriptive only" in w for w in r["warnings"])
    assert set(r["rater_agreement"]["by_institution"]) == {"PHEI-1", "PHEI-2"}
    assert r["rater_agreement"]["overall"]["n"] == 10
    assert r["rater_agreement"]["overall"]["kappa"] < 1
    # no majority given: the fallback is reported as such
    assert r["classifier"]["baseline"]["source"] == "pilot labels (fallback)"


def test_bootstrap_is_seeded_and_absent_class_recall_is_null():
    df = frame()
    a = ep.evaluate(df, seed=42, n_boot=200)
    b = ep.evaluate(df, seed=42, n_boot=200)
    assert a["classifier"]["ci95"] == b["classifier"]["ci95"]
    only_high = df[df["consensus_class"] == "HIGH"]
    r = ep.evaluate(only_high, n_boot=50)
    assert r["classifier"]["recall_per_class"]["LOW"] is None
    assert r["classifier"]["ci95"]["recall_per_class"]["LOW"] is None


def test_cli_writes_json_and_handles_empty_input(tmp_path):
    src = tmp_path / "pilot.csv"
    frame(n=20).to_csv(src, index=False)
    out = tmp_path / "pilot_results.json"
    assert ep.main(["--input", str(src), "--out", str(out), "--n-boot", "100"]) == 0
    data = json.loads(out.read_text(encoding="utf-8"))
    assert {"counts", "classifier", "forecast", "rater_agreement", "items", "warnings", "notes"} <= set(data)
    assert len(data["items"]) == 20

    empty = tmp_path / "empty.csv"
    pd.DataFrame(columns=ep.COLUMNS).to_csv(empty, index=False)
    assert ep.main(["--input", str(empty), "--out", str(out)]) == 0
    data = json.loads(out.read_text(encoding="utf-8"))
    assert data["counts"]["n"] == 0 and data["classifier"] is None
    assert "No completed" in data["warnings"][0]

    bad = tmp_path / "bad.csv"
    bad.write_text("activity_code\nA1\n", encoding="utf-8")
    assert ep.main(["--input", str(bad), "--out", str(out)]) == 2
