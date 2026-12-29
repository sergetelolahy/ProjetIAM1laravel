import os
import logging
import csv
import threading
from datetime import datetime, timezone
from functools import lru_cache
from pathlib import Path
from typing import Any, Dict, List, Union

import httpx
import mlflow
import numpy as np
import pandas as pd
from fastapi import FastAPI, HTTPException
from mlflow.pyfunc import load_model
from pydantic import BaseModel

app = FastAPI(title="IA Service", version="1.0.0")

ROOT = Path(__file__).resolve().parents[1]
OLLAMA_URL = os.getenv("OLLAMA_URL", "http://127.0.0.1:11434/api/chat")
OLLAMA_MODEL = os.getenv("OLLAMA_MODEL", "qwen2.5:7b")
AI_SERVICE_PORT = int(os.getenv("AI_SERVICE_PORT", "8015"))
MLFLOW_TRACKING_URI = os.getenv("MLFLOW_TRACKING_URI", f"sqlite:///{ROOT / 'mlflow.db'}")
MLFLOW_MODEL_NAME = os.getenv("MLFLOW_MODEL_NAME", "project-training-demo-model")
MLFLOW_MODEL_ALIAS = os.getenv("MLFLOW_MODEL_ALIAS", "champion")
PREDICTIONS_LOG_PATH = Path(
    os.getenv("PREDICTIONS_LOG_PATH", str(ROOT / "ai_service" / "data" / "predictions.csv"))
)
_prediction_log_lock = threading.Lock()

mlflow.set_tracking_uri(MLFLOW_TRACKING_URI)

logging.basicConfig(level=logging.INFO)
logger = logging.getLogger(__name__)


class AiRequest(BaseModel):
    message: str


class PredictRequest(BaseModel):
    features: Union[List[float], List[List[float]]]


@lru_cache(maxsize=1)
def load_registered_model():
    if MLFLOW_MODEL_ALIAS and MLFLOW_MODEL_ALIAS.lower() != "latest":
        model_uri = f"models:/{MLFLOW_MODEL_NAME}@{MLFLOW_MODEL_ALIAS}"
    else:
        model_uri = f"models:/{MLFLOW_MODEL_NAME}/latest"

    return load_model(model_uri)


@app.get("/health")
def health() -> Dict[str, Any]:
    return {"status": "ok", "ollama_url": OLLAMA_URL, "model": OLLAMA_MODEL}


@app.get("/ready")
def readiness() -> Dict[str, Any]:
    try:
        load_registered_model()
        return {"status": "ready", "model": MLFLOW_MODEL_NAME}
    except Exception as exc:
        logger.warning("Modèle MLflow indisponible : %s", exc)
        raise HTTPException(status_code=503, detail="Modèle MLflow indisponible.") from exc


def log_prediction(features: np.ndarray, columns: list[str]) -> None:
    """Append model inputs for offline drift analysis; never persist predictions or messages."""
    PREDICTIONS_LOG_PATH.parent.mkdir(parents=True, exist_ok=True)
    with _prediction_log_lock:
        file_exists = PREDICTIONS_LOG_PATH.exists() and PREDICTIONS_LOG_PATH.stat().st_size > 0
        with PREDICTIONS_LOG_PATH.open("a", newline="", encoding="utf-8") as stream:
            writer = csv.DictWriter(stream, fieldnames=["timestamp", *columns])
            if not file_exists:
                writer.writeheader()
            for row in features:
                writer.writerow({
                    "timestamp": datetime.now(timezone.utc).isoformat(),
                    **dict(zip(columns, row.tolist(), strict=True)),
                })


@app.post("/predict")
async def predict(request: PredictRequest) -> Dict[str, Any]:
    try:
        values = request.features
        if isinstance(values, list) and values and isinstance(values[0], (int, float)):
            arr = np.asarray([values], dtype=float)
        else:
            arr = np.asarray(values, dtype=float)

        if arr.ndim != 2 or arr.shape[0] == 0 or arr.shape[1] == 0:
            raise HTTPException(status_code=422, detail="features doit contenir une ou plusieurs lignes numériques.")
        if not np.isfinite(arr).all():
            raise HTTPException(status_code=422, detail="features ne doit contenir que des valeurs numériques finies.")

        model = load_registered_model()
        schema = getattr(getattr(model, "metadata", None), "get_input_schema", lambda: None)()
        columns = list(schema or [])
        if columns:
            feature_names = [str(column.name) for column in columns]
            if len(feature_names) != arr.shape[1]:
                raise HTTPException(
                    status_code=422,
                    detail=f"Le modèle attend {len(feature_names)} variable(s), mais {arr.shape[1]} ont été reçues.",
                )
            model_inputs = pd.DataFrame(arr, columns=feature_names)
            integer_types = {"integer", "long", "int", "int32", "int64"}
            for index, column in enumerate(columns):
                column_type = str(getattr(column.type, "name", column.type)).lower()
                if column_type in integer_types:
                    values = arr[:, index]
                    if not np.equal(values, np.floor(values)).all():
                        raise HTTPException(
                            status_code=422,
                            detail=f"La variable '{feature_names[index]}' doit contenir des nombres entiers.",
                        )
                    model_inputs[feature_names[index]] = values.astype(np.int64)
            prediction = model.predict(model_inputs)
        else:
            feature_names = [f"feature_{index}" for index in range(arr.shape[1])]
            prediction = model.predict(arr)
        log_prediction(arr, feature_names)
        return {
            "prediction": prediction.tolist(),
            "model": MLFLOW_MODEL_NAME,
            "status": "ok",
        }
    except HTTPException:
        raise
    except Exception as exc:
        logger.exception("Échec de prédiction")
        raise HTTPException(
            status_code=503,
            detail="Prédiction indisponible : vérifiez le modèle MLflow et ses dépendances.",
        ) from exc


@app.post("/ai")
async def ai(request: AiRequest) -> Dict[str, Any]:
    if not request.message or not request.message.strip():
        return {
            "ia_result": {
                "action": "error",
                "entity": "produit",
                "message": "Le message est vide.",
            }
        }

    try:
        async with httpx.AsyncClient(timeout=120.0) as client:
            response = await client.post(
                OLLAMA_URL,
                json={
                    "model": OLLAMA_MODEL,
                    "messages": [
                        {
                            "role": "system",
                            "content": (
                                "Tu es un assistant strict de gestion des produits. "
                                "Réponds uniquement en JSON valide avec exactement les clés : "
                                "action, id, nom, nouveau_nom, prix, stock. "
                                "action vaut uniquement ajouter, modifier, supprimer, rechercher, confirmer, annuler ou inconnue. "
                                "Pour cibler un produit par son nom, renseigne nom et laisse id à null; ne mets jamais id à 0. "
                                "Exemples : "
                                "supprime le produit Ordinateur -> {'action':'supprimer','id':null,'nom':'Ordinateur'}; "
                                "efface le produit 3 -> {'action':'supprimer','id':3}; "
                                "cherche Ordinateur -> {'action':'rechercher','nom':'Ordinateur'}; "
                                "affiche tous les produits -> {'action':'rechercher'}; "
                                "oui -> {'action':'confirmer'}; "
                                "non -> {'action':'annuler'}; "
                                "N'ajoute aucun texte ou bloc Markdown."
                            ),
                        },
                        {"role": "user", "content": request.message},
                    ],
                    "stream": False,
                    "format": {
                        "type": "object",
                        "properties": {
                            "action": {"type": "string", "enum": ["ajouter", "modifier", "supprimer", "rechercher", "confirmer", "annuler", "inconnue"]},
                            "id": {"type": ["integer", "null"]},
                            "nom": {"type": ["string", "null"]},
                            "nouveau_nom": {"type": ["string", "null"]},
                            "prix": {"type": ["number", "null"]},
                            "stock": {"type": ["integer", "null"]}
                        },
                        "required": ["action", "id", "nom", "nouveau_nom", "prix", "stock"],
                        "additionalProperties": False
                    },
                    "options": {"temperature": 0}
                },
            )

        logger.info(f"Raw response from Ollama: {response.text}")

        if response.status_code >= 400:
            return {
                "ia_result": {
                    "action": "error",
                    "entity": "produit",
                    "message": "Ollama est indisponible ou a dépassé le délai.",
                }
            }

        payload = response.json()
        content = payload.get("message", {}).get("content")
        if not isinstance(content, str):
            return {
                "ia_result": {
                    "action": "error",
                    "entity": "produit",
                    "message": "La réponse de l'IA est invalide.",
                }
            }

        cleaned = content.strip()
        if cleaned.startswith("```"):
            cleaned = cleaned.replace("```json", "", 1).replace("```", "", 1).strip()

        try:
            import json

            parsed = json.loads(cleaned)
        except json.JSONDecodeError:
            return {
                "ia_result": {
                    "action": "error",
                    "entity": "produit",
                    "message": "La réponse de l'IA n'est pas un JSON valide.",
                }
            }

        return {"ia_result": parsed}

    except Exception:
        return {
            "ia_result": {
                "action": "error",
                "entity": "produit",
                "message": "Ollama est indisponible ou a dépassé le délai. Veuillez réessayer plus tard.",
            }
        }


if __name__ == "__main__":
    import uvicorn

    uvicorn.run("main:app", host="0.0.0.0", port=AI_SERVICE_PORT, reload=True)
