"""
IKMPayShop 运营工具集（Python）

全部脚本只依赖标准库，直接操作与网站共用的 SQLite 数据库：
    data/ikmpayshop.sqlite

数据库路径优先级：
    1. 环境变量 IKMSHOP_DB
    2. 项目默认路径 <项目根>/data/ikmpayshop.sqlite
"""

__version__ = "1.0.0"
