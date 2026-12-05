#!/usr/bin/env python3
"""从文本/CSV 文件批量导入卡密。

文件格式：每行一条卡密，可选「卡密----备注」「卡密,备注」「卡密<TAB>备注」。

示例：
    python cardimport.py --product-id 1 --file codes.txt --note "2026-12 批次"
    python cardimport.py --product-id 1 --file codes.txt --dry-run
"""

from __future__ import annotations

import argparse
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.cards import parse_card_line
from ikmshop.db import connect, now, require_product


def main() -> int:
    parser = argparse.ArgumentParser(description="批量导入卡密")
    parser.add_argument("--product-id", type=int, required=True, help="目标商品 ID")
    parser.add_argument("--file", required=True, help="卡密文件路径（txt / csv）")
    parser.add_argument("--note", default="", help="默认备注")
    parser.add_argument("--dry-run", action="store_true", help="只校验不写库")
    args = parser.parse_args()

    file_path = Path(args.file)
    if not file_path.exists():
        raise SystemExit(f"文件不存在：{file_path}")

    conn = connect()
    product = require_product(conn, args.product_id)

    lines = file_path.read_text(encoding="utf-8-sig", errors="replace").splitlines()

    inserted = 0
    skipped = 0
    ts = now()

    conn.execute("BEGIN")
    try:
        for raw in lines:
            line = raw.strip()
            if not line or line.lower().startswith("card_code"):
                continue  # 空行与表头

            code, note = parse_card_line(line, args.note)
            if not code or len(code) > 200:
                skipped += 1
                continue

            cur = conn.execute(
                "INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at) VALUES (?, ?, ?, 0, ?)",
                (args.product_id, code, note[:100], ts),
            )
            if cur.rowcount > 0:
                inserted += 1
            else:
                skipped += 1  # 重复卡密

        if args.dry_run:
            conn.rollback()
            print(f"[试运行] 商品「{product['name']}」：可导入 {inserted} 条，跳过 {skipped} 条（未写库）")
        else:
            conn.commit()
            print(f"商品「{product['name']}」：成功导入 {inserted} 条，跳过 {skipped} 条")
    except Exception:
        conn.rollback()
        raise

    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
