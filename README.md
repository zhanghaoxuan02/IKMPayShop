# IKMPayShop

网页版自动发卡商城：**注册账号 → 下单 → 在线支付 → 自动发放卡密**，并提供卡密核销 API 供站长工具接入。

技术栈：**HTML / CSS / JavaScript + PHP 8 + Python 3**，数据库使用 **SQLite**（零配置，单文件）。



***

## 一、快速开始（Windows）



```
cd D:\IKMPayShop
.\start.ps1                # 默认 http://127.0.0.1:8080
.\start.ps1 -Port 9000     # 指定端口
```



* 前台商城：[http://127.0.0.1:8080/](http://127.0.0.1:8080/)

* 管理后台：[http://127.0.0.1:8080/admin/](http://127.0.0.1:8080/admin/)　默认账号 `admin` / `admin123`（**登录后请立刻修改密码**）

`start.ps1` 会自动生成项目专用的 `php.ini`（启用 `pdo_sqlite` 等扩展），**不会修改你的全局 php.ini**。

写入演示数据（可选）：



```
cd D:\IKMPayShop\python
python seed_demo.py
```

演示数据内容：



* 前台演示账号：`demo@ikmpayshop.com` / `demo123456`（脚本每次运行都会**幂等补齐**这个账号，已存在则不改动）

* 演示优惠码：`WELCOME5`（满 20 减 5）、`VIP88`（全场 8.8 折）

* 3 个演示商品 + 60 条演示卡密

### Linux /macOS 启动



```
php -S 127.0.0.1:8080 -t public
```

需确保 PHP 已启用 `pdo_sqlite`、`mbstring`、`curl`、`openssl` 扩展。



***

## 二、目录结构



```
IKMPayShop/
├─ app/                     PHP 核心层（不在站点根目录内，外部不可访问）
│  ├─ config.php            全局配置（数据库路径、密钥、时区、调试开关）
│  ├─ ConfigLoader.php      配置读取器
│  ├─ Database.php          PDO + SQLite 连接，自动建库 + 增量升级（schema_migrations）
│  ├─ bootstrap.php         引导：自动加载、Session、安全响应头、初始化
│  ├─ helpers.php           全局助手函数（转义、设置、CSRF、提示、分页等）
│  └─ Services/
│     ├─ Auth.php           注册 / 登录 / 验证码 / 找回密码 / 登录态
│     ├─ Mailer.php         原生 SMTP 邮件发送（未配置时进入开发模式）
│     ├─ Cart.php           购物车（Session）
│     ├─ OrderService.php   下单锁卡 / 支付发卡 / 取消释放 / 优惠码 / 订单权限
│     ├─ EasyPay.php        易支付驱动（签名、跳转、验签、查单）
│     ├─ CardApi.php        卡密核销 API（verify 查询 / activate 激活）
│     └─ ManageApi.php      开放管理 API（统计 / 卡密 / 订单 / 优惠码读写）
├─ public/                  站点根目录（Web 服务器只暴露这一层）
│  ├─ index.php             商品列表（分类筛选 + 搜索）
│  ├─ product.php           商品详情（立即购买 / 加入购物车）
│  ├─ cart.php              购物车
│  ├─ checkout.php          结算下单（需登录）
│  ├─ login.php / register.php / forgot.php / logout.php   账号相关
│  ├─ account.php           我的订单（登录后查看全部订单与卡密）
│  ├─ pay.php               发起支付（易支付跳转 / 模拟支付页）
│  ├─ pay_simulate.php      模拟支付处理（仅联调）
│  ├─ notify.php            易支付异步通知
│  ├─ return.php            易支付同步跳转（含掉单补偿查单）
│  ├─ order.php             订单详情与卡密展示（仅订单所属账号可见）
│  ├─ query.php             旧订单查询入口（已改为跳转「我的订单」）
│  ├─ api/
│  │  ├─ cart.php           购物车 AJAX
│  │  ├─ coupon.php         优惠码校验 AJAX
│  │  ├─ send_code.php      发送邮箱验证码 AJAX
│  │  └─ card.php           卡密核销 API（站长工具接入）
│  │  └─ manage.php         开放管理 API（站长工具接入，权限更高）
│  ├─ assets/               前台 CSS / JS
│  ├─ partials/             前台公共头尾
│  └─ admin/                管理后台
│     ├─ index.php          仪表盘（销售统计、库存预警、最近订单）
│     ├─ products.php       商品与分类管理
│     ├─ cards.php          卡密库存（导入 / 生成 / 删除 / 核销状态）
│     ├─ orders.php         订单管理（手动确认支付 / 取消 / 退款）
│     ├─ users.php          用户管理（禁用 / 启用 / 删除）
│     ├─ coupons.php        优惠码
│     ├─ api.php            核销 API（开关 / 密钥 / 限流 / 文档 / 核销记录 / 日志）
│     ├─ manage_api.php     开放 API（开关 / 密钥 / 限流 / 只读模式 / 文档 / 日志）
│     └─ settings.php       系统设置、易支付参数、邮件设置、改密码
├─ python/                  Python 运营工具集（仅标准库）
│  ├─ seed_demo.py          写入演示数据
│  ├─ cardgen.py            批量生成卡密
│  ├─ cardimport.py         从文件批量导入卡密
│  ├─ cardexport.py         导出卡密到 CSV
│  ├─ cleanexpired.py       取消超时订单并释放卡密
│  ├─ stockreport.py        库存报表与低库存预警
│  ├─ salesreport.py        销售报表
│  └─ backup.py             数据库在线备份
├─ schema/schema.sql        数据库结构
├─ data/                    数据库文件与备份（不要放到站点根目录）
└─ start.ps1                Windows 启动脚本
```



***

## 三、业务流程



```
注册 / 登录账号（邮箱 + 邮件验证码）
   → 浏览商品 → 加入购物车 / 立即购买 → 结算（可选优惠码）
   → 创建订单并锁定卡密（防止超卖），订单绑定到账号
   → 跳转支付（易支付 / 模拟支付）
   → 支付平台异步回调 notify.php（验签 + 金额校验）
   → 订单标记已支付、卡密由「锁定」转为「已售」
   → 用户在「我的订单 → 订单详情」查看卡密（可一键复制）
```



* 用户**不需要记忆订单号**：登录后在「我的订单」即可看到全部订单。

* 订单未支付超过「订单超时时间」（默认 15 分钟）自动取消，锁定的卡密回到库存。

* 超时清理是**惰性 + 定时双保险**：网站访问时自动检查；也可定时执行 `python cleanexpired.py`。

* 支付回调是**幂等**的：平台重复通知不会重复发卡。

* 升级前的历史订单（没有账号归属）会在用户用相同邮箱注册后**自动认领**。

### 卡密状态



| 值 | 状态  | 说明                 |
| - | --- | ------------------ |
| 0 | 未售  | 可下单                |
| 1 | 锁定中 | 已被待支付订单占用          |
| 2 | 已售  | 已发放给用户，可被核销 API 激活 |

另有核销字段：`activated_at`（激活时间）、`machine_code`（绑定机器码）、`activate_ip`。

### 订单状态



| 值 | 状态  |
| - | --- |
| 0 | 待支付 |
| 1 | 已支付 |
| 2 | 已取消 |
| 3 | 已退款 |



***

## 四、账号体系



| 页面              | 说明                      |
| --------------- | ----------------------- |
| `/register.php` | 邮箱 + 验证码 + 密码注册，注册后自动登录 |
| `/login.php`    | 邮箱 + 密码登录（5 次失败锁定 5 分钟） |
| `/forgot.php`   | 凭邮箱验证码重置密码              |
| `/account.php`  | 我的订单（去支付 / 查看卡密）        |

验证码规则：6 位数字、10 分钟有效、同一邮箱 60 秒内只能发一次、同一 IP 每小时最多 20 次。

演示账号：`demo@ikmpayshop.com` / `demo123456`（由 `python seed_demo.py` 创建，重置数据后重新执行该脚本即可恢复）。

### 邮件配置

后台 → **系统设置 → 邮件设置**，填写 SMTP：



| 邮箱     | 服务器                                      | 端口 / 加密           |
| ------ | ---------------------------------------- | ----------------- |
| QQ 邮箱  | [smtp.qq.com](https://smtp.qq.com)       | 465 / SSL（密码填授权码） |
| 163 邮箱 | [smtp.163.com](https://smtp.163.com)     | 465 / SSL         |
| Gmail  | [smtp.gmail.com](https://smtp.gmail.com) | 465 / SSL         |

保存后可点「发送测试」验证。

> **开发模式**
> ：SMTP 留空时，验证码不会真的发邮件，而是写入
> `data/mail.log`
> ，
> 并在
> `debug=true`
> 的情况下直接在注册页提示验证码，方便本地联调。
> 正式上线前必须配置 SMTP 并把
> `debug`
> 改为
> `false`
> 。



***

## 五、卡密核销 API（站长工具接入）

后台 → **核销 API**：可开关接口、查看 / 重新生成 API Key、设置限流、查看核销记录与调用日志。

**接口地址**：`https://你的域名/api/card.php`　（GET / POST 均可）

**鉴权**：参数 `api_key`，或请求头 `X-API-Key`

### 1) 查询卡密



```
curl "https://你的域名/api/card.php?action=verify&api_key=你的KEY&card_code=IKM-XXXX-XXXX"
```

### 2) 激活卡密（可绑定机器码）



```
curl -X POST "https://你的域名/api/card.php" \
  -d "action=activate" \
  -d "api_key=你的KEY" \
  -d "card_code=IKM-XXXX-XXXX" \
  -d "machine_code=PC-001"
```

### 返回示例



```
{
  "code": 0,
  "msg": "激活成功",
  "data": {
    "card_code": "IKM-8F3A-92KD-7QW1",
    "product": "示例软件月卡",
    "status": "sold",
    "valid": true,
    "sold_at": "2026-12-05 10:20:30",
    "activated": true,
    "activated_at": "2026-12-05 11:00:02",
    "machine_code": "PC-001"
  }
}
```

### 返回码



| code | 含义       | 说明                                      |
| ---- | -------- | --------------------------------------- |
| 0    | 成功       | verify：卡密存在；activate：激活成功，或同一设备重复激活（幂等） |
| 400  | 参数错误     | 缺少 `card_code` 或 `action` 非法            |
| 401  | 密钥无效     | `api_key` 不正确                           |
| 403  | 接口关闭     | 后台未启用接口                                 |
| 404  | 卡密不存在    | —                                       |
| 409  | 已在其它设备激活 | 机器码与已绑定的不一致                             |
| 422  | 卡密无效     | 卡密尚未售出（未付款 / 已取消），不可激活                  |
| 429  | 请求过于频繁   | 触发限流（默认 60 次 / 分钟 / IP）                 |
| 500  | 服务器错误    | 查看后台调用日志                                |

规则要点：



* 只有**已售出**的卡密才能激活，防止未付款卡密被白嫖。

* 同一机器码重复激活返回成功（幂等），换机器码返回 409。

* 每次调用都会写入日志，可在后台「核销 API → 调用日志」排查。

* 误激活可在后台「核销记录」里**取消激活**。



***

## 六、开放管理 API（站长工具 / 自动化）

核销 API 只给终端软件用，权限极小；**开放管理 API** 给站长自己用，可以查统计、管卡密、管订单，权限很高，所以使用**独立密钥**与独立开关。

后台 → **开放 API**：启用 / 关闭、查看与重新生成密钥、设置限流、切换「只读模式」、查看调用日志。

**接口地址**：`https://你的域名/api/manage.php`
**鉴权**：参数 `api_key`，或请求头 `X-API-Key`
**提交方式**：读操作 GET / POST 均可；**写操作必须 POST**；支持表单与 `application/json`
**分页**：`page`、`page_size`（最大 200）

### 读操作

| action | 说明 | 主要参数 |
| --- | --- | --- |
| `stats` | 全站概览：库存 / 订单 / 销售额 / 核销 / 调用量 / 低库存预警 | `low_stock_threshold` |
| `products` | 商品列表 + 库存与核销统计 | - |
| `cards` | 卡密列表，**含每张卡密的核销调用次数** | `product_id` `status` `activated` `q` `order_no` `date_from` `date_to` `sort` |
| `card` | 单张卡密详情：调用次数、最近 20 条调用记录、关联订单 | `card_code` 或 `id` |
| `card_logs` | 某张卡密的核销调用明细 | `card_code`（必填） |
| `orders` | 订单列表 | `status` `q` `user_id` `date_from` `date_to` |
| `order` | 订单详情（含明细与卡密） | `order_no` 或 `id` |
| `coupons` | 优惠码列表 | - |
| `logs` | API 调用日志（核销 / 管理） | `scope` `filter_action` `card_code` `ip` `result` `date_from` `date_to` |

### 写操作（仅 POST）

| action | 说明 | 主要参数 |
| --- | --- | --- |
| `card_create` | 批量生成卡密 | `product_id` `count` `length` `prefix` `note` |
| `card_import` | 批量导入卡密（支持 `卡密----备注`） | `product_id` `codes` `note` |
| `card_update` | 改备注 / 恢复未售 / 标记已售 | `card_code` 或 `id` + `note` `status`（0 或 2） |
| `card_delete` | 删除卡密（默认仅未售） | `ids` 或 `card_codes` + `force=1` |
| `card_activate` | 强制激活（可指定机器码） | `card_code` 或 `id` + `machine_code` `strict=1` |
| `card_deactivate` | 取消激活 | `card_code` 或 `id` |
| `order_cancel` | 取消待支付订单并释放卡密 | `order_no` 或 `id` |
| `order_mark_paid` | 手动确认支付并发卡 | `order_no` 或 `id` + `trade_no` `pay_type` |
| `order_refund` | 标记已退款 | `order_no` 或 `id` |
| `coupon_create` | 新建优惠码 | `code` `type` `value` `min_amount` `max_uses` `expire_at` |
| `coupon_toggle` | 启用 / 停用优惠码 | `code` 或 `id` + `status` |

### 调用示例

```
# 1) 全站概览
curl "https://你的域名/api/manage.php?action=stats&api_key=你的KEY"

# 2) 已售卡密 + 核销调用次数（按调用次数倒序）
curl "https://你的域名/api/manage.php?action=cards&status=sold&sort=calls_desc&page_size=50&api_key=你的KEY"

# 3) 某张卡密的调用次数与明细
curl "https://你的域名/api/manage.php?action=card&card_code=IKM-XXXX-XXXX&api_key=你的KEY"

# 4) 批量生成 100 条卡密（JSON）
curl -X POST "https://你的域名/api/manage.php" \
  -H "Content-Type: application/json" -H "X-API-Key: 你的KEY" \
  -d '{"action":"card_create","product_id":1,"count":100,"prefix":"IKM","note":"12月批次"}'

# 5) 把已售卡密恢复为未售
curl -X POST "https://你的域名/api/manage.php" \
  -d "action=card_update" -d "api_key=你的KEY" -d "card_code=IKM-XXXX-XXXX" -d "status=0"
```

### 返回示例（action=card）

```
{
  "code": 0,
  "msg": "ok",
  "data": {
    "card_code": "IKM-8F3A-92KD-7QW1",
    "product": "示例软件月卡",
    "status": "sold",
    "valid": true,
    "sold_at": "2026-12-05 10:20:30",
    "activated": true,
    "activated_at": "2026-12-05 11:00:02",
    "machine_code": "PC-001",
    "call_count": 12,
    "activate_calls": 3,
    "last_call_at": "2026-12-05 11:30:00",
    "calls": {
      "total": 12, "verify": 9, "activate": 3, "success": 11,
      "last_call_at": "2026-12-05 11:30:00",
      "recent_logs": [
        { "id": 88, "ip": "1.2.3.4", "action": "verify", "result": "0", "message": "ok", "created_at": "2026-12-05 11:30:00" }
      ]
    },
    "order": { "order_no": "IKM202612051020300001", "status": "paid", "pay_amount": 15 }
  }
}
```

### 返回码

| code | 含义 | 说明 |
| --- | --- | --- |
| 0 | 成功 | `data` 中返回结果 |
| 400 | 参数错误 | 缺少必填参数或取值非法 |
| 401 | 密钥无效 | 与管理密钥不符 |
| 403 | 无权限 | 接口未启用，或只读模式下调用了写操作 |
| 404 | 对象不存在 | 卡密 / 订单 / 商品 / 优惠码不存在 |
| 405 | 方法不允许 | 写操作必须用 POST |
| 409 | 冲突 | 优惠码已存在、`strict` 模式下机器码不一致 |
| 422 | 状态不允许 | 如取消非待支付订单、退款非已支付订单 |
| 429 | 请求过于频繁 | 触发限流（默认 120 次/分钟/IP） |
| 500 | 服务器错误 | 查看后台调用日志 |

### 安全建议

- 管理密钥**权限极高**（可删卡密、可确认支付），只给站长自己的工具用，不要写进前端页面或公开仓库。
- 只想让工具查数据，就在后台把「允许写操作」关掉，接口会变成只读。
- 建议在 Nginx 层给 `/api/manage.php` 加 IP 白名单。
- 每次调用（含失败）都会写日志，可在后台「开放 API → 调用日志」排查。

---

## 七、接入易支付



1. 后台 → **系统设置 → 易支付设置**，填写：

* 接口地址（如 `https://pay.example.com/`）

* 商户 PID、商户密钥 KEY

1. 在易支付后台配置回调地址（页面会直接给出）：

* 异步通知：`http(s)://你的域名/notify.php`

* 同步跳转：`http(s)://你的域名/return.php`

1. **取消勾选「模拟支付」**，否则未配置时仍会走模拟流程。

签名规则（MD5）：剔除 `sign`、`sign_type` 与空值 → 参数名 ASCII 升序 → `k1=v1&k2=v2` → 末尾拼接商户密钥 → MD5。

回调校验通过后还会**校验金额**（允许 1 分钱误差），金额不符直接拒绝。



***

## 八、Python 运营工具

所有脚本直接操作同一个 SQLite 数据库，数据库路径可用环境变量 `IKMSHOP_DB` 覆盖。



```
cd D:\IKMPayShop\python

python cardgen.py --product-id 1 --count 100 --prefix IKM --length 16 --note "12月批次"
python cardimport.py --product-id 1 --file codes.txt --note "12月批次"
python cardexport.py --product-id 1 --status 0 --out stock.csv

python cleanexpired.py            # 取消超时订单，释放卡密
python stockreport.py             # 库存报表（--threshold 20 可调阈值）
python salesreport.py --days 30   # 销售报表
python backup.py --keep 10        # 在线备份并保留最近 10 份
```

卡密导入支持每行一条，可选备注格式：`卡密----备注`、`卡密,备注`、`卡密<TAB>备注`。

`stockreport.py` 在有低库存预警时返回退出码 `1`，可直接接入监控告警。



***

## 九、安全设计



* 全站 PDO 预处理参数，杜绝 SQL 注入；所有输出经 `htmlspecialchars` 转义。

* 所有表单与 AJAX 接口校验 CSRF Token；Session Cookie 设置 `HttpOnly` + `SameSite=Lax`。

* 管理员与用户密码均使用 `password_hash`（bcrypt）存储；登录成功后重生成 Session ID。

* 注册 / 登录 / 找回密码均有频率限制；验证码一次性使用、10 分钟过期。

* 登录回跳地址只允许站内相对路径（防止开放重定向）。

* 订单详情仅订单所属账号（或管理员）可访问。

* 数据库文件位于 `data/`，**不在&#x20;**`public/`**&#x20;内**，外部无法直接下载。

* 支付回调只依赖签名与金额校验，不依赖 Session。

* 核销 API 使用 `hash_equals` 比对密钥，并带 IP 限流与调用日志。



***

## 十、上线前检查清单



* [x] 修改 `app/config.php` 中的 `app_secret` 为随机字符串

* [x] 将 `app/config.php` 的 `debug` 改为 `false`

* [x] 修改后台管理员密码

* [x] 配置 SMTP 邮件（否则注册验证码无法送达）

* [x] 配置易支付参数，并**关闭模拟支付**

* [x] 在「核销 API」中重新生成 API Key，并确认接口开关状态
* [x] 在「开放 API」中重新生成管理密钥；只查数据的工具请关闭「允许写操作」

* [ ] 使用 Nginx / Apache + PHP-FPM 部署，站点根目录指向 `public/`

* [ ] 配置定时任务：每 5 分钟执行 `python cleanexpired.py`，每天执行 `python backup.py`

* [ ] 删除演示数据（清空 `data/ikmpayshop.sqlite` 后重新访问即可重建空库）



***

## 十一、常见问题

**Q：提示&#x20;**`could not find driver`**&#x20;或找不到&#x20;**`pdo_sqlite`**？**

A：Windows 请使用 `.\start.ps1` 启动（自带项目专用 `php.ini`）；Linux 请安装 `php-sqlite3`。

**Q：收不到注册验证码？**

A：后台「系统设置 → 邮件设置」配置 SMTP 后点「发送测试」；若仍是开发模式，验证码在 `data/mail.log`。

**Q：支付后订单仍是「待支付」？**

A：先看后台订单详情的「支付回调日志」。若没有日志，说明回调地址未配对或被防火墙拦截；也可在 `return.php` 的自动查单补偿后刷新订单页。

**Q：核销 API 返回 422？**

A：说明该卡密还没卖出去（未付款或订单已取消）。只有已售卡密允许激活。

**Q：开放管理 API 返回 403 / 405？**

A：403 表示后台「开放 API」没启用，或在只读模式下调用了写操作；405 表示写操作必须用 POST。管理接口和核销接口的密钥是**两套**，别混用。

**Q：怎么查某张卡密被调用了多少次？**

A：`action=card&card_code=xxx` 返回 `call_count`、`activate_calls` 和最近 20 条调用记录；也可以用 `action=cards&sort=calls_desc` 按调用次数倒序找出高频卡密。

**Q：想换成 MySQL？**

A：修改 `app/Database.php` 的 DSN 与 `schema/schema.sql` 的字段类型即可，业务层均通过 PDO 预处理访问。

---

## 十二、许可证

本项目采用 [MIT License](LICENSE) 开源，可自由商用、修改、二次分发，保留版权声明即可。

```
Copyright (c) 2026 zhanghaoxuan
```
