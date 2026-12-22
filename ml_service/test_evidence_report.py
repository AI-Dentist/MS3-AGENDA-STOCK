import json
import os
import subprocess
import sys

import pytest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

SCRIPT = os.path.join(HERE, "evidence_report.py")
MODELS = os.path.join(HERE, "models")


def run_report(*args):
    env = {**os.environ, "PYTHONDONTWRITEBYTECODE": "1", "OMP_NUM_THREADS": "2"}
    return subprocess.run(
        [sys.executable, SCRIPT, *args], env=env, capture_output=True,
        text=True, encoding="utf-8", timeout=600,
    )


def read(directory, name):
    with open(os.path.join(directory, name), "rb") as handle:
        return handle.read()


def snapshot_models():
    return {name: read(MODELS, name) for name in sorted(os.listdir(MODELS))}


@pytest.fixture(scope="module")
def runs(tmp_path_factory):
    before = snapshot_models()
    directories = [str(tmp_path_factory.mktemp(name) / "out") for name in ("a", "b")]
    for directory in directories:
        result = run_report(directory)
        assert result.returncode == 0, result.stderr
    assert snapshot_models() == before
    return directories


@pytest.fixture(scope="module")
def report(runs):
    return json.loads(read(runs[0], "evidence.json"))


def test_two_runs_are_byte_identical(runs):
    for name in ("evidence.json", "evidence.md"):
        assert read(runs[0], name) == read(runs[1], name)


def test_synthetic_statement_versions_and_seeds(runs, report):
    assert report["synthetic_data"] is True
    assert "not clinical performance" in report["statement"]
    assert report["statement"] in read(runs[0], "evidence.md").decode("utf-8")
    assert {"python", "scikit-learn", "numpy", "pandas"} <= set(report["versions"])
    assert set(report["seeds"].values()) == {42}


def test_confusion_matrices_sum_to_test_size(report):
    forest = report["no_show"]
    assert forest["test_size"] == 400
    for model in forest["models"].values():
        assert sum(map(sum, model["confusion_matrix"])) == forest["test_size"]


def test_baselines_use_the_same_split(report):
    forest = report["no_show"]
    models = forest["models"]
    assert set(models) == {"random_forest", "majority_class", "logistic_regression"}
    supports = {tuple(map(sum, model["confusion_matrix"])) for model in models.values()}
    assert len(supports) == 1
    positives = supports.pop()[1]
    assert forest["positive_rate"] == round(positives / 400, 4)
    assert models["majority_class"]["metrics"]["accuracy"] == round(1 - positives / 400, 4)

    from sklearn.metrics import roc_auc_score
    from evidence_report import build_logistic_pipeline
    from train_models import make_no_show_data, split_no_show

    X_train, X_test, y_train, y_test = split_no_show(make_no_show_data())
    logistic = build_logistic_pipeline().fit(X_train, y_train)
    auc = roc_auc_score(y_test, logistic.predict_proba(X_test)[:, 1])
    assert models["logistic_regression"]["metrics"]["roc_auc"] == round(float(auc), 4)


def test_forest_matches_model_card(report):
    card = json.loads(read(MODELS, "model_card.json"))["modelos"]
    metrics = report["no_show"]["models"]["random_forest"]["metrics"]
    assert metrics == card["no_show_prediction"]["metricas"]
    for key in ("patient", "stock"):
        current = report["clustering"][key]
        row = next(row for row in current["k_sweep"] if row["k"] == current["current_k"])
        assert row["silhouette"] == card[f"{key}_clustering"]["metricas"]["silhouette_score"]


def test_cross_validation_and_importances(report):
    forest = report["no_show"]
    assert forest["cross_validation"]["folds"] == 5
    for name in forest["models"]:
        for stats in forest["cross_validation"]["models"][name].values():
            assert 0 <= stats["mean"] <= 1 and stats["std"] >= 0
    importances = forest["feature_importances"]
    assert len(importances) == 8
    assert sum(importances.values()) == pytest.approx(1, abs=1e-3)


@pytest.mark.parametrize("key,size,features", [("patient", 800, 4), ("stock", 350, 3)])
def test_k_range_and_current_clusters(report, key, size, features):
    clustering = report["clustering"][key]
    assert [row["k"] for row in clustering["k_sweep"]] == list(range(2, 9))
    assert clustering["current_k"] == 3
    assert len(clustering["clusters"]) == 3
    assert sum(cluster["size"] for cluster in clustering["clusters"]) == size
    assert all(len(cluster["centroid"]) == features for cluster in clustering["clusters"])


def test_findings_are_stated_as_they_come(runs, report):
    markdown = read(runs[0], "evidence.md").decode("utf-8")
    models = report["no_show"]["models"]
    forest = models["random_forest"]["metrics"]
    logistic = models["logistic_regression"]["metrics"]
    beaten = sorted(name for name in forest if logistic[name] >= forest[name])
    assert report["no_show"]["logistic_matches_or_beats_forest_on"] == beaten
    if beaten:
        assert "Logistic regression matches or beats the random forest" in markdown
    for key in ("patient", "stock"):
        clustering = report["clustering"][key]
        best = max(clustering["k_sweep"], key=lambda row: row["silhouette"])["k"]
        assert clustering["best_silhouette_k"] == best
        if best != 3:
            assert f"{key}: k=3 is not the best silhouette (best k={best})" in markdown


def test_output_directory_is_required():
    result = run_report()
    assert result.returncode == 2
    assert result.stdout == ""
    assert "output_dir" in result.stderr
