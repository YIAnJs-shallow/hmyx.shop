# STATUS（此时此刻）

> 本文件由项目负责人（Claude Code）维护：每开始一个任务、每提交一次、遇到阻塞时立即更新。
> ROADMAP.md 管全局规划与历史；本文件只管"现在做到哪了"。

- 当前任务：TASK-20261111-05（修订自提点 DDL 审核稿并核实测试证据）
- 进行到的步骤：已修订 docs/ddl/20261111-pickup.sql（移除已迁移的 addr_type/pickup_point，仅保留本次新增对象；回滚标注为破坏性示例；测试依据标注未核实覆盖范围；备份命令改为 Windows 环境且移除明文密码）
- 最新提交号：f99e825（规范口径统一）
- 下一步：等用户审核 docs/ddl/20261111-pickup.sql 后确认执行 DDL
- 遗留：lib/pickup.php.bak、scripts/migrate.php.bak 已于 2026-11-15 删除（实测确认为修复前带 bug 旧版，零引用）；scripts/verify_pickup_history.php 为只读验证脚本无需入库；自提点相关结构已于 2026-11-14 以 information_schema 只读查询核验存在（库 my_web_db，核验范围仅限表/列/索引/外键的存在性，不含迁移执行记录、不含数据完整性）：pickup_points(10列)、order_pickups(12列)、uk_token、idx_status、uk_order、idx_point_status、fk_op_order、fk_op_point
- 证据核实状态：测试库名 shop_test_20261111_221053_37290f 已确认为隔离测试库；506 断言通过已确认；pickup_points 和 order_pickups 两表的建表与约束覆盖已于 2026-11-14 核实，见遗留说明
