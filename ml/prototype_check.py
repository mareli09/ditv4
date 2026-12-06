"""Quick feasibility check of the 4CESO ML design on synthetic data (not the production pipeline)."""
import re, sys, numpy as np, pandas as pd
from vaderSentiment.vaderSentiment import SentimentIntensityAnalyzer
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.decomposition import NMF
from sklearn.compose import ColumnTransformer
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from sklearn.pipeline import Pipeline
from sklearn.model_selection import RepeatedStratifiedKFold, cross_validate
from sklearn.ensemble import RandomForestClassifier
from sklearn.svm import SVC
from sklearn.naive_bayes import GaussianNB
from sklearn.neighbors import KNeighborsClassifier
from scipy.stats import friedmanchisquare

A = pd.read_csv("ml/data/synthetic_activities.csv"); C = pd.read_csv("ml/data/synthetic_comments.csv")
sia = SentimentIntensityAnalyzer()
for line in open("ml/lexicon/tl_lexicon.tsv", encoding="utf-8"):
    if line.startswith("#") or not line.strip(): continue
    w, v = line.split("\t"); sia.lexicon[w] = float(v)
C["score"] = C.comment.map(lambda t: sia.polarity_scores(t)["compound"])
C["label"] = np.where(C.score >= 0.05, "pos", np.where(C.score <= -0.05, "neg", "neu"))
acc = (C.label == C.generator_polarity).mean(); print(f"lexicon agreement with generator polarity: {acc:.2f}")
stop = {"the","and","was","were","a","to","of","for","we","our","it","is","ang","sa","at","na","ng","mga","ko","kami","sana","very","too","not","hindi"}
clean = C.comment.str.lower().map(lambda t: " ".join(w for w in re.findall(r"[a-zñ]+", t) if w not in stop and len(w) > 2))
tf = TfidfVectorizer(min_df=3); X = tf.fit_transform(clean)
nmf = NMF(n_components=6, random_state=0, max_iter=500); W = nmf.fit_transform(X)
terms = tf.get_feature_names_out()
for k, comp in enumerate(nmf.components_): print("topic", k, [terms[i] for i in comp.argsort()[-5:][::-1]])
T = pd.DataFrame(W / (W.sum(1, keepdims=True) + 1e-9), columns=[f"topic_{k}" for k in range(6)]); T["activity_code"] = C.activity_code
agg = C.groupby("activity_code").agg(sentiment_mean=("score","mean"), pct_positive=("label", lambda s:(s=="pos").mean()), pct_negative=("label", lambda s:(s=="neg").mean()))
agg = agg.join(T.groupby("activity_code").mean())
D = A.set_index("activity_code").join(agg).reset_index()
D["attendance_rate"] = D.actual_participants / D.target_participants
D["response_rate"] = D.evaluation_responses / D.actual_participants
D["rating_scaled"] = (D.mean_rating - 1) / (D.rating_scale_max - 1)
D["satisfaction_scaled"] = (D.mean_satisfaction - 1) / (D.rating_scale_max - 1)
D["log_participants"] = np.log1p(D.actual_participants)
D["previous_class"] = D.previous_class.fillna("NONE")
num = ["attendance_rate","response_rate","rating_scaled","satisfaction_scaled","log_participants","is_repeat","sentiment_mean","pct_positive","pct_negative"] + [f"topic_{k}" for k in range(6)]
cat = ["program_type","partner_community_type","beneficiary_group","previous_class"]
y = D.effectiveness_class
pre = ColumnTransformer([("num", StandardScaler(), num), ("cat", OneHotEncoder(handle_unknown="ignore", sparse_output=False), cat)])
models = {"Random Forest": RandomForestClassifier(n_estimators=300, class_weight="balanced", random_state=0),
          "SVM": SVC(kernel="rbf", C=1.0, class_weight="balanced"),
          "Naive Bayes": GaussianNB(),
          "KNN": KNeighborsClassifier(n_neighbors=11, weights="distance")}
cv = RepeatedStratifiedKFold(n_splits=5, n_repeats=5, random_state=0); scores = {}
for name, m in models.items():
    r = cross_validate(Pipeline([("pre", pre), ("clf", m)]), D[num+cat], y, cv=cv, scoring=["accuracy","f1_macro","recall_macro"])
    scores[name] = r["test_f1_macro"]
    print(f"{name:13s} acc={r['test_accuracy'].mean():.3f} macroF1={r['test_f1_macro'].mean():.3f}±{r['test_f1_macro'].std():.3f}")
print("Friedman p =", friedmanchisquare(*scores.values()).pvalue)
# structured-only vs with NLP (novelty item 4)
num_s = [c for c in num if not (c.startswith("topic") or c.startswith("sentiment") or c.startswith("pct_"))]
pre_s = ColumnTransformer([("num", StandardScaler(), num_s), ("cat", OneHotEncoder(handle_unknown="ignore", sparse_output=False), cat)])
r = cross_validate(Pipeline([("pre", pre_s), ("clf", models["Random Forest"])]), D[num_s+cat], y, cv=cv, scoring="f1_macro")
print(f"RF structured-only macroF1={r['test_score'].mean():.3f}")
from sklearn.metrics import cohen_kappa_score
print("rater kappa:", round(cohen_kappa_score(D.label_rater_1, D.label_rater_2), 3))
