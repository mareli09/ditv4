"""
4CESO NLP pipeline (manuscript §4.4.3), in this order:

1. Preprocessing: lowercase, strip URLs / emails / phone numbers / @mentions (privacy),
   remove non-letters except ñ, tokenize, remove English + Filipino stop words, drop tokens < 3 chars.
   Sentiment runs on the *lightly cleaned* text (keeps negations and punctuation);
   topics run on the fully cleaned tokens.
2. Lexicon-based sentiment: VADER extended with lexicon/tl_lexicon.tsv.
   label = positive if compound >= 0.05, negative if <= -0.05, else neutral.
3. Keyword/topic extraction: TF-IDF (min_df=3) + NMF (k topics).
"""
import os
import re

import numpy as np
from sklearn.decomposition import NMF
from sklearn.feature_extraction.text import ENGLISH_STOP_WORDS, TfidfVectorizer

ML_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TL_LEXICON_PATH = os.path.join(ML_ROOT, "lexicon", "tl_lexicon.tsv")
LEXICON_VERSION = "vader-3.3.2+tl-v2"

POS_THRESHOLD = 0.05
NEG_THRESHOLD = -0.05

FILIPINO_STOP_WORDS = {
    "ang", "sa", "at", "na", "ng", "mga", "ko", "kami", "sila", "ito", "lang", "po", "yung", "nang",
    "si", "ni", "kay", "mo", "ka", "ako", "ikaw", "siya", "tayo", "kayo", "namin", "natin", "nila",
    "niya", "ninyo", "amin", "atin", "iyo", "kanila", "kaniya", "ay", "din", "rin", "pa", "ba", "naman",
    "nga", "daw", "raw", "eh", "kasi", "pero", "para", "dahil", "kung", "kapag", "may", "mayroon",
    "wala", "yan", "yun", "dito", "diyan", "doon", "ano", "sino", "saan", "kailan", "bakit", "paano",
    "opo", "oo", "hindi", "ung", "nung", "nag", "mag", "sana", "lahat", "isang", "ulit",
}
STOP_WORDS = set(ENGLISH_STOP_WORDS) | FILIPINO_STOP_WORDS

_URL = re.compile(r"(https?://\S+|www\.\S+)", re.IGNORECASE)
_EMAIL = re.compile(r"[\w.+-]+@[\w-]+\.[\w.-]+")
_MENTION = re.compile(r"@\w+")
_PHONE = re.compile(r"(\+?\d[\d\s().-]{6,}\d)")
_NON_LETTERS = re.compile(r"[^a-zñ\s]")
_SPACES = re.compile(r"\s+")


def strip_pii(text):
    """Remove URLs, e-mail addresses, @mentions and phone numbers (RA 10173 privacy)."""
    text = "" if text is None else str(text)
    text = _URL.sub(" ", text)
    text = _EMAIL.sub(" ", text)
    text = _MENTION.sub(" ", text)
    text = _PHONE.sub(" ", text)
    return _SPACES.sub(" ", text).strip()


def light_clean(text):
    """Text for sentiment: PII removed, original casing/punctuation/negations kept (VADER uses them)."""
    return strip_pii(text)


def tokenize(text):
    """Fully cleaned tokens for topic extraction."""
    text = strip_pii(text).lower()
    text = _NON_LETTERS.sub(" ", text)
    return [t for t in text.split() if len(t) >= 3 and t not in STOP_WORDS]


def full_clean(text):
    return " ".join(tokenize(text))


def load_tl_lexicon(path=TL_LEXICON_PATH):
    entries = {}
    with open(path, encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            word, value = line.split("\t")[:2]
            entries[word.strip().lower()] = float(value)
    return entries


class SentimentAnalyzer:
    """VADER + Filipino/Taglish lexicon additions."""

    def __init__(self, lexicon_path=TL_LEXICON_PATH):
        from vaderSentiment.vaderSentiment import SentimentIntensityAnalyzer

        self._sia = SentimentIntensityAnalyzer()
        self._sia.lexicon.update(load_tl_lexicon(lexicon_path))
        self.version = LEXICON_VERSION

    def compound(self, text):
        text = light_clean(text)
        if not text:
            return 0.0
        return float(self._sia.polarity_scores(text)["compound"])

    @staticmethod
    def label(compound):
        if compound >= POS_THRESHOLD:
            return "positive"
        if compound <= NEG_THRESHOLD:
            return "negative"
        return "neutral"

    def score(self, text):
        c = self.compound(text)
        return c, self.label(c)


class TopicModel:
    """TF-IDF (min_df=3) + NMF topic model. Fit once on training comments; transform any comments."""

    def __init__(self, k=6, seed=42, min_df=3, n_terms=8):
        self.k = int(k)
        self.seed = int(seed)
        self.min_df = min_df
        self.n_terms = n_terms
        self.vectorizer = None
        self.nmf = None
        self.fitted = False

    def fit(self, texts):
        docs = [full_clean(t) for t in texts]
        docs = [d for d in docs if d]
        if len(docs) < max(self.min_df, self.k):
            self.fitted = False
            return self
        try:
            self.vectorizer = TfidfVectorizer(min_df=self.min_df)
            X = self.vectorizer.fit_transform(docs)
        except ValueError:
            self.fitted = False
            return self
        if X.shape[1] < self.k:
            self.fitted = False
            return self
        self.nmf = NMF(n_components=self.k, init="nndsvda", random_state=self.seed, max_iter=500)
        self.nmf.fit(X)
        self.fitted = True
        return self

    def transform(self, texts):
        """Row-normalized topic weights per comment (rows sum to 1, or 0 for empty comments)."""
        n = len(texts)
        if not self.fitted or n == 0:
            return np.zeros((n, self.k))
        X = self.vectorizer.transform([full_clean(t) for t in texts])
        W = self.nmf.transform(X)
        sums = W.sum(axis=1, keepdims=True)
        return np.divide(W, sums, out=np.zeros_like(W), where=sums > 0)

    def top_terms(self):
        if not self.fitted:
            return []
        terms = self.vectorizer.get_feature_names_out()
        out = []
        for idx, comp in enumerate(self.nmf.components_):
            top = comp.argsort()[::-1][: self.n_terms]
            out.append({"index": idx, "terms": [str(terms[i]) for i in top]})
        return out
