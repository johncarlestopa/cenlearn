
# CenLearn — Live Deployment Guide
## Live URL: https://cenlearn.bccbsis.com/

---

## Why You Saw the 404 Error Online:
1. **Subdomain Document Root**: On Hostinger, the subdomain `cenlearn.bccbsis.com` points to `public_html/cenlearn/` (or `domains/bccbsis.com/public_html/cenlearn/`). If files were placed directly in `public_html/` instead of the subdomain folder, Hostinger will display the 404 page.
2. **Apache .htaccess RewriteBase**: Previous `.htaccess` had hardcoded `RewriteBase /cenlearn/` which is only for local XAMPP. This has now been updated to be dynamic and environment-agnostic.
3. **Clean URL Router**: `router.php`, `index.php`, and `.htaccess` must be at the root of the subdomain folder with the `system/` subfolder alongside them.

---

## Step 1 — Check Your Subdomain Folder in Hostinger
1. Log in to **Hostinger hPanel** -> **Websites** -> **Domains** -> **Subdomains**.
2. Find `cenlearn.bccbsis.com` and check its **Custom folder / Document Root**.
   - By default on Hostinger, this is: `public_html/cenlearn` (or `domains/bccbsis.com/public_html/cenlearn`).

---

## Step 2 — Upload Files via FileZilla / Hostinger File Manager
Upload the entire CenLearn project into your subdomain root folder:
- If Hostinger subdomain folder is `public_html/cenlearn/`, upload here.
- If your subdomain points to `public_html/`, upload directly inside `public_html/`.

Your server directory structure inside the subdomain root must look like:
```text
[Subdomain Document Root] (e.g. public_html/cenlearn/)
├── .htaccess             ← (Unified Apache clean URL config)
├── index.php             ← (Root entry point calling router.php)
├── router.php            ← (Dynamic clean URL dispatcher)
├── system/
│   ├── .htaccess
│   ├── index.php         ← (Landing & Login portal)
│   ├── proxy.php         ← (TechnoPal auth & login proxy)
│   ├── complete_profile.php
│   ├── save_profile.php
│   ├── set_password.php
│   ├── logout.php
│   ├── includes/
│   │   ├── conn.php      ← (Auto-detects DB & host)
│   │   ├── session.php
│   │   ├── schema_sync.php
│   │   └── db_config.php ← (Created on server with DB password)
│   ├── student/
│   ├── teacher/
│   ├── superadmin/
│   ├── shared/
│   ├── dist/
│   ├── bower_components/
│   ├── plugins/
│   └── uploads/          ← (chmod 755 writable)
```

---

## Step 3 — Create `db_config.php` on the Server
In Hostinger File Manager (or FileZilla), open `system/includes/` and create:
`system/includes/db_config.php`

Put the following content (replace `YOUR_DB_PASSWORD_HERE` with your Hostinger MySQL database password):
```php
<?php
define('DB_HOST', 'localhost');
define('DB_USER', 'u520834156_usrCenLrn');
define('DB_PASS', 'YOUR_DB_PASSWORD_HERE');
define('DB_NAME', 'u520834156_dbCenLearn26');

// ── ML / Study Plan AI Model (Python/Flask) ──────────────────────────────────
// The AI study plan model runs as a separate Flask service on port 5001.
// On shared hosting (Hostinger, cPanel) where Python/Flask cannot run,
// set ML_ENABLED to 'false'. The system will automatically use the
// rule-based study plan engine instead (schedules + recommendations still work).
//
// Options:
//   'false'  — Shared hosting (no Flask): skip all ML probes, rule-based only.
//   'auto'   — (Default) Auto-detect: probe 127.0.0.1:5001 on localhost only.
//   'true'   — Force enable (use with ML_API_URL pointing to your Flask server).
define('ML_ENABLED', 'false');

// If you deploy the Flask ML API to an external server (e.g. Render.com),
// uncomment and set these to your deployed Flask URL:
// define('ML_ENABLED', 'true');
// define('ML_API_URL',        'https://your-flask-app.onrender.com/predict');
// define('ML_API_BATCH_URL',  'https://your-flask-app.onrender.com/predict_batch');
// define('ML_STUDY_PLAN_URL', 'https://your-flask-app.onrender.com/study_plan');
// define('ML_TOPIC_URL',      'https://your-flask-app.onrender.com/topic_analytics');
```

*(Note: `conn.php` automatically falls back to these credentials if `db_config.php` is not created).*

---

## Step 4 — Import Database
1. Open phpMyAdmin on Hostinger: https://auth-db1322.hstgr.io
2. Select database: `u520834156_dbCenLearn26`
3. Click **Import** tab.
4. Upload `database/cenlearn_db.sql` from your project.
5. Click **Go / Import**.

---

## Step 5 — Set Uploads Folder Permissions
In Hostinger File Manager or FileZilla:
Right-click `system/uploads/` -> **Permissions** -> set to `755` (or `775`).

---

## Step 6 — Test Online
Visit: `https://cenlearn.bccbsis.com/`
- Test login with: `TEMP-TEACHER-001` / `teacher123`
- Or Superadmin login: `SUPERADMIN` / `superadmin123`

