# syntax=docker/dockerfile:1.7
ARG TDLIB_BASE_IMAGE=rajahemat-tdlib-base:pinned
FROM ${TDLIB_BASE_IMAGE}

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    MALLOC_ARENA_MAX=2 \
    TDLIB_LIBRARY_PATH=/usr/local/lib/libtdjson.so \
    TDLIB_SESSIONS_DIR=/data/sessions

RUN groupadd --system app && useradd --system --gid app --home /app app \
    && mkdir -p /app /data/sessions \
    && chown -R app:app /app /data/sessions

WORKDIR /app
COPY services/tdlib-service/pyproject.toml /app/pyproject.toml
COPY services/tdlib-service/app /app/app

RUN pip install --no-cache-dir --upgrade pip \
    && pip install --no-cache-dir .

USER app
EXPOSE 8000

# Single worker process required so the per-account TDLib client pool stays centralized in memory.
CMD ["uvicorn", "app.main:create_app", "--factory", "--host", "0.0.0.0", "--port", "8000", "--workers", "1"]
