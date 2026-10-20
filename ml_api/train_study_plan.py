"""
CenLearn Personalized Adaptive Study Plan & Learning Recommendation System
Machine Learning Training Pipeline (Version 2.0 - Adaptive Multi-Model)
=============================================================================
Trains 4 specialized models:
A. Learning Need Classifier (REMEDIATION, REINFORCEMENT, ENRICHMENT)
B. Priority Classifier (HIGH, MEDIUM, LOW)
C. Recommended Study Hours Regressor (MAE, RMSE, R²)
D. Recommended Study Days Regressor (MAE, RMSE, R²)

Evaluation Standards:
- Classification: Accuracy, Precision, Recall, Macro F1, Weighted F1, Confusion Matrix
- Regression: MAE, RMSE, R²
- Stratified Train/Test Split (80% Train, 20% Test) with fixed random seed (42)
- Class imbalance handling with balanced weights
- Disaggregated training statistics across REAL_LMS, TEACHER_REVIEWED, BENCHMARK, SYNTHETIC
- Safe model backup before saving champion models
"""

import os
import sys
import csv
import shutil
import datetime
import numpy as np
import joblib
import warnings
warnings.filterwarnings("ignore")

from sklearn.model_selection import train_test_split, cross_val_score
from sklearn.ensemble import RandomForestClassifier, RandomForestRegressor, GradientBoostingClassifier
from sklearn.metrics import (
    accuracy_score,
    precision_recall_fscore_support,
    confusion_matrix,
    mean_absolute_error,
    mean_squared_error,
    r2_score
)

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
MODEL_DIR = os.path.join(CURRENT_DIR, "model")
MODEL_PATH = os.path.join(MODEL_DIR, "study_plan_model.pkl")
BACKUP_PATH = os.path.join(MODEL_DIR, "study_plan_model.backup.pkl")
CSV_PATH = os.path.join(CURRENT_DIR, "study_plan_training_data.csv")

FEATURE_COLUMNS = [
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
    "missed_item_count",
    "has_linked_module",
    "quiz_score_pct",
    "days_since_quiz",
    "prev_plan_completion",
]

TREND_NUM_MAP = {
    "DECLINING": -1.0,
    "STABLE": 0.0,
    "IMPROVING": 1.0,
    "STRONGLY_IMPROVING": 2.0,
    "UNAVAILABLE": 0.0
}

PRIORITY_MAP = {"LOW": 0, "MEDIUM": 1, "HIGH": 2}
INV_PRIORITY_MAP = {0: "LOW", 1: "MEDIUM", 2: "HIGH"}

NEED_MAP = {"ENRICHMENT": 0, "REINFORCEMENT": 1, "REMEDIATION": 2}
INV_NEED_MAP = {0: "ENRICHMENT", 1: "REINFORCEMENT", 2: "REMEDIATION"}

MODEL_VERSION = "v3.0-schedule"
SOURCE_WEIGHT = {
    "TEACHER_REVIEWED": 4.0,
    "OUTCOME": 3.0,
    "REAL_LMS": 1.5,
    "BENCHMARK": 0.6,
    "SYNTHETIC": 0.25,
}


def load_and_validate_data():
    """Ensures dataset exists and loads records."""
    if not os.path.exists(CSV_PATH):
        from study_plan_dataset_builder import build_training_dataset
        build_training_dataset()

    if not os.path.exists(CSV_PATH):
        print(f"Error: Training dataset not found at {CSV_PATH}")
        return None

    rows = []
    with open(CSV_PATH, "r", encoding="utf-8") as f:
        reader = csv.DictReader(f)
        for r in reader:
            rows.append(r)
    return rows


def train():
    data_rows = load_and_validate_data()
    if not data_rows or len(data_rows) < 20:
        print("Error: Insufficient data rows for supervised training.")
        return False

    # Extract distinct entities for disaggregated reporting
    unique_students = len(set(r["student_code"] for r in data_rows if r.get("student_code")))
    unique_topics = len(set(r["topic_name"] for r in data_rows if r.get("topic_name")))
    unique_classes = len(set(r["class_id"] for r in data_rows if r.get("class_id")))
    total_records = len(data_rows)

    source_counts = {
        "REAL_LMS": sum(1 for r in data_rows if r.get("data_source") == "REAL_LMS"),
        "TEACHER_REVIEWED": sum(1 for r in data_rows if r.get("data_source") == "TEACHER_REVIEWED"),
        "OUTCOME": sum(1 for r in data_rows if r.get("data_source") == "OUTCOME"),
        "BENCHMARK": sum(1 for r in data_rows if r.get("data_source") == "BENCHMARK"),
        "SYNTHETIC": sum(1 for r in data_rows if r.get("data_source") == "SYNTHETIC"),
    }

    # Prepare feature matrix X and target vectors
    X_list = []
    y_priority_list = []
    y_need_list = []
    y_hours_list = []
    y_days_list = []
    weight_list = []

    for r in data_rows:
        try:
            # Map trend string to numeric
            trend_str = str(r.get("score_trend", "UNAVAILABLE")).strip().upper()
            trend_num = TREND_NUM_MAP.get(trend_str, 0.0)

            feats = [
                float(r["topic_mastery"]),
                float(r["recent_score"]),
                float(r["quiz_average"]),
                float(r["assignment_average"]),
                float(r["performance_task_average"]),
                float(r["exam_average"]),
                float(r["attendance_rate"]),
                float(r["completion_rate"]),
                float(r["quiz_attempts"]),
                float(r["performance_gap"]),
                float(r["improvement_rate"]),
                trend_num,
                float(r["engagement_score"]),
                float(r.get("previous_study_plan", 0)),
                float(r.get("previous_completion_rate", 0.0)),
                float(r.get("previous_improvement", 0.0)),
                float(r.get("missed_item_count", 0)),
                float(r.get("has_linked_module", 0)),
                float(r.get("quiz_score_pct", r.get("recent_score", 70.0))),
                float(r.get("days_since_quiz", r.get("days_since_last_activity", 7))),
                float(r.get("prev_plan_completion", r.get("previous_completion_rate", 0.0))),
            ]

            p_raw = str(r["priority"]).strip().upper()
            n_raw = str(r["learning_need"]).strip().upper()

            # Normalization fallback
            if "REMED" in n_raw:
                n_str = "REMEDIATION"
            elif "ENRICH" in n_raw:
                n_str = "ENRICHMENT"
            else:
                n_str = "REINFORCEMENT"

            if "HIGH" in p_raw:
                p_str = "HIGH"
            elif "LOW" in p_raw:
                p_str = "LOW"
            else:
                p_str = "MEDIUM"

            p_val = PRIORITY_MAP[p_str]
            n_val = NEED_MAP[n_str]
            h_val = float(r["recommended_hours"])
            d_val = float(r["recommended_days"])

            X_list.append(feats)
            y_priority_list.append(p_val)
            y_need_list.append(n_val)
            y_hours_list.append(h_val)
            y_days_list.append(d_val)
            weight_list.append(SOURCE_WEIGHT.get(str(r.get("data_source") or "").upper(), 0.5))
        except Exception:
            continue

    X = np.array(X_list, dtype=float)
    y_priority = np.array(y_priority_list, dtype=int)
    y_need = np.array(y_need_list, dtype=int)
    y_hours = np.array(y_hours_list, dtype=float)
    y_days = np.array(y_days_list, dtype=float)
    sample_weights = np.array(weight_list, dtype=float)

    # 1. Stratified Train/Test Split (80% Train, 20% Test)
    # Stratify using y_priority to maintain class representation
    X_train, X_test, y_p_train, y_p_test, y_n_train, y_n_test, y_h_train, y_h_test, y_d_train, y_d_test, w_train, w_test = train_test_split(
        X, y_priority, y_need, y_hours, y_days, sample_weights,
        test_size=0.20, random_state=42, stratify=y_priority
    )

    # 2. Train Priority Classifier (Model A)
    priority_clf = RandomForestClassifier(
        n_estimators=150, max_depth=10, random_state=42, class_weight="balanced"
    )
    priority_clf.fit(X_train, y_p_train, sample_weight=w_train)
    p_preds = priority_clf.predict(X_test)

    p_acc = accuracy_score(y_p_test, p_preds) * 100.0
    p_prec_macro, p_rec_macro, p_f1_macro, _ = precision_recall_fscore_support(
        y_p_test, p_preds, average="macro", zero_division=0
    )
    p_prec_wt, p_rec_wt, p_f1_wt, _ = precision_recall_fscore_support(
        y_p_test, p_preds, average="weighted", zero_division=0
    )
    p_cm = confusion_matrix(y_p_test, p_preds)

    # 3. Train Learning Need Classifier (Model B)
    need_clf = RandomForestClassifier(
        n_estimators=150, max_depth=10, random_state=42, class_weight="balanced"
    )
    need_clf.fit(X_train, y_n_train, sample_weight=w_train)
    n_preds = need_clf.predict(X_test)

    n_acc = accuracy_score(y_n_test, n_preds) * 100.0
    n_prec_macro, n_rec_macro, n_f1_macro, _ = precision_recall_fscore_support(
        y_n_test, n_preds, average="macro", zero_division=0
    )
    n_prec_wt, n_rec_wt, n_f1_wt, _ = precision_recall_fscore_support(
        y_n_test, n_preds, average="weighted", zero_division=0
    )
    n_cm = confusion_matrix(y_n_test, n_preds)

    # 4. Train Recommended Study Hours Regressor (Model C)
    hours_reg = RandomForestRegressor(n_estimators=100, max_depth=8, random_state=42)
    hours_reg.fit(X_train, y_h_train, sample_weight=w_train)
    h_preds = hours_reg.predict(X_test)

    h_mae = mean_absolute_error(y_h_test, h_preds)
    h_rmse = np.sqrt(mean_squared_error(y_h_test, h_preds))
    h_r2 = r2_score(y_h_test, h_preds)

    # 5. Train Recommended Study Days Regressor (Model D)
    days_reg = RandomForestRegressor(n_estimators=80, max_depth=6, random_state=42)
    days_reg.fit(X_train, y_d_train, sample_weight=w_train)
    d_preds = days_reg.predict(X_test)

    d_mae = mean_absolute_error(y_d_test, d_preds)
    d_rmse = np.sqrt(mean_squared_error(y_d_test, d_preds))
    d_r2 = r2_score(y_d_test, d_preds)

    # 6. Feature Importance Calculation
    importances = priority_clf.feature_importances_
    sorted_idx = np.argsort(importances)[::-1]
    top_features = [(FEATURE_COLUMNS[i], float(importances[i])) for i in sorted_idx]

    # 7. Safe Model Backup & Persistence
    os.makedirs(MODEL_DIR, exist_ok=True)
    if os.path.exists(MODEL_PATH):
        try:
            shutil.copy2(MODEL_PATH, BACKUP_PATH)
        except Exception:
            pass

    bundle = {
        "model_version": MODEL_VERSION,
        "trained_at": datetime.datetime.now().isoformat(),
        "priority_classifier": priority_clf,
        "learning_need_classifier": need_clf,
        "hours_regressor": hours_reg,
        "days_regressor": days_reg,
        "feature_names": FEATURE_COLUMNS,
        "priority_map": PRIORITY_MAP,
        "inv_priority_map": INV_PRIORITY_MAP,
        "need_map": NEED_MAP,
        "inv_need_map": INV_NEED_MAP,
        "metrics": {
            "priority": {
                "accuracy": round(p_acc, 2),
                "macro_f1": round(p_f1_macro * 100.0, 2),
                "weighted_f1": round(p_f1_wt * 100.0, 2),
                "confusion_matrix": p_cm.tolist(),
            },
            "learning_need": {
                "accuracy": round(n_acc, 2),
                "macro_f1": round(n_f1_macro * 100.0, 2),
                "weighted_f1": round(n_f1_wt * 100.0, 2),
                "confusion_matrix": n_cm.tolist(),
            },
            "hours": {
                "mae": round(float(h_mae), 3),
                "rmse": round(float(h_rmse), 3),
                "r2": round(float(h_r2), 3),
            },
            "days": {
                "mae": round(float(d_mae), 3),
                "rmse": round(float(d_rmse), 3),
                "r2": round(float(d_r2), 3),
            }
        },
        "dataset_stats": {
            "total_records": total_records,
            "unique_students": unique_students,
            "unique_topics": unique_topics,
            "source_counts": source_counts,
        },
        "top_features": top_features[:5]
    }

    tmp_path = MODEL_PATH + ".tmp"
    try:
        joblib.dump(bundle, tmp_path)
        if os.path.exists(MODEL_PATH):
            shutil.copy2(MODEL_PATH, BACKUP_PATH)
        os.replace(tmp_path, MODEL_PATH)
    except Exception as e:
        print(f"Error persisting model: {e}")
        if os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except Exception:
                pass
        if os.path.exists(BACKUP_PATH) and not os.path.exists(MODEL_PATH):
            shutil.copy2(BACKUP_PATH, MODEL_PATH)
        return False

    # 8. Output Required Section 21 Model Performance Report
    print("========================================")
    print("MODEL VERSION")
    print(MODEL_VERSION)
    print("========================================")
    print(f"\nTraining Records:\n{total_records}")
    print(f"\nUnique Students:\n{unique_students}")
    print(f"\nTopics:\n{unique_topics}")
    print(f"\nTeacher Reviewed:\n{source_counts['TEACHER_REVIEWED']}")
    print(f"\nOutcome-labeled:\n{source_counts.get('OUTCOME', 0)}")
    print(f"\nREAL LMS:\n{source_counts['REAL_LMS']}")
    print(f"\nBENCHMARK:\n{source_counts['BENCHMARK']}")
    print(f"\nSYNTHETIC:\n{source_counts['SYNTHETIC']}")
    print("\nNote: high accuracy on BENCHMARK/SYNTHETIC labels is not success.")
    print("Prefer TEACHER_REVIEWED + OUTCOME counts growing over time.")

    print("\n----------------------------------------")
    print("Priority Model:")
    print(f"Accuracy:    {p_acc:.2f}%")
    print(f"Macro F1:    {p_f1_macro * 100.0:.2f}%")
    print(f"Weighted F1: {p_f1_wt * 100.0:.2f}%")

    print("\nLearning Need Model:")
    print(f"Accuracy:    {n_acc:.2f}%")
    print(f"Macro F1:    {n_f1_macro * 100.0:.2f}%")
    print(f"Weighted F1: {n_f1_wt * 100.0:.2f}%")

    print("\nHours Model:")
    print(f"MAE:  {h_mae:.3f} hrs")
    print(f"RMSE: {h_rmse:.3f} hrs")
    print(f"R²:   {h_r2:.3f}")

    print("\nDays Model:")
    print(f"MAE:  {d_mae:.3f} days")
    print(f"RMSE: {d_rmse:.3f} days")
    print(f"R²:   {d_r2:.3f}")

    print("\nTop Features:")
    for idx, (f_name, imp) in enumerate(top_features[:5], 1):
        print(f"{idx}. {f_name} ({imp*100:.1f}%)")

    print("\nSaved:")
    print("model/study_plan_model.pkl")
    print("========================================")

    return True


if __name__ == "__main__":
    success = train()
    sys.exit(0 if success else 1)
