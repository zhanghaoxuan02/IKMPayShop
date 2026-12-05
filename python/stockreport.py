#!/usr/bin/env python3
"""库存报表与低库存预警。

示例：
    python stockreport.py
    python stockreport.py --threshold 20
    python stockreport.py --json

退出码：有商品触发预警时返回 1（便于监控脚本判断）。
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.db import connect


def main() -> int:
    parser = argparse.ArgumentParser(description="库存报表与预警")
    parser.add_argument("--threshold", type=int, default=5, help="低库存阈值（默认 5）")
    parser.add_argument("--json", action="store_true", help="以 JSON 输出，便于对接监控系统")
    args = parser.parse_args()

    conn = connect()

    rows = conn.execute(
        """
        SELECT p.id, p.name, p.status, p.price,
               SUM(CASE WHEN c.status = 0 THEN 1 ELSE 0 END) AS avail,
               SUM(CASE WHEN c.status = 1 THEN 1 ELSE 0 END) AS locked,
               SUM(CASE WHEN c.status = 2 THEN 1 ELSE 0 END) AS sold
        FROM products p
        LEFT JOIN cards c ON c.product_id = p.id
        GROUP BY p.id
        ORDER BY p.sort_order ASC, p.id ASC
        """
    ).fetchall()

    data = []
    alerts = []
    for row in rows:
        item = {
            "id": row["id"],
            "name": row["name"],
            "status": "上架" if row["status"] == 1 else "下架",
            "price": row["price"],
            "avail": row["avail"] or 0,
            "locked": row["locked"] or 0,
            "sold": row["sold"] or 0,
        }
        data.append(item)
        if row["status"] == 1 and item["avail"] < args.threshold:
            alerts.append(item)

    if args.json:
        print(json.dumps({"products": data, "alerts": alerts, "threshold": args.threshold},
                         ensure_ascii=False, indent=2))
    else:
        print(f"{'ID':<5}{'商品':<28}{'状态':<6}{'可用':>6}{'锁定':>6}{'已售':>6}")
        print("-" * 60)
        for item in data:
            name = item["name"]
            name = name if len(name) <= 12 else name[:11] + "…"
            # 中文按 2 个字符宽度估算，保证列对齐
            pad = 28 - sum(2 if ord(ch) > 127 else 1 for ch in name)
            print(f"{item['id']:<5}{name}{' ' * max(1, pad)}{item['status']:<6}"
                  f"{item['avail']:>6}{item['locked']:>6}{item['sold']:>6}")

        print()
        if alerts:
            print(f"⚠ 低库存预警（可用库存 < {args.threshold}）：")
            for item in alerts:
                print(f"  - {item['name']}（ID {item['id']}）：可用 {item['avail']} 条")
        else:
            print("✓ 所有上架商品库存充足")

    conn.close()
    return 1 if alerts else 0


if __name__ == "__main__":
    raise SystemExit(main())
