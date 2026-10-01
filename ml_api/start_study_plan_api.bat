@echo off
cd /d "%~dp0"
echo Starting CenLearn study-plan API on http://127.0.0.1:5001
echo Keep this window open while using XAMPP / student study plans.
python app.py
if errorlevel 1 (
  echo.
  echo If Python was not found, try: py app.py
  pause
)
