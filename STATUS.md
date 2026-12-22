# STATUS（此时此刻）

> 本文件按用户 2026-12-17 指示维护（"规范一不生效"）：本机由豆包执行本轮任务时可直接更新。

- 当前任务：**C2C 二期（议价改价 / 发货方式三选 / 面交低佣金 / 低值免保证金）+ 答辩材料同步**
- 进行到的步骤（2026-12-22 第三轮）：
  - **卖家改价**：`c2c_order_reprice()`，仅待付款、每单限一次；成交价/保证金/佣金/到手四个值同步重算，保证金差额当场补冻结或退冻结（锁内重读状态，防改价与付款并发）。踩坑记录：MySQL UPDATE 赋值从左到右求值，`original_total_cents` 必须先取再改 `total_cents`，否则原价被新价覆盖（测试当场抓到）
  - **发货方式三选**：`c2c_order_ship($id,$seller,$mode,$company,$no)`——express/local 必填公司+单号；meet 由服务端生成 6 位确认码，买家必须输对才能确认收货（`c2c_order_confirm` 增加 code 校验）
  - **面交低佣金**：结算时按最终交付方式定档，meet 走 `commission_bp_meet`（0.5%），express/local 走品类档；佣金与卖家到手在结算时重算并落订单
  - **低值免保证金**：`c2c_deposit_for()`，价格 ≤ 品类阈值（默认 5000 分）直接 0 冻结，下单不再校验余额
  - **迁移**：`c2c_orders` 加 `item_tier/delivery_mode/pickup_code/reprice_count/original_total_cents`，`c2c_commission_rules` 加 `commission_bp_meet/deposit_free_below_cents`（幂等 add_column，已对正式库执行）
  - **界面**：我的交易页加改价表单、发货方式下拉、面交确认码输入；发布页预览显示低值免保证金与面交佣金；详情页同步
  - **测试**：新增 16 条断言（改价重算/二次改价拒绝/付款后拒绝/免保证金/快递必填单号/面交确认码错拒/面交佣金降档/非法交付方式），**648 条全绿**
  - **答辩材料同步**（`E:\\zuoye\\各类各项工作文档`）：`毕设答辩-严厉拷问手册.md` 新增 H 组 12 题（转型理由、保证金=商品价、改价、私单跳单、不代发货、佣金分档、质检/转转、无全能体、接支付宝芝麻、裁决人力、7 天自动确认、二清红线），基线数字改 51 表 / 648 断言；`惠蒙优选电商购物系统-毕业设计成果说明书.md/.docx` 新增 1.1.4 演进小节与 2.4 闲置担保交易整章（边界、5 表、状态机、议价与交付、费率、争议、竞品论证、合规红线），测试小节顺延为 2.5；`惠蒙优选电商购物系统实训答辩.pptx` 增 4 页（转型定位+资金流向、7 态状态机、费率与争议、为什么没有全能体），并把 9 表→51 表、30+→100+ 页面、12/12→648 断言同步
- 集成测试：**648 条全绿**（C2C 一期 36 + 二期 16 + 首页分工 4，PHP 7.4.3 与 Web 同版本）
- 最新提交号：`030fc24`（C2C 二期）
- 推送：**未推送**
- 下一步：等用户验收二期（改价/面交码/免保证金），再定 V2 是否接真实支付机构冻结分账

- 当前任务：**首页已切换为闲置集市（C2C 优先）+ 修掉「我的商品」500 报错**
- 进行到的步骤（2026-12-22 第二轮）：
  - **我的商品页 500 根因**：`product_list.php` 只 require 了 `lib/security.php` + `config/db.php`，而模板里用到的 `low_stock_threshold()`（在 `lib/product.php`）与 `redirect_to()`（在 `lib/util.php`）都没加载 → 一旦列表里有商品走到库存徽章分支就 `Call to undefined function` 500。已补 `require_once lib/shop.php` 聚合入口，实测 21 件商品正常渲染（57KB）
  - **顺带修**：「删除」按钮文案被误写成「下架」（与上下架切换按钮同名），确认弹窗也是「确定要下架吗」，已改回删除语义
  - **C2C 通知静默丢失**：`user_notifications.type` 是 `enum('message','order','refund','coupon','price')`，我上一轮用的 `c2c_order`/`c2c_dispute` 被 MySQL 截断，日志里成串 `Data truncated for column 'type'`，通知全部没落库；已统一改用 `order`
  - **首页改集市**：`index.php` 重写为集市首页（hero + 关键词/品类/价格筛选 + 商品格 + 担保三步 + 在售/成交计数）；原 B2C 首页整体搬到 `mall.php`（views/index.php 内 9 处链接、cart 返回链接同步指向 mall.php）；`c2c_market.php` 降级为 301 转发保留参数；导航改为「首页 / 商城 / 发布闲置 / 我的交易 / 购物车 / 收藏 / 优惠券 / 我的订单 / 消息 / 收货地址 / 个人中心」；商城页（views/index.php）自带老导航只加「首页 / 商城」
- 集成测试：**632 条全绿**（C2C 36 + 首页分工 4，PHP 7.4.3 与 Web 同版本）
- 最新提交号：`2328c01`（首页切换与修复）；C2C 主体 `db5f4d2`
- 推送：**未推送**（等授权）
- 下一步：验收首页/发布/交易/争议全链路；V2 再评估真实支付宝担保交易与信用分层
- 进行到的步骤：
  - **方案先行**：`docs/PLAN-c2c-marketplace.md`（角色与资金流向、7 态状态机、5 张表、费率、争议流程、合规红线、V1/V2 分期、验收路径、负面清单）
  - **数据层**：`scripts/migrate.php` 追加 `c2c_items` / `c2c_orders` / `c2c_deposit_entries` / `c2c_disputes` / `c2c_commission_rules`（只新增表，未改任何现有表），已对 `my_web_db` 执行；品类费率种子 daily 1%/digital 3%/luxury 5%/collectible 8%（保证金 100/100/110/110%）
  - **业务层** `lib/c2c.php`：保证金余额 = 流水求和（freeze 即扣减，unfreeze 释放，forfeit 只记审计不重复扣款）、`GET_LOCK` 串行化下单防余额击穿、所有状态跳转带 `WHERE status=当前态` 校验影响行数、卖家 48h 申辩期、裁决 buyer/seller/split 三选一、发货 7 天自动确认
  - **前台**：`c2c_market.php`（列表+品类/价格/关键词筛选）、`c2c_publish.php`（发布+实时预览保证金/佣金/到手）、`c2c_detail.php`（担保下单+卖家保证金足额校验）、`c2c_trade.php`（我买到的/我卖出的+付款/发货/确认/取消）、`c2c_deposit.php`（余额/在途/罚没/50 条流水+沙箱充值）、`c2c_dispute.php`（举证+申辩+裁决结果）、`c2c_guide.php`（规则说明）；`lib/render.php` 导航新增「闲置集市」，`shop.css` 递增至 `?v=21`
  - **后台**：`admin/c2c_disputes.php` 裁决台（`order.view` 看、`order.refund` 判、`audit_log` 留痕），`admin/inc/header.php` 菜单加「C2C 争议裁决」
  - **运维**：`scripts/cron_c2c.php` 自动确认收货（建议 10 分钟一次）
  - **演示数据**：卖家 `emperor`(7) 已录沙箱保证金 500 元，集市 4 件商品；演示单 #1 停在「争议待申辩」、#2 停在「担保中待发货」，供验收直接点开
- 集成测试：**628 条全绿**（基线 592 + C2C 新增 36，PHP 7.4.3 与 Web 同版本）
- 最新提交号：`db5f4d2`（feat(c2c) 主体）；STATUS 更新为后一条提交
- 推送：**未推送**（本轮无授权指令；上一轮推送已同步）
- 下一步：用户验收 → 按反馈调费率/文案；V2 再评估真实支付宝担保交易+延时到账+分账、信用分层免保证金
- 遗留：① 真实资金通道未接（本轮为内部账本模拟，接口层已留位）；② 商品单图、无议价/评价；③ 首页仍是 B2C 商城，C2C 入口为导航「闲置集市」（并存方案，等用户定是否替换首页）
