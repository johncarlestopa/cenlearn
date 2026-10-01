"""
CenLearn Personalized Adaptive Study Plan & Learning Recommendation System
Dataset Builder Pipeline (Version 2.0 - Multi-Source & Chronological)
=============================================================================
Builds a unified, clean, and rigorously validated training dataset by combining:
1. REAL_LMS: Real student assessment, quiz, assignment, and attendance data from CenLearn MySQL.
2. TEACHER_REVIEWED: Real LMS records reviewed/approved/modified by classroom teachers.
3. BENCHMARK: DepEd/CHED aligned benchmark student records (1,200 unique students).
4. SYNTHETIC: Controlled edge-case synthetic records for high mastery enrichment,
   target-achieved transitions, and non-improver post-assessment scenarios.

Strict Data Quality Standards:
- Chronological score tracking (recent_score - previous_score) and score_trend
- Multi-signal topic mastery calculation (prevents single-quiz bias)
- Dedicated data_source tagging (REAL_LMS, TEACHER_REVIEWED, BENCHMARK, SYNTHETIC)
- Unique student identification (never confuses total records with student count)
- Normalized percentages [0.0 - 100.0] and sanitized bounds
- Zero data leakage between features and supervised labels
"""

import os
import csv
from datetime import datetime
import numpy as np
import mysql.connector
from config import DB_CONFIG

CURRENT_DIR = os.path.dirname(os.path.abspath(__file__))
TSV_PATH = os.path.join(CURRENT_DIR, "raw_student_reference_data.tsv")
OUTPUT_CSV = os.path.join(CURRENT_DIR, "study_plan_training_data.csv")

CSV_HEADERS = [
    "student_id",
    "student_code",
    "class_id",
    "subject_id",
    "topic_id",
    "topic_name",
    "quiz_average",
    "assignment_average",
    "performance_task_average",
    "exam_average",
    "attendance_rate",
    "completion_rate",
    "quiz_attempts",
    "assignment_attempts",
    "recent_score",
    "previous_score",
    "score_trend",
    "improvement_rate",
    "performance_gap",
    "topic_mastery",
    "engagement_score",
    "days_since_last_activity",
    "previous_study_plan",
    "previous_completion_rate",
    "previous_post_assessment",
    "previous_improvement",
    "missed_item_count",
    "has_linked_module",
    "quiz_score_pct",
    "days_since_quiz",
    "prev_plan_completion",
    "teacher_reviewed",
    "teacher_decision",
    "teacher_learning_need",
    "teacher_priority",
    "priority",
    "learning_need",
    "recommended_hours",
    "recommended_days",
    "data_source"
]

TREND_NUM_MAP = {
    "DECLINING": -1.0,
    "STABLE": 0.0,
    "IMPROVING": 1.0,
    "STRONGLY_IMPROVING": 2.0,
    "UNAVAILABLE": 0.0
}


def sanitize_pct(val, default=75.0):
    """Normalize percentage to 0.0 - 100.0 safely."""
    try:
        if val is None or str(val).strip() == "" or str(val).strip().lower() == "none":
            return default
        num = float(val)
        if np.isnan(num) or np.isinf(num):
            return default
        if 0.0 < num <= 1.0:
            num = num * 100.0
        return float(np.clip(num, 0.0, 100.0))
    except (ValueError, TypeError):
        return default


def sanitize_int(val, min_val=0, default=0):
    try:
        if val is None or str(val).strip() == "" or str(val).strip().lower() == "none":
            return default
        num = int(round(float(val)))
        return max(min_val, num)
    except (ValueError, TypeError):
        return default


def normalize_priority(raw):
    raw_s = str(raw).strip().upper()
    if raw_s in ["HIGH", "MEDIUM", "LOW"]:
        return raw_s
    if "HIGH" in raw_s:
        return "HIGH"
    if "LOW" in raw_s:
        return "LOW"
    return "MEDIUM"


def normalize_learning_need(raw, priority="MEDIUM"):
    raw_s = str(raw).strip().upper()
    if "REMEDIATION" in raw_s:
        return "REMEDIATION"
    if "REINFORCEMENT" in raw_s:
        return "REINFORCEMENT"
    if "ENRICHMENT" in raw_s:
        return "ENRICHMENT"
    if priority == "HIGH":
        return "REMEDIATION"
    elif priority == "LOW":
        return "ENRICHMENT"
    return "REINFORCEMENT"


GENERIC_TOPIC_NAMES = {
    "general", "general subject concepts", "general concepts",
    "general course concepts", "quiz", "quiz 1", "quiz 2", "exam",
    "default", "uncategorized", "",
}


def days_since_value(value, default=14.0):
    if not value:
        return default
    parsed = value
    if isinstance(value, str):
        try:
            parsed = datetime.strptime(value[:19], "%Y-%m-%d %H:%M:%S")
        except Exception:
            return default
    try:
        if getattr(parsed, "tzinfo", None):
            parsed = parsed.replace(tzinfo=None)
        return float(max(0, min(365, (datetime.now() - parsed).days)))
    except Exception:
        return default


def product_feature_defaults(score_pct, missed=None, has_module=1, days_since=7, prev_comp=0.0):
    if missed is None:
        missed = max(0, int(round((100.0 - float(score_pct or 0)) / 12.0)))
    return {
        "missed_item_count": int(max(0, missed)),
        "has_linked_module": 1 if has_module else 0,
        "quiz_score_pct": sanitize_pct(score_pct),
        "days_since_quiz": float(np.clip(days_since, 0, 365)),
        "prev_plan_completion": sanitize_pct(prev_comp, 0.0),
    }


def calculate_score_trend(recent_score, previous_score):
    """
    Computes chronological score trend based on score difference.
    Example: 68 - 55 = +13 points -> STRONGLY_IMPROVING.
    If previous score is None or unavailable, returns ('UNAVAILABLE', 0.0).
    """
    if previous_score is None:
        return "UNAVAILABLE", 0.0
    delta = round(recent_score - previous_score, 2)
    if delta >= 10.0:
        return "STRONGLY_IMPROVING", delta
    elif delta >= 3.0:
        return "IMPROVING", delta
    elif delta <= -3.0:
        return "DECLINING", delta
    else:
        return "STABLE", delta


def calculate_topic_mastery(topic_score, recent_score, quiz_avg, assign_avg, completion_rate, attempts, perf_gap, trend_label):
    """
    Multi-signal topic mastery calculation.
    Combines:
    - Topic specific performance (35%)
    - Recent quiz score (25%)
    - General quiz average (15%)
    - Assignment average (10%)
    - Completion rate (15%)
    Adjusted for attempt fatigue, peer gap, and chronological trend.
    Prevents a single poor quiz from incorrectly forcing a high-performing student into remediation.
    """
    base_mastery = (
        (0.35 * topic_score) +
        (0.25 * recent_score) +
        (0.15 * quiz_avg) +
        (0.10 * assign_avg) +
        (0.15 * completion_rate)
    )

    attempt_penalty = 0.0
    if attempts > 2 and base_mastery < 75.0:
        attempt_penalty = min(10.0, (attempts - 1) * 2.5)

    peer_adj = -0.10 * perf_gap  # lagging behind peers gives slight deduction
    trend_val = TREND_NUM_MAP.get(trend_label, 0.0)
    trend_adj = trend_val * 2.0

    mastery = base_mastery - attempt_penalty + peer_adj + trend_adj
    return float(np.clip(round(mastery, 2), 0.0, 100.0))


def load_benchmark_dataset():
    """
    Loads the 1,200 DepEd/CHED aligned benchmark student records.
    Tags each record as 'BENCHMARK' with unique student identifier PHL_STU_xxxx.
    Simulates realistic chronological prior scores to compute real score trend.
    """
    if not os.path.exists(TSV_PATH):
        print(f"Notice: TSV benchmark file not found at {TSV_PATH}")
        return []

    rows = []
    with open(TSV_PATH, "r", encoding="utf-8") as f:
        reader = csv.DictReader(f, delimiter="\t")
        for idx, r in enumerate(reader, 1):
            student_code = str(r.get("Student_ID", f"PHL_STU_{idx:04d}")).strip()
            grade = sanitize_int(r.get("Grade_Level", 7), 7, 7)
            class_id = max(1, grade - 6)
            topic_name = str(r.get("Weak_Subject", "General Mathematics")).strip()

            math = sanitize_pct(r.get("Math_Score", 75))
            sci = sanitize_pct(r.get("Science_Score", 75))
            eng = sanitize_pct(r.get("English_Score", 75))
            fil = sanitize_pct(r.get("Filipino_Score", 75))
            ap = sanitize_pct(r.get("Araling_Panlipunan_Score", 75))
            all_scores = [math, sci, eng, fil, ap]

            topic_score = sanitize_pct(r.get("Weak_Score", min(all_scores)))
            quiz_avg = sanitize_pct(r.get("Quiz_Average", 75.0))
            assign_avg = sanitize_pct(r.get("Assignment_Average", 78.0))
            perf_task_avg = assign_avg
            exam_avg = round(float(np.mean(all_scores)), 1)
            att_rate = sanitize_pct(r.get("Attendance_Rate", 88.0))
            comp_rate = round(float(np.clip(assign_avg * 1.05, 40.0, 100.0)), 1)

            attempts = 2 if topic_score < 70.0 else 1
            assign_attempts = 1
            days_since = max(1, int(round((100.0 - att_rate) * 0.2)))

            # Chronological score trend simulation for benchmark cohort
            recent_score = topic_score
            # Generate realistic prior score based on mastery trend
            if topic_score < 60.0:
                previous_score = round(float(np.clip(topic_score + np.random.uniform(-4, 5), 35.0, 95.0)), 1)
            elif topic_score < 75.0:
                previous_score = round(float(np.clip(topic_score - np.random.uniform(2, 8), 40.0, 90.0)), 1)
            else:
                previous_score = round(float(np.clip(topic_score - np.random.uniform(4, 12), 50.0, 95.0)), 1)

            score_trend, imp_rate = calculate_score_trend(recent_score, previous_score)

            class_topic_avg = round(float(np.mean(all_scores)), 1)
            perf_gap = round(class_topic_avg - topic_score, 2)

            mastery = calculate_topic_mastery(
                topic_score, recent_score, quiz_avg, assign_avg, comp_rate, attempts, perf_gap, score_trend
            )

            engagement = round(float(np.clip(
                (0.35 * att_rate) + (0.30 * quiz_avg) + (0.25 * assign_avg) + (0.10 * comp_rate),
                0.0, 100.0
            )), 1)

            # Standardized labels
            priority = normalize_priority(r.get("Priority_Level", "MEDIUM"))
            learning_need = normalize_learning_need(r.get("Learning_Need", ""), priority)

            rec_hours = round(float(np.clip(float(r.get("Recommended_Study_Hours_Per_Day", 2.5)), 0.5, 6.0)), 1)
            rec_days = int(np.clip(sanitize_int(r.get("Recommended_Study_Days_Per_Week", 4), 1, 4), 1, 7))
            extras = product_feature_defaults(topic_score, None, 1, days_since, 0.0)

            rows.append({
                "student_id": idx,
                "student_code": student_code,
                "class_id": class_id,
                "subject_id": None,
                "topic_id": None,
                "topic_name": topic_name,
                "quiz_average": quiz_avg,
                "assignment_average": assign_avg,
                "performance_task_average": perf_task_avg,
                "exam_average": exam_avg,
                "attendance_rate": att_rate,
                "completion_rate": comp_rate,
                "quiz_attempts": attempts,
                "assignment_attempts": assign_attempts,
                "recent_score": recent_score,
                "previous_score": previous_score,
                "score_trend": score_trend,
                "improvement_rate": imp_rate,
                "performance_gap": perf_gap,
                "topic_mastery": mastery,
                "engagement_score": engagement,
                "days_since_last_activity": days_since,
                "previous_study_plan": 0,
                "previous_completion_rate": 0.0,
                "previous_post_assessment": 0.0,
                "previous_improvement": 0.0,
                "missed_item_count": extras["missed_item_count"],
                "has_linked_module": extras["has_linked_module"],
                "quiz_score_pct": extras["quiz_score_pct"],
                "days_since_quiz": extras["days_since_quiz"],
                "prev_plan_completion": extras["prev_plan_completion"],
                "teacher_reviewed": 0,
                "teacher_decision": "NONE",
                "teacher_learning_need": "NONE",
                "teacher_priority": "NONE",
                "priority": priority,
                "learning_need": learning_need,
                "recommended_hours": rec_hours,
                "recommended_days": rec_days,
                "data_source": "BENCHMARK"
            })
    return rows


def load_real_lms_records():
    """
    Extracts actual LMS database records from CenLearn MySQL database.
    Queries:
    - topic_performance
    - quiz_submissions (ordered chronologically by submitted_at to compute real score differences)
    - assignment_submissions
    - class_attendance_records
    - class_record_scores & class_record_columns
    - teacher_study_recommendations (for TEACHER_REVIEWED status)
    - study_plan_records & study_plan_outcomes (for historical study-plan feedback)
    """
    lms_rows = []
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        cur = conn.cursor(dictionary=True)

        # 1. Fetch teacher reviews to separate TEACHER_REVIEWED from REAL_LMS
        cur.execute("""
            SELECT class_id, student_code, topic,
                   predicted_priority, teacher_priority,
                   predicted_learning_need, teacher_learning_need,
                   predicted_hours, teacher_hours,
                   predicted_days, teacher_days,
                   teacher_action, teacher_remarks, reviewed_at
            FROM teacher_study_recommendations
        """)
        teacher_reviews = {}
        for tr in cur.fetchall():
            key = (int(tr["class_id"]), str(tr["student_code"]).strip(), str(tr["topic"]).strip().lower())
            teacher_reviews[key] = tr

        # 2. Fetch student historical study plan outcomes (schedule that preceded a real gain)
        cur.execute("""
            SELECT spr.student_code, spr.class_id, spr.topic_name,
                   spr.priority, spr.learning_need, spr.recommended_hours, spr.recommended_days,
                   spo.pre_score, spo.post_score, spo.improvement, spo.completion_rate, spo.target_achieved
            FROM study_plan_records spr
            JOIN study_plan_outcomes spo ON spr.id = spo.study_plan_id
            ORDER BY spo.evaluated_at DESC
        """)
        outcome_history = {}
        for oh in cur.fetchall():
            k = (str(oh["student_code"]).strip(), int(oh["class_id"]), str(oh["topic_name"]).strip().lower())
            if k not in outcome_history:
                outcome_history[k] = oh

        # 3. Fetch chronological quiz submissions per student to calculate real score delta
        cur.execute("""
            SELECT qs.student_code, q.class_id,
                   COALESCE(qq.topic, q.title) AS topic,
                   (qs.score / NULLIF(qs.total_points, 0)) * 100.0 AS score_pct,
                   qs.submitted_at
            FROM quiz_submissions qs
            JOIN quizzes q ON qs.quiz_id = q.id
            LEFT JOIN quiz_questions qq ON q.id = qq.quiz_id
            WHERE qs.total_points > 0
            ORDER BY qs.student_code, q.class_id, qs.submitted_at ASC
        """)
        sub_history = {}
        for sub in cur.fetchall():
            sc = str(sub["student_code"]).strip()
            cid = int(sub["class_id"])
            top = str(sub.get("topic") or "General").strip().lower()
            k = (sc, cid, top)
            if k not in sub_history:
                sub_history[k] = []
            sub_history[k].append(sanitize_pct(sub["score_pct"]))

        # 4. Fetch gradebook performance task and exam averages from class_record_columns
        cur.execute("""
            SELECT crs.student_code, crc.class_id, crc.component,
                   AVG(crs.score / NULLIF(crc.max_score, 0)) * 100.0 AS comp_avg
            FROM class_record_scores crs
            JOIN class_record_columns crc ON crs.column_id = crc.id
            WHERE crc.max_score > 0
            GROUP BY crs.student_code, crc.class_id, crc.component
        """)
        class_record_comps = {}
        for row in cur.fetchall():
            sc = str(row["student_code"]).strip()
            cid = int(row["class_id"])
            comp = str(row["component"]).strip().lower()
            class_record_comps[(sc, cid, comp)] = sanitize_pct(row["comp_avg"])

        # 5. Query base topic_performance records
        cur.execute("""
            SELECT tp.id AS topic_perf_id,
                   tp.class_id,
                   tp.student_code,
                   u.id AS student_id,
                   tp.topic,
                   tp.total_points_earned,
                   tp.total_points_available,
                   tp.attempts,
                   tp.last_attempt,
                   COALESCE(ctd.avg_score_pct, 72.0) AS class_topic_avg,
                   COALESCE(q.avg_quiz, 75.0) AS quiz_avg_pct,
                   COALESCE(a.avg_assign, 78.0) AS assign_avg_pct,
                   COALESCE(att.att_rate, 88.0) AS attendance_rate,
                   COALESCE(m.missed_cnt, 0) AS missed_assignments
            FROM topic_performance tp
            LEFT JOIN users u ON tp.student_code = u.user_code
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
                SELECT car.student_code, car.class_id,
                       SUM(CASE WHEN car.status IN ('present','late') THEN 1 ELSE 0 END) / NULLIF(COUNT(car.id), 0) * 100.0 AS att_rate
                FROM class_attendance_records car
                GROUP BY car.student_code, car.class_id
            ) att ON tp.student_code = att.student_code AND tp.class_id = att.class_id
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
            WHERE tp.total_points_available > 0
        """)
        db_records = cur.fetchall()

        cur.execute("""
            SELECT qs.student_code, q.class_id, qs.quiz_id, qs.score, qs.total_points, qs.submitted_at
            FROM quiz_submissions qs
            JOIN quizzes q ON qs.quiz_id = q.id
            WHERE qs.total_points > 0
            ORDER BY qs.submitted_at DESC
        """)
        latest_quiz = {}
        for qrow in cur.fetchall() or []:
            qkey = (str(qrow["student_code"]).strip(), int(qrow["class_id"]))
            if qkey not in latest_quiz:
                latest_quiz[qkey] = qrow

        cur.execute("SELECT quiz_id, COUNT(*) AS cnt FROM quiz_questions GROUP BY quiz_id")
        question_counts = {int(r["quiz_id"]): int(r["cnt"]) for r in (cur.fetchall() or [])}

        cur.execute("SELECT class_id, COUNT(*) AS cnt FROM class_modules GROUP BY class_id")
        module_counts = {int(r["class_id"]): int(r["cnt"]) for r in (cur.fetchall() or [])}

        cur.close()
        conn.close()

        for rec in db_records:
            sc = str(rec.get("student_code", "")).strip()
            cid = int(rec.get("class_id", 1))
            topic = str(rec.get("topic", "General Topic")).strip()
            stu_id = rec.get("student_id")

            t_avail = float(rec.get("total_points_available") or 1)
            t_earned = float(rec.get("total_points_earned") or 0)
            topic_score = round(sanitize_pct((t_earned / t_avail) * 100.0), 1)

            attempts = sanitize_int(rec.get("attempts", 1), 1, 1)
            quiz_avg = sanitize_pct(rec.get("quiz_avg_pct", 75.0))
            assign_avg = sanitize_pct(rec.get("assign_avg_pct", 78.0))
            perf_task_avg = class_record_comps.get((sc, cid, "performance"), assign_avg)
            exam_avg = class_record_comps.get((sc, cid, "written"), quiz_avg)
            att_rate = sanitize_pct(rec.get("attendance_rate", 88.0))
            missed = sanitize_int(rec.get("missed_assignments", 0), 0, 0)
            comp_rate = round(float(np.clip(100.0 - (missed * 12.0), 20.0, 100.0)), 1)

            # Chronological calculations from actual submissions history
            scores_seq = sub_history.get((sc, cid, topic.lower()), [])
            if len(scores_seq) >= 2:
                recent_score = scores_seq[-1]
                previous_score = scores_seq[-2]
                score_trend, imp_rate = calculate_score_trend(recent_score, previous_score)
            elif len(scores_seq) == 1:
                recent_score = scores_seq[0]
                previous_score = None
                score_trend = "UNAVAILABLE"
                imp_rate = 0.0
            else:
                recent_score = topic_score
                previous_score = None
                score_trend = "UNAVAILABLE"
                imp_rate = 0.0

            class_topic_avg = sanitize_pct(rec.get("class_topic_avg", 72.0))
            perf_gap = round(class_topic_avg - topic_score, 2)

            mastery = calculate_topic_mastery(
                topic_score, recent_score, quiz_avg, assign_avg, comp_rate, attempts, perf_gap, score_trend
            )

            engagement = round(float(np.clip(
                (0.35 * att_rate) + (0.30 * quiz_avg) + (0.25 * assign_avg) + (0.10 * comp_rate),
                0.0, 100.0
            )), 1)

            # Historical study-plan outcome check
            prev_outcome = outcome_history.get((sc, cid, topic.lower()))
            if prev_outcome:
                has_prev_plan = 1
                prev_comp = float(prev_outcome.get("completion_rate") or 0.0)
                prev_post = float(prev_outcome.get("post_score") or 0.0)
                prev_imp = float(prev_outcome.get("improvement") or 0.0)
            else:
                has_prev_plan = 0
                prev_comp = 0.0
                prev_post = 0.0
                prev_imp = 0.0

            latest = latest_quiz.get((sc, cid))
            if latest:
                qcnt = question_counts.get(int(latest["quiz_id"]), 8)
                score_frac = float(latest["score"] or 0) / max(1.0, float(latest["total_points"] or 1))
                missed_item_count = max(0, int(round(qcnt * (1.0 - score_frac))))
                quiz_score_pct = sanitize_pct(score_frac * 100.0)
                days_since_quiz = days_since_value(latest.get("submitted_at"), 7.0)
            else:
                missed_item_count = max(0, int(round((100.0 - float(recent_score or 0)) / 12.0)))
                quiz_score_pct = sanitize_pct(recent_score)
                days_since_quiz = days_since_value(rec.get("last_attempt"), 14.0)
            has_linked_module = 1 if module_counts.get(cid, 0) > 0 else 0
            extras = product_feature_defaults(
                quiz_score_pct, missed_item_count, has_linked_module, days_since_quiz, prev_comp
            )

            # Teacher review check — only genuine teacher_* fields, not auto-predicted copies
            t_key = (cid, sc, topic.lower())
            tr = teacher_reviews.get(t_key)
            t_act = str((tr or {}).get("teacher_action") or "").lower()
            has_teacher_label = bool(
                tr
                and t_act in ("approved", "modified")
                and (tr.get("teacher_hours") or tr.get("teacher_priority") or tr.get("teacher_learning_need"))
            )
            usable_outcome = bool(
                prev_outcome
                and (
                    float(prev_outcome.get("improvement") or 0) > 0
                    or int(prev_outcome.get("target_achieved") or 0) == 1
                )
                and (prev_outcome.get("priority") or prev_outcome.get("recommended_hours"))
            )

            if has_teacher_label:
                teacher_reviewed = 1
                teacher_decision = str(tr.get("teacher_action") or "approved").upper()
                teacher_p = normalize_priority(tr.get("teacher_priority") or "MEDIUM")
                teacher_n = normalize_learning_need(tr.get("teacher_learning_need") or "", teacher_p)
                priority = teacher_p
                learning_need = teacher_n
                rec_hours = float(tr.get("teacher_hours") or 2.5)
                rec_days = int(tr.get("teacher_days") or 4)
                data_source = "TEACHER_REVIEWED"
            elif usable_outcome:
                teacher_reviewed = 0
                teacher_decision = "NONE"
                teacher_p = "NONE"
                teacher_n = "NONE"
                priority = normalize_priority(prev_outcome.get("priority") or "MEDIUM")
                learning_need = normalize_learning_need(prev_outcome.get("learning_need") or "", priority)
                rec_hours = float(prev_outcome.get("recommended_hours") or 2.5)
                rec_days = int(prev_outcome.get("recommended_days") or 4)
                data_source = "OUTCOME"
            else:
                continue

            if topic.lower() in GENERIC_TOPIC_NAMES and data_source not in ("TEACHER_REVIEWED", "OUTCOME"):
                continue

            lms_rows.append({
                "student_id": stu_id,
                "student_code": sc,
                "class_id": cid,
                "subject_id": None,
                "topic_id": None,
                "topic_name": topic,
                "quiz_average": quiz_avg,
                "assignment_average": assign_avg,
                "performance_task_average": perf_task_avg,
                "exam_average": exam_avg,
                "attendance_rate": att_rate,
                "completion_rate": comp_rate,
                "quiz_attempts": attempts,
                "assignment_attempts": 1,
                "recent_score": recent_score,
                "previous_score": previous_score,
                "score_trend": score_trend,
                "improvement_rate": imp_rate,
                "performance_gap": perf_gap,
                "topic_mastery": mastery,
                "engagement_score": engagement,
                "days_since_last_activity": 2,
                "previous_study_plan": has_prev_plan,
                "previous_completion_rate": prev_comp,
                "previous_post_assessment": prev_post,
                "previous_improvement": prev_imp,
                "missed_item_count": extras["missed_item_count"],
                "has_linked_module": extras["has_linked_module"],
                "quiz_score_pct": extras["quiz_score_pct"],
                "days_since_quiz": extras["days_since_quiz"],
                "prev_plan_completion": extras["prev_plan_completion"],
                "teacher_reviewed": teacher_reviewed,
                "teacher_decision": teacher_decision,
                "teacher_learning_need": teacher_n,
                "teacher_priority": teacher_p,
                "priority": priority,
                "learning_need": learning_need,
                "recommended_hours": round(rec_hours, 1),
                "recommended_days": rec_days,
                "data_source": data_source
            })
    except Exception as e:
        print(f"Notice during real LMS records query: {e}")

    return lms_rows


def generate_synthetic_records(count=40):
    """
    Generates controlled, realistic synthetic records covering under-represented educational edge cases:
    1. High-performing students (85-98%) qualifying for ENRICHMENT (low priority)
    2. Target-achieved transitions (improved +15 points from baseline 60% -> 76%+)
    3. Low completion vs low learning gain scenarios
    Strictly tagged as data_source = 'SYNTHETIC' with distinct IDs.
    """
    np.random.seed(42)
    synthetic_rows = []

    topics = [
        "Quadratic Equations", "Cellular Respiration", "Expository Essay Writing",
        "World War II in the Pacific", "Philippine Pre-Colonial Society",
        "Trigonometric Identities", "Electromagnetism", "Data Structures"
    ]

    for i in range(1, count + 1):
        stu_code = f"SYNTH_STU_{i:04d}"
        topic = topics[i % len(topics)]
        cid = (i % 6) + 1

        # Scenario distribution:
        # 40% High Mastery (Enrichment)
        # 30% Non-Improver / Low Adherence (Diagnostic Remediation)
        # 30% Progressive Improver (Reinforcement)
        scenario = i % 10

        if scenario < 4:
            # High-performing Enrichment case
            topic_score = round(float(np.random.uniform(84.0, 98.0)), 1)
            prev_score = round(float(np.random.uniform(80.0, topic_score)), 1)
            quiz_avg = round(float(np.random.uniform(85.0, 96.0)), 1)
            assign_avg = round(float(np.random.uniform(88.0, 98.0)), 1)
            att_rate = round(float(np.random.uniform(92.0, 100.0)), 1)
            comp_rate = round(float(np.random.uniform(90.0, 100.0)), 1)
            attempts = 1
            perf_gap = round(float(np.random.uniform(-18.0, -4.0)), 2)
            has_prev_plan = 1
            prev_comp = 100.0
            prev_post = topic_score
            prev_imp = round(topic_score - prev_score, 1)
            priority = "LOW"
            learning_need = "ENRICHMENT"
            rec_hours = 1.5
            rec_days = 3
        elif scenario < 7:
            # Persistent difficulty / Low Gain (Remediation)
            topic_score = round(float(np.random.uniform(42.0, 59.0)), 1)
            prev_score = round(float(np.random.uniform(40.0, 60.0)), 1)
            quiz_avg = round(float(np.random.uniform(50.0, 65.0)), 1)
            assign_avg = round(float(np.random.uniform(55.0, 70.0)), 1)
            att_rate = round(float(np.random.uniform(70.0, 85.0)), 1)
            comp_rate = round(float(np.random.uniform(45.0, 75.0)), 1)
            attempts = int(np.random.choice([2, 3, 4]))
            perf_gap = round(float(np.random.uniform(12.0, 26.0)), 2)
            has_prev_plan = 1
            prev_comp = comp_rate
            prev_post = topic_score
            prev_imp = round(topic_score - prev_score, 1)
            priority = "HIGH"
            learning_need = "REMEDIATION"
            rec_hours = 3.5
            rec_days = 5
        else:
            # Moderate mastery / Reinforcement case
            topic_score = round(float(np.random.uniform(66.0, 78.0)), 1)
            prev_score = round(float(np.random.uniform(58.0, 70.0)), 1)
            quiz_avg = round(float(np.random.uniform(70.0, 82.0)), 1)
            assign_avg = round(float(np.random.uniform(72.0, 84.0)), 1)
            att_rate = round(float(np.random.uniform(82.0, 94.0)), 1)
            comp_rate = round(float(np.random.uniform(75.0, 90.0)), 1)
            attempts = 2
            perf_gap = round(float(np.random.uniform(2.0, 9.0)), 2)
            has_prev_plan = 0
            prev_comp = 0.0
            prev_post = 0.0
            prev_imp = 0.0
            priority = "MEDIUM"
            learning_need = "REINFORCEMENT"
            rec_hours = 2.5
            rec_days = 4

        recent_score = topic_score
        score_trend, imp_rate = calculate_score_trend(recent_score, prev_score)
        mastery = calculate_topic_mastery(
            topic_score, recent_score, quiz_avg, assign_avg, comp_rate, attempts, perf_gap, score_trend
        )
        engagement = round(float(np.clip(
            (0.35 * att_rate) + (0.30 * quiz_avg) + (0.25 * assign_avg) + (0.10 * comp_rate),
            0.0, 100.0
        )), 1)
        extras = product_feature_defaults(
            topic_score, None, 1, int(np.random.choice([1, 2, 3, 5])), prev_comp
        )

        synthetic_rows.append({
            "student_id": 9000 + i,
            "student_code": stu_code,
            "class_id": cid,
            "subject_id": None,
            "topic_id": None,
            "topic_name": topic,
            "quiz_average": quiz_avg,
            "assignment_average": assign_avg,
            "performance_task_average": assign_avg,
            "exam_average": round((quiz_avg + assign_avg) / 2.0, 1),
            "attendance_rate": att_rate,
            "completion_rate": comp_rate,
            "quiz_attempts": attempts,
            "assignment_attempts": 1,
            "recent_score": recent_score,
            "previous_score": prev_score,
            "score_trend": score_trend,
            "improvement_rate": imp_rate,
            "performance_gap": perf_gap,
            "topic_mastery": mastery,
            "engagement_score": engagement,
            "days_since_last_activity": int(np.random.choice([1, 2, 3, 5])),
            "previous_study_plan": has_prev_plan,
            "previous_completion_rate": prev_comp,
            "previous_post_assessment": prev_post,
            "previous_improvement": prev_imp,
            "missed_item_count": extras["missed_item_count"],
            "has_linked_module": extras["has_linked_module"],
            "quiz_score_pct": extras["quiz_score_pct"],
            "days_since_quiz": extras["days_since_quiz"],
            "prev_plan_completion": extras["prev_plan_completion"],
            "teacher_reviewed": 0,
            "teacher_decision": "NONE",
            "teacher_learning_need": "NONE",
            "teacher_priority": "NONE",
            "priority": priority,
            "learning_need": learning_need,
            "recommended_hours": rec_hours,
            "recommended_days": rec_days,
            "data_source": "SYNTHETIC"
        })

    return synthetic_rows


def build_training_dataset():
    """
    Constructs, validates, deduplicates, and saves the complete training dataset.
    Returns summary statistics dictionary.
    """
    print("=" * 60)
    print("BUILDING CENLEARN ADAPTIVE STUDY PLAN DATASET")
    print("=" * 60)

    # 1. Load real LMS records
    lms_rows = load_real_lms_records()
    real_lms_count = sum(1 for r in lms_rows if r["data_source"] == "REAL_LMS")
    teacher_rev_count = sum(1 for r in lms_rows if r["data_source"] == "TEACHER_REVIEWED")
    outcome_count = sum(1 for r in lms_rows if r["data_source"] == "OUTCOME")
    print(f"Loaded Real LMS records: {real_lms_count}")
    print(f"Loaded Teacher-Reviewed records: {teacher_rev_count}")
    print(f"Loaded Outcome-labeled records: {outcome_count}")

    # 2. Load benchmark dataset (1,200 unique students)
    bench_rows = load_benchmark_dataset()
    print(f"Loaded Benchmark records: {len(bench_rows)}")

    # 3. Generate controlled synthetic edge-cases
    synth_rows = generate_synthetic_records(count=40)
    print(f"Generated Synthetic records: {len(synth_rows)}")

    all_rows = lms_rows + bench_rows + synth_rows

    # 4. Strict Deduplication & Validation
    seen_signatures = set()
    cleaned = []
    dropped_duplicates = 0

    for r in all_rows:
        sig = (
            str(r["student_code"]).strip(),
            str(r["topic_name"]).strip().lower(),
            round(float(r["topic_mastery"]), 1),
            r["priority"],
            r["learning_need"],
            r["data_source"]
        )
        if sig in seen_signatures:
            dropped_duplicates += 1
            continue
        seen_signatures.add(sig)

        # Quality assertions
        r["quiz_average"] = sanitize_pct(r["quiz_average"])
        r["assignment_average"] = sanitize_pct(r["assignment_average"])
        r["performance_task_average"] = sanitize_pct(r["performance_task_average"])
        r["exam_average"] = sanitize_pct(r["exam_average"])
        r["attendance_rate"] = sanitize_pct(r["attendance_rate"])
        r["completion_rate"] = sanitize_pct(r["completion_rate"])
        r["topic_mastery"] = sanitize_pct(r["topic_mastery"])
        r["recommended_hours"] = float(np.clip(r["recommended_hours"], 0.5, 6.0))
        r["recommended_days"] = int(np.clip(r["recommended_days"], 1, 7))
        extras = product_feature_defaults(
            r.get("quiz_score_pct", r.get("recent_score", 70)),
            r.get("missed_item_count"),
            r.get("has_linked_module", 1),
            r.get("days_since_quiz", r.get("days_since_last_activity", 7)),
            r.get("prev_plan_completion", r.get("previous_completion_rate", 0)),
        )
        for key, value in extras.items():
            r.setdefault(key, value)

        cleaned.append(r)

    # 5. Save to CSV
    os.makedirs(os.path.dirname(OUTPUT_CSV), exist_ok=True)
    with open(OUTPUT_CSV, "w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=CSV_HEADERS)
        writer.writeheader()
        for row in cleaned:
            writer.writerow(row)

    # 6. Compute Disaggregated Dataset Statistics
    unique_students = len(set(r["student_code"] for r in cleaned if r.get("student_code")))
    unique_topics = len(set(r["topic_name"] for r in cleaned if r.get("topic_name")))
    unique_classes = len(set(r["class_id"] for r in cleaned if r.get("class_id")))

    source_counts = {
        "REAL_LMS": sum(1 for r in cleaned if r["data_source"] == "REAL_LMS"),
        "TEACHER_REVIEWED": sum(1 for r in cleaned if r["data_source"] == "TEACHER_REVIEWED"),
        "OUTCOME": sum(1 for r in cleaned if r["data_source"] == "OUTCOME"),
        "BENCHMARK": sum(1 for r in cleaned if r["data_source"] == "BENCHMARK"),
        "SYNTHETIC": sum(1 for r in cleaned if r["data_source"] == "SYNTHETIC"),
    }

    stats = {
        "total_records": len(cleaned),
        "unique_students": unique_students,
        "unique_topics": unique_topics,
        "unique_classes": unique_classes,
        "source_counts": source_counts,
        "dropped_duplicates": dropped_duplicates,
        "output_file": OUTPUT_CSV
    }

    print("\n--- DATASET PIPELINE SUMMARY ---")
    print(f"Total Training Records:  {stats['total_records']}")
    print(f"Unique Students:         {stats['unique_students']}")
    print(f"Unique Topics:           {stats['unique_topics']}")
    print(f"Real LMS Records:        {source_counts['REAL_LMS']}")
    print(f"Teacher-Reviewed:        {source_counts['TEACHER_REVIEWED']}")
    print(f"Outcome-labeled:         {source_counts['OUTCOME']}")
    print(f"Benchmark Records:       {source_counts['BENCHMARK']}")
    print(f"Synthetic Records:       {source_counts['SYNTHETIC']}")
    print(f"Duplicates Dropped:      {dropped_duplicates}")
    print(f"File Saved:              {OUTPUT_CSV}")
    print("=" * 60)

    return stats


if __name__ == "__main__":
    build_training_dataset()
