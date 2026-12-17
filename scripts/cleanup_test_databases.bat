@echo off
chcp 65001 >nul
rem 历史测试库自动清理：保留 30 天，仅在「未被连接使用」时删除
rem 由 Windows 计划任务「Huimeng-CleanTestDB」每天 03:30 调用，也可手工双击运行
setlocal
set "PROJECT_DIR=%~dp0.."
set "PHP_EXE=E:\e2\phpstudy\phpstudy_pro\Extensions\php\php7.3.4nts\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php"

"%PHP_EXE%" "%PROJECT_DIR%\scripts\cleanup_test_databases.php" --days=30 --execute
endlocal
