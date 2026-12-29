"""Train and register the product-price regression model with MLflow."""

from __future__ import annotations

import argparse
import json
import os
import sqlite3
from pathlib import Path
from typing import Sequence

import mlflow
import mlflow.sklearn
import pandas as pd
from mlflow.models import infer_signature
from sklearn.impute import SimpleImputer
from sklearn.linear_model import LinearRegression
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.model_selection import train_test_split
from sklearn.pipeline import make_pipeline

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_DATA = ROOT / "ai_service" / "data" / "training.csv"


def load_dataset(path: Path, table: str) -> pd.DataFrame:
    """Read a CSV, JSON, Parquet, or SQLite dataset without modifying it."""
    if not path.is_file():
        raise FileNotFoundError(
            f"Dataset introuvable : {path}. Fournissez un CSV de données "
            "réelles et anonymisées (voir ML_PIPELINE.md)."
        )

    suffix = path.suffix.lower()
    if suffix in {".sqlite", ".sqlite3", ".db"} or not suffix:
        with sqlite3.connect(f"file:{path.resolve().as_posix()}?mode=ro", uri=True) as connection:
            tables = pd.read_sql_query(
                "SELECT name FROM sqlite_master WHERE type='table'", connection
            )["name"].tolist()
            if table not in tables:
                raise ValueError(f"La table SQLite '{table}' est absente de {path}.")
            return pd.read_sql_query(f'SELECT * FROM "{table}"', connection)
    if suffix == ".csv":
        return pd.read_csv(path)
    if suffix in {".json", ".jsonl"}:
        return pd.read_json(path, lines=suffix == ".jsonl")
    if suffix == ".parquet":
        return pd.read_parquet(path)
    raise ValueError(f"Format non pris en charge : {suffix or '(sans extension)'}.")


def train(
    data_path: Path,
    target: str,
    features: Sequence[str] | None,
    table: str,
    metrics_path: Path | None,
    model_name_override: str | None = None,
    model_alias_override: str | None = None,
) -> dict[str, object]:
    frame = load_dataset(data_path, table)
    if target not in frame.columns:
        raise ValueError(f"La colonne cible '{target}' est absente du dataset.")

    selected_features = list(features or [
        column
        for column in frame.select_dtypes(include="number").columns
        if column != target and column.lower() not in {"id", "product_id", "produit_id"}
    ])
    if not selected_features:
        raise ValueError("Aucune variable explicative numérique n'a été trouvée.")
    missing_features = sorted(set(selected_features) - set(frame.columns))
    if missing_features:
        raise ValueError(f"Colonnes explicatives absentes : {', '.join(missing_features)}.")

    cleaned = frame[selected_features + [target]].apply(pd.to_numeric, errors="coerce")
    cleaned = cleaned.replace([float("inf"), float("-inf")], float("nan"))
    cleaned = cleaned.dropna(subset=[target])
    if len(cleaned) < 5:
        raise ValueError(
            f"Il faut au moins 5 lignes avec une cible '{target}' numérique; "
            f"{len(cleaned)} trouvée(s). Les données de production ne sont pas entraînées."
        )

    X = cleaned[selected_features]
    y = cleaned[target]
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.2, random_state=42
    )
    model = make_pipeline(SimpleImputer(strategy="median"), LinearRegression())
    model.fit(X_train, y_train)
    predictions = model.predict(X_test)
    metrics = {
        "mae": float(mean_absolute_error(y_test, predictions)),
        "rmse": float(mean_squared_error(y_test, predictions) ** 0.5),
        "r2": float(r2_score(y_test, predictions)) if len(y_test) > 1 else 0.0,
        "training_rows": int(len(X_train)),
        "test_rows": int(len(X_test)),
    }

    tracking_uri = os.getenv("MLFLOW_TRACKING_URI", f"sqlite:///{ROOT / 'mlflow.db'}")
    experiment_name = os.getenv("MLFLOW_EXPERIMENT_NAME", "product-price-training")
    model_name = model_name_override or os.getenv("MLFLOW_MODEL_NAME", "project-training-demo-model")
    model_alias = model_alias_override or os.getenv("MLFLOW_MODEL_ALIAS", "champion")
    dataset_type = "synthetic_demo_only" if "synthetic" in data_path.stem.lower() else "provided_dataset"
    mlflow.set_tracking_uri(tracking_uri)
    mlflow.set_registry_uri(os.getenv("MLFLOW_REGISTRY_URI", tracking_uri))
    mlflow.set_experiment(experiment_name)

    with mlflow.start_run() as run:
        mlflow.log_params({
            "dataset": str(data_path.resolve()),
            "target": target,
            "features": ",".join(selected_features),
            "algorithm": "linear_regression",
            "random_state": 42,
            "dataset_type": dataset_type,
        })
        mlflow.log_metrics(metrics)
        signature = infer_signature(X_train, model.predict(X_train))
        model_info = mlflow.sklearn.log_model(
            model,
            name="model",
            signature=signature,
            input_example=X_train.head(2),
            registered_model_name=model_name,
            serialization_format=mlflow.sklearn.SERIALIZATION_FORMAT_SKOPS,
            skops_trusted_types=["numpy.dtype"],
        )
        client = mlflow.tracking.MlflowClient()
        client.set_registered_model_alias(model_name, model_alias, model_info.registered_model_version)
        result: dict[str, object] = {
            "run_id": run.info.run_id,
            "experiment": experiment_name,
            "model_name": model_name,
            "model_alias": model_alias,
            "dataset_type": dataset_type,
            "features": selected_features,
            "target": target,
            "metrics": metrics,
        }

    if metrics_path:
        metrics_path.parent.mkdir(parents=True, exist_ok=True)
        # DVC metrics must be reproducible; MLflow run IDs change on every run.
        metrics_path.write_text(
            json.dumps({key: value for key, value in result.items() if key != "run_id"}, indent=2),
            encoding="utf-8",
        )
    print(json.dumps(result, ensure_ascii=False, indent=2))
    return result


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--data", type=Path, default=DEFAULT_DATA)
    parser.add_argument("--target", default="prix")
    parser.add_argument("--features", help="Colonnes numériques séparées par des virgules")
    parser.add_argument("--table", default="produits", help="Table pour un fichier SQLite")
    parser.add_argument("--metrics-file", type=Path)
    parser.add_argument("--model-name", help="Nom du modèle MLflow (facultatif)")
    parser.add_argument("--model-alias", help="Alias MLflow (facultatif)")
    args = parser.parse_args()
    feature_names = [name.strip() for name in args.features.split(",") if name.strip()] if args.features else None
    train(
        args.data,
        args.target,
        feature_names,
        args.table,
        args.metrics_file,
        args.model_name,
        args.model_alias,
    )


if __name__ == "__main__":
    main()