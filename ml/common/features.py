"""
The ONE feature builder used by train.py AND predict.py (identical transforms). CLAUDE.md §8.

Input export (written by Laravel, anonymized):
  activities.csv  activity_code, institution_code, academic_year, program_type, partner_community_type,
                  beneficiary_group, previous_class, is_repeat, target_participants, actual_participants,
                  evaluation_responses, rating_scale_max, mean_rating, mean_satisfaction,
                  effectiveness_class (blank when predicting), is_synthetic
  comments.csv    activity_code, comment
"""
import numpy as np
import pandas as pd
from sklearn.compose import ColumnTransformer
from sklearn.impute import SimpleImputer
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler

from .nlp import SentimentAnalyzer

CLASSES = ["HIGH", "MODERATE", "LOW"]
PREVIOUS_CLASSES = ["HIGH", "MODERATE", "LOW", "NONE"]

CATEGORICAL = ["program_type", "partner_community_type", "beneficiary_group", "previous_class"]
STRUCTURED_NUMERIC = [
    "is_repeat", "attendance_rate", "log_participants", "response_rate", "rating_scaled", "satisfaction_scaled",
]
SENTIMENT_NUMERIC = ["sentiment_mean", "pct_positive", "pct_negative", "n_comments"]

# Columns that must NEVER be model inputs (label evidence, identifiers, dates, titles, people).
FORBIDDEN_FEATURES = {
    "objectives_achieved", "label_rater_1", "label_rater_2", "rater_score", "rater_scores", "total_score",
    "effectiveness_class", "final_class", "institution_code", "activity_code", "academic_year", "month",
    "year", "start_date", "end_date", "date", "program_title", "title", "user_id", "rater_id", "name",
    "email", "is_synthetic",
}

REQUIRED_ACTIVITY_COLUMNS = [
    "activity_code", "program_type", "partner_community_type", "beneficiary_group", "target_participants",
    "actual_participants", "evaluation_responses", "rating_scale_max", "mean_rating", "mean_satisfaction",
]


def topic_columns(k):
    return [f"topic_{i}" for i in range(int(k))]


def nlp_numeric(k):
    return SENTIMENT_NUMERIC + topic_columns(k)


def feature_groups(k):
    """Feature lists for the full model and the ablation variants."""
    return {
        "combined": {"numeric": STRUCTURED_NUMERIC + nlp_numeric(k), "categorical": list(CATEGORICAL)},
        "structured_only": {"numeric": list(STRUCTURED_NUMERIC), "categorical": list(CATEGORICAL)},
        "nlp_only": {"numeric": nlp_numeric(k), "categorical": []},
    }


def feature_list(k):
    g = feature_groups(k)["combined"]
    return g["numeric"] + g["categorical"]


def assert_no_leakage(features):
    bad = sorted(set(features) & FORBIDDEN_FEATURES)
    if bad:
        raise ValueError(f"Leakage guard: forbidden columns used as features: {bad}")


def _safe_ratio(num, den):
    num = pd.to_numeric(num, errors="coerce")
    den = pd.to_numeric(den, errors="coerce")
    out = num / den.where(den > 0)
    return out.clip(lower=0, upper=1)


def _scaled(value, scale_max):
    value = pd.to_numeric(value, errors="coerce")
    scale_max = pd.to_numeric(scale_max, errors="coerce").fillna(5)
    # (mean - 1) / (scale_max - 1): harmonizes 1-4 and 1-5 scales across schools
    return ((value - 1) / (scale_max - 1).where(scale_max > 1)).clip(lower=0, upper=1)


def build_structured(activities):
    """Structured features per activity (index = activity_code)."""
    a = activities.copy()
    a["activity_code"] = a["activity_code"].astype(str)
    a = a.set_index("activity_code")
    out = pd.DataFrame(index=a.index)
    for col in ["program_type", "partner_community_type", "beneficiary_group"]:
        out[col] = a[col].fillna("Unknown").replace("", "Unknown").astype(str)
    prev = a["previous_class"] if "previous_class" in a else pd.Series("NONE", index=a.index)
    prev = prev.fillna("NONE").astype(str).str.upper().replace("", "NONE")
    out["previous_class"] = prev.where(prev.isin(PREVIOUS_CLASSES), "NONE")
    if "is_repeat" in a:
        out["is_repeat"] = pd.to_numeric(a["is_repeat"], errors="coerce").fillna(0).astype(int)
    else:
        out["is_repeat"] = (out["previous_class"] != "NONE").astype(int)
    out["attendance_rate"] = _safe_ratio(a["actual_participants"], a["target_participants"])
    out["log_participants"] = np.log1p(pd.to_numeric(a["actual_participants"], errors="coerce").clip(lower=0))
    out["response_rate"] = _safe_ratio(a["evaluation_responses"], a["actual_participants"])
    out["rating_scaled"] = _scaled(a["mean_rating"], a["rating_scale_max"])
    out["satisfaction_scaled"] = _scaled(a["mean_satisfaction"], a["rating_scale_max"])
    return out


def score_comments(comments, analyzer=None):
    """Adds compound + label columns (lexicon sentiment) to a comments frame."""
    analyzer = analyzer or SentimentAnalyzer()
    c = comments.copy()
    c["activity_code"] = c["activity_code"].astype(str)
    c["comment"] = c["comment"].fillna("").astype(str)
    scores = [analyzer.score(t) for t in c["comment"]]
    c["compound"] = [s[0] for s in scores]
    c["label"] = [s[1] for s in scores]
    return c


def build_nlp(activity_codes, scored_comments, topic_model):
    """Activity-level NLP features: sentiment_mean, pct_positive, pct_negative, n_comments, topic_0..k-1."""
    k = topic_model.k
    idx = pd.Index([str(x) for x in activity_codes], name="activity_code")
    out = pd.DataFrame(0.0, index=idx, columns=nlp_numeric(k))
    if scored_comments is None or len(scored_comments) == 0:
        return out
    c = scored_comments[scored_comments["activity_code"].isin(idx)].copy()
    if len(c) == 0:
        return out
    W = topic_model.transform(c["comment"].tolist())
    for i, col in enumerate(topic_columns(k)):
        c[col] = W[:, i]
    c["is_pos"] = (c["label"] == "positive").astype(float)
    c["is_neg"] = (c["label"] == "negative").astype(float)
    g = c.groupby("activity_code")
    agg = pd.DataFrame({
        "sentiment_mean": g["compound"].mean(),
        "pct_positive": g["is_pos"].mean(),
        "pct_negative": g["is_neg"].mean(),
        "n_comments": g.size().astype(float),
    })
    agg = agg.join(g[topic_columns(k)].mean())
    out.update(agg)
    return out


def build_feature_table(activities, scored_comments, topic_model):
    """Full feature table (rows = activities, columns = feature_list(k)), aligned with the activities order."""
    structured = build_structured(activities)
    nlp = build_nlp(structured.index, scored_comments, topic_model)
    X = structured.join(nlp)
    cols = feature_list(topic_model.k)
    assert_no_leakage(cols)
    return X[cols]


def make_preprocessor(numeric, categorical):
    transformers = []
    if numeric:
        transformers.append(("num", Pipeline([
            ("impute", SimpleImputer(strategy="median")),
            ("scale", StandardScaler()),
        ]), list(numeric)))
    if categorical:
        transformers.append(("cat", OneHotEncoder(handle_unknown="ignore", sparse_output=False), list(categorical)))
    return ColumnTransformer(transformers)


def missing_report(activities, fields=None):
    fields = fields or [c for c in REQUIRED_ACTIVITY_COLUMNS if c in activities.columns]
    report = {}
    for f in fields:
        col = activities[f]
        report[f] = int((col.isna() | (col.astype(str).str.strip() == "")).sum())
    return report
