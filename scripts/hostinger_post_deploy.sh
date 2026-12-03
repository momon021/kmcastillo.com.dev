#!/usr/bin/env bash
# ==============================================================================
# KMC ECOSYSTEM — HOSTINGER SSH POST-DEPLOY SCRIPT (v2.0)
# ------------------------------------------------------------------------------
# Usage (from Hostinger domain root containing public_html/ and scripts/):
#   bash scripts/hostinger_post_deploy.sh
#
# Optional flags:
#   --clean-queues       ALSO wipe test clients/proposals/billing/collection/ops
#                        queues (runs prod_clean_clients_and_queues.sql +
#                        prod_clean_marketing_json.php --confirm). Preserves
#                        all HRIS users, employees, master price list & settings.
#   --site-url <URL>     Base URL for HTTP smoke checks (default: https://kmcastillo.com)
#   --skip-smoke         Skip live curl HTTP smoke checks
# ==============================================================================
set -euo pipefail

CLEAN_QUEUES=0
SKIP_SMOKE=0
SITE_URL="https://kmcastillo.com"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --clean-queues)
      CLEAN_QUEUES=1
      shift
      ;;
    --skip-smoke)
      SKIP_SMOKE=1
      shift
      ;;
    --site-url)
      SITE_URL="${2:-https://kmcastillo.com}"
      shift 2
      ;;
    -h|--help)
      sed -n '2,18p' "$0"
      exit 0
      ;;
    *)
      echo "Unknown option: $1" >&2
      exit 1
      ;;
  esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
PUB_ROOT="$REPO_ROOT/public_html"
if [[ ! -d "$PUB_ROOT" ]]; then
  PUB_ROOT="$REPO_ROOT"
fi

SHARED_DIR="$PUB_ROOT/KMC_ECO_System/shared"
ENV_FILE="$SHARED_DIR/hostinger_env.json"
MKT_STORE="$SHARED_DIR/marketing_module_store.json"
OPS_ENGINE="$PUB_ROOT/KMC_ECO_System/KMC_Operations/ops_engine.php"
STAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP_DIR="$REPO_ROOT/_deploy_backups/$STAMP"

echo "============================================================"
echo "  KMC ECOSYSTEM — HOSTINGER POST-DEPLOY (v2.0)"
echo "============================================================"
echo "  Root      : $REPO_ROOT"
echo "  Public    : $PUB_ROOT"
echo "  Site URL  : $SITE_URL"
echo "  Clean Mode: $([[ $CLEAN_QUEUES -eq 1 ]] && echo 'YES (--clean-queues)' || echo 'NO (code + schema only)')"
echo ""

# ------------------------------------------------------------------------------
# [1/5] Backup live config & Marketing JSON store
# ------------------------------------------------------------------------------
echo "[1/5] Backing up live config & JSON stores -> $BACKUP_DIR ..."
mkdir -p "$BACKUP_DIR"
for f in "$ENV_FILE" "$MKT_STORE" "$SHARED_DIR/ecosystem_state.json" "$SHARED_DIR/qbo_books.json"; do
  if [[ -f "$f" ]]; then
    cp -p "$f" "$BACKUP_DIR/$(basename "$f")"
    echo "      Backed up $(basename "$f")"
  fi
done

# ------------------------------------------------------------------------------
# [2/5] Validate hostinger_env.json (UTF-8 without BOM + required keys)
# ------------------------------------------------------------------------------
echo "[2/5] Validating shared/hostinger_env.json ..."
if [[ ! -f "$ENV_FILE" ]]; then
  echo "ERROR: Missing $ENV_FILE! Restore from backup before continuing." >&2
  exit 1
fi

php -r '
$f = $argv[1];
$raw = file_get_contents($f);
if ($raw === false) { fwrite(STDERR, "ERROR: Cannot read $f\n"); exit(1); }
if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
    fwrite(STDERR, "ERROR: UTF-8 BOM detected in $f! Strip BOM so PHP json_decode() works.\n");
    exit(1);
}
$cfg = json_decode($raw, true);
if (!is_array($cfg)) {
    fwrite(STDERR, "ERROR: Invalid JSON in $f: " . json_last_error_msg() . "\n");
    exit(1);
}
$dbName = $cfg["db_name"] ?? $cfg["DB_NAME"] ?? "";
$dbUser = $cfg["db_user"] ?? $cfg["DB_USER"] ?? "";
$smtpPass = $cfg["smtp_pass"] ?? $cfg["SMTP_PASS"] ?? "";
echo "      JSON OK | db_name=" . ($dbName ?: "(empty)") . " | db_user=" . ($dbUser ?: "(empty)") . " | smtp_pass=" . ($smtpPass !== "" ? "SET" : "MISSING") . "\n";
if ($dbName === "" || $dbUser === "") {
    fwrite(STDERR, "ERROR: db_name or db_user is missing in $f\n");
    exit(1);
}
' "$ENV_FILE"

# ------------------------------------------------------------------------------
# [3/5] Run safe ops_db() schema auto-migrations
# ------------------------------------------------------------------------------
echo "[3/5] Running ops_db() schema auto-migrations ..."
if [[ ! -f "$OPS_ENGINE" ]]; then
  echo "ERROR: Missing $OPS_ENGINE" >&2
  exit 1
fi

php -r '
require_once $argv[1];
$pdo = ops_db();
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
echo "      Schema sync OK | Connected DB tables: " . count($tables) . "\n";
' "$OPS_ENGINE"

# ------------------------------------------------------------------------------
# [4/5] Optional: Fresh-start client & queue cleanup (--clean-queues)
# ------------------------------------------------------------------------------
if [[ $CLEAN_QUEUES -eq 1 ]]; then
  echo "[4/5] Running FRESH-START client & queue cleanup (--clean-queues) ..."
  SQL_FILE="$SCRIPT_DIR/prod_clean_clients_and_queues.sql"
  JSON_CLEANER="$SCRIPT_DIR/prod_clean_marketing_json.php"

  if [[ ! -f "$SQL_FILE" ]]; then
    echo "ERROR: Missing $SQL_FILE" >&2
    exit 1
  fi

  DB_HOST="$(php -r '$c=json_decode(file_get_contents($argv[1]),true); echo $c["db_host"] ?? $c["DB_HOST"] ?? "127.0.0.1";' "$ENV_FILE")"
  DB_NAME="$(php -r '$c=json_decode(file_get_contents($argv[1]),true); echo $c["db_name"] ?? $c["DB_NAME"] ?? "";' "$ENV_FILE")"
  DB_USER="$(php -r '$c=json_decode(file_get_contents($argv[1]),true); echo $c["db_user"] ?? $c["DB_USER"] ?? "";' "$ENV_FILE")"
  DB_PASS="$(php -r '$c=json_decode(file_get_contents($argv[1]),true); echo $c["db_pass"] ?? $c["DB_PASS"] ?? "";' "$ENV_FILE")"

  echo "      Applying SQL cleanup to database $DB_NAME ..."
  MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" < "$SQL_FILE"
  echo "      SQL cleanup complete."

  if [[ -f "$JSON_CLEANER" ]]; then
    echo "      Cleaning Marketing JSON store (preserving master_pf, branding & email_settings) ..."
    php "$JSON_CLEANER" --confirm
  fi
else
  echo "[4/5] Skipping queue cleanup (pass --clean-queues for fresh-start reset)."
fi

# ------------------------------------------------------------------------------
# [5/5] Live HTTP Smoke Tests
# ------------------------------------------------------------------------------
if [[ $SKIP_SMOKE -eq 1 ]]; then
  echo "[5/5] Skipping HTTP smoke tests (--skip-smoke)."
else
  echo "[5/5] Running live HTTP smoke checks against $SITE_URL ..."
  FAILS=0
  check_url() {
    local path="$1"
    local expect="$2"
    local code
    code="$(curl -sS -o /dev/null -w "%{http_code}" -L --max-time 15 "${SITE_URL%/}${path}" || echo "000")"
    if [[ "$code" == "$expect" ]]; then
      echo "      [PASS] $path -> HTTP $code"
    else
      echo "      [FAIL] $path -> HTTP $code (expected $expect)" >&2
      FAILS=$((FAILS + 1))
    fi
  }

  check_url "/" "200"
  check_url "/privacy-policy" "200"
  check_url "/terms" "200"
  check_url "/robots.txt" "200"
  check_url "/sitemap.xml" "200"
  check_url "/nonexistent-404-check" "404"

  if [[ $FAILS -gt 0 ]]; then
    echo ""
    echo "WARNING: $FAILS smoke check(s) failed. Verify .htaccess and SSL settings." >&2
    exit 1
  fi
fi

echo ""
echo "SUCCESS! Hostinger post-deploy checks completed cleanly."
