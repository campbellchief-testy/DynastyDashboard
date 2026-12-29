"""Stable repository and runtime paths shared by application modules."""

import os
from pathlib import Path


PACKAGE_ROOT = Path(__file__).resolve().parent
PROJECT_ROOT = PACKAGE_ROOT.parent

DATA_ROOT = Path(os.environ.get("DASHBOARD_DATA_DIR") or PROJECT_ROOT).resolve()
