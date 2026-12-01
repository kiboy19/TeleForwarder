# syntax=docker/dockerfile:1.7
# Multi-stage base image compiling pinned TDLib (libtdjson.so) once for reuse.
# Build once on VPS or CI:
#   docker build -f docker/tdlib-base/Dockerfile -t rajahemat-tdlib-base:pinned .

FROM debian:bookworm-slim AS builder

# Pin a modern TDLib 1.8.x commit supporting getForumTopics, message_thread_id,
# and scheduled messages. Lock to exact commit SHA after Stage-1 live check on VPS.
ARG TDLIB_REF=master

RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    ca-certificates \
    cmake \
    git \
    gperf \
    libssl-dev \
    zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /src
RUN git clone --depth 1 --branch "${TDLIB_REF}" https://github.com/tdlib/td.git tdlib

WORKDIR /src/tdlib/build
RUN cmake -DCMAKE_BUILD_TYPE=Release \
          -DCMAKE_INSTALL_PREFIX=/usr/local \
          .. \
    && cmake --build . --target tdjson -j"$(nproc)" \
    && cmake --install .

FROM python:3.12-slim-bookworm AS runtime

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    libssl3 \
    zlib1g \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /usr/local/lib/libtdjson.so* /usr/local/lib/
RUN ldconfig
