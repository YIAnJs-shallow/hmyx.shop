# STATUS（此时此刻）

> 本文件按用户 2026-12-17 指示维护（"规范一不生效"）：本机由豆包执行本轮任务时可直接更新。

- 当前任务：**真实渠道退款已跑通**（订单 60，159.00 元 → 沙箱原路退回）+ **物流页地图恢复正常**
- 进行到的步骤：
  - **退款前先修两处**：① `refund_approve` 取 `paid_cents` 作退款金额，但沙箱单支付成功时未回写 `paid_cents`（=0）会直接报「实付金额异常」→ 改为回退 `order_payable_cents()`；② `alipay_trade_refund` 自带的 curl 块同样栽在 Web SAPI 的 SSL 校验（`errno 60`），改为复用统一通道 `alipay_api_get()`（显式 CA + 仅沙箱回退），并把 `sub_code/sub_msg` 回传到 `refund_requests.last_error`（原来是空的"网络/签名/渠道拒绝"）
  - **退款实测**：商户端「发起渠道退款（支付宝）」→ 首次 `refund_failed`（SSL，修复前日志 `16:21:54`）→ 修复后「重试渠道退款」→ `操作成功`
  - **退款落库**：`refund_requests#2` → `approved` / `refund_channel=alipay` / `refund_ref=HM202612171603182dfd63528e49-R2` / `attempt_count=2` / `processed_at 16:23:15`；订单 60 → `cancelled` / `stock_reserved=0`（库存回补）/ `settle_status=none`（退出结算）
  - **网关复核**：`alipay.trade.query` 返回 `trade_status=TRADE_CLOSED`、`total_amount=159.00`，即全额退款后交易关闭
  - **物流页根因**（用户报"仅展示文字轨迹"）：`express_detail.php` 的 geocode 在 Web SAPI 下必失败——本机 Apache 跑 **PHP 7.4.3**，其 `php.ini` 没有 `curl.cainfo`（CLI 的 7.3.4 有），curl 报 `unable to get local issuer certificate`；且 `sys_get_temp_dir()` 是 `C:\WINDOWS`，失败结果按 10 分钟 TTL 缓存，于是一直降级。已给 `logistics_geocode()` 加 `logistics_ca_file()` + `logistics_http_get()`（显式 CA，仅证书错回退），刷新后交互地图正常（起终点 + 🚚 驾车路线）
  - **同源修复**：`addresses.php` 的 `httpGetJson()`（地址联想/逆地理，日志里 `reverse_geocode_request_failed errno=60`）同样加显式 CA 与回退
  - **静态地图确认不可用**：`restapi.amap.com/v3/staticmap` 对该 Key 稳定返回 `20003 UNKNOWN_ERROR`，故交互地图（`AMAP_JS_KEY` 已配）是唯一可用分支，静态图仅作降级保留
  - **早前已完成**：签名修复（`sign_type` 纳入签名串）、收银台 `product_code` 补全、查单通道统一、主动查单补单 + cron 兜底、支付页过期文案清理、密钥存档 `E:\e2\API\支付宝沙箱.txt`
- 集成测试：**587 条全绿**（PHP 7.4.3，与本机 Web 同版本）
- 最新提交号：本轮修复提交见 `git log -1`；此前 `7b876f2`/`f1a3421`/`c991655`/`2c8ba62`/`03dba42`/`b594fc9`
- 推送：**用户已批准**（2026-12-17 明确指令「推送本地main」）→ 本地 main 推送到 `origin/main`，不做 `--force`
- 下一步：正式应用 `2021007108658404` 开发设置四项仍为空，需公网出口 IP
- 遗留：① 临时诊断页 `tmp_sslcheck.php`（项目根，等你确认后删）；② 无域名 → `notify_url` 收不到异步通知，靠按钮/cron 兜底
