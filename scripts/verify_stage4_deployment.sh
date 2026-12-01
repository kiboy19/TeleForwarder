#!/usr/bin/env bash
# Non-destructive post-deploy smoke test for Rajahemat Forward Promo VPS stack.
# Usage: ./scripts/verify_stage4_deployment.sh promo.rajahemat.id

set -euo pipefail

DOMAIN="${1:-${APP_DOMAIN:-}}"
if [[ -z "${DOMAIN}" ]]; then
  echo "Usage: $0 <APP_DOMAIN> (or set APP_DOMAIN env var)" >&2
  exit 2
fi

PASS=0
FAIL=0

check() {
  local name="$1"
  local ok="$2"
  local detail="${3:-}"
  if [[ "${ok}" == "1" ]]; then
    echo "[PASS] ${name}${detail:+ — ${detail}}"
    PASS=$((PASS + 1))
  else
    echo "[FAIL] ${name}${detail:+ — ${detail}}" >&2
    FAIL=$((FAIL + 1))
  fi
}

echo "=== Rajahemat Stage-4 Post-Deploy Verification (${DOMAIN}) ==="

# 1. HTTP -> HTTPS redirect
HTTP_CODE=$(curl -sS -o /dev/null -w "%{http_code}" --max-time 10 "http://${DOMAIN}/" || echo "000")
HTTP_LOC=$(curl -sS -I --max-time 10 "http://${DOMAIN}/" | grep -i '^location:' | tr -d '\r' || true)
if [[ ("${HTTP_CODE}" == "301" || "${HTTP_CODE}" == "308") && "${HTTP_LOC}" == *"https://"* ]]; then
  check "HTTP redirects to HTTPS" 1 "HTTP ${HTTP_CODE} ${HTTP_LOC}"
else
  check "HTTP redirects to HTTPS" 0 "Got HTTP ${HTTP_CODE} (${HTTP_LOC})"
fi

# 2. Health endpoint /up returns 200 over HTTPS
UP_CODE=$(curl -sS -o /dev/null -w "%{http_code}" --max-time 10 "https://${DOMAIN}/up" || echo "000")
check "HTTPS /up healthcheck returns 200" "$([[ "${UP_CODE}" == "200" ]] && echo 1 || echo 0)" "HTTP ${UP_CODE}"

# 3. Public /internal/* MUST return 403 from Caddy
INT_CODE=$(curl -sS -o /dev/null -w "%{http_code}" -X POST --max-time 10 "https://${DOMAIN}/internal/tdlib/events" || echo "000")
check "Public POST /internal/tdlib/events blocked (403)" "$([[ "${INT_CODE}" == "403" ]] && echo 1 || echo 0)" "HTTP ${INT_CODE}"

# 4. Public /register MUST return 404 (single-owner lockdown)
REG_CODE=$(curl -sS -o /dev/null -w "%{http_code}" --max-time 10 "https://${DOMAIN}/register" || echo "000")
check "Public /register disabled (404)" "$([[ "${REG_CODE}" == "404" ]] && echo 1 || echo 0)" "HTTP ${REG_CODE}"

# 5. Security headers + X-Request-Id on /login
HEADERS=$(curl -sS -D - -o /dev/null --max-time 10 "https://${DOMAIN}/login" | tr -d '\r' || true)
check "Strict-Transport-Security header present" "$(echo "${HEADERS}" | grep -qi '^strict-transport-security:' && echo 1 || echo 0)"
check "X-Content-Type-Options: nosniff present" "$(echo "${HEADERS}" | grep -qi '^x-content-type-options:.*nosniff' && echo 1 || echo 0)"
check "X-Frame-Options: DENY present" "$(echo "${HEADERS}" | grep -qi '^x-frame-options:.*DENY' && echo 1 || echo 0)"
check "X-Request-Id header present" "$(echo "${HEADERS}" | grep -qi '^x-request-id:' && echo 1 || echo 0)"

# 6. Docker Compose container status (if docker CLI present on VPS)
if command -v docker >/dev/null 2>&1; then
  PS_OUT=$(docker compose ps --format '{{.Service}}:{{.State}}' 2>/dev/null || true)
  for svc in postgres tdlib-service web worker scheduler caddy; do
    if echo "${PS_OUT}" | grep -q "^${svc}:running"; then
      check "Container ${svc} running" 1
    else
      check "Container ${svc} running" 0 "not running in docker compose ps"
    fi
  done

  # 7. Secret leak scan in recent logs (only if .env is readable locally)
  if [[ -f ".env" ]]; then
    LOGS=$(docker compose logs --since 10m --no-color 2>/dev/null || true)
    LEAK_FOUND=0
    for key in TELEGRAM_API_HASH TDLIB_INTERNAL_TOKEN TDLIB_WEBHOOK_SECRET POSTGRES_PASSWORD; do
      val=$(grep -E "^${key}=" .env | head -n1 | cut -d= -f2- | tr -d '\r"' || true)
      if [[ -n "${val}" && "${#val}" -ge 8 ]]; then
        if echo "${LOGS}" | grep -Fq "${val}"; then
          LEAK_FOUND=1
          check "No ${key} leak in recent logs" 0 "FOUND raw value in docker compose logs!"
        else
          check "No ${key} leak in recent logs" 1
        fi
      fi
    done
    if [[ "${LEAK_FOUND}" == "0" ]]; then
      echo "Log secret scan clean."
    fi
  fi
fi

echo "=== Summary: ${PASS} passed, ${FAIL} failed ==="
[[ "${FAIL}" -eq 0 ]]
