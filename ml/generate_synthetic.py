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

def rubric_score(q, objectives, rng):
    """Simulated expert: judges mainly evidence of outcomes (objectives) and overall quality."""
    obj_pts = {"Fully": 1.0, "Partly": 0.0, "Not": -1.2}[objectives]
    return 0.65 * q + 0.45 * obj_pts + rng.normal(0, 0.28)

def to_class(s):
    return "HIGH" if s >= 0.22 else ("MODERATE" if s >= -0.62 else "LOW")

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--n", type=int, default=520); ap.add_argument("--seed", type=int, default=42)
    ap.add_argument("--out", default="ml/data")
    a = ap.parse_args()
    rng = random.Random(a.seed); nrng = np.random.default_rng(a.seed)
    os.makedirs(a.out, exist_ok=True)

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
        r1 = to_class(rubric_score(q, objectives, nrng)); r2 = to_class(rubric_score(q, objectives, nrng))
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
        program_runs[key] = final
        for _ in range(max(2, round(n_resp * rng.uniform(0.3, 0.7)))):
            txt, topic, pol = make_comment(rng, q)
            comments.append(dict(activity_code=aid, comment=txt, generator_topic=topic, generator_polarity=pol, is_synthetic=1))

    def write(name, rows):
        with open(os.path.join(a.out, name), "w", newline="", encoding="utf-8") as f:
            w = csv.DictWriter(f, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)
    write("synthetic_activities.csv", activities); write("synthetic_comments.csv", comments)
    from collections import Counter
    print("activities", len(activities), "comments", len(comments), Counter(r["effectiveness_class"] for r in activities))

if __name__ == "__main__":
    main()
