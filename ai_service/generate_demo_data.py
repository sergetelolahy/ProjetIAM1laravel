"""Generate a clearly synthetic dataset for pipeline demos and automated tests only."""

from __future__ import annotations

import argparse
from pathlib import Path


def main() -> None:
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument(
		"--output",
		type=Path,
		default=Path(__file__).resolve().parent / "data" / "training_demo_synthetic.csv",
	)
	parser.add_argument("--rows", type=int, default=120)
	args = parser.parse_args()
	if args.rows < 5:
		parser.error("Utilisez au moins 5 lignes pour démontrer le pipeline.")

	args.output.parent.mkdir(parents=True, exist_ok=True)
	with args.output.open("w", encoding="utf-8", newline="") as stream:
		stream.write("stock,prix\n")
		for index in range(args.rows):
			stock = 1 + (index * 17) % 100
			# Arbitrary deterministic formula: these numbers are fictional,
			# have no business source, and do not model a real stock/price relationship.
			price = 9.99 + ((index * 37) % 850) / 10 + ((index * 13) % 7) / 100
			stream.write(f"{stock},{price:.2f}\n")

	print(
		f"Dataset SYNTHÉTIQUE de démonstration créé : {args.output} "
		f"({args.rows} lignes). Interdit pour toute utilisation métier ou production."
	)


if __name__ == "__main__":
	main()
