"""Generate an Evidently data-drift report from reference and live features."""

from __future__ import annotations

import argparse
from pathlib import Path

import pandas as pd
from evidently import Report
from evidently.presets import DataDriftPreset


def generate_report(
    reference_path: Path,
    current_path: Path,
    columns: list[str],
    output_dir: Path,
) -> tuple[Path, Path]:
    if not columns:
        raise ValueError("Indiquez au moins une variable de modèle avec --columns.")
    for path in (reference_path, current_path):
        if not path.is_file():
            raise FileNotFoundError(f"Fichier introuvable : {path}")

    reference = pd.read_csv(reference_path)
    current = pd.read_csv(current_path)
    for label, frame in (("référence", reference), ("production", current)):
        missing = sorted(set(columns) - set(frame.columns))
        if missing:
            raise ValueError(f"Colonnes manquantes dans les données {label} : {', '.join(missing)}")

    reference = reference[columns].apply(pd.to_numeric, errors="coerce").dropna()
    current = current[columns].apply(pd.to_numeric, errors="coerce").dropna()
    if len(reference) < 5 or len(current) < 5:
        raise ValueError("Evidently requiert au moins 5 lignes numériques pour chaque période.")

    output_dir.mkdir(parents=True, exist_ok=True)
    report = Report(metrics=[DataDriftPreset()]).run(
        reference_data=reference,
        current_data=current,
    )
    html_path = output_dir / "data-drift.html"
    json_path = output_dir / "data-drift.json"
    report.save_html(str(html_path))
    report.save_json(str(json_path))
    return html_path, json_path


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--reference", type=Path, required=True, help="CSV de référence anonymisé")
    parser.add_argument("--current", type=Path, default=Path("ai_service/data/predictions.csv"))
    parser.add_argument("--columns", required=True, help="Variables de modèle séparées par des virgules")
    parser.add_argument("--output-dir", type=Path, default=Path("reports"))
    args = parser.parse_args()

    columns = [name.strip() for name in args.columns.split(",") if name.strip()]
    try:
        html_path, json_path = generate_report(
            args.reference, args.current, columns, args.output_dir
        )
    except (FileNotFoundError, ValueError) as exc:
        parser.error(str(exc))
    print(f"Rapport de dérive : {html_path} et {json_path}")


if __name__ == "__main__":
    main()