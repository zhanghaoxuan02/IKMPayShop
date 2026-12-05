#!/usr/bin/env python3
"""销售报表：按天统计销售额、订单量，以及热销商品排行。

示例：
    python salesreport.py
    python salesreport.py --days 30
    python salesreport.py --json
"""

from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timedelta
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.db import connect


def main() -> int:
    parser = argparse.ArgumentParser(description="销售报表")
    parser.add_argument("--days", type=int, default=7, help="统计天数（默认 7）")
    parser.add_argument("--top", type=int, default=5, help="热销商品数量（默认 5）")
    parser.add_argument("--json", action="store_true", help="以 JSON 输出")
    args = parser.parse_args()

    conn = connect()
    start = (datetime.now() - timedelta(days=args.days - 1)).strftime("%Y-%m-%d 00:00:00")

    daily = conn.execute(
        """
        SELECT substr(paid_at, 1, 10) AS day,
               COUNT(*) AS orders,
               COALESCE(SUM(pay_amount), 0) AS amount
        FROM orders
        WHERE status = 1 AND paid_at >= ?
        GROUP BY day
        ORDER BY day ASC
        """,
        (start,),
    ).fetchall()

    top_products = conn.execute(
        """
        SELECT oi.product_name,
               SUM(oi.quantity) AS qty,
               SUM(oi.subtotal) AS amount
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        WHERE o.status = 1 AND o.paid_at >= ?
        GROUP BY oi.product_name
        ORDER BY qty DESC, amount DESC
        LIMIT ?
        """,
        (start, args.top),
    ).fetchall()

    totals = conn.execute(
        """
        SELECT COUNT(*) AS orders,
               COALESCE(SUM(pay_amount), 0) AS amount,
               COALESCE(AVG(pay_amount), 0) AS avg_amount
        FROM orders
        WHERE status = 1 AND paid_at >= ?
        """,
        (start,),
    ).fetchone()

    # 转化率：已支付 / 全部下单
    created = conn.execute(
        "SELECT COUNT(*) FROM orders WHERE created_at >= ?", (start,)
    ).fetchone()[0]

    if args.json:
        print(json.dumps({
            "days": args.days,
            "start": start,
            "daily": [dict(r) for r in daily],
            "top_products": [dict(r) for r in top_products],
            "totals": dict(totals),
            "orders_created": created,
        }, ensure_ascii=False, indent=2))
        conn.close()
        return 0

    print(f"统计区间：{start[:10]} ~ 今天（共 {args.days} 天）\n")

    print(f"{'日期':<14}{'订单数':>8}{'销售额':>14}")
    print("-" * 38)
    for row in daily:
        print(f"{row['day']:<14}{row['orders']:>8}{row['amount']:>14.2f}")
    if not daily:
        print("（区间内没有已支付订单）")

    print()
    print(f"成交订单：{totals['orders']} 笔")
    print(f"销售总额：¥{totals['amount']:.2f}")
    print(f"客单均价：¥{totals['avg_amount']:.2f}")
    if created > 0:
        print(f"支付转化：{totals['orders']}/{created} = {totals['orders'] / created * 100:.1f}%")

    print(f"\n热销商品 TOP {args.top}")
    print("-" * 38)
    for i, row in enumerate(top_products, start=1):
        print(f"{i}. {row['product_name']}  × {row['qty']}  ¥{row['amount']:.2f}")
    if not top_products:
        print("（暂无数据）")

    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
