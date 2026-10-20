import os

# Database connection config — update these to match your XAMPP MySQL setup
# On Vercel, these will be loaded from Environment Variables.
DB_CONFIG = {
    "host":     os.environ.get("DB_HOST", "localhost"),
    "port":     int(os.environ.get("DB_PORT", 3306)),
    "user":     os.environ.get("DB_USER", "root"),
    "password": os.environ.get("DB_PASSWORD", ""),           # default XAMPP has no password
    "database": os.environ.get("DB_NAME", "cenlearn"),
}

# Flask API settings
API_HOST = os.environ.get("API_HOST", "127.0.0.1")
API_PORT = int(os.environ.get("API_PORT", 5001))

# Security & authorization
# ML_API_SECRET: Shared secret for internal service-to-service communication
ML_API_SECRET = os.environ.get("ML_API_SECRET", "")

# ML_ADMIN_KEY: Dedicated secret required for retraining endpoints
# Defaults to ML_API_SECRET if set, or empty (requires explicit header or environment variable)
ML_ADMIN_KEY = os.environ.get("ML_ADMIN_KEY", os.environ.get("ML_API_SECRET", ""))

# Request limits & protection
MAX_CONTENT_LENGTH = int(os.environ.get("MAX_CONTENT_LENGTH", 16 * 1024 * 1024))  # 16 MB max payload
RATE_LIMIT_WINDOW = int(os.environ.get("RATE_LIMIT_WINDOW", 60))                  # 60 seconds
RATE_LIMIT_MAX_REQUESTS = int(os.environ.get("RATE_LIMIT_MAX_REQUESTS", 180))     # 180 req/min for general API
RATE_LIMIT_RETRAIN_MAX = int(os.environ.get("RATE_LIMIT_RETRAIN_MAX", 5))         # 5 req/min for retraining


