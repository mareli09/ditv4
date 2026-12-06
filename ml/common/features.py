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
    "email", "is_synthetic", "program_code", "seq", "known_class", "is_target",
}

# ---------------------------------------------------------------------------------------------------------
# Early forecast (pre-activity model, CLAUDE.md §23 A3): ONLY information available before the activity.
# prev_* come only from EARLIER activities of the same program at the same institution.
# ---------------------------------------------------------------------------------------------------------
PRE_CATEGORICAL = ["program_type", "partner_community_type", "beneficiary_group", "previous_class"]
PRE_NUMERIC = [
    "log_target", "is_repeat", "n_prev_runs", "prev_attendance_rate", "prev_sentiment_mean",
    "prev_rating_scaled", "prev_mean_attendance_rate", "month",
]
# Outcomes of the activity itself are unknown at registration: never inputs of the pre-activity model.
POST_ACTIVITY_COLUMNS = {
    "actual_participants", "evaluation_responses", "mean_rating", "mean_satisfaction", "attendance_count",
    "attendance_rate", "log_participants", "response_rate", "rating_scaled", "satisfaction_scaled",
    "sentiment_mean", "pct_positive", "pct_negative", "n_comments",
}
# the start month is known at registration, so it is allowed in the pre-activity feature set only
PRE_FORBIDDEN_FEATURES = (FORBIDDEN_FEATURES - {"month"}) | POST_ACTIVITY_COLUMNS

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


def pre_feature_list():
    return list(PRE_NUMERIC) + list(PRE_CATEGORICAL)


def assert_no_leakage(features, feature_set="full"):
    forbidden = PRE_FORBIDDEN_FEATURES if feature_set == "pre" else FORBIDDEN_FEATURES
    bad = sorted(set(features) & forbidden)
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


def _order_keys(a):
    """Chronological order of activities: Laravel's `seq` (rank by start date, then id) when present,
    else year/month from a source CSV with the row position as tie-breaker."""
    pos = pd.Series(np.arange(len(a), dtype=float), index=a.index)
    if "seq" in a.columns and pd.to_numeric(a["seq"], errors="coerce").notna().all():
        return pd.to_numeric(a["seq"], errors="coerce").astype(float) * 1e6 + pos
    year = pd.to_numeric(a["year"], errors="coerce").fillna(0) if "year" in a.columns else 0
    month = pd.to_numeric(a["month"], errors="coerce").fillna(0) if "month" in a.columns else 0
    return (year * 100 + month).astype(float) * 1e6 + pos


def build_pre_features(activities, scored_comments=None):
    """Pre-activity feature table for the early forecast (rows = activities, index = activity_code).

    For each activity, prev_* and previous_class use only the activities of the same program
    (program_code, else program_title) at the same institution that come strictly EARLIER in time.
    A later activity therefore never changes an activity's features. Missing values stay NaN and are
    median-imputed inside the model pipeline.
    """
    a = activities.copy().reset_index(drop=True)
    a["activity_code"] = a["activity_code"].astype(str)

    # outcome summaries of each activity: used only as HISTORY for later activities
    attendance = _safe_ratio(a["actual_participants"], a["target_participants"])
    rating = _scaled(a["mean_rating"], a["rating_scale_max"])
    sentiment = pd.Series(np.nan, index=a.index)
    if scored_comments is not None and len(scored_comments):
        per_activity = scored_comments.groupby(scored_comments["activity_code"].astype(str))["compound"].mean()
        sentiment = a["activity_code"].map(per_activity).astype(float)
    known_col = "known_class" if "known_class" in a.columns else "effectiveness_class"
    known = (a[known_col] if known_col in a.columns else pd.Series("", index=a.index)).astype(object).fillna("").astype(str).str.upper()
    known = known.where(known.isin(CLASSES), "NONE")

    program = a["program_code"] if "program_code" in a.columns else a.get("program_title", pd.Series("", index=a.index))
    program = program.astype(object).fillna("").astype(str).str.strip()
    institution = a.get("institution_code", pd.Series("", index=a.index)).astype(object).fillna("").astype(str)
    # an activity without a program has no history
    group = np.where(program != "", institution + "|" + program, "__single__|" + a["activity_code"])
    order = _order_keys(a)

    out = pd.DataFrame(index=a.index)
    out["n_prev_runs"] = 0.0
    out["prev_attendance_rate"] = np.nan
    out["prev_sentiment_mean"] = np.nan
    out["prev_rating_scaled"] = np.nan
    out["prev_mean_attendance_rate"] = np.nan
    out["previous_class"] = "NONE"
    for _, idx in pd.Series(a.index, index=a.index).groupby(group):
        ordered = sorted(idx.tolist(), key=lambda i: order[i])
        for pos, i in enumerate(ordered):
            earlier = [j for j in ordered[:pos] if order[j] < order[i]]
            if not earlier:
                continue
            last = earlier[-1]
            out.at[i, "n_prev_runs"] = float(len(earlier))
            out.at[i, "prev_attendance_rate"] = attendance[last]
            out.at[i, "prev_sentiment_mean"] = sentiment[last]
            out.at[i, "prev_rating_scaled"] = rating[last]
            out.at[i, "prev_mean_attendance_rate"] = attendance[earlier].mean()
            out.at[i, "previous_class"] = known[last]

    for col in ["program_type", "partner_community_type", "beneficiary_group"]:
        out[col] = a[col].fillna("Unknown").replace("", "Unknown").astype(str)
    out["is_repeat"] = (out["n_prev_runs"] > 0).astype(float)
    out["log_target"] = np.log1p(pd.to_numeric(a["target_participants"], errors="coerce").clip(lower=0))
    month = pd.to_numeric(a["month"], errors="coerce") if "month" in a.columns else pd.Series(np.nan, index=a.index)
    out["month"] = month.where(month.between(1, 12))
    out.index = pd.Index(a["activity_code"], name="activity_code")
    cols = pre_feature_list()
    assert_no_leakage(cols, "pre")
    return out[cols]


def build_feature_table(activities, scored_comments, topic_model, feature_set="full"):
    """Feature table aligned with the activities order.

    feature_set="full": classifier features (columns = feature_list(k)).
    feature_set="pre":  early-forecast features (columns = pre_feature_list()); topic_model is not used.
    """
    if feature_set == "pre":
        return build_pre_features(activities, scored_comments)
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
