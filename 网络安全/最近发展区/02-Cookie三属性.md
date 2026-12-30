---
tags: [网络安全, 最近发展区]
---

# 最近发展区 · 第 2 篇

> [!info] 🧭 知识导航
> 上级：[[MOC - 网络安全]] ｜ 首页：[[🏠 知识库首页]]
> 上一篇：[[01-OAuth-redirect_uri与state]] ｜ 下一篇：[[03-CORS]]
> 🔗 相关：[[01-OAuth-redirect_uri与state]] · [[03-CORS]] · [[02_身份验证机制笔记-Cookie_Session_Token]] · [[02_认证漏洞笔记]] · [[CSRF跨站请求伪造-原理与绕过]] · [[00_XSS跨站-原理与三大类型]] · [[鉴权与身份验证技术全景笔记]] · [[notes-auth-and-proxy-ip]] · [[04-密码重置]] · [[05-CSRF-token]] · [[06-IDOR越权]]

## Cookie 三个属性：HttpOnly、Secure、SameSite 各管什么

期末前不给你上强度，今天这篇是轻量概念，但它把你已经学过的东西串起来了：XSS 你学过，昨天 OAuth 那篇讲的 CSRF（借受害者浏览器的登入状态替他发请求）也刚讲过。今天看的是登入状态本身靠什么东西维持，以及三个常见属性各自挡哪一种偷法。

先说结论，后面慢慢拆：**HttpOnly 管“JavaScript 能不能读到它”，Secure 管“能不能走明文 HTTP”，SameSite 管“别的网站触发的请求要不要带上它”。** 三个属性管的是三件完全不同的事，少一个，漏的就是对应的那条路。

---

### 0. 先补地基：登入状态到底存在哪

HTTP 本身是“无状态”的。意思是：你上一秒刚登入成功，下一秒点开个人页面，服务器收到这个新请求时，天然不知道“这是刚才那个人”。每个请求对服务器来说都是陌生人敲门。

解决办法就是 Cookie。流程是这样：

1. 你输入账号密码登入，服务器验证通过；
2. 服务器在回应里加一行 `Set-Cookie: session=abc123...`，等于发给你的浏览器一张号码牌；
3. 浏览器把这张号码牌存下来，之后每次请求这个网站，都自动在请求里带上 `Cookie: session=abc123...`；
4. 服务器看到号码牌，查一下“abc123 是谁的”，就知道你是你，不用每页都重新输密码。

所以 session cookie（会话 Cookie，就是上面那张号码牌）本质上是**登入凭证本身**：谁拿到这串值，谁就能冒充你，服务器分不出来。这也是为什么偷 cookie 一直是 XSS 的经典目标——你学 XSS 时应该见过 `document.cookie` 这个读法，攻击者的脚本在受害者页面里跑，一句 `document.cookie` 就把号码牌读出来发回自己服务器。

记住这个背景：**cookie 的值等于钥匙。** 下面三个属性，就是给这把钥匙加的三道不同的锁。

---

### 1. HttpOnly：不让 JavaScript 读

正常情况下，页面里的 JavaScript 可以用 `document.cookie` 读到 cookie。有些网站确实需要这样（比如前端要读一个语言偏好设定），但 session 这种钥匙没理由让脚本碰。

`HttpOnly` 的意思就是字面意思：这个 cookie 只走 HTTP 请求，JavaScript 读不到。服务器发牌时写成：

```text
Set-Cookie: session=abc123; HttpOnly
```

之后浏览器照样在每个请求里自动带上它，但页面里任何脚本执行 `document.cookie`，结果里都没有 session 这一项。MDN 的说法是：保存敏感资讯的 cookie 应该永远加 HttpOnly，这能缓解 XSS 攻击（来源见文末）。

注意“缓解”这个词，它不是“消灭”。这里有个关键区别，挖洞时很容易判断错：

- **HttpOnly 挡得住**：XSS 脚本把 cookie 值偷走、拿到攻击者自己电脑上慢慢用。因为脚本根本读不到值。
- **HttpOnly 挡不住**：XSS 脚本直接在受害者浏览器里发请求。比如脚本在受害者页面里执行“把邮箱改成攻击者的”这个请求，浏览器发请求时会自动带上 cookie（这是浏览器的正常行为，跟脚本读不读得到值无关），服务器看到合法号码牌，照样执行。

打个比方：HttpOnly 是把钥匙焊死在你口袋里，小偷掏不出来拿走；但如果小偷能控制你的手，他还是能掏著口袋里的钥匙去开门。钥匙没离开你，但门还是被开了。

所以看到一个站有 XSS、但 session cookie 有 HttpOnly，不要直接判定“没危害”。正确的判断是：偷 cookie 这条路死了，但“在受害者浏览器里直接操作”这条路还活着，危害大小取决于那个站能用脚本发请求做到什么事。

---

### 2. Secure：只走 HTTPS，不走明文

第二个属性管的是传输途中。

HTTPS 是加密的，HTTP 是明文。如果一个网站同时能用 http 和 https 开（很多站会把 http 跳转到 https，但跳转发生之前，浏览器已经先发出了一个明文请求），而 cookie 没有特别标记，浏览器在那个明文请求里也会把 cookie 带上。同一 Wi-Fi 下有人抓包，或者中间任何一环有人看流量，号码牌就被看光了。

`Secure` 就是告诉浏览器：**这个 cookie 只准出现在 HTTPS 请求里，HTTP 请求一律不带。**

```text
Set-Cookie: session=abc123; HttpOnly; Secure
```

这样哪怕使用者手滑打了 http 开头的地址，那个明文请求里也没有 session，抓包的人什么都拿不到。

它和 HttpOnly 的分工很清楚：HttpOnly 防的是“页面里的脚本读走”，Secure 防的是“路上的人看走”。一个管浏览器内部，一个管网络传输，互不替代。

顺带一个小规则，后面会用到：`SameSite=None`（下一节讲）必须同时加 `Secure`，不然浏览器直接拒收这个 cookie。PortSwigger 和 MDN 都写了这条。

---

### 3. SameSite：别的网站触发的请求，带不带？

第三个属性最值得慢慢讲，因为它直接对应昨天那篇的 CSRF。

先回忆 CSRF 的原理：受害者登入了银行站，没关页面，又打开攻击者的网站。攻击者网站里藏了一个自动提交的表单，目标是银行站的转账接口。受害者的浏览器发出这个请求时，因为目标是银行站，会自动带上银行的 session cookie。银行服务器看到合法号码牌，以为是本人操作，转账就执行了。

整个攻击成立的关键是：**请求明明是攻击者网站触发的，浏览器却照样带上了银行站的 cookie。** 在 SameSite 出现之前，浏览器的预设行为就是这样——只要请求的目标域名对，cookie 就带，不管请求是从哪个网站发起的。

SameSite 就是来改这个预设的。它让服务器在发牌时声明：“我这张牌，在什么情况下才准带出去。”三个取值，从严到松：

**Strict（严格）**：只要请求是从别的网站触发的，一律不带，哪怕是使用者自己点连结跳过来的也不带。副作用是体验：你从邮件里点连结进某个站，明明登入过，第一下却显示未登入，要再点一次才恢复。所以 Strict 一般用在敏感程度高、不在乎这点体验损失的地方。

**Lax（宽松）**：这是现在最常见的设定。规则是：别的网站触发的请求，原则上不带；但有一个例外——**使用者点连结、地址栏真的跳转过去的那种顶层导航 GET 请求，会带。** “顶层导航”就是你点了一个连结，整个浏览器页面换成了新网站，跟藏在页面里偷偷发的表单、图片、iframe 请求是两回事。

为什么开这个例外？因为点连结跳转是正常上网行为，跳过去发现自己被登出了很烦。而 CSRF 攻击恰恰不敢用这种方式——它要的是受害者毫无察觉，藏在背景里发 POST 表单。在 Lax 之下，跨站 POST、iframe、图片这类背景请求都不带 cookie，经典 CSRF 就断了。

但 Lax 有个洞，你要记住：**如果某个改状态的操作能用 GET 完成，Lax 挡不住。** 比如某站删账号的接口是 `GET /account/delete?confirm=1`，攻击者只要诱导受害者点一个连结（顶层导航 GET），cookie 会带，操作就执行了。PortSwigger 专门讲了这种绕法。所以“改状态的操作不准用 GET”和 SameSite 是配套的，缺一不可。

**None（不限制）**：回到老行为，什么请求都带。什么时候需要它？比如一个嵌入在别人网站 iframe 里的登入小部件，它本来就要在跨站场景下工作。代价是 CSRF 防护归零，所以前面说了，None 必须配 Secure，浏览器才肯收。

还有一个预设值问题：**如果服务器什么 SameSite 都没写，Chrome 从 2021 年起自动按 Lax 处理。** 这是 PortSwigger 写明的。但其他浏览器的预设不完全一致，MDN 的建议是明确写出来，不要靠预设。挖洞时这一点很实用：看到 cookie 没写 SameSite，不要直接写“无 SameSite 防护，可 CSRF”——先确认在 Chrome 里它实际被当 Lax，跨站 POST 是带不出去的，你的 PoC（概念验证，就是证明漏洞存在的演示）得按 Lax 的规则来设计，比如找 GET 改状态的接口。

---

### 4. 一个容易混的点：site 和 origin 不是一回事

SameSite 里的“site”，和你可能听过的“同源策略”里的“origin（源）”，范围不一样。这个区别 PortSwigger 特别强调，混了会判断错。

- **origin（源）**：协议 + 完整域名 + 端口，三样全同才算同源。`https://app.example.com` 和 `https://api.example.com` 域名不同，是不同源。
- **site（站）**：协议 + 可注册域名，也就是昨天讲的“从右往左读，右边两格”。`app.example.com` 和 `api.example.com` 右边两格都是 `example.com`，所以是同一个 site。

对照昨天的域名读法：判断 site 还是看右边。`https://forum.example.com.evil.net` 右边两格是 `evil.net`，它和 `example.com` 不是同一个 site，哪怕左边写得再像。

这个区别的实际后果是：**SameSite 防的是“别的 site”，防不了“同一个 site 下的兄弟子域名”。** 假设主站是 `app.example.com`，同公司还有个没人管的旧子域名 `old.example.com` 被攻击者拿下，或者那个子域名上有 XSS。从 `old.example.com` 向 `app.example.com` 发的请求，在浏览器看来是同 site，cookie 照带，Strict 也挡不住。PortSwigger 把这列为 SameSite 的一种绕法：审计一个站的时候，兄弟子域名也在攻击面里。

所以三个属性的完整图景是：

| 属性 | 管什么 | 挡哪条偷法 |
|---|---|---|
| HttpOnly | JavaScript 能不能读 | XSS 把 cookie 值偷走 |
| Secure | 能不能走明文 HTTP | 路上抓包看走 |
| SameSite | 跨站请求带不带 | CSRF 借浏览器发请求 |

一个正经的 session cookie，三个都应该有，长这样：

```text
Set-Cookie: session=abc123; HttpOnly; Secure; SameSite=Lax
```

以后你抓包看登入回应，先扫这一行：缺哪个，你就知道哪条路是通的，再决定往哪个方向试。这就是把“看 cookie”从随手一瞥变成有目的的检查。

---

### 参考来源

- PortSwigger Web Security Academy《Bypassing SameSite cookie restrictions》：site 与 origin 的区别、Strict/Lax/None 三档规则、Chrome 自 2021 年起预设 Lax、Lax 下 GET 改状态与兄弟子域名两种绕法、None 必须配 Secure。https://portswigger.net/web-security/csrf/bypassing-samesite-restrictions
- MDN《Third-party cookies》：SameSite 未写时 Chromium 系预设 Lax、其他浏览器不一，建议明确写出；SameSite=None 必须同时设 Secure；敏感 cookie 应加 HttpOnly 以缓解 XSS。https://developer.mozilla.org/en-US/docs/Web/Privacy/Guides/Third-party_cookies

---

### 检验题

三道题，答案都在上面，不用猜：

1. 某站有 XSS，session cookie 设了 HttpOnly。攻击者的脚本执行 `document.cookie` 能读到 session 吗？如果读不到，他还能不能用这个 XSS 做到事？能做到什么、为什么？
2. 受害者登入了银行站，银行 session cookie 是 `SameSite=Lax`。攻击者网站里藏了一个自动提交的跨站 POST 表单打向转账接口，cookie 会不会被带上？如果转账接口改成能用 GET 完成、攻击者诱导受害者点连结跳过去，结果有什么不同？
3. `https://old.example.com` 和 `https://app.example.com` 是同一个 origin 吗？是同一个 site 吗？如果 old 子域名被攻击者控制，主站 cookie 设了 `SameSite=Strict`，从 old 向主站发请求，cookie 带不带？为什么？