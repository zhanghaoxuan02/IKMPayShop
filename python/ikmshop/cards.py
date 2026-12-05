"""卡密生成与解析。"""

from __future__ import annotations

import secrets
import string

# 去掉容易看错的 0/O、1/I/L
DEFAULT_CHARSET = "ABCDEFGHJKMNPQRSTUVWXYZ23456789"


def generate_code(length: int = 16, prefix: str = "", charset: str = DEFAULT_CHARSET, group: int = 4) -> str:
    """生成一条卡密，例如 IKM-8F3A-92KD-7QW1。

    :param length: 随机部分长度
    :param prefix: 前缀（只保留字母数字与 -_）
    :param charset: 随机字符集
    :param group: 每多少位用 - 分隔
    """
    body = "".join(secrets.choice(charset) for _ in range(length))
    if group > 0:
        body = "-".join(body[i:i + group] for i in range(0, len(body), group))

    clean_prefix = "".join(c for c in prefix if c.isalnum() or c in "-_")
    return f"{clean_prefix}-{body}" if clean_prefix else body


def parse_card_line(line: str, default_note: str = "") -> tuple[str, str]:
    """解析一行卡密文本，返回 (卡密, 备注)。

    支持格式：
        卡密
        卡密----备注
        卡密<TAB>备注
        卡密,备注
    """
    line = line.strip()
    for sep in ("----", "\t", ","):
        if sep in line:
            code, note = line.split(sep, 1)
            code, note = code.strip(), note.strip()
            return code, (note or default_note)
    return line, default_note
