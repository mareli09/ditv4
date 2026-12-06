import numpy as np
import pandas as pd
import pytest

from common.features import (FORBIDDEN_FEATURES, assert_no_leakage, build_feature_table, build_structured,
                             feature_list, score_comments)
from common.nlp import SentimentAnalyzer, TopicModel, strip_pii, tokenize


def test_rating_scale_harmonization():
    acts = pd.DataFrame({
        "activity_code": ["a", "b"], "program_type": ["Health", "Health"],
        "partner_community_type": ["Parish", "Parish"], "beneficiary_group": ["Youth", "Youth"],
        "target_participants": [40, 40], "actual_participants": [20, 20], "evaluation_responses": [10, 10],
        "rating_scale_max": [5, 4], "mean_rating": [5.0, 4.0], "mean_satisfaction": [3.0, 2.5],
    })
    s = build_structured(acts)
    # the top of a 1-5 scale and the top of a 1-4 scale both map to 1.0
    assert s.loc["a", "rating_scaled"] == pytest.approx(1.0)
    assert s.loc["b", "rating_scaled"] == pytest.approx(1.0)
    assert s.loc["a", "satisfaction_scaled"] == pytest.approx(0.5)
    assert s.loc["b", "satisfaction_scaled"] == pytest.approx(0.5)
    assert s.loc["a", "attendance_rate"] == pytest.approx(0.5)
    assert s.loc["a", "response_rate"] == pytest.approx(0.5)
    assert s.loc["a", "log_participants"] == pytest.approx(np.log1p(20))
    assert s.loc["a", "previous_class"] == "NONE"


def test_feature_list_has_no_forbidden_columns():
    for k in (4, 6, 10):
        assert not set(feature_list(k)) & FORBIDDEN_FEATURES


def test_leakage_guard_rejects_label_evidence():
    with pytest.raises(ValueError):
        assert_no_leakage(["attendance_rate", "objectives_achieved"])
    with pytest.raises(ValueError):
        assert_no_leakage(["effectiveness_class"])


def test_feature_table_ignores_label_evidence_columns(synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:60]
    comments = comments[comments.activity_code.isin(acts.activity_code)]
    scored = score_comments(comments, SentimentAnalyzer())
    tm = TopicModel(k=6, seed=42).fit(scored.comment.tolist())
    X = build_feature_table(acts, scored, tm)
    assert list(X.columns) == feature_list(6)
    for col in ("objectives_achieved", "label_rater_1", "label_rater_2", "effectiveness_class",
                "institution_code", "activity_code", "academic_year", "month", "year", "program_title"):
        assert col not in X.columns
    assert len(X) == len(acts)
    assert X["n_comments"].sum() == len(comments)


def test_features_identical_for_train_and_predict(synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:50]
    comments = comments[comments.activity_code.isin(acts.activity_code)]
    scored = score_comments(comments)
    tm = TopicModel(k=6, seed=42).fit(scored.comment.tolist())
    X1 = build_feature_table(acts, scored, tm)
    X2 = build_feature_table(acts.drop(columns=["effectiveness_class", "objectives_achieved"]), score_comments(comments), tm)
    pd.testing.assert_frame_equal(X1, X2)


def test_preprocessing_strips_pii_and_stop_words():
    text = "Salamat po! Email me at juan@example.com or call 0917 123 4567, see https://x.y @maria"
    cleaned = strip_pii(text)
    assert "@" not in cleaned and "0917" not in cleaned and "https" not in cleaned
    tokens = tokenize("Ang ganda ng venue at sa mga facilitators po")
    assert "ang" not in tokens and "po" not in tokens and "venue" in tokens


def test_lexicon_extension_and_labels():
    sa = SentimentAnalyzer()
    assert sa.score("Maganda at maaliwalas ang lugar.")[1] == "positive"
    assert sa.score("Magulo ang pila at walang nag-assist.")[1] == "negative"
    assert sa.label(0.0) == "neutral"
    assert sa.label(0.05) == "positive" and sa.label(-0.05) == "negative"
