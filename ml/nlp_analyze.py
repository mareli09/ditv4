"""
Per-comment lexicon sentiment + feedback-analysis topics (php artisan ml:analyze-feedback).

  python ml/nlp_analyze.py --in comments.csv --out sentiments.csv [--topics-out topics.json --k 6 --seed 42]

comments.csv:   id, activity_id, comment            (consented / approved-import comments only)
sentiments.csv: id, compound, label, topic_index     (topic_index = dominant topic, blank if none)
topics.json:    {"k", "lexicon_version", "topics": [{"index", "terms"}], "activity_weights": {activity_id: [w...]}}
"""
import argparse
import json
import sys

import numpy as np
import pandas as pd

from common.nlp import LEXICON_VERSION, SentimentAnalyzer, TopicModel


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--in", dest="inp", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--topics-out")
    ap.add_argument("--k", type=int, default=6)
    ap.add_argument("--seed", type=int, default=42)
    a = ap.parse_args(argv)

    if not 4 <= a.k <= 10:
        print("k must be between 4 and 10", file=sys.stderr)
        return 2

    comments = pd.read_csv(a.inp, dtype={"comment": str}, keep_default_na=False)
    for col in ("id", "comment"):
        if col not in comments.columns:
            print(f"missing column: {col}", file=sys.stderr)
            return 2

    analyzer = SentimentAnalyzer()
    scores = [analyzer.score(t) for t in comments["comment"]]
    out = pd.DataFrame({
        "id": comments["id"],
        "compound": [round(s[0], 4) for s in scores],
        "label": [s[1] for s in scores],
    })

    topic_info = {"k": a.k, "lexicon_version": LEXICON_VERSION, "topics": [], "activity_weights": {}}
    model = TopicModel(k=a.k, seed=a.seed).fit(comments["comment"].tolist())
    if model.fitted:
        W = model.transform(comments["comment"].tolist())
        dominant = np.where(W.sum(axis=1) > 0, W.argmax(axis=1), -1)
        out["topic_index"] = [int(d) if d >= 0 else "" for d in dominant]
        topic_info["topics"] = model.top_terms()
        if "activity_id" in comments.columns:
            frame = pd.DataFrame(W, columns=[f"t{i}" for i in range(a.k)])
            frame["activity_id"] = comments["activity_id"].astype(str).values
            means = frame.groupby("activity_id").mean()
            topic_info["activity_weights"] = {
                str(idx): [round(float(v), 5) for v in row] for idx, row in means.iterrows()
            }
    else:
        out["topic_index"] = ""

    out.to_csv(a.out, index=False)
    if a.topics_out:
        with open(a.topics_out, "w", encoding="utf-8") as fh:
            json.dump(topic_info, fh)
    print(json.dumps({"analyzed": int(len(out)), "topics": len(topic_info["topics"]),
                      "lexicon_version": LEXICON_VERSION}))
    return 0


if __name__ == "__main__":
    sys.exit(main())
