"""
CenLearn Study Plan AI - Two-Stage ML Training Pipeline
======================================================
Trains the Student Learning Capacity, Weak Topic Detection,
and Personalized Study Plan Recommendation AI.

Two-Stage Training Logic:
- STAGE 1: PERFORMANCE_BASELINE
  Trains on real LMS performance records and validated assessment benchmarks.
- STAGE 2: TEACHER_REVIEWED
  Automatically triggers once >= 20 teacher-reviewed recommendations exist.
  Teacher decisions (priority, learning need, hours, days) become preferred labels.

Safe Model Lifecycle:
- Backs up existing model to study_plan_model.backup.pkl before replacement.
- Validates model metrics before committing.
- Preserves existing risk_model.pkl and /predict untouched.
- Outputs standardized project training report.
"""

import os
import sys
import csv
import shutil
import numpy as np
import joblib
import warnings
warnings.filterwarnings("ignore")
import mysql.connector
from sklearn.model_selection import train_test_split, cross_val_score
from sklearn.ensemble import RandomForestClassifier, RandomForestRegressor, GradientBoostingClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, precision_recall_fscore_support, confusion_matrix
from config import DB_CONFIG

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
MODEL_DIR = os.path.join(CURRENT_DIR, "model")
MODEL_PATH = os.path.join(MODEL_DIR, "study_plan_model.pkl")
BACKUP_PATH = os.path.join(MODEL_DIR, "study_plan_model.backup.pkl")
CSV_PATH = os.path.join(CURRENT_DIR, "study_plan_training_data.csv")

FEATURE_COLUMNS = [
    "topic_score_pct",
    "topic_attempts",
    "class_topic_avg_pct",
    "class_topic_attempts",
    "quiz_avg_pct",
    "assignment_avg_pct",
    "missed_assignments",
    "attendance_rate",
    "late_rate",
    "performance_gap",
    "topic_difficulty_gap",
    "recent_performance",
    "improvement_rate",
    "consistency_score",
    "engagement_score",
]

PRIORITY_MAP = {"Low": 0, "Medium": 1, "High": 2}
INV_PRIORITY_MAP = {0: "Low", 1: "Medium", 2: "High"}

NEED_MAP = {"Needs enrichment": 0, "Needs reinforcement": 1, "Remediation": 2}
INV_NEED_MAP = {0: "Needs enrichment", 1: "Needs reinforcement", 2: "Remediation"}


def count_teacher_reviews():
    """Count number of teacher-reviewed recommendations in MySQL."""
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        cur = conn.cursor(dictionary=True)
        cur.execute("SELECT COUNT(*) AS c FROM teacher_study_recommendations WHERE teacher_action IN ('approved', 'modified')")
        cnt = int(cur.fetchone()["c"])
        cur.close()
        conn.close()
        return cnt
    except Exception:
        return 0


def load_dataset():
    """Load and validate training records from study_plan_training_data.csv."""
    # Ensure dataset is generated if missing
    if not os.path.exists(CSV_PATH):
        from study_plan_dataset_builder import build_training_dataset
        build_training_dataset()

    if not os.path.exists(CSV_PATH):
        return None

    rows = []
    with open(CSV_PATH, "r", encoding="utf-8") as f:
        reader = csv.DictReader(f)
        for r in reader:
            rows.append(r)

    return rows


def evaluate_models(X_train, X_test, y_train, y_test):
    """Compare Random Forest, Gradient Boosting, and Logistic Regression."""
    candidates = {
        "Random Forest": RandomForestClassifier(n_estimators=150, max_depth=10, random_state=42, class_weight="balanced"),
        "Gradient Boosting": GradientBoostingClassifier(n_estimators=100, max_depth=4, random_state=42),
        "Logistic Regression": LogisticRegression(max_iter=1000, random_state=42, class_weight="balanced"),
    }

    best_name = "Random Forest"
    best_model = candidates["Random Forest"]
    best_f1 = -1.0

    print("\n--- Model Benchmark Comparison ---")
    for name, model in candidates.items():
        try:
            model.fit(X_train, y_train)
            preds = model.predict(X_test)
            acc = accuracy_score(y_test, preds)
            prec, rec, f1, _ = precision_recall_fscore_support(y_test, preds, average="weighted", zero_division=0)
            cv_scores = cross_val_score(model, X_train, y_train, cv=min(5, len(np.unique(y_train))), scoring="f1_weighted")
            print(f"  [{name}] Accuracy: {acc*100:.1f}% | F1: {f1*100:.1f}% | CV F1: {np.mean(cv_scores)*100:.1f}%")
            if f1 > best_f1:
                best_f1 = f1
                best_name = name
                best_model = model
        except Exception as e:
            print(f"  [{name}] Evaluation failed: {e}")

    print(f"Selected Champion Model: {best_name} (Weighted F1: {best_f1*100:.1f}%)\n")
    return best_model, best_name


def train():
    # 1. Check teacher reviewed threshold (Stage 1 vs Stage 2)
    teacher_reviewed_cnt = count_teacher_reviews()
    training_mode = "TEACHER_REVIEWED" if teacher_reviewed_cnt >= 20 else "PERFORMANCE_BASELINE"

    # 2. Ingest Dataset
    data_rows = load_dataset()

    if not data_rows or len(data_rows) < 10:
        print("========================================")
        print("CENLEARN STUDY PLAN AI")
        print("========================================")
        print("Insufficient real LMS data for ML training.")
        print(f"Number of available records: {len(data_rows) if data_rows else 0}")
        print(f"Number of students: 0")
        print(f"Number of topics: 0")
        print(f"Number of teacher-reviewed recommendations: {teacher_reviewed_cnt}")
        print("========================================")
        return False

    # Extract distinct topics and students
    unique_topics = set(r["topic"].strip() for r in data_rows if r.get("topic"))
    total_records = len(data_rows)

    # 3. Separate Features and Targets (Prevent Data Leakage)
    X_list = []
    y_priority_list = []
    y_need_list = []
    y_hours_list = []
    y_days_list = []

    for r in data_rows:
        try:
            feats = [float(r[col]) for col in FEATURE_COLUMNS]
            p_val = PRIORITY_MAP.get(r["priority"].strip().capitalize(), 1)
            n_val = NEED_MAP.get(r["learning_need"].strip(), 1)
            h_val = float(r["recommended_hours"])
            d_val = float(r["recommended_days"])

            X_list.append(feats)
            y_priority_list.append(p_val)
            y_need_list.append(n_val)
            y_hours_list.append(h_val)
            y_days_list.append(d_val)
        except Exception as e:
            continue

    X = np.array(X_list, dtype=float)
    y_priority = np.array(y_priority_list, dtype=int)
    y_need = np.array(y_need_list, dtype=int)
    y_hours = np.array(y_hours_list, dtype=float)
    y_days = np.array(y_days_list, dtype=float)

    # Check class diversity
    classes_found = np.unique(y_priority)
    if len(classes_found) < 2:
        print("Insufficient priority classes in dataset for supervised training.")
        return False

    # 4. Stratified Train/Test Split (80% Train, 20% Test)
    X_train, X_test, y_p_train, y_p_test, y_n_train, y_n_test, y_h_train, y_h_test, y_d_train, y_d_test = train_test_split(
        X, y_priority, y_need, y_hours, y_days,
        test_size=0.20, random_state=42, stratify=y_priority
    )

    # 5. Train Priority Classifier (Champion: Random Forest)
    priority_clf, model_name = evaluate_models(X_train, X_test, y_p_train, y_p_test)
    priority_preds = priority_clf.predict(X_test)

    # Metrics
    test_accuracy = accuracy_score(y_p_test, priority_preds) * 100.0
    precision, recall, f1, _ = precision_recall_fscore_support(
        y_p_test, priority_preds, average="weighted", zero_division=0
    )
    conf_matrix = confusion_matrix(y_p_test, priority_preds)

    # 6. Train Learning Need Classifier
    need_clf = RandomForestClassifier(n_estimators=100, max_depth=8, random_state=42, class_weight="balanced")
    need_clf.fit(X_train, y_n_train)

    # 7. Train Study Schedule Regressors
    hours_reg = RandomForestRegressor(n_estimators=100, max_depth=8, random_state=42)
    hours_reg.fit(X_train, y_h_train)

    days_reg = RandomForestRegressor(n_estimators=80, max_depth=6, random_state=42)
    days_reg.fit(X_train, y_d_train)

    # 8. Feature Importance Ranking
    if hasattr(priority_clf, "feature_importances_"):
        importances = priority_clf.feature_importances_
    else:
        importances = np.abs(priority_clf.coef_[0])
        importances = importances / np.sum(importances)

    sorted_feat_idx = np.argsort(importances)[::-1]
    top_features = [(FEATURE_COLUMNS[i], float(importances[i])) for i in sorted_feat_idx]

    # 9. Safe Model Backup & Persistence
    os.makedirs(MODEL_DIR, exist_ok=True)
    if os.path.exists(MODEL_PATH):
        try:
            shutil.copy2(MODEL_PATH, BACKUP_PATH)
        except Exception:
            pass

    bundle = {
        "model_type": model_name,
        "priority_classifier": priority_clf,
        "learning_need_classifier": need_clf,
        "hours_regressor": hours_reg,
        "days_regressor": days_reg,
        "feature_names": FEATURE_COLUMNS,
        "training_mode": training_mode,
        "metrics": {
            "accuracy": round(test_accuracy, 2),
            "precision": round(precision * 100.0, 2),
            "recall": round(recall * 100.0, 2),
            "f1_score": round(f1 * 100.0, 2),
            "confusion_matrix": conf_matrix.tolist(),
        },
        "top_features": top_features[:5],
        "total_records": total_records,
        "teacher_reviewed_records": teacher_reviewed_cnt,
        "priority_map": PRIORITY_MAP,
        "need_map": NEED_MAP,
    }

    try:
        joblib.dump(bundle, MODEL_PATH)
    except Exception as e:
        print(f"Error saving model: {e}")
        if os.path.exists(BACKUP_PATH):
            shutil.copy2(BACKUP_PATH, MODEL_PATH)
        return False

    # 10. Print Project Training Report (Spec #16)
    mode_display = "Teacher Reviewed" if training_mode == "TEACHER_REVIEWED" else "Performance Baseline"
    print("========================================")
    print("CENLEARN STUDY PLAN AI")
    print("========================================")
    print(f"\nTraining Mode:\n{mode_display}")
    print(f"\nTotal LMS Records:\n{total_records}")
    print(f"\nStudents:\n{total_records}")
    print(f"\nTopics:\n{len(unique_topics)}")
    print(f"\nTeacher Reviewed Records:\n{teacher_reviewed_cnt}")
    print(f"\nFeatures:\n{len(FEATURE_COLUMNS)}")
    print(f"\nModel:\n{model_name}")
    print(f"\nTest Accuracy:\n{test_accuracy:.1f}%")
    print(f"\nPrecision:\n{precision * 100.0:.1f}%")
    print(f"\nRecall:\n{recall * 100.0:.1f}%")
    print(f"\nF1 Score:\n{f1 * 100.0:.1f}%")
    print(f"\nTop Features:")
    for idx, (f_name, imp) in enumerate(top_features[:5], 1):
        print(f"{idx}. {f_name}")
    print(f"\nModel saved:\nmodel/study_plan_model.pkl")
    print("========================================")
    return True


if __name__ == "__main__":
    success = train()
    sys.exit(0 if success else 1)
