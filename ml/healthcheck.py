"""Prints the Python and library versions as JSON (php artisan ml:health)."""
import importlib
import json
import platform
import sys

LIBS = {
    "sklearn": "scikit-learn",
    "pandas": "pandas",
    "numpy": "numpy",
    "scipy": "scipy",
    "joblib": "joblib",
    "vaderSentiment": "vaderSentiment",
    "segno": "segno",
}


def main():
    report = {"python": platform.python_version(), "executable": sys.executable, "libraries": {}, "ok": True}
    for module, name in LIBS.items():
        try:
            mod = importlib.import_module(module)
            version = getattr(mod, "__version__", None)
            if version is None and module == "vaderSentiment":
                from importlib.metadata import version as dist_version
                version = dist_version("vaderSentiment")
            report["libraries"][name] = version or "installed"
        except Exception as exc:  # noqa: BLE001 - report every missing library
            report["libraries"][name] = None
            report["ok"] = False
            report.setdefault("errors", []).append(f"{name}: {exc}")
    print(json.dumps(report))
    return 0 if report["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
