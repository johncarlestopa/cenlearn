# CenLearn ML API

Python/Flask micro-service that adds a real Machine Learning layer to the
CenLearn predictive analytics engine.

## How it works

```
PHP (analytics_engine.php)
  │
  ├─ Runs rule-based scoring (SQL queries → weighted penalties)
  │
  └─ Calls Python API → POST http://127.0.0.1:5001/predict
        │
        └─ Random Forest model predicts risk level
              │
              └─ PHP blends both: final = rule(60%) + ML(40%)
```

When the Python API is **offline**, PHP silently falls back to rule-based only.
No errors, no broken pages.

---

## Setup

### 1. Install Python dependencies

```bash
cd ml_api
pip install -r requirements.txt
```

### 2. Configure database (if needed)

Edit `config.py` — default settings match a fresh XAMPP install:
```python
DB_CONFIG = {
    "host":     "localhost",
    "user":     "root",
    "password": "",           # blank for default XAMPP
    "database": "cenlearn_db",
}
```

### 3. Train the model

```bash
python train.py
```

This reads your student data from MySQL, computes features, and saves
the trained model to `model/risk_model.pkl`.

> **Note:** The model bootstraps from the rule-based scores as training labels.
> As real outcome data accumulates (pass/fail, grades), you can retrain with
> actual labels for better accuracy.

### 4. Start the API server (needed for student study-plan ML)

XAMPP only starts PHP/MySQL. The study-plan Random Forest runs in Flask on port **5001**.

**Windows / XAMPP:** double-click `ml_api/start_study_plan_api.bat`, or from a terminal:

```bash
cd ml_api
python app.py
```

The server runs at `http://127.0.0.1:5001`. Confirm with `GET http://127.0.0.1:5001/health` (`study_plan_model_loaded` should be true).

If Flask is down, students still get a quiz-based retake plan. The dashboard labels it **Rule-based schedule**.

### 5. Train the study-plan model

```bash
python study_plan_dataset_builder.py
python train_study_plan.py
```

Labels prefer teacher-reviewed hours/days/need and `study_plan_outcomes`. Score-threshold auto-labels are not used for `REAL_LMS` rows.

---

## Endpoints

| Method | Path       | Description                        |
|--------|------------|------------------------------------|
| GET    | /health             | Check if server + models are loaded |
| POST   | /predict            | Predict risk for one student        |
| POST   | /study_plan         | Student study-plan schedule (ML)    |
| POST   | /retrain            | Retrain risk model                  |
| POST   | /retrain_study_plan | Rebuild study-plan forests          |

### POST /predict — example

```json
{
  "quiz_avg_pct":   0.72,
  "assign_avg_pct": 0.65,
  "missed_count":   1,
  "attend_rate":    0.80,
  "late_rate":      0.10
}
```

Response:
```json
{
  "ml_level":      "on_track",
  "ml_label":      "On Track",
  "ml_score":      15,
  "ml_confidence": 0.87,
  "probabilities": {
    "on_track":  0.87,
    "attention": 0.10,
    "at_risk":   0.02,
    "high_risk": 0.01
  },
  "model_active": true
}
```

---

## Files

```
ml_api/
├── app.py          ← Flask API server & WSGI handler
├── train.py        ← Model training script
├── config.py       ← DB + server config
├── vercel.json     ← Vercel serverless deployment config
├── requirements.txt
├── model/
│   └── risk_model.pkl   ← generated after running train.py
└── README.md

---

## Deployment to Vercel

1. Install Vercel CLI: `npm i -g vercel`
2. Run `vercel` inside the `ml_api` directory.
3. Your API will be deployed serverlessly at `https://your-project.vercel.app`.

```
