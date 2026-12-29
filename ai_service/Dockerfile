FROM python:3.11-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1

WORKDIR /app/ai_service
COPY ai_service/requirements.txt ./requirements.txt
RUN python -m pip install --upgrade pip \
    && pip install -r requirements.txt

COPY ai_service/ ./
RUN mkdir -p /app/ai_service/data /mlruns \
    && useradd --create-home --uid 10001 appuser \
    && chown -R appuser:appuser /app /mlruns

USER appuser
EXPOSE 8015
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8015"]