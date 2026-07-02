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
import numpy as np
import joblib
from flask import Flask, request, jsonify
from config import API_HOST, API_PORT

app = Flask(__name__)

MODEL_PATH = os.path.join(os.path.dirname(__file__), "model", "risk_model.pkl")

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

# Load model once at startup
_model_bundle = None

def load_model():
    global _model_bundle
    if os.path.exists(MODEL_PATH):
        _model_bundle = joblib.load(MODEL_PATH)
        print(f"Model loaded from {MODEL_PATH}")
    else:
        print(f"WARNING: No model found at {MODEL_PATH}. Run train.py first.")

@app.route("/health", methods=["GET"])
def health():
    return jsonify({
        "status":       "ok",
        "model_loaded": _model_bundle is not None,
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
    """Trigger retraining without restarting the server."""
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


@app.route("/topic_analytics", methods=["POST"])
def topic_analytics():
    """
    Analyze student topic performance and provide insights.
    Expected JSON body:
    {
        "student_topics": [
            {"topic": "Algebra", "score_pct": 45.0, "attempts": 3},
            {"topic": "Geometry", "score_pct": 85.0, "attempts": 2}
        ]
    }
    """
    data = request.get_json(force=True, silent=True)
    if not data or "student_topics" not in data:
        return jsonify({"error": "Invalid request"}), 400

    student_topics = data.get("student_topics", [])
    
    # Calculate weak topics (score < 60%)
    weak_topics = []
    for st in student_topics:
        score_pct = st.get("score_pct", 0)
        if score_pct < 60:
            weak_topics.append({
                "topic": st.get("topic"),
                "score_pct": score_pct,
                "attempts": st.get("attempts", 0),
                "priority": "High" if score_pct < 40 else "Medium"
            })
    
    # Sort weak topics by priority and score (lowest first)
    weak_topics.sort(key=lambda x: (x["priority"] != "High", x["score_pct"]))
    
    # Generate recommendations
    recommendations = []
    for wt in weak_topics[:3]:  # Top 3 weak topics
        recommendations.append({
            "topic": wt["topic"],
            "action": "Review this topic and practice more questions",
            "priority": wt["priority"]
        })
    
    return jsonify({
        "success": True,
        "weak_topics": weak_topics,
        "recommendations": recommendations,
        "total_topics_analyzed": len(student_topics)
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

if __name__ == "__main__":
    load_model()
    app.run(host=API_HOST, port=API_PORT, debug=False)
