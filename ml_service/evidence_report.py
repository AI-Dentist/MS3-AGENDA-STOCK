"""
Reproducible evaluation evidence for the MS3 ML models, on SYNTHETIC data.

Usage: python evidence_report.py OUTPUT_DIR

Fits everything in memory from the training code; it never reads or writes ml_service/models.
"""

import argparse
import json
import os
import platform

import joblib
import numpy as np
import pandas as pd
import sklearn
from sklearn.dummy import DummyClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import (
    accuracy_score,
    confusion_matrix,
    f1_score,
    make_scorer,
    precision_score,
    recall_score,
    roc_auc_score,
    silhouette_score,
)
from sklearn.model_selection import StratifiedKFold, cross_validate
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler

from train_models import (
    PATIENT_CLUSTER_NAMES,
    SEED,
    STOCK_CLUSTER_NAMES,
    TEST_SIZE,
    build_clustering_pipeline,
    build_no_show_pipeline,
    fit_clustering,
    make_no_show_data,
    make_patient_data,
    make_stock_data,
    split_no_show,
)

STATEMENT = (
    "All data is synthetic, produced by the generator in train_models.py. These metrics measure "
    "recovery of that generator and not clinical performance or real inventory behaviour."
)
METRICS = ("accuracy", "precision", "recall", "f1_score", "roc_auc")
FOLDS = 5
K_RANGE = range(2, 9)
SCORING = {
    "accuracy": "accuracy",
    "precision": make_scorer(precision_score, zero_division=0),
    "recall": "recall",
    "f1_score": "f1",
    "roc_auc": "roc_auc",
}


def build_logistic_pipeline() -> Pipeline:
    return Pipeline([
        ("scaler", StandardScaler()),
        ("classifier", LogisticRegression(class_weight="balanced", max_iter=1000, random_state=SEED)),
    ])


def _round(value) -> float:
    return round(float(value), 4)


def _score(model, X_test, y_test) -> dict:
    predicted = model.predict(X_test)
    probability = model.predict_proba(X_test)[:, 1]
    return {
        "confusion_matrix": confusion_matrix(y_test, predicted, labels=[0, 1]).tolist(),
        "metrics": {
            "accuracy": _round(accuracy_score(y_test, predicted)),
            "precision": _round(precision_score(y_test, predicted, zero_division=0)),
            "recall": _round(recall_score(y_test, predicted, zero_division=0)),
            "f1_score": _round(f1_score(y_test, predicted, zero_division=0)),
            "roc_auc": _round(roc_auc_score(y_test, probability)),
        },
    }


def evaluate_no_show() -> dict:
    df = make_no_show_data()
    X_train, X_test, y_train, y_test = split_no_show(df)
    X, y = df.drop(columns=["inasistencia"]), df["inasistencia"]
    builders = {
        "random_forest": build_no_show_pipeline,
        "majority_class": lambda: DummyClassifier(strategy="most_frequent"),
        "logistic_regression": build_logistic_pipeline,
    }
    folds = StratifiedKFold(n_splits=FOLDS, shuffle=True, random_state=SEED)
    models, cross_validation = {}, {}
    for name, build in builders.items():
        model = build().fit(X_train, y_train)
        models[name] = _score(model, X_test, y_test)
        scores = cross_validate(
            build(), X, y, cv=folds, n_jobs=1,
            scoring=SCORING,
        )
        cross_validation[name] = {
            metric: {"mean": _round(scores[f"test_{metric}"].mean()), "std": _round(scores[f"test_{metric}"].std())}
            for metric in METRICS
        }
        if name == "random_forest":
            importances = model.named_steps["classifier"].feature_importances_

    forest, logistic = models["random_forest"]["metrics"], models["logistic_regression"]["metrics"]
    ranked = sorted(zip(X.columns, importances), key=lambda pair: -pair[1])
    return {
        "samples": len(df),
        "train_size": len(y_train),
        "test_size": len(y_test),
        "positive_rate": _round(y_test.mean()),
        "models": models,
        "cross_validation": {"folds": FOLDS, "data": "all samples", "models": cross_validation},
        "feature_importances": {name: _round(value) for name, value in ranked},
        "logistic_matches_or_beats_forest_on": sorted(m for m in METRICS if logistic[m] >= forest[m]),
    }


def evaluate_clustering(df: pd.DataFrame, names: list) -> dict:
    served = fit_clustering(df)
    scaled = served.named_steps["scaler"].transform(df)
    sweep = []
    for k in K_RANGE:
        pipeline = build_clustering_pipeline(k)
        labels = pipeline.fit_predict(df)
        sweep.append({
            "k": k,
            "inertia": _round(pipeline.named_steps["kmeans"].inertia_),
            "silhouette": _round(silhouette_score(scaled, labels)),
        })
    sizes = np.bincount(served.predict(df), minlength=len(names))
    centroids = served.named_steps["scaler"].inverse_transform(served.named_steps["kmeans"].cluster_centers_)
    return {
        "samples": len(df),
        "current_k": len(names),
        "best_silhouette_k": max(sweep, key=lambda row: row["silhouette"])["k"],
        "k_sweep": sweep,
        "clusters": [
            {
                "cluster_id": index,
                "name": name,
                "size": int(sizes[index]),
                "centroid": {column: _round(value) for column, value in zip(df.columns, centroids[index])},
            }
            for index, name in enumerate(names)
        ],
    }


def build_report() -> dict:
    return {
        "synthetic_data": True,
        "statement": STATEMENT,
        "versions": {
            "python": platform.python_version(),
            "scikit-learn": sklearn.__version__,
            "numpy": np.__version__,
            "pandas": pd.__version__,
            "joblib": joblib.__version__,
        },
        "seeds": {name: SEED for name in ("data_generation", "train_test_split", "cross_validation", "models")},
        "test_fraction": TEST_SIZE,
        "no_show": evaluate_no_show(),
        "clustering": {
            "patient": evaluate_clustering(make_patient_data(), PATIENT_CLUSTER_NAMES),
            "stock": evaluate_clustering(make_stock_data(), STOCK_CLUSTER_NAMES),
        },
    }


def _table(header: list, rows: list) -> list:
    lines = [header, ["---"] * len(header), *rows]
    return ["| " + " | ".join(str(cell) for cell in line) + " |" for line in lines] + [""]


def render_markdown(report: dict) -> str:
    forest = report["no_show"]
    lines = ["# ML evidence report", "", report["statement"], ""]
    lines += ["Versions: " + ", ".join(f"{k} {v}" for k, v in report["versions"].items()), ""]
    lines += ["Seeds: " + ", ".join(f"{k}={v}" for k, v in report["seeds"].items()), ""]

    lines += ["## Findings", ""]
    beaten = forest["logistic_matches_or_beats_forest_on"]
    if beaten:
        lines.append(f"- Logistic regression matches or beats the random forest on: {', '.join(beaten)}.")
    else:
        lines.append("- The random forest is above logistic regression on every metric.")
    for name, clustering in report["clustering"].items():
        best = clustering["best_silhouette_k"]
        verdict = "is" if best == clustering["current_k"] else "is not"
        lines.append(f"- {name}: k={clustering['current_k']} {verdict} the best silhouette (best k={best}).")

    lines += ["", "## No-show classification", ""]
    lines += [f"Test size {forest['test_size']}, train size {forest['train_size']}, "
              f"positive rate {forest['positive_rate']}.", ""]
    lines += ["Held-out test split:", ""]
    lines += _table(
        ["model", *METRICS, "TN", "FP", "FN", "TP"],
        [[name, *(model["metrics"][m] for m in METRICS), *model["confusion_matrix"][0], *model["confusion_matrix"][1]]
         for name, model in forest["models"].items()],
    )
    lines += [f"{FOLDS}-fold stratified cross-validation on all samples (mean ± std):", ""]
    lines += _table(
        ["model", *METRICS],
        [[name, *(f"{stats[m]['mean']} ± {stats[m]['std']}" for m in METRICS)]
         for name, stats in forest["cross_validation"]["models"].items()],
    )
    lines += ["Random forest impurity-based feature importances:", ""]
    lines += _table(["feature", "importance"], list(forest["feature_importances"].items()))

    for name, clustering in report["clustering"].items():
        lines += [f"## K-Means: {name} ({clustering['samples']} samples)", ""]
        lines += _table(["k", "inertia", "silhouette"],
                        [[row["k"], row["inertia"], row["silhouette"]] for row in clustering["k_sweep"]])
        columns = list(clustering["clusters"][0]["centroid"])
        lines += [f"Clusters at k={clustering['current_k']}, centroids in original units:", ""]
        lines += _table(
            ["id", "name", "size", *columns],
            [[c["cluster_id"], c["name"], c["size"], *c["centroid"].values()] for c in clustering["clusters"]],
        )
    return "\n".join(lines)


def main() -> None:
    parser = argparse.ArgumentParser(description="Write the ML evidence report (synthetic data).")
    parser.add_argument("output_dir", help="directory for evidence.json and evidence.md")
    output_dir = parser.parse_args().output_dir
    report = build_report()
    os.makedirs(output_dir, exist_ok=True)
    outputs = {
        "evidence.json": json.dumps(report, indent=2, ensure_ascii=False) + "\n",
        "evidence.md": render_markdown(report),
    }
    for name, content in outputs.items():
        with open(os.path.join(output_dir, name), "w", encoding="utf-8", newline="\n") as handle:
            handle.write(content)


if __name__ == "__main__":
    main()
