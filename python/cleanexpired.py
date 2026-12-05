#!/usr/bin/env python3
"""取消超时未支付订单，并释放被锁定的卡密。

可加入系统计划任务（Windows 任务计划程序 / Linux cron）定时执行，例如每 5 分钟一次：
    python cleanexpired.py

网站自身在访问首页/订单页时也会做惰性清理，本脚本用于保证无人访问时也能及时释放库存。
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.db import connect, now


def main() -> int:
    conn = connect()
    ts = now()

    expired = conn.execute(
        "SELECT id, order_no FROM orders WHERE status = 0 AND expire_at <= ?", (ts,)
    ).fetchall()

    if not expired:
        print(f"[{ts}] 没有超时订单")
        conn.close()
        return 0

    cancelled = 0
    released = 0

    conn.execute("BEGIN")
    try:
        for order in expired:
            cur = conn.execute(
                "UPDATE orders SET status = 2, cancelled_at = ? WHERE id = ? AND status = 0",
                (ts, order["id"]),
            )
            if cur.rowcount == 0:
                continue  # 已被并发处理

            rel = conn.execute(
                "UPDATE cards SET status = 0, order_id = NULL WHERE order_id = ? AND status = 1",
                (order["id"],),
            )
            released += rel.rowcount
            cancelled += 1
            print(f"  取消订单 {order['order_no']}，释放卡密 {rel.rowcount} 条")

        conn.commit()
    except Exception:
        conn.rollback()
        raise

    print(f"[{ts}] 共取消 {cancelled} 笔超时订单，释放 {released} 条卡密")
    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
