#!/usr/bin/env python3
"""写入演示数据（演示账号 / 分类 / 商品 / 卡密 / 优惠码），用于本地体验完整流程。

示例：
    python seed_demo.py          # 确保演示账号存在；仅当数据库为空时写入商品与卡密
    python seed_demo.py --force  # 强制再写入一批演示卡密
"""

from __future__ import annotations

import argparse
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ikmshop.cards import generate_code
from ikmshop.db import connect, now

CATEGORIES = ["游戏点卡", "软件授权", "会员订阅"]

PRODUCTS = [
    {
        "category": "游戏点卡",
        "name": "示例游戏点卡 30 元",
        "subtitle": "官方直充 · 即时到账",
        "price": 29.90,
        "cards": 20,
        "description": (
            "演示商品：支付成功后，订单页面会立即显示卡密。\n"
            "实际运营时，请在「管理后台 → 卡密库存」导入真实卡密。"
        ),
    },
    {
        "category": "软件授权",
        "name": "示例软件月卡",
        "subtitle": "30 天授权 · 支持换绑",
        "price": 15.00,
        "cards": 30,
        "description": "演示商品：用于验证下单、支付、发卡全流程。",
    },
    {
        "category": "会员订阅",
        "name": "示例会员季卡",
        "subtitle": "90 天会员权益",
        "price": 45.00,
        "cards": 10,
        "description": "演示商品：库存较少，可用来观察低库存预警。",
    },
]

COUPONS = [
    {"code": "WELCOME5", "type": "fixed", "value": 5.0, "min_amount": 20.0},
    {"code": "VIP88", "type": "percent", "value": 88.0, "min_amount": 0.0},
]

# 演示前台账号：邮箱 demo@ikmpayshop.com / 密码 demo123456
# password_hash 为 PHP password_hash('demo123456', PASSWORD_DEFAULT) 生成的 bcrypt 值，
# 与后台登录校验完全兼容（PHP 的 password_verify 可直接验证）。
DEMO_USER = {
    "email": "demo@ikmpayshop.com",
    "password": "demo123456",
    "password_hash": "$2y$12$zsNZI2QcEptT2UaKsFLT4u4l99jksMDlXgen.YK2WUnBrc4NdOkw2",
}


def ensure_demo_user(conn, ts: str) -> None:
    """确保演示账号存在（幂等，已存在则不改动其密码与状态）。"""
    has_table = conn.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'users'"
    ).fetchone()
    if not has_table:
        print("未找到 users 表（数据库结构过旧），跳过演示账号。")
        return

    row = conn.execute("SELECT id FROM users WHERE email = ?", (DEMO_USER["email"],)).fetchone()
    if row:
        print(f"演示账号已存在：{DEMO_USER['email']}（ID {row['id']}），未做改动。")
        return

    cur = conn.execute(
        """INSERT INTO users (email, password_hash, email_verified, status, created_at)
           VALUES (?, ?, 1, 1, ?)""",
        (DEMO_USER["email"], DEMO_USER["password_hash"], ts),
    )
    print(f"已创建演示账号：{DEMO_USER['email']} / {DEMO_USER['password']}（ID {cur.lastrowid}）")


def main() -> int:
    parser = argparse.ArgumentParser(description="写入演示数据")
    parser.add_argument("--force", action="store_true", help="即使已有数据也继续写入卡密")
    args = parser.parse_args()

    conn = connect()
    ts = now()

    # 演示账号无论数据库是否已有商品都会补齐
    ensure_demo_user(conn, ts)
    conn.commit()

    existing = conn.execute("SELECT COUNT(*) FROM products").fetchone()[0]
    if existing > 0 and not args.force:
        print(f"数据库中已有 {existing} 个商品，未做任何改动。")
        print("如需追加演示卡密，请加 --force 参数。")
        conn.close()
        return 0

    conn.execute("BEGIN")
    try:
        # 分类
        cat_ids: dict[str, int] = {}
        for name in CATEGORIES:
            row = conn.execute("SELECT id FROM categories WHERE name = ?", (name,)).fetchone()
            if row:
                cat_ids[name] = row["id"]
            else:
                cur = conn.execute(
                    "INSERT INTO categories (name, sort_order, created_at) VALUES (?, ?, ?)",
                    (name, len(cat_ids), ts),
                )
                cat_ids[name] = cur.lastrowid

        # 商品 + 卡密
        for index, item in enumerate(PRODUCTS):
            row = conn.execute("SELECT id FROM products WHERE name = ?", (item["name"],)).fetchone()
            if row:
                product_id = row["id"]
            else:
                cur = conn.execute(
                    """INSERT INTO products
                       (category_id, name, subtitle, description, price, status, sort_order, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)""",
                    (cat_ids[item["category"]], item["name"], item["subtitle"],
                     item["description"], item["price"], index, ts, ts),
                )
                product_id = cur.lastrowid

            codes = {generate_code(length=16, prefix="IKM") for _ in range(item["cards"])}
            conn.executemany(
                "INSERT OR IGNORE INTO cards (product_id, card_code, note, status, created_at) VALUES (?, ?, ?, 0, ?)",
                [(product_id, code, "演示数据", ts) for code in codes],
            )
            print(f"商品「{item['name']}」(ID {product_id})：写入 {len(codes)} 条演示卡密")

        # 优惠码
        for coupon in COUPONS:
            conn.execute(
                """INSERT OR IGNORE INTO coupons
                   (code, type, value, min_amount, max_uses, used_count, status, created_at)
                   VALUES (?, ?, ?, ?, 0, 0, 1, ?)""",
                (coupon["code"], coupon["type"], coupon["value"], coupon["min_amount"], ts),
            )

        conn.commit()
    except Exception:
        conn.rollback()
        raise

    print("\n演示数据写入完成：")
    print(f"  前台账号：{DEMO_USER['email']} / {DEMO_USER['password']}")
    print("  优惠码：WELCOME5（满 20 减 5）、VIP88（全场 8.8 折）")
    print("  前台地址：http://127.0.0.1:8080/")
    print("  后台地址：http://127.0.0.1:8080/admin/  （admin / admin123）")
    conn.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
