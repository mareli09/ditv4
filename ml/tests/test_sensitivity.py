"""CLAUDE.md §23 B4: generator options (defaults byte-identical) and the sensitivity analysis."""
import hashlib
import json
import os
import subprocess
import sys

import pandas as pd
import pytest

from generate_synthetic import generate, write_csv

ML_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA = os.path.join(ML_ROOT, "data")
# SHA-256 of the shipped demonstration files (seed 42). If these change, every reported synthetic result changes.
SHIPPED = {
    "synthetic_activities.csv": "61b34cda5295128720a20a292cbd0524294faf55da1fe1527ee613befe64713a",
    "synthetic_comments.csv": "9171162e7794936488e4a131a9e6b6377e12375b21766d13e2c38202076cffcd",
}


def sha256(path):
    with open(path, "rb") as fh:
        return hashlib.sha256(fh.read()).hexdigest()


def frames(tmp_path, name, **kwargs):
    activities, comments = generate(**kwargs)
    write_csv(str(tmp_path / name), activities, comments)
    return (pd.read_csv(tmp_path / name / "synthetic_activities.csv"),
            pd.read_csv(tmp_path / name / "synthetic_comments.csv"), tmp_path / name)


def test_shipped_files_are_the_seed_42_files():
    for name, digest in SHIPPED.items():
        assert sha256(os.path.join(DATA, name)) == digest, f"{name} was modified"


def test_default_cli_output_is_byte_identical_to_the_shipped_files(tmp_path):
    out = tmp_path / "out"
    subprocess.run([sys.executable, os.path.join(ML_ROOT, "generate_synthetic.py"), "--out", str(out)],
                   check=True, capture_output=True)
    for name, digest in SHIPPED.items():
        assert sha256(out / name) == digest == sha256(os.path.join(DATA, name))


def test_explicit_defaults_are_byte_identical(tmp_path):
    out = tmp_path / "explicit"
    subprocess.run([sys.executable, os.path.join(ML_ROOT, "generate_synthetic.py"), "--out", str(out),
                    "--n", "520", "--seed", "42", "--comment-signal", "on", "--label-noise", "1.0"],
                   check=True, capture_output=True)
    for name, digest in SHIPPED.items():
        assert sha256(out / name) == digest


def test_null_signal_changes_only_the_comments(tmp_path):
    a_on, c_on, d_on = frames(tmp_path, "on", n=520, seed=42)
    a_off, c_off, d_off = frames(tmp_path, "off", n=520, seed=42, comment_signal="off")
    # same activities (features and labels), same number of comments per activity
    assert sha256(d_on / "synthetic_activities.csv") == sha256(d_off / "synthetic_activities.csv")
    assert c_on.groupby("activity_code").size().equals(c_off.groupby("activity_code").size())
    assert not c_on["comment"].equals(c_off["comment"])

    def positive_share_spread(acts, comments):
        m = comments.merge(acts[["activity_code", "effectiveness_class"]], on="activity_code")
        share = m.assign(pos=m["generator_polarity"].eq("pos")).groupby("effectiveness_class")["pos"].mean()
        return share.max() - share.min()

    # with the signal, HIGH activities get far more positive comments than LOW ones; without it, about the same
    assert positive_share_spread(a_on, c_on) > 0.4
    assert positive_share_spread(a_off, c_off) < 0.08


def test_label_noise_lowers_rater_agreement(tmp_path):
    agreement = []
    for m in (1.0, 1.5, 2.0):
        acts, _, _ = frames(tmp_path, f"noise{m}", n=520, seed=42, label_noise=m)
        agreement.append((acts["label_rater_1"] == acts["label_rater_2"]).mean())
    assert agreement[0] > agreement[1] > agreement[2]


def test_label_flip_changes_only_the_final_label(tmp_path):
    a0, c0, d0 = frames(tmp_path, "flip0", n=520, seed=42)
    a2, c2, d2 = frames(tmp_path, "flip2", n=520, seed=42, label_flip=0.2)
    changed = (a0["effectiveness_class"] != a2["effectiveness_class"]).mean()
    assert 0.15 < changed < 0.25
    assert a0.drop(columns="effectiveness_class").equals(a2.drop(columns="effectiveness_class"))
    assert sha256(d0 / "synthetic_comments.csv") == sha256(d2 / "synthetic_comments.csv")


def test_final_label_noise_reading():
    import sensitivity

    base = {"structured_only": [0.65, 0.02], "nlp_only": [0.63, 0.04], "combined": [0.69, 0.03]}
    summary = {"standard": {"random_forest": base},
               "label_flip_0.1": {"random_forest": dict(base, combined=[0.62, 0.02])},
               "label_flip_0.2": {"random_forest": dict(base, combined=[0.55, 0.03])}}
    text = " ".join(sensitivity.readings(summary, {}, "random_forest", {"random_forest": "Random Forest"}))
    assert "0% flipped 0.69, 10% flipped 0.62, 20% flipped 0.55" in text and "falls steadily (total change -0.14)" in text


@pytest.mark.parametrize("kwargs", [{"comment_signal": "maybe"}, {"label_noise": 0}, {"label_noise": -1.0},
                                    {"label_flip": 1.0}, {"label_flip": -0.1}])
def test_invalid_options_are_refused(kwargs):
    with pytest.raises(ValueError):
        generate(n=10, seed=1, **kwargs)


def test_sensitivity_quick_run_writes_the_expected_schema(tmp_path):
    import sensitivity

    params = tmp_path / "results.json"
    params.write_text(json.dumps({"run_id": "r1", "selection": {"best": "svm"}, "models": [
        {"algorithm": "svm", "best_params": {"C": 1, "gamma": "scale"}},
        {"algorithm": "random_forest", "best_params": {"n_estimators": 50, "max_depth": None, "min_samples_leaf": 1}},
    ]}), encoding="utf-8")
    out = tmp_path / "sens"
    result = sensitivity.run(sensitivity.parse_args([
        "--out", str(out), "--params", str(params), "--quick", "--n", "240", "--seeds", "42",
        "--conditions", "standard,null_signal"]))

    saved = json.loads((out / "sensitivity.json").read_text(encoding="utf-8"))
    assert saved["seeds"] == [42] and saved["quick"] is True
    assert [c["key"] for c in saved["conditions"]] == ["standard", "null_signal"]
    assert saved["params"]["svm"] == {"clf__C": 1, "clf__gamma": "scale"}       # prefix added
    assert saved["params_source"]["per_algorithm"] == {"random_forest": "main run", "svm": "main run"}
    assert saved["reference_algorithm"] == "svm"
    assert saved["feature_sets"] == ["structured_only", "nlp_only", "combined"]
    assert saved["diagnostic_feature_sets"] == ["nlp_text_only"]
    for condition in ("standard", "null_signal"):
        for algo in ("random_forest", "svm"):
            for fs in ("structured_only", "nlp_only", "combined", "nlp_text_only"):
                mean, sd = saved["results"][condition][algo][fs]
                assert 0 <= mean <= 1 and sd >= 0
        assert 0 <= saved["chance"][condition][0] <= 1
    # same activities in both conditions -> identical structured-only scores
    assert saved["results"]["standard"]["svm"]["structured_only"] == saved["results"]["null_signal"]["svm"]["structured_only"]
    # the comment signal is what the NLP features use: removing it lowers NLP-only
    assert saved["results"]["null_signal"]["svm"]["nlp_only"][0] < saved["results"]["standard"]["svm"]["nlp_only"][0]
    assert saved["diagnostics"]["null_signal"]["sentiment_gap_high_low"][0] < saved["diagnostics"]["standard"]["sentiment_gap_high_low"][0]
    assert len(saved["readings"]) >= 2 and any("Null-signal" in r for r in saved["readings"])
    assert saved["warnings"]


def test_readings_are_computed_from_the_numbers():
    import sensitivity

    names = {"random_forest": "Random Forest"}
    base = {"structured_only": [0.65, 0.02], "nlp_only": [0.63, 0.04], "combined": [0.69, 0.03]}
    chance = {"null_signal": [0.33, 0.01]}
    # NLP-only above chance, text-only at chance -> explained by the comment count
    summary = {"standard": {"random_forest": base},
               "null_signal": {"random_forest": {"structured_only": [0.65, 0.02], "nlp_only": [0.39, 0.04],
                                                 "combined": [0.64, 0.01], "nlp_text_only": [0.36, 0.04]}}}
    text = " ".join(sensitivity.readings(summary, chance, "random_forest", names))
    assert "excess comes from n_comments" in text and "does not manufacture value" in text
    # text-only also clearly above chance -> flagged
    summary["null_signal"]["random_forest"]["nlp_text_only"] = [0.45, 0.04]
    text = " ".join(sensitivity.readings(summary, chance, "random_forest", names))
    assert "investigate before reporting" in text and "does not manufacture value" not in text
    # rater noise: kappa shown, trend computed
    summary = {"standard": {"random_forest": base},
               "label_noise_1.5": {"random_forest": dict(base, combined=[0.67, 0.02])},
               "label_noise_2.0": {"random_forest": dict(base, combined=[0.67, 0.03])}}
    diag = {"standard": {"rater_kappa": [0.67, 0.03]}, "label_noise_1.5": {"rater_kappa": [0.53, 0.03]},
            "label_noise_2.0": {"rater_kappa": [0.41, 0.02]}}
    text = " ".join(sensitivity.readings(summary, {}, "random_forest", names, diag))
    assert "rater κ ×1.0 0.67, ×1.5 0.53, ×2.0 0.41" in text and "does not fall steadily" in text


def test_sensitivity_rejects_unknown_conditions_and_forecast_results(tmp_path):
    import sensitivity

    with pytest.raises(ValueError):
        sensitivity.run(sensitivity.parse_args(["--out", str(tmp_path), "--conditions", "standard,typo", "--quick"]))
    forecast = tmp_path / "forecast.json"
    forecast.write_text(json.dumps({"forecast": {}}), encoding="utf-8")
    with pytest.raises(ValueError):
        sensitivity.load_params(str(forecast))
