# STATUS（此时此刻）

> 本文件按用户 2026-12-17 指示维护（"规范一不生效"）：本机由豆包执行本轮任务时可直接更新。

- 当前任务：支付宝沙箱**真实付款已跑通**（订单 60，159.00 元），链路：发起→收银台→付款→主动查单补单→已支付
- 进行到的步骤：
  - **签名根因**：`alipay_sign_content()` 原剔除 `sign_type`，而网关 reconstruct 串含 `sign_type=RSA2`，稳定报 `isv.invalid-signature`；已修复（只剔除 `sign`/空值），`alipay_sign()` 先落 `sign_type` 再签
  - **收银台报错根因**：`page.pay` 的 `biz_content` 缺必填 `product_code=FAST_INSTANT_TRADE_PAY`，收银台只回 `INVALID_PARAMETER`「订单信息无法识别」；已补，并过滤标题里的 `/ = &`
  - **查单通道根因**：`alipay_query_trade` 原先自带 curl 块，在 Web SAPI 下 SSL 校验失败直接返回 null（表现为"预检能过、点核对却查不到"）；已改走 `alipay_gateway_probe`（含沙箱 SSL 回退），修复后按钮一次成功
  - **主动查单补单**：`alipay_confirm_payment()` + 支付页「我已付款，核对支付状态」+ `scripts/cron_alipay_sync.php`
  - **文案清理**：支付页删除「当前未接入微信或支付宝真实支付」「演示支付未开启」两条过期提示，改为沙箱说明
  - **密钥存档**：`E:\e2\API\支付宝沙箱.txt`（APPID、应用公钥、支付宝公钥、沙箱商家/买家账号）
- 集成测试：**587 条全绿**
- 真库实测：订单 60 → `paid` / `payment_method=alipay_sandbox` / `paid_at 16:11:17` / 佣金快照 795 分（159 元 × 5%），商户通知 +1
- 最新提交号：`f1a3421`（收银台与查单修复）、`c991655`（STATUS）、`2c8ba62`（补单功能）、`03dba42`、`b594fc9`；本地领先 `origin/main` 3 个提交，未推送
- 下一步：真实渠道退款 `alipay.trade.refund` 尚未在真库验证（订单 60 可直接试），等用户决定是否退这笔测试单
- 遗留：无域名 → `notify_url` 收不到异步通知，靠按钮/cron 兜底；正式应用 `2021007108658404` 开发设置四项仍为空（需公网出口 IP）
