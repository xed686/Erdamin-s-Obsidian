---
tags: [网络安全, 最近发展区]
---

# 最近发展区 · 第 3 篇

> [!info] 🧭 知识导航
> 上级：[[MOC - 网络安全]] ｜ 首页：[[🏠 知识库首页]]
> 上一篇：[[02-Cookie三属性]] ｜ 下一篇：[[04-密码重置]]
> 🔗 相关：[[02-Cookie三属性]] · [[01-OAuth-redirect_uri与state]] · [[CSRF跨站请求伪造-原理与绕过]] · [[02_身份验证机制笔记-Cookie_Session_Token]] · [[00_XSS跨站-原理与三大类型]] · [[浏览器工作原理与DOM表单基础]] · [[鉴权与身份验证技术全景笔记]] · [[04-密码重置]] · [[05-CSRF-token]] · [[06-IDOR越权]]

## CORS：它管的不是“能不能发请求”，而是“别的网站能不能读回应”

昨天讲 Cookie 时留了一个尾巴：`app.example.com` 和 `api.example.com` 是同一个 site，但不是同一个 origin。今天就接着这个点讲 CORS。这个词你以后挖洞会经常见到，而且很容易跟 CSRF 搞混，先把最重要的一句话放前面：

**CSRF 是借受害者的浏览器“发出”请求；CORS 决定的是，别的 origin 的 JavaScript 能不能“读到”回应内容。**

一个管发送，一个管阅读。记住这条分界，后面就不乱了。

---

### 0. 先补地基：同源策略（SOP）挡的到底是什么

先复习昨天的 origin（源）：**协议 + 完整域名 + 端口，三样全同才算同源。**

- `https://app.example.com` 和 `https://api.example.com`：域名不同，不同源。但右边两格都是 `example.com`，所以是同一个 site。
- `https://app.example.com` 和 `https://app.example.com.evil.net`：从右往左读，后者右边两格是 `evil.net`，主人是 evil.net，跟 example.com 一点关系都没有，不同源、也不同 site。

浏览器有一条预设规则，叫同源策略（Same-Origin Policy，简称 SOP）：一个网站的 JavaScript，原则上只能读自己这个 origin 的回应，不能去读别的 origin 的回应。

为什么要有这条规则？想像没有它：你登入了银行站，又打开一个陌生网站。陌生网站的脚本可以直接向银行站发请求，带着你的登入 Cookie，把你的余额、个人资料、API key（接口金钥，就是能代表你调用接口的那串密钥）全读回来，再发给攻击者。SOP 就是为了堵这件事。

但注意 SOP 的堵法有个特点，PortSwigger 说得很直白：**它一般允许一个网站向别的网站发请求，只是不让它读回应。** 这正是 CSRF 能成立的原因——攻击者网站触发的转账请求照样发得出去、服务器照样执行，攻击者只是看不到回应而已。而转账这种事，根本不需要看到回应就已经得手了。

打个比方：SOP 像是规定“你可以往别人家信箱塞信，但不能拆别人家寄回来的回信”。CSRF 是塞一封“请把钱转给我”的信进去；偷资料则需要拆回信，SOP 挡的是拆信这一步。

---

### 1. 正常机制：CORS 是服务器主动开的口子

SOP 这么严，会不会碍事？会。现代网站经常前后端分开部署：页面在 `app.example.com`，接口在 `api.example.com`。这两个不同源，按 SOP，页面的 JavaScript 就读不到接口的回应，网站直接废了。

CORS（Cross-Origin Resource Sharing，跨源资源共享）就是来解决这个的：**它让服务器用回应头声明“我允许哪个 origin 读我的回应”，浏览器照着这份声明放行或拦截。** 所以 CORS 本质上是放宽 SOP 的机制，不是加固。PortSwigger 也特别提醒：CORS 不是用来防 CSRF 的。

具体流程，假设 `app.example.com` 的页面用 `fetch`（浏览器里发请求的常用函数）去读 `api.example.com` 的资料：

1. 浏览器发请求时自动加一行 `Origin: https://app.example.com`，告诉服务器“这个请求是从哪个 origin 发起的”；
2. 服务器如果允许，就在回应里加 `Access-Control-Allow-Origin: https://app.example.com`；
3. 浏览器拿回应头跟请求的 origin 对照：对得上，就把回应内容交给 JavaScript；对不上或根本没这一行，浏览器就拦下来，JavaScript 只会收到一个报错，读不到内容。

注意第 3 步的拦截发生在浏览器里，而且请求其实已经到过服务器、服务器也已经回了。被拦的是“把内容交给脚本”这一步。用 Burp 或 curl 直接发请求是看不到 CORS 拦截的，因为它们不是浏览器，不执行这套规则。这一点挖洞判断时很关键：**CORS 不是服务器的门禁，它只是浏览器的一条阅读规则。** 攻击者绕过浏览器直接发请求，Origin 头想写什么写什么，所以服务器该做的登入验证一样不能少。

再讲一个跟昨天直接相关的开关：credentials（凭证，这里主要指 Cookie）。跨源的 `fetch` 预设**不带** Cookie。要带，脚本得明确设定（`fetch` 里写 `credentials: "include"`，或旧式 `XMLHttpRequest` 里写 `withCredentials = true`），而且服务器回应里还必须有这一行：

```text
Access-Control-Allow-Credentials: true
```

意思是“允许带着凭证的请求读回应”。少了它，浏览器即使收到了回应也不给脚本看。

还有一个写法上的硬规则，MDN 写得很明确：**带凭证时，`Access-Control-Allow-Origin` 不能写万用字元 `*`，必须写具体的 origin。** `*` 的意思是“任何 origin 都能读”，但只适用于不带凭证的公开资料（比如公开的天气接口，谁读都无所谓）。`*` 和 `Allow-Credentials: true` 同时出现，浏览器直接拒绝，脚本什么都读不到。记住这条，下一节判断漏洞时要用：看到 `*` 加 `true`，不要急着报高危，浏览器那关它根本过不了。

最后接一下昨天的 SameSite：CORS 允许读，不等于 Cookie 就一定会被带上。Cookie 带不带还要过 SameSite 那一关——比如 session cookie 是 `SameSite=Lax`，攻击者网站用脚本跨站发的请求，原则上就不带这张号码牌。两套规则是叠加的，都得通，攻击才成立。

---

### 2. 简单请求和预检请求：为什么有时会多一个 OPTIONS

你抓包时可能会发现，有些跨源请求前面会先多一个 `OPTIONS` 请求。这叫 preflight（预检）：浏览器先派个“探路”的请求去问服务器“等下我要发的这种请求，你允许吗”，服务器点头了才发真正的请求。

什么请求需要预检，什么不用？MDN 的分法是这样的：

- **简单请求，不预检**：方法只有 GET、HEAD、POST，且不带自定义请求头，`Content-Type`（内容类型）也只能是表单那几种（`application/x-www-form-urlencoded`、`multipart/form-data`、`text/plain`）。这种请求浏览器直接发出去，服务器回应后，浏览器再用 `Access-Control-Allow-Origin` 决定给不给脚本读。
- **非简单请求，先预检**：比如用了 DELETE 方法、带了自定义头、或者 `Content-Type: application/json`（发 JSON 资料）。浏览器先发 `OPTIONS`，里面写明“我想用的方法”和“我想带的头”，服务器回 `Access-Control-Allow-Methods` 和 `Access-Control-Allow-Headers` 表示允许，浏览器才发真正的请求。

为什么这样分？因为简单请求长得就像一个普通 HTML 表单提交——表单从几十年前就能向任何网站提交了，服务器本来就得防著这种请求（也就是防 CSRF），所以没必要再预检一次。而带 JSON、自定义头的请求是表单做不出来的“新式”请求，浏览器要先确认服务器真的愿意接收，免得老旧的服务器被这种请求打个措手不及。

对你挖洞的实际影响就一句：**简单请求是先发出去、后决定能不能读；预检请求是先问、允许了才发。** 所以一个改状态的操作如果是简单请求，CORS 配置再严也挡不住它被发出去——那是 CSRF 的地盘，要靠 SameSite 和 CSRF token（防 CSRF 的随机令牌，之后会讲）来防，不要指望 CORS。

---

### 3. 出问题的配置：四种常见的翻车方式

正常机制讲完了，现在看配置写错时会怎样。核心判断标准先给你：**危险的组合是“允许不可信的 origin 读”+“允许带凭证”+“回应里有敏感资料”。** 三样凑齐，攻击者网站的脚本就能借受害者的登入状态把资料读走。

**第一种：无条件反射 Origin。** 有些服务器为了省事，来什么 Origin 就原样写回 `Access-Control-Allow-Origin`，再配上 `Access-Control-Allow-Credentials: true`。等于对全世界宣布“谁都能带着你的 Cookie 读我的回应”。受害者只要打开攻击者的网站，脚本就能向目标站发带凭证的请求，把 API key、个人资料这类敏感回应读出来，再发回攻击者服务器。PortSwigger 把这列为最典型的 CORS 漏洞。前面说了 `*` 加凭证会被浏览器拒，所以开发者想“全放行”时就会改用反射——反射才是真正能利用的那个。

**第二种：白名单匹配写得太松。** 正经做法是维护一份可信 origin 白名单，请求的 Origin 在名单里才反射。但匹配规则写错就会漏：

- 只检查“以 `normal-website.com` 结尾”：攻击者注册 `hackersnormal-website.com`，字串上确实以它结尾，但从右往左读，这是另一个域名的主人。
- 只检查“以 `normal-website.com` 开头”：攻击者用 `normal-website.com.evil-user.net`，右边两格是 `evil-user.net`，主人是攻击者。

这两个例子就是昨天“域名从右往左读”的实战版：白名单检查必须按完整的 origin 精确比对，沾边匹配迟早被绕。

**第三种：信任 `null`。** 有些特殊情况下，浏览器发出的 Origin 不是域名，而是字面值 `null`：比如沙箱 iframe（sandboxed iframe，一种被限制权限的内嵌页面）、`file:` 协议打开的本地文件、某些跳转场景。有些服务器为了方便本地调试，把 `null` 加进白名单，回 `Access-Control-Allow-Origin: null` 再加 `Allow-Credentials: true`。问题是攻击者也能轻易制造出 Origin 为 `null` 的请求（把脚本放进沙箱 iframe 就行，PortSwigger 给了具体写法），等于白名单里放了一个谁都能冒充的身份。

**第四种：信任了一个有 XSS 的子域名。** 就算白名单本身没写错，信任关系也会传递：主站允许 `subdomain.example.com` 带凭证读回应，而那个子域名上有 XSS，攻击者就能借 XSS 把脚本注入可信 origin，再用 CORS 读主站的敏感资料。这跟昨天 SameSite 防不了兄弟子域名是同一个道理：**你信任的每个子域名，都是你攻击面的一部分。**

反过来，什么情况不算漏洞，也要会判断：`Access-Control-Allow-Origin: *` 且不带凭证、回应是公开资料，这是正常配置。反射了你的 Origin 但没有 `Allow-Credentials: true`，脚本只能读到未登入状态的公开内容，危害通常有限（内网场景例外，今天先不展开）。还有，如果接口的登入靠的是脚本自己带的 token（令牌）而不是 Cookie，攻击者的脚本不知道受害者的 token，CORS 配置再松也读不到东西——经典 CORS 偷资料偷的是“Cookie 自动带上”这个便利。

---

### 4. 挖洞时怎么测

把上面收成一套动作。看到一个接口回应里有 `Access-Control-Allow-Origin`，就这样试：

1. 在 Burp 里把请求的 `Origin` 改成一个你控制的假域名（比如 `https://evil.example`），看回应的 `Access-Control-Allow-Origin` 是不是原样反射了它；
2. 再试 `Origin: null`，看是不是回 `Access-Control-Allow-Origin: null`；
3. 如果只反射某些域名，试试沾边的写法：目标域名前面加字元、后面接你的域名，检查匹配是不是太松；
4. 每种情况都同时看有没有 `Access-Control-Allow-Credentials: true`，以及这个接口的回应里到底有没有敏感资料（个人资讯、API key、CSRF token 都算）；
5. 最后想一遍完整链条：受害者打开攻击者页面，脚本带着他的 Cookie 发请求——Cookie 过不过得了 SameSite 那关？回应读不读得到？读到的东西值不值得报？链条全通，才是真漏洞。

一句话收尾，用费曼式复述就是：**SOP 预设不让别的网站读回应，CORS 是服务器开口允许某些网站读；开口开错了对象、还允许带 Cookie，别人的脚本就能借你的登入状态把资料读走。**

---

### 参考来源

- PortSwigger Web Security Academy《What is CORS (cross-origin resource sharing)?》：SOP 一般允许发请求但不让读回应、CORS 是放宽 SOP 而非防 CSRF、无条件反射 Origin、白名单沾边匹配（结尾/开头检查的绕法）、信任 `null` 与沙箱 iframe、信任子域名有 XSS 时的传递风险。https://portswigger.net/web-security/cors
- MDN《Cross-Origin Resource Sharing (CORS)》：Origin 与 `Access-Control-Allow-Origin` 的对照流程、简单请求的条件与不预检的原因、预检 OPTIONS 的流程、跨源请求预设不带凭证、带凭证时 `Access-Control-Allow-Origin` 不能用 `*`。https://developer.mozilla.org/en-US/docs/Web/HTTP/Guides/CORS

---

### 检验题

三道题，答案都在上面，不用猜：

1. `https://app.example.com` 的页面用 `fetch` 向 `https://api.example.com` 发了一个简单 GET 请求，api 的回应里没有 `Access-Control-Allow-Origin`。这两个是同源吗？是同一个 site 吗？请求有没有到达 api 服务器？页面的 JavaScript 能读到回应内容吗？为什么？
2. 某接口回应同时有 `Access-Control-Allow-Origin: *` 和 `Access-Control-Allow-Credentials: true`，回应里是登入用户的个人资料。攻击者网站的脚本带着受害者 Cookie 发请求，能读到这份资料吗？为什么？如果开发者为了“修好”这个问题，改成把请求的 Origin 原样反射回去、保留 `Allow-Credentials: true`，情况变成怎样？
3. 某站白名单检查写的是“Origin 以 `normal-website.com` 开头就放行”，并允许带凭证。攻击者用 `https://normal-website.com.evil-user.net` 发请求会被放行吗？这个域名的主人是谁？另外，如果这个站改成信任 `Origin: null`，攻击者为什么也能利用？