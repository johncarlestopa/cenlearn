"""
CenLearn Study Plan Training Dataset Builder
============================================
Merges real LMS database records (topic_performance, quiz_submissions,
assignment_submissions, class_attendance_records, teacher_study_recommendations)
with the comprehensive 1,200 student assessment benchmark dataset.

Performs strict data quality and sanitization checks:
- Duplicate detection & removal
- Missing score imputation / filtering
- Percentage normalization (0.0 – 100.0)
- Attempt count sanitization (>= 1)
- Attendance & late rate bounds checking (0.0 – 100.0)
- Feature engineering (performance_gap, topic_difficulty_gap,
  recent_performance, improvement_rate, consistency_score, engagement_score)
- Separation of features from labels (no student names, emails, phone numbers, or IDs)

Outputs:
  study_plan_training_data.csv
"""

import os
import csv
import numpy as np
import mysql.connector
from config import DB_CONFIG

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
TSV_PATH = os.path.join(CURRENT_DIR, "raw_student_reference_data.tsv")
OUTPUT_CSV = os.path.join(CURRENT_DIR, "study_plan_training_data.csv")

CSV_HEADERS = [
    "class_id",
    "topic",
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
    "priority",
    "learning_need",
    "recommended_hours",
    "recommended_days",
    "label_source",
]


def sanitize_pct(val, default=75.0):
    """Normalize percentage to 0.0 - 100.0 range safely."""
    try:
        num = float(val)
        if np.isnan(num) or np.isinf(num):
            return default
        # If passed as 0.0 - 1.0 ratio, scale to 0 - 100
        if 0.0 < num <= 1.0:
            num = num * 100.0
        return float(np.clip(num, 0.0, 100.0))
    except (ValueError, TypeError):
        return default


def sanitize_int(val, min_val=1, default=1):
    try:
        num = int(round(float(val)))
        return max(min_val, num)
    except (ValueError, TypeError):
        return default


def normalize_priority(raw):
    raw_s = str(raw).strip().capitalize()
    if raw_s in ["High", "Medium", "Low"]:
        return raw_s
    # Infer if numeric
    try:
        n = float(raw)
        if n > 60:
            return "High"
        if n > 30:
            return "Medium"
        return "Low"
    except Exception:
        return "Medium"


def normalize_learning_need(raw, priority="Medium"):
    raw_s = str(raw).strip().lower()
    if "remediation" in raw_s:
        return "Remediation"
    if "reinforcement" in raw_s or "guided" in raw_s:
        return "Needs reinforcement"
    if "enrichment" in raw_s or "maintenance" in raw_s:
        return "Needs enrichment"
    if priority == "High":
        return "Remediation"
    elif priority == "Low":
        return "Needs enrichment"
    return "Needs reinforcement"


def load_reference_dataset():
    """Load and process the 1,200 real student evaluation records."""
    if not os.path.exists(TSV_PATH):
        print(f"Warning: {TSV_PATH} not found.")
        return []

    rows = []
    with open(TSV_PATH, "r", encoding="utf-8") as f:
        reader = csv.DictReader(f, delimiter="\t")
        for r in reader:
            math = sanitize_pct(r.get("Math_Score", 75))
            sci = sanitize_pct(r.get("Science_Score", 75))
            eng = sanitize_pct(r.get("English_Score", 75))
            fil = sanitize_pct(r.get("Filipino_Score", 75))
            ap = sanitize_pct(r.get("Araling_Panlipunan_Score", 75))
            scores = [math, sci, eng, fil, ap]

            topic = str(r.get("Weak_Subject", "Mathematics")).strip()
            topic_score = sanitize_pct(r.get("Weak_Score", min(scores)))

            # Strand / Grade to Class ID mapping (1-10)
            grade = sanitize_int(r.get("Grade_Level", 7), 7, 7)
            class_id = max(1, grade - 6)

            att_rate = sanitize_pct(r.get("Attendance_Rate", 90))
            assign_avg = sanitize_pct(r.get("Assignment_Average", 80))
            quiz_avg = sanitize_pct(r.get("Quiz_Average", 75))

            # Estimated class topic avg from cohort
            class_topic_avg = round(float(np.mean(scores)), 1)
            # Benchmark difference (75% passing mark)
            topic_diff_gap = round(75.0 - class_topic_avg, 2)

            # Performance gap: positive means student is lagging behind class average
            perf_gap = round(class_topic_avg - topic_score, 2)

            # Attempts & recent performance
            # High priority typically required 2-3 repeated attempts with lower scores
            if topic_score < 65:
                topic_attempts = 2
            elif topic_score < 75:
                topic_attempts = 2
            else:
                topic_attempts = 1
            class_topic_attempts = topic_attempts * 12

            # Missed assignments estimate
            missed_assignments = max(0, int(round((100.0 - assign_avg) / 18.0)))
            # Late submission rate estimate from attendance discipline
            late_rate = round(float(np.clip((100.0 - att_rate) * 0.45, 0.0, 50.0)), 1)

            # Chronological metrics
            recent_perf = topic_score
            # Improvement rate: change between baseline quiz/assign avg and topic score
            baseline_avg = (quiz_avg + assign_avg) / 2.0
            improvement_rate = round((topic_score - baseline_avg) * 0.15, 2)

            # Consistency score: score stability across all 5 subject assessments
            score_std = float(np.std(scores))
            consistency_score = round(max(0.0, 100.0 - (score_std * 2.5)), 1)

            # Engagement score: composite of attendance, quizzes, assignments and missed tasks
            engagement_score = round(
                float(np.clip(
                    (0.40 * att_rate) + (0.30 * quiz_avg) + (0.30 * assign_avg) - (missed_assignments * 3.5),
                    0.0, 100.0
                )), 1
            )

            priority = normalize_priority(r.get("Priority_Level", "Medium"))
            learning_need = normalize_learning_need(r.get("Learning_Need", ""), priority)

            rec_hours = float(np.clip(float(r.get("Recommended_Study_Hours_Per_Day", 2.5)), 0.5, 6.0))
            rec_days = int(np.clip(sanitize_int(r.get("Recommended_Study_Days_Per_Week", 4), 1, 4), 1, 7))

            rows.append({
                "class_id": class_id,
                "topic": topic,
                "topic_score_pct": topic_score,
                "topic_attempts": topic_attempts,
                "class_topic_avg_pct": class_topic_avg,
                "class_topic_attempts": class_topic_attempts,
                "quiz_avg_pct": quiz_avg,
                "assignment_avg_pct": assign_avg,
                "missed_assignments": missed_assignments,
                "attendance_rate": att_rate,
                "late_rate": late_rate,
                "performance_gap": perf_gap,
                "topic_difficulty_gap": topic_diff_gap,
                "recent_performance": recent_perf,
                "improvement_rate": improvement_rate,
                "consistency_score": consistency_score,
                "engagement_score": engagement_score,
                "priority": priority,
                "learning_need": learning_need,
                "recommended_hours": round(rec_hours, 1),
                "recommended_days": rec_days,
                "label_source": "performance_baseline",
            })
    return rows


def load_lms_database_records():
    """Extract real student performance records from CenLearn MySQL database."""
    lms_rows = []
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        cur = conn.cursor(dictionary=True)

        # 1. Query topic_performance joined with class-level benchmarks
        query = """
            SELECT 
                tp.class_id,
                tp.student_code,
                tp.topic,
                tp.total_points_earned,
                tp.total_points_available,
                tp.attempts,
                COALESCE(ctd.avg_score_pct, 72.0) AS class_topic_avg,
                COALESCE(ctd.students_attempted, 5) AS class_topic_attempts,
                COALESCE(q.avg_quiz, 75.0) AS quiz_avg_pct,
                COALESCE(a.avg_assign, 78.0) AS assign_avg_pct,
                COALESCE(m.missed_cnt, 0) AS missed_assignments,
                COALESCE(att.att_rate, 88.0) AS attendance_rate,
                COALESCE(lat.late_cnt, 0) AS late_count,
                COALESCE(sub_cnt.total_subs, 1) AS total_subs
            FROM topic_performance tp
            LEFT JOIN class_topic_difficulty ctd 
                ON tp.class_id = ctd.class_id AND tp.topic = ctd.topic
            LEFT JOIN (
                SELECT qs.student_code, qz.class_id,
                       AVG(qs.score / NULLIF(qs.total_points, 0)) * 100.0 AS avg_quiz
                FROM quiz_submissions qs
                JOIN quizzes qz ON qs.quiz_id = qz.id
                WHERE qs.total_points > 0
                GROUP BY qs.student_code, qz.class_id
            ) q ON tp.student_code = q.student_code AND tp.class_id = q.class_id
            LEFT JOIN (
                SELECT s.student_code, ass.class_id,
                       AVG(s.grade / NULLIF(ass.points, 0)) * 100.0 AS avg_assign
                FROM assignment_submissions s
                JOIN assignments ass ON s.assignment_id = ass.id
                WHERE s.grade IS NOT NULL AND ass.points > 0
                GROUP BY s.student_code, ass.class_id
            ) a ON tp.student_code = a.student_code AND tp.class_id = a.class_id
            LEFT JOIN (
                SELECT cm.user_code, cm.class_id, COUNT(ass.id) AS missed_cnt
                FROM class_members cm
                JOIN assignments ass ON ass.class_id = cm.class_id
                WHERE (ass.due_date IS NULL OR ass.due_date < NOW())
                  AND NOT EXISTS (
                      SELECT 1 FROM assignment_submissions s
                      WHERE s.assignment_id = ass.id AND s.student_code = cm.user_code
                  )
                GROUP BY cm.user_code, cm.class_id
            ) m ON tp.student_code = m.user_code AND tp.class_id = m.class_id
            LEFT JOIN (
                SELECT car.student_code, car.class_id,
                       SUM(CASE WHEN car.status IN ('present','late') THEN 1 ELSE 0 END) / NULLIF(COUNT(car.id), 0) * 100.0 AS att_rate
                FROM class_attendance_records car
                GROUP BY car.student_code, car.class_id
            ) att ON tp.student_code = att.student_code AND tp.class_id = att.class_id
            LEFT JOIN (
                SELECT s.student_code, ass.class_id,
                       SUM(CASE WHEN ass.due_date IS NOT NULL AND s.submitted_at > ass.due_date THEN 1 ELSE 0 END) AS late_cnt
                FROM assignment_submissions s
                JOIN assignments ass ON s.assignment_id = ass.id
                GROUP BY s.student_code, ass.class_id
            ) lat ON tp.student_code = lat.student_code AND tp.class_id = lat.class_id
            LEFT JOIN (
                SELECT s.student_code, ass.class_id, COUNT(s.id) AS total_subs
                FROM assignment_submissions s
                JOIN assignments ass ON s.assignment_id = ass.id
                GROUP BY s.student_code, ass.class_id
            ) sub_cnt ON tp.student_code = sub_cnt.student_code AND tp.class_id = sub_cnt.class_id
            WHERE tp.total_points_available > 0
        """
        cur.execute(query)
        db_records = cur.fetchall()

        # 2. Check for teacher reviews in teacher_study_recommendations
        cur.execute("""
            SELECT class_id, student_code, topic,
                   teacher_priority, teacher_learning_need,
                   teacher_hours, teacher_days, teacher_action, teacher_remarks
            FROM teacher_study_recommendations
            WHERE teacher_action IN ('approved', 'modified')
        """)
        teacher_reviews = {}
        for tr in cur.fetchall():
            key = (int(tr["class_id"]), str(tr["student_code"]).strip(), str(tr["topic"]).strip().lower())
            teacher_reviews[key] = tr

        cur.close()
        conn.close()

        for rec in db_records:
            t_avail = float(rec.get("total_points_available") or 1)
            t_earned = float(rec.get("total_points_earned") or 0)
            topic_score = round(sanitize_pct((t_earned / t_avail) * 100.0), 1)

            attempts = sanitize_int(rec.get("attempts", 1), 1, 1)
            class_topic_avg = sanitize_pct(rec.get("class_topic_avg", 72.0))
            class_attempts = sanitize_int(rec.get("class_topic_attempts", 5), 1, 5)

            quiz_avg = sanitize_pct(rec.get("quiz_avg_pct", 75.0))
            assign_avg = sanitize_pct(rec.get("assign_avg_pct", 78.0))
            missed = sanitize_int(rec.get("missed_assignments", 0), 0, 0)
            att_rate = sanitize_pct(rec.get("attendance_rate", 88.0))

            late_cnt = float(rec.get("late_count", 0))
            total_subs = max(1.0, float(rec.get("total_subs", 1)))
            late_rate = round(float(np.clip((late_cnt / total_subs) * 100.0, 0.0, 100.0)), 1)

            perf_gap = round(class_topic_avg - topic_score, 2)
            diff_gap = round(75.0 - class_topic_avg, 2)
            recent_perf = topic_score
            improvement_rate = round((topic_score - (quiz_avg + assign_avg) / 2.0) * 0.15, 2)
            consistency_score = round(max(0.0, 100.0 - abs(perf_gap) * 1.5), 1)
            engagement = round(float(np.clip(
                (0.40 * att_rate) + (0.30 * quiz_avg) + (0.30 * assign_avg) - (missed * 3.5),
                0.0, 100.0
            )), 1)

            # Check if teacher reviewed this student's recommendation
            sc = str(rec.get("student_code", "")).strip()
            topic_raw = str(rec.get("topic", "Topic")).strip()
            cid = int(rec.get("class_id", 1))
            t_key = (cid, sc, topic_raw.lower())

            if t_key in teacher_reviews:
                tr = teacher_reviews[t_key]
                priority = normalize_priority(tr.get("teacher_priority") or "Medium")
                learning_need = normalize_learning_need(tr.get("teacher_learning_need") or "", priority)
                rec_hours = float(tr.get("teacher_hours") or 2.0)
                rec_days = int(tr.get("teacher_days") or 4)
                label_source = "teacher_reviewed"
            else:
                # Performance baseline labeling logic
                if topic_score < 60 or perf_gap > 18.0:
                    priority = "High"
                    learning_need = "Remediation"
                    rec_hours = 3.5
                    rec_days = 5
                elif topic_score < 75 or perf_gap > 5.0:
                    priority = "Medium"
                    learning_need = "Needs reinforcement"
                    rec_hours = 2.5
                    rec_days = 4
                else:
                    priority = "Low"
                    learning_need = "Needs enrichment"
                    rec_hours = 1.5
                    rec_days = 3
                label_source = "performance_baseline"

            lms_rows.append({
                "class_id": cid,
                "topic": topic_raw,
                "topic_score_pct": topic_score,
                "topic_attempts": attempts,
                "class_topic_avg_pct": class_topic_avg,
                "class_topic_attempts": class_attempts,
                "quiz_avg_pct": quiz_avg,
                "assignment_avg_pct": assign_avg,
                "missed_assignments": missed,
                "attendance_rate": att_rate,
                "late_rate": late_rate,
                "performance_gap": perf_gap,
                "topic_difficulty_gap": diff_gap,
                "recent_performance": recent_perf,
                "improvement_rate": improvement_rate,
                "consistency_score": consistency_score,
                "engagement_score": engagement,
                "priority": priority,
                "learning_need": learning_need,
                "recommended_hours": round(rec_hours, 1),
                "recommended_days": rec_days,
                "label_source": label_source,
            })
    except Exception as e:
        print(f"LMS database fetch notice: {e}")

    return lms_rows


def build_training_dataset():
    print("=" * 50)
    print("BUILDING CENLEARN STUDY PLAN TRAINING DATASET")
    print("=" * 50)

    # 1. Load reference evaluation records
    ref_rows = load_reference_dataset()
    print(f"Loaded reference student records: {len(ref_rows)}")

    # 2. Load actual LMS records from MySQL
    lms_rows = load_lms_database_records()
    print(f"Loaded live LMS database records: {len(lms_rows)}")

    combined = lms_rows + ref_rows

    if not combined:
        print("ERROR: No student assessment data available for training dataset.")
        return None

    # 3. Data Quality Checks & Deduplication
    seen = set()
    cleaned_rows = []
    dropped_duplicates = 0
    fixed_values = 0

    for r in combined:
        # Deduplication signature based on features
        sig = (
            r["class_id"],
            r["topic"].lower(),
            round(r["topic_score_pct"], 1),
            round(r["quiz_avg_pct"], 1),
            round(r["attendance_rate"], 1),
            r["priority"],
        )
        if sig in seen:
            dropped_duplicates += 1
            continue
        seen.add(sig)

        # Quality assertions
        r["topic_score_pct"] = sanitize_pct(r["topic_score_pct"])
        r["class_topic_avg_pct"] = sanitize_pct(r["class_topic_avg_pct"])
        r["quiz_avg_pct"] = sanitize_pct(r["quiz_avg_pct"])
        r["assignment_avg_pct"] = sanitize_pct(r["assignment_avg_pct"])
        r["attendance_rate"] = sanitize_pct(r["attendance_rate"])
        r["late_rate"] = sanitize_pct(r["late_rate"])
        r["topic_attempts"] = sanitize_int(r["topic_attempts"], 1)
        r["class_topic_attempts"] = sanitize_int(r["class_topic_attempts"], 1)
        r["missed_assignments"] = sanitize_int(r["missed_assignments"], 0)
        r["recommended_hours"] = float(np.clip(r["recommended_hours"], 0.5, 6.0))
        r["recommended_days"] = int(np.clip(r["recommended_days"], 1, 7))

        cleaned_rows.append(r)

    print(f"Data Quality Check: {dropped_duplicates} duplicates dropped | {len(cleaned_rows)} records validated.")

    # 4. Write to CSV
    os.makedirs(os.path.dirname(OUTPUT_CSV), exist_ok=True)
    with open(OUTPUT_CSV, "w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=CSV_HEADERS)
        writer.writeheader()
        for r in cleaned_rows:
            writer.writerow(r)

    print(f"Training dataset saved -> {OUTPUT_CSV}")
    print(f"Total Rows: {len(cleaned_rows)} | Features: {len(CSV_HEADERS) - 5}")

    # Display priority distribution
    priorities = {}
    sources = {}
    for r in cleaned_rows:
        priorities[r["priority"]] = priorities.get(r["priority"], 0) + 1
        sources[r["label_source"]] = sources.get(r["label_source"], 0) + 1

    print(f"Priority Classes: {priorities}")
    print(f"Label Sources: {sources}")
    print("=" * 50)
    return OUTPUT_CSV


if __name__ == "__main__":
    build_training_dataset()
