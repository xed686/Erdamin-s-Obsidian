---
tags: [网络安全, OpenAPI, Nginx, HTTPS]
---

# 两件事的零基础做法：定稿 openapi.yaml、自己配一次 Nginx + HTTPS

> [!info] 🧭 知识导航
> 上级：[[MOC - 网络安全]] ｜ 首页：[[🏠 知识库首页]]
> 上一篇：[[fullstack-01-data-modeling]] ｜ 下一篇：[[learning-notes-web-architecture-and-security]]
> 🔗 相关：[[notes-auth-and-proxy-ip]] · [[鉴权与身份验证技术全景笔记]] · [[notes-symmetric-asymmetric]] · [[learning-notes-web-architecture-and-security]] · [[notes-sql-injection]]

配套文件：`openapi.yaml`、`design.md`、`fake_backend.py`（本文第二部分用）。

---

# 第一部分：怎么"定稿" openapi.yaml

## 先破除一个误解

"定稿"**不是你从零写出每个字段**，那是 AI 的活，文件已经有了。你的工作是三件事：

1. **看懂**：知道这份文件在说什么。
2. **检查**：判断它够不够让三个 AI "不用猜"就能各自写代码。
3. **冻结**：确认没问题后锁定，之后改动必须走流程。

用餐馆类比：AI 已经起草了点单规则，你是店长，负责看这份规则有没有漏洞，然后签字生效。

## 步骤 1：用 10 分钟看懂结构

**为什么**：看不懂就没法检查。**做完的效果**：你能指着任何一个接口说出"传什么、回什么、失败怎么样"。

按这个顺序读，别从头到尾硬读：

1. `info.description`：全局规则（统一返回格式、认证方式、权限原则）。这是全文最重要的一段。
2. `paths` 里只挑一个接口：`/api/auth/login`。
3. 回头去 `components/schemas` 找它引用的 `LoginInput`、`LoginData`、`Error`。

读完登录接口，你应该能复述：

| 项              | 文件里的内容                                            | 含义                       |
| -------------- | ------------------------------------------------- | ------------------------ |
| 地址和方法          | `POST /api/auth/login`                            | 往这个地址发 POST              |
| 请求体            | `username`（最长 32）、`password`（最长 64），都必填           | 前端必须传这两个字段，超长后端会拒绝       |
| 成功返回           | `{code: 0, msg, data: {token, expires_in, user}}` | 前端从 `data.token` 拿到令牌    |
| 失败返回           | `{code: 1001..., msg, data: null}`                | 前端按 `code` 判断是密码错、被锁还是别的 |
| `security: []` | 这个接口不需要登录                                         | 登录接口本身当然不能要求先登录          |

**其余接口的结构和登录完全一样**，只是字段不同。看懂一个，就看懂全部。

## 步骤 2：起一个 mock 服务器，亲手调接口（最有效）

**为什么**：mock 服务器是读取 `openapi.yaml` 后自动"假装成后端"的工具，它按文件里的例子返回数据。你亲手用 curl 调一遍，抽象的文件就变成了真实的请求和响应，这正是 Burp 里你每天看的东西。**效果**：证明文件本身能用，同时你体验到了前端 AI 开发时用的就是这个方式。

需要 Node.js（没装就去 nodejs.org 装 LTS 版）。

```powershell
# 终端 1：在 openapi.yaml 所在目录运行，启动 mock，默认监听 4010 端口
npx @stoplight/prism-cli mock openapi.yaml
```

新建 `login.json`，内容：

```json
{"username": "2025010101", "password": "abc12345"}
```

```powershell
# 终端 2：注意要写 curl.exe，PowerShell 里的 curl 是别的命令的别名
curl.exe -i -X POST http://127.0.0.1:4010/api/auth/login -H "Content-Type: application/json" -d "@login.json"
```

你会看到按文件里 example 生成的成功响应。接着做两个对比实验：

- 把 `login.json` 里的 `password` 删掉再发：mock 会拒绝（通常是 422）。**这说明契约自己就能挡掉不合格的请求**，所以前端 AI 如果漏传字段，开发时就能发现。
- 把 `password` 改成 100 个字符再发：超过 `maxLength: 64`，同样被拒。

## 步骤 3：用这份清单检查（不懂代码也能做）

**为什么**：这些是"三个 AI 各写各的会对不上"的高发点。**效果**：每一条打勾后，联调时返工的概率明显降低。

| #   | 检查什么           | 怎么查                                                                              |
| --- | -------------- | -------------------------------------------------------------------------------- |
| 1   | **每个功能都有接口**   | 拿 `design.md` 第 2 节的页面表，对每个页面写出它要调用哪些接口，缺的就是漏洞。建议自己画一张"页面 → 接口"对照表，这张表也是你以后测试的地图 |
| 2   | **每个接口说明了谁能调** | 看 `description`，应该写明学生、老师、管理员各自能不能用                                              |
| 3   | **失败情况写全**     | 每个接口至少有"没登录"、"没权限"、"找不到"、"参数不对"四类返回                                              |
| 4   | **同一个东西同一个名字** | 全文搜索，比如"岗位"不能一处叫 `posting` 一处叫 `job`；字段命名风格统一（都用 `snake_case`）                   |
| 5   | **输入有上限**      | 字符串有 `maxLength`，固定选项用 `enum`。没有上限就意味着后端可能收到 10MB 的字符串                           |
| 6   | **列表有分页**      | 返回列表的接口都要有 `page` 和 `page_size`，否则数据多了会把服务器拖垮                                    |
| 7   | **敏感字段不会被返回**  | 看 `User` 的定义，确认没有 `password_hash`、`failed_login_count` 这类字段                      |
| 8   | **安全规则前后一致**   | `info.description` 里写的规则（学生访问他人资源返回 404、CORS 不允许 `*`）要和 `design.md` 第 7 节对得上     |

## 步骤 4：让 AI 当"挑刺的人"

**为什么**：你自己没经验，就让一个**没参与写文件的新 AI** 从使用者角度找问题。它不会"替作者圆场"。**效果**：把"需要猜"的地方一次性暴露出来。

开新对话，贴上 `openapi.yaml`，然后发：

```
你是一名要根据这份 openapi.yaml 写代码的开发者。我会分别请你扮演三个角色，每次只做一个：
角色一：前端工程师。请列出所有"我必须靠猜才能写"的地方（字段含义不清、成功和失败的返回格式不明、没说明什么时候该跳转登录页等）。
角色二：后端工程师。请列出缺失的规则（没写校验范围、没写权限、没写并发处理、没写分页上限等）。
角色三：安全测试人员。请列出可能出现越权、信息泄露、批量赋值（mass assignment）的接口，并说明依据。
只指出问题和依据，不要改文件，不要写代码。
```

**把它列出的每个问题，自己判断是否成立，再决定改不改。** AI 挑出的问题里会有一部分是过度担心，判断的过程就是你在积累经验。

## 步骤 5：冻结

**为什么**：不冻结，三个 AI 会各自"顺手改一点"，联调时才发现对不上。**效果**：从此有且只有一个版本。

1. 把 `info.version` 改成 `1.0.0`。
2. 用 git 提交这一版并打标签：`git add openapi.yaml`、`git commit -m "freeze contract v1.0.0"`、`git tag v1.0.0`。
3. 告诉三个人：之后任何改动，先在群里说明、你改文件、升版本号（如 `1.0.1`），再让三方按新版本修改。
4. 校验文件本身是否合法（每次改完都跑一次）：

```powershell
pip install openapi-spec-validator
openapi-spec-validator openapi.yaml
```

---

# 第二部分：自己配一次 Nginx + HTTPS（Windows 本地练习）

## 先弄清我们要搭什么

```
浏览器 ──https://localhost(443)──▶ Nginx ──┬─ 路径 /api/*  ──▶ 假后端 127.0.0.1:8000
                                          └─ 其他路径     ──▶ 直接返回前端文件
        ◀──────── http://localhost(80) 自动跳转到 https ────────
```

- Nginx 是前台接待：对外只开 80 和 443，后端藏在后面。
- HTTPS 的作用：浏览器和 Nginx 之间的内容加密，学号和密码不会在网络上明文传输。**学校内网也一样**，同网段的人抓包就能看到明文。
- 假后端 `fake_backend.py` 的作用：它会把"Nginx 转发过来的请求头"打印出来，让你亲眼看到 Nginx 做了什么。

准备三个目录：

```
C:\nginx\                 # 步骤 1 解压 Nginx
C:\site\frontend\         # 前端文件，步骤 3
C:\certs\                 # 证书，步骤 4
```

## 步骤 1：安装 Nginx 并验证

**为什么**：先确认 Nginx 本身能跑，后面出问题才知道是配置的错。**效果**：看到欢迎页，说明 Nginx 能监听 80 端口。

1. 去 nginx.org 的 download 页面，下载 Windows 版（Stable version 的 zip），解压到 `C:\nginx`。
2. 在 `C:\nginx` 里打开终端，运行 `.\nginx.exe`（窗口会一闪而过，是正常的，它在后台运行）。
3. 浏览器打开 `http://localhost`，看到 "Welcome to nginx!" 就成功了。

常用命令（都在 `C:\nginx` 里运行）：

| 命令 | 作用 |
|---|---|
| `.\nginx.exe -t` | 检查配置文件语法，**每次改完先跑它** |
| `.\nginx.exe -s reload` | 不停机让新配置生效 |
| `.\nginx.exe -s stop` | 停止 |

**如果启动报 `bind() to 0.0.0.0:80 failed (10013)`**：80 端口被占用。用 `netstat -ano | findstr :80` 找出占用的进程。

## 步骤 2：启动假后端

**为什么**：Nginx 的"反向代理"需要有个后端可转发。**效果**：8000 端口有一个只允许本机访问的服务。

```powershell
python fake_backend.py
```

保持这个窗口开着，它会打印每个收到的请求。

## 步骤 3：放一个前端占位页

**为什么**：验证 Nginx "直接返回静态文件"这个功能。**效果**：访问网站根路径能看到你的页面，且不会打扰后端。

在 `C:\site\frontend\` 新建 `index.html`（用记事本，保存时编码选 UTF-8）：

```html
<h1>前端页面：由 Nginx 直接返回</h1>
```

## 步骤 4：用 mkcert 生成证书

**为什么**：HTTPS 需要一张"证书"，浏览器靠它确认"我连的确实是这个网站"。自己随手生成的证书浏览器不信任，会弹红色警告。mkcert 的做法是：先在你自己电脑上建一个本地"证书颁发机构"（CA），让 Windows 信任它，再用它签发证书，于是浏览器不再报警告。**效果**：`https://localhost` 前面出现小锁。

```powershell
winget install FiloSottile.mkcert
mkcert -install                       # 把本地 CA 装进系统信任库，会弹确认窗口
mkdir C:\certs
cd C:\certs
mkcert -cert-file localhost.pem -key-file localhost-key.pem localhost 127.0.0.1
```

生成的两个文件：`localhost.pem`（证书，可公开）、`localhost-key.pem`（私钥，**绝不能外传**）。

> **安全提醒（核心）**：`mkcert -install` 会在你的电脑上创建一个**根证书私钥**（用 `mkcert -CAROOT` 可以看到存放目录）。谁拿到它，谁就能为任意网站签发你这台电脑信任的证书，进而做中间人攻击。**不要上传、不要发给别人、不要放进项目仓库。** mkcert 只用于本机练习，不能用于正式部署。

## 步骤 5：写 nginx.conf

**为什么**：配置文件就是"前台接待的工作手册"。**效果**：Nginx 按手册办事——跳转、加密、分流、转发。

用下面的内容**整个替换** `C:\nginx\conf\nginx.conf`（路径一律用正斜杠 `/`，Windows 的反斜杠在这里会出错）：

```nginx
worker_processes 1;

events {
    worker_connections 1024;
}

http {
    include       mime.types;
    default_type  application/octet-stream;

    # 响应头里不再暴露 Nginx 具体版本号，减少被针对性攻击的信息
    server_tokens off;

    # ---------- 80 端口：只负责把人转到 HTTPS ----------
    server {
        listen 80;
        server_name localhost;
        return 301 https://$host$request_uri;   # 301 = 永久跳转，保持原路径
    }

    # ---------- 443 端口：真正干活的 ----------
    server {
        listen 443 ssl;
        server_name localhost;

        ssl_certificate     C:/certs/localhost.pem;
        ssl_certificate_key C:/certs/localhost-key.pem;
        ssl_protocols       TLSv1.2 TLSv1.3;    # 只允许较新的加密协议，禁掉老旧不安全的

        charset utf-8;

        # 前端文件所在目录
        root  C:/site/frontend;
        index index.html;

        # 其他所有路径：先找同名文件，找不到就回退到 index.html
        # （Vue 这类单页应用靠前端自己处理路由，需要这个回退）
        location / {
            try_files $uri $uri/ /index.html;
        }

        # 只有 /api/ 开头的请求才转发给后端
        location /api/ {
            proxy_pass http://127.0.0.1:8000;    # 注意末尾没有 / 和路径：原样转发请求路径

            proxy_set_header Host              $host;
            proxy_set_header X-Real-IP         $remote_addr;
            # 直接用真实来源 IP 覆盖，不信任客户端自己带来的 X-Forwarded-For（见步骤 7）
            proxy_set_header X-Forwarded-For   $remote_addr;
            proxy_set_header X-Forwarded-Proto $scheme;
        }

        add_header X-Content-Type-Options nosniff always;   # 禁止浏览器猜文件类型
    }
}
```

每个 `proxy_set_header` 的作用：Nginx 转发后，后端看到的"来访者"是 Nginx 本身（`127.0.0.1`），不是真正的用户。所以 Nginx 要把真实信息塞进请求头告诉后端。

保存后依次执行：

```powershell
cd C:\nginx
.\nginx.exe -t              # 必须显示 syntax is ok 和 test is successful
.\nginx.exe -s reload       # 第一次启动时用 .\nginx.exe；已运行则用 reload
```

## 步骤 6：逐项验证

**为什么**：配完不测等于没配。**效果**：确认四个功能都生效。

**① HTTPS 页面**：浏览器打开 `https://localhost`，应看到小锁和"前端页面：由 Nginx 直接返回"。

**② /api 转发**：

```powershell
curl.exe -i https://localhost/api/hello
```

应返回 JSON。同时看假后端窗口，会打印出 `Host`、`X-Real-IP`、`X-Forwarded-For`，这就是 Nginx 加上的信息。如果 curl 提示证书错误，临时加 `-k` 跳过校验。

**③ 自动跳转**：

```powershell
curl.exe -i http://localhost
```

应看到 `301` 和 `Location: https://localhost/`。

**④ 后端不对外**：用你的 Kali VM 访问 Windows 主机 IP：
- `https://<Windows的IP>`：能连上（证书会报警告，因为 Kali 不信任你电脑上的 mkcert CA，这是正常的，也说明这张证书只在你这台电脑上有效）。
- `http://<Windows的IP>:8000`：**连不上**，因为假后端只监听了 `127.0.0.1`。这就是"只有 Nginx 能访问后端"的效果。

另外访问 `https://localhost/docs`：你会看到前端页面（而不是任何文档页）。因为 Nginx **只转发 `/api/`**，FastAPI 自带的 `/docs`、`/openapi.json` 根本到不了后端，这对应 `design.md` 里"正式部署前关闭接口文档页"这一条的另一层保护。

## 步骤 7：动手做一个安全实验（核心）

**为什么**：把前面聊 Nginx 时提到的 "X-Forwarded-For 被信任" 这个漏洞亲手复现一次。**效果**：你会从"知道有这个洞"变成"知道洞是怎么来的、怎么补"。

**背景**：后端常用 `X-Forwarded-For` 判断来访 IP，用来做 IP 白名单或登录失败限速。如果这个头可以被客户端自己伪造，限制就形同虚设。

**实验 A：当前配置（安全）**

```powershell
curl.exe -k -H "X-Forwarded-For: 1.2.3.4" https://localhost/api/test
```

看假后端窗口，`X-Forwarded-For` 显示 `127.0.0.1`。伪造的 `1.2.3.4` 被 Nginx 覆盖掉了。

**实验 B：改成不安全的写法**

把 `nginx.conf` 里那一行改成：

```nginx
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
```

保存，`.\nginx.exe -t`，`.\nginx.exe -s reload`，再发同样的请求：

```powershell
curl.exe -k -H "X-Forwarded-For: 1.2.3.4" https://localhost/api/test
```

假后端现在看到 `1.2.3.4, 127.0.0.1`。**这个写法是"在客户端给的值后面追加"**，伪造的值留在了最前面。如果后端取第一个值当"用户 IP"，就被骗了。攻击者可以借此绕过 IP 限制，或让登录失败的计数记到别人头上。

做完实验记得**改回实验 A 的写法**。

**和你的项目的关系**：登录锁定（5 次锁 15 分钟）如果按 IP 计数，就必须依赖这里的配置正确。

## 步骤 8：真正部署到学校内网时有哪些不同

| 项目 | 本地练习 | 真实内网部署 |
|---|---|---|
| 系统 | Windows | 通常是 Linux 服务器，用 `apt install nginx`，配置在 `/etc/nginx/` |
| 证书 | mkcert（只信任你这台电脑） | 找学校信息中心申请内部域名和证书；或用学校内部 CA 签发，再把根证书分发给学生设备。Let's Encrypt 需要公网可验证的域名，纯内网一般不适用 |
| 访问地址 | `localhost` | 内部域名或服务器 IP，`server_name` 和证书里的名字要对得上 |
| 防火墙 | 无 | 只开放 80 和 443，后端端口和数据库端口一律不对外 |
| 前端 | 一个占位页 | `npm run build` 后得到的 `dist` 目录，作为 `root` |
| CORS | 开发时前端 5173、后端 8000 是不同来源，需要配 CORS | 经过 Nginx 后前端和 `/api` 在同一个地址下（同源），CORS 问题自然消失 |

## 常见报错

| 现象 | 原因和处理 |
|---|---|
| `502 Bad Gateway` | Nginx 能工作，但后端没启动或端口不对。检查假后端窗口是否还开着。**这也是你以后做渗透时判断"这个站后面还有一层后端"的信号** |
| `nginx.exe -t` 报错 | 看提示的行号。最常见是路径用了反斜杠，或少了分号 `;` |
| 改了配置没效果 | 忘了 `-s reload`；或者 `-t` 没通过，旧配置仍在运行 |
| 浏览器仍显示证书警告 | `mkcert -install` 没成功，或浏览器需要重启 |
| 改了 `nginx.conf` 后 reload 没反应 | Windows 上可能有多个 nginx 进程，用 `tasklist | findstr nginx` 查看，必要时 `taskkill /F /IM nginx.exe` 后重新启动 |

---

# 做完这两部分，你应该能回答

1. 前端、后端、Agent 三个 AI 为什么不会写出对不上的代码？
2. 浏览器访问 `https://localhost/api/xxx` 时，请求依次经过了哪几站，每一站做了什么？
3. 为什么后端只监听 `127.0.0.1`？为什么 `X-Forwarded-For` 要用覆盖而不是追加？

能答出来，说明你已经掌握了真实渗透中"代理层 + 后端"这一套结构的核心。