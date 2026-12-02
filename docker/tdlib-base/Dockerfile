# syntax=docker/dockerfile:1.7
# Multi-stage base image compiling pinned TDLib (libtdjson.so) once for reuse.
# Build once on VPS or CI:
#   docker build -f docker/tdlib-base/Dockerfile -t rajahemat-tdlib-base:pinned .

FROM debian:bookworm-slim AS builder

# Pinned TDLib commit SHA (supports MessageTopic / forum_topic_id, getMessageProperties,
# and scheduled messages). Update only after re-running Stage-1 live verification.
ARG TDLIB_COMMIT=d18edaa2992e9caf2968d44b5fb8bec52ebd1e66

RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    ca-certificates \
    cmake \
    git \
    gperf \
    libssl-dev \
    zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /src/tdlib
RUN git init \
    && git remote add origin https://github.com/tdlib/td.git \
    && git fetch --depth 1 origin "${TDLIB_COMMIT}" \
    && git checkout FETCH_HEAD

WORKDIR /src/tdlib/build
RUN cmake -DCMAKE_BUILD_TYPE=Release \
          -DCMAKE_INSTALL_PREFIX=/usr/local \
          .. \
    && cmake --build . --target tdjson -j"$(nproc)"
RUN mkdir -p /usr/local/lib && cp -a libtdjson.so* /usr/local/lib/

FROM python:3.12-slim-bookworm AS runtime

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    libssl3 \
    zlib1g \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /usr/local/lib/libtdjson.so* /usr/local/lib/
RUN ldconfig
