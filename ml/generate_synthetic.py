"""
4CESO synthetic data generator  —  DEMONSTRATION DATA ONLY.

Produces outreach ACTIVITY records (unit of analysis = one activity / batch) for
four coded institutions (School A–D), AY 2021-2022 to AY 2025-2026, with
participant comments and two simulated expert ratings per activity.

Design rules (so the ML demo is honest, not circular):
- Every activity has a hidden latent quality q. Observable features (attendance,
  ratings, comments) are noisy signals of q.
- The target label comes from an expert-rubric score computed from q plus
  rater noise and from objectives_achieved — NOT from thresholds on the model's
  own input features. Two raters disagree sometimes (Cohen's kappa is reportable).
- School C uses a 1–4 rating scale (others 1–5) to demonstrate harmonization.
- Class mix is deliberately imbalanced (~High 45%, Moderate 35%, Low 20%).

Usage:  python ml/generate_synthetic.py --n 520 --seed 42 --out ml/data

Sensitivity options (CLAUDE.md §23 B4). The DEFAULTS reproduce the shipped seed-42 files byte-for-byte
(pytest compares SHA-256):
  --comment-signal on|off   off = NULL-SIGNAL control: comment polarity (and therefore the negative topics)
                            no longer depends on activity quality. Each activity's comments use an independent
                            latent value (same spread as quality) from a separate random stream. The activities
                            file is identical to the "on" output for the same seed, with the same number of
                            comments per activity; only the comment texts change.
  --label-noise <m>         multiplies the simulated raters' noise (default 1.0). Labels and rater agreement get
                            noisier as m grows. Because previous_class is the previous run's final label (and it
                            nudges the next run's quality), later activities of a program also change.
  --label-flip <p>          FINAL-LABEL noise (default 0): each final label is replaced, with probability p, by one of
                            the two other classes, drawn from a separate random stream. Only effectiveness_class
                            changes; features, comments, rater columns and previous_class stay identical to the
                            output without flips for the same seed.
"""
import argparse, csv, os, random
import numpy as np

PROGRAM_TYPES = ["Literacy", "Health", "Livelihood", "Environment", "Digital Literacy", "Disaster Preparedness"]
COMMUNITY_TYPES = ["Barangay", "Public School", "NGO / Foundation", "Parish", "LGU Office"]
BENEFICIARY_GROUPS = ["Youth", "Women", "Senior Citizens", "Out-of-School Youth", "Parents", "Teachers"]
CITIES = ["Manila", "Caloocan City", "Quezon City", "Pasay City", "Malabon City", "Valenzuela City"]
SCHOOLS = {"SCH-A": dict(effect=0.15, scale=5), "SCH-B": dict(effect=0.0, scale=5),
           "SCH-C": dict(effect=-0.10, scale=4), "SCH-D": dict(effect=-0.05, scale=5)}
TYPE_EFFECT = {"Literacy": 0.15, "Health": 0.10, "Livelihood": 0.0, "Environment": -0.10,
               "Digital Literacy": 0.05, "Disaster Preparedness": -0.05}
ACADEMIC_YEARS = ["2021-2022", "2022-2023", "2023-2024", "2024-2025", "2025-2026"]
COLLEGES = ["College of Computing", "College of Engineering", "College of Education",
            "College of Business", "College of Nursing", "College of Arts and Sciences"]

# Comment fragments by topic and polarity (English + Taglish).
TOPICS = {
    "time": {"pos": ["The schedule was well planned.", "Sakto lang ang oras, hindi nakakapagod."],
             "neg": ["The session was too short.", "Sana mas mahaba ang oras.", "We started very late and waited a long time."]},
    "venue": {"pos": ["The venue was comfortable and clean.", "Maganda at maaliwalas ang lugar."],
              "neg": ["The venue was too hot and crowded.", "Mainit sa venue at kulang ang upuan."]},
    "materials": {"pos": ["The handouts and materials were very useful.", "Malinaw ang mga materials, salamat!"],
                  "neg": ["There were not enough materials for everyone.", "Kulang ang modules na naibigay."]},
    "facilitators": {"pos": ["The facilitators were friendly and knowledgeable.", "Magaling magturo ang mga speakers, masaya kami."],
                     "neg": ["The speaker was hard to understand.", "Hindi malinaw magpaliwanag ang facilitator."]},
    "relevance": {"pos": ["The topic is very helpful for our daily life.", "Napakalaking tulong nito sa amin."],
                  "neg": ["The topic was not relevant to our needs.", "Hindi namin magagamit ang itinuro."]},
    "organization": {"pos": ["Everything was well organized.", "Maayos ang registration at pag-assist."],
                     "neg": ["The registration was disorganized.", "Magulo ang pila at walang nag-assist."]},
}
NEUTRAL = ["Okay lang.", "It was fine.", "No comment.", "Sana maulit ulit sa susunod na taon.", "Attended with my neighbors."]

def clip(x, lo, hi): return max(lo, min(hi, x))

def make_comment(rng, q):
    p_pos = 1 / (1 + np.exp(-2.2 * q))            # better activities -> more positive comments
    r = rng.random()
    topic = rng.choice(list(TOPICS))
    if r < 0.12: return rng.choice(NEUTRAL), topic, "neu"
    if rng.random() < p_pos:
        txt = rng.choice(TOPICS[topic]["pos"]); pol = "pos"
    else:
        txt = rng.choice(TOPICS[topic]["neg"]); pol = "neg"
    if rng.random() < 0.25:                       # some comments mention a second topic
        t2 = rng.choice(list(TOPICS)); txt += " " + rng.choice(TOPICS[t2]["pos" if rng.random() < p_pos else "neg"])
    return txt, topic, pol

def rubric_score(q, objectives, rng, label_noise=1.0):
    """Simulated expert: judges mainly evidence of outcomes (objectives) and overall quality."""
    obj_pts = {"Fully": 1.0, "Partly": 0.0, "Not": -1.2}[objectives]
    return 0.65 * q + 0.45 * obj_pts + rng.normal(0, 0.28 * label_noise)

def to_class(s):
    return "HIGH" if s >= 0.22 else ("MODERATE" if s >= -0.62 else "LOW")

NULL_STREAM_OFFSET = 7919   # separate random stream for the null-signal comments
FLIP_STREAM_OFFSET = 104729  # separate random stream for final-label flips


def generate(n=520, seed=42, comment_signal="on", label_noise=1.0, label_flip=0.0):
    """Returns (activities, comments) as lists of dicts. Defaults = the shipped demonstration data."""
    if comment_signal not in ("on", "off"):
        raise ValueError("comment_signal must be 'on' or 'off'")
    if not label_noise > 0:
        raise ValueError("label_noise must be > 0")
    if not 0 <= label_flip < 1:
        raise ValueError("label_flip must be in [0, 1)")
    flip_rng = random.Random(seed + FLIP_STREAM_OFFSET)
    a = argparse.Namespace(n=n, seed=seed)
    rng = random.Random(a.seed); nrng = np.random.default_rng(a.seed)
    # null-signal control: comments come from their own streams, so the activity stream is unchanged
    null_rng = random.Random(a.seed + NULL_STREAM_OFFSET)
    null_nrng = np.random.default_rng(a.seed + NULL_STREAM_OFFSET)

    activities, comments, ratings = [], [], []
    program_runs = {}   # (school, program title) -> last class, for repeat/previous_class
    titles = {t: [f"{t} Program {i}" for i in range(1, 7)] for t in PROGRAM_TYPES}
    for i in range(a.n):
        school = rng.choice(list(SCHOOLS)); cfg = SCHOOLS[school]
        ptype = rng.choice(PROGRAM_TYPES); title = rng.choice(titles[ptype])
        ay = ACADEMIC_YEARS[min(4, int(i / a.n * 5))]
        year = int(ay[:4]) + (1 if rng.random() < 0.55 else 0)
        month = rng.randint(1, 12)
        key = (school, title); prev = program_runs.get(key)
        q = nrng.normal(0, 0.8) + cfg["effect"] + TYPE_EFFECT[ptype] + (0.15 if prev == "HIGH" else -0.15 if prev == "LOW" else 0)
        target = rng.choice([20, 25, 30, 40, 50, 60, 80, 100])
        att = clip(0.70 + 0.14 * q + nrng.normal(0, 0.12), 0.15, 1.0)
        actual = max(3, round(target * att))
        resp_rate = clip(0.65 + 0.08 * q + nrng.normal(0, 0.12), 0.2, 1.0)
        n_resp = max(3, round(actual * resp_rate))
        smax = cfg["scale"]
        def rating(bias=0.0):
            base = 0.72 + 0.10 * q + bias + nrng.normal(0, 0.07)       # 0..1 latent
            return round(clip(1 + base * (smax - 1), 1, smax), 2)
        mean_rating = rating(); mean_sat = rating(0.02)
        objectives = "Fully" if q + nrng.normal(0, 0.6) > 0.2 else ("Partly" if q + nrng.normal(0, 0.6) > -0.7 else "Not")
        # two simulated raters
        r1 = to_class(rubric_score(q, objectives, nrng, label_noise)); r2 = to_class(rubric_score(q, objectives, nrng, label_noise))
        final = r1 if r1 == r2 else to_class(0.65 * q + 0.45 * {"Fully": 1, "Partly": 0, "Not": -1.2}[objectives])
        aid = f"{school}-{year}-{i+1:04d}"
        activities.append(dict(activity_code=aid, institution_code=school, college=rng.choice(COLLEGES),
            program_title=title, program_type=ptype, academic_year=ay, month=month, year=year,
            partner_community_type=rng.choice(COMMUNITY_TYPES), city=rng.choice(CITIES),
            beneficiary_group=rng.choice(BENEFICIARY_GROUPS), target_participants=target,
            actual_participants=actual, evaluation_responses=n_resp, rating_scale_max=smax,
            mean_rating=mean_rating, mean_satisfaction=mean_sat, is_repeat=int(prev is not None),
            previous_class=prev or "", objectives_achieved=objectives, label_rater_1=r1, label_rater_2=r2,
            effectiveness_class=final, is_synthetic=1))
        if label_flip > 0 and flip_rng.random() < label_flip:
            # only the exported final label is flipped; program history (previous_class, quality) is unchanged
            activities[-1]["effectiveness_class"] = flip_rng.choice([c for c in ("HIGH", "MODERATE", "LOW") if c != final])
        program_runs[key] = final
        null_q = null_nrng.normal(0, 0.8) if comment_signal == "off" else None
        for _ in range(max(2, round(n_resp * rng.uniform(0.3, 0.7)))):
            txt, topic, pol = make_comment(rng, q)
            if null_q is not None:
                # null-signal: the standard comment above is drawn and discarded so that the activity stream
                # stays aligned (identical activities file); the comment kept is unrelated to quality q
                txt, topic, pol = make_comment(null_rng, null_q)
            comments.append(dict(activity_code=aid, comment=txt, generator_topic=topic, generator_polarity=pol, is_synthetic=1))
    return activities, comments


def write_csv(out, activities, comments):
    os.makedirs(out, exist_ok=True)

    def write(name, rows):
        with open(os.path.join(out, name), "w", newline="", encoding="utf-8") as f:
            w = csv.DictWriter(f, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)
    write("synthetic_activities.csv", activities); write("synthetic_comments.csv", comments)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--n", type=int, default=520); ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--out", default="ml/data")
    ap.add_argument("--comment-signal", choices=["on", "off"], default="on")
    ap.add_argument("--label-noise", type=float, default=1.0)
    ap.add_argument("--label-flip", type=float, default=0.0)
    a = ap.parse_args()
    activities, comments = generate(a.n, a.seed, a.comment_signal, a.label_noise, a.label_flip)
    write_csv(a.out, activities, comments)
    from collections import Counter
    print("activities", len(activities), "comments", len(comments), Counter(r["effectiveness_class"] for r in activities))

if __name__ == "__main__":
    main()
