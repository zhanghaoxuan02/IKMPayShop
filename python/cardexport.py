#!/usr/bin/env python3
"""导出卡密到 CSV。

示例：
    python cardexport.py --product-id 1 --status 0 --out stock.csv
    python cardexport.py --out all.csv
"""

from __future__ import annotations

import argparse
import csv
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.db import connect

STATUS_TEXT = {0: "未售", 1: "锁定中", 2: "已售"}


def main() -> int:
    parser = argparse.ArgumentParser(description="导出卡密")
    parser.add_argument("--product-id", type=int, default=0, help="商品 ID（0 = 全部）")
    parser.add_argument("--status", default="", choices=["", "0", "1", "2"], help="状态：0未售 1锁定 2已售")
    parser.add_argument("--out", required=True, help="输出 CSV 路径")
    args = parser.parse_args()

    conn = connect()

    sql = (
        "SELECT c.id, c.card_code, c.note, c.status, c.created_at, c.sold_at, "
        "p.name AS product_name, o.order_no "
        "FROM cards c "
        "LEFT JOIN products p ON p.id = c.product_id "
        "LEFT JOIN orders o ON o.id = c.order_id "
        "WHERE 1=1"
    )
    params: list = []

    if args.product_id > 0:
        sql += " AND c.product_id = ?"
        params.append(args.product_id)
    if args.status != "":
        sql += " AND c.status = ?"
        params.append(int(args.status))

    sql += " ORDER BY c.id ASC"
    rows = conn.execute(sql, params).fetchall()

    out_path = Path(args.out)
    out_path.parent.mkdir(parents=True, exist_ok=True)
    with out_path.open("w", newline="", encoding="utf-8-sig") as f:
        writer = csv.writer(f)
        writer.writerow(["id", "card_code", "note", "status", "product", "order_no", "created_at", "sold_at"])
        for row in rows:
            writer.writerow([
                row["id"],
                row["card_code"],
                row["note"],
                STATUS_TEXT.get(row["status"], row["status"]),
                row["product_name"] or "",
                row["order_no"] or "",
                row["created_at"],
                row["sold_at"] or "",
            ])

    print(f"已导出 {len(rows)} 条卡密到：{out_path}")
    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
