# STATUS（此时此刻）

> 本文件按用户 2026-12-17 指示维护（"规范一不生效"）：本机由豆包执行本轮任务时可直接更新。

- 当前任务：支付宝沙箱 API 联调（签名修复 + 主动查单补单）已完成，等用户跑一遍本地付款
- 进行到的步骤：
  - **签名根因修复**：`alipay_sign_content()` 原先剔除 `sign_type`，而网关 reconstruct 的待验串**含** `sign_type=RSA2`，导致稳定报 `isv.invalid-signature`。修复为只剔除 `sign`/空值；`alipay_sign()` 先把 `sign_type` 落参数表再算签名串。非密钥问题（三把密钥逐字符比对全一致）
  - **沙箱实测**：`alipay.trade.query` 已受理（返回 `ACQ.TRADE_NOT_EXIST`），网关响应签名用支付宝公钥验签通过
  - **主动查单补单**：新增 `alipay_confirm_payment()`（验签 + 金额比对 + 复用 `change_order('pay')`，非 pending 直接跳过）；`pay.php` 加「我已付款，核对支付状态」按钮（POST+CSRF）；`scripts/cron_alipay_sync.php` 扫近 24h pending 单最多 50 笔
  - **密钥存档**：`E:\e2\API\支付宝沙箱.txt`（按规范〇.20 存放 APPID、应用公钥、支付宝公钥、沙箱商家/买家账号；程序仍从 `private/my_project/secrets.php` 读取）
- 集成测试：**587 条全绿**（581→587，新增 6 条覆盖主动查单：金额不符/未完成不改单、一致才置 paid、已 paid 跳过、支付页按钮端到端）
- 真库验证：网关签名与响应验签均实测通过；订单补单走测试库断言，尚未在真库跑完整沙箱付款
- 最新提交号：`2c8ba62`（补单功能）、`03dba42`（ALIPAY_SITE_BASE 可覆盖）、`b594fc9`（签名修复）
- 下一步：用户用沙箱买家账号 `sudgfy3243@sandbox.com`（支付密码 111111）走一遍付款，回支付页点「核对支付状态」验证补单
- 遗留：无域名 → `notify_url` 收不到异步通知，只能靠按钮/cron 兜底；正式应用 `2021007108658404` 开发设置四项仍为空（需公网出口 IP）
