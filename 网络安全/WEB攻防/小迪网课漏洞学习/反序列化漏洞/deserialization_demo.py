#!/usr/bin/env python3
# ============================================================
# 反序列化 (Deserialization) 最小演示 —— 用 Python 自带的 pickle
# 仅限本机学习 / 靶场 / CTF。脚本里的"危险动作"只是 echo 一行字，不碰任何文件和网络。
#
# 运行方式：python3 deserialization_demo.py
# 全文分 4 个实验，每个实验的"为什么"和"看到什么"都写在注释里。
# ============================================================

import pickle   # Python 标准库里的序列化模块；pickle.dumps 序列化，pickle.loads 反序列化
import json     # 对照组：JSON 也是序列化格式，但它"只装数据"，后面用它做对比
import os       # 实验 3 里要用 os.system，所以先导入
import base64   # 实验 4：真实业务里序列化数据常被 base64 编码后放进 Cookie / 参数


# ------------------------------------------------------------
# 实验 1：正常的序列化 / 反序列化（先看"正常情况"长什么样）
# 目的：建立最基本的认知 —— 对象 -> 字节流 -> 对象，来回一圈，数据不丢。
# ------------------------------------------------------------
class User:
    # 一个普通的类，模拟业务里的"用户对象"
    def __init__(self, name, role):
        self.name = name    # 用户名
        self.role = role    # 角色，比如 "guest" / "admin"

    def __repr__(self):
        # 为了 print 出来好看；不影响序列化
        return f"User(name={self.name!r}, role={self.role!r})"


def demo1_normal():
    print("=== 实验 1：正常的序列化 / 反序列化 ===")
    u = User("alice", "guest")           # 内存里的活对象（程序里能直接 u.name 的那种）
    blob = pickle.dumps(u)               # 序列化：把对象"压扁"成 bytes，方便存文件 / 发网络
    print("序列化后的 bytes 前 40 个字节：", blob[:40])
    # 注意：bytes 里能看到类名 User 和属性名 —— 序列化数据里"写着要造什么类的对象"
    u2 = pickle.loads(blob)              # 反序列化：从 bytes 里"还原"出对象
    print("还原回来：", u2, "| 类型：", type(u2).__name__)
    # 看到 User(name='alice', role='guest') 就说明来回一圈没丢数据
    print()


# ------------------------------------------------------------
# 实验 2：关键认知 —— 序列化数据是"配方"，不只是"数据"
# 目的：证明"谁控制了这串 bytes，谁就能决定程序要造什么类的对象"。
# 做法：手工把 blob 里的 role 改成 admin，再反序列化。
# ------------------------------------------------------------
def demo2_tamper():
    print("=== 实验 2：篡改序列化数据 ===")
    blob = pickle.dumps(User("alice", "guest"))
    tampered = blob.replace(b"guest", b"admin")   # 直接改 bytes：guest -> admin（两者都是 5 字节，长度不变）
    # 为什么要长度相同：pickle 里字符串前面带"长度字段"，长度变了会出错；这里偷个懒用等长替换
    u = pickle.loads(tampered)
    print("篡改后还原：", u)
    # 看到 role='admin'：程序"信任"了这串 bytes。如果这串 bytes 来自用户（Cookie / 参数），
    # 用户就能自己给自己改权限 —— 这是反序列化问题里"较轻"的一档：数据篡改。
    print()


# ------------------------------------------------------------
# 实验 3：真正的危险 —— 反序列化会"执行代码"
# 目的：看清 root cause。pickle 允许一个类通过 __reduce__ 告诉 pickle：
#       "还原我的时候，请你调用某个函数、传这些参数"。
#       攻击者就是利用这个"调用任意函数"的能力。
# ------------------------------------------------------------
class Evil:
    def __reduce__(self):
        # __reduce__ 要返回 (可调用对象, 参数元组)。
        # 反序列化时 pickle 会执行：os.system("echo ...")
        # 这里只 echo 一行字，证明"代码被执行了"，没有任何破坏性。
        return (os.system, ("echo [!] 这行字是在 pickle.loads 的过程中被执行的",))


def demo3_code_exec():
    print("=== 实验 3：反序列化触发代码执行 ===")
    payload = pickle.dumps(Evil())       # 序列化时并不会执行 echo —— 只是把"配方"记下来
    print("序列化阶段：什么都没发生（只是生成了 payload，长度 %d 字节）" % len(payload))
    print("现在对它做 pickle.loads ……")
    pickle.loads(payload)                # 反序列化阶段：配方被执行，echo 被运行
    # 终端里会多出一行 "[!] 这行字是在 pickle.loads 的过程中被执行的"。
    # 注意：我们根本没有"调用" Evil 或 echo，只是 loads 了一串 bytes。
    # 这就是 root cause：loads 的对象是不可信数据时，等于让数据的提供者在你机器上"点菜并执行"。
    print()


# ------------------------------------------------------------
# 实验 4：业务里长什么样 —— 一个有漏洞的"记住登录"功能（示例场景）
# source = 用户可控的 Cookie；sink = pickle.loads
# ------------------------------------------------------------
def vulnerable_remember_me(cookie_value):
    # ❌ 有问题的写法：
    # source：cookie_value 来自 HTTP 请求，用户完全可控
    raw = base64.b64decode(cookie_value)   # 业务常见做法：base64 解码后得到序列化 bytes
    user = pickle.loads(raw)               # sink：直接反序列化不可信数据 -> 实验 3 的问题
    return user


def safe_remember_me(cookie_value):
    # ✅ 修复后的写法：
    # 1) 不用 pickle，改用只能装"纯数据"的 JSON
    # 2) 反序列化后再校验字段（白名单），不信任任何值
    data = json.loads(base64.b64decode(cookie_value))      # JSON 只能还原 dict/list/str/数字，不能"调用函数"
    name = str(data.get("name", ""))[:32]                  # 限长、转类型
    role = data.get("role")
    if role not in ("guest", "user"):                      # 角色白名单：Cookie 里的 role 不能直接决定权限
        role = "guest"
    # 更好的做法：Cookie 里根本不放 role，只放 session id，权限在服务端查库
    return {"name": name, "role": role}


def demo4_business():
    print("=== 实验 4：业务场景 —— 有漏洞 vs 修复后 ===")
    # 模拟攻击者构造的 Cookie：把实验 3 的 payload 做 base64
    evil_cookie = base64.b64encode(pickle.dumps(Evil()))
    print("有漏洞的版本收到恶意 Cookie：")
    vulnerable_remember_me(evil_cookie)    # 会触发 echo -> 说明服务端被执行了攻击者指定的函数
    print("修复后的版本收到同一个恶意 Cookie：")
    try:
        safe_remember_me(evil_cookie)
    except Exception as e:
        # 为什么走到异常（实测 Python 3.12 抛的是 UnicodeDecodeError）：
        # json.loads 收到 bytes 会先按 UTF-8 解码；pickle 数据以 0x80 开头，不是合法 UTF-8，
        # 在"解码"这一步就失败了，根本走不到解析。即使换成合法文本，JSON 也只能还原
        # dict / list / str / 数字，不能"调用函数" —— "只接受纯数据格式"本身就挡掉了这类攻击。
        print("  被拒绝，异常类型：", type(e).__name__)
    print()


# ------------------------------------------------------------
# 实验 5：不执行，只"看"payload —— 黑盒时怎么认出它、白盒时怎么读它
# 目的：1) 认出特征（指纹）：看到 Cookie 里有这种开头，就该想到 deserialization；
#       2) 用 pickletools.dis 把 bytes 翻译成"指令清单"，亲眼看到 REDUCE（= 调用函数）。
# 注意：pickletools.dis 只是"反汇编"，不会执行 payload，可以放心对可疑数据使用。
# ------------------------------------------------------------
def demo5_inspect():
    import pickletools   # 标准库：专门分析 pickle 字节流的工具
    print("=== 实验 5：认出并读懂 payload（不执行） ===")
    payload = pickle.dumps(Evil())
    b64 = base64.b64encode(payload)
    print("base64 开头（Cookie 里的指纹）：", b64[:8])
    # 指纹说明：Python 3.8~3.13 默认 protocol 4，bytes 以 0x80 0x04 开头，
    # base64 之后常见开头是 gASV；protocol 2 则常见 gAJ。看到这类开头 + 在 Cookie / 参数里，
    # 就值得怀疑"这是 pickle"。（Java 的对应指纹见笔记第 3 节：aced0005 / rO0）
    print("--- pickletools.dis 输出（逐行 = 一条指令）---")
    pickletools.dis(payload)
    # 怎么读输出：
    #   STACK_GLOBAL  -> 取出一个"函数"（这里是 os.system / posix.system，取决于系统）
    #   SHORT_BINUNICODE -> 把一个字符串（要执行的命令）压栈
    #   REDUCE        -> 用栈上的参数调用栈上的函数 —— 这一条就是"代码执行"的根源
    # 所以审计 / 排查时，在 pickle 数据里看到 REDUCE 前面跟着可疑函数，基本就是恶意 payload。
    print()


if __name__ == "__main__":
    demo1_normal()
    demo2_tamper()
    demo3_code_exec()
    demo4_business()
    demo5_inspect()
