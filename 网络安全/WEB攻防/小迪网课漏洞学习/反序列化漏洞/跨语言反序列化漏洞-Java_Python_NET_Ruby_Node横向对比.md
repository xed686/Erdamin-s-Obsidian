---
tags: [网络安全, WEB攻防, 小迪网课漏洞学习, 反序列化漏洞, Java]
---

# 跨语言反序列化漏洞横向对比：Java / Python / .NET / Ruby / Node.js

> [!info] 🧭 知识导航
> 上级：[[MOC - 小迪网课漏洞学习]] ｜ 首页：[[🏠 知识库首页]]
> 上一篇：[[反序列化(Deserialization)漏洞与攻防]]
> 🔗 相关：[[00_PHP反序列化漏洞-原理与利用全集]] · [[反序列化(Deserialization)漏洞与攻防]] · [[01_Java数据库框架与SQL注入审计笔记]] · [[02_PHP反序列化漏洞-原理与利用全集]]

> 前置：[[00_PHP反序列化漏洞-原理与利用全集]]（POP 链、魔术方法都在那篇讲过，本篇默认你会）｜ 相关：[[反序列化(Deserialization)漏洞与攻防]]
> 一句话总结：反序列化漏洞不是 PHP 的专利——凡是"把一段不可信的字节流按里面的类型信息重建成对象、而且重建过程会自动触发代码"的语言或框架都会中招；差别只在**字节流长什么样、钩子叫什么名字、现成利用链有没有人写好**。
> 来源：公开 CVE 记录、官方文档（Python pickle / Microsoft Learn）、ysoserial 等开源工具资料，详见文末「来源」；本篇**未做本机实测**，CVE 细节以 NVD / 厂商公告为准。
> 适用前提：仅限授权环境、靶场、CTF。
> **本篇整体定级**：Java 部分 🔴（SRC / 渗透高频，而且正好是你目前的短板）、Python 与 .NET 🟡、Ruby / Node.js 🟢、Go / Rust ⚪。零基础先记住两件事就够用：**黑盒看到哪些前缀该怀疑**、**各语言的"钩子"对应关系**；具体 payload 交给工具生成。

> [!tip] 📊 分级图例
> 🔴 核心 —— 高频通用的吃饭家伙：必须真正理解 + 能复现，反复练
> 🟡 重要 —— 实战会用但不是每天：懂原理，会查会用，不用背
> 🟢 了解 —— 概念值得懂、细节备查：读一遍建立概念，存着备查
> ⚪ 扫过 —— 可遇不可求 / 冷门 / 已过时：知道名字即可，不用花时间

---

## 0. 先看这张地图

这篇回答你的问题："其他语言有没有对应的反序列化漏洞"。答案是**有，而且原理一模一样**，只是每家的"入口函数"和"自动触发的钩子"名字不同。学完这篇，你抓包看到一堆看不懂的 base64 时，能立刻判断"这是哪个语言的序列化数据、值不值得深挖"。

| 知识点 | 分级 | 在渗透流程中的位置 | 一句话作用 |
|---|---|---|---|
| 通用 root cause（三个要素） | 🔴 核心 | 判断框架 | 任何语言、任何格式都能套的三个问题 |
| Java 反序列化与 gadget 链 | 🔴 核心 | 漏洞识别 + 利用 | 现网最重的灾区，SRC 值钱，和 PHP POP 链同构 |
| Python pickle / PyYAML / torch.load | 🟡 重要 | 漏洞识别 | ML 模型、内部工具、缓存场景多 |
| .NET BinaryFormatter / Json.NET | 🟡 重要 | 漏洞识别 | 老企业内网系统多，工具 ysoserial.net |
| Ruby Marshal / YAML | 🟢 了解 | 认出即可 | 原理一样，配方少 |
| Node.js node-serialize 等库 | 🟢 了解 | 认出即可 | `JSON.parse` 安全，危险在会 eval 的库 |
| Go / Rust / C 有没有 | ⚪ 扫过 | 一句话结论 | 标准库没有自动钩子，基本不构成 RCE |
| 黑盒识别特征前缀 | 🟡 重要 | 黑盒测试第一步 | `rO0AB` / `gASV` / `AAEAAAD`… 一眼判断语言 |
| PHP 的 `phar://` 盲点 | 🟡 重要 | PHP 代码审计 | 没写 `unserialize()` 也可能有反序列化 |

**建议阅读顺序**：1（三要素）→ 2（总表，先收藏）→ 3.1（Java）→ 5（前缀速查）→ 6（防御）；其余按需跳读。

**前置知识**：[[00_PHP反序列化漏洞-原理与利用全集]] 第 1–4 节。如果那篇还没吃透，先回去把"起点 → 跳板 → 终点"的 POP 链想明白——所有语言都是这一套。

---

## 1. 结论先说：是，而且是同一个病 🔴 核心 —— 必须吃透

一句话：**反序列化漏洞的 root cause 和语言无关，是"信任了数据里的类型信息"**。判断任意语言是否有这个攻击面，套三个要素：

| 要素 | 含义 | PHP 里对应什么 |
|---|---|---|
| ① 输入不可控 | 数据来自网络 / 文件 / 缓存，能被攻击者改 | Cookie、GET 参数 |
| ② 格式里带着"类型信息" | 能指定要造哪个类、哪个函数 | `O:11:"类名":...` |
| ③ 重建时自动执行代码 | 有钩子、魔术方法、回调 | `__wakeup()` / `__destruct()` |

三条同时成立 → 几乎一定有反序列化漏洞面；缺任意一条，这条攻击面基本不成立（比如只还原固定数据结构的 JSON）。

> 生活化类比：序列化就是"把拼好的乐高拆成说明书 + 零件袋"寄给别人；反序列化就是对方照着说明书重新拼。不同语言只是说明书写法不同（PHP 用 `O:...`、Java 用二进制、Python 用 opcode）。反序列化漏洞就是：**说明书被外人换掉了，而且说明书里可以写"拼到第几步时顺手做某个动作"**——对方老实照做，就替你执行了代码。
> 类比不准处：不是所有语言的说明书都能写"做动作"。Go / Rust 的说明书只能指定零件型号，不能指定动作；而 Python pickle 的说明书本来就是"一段小程序"（字节流里直接写着"调用哪个模块的哪个函数"），比 PHP 那种"靠类里恰好写了魔术方法"的攻击面更直接。

**钩子对照表**（先记住这一张，后面全是它的展开）：

| PHP（你学过的） | Java | Python | .NET |
|---|---|---|---|
| `__wakeup()` | `readObject(ObjectInputStream)` | `__reduce__()`（序列化时就生成调用指令） | `[OnDeserialized]` 标注的方法 / `IDeserializationCallback` |
| `__destruct()` | `finalize()` | —（pickle 没有析构钩子） | 析构 `~ClassName()`（不保证时机） |
| `__toString()` / `__call()`（跳板） | `toString()` / `hashCode()` / `compareTo()` 被容器调用 | 对象被使用时调用的魔术方法（`__len__` 等） | `Equals` / `GetHashCode` / `ToString` |

---

## 2. 一张表看完各语言 🟡 重要 —— 先收藏，用到会查

| 语言 | 反序列化入口 | 自动触发的钩子 | 典型终点 | 代表 CVE（以 NVD 为准） | 现网常见度 |
|---|---|---|---|---|---|
| **PHP**（对照） | `unserialize()`、`phar://` 元数据 | `__destruct` / `__wakeup` / `__toString` … | `system()` | CVE-2023-40619（phpPgAdmin）、CVE-2016-7124（wakeup 绕过） | 🔴 高 |
| **Java** | `ObjectInputStream.readObject()`，以及中间件 RPC：WebLogic T3/IIOP、JBoss、Dubbo Hessian、Jenkins CLI | `readObject()`、`readResolve()`、`readExternal()`、`finalize()`、`hashCode()`/`equals()` 等被连带调用 | `Runtime.exec()` → 命令执行 | CVE-2015-4852（WebLogic T3 + CommonsCollections）、CVE-2015-7501（JBoss）、CVE-2015-8103（Jenkins CLI RMI）、CVE-2021-43297（Dubbo Hessian）、CVE-2022-25845（Fastjson autoType）、CVE-2022-1471（SnakeYAML） | 🔴 高 |
| **Java（JSON/YAML 形态）** | Jackson `enableDefaultTyping`、Fastjson autoType、SnakeYAML `Constructor`、XStream | 由库按 `@type` / `@class` / `!!类名` 实例化后触发 getter/setter 或 toString | 同上 | 见上一行 | 🔴 高 |
| **Python** | `pickle.loads()`、`torch.load()`、`pandas.read_pickle()`、`yaml.load()`（非 `safe_load`） | pickle 字节流自带 opcode：`GLOBAL`（导入函数）+ `REDUCE`（调用）；类也可写 `__reduce__` | `os.system()` / `eval()` | CVE-2025-32434（PyTorch `torch.load`，`weights_only=True` 也能 RCE，≤2.5.1，2.6.0 修） | 🟡 中（ML / 内部工具） |
| **.NET** | `BinaryFormatter.Deserialize()`、`NetDataContractSerializer`、Json.NET 开 `TypeNameHandling` | `[OnDeserialized]`、`IDeserializationCallback`、`ISerializable` 构造 | `Process.Start` | .NET 9 已移除 in-box BinaryFormatter（.NET Framework 仍保留）；历史 gadget：ObjectDataProvider、TypeConfuseDelegate | 🟡 中（老企业系统） |
| **Ruby** | `Marshal.load()`、`YAML.load`（Psych） | `_load` / `marshal_load` | `system()` | CVE-2013-0156（Rails XML→YAML 类型转换） | 🟢 低 |
| **Node.js** | 第三方库 `node-serialize.unserialize`、`serialize-to-js` 等 | 语言层没有钩子；风险来自库把字符串 `eval` 回函数 | `eval` / `Function` | CVE-2017-5941（node-serialize 0.0.4，IIFE 执行） | 🟢 低（`JSON.parse` 本身安全） |
| **Go / Rust** | `encoding/gob`、`serde` | 无自动钩子 | — | — | ⚪ 极低 |

---

## 3. 分语言展开

### 3.1 Java：现网最重的灾区 🔴 核心 —— 你的短板，也是 SRC 最好出成果的 🔴

**为什么 Java 是重灾区**（四条凑一起）：

1. 原生序列化 `ObjectInputStream.readObject()` 会**照字节流里的类名实例化任意 Serializable 类**，攻击者能"选类"。
2. Java 生态有大量公共库（Apache Commons Collections、Spring、Groovy 等），里面自带的类可以被串成链 → **gadget chain 成千上万**，而且有人把常用链打包成工具 `ysoserial`，一条命令生成 payload。
3. 大量中间件把反序列化点暴露到网络上：WebLogic 的 T3/IIOP 协议（7001 端口）、JBoss、Jenkins CLI、Dubbo Hessian。
4. **和你在 PHP 篇学的 POP 链完全同构**：起点（`readObject`/`readResolve`）→ 跳板（属性可控、被连带调用的方法）→ 终点（`Runtime.exec()` 执行命令）。

**Java 的"魔术方法"对照**：

| Java 钩子 | 触发时机 | 对应 PHP |
|---|---|---|
| `private void readObject(ObjectInputStream in)` | 反序列化该类时自动调用 | `__wakeup()` |
| `Object readResolve()` | 反序列化完成后替换返回值 | 基本没有对应，类似自定义 `__wakeup` 的返回值处理 |
| `readExternal()`（实现 `Externalizable`） | 自己负责读数据 | 无 |
| `finalize()` | 对象被 GC 回收前（不保证时机） | `__destruct()` |
| `hashCode()` / `equals()` / `toString()` / `compareTo()` | **不是自动触发**，但会被 `HashMap.put()`、排序、日志打印连带调用 → 拿来当跳板 | `__toString()` / `__call()` |

> 生活化类比：Java 的反序列化就像"把一封带附件的邮件交给公司收发室，收发室按附件里写的部门名直接转给对应部门，那个部门的秘书（`readObject`）一拿到就开始干活"。攻击者只要在附件里写对一个部门名，秘书就会替他做事。
> 类比不准处：收发室至少还会核对发件人；`ObjectInputStream` 连"这个类是不是业务预期的类"都不检查，除非开发者自己装 `ObjectInputFilter`（JEP 290，相当于白名单）。

**黑盒怎么认**（渗透时最常用）：
- 流量/base64 解码后以 **`rO0AB`** 开头（base64）或 hex **`AC ED 00 05`** 开头 → 就是 Java 原生序列化流。
- 响应头 `Content-Type: application/x-java-serialized-object`。
- 报错里出现 `java.lang.ClassNotFoundException`、`java.io.InvalidClassException`、`com.sun...` → 说明服务端在 `readObject`。
- 中间件端口：WebLogic 7001 的 T3 握手、Dubbo 协议端口、Jenkins 的 CLI/RMI。

**JSON/YAML 形态的 Java 反序列化**（不用 `ObjectInputStream` 也会中招）：
- **Jackson** 开了 `enableDefaultTyping()`，或 `@JsonTypeInfo` 基类是 `Object` → JSON 里 `@class`/`@type` 字段能指定任意类。
- **Fastjson** 的 `autoType`：CVE-2022-25845 绕过限制（CVSS 8.1，修复于 1.2.83）。
- **SnakeYAML** `new Yaml()` 默认 `Constructor` 允许任意类型（CVE-2022-1471）。
- **XStream** XML 反序列化同样历史问题多。

**工具去哪找**：`ysoserial`（Java，各种 CommonsCollections/Spring 链一键生成）；`phpggc`（PHP，对应你在 PHP 篇见过的框架链）；`ysoserial.net`（.NET）。**实战第一反应是查工具支持列表，不是自己从零造链。**

### 3.2 Python：pickle 是一台小虚拟机 🟡 重要 —— 懂原理，用到会查

pickle 不是数据格式，是**栈式虚拟机**。字节流里是一串 opcode，两个关键指令：

- `GLOBAL`：把"某个模块的某个函数"压栈（例如 `os.system`）
- `REDUCE`：把栈顶的函数和参数**真的调用一次**

所以在 Python 这里，攻击面比 PHP 更直接：**不需要目标类里恰好写了魔术方法**，只要 `pickle.loads(用户数据)`，攻击者自己把"要调的函数"写在字节流里就行。类里定义 `__reduce__()` 只是让 `pickle.dumps` 时自动生成这样的指令。

**官方态度**（Python 文档原文）："Never unpickle data that could have come from an untrusted source, or that could have been tampered with."（永远不要反序列化不可信来源的数据；需要时可考虑 HMAC 签名。）

常用入口与真实案例：
- `yaml.load(x)`（不是 `yaml.safe_load`）：`!!python/object/apply:os.system` 可直接执行。
- **PyTorch `torch.load`**：CVE-2025-32434——就算传了 `weights_only=True` 也能被绕过，影响 ≤2.5.1，2.6.0 修复。"下载别人的模型权重 = 运行别人的代码"，是 AI 供应链里离你副线最近的一个点（遇到 `.pt`/`.pkl` 文件先想到它）。
- `pandas.read_pickle`、Flask/Django 里存 pickle 的 session、Celery 如果没改 json 序列化器。

黑盒特征：pickle 字节以 `\x80\x04` / `\x80\x05` 开头（protocol 4/5），base64 常见 `gASV`；文件后缀 `.pkl`、`.pt`、`.pth`、`.joblib`。

### 3.3 .NET：老企业内网的常客 🟡 重要 —— 懂原理，用到会查

- **BinaryFormatter** 的 `Deserialize()` 和 Java 的 `readObject` 同类：流里可以指定任意类型。自动触发的是 `[OnDeserialized]` 标注的方法、`IDeserializationCallback.OnDeserialization`、`ISerializable` 的构造。
- 经典 gadget：`ObjectDataProvider`、`TypeConfuseDelegate`、`PSObject`（都在 ysoserial.net 里有一键生成）。
- 现状：**.NET 9 移除了 in-box BinaryFormatter**（直接抛异常），这是微软对它的正式判决；但 **.NET Framework（老 .NET）仍然保留** → 老企业内网、ASP.NET 老站点是主战场。
- 另一条线：**Json.NET（Newtonsoft.Json）开了 `TypeNameHandling`**（默认是 `None`），JSON 里 `$type` 字段可控 → 与 Jackson 的 default typing 同类问题。
- 黑盒特征：BinaryFormatter 流头 `00 01 00 00 00 FF FF FF FF`，base64 开头 **`AAEAAAD`**。

### 3.4 Ruby：原理一样，配方少 🟢 了解 —— 读一遍，存着备查

- `Marshal.load(外部数据)` 会调用对象的 `_load` / `marshal_load`；`YAML.load`（Psych）能构造任意对象。
- 最经典的案例是 Rails 的 CVE-2013-0156：参数解析把 XML 转成 YAML 类型转换，攻击者可以实例化任意 Ruby 对象 → 远程代码执行。现代 Rails 早修了，现在碰到 `Marshal.load(params[...])` 才需要停下来看一眼。
- 黑盒特征：Ruby Marshal 流以 `\x04\x08` 开头，base64 常见 `BAh`。

### 3.5 Node.js：JSON 本身安全，危险在"会 eval 的库" 🟢 了解

JavaScript 里 `JSON.parse()` 只产出纯数据、**不会执行代码**，所以 Node 没有"语言层面的反序列化钩子"。风险出在第三方库：
- **node-serialize**（CVE-2017-5941，0.0.4）：它 `serialize` 时把函数变成字符串，`unserialize` 时用 `eval` 还原 → 攻击者塞一个 IIFE：`{"rce":"_$$ND_FUNC$$_function(){ ... }()"}`，`unserialize` 一跑就执行。
- 判断标准很简单：**这个库会不会用 `eval` / `new Function` 还原数据**。会 → 有攻击面；不会 → 安全。
- 现代替代：`v8.serialize` 只还原数据类型不还原函数。

### 3.6 Go / Rust / C：基本没有这条攻击面 ⚪ 扫过 —— 知道结论即可

- Go：`encoding/gob` 只解码**注册过的具体类型**，且没有自动钩子。
- Rust：`serde` 只还原数据结构，不允许字节流指定"调哪个函数"。
- C/C++：没有标准序列化机制；手写协议解析器的内存破坏漏洞是另一类问题，不归本篇。
- **一句话判断法**：这个格式能不能指定"类型名 / 函数名"？还原时会不会自动回调？两个都能 → 大概率有反序列化攻击面。

### 3.7 补一个 PHP 自己的盲点：`phar://` 不需要 `unserialize()` 🟡 重要 —— PHP 审计必查

这一条和本主题同源，但很多 PHP 笔记会漏：**phar 文件的 metadata 里存的是序列化数据**。PHP 8.0 之前，只要代码对 `phar://xxx.phar` 做了普通的**文件操作**（`file_exists`、`fopen`、`md5_file`、`getimagesize` 等），PHP 就会自动把 metadata 反序列化 → 触发魔术方法。也就是说：**代码里根本没写 `unserialize()`，也可能有反序列化漏洞**。
PHP 8.0 起改为调用 `Phar::getMetadata()` 时才发生反序列化，但审计时依然值得注意（很多封装函数会顺带调用）。具体触发行为依赖版本，见「待核实」。

---

## 4. 通用判据：三个问题套任何语言 🔴 核心

拿到一个可疑点，按顺序问：

1. **输入从哪来？能控制吗？** —— request / cookie / 文件上传 / 消息队列 / 模型权重文件 / 缓存的 session。
2. **能不能指定类型？** —— Java 原生流能；Jackson/Fastjson 的 `@type` 能；Python pickle 的 `GLOBAL` 能；`JSON.parse` 不能。
3. **还原时有没有自动执行？** —— 钩子（`readObject`/`__wakeup`/`[OnDeserialized]`）、回调（比较器、`toString`）、或者 pickle opcode 直接调用。

三步都"能"→ 去找终点（危险函数）和现成链（工具）。验证影响时先做**最小无害探测**（改一个字段看报错里是否回显类名），别一上来就 `Runtime.exec`——这条和 PHP 篇第 9 节的"怎么证明影响"一致，只是换了语言。

---

## 5. 黑盒识别速查表 🟡 重要 —— 抓包看到就查这张

| 特征 / 前缀 | 语言 | 说明 |
|---|---|---|
| 明文 `O:12:"...":1:{...}` 或 `a:2:{...}` | PHP | base64 后以 `Tzo` / `YTo` 开头 |
| base64 **`rO0AB`** / hex `AC ED 00 05` | Java 原生序列化 | `rO0AB` 是流头 `ACED0005` 的 base64 |
| base64 **`AAEAAAD`** / hex `00 01 00 00 00 FF FF FF FF` | .NET BinaryFormatter | 老 .NET 站点 |
| hex `80 04` / `80 05`，base64 **`gASV`** | Python pickle（protocol 4/5） | 模型文件 `.pt`/`.pkl` 常见 |
| hex `04 08`，base64 **`BAh`** | Ruby Marshal | 现网少见 |
| `Content-Type: application/x-java-serialized-object` | Java | 有时出现在 SOAP/RPC 接口 |
| YAML 里的 `!!python/object...`、`!!javax.script...` | Python PyYAML / Java SnakeYAML | 看到 `!!` 加模块路径就警觉 |

> 注意两层编码：Cookie 里的值常常是 base64 再 base64，或者 URL 编码套一层；先解码再对照前缀。

---

## 6. 防御对照：每门语言怎么"关掉"这条线 🟡 重要

| 语言 | 官方缓解手段 | 一句话 |
|---|---|---|
| Java | JEP 290 `ObjectInputFilter` 白名单；尽量不用原生序列化；中间件打补丁；Jackson 不开 default typing、Fastjson 升 1.2.83+ / 开 safeMode、SnakeYAML 用 `SafeConstructor` | 白名单 + 换 JSON |
| Python | 用 `json` / `safetensors`；`torch.load` 升级到 2.6+（或 `weights_only=True` 且不信任外部权重）；`yaml.safe_load`；pickle 数据用 HMAC 签名 | 别对不可信数据 `pickle.loads` |
| .NET | 不用 BinaryFormatter（.NET 9 已移除 in-box）；Json.NET 不开 `TypeNameHandling` | 同上 |
| Ruby | `JSON.parse`；不 `Marshal.load` 外部数据；必须 YAML 时用 `YAML.safe_load` | 同上 |
| Node.js | `JSON.parse`；不用会 `eval` 的 serialize 库 | 同上 |
| PHP | `json_encode`/`json_decode`；必须 `unserialize()` 时加 `allowed_classes` 白名单 | 见 [[00_PHP反序列化漏洞-原理与利用全集]] 第 3.2 节 |

---

## 7. 待核实 / 存疑

- 各 CVE 的**受影响版本范围与修复版本**只写了主要信息（如 CVE-2025-32434 ≤2.5.1、2.6.0 修复；CVE-2022-25845 fastjson < 1.2.83、CVSS 8.1），以 NVD / 厂商公告为准。
- Microsoft Learn 关于 .NET 9 移除 BinaryFormatter 的说明只确认"in-box 实现被移除、调用会抛异常"，.NET Framework 继续保留——迁移细节没逐字核对。
- `phar://` 元数据自动反序列化在 PHP 8.0 之后变为"调用 `Phar::getMetadata()` 时触发"，但不同文件函数是否间接触发取决于版本实现；写 payload 前先实测。
- 本笔记**没有本地实测**：黑盒前缀来自各格式的公开规范与 HackTricks 等资料整理，未逐条在抓包里复现；CVE 事实来自检索到的公开页面（来源见下）。

## 8. 来源

- Python 官方文档 `pickle`（"Never unpickle data that could have come from an untrusted source"）— docs.python.org/3/library/pickle.html
- Microsoft Learn：Breaking change — In-box BinaryFormatter implementation removed in .NET 9 — learn.microsoft.com/en-us/dotnet/core/compatibility/serialization/9.0/binaryformatter-removal
- CVE 记录 / 公告（英文来源）：
  - CVE-2025-32434（PyTorch `torch.load`）— cve.org / GitLab Advisory Database
  - CVE-2022-1471（SnakeYAML Constructor）— GitHub Advisory Database
  - CVE-2021-43297（Apache Dubbo Hessian-Lite）— GitHub Advisory Database
  - CVE-2022-25845（Fastjson autoType 绕过，CVSS 8.1）— The Hacker News 报道
  - CVE-2015-4852（WebLogic T3 deserialization）— Tenable TR-2016-09 / 公开 exploit 资料
  - CVE-2017-5941（node-serialize IIFE）— VulDB / Vulners
  - CVE-2013-0156（Ruby on Rails XML/YAML）— Vulners / CXSecurity
- 工具与资料：ysoserial（frohoff/ysoserial）、ysoserial.net（pwntester）、HackTricks — Deserialization 章节、Jetpack / Vickie Li 关于 PHAR deserialization 的文章
- 相关笔记：[[00_PHP反序列化漏洞-原理与利用全集]]（本机 PHP 7.3.4 实测）、[[反序列化(Deserialization)漏洞与攻防]]