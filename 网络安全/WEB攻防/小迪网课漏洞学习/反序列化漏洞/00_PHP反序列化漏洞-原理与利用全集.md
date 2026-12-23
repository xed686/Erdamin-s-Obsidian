---
tags: [网络安全, WEB攻防, 小迪网课漏洞学习, 反序列化漏洞]
---

# PHP 反序列化漏洞（Insecure Deserialization）—— 原理与利用全集

> [!info] 🧭 知识导航
> 上级：[[MOC - 小迪网课漏洞学习]] ｜ 首页：[[🏠 知识库首页]]
> 下一篇：[[01_PHP反序列化-原生类利用(XSS-SSRF-XXE)]]
> 🔗 相关：[[反序列化(Deserialization)漏洞与攻防]] · [[跨语言反序列化漏洞-Java_Python_NET_Ruby_Node横向对比]] · [[01_PHP反序列化-原生类利用(XSS-SSRF-XXE)]] · [[PHP类基础与魔术方法-零基础讲透]] · [[07_PHP代码执行与命令执行安全笔记]] · [[02_PHP反序列化漏洞-原理与利用全集]] · [[PHP反序列化-属性可见性与字符逃逸]] · [[03_PHP反序列化-Phar反序列化与框架利用工具]]

> 一句话总结：反序列化漏洞的本质是"程序把攻击者能完全控制的数据，当成了可信的对象蓝图来重建，并在重建过程中自动跑了一段攻击者指定的逻辑"。
> 来源：你贴的小迪安全课堂笔记 + CTFShow 254-258 实战题
> 适用前提：仅限授权环境、靶场、CTF。
> **本篇整体定级**：以 🔴 核心为主——反序列化是 Web 渗透和漏洞挖掘里的高频考点，原理和 POP 链构造思路必须真正吃透；具体某道 CTF 题的复现步骤定为 🟡，知道思路、用到时能复现即可。

> [!tip] 📊 分级图例
> 🔴 核心 —— 高频通用的吃饭家伙：必须真正理解 + 能复现，反复练
> 🟡 重要 —— 实战会用但不是每天：懂原理，会查会用，不用背
> 🟢 了解 —— 概念值得懂、细节备查：读一遍建立概念，存着备查
> ⚪ 扫过 —— 可遇不可求 / 冷门 / 已过时：知道名字即可，不用花时间

---

## 0. 先看这张地图

这篇笔记讲 PHP 的反序列化漏洞（业界也叫 **PHP Object Injection**）：它出现在渗透测试流程的"漏洞发现→漏洞利用"环节，通常藏在 Cookie、Session、隐藏表单字段这些你平时不会多看一眼的地方。

| 知识点 | 分级 | 在渗透流程中的位置 | 一句话作用 |
|---|---|---|---|
| 序列化/反序列化基本概念 | 🔴 核心 | 前置认知 | 不懂这个，后面全听不懂 |
| PHP 魔术方法（核心几个） | 🔴 核心 | 漏洞触发点识别 | 这几个方法是反序列化能被利用的"入口" |
| 魔术方法的实际开发用途（可运行示例） | 🟡 重要 | 源码审计直觉 | 在源码里看到方法名，能立刻猜出它对应的业务场景 |
| 其余魔术方法 | ⚪ 扫过 | 了解即可 | 极少直接用于漏洞利用 |
| 反序列化漏洞原理（root cause） | 🔴 核心 | 漏洞发现 | 决定你能不能在没见过的代码里认出这个洞 |
| POP 链构造（起点/跳板/终点） | 🔴 核心 | 漏洞利用 | 反序列化从"能触发"到"能打穿"的核心技巧 |
| `__wakeup` 属性计数绕过（CVE-2016-7124 式） | 🔴 核心 | 漏洞利用 | 真实目标里最常见的绕过手法之一 |
| CTFShow 254-258 具体复现 | 🟡 重要 | 练手 | 懂思路即可，具体 payload 用到时现算 |
| PortSwigger 黑盒场景 | 🟡 重要 | 黑盒测试 | 没源码时怎么认出反序列化点 |

**建议阅读顺序**：1 → 2（核心部分）→ 3 → 4 → 6（这条顺序讲完你就有了完整的攻击链条），5 和 7 作为练习材料随时跳读。

**前置知识**：需要知道 PHP 里"类（class）/对象（object）/属性（property）/方法（method）"是什么。如果这块也是空白，先搞懂"类是设计图纸，对象是照图纸造出来的实物"这一句话再回来看本篇。

---

## 1. 序列化与反序列化：基本概念 🔴 核心 —— 必须吃透，动手复现

### 1.1 它是什么

**序列化（serialize）**：把一个"活的"对象（在内存里，有属性、有方法）压扁成一串可以存文件、传网络的纯文本字符串。
**反序列化（unserialize）**：拿到这串文本，按里面记录的"蓝图"重新在内存里造出一个一模一样的对象。

> 类比：序列化就像你把一件组装好的宜家家具拆成扁平包装寄给朋友，附一张说明书（写明每个零件是什么、怎么拼）；反序列化就是朋友拿到包裹，照着说明书把家具重新拼起来。
> 类比的局限：宜家说明书只是"照做"，不会自己触发别的动作。但 PHP 在"拼家具"（反序列化）的过程中，会**自动调用对象上的某些特殊方法**——这就是问题的根源，下文第 3 节细讲。

### 1.2 PHP 里长什么样

```php
<?php
class User {
    public $username = 'xiaodi';
}
$u = new User();

$s = serialize($u);
// 结果：O:4:"User":1:{s:8:"username";s:6:"xiaodi";}
// O      —— Object（这是一个对象）
// 4      —— 类名 "User" 占 4 个字符
// "User" —— 类名
// 1      —— 这个对象有 1 个属性
// s:8:"username" —— 属性名是字符串，占 8 字符，内容是 username
// s:6:"xiaodi"   —— 属性值是字符串，占 6 字符，内容是 xiaodi

$u2 = unserialize($s);
// $u2 现在是一个新的 User 对象，username = 'xiaodi'
```

**我实测验证**（环境：Ubuntu 24.04 容器，PHP 8.3.6 CLI）：用原笔记 256 题的代码跑出来的序列化结果，和原笔记记录的字符串**完全一致**，说明这个基础语法从早期 PHP 到 8.3 一直没变：

```
O:11:"ctfShowUser":3:{s:8:"username";s:6:"xiaodi";s:8:"password";s:9:"xiaodisec";s:5:"isVip";b:1;}
```

### 1.3 读懂这串字符串的关键字段

| 片段 | 作用 | 为什么需要 |
|---|---|---|
| `O:数字:"类名"` | 声明反序列化出来的是哪个类的对象 | 决定了等下会调用哪个类的方法——这是攻击者能"选类"的关键 |
| 紧跟的数字 | 声明有几个属性 | PHP 按这个数字决定读几组属性就收工；数字和实际属性数不一致时会出现第 6 节讲的绕过技巧 |
| `s:长度:"内容"` | 字符串类型的属性名或属性值，长度是**字节数** | **我在实测时亲手踩过这个坑**：把 `"id;whoami"`（9 个字节）写成 `s:8`，直接解析失败返回 false。长度数一个都不能错，这是初学者最容易卡住的地方，见第 11 节易错点 |
| `b:1` / `b:0` | 布尔值 true / false | — |

易错点提前预警：**手写 payload 时字符串长度按字节数而不是"看起来有几个字符"去数**，中文、特殊符号都要用代码算（`strlen()`），不要凭眼睛数。

---

## 2. PHP 魔术方法（Magic Methods）

### 2.1 真正和反序列化攻击相关的几个 🔴 核心 —— 必须吃透，动手复现

魔术方法是 PHP 类里**不用你手动调用、满足条件就自动触发**的方法。反序列化漏洞能成立，核心就是攻击者**选中了一个"自动触发点"**。

| 方法                            | 自动触发的时机                            | 为什么是攻击入口                                            | 实际开发中本来是干嘛的（正常用途）                                                                                                                        |
| ----------------------------- | ---------------------------------- | --------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `__destruct()`                | 对象没有任何引用了（通常是脚本执行到末尾）时自动调用         | 几乎**每次反序列化最后都会触发**，是最常见、最稳的利用点                      | 对象销毁时的"收尾工"：关文件句柄/数据库连接、提交或回滚事务、删除临时文件、写结束日志。C++ 的析构函数、Java 的 `finalize`/`AutoCloseable` 是同一类需求；框架里的流对象、数据库连接包装类常靠它释放资源 |
| `__wakeup()`                  | `unserialize()` 执行时自动调用            | 本来是给开发者"重建资源"（比如重新打开数据库连接）用的，一旦里面有危险操作就能被直接打穿       | 和 `__sleep()` 成对：`__sleep()` 在序列化时返回"哪些属性要存"（把不可序列化的资源如 PDO 连接排除掉），`__wakeup()` 在反序列化后把这些资源**重新建起来**。缓存（Redis/Memcache 存对象）、Session 存对象时需要它。注意 `unserialize()` **不调用 `__construct()`**，所以 `__wakeup()` 是反序列化后唯一的初始化机会 |
| `__toString()`                | 对象被当成字符串使用时（如 `echo $obj`、拼接字符串）触发 | 常作为 POP 链里的"跳板"，把反序列化和后续代码逻辑接起来                     | 给对象一个"字符串外观"，省掉到处写 `$obj->getXxx()`：打日志、拼 SQL/URL/HTML、模板里直接输出。框架里 URL、HTML、Money、路径这类**值对象**几乎都有它；`__toString()` 必须返回 string，里面抛异常在 PHP 7.4 之前是直接 Fatal error、7.4 起变成可捕获的 `Error` |
| `__call()` / `__callStatic()` | 调用一个不存在的方法时触发                      | POP 链里用来"劫持"方法调用                                    | 做**动态转发/代理**：方法不存在时转给内部对象。真实例子——Laravel 的 Facade 用 `__callStatic()` 把 `Cache::get()` 转发到容器里解析出的实例；Eloquent 模型 `User::where()` 静态调用经 `__callStatic()`、`$user->where()` 经 `__call()` 转给 Query Builder。也用于 RPC 客户端动态生成方法、日志/事务拦截 |
| `__get()` / `__set()`         | 读取/设置一个不可访问（不存在或私有）的属性时触发          | 同上，劫持属性访问                                           | 做属性访问的"中间层"：**懒加载**（Eloquent 里 `$user->posts` 第一次访问才去查库）、只读封装、动态 getter/setter（ActiveRecord 风格）、配置对象 `$config->db_host` 直接读配置项、模板引擎变量查找。PHP 8.2 起动态属性已弃用，更依赖它做兜底 |
| `__invoke()`                  | 把对象当函数调用时（如 `$obj()`）触发            | 常见于回调函数场景被滥用，比如 `array_map('func', ...)` 类的调用点传入了对象 | 让一个对象同时是"**带状态的函数**"：比闭包多了构造函数注入、可复用、可单独测试，所以路由处理器、事件监听器、中间件、校验器常写成可调用类（`array_map($validator, $list)` 这种用法） |

**为什么"正常用途"会变成"攻击入口"**：这一列不是给你背八股用的，而是让你在源码里看到某个魔术方法时**立刻猜出它对应的业务场景**——比如看到 `__get()` 就想到懒加载、看到 `__call()` 就想到框架转发。这些方法本来是"语法糖 + 生命周期钩子"，图的是让对象用起来像普通值、普通函数一样顺手；但 `unserialize()` 会**跳过 `__construct()` 直接往属性里塞值**，于是所有"拿属性去做事"的自动回调，都变成了攻击者的遥控按钮：开发者写 `__destruct()` 时想的是"顺手关掉我自己的连接"，攻击者塞进来的属性却是 `system($this->cmd)` 里的那条命令。

> 生活化类比：魔术方法像自动感应设备——人走近自动开门、天暗自动亮灯，图的是省事。反序列化漏洞相当于有人能绕过门禁、直接改掉传感器的参数，感应功能照样触发，触发的却是攻击者想要的动作。
> 类比不准处：感应设备只是被动响应物理信号，本身没有好坏；魔术方法里的代码是开发者写的业务逻辑，**能被利用是因为里面恰好有危险操作**（`system`、`file_put_contents`、`eval`）或能把对象链接起来，问题不在魔术方法这个语言特性本身。

（前置知识：PHP 面向对象基础 + 官方手册 [Magic Methods](https://www.php.net/manual/en/language.oop5.magic.php)，里面每一条都有"什么时候被调用"的原文说明。）

**我实测验证了 `__destruct` 的自动触发**（环境同上，PHP 8.3.6）：

```php
<?php
class B {
    public $cmd = '';
    public function __destruct() {
        echo "[__destruct 被自动触发] 即将执行: {$this->cmd}\n";
        // 真实漏洞里这里是 system($this->cmd)，教学示意已注释掉
    }
}
$payload = 'O:1:"B":1:{s:3:"cmd";s:9:"id;whoami";}';
unserialize($payload);
```

实测输出：`[__destruct 被自动触发] 即将执行: id;whoami` —— 整个脚本里**没有任何地方手动调用了 `__destruct`**，它是反序列化之后自动跑出来的，这就是漏洞成立的关键机制。

### 2.2 这些魔术方法在实际开发里长什么样（可运行示例）🟡 重要 —— 懂场景，见到能认出

2.1 那张表回答"为什么会成为攻击入口"，这一节回答另一个问题：**这些方法是被什么正常业务需求逼出来的**。六个示例都是可运行的小程序，放在同目录 `魔术方法开发示例/` 下，每条都有对应的实测输出；**笔记里的代码块和 `.php` 文件都带逐行中文注释**（笔记里省掉的是 `FakeDb`、`QueryBuilder` 这类配角类，要跑完整版看文件）。

| 文件 | 演示的业务场景 | 对应方法 |
|---|---|---|
| `01_destruct.php` | 临时文件清理 + 日志缓冲落盘 | `__destruct()` |
| `02_wakeup.php` | 把对象存进缓存 / Session，读回时重建数据库连接 | `__sleep()` + `__wakeup()` |
| `03_tostring.php` | 金额值对象直接拼进日志、模板 | `__toString()` |
| `04_call.php` | ORM 把不存在的 `where()` 转发给 Query Builder（Laravel Facade / Eloquent 的精简版） | `__call()` / `__callStatic()` |
| `05_get_set.php` | 懒加载关联数据 + 拦截动态属性 | `__get()` / `__set()` / `__isset()` |
| `06_invoke.php` | 带参校验器当回调传给 `array_filter` / `usort` | `__invoke()` |

> [!note] 🔎 实测环境
> Windows + phpstudy_pro 自带的 **PHP 7.3.4 NTS CLI**，六个文件都先 `php -l` 过语法检查再实际运行（代码同时兼容 PHP 8.x；PHP 8.2 起动态属性弃用，示例走的是 `__set` 收进内部数组，不创建动态属性）。运行命令：
> `"D:\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe" "魔术方法开发示例/01_destruct.php"`

#### 先扫一眼：读这几段代码会用到的 PHP 语法（不熟就先看这个）

| 写法 | 意思 | 例子里在哪出现 |
|---|---|---|
| `$x` | 变量，`$` 不能省 | 到处都是 |
| `$this` | 当前这个对象自己 | `$this->path` |
| `->` | 访问对象的属性 / 方法 | `$task->write('任务 1 完成')` |
| `::` | 访问静态成员、类常量 | `UserSession::$constructCount`、`self::` |
| `.` | 字符串拼接（不是加号） | `"长度 = " . $n` |
| `=>` | 数组的"键 => 值" | `['id' => 7]` |
| `[...]` | 数组；`$arr[] = $x` 是往末尾追加 | `$this->lines[] = $line` |
| `new` | 按类造对象，顺带自动跑 `__construct()` | `new TempFile('report')` |
| `public` / `private` / `protected` | 谁能访问：所有人 / 只有类自己 / 自己和子类 | 每个类的属性上 |
| `static` | 属于类本身、所有对象共享一份 | `public static $constructCount = 0` |
| `===` | 严格比较（类型也要一样）；`==` 只比值 | `$this->posts === null` |
| `? :` | 三元运算：条件真取前一个，假取后一个 | `(file_exists($victim) ? '是' : '否')` |
| `try / catch` | 异常处理：出事先被 `throw` 抛出，再被 `catch` 接住 | 04、05 的后半段 |

> 笔记里的代码块已经逐行带注释；每个 `.php` 文件头部还多一段"给 PHP 新手的前置说明"（分课列新语法），想看完整可运行版就打开文件。查某个函数时直接访问 `php.net/函数名`（如 `php.net/strlen`）。

#### ① `__destruct()`：对象销毁时收尾（临时文件清理）

**业务需求**：临时文件、日志缓冲、数据库连接这些资源，希望用完自动关掉、自动删掉，不想在每个出口都手写 `close()`。
**关键设计**：写盘和清理都拖到 `__destruct()` 里做——对象只要没人引用了就一定会走到这里。

```php
class TempFile
{
    public $path;          // 临时文件路径（真实项目里多半是 private；这里写 public 方便后面演示攻击）
    private $handle;       // 文件句柄：fopen() 返回的"操作凭证"，后面的 fwrite / fclose 都靠它
    private $lines = [];   // [] 是空数组，用来暂存还没写盘的日志行（内存缓冲）

    // new TempFile() 时自动执行，负责初始化
    public function __construct($prefix = 'task')
    {
        // sys_get_temp_dir()：系统临时目录；DIRECTORY_SEPARATOR：路径分隔符（Win 下是 \）
        // getmypid()：当前 PHP 进程号，拼进文件名避免多个进程撞名
        $this->path   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . getmypid() . '.log';
        // fopen(路径, 'w')：以写入模式打开文件，不存在就新建、存在就先清空
        $this->handle = fopen($this->path, 'w');
    }

    // 普通方法：把一行日志放进内存缓冲（$this->lines[] = $line 等价于 array_push）
    public function write($line) { $this->lines[] = $line; }

    // 对象"没人引用"时 PHP 自动调用（unset / 脚本结束 / 变量被重新赋值）
    public function __destruct()
    {
        // is_resource()：判断是不是可用的文件句柄。
        // 攻击者 unserialize 造的对象没跑 __construct，$handle 是 null -> 这里为 false，跳过写盘
        if (is_resource($this->handle)) {
            // foreach 遍历数组；fwrite 写文件；PHP_EOL 是跨平台换行符
            foreach ($this->lines as $line) fwrite($this->handle, $line . PHP_EOL);
            fclose($this->handle);      // 关闭句柄，释放系统资源
        }
        // is_string / !== '' / is_file：确认是字符串、非空、且是真实存在的文件
        if (is_string($this->path) && $this->path !== '' && is_file($this->path)) {
            unlink($this->path);   // ⚠ 删除文件。$path 一旦可控，这句就是"删除任意文件"
        }
    }
}

$task = new TempFile('report');    // new：按图纸造对象，自动执行 __construct()
$task->write('任务 1 完成');       // -> 调用对象的方法
unset($task);                      // 删除变量、引用归零 -> 立刻触发 __destruct()
```

实测输出（文件的后半段是攻击演示，见下）：

```
[__construct] 创建临时文件: C:\Users\Administrator\AppData\Local\Temp\report_25972.log
[write] 缓冲中: 任务 1 完成
[__destruct] 自动触发：写盘 1 行 + 关句柄 + 删临时文件
```

**同一段代码，攻击者怎么用**：`unserialize()` 不跑 `__construct()`，攻击者只要给 `path` 塞一个任意文件路径，脚本结束时 `__destruct()` 照样执行 → **任意文件删除**。`01_destruct.php` 里实测：

```
受害文件存在吗: 是  (C:\Users\Administrator\AppData\Local\Temp\important_data.txt)
payload: O:8:"TempFile":1:{s:4:"path";s:60:"C:\Users\Administrator\AppData\Local\Temp\important_data.txt";}
[__destruct] 自动触发：写盘 0 行 + 关句柄 + 删临时文件
受害文件存在吗: 否        <- 全程没有手动调用任何方法，文件就没了
```

（上面 `s:4:"path"` 对应 public 属性；真实代码若是 `private $path`，序列化串里的属性名会变成 `\0TempFile\0path`——审计判断属性可见性的小线索。）

#### ② `__sleep()` + `__wakeup()`：缓存里存对象，读回时重建资源

**业务需求**：把用户会话对象存进 Redis / Session 文件，下一个请求读回来还能直接 `->listUsers()`；但数据库连接这种资源不能被序列化，所以 `__sleep()` 存的时候把它排除，`__wakeup()` 读回来时重新连上。

```php
class UserSession
{
    public $username;
    private $db;                 // 数据库连接对象（真实里是 PDO）；连接是资源，存不进字符串

    public function __construct($username)
    {
        $this->username = $username;
        $this->db = new FakeDb('__construct');   // 正常流程：构造时连库
    }

    // serialize() 时自动调用：返回"要保存哪些属性名"的数组
    public function __sleep()
    {
        return ['username'];     // 只存 username，db 不进字符串
    }

    // unserialize() 时自动调用：把上面没存的资源补回来
    public function __wakeup()
    {
        $this->db = new FakeDb('__wakeup');      // 重新连库
    }

    // 业务方法：没连接时调用会报 Fatal error（Call to a member function query() on null）
    public function listUsers() { return $this->db->query('SELECT name FROM users'); }
}

$saved = serialize(new UserSession('xiaodi'));   // 触发 __sleep：对象 -> 字符串
// 另一个请求里（内存里已经没有原对象了）：
$restored = unserialize($saved);                 // 触发 __wakeup；注意不调 __construct
$restored->listUsers();                          // 靠 __wakeup 重建的 $db 才能跑
```

实测输出：

```
===== 1. 正常创建对象 =====
[FakeDb] 在 __construct 里建立数据库连接
构造方法执行次数: 1

===== 2. 序列化（比如存进 Redis / Session 文件）=====
[__sleep] 触发：只保存 username，不保存 db 连接
保存的字符串: O:11:"UserSession":1:{s:8:"username";s:6:"xiaodi";}

===== 3. 另一个请求里读回来（内存里已经没有原对象了）=====
[__wakeup] 触发：重新建立数据库连接
[FakeDb] 在 __wakeup 里建立数据库连接
username = xiaodi
构造方法执行次数: 1（unserialize 不调 __construct）
wakeup 执行次数: 1
[FakeDb] 执行 SQL: SELECT name FROM users
读数据: xiaodi, ergou
```

注意第 2 步保存的字符串里**只有 `username`**，`db` 根本没进字符串——这就是 `__sleep` 的作用。第 3 步里 `__construct` 一次都没跑，全靠 `__wakeup` 把连接补回来；**没有 `__wakeup` 的话，`listUsers()` 会直接 Fatal error（Call to a member function query() on null）**。漏洞视角：`__wakeup` 是开发者亲手写的"反序列化后第一段代码"，攻击者最想要的就是这里（或这里的属性）有危险操作。

#### ③ `__toString()`：值对象直接当字符串用

**业务需求**：金额、URL、HTML 这类"值对象"天天要拼进日志和模板。有 `__toString()` 就能直接 `echo`，不用满篇 `$price->format()`。

```php
class Money
{
    private $cents;      // 用"分"存整数，避免 0.1 + 0.2 这种浮点误差
    private $currency;   // 币种，字符串

    public function __construct($cents, $currency = 'CNY')
    {
        $this->cents = (int)$cents;      // (int) 强制转整数，防止传进字符串或小数
        $this->currency = $currency;     // 不传第二个参数时默认 'CNY'
    }

    // Money $other 是类型声明：参数必须是 Money 对象；返回新对象，不修改原对象
    public function add(Money $other) { return new Money($this->cents + $other->cents, $this->currency); }

    // 把对象当字符串用时自动调用；规则：必须 return 一个 string（不能 echo）
    public function __toString()
    {
        // 三元表达式 A ? B : C：A 为真取 B，为假取 C；这里 CNY 显示 ¥，其他显示 $
        // === 严格比较（值和类型都要一样）；number_format(数值, 2)：保留 2 位小数
        return ($this->currency === 'CNY' ? '¥' : '$') . number_format($this->cents / 100, 2);
    }
}

// (new Money(1299))：先造 12.99 元的对象 -> ->add(...)：再和 5.00 元相加得到 17.99 元对象
$total = (new Money(1299))->add(new Money(500));

echo "合计: " . $total;          // . 的右边是对象 -> 自动调 __toString()
echo "合计: {$total}";           // 双引号里的 {$total} 插值 -> 自动调 __toString()
printf("合计: %s\n", $total);    // printf 的 %s 位置要字符串 -> 自动调 __toString()
// 如果没写 __toString()，上面三处都会直接报错：
// Object of class Money could not be converted to string
```

实测输出：

```
1) 字符串拼接: ¥12.99
2) 双引号内插值: ¥5.00
3) printf 当字符串用: ¥17.99
4) 强制转字符串取长度: 7
```

`__toString()` 必须返回 string。漏洞视角：它常被当成 POP 链的"跳板"——因为代码里到处有 `"".$obj`、`strlen($obj)` 这类隐式转换，攻击者把对象塞进参数就能逼代码调用它。

#### ④ `__call()` / `__callStatic()`：把调用转发给内部对象

**业务需求**：`User::where('id', 1)->limit(1)->get()` 里，`where` / `limit` 并不定义在 `User` 上，是靠 `__callStatic` / `__call` 转发给内部的 `QueryBuilder`。Laravel 的 Facade（`Cache::get()`）和 Eloquent 模型就是这套机制。

```php
class Model
{
    // protected：自己和子类能访问，类外不能；这里存着真正干活的 QueryBuilder
    protected $query;
    // new Model() / new User() 时自动执行
    public function __construct() { $this->query = new QueryBuilder(); }

    // $user->where(...) 调的方法在 Model / User 上不存在 -> PHP 自动进这里
    // $name = 方法名字符串；$args = 调用时传的参数（数组形式）
    public function __call($name, $args)
    {
        // method_exists(对象, 方法名)：检查内部对象有没有这个方法，没有就抛异常
        if (!method_exists($this->query, $name)) {
            throw new BadMethodCallException("方法 {$name} 不存在");   // throw：抛异常，外面 try/catch 能接住
        }
        // [$this->query, $name] 是 callable 写法：等价于手动调 $this->query->$name(...$args)
        return call_user_func_array([$this->query, $name], $args);
    }

    // User::where(...) 调的是不存在的静态方法 -> 自动进这里
    public static function __callStatic($name, $args)
    {
        $instance = new static();            // new static()：new 出实际调用的那个子类（这里是 User）
        return $instance->$name(...$args);   // $instance->$name：变量当方法名用；...$args 展开参数数组
                                             // 返回的是 QueryBuilder 自己，所以能接着 ->limit()->get()
    }
}

class User extends Model {}   // extends 继承：User 拥有 Model 的全部 public / protected 方法
```

实测输出：

```
1) 静态链式调用 User::where('id', 1)->limit(1)->get():
  [__callStatic] 静态调用 where()，先 new 一个实例再转发
  [__call] where() 不存在，转发给 QueryBuilder
  [QueryBuilder] where(id, 1)
  [QueryBuilder] limit(1)
   => SELECT * FROM users WHERE id = '1' LIMIT 1

2) 实例调用 $user->where('name', 'xiaodi')->get():
  [__call] where() 不存在，转发给 QueryBuilder
  [QueryBuilder] where(name, xiaodi)
   => SELECT * FROM users WHERE name = 'xiaodi'

3) 方法名打错（真不存在）:
  [__call] whree() 不存在，转发给 QueryBuilder
   捕获到异常: 方法 whree 不存在
```

漏洞视角：正因为 `__call` 会把"任何不存在的调用"接住，POP 链里可以拿它当"万能中转"——对象只要有 `__call`，随便调个方法名都能进它的逻辑。

#### ⑤ `__get()` / `__set()`：属性访问的中间层（懒加载）

**业务需求**：`$user->posts` 看起来像普通属性，其实第一次访问才去查库（懒加载），第二次直接用缓存；给不存在的属性赋值时，`__set` 把值收进内部数组，而不是乱加动态属性。

```php
class User
{
    // private 属性，类外面直接 $u->data 读不到 -> 触发 __get
    // 关联数组写法：['键' => 值]；读的时候写 $this->data['id']
    private $data  = ['id' => 7, 'name' => 'xiaodi'];
    private $posts = null;      // null = 还没查库；第一次访问时才填（懒加载）

    // 读一个外面访问不到的属性时自动进来；$name 是被读的属性名
    public function __get($name)
    {
        if ($name === 'posts') {
            if ($this->posts === null) {              // === null：判断"还没加载"的标准写法
                // 真实项目里这里是一次 SELECT；懒加载：用到才查
                $this->posts = ['PHP 反序列化入门', 'POP 链构造'];
            }
            return $this->posts;                      // return 出去后，$u->posts 就是这个数组
        }
        // array_key_exists(键, 数组)：判断数组里有没有这个键
        if (array_key_exists($name, $this->data)) {
            return $this->data[$name];
        }
        // 找不到就抛异常，比默默返回 null 更容易发现问题
        throw new OutOfBoundsException("属性 {$name} 不存在");
    }

    // 给外面访问不到的属性赋值时自动进来；写进内部数组而不是创建动态属性
    public function __set($name, $value) { $this->data[$name] = $value; }

    // isset($u->xxx) / empty($u->xxx) 时自动进来
    public function __isset($name) { return array_key_exists($name, $this->data); }
}

$u = new User();
$u->name;              // __get：data 是 private，外部读不到 -> 被拦下来
count($u->posts);      // __get：第一次走"查库"，第二次用缓存
$u->nickname = '折酒'; // __set：nickname 不是声明的属性 -> 被拦下来
isset($u->name);       // __isset
```

实测输出（节选）：

```
1) 读私有数组里的字段:
  [__get] 从 data 里取 id
  [__get] 从 data 里取 name
   id = 7, name = xiaodi

2) 懒加载：第一次访问 posts 才查库，第二次不查:
  [__get] 第一次访问 posts -> 查库（第 1 次查询）
   文章数 = 2
  [__get] 再次访问 posts -> 直接用缓存，不查库
   文章数 = 2

3) 给不存在的属性赋值:
  [__set] 拦截给不存在的属性 nickname 赋值
  [__get] 从 data 里取 nickname
   nickname = 折酒

4) isset:
  [__isset] isset($name)
  [__isset] isset($notexist)
bool(true)
bool(false)

5) 访问真不存在的属性:
   抛出: 属性 avatar 不存在
```

漏洞视角：`__get` 常出现在 POP 链的中段——链条前一步读了 `$obj->something`，就掉进 `__get` 里继续往下走。

#### ⑥ `__invoke()`：带状态的函数

**业务需求**：校验器要带参数（最小长度 4）。闭包也能写，但没法舒服地做依赖注入、不好单测；写成可调用对象后，直接传给 `array_filter` / `usort` 当回调。

```php
class MinLength
{
    private $min;                                                // 校验规则：最小长度
    public function __construct($min) { $this->min = $min; }     // 状态（参数）在构造时注入

    // 把对象当函数调用（$validator('abc')）时自动进来；返回值就是这次"调用"的结果
    public function __invoke($value)
    {
        // is_string：不是字符串直接判失败；strlen 取字节长度；&& 是逻辑与（两边都真才为真）
        return is_string($value) && strlen($value) >= $this->min;
    }
}

class ByLength
{
    // usort 要求回调接收两个参数；返回值：负数 a 在前，0 相等，正数 b 在前
    public function __invoke($a, $b) { return strlen($a) - strlen($b); }
}

$inputs = ['ab', 'xiaodi', '123456', 'php'];                    // [] 是数组字面量
// array_filter(数组, 回调)：对每个元素调一次 $validator(元素)，留下返回 true 的
$valid  = array_filter($inputs, new MinLength(4));
// usort(数组, 比较回调)：按回调规则原地排序
$list   = ['xiaodi', 'php', 'deserialization'];
usort($list, new ByLength());
```

实测输出：

```
长度 >= 4 的通过: xiaodi, 123456
bool(false)
bool(true)
按长度排序: php, xiaodi, deserialization
```

漏洞视角：任何"把参数当函数调"的地方（`array_filter`、`usort`、`array_map`、框架的中间件 / 事件监听器）一旦传进来一个对象，就会触发它的 `__invoke`。

---

### 2.3 其余魔术方法 ⚪ 扫过 —— 极少直接用于反序列化攻击，知道名字即可

`__construct()`（对象 new 时触发，正常用法而非攻击点；`__sleep()`、`__isset()` 已在 2.2 示例里出现过）、`__unset()`、`__set_state()`、`__clone()`、`__autoload()`（已废弃，被 `spl_autoload_register` 取代）、`__debugInfo()`。这些要么是正常业务逻辑用的，要么极少出现在真实的 POP 链里，用到时查 PHP 官方手册的 Magic Methods 页面即可。

---

## 3. 反序列化漏洞为什么会存在（root cause）🔴 核心 —— 必须吃透，动手复现

### 3.1 正常流程 vs 出问题的流程

正常设计意图：程序自己生成序列化字符串（比如存 Session），过一会儿自己读回来反序列化，**输入永远是程序自己写的，可信**。

出问题的地方：开发者让 `unserialize()` 直接处理了**用户能控制的数据**（Cookie、GET/POST 参数、文件内容），却假设了"反序列化出来的东西都是无害数据"。

**数据流**：用户输入（Cookie/参数） → 未经检查直接进 `unserialize()` → PHP 按字符串内容**任意实例化攻击者指定的类** → 自动触发该类的魔术方法 → 魔术方法里的危险代码被执行

### 3.2 代码层面长什么样

```php
<?php
// ❌ 有问题的写法
class B {
    public $cmd = '';
    public function __destruct() {
        system($this->cmd);   // ← sink：危险函数在这里，直接执行任意命令
    }
}
$data = unserialize($_GET['x']);  // ← source：用户输入从这里进来，未做任何类型/类名限制
```

```php
<?php
// ✅ 修复后的写法：PHP 7+ 提供了 allowed_classes 选项
class B {
    public $cmd = '';
    public function __destruct() {
        system($this->cmd);
    }
}
// 第二个参数限制了只允许哪些类被反序列化出来，拒绝一切其他类
$data = unserialize($_GET['x'], ['allowed_classes' => false]);
// allowed_classes => false 表示完全不允许还原成对象，统统变成 __PHP_Incomplete_Class
// 如果业务确实需要某些类，写成 ['allowed_classes' => ['User', 'Order']] 白名单
```

一两句话讲清楚为什么修复有效：`allowed_classes` 本质是给 `unserialize()` 加了一道"类名白名单"，攻击者就算能控制整个字符串，也造不出不在白名单里的对象，自然也就触发不了那些危险的魔术方法。**代码审计时看到裸的 `unserialize($_GET...)` / `unserialize($_COOKIE...)` 且没有第二个参数，就要立刻警觉。**

---

## 4. POP 链构造：起点 / 跳板 /终点 🔴 核心 —— 必须吃透，动手复现

> [!note] 🔎 补充（非原笔记内容）
> 原笔记这里写的是"见图"，图片没有上传。下面的内容是我按 POP（Property-Oriented Programming，面向属性编程）链构造的通用思路补充的，不是原笔记原文。

### 4.1 为什么需要"链"

最理想情况：目标类自己在 `__destruct` 里直接写了 `system($this->cmd)`，一步到位。但真实项目里，危险函数往往藏在一个**普通方法**里（不是魔术方法），没人会自动调用它。这时候单靠反序列化触碰不到它，就需要找一条"自动触发点 → ... → 危险方法"的调用链，像多米诺骨牌一样一路推过去——这就是 POP 链。

### 4.2 三个角色

| 角色 | 含义 | 怎么找 |
|---|---|---|
| **起点（Entry）** | 反序列化后第一个被自动触发的魔术方法，通常是 `__destruct` 或 `__wakeup` | 看哪些类实现了这两个方法 |
| **跳板（Gadget）** | 起点方法里调用了某个属性的方法/把属性当字符串用，而这个属性可以被攻击者替换成"别的对象"，从而把执行流程带到另一个类里 | 看起点方法内部有没有 `$this->属性->方法()`、`echo $this->属性` 这类代码，属性正好是 `public`（可被外部赋值） |
| **终点（Sink）** | 真正的危险函数所在，如 `system()`、`eval()`、`file_put_contents()`、拼接 SQL 的地方 | 顺着跳板找有没有执行命令/读写文件/拼 SQL 的函数调用 |

### 4.3 CTFShow 257 题就是一条最短的 POP 链（已实测验证）

```php
class ctfShowUser{             // 起点
    public $class = 'backDoor';
    public function __construct(){
        $this->class = new backDoor();   // 把属性替换成了另一个对象
    }
}
class backDoor{                // 跳板 + 终点合并在一起
    public $code = 'system("tac flag.php");';
    // 原题里这个 $code 字符串会在别处被 eval，本身没有自动触发方法
    // 实际 CTFShow 题目依赖题目环境里额外的调用逻辑触发 eval($this->code)
}
```

我实测生成的序列化字符串和原笔记记录的完全一致（长度、结构都对得上），证明这条嵌套对象结构能被正确还原：

```
O:11:"ctfShowUser":1:{s:5:"class";O:8:"backDoor":1:{s:4:"code";s:...;}}
```

**链路读法**：反序列化 `ctfShowUser` → 它的 `class` 属性不是普通字符串，而是一个完整的 `backDoor` 对象 → 后续业务代码一旦对 `$this->class` 做了类似 `eval($this->class->code)` 的操作，就等于攻击者指定的代码被执行了。**攻击者真正控制的，是把哪个类塞进了 `class` 这个属性里**，这正是 POP 链的精髓：不是攻击者自己写代码，而是把目标项目里"已经存在但正常情况下不会被这样组合"的类拼接起来。

---

## 5. CTFShow 254-258 实战：从"认权限"到"改参数"再到"换对象" 🟡 重要 —— 懂原理，用到会查

这组题是一条由浅入深的练习链，体现的是"攻击者能控制 Cookie/参数里的序列化字符串，就能控制反序列化出来的对象内容"这件事的递进：

- **254**：只是对象逻辑和执行流程的热身，理解"Cookie 里存的是序列化对象"。
- **255/256**：直接改对象的属性值（比如把 `isVip` 改成 `true`），**本质是越权**——不是魔术方法攻击，而是单纯的"数据没做校验就被信任了"。
- **257**：把某个属性从"普通值"换成"一整个对象"，是 POP 链雏形（见第 4.3 节）。
- **258**：在 257 基础上加了一层**过滤绕过**——原始 payload 会被 `str_replace(':11', ':+11', ...)` 这类正则/过滤处理，攻击者要让处理后的字符串依然能被正确解析。

**用到时去哪查**：这类具体题目的 payload 构造套路，直接在 [CTFShow](https://ctf.show) 官方题库对照着打，或用 `phpggc` 工具生成常见框架（Laravel/ThinkPhp/Symfony）的现成 POP 链，不需要背。

> [!note] 🔎 补充（非原笔记内容，我已实测核实）
> 258 题这种"把 `:11` 替换成 `:+11`" 的过滤绕过手法，**我在 PHP 8.3.6 上实测失败**：
> ```
> 测试 payload: O:+11:"ctfShowUser":1:{s:8:"username";s:6:"xiaodi";}
> 结果: unserialize(): Error at offset 0 of 52 bytes → bool(false)
> ```
> 说明这个具体的 `+` 号绕过手法在较新的 PHP 版本上**不再生效**（CTFShow 原题运行环境通常是较早期的 PHP 5.x/7.x，那边我没有环境复现）。**这是原笔记与我的实测结果冲突的地方，如实指出**：这类"钻过滤器空子"的绕过手法**强依赖具体 PHP 版本**，拿到真实目标时第一步永远是先确认 `phpinfo()` 或响应头里的 PHP 版本号，再决定这类技巧是否适用，不要直接套用网上的 payload。

---

## 6. `__wakeup` 的属性计数绕过（CVE-2016-7124 式）🔴 核心 —— 必须吃透，动手复现

### 6.1 它是什么

开发者经常在 `__wakeup()` 里做"安全检查"（比如清空危险属性），企图以此防御反序列化攻击。但 PHP 有一个长期存在的解析特性：**如果序列化字符串里声明的属性个数，比对象实际拥有的属性个数要多，`__wakeup()` 会被跳过，直接进入后续流程（比如 `__destruct`）**。

> 类比：这就像快递单上写了"内含 2 件商品"，但箱子里实际只放了 1 件。正常验货流程（`__wakeup`，相当于开箱清点）发现数量对不上，直接放弃清点、把箱子原样放行，后面该干嘛干嘛——而本该在清点时被没收的违禁品（恶意属性）就这样被放过去了。

### 6.2 我的实测验证（环境：PHP 8.3.6）

```php
class C {
    public $code = '';
    public function __wakeup(){
        $this->code = '';   // 模拟安全过滤：清空危险属性
    }
    public function __destruct(){
        echo "最终执行内容: {$this->code}\n";
    }
}
```

| 场景 | payload（属性个数字段） | 结果 |
|---|---|---|
| 正常个数（1） | `O:1:"C":1:{s:4:"code";s:9:"id;ls -la";}` | `__wakeup` 正常触发，`code` 被清空，最终执行内容为空——**防御生效** |
| 把个数改大（2） | `O:1:"C":2:{s:4:"code";s:9:"id;ls -la";}` | PHP 报一个 Warning（`Unexpected end of serialized data`），但**跳过了 `__wakeup`**，`code` 没被清空，`__destruct` 里执行内容依然是 `id;ls -la` |

**这条绕过在 PHP 8.3.6 上依然成立**（会报 Warning，但 Warning 在生产环境通常只会写进日志，不会阻断执行）。这是渗透测试里遇到"有 `__wakeup` 防御"时的第一反应：**先试试把属性个数改大一位，看防御是不是形同虚设**。

---

## 7. 黑盒场景：没有源码时怎么找反序列化点 🟡 重要 —— 懂原理，用到会查

原笔记提到的 PortSwigger Web Security Academy 的 Insecure Deserialization 靶场系列，核心训练的是黑盒识别能力：

- **识别特征**：Cookie 或参数值以 `O:` 开头（或 base64 解码后以 `O:` 开头）、长得像 `Ta21...` 这种 base64 串，都值得怀疑是序列化数据。
- **修改参数再观察**：比如原笔记贴的例子里，`access_token` 从字符串变成整数 `i:0`，就是在测试"后端会不会直接信任这个字段的类型/值"。
- **用到时去哪查**：直接上手打 [PortSwigger 的 Insecure Deserialization 系列靶场](https://portswigger.net/web-security/all-labs#insecure-deserialization)，每道题自带 solution 讲解，比死记步骤更有效。

---

## 8. 业务里长什么样（案例锚点）

**发生了什么**：2023 年，开源数据库管理工具 phpPgAdmin 被披露存在一个 PHP Object Injection 漏洞，编号 **CVE-2023-40619**，CVSS 评分 8.8（高危）。攻击者可以向特定请求参数（`$_REQUEST['ma']`）传入精心构造的序列化字符串，触发目标类的 `__wakeup()` 方法，进而执行任意 PHP 代码。

**根因对应本笔记哪一环**：和第 3 节的 root cause 完全一致——用户可控的参数被直接传进了 `unserialize()`，没有类名白名单限制；利用点正是第 2 节讲的 `__wakeup()` 魔术方法。

**造成什么业务后果**：攻击者能在运行该工具的服务器上执行任意代码，意味着完全控制那台承载数据库管理界面的服务器，进而可能影响其后端所有数据库。

**渗透测试者能从中学到什么**：反序列化漏洞不是只存在于"自己写的小项目"里，**成熟的开源项目同样会犯这个错误**；遇到任何用 PHP 写的管理后台类工具，都值得专门测一遍"有没有地方把用户输入直接丢进了 `unserialize()`"。

---

## 9. 实战怎么用

- **什么时候该想到它**：看到 Cookie / 隐藏表单字段 / 参数值是 `O:` 开头的字符串，或者 base64 解码后长这样；目标用的是 PHP 技术栈（响应头 `X-Powered-By: PHP`、`.php` 后缀）。
- **怎么验证（最小代价）**：先改一个无害字段（比如把 `isVip` 从 `false` 改成 `true`，观察权限是否真的提升），**不要一上来就扔 `system()` 类 payload**，避免对目标造成破坏。
- **怎么判断结果**：权限提升成功、报错信息里出现了你构造的类名、响应时间异常（可能触发了耗时操作），都是信号。
- **下一步**：确认能控制属性值后，去找有没有可利用的魔术方法（`__destruct`/`__wakeup`），再找有没有现成的 POP 链（优先查 `phpggc` 工具支持的框架列表，而不是自己从零找）。
- **怎么证明影响**：用最小、无破坏的方式证明——比如执行 `echo md5(时间戳)` 这类无害命令并截图回显，或读取一个事先约定的无敏感内容的文件，而**不是**直接执行 `rm`、读取真实敏感数据。这是漏洞报告里"影响证明"的标准做法，直接关系到提交 SRC/Bug Bounty 时的定级。

## 10. 防御与检测视角

开发者常见的修复方式：改用 JSON（`json_encode`/`json_decode`）代替原生序列化（JSON 格式不会触发对象重建，天然免疫此类问题）；如果业务必须用 `unserialize()`，务必加上 `allowed_classes` 白名单（见第 3.2 节）；对 `__wakeup`/`__destruct` 里的危险操作做二次校验，不要假设反序列化出来的对象"一定是自己预期的那个"。**修得不彻底的常见原因**：只加了黑名单过滤某些关键字（如过滤 `system`），但攻击者可以用别的函数（`exec`、`passthru`、`shell_exec`）绕过，这也是为什么第 6 节的"属性计数绕过"依然屡试不爽——很多团队的防御只停留在"业务逻辑层面做一次检查"，没意识到这次检查本身可以被跳过。

## 11. 易错点

- **字符串长度写死算字节数，不是字符数**：我自己在第 2.1 节的实测里就因为少算一位（`s:8` 写成了 `id;whoami` 这 9 字节的字符串）直接导致 `unserialize()` 解析失败返回 false。中文字符在 UTF-8 下一个字是 3 字节，更容易算错，建议永远用 PHP 的 `serialize()` 函数生成、再手工修改，而不是从零手写。
- **以为改了属性个数字段就万事大吉**：第 6 节的绕过会触发 PHP Warning，如果目标站点把 Warning 当错误处理并中断流程（比如自定义了严格的错误处理器），这招可能失效，拿到结果要实际验证而不是假设一定成功。
- **拿网上的 payload 直接套用真实目标**：第 5 节已经实测证明了版本差异会导致某些过滤绕过手法失效，一定先确认目标 PHP 版本。

---

## 12. 把它串起来：方法论总览

```
发现可疑输入点（Cookie/参数像 O: 开头的序列化数据）
        ↓
小改一个无害字段，验证后端是否真的信任反序列化结果
        ↓
确认目标类有没有 __destruct / __wakeup 这类自动触发方法
        ↓         ↘（没有直接可用的终点）
找到终点            找 POP 链：起点 → 跳板（属性被替换成别的对象）→ 终点（危险函数）
        ↓
有 __wakeup 做了过滤？ → 试属性计数绕过（第 6 节）
        ↓
最小代价验证影响（无害命令回显 / 读无敏感文件），不要直接搞破坏
        ↓
写进报告：影响范围 + 复现步骤 + 修复建议（白名单 allowed_classes）
```

## 13. 自测（先自己想，再看答案）

1. 用自己的话复述：为什么 `__destruct` 几乎总是反序列化攻击的"最后一棒"？
2. 场景题：某电商网站的"购物车"功能把购物车数据存在 Cookie 里，格式是 `O:xxx`，你第一步会做什么来验证这是不是可利用的反序列化点？
3. 排错题：你精心构造的 payload 提交后，页面没有任何反应（既没执行命令，也没报错），可能是哪几个原因？

<details>
<summary>参考答案</summary>

1. 因为 `__destruct` 是 PHP 对象生命周期里**唯一不需要任何额外触发条件**、只要对象失去引用就自动执行的方法——而反序列化出来的临时对象，脚本执行到末尾时几乎必然会被回收，所以它是最稳定的"自动触发点"。
2. 先改一个无害字段（比如把商品数量改成负数、把价格字段改成文本类型），观察后端有没有报错或异常现象；再尝试 base64 解码该 Cookie 看是否能看到 `O:` 结构，确认它确实是序列化数据而不是加密数据。
3. 可能性包括：(a) 属性长度字段写错导致反序列化直接失败；(b) 目标用的类名、属性名和你猜测的不一致；(c) 服务端加了 `allowed_classes` 白名单，你构造的类不在白名单内；(d) 服务端 PHP 版本和你的测试环境不同，某些解析细节（如第 5 节的 `+` 号绕过）不生效；(e) 真的没有漏洞，这个字段只是单纯的字符串，不会被 `unserialize()` 处理。

</details>

## 14. 待核实 / 存疑

- 第 5 节 258 题的 `:+` 过滤绕过手法在 CTFShow 原始题目环境（推测为 PHP 5.x/7.x）下是否生效，我没有对应版本环境复现，仅确认了在 PHP 8.3.6 下失效。
- CVE-2023-40619（第 8 节案例）的具体受影响版本号区间，建议以 NVD 官方条目（nvd.nist.gov）为准，本笔记未逐字核对版本号区间。

## 15. 来源

- 原笔记 / 课程：小迪安全课堂笔记（反序列化部分）+ CTFShow 254-258 题目
- 实测：本机容器环境，PHP 8.3.6 (cli)，Ubuntu 24.04，覆盖第 1.2、2.1、4.3、6.2 节
- 实测：本机 Windows，phpstudy_pro 自带 PHP 7.3.4 NTS (cli)，覆盖第 2.2 节六个示例（文件在 `魔术方法开发示例/` 下，全部 `php -l` 通过并实际运行）
- 联网核实（非中国大陆来源）：
  - OWASP, "PHP Object Injection" — owasp.org/www-community/vulnerabilities/PHP_Object_Injection
  - Sonar, "PHP Object Injection" 技术博客 — sonarsource.com/blog/php-object-injection
  - SonicWall 威胁情报，CVE-2023-40619（phpPgAdmin）— blog.sonicwall.com
  - PHP 官方 Bug Tracker / RFC，关于 unserialize() 解析行为的历史讨论 — bugs.php.net, wiki.php.net