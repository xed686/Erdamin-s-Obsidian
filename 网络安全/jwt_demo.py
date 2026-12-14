# JWT（HS256）签发与验签演示：只用 Python 标准库，不需要安装任何东西。
# 目的：让你亲眼看到"签名是怎么算出来的、为什么改一个字就验不过"。
# 运行：python jwt_demo.py
# 注意：这里的密钥和 token 都是演示用的，只能用来练习你自己造的 token。

import base64  # 用来做 base64url 编码，JWT 的每一段都是这种编码
import hashlib  # 提供 SHA-256 哈希算法，HS256 里的 "256" 就是它
import hmac  # 提供 HMAC：把"密钥"和"内容"一起算出一个校验码，这就是签名
import json  # 头部和载荷本质是 JSON 文本
import time  # 取当前时间，用来检查过期


def b64url_encode(raw: bytes) -> str:
    # urlsafe：把 + / 换成 - _，这样 token 放进 URL 或请求头里不会出问题
    # rstrip("=")：JWT 规定去掉末尾的补位符 =
    return base64.urlsafe_b64encode(raw).rstrip(b"=").decode()


def b64url_decode(text: str) -> bytes:
    # 解码前要把刚才去掉的 = 补回来（长度必须是 4 的倍数）
    padding = "=" * (-len(text) % 4)
    return base64.urlsafe_b64decode(text + padding)


def compute_signature(signing_input: bytes, secret: str) -> bytes:
    # 签名的核心：HMAC-SHA256(密钥, "头部.载荷")
    # 同样的密钥加同样的内容，结果永远相同；内容或密钥有任何差异，结果完全不同
    return hmac.new(secret.encode(), signing_input, hashlib.sha256).digest()


def sign(payload: dict, secret: str) -> str:
    header = {"alg": "HS256", "typ": "JWT"}
    # separators 去掉多余空格，让 JSON 紧凑，保证两边算出的内容一字不差
    header_b64 = b64url_encode(json.dumps(header, separators=(",", ":")).encode())
    payload_b64 = b64url_encode(json.dumps(payload, separators=(",", ":")).encode())
    # 被签名的内容是"头部.载荷"这个字符串，注意中间的点也算在内
    signing_input = f"{header_b64}.{payload_b64}".encode()
    signature_b64 = b64url_encode(compute_signature(signing_input, secret))
    return f"{header_b64}.{payload_b64}.{signature_b64}"


def verify(token: str, secret: str) -> dict:
    """验签。通过则返回载荷；任何一步不对，抛出 ValueError 说明原因。"""
    # 第 1 步：必须正好是三段
    parts = token.split(".")
    if len(parts) != 3:
        raise ValueError("格式不对：JWT 必须是 头部.载荷.签名 三段")
    header_b64, payload_b64, signature_b64 = parts

    # 第 2 步：看头部声明的算法。
    # 注意：头部是客户端发来的，不能信。服务器自己规定只接受 HS256，
    # 否则攻击者把 alg 改成 none，就能让服务器跳过签名检查（经典漏洞）
    header = json.loads(b64url_decode(header_b64))
    if header.get("alg") != "HS256":
        raise ValueError(f"拒绝：服务器只接受 HS256，收到的是 {header.get('alg')!r}")

    # 第 3 步：用自己的密钥，对"头部.载荷"重新算一遍签名
    signing_input = f"{header_b64}.{payload_b64}".encode()
    expected = compute_signature(signing_input, secret)

    # 第 4 步：和 token 里带的签名对比。
    # 用 compare_digest 而不是 ==，因为它耗时固定，防止攻击者靠响应时间差一位位猜签名
    if not hmac.compare_digest(expected, b64url_decode(signature_b64)):
        raise ValueError("签名不匹配：内容被改过，或者不是我签发的")

    # 第 5 步：签名对了，才轮到检查载荷里的内容。先验签再读内容，顺序不能反
    payload = json.loads(b64url_decode(payload_b64))
    if "exp" not in payload:
        raise ValueError("拒绝：没有过期时间 exp，这样的 token 永远有效")
    if payload["exp"] < time.time():
        raise ValueError("已过期：exp 早于当前时间")
    return payload


def try_verify(title: str, token: str, secret: str) -> None:
    # 辅助函数：执行验签并把结果打印出来，方便对比各个实验
    try:
        payload = verify(token, secret)
        print(f"[{title}] 通过 -> 载荷 {payload}")
    except ValueError as err:
        print(f"[{title}] 失败 -> {err}")


def main() -> None:
    secret = "k9#Vq2!xLm8@Zr4$Tb7&Wd1^Hs6*Pe3%"  # 强密钥示例：长、随机
    far_future = 4102444800  # 2100 年，保证演示的 token 不会过期
    payload = {"user_id": 5, "role": "student", "exp": far_future}

    print("=== 1. 签发 ===")
    token = sign(payload, secret)
    header_b64, payload_b64, signature_b64 = token.split(".")
    print("完整 token:", token)
    print("头部  解码:", b64url_decode(header_b64).decode())
    print("载荷  解码:", b64url_decode(payload_b64).decode())
    print("签名  (原始字节的 base64url):", signature_b64)
    print("提示：头部和载荷谁都能解码读到，签名才是防伪的关键\n")

    print("=== 2. 手动重算签名，和 token 里的对比 ===")
    recomputed = b64url_encode(compute_signature(f"{header_b64}.{payload_b64}".encode(), secret))
    print("重算结果:", recomputed)
    print("是否一致:", recomputed == signature_b64, "\n")

    print("=== 3. 正常验签 ===")
    try_verify("原始 token", token, secret)
    print()

    print("=== 4. 攻击者只改载荷里的 role，签名原样保留 ===")
    evil_payload = dict(payload, role="admin")
    evil_payload_b64 = b64url_encode(json.dumps(evil_payload, separators=(",", ":")).encode())
    tampered = f"{header_b64}.{evil_payload_b64}.{signature_b64}"
    try_verify("改 role 不改签名", tampered, secret)
    print()

    print("=== 5. 攻击者想自己重新签一个，但不知道密钥，只能猜 ===")
    forged = sign(evil_payload, "我猜的密钥")
    try_verify("用错误密钥重签", forged, secret)
    print()

    print("=== 6. alg: none 攻击：声明不需要签名，并把签名段留空 ===")
    none_header_b64 = b64url_encode(json.dumps({"alg": "none", "typ": "JWT"}).encode())
    none_token = f"{none_header_b64}.{evil_payload_b64}."
    try_verify("alg none", none_token, secret)
    print()

    print("=== 7. 过期的 token ===")
    expired = sign({"user_id": 5, "role": "student", "exp": 1}, secret)
    try_verify("已过期", expired, secret)
    print()

    print("=== 8. 弱密钥：攻击者拿到一个 token 后，在自己电脑上离线猜密钥 ===")
    weak_token = sign(payload, "secret")  # 开发者偷懒，用了常见单词当密钥
    w_header, w_payload, w_signature = weak_token.split(".")
    wordlist = ["123456", "password", "admin", "jwt", "secret", "qwerty"]  # 演示用的迷你字典
    for guess in wordlist:
        # 攻击者不需要联网，也不会触发任何服务器告警：每个候选密钥自己算一遍签名对比即可
        candidate = b64url_encode(compute_signature(f"{w_header}.{w_payload}".encode(), guess))
        if candidate == w_signature:
            print(f"猜中了！密钥是 {guess!r}。从此他可以随意签发任何角色的 token")
            break
    else:
        print("字典里没有，没猜中")
    print("强密钥为什么安全：可能的组合多到猜不完，所以密钥必须又长又随机")


if __name__ == "__main__":
    main()
