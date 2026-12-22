"""
Offline Model Evaluation Script for Dental Clinic MS3 ML Pipelines.
Generates ml_service/models/model_card.json WITHOUT retraining models (S9).

Evaluates:
1. No-Show Supervised Model (RandomForest):
   - Held-out 20% test split: accuracy, precision, recall, f1_score, roc_auc.
2. Patient Behavioral Clustering (K-Means):
   - Silhouette score.
3. Stock / Insumo Rotation Clustering (K-Means):
   - Silhouette score.
"""

import os
import json
import datetime
import joblib
from sklearn.metrics import (
    accuracy_score,
    precision_score,
    recall_score,
    f1_score,
    roc_auc_score,
    silhouette_score,
)

from train_models import make_no_show_data, make_patient_data, make_stock_data, split_no_show

MODELS_DIR = os.path.join(os.path.dirname(__file__), "models")
MODEL_CARD_PATH = os.path.join(MODELS_DIR, "model_card.json")

PATIENT_CLUSTER_NAMES = [
    "Frecuente y Puntual",
    "Riesgo de Abandono / Inconstante",
    "Atención Esporádica / Urgencias",
]

STOCK_CLUSTER_NAMES = [
    "Alta Rotación Crítica",
    "Consumo Estándar",
    "Baja Rotación",
]


def evaluate_no_show() -> dict:
    model_path = os.path.join(MODELS_DIR, "no_show_pipeline.joblib")
    if not os.path.exists(model_path):
        raise FileNotFoundError(f"Model not found at {model_path}")

    pipeline = joblib.load(model_path)

    # Same synthetic data and split as training
    df = make_no_show_data()
    _, X_test, _, y_test = split_no_show(df)

    y_pred = pipeline.predict(X_test)
    y_prob = pipeline.predict_proba(X_test)[:, 1]

    metrics = {
        "accuracy": round(float(accuracy_score(y_test, y_pred)), 4),
        "precision": round(float(precision_score(y_test, y_pred, zero_division=0)), 4),
        "recall": round(float(recall_score(y_test, y_pred, zero_division=0)), 4),
        "f1_score": round(float(f1_score(y_test, y_pred, zero_division=0)), 4),
        "roc_auc": round(float(roc_auc_score(y_test, y_prob)), 4),
    }

    return {
        "tipo": "RandomForestClassifier",
        "pipeline": "StandardScaler + RandomForestClassifier(n_estimators=150, max_depth=7)",
        "muestras_totales": len(df),
        "muestras_evaluacion": len(y_test),
        "split_test": 0.20,
        "metricas": metrics,
        "features": list(X_test.columns),
    }


def evaluate_patient_clustering() -> dict:
    model_path = os.path.join(MODELS_DIR, "patient_clustering_pipeline.joblib")
    if not os.path.exists(model_path):
        raise FileNotFoundError(f"Model not found at {model_path}")

    pipeline = joblib.load(model_path)

    df_patients = make_patient_data()

    scaler = pipeline.named_steps["scaler"]
    scaled = scaler.transform(df_patients)
    labels = pipeline.named_steps["kmeans"].predict(scaled)

    sil_score = float(silhouette_score(scaled, labels))

    return {
        "tipo": "KMeans",
        "pipeline": "StandardScaler + KMeans(n_clusters=3)",
        "muestras_totales": len(df_patients),
        "k": 3,
        "clusters": PATIENT_CLUSTER_NAMES,
        "metricas": {
            "silhouette_score": round(sil_score, 4),
        },
        "features": list(df_patients.columns),
    }


def evaluate_stock_clustering() -> dict:
    model_path = os.path.join(MODELS_DIR, "stock_clustering_pipeline.joblib")
    if not os.path.exists(model_path):
        raise FileNotFoundError(f"Model not found at {model_path}")

    pipeline = joblib.load(model_path)

    df_stock = make_stock_data()

    scaler = pipeline.named_steps["scaler"]
    scaled = scaler.transform(df_stock)
    labels = pipeline.named_steps["kmeans"].predict(scaled)

    sil_score = float(silhouette_score(scaled, labels))

    return {
        "tipo": "KMeans",
        "pipeline": "StandardScaler + KMeans(n_clusters=3)",
        "muestras_totales": len(df_stock),
        "k": 3,
        "clusters": STOCK_CLUSTER_NAMES,
        "metricas": {
            "silhouette_score": round(sil_score, 4),
        },
        "features": list(df_stock.columns),
    }


def generate_model_card() -> dict:
    print("Evaluating models offline without retraining...")
    no_show = evaluate_no_show()
    patient_clustering = evaluate_patient_clustering()
    stock_clustering = evaluate_stock_clustering()

    card = {
        "version": "1.0.0",
        "datosSinteticos": True,
        "datosEntrenamientoSinteticos": True,
        "evaluadoEn": datetime.datetime.now(datetime.timezone.utc).isoformat(),
        "descripcion": "Model Card de evaluación offline para microservicio MS3 (No-Show y Clustering).",
        "modelos": {
            "no_show_prediction": no_show,
            "patient_clustering": patient_clustering,
            "stock_clustering": stock_clustering,
        },
    }

    with open(MODEL_CARD_PATH, "w", encoding="utf-8") as f:
        json.dump(card, f, indent=2, ensure_ascii=False)

    print(f"Model card written to: {MODEL_CARD_PATH}")
    return card


if __name__ == "__main__":
    card = generate_model_card()
    print("Done! Evaluation completed successfully.")
