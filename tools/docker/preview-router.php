<?php
/**
 * 预览路由器（PHP 内置服务器用）：
 * - 命中真实文件（admin/login.php、静态资源等）→ 交回内置服务器（其会 chdir 到脚本目录，
 *   使 admin 内部的相对 include 正常工作）
 * - 命中目录（/admin/）→ 执行该目录的 index.php
 * - 其余路径 → 前端 index.php（PATH_INFO 路由）
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = $_SERVER['DOCUMENT_ROOT'] . $path;

if ($path !== '/' && is_file($file)) {
    return false;
}

if ($path !== '/' && is_dir($file) && is_file($file . '/index.php')) {
    chdir($file);
    require $file . '/index.php';
    return;
}

chdir($_SERVER['DOCUMENT_ROOT']);
$_SERVER['PATH_INFO'] = $path;
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
