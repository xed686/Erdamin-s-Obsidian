---
tags: [网络安全, 最近发展区]
---

# 最近发展区 · 第 5 篇

> [!info] 🧭 知识导航
> 上级：[[MOC - 网络安全]] ｜ 首页：[[🏠 知识库首页]]
> 上一篇：[[04-密码重置]] ｜ 下一篇：[[06-IDOR越权]]
> 🔗 相关：[[04-密码重置]] · [[03-CORS]] · [[02-Cookie三属性]] · [[01-OAuth-redirect_uri与state]] · [[CSRF跨站请求伪造-原理与绕过]] · [[02_身份验证机制笔记-Cookie_Session_Token]] · [[鉴权与身份验证技术全景笔记]] · [[notes-auth-and-proxy-ip]] · [[06-IDOR越权]]

## CSRF token：SameSite 之外，网站自己那道“暗号”怎么防、怎么被绕

第 3 篇讲 CORS 时我留了个尾巴：简单请求是先发出去、后决定能不能读，CORS 配置再严也挡不住请求被发出去，那是 CSRF 的地盘，要靠 SameSite 和 CSRF token 来防。SameSite 你在第 2 篇已经看过了，今天补另一半：**CSRF token**。

先把最重要的一句话放前面：

**CSRF token 是服务器塞进页面里的一串秘密暗号。改状态的请求必须把暗号原样带回来，服务器对上了才执行。攻击者能借受害者的浏览器发请求，但他读不到暗号，所以他凑不出一个合格的请求。**

今天不重复讲 CSRF 本身的原理（第 2 篇讲过：借受害者的登录状态、浏览器自动带 cookie、服务器以为是本人）。今天只讲这道暗号的正常工作方式，以及它写错时常见的四种绕法。期末前轻量，看完记住一张检查表就行。

---

### 0. 先补地基：为什么光靠 cookie 分不清“本人”和“被借的浏览器”

回忆一下 CSRF 为什么能成立。受害者登录了银行站，浏览器里存着 session cookie（第 2 篇的登录号码牌）。他又打开攻击者的网站，攻击者页面里藏了个自动提交的表单，目标是银行站的转账接口。浏览器发这个请求时，因为目标是银行站，会自动把号码牌带上。银行服务器看到合法号码牌，就以为是本人操作。

问题出在哪？**cookie 是浏览器自动带的，不需要任何人“知道”它。** 攻击者从头到尾没见过受害者的 cookie，他只是让浏览器自己带上。所以服务器光看 cookie，只能确认“这个请求来自一个登录过的浏览器”，确认不了“这个请求是账号主人亲手在本站页面上点的”。

CSRF token 补的就是这一块。它的逻辑是：服务器在给本人看的页面里藏一串只有本人页面才有的秘密，提交时要求把秘密带回来。攻击者的页面不在本站，他拿不到这串秘密，于是他借浏览器发的请求就缺了暗号，被服务器拒绝。

打个比方：cookie 像是你进小区时门卫认的脸——攻击者把你本人骗到门口，门卫一看脸对就放行了，他不管你是不是自愿来的。CSRF token 像是进门还要报一句今天的暗号，暗号只写在你家里的小纸条上。攻击者能把你骗到门口，但他不知道暗号，你也不会替他报。

### 1. 正常机制：暗号怎么发、怎么验

PortSwigger 的定义很干净：CSRF token 是一串**唯一、秘密、不可预测**的值，由服务器生成、发给客户端；客户端发敏感请求（比如提交表单）时必须带上正确的 token，否则服务器拒绝执行。

最常见的发法是藏在表单的隐藏字段里。服务器渲染“修改邮箱”页面时，长这样：

```html
<form action="/my-account/change-email" method="POST">
  <input type="email" name="email" value="example@normal-website.com">
  <input type="hidden" name="csrf" value="50FaWgdOhi9M9wyna8taR1k3ODOR8d6u">
  <button type="submit">Update email</button>
</form>
```

`type="hidden"` 就是页面上看不见、但提交时会一起发走的字段。用户点提交，请求里就带上了 `csrf=50FaWgdOhi9M9wyna8taR1k3ODOR8d6u`。服务器收到后，拿它跟自己记录的、发给这个用户 session 的那串比对，对上才改邮箱。

这套做法有个名字，叫 **synchronizer token pattern**（同步令牌模式）。名字不用背，理解三件事就行，OWASP 的要求也是这三件：

- **每个 session 一串**：你登录后服务器给你生成一串，存在你的 session 记录里，整个登录期间用这一串（也有每个请求换一串的，更安全但容易误伤正常操作，比如点浏览器后退按钮时旧页面里的 token 已经失效；OWASP 说两种都可以，常见的是每个 session 一串）。
- **秘密且不可预测**：用安全的随机方法生成足够长的一串。攻击者猜不出来，也推算不出来——这跟昨天密码重置 token 的“高熵”是同一个要求。
- **服务器端校验**：每个改状态的请求，服务器都要检查 token 在不在、跟 session 里存的那串对不对得上。没带、或对不上，直接拒绝。

注意 token 的传递方式也有讲究：它放在页面内容里（隐藏字段），或者由前端脚本放进自定义请求头（比如 `X-CSRF-Token`）发回来。**它不能只放在 cookie 里**——因为 cookie 是浏览器自动带的，攻击者借浏览器发请求时 cookie 照样会被带上，那暗号就等于没设。OWASP 还提醒 token 不要出现在 URL 里，URL 会进浏览器历史、服务器日志，还可能通过 Referer 头漏给第三方（这跟昨天重置链接怕泄漏是一个道理）。

这里有个关键问题要想通：**攻击者为什么读不到受害者页面里的 token？** 因为同源策略（第 3 篇的 SOP）。攻击者的网站和银行站是不同的 origin，他的脚本不能读取银行站页面的内容，自然看不到隐藏字段里的 token。他能做的只有“发请求”，读不到“回应和页面”。CSRF token 正是把防御建在这条线上：发请求随便你发，但合格请求需要的秘密你读不到。

反过来也成立，OWASP 把这句写在最前面：**XSS 能打穿所有 CSRF 防御。** 因为 XSS 是脚本直接跑在本站页面里，SOP 挡不住它，它能直接读出页面里的 token 再发请求。所以看到一个站有 XSS，CSRF token 就不用单独讨论了——攻击者已经在屋里了，暗号对他是公开的。

用一小段 Python 把服务器的校验逻辑模拟出来，你跑一下就懂（我已经跑过，输出在下面）：

```python
# 模拟服务器校验：session 里存着这个用户自己的 token
session_token = "victim-own-token"
def check(submitted):
    if submitted is None:
        return "拒绝：没带 token"
    return "放行" if submitted == session_token else "拒绝：token 对不上"
print(check("victim-own-token"))   # 本人正常提交
print(check("attacker-own-token")) # 攻击者拿自己账号的 token 塞进来
print(check(None))                 # 攻击者干脆不带 token
```

输出：

```text
放行
拒绝：token 对不上
拒绝：没带 token
```

记住这三行，下面四种绕法，本质上都是让服务器的校验在某一种情况下不按这个逻辑走。

### 2. 第一种绕法：只验 POST，换 GET 就不验了

有些网站只在请求是 POST 时校验 token，换成 GET 就跳过。攻击者把改邮箱的请求改写成 GET 链接：

```text
GET /email/change?email=pwned@evil-user.net
Cookie: session=受害者的号码牌
```

只要这个接口接受 GET 参数来改状态，token 校验就被整个绕过去了。OWASP 的对应要求很直白：**不要用 GET 做改状态的操作；非要做，就必须同样做 CSRF 防护。**

这跟第 2 篇 SameSite=Lax 的例外正好叠在一起：Lax 放行顶层 GET 跳转时带 cookie，如果改状态的接口又能用 GET、又不验 token，攻击者诱导受害者点个链接就完事了。所以你测 CSRF 时有个固定动作：**把 POST 请求改成 GET，参数挪到 URL 里，看接口还认不认、token 还验不验。**

### 3. 第二种绕法：带了才验，不带就不验

这种写法听起来离谱，但 PortSwigger 把它列为常见缺陷：服务器只在 token 参数存在时才校验它对不对；如果请求里**整个没有这个参数**，就直接跳过校验、放行。

攻击者要做的只是把表单里的 token 字段整个删掉（注意是删掉参数本身，不是把值清空）：

```text
POST /email/change
Cookie: session=受害者的号码牌

email=pwned@evil-user.net
```

没有 csrf 参数，服务器反而不拦了。这就像门卫的规定是“报了暗号的要核对，没报的直接进”。

所以测的时候顺序是：先把 token 值改错一位，确认服务器会拦（说明它确实在验）；再把整个参数删掉，看它还拦不拦。只测第一步就下结论“有 token 防护”，会漏掉这种洞。

### 4. 第三种绕法：token 没绑 session，谁的都认

前面模拟代码里第二行是“攻击者拿自己账号的 token 塞进来，被拒绝”。但有些网站不这么验：它们维护一个“发出去过的所有 token”的大池子，请求带回来的 token 只要在池子里、是真发过的，就放行，不管这串 token 当初是发给谁的。

这样攻击者就不用猜了：他用自己的账号登录，打开修改邮箱页面，抄下自己那串合法 token，然后把这串 token 写进攻击页面，借受害者的浏览器提交。服务器一看，token 在池子里，是真的，放行——改的却是受害者的邮箱。

毛病就一句话：**token 只证明了“有人拿到过暗号”，没证明“暗号是发给当前这个 session 的”。** 正确的校验必须把 token 跟当前请求的 session 绑死比对，就是模拟代码里跟 `session_token` 比的那种。

测法也对应：准备你自己的两个账号 A 和 B。用 A 的页面拿到 A 的 token，然后在 B 的 session 下提交请求、把 token 换成 A 的，看服务器拦不拦。不拦，就是没绑 session。

还有个变体，PortSwigger 单独提了：token 绑了 cookie，但绑的不是 session cookie，而是另一张单独的 cookie（比如叫 `csrfKey`）。这常发生在两个框架拼凑的网站里，一个管登录、一个管 CSRF，互不认识。攻击者如果能往受害者浏览器里塞一张自己控制的 `csrfKey` cookie（比如同域名下另一个子站有设置 cookie 的功能），就能让受害者浏览器带着“攻击者的 csrfKey + 攻击者的 token”这对组合去提交，校验照样通过。这个变体今天知道有这回事就行，细节等你打 PortSwigger 的 CSRF 靶场时再碰。

### 5. 第四种：double submit（双重提交），暗号自己跟自己比

最后一种是另一种正规防御模式本身的弱点。有些网站不在服务器端存 token，而是把同一串随机值同时放在 cookie 里和页面里，提交时服务器只比对“请求参数里的值”和“cookie 里的值”一不一致，一致就放行。这叫 **double submit cookie**（双重提交 cookie）。

它的道理是：攻击者借浏览器发请求时，cookie 会被自动带上，但他不知道 cookie 里的值（SOP 挡着他读），所以他在表单参数里填不出一样的值，比对失败。正常情况下这成立，而且服务器不用存状态，实现简单。

弱点在“服务器不存底”这件事上：服务器只认“两个值一样”，不认“这个值是我发的”。如果攻击者有办法往受害者浏览器里写入一张目标域名的 cookie（还是上面那种情况：同域名下的子站能设 cookie、或者有别的注入点），他就可以自己编一串值，把 cookie 写成这串，再把表单参数也填这串，两边一比，一样，放行。他甚至不需要自己账号的真 token。

OWASP 对此的态度是：朴素版 double submit 能被写 cookie 的攻击打穿，新代码应该用**签名版**——token 里带上用服务器密钥算的签名、并且绑死当前 session，这样攻击者编的值过不了签名校验。名字你不用记，记住判断标准就行：**看到 token 同时出现在 cookie 和参数里、服务器只比两边是否相等，就要去找“能不能往这个域名写 cookie”的入口。**

把四种收成一张表，就是你以后测 CSRF token 的检查顺序：

| 测什么 | 怎么测 | 中了说明什么 |
|---|---|---|
| 换方法 | POST 改 GET，参数挪进 URL | 只验 POST，GET 不设防 |
| 删参数 | 整个删掉 token 参数再提交 | 带了才验，不带放行 |
| 换别人的 token | 用自己另一个账号的 token 提交 | token 没绑 session |
| 看 token 在哪 | token 是否同时在 cookie 和参数里、只比相等 | double submit，去找写 cookie 的入口 |

再加上第 2 篇的 SameSite 判断（cookie 是 Strict / Lax / None、接口能不能 GET 改状态），一个接口的 CSRF 面就基本看全了。

一句话收尾，费曼式复述：**CSRF token 是服务器藏在本人页面里的暗号，cookie 证明“浏览器登录过”，token 证明“请求来自本站页面本人手里”。它成立靠的是 SOP 让攻击者读不到暗号；它被绕，基本都是校验写松了——换方法不验、不带不验、谁的都认、或者只跟自己比。**

期末前这篇就到这，不用动手。记住四测：换方法、删参数、换别人的、看它在哪。

---

### 参考来源

- PortSwigger Web Security Academy《Bypassing CSRF token validation》：CSRF token 的定义（唯一、秘密、不可预测，敏感请求必须带正确 token 否则拒绝）、隐藏字段的常见形态，以及四种校验缺陷——只验 POST 不验 GET、token 缺失时跳过校验、token 未绑 session 只认全局池子、绑非 session cookie 与 double submit 时可借写 cookie 绕过。https://portswigger.net/web-security/csrf/bypassing-token-validation
- OWASP《Cross-Site Request Forgery Prevention Cheat Sheet》：XSS 能打穿所有 CSRF 防御；synchronizer token 模式要求每个 session 唯一、秘密、不可预测，服务器端校验存在与匹配，缺失或对不上就拒绝；token 不放 cookie、不进 URL；不要用 GET 改状态；朴素版 double submit 可被写 cookie 的攻击打穿，应使用绑 session 的签名版。https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html

---

### 检验题

三道题，答案都在上面，不用猜：

1. 攻击者借受害者的浏览器发请求时，session cookie 会被自动带上，为什么 CSRF token 不会以同样的方式被“自动带对”？攻击者缺的是什么、被什么规则挡住的？
2. 某站修改邮箱接口带 token，测的时候你把 token 值改错一位，服务器拒绝了。能不能就此结论“这个接口 CSRF 防护没问题”？接下来至少还要测哪两个动作、各自防的是哪种绕法？
3. 某站用 double submit：token 同时放在 cookie 和表单参数里，服务器只比两边是否相等。攻击者自己编一串值，什么条件下能绕过？为什么同样的招数对 synchronizer token 模式（服务器在 session 里存底）不管用？