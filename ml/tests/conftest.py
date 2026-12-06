import os
import sys

import pandas as pd
import pytest

ML_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ML_ROOT)

EXPORT_COLUMNS = [
    "activity_code", "institution_code", "academic_year", "program_type", "partner_community_type",
    "beneficiary_group", "previous_class", "is_repeat", "target_participants", "actual_participants",
    "evaluation_responses", "rating_scale_max", "mean_rating", "mean_satisfaction", "effectiveness_class",
    "is_synthetic",
]


@pytest.fixture(scope="session")
def synthetic():
    acts = pd.read_csv(os.path.join(ML_ROOT, "data", "synthetic_activities.csv"))
    comments = pd.read_csv(os.path.join(ML_ROOT, "data", "synthetic_comments.csv"))
    return acts, comments


def write_export(directory, acts, comments):
    os.makedirs(directory, exist_ok=True)
    acts[EXPORT_COLUMNS].to_csv(os.path.join(directory, "activities.csv"), index=False)
    comments[["activity_code", "comment"]].to_csv(os.path.join(directory, "comments.csv"), index=False)
    return str(directory)


@pytest.fixture
def export_dir(tmp_path, synthetic):
    acts, comments = synthetic
    acts = acts.iloc[:240]
    comments = comments[comments.activity_code.isin(acts.activity_code)]
    return write_export(tmp_path / "input", acts, comments)
