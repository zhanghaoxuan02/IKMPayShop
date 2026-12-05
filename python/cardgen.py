#!/usr/bin/env python3
"""批量生成卡密并写入库存。

示例：
    python cardgen.py --product-id 1 --count 100 --prefix IKM --length 16
    python cardgen.py --product-id 1 --count 20 --out codes.csv --dry-run
"""

from __future__ import annotations

import argparse
import csv
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.cards import generate_code
from ikmshop.db import connect, now, require_product


def main() -> int:
    parser = argparse.ArgumentParser(description="批量生成卡密")
    parser.add_argument("--product-id", type=int, required=True, help="目标商品 ID")
    parser.add_argument("--count", type=int, default=10, help="生成数量（默认 10）")
    parser.add_argument("--prefix", default="", help="卡密前缀，如 IKM")
    parser.add_argument("--length", type=int, default=16, help="随机部分长度（默认 16）")
    parser.add_argument("--note", default="", help="统一备注")
    parser.add_argument("--out", default="", help="同时导出到 CSV 文件")
    parser.add_argument("--dry-run", action="store_true", help="只生成不写库")
    args = parser.parse_args()

    if args.count < 1 or args.count > 100000:
        raise SystemExit("生成数量需在 1 ~ 100000 之间")

    conn = connect()
    product = require_product(conn, args.product_id)

    # 预先读取已有卡密，避免重复
    existing = {row[0] for row in conn.execute("SELECT card_code FROM cards")}

    codes: list[str] = []
    attempts = 0
    while len(codes) < args.count and attempts < args.count * 5:
        attempts += 1
        code = generate_code(length=args.length, prefix=args.prefix)
        if code in existing:
            continue
        existing.add(code)
        codes.append(code)

    if len(codes) < args.count:
        print(f"[警告] 仅生成了 {len(codes)} 条不重复卡密，请检查随机长度设置", file=sys.stderr)

    if args.dry_run:
        print(f"[试运行] 将为商品「{product['name']}」生成 {len(codes)} 条卡密（未写库）")
    else:
        ts = now()
        conn.executemany(
            "INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at) VALUES (?, ?, ?, 0, ?)",
            [(args.product_id, code, args.note, ts) for code in codes],
        )
        conn.commit()
        print(f"已为商品「{product['name']}」写入 {len(codes)} 条卡密")

    if args.out:
        out_path = Path(args.out)
        out_path.parent.mkdir(parents=True, exist_ok=True)
        with out_path.open("w", newline="", encoding="utf-8-sig") as f:
            writer = csv.writer(f)
            writer.writerow(["card_code", "note"])
            writer.writerows([(code, args.note) for code in codes])
        print(f"已导出到：{out_path}")

    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
