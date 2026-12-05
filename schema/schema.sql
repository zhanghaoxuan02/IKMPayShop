-- ============================================================
-- IKMPayShop 数据库结构（SQLite）
-- 时间字段统一使用本地时间字符串 'Y-m-d H:i:s'，便于字典序比较
-- ============================================================

PRAGMA foreign_keys = ON;

-- 系统设置（键值对）
CREATE TABLE IF NOT EXISTS settings (
  key   TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT ''
);

-- 数据库升级记录
CREATE TABLE IF NOT EXISTS schema_migrations (
  version    INTEGER PRIMARY KEY,
  applied_at TEXT NOT NULL
);

-- 管理员
CREATE TABLE IF NOT EXISTS admins (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  username      TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  last_login_at TEXT,
  created_at    TEXT NOT NULL
);

-- 注册用户（邮箱 + 密码）
CREATE TABLE IF NOT EXISTS users (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  email          TEXT NOT NULL UNIQUE,
  password_hash  TEXT NOT NULL,
  email_verified INTEGER NOT NULL DEFAULT 1,
  status         INTEGER NOT NULL DEFAULT 1,   -- 1=正常 0=禁用
  last_login_at  TEXT,
  created_at     TEXT NOT NULL
);

-- 邮箱验证码（注册 / 找回密码）
CREATE TABLE IF NOT EXISTS email_codes (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  email      TEXT NOT NULL,
  code       TEXT NOT NULL,
  purpose    TEXT NOT NULL DEFAULT 'register',  -- register / reset
  expire_at  TEXT NOT NULL,
  used       INTEGER NOT NULL DEFAULT 0,
  ip         TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_email_codes_lookup ON email_codes(email, purpose, used);

-- 商品分类
CREATE TABLE IF NOT EXISTS categories (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  name       TEXT NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
);

-- 商品
CREATE TABLE IF NOT EXISTS products (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL,
  name        TEXT NOT NULL,
  subtitle    TEXT NOT NULL DEFAULT '',
  description TEXT NOT NULL DEFAULT '',
  price       REAL NOT NULL DEFAULT 0,
  image_url   TEXT NOT NULL DEFAULT '',
  status      INTEGER NOT NULL DEFAULT 1,      -- 1=上架 0=下架
  sort_order  INTEGER NOT NULL DEFAULT 0,
  sales       INTEGER NOT NULL DEFAULT 0,      -- 累计销量（支付成功后累加）
  created_at  TEXT NOT NULL,
  updated_at  TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_products_cat ON products(category_id, status);

-- 卡密库存
CREATE TABLE IF NOT EXISTS cards (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  product_id   INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
  card_code    TEXT NOT NULL,                    -- 卡密内容，如 "IKM-8F3A-92KD"
  note         TEXT NOT NULL DEFAULT '',         -- 备注，如 "批次2026-12"
  status       INTEGER NOT NULL DEFAULT 0,       -- 0=未售 1=已锁定(待支付) 2=已售
  order_id     INTEGER,
  created_at   TEXT NOT NULL,
  sold_at      TEXT,
  activated_at TEXT,                             -- 被站长工具核销/激活的时间
  machine_code TEXT NOT NULL DEFAULT '',         -- 激活时上报的机器码
  activate_ip  TEXT NOT NULL DEFAULT ''          -- 激活请求来源 IP
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_cards_code ON cards(card_code);
CREATE INDEX IF NOT EXISTS idx_cards_product_status ON cards(product_id, status);
CREATE INDEX IF NOT EXISTS idx_cards_order ON cards(order_id);
CREATE INDEX IF NOT EXISTS idx_cards_activated ON cards(activated_at);

-- 优惠码
CREATE TABLE IF NOT EXISTS coupons (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  code       TEXT NOT NULL UNIQUE,
  type       TEXT NOT NULL DEFAULT 'fixed',    -- fixed=固定减免  percent=百分比折扣
  value      REAL NOT NULL DEFAULT 0,          -- fixed: 减免金额；percent: 折扣(1-99)
  min_amount REAL NOT NULL DEFAULT 0,          -- 最低订单金额
  max_uses   INTEGER NOT NULL DEFAULT 0,       -- 0=不限次数
  used_count INTEGER NOT NULL DEFAULT 0,
  status     INTEGER NOT NULL DEFAULT 1,       -- 1=启用 0=停用
  expire_at  TEXT,                             -- 为空表示长期有效
  created_at TEXT NOT NULL
);

-- 订单
CREATE TABLE IF NOT EXISTS orders (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  order_no        TEXT NOT NULL UNIQUE,        -- 订单号（支付平台对接用，用户无需记忆）
  user_id         INTEGER,                     -- 下单用户（购买必须登录）
  contact         TEXT NOT NULL,               -- 联系方式，默认取账号邮箱
  total_amount    REAL NOT NULL DEFAULT 0,     -- 商品小计
  discount_amount REAL NOT NULL DEFAULT 0,     -- 优惠减免
  pay_amount      REAL NOT NULL DEFAULT 0,     -- 应付金额
  coupon_id       INTEGER,
  coupon_code     TEXT NOT NULL DEFAULT '',
  status          INTEGER NOT NULL DEFAULT 0,  -- 0=待支付 1=已支付 2=已取消 3=已退款
  pay_type        TEXT NOT NULL DEFAULT '',    -- alipay / wxpay / qqpay
  trade_no        TEXT NOT NULL DEFAULT '',    -- 支付平台流水号
  remark          TEXT NOT NULL DEFAULT '',
  client_ip       TEXT NOT NULL DEFAULT '',
  created_at      TEXT NOT NULL,
  expire_at       TEXT NOT NULL,               -- 待支付超时时间，超时自动取消并释放卡密
  paid_at         TEXT,
  cancelled_at    TEXT
);
CREATE INDEX IF NOT EXISTS idx_orders_status ON orders(status, expire_at);
CREATE INDEX IF NOT EXISTS idx_orders_contact ON orders(contact);
CREATE INDEX IF NOT EXISTS idx_orders_user ON orders(user_id, id);

-- 订单明细
CREATE TABLE IF NOT EXISTS order_items (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  order_id     INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  product_id   INTEGER,
  product_name TEXT NOT NULL,                  -- 下单时快照，避免商品改名影响历史订单
  unit_price   REAL NOT NULL DEFAULT 0,
  quantity     INTEGER NOT NULL DEFAULT 1,
  subtotal     REAL NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items(order_id);

-- 支付回调日志（便于排查掉单）
CREATE TABLE IF NOT EXISTS payment_logs (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  order_no   TEXT NOT NULL DEFAULT '',
  direction  TEXT NOT NULL DEFAULT 'notify',   -- notify=异步回调  return=同步跳转  query=主动查单
  payload    TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_payment_logs_order ON payment_logs(order_no);

-- 卡密核销 API / 开放管理 API 调用日志
CREATE TABLE IF NOT EXISTS api_logs (
  id         INTEGER PRIMARY KEY AUTOINCREMENT,
  ip         TEXT NOT NULL DEFAULT '',
  action     TEXT NOT NULL DEFAULT '',
  card_code  TEXT NOT NULL DEFAULT '',
  result     TEXT NOT NULL DEFAULT '',          -- 返回码，如 0 / 404 / 409
  message    TEXT NOT NULL DEFAULT '',
  scope      TEXT NOT NULL DEFAULT 'card',      -- card=核销接口 / manage=开放管理接口
  detail     TEXT NOT NULL DEFAULT '',          -- 管理接口的关键参数摘要（JSON）
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_api_logs_created ON api_logs(created_at);
CREATE INDEX IF NOT EXISTS idx_api_logs_card ON api_logs(card_code);
CREATE INDEX IF NOT EXISTS idx_api_logs_scope ON api_logs(scope, created_at);
