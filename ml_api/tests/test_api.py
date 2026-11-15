"""
CenLearn ML API Automated Test Suite
====================================
Tests security, data accuracy, input validation, percentage scaling,
essay grading, face attention telemetry, model reliability, and API compatibility.
"""

import os
import sys
import json
import base64
import unittest
from datetime import datetime
from unittest.mock import patch, MagicMock

# Add ml_api directory to path
sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))

import app as ml_app
import config
from app import (
    app,
    normalize_ratio_feature,
    normalize_pct_100_feature,
    _stem_word,
    _query_student_lms_metrics,
    _clean_tokens,
    load_model
)


class CenLearnApiTestCase(unittest.TestCase):

    def setUp(self):
        self.app = app
        self.client = self.app.test_client()
        self.app.config["TESTING"] = True
        ml_app._rate_limit_records.clear()

    # ──────────────────────────────────────────────────────────────────────────
    # 1. Valid and Invalid Prediction Inputs
    # ──────────────────────────────────────────────────────────────────────────

    def test_01_predict_valid_inputs(self):
        """Test /predict with standard valid inputs."""
        payload = {
            "quiz_avg_pct": 0.85,
            "assign_avg_pct": 0.90,
            "missed_count": 0,
            "attend_rate": 0.95,
            "late_rate": 0.05
        }
        res = self.client.post("/predict", json=payload)
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertTrue(data.get("model_active"))
        self.assertIn("ml_level", data)
        self.assertIn("ml_score", data)
        self.assertIn("ml_confidence", data)
        self.assertIn("probabilities", data)

    def test_02_predict_invalid_inputs(self):
        """Test /predict rejects malformed, non-numeric, or out-of-range values."""
        # Malformed non-dict body
        res = self.client.post("/predict", data="invalid non json", content_type="application/json")
        self.assertEqual(res.status_code, 400)

        # Non-numeric feature value
        res = self.client.post("/predict", json={"quiz_avg_pct": "not_a_number"})
        self.assertEqual(res.status_code, 400)
        self.assertIn("error", res.get_json())

        # Negative out-of-bounds percentage
        res = self.client.post("/predict", json={"quiz_avg_pct": -0.5})
        self.assertEqual(res.status_code, 400)

        # Exceeding 100% boundary
        res = self.client.post("/predict", json={"quiz_avg_pct": 150.0})
        self.assertEqual(res.status_code, 400)

    # ──────────────────────────────────────────────────────────────────────────
    # 2. Both Supported Percentage Formats (0-1 vs 0-100)
    # ──────────────────────────────────────────────────────────────────────────

    def test_03_percentage_normalization_helpers(self):
        """Test feature normalization handles both 0.0-1.0 and 0.0-100.0 scales."""
        # Ratio scale (0.0 - 1.0) for risk model
        self.assertAlmostEqual(normalize_ratio_feature(0.72), 0.72)
        self.assertAlmostEqual(normalize_ratio_feature(72.0), 0.72)
        self.assertAlmostEqual(normalize_ratio_feature(100.0), 1.0)
        self.assertAlmostEqual(normalize_ratio_feature(0.0), 0.0)
        self.assertAlmostEqual(normalize_ratio_feature(1.0), 1.0)

        # 100 scale (0.0 - 100.0) for study plan model
        self.assertAlmostEqual(normalize_pct_100_feature(75.0), 75.0)
        self.assertAlmostEqual(normalize_pct_100_feature(0.75), 75.0)
        self.assertAlmostEqual(normalize_pct_100_feature(0.0), 0.0)
        self.assertAlmostEqual(normalize_pct_100_feature(100.0), 100.0)

        # Rejection of invalid ranges
        with self.assertRaises(ValueError):
            normalize_ratio_feature(-5.0)
        with self.assertRaises(ValueError):
            normalize_ratio_feature(105.0)

    def test_04_predict_both_percentage_scales(self):
        """Test /predict produces equivalent predictions whether scale is 0.72 or 72.0."""
        res_ratio = self.client.post("/predict", json={
            "quiz_avg_pct": 0.80, "assign_avg_pct": 0.85, "attend_rate": 0.90, "missed_count": 0, "late_rate": 0.0
        })
        res_pct100 = self.client.post("/predict", json={
            "quiz_avg_pct": 80.0, "assign_avg_pct": 85.0, "attend_rate": 90.0, "missed_count": 0, "late_rate": 0.0
        })
        self.assertEqual(res_ratio.status_code, 200)
        self.assertEqual(res_pct100.status_code, 200)
        self.assertEqual(res_ratio.get_json()["ml_level"], res_pct100.get_json()["ml_level"])
        self.assertEqual(res_ratio.get_json()["ml_score"], res_pct100.get_json()["ml_score"])

    # ──────────────────────────────────────────────────────────────────────────
    # 3. Missing Student Records and Database Failures
    # ──────────────────────────────────────────────────────────────────────────

    def test_05_study_plan_invalid_student_or_not_enrolled(self):
        """Test /study_plan returns 404 or 400 when student is not enrolled or missing."""
        # Missing required fields
        res = self.client.post("/study_plan", json={})
        self.assertEqual(res.status_code, 400)

        # Mock database returning not enrolled (enrolled check returns None)
        mock_conn = MagicMock()
        mock_cur = MagicMock()
        mock_conn.cursor.return_value = mock_cur
        mock_cur.fetchone.return_value = None
        with patch("mysql.connector.connect", return_value=mock_conn):
            res = self.client.post("/study_plan", json={"student_class_id": 999999, "student_code": "NON_EXISTENT_999"})
            self.assertEqual(res.status_code, 404)
            data = res.get_json()
            self.assertFalse(data.get("success"))
            self.assertIn("error", data)

    def test_06_database_failure_returns_service_error_not_fake_data(self):
        """Test database connectivity errors return 503 instead of silent 75/78/88 defaults."""
        with patch("mysql.connector.connect", side_effect=Exception("Database connection refused")):
            metrics = _query_student_lms_metrics(class_id=1, student_code="TEST_STU")
            self.assertTrue(metrics.get("db_error"))
            self.assertIsNone(metrics.get("quiz_avg_pct"))
            self.assertIsNone(metrics.get("assign_avg_pct"))
            self.assertIsNone(metrics.get("attendance_rate"))

            res = self.client.post("/study_plan", json={"student_class_id": 1, "student_code": "TEST_STU"})
            self.assertEqual(res.status_code, 503)
            data = res.get_json()
            self.assertFalse(data.get("success"))
            self.assertTrue(data.get("db_error"))

    def test_07_distinguish_genuine_zero_from_missing_data(self):
        """Test that real 0 score is preserved and distinguished from None (missing records)."""
        mock_conn = MagicMock()
        mock_cur = MagicMock()
        mock_conn.cursor.return_value = mock_cur

        # Mock enrollment check -> enrolled, then class meta, then metrics
        mock_cur.fetchone.side_effect = [
            {"1": 1},                     # 0. class_members check
            {"class_name": "Database Systems", "subject": "DBMS", "program_code": "BSIT"}, # Class meta
            {"q_avg": 0.0},               # 5. quiz average = 0.0 (genuine 0)
            None,                         # 6. assignment average = None (missing)
            {"missed": 0},                # 8. missed count
            {"att_rate": 0.0, "total_sessions": 3}, # 9. attendance = 0.0 (present 0 sessions)
            None,                         # 10. prev_outcome
            None                          # 11. teacher_review
        ]
        mock_cur.fetchall.side_effect = [
            [], # 1. modules
            [], # 2. quizzes
            [], # 3. topic_performance
            [], # 4. quiz_history
            []  # 7. class_record_scores
        ]

        with patch("mysql.connector.connect", return_value=mock_conn):
            metrics = _query_student_lms_metrics(class_id=1, student_code="ZERO_STUDENT")
            self.assertEqual(metrics["quiz_avg_pct"], 0.0) # Genuine 0.0
            self.assertIsNone(metrics["assign_avg_pct"])   # Genuine missing (None, not 78.0!)
            self.assertEqual(metrics["attendance_rate"], 0.0) # Genuine 0.0 attendance

    # ──────────────────────────────────────────────────────────────────────────
    # 4. Duplicate Quiz Submissions & Aggregation Accuracy
    # ──────────────────────────────────────────────────────────────────────────

    def test_08_duplicate_quiz_submission_deduplication(self):
        """Test query 4 does not duplicate quiz submission attempts when multiple questions exist."""
        mock_conn = MagicMock()
        mock_cur = MagicMock()
        mock_conn.cursor.return_value = mock_cur

        # Mock enrollment
        mock_cur.fetchone.side_effect = [
            {"1": 1}, None, None, None, None, None, None
        ]
        # Chronological submissions: 2 unique submissions
        mock_cur.fetchall.side_effect = [
            [], [], [],
            [
                {"submission_id": 101, "quiz_id": 1, "score_pct": 70.0, "topic": "Math", "submitted_at": "2026-01-01"},
                {"submission_id": 102, "quiz_id": 2, "score_pct": 80.0, "topic": "Math", "submitted_at": "2026-01-02"},
            ],
            []
        ]

        with patch("mysql.connector.connect", return_value=mock_conn):
            metrics = _query_student_lms_metrics(class_id=1, student_code="STU_DEDUP")
            # Verify query 4 executed with qs.id and no duplicated cross-product join
            executed_sqls = [c[0][0] for c in mock_cur.execute.call_args_list]
            self.assertTrue(any("SELECT qs.id AS submission_id" in s for s in executed_sqls))
            self.assertFalse(any("LEFT JOIN quiz_questions qq ON q.id = qq.quiz_id" in s for s in executed_sqls))

    # ──────────────────────────────────────────────────────────────────────────
    # 5. Unauthorized Requests to Protected Endpoints
    # ──────────────────────────────────────────────────────────────────────────

    def test_09_api_key_authentication(self):
        """Test endpoints enforce ML_API_SECRET when configured."""
        with patch.object(ml_app, "ML_API_SECRET", "super_secret_test_key_123"):
            # Unauthenticated request
            res = self.client.post("/predict", json={"quiz_avg_pct": 0.8})
            self.assertEqual(res.status_code, 401)
            self.assertIn("Unauthorized", res.get_json()["error"])

            # Wrong token
            res = self.client.post("/predict", json={"quiz_avg_pct": 0.8}, headers={"X-API-Key": "wrong_token"})
            self.assertEqual(res.status_code, 401)

            # Valid token via X-API-Key
            res = self.client.post("/predict", json={"quiz_avg_pct": 0.8}, headers={"X-API-Key": "super_secret_test_key_123"})
            self.assertEqual(res.status_code, 200)

            # Valid token via Authorization Bearer
            res = self.client.post("/predict", json={"quiz_avg_pct": 0.8}, headers={"Authorization": "Bearer super_secret_test_key_123"})
            self.assertEqual(res.status_code, 200)

    # ──────────────────────────────────────────────────────────────────────────
    # 6. Unauthorized Retraining Attempts
    # ──────────────────────────────────────────────────────────────────────────

    def test_10_unauthorized_retraining_rejected(self):
        """Test /retrain and /retrain_study_plan reject unauthenticated calls."""
        with patch.object(ml_app, "ML_ADMIN_KEY", "admin_secret_456"):
            # No credentials
            res = self.client.post("/retrain")
            self.assertEqual(res.status_code, 401)

            # Wrong admin key
            res = self.client.post("/retrain", headers={"X-Admin-Key": "invalid_admin_key"})
            self.assertEqual(res.status_code, 401)

            res = self.client.post("/retrain_study_plan", headers={"X-Admin-Key": "invalid_admin_key"})
            self.assertEqual(res.status_code, 401)

    # ──────────────────────────────────────────────────────────────────────────
    # 7. Invalid & Corrupt Model Artifacts
    # ──────────────────────────────────────────────────────────────────────────

    def test_11_corrupt_model_artifact_handling(self):
        """Test load_model safely handles corrupted model files without crashing."""
        with patch("joblib.load", side_effect=Exception("Corrupted pickle stream")):
            with patch("os.path.exists", return_value=True):
                # Should log error and not crash
                load_model()
                # Server remains operational
                res = self.client.get("/health")
                self.assertEqual(res.status_code, 200)

    # ──────────────────────────────────────────────────────────────────────────
    # 8. Retraining Preserves Working Model & Concurrency Lock
    # ──────────────────────────────────────────────────────────────────────────

    def test_12_concurrent_retraining_prevented(self):
        """Test concurrent retraining requests are blocked with 409 Conflict."""
        with patch.object(ml_app, "ML_ADMIN_KEY", "test_admin_key"):
            # Acquire the lock manually to simulate an active retraining run
            acquired = ml_app._retrain_lock.acquire(blocking=False)
            self.assertTrue(acquired)
            try:
                res = self.client.post("/retrain", headers={"X-Admin-Key": "test_admin_key"})
                self.assertEqual(res.status_code, 409)
                self.assertIn("already running", res.get_json()["message"])
            finally:
                ml_app._retrain_lock.release()

    # ──────────────────────────────────────────────────────────────────────────
    # 9. Essay Grading: Blank, Paraphrased, Keyword-Stuffed Answers
    # ──────────────────────────────────────────────────────────────────────────

    def test_13_essay_grading_blank_and_short_submissions(self):
        """Test /grade_essay properly handles blank and overly short submissions."""
        # Blank submission
        res = self.client.post("/grade_essay", json={"student_answer": "   ", "essay_question": "Explain photosynthesis."})
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertEqual(data["suggested_score"], 0.0)
        self.assertEqual(data["confidence"], 1.0)
        self.assertTrue(data["is_provisional"])

        # Very short submission (< 3 words)
        res = self.client.post("/grade_essay", json={"student_answer": "Plant sun.", "essay_question": "Explain photosynthesis."})
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertEqual(data["suggested_score"], 0.0)
        self.assertTrue(data["requires_teacher_review"])

    def test_14_essay_grading_keyword_stuffing_defense(self):
        """Test /grade_essay detects repetitive keyword stuffing and applies penalties."""
        stuffed_answer = "chlorophyll chlorophyll sunlight sunlight sunlight water carbon dioxide plant plant plant energy energy glucose"
        res = self.client.post("/grade_essay", json={
            "student_answer": stuffed_answer,
            "essay_question": "Explain the biochemical process of photosynthesis in green plants.",
            "required_concepts": [{"concept": "chlorophyll absorbs sunlight", "points": 5.0}],
            "maximum_score": 10.0
        })
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertTrue(data["keyword_stuffing_detected"])
        self.assertTrue(data["requires_teacher_review"])
        self.assertLessEqual(data["suggested_score"], 2.0)

    def test_15_essay_grading_paraphrasing_and_confidence(self):
        """Test /grade_essay rewards legitimate conceptual explanations with calculated confidence."""
        good_answer = (
            "Photosynthesis is the fundamental biological process where green plants absorb solar energy "
            "using chlorophyll molecules. They convert water and atmospheric carbon dioxide into organic glucose, "
            "simultaneously generating vital oxygen gas as an essential metabolic byproduct for terrestrial life."
        )
        res = self.client.post("/grade_essay", json={
            "student_answer": good_answer,
            "essay_question": "Explain photosynthesis.",
            "required_concepts": [
                {"concept": "absorption of solar energy by chlorophyll", "points": 5.0},
                {"concept": "conversion of water and carbon dioxide into glucose", "points": 5.0}
            ],
            "maximum_score": 10.0
        })
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertGreaterEqual(data["suggested_score"], 7.0)
        self.assertGreater(data["confidence"], 0.50)
        self.assertNotEqual(data["confidence"], 0.95) # Not a fake hardcoded 0.95!
        self.assertTrue(data["is_provisional"])

    # ──────────────────────────────────────────────────────────────────────────
    # 10. Quiz Generation Validation
    # ──────────────────────────────────────────────────────────────────────────

    def test_16_generate_quiz_validation(self):
        """Test /generate_quiz requires sufficient module text and tags teacher review."""
        # Short module text rejected
        res = self.client.post("/generate_quiz", json={"module_text": "Too short text."})
        self.assertEqual(res.status_code, 400)

        # Valid module text
        module_text = (
            "Machine Learning is defined as the scientific study of algorithms and statistical models. "
            "Categories of machine learning include supervised learning, unsupervised learning, and reinforcement learning. "
            "Supervised learning algorithms build a mathematical model of a set of data that contains both the inputs and the desired outputs."
        )
        res = self.client.post("/generate_quiz", json={
            "module_text": module_text,
            "requested_types": ["multiple_choice", "true_false", "enumeration"]
        })
        self.assertEqual(res.status_code, 200)
        data = res.get_json()
        self.assertTrue(data["success"])
        self.assertTrue(data["ai_generated"])
        self.assertFalse(data["pedagogically_validated"])
        self.assertTrue(data["teacher_review_required"])
        self.assertGreater(len(data["questions"]), 0)

    # ──────────────────────────────────────────────────────────────────────────
    # 11. Face-Attention Scoring Edge Cases & Mic Logic
    # ──────────────────────────────────────────────────────────────────────────

    def test_17_face_attention_mic_logic_fixed(self):
        """Test /detect_face does not unconditionally give identical points to active and inactive mic."""
        # Generate dummy 100x100 white image base64
        dummy_base64 = base64.b64encode(b"\xff" * 500).decode("utf-8")

        res_mic_active = self.client.post("/detect_face", json={
            "image": dummy_base64, "tab_visible": True, "window_focused": True, "mic_active": True
        })
        res_mic_inactive = self.client.post("/detect_face", json={
            "image": dummy_base64, "tab_visible": True, "window_focused": True, "mic_active": False
        })
        self.assertEqual(res_mic_active.status_code, 200)
        self.assertEqual(res_mic_inactive.status_code, 200)

        score_active = res_mic_active.get_json()["score"]
        score_inactive = res_mic_inactive.get_json()["score"]

        # Active mic must have higher participation score than inactive mic!
        self.assertGreater(score_active, score_inactive)
        self.assertEqual(score_active - score_inactive, 10)

        # Telemetry signals separated
        self.assertTrue(res_mic_active.get_json()["telemetry"]["mic_active"])
        self.assertFalse(res_mic_inactive.get_json()["telemetry"]["mic_active"])
        self.assertIn("disclaimer", res_mic_active.get_json())

    # ──────────────────────────────────────────────────────────────────────────
    # 12. Existing Endpoint Response Compatibility
    # ──────────────────────────────────────────────────────────────────────────

    def test_18_endpoint_compatibility(self):
        """Test root and health endpoints retain exact expected schemas."""
        res_root = self.client.get("/")
        self.assertEqual(res_root.status_code, 200)
        self.assertEqual(res_root.get_json()["service"], "CenLearn Study Plan API")

        res_health = self.client.get("/health")
        self.assertEqual(res_health.status_code, 200)
        self.assertEqual(res_health.get_json()["status"], "ok")

        res_fb = self.client.post("/educational_feedback", json={
            "question_text": "What is Python?",
            "student_answer": "A programming language.",
            "correct_answer": "Python is a high-level programming language.",
            "is_correct": True
        })
        self.assertEqual(res_fb.status_code, 200)
        self.assertTrue(res_fb.get_json()["success"])

    # ──────────────────────────────────────────────────────────────────────────
    # 13. CHED Data Integration & Provenance Verification
    # ──────────────────────────────────────────────────────────────────────────

    def test_19_ched_dataset_import_and_provenance(self):
        """Test CHED dataset import preserves source attribution, legal basis, and licenses."""
        from ched_importer import load_ched_stats, load_ched_competencies, get_ched_macro_context

        # Verify discipline statistics
        stats = load_ched_stats()
        meta = stats["source_metadata"]
        self.assertEqual(meta["agency"], "Commission on Higher Education (CHED)")
        self.assertIn("https://legacy.ched.gov.ph", meta["source_url"])
        self.assertIn("Republic Act No. 7722", meta["license"])
        self.assertIn("it_related_discipline", stats["discipline_statistics"])
        self.assertEqual(stats["national_benchmarks"]["target_academic_proficiency_pct"], 75.0)

        # Verify curriculum competencies
        comps = load_ched_competencies()
        c_meta = comps["source_metadata"]
        self.assertIn("CMO No. 25", c_meta["legal_basis"])
        self.assertGreaterEqual(len(comps["competencies"]), 5)

        # Verify macro context reports non-student performance boundary
        context = get_ched_macro_context("Information Technology")
        self.assertIn("aggregate_context_note", context)
        self.assertEqual(context["national_passing_benchmark_pct"], 75.0)

    def test_20_ched_competency_matching_and_fallback(self):
        """Test topic to CHED competency mapping and graceful fallback for unknown topics."""
        from ched_importer import match_ched_competency

        # Match SQL Joins
        m_sql = match_ched_competency("SQL Joins and Multi-Table Queries", "Database Management Systems")
        self.assertTrue(m_sql["matched"])
        self.assertEqual(m_sql["competency_code"], "CHED-CMO25-IT-DB01")
        self.assertIn("learning_outcome", m_sql)
        self.assertGreater(len(m_sql["verified_resources"]), 0)
        self.assertIsNone(m_sql["fallback_note"])

        # Match OOP / Data Structures
        m_oop = match_ched_competency("Object Oriented Polymorphism and Stacks", "Data Structures")
        self.assertTrue(m_oop["matched"])
        self.assertEqual(m_oop["competency_code"], "CHED-CMO25-IT-PROG02")

        # Unknown / unmatched topic fallback
        m_unknown = match_ched_competency("Medieval Sculptural Aesthetics", "Art History")
        self.assertFalse(m_unknown["matched"])
        self.assertIsNone(m_unknown["competency_code"])
        self.assertIn("Fallback", m_unknown["fallback_note"])

    def test_21_ml_contribution_indicator_and_distinctions(self):
        """Test ML contribution %, model confidence, and model accuracy are clearly distinguished."""
        from app import _study_plan_bundle

        # Verify held-out benchmark accuracy is separate from runtime confidence
        self.assertIsNotNone(_study_plan_bundle)
        metrics = _study_plan_bundle.get("metrics", {})
        test_acc = metrics.get("learning_need", {}).get("accuracy")
        self.assertIsNotNone(test_acc)
        self.assertGreaterEqual(test_acc, 90.0) # Evaluated on test set

        # Mock student study plan request
        mock_conn = MagicMock()
        mock_cur = MagicMock()
        mock_conn.cursor.return_value = mock_cur

        mock_cur.fetchone.side_effect = [
            {"1": 1}, # enrollment check
            {"class_name": "Database Systems", "subject": "DBMS", "program_code": "BSIT"},
            {"q_avg": 50.0},
            {"a_avg": 60.0, "late_cnt": 0, "total_subs": 2},
            {"missed": 1},
            {"att_rate": 80.0, "total_sessions": 5},
            None, # prev_outcome
            None, # teacher_review
            # diagnose attempt:
            {
                "id": 10, "title": "SQL Quiz", "module_id": 1,
                "answers": json.dumps({"1": {"is_correct": False, "question_text": "What is an INNER JOIN?", "student_choice": "wrong", "correct_answer": "matched rows"}}),
                "score": 50.0, "total_points": 100.0, "ai_suggested_scores": None,
                "essay_scores": None, "teacher_overrides": None, "submitted_at": datetime.now(),
                "score_pct": 50.0
            }
        ]
        mock_cur.fetchall.side_effect = [
            [{"id": 1, "title": "SQL Joins Module", "topic": "SQL Joins", "filename": "sql_joins.pdf", "description": "Relational queries"}],
            [{"id": 10, "title": "SQL Quiz", "term": "Prelim"}],
            [{"topic": "SQL Joins", "total_points_earned": 50, "total_points_available": 100, "attempts": 1, "score_pct": 50.0, "class_topic_avg": 70.0, "class_topic_attempts": 5}],
            [], # quiz history
            [], # class record scores
            # quiz questions for diagnose attempt:
            [{
                "id": 1, "question_text": "What is an INNER JOIN?", "question_type": "multiple_choice",
                "options": json.dumps({"A": "matched rows", "B": "all rows"}), "options_data": None,
                "correct_answer": "matched rows", "correct_option_ids": None, "points": 10.0,
                "topic": "SQL Joins", "module_id": 1
            }],
            []  # trailing class modules / queries
        ]

        with patch("mysql.connector.connect", return_value=mock_conn):
            res = self.client.post("/study_plan", json={
                "student_class_id": 1,
                "student_code": "STUDENT_001",
                "topic": "SQL Joins"
            })
            self.assertEqual(res.status_code, 200)
            data = res.get_json()
            self.assertTrue(data.get("success"))

            # Distinct concepts:
            # A. ML Contribution Percentage (proportion of decision from ML vs rules/curriculum)
            self.assertTrue(data.get("ml_used"))
            self.assertGreaterEqual(data.get("ml_contribution_pct"), 65.0)
            self.assertIn("ml_attribution_breakdown", data)
            breakdown = data["ml_attribution_breakdown"]
            self.assertGreaterEqual(breakdown["ml_predictive_modeling_pct"], 65.0)
            self.assertGreater(breakdown["assessment_evidence_pct"], 0.0)
            self.assertGreater(breakdown["curriculum_matching_pct"], 0.0)

            # B. Model Confidence (mean probability from predict_proba)
            self.assertIsNotNone(data.get("model_confidence"))
            self.assertGreater(data.get("model_confidence"), 50.0)

            # C. Model Accuracy Benchmark (from held-out test evaluation)
            self.assertEqual(data.get("model_accuracy_benchmark"), round(float(test_acc), 1))

            # D. CHED Competency Alignment
            ched = data.get("ched_alignment")
            self.assertIsNotNone(ched)
            self.assertTrue(ched.get("matched"))
            self.assertEqual(ched.get("competency_code"), "CHED-CMO25-IT-DB01")
            self.assertTrue(data.get("resource_matched"))
            self.assertEqual(data.get("resource_source"), "ched_verified")

    def test_22_ched_api_endpoints_compatibility(self):
        """Test GET /ched_stats and POST /ched_competency endpoints."""
        res_stats = self.client.get("/ched_stats")
        self.assertEqual(res_stats.status_code, 200)
        s_data = res_stats.get_json()
        self.assertIn("source_metadata", s_data)
        self.assertIn("discipline_statistics", s_data)

        res_comp = self.client.post("/ched_competency", json={
            "topic": "Normalization and Entity Relationship Modeling",
            "subject": "Database Systems"
        })
        self.assertEqual(res_comp.status_code, 200)
        c_data = res_comp.get_json()
        self.assertTrue(c_data.get("matched"))
        self.assertEqual(c_data.get("competency_code"), "CHED-CMO25-IT-DB01")


if __name__ == "__main__":
    unittest.main()
