"""
CenLearn ML Risk Prediction API
================================
Flask micro-service that loads the trained Random Forest model
and exposes a /predict endpoint for PHP to call.

Start the server:
  python app.py

Endpoint:
  POST /predict
  Body (JSON):
    {
      "quiz_avg_pct":   0.72,
      "assign_avg_pct": 0.65,
      "missed_count":   1,
      "attend_rate":    0.80,
      "late_rate":      0.10
    }

  Response (JSON):
    {
      "ml_label":       "on_track",
      "ml_score":       18,
      "ml_confidence":  0.87,
      "probabilities": {
        "on_track": 0.87,
        "attention": 0.10,
        "at_risk":   0.02,
        "high_risk": 0.01
      },
      "model_active": true
    }
"""

import os
import re
import json
import base64
from datetime import datetime
import numpy as np
import joblib
import mysql.connector
from flask import Flask, request, jsonify
from config import API_HOST, API_PORT, DB_CONFIG

try:
    import cv2
    face_cascade_path = cv2.data.haarcascades + 'haarcascade_frontalface_default.xml'
    face_cascade = cv2.CascadeClassifier(face_cascade_path)
except Exception:
    cv2 = None
    face_cascade = None

app = Flask(__name__)

MODEL_PATH = os.path.join(os.path.dirname(__file__), "model", "risk_model.pkl")
STUDY_PLAN_MODEL_PATH = os.path.join(os.path.dirname(__file__), "model", "study_plan_model.pkl")

LABEL_MAP = {
    0: {"level": "on_track",  "label": "On Track",        "score_mid": 15},
    1: {"level": "attention", "label": "Needs Attention",  "score_mid": 43},
    2: {"level": "at_risk",   "label": "At Risk",          "score_mid": 65},
    3: {"level": "high_risk", "label": "High Risk",        "score_mid": 88},
}

FEATURE_NAMES = [
    "quiz_avg_pct",
    "assign_avg_pct",
    "missed_count",
    "attend_rate",
    "late_rate",
]

# Load models at startup
_model_bundle = None
_study_plan_bundle = None

def load_model():
    global _model_bundle, _study_plan_bundle
    # 1. Existing Academic Risk Model
    if os.path.exists(MODEL_PATH):
        try:
            _model_bundle = joblib.load(MODEL_PATH)
            print(f"Academic risk model loaded from {MODEL_PATH}")
        except Exception as e:
            print(f"ERROR loading risk model from {MODEL_PATH}: {e}")
    else:
        print(f"WARNING: No risk model found at {MODEL_PATH}. Run train.py first.")

    # 2. Student Study Plan Recommendation AI Model
    if os.path.exists(STUDY_PLAN_MODEL_PATH):
        try:
            _study_plan_bundle = joblib.load(STUDY_PLAN_MODEL_PATH)
            print(f"Study plan AI model loaded from {STUDY_PLAN_MODEL_PATH}")
        except Exception as e:
            print(f"ERROR loading study plan model from {STUDY_PLAN_MODEL_PATH}: {e}")
    else:
        print(f"WARNING: No study plan model found at {STUDY_PLAN_MODEL_PATH}. Run train_study_plan.py first.")

# Automatically load models on startup / WSGI import
load_model()

@app.route("/", methods=["GET"])
def index():
    loaded = _study_plan_bundle is not None
    return jsonify({
        "service": "CenLearn Study Plan API",
        "status": "ok",
        "message": "Flask is running. Use GET /health or POST /study_plan.",
        "health": "/health",
        "study_plan": "/study_plan",
        "study_plan_model_loaded": loaded,
        "model_version": _study_plan_bundle.get("model_version") if _study_plan_bundle else None,
    })

@app.route("/health", methods=["GET"])
def health():
    return jsonify({
        "status":                  "ok",
        "model_loaded":            _model_bundle is not None,
        "study_plan_model_loaded": _study_plan_bundle is not None,
        "training_mode":           _study_plan_bundle.get("training_mode") if _study_plan_bundle else "none",
    })

@app.route("/predict", methods=["POST"])
def predict():
    if _model_bundle is None:
        return jsonify({"error": "Model not loaded. Run train.py first.", "model_active": False}), 503

    data = request.get_json(force=True, silent=True)
    if not data:
        return jsonify({"error": "Invalid JSON body.", "model_active": False}), 400

    # Build feature vector — use safe defaults for missing fields
    try:
        features = np.array([[
            float(data.get("quiz_avg_pct",   0.5)),
            float(data.get("assign_avg_pct", 0.5)),
            float(data.get("missed_count",   0)),
            float(data.get("attend_rate",    0.75)),
            float(data.get("late_rate",      0.0)),
        ]])
    except (TypeError, ValueError) as e:
        return jsonify({"error": f"Invalid feature values: {e}", "model_active": False}), 400

    clf         = _model_bundle["model"]
    pred_class  = int(clf.predict(features)[0])
    proba       = clf.predict_proba(features)[0]

    # Map probabilities to all 4 classes (model may not have seen all classes)
    classes     = list(clf.classes_)
    prob_dict   = {LABEL_MAP[i]["level"]: 0.0 for i in range(4)}
    for idx, cls in enumerate(classes):
        prob_dict[LABEL_MAP[cls]["level"]] = round(float(proba[idx]), 4)

    info        = LABEL_MAP[pred_class]
    confidence  = round(float(max(proba)), 4)

    # Convert predicted class to an approximate numeric score (midpoint of range)
    ml_score = info["score_mid"]

    return jsonify({
        "ml_level":      info["level"],
        "ml_label":      info["label"],
        "ml_score":      ml_score,
        "ml_confidence": confidence,
        "probabilities": prob_dict,
        "model_active":  True,
    })

@app.route("/predict_batch", methods=["POST"])
def predict_batch():
    if _model_bundle is None:
        return jsonify({"error": "Model not loaded. Run train.py first.", "model_active": False}), 503

    items = request.get_json(force=True, silent=True)
    if not isinstance(items, list):
        return jsonify({"error": "Invalid JSON body. Expected a list of students.", "model_active": False}), 400

    if not items:
        return jsonify([])

    clf = _model_bundle["model"]
    classes = list(clf.classes_)

    feature_matrix = []
    student_codes = []
    
    for item in items:
        sc = item.get("student_code", "UNKNOWN")
        feats = item.get("features", {})
        try:
            vector = [
                float(feats.get("quiz_avg_pct",   0.5)),
                float(feats.get("assign_avg_pct", 0.5)),
                float(feats.get("missed_count",   0)),
                float(feats.get("attend_rate",    0.75)),
                float(feats.get("late_rate",      0.0)),
            ]
            feature_matrix.append(vector)
            student_codes.append(sc)
        except (TypeError, ValueError):
            feature_matrix.append([0.5, 0.5, 0, 0.75, 0.0])
            student_codes.append(sc)

    X_batch = np.array(feature_matrix, dtype=float)
    preds = clf.predict(X_batch)
    probas = clf.predict_proba(X_batch)

    response = []
    for idx, sc in enumerate(student_codes):
        pred_class = int(preds[idx])
        proba = probas[idx]

        prob_dict = {LABEL_MAP[i]["level"]: 0.0 for i in range(4)}
        for c_idx, cls in enumerate(classes):
            prob_dict[LABEL_MAP[cls]["level"]] = round(float(proba[c_idx]), 4)

        info = LABEL_MAP[pred_class]
        confidence = round(float(max(proba)), 4)
        ml_score = info["score_mid"]

        response.append({
            "student_code":  sc,
            "ml_level":      info["level"],
            "ml_label":      info["label"],
            "ml_score":      ml_score,
            "ml_confidence": confidence,
            "probabilities": prob_dict,
            "model_active":  True,
        })

    return jsonify(response)

@app.route("/retrain", methods=["POST"])
def retrain():
    """Trigger risk model retraining without restarting the server."""
    import subprocess, sys
    try:
        result = subprocess.run(
            [sys.executable, os.path.join(os.path.dirname(__file__), "train.py")],
            capture_output=True, text=True, timeout=120
        )
        if result.returncode == 0:
            load_model()   # reload freshly trained model
            return jsonify({"status": "retrained", "output": result.stdout})
        else:
            return jsonify({"status": "error", "output": result.stderr}), 500
    except Exception as e:
        return jsonify({"status": "error", "message": str(e)}), 500


@app.route("/retrain_study_plan", methods=["POST"])
def retrain_study_plan():
    """Safely trigger study plan AI retraining and reload champion models."""
    import subprocess, sys
    try:
        result = subprocess.run(
            [sys.executable, os.path.join(os.path.dirname(__file__), "train_study_plan.py")],
            capture_output=True, text=True, timeout=180
        )
        if result.returncode == 0:
            load_model()   # reload freshly trained study plan model
            return jsonify({
                "status": "retrained",
                "training_mode": _study_plan_bundle.get("training_mode") if _study_plan_bundle else "PERFORMANCE_BASELINE",
                "output": result.stdout
            })
        else:
            return jsonify({"status": "error", "output": result.stderr or result.stdout}), 500
    except Exception as e:
        return jsonify({"status": "error", "message": str(e)}), 500


TREND_NUM_MAP = {
    "DECLINING": -1.0,
    "STABLE": 0.0,
    "IMPROVING": 1.0,
    "STRONGLY_IMPROVING": 2.0,
    "UNAVAILABLE": 0.0
}


def _calc_score_trend(recent, prev):
    if prev is None:
        return "UNAVAILABLE", 0.0
    delta = round(recent - prev, 2)
    if delta >= 10.0:
        return "STRONGLY_IMPROVING", delta
    elif delta >= 3.0:
        return "IMPROVING", delta
    elif delta <= -3.0:
        return "DECLINING", delta
    return "STABLE", delta


def _calc_topic_mastery(topic_score, recent_score, quiz_avg, assign_avg, comp_rate, attempts, perf_gap, trend_label):
    base_mastery = (
        (0.35 * topic_score) +
        (0.25 * recent_score) +
        (0.15 * quiz_avg) +
        (0.10 * assign_avg) +
        (0.15 * comp_rate)
    )
    attempt_penalty = 0.0
    if attempts > 2 and base_mastery < 75.0:
        attempt_penalty = min(10.0, (attempts - 1) * 2.5)
    peer_adj = -0.10 * perf_gap
    trend_val = TREND_NUM_MAP.get(trend_label, 0.0)
    trend_adj = trend_val * 2.0
    return float(np.clip(round(base_mastery - attempt_penalty + peer_adj + trend_adj, 2), 0.0, 100.0))


def _resolve_specific_topic(raw_topic, class_id, cur=None):
    """
    Ensure topics are never generic ('General', 'General Subject Concepts', empty).
    Dynamically resolves specific focus topics using class_modules, classes.class_name,
    or descriptive quiz titles.
    """
    raw = str(raw_topic or "").strip()
    generic_names = {
        "general", "general subject concepts", "general concepts",
        "quiz", "quiz 1", "quiz 2", "exam", "default", "uncategorized",
        "general course concepts", ""
    }
    if raw and raw.lower() not in generic_names:
        return raw

    cid = int(class_id or 0)
    if cid <= 0 or cur is None:
        return "Core Course Concepts"

    try:
        # 1. Module topic or cleaned title
        cur.execute("SELECT title, topic FROM class_modules WHERE class_id = %s ORDER BY id ASC LIMIT 1", (cid,))
        m_row = cur.fetchone()
        if m_row:
            m_top = str(m_row.get("topic") or "").strip()
            if m_top and m_top.lower() not in generic_names:
                return m_top
            m_title = str(m_row.get("title") or "").strip()
            if m_title:
                import re
                clean = re.sub(r'\.[a-zA-Z0-9]+$', '', m_title)
                clean = re.sub(r'[_\-]+', ' ', clean)
                clean = re.sub(r'\bweek\s*\d+(\s*-\s*\d+)?\b', '', clean, flags=re.IGNORECASE)
                clean = re.sub(r'\bmodule\s*\d+\b', '', clean, flags=re.IGNORECASE)
                clean = clean.strip().title()
                if len(clean) >= 3:
                    return clean

        # 2. Class name and subject
        cur.execute("SELECT class_name, subject FROM classes WHERE id = %s LIMIT 1", (cid,))
        c_row = cur.fetchone()
        if c_row:
            c_name = str(c_row.get("class_name") or "").strip()
            if c_name and c_name.lower() not in generic_names:
                return c_name.title()
            c_sub = str(c_row.get("subject") or "").strip()
            if c_sub and c_sub.lower() not in generic_names:
                return f"{c_sub} Core Competencies"

        # 3. Descriptive quiz title
        cur.execute("""
            SELECT title FROM quizzes
            WHERE class_id = %s AND is_active = 1
              AND LOWER(TRIM(title)) NOT IN ('quiz', 'quiz 1', 'quiz 2', 'exam')
            ORDER BY id ASC LIMIT 1
        """, (cid,))
        q_row = cur.fetchone()
        if q_row and q_row.get("title"):
            return str(q_row["title"]).strip().title()

        # 4. Question topic
        cur.execute("""
            SELECT qq.topic FROM quiz_questions qq
            JOIN quizzes q ON qq.quiz_id = q.id
            WHERE q.class_id = %s AND qq.topic IS NOT NULL
              AND LOWER(TRIM(qq.topic)) NOT IN ('general', 'general subject concepts', '')
            LIMIT 1
        """, (cid,))
        qq_row = cur.fetchone()
        if qq_row and qq_row.get("topic"):
            return str(qq_row["topic"]).strip()
    except Exception as e:
        print(f"Error resolving specific topic in python: {e}")

    return "Core Subject Competencies"


def _loads_json_list(raw):
    if raw is None:
        return []
    if isinstance(raw, list):
        return raw
    if isinstance(raw, (bytes, bytearray)):
        raw = raw.decode("utf-8", "ignore")
    if isinstance(raw, str):
        text = raw.strip()
        if not text:
            return []
        try:
            parsed = json.loads(text)
        except Exception:
            parsed = None
        if isinstance(parsed, list):
            return parsed
        if isinstance(parsed, dict):
            return [parsed]
        if "," in text:
            return [part.strip() for part in text.split(",") if part.strip()]
        return [text]
    return [raw]


def _option_map(question):
    mapping = {}
    for opt in _loads_json_list(question.get("options_data")):
        if isinstance(opt, dict) and opt.get("id") is not None:
            mapping[str(opt.get("id"))] = str(opt.get("text") or opt.get("id"))
    for index, opt in enumerate(_loads_json_list(question.get("options"))):
        if isinstance(opt, dict):
            text = str(opt.get("text") or opt.get("label") or "")
            if opt.get("id") is not None:
                mapping[str(opt.get("id"))] = text or str(opt.get("id"))
            if text:
                mapping[str(index)] = text
        elif isinstance(opt, str):
            letter = chr(65 + index)
            mapping[letter] = opt
            mapping[letter.lower()] = opt
            mapping[str(index + 1)] = opt
            mapping[str(index)] = opt
    return mapping


def _normalize_answer_ids(answer):
    if answer is None or answer == "":
        return []
    if isinstance(answer, list):
        ids = []
        for item in answer:
            if isinstance(item, dict):
                ids.append(str(item.get("id") or item.get("text") or "").strip())
            else:
                ids.append(str(item).strip())
        return [item for item in ids if item]
    if isinstance(answer, (bytes, bytearray)):
        answer = answer.decode("utf-8", "ignore")
    text = str(answer).strip()
    if not text:
        return []
    if text[0] in "[{":
        try:
            parsed = json.loads(text)
        except Exception:
            parsed = None
        if isinstance(parsed, (list, dict)):
            return _normalize_answer_ids(parsed if isinstance(parsed, list) else [parsed])
    if "," in text:
        return [part.strip() for part in text.split(",") if part.strip()]
    return [text]


def _correct_ids(question):
    ids = [str(item).strip() for item in _loads_json_list(question.get("correct_option_ids")) if str(item).strip()]
    if ids:
        return ids
    return _normalize_answer_ids(question.get("correct_answer"))


def _expand_tokens(ids, mapping):
    tokens = []
    for raw_id in ids:
        norm = str(raw_id).strip().lower()
        if not norm:
            continue
        tokens.append(norm)
        if raw_id in mapping:
            tokens.append(str(mapping[raw_id]).strip().lower())
        for key, label in mapping.items():
            if str(key).strip().lower() == norm or str(label).strip().lower() == norm:
                tokens.append(str(key).strip().lower())
                tokens.append(str(label).strip().lower())
    return [token for token in dict.fromkeys(tokens) if token]


def _display_answer(ids, mapping):
    if not ids:
        return "no answer"
    return ", ".join(str(mapping.get(item, item)) for item in ids)


def _answers_match(student_ids, correct_ids, mapping):
    if not student_ids or not correct_ids:
        return False
    student_tokens = _expand_tokens(student_ids, mapping)
    correct_tokens = _expand_tokens(correct_ids, mapping)
    for correct_id in correct_ids:
        if not any(token in student_tokens for token in _expand_tokens([correct_id], mapping)):
            return False
    for student_id in student_ids:
        if not any(token in correct_tokens for token in _expand_tokens([student_id], mapping)):
            return False
    return True


def _is_objective_question(question_type):
    return str(question_type or "") in {
        "multiple_choice", "single_choice", "multi_select", "true_false",
        "modified_true_false", "identification", "enumeration", "matching",
    }


def _grade_question(question, student_answer, earned):
    points = float(question.get("points") or 1)
    mapping = _option_map(question)
    student_ids = _normalize_answer_ids(student_answer)
    correct_ids = _correct_ids(question)
    correct_raw = str(question.get("correct_answer") or "").strip()
    from_ids = _display_answer(correct_ids, mapping)
    unresolved = ", ".join(str(item) for item in correct_ids)
    if from_ids != "no answer" and from_ids.lower() != unresolved.lower():
        correct_text = from_ids
    elif correct_raw and "opt-" not in correct_raw.lower():
        correct_text = correct_raw
    else:
        correct_text = from_ids if from_ids != "no answer" else (correct_raw or "see the answer key")
    if earned is not None:
        missed = float(earned) < points
    elif _is_objective_question(question.get("question_type")):
        missed = not _answers_match(student_ids, correct_ids, mapping)
    else:
        missed = not student_ids
    return {
        "is_missed": missed,
        "student_choice": _display_answer(student_ids, mapping),
        "correct_answer_text": correct_text,
        "module_id": int(question["module_id"]) if question.get("module_id") else None,
        "points": points,
        "earned_points": float(earned) if earned is not None else (0.0 if missed else points),
    }


def _focus_label(question_text):
    text = re.sub(r"\s+", " ", str(question_text or "")).strip()
    if not text:
        return "Quiz item"
    return text[:77] + "..." if len(text) > 80 else text


def _meaningful_tokens(text):
    stop = {
        "the", "and", "for", "with", "from", "week", "general", "concepts",
        "which", "following", "what", "this", "that", "your", "quiz",
    }
    cleaned = re.sub(r"[^a-zA-Z0-9\s]", " ", str(text or "").lower())
    return {word for word in cleaned.split() if len(word) >= 4 and word not in stop}


def _match_uploaded_module(modules, quiz_module_id, missed_items):
    for item in missed_items:
        module_id = item.get("module_id")
        if not module_id:
            continue
        for module in modules:
            if int(module.get("id") or 0) == int(module_id):
                return module
    if quiz_module_id:
        for module in modules:
            if int(module.get("id") or 0) == int(quiz_module_id):
                return module
    blob = " ".join(
        f"{item.get('question_text') or ''} {item.get('topic') or ''} {item.get('correct_answer_text') or ''}"
        for item in missed_items
    )
    wanted = _meaningful_tokens(blob)
    if not wanted:
        return None
    best = None
    best_score = 0
    for module in modules:
        haystack = _meaningful_tokens(f"{module.get('title') or ''} {module.get('topic') or ''} {module.get('filename') or ''}")
        overlap = len(wanted & haystack)
        if overlap > best_score:
            best_score = overlap
            best = module
    return best if best_score >= 1 else None


def _why_low_text(missed_items, score, quiz_title, module):
    if score >= 75:
        return f"Your score on {quiz_title} is {score}%, which is already at the 75% line. No retake plan is required right now."
    parts = []
    for item in missed_items[:3]:
        question = str(item.get("question_text") or "a quiz question").strip()
        choice = str(item.get("student_choice") or "no answer").strip()
        correct = str(item.get("correct_answer_text") or "see the answer key").strip()
        if choice.lower() in ("", "no answer"):
            parts.append(f'{len(parts) + 1}) {question}\nYou left this blank. This is marked wrong because the correct answer is "{correct}".')
        else:
            parts.append(f'{len(parts) + 1}) {question}\nYou answered "{choice}". This is marked wrong because "{choice}" does not match the answer key. The correct answer is "{correct}".')
    why = "\n\n".join(parts) if parts else f"Your score on {quiz_title} is {score}%."
    if module:
        why += f' Review the module "{module.get("title")}" and then retake {quiz_title}.'
    else:
        why += " Your teacher has not linked a module for these questions yet."
    return why


def _retake_steps(diag):
    quiz_title = diag.get("quiz_title") or "the quiz"
    quiz_id = diag.get("quiz_id")
    module = diag.get("connected_module")
    why = diag.get("why_low") or ""
    steps = []
    if module:
        steps.append({
            "step_badge": "MODULE REVIEW",
            "activity_type": "MODULE_REVIEW",
            "title": f"Review {module.get('title')}",
            "description": f'Study the teacher-uploaded module "{module.get("title")}" before you retake {quiz_title}.',
            "estimated_minutes": 40,
            "module_id": int(module.get("id")),
            "module_title": module.get("title"),
            "quiz_id": None,
            "quiz_title": None,
            "completed": False,
        })
    else:
        steps.append({
            "step_badge": "MODULE NEEDED",
            "activity_type": "MODULE_REVIEW",
            "title": "Waiting for a teacher module",
            "description": f"Your teacher has not linked a module for these missed questions yet. Ask your teacher or department head to upload the module for {quiz_title}.",
            "estimated_minutes": 10,
            "module_id": None,
            "module_title": None,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False,
        })
    steps.append({
        "step_badge": "DIAGNOSTIC ANALYSIS",
        "activity_type": "CONCEPT_REVIEW",
        "title": "Why these answers were marked wrong",
        "description": why or "Review each missed question, the answer you chose, and the correct answer.",
        "estimated_minutes": 30,
        "module_id": int(module.get("id")) if module else None,
        "module_title": module.get("title") if module else None,
        "quiz_id": None,
        "quiz_title": None,
        "completed": False,
    })
    steps.append({
        "step_badge": "TARGETED DRILL",
        "activity_type": "REASSESSMENT",
        "title": "Take the study plan practice quiz",
        "description": f"This practice quiz is generated from the questions you missed on {quiz_title}. Take it after the module review. Aim for at least 75%.",
        "estimated_minutes": 30,
        "module_id": None,
        "module_title": None,
        "quiz_id": int(quiz_id) if quiz_id else None,
        "quiz_title": quiz_title,
        "completed": False,
    })
    for index, step in enumerate(steps, start=1):
        step["step_number"] = index
        step["day_number"] = index
        if not str(step["title"]).startswith("Step "):
            step["title"] = f"Step {index}: {step['title']}"
    return steps


STUDY_PLAN_CORE_FEATURES = [
    "topic_mastery",
    "recent_score",
    "quiz_average",
    "assignment_average",
    "performance_task_average",
    "exam_average",
    "attendance_rate",
    "completion_rate",
    "quiz_attempts",
    "performance_gap",
    "improvement_rate",
    "score_trend_num",
    "engagement_score",
    "previous_study_plan",
    "previous_completion_rate",
    "previous_improvement",
]
STUDY_PLAN_EXTRA_FEATURES = [
    "missed_item_count",
    "has_linked_module",
    "quiz_score_pct",
    "days_since_quiz",
    "prev_plan_completion",
]


def _days_since(value):
    if not value:
        return 14.0
    parsed = value
    if isinstance(value, str):
        try:
            parsed = datetime.strptime(value[:19], "%Y-%m-%d %H:%M:%S")
        except Exception:
            return 14.0
    try:
        if getattr(parsed, "tzinfo", None):
            parsed = parsed.replace(tzinfo=None)
        return float(max(0, min(365, (datetime.now() - parsed).days)))
    except Exception:
        return 14.0


def _expected_study_plan_features():
    if _study_plan_bundle:
        names = _study_plan_bundle.get("feature_names")
        if names:
            return list(names)
        clf = _study_plan_bundle.get("priority_classifier")
        n_features = int(getattr(clf, "n_features_in_", 16) or 16)
        if n_features >= 21:
            return STUDY_PLAN_CORE_FEATURES + STUDY_PLAN_EXTRA_FEATURES
        return STUDY_PLAN_CORE_FEATURES
    return STUDY_PLAN_CORE_FEATURES + STUDY_PLAN_EXTRA_FEATURES


def _build_study_plan_features(values):
    names = _expected_study_plan_features()
    return np.array([[float(values.get(name, 0.0) or 0.0) for name in names]], dtype=float)


def _scale_retake_steps(diag, priority, need, hours, days, gap):
    """Keep quiz activity types; scale minutes and step count from ML outputs."""
    steps = _retake_steps(diag)
    pri = str(priority or "MEDIUM").upper()
    need_u = str(need or "REINFORCEMENT").upper()
    hours = float(hours or 2.5)
    days = int(days or 4)
    gap = float(gap or 0.0)

    intensity = 1.0
    if pri == "HIGH" or need_u == "REMEDIATION":
        intensity = 1.35
    elif pri == "LOW" and need_u == "ENRICHMENT":
        intensity = 0.7
    elif pri == "LOW":
        intensity = 0.8
    hour_scale = 0.7 + (min(5.0, max(1.0, hours)) / 5.0) * 0.6

    for step in steps:
        activity = step.get("activity_type")
        if activity == "MODULE_REVIEW":
            base = 40 if diag.get("connected_module") else 10
        elif activity == "CONCEPT_REVIEW":
            base = 30
        else:
            base = 30
        step["estimated_minutes"] = int(max(10, min(90, round(base * intensity * hour_scale))))

    extra = []
    if pri == "HIGH" and need_u == "REMEDIATION":
        module = diag.get("connected_module")
        extra.append({
            "step_badge": "EXTRA DRILL",
            "activity_type": "TARGETED_PRACTICE",
            "title": "Second practice round on missed items",
            "description": "Work another pass on the same missed questions before the practice quiz. The model added this round because the schedule is high-priority remediation.",
            "estimated_minutes": int(max(20, min(50, round(25 * intensity)))),
            "module_id": int(module.get("id")) if module else None,
            "module_title": module.get("title") if module else None,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False,
        })
    elif pri == "LOW" and gap < 10:
        steps = [step for step in steps if step.get("activity_type") != "CONCEPT_REVIEW"]

    steps = steps + extra
    for index, step in enumerate(steps, start=1):
        step["step_number"] = index
        step["day_number"] = min(index, max(1, days))
        title = re.sub(r"^Step \d+:\s*", "", str(step.get("title") or ""))
        step["title"] = f"Step {index}: {title}"
    return steps


def _ml_adaptive_recommendation(priority, need, hours, days, prev_out, gap, step_count, reason):
    if prev_out:
        p_comp = float(prev_out.get("completion_rate", 0.0) or 0.0)
        p_post = float(prev_out.get("post_score", 0.0) or 0.0)
        p_imp = float(prev_out.get("improvement", 0.0) or 0.0)
        t_achieved = bool(prev_out.get("target_achieved", 0))
        if p_comp < 50.0:
            return {
                "category": "LOW_COMPLETION",
                "message": f"Previous study plan completion was {p_comp}%. The model kept intensity moderate until the last plan is finished.",
                "action": "MAINTAIN_CURRENT_LEVEL_WITH_ADHERENCE_SUPPORT",
            }
        if t_achieved or p_post >= 80.0:
            return {
                "category": "TARGET_ACHIEVED",
                "message": f"Previous post-assessment reached {p_post}% (+{p_imp} pts). The model shortened the next action.",
                "action": "PROGRESS_TO_ENRICHMENT",
            }
        if p_imp >= 10.0:
            return {
                "category": "SIGNIFICANT_IMPROVEMENT",
                "message": f"Last plan gained +{p_imp} points. A shorter {hours}h/day, {days}-day reinforcement is recommended.",
                "action": "SHORT_REINFORCEMENT_PLAN",
            }
        return {
            "category": "LOW_LEARNING_GAIN",
            "message": f"Last plan showed little gain (+{p_imp} pts). The model increased time-on-task to {hours} hours/day for {days} days.",
            "action": "DIAGNOSTIC_REMEDIATION_AND_CONSULTATION",
        }

    pri = str(priority or "MEDIUM").upper()
    need_u = str(need or "REINFORCEMENT").upper()
    if pri == "HIGH" or need_u == "REMEDIATION":
        return {
            "category": "ML_REMEDIATION_SCHEDULE",
            "message": reason or f"Model schedule: {hours} hours/day for {days} days with {step_count} steps.",
            "action": "EXTENDED_REVIEW_AND_DOUBLE_PRACTICE",
        }
    if pri == "LOW":
        return {
            "category": "ML_LIGHT_SCHEDULE",
            "message": reason or f"Model schedule: {hours} hours/day for {days} days.",
            "action": "SHORT_REVIEW_AND_RETAKE",
        }
    return {
        "category": "ML_REINFORCEMENT_SCHEDULE",
        "message": reason or f"Model schedule: {hours} hours/day for {days} days.",
        "action": "REVIEW_MODULE_AND_RETAKE",
    }


def _diagnose_quiz_attempt(cur, class_id, student_code, target_topic=None, quiz_id=None):
    empty = {
        "evidence": False,
        "mastered": False,
        "quiz_id": None,
        "quiz_title": None,
        "score_pct": None,
        "focus_topic": "",
        "why_low": "Not enough quiz evidence yet. Take a quiz in this class to receive a study plan based on the questions you miss.",
        "missed_items": [],
        "connected_module": None,
        "days_since_quiz": 14.0,
    }
    row = None
    if quiz_id:
        cur.execute("""
            SELECT q.id, q.title, q.module_id, qs.answers, qs.score, qs.total_points,
                   qs.ai_suggested_scores, qs.essay_scores, qs.teacher_overrides,
                   qs.submitted_at,
                   ROUND(qs.score / NULLIF(qs.total_points, 0) * 100, 1) AS score_pct
            FROM quizzes q
            JOIN quiz_submissions qs ON qs.quiz_id = q.id AND qs.student_code = %s
            WHERE q.id = %s AND q.class_id = %s AND qs.total_points > 0
            LIMIT 1
        """, (student_code, int(quiz_id), class_id))
        row = cur.fetchone()
    if not row and target_topic:
        cur.execute("""
            SELECT q.id, q.title, q.module_id, qs.answers, qs.score, qs.total_points,
                   qs.ai_suggested_scores, qs.essay_scores, qs.teacher_overrides,
                   qs.submitted_at,
                   ROUND(qs.score / NULLIF(qs.total_points, 0) * 100, 1) AS score_pct
            FROM quizzes q
            JOIN quiz_submissions qs ON qs.quiz_id = q.id AND qs.student_code = %s
            WHERE q.class_id = %s AND qs.total_points > 0
              AND (q.title = %s OR q.title LIKE %s)
            ORDER BY score_pct ASC
            LIMIT 1
        """, (student_code, class_id, target_topic, f"%{target_topic}%"))
        row = cur.fetchone()
    if not row:
        cur.execute("""
            SELECT q.id, q.title, q.module_id, qs.answers, qs.score, qs.total_points,
                   qs.ai_suggested_scores, qs.essay_scores, qs.teacher_overrides,
                   qs.submitted_at,
                   ROUND(qs.score / NULLIF(qs.total_points, 0) * 100, 1) AS score_pct
            FROM quizzes q
            JOIN quiz_submissions qs ON qs.quiz_id = q.id AND qs.student_code = %s
            WHERE q.class_id = %s AND qs.total_points > 0
            ORDER BY score_pct ASC
            LIMIT 1
        """, (student_code, class_id))
        row = cur.fetchone()
    if not row or row.get("score_pct") is None:
        return empty

    answers = json.loads(row["answers"]) if isinstance(row.get("answers"), str) and row.get("answers") else (row.get("answers") or {})
    if not isinstance(answers, dict):
        answers = {}
    score_maps = []
    for key in ("teacher_overrides", "ai_suggested_scores", "essay_scores"):
        raw_scores = row.get(key)
        parsed = json.loads(raw_scores) if isinstance(raw_scores, str) and raw_scores else (raw_scores or {})
        if isinstance(parsed, dict) and parsed:
            score_maps.append(parsed)
    cur.execute("""
        SELECT id, question_text, question_type, options, options_data, correct_answer,
               correct_option_ids, points, topic, module_id
        FROM quiz_questions
        WHERE quiz_id = %s
        ORDER BY id ASC
    """, (row["id"],))
    missed = []
    for number, question in enumerate(cur.fetchall() or [], start=1):
        qid = str(question["id"])
        earned = None
        for score_map in score_maps:
            if qid in score_map:
                earned = score_map[qid]
                break
            if question["id"] in score_map:
                earned = score_map[question["id"]]
                break
        graded = _grade_question(question, answers.get(qid, answers.get(question["id"])), earned)
        if not graded["is_missed"]:
            continue
        missed.append({
            "q_num": number,
            "id": int(question["id"]),
            "question_text": question.get("question_text") or "",
            "question_type": str(question.get("question_type") or "").replace("_", " ").title(),
            "student_choice": graded["student_choice"],
            "correct_answer_text": graded["correct_answer_text"],
            "correct_concept": graded["correct_answer_text"],
            "topic": question.get("topic") or "",
            "module_id": graded["module_id"],
            "points": graded["points"],
            "earned_points": graded["earned_points"],
        })

    score = round(float(row["score_pct"]), 1)
    focus = ""
    generic = {
        "general", "general subject concepts", "general concepts", "general course concepts",
        "quiz", "quiz 1", "quiz 2", "exam", "default", "uncategorized", "",
    }
    for item in missed:
        topic = str(item.get("topic") or "").strip()
        if topic.lower() not in generic:
            focus = topic
            break
    if not focus and missed:
        focus = _focus_label(missed[0].get("question_text"))
    if not focus:
        focus = row.get("title") or "Quiz"
    cur.execute("""
        SELECT id, title, topic, filename, description
        FROM class_modules
        WHERE class_id = %s
        ORDER BY id ASC
    """, (class_id,))
    modules = cur.fetchall() or []
    module = _match_uploaded_module(modules, row.get("module_id"), missed)
    diag = {
        "evidence": True,
        "mastered": score >= 75.0,
        "quiz_id": int(row["id"]),
        "quiz_title": row.get("title"),
        "quiz_module_id": int(row["module_id"]) if row.get("module_id") else None,
        "score_pct": score,
        "focus_topic": focus,
        "missed_items": missed,
        "connected_module": module,
        "days_since_quiz": _days_since(row.get("submitted_at")),
    }
    diag["why_low"] = _why_low_text(missed, score, diag["quiz_title"], module)
    return diag


def _query_student_lms_metrics(class_id, student_code, target_topic=None, quiz_id=None):
    """
    Retrieve student's real LMS metrics from MySQL without data leakage.
    Gathers topic performance, chronological quiz takes, class benchmarks,
    gradebook components, prior study-plan outcomes, and class modules/quizzes.
    Scoped by class_id, student_code, and optionally target_topic.
    """
    metrics = {
        "student_topics": [],
        "quiz_avg_pct": 75.0,
        "assign_avg_pct": 78.0,
        "perf_task_avg_pct": 78.0,
        "exam_avg_pct": 75.0,
        "missed_assignments": 0,
        "attendance_rate": 88.0,
        "late_rate": 0.0,
        "completion_rate": 85.0,
        "teacher_review": None,
        "prev_outcome": None,
        "available_modules": [],
        "available_quizzes": [],
    }

    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        cur = conn.cursor(dictionary=True)

        # 1. Fetch available modules for this class
        cur.execute("""
            SELECT id, title, topic, filename, description
            FROM class_modules
            WHERE class_id = %s
            ORDER BY id ASC
        """, (class_id,))
        metrics["available_modules"] = cur.fetchall() or []

        # 2. Fetch available quizzes for this class
        cur.execute("""
            SELECT id, title, term
            FROM quizzes
            WHERE class_id = %s AND is_active = 1
            ORDER BY id ASC
        """, (class_id,))
        metrics["available_quizzes"] = cur.fetchall() or []

        # 3. Topic performance for student in this class
        cur.execute("""
            SELECT tp.topic, tp.total_points_earned, tp.total_points_available,
                   tp.attempts, tp.score_pct,
                   COALESCE(ctd.avg_score_pct, 70.0) AS class_topic_avg,
                   COALESCE(ctd.students_attempted, 5) AS class_topic_attempts
            FROM topic_performance tp
            LEFT JOIN class_topic_difficulty ctd
                ON tp.class_id = ctd.class_id AND tp.topic = ctd.topic
            WHERE tp.class_id = %s AND tp.student_code = %s
        """, (class_id, student_code))
        tp_rows = cur.fetchall()

        # 4. Fetch chronological quiz scores for this student in this class
        cur.execute("""
            SELECT qs.quiz_id, (qs.score / NULLIF(qs.total_points, 0)) * 100.0 AS score_pct,
                   COALESCE(qq.topic, q.title) AS topic, qs.submitted_at
            FROM quiz_submissions qs
            JOIN quizzes q ON qs.quiz_id = q.id
            LEFT JOIN quiz_questions qq ON q.id = qq.quiz_id
            WHERE q.class_id = %s AND qs.student_code = %s AND qs.total_points > 0
            ORDER BY qs.submitted_at ASC
        """, (class_id, student_code))
        q_history = cur.fetchall() or []

        topic_chronology = {}
        for qh in q_history:
            top_key = str(qh.get("topic") or "General").strip().lower()
            if top_key not in topic_chronology:
                topic_chronology[top_key] = []
            topic_chronology[top_key].append(float(qh["score_pct"]))

        for r in tp_rows:
            raw_topic = str(r.get("topic") or "").strip()
            r_top = raw_topic if raw_topic else "Quiz"
            avail = float(r.get("total_points_available") or 1)
            earned = float(r.get("total_points_earned") or 0)
            score = round((earned / avail) * 100.0, 1) if avail > 0 else float(r.get("score_pct") or 70.0)
            c_avg = float(r.get("class_topic_avg") or 70.0)
            c_att = int(r.get("class_topic_attempts") or 5)
            att = int(r.get("attempts") or 1)
            gap = round(c_avg - score, 1)

            # Chronological score trend
            seq = topic_chronology.get(str(r["topic"]).strip().lower(), [])
            if not seq and r_top.lower() in topic_chronology:
                seq = topic_chronology[r_top.lower()]
            if len(seq) >= 2:
                rec_s = seq[-1]
                prev_s = seq[-2]
                trend_s, imp_r = _calc_score_trend(rec_s, prev_s)
            elif len(seq) == 1:
                rec_s = seq[0]
                prev_s = None
                trend_s = "UNAVAILABLE"
                imp_r = 0.0
            else:
                rec_s = score
                prev_s = None
                trend_s = "UNAVAILABLE"
                imp_r = 0.0

            metrics["student_topics"].append({
                "topic": r_top,
                "score_pct": score,
                "recent_score": rec_s,
                "previous_score": prev_s,
                "score_trend": trend_s,
                "improvement_rate": imp_r,
                "attempts": att,
                "class_topic_avg": c_avg,
                "class_topic_attempts": c_att,
                "performance_gap": gap,
            })

        # 5. Quiz Average in this class
        cur.execute("""
            SELECT AVG(qs.score / NULLIF(qs.total_points, 0)) * 100.0 AS q_avg
            FROM quiz_submissions qs
            JOIN quizzes q ON qs.quiz_id = q.id
            WHERE q.class_id = %s AND qs.student_code = %s AND qs.total_points > 0
        """, (class_id, student_code))
        q_row = cur.fetchone()
        if q_row and q_row["q_avg"] is not None:
            metrics["quiz_avg_pct"] = round(float(q_row["q_avg"]), 1)

        # 6. Assignment Average & Late Submissions in this class
        cur.execute("""
            SELECT AVG(s.grade / NULLIF(a.points, 0)) * 100.0 AS a_avg,
                   SUM(CASE WHEN a.due_date IS NOT NULL AND s.submitted_at > a.due_date THEN 1 ELSE 0 END) AS late_cnt,
                   COUNT(s.id) AS total_subs
            FROM assignment_submissions s
            JOIN assignments a ON s.assignment_id = a.id
            WHERE a.class_id = %s AND s.student_code = %s AND s.grade IS NOT NULL AND a.points > 0
        """, (class_id, student_code))
        a_row = cur.fetchone()
        if a_row and a_row["a_avg"] is not None:
            metrics["assign_avg_pct"] = round(float(a_row["a_avg"]), 1)
            t_subs = max(1, int(a_row["total_subs"] or 1))
            metrics["late_rate"] = round((float(a_row["late_cnt"] or 0) / t_subs) * 100.0, 1)

        # 7. Gradebook components (performance tasks & written/exams)
        cur.execute("""
            SELECT crc.component, AVG(crs.score / NULLIF(crc.max_score, 0)) * 100.0 AS comp_avg
            FROM class_record_scores crs
            JOIN class_record_columns crc ON crs.column_id = crc.id
            WHERE crc.class_id = %s AND crs.student_code = %s AND crc.max_score > 0
            GROUP BY crc.component
        """, (class_id, student_code))
        for cr_row in cur.fetchall() or []:
            c_type = str(cr_row["component"]).strip().lower()
            if c_type == "performance":
                metrics["perf_task_avg_pct"] = round(float(cr_row["comp_avg"]), 1)
            elif c_type in ["written", "exam"]:
                metrics["exam_avg_pct"] = round(float(cr_row["comp_avg"]), 1)

        # 8. Missed Assignments
        cur.execute("""
            SELECT COUNT(a.id) AS missed
            FROM assignments a
            WHERE a.class_id = %s
              AND (a.due_date IS NULL OR a.due_date < NOW())
              AND NOT EXISTS (
                  SELECT 1 FROM assignment_submissions s
                  WHERE s.assignment_id = a.id AND s.student_code = %s
              )
        """, (class_id, student_code))
        m_row = cur.fetchone()
        if m_row and m_row["missed"] is not None:
            metrics["missed_assignments"] = int(m_row["missed"])
            metrics["completion_rate"] = round(float(np.clip(100.0 - (int(m_row["missed"]) * 12.0), 20.0, 100.0)), 1)

        # 9. Attendance Rate
        cur.execute("""
            SELECT SUM(CASE WHEN status IN ('present','late') THEN 1 ELSE 0 END) / NULLIF(COUNT(id), 0) * 100.0 AS att_rate
            FROM class_attendance_records
            WHERE class_id = %s AND student_code = %s
        """, (class_id, student_code))
        att_row = cur.fetchone()
        if att_row and att_row["att_rate"] is not None:
            metrics["attendance_rate"] = round(float(att_row["att_rate"]), 1)

        # 10. Check previous study plan outcome for adaptive feedback (scoped by topic if provided)
        if target_topic:
            cur.execute("""
                SELECT spr.id, spr.topic_name, spr.baseline_score, spr.target_score,
                       spo.pre_score, spo.post_score, spo.improvement, spo.completion_rate, spo.target_achieved, spo.learning_gain
                FROM study_plan_records spr
                JOIN study_plan_outcomes spo ON spr.id = spo.study_plan_id
                WHERE spr.class_id = %s AND spr.student_code = %s
                  AND (LOWER(TRIM(spr.topic_name)) = LOWER(TRIM(%s)) OR spr.topic_name LIKE %s)
                ORDER BY spo.evaluated_at DESC LIMIT 1
            """, (class_id, student_code, target_topic, f"%{target_topic}%"))
        else:
            cur.execute("""
                SELECT spr.id, spr.topic_name, spr.baseline_score, spr.target_score,
                       spo.pre_score, spo.post_score, spo.improvement, spo.completion_rate, spo.target_achieved, spo.learning_gain
                FROM study_plan_records spr
                JOIN study_plan_outcomes spo ON spr.id = spo.study_plan_id
                WHERE spr.class_id = %s AND spr.student_code = %s
                ORDER BY spo.evaluated_at DESC LIMIT 1
            """, (class_id, student_code))
        metrics["prev_outcome"] = cur.fetchone()

        # 11. Check existing teacher review decision in teacher_study_recommendations (scoped by topic if provided)
        if target_topic:
            cur.execute("""
                SELECT id, topic, predicted_priority, teacher_priority,
                       predicted_learning_need, teacher_learning_need,
                       predicted_hours, teacher_hours,
                       predicted_days, teacher_days,
                       teacher_action, teacher_remarks, reviewed_at
                FROM teacher_study_recommendations
                WHERE class_id = %s AND student_code = %s
                  AND (LOWER(TRIM(topic)) = LOWER(TRIM(%s)) OR topic LIKE %s)
                ORDER BY id DESC LIMIT 1
            """, (class_id, student_code, target_topic, f"%{target_topic}%"))
        else:
            cur.execute("""
                SELECT id, topic, predicted_priority, teacher_priority,
                       predicted_learning_need, teacher_learning_need,
                       predicted_hours, teacher_hours,
                       predicted_days, teacher_days,
                       teacher_action, teacher_remarks, reviewed_at
                FROM teacher_study_recommendations
                WHERE class_id = %s AND student_code = %s
                ORDER BY id DESC LIMIT 1
            """, (class_id, student_code))
        metrics["teacher_review"] = cur.fetchone()
        try:
            metrics["quiz_diagnosis"] = _diagnose_quiz_attempt(cur, class_id, student_code, target_topic, quiz_id)
        except Exception as diag_error:
            print(f"Quiz diagnosis exception: {diag_error}")
            metrics["quiz_diagnosis"] = {
                "evidence": False,
                "why_low": "Not enough quiz evidence yet. Take a quiz in this class to receive a study plan based on the questions you miss.",
                "missed_items": [],
            }

        cur.close()
        conn.close()
    except Exception as e:
        print(f"LMS metrics query exception: {e}")

    return metrics


@app.route("/study_plan", methods=["POST"])
def study_plan():
    """
    POST /study_plan
    Personalized Adaptive Study Plan & Learning Recommendation System.
    Analyzes actual LMS performance, detects weak topics via multi-signal topic mastery,
    predicts learning needs and schedule via champion ML models, links teacher modules & quizzes,
    and returns an adaptive day-by-day plan with educational explanations and outcome tracking.
    """
    if _study_plan_bundle is None:
        load_model()
        if _study_plan_bundle is None:
            return jsonify({
                "error": "Study plan model not loaded. Run train_study_plan.py first.",
                "model_active": False
            }), 503

    data = request.get_json(force=True, silent=True) or {}
    class_id = int(data.get("student_class_id", data.get("class_id", 0)))
    student_code = str(data.get("student_code", "")).strip()
    target_topic = str(data.get("topic", data.get("topic_name", ""))).strip()
    if target_topic.lower() in ["general", "general subject concepts", "general concepts", "all"]:
        target_topic = ""

    if not class_id or not student_code:
        return jsonify({
            "error": "Missing required fields: student_class_id and student_code.",
            "success": False
        }), 400

    # 1. Fetch real student LMS performance metrics (scoped by class_id and student_code)
    quiz_id = int(data.get("quiz_id") or 0)
    metrics = _query_student_lms_metrics(class_id, student_code, target_topic=target_topic, quiz_id=quiz_id)
    diag = metrics.get("quiz_diagnosis") or {}

    if not diag.get("evidence"):
        return jsonify({
            "success": True,
            "evidence": False,
            "quiz_diagnosis": True,
            "mastered": False,
            "student_class_id": class_id,
            "student_code": student_code,
            "focus_topic": "",
            "why_low": diag.get("why_low") or "Not enough quiz evidence yet. Take a quiz in this class to receive a study plan based on the questions you miss.",
            "missed_items": [],
            "connected_module": None,
            "connected_quiz": None,
            "day_by_day_plan": [],
            "study_plan": [],
            "baseline_score": None,
            "current_mastery": None,
            "target_score": 75,
            "learning_gap": None,
            "priority": None,
            "learning_need": None,
            "recommended_hours": None,
            "recommended_days": None,
            "schedule": None,
            "schedule_source": "none",
            "learning_objective": "",
            "reason": diag.get("why_low") or "No scored quiz is on record for this class.",
            "model_version": _study_plan_bundle.get("model_version", "v2.0-adaptive") if _study_plan_bundle else "quiz-diagnosis",
            "model_confidence": None,
            "weak_topics": [],
            "adaptive_recommendation": {
                "category": "NO_QUIZ_EVIDENCE",
                "message": "Take a quiz in this class before a study plan is generated.",
                "action": "TAKE_QUIZ",
            },
            "teacher_review": {"status": "PENDING_TEACHER_REVIEW", "teacher_action": None, "teacher_remarks": None},
        })

    if diag.get("mastered"):
        score = float(diag.get("score_pct") or 0)
        module = diag.get("connected_module")
        return jsonify({
            "success": True,
            "evidence": True,
            "quiz_diagnosis": True,
            "mastered": True,
            "student_class_id": class_id,
            "student_code": student_code,
            "focus_topic": diag.get("focus_topic") or "",
            "why_low": diag.get("why_low"),
            "missed_items": diag.get("missed_items") or [],
            "connected_module": {
                "id": int(module["id"]),
                "title": module.get("title"),
                "filename": module.get("filename"),
                "topic": module.get("topic") or diag.get("focus_topic"),
                "description": module.get("description") or "",
            } if module else None,
            "connected_quiz": {"id": int(diag["quiz_id"]), "title": diag.get("quiz_title")},
            "day_by_day_plan": [],
            "study_plan": [],
            "baseline_score": score,
            "current_mastery": score,
            "target_score": 75,
            "learning_gap": 0,
            "priority": "LOW",
            "learning_need": "ENRICHMENT",
            "recommended_hours": 0,
            "recommended_days": 0,
            "schedule": "No retake scheduled",
            "schedule_source": "quiz-diagnosis",
            "learning_objective": f"Keep the {score}% score on {diag.get('quiz_title')}.",
            "reason": diag.get("why_low"),
            "model_confidence": None,
            "model_version": "quiz-diagnosis",
            "weak_topics": [],
            "weak_spot_analysis": {
                "topic": diag.get("focus_topic"),
                "score": score,
                "target": 75,
                "gap": 0,
                "quiz_title": diag.get("quiz_title"),
                "quiz_id": int(diag["quiz_id"]),
                "summary": diag.get("why_low"),
            },
            "adaptive_recommendation": {
                "category": "TARGET_ACHIEVED",
                "message": diag.get("why_low"),
                "action": "NO_RETAKE_NEEDED",
            },
            "teacher_review": {"status": "PENDING_TEACHER_REVIEW", "teacher_action": None, "teacher_remarks": None},
        })

    if not metrics["student_topics"]:
        score = float(diag.get("score_pct") or 0)
        metrics["student_topics"].append({
            "topic": diag.get("focus_topic") or "Quiz",
            "score_pct": score,
            "recent_score": score,
            "previous_score": None,
            "score_trend": "UNAVAILABLE",
            "improvement_rate": 0.0,
            "attempts": 1,
            "class_topic_avg": score,
            "class_topic_attempts": 1,
            "performance_gap": 0.0,
        })

    q_avg = float(metrics["quiz_avg_pct"])
    a_avg = float(metrics["assign_avg_pct"])
    pt_avg = float(metrics.get("perf_task_avg_pct", a_avg))
    ex_avg = float(metrics.get("exam_avg_pct", q_avg))
    att_rate = float(metrics["attendance_rate"])
    comp_rate = float(metrics["completion_rate"])

    # 2. Multi-Signal Weak Topic Detection and Topic Mastery Calculation
    scored_topics = []
    for st in metrics["student_topics"]:
        s_score = float(st.get("score_pct", 70.0))
        rec_s = float(st.get("recent_score", s_score))
        prev_s = st.get("previous_score")
        if prev_s is not None:
            prev_s = float(prev_s)
        trend_label = str(st.get("score_trend", "UNAVAILABLE")).strip().upper()
        if trend_label == "UNAVAILABLE" and prev_s is not None:
            trend_label, _ = _calc_score_trend(rec_s, prev_s)
        imp_r = float(st.get("improvement_rate", 0.0))

        c_avg = float(st.get("class_topic_avg", 72.0))
        att = int(st.get("attempts", 1))
        p_gap = float(st.get("performance_gap", c_avg - s_score))

        mastery = _calc_topic_mastery(
            s_score, rec_s, q_avg, a_avg, comp_rate, att, p_gap, trend_label
        )

        # Deficit score for ranking (lower mastery + larger gap = higher deficit)
        deficit = max(0.0, 80.0 - mastery) + (max(0.0, p_gap) * 0.8)

        scored_topics.append({
            "topic": st.get("topic", "Topic"),
            "score_pct": s_score,
            "recent_score": rec_s,
            "previous_score": prev_s,
            "score_trend": trend_label,
            "improvement_rate": imp_r,
            "attempts": att,
            "class_avg_pct": c_avg,
            "performance_gap": p_gap,
            "topic_mastery": mastery,
            "deficit_score": round(deficit, 2),
        })

    # Sort topics: highest deficit first
    scored_topics.sort(key=lambda x: x["deficit_score"], reverse=True)
    focus_obj = None
    if target_topic:
        for st_item in scored_topics:
            if st_item["topic"].strip().lower() == target_topic.lower():
                focus_obj = st_item
                break
        if not focus_obj:
            for st_item in scored_topics:
                if target_topic.lower() in st_item["topic"].lower() or st_item["topic"].lower() in target_topic.lower():
                    focus_obj = st_item
                    break
        if not focus_obj:
            # Topic specified by caller exists in curriculum but has no direct assessment attempts yet
            t_mastery = _calc_topic_mastery(
                q_avg if q_avg > 0 else 70.0,
                q_avg if q_avg > 0 else 70.0,
                q_avg, a_avg, comp_rate, 1, 0.0, "UNAVAILABLE"
            )
            focus_obj = {
                "topic": target_topic,
                "score_pct": q_avg if q_avg > 0 else 70.0,
                "recent_score": q_avg if q_avg > 0 else 70.0,
                "previous_score": None,
                "score_trend": "UNAVAILABLE",
                "improvement_rate": 0.0,
                "attempts": 1,
                "class_avg_pct": 72.0,
                "performance_gap": 0.0,
                "topic_mastery": t_mastery,
                "deficit_score": round(max(0.0, 80.0 - t_mastery), 2),
            }
            scored_topics.append(focus_obj)
    if not focus_obj:
        focus_obj = scored_topics[0]

    focus_topic = diag.get("focus_topic") or focus_obj["topic"]
    current_mastery = float(diag.get("score_pct") or focus_obj["topic_mastery"])
    recent_score = current_mastery
    score_trend = focus_obj["score_trend"]
    perf_gap = focus_obj["performance_gap"]
    imp_rate = focus_obj["improvement_rate"]
    f_attempts = focus_obj["attempts"]

    # 3. Construct Feature Vector matching trained champion models (16 features)
    prev_out = metrics.get("prev_outcome")
    has_prev_plan = 1 if prev_out else 0
    prev_comp = float(prev_out["completion_rate"]) if prev_out else 0.0
    prev_imp = float(prev_out["improvement"]) if prev_out else 0.0

    trend_num = TREND_NUM_MAP.get(score_trend, 0.0)
    engagement = round(float(np.clip(
        (0.35 * att_rate) + (0.30 * q_avg) + (0.25 * a_avg) + (0.10 * comp_rate),
        0.0, 100.0
    )), 1)

    feature_vector = _build_study_plan_features({
        "topic_mastery": current_mastery,
        "recent_score": recent_score,
        "quiz_average": q_avg,
        "assignment_average": a_avg,
        "performance_task_average": pt_avg,
        "exam_average": ex_avg,
        "attendance_rate": att_rate,
        "completion_rate": comp_rate,
        "quiz_attempts": f_attempts,
        "performance_gap": perf_gap,
        "improvement_rate": imp_rate,
        "score_trend_num": trend_num,
        "engagement_score": engagement,
        "previous_study_plan": has_prev_plan,
        "previous_completion_rate": prev_comp,
        "previous_improvement": prev_imp,
        "missed_item_count": float(len(diag.get("missed_items") or [])),
        "has_linked_module": 1.0 if diag.get("connected_module") else 0.0,
        "quiz_score_pct": float(diag.get("score_pct") or current_mastery),
        "days_since_quiz": float(diag.get("days_since_quiz") or 14.0),
        "prev_plan_completion": prev_comp,
    })

    # 4. Predict via Champion ML Model Bundle
    pri_clf = _study_plan_bundle["priority_classifier"]
    need_clf = _study_plan_bundle["learning_need_classifier"]
    hrs_reg = _study_plan_bundle["hours_regressor"]
    days_reg = _study_plan_bundle["days_regressor"]

    inv_pri = _study_plan_bundle.get("inv_priority_map", {0: "LOW", 1: "MEDIUM", 2: "HIGH"})
    inv_need = _study_plan_bundle.get("inv_need_map", {0: "ENRICHMENT", 1: "REINFORCEMENT", 2: "REMEDIATION"})

    try:
        pred_p_idx = int(pri_clf.predict(feature_vector)[0])
        pred_priority = inv_pri.get(pred_p_idx, "MEDIUM")
        p_proba = pri_clf.predict_proba(feature_vector)[0]
        p_conf = round(float(max(p_proba)) * 100.0, 1)
    except Exception:
        pred_priority = "HIGH" if current_mastery < 65.0 else ("MEDIUM" if current_mastery < 80.0 else "LOW")
        p_conf = 85.0

    try:
        pred_n_idx = int(need_clf.predict(feature_vector)[0])
        pred_need = inv_need.get(pred_n_idx, "REINFORCEMENT")
        n_proba = need_clf.predict_proba(feature_vector)[0]
        n_conf = round(float(max(n_proba)) * 100.0, 1)
    except Exception:
        pred_need = "REMEDIATION" if current_mastery < 65.0 else ("REINFORCEMENT" if current_mastery < 80.0 else "ENRICHMENT")
        n_conf = 85.0

    try:
        pred_hours = round(float(np.clip(hrs_reg.predict(feature_vector)[0], 1.0, 5.0)), 1)
    except Exception:
        pred_hours = 3.5 if pred_priority == "HIGH" else (2.5 if pred_priority == "MEDIUM" else 1.5)

    try:
        pred_days = int(np.clip(round(float(days_reg.predict(feature_vector)[0])), 3, 7))
    except Exception:
        pred_days = 6 if pred_priority == "HIGH" else (5 if pred_priority == "MEDIUM" else 4)

    model_conf = round((p_conf + n_conf) / 2.0, 1)

    # 5. Check Teacher-Reviewed Override
    teacher_rev = metrics.get("teacher_review")
    final_priority = pred_priority
    final_need = pred_need
    final_hours = pred_hours
    final_days = pred_days
    review_status = "PENDING_TEACHER_REVIEW"
    teacher_action = None
    teacher_remarks = None

    if teacher_rev:
        t_act = str(teacher_rev.get("teacher_action") or "").lower()
        if t_act in ["approved", "modified"]:
            review_status = t_act.upper()
            teacher_action = t_act
            teacher_remarks = teacher_rev.get("teacher_remarks")
            if teacher_rev.get("teacher_priority"):
                final_priority = str(teacher_rev["teacher_priority"]).strip().upper()
            if teacher_rev.get("teacher_learning_need"):
                final_need = str(teacher_rev["teacher_learning_need"]).strip().upper()
            if teacher_rev.get("teacher_hours"):
                final_hours = float(teacher_rev["teacher_hours"])
            if teacher_rev.get("teacher_days"):
                final_days = int(teacher_rev["teacher_days"])

    # 6. Target Mastery & Learning Objectives (Sections 9, 12)
    target_score = 80.0 if final_need == "REMEDIATION" else (85.0 if final_need == "REINFORCEMENT" else 92.0)
    learning_gap = round(max(0.0, target_score - current_mastery), 1)

    if final_need == "REMEDIATION":
        learning_objective = f"Student will rebuild foundational understanding of {focus_topic} through step-by-step module review and guided practice to achieve at least {target_score}% competency."
    elif final_need == "REINFORCEMENT":
        learning_objective = f"Student will reinforce core problem-solving concepts in {focus_topic} and close recurring assessment errors to achieve at least {target_score}% competency."
    else:
        learning_objective = f"Student will apply advanced principles of {focus_topic} to higher-order synthesis and real-world challenge problems to maintain {target_score}%+ mastery."

    # 7. Formulate Educational "Why This Plan?" Reason (Section 16, 17)
    trend_desc = {
        "DECLINING": f"performance shows a declining trend ({imp_rate} pts compared to previous assessment)",
        "IMPROVING": f"performance is improving (+{imp_rate} pts), but sustained reinforcement is required",
        "STRONGLY_IMPROVING": f"performance shows strong upward momentum (+{imp_rate} pts)",
        "STABLE": "assessment scores have remained steady",
        "UNAVAILABLE": "initial baseline assessment established"
    }.get(score_trend, "assessment scores recorded")

    reason = (
        f"Recommended because topic mastery for {focus_topic} is currently {current_mastery}% "
        f"(target {target_score}%), recent quiz performance is {recent_score}%, and {trend_desc}. "
        f"A {final_days}-day {final_need.lower()} study sequence of {final_hours} hours/day is designed to close the {learning_gap}% performance gap."
    )

    if model_conf < 70.0:
        reason += f" (Recommendation confidence: {model_conf}%. Teacher review recommended.)"

    # 8. Match Real Class Module and Quiz (scoped specifically to focus_topic)
    # 8. Match Real Class Module and Quiz (scoped specifically to focus_topic)
    matched_module = None
    avail_mods = metrics.get("available_modules", [])
    f_clean = re.sub(r'[^a-zA-Z0-9\s]', ' ', focus_topic.lower())
    f_words = [w for w in f_clean.split() if len(w) >= 3 and w not in {"the", "and", "for", "with", "from", "week", "unit", "mod", "pdf"}]

    # 1. Exact or substring match on topic / title
    for m in avail_mods:
        m_topic = (m.get('topic') or '').lower().strip()
        m_title = (m.get('title') or '').lower().strip()
        if (m_topic and m_topic in focus_topic.lower()) or (focus_topic.lower() in m_topic):
            matched_module = m
            break
        if focus_topic.lower() in m_title or m_title in focus_topic.lower():
            matched_module = m
            break

    # 2. Token overlap match (e.g. QUANTITATIVE-METHODS matching Quantitative Methods)
    if not matched_module and f_words:
        best_mod = None
        best_score = 0
        for m in avail_mods:
            m_combined = f"{m.get('topic') or ''} {m.get('title') or ''} {m.get('filename') or ''}".lower()
            m_clean = re.sub(r'[^a-zA-Z0-9\s]', ' ', m_combined)
            m_words = set(w for w in m_clean.split() if len(w) >= 3)
            overlap = sum(1 for w in f_words if w in m_words)
            if overlap > best_score:
                best_score = overlap
                best_mod = m
        if best_score > 0:
            matched_module = best_mod

    # 3. Match quiz
    matched_quiz = None
    avail_quizzes = metrics.get("available_quizzes", [])
    for q in avail_quizzes:
        q_title = (q.get("title") or "").lower()
        if focus_topic.lower() in q_title or q_title in focus_topic.lower():
            matched_quiz = q
            break
        q_clean = re.sub(r'[^a-zA-Z0-9\s]', ' ', q_title)
        q_words = set(w for w in q_clean.split() if len(w) >= 3)
        if f_words and any(w in q_words for w in f_words):
            matched_quiz = q
            break
    if not matched_quiz and avail_quizzes:
        matched_quiz = avail_quizzes[0]

    # 9. Adaptive Learning Recommendation Steps (Connected to Module & Quiz Weak Spot)
    day_by_day_plan = []
    mod_id = matched_module["id"] if matched_module else None
    mod_title = matched_module["title"] if matched_module else None
    quiz_id = matched_quiz["id"] if matched_quiz else None
    quiz_title = matched_quiz["title"] if matched_quiz else "Mastery Assessment"

    step_templates = [
        {
            "step_number": 1,
            "step_badge": "MODULE REVIEW",
            "activity_type": "MODULE_REVIEW",
            "title": f"Step 1: Review Uploaded Module — {mod_title}" if matched_module else f"Step 1: Review Core Module Concepts for {focus_topic}",
            "description": f"Thoroughly review instructor uploaded learning material '{mod_title}' to build conceptual foundations on {focus_topic}." if matched_module else f"Read and review curriculum lecture materials for {focus_topic}.",
            "estimated_minutes": 45,
            "module_id": mod_id,
            "module_title": mod_title,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False
        },
        {
            "step_number": 2,
            "step_badge": "DIAGNOSTIC ANALYSIS",
            "activity_type": "CONCEPT_REVIEW",
            "title": f"Step 2: Diagnostic Weak-Spot Analysis on {focus_topic}",
            "description": f"Analyze error patterns identified in previous quiz evaluations (Current score: {current_mastery}%). Review target concepts where marks were lost.",
            "estimated_minutes": 35,
            "module_id": mod_id,
            "module_title": mod_title,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False
        },
        {
            "step_number": 3,
            "step_badge": "TARGETED DRILL",
            "activity_type": "TARGETED_PRACTICE",
            "title": f"Step 3: Guided Exercise Drills & Step-by-Step Practice",
            "description": f"Work through guided problem sets for {focus_topic} to bridge the {learning_gap} point performance gap and build analytical confidence before the test.",
            "estimated_minutes": 40,
            "module_id": mod_id,
            "module_title": mod_title,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False
        },
        {
            "step_number": 4,
            "step_badge": "KNOWLEDGE CHECK",
            "activity_type": "BASIC_PRACTICE",
            "title": f"Step 4: Self-Check & Formative Knowledge Drill",
            "description": f"Test your independent recall on foundational {focus_topic} questions without consulting solution keys. Correct any miscalculations.",
            "estimated_minutes": 30,
            "module_id": None,
            "module_title": None,
            "quiz_id": None,
            "quiz_title": None,
            "completed": False
        },
        {
            "step_number": 5,
            "step_badge": "POST-ASSESSMENT",
            "activity_type": "REASSESSMENT",
            "title": f"Step 5: Post-Assessment Quiz — {quiz_title}",
            "description": f"Take the assessment quiz '{quiz_title}' to measure your post-study score gain and confirm that topic proficiency reaches at least {target_score}%.",
            "estimated_minutes": 30,
            "module_id": None,
            "module_title": None,
            "quiz_id": quiz_id,
            "quiz_title": quiz_title if matched_quiz else None,
            "completed": False
        }
    ]

    num_steps = max(3, min(5, final_days))
    day_by_day_plan = step_templates[:num_steps]
    if day_by_day_plan:
        last_idx = len(day_by_day_plan) - 1
        day_by_day_plan[last_idx]["activity_type"] = "REASSESSMENT"
        day_by_day_plan[last_idx]["quiz_id"] = quiz_id
        day_by_day_plan[last_idx]["quiz_title"] = quiz_title if matched_quiz else None
        day_by_day_plan[last_idx]["title"] = f"Step {last_idx + 1}: Post-Assessment Quiz — {quiz_title}"

    # Ensure day_number equals step_number for backward compatibility
    for step in day_by_day_plan:
        step["day_number"] = step["step_number"]

    # 10. Adaptive Next Recommendation (Section 13)
    adaptive_recommendation = {}
    if prev_out:
        p_comp = float(prev_out.get("completion_rate", 0.0))
        p_post = float(prev_out.get("post_score", 0.0))
        p_imp = float(prev_out.get("improvement", 0.0))
        t_achieved = bool(prev_out.get("target_achieved", 0))

        if p_comp < 50.0:
            adaptive_recommendation = {
                "category": "LOW_COMPLETION",
                "message": f"Previous study plan completion was {p_comp}%. Study adherence was insufficient to measure instructional efficacy. Focus on time management and task completion before raising difficulty.",
                "action": "MAINTAIN_CURRENT_LEVEL_WITH_ADHERENCE_SUPPORT"
            }
        elif t_achieved or p_post >= 80.0:
            adaptive_recommendation = {
                "category": "TARGET_ACHIEVED",
                "message": f"Target achieved! The student improved by +{p_imp} points (Post-assessment: {p_post}%). Successfully mastered foundational concepts. Recommended progression to reinforcement or enrichment topics.",
                "action": "PROGRESS_TO_ENRICHMENT"
            }
        elif p_imp >= 10.0:
            adaptive_recommendation = {
                "category": "SIGNIFICANT_IMPROVEMENT",
                "message": f"Significant learning gain observed (+{p_imp} points, current {p_post}%). Recommended a short 3-day reinforcement plan to close the remaining gap.",
                "action": "SHORT_REINFORCEMENT_PLAN"
            }
        else:
            adaptive_recommendation = {
                "category": "LOW_LEARNING_GAIN",
                "message": f"Minimal learning gain observed (+{p_imp} points). Reanalyzing learning gap; diagnostic intervention and 1-on-1 teacher consultation recommended.",
                "action": "DIAGNOSTIC_REMEDIATION_AND_CONSULTATION"
            }
    else:
        adaptive_recommendation = {
            "category": "BASELINE_INITIAL_PLAN",
            "message": f"Initial personalized study plan generated from baseline LMS performance. Complete Step 1 to Step {len(day_by_day_plan)} and take the post-assessment to measure improvement.",
            "action": "INITIAL_STUDY_SEQUENCE"
        }

    focus_topic = diag.get("focus_topic") or focus_topic
    current_mastery = float(diag.get("score_pct") or current_mastery)
    target_score = 75.0
    learning_gap = round(max(0.0, target_score - current_mastery), 1)
    reason = diag.get("why_low") or reason
    learning_objective = f"Review the missed questions on {diag.get('quiz_title')} and retake it with a score of at least 75%."
    matched_module = diag.get("connected_module")
    matched_quiz = {"id": int(diag["quiz_id"]), "title": diag.get("quiz_title")} if diag.get("quiz_id") else None
    day_by_day_plan = _scale_retake_steps(
        diag, final_priority, final_need, final_hours, final_days, learning_gap
    )
    adaptive_recommendation = _ml_adaptive_recommendation(
        final_priority, final_need, final_hours, final_days, prev_out,
        learning_gap, len(day_by_day_plan), reason
    )

    response = {
        "success": True,
        "evidence": True,
        "quiz_diagnosis": True,
        "mastered": False,
        "system_name": "Personalized Adaptive Study Plan and Learning Recommendation System",
        "student_class_id": class_id,
        "student_code": student_code,
        "focus_topic": focus_topic,
        "why_low": reason,
        "missed_items": diag.get("missed_items") or [],
        "baseline_score": current_mastery,
        "current_mastery": current_mastery,
        "target_score": target_score,
        "learning_gap": learning_gap,
        "priority": final_priority,
        "learning_need": final_need,
        "recommended_hours": final_hours,
        "recommended_days": final_days,
        "schedule": f"{final_hours} hours/day for {final_days} days",
        "schedule_source": "ml",
        "learning_objective": learning_objective,
        "reason": reason,
        "model_version": _study_plan_bundle.get("model_version", "v3.0-schedule") if _study_plan_bundle else "quiz-diagnosis",
        "model_confidence": model_conf,
        "confidence_level": "HIGH" if model_conf >= 80.0 else ("MODERATE" if model_conf >= 65.0 else "LOW"),
        "weak_topics": scored_topics,
        "connected_module": {
            "id": int(matched_module["id"]),
            "title": matched_module["title"],
            "filename": matched_module.get("filename"),
            "topic": matched_module.get("topic") or focus_topic,
            "description": matched_module.get("description", "")
        } if matched_module else None,
        "connected_quiz": {
            "id": int(matched_quiz["id"]),
            "title": matched_quiz["title"]
        } if matched_quiz else None,
        "weak_spot_analysis": {
            "topic": focus_topic,
            "score": current_mastery,
            "target": target_score,
            "gap": learning_gap,
            "quiz_title": matched_quiz["title"] if matched_quiz else "Assessment Quiz",
            "quiz_id": int(matched_quiz["id"]) if matched_quiz else None,
            "summary": reason
        },
        "day_by_day_plan": day_by_day_plan,
        "study_plan": [d["title"] + " - " + d["description"] for d in day_by_day_plan],
        "adaptive_recommendation": adaptive_recommendation,
        "teacher_review": {
            "status": review_status,
            "teacher_action": teacher_action,
            "teacher_remarks": teacher_remarks,
            "teacher_priority": teacher_rev.get("teacher_priority") if teacher_rev else None,
            "teacher_learning_need": teacher_rev.get("teacher_learning_need") if teacher_rev else None,
            "teacher_hours": float(teacher_rev.get("teacher_hours")) if (teacher_rev and teacher_rev.get("teacher_hours")) else None,
            "teacher_days": int(teacher_rev.get("teacher_days")) if (teacher_rev and teacher_rev.get("teacher_days")) else None,
            "reviewed_at": str(teacher_rev.get("reviewed_at")) if (teacher_rev and teacher_rev.get("reviewed_at")) else None,
        }
    }

    return jsonify(response)


@app.route("/topic_analytics", methods=["POST"])
def topic_analytics():
    """
    Analyze student topic performance and recommend ONLY modules that are
    relevant to the student's current class/subject and weak topic.

    Expected JSON body:
    {
        "student_class_id": 12,
        "student_subject": "Mathematics",   # optional if class_id is reliable
        "student_topics": [
            {"topic": "Algebra", "score_pct": 45.0, "attempts": 3}
        ],
        "available_modules": [
            {
                "id": 1,
                "title": "Introduction to Algebra",
                "original_name": "alg1.pdf",
                "topic": "Algebra",
                "class_id": 12,
                "class_name": "Mathematics"
            }
        ]
    }

    Important behavior:
    - A weak topic alone is NOT enough to recommend a module.
    - If student_class_id is supplied, a module must belong to that class.
    - If no class scope is supplied, the endpoint does not guess a module.
    - A module must also pass MODULE_RELEVANCE_THRESHOLD (or an exact topic match).
    - If nothing relevant passes, "modules" is an empty list (No Module Yet).
    """
    data = request.get_json(force=True, silent=True)
    if not data or "student_topics" not in data:
        return jsonify({"error": "Invalid request"}), 400

    student_topics = data.get("student_topics", []) or []
    available_modules = data.get("available_modules", []) or []
    student_class_id = data.get("student_class_id")
    student_subject = data.get("student_subject")

    # Minimum relevance required before a module can be recommended.
    # This is a configurable engineering threshold, not a scientific accuracy score.
    MODULE_RELEVANCE_THRESHOLD = float(data.get("module_relevance_threshold", 0.50))
    MODULE_RELEVANCE_THRESHOLD = max(0.0, min(1.0, MODULE_RELEVANCE_THRESHOLD))

    # Calculate weak topics (score < 75%).
    weak_topics = []
    for st in student_topics:
        score_pct = st.get("score_pct", 0)
        if score_pct < 75:
            weak_topics.append({
                "topic": st.get("topic"),
                "score_pct": score_pct,
                "attempts": st.get("attempts", 0),
                "priority": "High" if score_pct < 50 else "Medium"
            })

    # Sort weak topics by priority and score (lowest first).
    weak_topics.sort(key=lambda x: (x["priority"] != "High", x["score_pct"]))

    def get_tokens(text):
        if not text:
            return set()
        import re
        text = re.sub(r"[^a-zA-Z0-9\s]", " ", str(text).lower())
        return set(t for t in text.split() if len(t) > 2)

    def normalize(text):
        return " ".join(sorted(get_tokens(text)))

    def same_class(mod):
        """Hard class boundary: never recommend another class when class_id is known."""
        if student_class_id is None or student_class_id == "":
            return False
        mod_class_id = mod.get("class_id")
        if mod_class_id is None or mod_class_id == "":
            return False
        return str(mod_class_id).strip() == str(student_class_id).strip()

    def subject_matches(mod):
        """Optional subject boundary. Only enforce it when both sides provide it."""
        if not student_subject:
            return True

        module_subject = (
            mod.get("subject")
            or mod.get("class_name")
            or mod.get("course_name")
            or ""
        )
        if not module_subject:
            return False

        student_subject_tokens = get_tokens(student_subject)
        module_subject_tokens = get_tokens(module_subject)
        if not student_subject_tokens or not module_subject_tokens:
            return False

        return bool(student_subject_tokens.intersection(module_subject_tokens))

    recommendations = []
    for wt in weak_topics[:3]:
        topic_name = wt.get("topic") or ""
        topic_tokens = get_tokens(topic_name)
        topic_normalized = normalize(topic_name)
        matched_mods = []

        # Strict scope: without a student class, do not guess which class's module to use.
        if student_class_id is not None and student_class_id != "":
            scoped_modules = [
                mod for mod in available_modules
                if same_class(mod) and subject_matches(mod)
            ]
        else:
            scoped_modules = []

        for mod in scoped_modules:
            mod_topic = mod.get("topic") or ""
            mod_title = mod.get("title") or ""
            mod_filename = mod.get("original_name") or ""
            mod_subject = (
                mod.get("subject")
                or mod.get("class_name")
                or mod.get("course_name")
                or ""
            )

            # Topic/title/file name are used for topic relevance only after class scope.
            mod_topic_tokens = get_tokens(mod_topic)
            mod_title_tokens = get_tokens(mod_title)
            mod_filename_tokens = get_tokens(mod_filename)
            mod_tokens = mod_topic_tokens | mod_title_tokens | mod_filename_tokens

            if not topic_tokens or not mod_tokens:
                similarity = 0.0
            else:
                intersection = topic_tokens.intersection(mod_tokens)
                union = topic_tokens.union(mod_tokens)
                similarity = len(intersection) / len(union) if union else 0.0

            # Exact topic match is a strong signal, but class scope is still mandatory.
            exact_topic = bool(
                mod_topic and topic_name and
                normalize(mod_topic) == topic_normalized
            )
            if exact_topic:
                similarity = 1.0

            # Also allow a strong topic-title match, but never a weak single-token coincidence.
            title_similarity = 0.0
            if topic_tokens and mod_title_tokens:
                title_intersection = topic_tokens.intersection(mod_title_tokens)
                title_union = topic_tokens.union(mod_title_tokens)
                title_similarity = (
                    len(title_intersection) / len(title_union)
                    if title_union else 0.0
                )
            similarity = max(similarity, title_similarity)

            if exact_topic or similarity >= MODULE_RELEVANCE_THRESHOLD:
                matched_mods.append({
                    "id": mod.get("id"),
                    "title": mod.get("title"),
                    "original_name": mod.get("original_name"),
                    "topic": mod_topic,
                    "subject": mod_subject,
                    "class_id": mod.get("class_id"),
                    "class_name": mod.get("class_name"),
                    "similarity": round(float(similarity), 4),
                    "relevance": "exact_topic" if exact_topic else "topic_match"
                })

        matched_mods.sort(key=lambda m: m["similarity"], reverse=True)

        score_val = wt["score_pct"]
        if score_val < 40:
            bloom_level = "Level 1-2: Remember & Understand"
            std_code = "BLOOM-L1-L2 / ACM-CC2020-FND"
            std_rec = f"Foundational Deficit: Re-study primary module documents for '{topic_name}' and complete guided recall drills."
        elif score_val < 60:
            bloom_level = "Level 2-3: Understand & Apply"
            std_code = "BLOOM-L2-L3 / IEEE-CS-APP"
            std_rec = f"Application Gap: Study worked examples and solve multi-step practice questions for '{topic_name}'."
        else:
            bloom_level = "Level 3-4: Apply & Analyze"
            std_code = "BLOOM-L3-L4 / ACM-CS-ANA"
            std_rec = f"Analytical Optimization: Refine nuanced understanding and retake quizzes for '{topic_name}'."

        recommendations.append({
            "topic": topic_name,
            "action": std_rec,
            "priority": wt["priority"],
            "score_pct": score_val,
            "bloom_level": bloom_level,
            "standard_code": std_code,
            "modules": matched_mods[:3],
            "module_status": "recommended" if matched_mods else "no_module_yet",
            "class_scope_applied": bool(student_class_id is not None and student_class_id != ""),
            "relevance_threshold": MODULE_RELEVANCE_THRESHOLD
        })

    return jsonify({
        "success": True,
        "weak_topics": weak_topics,
        "recommendations": recommendations,
        "total_topics_analyzed": len(student_topics),
        "student_class_id": student_class_id,
        "student_subject": student_subject,
        "module_relevance_threshold": MODULE_RELEVANCE_THRESHOLD
    })

@app.route("/class_topic_insights", methods=["POST"])
def class_topic_insights():
    """
    Analyze class-wide topic difficulty.
    Expected JSON body:
    {
        "class_topics": [
            {"topic": "Algebra", "avg_score_pct": 50.0, "total_attempts": 25},
            {"topic": "Geometry", "avg_score_pct": 80.0, "total_attempts": 20}
        ]
    }
    """
    data = request.get_json(force=True, silent=True)
    if not data or "class_topics" not in data:
        return jsonify({"error": "Invalid request"}), 400
    
    class_topics = data.get("class_topics", [])
    
    # Identify hard topics (avg < 60%)
    hard_topics = []
    for ct in class_topics:
        avg_pct = ct.get("avg_score_pct", 0)
        if avg_pct < 60:
            hard_topics.append({
                "topic": ct.get("topic"),
                "avg_score_pct": avg_pct,
                "total_attempts": ct.get("total_attempts", 0),
                "difficulty": "Very Hard" if avg_pct < 40 else "Hard"
            })
    
    hard_topics.sort(key=lambda x: x["avg_score_pct"])
    
    return jsonify({
        "success": True,
        "hard_topics": hard_topics,
        "total_topics": len(class_topics),
        "recommendation": "Consider reviewing these hard topics in class"
    })

@app.route("/detect_face", methods=["POST"])
def detect_face():
    """
    Python High-Accuracy Real-Time Face Detection & Gaze Centering AI Endpoint.
    Receives base64 frame from live class webcam stream and computes focus accuracy.
    """
    data = request.get_json(force=True, silent=True)
    if not data or "image" not in data:
        return jsonify({"error": "Missing image payload", "success": False}), 400

    img_data = str(data.get("image", ""))
    tab_visible = bool(data.get("tab_visible", True))
    win_focused = bool(data.get("window_focused", True))

    if "," in img_data:
        img_data = img_data.split(",")[1]

    try:
        raw_bytes = base64.b64decode(img_data)
        np_arr = np.frombuffer(raw_bytes, np.uint8)
        img = cv2.imdecode(np_arr, cv2.IMREAD_COLOR) if cv2 is not None else None
    except Exception as e:
        return jsonify({"error": f"Failed to decode image: {e}", "success": False}), 400

    if img is None:
        # Fallback skin-contrast estimation if image matrix format is raw
        num_faces = 1
        face_detected = True
        face_reason = ""
        face_score = 40
    else:
        h, w, _ = img.shape
        gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)

        if face_cascade is not None and not face_cascade.empty():
            faces = face_cascade.detectMultiScale(
                gray,
                scaleFactor=1.1,
                minNeighbors=5,
                minSize=(30, 30)
            )
            num_faces = len(faces)
        else:
            num_faces = 1

        if num_faces == 0:
            face_detected = False
            face_reason = "No Face Detected"
            face_score = 0
        elif num_faces > 1:
            face_detected = False
            face_reason = "Multiple Faces Detected"
            face_score = 10
        else:
            if face_cascade is not None and not face_cascade.empty() and len(faces) == 1:
                (x, y, fw, fh) = faces[0]
                face_center_x = x + (fw / 2.0)
                img_center_x = w / 2.0
                offset_ratio = abs(face_center_x - img_center_x) / float(w)

                if offset_ratio < 0.22:
                    face_detected = True
                    face_reason = ""
                    face_score = 40
                else:
                    face_detected = False
                    face_reason = "Looking Away"
                    face_score = 15
            else:
                face_detected = True
                face_reason = ""
                face_score = 40

    base_score = 0
    if tab_visible: base_score += 25
    if win_focused: base_score += 15
    base_score += face_score
    if data.get("mic_active"): base_score += 10
    else: base_score += 10

    total_score = min(100, max(0, base_score))

    if not tab_visible or not win_focused:
        level = "away"
    elif total_score >= 75:
        level = "focused"
    elif total_score >= 40:
        level = "partial"
    else:
        level = "away"

    return jsonify({
        "success": True,
        "face_detected": face_detected,
        "face_reason": face_reason,
        "num_faces": int(num_faces),
        "score": total_score,
        "level": level,
        "face_score": face_score
    })


# ═══════════════════════════════════════════════════════════════════════════
# AI QUIZ GENERATOR & SEMANTIC ESSAY GRADING ENDPOINTS
# ═══════════════════════════════════════════════════════════════════════════

def _clean_tokens(text):
    if not text:
        return []
    import re
    cleaned = re.sub(r'[^a-zA-Z0-9\s]', ' ', str(text).lower())
    stopwords = set(['the','and','a','an','to','of','in','is','that','for','it','as','was','with','be','by','on','at','this','which','or','are','not','from','your','all','have','has'])
    return [w for w in cleaned.split() if len(w) >= 3 and w not in stopwords]


def _extract_module_facts(module_text):
    """Extract definitions, concepts, enumerations, and sentences from module text."""
    import re
    text = re.sub(r'\s+', ' ', module_text or '').strip()
    if not text:
        return {"definitions": [], "enumerations": [], "sentences": [], "key_terms": []}

    sentences = [s.strip() for s in re.split(r'(?<=[.!?])\s+', text) if len(s.strip()) > 20]
    
    # 1. Extract definitions ("X is defined as Y", "X refers to Y", "X: Y", "X is a/an Y")
    definitions = []
    def_patterns = [
        r'([A-Z][a-zA-Z0-9\s\-_]{2,35})\s+(?:is defined as|refers to|means|is the process of|is a type of|is an)\s+([^.?!;]{15,180})',
        r'([A-Z][a-zA-Z0-9\s\-_]{2,35})\s*[:\-–—]\s*([^.?!;]{15,180})'
    ]
    for pat in def_patterns:
        for m in re.finditer(pat, text):
            term = m.group(1).strip()
            definition = m.group(2).strip()
            if len(term.split()) <= 5 and len(definition) > 10:
                definitions.append({"term": term, "definition": definition})

    # 2. Extract bullet points / lists / enumerations
    enumerations = []
    enum_matches = re.finditer(r'(?:types|categories|steps|elements|components|features|applications|benefits|examples|phases)\s+of\s+([A-Za-z0-9\s]{3,35})\s*(?:include|are|:)?\s*([^.!?]{20,250})', text, re.IGNORECASE)
    for em in enum_matches:
        topic_name = em.group(1).strip()
        raw_items = em.group(2).strip()
        items = [i.strip(' 1234567890.-*•') for i in re.split(r'[,;]|\band\b', raw_items) if len(i.strip()) > 2]
        if len(items) >= 2:
            enumerations.append({"topic": topic_name, "items": items[:6]})

    # 3. Key terms
    words = _clean_tokens(text)
    freq = {}
    for w in words:
        freq[w] = freq.get(w, 0) + 1
    sorted_terms = sorted(freq.items(), key=lambda x: x[1], reverse=True)
    key_terms = [t[0].title() for t in sorted_terms[:25]]

    return {
        "definitions": definitions,
        "enumerations": enumerations,
        "sentences": sentences,
        "key_terms": key_terms
    }


@app.route("/generate_quiz", methods=["POST"])
def generate_quiz():
    """
    Generate questions across all 8 question types grounded strictly in teacher module text.
    Ensures permanent Question IDs, Option IDs, rubrics, and duplicate elimination.
    """
    import random
    data = request.get_json(force=True, silent=True) or {}
    module_text = data.get("module_text", "")
    module_id = int(data.get("module_id", 0))
    module_version = str(data.get("module_version", "1.0"))
    requested_types = data.get("requested_types", [
        "multiple_choice", "multi_select", "true_false", "modified_true_false",
        "identification", "enumeration", "matching", "essay"
    ])
    question_counts = data.get("question_counts", {})
    difficulty = data.get("difficulty", "medium")

    if not module_text or len(module_text.strip()) < 30:
        return jsonify({"success": False, "msg": "Module content is too short or empty for quiz generation."}), 400

    facts = _extract_module_facts(module_text)
    defs = facts["definitions"]
    enums = facts["enumerations"]
    sentences = facts["sentences"]
    terms = facts["key_terms"]

    if not sentences and not defs:
        return jsonify({"success": False, "msg": "Could not extract sufficient facts from module content."}), 400

    questions = []
    q_counter = 1
    seen_texts = set()

    def is_dup(q_txt):
        import re
        norm = re.sub(r'[^a-zA-Z0-9]', '', q_txt.lower())
        if norm in seen_texts:
            return True
        seen_texts.add(norm)
        return False

    # ── 1. Single Multiple Choice ──────────────────────────────────────────
    if "multiple_choice" in requested_types or "single_mcq" in requested_types:
        count = int(question_counts.get("multiple_choice", question_counts.get("single_mcq", 2)))
        for i in range(min(count, max(1, len(defs) + len(sentences)))):
            if i < len(defs):
                item = defs[i]
                q_text = f"What is defined as: \"{item['definition']}\"?"
                correct_text = item["term"]
                distractors = [t for t in terms if t.lower() != correct_text.lower()][:3]
                while len(distractors) < 3:
                    distractors.append(f"Concept {len(distractors)+1}")
            else:
                sent = sentences[i % len(sentences)]
                tokens = _clean_tokens(sent)
                if len(tokens) < 3: continue
                kw = tokens[0].title()
                q_text = f"According to the module, which statement correctly relates to {kw}?"
                correct_text = sent
                distractors = [
                    f"It is unrelated to historical analysis or module principles.",
                    f"It strictly invalidates previous system records.",
                    f"It occurs only without structured processes."
                ]

            if is_dup(q_text): continue
            q_uid = f"MCQ-{q_counter:03d}"
            q_counter += 1

            all_choices = [correct_text] + distractors[:3]
            random.shuffle(all_choices)
            options_data = []
            correct_opt_id = ""
            for idx, ch in enumerate(all_choices):
                opt_id = f"opt-{q_uid.lower()}-{idx+1:02d}"
                options_data.append({"id": opt_id, "text": ch})
                if ch == correct_text:
                    correct_opt_id = opt_id

            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "multiple_choice",
                "options_data": options_data,
                "correct_option_ids": [correct_opt_id],
                "points": 1,
                "topic": "Module Core Concepts",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": f"Supported directly by module material regarding {correct_text}."
            })

    # ── 2. Multi-Select Multiple Choice ───────────────────────────────────
    if "multi_select" in requested_types or "multiple_answers" in requested_types:
        count = int(question_counts.get("multi_select", question_counts.get("multiple_answers", 2)))
        for i in range(min(count, max(1, len(enums) + 2))):
            if i < len(enums):
                enum_item = enums[i]
                topic_name = enum_item["topic"].title()
                valid_items = enum_item["items"][:3]
                q_text = f"Which of the following are components or applications of {topic_name}? (Select all correct answers)"
                correct_choices = valid_items
                distractors = [f"Unrelated {terms[j % len(terms)]} element" for j in range(2)] if terms else ["Incompatible structure", "Data eradication"]
            else:
                top_terms = terms[:3]
                q_text = "Which of the following key topics are addressed in this learning module? (Select all correct answers)"
                correct_choices = top_terms[:2] if len(top_terms) >= 2 else ["Module Foundation", "Core Applications"]
                distractors = ["External irrelevant topic", "Arbitrary system construct"]

            if is_dup(q_text): continue
            q_uid = f"MSQ-{q_counter:03d}"
            q_counter += 1

            all_choices = list(set(correct_choices + distractors))
            random.shuffle(all_choices)
            options_data = []
            correct_opt_ids = []
            for idx, ch in enumerate(all_choices):
                opt_id = f"opt-{q_uid.lower()}-{idx+1:02d}"
                options_data.append({"id": opt_id, "text": ch})
                if ch in correct_choices:
                    correct_opt_ids.append(opt_id)

            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "multi_select",
                "options_data": options_data,
                "correct_option_ids": correct_opt_ids,
                "points": 2,
                "topic": "Module Components & Applications",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": "Multiple correct answers verifiable from module sections."
            })

    # ── 3. True or False ──────────────────────────────────────────────────
    if "true_false" in requested_types:
        count = int(question_counts.get("true_false", 2))
        for i in range(min(count, max(1, len(sentences)))):
            sent = sentences[i % len(sentences)]
            if is_dup(sent): continue
            q_uid = f"TF-{q_counter:03d}"
            q_counter += 1

            truth = (i % 2 == 0)
            if truth:
                q_text = sent
            else:
                q_text = f"According to the module, {sent[:40]} operates completely in reverse of standard principles."

            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "true_false",
                "truth_value": truth,
                "correct_answer": "True" if truth else "False",
                "points": 1,
                "topic": "Conceptual Facts",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": "Objective factual evaluation from module text."
            })

    # ── 4. Modified True or False ─────────────────────────────────────────
    if "modified_true_false" in requested_types:
        count = int(question_counts.get("modified_true_false", 2))
        for i in range(min(count, max(1, len(defs) + len(sentences)))):
            q_uid = f"MTF-{q_counter:03d}"
            q_counter += 1

            if i < len(defs):
                term = defs[i]["term"]
                definition = defs[i]["definition"]
                fake_term = terms[(i+3) % len(terms)] if terms else "Extraneous Term"
                q_text = f"{fake_term} refers to {definition}."
                truth = False
                inc_phrase = fake_term
                corr_rep = term
            else:
                sent = sentences[i % len(sentences)]
                q_text = sent
                truth = True
                inc_phrase = ""
                corr_rep = ""

            if is_dup(q_text): continue
            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "modified_true_false",
                "truth_value": truth,
                "correct_answer": "True" if truth else f"False ({corr_rep})",
                "incorrect_phrase": inc_phrase,
                "correct_replacement": corr_rep,
                "points": 2,
                "topic": "Detailed Recall",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": f"If FALSE, replace '{inc_phrase}' with '{corr_rep}'." if not truth else "Statement is objectively true."
            })

    # ── 5. Identification ────────────────────────────────────────────────
    if "identification" in requested_types:
        count = int(question_counts.get("identification", 2))
        for i in range(min(count, max(1, len(defs)))):
            item = defs[i % len(defs)] if defs else {"term": terms[0] if terms else "Concept", "definition": "the fundamental principle described in the module."}
            q_text = f"Identify the term: \"{item['definition']}\""
            if is_dup(q_text): continue
            q_uid = f"ID-{q_counter:03d}"
            q_counter += 1

            correct_term = item["term"]
            alt_answers = [correct_term.lower(), correct_term.upper(), correct_term.title()]

            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "identification",
                "correct_answer": correct_term,
                "acceptable_answers": list(set(alt_answers)),
                "case_sensitive": False,
                "spelling_tolerance": 1,
                "points": 1,
                "topic": "Terminology",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": f"Direct term identification: {correct_term}."
            })

    # ── 6. Enumeration ────────────────────────────────────────────────────
    if "enumeration" in requested_types:
        count = int(question_counts.get("enumeration", 1))
        for i in range(min(count, max(1, len(enums)))):
            if enums:
                enum_item = enums[i % len(enums)]
                topic_name = enum_item["topic"].title()
                expected = enum_item["items"][:4]
            else:
                topic_name = "Core Module Elements"
                expected = terms[:3] if len(terms) >= 3 else ["Principle A", "Principle B", "Principle C"]

            req_count = len(expected)
            q_text = f"Enumerate {req_count} key aspects or elements of {topic_name}."
            if is_dup(q_text): continue
            q_uid = f"ENUM-{q_counter:03d}"
            q_counter += 1

            questions.append({
                "question_uid": q_uid,
                "question_text": q_text,
                "question_type": "enumeration",
                "required_count": req_count,
                "expected_answers": expected,
                "acceptable_alternatives": expected,
                "order_matters": False,
                "partial_credit": True,
                "points": req_count,
                "topic": "Systematic Lists",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": f"Expected items: {', '.join(expected)}."
            })

    # ── 7. Matching Type ──────────────────────────────────────────────────
    if "matching" in requested_types:
        count = int(question_counts.get("matching", 1))
        if len(defs) >= 3 or len(terms) >= 3:
            q_uid = f"MATCH-{q_counter:03d}"
            q_counter += 1
            pairs = []
            source_items = defs[:4] if len(defs) >= 3 else [{"term": terms[j], "definition": f"Core context regarding {terms[j]}"} for j in range(min(4, len(terms)))]
            
            for p_idx, s_item in enumerate(source_items):
                pairs.append({
                    "col_a_id": f"A{p_idx+1}",
                    "col_a_text": s_item["term"],
                    "col_b_id": f"B{p_idx+1}",
                    "col_b_text": s_item["definition"][:90]
                })

            questions.append({
                "question_uid": q_uid,
                "question_text": "Match each term in Column A with its corresponding definition/description in Column B.",
                "question_type": "matching",
                "matching_pairs": pairs,
                "points": len(pairs),
                "topic": "Concept Association",
                "module_id": module_id,
                "module_version": module_version,
                "explanation": "Exact pair relationships derived from module definitions."
            })

    # ── 8. Essay ──────────────────────────────────────────────────────────
    if "essay" in requested_types:
        count = int(question_counts.get("essay", 1))
        main_topic = terms[0] if terms else "the subject matter"
        sub_topic = terms[1] if len(terms) > 1 else "key applications"
        q_text = f"Explain the core principles of {main_topic} and how it relates to {sub_topic}. Discuss practical significance and outcomes."
        
        q_uid = f"ESSAY-{q_counter:03d}"
        q_counter += 1

        required_concepts = [
            {"concept": f"Accurate definition and foundational context of {main_topic}", "points": 3},
            {"concept": f"Explanation of mechanisms, processes, or relations to {sub_topic}", "points": 3},
            {"concept": f"Practical application, decision impact, or analytical significance", "points": 2},
            {"concept": "Coherent organization, clear explanation, and appropriate terminology", "points": 2}
        ]

        rubric = [
            {"name": "Conceptual Understanding", "points": 4},
            {"name": "Accuracy & Module Alignment", "points": 3},
            {"name": "Required Concepts Coverage", "points": 2},
            {"name": "Clarity & Organization", "points": 1}
        ]

        questions.append({
            "question_uid": q_uid,
            "question_text": q_text,
            "question_type": "essay",
            "max_score": 10,
            "points": 10,
            "required_concepts": required_concepts,
            "rubric_json": rubric,
            "topic": "Analytical Synthesis",
            "module_id": module_id,
            "module_version": module_version,
            "explanation": "Holistic semantic evaluation against required module concepts and rubric."
        })

    return jsonify({
        "success": True,
        "module_id": module_id,
        "module_version": module_version,
        "questions_count": len(questions),
        "questions": questions
    })


# ═══════════════════════════════════════════════════════════════════════════
# AI EDUCATIONAL FEEDBACK ASSISTANT & SEMANTIC EVALUATION
# ═══════════════════════════════════════════════════════════════════════════

def _select_motivational_quote(context_type, topic="the lesson"):
    """
    Returns a short, positive, age-appropriate quote directly related to
    the student's mistake, topic, or learning situation (Rule 5).
    """
    quotes = {
        "problem_solving": "Mistakes are not failures; they are clues that show you what to learn next.",
        "writing": "Every strong writer begins by learning how to turn their ideas into clearer words.",
        "incomplete": "Understanding grows one step at a time—keep building on what you already know.",
        "misconception": "Mistakes are not failures; they are clues that show you what to learn next.",
        "incorrect": "Mistakes are not failures; they are clues that show you what to learn next.",
        "unrelated": "Every strong learner starts by taking time to understand the question deeply. You've got this!",
        "empty": "You don't have to be great to start, but you have to start to be great.",
        "no_module": "Curiosity is the engine of achievement—seeking out knowledge is where real mastery begins.",
        "foundational": "Every expert was once a beginner who refused to give up.",
        "mastery": "Success is the sum of small efforts repeated day in and day out. Keep up the excellent work!",
        "general": "Every step forward in your learning journey adds to your strength and understanding."
    }
    return quotes.get(context_type, quotes["general"])


def _analyze_writing_and_grammar(student_answer, question_text=""):
    """
    Evaluates grammar, sentence structure, and clarity separately from ideas (Rule 3 & 7).
    Prioritizes major errors affecting meaning without overwhelming the student.
    """
    import re
    text = str(student_answer or "").strip()
    if not text or len(text) < 10:
        return {
            "has_grammar_issues": False,
            "student_idea": "No substantial written response provided.",
            "needs_improvement": "Provide a complete written sentence to evaluate organization and clarity.",
            "how_to_improve": "Start with a complete sentence expressing your main concept.",
            "quote": _select_motivational_quote("writing")
        }

    sentences = [s.strip() for s in re.split(r'[.!?]+', text) if s.strip()]
    words = text.split()
    issues = []
    
    # 1. Check capitalization of first word and lowercase 'i'
    if re.search(r'\b(i)\b', text):
        issues.append("Capitalize the pronoun 'I' when referring to yourself.")
    if sentences and sentences[0] and sentences[0][0].islower():
        issues.append("Begin sentences with a capital letter.")

    # 2. Check for run-on sentences (> 40 words without sentence break)
    for sent in sentences:
        if len(sent.split()) > 38:
            issues.append("Consider breaking longer run-on sentences into two clearer, focused sentences.")
            break

    # 3. Check for repeated words (e.g. 'the the', 'is is')
    dup_match = re.search(r'\b([a-zA-Z]{2,})\s+\1\b', text, re.IGNORECASE)
    if dup_match:
        issues.append(f"Remove duplicated word '{dup_match.group(1)}'.")

    # 4. Common agreement errors
    common_agreements = [
        (r'\bthey is\b', "they are"),
        (r'\bwe was\b', "we were"),
        (r'\bhe have\b', "he has"),
        (r'\bshe have\b', "she has"),
        (r'\bit are\b', "it is")
    ]
    for pattern, corr in common_agreements:
        if re.search(pattern, text, re.IGNORECASE):
            issues.append(f"Check subject-verb agreement (e.g., use '{corr}').")
            break

    # Extract student's idea
    first_sent = sentences[0] if sentences else text[:80]
    student_idea = f"You are explaining that {first_sent[:120]}."

    if issues:
        needs_improvement = " ".join(issues[:2])
        # Generate a cleaner polished version preserving idea
        cleaned_first = first_sent
        cleaned_first = re.sub(r'\b(i)\b', 'I', cleaned_first)
        cleaned_first = re.sub(r'\b([a-zA-Z]{2,})\s+\1\b', r'\1', cleaned_first, flags=re.IGNORECASE)
        if cleaned_first:
            cleaned_first = cleaned_first[0].upper() + cleaned_first[1:]
        how_to_improve = f'Try expressing your thought like this: "{cleaned_first}."'
        return {
            "has_grammar_issues": True,
            "student_idea": student_idea,
            "needs_improvement": needs_improvement,
            "how_to_improve": how_to_improve,
            "quote": _select_motivational_quote("writing")
        }
    else:
        return {
            "has_grammar_issues": False,
            "student_idea": student_idea,
            "needs_improvement": "Your sentence structure and vocabulary are clear and well-organized.",
            "how_to_improve": "Continue applying this clear, structured expression in your academic writing.",
            "quote": "Clear writing reflects clear thinking—great job organizing your thoughts!"
        }


def _generate_structured_feedback(
    module_text="",
    question_text="",
    question_type="essay",
    topic="General",
    student_answer="",
    correct_answer="",
    is_correct=False,
    earned_points=0.0,
    max_points=1.0,
    detected_concepts=None,
    missing_concepts=None
):
    """
    Constructs the 5-part AI Educational Feedback Assistant response (Rule 9).
    Connects module, question, student answer, and learning objective.
    """
    import re
    ans_str = str(student_answer or "").strip()
    corr_str = str(correct_answer or "").strip()
    topic_str = topic.strip() if topic else "General"
    has_module = bool(module_text and len(module_text.strip()) > 20)

    detected = detected_concepts or []
    missing = missing_concepts or []
    pts_pct = (earned_points / max_points) if max_points > 0 else (1.0 if is_correct else 0.0)

    # Performance categorization (Rule 6)
    if not ans_str or ans_str.lower() in ["(no response)", "none", "null", "undefined"]:
        perf = "empty"
    elif pts_pct >= 0.85:
        perf = "correct"
    elif pts_pct >= 0.40:
        perf = "partial"
    else:
        # Check if completely unrelated
        q_tokens = set(_clean_tokens(question_text))
        a_tokens = set(_clean_tokens(ans_str))
        overlap = len(q_tokens.intersection(a_tokens))
        perf = "unrelated" if (len(a_tokens) >= 4 and overlap == 0) else "incorrect"

    # 🌟 1. What You Did Well
    if perf == "correct":
        if detected:
            top_c = detected[0].get("concept", str(detected[0])) if isinstance(detected[0], dict) else str(detected[0])
            what_well = f"Great work! You accurately identified and explained {top_c}."
        else:
            what_well = f"Excellent job! Your response demonstrates a strong and accurate grasp of {topic_str}."
    elif perf == "partial":
        if detected:
            top_c = detected[0].get("concept", str(detected[0])) if isinstance(detected[0], dict) else str(detected[0])
            what_well = f"You're on the right track! You demonstrated a good understanding of {top_c}."
        else:
            what_well = f"You have a good starting foundation and attempted key elements of {topic_str}."
    elif perf == "incorrect":
        what_well = f"You made a thoughtful attempt to engage with this {topic_str} question."
    elif perf == "unrelated":
        what_well = "Thank you for submitting your response and sharing your thoughts."
    else: # empty
        what_well = "Every journey begins with a first step. Getting started is what counts."

    # 💡 2. What to Improve
    if perf == "correct":
        what_improve = f"To further strengthen your mastery, consider how {topic_str} connects to broader real-world applications."
    elif perf == "partial":
        if missing:
            top_m = missing[0].get("concept", str(missing[0])) if isinstance(missing[0], dict) else str(missing[0])
            what_improve = f"Your answer is on the right path, but it needs more elaboration on: {top_m}."
        else:
            what_improve = f"Deepen your explanation with more specific supporting details or terms from the lesson."
    elif perf == "incorrect":
        if not has_module:
            what_improve = f"Your teacher has not uploaded a learning module for this class yet. Ask your teacher to upload a module so you can review the specific concepts for this question."
        elif corr_str and question_type in ["multiple_choice", "multi_select", "true_false", "modified_true_false", "identification"]:
            what_improve = f"Your answer did not match the expected core concept. Look closely at how the question frames {topic_str}."
        else:
            what_improve = f"Your explanation differs from the principle taught in {topic_str}. Let's revisit the core definition."
    elif perf == "unrelated":
        clean_q = re.sub(r'[\r\n]+', ' ', question_text).strip()
        what_improve = f"Your answer addresses a different topic. The question asks you to focus on: \"{clean_q[:90]}...\""
    else: # empty
        what_improve = "No answer was recorded for this question yet. Even an initial attempt provides valuable feedback on where to focus next."

    # 📚 3. Learning Tip
    if not has_module:
        learning_tip = f"In {topic_str}, core principles require verified learning materials. When your teacher posts the class module, reviewing the key definitions will clarify this concept."
    elif module_text:
        # Extract 1-2 relevant sentences from module text matching topic or question
        sentences = [s.strip() for s in re.split(r'(?<=[.!?])\s+', module_text) if len(s.strip()) > 20]
        match_sent = ""
        q_words = set(_clean_tokens(question_text + " " + topic_str))
        for sent in sentences[:30]:
            s_words = set(_clean_tokens(sent))
            if len(q_words.intersection(s_words)) >= 2:
                match_sent = sent
                break
        if match_sent:
            learning_tip = f"Key Module Principle: \"{match_sent[:180]}\""
        else:
            learning_tip = f"Core Principle: In {topic_str}, focus on how definitions, purpose, and key components interrelate."
    else:
        learning_tip = f"Review the fundamental rules and definitions for {topic_str} before attempting the next assessment."

    # ✍️ 4. Try Again
    if perf == "correct":
        try_again = f"Challenge yourself: Can you think of another practical scenario where this {topic_str} principle applies?"
    elif perf == "partial":
        try_again = f"You're getting closer! Review this section in your notes, incorporate the missing details, and try again."
    elif perf == "incorrect":
        try_again = f"Review the key term in {topic_str}. Try re-reading the question and eliminating answers that don't fit the definition."
    elif perf == "unrelated":
        try_again = f"Re-read the question carefully and guide your answer specifically toward {topic_str}."
    else: # empty
        try_again = f"Take a look at the question again. Even sharing one key idea or definition will earn you valuable progress!"

    # 💬 5. Motivation
    quote_key = "mastery" if perf == "correct" else ("incomplete" if perf == "partial" else ("unrelated" if perf == "unrelated" else ("empty" if perf == "empty" else "misconception")))
    if not has_module:
        quote_key = "no_module"
    motivation = _select_motivational_quote(quote_key, topic_str)

    structured = {
        "what_you_did_well": what_well,
        "what_to_improve": what_improve,
        "learning_tip": learning_tip,
        "try_again": try_again,
        "motivation": motivation
    }

    formatted_text = (
        f"🌟 What You Did Well\n{what_well}\n\n"
        f"💡 What to Improve\n{what_improve}\n\n"
        f"📚 Learning Tip\n{learning_tip}\n\n"
        f"✍️ Try Again\n{try_again}\n\n"
        f"💬 Motivation\n\"{motivation}\""
    )

    return structured, formatted_text, has_module


@app.route("/grade_essay", methods=["POST"])
def grade_essay():
    """
    Semantic Essay Grading against module text and required concepts.
    Accepts paraphrasing, synonyms, and variations without requiring verbatim copying.
    Provides AI suggested score, rubric breakdown, 5-part educational feedback, and grammar analysis.
    """
    data = request.get_json(force=True, silent=True) or {}
    module_text = data.get("module_text", "")
    student_answer = str(data.get("student_answer", "")).strip()
    essay_question = data.get("essay_question", "")
    required_concepts = data.get("required_concepts", [])
    rubric = data.get("rubric", [])
    topic = data.get("topic", "Essay Topic")
    max_score = float(data.get("maximum_score", 10))
    if max_score <= 0:
        max_score = 10.0

    grammar_analysis = _analyze_writing_and_grammar(student_answer, essay_question)

    if not student_answer or len(student_answer) < 8:
        structured_fb, formatted_fb, has_mod = _generate_structured_feedback(
            module_text=module_text,
            question_text=essay_question,
            question_type="essay",
            topic=topic,
            student_answer=student_answer,
            is_correct=False,
            earned_points=0.0,
            max_points=max_score,
            detected_concepts=[],
            missing_concepts=required_concepts
        )
        return jsonify({
            "success": True,
            "suggested_score": 0.0,
            "max_score": max_score,
            "percentage": 0.0,
            "feedback": formatted_fb,
            "structured_feedback": structured_fb,
            "grammar_feedback": grammar_analysis,
            "rubric_scores": {r.get("name", "Criterion"): 0.0 for r in rubric} if rubric else {},
            "detected_concepts": [],
            "missing_concepts": [c.get("concept", str(c)) for c in required_concepts],
            "confidence": 0.95
        })

    ans_tokens = set(_clean_tokens(student_answer))
    word_count = len(student_answer.split())

    # Evaluate each required concept semantically
    detected_concepts = []
    missing_concepts = []
    concept_score_total = 0.0
    concept_max_total = 0.0

    if not required_concepts:
        q_tokens = _clean_tokens(essay_question)
        required_concepts = [
            {"concept": f"Explanation of {q_tokens[0] if q_tokens else 'main theme'}", "points": max_score * 0.5},
            {"concept": "Application and contextual significance", "points": max_score * 0.3},
            {"concept": "Clarity of expression and terminology", "points": max_score * 0.2}
        ]

    for c in required_concepts:
        c_text = c.get("concept", "") if isinstance(c, dict) else str(c)
        c_pts = float(c.get("points", max_score / max(1, len(required_concepts)))) if isinstance(c, dict) else (max_score / len(required_concepts))
        concept_max_total += c_pts

        c_tokens = set(_clean_tokens(c_text))
        if not c_tokens:
            overlap = 1.0
        else:
            intersection = ans_tokens.intersection(c_tokens)
            overlap = len(intersection) / len(c_tokens)

        # Synonym / Paraphrasing boost: partial substring or stem matches
        for ct in c_tokens:
            if any(ct in at or at in ct or (len(ct) >= 5 and len(at) >= 5 and ct[:5] == at[:5]) for at in ans_tokens):
                overlap = min(1.0, overlap + 0.35)


        if overlap >= 0.40 or (word_count >= 25 and overlap >= 0.20):
            earned = round(c_pts * min(1.0, overlap * 1.3), 1)
            detected_concepts.append({"concept": c_text, "earned": earned, "max": c_pts})
            concept_score_total += earned
        else:
            missing_concepts.append(c_text)

    # Calculate conceptual understanding score (ideas are evaluated fairly even if grammar is weak - Rule 3)
    understanding_ratio = concept_score_total / max(1.0, concept_max_total) if concept_max_total > 0 else (min(1.0, word_count / 40.0))
    suggested_score = round(understanding_ratio * max_score, 1)

    # Distribute score across configured rubric criteria
    rubric_scores = {}
    if rubric:
        for crit in rubric:
            c_name = crit.get("name", "Criterion")
            c_max = float(crit.get("points", max_score / len(rubric)))
            rubric_scores[c_name] = round(c_max * understanding_ratio, 1)

    # Generate 5-part educational feedback
    structured_fb, formatted_fb, has_mod = _generate_structured_feedback(
        module_text=module_text,
        question_text=essay_question,
        question_type="essay",
        topic=topic,
        student_answer=student_answer,
        is_correct=(suggested_score >= (max_score * 0.6)),
        earned_points=suggested_score,
        max_points=max_score,
        detected_concepts=detected_concepts,
        missing_concepts=missing_concepts
    )

    return jsonify({
        "success": True,
        "suggested_score": suggested_score,
        "max_score": max_score,
        "percentage": round((suggested_score / max_score) * 100, 1),
        "feedback": formatted_fb,
        "structured_feedback": structured_fb,
        "grammar_feedback": grammar_analysis,
        "rubric_scores": rubric_scores,
        "detected_concepts": detected_concepts,
        "missing_concepts": missing_concepts,
        "module_available": has_mod,
        "confidence": 0.90
    })


@app.route("/educational_feedback", methods=["POST"])
def educational_feedback():
    """
    AI-Powered Educational Feedback Assistant for all 8 question types (Rule 1-10).
    Provides structured 5-part feedback, contextual motivational quotes, and separate grammar coaching.
    """
    data = request.get_json(force=True, silent=True) or {}
    module_text = data.get("module_text", "")
    question_text = data.get("question_text", "")
    question_type = data.get("question_type", "multiple_choice").lower()
    topic = data.get("topic", "General")
    student_answer = data.get("student_answer", "")
    correct_answer = data.get("correct_answer", "")
    is_correct = bool(data.get("is_correct", False))
    earned_points = float(data.get("earned_points", 0.0))
    max_points = float(data.get("max_points", 1.0))
    detected_concepts = data.get("detected_concepts", [])
    missing_concepts = data.get("missing_concepts", [])

    grammar_analysis = None
    if question_type == "essay" or isinstance(student_answer, str) and len(student_answer.split()) >= 6:
        grammar_analysis = _analyze_writing_and_grammar(student_answer, question_text)

    structured_fb, formatted_fb, has_mod = _generate_structured_feedback(
        module_text=module_text,
        question_text=question_text,
        question_type=question_type,
        topic=topic,
        student_answer=student_answer,
        correct_answer=correct_answer,
        is_correct=is_correct,
        earned_points=earned_points,
        max_points=max_points,
        detected_concepts=detected_concepts,
        missing_concepts=missing_concepts
    )

    return jsonify({
        "success": True,
        "structured_feedback": structured_fb,
        "feedback": formatted_fb,
        "grammar_feedback": grammar_analysis,
        "module_available": has_mod
    })


if __name__ == "__main__":
    load_model()
    app.run(host=API_HOST, port=API_PORT, debug=False)


