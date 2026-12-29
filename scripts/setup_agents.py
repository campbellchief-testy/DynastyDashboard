"""Build and validate private Python environments without touching system packages."""
from __future__ import annotations

import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHECK = """
import sqlite3, ssl, httpx, bs4, anthropic, openai, dotenv, lxml.etree
from dynasty_dashboard import (orchestrator, refresh_values, predictions_generate_markets,
                               prediction_settlement_agent, weekly)
from zoneinfo import ZoneInfo
ZoneInfo("America/New_York")
from pathlib import Path
assert orchestrator.PROJECT_ROOT == Path.cwd()
assert orchestrator.DATA_ROOT.is_dir()
"""


def execute(command: list[str], env: dict[str, str]) -> None:
    subprocess.run(command, cwd=ROOT, env=env, check=True, stdout=sys.stderr, timeout=600)


def setup(home: Path, previous: str, rebuild: bool) -> Path:
    if sys.version_info < (3, 11):
        raise RuntimeError("Install Python 3.11+ with venv and ensurepip.")
    os.umask(0o077)
    base = home / "python"
    if base.is_symlink():
        raise RuntimeError("Refusing a symlinked environment directory")
    base.mkdir(exist_ok=True)
    requirements = ROOT / "requirements.txt"
    identity = hashlib.sha256(requirements.read_bytes() + sys.version.encode() + os.fsencode(sys.executable)).hexdigest()
    env = {
        "HOME": str(home), "PATH": os.defpath, "PYTHONDONTWRITEBYTECODE": "1",
        "PYTHONNOUSERSITE": "1", "DYNASTY_HOME": str(home),
        "DASHBOARD_DATA_DIR": str(home / "agent-data"), "PYTHON_DOTENV_DISABLED": "1",
        "PIP_DISABLE_PIP_VERSION_CHECK": "1", "PIP_NO_INPUT": "1",
    }

    def verify(python: Path) -> None:
        execute([str(python), "-m", "pip", "check"], env)
        execute([str(python), "-c", CHECK], env)

    current = Path(previous)
    if not rebuild and current.is_absolute() and current.parent.parent.parent == base and current.is_file():
        marker = current.parent.parent / ".ready"
        if marker.is_file() and marker.read_text() == identity:
            try:
                verify(current)
                print("Python environment verified and reused.", file=sys.stderr)
                return current
            except (OSError, subprocess.CalledProcessError):
                print("Environment verification failed. Building a replacement.", file=sys.stderr)

    target = Path(tempfile.mkdtemp(prefix="agents-", dir=base))
    try:
        python = target / "bin" / "python"
        execute([sys.executable, "-I", "-m", "venv", str(target)], env)
        execute([str(python), "-m", "pip", "install", "--quiet", "--prefer-binary", "-r", str(requirements)], env)
        verify(python)
        (target / ".ready").write_text(identity)
        return python
    except BaseException:
        shutil.rmtree(target, ignore_errors=True)
        raise


if __name__ == "__main__":
    try:
        print(json.dumps({"python": str(setup(Path(sys.argv[1]), sys.argv[2], sys.argv[3] == "rebuild"))}))
    except (RuntimeError, OSError, subprocess.SubprocessError) as exc:
        sys.exit(f"Python setup failed: {exc}. Check python3-venv, PyPI connectivity and disk space.")
