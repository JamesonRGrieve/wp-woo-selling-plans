# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate's Python image: Python 3.13 and uv, for the ratchet engine. The tools themselves come from uv.lock. Built per
# job, removed after.
FROM docker.io/library/python:3.13-slim
COPY --from=ghcr.io/astral-sh/uv:0.8 /uv /uvx /usr/local/bin/
# git: tools/test_ratchet.py exercises the scan over `git ls-files`.
RUN apt-get update && apt-get install -y --no-install-recommends git && rm -rf /var/lib/apt/lists/*
