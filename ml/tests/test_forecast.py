"""Early forecast (pre-activity model, CLAUDE.md §23 A3): no-leakage feature builder, training schema, predict."""
import json
import os

import numpy as np
import pandas as pd
import pytest

import predict
import train
from common.features import (POST_ACTIVITY_COLUMNS, PRE_FORBIDDEN_FEATURES, assert_no_leakage,
                             build_pre_features, pre_feature_list, score_comments)

EXPORT_COLUMNS = [
    "activity_code", "institution_code", "program_title", "program_type", "partner_community_type",
    "beneficiary_group", "target_participants", "actual_participants", "evaluation_responses", "rating_scale_max",
    "mean_rating", "mean_satisfaction", "effectiveness_class", "is_synthetic", "year", "month",
]


def _run(code, title, year, month, actual=30, rating=4.0, cls="HIGH", inst="SCH-A"):
    return {"activity_code": code, "institution_code": inst, "program_title": title, "program_type": "Literacy",
            "partner_community_type": "Barangay", "beneficiary_group": "Youth", "target_participants": 40,
            "actual_participants": actual, "evaluation_responses": 20, "rating_scale_max": 5, "mean_rating": rating,
            "mean_satisfaction": rating, "effectiveness_class": cls, "is_synthetic": 1, "year": year, "month": month}


def test_pre_feature_set_has_no_post_activity_or_label_columns():
    cols = pre_feature_list()
    assert not set(cols) & PRE_FORBIDDEN_FEATURES
    assert not set(cols) & POST_ACTIVITY_COLUMNS
    assert "month" in cols  # known at registration: allowed for the forecast only
    with pytest.raises(ValueError):
        assert_no_leakage(cols + ["attendance_rate"], "pre")
    with pytest.raises(ValueError):
        assert_no_leakage(["month"], "full")


def test_history_uses_only_earlier_runs_of_the_same_program_and_institution():
    rows = [
        _run("A1", "Reading Club", 2022, 3, actual=20, rating=3.0, cls="LOW"),
        _run("A2", "Reading Club", 2022, 9, actual=36, rating=4.6, cls="HIGH"),
        _run("A3", "Reading Club", 2023, 2),
        _run("B1", "Reading Club", 2022, 1, inst="SCH-B", cls="MODERATE"),  # other institution: not history
        _run("C1", "Tree Planting", 2021, 5, cls="LOW"),                      # other program: not history
    ]
    X = build_pre_features(pd.DataFrame(rows))
    assert X.loc["A1", "n_prev_runs"] == 0 and X.loc["A1", "previous_class"] == "NONE"
    assert np.isnan(X.loc["A1", "prev_attendance_rate"])
    assert X.loc["A2", "n_prev_runs"] == 1 and X.loc["A2", "previous_class"] == "LOW"
    assert X.loc["A2", "prev_attendance_rate"] == pytest.approx(0.5)
    assert X.loc["A3", "n_prev_runs"] == 2 and X.loc["A3", "previous_class"] == "HIGH"
    assert X.loc["A3", "prev_attendance_rate"] == pytest.approx(0.9)
    assert X.loc["A3", "prev_mean_attendance_rate"] == pytest.approx(0.7)
    assert X.loc["A3", "prev_rating_scaled"] == pytest.approx(0.9)
    assert X.loc["B1", "n_prev_runs"] == 0


def test_a_later_activity_never_changes_earlier_features(synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:200].copy()
    scored = score_comments(comments[comments.activity_code.isin(acts.activity_code)])
    before = build_pre_features(acts, scored)

    # a LATER run of an existing program with extreme outcomes, inserted at the TOP of the frame
    later = acts.iloc[[10]].copy()
    later["activity_code"] = "LATER-0001"
    later["year"] = 2030
    later["actual_participants"] = 1
    later["mean_rating"] = 1.0
    later["effectiveness_class"] = "LOW"
    extra = pd.DataFrame({"activity_code": ["LATER-0001"] * 3, "comment": ["terrible"] * 3})
    after = build_pre_features(pd.concat([later, acts], ignore_index=True),
                               pd.concat([score_comments(extra), scored], ignore_index=True))
    pd.testing.assert_frame_equal(before, after.drop(index="LATER-0001").loc[before.index])
    assert after.loc["LATER-0001", "n_prev_runs"] >= 1


@pytest.fixture(scope="module")
def forecast_run(tmp_path_factory, synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:240]
    comments = comments[comments.activity_code.isin(acts.activity_code)]
    base = tmp_path_factory.mktemp("forecast")
    inp = base / "input"
    os.makedirs(inp)
    acts[EXPORT_COLUMNS].to_csv(inp / "activities.csv", index=False)
    comments[["activity_code", "comment"]].to_csv(inp / "comments.csv", index=False)
    out = str(base / "out")
    assert train.main(["--task", "forecast", "--input", str(inp), "--out", out, "--quick", "--run-id", "fc",
                       "--synthetic"]) == 0
    with open(os.path.join(out, "results.json"), encoding="utf-8") as fh:
        return json.load(fh), out, acts, comments, base


def test_forecast_results_schema(forecast_run):
    results, out, *_ = forecast_run
    assert results["task"] == "forecast" and results["uses_synthetic"] is True
    fc = results["forecast"]
    assert fc["label"].startswith("Early forecast")
    assert {m["algorithm"] for m in fc["models"]} == {"random_forest", "svm", "naive_bayes", "knn"}
    assert {b["name"] for b in fc["baselines"]} == {"majority", "stratified_random"}
    for m in fc["models"] + fc["baselines"]:
        assert len(m["cv"]["f1_macro"]) == 2
        assert np.array(m["holdout"]["confusion_matrix"]).sum() == results["data"]["n_holdout"]
    assert fc["selection"]["best"] in fc["selection"]["ranking"]
    assert fc["feature_list"] == pre_feature_list()
    with open(os.path.join(out, "meta.json"), encoding="utf-8") as fh:
        meta = json.load(fh)
    assert meta["task"] == "forecast" and meta["feature_list"] == pre_feature_list()


def test_forecast_prediction_returns_snapshot_for_targets_only(forecast_run):
    _, out, acts, comments, base = forecast_run
    inp = base / "predict_in"
    os.makedirs(inp)
    target = acts.iloc[[5]].copy()
    target["activity_code"] = "TARGET-1"
    target["year"] = 2031
    target[["actual_participants", "evaluation_responses", "mean_rating", "mean_satisfaction"]] = np.nan
    frame = pd.concat([acts, target], ignore_index=True)
    frame["is_target"] = (frame["activity_code"] == "TARGET-1").astype(int)
    frame["effectiveness_class"] = ""
    frame[EXPORT_COLUMNS + ["is_target"]].to_csv(inp / "activities.csv", index=False)
    comments[["activity_code", "comment"]].to_csv(inp / "comments.csv", index=False)
    pred_path = str(base / "forecast.json")
    assert predict.main(["--task", "forecast", "--model", out, "--input", str(inp), "--out", pred_path]) == 0
    with open(pred_path, encoding="utf-8") as fh:
        payload = json.load(fh)
    assert [p["activity_code"] for p in payload["predictions"]] == ["TARGET-1"]
    p = payload["predictions"][0]
    assert p["predicted_class"] in ("HIGH", "MODERATE", "LOW")
    assert abs(sum(p["probabilities"].values()) - 1) < 0.01
    assert list(p["features"]) == pre_feature_list() and p["features"]["n_prev_runs"] >= 1

    # a forecast model cannot be used as the classifier (and vice versa)
    assert predict.main(["--model", out, "--input", str(inp), "--out", pred_path]) == 3
