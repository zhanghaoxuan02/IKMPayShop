"""数据库连接与通用工具。"""

from __future__ import annotations

import os
import sqlite3
from datetime import datetime
from pathlib import Path

# 项目根目录：python/ikmshop/db.py -> 上两级
ROOT = Path(__file__).resolve().parents[2]
DEFAULT_DB = ROOT / "data" / "ikmpayshop.sqlite"


def db_path() -> Path:
    """返回数据库文件路径（环境变量优先）。"""
    env = os.environ.get("IKMSHOP_DB")
    return Path(env) if env else DEFAULT_DB


def connect(path: str | Path | None = None) -> sqlite3.Connection:
    """打开数据库连接；数据库不存在时给出明确提示。"""
    target = Path(path) if path else db_path()
    if not target.exists():
        raise SystemExit(
            f"数据库不存在：{target}\n"
            "请先启动一次网站（.\\start.ps1）让 PHP 自动建库，或用 IKMSHOP_DB 指定路径。"
        )

    conn = sqlite3.connect(str(target))
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA busy_timeout = 5000")
    return conn


def now() -> str:
    """与网站保持一致的时间格式：YYYY-MM-DD HH:MM:SS"""
    return datetime.now().strftime("%Y-%m-%d %H:%M:%S")


def today() -> str:
    return datetime.now().strftime("%Y-%m-%d")


def get_product(conn: sqlite3.Connection, product_id: int) -> sqlite3.Row | None:
    return conn.execute("SELECT * FROM products WHERE id = ?", (product_id,)).fetchone()


def require_product(conn: sqlite3.Connection, product_id: int) -> sqlite3.Row:
    product = get_product(conn, product_id)
    if product is None:
        raise SystemExit(f"商品不存在：id={product_id}")
    return product
