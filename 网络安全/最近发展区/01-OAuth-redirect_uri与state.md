---
tags: [网络安全, 最近发展区]
---

# 最近发展区 · 第 1 篇（重写版）

> [!info] 🧭 知识导航
> 上级：[[MOC - 网络安全]] ｜ 首页：[[🏠 知识库首页]]
> 下一篇：[[02-Cookie三属性]]
> 🔗 相关：[[02-Cookie三属性]] · [[03-CORS]] · [[02_认证漏洞笔记]] · [[CSRF跨站请求伪造-原理与绕过]] · [[鉴权与身份验证技术全景笔记]] · [[02_身份验证机制笔记-Cookie_Session_Token]] · [[notes-auth-and-proxy-ip]] · [[learning-notes-web-architecture-and-security]] · [[04-密码重置]] · [[05-CSRF-token]] · [[06-IDOR越权]]

## OAuth 登录为什么总在 redirect_uri 上翻车

上一篇我写得太压缩了：新词一个接一个往外蹦，例子没铺垫，题还得靠猜。这一版换个节奏——先把要用的地基讲清楚，再走正常流程，最后才看攻击。每个新词第一次出现时，我都会先说它是什么意思。

---

### 0. 先补一块地基：域名要从右往左读

后面所有例子都靠这一条，所以先讲它。

看这个网址：

```text
https://client.net.evil.com/callback
```

把它拆开：

- `https://` 是协议，怎么连；
- `client.net.evil.com` 是主机名，连到哪台机器；
- `/callback` 是路径，连上之后访问哪个页面。

关键在主机名。判断"这个网址到底是谁的"，看最右边：

- 最右边的 `.com` 是顶级域，相当于"国家/类别"这一层；
- 往左一格，`evil.com` 是真正注册下来的域名，**谁注册了 evil.com，这个网址就是谁的**；
- 再往左的 `client.net` 只是 evil.com 主人自己起的子域名名字，他想起什么起什么，起成 `client.net`、`google.com`、`bank` 都行，不需要任何人批准。

所以 `client.net.evil.com` 的主人是 evil.com 的注册者。左边那串 `client.net` 长得再像正经网站，也只是个名字。

对比一下正经的：

```text
https://login.client.net/callback
```

从右读：`.net` 是顶级域，`client.net` 是注册域名，`login` 是它自己的子域名。主人是 client.net。

记住这一句就够了：**域名的主人看右边两格，左边写什么都不算数。**

上一篇我直接甩出 `client.net.evil.com` 就让你判断，等于没教你读法就考试。这次先把读法给你，后面的题只考你用这个读法，不考猜。

---

### 1. 先认识三个角色

OAuth 是"你点一下『用 Google 登录』，不用输这个网站的密码就登进去"背后的协议。里面有三方：

- **你**（用户）：账号的主人；
- **客户端应用**（client）：你想登录的那个网站，比如一个论坛。下面叫它"论坛"，域名假设是 `forum.example`；
- **授权服务器**（authorization server）：负责确认"你是谁"的，比如 Google。下面叫它"Google"。

论坛不想自己管密码，Google 也不想把你的 Google 密码给论坛。OAuth 就是让 Google 对论坛说一句："这个人我验过了，是本人"，论坛就放行。全程论坛摸不到你的 Google 密码。

---

### 2. 正常流程，一步一步走

假设你第一次用 Google 登录这个论坛。

**第 1 步：论坛把你送去 Google。**

你点了"用 Google 登录"，浏览器被跳转到 Google 的一个地址，大概长这样（为了看清，我把参数拆成一行一个，真实请求里它们是连在一起的）：

```text
https://accounts.google.com/authorize
  ?response_type=code
  &client_id=forum-123
  &redirect_uri=https://forum.example/callback
  &state=x7f9k2random
```

逐个说这四个参数，因为攻击就藏在里面：

- `response_type=code`：论坛在说"我要一个 code"（code 是什么，第 3 步讲）；
- `client_id=forum-123`：论坛的身份证号，Google 靠它知道是哪个应用在请求登录；
- `redirect_uri=https://forum.example/callback`：**验完之后把人送回哪里**。这是今天的主角，先记住它的意思：回程地址；
- `state=x7f9k2random`：一串随机数。它的作用第 5 节单独讲，先记住它存在。

**第 2 步：Google 验你本人。**

你在 Google 页面上登录（如果还没登录），Google 问你"要不要让这个论坛用你的账号登录"，你点同意。

**第 3 步：Google 把你送回论坛，附带一个 code。**

浏览器被跳转到刚才那个回程地址，后面挂着两个东西：

```text
https://forum.example/callback?code=abc123&state=x7f9k2random
```

这里的 `code` 叫**授权码**。你可以把它理解成一张一次性取货凭证：它本身不是你的账号，也不是登录状态，它只是"Google 验过这个人了"的证明票据。特点是**短命、只能用一次**，用过就作废。

注意 `state` 也原样回来了，还是 `x7f9k2random`。Google 不理解这串东西，它只是原样带回。论坛收到后会核对：回来这串和我发出去那串一不一样？为什么要核对，第 5 节讲。

**第 4 步：论坛拿 code 去换 token。**

论坛的服务器（注意是服务器，不是你的浏览器）在后台把 code 发给 Google，说"这是刚才那张凭证，换正式的"。Google 核对无误后，给论坛一个 **access_token**（访问令牌）。

code 和 token 的区别：code 是取货凭证，只能换一次、很快过期；token 是换到的正式通行证，论坛拿着它去 Google 那里取你的昵称、头像、邮箱之类你授权过的信息，然后在论坛这边给你建一个登录会话，你就登进去了。

为什么不直接把 token 挂在第 3 步的网址里发回来，非要绕 code 这一下？因为第 3 步走的是浏览器跳转，网址会出现在浏览器历史、日志、Referer 等一堆地方。token 是长期通行证，漏了麻烦大；code 是一次性的，漏了也大概率已经被用掉作废了。绕这一下，是为了让长期凭证只走服务器之间的后台通道。

正常流程讲完了。整个过程里，论坛从头到尾没见过你的 Google 密码，这就是 OAuth 的价值。

---

### 3. 攻击一：把回程地址改成攻击者的

现在看漏洞出在哪。

第 1 步里，`redirect_uri` 是写在跳转网址里的一个参数。参数意味着：**谁都能改**。攻击者可以自己拼一个登录链接，把回程地址换掉：

```text
https://accounts.google.com/authorize
  ?response_type=code
  &client_id=forum-123
  &redirect_uri=https://evil.com/callback
  &state=whatever
```

然后把这个链接发给受害者。受害者点开，看到的是货真价实的 Google 登录页（域名确实是 accounts.google.com，没毛病），登录、点同意——然后 Google 按照参数里写的回程地址，把受害者送到 `evil.com/callback?code=受害者的code`。

攻击者的服务器就这样收到了受害者的 code。

拿到 code 之后怎么变成登录？两种情况：

- 如果换 token 那一步不需要额外秘密，攻击者直接拿 code 去换 token；
- 如果需要论坛自己的密钥（client_secret，存在论坛服务器上，攻击者没有），攻击者换不了——但他可以把这个 code 塞进论坛的正常回调地址，在自己的浏览器里访问 `https://forum.example/callback?code=受害者的code`。论坛服务器会老老实实拿这个 code 去换 token、查到"这是受害者"，然后**在攻击者的浏览器里**建一个受害者的登录会话。攻击者就以受害者身份登进论坛了。

第二种是 PortSwigger 靶场里经典的打法：你不用自己换，借论坛的手换。

所以整个攻击的核心就一句话：**code 寄到谁手里，谁就能借它登录。回程地址决定 code 寄给谁。**

---

### 4. Google 为什么不拦？弱校验的几种翻车姿势

你可能会问：Google 又不傻，回程地址随便改它就照办？

正常设计是这样的：论坛在 Google 那边注册应用时，要预先登记好合法的回程地址，比如只登记 `https://forum.example/callback` 这一个。每次请求进来，Google 拿参数里的 `redirect_uri` 和登记的比对，对不上就拒绝。

漏洞就出在"比对"这一步写得太松。常见的松法有四种，每种我都配例子，你对照第 0 节的读法看：

**松法一：包含检查。** 代码写成"只要地址里包含 forum.example 就放行"。攻击者用 `https://forum.example.evil.com/callback`——字符串里确实包含 forum.example，但按从右读的规则，主人是 evil.com。放行，code 寄到攻击者家。

**松法二：后缀检查。** 代码写成"只要以 .forum.example 结尾就放行"，本意是允许论坛的各个子域名。问题是如果论坛有个子域名没人管了、被攻击者接管（子域名接管，你以后挖洞会遇到），或者校验写错一位变成以 forum.example 结尾，连 `evilforum.example` 这种别人注册的域名都能过。

**松法三：前缀检查。** 代码写成"只要以 https://forum.example/ 开头就放行"，后面路径不管。攻击者用 `https://forum.example/callback/../redirect?url=https://evil.com`——开头确实对，但路径里的 `../` 会让浏览器把地址折叠成论坛站内的另一个页面，如果那个页面恰好有个开放重定向（把人再跳去参数指定的网址），code 就被二次转发到 evil.com。这一招是 redirect_uri 弱校验 + 开放重定向的组合拳，PortSwigger 有专门的靶场。

**松法四：通配符。** 登记时写成 `https://*.forum.example/*` 图省事，星号匹配一切。任何一个子域名出问题，整条链就断了。

看出共同点了吗？四种松法都是在用"长得像"代替"就是它"。而域名这东西，左边想怎么写就怎么写，"长得像"恰恰是攻击者最擅长的。

---

### 5. 正确做法：精确匹配，以及 RFC 9700 是什么

RFC 是 IETF（互联网工程任务组，制定互联网标准的组织）发布的技术标准文档，每篇一个编号。OAuth 本身的原始标准是 RFC 6749（2012 年）。用了十多年后，IETF 在 2025 年 1 月发布了 RFC 9700，标题是《OAuth 2.0 安全最佳实践》，把这些年踩过的坑汇总成一份"现在应该怎么做"的清单。

它对回程地址的要求就一条，原文的意思是：授权服务器在比对请求里的 redirect_uri 和预先登记的地址时，**必须（MUST）使用精确字符串匹配**——一个字符一个字符地比，完全相同才放行。唯一的例外是本地应用用 localhost 回调时允许端口号不同（因为本地应用每次启动端口可能不一样），这跟网站登录没关系。

也就是说，登记的是 `https://forum.example/callback`，那么：

- `https://forum.example/callback2` —— 拒，路径多了个 2；
- `https://forum.example.evil.com/callback` —— 拒，主机名不同；
- `http://forum.example/callback` —— 拒，协议不同；
- 只有一模一样的那个才放行。

PortSwigger 的防御指南说的是同一件事：登记白名单，逐字节严格比对，只允许完整精确匹配，不用模式匹配。

为什么必须这么死板？因为第 4 节证明了：任何"灵活"的比对方式，都有对应的绕法。精确匹配把问题消灭在根上——没有模糊地带，就没有可钻的空子。

这跟你刚学过的 PHP 字符串逃逸其实是同一个病：声明的长度和实际内容不一致，解析方只认表面。redirect_uri 弱校验也是"校验方认的是表面长相，不是实际归属"。挖洞挖到最后，很多漏洞都是这一类：**检查的东西和最后真正生效的东西不是一回事。**

---

### 6. 攻击二：没有 state 时，方向反过来

最后讲 state。上一篇一句"state 是防 CSRF 的随机串"就带过了，这次展开。

先回忆第 2 节：论坛发请求时带了个随机数 `state=x7f9k2random`，同时把这串数存在你这次浏览会话里。Google 把它原样带回来，论坛核对：回来的和我存的一样吗？一样，说明这个回调确实是我刚才发起的那次登录的后续；不一样或者没有，说明这个回调来路不明，拒绝。

它防的攻击，方向和第 3 节正好相反。第 3 节是**受害者的 code 被寄到攻击者手里**；这一节是**攻击者的 code 被塞进受害者的浏览器**。

具体场景，叫"强制绑定"（PortSwigger 有个靶场就叫 Forced OAuth profile linking）：

1. 很多网站允许你把 Google 账号绑定到已有的论坛账号上，绑定走的也是 OAuth 流程；
2. 攻击者先用自己的 Google 账号走一遍绑定流程，走到最后一步——论坛回调地址带着攻击者 code 的那个请求——他把这个请求拦下来，不让它发出去，把网址复制下来：`https://forum.example/oauth-linking?code=攻击者的code`。因为请求没发，code 还没被用掉，仍然有效；
3. 攻击者把这个网址做成一个隐藏的 iframe，塞进一个页面，诱导受害者打开。此时受害者在论坛是登录状态；
4. 受害者的浏览器自动访问了那个回调网址，论坛收到 code，换出信息一看"这是攻击者的 Google 账号"，于是把攻击者的 Google 账号绑定到了受害者的论坛账号上；
5. 之后攻击者点"用 Google 登录"，登进的就是受害者的论坛账号。

整个过程受害者什么都没点、什么都没同意，只是打开了一个页面。这就是 CSRF（跨站请求伪造）：借受害者浏览器的登录状态，替他发了一个他没打算发的请求。

state 怎么挡它？第 2 步里攻击者发起流程时，论坛给攻击者的会话发了一个 state，并存在攻击者那边。第 4 步回调在受害者浏览器里发生，论坛拿回调里的 state 和受害者会话里存的比对——受害者根本没发起过绑定流程，他会话里没有对应的 state，或者对不上，论坛就拒绝。攻击者也没法预知该填什么，因为 state 是随机生成的、绑在会话上的。

所以两个参数防的是两个方向：

- **redirect_uri 精确匹配**：防 code 寄错人（受害者的 code → 攻击者）；
- **state 随机且核对**：防回调被伪造（攻击者的 code → 受害者浏览器）。

挖 SRC 时看到 OAuth 登录，你的检查顺序就可以是：先改 redirect_uri 看拦不拦，再看请求里有没有 state、回调时核不核对。

---

### 参考来源

- RFC 9700《Best Current Practice for OAuth 2.0 Security》（IETF，2025 年 1 月）：第 2.1 节要求 redirect_uri 精确字符串匹配（localhost 端口为例外），第 4.1 节讲校验不足的攻击与对策。https://ftp.funet.fi/rfc/rfc9700.html
- RFC 6749《The OAuth 2.0 Authorization Framework》第 4.1 节：授权码流程的原始定义，包括 state 参数应于防 CSRF 的说明。https://rfcinfo.com/rfc-6749/4.obtainAuthorization/
- PortSwigger Web Security Academy《How to prevent OAuth authentication vulnerabilities》：白名单逐字节比对、强制使用 state 且与会话绑定。https://portswigger.net/web-security/oauth/preventing
- PortSwigger 靶场《Forced OAuth profile linking》：第 6 节强制绑定攻击的完整实操。https://PORTSWIGGER.NET/web-security/oauth/lab-oauth-forced-oauth-profile-linking

---

### 检验题

三道题，答案都能在上面找到依据，不用猜：

1. 网址 `https://shop.example.com.evil.net/callback`，按第 0 节的读法，这个网址的主人是谁？如果某个授权服务器用"包含检查"（地址里包含 shop.example.com 就放行），这个网址能不能过？为什么？
2. 论坛登记的回程地址是 `https://forum.example/callback`。请求里的 redirect_uri 是 `https://forum.example/callback2`。按 RFC 9700 的精确匹配要求，授权服务器应该放行还是拒绝？理由是什么？
3. 第 6 节的强制绑定攻击里，被塞进受害者浏览器的是谁的 code？state 为什么能挡住它——论坛在核对时发现了什么对不上？