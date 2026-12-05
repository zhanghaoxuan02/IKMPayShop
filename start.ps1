<#
.SYNOPSIS
    IKMPayShop 本地启动脚本（Windows / PowerShell 7+）
.DESCRIPTION
    自动生成项目专用 php.ini（启用 pdo_sqlite 等扩展，不改动你的全局 php.ini），
    然后用 PHP 内置服务器启动 public/ 目录。
.EXAMPLE
    .\start.ps1
    .\start.ps1 -Port 9000
#>
param(
    [int]$Port = 8080,
    [string]$BindHost = '127.0.0.1'
)

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$php  = (Get-Command php -ErrorAction Stop).Source
$extDir = Join-Path (Split-Path -Parent $php) 'ext'
$iniPath = Join-Path $root 'php.ini'

# 生成项目专用 php.ini（仅本项目使用，避免污染全局配置）
$ini = @"
; ==========================================================
; IKMPayShop 项目专用 PHP 配置（由 start.ps1 自动生成，可随时删除）
; ==========================================================
extension_dir = "$($extDir -replace '\\', '/')"
extension=curl
extension=mbstring
extension=openssl
extension=fileinfo
extension=pdo_sqlite
extension=sqlite3
date.timezone = Asia/Shanghai
upload_max_filesize = 8M
post_max_size = 8M
"@
Set-Content -LiteralPath $iniPath -Value $ini -Encoding utf8NoBOM

Write-Host ""
Write-Host "  IKMPayShop 已启动" -ForegroundColor Green
Write-Host "  前台商城 : http://$BindHost`:$Port/" -ForegroundColor Cyan
Write-Host "  管理后台 : http://$BindHost`:$Port/admin/  (默认账号 admin / admin123)" -ForegroundColor Cyan
Write-Host "  按 Ctrl+C 停止服务" -ForegroundColor DarkGray
Write-Host ""

& $php -c $iniPath -S "$BindHost`:$Port" -t (Join-Path $root 'public')
