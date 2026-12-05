#!/usr/bin/env python3
"""数据库在线备份（不中断网站运行）。

示例：
    python backup.py
    python backup.py --keep 30
    python backup.py --out D:/backup/ikmpayshop.sqlite
"""

from __future__ import annotations

import argparse
import sqlite3
import sys
from datetime import datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.db import ROOT, db_path


def main() -> int:
    parser = argparse.ArgumentParser(description="数据库备份")
    parser.add_argument("--out", default="", help="指定备份文件路径（默认写入 data/backups/）")
    parser.add_argument("--keep", type=int, default=10, help="保留最近多少份备份（默认 10，0 = 不清理）")
    args = parser.parse_args()

    source = db_path()
    if not source.exists():
        raise SystemExit(f"数据库不存在：{source}")

    if args.out:
        target = Path(args.out)
    else:
        stamp = datetime.now().strftime("%Y%m%d_%H%M%S")
        target = ROOT / "data" / "backups" / f"ikmpayshop_{stamp}.sqlite"

    target.parent.mkdir(parents=True, exist_ok=True)

    # 使用 SQLite 官方在线备份 API，保证 WAL 模式下也能拿到一致快照
    src = sqlite3.connect(str(source))
    dst = sqlite3.connect(str(target))
    try:
        with dst:
            src.backup(dst)
    finally:
        src.close()
        dst.close()

    size_kb = target.stat().st_size / 1024
    print(f"备份完成：{target}（{size_kb:.1f} KB）")

    # 清理旧备份
    if args.keep > 0 and not args.out:
        backups = sorted(
            (ROOT / "data" / "backups").glob("ikmpayshop_*.sqlite"),
            key=lambda p: p.stat().st_mtime,
            reverse=True,
        )
        for old in backups[args.keep:]:
            old.unlink()
            print(f"已清理旧备份：{old.name}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
