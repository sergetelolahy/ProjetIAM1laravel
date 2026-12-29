# Pipeline IA / ML

## Architecture mise en place

1. **Données** : le pipeline DVC reproductible génère un dataset artificiel *de démonstration seulement*. Le vrai CSV métier reste à fournir et est séparé de la base Laravel.
2. **Entraînement** : `ai_service/train.py` lit CSV, JSON, JSONL, Parquet ou une table SQLite explicite, calcule MAE/RMSE/R² et refuse les datasets trop petits.
3. **Registre** : MLflow stocke paramètres, métriques et version enregistrée. La démo utilise exclusivement le modèle `project-training-demo-synthetic` et l’alias `demo`; le modèle métier séparé utilise le nom configuré et l’alias `champion`.
4. **Inférence** : FastAPI `/predict` charge exactement le modèle `champion`; `/ready` vérifie qu’il existe. Laravel continue d’appeler `/ai` pour les commandes métier/Ollama.
5. **CI/CD** : GitHub Actions exécute PHPUnit, les tests FastAPI/ML, construit les trois images Docker et publie leurs tags `latest` et SHA dans GHCR lors d’un push sur `main` ou `master`.
6. **Déploiement local** : Docker Compose persiste SQLite, artefacts MLflow et données d’inférence dans des volumes.
7. **Monitoring** : les entrées numériques de `/predict` sont journalisées sans messages utilisateur ni prédictions. Evidently compare ces entrées au dataset de référence et génère HTML/JSON.

## Données d’entraînement requises

Le dépôt contient actuellement `ia_data`, une sauvegarde SQLite de l’application Laravel, mais **sa table `produits` est vide**. Ce fichier inclut aussi des tables hors entraînement (par exemple comptes, sessions et jetons). Il ne faut donc ni l’entraîner directement, ni le republier comme dataset de ML. Le remote DVC n’est pas configuré, et aucun vrai CSV d’entraînement n’est présent.

Fournir un CSV métier **anonymisé et autorisé**, contenant au moins 5 lignes et les colonnes numériques pertinentes. Le pipeline documenté utilise `prix` comme cible et `stock` comme exemple de variable d’entrée; ce choix est un exemple technique, pas une garantie de qualité métier. Choisir des variables ayant réellement un sens prédictif et assez d’observations avant toute utilisation réelle.

Un modèle vide `ai_service/data/training.template.csv` est fourni avec les colonnes attendues. Remplir ce fichier uniquement avec des exemples métier réels, autorisés et anonymisés; **ne pas inventer des lignes pour obtenir un entraînement artificiel**. Si le rapport métier nécessite d’autres variables, choisir les colonnes avec l’équipe métier et adapter les arguments `--features`.

Pour vérifier le pipeline technique sans disposer de données métier, une démonstration explicitement artificielle est disponible :

```powershell
$env:PATH = "$PWD\.venv\Scripts;$env:PATH"
dvc repro
```

Ce jeu généré est étiqueté `synthetic_demo_only`, enregistré sous un nom et un alias dédiés à la démo et **ne doit jamais être présenté ou utilisé comme modèle métier**.

```powershell
Copy-Item ai_service/data/training.template.csv ai_service/data/training.csv
# Ouvrir training.csv et ajouter les vraies observations anonymisées.
dvc add ai_service/data/training.csv
```

Configurer ensuite un remote DVC sécurisé (le remote n’est pas configuré dans ce dépôt) et y envoyer les objets :

```powershell
dvc remote add -d storage <URL_DU_REMOTE_DVC>
dvc push
```

Ne pas mettre de secrets ni de données personnelles dans Git. Le fichier d’entraînement local est ignoré par Git et versionné par DVC.

## Entraîner et vérifier le modèle

```powershell
pip install -r ai_service/requirements.txt
python ai_service/train.py --data ai_service/data/training.csv --target prix --features stock --metrics-file reports/training.json
```

Pour le modèle métier uniquement, après avoir reçu les données réelles, anonymisées et autorisées :

```powershell
python ai_service/train.py --data ai_service/data/training.csv --target prix --features stock --model-name mon-modele-metier --model-alias champion --metrics-file reports/training.json
mlflow ui --backend-store-uri sqlite:///mlflow.db
```

Le service utilise le même URI `MLFLOW_TRACKING_URI` et le même `MLFLOW_MODEL_NAME` que l’entraînement. En local, les valeurs par défaut pointent vers `mlflow.db` à la racine. Le service Python local ne lit pas le volume MLflow Docker : Compose utilise son registre et son alias `demo` séparés; il faut lancer l’API et MLflow par Compose pour servir ce modèle de démonstration.

## Démarrer l’application en local

Renseigner une clé Laravel valide dans `.env` et disposer d’un modèle `champion` entraîné dans le registre partagé, puis :

```powershell
docker compose up --build -d
docker compose ps
```

- Laravel : `http://localhost:8080`
- FastAPI : `http://localhost:8015/docs`
- MLflow : `http://localhost:5000`
- Vérification modèle : `http://localhost:8015/ready`

Pour démarrer également le modèle et le registre synthétiques, démarrer le backend MLflow, puis l’entraînement dédié, et enfin la pile :

```powershell
docker compose up -d mlflow
docker compose --profile tools run --rm trainer
docker compose up --build -d
```

Sur un hôte Windows, Ollama doit être démarré sur l’hôte; Compose utilise `host.docker.internal` par défaut. La configuration est surchargée par `OLLAMA_URL` et `OLLAMA_MODEL`.

Pour entraîner via le MLflow du Compose, fournir d’abord le fichier de données, démarrer MLflow, puis lancer le profil outil :

```powershell
docker compose up -d mlflow
docker compose --profile tools run --rm trainer
docker compose up --build -d
```

## Détection de dérive

Après au moins 5 prédictions, comparer les variables observées à une référence de même schéma :

```powershell
python ai_service/monitor.py --reference ai_service/data/training.csv --current ai_service/data/predictions.csv --columns stock --output-dir reports
```

Les rapports générés sont `reports/data-drift.html` et `reports/data-drift.json`. Les fichiers `predictions.csv` et rapports ne doivent pas être publiés dans Git. Le journal actuel conserve uniquement les variables envoyées à `/predict` et leur horodatage; vérifier les règles de confidentialité et de rétention avant activation en production.

## CI/CD et limite du déploiement cloud

À chaque pull request, GitHub Actions exécute les tests PHP et Python puis construit les images. Sur `main`/`master`, les images Laravel, IA et MLflow sont publiées dans GHCR. Le déploiement sur une infrastructure réelle n’est pas activé : il reste à choisir la cible (par exemple Azure Container Apps), fournir les identifiants/permissions GitHub et définir les URLs, secrets et stockage persistant de cette plateforme. Aucun identifiant cloud ne doit être commité.

## Vérifications à faire avant production

- Fournir un dataset représentatif, anonymisé et suffisamment grand; examiner les métriques sur un jeu de test adapté.
- Définir explicitement les variables d’entrée, la cible et les critères d’acceptation métier.
- Configurer le remote DVC ainsi qu’un stockage durable et sécurisé des artefacts MLflow.
- Protéger les APIs, régler CORS/authentification, les limites réseau, les secrets et les sauvegardes.
- Choisir et tester la plateforme cloud; ajouter son étape de déploiement et des tests de fumée.
- Définir seuils d’alerte, rétention du monitoring, rotation de l’alias `champion` et procédure de rollback.