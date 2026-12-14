FROM python:3.12-slim

RUN useradd --system --uid 10001 --create-home app && mkdir /data && chown app /data
WORKDIR /app
COPY fuelfinder_feed.py .

USER app
ENV PYTHONUNBUFFERED=1 CACHE_PATH=/data/cache.json PORT=8080
VOLUME /data
EXPOSE 8080
HEALTHCHECK --interval=5m --timeout=10s --start-period=2m \
  CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8080/healthz', timeout=5)" || exit 1

CMD ["python", "fuelfinder_feed.py"]
