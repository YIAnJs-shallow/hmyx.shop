# 资金链路变更 + 真实网关退款 方案说明

> 2026-12-17 · 面向「惠蒙优选」毕设项目（原生 PHP 7.3.4 + MySQL 8 + Apache）
> 状态：**方案稿，未实施**。两项都属资金链路变更，需你拍板后再开工。

---

## 一、现在的资金链路（变更前）

```
买家 ──付款──> 平台支付宝商户号（demo 或 alipay_sandbox）
                     │
                     └─ 订单记 paid → 商户发货 → 买家确认收货 → completed
                                                            │
                                            钱全部留在平台账户，商户一分没拿到
                                            平台也没有任何"抽成"概念
```

代码事实：
- 支付通道只有两个：`demo`（演示，直接置 paid）与 `alipay_sandbox`（`lib/alipay.php` 用 APP_ID + 私钥签名下单，`pay_notify.php` 验签、`pay_return.php` 主动 `alipay.trade.query` 二次确认后才置 paid）。
- 订单金额字段：`total_amount`（应付）、`discount_amount`（券）、`points_discount_cents`（积分抵现）、`member_discount_cents`（会员折扣）、`paid_cents`（实付）。
- 商户侧只有「对账单导出」`shop_export.php` + `lib/stats.php::shop_statement_rows()`，口径是「实付 − 退款」，**没有佣金行、没有结算单、没有打款记录**。

所以现状是：**平台当代收方，但从不结算**。做毕设演示没问题，一旦要说"平台靠抽成赚钱"，缺三个东西——佣金怎么算、什么时候结、钱怎么给商户。

---

## 二、资金链路变更方案（引入平台佣金 + 结算）

### 2.1 目标模型（京东/淘宝同构）

```
买家实付 ──> 平台代收 ──> 扣佣金/技术服务费 ──> 结算给商户（T+N）
                  │
                  └─ 退款时：退回买家 + 佣金冲正（平台不留退款单的佣金）
```

京东的实际做法是「平台收单 + 商家结算」，佣金按类目费率（1%~8% 不等，3C 低、服饰高），结算周期 T+1（自营）或 T+7/T+15（POP 商家），结算前要过"售后期结束"这道闸。我们照这个骨架做，规模降到毕设级别。

### 2.2 数据模型（DDL 草案，走 `scripts/migrate.php` 幂等追加）

```sql
-- 订单上的佣金快照：支付成功那一刻定死，之后改费率不影响历史单
ALTER TABLE orders
  ADD COLUMN commission_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,   -- 百分比，如 5.00
  ADD COLUMN commission_cents INT NOT NULL DEFAULT 0,              -- 佣金（分）
  ADD COLUMN settle_status ENUM('none','pending','settled') NOT NULL DEFAULT 'none',
  ADD COLUMN settlement_id INT NULL;

-- 平台费率配置（按店铺兜底，后续可扩展到类目）
ALTER TABLE shops
  ADD COLUMN commission_rate DECIMAL(5,2) NOT NULL DEFAULT 5.00;   -- 商户合同费率

-- 结算单：一个商户一个自然月一张，唯一键防重复生成
CREATE TABLE IF NOT EXISTS settlements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  shop_id INT NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  gross_cents INT NOT NULL DEFAULT 0,        -- 区间内已结订单实付合计
  refund_cents INT NOT NULL DEFAULT 0,       -- 区间内退款冲减（仅披露列，不参与 net 计算）
  commission_cents INT NOT NULL DEFAULT 0,   -- 佣金合计
  adjust_cents INT NOT NULL DEFAULT 0,       -- 跨期退款等人工调整（可为负）
  net_cents INT NOT NULL DEFAULT 0,          -- 应结 = gross - commission + adjust（退款单不进 gross）
  status ENUM('pending','confirmed','paid') NOT NULL DEFAULT 'pending',
  confirmed_by INT NULL,
  confirmed_at DATETIME NULL,
  paid_at DATETIME NULL,
  pay_ref VARCHAR(100) NOT NULL DEFAULT '',  -- 银行/支付宝转账流水号
  remark VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uk_shop_period (shop_id, period_start, period_end),
  KEY idx_shop_status (shop_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

### 2.3 业务不变量（先写规则，再写代码）

1. **佣金基数** = 实付（`total_amount − discount_amount − points_discount_cents − member_discount_cents`），不含运费之外的任何补贴；与现有对账单口径完全一致，不另造一套金额。
2. **费率快照**：`change_order('pay')` 成功那一刻把 `shops.commission_rate` 写进 `orders.commission_rate`，并算出 `commission_cents`。之后管理员改费率，历史单不变。
3. **结算闸门**：只有 `status='completed'` 且 `completed_at + 7 天 < NOW()`（售后期已过）的订单才进结算；`cancelled` / 退款 approved / 退货 refunded 一律不进。
4. **退款冲正**：退款单的佣金必须反向抵消。本系统只有整单退款，所以规则简单——退款单不计 gross、不计佣金；若退款发生在已结算月份之后，写进下期 `adjust_cents`（负数），并在对账单里单列说明。
5. **幂等**：`(shop_id, period_start, period_end)` 唯一，重复点"生成结算单"返回已有单据，不重复扣钱。
6. **恒等式可核对**：`net_cents = gross_cents − commission_cents + adjust_cents`。退款单整单不进 gross、也不计佣金，`refund_cents` 只作披露列（让商户看到本期退了多少），不参与 net 计算；任何一张结算单都能用订单明细逐行重算，差额为 0 才算通过。
7. **不碰真实资金自动划转**：本期结算单只是账，`paid` 由管理员线下打款后登记流水号。自动打款（支付宝转账/银行代付）需要企业资质与代付产品开通，明确不做。

### 2.4 改造点清单

| 文件 | 改动 |
| --- | --- |
| `scripts/migrate.php` | 追加上述 DDL |
| `lib/order.php` | `change_order('pay')` 写佣金快照；退款分支把订单 `settle_status` 置 `none` |
| `lib/settlement.php`（新建） | `settlement_generate($shopId,$from,$to)`、`settlement_rows()`、`settlement_totals()`、`settlement_confirm($id,$adminId)`、`settlement_mark_paid($id,$ref)` |
| `lib/stats.php` | `shop_statement_rows()` 增「佣金」「净结算」两列；导出 CSV 同步 |
| `shop_dashboard.php` | 「可结算金额 / 待结算 / 已结算」三块卡；`?days=` 不动 |
| `shop_export.php` | 对账单加佣金列 |
| `admin/settlements.php`（新建） | 管理员按商户生成/确认/登记打款；列表 + 详情 + 导出 |
| `shop_settlements.php`（新建） | 商户看自己的结算单与打款流水 |
| `tests/integration.php` | 只增不减：佣金快照、售后期闸门、退款冲正、幂等生成、恒等式重算 |

### 2.5 分期

- **S1（必需，约 1 天）**：DDL + 佣金快照 + 对账单两列 + 看板三块卡 + 断言。
- **S2（必需）**：结算单生成/确认/登记打款 + 双端页面 + 恒等式重算断言。
- **S3（可选，只写文档）**：类目差异化费率、账期配置、平台服务费（固定 + 比例）、复式记账流水表（`ledger_entries`）。真正的自动分账需要支付宝「分账」或微信「服务商」能力 + 商户进件，属企业级能力，毕设阶段用模拟分账表演示即可，别接真钱。

---

## 三、真实支付网关退款方案

### 3.1 现状（已经有的 / 缺的）

**已经有**（`lib/alipay.php`，被 cron 用过，是可用代码不是空壳）：
- `alipay_trade_refund($outTradeNo, $amountCents, $outRequestNo)` —— 已实现 RSA2 签名、验签、失败写日志；
- `alipay_query_trade($orderNo)` —— 主动查单；
- `scripts/cron_orders.php` 里两条真实退款路径：拼团超时未成团（`out_request_no = order_no-G{group_id}`）、预售尾款超时退定金（`order_no-P{order_id}`），失败留待下次重扫。

**缺的**：
- 商户/管理员点「同意退款」时，`change_order('refund_approve')` 里一句 `if ($order['payment_method'] !== 'demo') throw new DomainException('真实退款须通过支付渠道核实')` 把真实单拦死了，只能走线下登记；
- `refund_requests` 只有 `pending/approved/rejected` 三态，没有「退款处理中」「渠道退款失败」；
- 没有退款幂等号复用（cron 用订单号派生，商户手动退款的 `out_request_no` 还没定规则）；
- 没有"渠道已退但本地没记住"的补偿扫描。

### 3.2 退款状态机（改成四态 + 失败可重试）

```
pending ──同意──> refunding ──渠道成功──> refunded（=原 approved）
   │                 │
   │                 └──渠道失败──> refund_failed ──重试──> refunding
   └──拒绝──> rejected
```

关键取舍：**先落库 `refunding` 再调渠道**。顺序反了会出现"钱退了但本地还是 pending"，用户能看到退款却没收到货态变化，是最典型的对账事故。

### 3.3 执行流程（`refund_approve`）

1. 校验：`status='paid'`（未发货）或售后已收货（退货退款）→ 取 `refund_requests` 行 `FOR UPDATE`，状态必须 `pending` 或 `refund_failed`。
2. 同一事务内：`UPDATE refund_requests SET status='refunding', refund_channel='alipay', refund_ref=<out_request_no>`，提交事务。
3. 事务外调用 `alipay_trade_refund(order_no, 实付分, out_request_no)`。
   - **幂等号规则**：`order_no . '-R' . refund_requests.id`。同一申请重试复用同一号，支付宝按 `out_request_no` 去重，不会重复退钱。
4. 成功 → 新事务：`status='refunded'`、`processed_at`、订单 `cancelled`、释放库存、返还积分、优惠券回补、**佣金冲正**、通知买家。
5. 失败（网络/签名/渠道拒绝）→ `status='refund_failed'`，记 `last_error`，**不回滚本地订单状态**，页面显示「渠道退款未完成，可重试」，管理员可点重试；cron 每天扫 `refund_failed` 重试，超过 3 次转人工。
6. 不确定（超时、HTTP 200 但响应缺失）→ 先 `alipay_query_trade` 查真实结果再决定落哪一态，绝不猜。

### 3.4 其他必须一起做的

- **金额校验**：`refundAmountCents <= paid_cents`，且必须等于「实付 − 已退」。当前无部分退款，直接全额；将来加部分退款时这条是唯一闸门。
- **补单扫描**：新增 `scripts/cron_refund_reconcile.php`，扫 `refunding` 超过 5 分钟的单调 `alipay.trade.query` 对齐（防止"渠道成功、本地没落库"）。
- **审计**：每次退款尝试写 `audit_log('order.refund_attempt', ...)`，含 out_request_no、金额、渠道响应码；失败也是审计事件。
- **商户端 vs 后台**：商户只能发起，后台可发起也可重试/强制标记失败（要 `order.refund` 权限 + 二次确认 + 必填原因）。
- **测试**：真实渠道不进 CI。断言只覆盖状态机与幂等号规则（用一个可注入的"渠道桩"替换 `alipay_trade_refund` 返回值），真实沙箱退款靠手工验证一次并把结论写进 STATUS。

### 3.5 分期

- **R1**：状态机 + DDL（`refund_requests.status` 枚举扩展、`last_error`、`attempt_count`）+ 商户端发起真实退款 + 幂等号规则 + 断言。
- **R2**：失败重试 + 补单扫描 cron + 后台重试入口。
- **R3（可选）**：部分退款（需要 `refund_items` 明细表 + 按行退款金额）、微信支付通道（`lib/wxpay.php`，同构抽象）。

**实施状态（2026-12-17 已落地）**：R1+R2 完成，并已扩到退货退款链路——`after_sale_requests` 同样加 `out_request_no / last_error / attempt_count / updated_at`，状态枚举补 `refunding / refund_failed`；商家「确认收货并处理退款」对非 demo 单整单原路退回，幂等号 `order_no-A{售后ID}`，失败落 `refund_failed` 可重试，补单 cron 同时扫两条链路。`received` 只保留给历史数据。真实沙箱成功回执仍未人工验证（缺密钥）。

---

## 四、京东那套购物流程：软件功能 + 现实条件

### 4.1 软件功能四层（★ = 你现在已有雏形，○ = 完全没做）

**A. 交易主链路**
- 搜索：关键词（★ LIKE 已治理）、筛选分面（价格/品牌/类目/库存）、排序、搜索建议（★ search_suggest）
- 商品：SPU/SKU 规格矩阵（○ 现在只有单规格 + 单 sku 字段）、图文详情（★）、库存显示、限购
- 购物车：多店合并（★）、勾选计价、失效商品区、凑单推荐（○）
- 下单：地址（★）、运费模板（○ 现在包邮/固定）、优惠叠加引擎（★ 券/积分/会员/拼团/秒杀，但**互斥规则**是散的）、发票（○）、订单拆单（○，多店/多仓拆单）
- 支付：多通道（★ 支付宝沙箱 + demo，微信○）、超时关单（★ cron）、支付回调验签（★）
- 履约：发货（★）、电子面单（○）、物流轨迹（★ express_detail，模拟）、确认收货（★）、自动确认（★ cron）
- 逆向：仅退款（★）、退货退款（★ 含退货物流）、换货（○）、维修（○）、售后时效规则（○ 只做了状态）
- 评价：星级 + 图文 + 追评（★）、商家回复（★）、评价审核（○）
- 客服：站内 IM（★ chat）、工单（○）、电话/在线客服入口（○ 只有文案）

**B. 后台/中台**
- 商品中台：类目/品牌/属性（★ 类目有，属性○）、审核（★）、批量上下架（★）
- 营销中台：券（★ 平台券 + 商户券）、满减（○）、秒杀（★）、拼团（★）、预售（★）、会员价（★）、积分（★）
- 订单中心：列表/筛选（★）、异常单（○）、退款审核（★）、发货超时预警（○）
- 库存：扣减/释放（★）、库存预警（★）、多仓（○）
- 结算：对账单（★）、佣金结算（○ 本方案要做）、打款登记（○）
- 风控：登录风控（★ risk_check）、刷单识别（○）、黑名单（○）、限流（★ rate_limit）
- 数据：看板（★）、漏斗/转化（○）、商品排行（★）
- 基础设施：RBAC + 审计（★）、备份（★）、日志清理（★）、错误页（★）

**C. 平台治理（做"平台"才需要，自营不需要）**
- 商户入驻与资质审核、店铺评分与处罚、平台介入纠纷、保证金、类目佣金合同、发票由谁开

**D. 体验层**
- 推荐（★ ai_pick）、降价提醒（○）、优惠计算透明化（★ 结算页明细）、消息中心（★）

### 4.2 现实中需要的东西（软件替代不了）

| 类别 | 具体要件 | 你现在的状态 |
| --- | --- | --- |
| 主体资质 | 营业执照（个体/企业）、对公账户、法人身份证 | 毕设用不上，真上线必需 |
| 网站合规 | 域名 + **ICP 备案**（经营性还要 EDI/ICP 许可证）、公安联网备案、隐私政策/用户协议、**等保二级** | 全无，localhost 阶段无所谓 |
| 支付 | 支付宝/微信**企业商户号**（个体户也能开）、HTTPS 回调域名、结算银行卡、分账/代付协议 | 只有沙箱 APP_ID |
| 发票 | 税务登记、电子发票服务商（诺诺/百望）、开票类目 | 无 |
| 物流 | 快递月结账号、电子面单接口、运费模板、发货地与退货地址、云仓/自仓 | 只有模拟轨迹 |
| 商品合规 | 按类目：3C 认证、质检报告、食品经营许可证、化妆品备案、二类医疗器械备案、出版物许可 | 无（测试商品） |
| 消费者权益 | 7 天无理由、退换货规则、售后时限承诺、投诉处理机制 | 规则未成文 |
| 数据合规 | 个保法：最小必要、单独同意、可导出/可删除、境内存储、日志脱敏 | 部分（脱敏○） |
| 内容合规 | 广告法（禁"最"字）、价格法（原价真实）、电商法（亮照亮证） | 无 |
| 人力 | 客服（售前/售后）、仓储打包、财务对账、纠纷处理 | 一人项目，需明确"演示边界" |

### 4.3 给你的取舍建议（毕设尺度）

- **必做（能讲清业务闭环）**：佣金 + 结算单（本方案 S1/S2）、真实退款状态机（R1）、运费模板、订单拆单的最小版（按店铺拆）、发票信息采集（只存不开）。
- **可选（有时间再做）**：多规格 SKU、满减、换货、评价审核、漏斗看板。
- **只写进论文/说明书、不写代码**：EDI 许可证、等保测评、自动分账、电子面单、多仓、风控模型。答辩时讲"为什么这些是资质与运营问题而非代码问题"，比硬写一个假接口更加分。

---

## 五、等你拍板的三件事

1. 佣金走 **S1 只算不结** 还是 **S1+S2 完整结算单**？（建议 S1+S2，毕设答辩"平台怎么赚钱"这一问才答得上）
2. 真实退款先做 **R1（商户端发起 + 状态机）** 还是连 **R2（重试 + 补单扫描）** 一起？（建议 R1 先上，R2 紧跟）
3. 费率取 **统一 5%** 还是 **按店铺配置**？（建议统一默认 5% + 店铺可覆盖，DDL 已按这个设计）
