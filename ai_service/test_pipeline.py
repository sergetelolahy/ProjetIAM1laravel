from __future__ import annotations

import sqlite3
from pathlib import Path

import numpy as np
import pandas as pd
import pytest
from fastapi.testclient import TestClient

import main
from monitor import generate_report
from train import load_dataset, train


@pytest.fixture
def client(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> TestClient:
    monkeypatch.setattr(main, "PREDICTIONS_LOG_PATH", tmp_path / "predictions.csv")
    return TestClient(main.app)


def test_health_endpoint(client: TestClient) -> None:
    response = client.get("/health")
    assert response.status_code == 200
    assert response.json()["status"] == "ok"


def test_readiness_fails_when_no_registered_model(client: TestClient, monkeypatch: pytest.MonkeyPatch) -> None:
    def unavailable() -> None:
        raise RuntimeError("model missing")

    monkeypatch.setattr(main, "load_registered_model", unavailable)
    assert client.get("/ready").status_code == 503


def test_predict_validates_features_and_logs_inputs(
    client: TestClient, monkeypatch: pytest.MonkeyPatch
) -> None:
    class Model:
        metadata = None

        @staticmethod
        def predict(values: np.ndarray) -> np.ndarray:
            return values[:, 0] * 2

    monkeypatch.setattr(main, "load_registered_model", lambda: Model())
    response = client.post("/predict", json={"features": [3.0]})

    assert response.status_code == 200
    assert response.json()["prediction"] == [6.0]
    assert "3.0" in main.PREDICTIONS_LOG_PATH.read_text(encoding="utf-8")
    assert client.post("/predict", json={"features": [[float("nan")]]}).status_code == 422


def test_loads_only_the_requested_sqlite_table(tmp_path: Path) -> None:
    dataset = tmp_path / "source.sqlite"
    with sqlite3.connect(dataset) as connection:
        connection.execute("CREATE TABLE produits (stock INTEGER, prix REAL)")
        connection.execute("INSERT INTO produits VALUES (5, 19.5)")
        connection.execute("CREATE TABLE users (email TEXT)")
        connection.execute("INSERT INTO users VALUES ('private@example.test')")

    frame = load_dataset(dataset, "produits")
    assert frame.to_dict(orient="records") == [{"stock": 5, "prix": 19.5}]


def test_training_registers_model_and_writes_metrics(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    dataset = tmp_path / "training.csv"
    pd.DataFrame({"stock": range(1, 31), "prix": [100 + i * 4 for i in range(30)]}).to_csv(
        dataset, index=False
    )
    tracking_uri = f"sqlite:///{(tmp_path / 'mlflow.db').as_posix()}"
    monkeypatch.setenv("MLFLOW_TRACKING_URI", tracking_uri)
    monkeypatch.setenv("MLFLOW_REGISTRY_URI", tracking_uri)
    monkeypatch.setenv("MLFLOW_EXPERIMENT_NAME", "ci-training")
    monkeypatch.setenv("MLFLOW_MODEL_NAME", "ci-product-price")
    monkeypatch.setenv("MLFLOW_MODEL_ALIAS", "champion")
    metrics_path = tmp_path / "reports" / "training.json"

    result = train(dataset, "prix", ["stock"], "produits", metrics_path)

    assert result["model_name"] == "ci-product-price"
    assert result["metrics"]["training_rows"] > 0
    assert metrics_path.is_file()
    import mlflow

    registered = mlflow.tracking.MlflowClient().get_model_version_by_alias(
        "ci-product-price", "champion"
    )
    assert str(registered.version) == "1"
    loaded_model = mlflow.pyfunc.load_model("models:/ci-product-price@champion")
    np.testing.assert_allclose(loaded_model.predict(pd.DataFrame({"stock": [8]})), [128.0])
    monkeypatch.setattr(main, "MLFLOW_MODEL_NAME", "ci-product-price")
    monkeypatch.setattr(main, "MLFLOW_MODEL_ALIAS", "champion")
    monkeypatch.setattr(main, "PREDICTIONS_LOG_PATH", tmp_path / "predictions.csv")
    main.load_registered_model.cache_clear()
    try:
        response = TestClient(main.app).post("/predict", json={"features": [8]})
        assert response.status_code == 200
        assert response.json()["model"] == "ci-product-price"
        np.testing.assert_allclose(response.json()["prediction"], [128.0])
        assert "stock" in main.PREDICTIONS_LOG_PATH.read_text(encoding="utf-8")
        assert TestClient(main.app).post("/predict", json={"features": [8.5]}).status_code == 422
    finally:
        main.load_registered_model.cache_clear()


def test_training_refuses_empty_or_too_small_dataset(tmp_path: Path) -> None:
    dataset = tmp_path / "empty.csv"
    pd.DataFrame({"stock": [], "prix": []}).to_csv(dataset, index=False)

    with pytest.raises(ValueError, match="au moins 5 lignes"):
        train(dataset, "prix", ["stock"], "produits", None)


def test_evidently_generates_drift_reports(tmp_path: Path) -> None:
    reference = tmp_path / "reference.csv"
    current = tmp_path / "current.csv"
    pd.DataFrame({"stock": range(1, 21)}).to_csv(reference, index=False)
    pd.DataFrame({"stock": range(101, 121)}).to_csv(current, index=False)

    html_path, json_path = generate_report(
        reference, current, ["stock"], tmp_path / "reports"
    )

    assert html_path.is_file()
    assert json_path.is_file()