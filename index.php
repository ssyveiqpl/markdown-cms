<?php
// index.php - 完整升级版 Markdown CMS（带登录验证 + 可视化编辑器 + 字体主题切换 + 导入导出）

// 启动会话
session_start();

// ===== 登录配置 =====
define('ADMIN_USER', '   ');
define('ADMIN_PASS_HASH', '   '); // md5('      ')

// ===== 登录验证函数 =====
function isLoggedIn() {
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('HTTP/1.1 401 Unauthorized');
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => '请先登录', 'requireLogin' => true]);
        exit;
    }
}

// 处理登录请求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    
    if ($username === ADMIN_USER && md5($password) === ADMIN_PASS_HASH) {
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_user'] = $username;
        echo json_encode(['success' => true, 'message' => '登录成功']);
    } else {
        echo json_encode(['success' => false, 'message' => '用户名或密码错误']);
    }
    exit;
}

// 处理登出请求
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header('Location: ?');
    exit;
}

// ===== 获取当前文档 =====
$docFile = isset($_GET['doc']) ? $_GET['doc'] : '关于作者.md';
$docFile = basename($docFile);
if (!preg_match('/^[a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]+\.md$/u', $docFile)) {
    $docFile = '关于作者.md';
}

$mdDir = __DIR__ . '/md/';
if (!is_dir($mdDir)) {
    mkdir($mdDir, 0755, true);
}

// ===== 标签存储 =====
$tagsFile = $mdDir . '.tags.json';
$tagsData = file_exists($tagsFile) ? json_decode(file_get_contents($tagsFile), true) : [];
if (!is_array($tagsData)) $tagsData = [];

// ===== 最近编辑记录 =====
$recentFile = $mdDir . '.recent.json';
$recentData = file_exists($recentFile) ? json_decode(file_get_contents($recentFile), true) : [];
if (!is_array($recentData)) $recentData = [];

// 记录当前访问
$recentData = array_filter($recentData, function($f) use ($docFile) { return $f !== $docFile; });
array_unshift($recentData, $docFile);
$recentData = array_slice(array_unique($recentData), 0, 10);
file_put_contents($recentFile, json_encode($recentData));

// ===== 获取所有文档 =====
function getMdFiles($dir, $prefix = '') {
    $result = [];
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === '.tags.json' || $item === '.recent.json' || $item === '.images' || $item === '.versions' || $item === '.image_list.json') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            $result = array_merge($result, getMdFiles($path, $prefix . $item . '/'));
        } elseif (pathinfo($item, PATHINFO_EXTENSION) === 'md' && $item !== '.keep') {
            $result[] = $prefix . $item;
        }
    }
    return $result;
}

$allFiles = getMdFiles($mdDir);
$docList = $allFiles;
sort($docList);

// 构建目录树
function buildTree($files) {
    $tree = [];
    foreach ($files as $file) {
        $parts = explode('/', $file);
        $current = &$tree;
        foreach ($parts as $i => $part) {
            if ($i === count($parts) - 1) {
                if (!isset($current['_files'])) $current['_files'] = [];
                if (!in_array($part, $current['_files'])) {
                    $current['_files'][] = $part;
                }
            } else {
                if (!isset($current[$part]) || !is_array($current[$part])) {
                    $current[$part] = [];
                }
                $current = &$current[$part];
            }
        }
    }
    foreach ($tree as &$value) {
        if (isset($value['_files'])) {
            sort($value['_files']);
        }
    }
    return $tree;
}

$docTree = buildTree($docList);

if (empty($docList)) {
    $defaultContent = '# 公司介绍' . "\n\n" . '欢迎使用Markdown CMS系统。';
    file_put_contents($mdDir . '公司介绍.md', $defaultContent);
    $docList = ['公司介绍.md'];
    $docTree = buildTree($docList);
}

// 查找当前文件
$currentPath = '';
foreach ($docList as $file) {
    if (basename($file) === $docFile) {
        $currentPath = $file;
        break;
    }
}
if (empty($currentPath)) {
    $currentPath = $docList[0];
    $docFile = basename($currentPath);
}

$currentFile = $mdDir . $currentPath;
$content = file_exists($currentFile) ? file_get_contents($currentFile) : '# 文档不存在';
$title = pathinfo($docFile, PATHINFO_FILENAME);
$filemtime = file_exists($currentFile) ? filemtime($currentFile) : time();
$updateTime = date('Y-m-d H:i:s', $filemtime);
$fileSize = file_exists($currentFile) ? number_format(filesize($currentFile) / 1024, 1) . ' KB' : '0 KB';

// ===== 获取文档标签 =====
$docTags = isset($tagsData[$docFile]) ? $tagsData[$docFile] : [];
$allTags = [];
foreach ($tagsData as $tags) {
    foreach ($tags as $tag) {
        if (!in_array($tag, $allTags)) $allTags[] = $tag;
    }
}
sort($allTags);

// Parsedown 解析
if (file_exists(__DIR__ . '/Parsedown.php')) {
    require_once __DIR__ . '/Parsedown.php';
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    $htmlContent = $parsedown->text($content);
} else {
    $htmlContent = nl2br(htmlspecialchars($content));
}

// 提取 TOC
preg_match_all('/<h[2-3][^>]*>(.*?)<\/h[2-3]>/', $htmlContent, $tocMatches);
$tocItems = $tocMatches[1] ?? [];

$wordCount = mb_strlen(strip_tags($content));
$currentDir = dirname($currentPath);
$currentDirDisplay = $currentDir === '.' ? '根目录' : $currentDir;

// 检查当前文档在哪个分类下（用于自动展开）
$currentFolder = '';

function checkFolder($tree, $target) {
    foreach ($tree as $key => $value) {
        if ($key === '_files') continue;
        
        if (isset($value['_files']) && in_array($target, $value['_files'])) {
            return $key;
        }
        
        if (is_array($value)) {
            $result = checkFolder($value, $target);
            if ($result !== false) return $result;
        }
    }
    return false;
}

foreach ($docTree as $key => $value) {
    if ($key === '_files') continue;
    
    if (isset($value['_files']) && in_array($docFile, $value['_files'])) {
        $currentFolder = $key;
        break;
    }
    
    $found = checkFolder($value, $docFile);
    if ($found !== false) {
        $currentFolder = $found;
        break;
    }
}

$isLoggedIn = isLoggedIn();

?>
<!DOCTYPE html>
<html lang="zh-cn" data-theme="light" data-font-size="medium">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?= htmlspecialchars($title) ?> · Markdown CMS</title>
    <meta name="description" content="<?= htmlspecialchars(mb_substr(strip_tags($content), 0, 150)) ?>" />
    <base href="./" />
    
    <!-- highlight.js -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github-dark.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/php.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/javascript.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/python.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/bash.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/sql.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/json.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/xml.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/languages/css.min.js"></script>
    
    <!-- Font Awesome 6 -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- EasyMDE Markdown Editor -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/easymde/dist/easymde.min.css">
    <script src="https://cdn.jsdelivr.net/npm/easymde/dist/easymde.min.js"></script>
    
    <style>
        :root {
            --ifm-color-primary: #4E74DF;
            --ifm-color-primary-dark: #2d5bd1;
            --ifm-color-primary-darker: #2a54c5;
            --ifm-color-primary-darkest: #2245a2;
            --ifm-color-primary-light: #6b8ae5;
            --ifm-color-primary-lighter: #7896e8;
            --ifm-color-primary-lightest: #a3b9f0;
            
            --font-size-base: 16px;
            --font-size-heading1: 2.2rem;
            --font-size-heading2: 1.6rem;
            --font-size-heading3: 1.25rem;
            
            --ifm-background-color: #f5f7fa;
            --ifm-navbar-background-color: rgba(255,255,255,0.95);
            --ifm-navbar-shadow: 0 1px 2px 0 rgba(0,0,0,0.05);
            --ifm-font-color-base: #1e1e2a;
            --ifm-font-family-base: -apple-system, BlinkMacSystemFont, 'SF Pro Display', 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'PingFang SC', 'Microsoft YaHei', 'Noto Sans SC', sans-serif;
            --border-color: #eaeef2;
            --card-bg: #ffffff;
            --code-bg: #eaeef2;
            --text-secondary: #57606a;
            --text-muted: #8b949e;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.04);
            --shadow-md: 0 4px 20px rgba(0,0,0,0.06);
            --radius-md: 10px;
            --radius-lg: 16px;
            --transition: 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            --tag-color: #4E74DF;
            --tag-bg: rgba(78,116,223,0.12);
            --drag-over-bg: rgba(78,116,223,0.08);
        }

        [data-theme="dark"] {
            --ifm-background-color: #0d1117;
            --ifm-navbar-background-color: rgba(13, 17, 23, 0.92);
            --ifm-font-color-base: #e6edf3;
            --ifm-navbar-shadow: 0 1px 2px 0 rgba(0,0,0,0.4);
            --border-color: #30363d;
            --card-bg: #161b22;
            --code-bg: #1c2333;
            --text-secondary: #8b949e;
            --text-muted: #6e7681;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.3);
            --shadow-md: 0 4px 20px rgba(0,0,0,0.4);
            --tag-bg: rgba(78,116,223,0.2);
            --drag-over-bg: rgba(78,116,223,0.15);
        }

        [data-theme="sepia"] {
            --ifm-background-color: #fbf3e8;
            --ifm-navbar-background-color: rgba(251, 243, 232, 0.95);
            --ifm-font-color-base: #5b4637;
            --ifm-navbar-shadow: 0 1px 2px 0 rgba(0,0,0,0.05);
            --border-color: #e8ddd0;
            --card-bg: #fdf6ed;
            --code-bg: #e8ddd0;
            --text-secondary: #7a654f;
            --text-muted: #a8927e;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.04);
            --shadow-md: 0 4px 20px rgba(0,0,0,0.06);
            --tag-bg: rgba(78,116,223,0.12);
            --drag-over-bg: rgba(78,116,223,0.08);
        }

        [data-font-size="small"] {
            --font-size-base: 14px;
            --font-size-heading1: 1.6rem;
            --font-size-heading2: 1.2rem;
            --font-size-heading3: 1rem;
        }
        [data-font-size="medium"] {
            --font-size-base: 16px;
            --font-size-heading1: 2.2rem;
            --font-size-heading2: 1.6rem;
            --font-size-heading3: 1.25rem;
        }
        [data-font-size="large"] {
            --font-size-base: 18px;
            --font-size-heading1: 2.8rem;
            --font-size-heading2: 2.0rem;
            --font-size-heading3: 1.5rem;
        }
        [data-font-size="xlarge"] {
            --font-size-base: 20px;
            --font-size-heading1: 3.2rem;
            --font-size-heading2: 2.4rem;
            --font-size-heading3: 1.8rem;
        }

        html { font-size: var(--font-size-base); }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }
        body {
            font-family: var(--ifm-font-family-base);
            color: var(--ifm-font-color-base);
            background: var(--ifm-background-color);
            line-height: 1.7;
            padding-top: 60px;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            transition: background var(--transition), color var(--transition), font-size 0.2s ease;
        }

        ::-webkit-scrollbar { width: 5px; height: 5px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: var(--text-muted); border-radius: 10px; }
        ::-webkit-scrollbar-thumb:hover { background: var(--text-secondary); }

        /* ===== 导航 ===== */
        .navbar {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            z-index: 100;
            background: var(--ifm-navbar-background-color);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border-color);
            padding: 0 24px;
            height: 60px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: var(--ifm-navbar-shadow);
            transition: background var(--transition), border-color var(--transition);
        }
        .navbar__brand {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 600;
            font-size: 1.05rem;
            color: var(--ifm-font-color-base);
            text-decoration: none;
            transition: color var(--transition);
        }
        .navbar__brand svg {
            width: 28px;
            height: 28px;
            fill: none;
            stroke: var(--ifm-font-color-base);
            stroke-width: 2;
            transition: stroke var(--transition);
        }
        .navbar__toggle {
            display: none;
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: var(--ifm-font-color-base);
            padding: 4px 8px;
            transition: color var(--transition);
        }
        .navbar__items--right {
            display: flex;
            align-items: center;
            gap: 4px;
            flex-wrap: wrap;
        }
        .navbar__search {
            padding: 6px 14px;
            border: 1px solid var(--border-color);
            border-radius: 20px;
            font-size: 0.85rem;
            background: var(--card-bg);
            color: var(--ifm-font-color-base);
            outline: none;
            width: 160px;
            transition: all var(--transition);
        }
        .navbar__search:focus {
            border-color: var(--ifm-color-primary);
            width: 200px;
            box-shadow: 0 0 0 3px rgba(78,116,223,0.12);
        }
        .navbar__search::placeholder {
            color: var(--text-muted);
        }
        .navbar__search.highlight {
            border-color: var(--ifm-color-primary);
            box-shadow: 0 0 0 3px rgba(78,116,223,0.2);
        }

        .nav-btn {
            background: none;
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 5px 12px;
            font-size: 0.78rem;
            color: var(--text-secondary);
            cursor: pointer;
            transition: all var(--transition);
            background: var(--card-bg);
            line-height: 1.5;
            white-space: nowrap;
        }
        .nav-btn:hover {
            background: var(--ifm-color-primary);
            border-color: var(--ifm-color-primary);
            color: white;
        }
        .nav-btn-icon {
            background: none;
            border: 1px solid var(--border-color);
            border-radius: 50%;
            width: 34px;
            height: 34px;
            font-size: 1rem;
            cursor: pointer;
            transition: all var(--transition);
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--card-bg);
            color: var(--text-secondary);
        }
        .nav-btn-icon:hover {
            background: var(--ifm-color-primary);
            border-color: var(--ifm-color-primary);
            color: white;
        }
        .nav-btn-icon.active {
            background: var(--ifm-color-primary);
            border-color: var(--ifm-color-primary);
            color: white;
        }

        /* 字体大小下拉菜单 */
        .font-size-dropdown {
            position: relative;
            display: inline-block;
        }
        .font-size-dropdown .dropdown-menu {
            display: none;
            position: absolute;
            top: 100%;
            right: 0;
            margin-top: 4px;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-md);
            min-width: 120px;
            z-index: 10;
            padding: 4px 0;
            overflow: hidden;
        }
        .font-size-dropdown .dropdown-menu.open {
            display: block;
        }
        .font-size-dropdown .dropdown-item {
            display: block;
            width: 100%;
            padding: 6px 16px;
            border: none;
            background: none;
            color: var(--text-secondary);
            font-size: 0.85rem;
            text-align: left;
            cursor: pointer;
            transition: 0.15s;
            font-family: inherit;
        }
        .font-size-dropdown .dropdown-item:hover {
            background: var(--border-color);
            color: var(--ifm-font-color-base);
        }
        .font-size-dropdown .dropdown-item.active {
            background: var(--ifm-color-primary);
            color: white;
        }

        /* ===== 登录模态框 ===== */
        .login-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 9999;
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
        }
        .login-overlay.active {
            display: flex;
        }
        .login-modal {
            background: var(--card-bg);
            border-radius: var(--radius-lg);
            padding: 40px 36px 32px;
            max-width: 380px;
            width: 90%;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            border: 1px solid var(--border-color);
            animation: loginFadeIn 0.3s ease;
        }
        @keyframes loginFadeIn {
            from { opacity: 0; transform: scale(0.95) translateY(-20px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        .login-modal .login-icon {
            text-align: center;
            font-size: 3rem;
            margin-bottom: 12px;
        }
        .login-modal h2 {
            text-align: center;
            font-size: 1.4rem;
            font-weight: 600;
            color: var(--ifm-font-color-base);
            margin-bottom: 4px;
        }
        .login-modal .login-sub {
            text-align: center;
            color: var(--text-muted);
            font-size: 0.85rem;
            margin-bottom: 20px;
        }
        .login-modal .form-group {
            margin-bottom: 14px;
        }
        .login-modal .form-group label {
            display: block;
            font-size: 0.8rem;
            font-weight: 500;
            color: var(--text-secondary);
            margin-bottom: 4px;
        }
        .login-modal .form-group input {
            width: 100%;
            padding: 10px 14px;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            font-size: 0.95rem;
            background: var(--ifm-background-color);
            color: var(--ifm-font-color-base);
            outline: none;
            transition: border-color var(--transition);
            font-family: inherit;
        }
        .login-modal .form-group input:focus {
            border-color: var(--ifm-color-primary);
            box-shadow: 0 0 0 3px rgba(78,116,223,0.15);
        }
        .login-modal .login-error {
            color: #dc3545;
            font-size: 0.82rem;
            text-align: center;
            margin-top: 8px;
            min-height: 22px;
        }
        .login-modal .login-btn {
            width: 100%;
            padding: 10px;
            border: none;
            border-radius: 8px;
            background: var(--ifm-color-primary);
            color: white;
            font-size: 1rem;
            font-weight: 500;
            cursor: pointer;
            transition: background var(--transition);
            font-family: inherit;
        }
        .login-modal .login-btn:hover {
            background: var(--ifm-color-primary-dark);
        }
        .login-modal .login-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }
        .login-modal .login-close {
            position: absolute;
            top: 12px;
            right: 16px;
            background: none;
            border: none;
            font-size: 1.5rem;
            color: var(--text-muted);
            cursor: pointer;
            transition: color var(--transition);
        }
        .login-modal .login-close:hover {
            color: var(--ifm-font-color-base);
        }
        .login-modal {
            position: relative;
        }

        /* ===== 主布局 ===== */
        .main-wrapper {
            max-width: 1300px;
            margin: 0 auto;
            display: flex;
            gap: 0;
            padding: 0 24px 40px;
        }

        /* ===== 侧边栏 ===== */
        .docSidebarContainer {
            flex: 0 0 280px;
            padding: 24px 12px 20px 0;
            position: sticky;
            top: 76px;
            height: calc(100vh - 76px);
            overflow-y: auto;
            border-right: 1px solid var(--border-color);
            transition: border-color var(--transition);
        }
        .docSidebarContainer::-webkit-scrollbar { width: 3px; }
        .docSidebarContainer::-webkit-scrollbar-thumb { background: var(--text-muted); border-radius: 10px; }

        /* ===== 侧边栏分区 ===== */
        .sidebar-section {
            margin-bottom: 16px;
        }
        .sidebar-section-title {
            font-size: 0.65rem;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
            font-weight: 600;
            padding: 0 12px 6px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        /* ===== 目录树 ===== */
        .menu__list {
            list-style: none;
            padding-left: 0;
        }
        .menu__list-item { margin-bottom: 1px; }
        .menu__link {
            display: block;
            padding: 5px 12px;
            border-radius: 6px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.88rem;
            font-weight: 450;
            transition: all 0.12s;
            cursor: pointer;
            position: relative;
        }
        .menu__link:hover {
            background: var(--border-color);
            color: var(--ifm-font-color-base);
        }
        .menu__link--active {
            background: var(--ifm-color-primary);
            color: white;
            font-weight: 500;
        }
        .menu__link--active:hover {
            background: var(--ifm-color-primary-dark);
            color: white;
        }
        .menu__link .file-icon { margin-right: 4px; opacity: 0.6; }
        .menu__link .tag-badge {
            float: right;
            font-size: 0.6rem;
            color: var(--text-muted);
            background: var(--border-color);
            padding: 0 6px;
            border-radius: 4px;
            line-height: 16px;
            margin-top: 2px;
        }
        .menu__link--active .tag-badge {
            background: rgba(255,255,255,0.2);
            color: rgba(255,255,255,0.7);
        }
        .menu__link.locked {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* 搜索结果高亮 */
        .menu__link .highlight-match {
            background: #ffd700;
            color: #1f2328;
            padding: 0 2px;
            border-radius: 2px;
        }
        [data-theme="dark"] .menu__link .highlight-match {
            background: #f0e68c;
            color: #1f2328;
        }

        .menu__folder {
            display: flex;
            align-items: center;
            padding: 5px 12px;
            border-radius: 6px;
            color: var(--text-secondary);
            font-size: 0.85rem;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.12s;
            user-select: none;
            gap: 6px;
        }
        .menu__folder:hover {
            background: var(--border-color);
            color: var(--ifm-font-color-base);
        }
        .menu__folder .arrow {
            display: inline-block;
            transition: transform 0.2s;
            font-size: 0.7rem;
            width: 16px;
        }
        .menu__folder .arrow.open { transform: rotate(90deg); }
        .menu__folder .folder-icon { font-size: 0.85rem; }
        .menu__folder .folder-name { flex: 1; }
        .menu__folder .folder-count {
            font-size: 0.65rem;
            color: var(--text-muted);
            background: var(--border-color);
            padding: 0 8px;
            border-radius: 10px;
            line-height: 18px;
        }
        .menu__children {
            padding-left: 16px;
            overflow: hidden;
            max-height: 0;
            transition: max-height 0.3s ease;
        }
        .menu__children.open { max-height: 2000px; }

        /* 拖拽样式 */
        .menu__link.dragging {
            opacity: 0.4;
            transform: scale(0.95);
        }
        .menu__link.drag-over {
            background: var(--drag-over-bg);
            border: 2px dashed var(--ifm-color-primary);
        }
        .menu__folder.drag-over {
            background: var(--drag-over-bg);
            border: 2px dashed var(--ifm-color-primary);
            border-radius: 6px;
        }

        /* ===== 最近编辑 ===== */
        .recent-list {
            list-style: none;
            padding: 0 4px;
        }
        .recent-list li { margin-bottom: 1px; }
        .recent-list a {
            display: block;
            padding: 4px 10px;
            border-radius: 6px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.82rem;
            transition: 0.12s;
            cursor: pointer;
        }
        .recent-list a:hover {
            background: var(--border-color);
            color: var(--ifm-font-color-base);
        }
        .recent-list a .recent-time {
            float: right;
            font-size: 0.65rem;
            color: var(--text-muted);
        }

        /* ===== 标签云 ===== */
        .tag-cloud {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            padding: 0 8px;
        }
        .tag-cloud .tag-item {
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
            background: var(--tag-bg);
            color: var(--ifm-color-primary);
            cursor: pointer;
            transition: 0.15s;
            border: none;
            font-family: inherit;
        }
        .tag-cloud .tag-item:hover {
            background: var(--ifm-color-primary);
            color: white;
            transform: scale(1.05);
        }
        .tag-cloud .tag-item.active {
            background: var(--ifm-color-primary);
            color: white;
        }
        .tag-cloud .tag-item .tag-count {
            opacity: 0.6;
            font-size: 0.6rem;
            margin-left: 2px;
        }

        /* ===== 主内容 ===== */
        .docMainContainer {
            flex: 1;
            min-width: 0;
            padding: 24px 40px 60px;
            max-width: 820px;
        }

        /* ===== 面包屑 ===== */
        .breadcrumbs {
            font-size: 0.82rem;
            color: var(--text-muted);
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 6px;
            list-style: none;
            flex-wrap: wrap;
        }
        .breadcrumbs__link {
            color: var(--text-secondary);
            text-decoration: none;
            transition: color var(--transition);
        }
        .breadcrumbs__link:hover { color: var(--ifm-color-primary); }
        .breadcrumbs__item--active .breadcrumbs__link {
            color: var(--ifm-font-color-base);
            font-weight: 500;
        }
        .breadcrumbHomeIcon { width: 18px; height: 18px; display: block; }

        /* ===== 文档头部 ===== */
        .doc-header {
            margin-bottom: 24px;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 16px;
            transition: border-color var(--transition);
        }
        .doc-header h1 {
            font-size: var(--font-size-heading1, 2.4rem);
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--ifm-font-color-base);
            line-height: 1.2;
            transition: color var(--transition), font-size 0.2s ease;
        }
        .doc-meta {
            margin-top: 8px;
            font-size: 0.82rem;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
        }
        .doc-meta .tag {
            background: var(--border-color);
            padding: 2px 12px;
            border-radius: 20px;
            font-size: 0.72rem;
            color: var(--text-secondary);
            transition: background var(--transition), color var(--transition);
        }
        .doc-meta .separator { color: var(--border-color); }
        .doc-meta .doc-tag {
            background: var(--tag-bg);
            color: var(--ifm-color-primary);
            padding: 1px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
        }

        /* ===== Markdown ===== */
        .markdown {
            font-size: 1rem;
            color: var(--ifm-font-color-base);
            transition: color var(--transition);
        }
        .markdown h1 {
            font-size: var(--font-size-heading1, 2.2rem);
            font-weight: 700;
            margin: 2rem 0 0.8rem;
            padding-bottom: 10px;
            border-bottom: 2px solid var(--border-color);
            letter-spacing: -0.02em;
            line-height: 1.25;
            transition: border-color var(--transition), font-size 0.2s ease;
        }
        .markdown h2 {
            font-size: var(--font-size-heading2, 1.6rem);
            font-weight: 600;
            margin: 1.8rem 0 0.6rem;
            padding-bottom: 8px;
            border-bottom: 1px solid var(--border-color);
            letter-spacing: -0.01em;
            line-height: 1.3;
            transition: border-color var(--transition), font-size 0.2s ease;
        }
        .markdown h3 {
            font-size: var(--font-size-heading3, 1.25rem);
            font-weight: 600;
            margin: 1.4rem 0 0.4rem;
            color: var(--ifm-font-color-base);
            line-height: 1.4;
            transition: font-size 0.2s ease;
        }
        .markdown p {
            margin: 0.8rem 0;
            line-height: 1.8;
            color: var(--ifm-font-color-base);
        }
        .markdown a {
            color: var(--ifm-color-primary);
            text-decoration: none;
            transition: color var(--transition);
        }
        .markdown a:hover { text-decoration: underline; }
        .markdown code {
            background: var(--code-bg);
            padding: 0.15rem 0.5rem;
            border-radius: 4px;
            font-size: 0.88em;
            color: #d73a49;
            font-family: 'JetBrains Mono', 'SF Mono', 'Fira Code', monospace;
            transition: background var(--transition);
        }
        [data-theme="dark"] .markdown code { color: #f0888e; }
        .markdown pre {
            background: #1f2328;
            padding: 1.2rem 1.5rem;
            border-radius: var(--radius-md);
            overflow: auto;
            margin: 1.2rem 0;
            font-size: 0.88rem;
            line-height: 1.6;
        }
        [data-theme="dark"] .markdown pre { background: #0d1117; }
        .markdown pre code {
            background: transparent;
            color: #f0f6fc;
            padding: 0;
            font-size: inherit;
            font-family: 'JetBrains Mono', 'SF Mono', 'Fira Code', monospace;
        }
        .markdown img {
            max-width: 100%;
            border-radius: var(--radius-md);
            margin: 1rem 0;
            box-shadow: var(--shadow-md);
            cursor: zoom-in;
            border: 1px solid var(--border-color);
            transition: all var(--transition);
        }
        .markdown img:hover {
            transform: scale(1.005);
            box-shadow: 0 8px 30px rgba(0,0,0,0.1);
        }
        .markdown blockquote {
            border-left: 4px solid var(--ifm-color-primary);
            background: var(--border-color);
            padding: 0.6rem 1.4rem;
            border-radius: 0 var(--radius-md) var(--radius-md) 0;
            margin: 0.8rem 0;
            color: var(--ifm-font-color-base);
            transition: background var(--transition);
        }
        .markdown blockquote p { margin: 0.3rem 0; }
        .markdown ul, .markdown ol { padding-left: 1.8rem; margin: 0.5rem 0; }
        .markdown li {
            margin: 0.25rem 0;
            padding-left: 0.2rem;
        }
        .markdown li::marker { color: var(--ifm-color-primary); }
        .markdown table {
            border-collapse: collapse;
            width: 100%;
            margin: 1.2rem 0;
            font-size: 0.92rem;
            border-radius: var(--radius-md);
            overflow: hidden;
            box-shadow: var(--shadow-sm);
        }
        .markdown th, .markdown td {
            border: 1px solid var(--border-color);
            padding: 10px 16px;
            text-align: left;
            transition: border-color var(--transition);
        }
        .markdown th {
            background: var(--border-color);
            font-weight: 600;
            color: var(--ifm-font-color-base);
        }
        .markdown tr:nth-child(even) { background: var(--border-color); }
        [data-theme="dark"] .markdown tr:nth-child(even) {
            background: rgba(255,255,255,0.03);
        }
        .markdown hr {
            border: none;
            border-top: 2px solid var(--border-color);
            margin: 2.2rem 0;
            transition: border-color var(--transition);
        }
        .markdown .task-list-item {
            list-style: none;
            padding-left: 0;
        }
        .markdown .task-list-item input[type="checkbox"] {
            margin-right: 8px;
            accent-color: var(--ifm-color-primary);
        }

        /* ===== 右侧目录 ===== */
        .tableOfContents {
            flex: 0 0 200px;
            padding: 24px 0 20px 20px;
            position: sticky;
            top: 76px;
            height: calc(100vh - 76px);
            overflow-y: auto;
            align-self: flex-start;
        }
        .tableOfContents::-webkit-scrollbar { width: 3px; }
        .tableOfContents::-webkit-scrollbar-thumb { background: var(--text-muted); border-radius: 10px; }

        .toc-title {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: var(--text-muted);
            font-weight: 600;
            margin-bottom: 10px;
        }
        .table-of-contents {
            list-style: none;
            font-size: 0.85rem;
        }
        .table-of-contents li { margin-bottom: 2px; }
        .table-of-contents a {
            display: block;
            padding: 4px 10px;
            color: var(--text-secondary);
            text-decoration: none;
            border-radius: 4px;
            transition: all 0.12s;
            cursor: pointer;
            line-height: 1.4;
            border-left: 2px solid transparent;
        }
        .table-of-contents a:hover {
            color: var(--ifm-font-color-base);
            background: var(--border-color);
            border-left-color: var(--ifm-color-primary);
        }
        .table-of-contents a.toc-h3 {
            padding-left: 26px;
            font-size: 0.82rem;
        }

        /* ===== 编辑区 ===== */
        .edit-section {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid var(--border-color);
            transition: border-color var(--transition);
        }
        .edit-section .btn-group {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .edit-section .btn {
            padding: 6px 16px;
            border-radius: 20px;
            border: 1px solid var(--border-color);
            background: var(--card-bg);
            font-size: 0.82rem;
            color: var(--text-secondary);
            cursor: pointer;
            transition: all var(--transition);
            text-decoration: none;
            font-family: inherit;
            line-height: 1.5;
        }
        .edit-section .btn:hover:not(:disabled) {
            background: var(--border-color);
            border-color: var(--text-muted);
        }
        .edit-section .btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        .edit-section .btn-primary {
            background: var(--ifm-color-primary);
            border-color: var(--ifm-color-primary);
            color: white;
        }
        .edit-section .btn-primary:hover:not(:disabled) {
            background: var(--ifm-color-primary-dark);
            border-color: var(--ifm-color-primary-dark);
        }
        .edit-section .btn-success {
            background: #1f2328;
            border-color: #1f2328;
            color: white;
        }
        .edit-section .btn-success:hover:not(:disabled) {
            background: #2d3338;
            border-color: #2d3338;
        }
        .edit-section .btn-danger {
            background: #dc3545;
            border-color: #dc3545;
            color: white;
        }
        .edit-section .btn-danger:hover:not(:disabled) {
            background: #c82333;
            border-color: #c82333;
        }

        /* ===== 编辑器面板 ===== */
        .editor-panel {
            display: none;
            margin-top: 14px;
            padding: 16px;
            background: var(--card-bg);
            border-radius: var(--radius-md);
            border: 1px solid var(--border-color);
            transition: all var(--transition);
        }
        .editor-panel.open { display: block; }
        .editor-panel input {
            width: 100%;
            padding: 10px 14px;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            font-size: 0.95rem;
            margin-bottom: 10px;
            font-weight: 500;
            outline: none;
            background: var(--ifm-background-color);
            color: var(--ifm-font-color-base);
            transition: all var(--transition);
            font-family: inherit;
        }
        .editor-panel input:focus { border-color: var(--ifm-color-primary); }
        .editor-panel textarea {
            width: 100%;
            min-height: 200px;
            padding: 14px;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            font-family: 'JetBrains Mono', 'SF Mono', monospace;
            font-size: 0.85rem;
            resize: vertical;
            outline: none;
            background: var(--ifm-background-color);
            color: var(--ifm-font-color-base);
            transition: all var(--transition);
            line-height: 1.6;
        }
        .editor-panel textarea:focus { border-color: var(--ifm-color-primary); }
        .editor-panel .editor-actions {
            display: flex;
            gap: 10px;
            margin-top: 12px;
            flex-wrap: wrap;
        }
        .status-msg {
            font-size: 0.82rem;
            color: var(--text-muted);
            margin-top: 8px;
            transition: color var(--transition);
        }
        .status-msg.success { color: #1a7f37; }
        .status-msg.error { color: #dc3545; }
        [data-theme="dark"] .status-msg.success { color: #3fb950; }

        /* 文件导入区域 */
        .import-area {
            border: 2px dashed var(--border-color);
            border-radius: var(--radius-md);
            padding: 20px;
            text-align: center;
            color: var(--text-muted);
            transition: all var(--transition);
            cursor: pointer;
            margin-bottom: 10px;
        }
        .import-area:hover {
            border-color: var(--ifm-color-primary);
            background: var(--border-color);
        }
        .import-area.dragover {
            border-color: var(--ifm-color-primary);
            background: var(--tag-bg);
        }
        .import-area .fa {
            font-size: 2rem;
            display: block;
            margin-bottom: 8px;
        }
        .import-area input[type="file"] {
            display: none;
        }

        /* ===== 标签编辑器 ===== */
        .tag-editor {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding: 8px 0;
            align-items: center;
        }
        .tag-editor .tag-pill {
            background: var(--tag-bg);
            color: var(--ifm-color-primary);
            padding: 2px 10px 2px 14px;
            border-radius: 20px;
            font-size: 0.78rem;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .tag-editor .tag-pill .tag-remove {
            cursor: pointer;
            opacity: 0.5;
            font-size: 0.7rem;
            transition: 0.15s;
            background: none;
            border: none;
            color: inherit;
        }
        .tag-editor .tag-pill .tag-remove:hover { opacity: 1; }
        .tag-editor .tag-input {
            border: 1px dashed var(--border-color);
            border-radius: 20px;
            padding: 2px 12px;
            font-size: 0.78rem;
            background: transparent;
            color: var(--ifm-font-color-base);
            outline: none;
            width: 100px;
            transition: 0.2s;
        }
        .tag-editor .tag-input:focus {
            border-color: var(--ifm-color-primary);
            width: 140px;
        }
        .tag-editor .tag-input::placeholder {
            color: var(--text-muted);
            font-size: 0.7rem;
        }

        /* ===== EasyMDE 主题适配 ===== */
        .easymde-wrapper {
            border-radius: var(--radius-md);
            overflow: hidden;
            border: 1px solid var(--border-color);
            transition: border-color var(--transition);
            margin-top: 8px;
        }
        .easymde-wrapper:focus-within {
            border-color: var(--ifm-color-primary);
        }
        
        .easymde-wrapper .editor-toolbar {
            border: none !important;
            border-bottom: 1px solid var(--border-color) !important;
            background: var(--ifm-background-color) !important;
            border-radius: var(--radius-md) var(--radius-md) 0 0 !important;
            padding: 4px 6px !important;
            display: flex !important;
            flex-wrap: wrap !important;
            gap: 1px !important;
        }
        .easymde-wrapper .editor-toolbar button {
            color: var(--text-secondary) !important;
            background: transparent !important;
            border: 1px solid transparent !important;
            border-radius: 4px !important;
            padding: 4px 7px !important;
            font-size: 14px !important;
            opacity: 0.85 !important;
            transition: all 0.15s !important;
            margin: 0 !important;
            height: 30px !important;
            min-width: 30px !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
        }
        .easymde-wrapper .editor-toolbar button:hover {
            background: var(--border-color) !important;
            color: var(--ifm-font-color-base) !important;
            opacity: 1 !important;
            border-color: var(--border-color) !important;
        }
        .easymde-wrapper .editor-toolbar button.active {
            background: var(--ifm-color-primary) !important;
            color: #ffffff !important;
            opacity: 1 !important;
            border-color: var(--ifm-color-primary) !important;
        }
        .easymde-wrapper .editor-toolbar i.separator {
            border-left: 1px solid var(--border-color) !important;
            margin: 0 3px !important;
            display: inline-block !important;
            width: 0 !important;
            height: 22px !important;
            vertical-align: middle !important;
        }
        .easymde-wrapper .editor-toolbar .fa {
            color: inherit !important;
            font-size: 15px !important;
        }

        .easymde-wrapper .CodeMirror {
            background: var(--ifm-background-color) !important;
            color: var(--ifm-font-color-base) !important;
            font-family: 'JetBrains Mono', 'SF Mono', 'Fira Code', monospace !important;
            font-size: 0.85rem !important;
            min-height: 300px !important;
            border-radius: 0 0 var(--radius-md) var(--radius-md) !important;
        }
        .easymde-wrapper .CodeMirror-cursor {
            border-left-color: var(--ifm-font-color-base) !important;
        }
        .easymde-wrapper .CodeMirror-selected {
            background: rgba(78, 116, 223, 0.3) !important;
        }
        .easymde-wrapper .CodeMirror-gutters {
            background: var(--ifm-background-color) !important;
            border-right-color: var(--border-color) !important;
        }
        .easymde-wrapper .CodeMirror-linenumber {
            color: var(--text-muted) !important;
        }
        .easymde-wrapper .CodeMirror-scroll {
            min-height: 300px !important;
        }

        .easymde-wrapper .editor-preview {
            background: var(--card-bg) !important;
            color: var(--ifm-font-color-base) !important;
        }
        .easymde-wrapper .editor-preview-side {
            background: var(--card-bg) !important;
            color: var(--ifm-font-color-base) !important;
            border-left-color: var(--border-color) !important;
        }
        .easymde-wrapper .editor-preview-side p,
        .easymde-wrapper .editor-preview-side h1,
        .easymde-wrapper .editor-preview-side h2,
        .easymde-wrapper .editor-preview-side h3,
        .easymde-wrapper .editor-preview-side li {
            color: var(--ifm-font-color-base) !important;
        }
        .easymde-wrapper .editor-preview-side pre {
            background: var(--code-bg) !important;
        }
        .easymde-wrapper .editor-preview-side code {
            background: var(--code-bg) !important;
            color: var(--ifm-font-color-base) !important;
        }

        .easymde-wrapper .editor-statusbar {
            background: var(--ifm-background-color) !important;
            color: var(--text-muted) !important;
            border-top: 1px solid var(--border-color) !important;
            font-size: 0.72rem !important;
            padding: 4px 12px !important;
            border-radius: 0 0 var(--radius-md) var(--radius-md) !important;
        }

        [data-theme="dark"] .easymde-wrapper .CodeMirror {
            background: #0d1117 !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-toolbar {
            background: #161b22 !important;
            border-bottom-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-toolbar button {
            color: #8b949e !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-toolbar button:hover {
            background: #30363d !important;
            color: #e6edf3 !important;
            border-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-toolbar button.active {
            background: var(--ifm-color-primary) !important;
            color: #ffffff !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-toolbar i.separator {
            border-left-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-preview-side {
            background: #161b22 !important;
            border-left-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .editor-statusbar {
            background: #161b22 !important;
            border-top-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .CodeMirror-gutters {
            background: #0d1117 !important;
            border-right-color: #30363d !important;
        }
        [data-theme="dark"] .easymde-wrapper .CodeMirror-linenumber {
            color: #6e7681 !important;
        }

        [data-theme="sepia"] .easymde-wrapper .CodeMirror {
            background: #fbf3e8 !important;
        }
        [data-theme="sepia"] .easymde-wrapper .editor-toolbar {
            background: #fdf6ed !important;
            border-bottom-color: #e8ddd0 !important;
        }
        [data-theme="sepia"] .easymde-wrapper .editor-preview-side {
            background: #fdf6ed !important;
            border-left-color: #e8ddd0 !important;
        }
        [data-theme="sepia"] .easymde-wrapper .editor-statusbar {
            background: #fdf6ed !important;
            border-top-color: #e8ddd0 !important;
        }
        [data-theme="sepia"] .easymde-wrapper .CodeMirror-gutters {
            background: #fbf3e8 !important;
            border-right-color: #e8ddd0 !important;
        }

        .easymde-wrapper .CodeMirror-dropdown {
            background: var(--card-bg) !important;
            color: var(--ifm-font-color-base) !important;
            border-color: var(--border-color) !important;
        }
        .easymde-wrapper .CodeMirror-dropdown option {
            background: var(--card-bg) !important;
            color: var(--ifm-font-color-base) !important;
        }
        [data-theme="dark"] .easymde-wrapper .CodeMirror-dropdown {
            background: #161b22 !important;
            color: #e6edf3 !important;
        }
        [data-theme="dark"] .easymde-wrapper .CodeMirror-dropdown option {
            background: #161b22 !important;
            color: #e6edf3 !important;
        }

        /* ===== 键盘提示 ===== */
        .keyboard-hint {
            margin-top: 16px;
            font-size: 0.75rem;
            color: var(--text-muted);
            text-align: center;
            border-top: 1px solid var(--border-color);
            padding-top: 14px;
            transition: border-color var(--transition);
        }
        .keyboard-hint kbd {
            background: var(--border-color);
            padding: 1px 8px;
            border-radius: 4px;
            font-size: 0.7rem;
            font-family: inherit;
            color: var(--text-secondary);
        }

        /* ===== 图片放大 ===== */
        .img-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.85);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 999;
            opacity: 0;
            pointer-events: none;
            transition: 0.25s;
            backdrop-filter: blur(8px);
        }
        .img-overlay.active { opacity: 1; pointer-events: auto; }
        .img-overlay img {
            max-width: 90vw;
            max-height: 90vh;
            border-radius: 12px;
            box-shadow: 0 30px 80px rgba(0,0,0,0.5);
            transform: scale(0.95);
            transition: 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
        }
        .img-overlay.active img { transform: scale(1); }
        .img-overlay .close-btn {
            position: absolute;
            top: 24px; right: 32px;
            font-size: 2.2rem;
            color: white;
            opacity: 0.6;
            cursor: pointer;
            background: none;
            border: none;
            line-height: 1;
            transition: 0.15s;
        }
        .img-overlay .close-btn:hover { opacity: 1; transform: rotate(90deg); }

        /* ===== 回到顶部 ===== */
        .back-to-top {
            position: fixed;
            bottom: 30px;
            right: 30px;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            background: var(--ifm-color-primary);
            color: white;
            border: none;
            font-size: 1.2rem;
            cursor: pointer;
            opacity: 0;
            transform: translateY(20px);
            transition: all 0.3s ease;
            box-shadow: 0 4px 16px rgba(78,116,223,0.35);
            z-index: 50;
        }
        .back-to-top.visible { opacity: 1; transform: translateY(0); }
        .back-to-top:hover {
            background: var(--ifm-color-primary-dark);
            transform: translateY(-2px) scale(1.05);
        }

        /* ===== 骨架屏 ===== */
        .skeleton {
            padding: 20px 0;
            display: none;
        }
        .skeleton.active { display: block; }
        .skeleton-title {
            height: 40px;
            width: 60%;
            background: linear-gradient(90deg, var(--border-color) 25%, var(--card-bg) 50%, var(--border-color) 75%);
            background-size: 200% 100%;
            border-radius: 8px;
            animation: shimmer 1.8s infinite;
            margin-bottom: 20px;
        }
        .skeleton-line {
            height: 16px;
            background: linear-gradient(90deg, var(--border-color) 25%, var(--card-bg) 50%, var(--border-color) 75%);
            background-size: 200% 100%;
            border-radius: 4px;
            animation: shimmer 1.8s infinite;
            margin-bottom: 10px;
        }
        .skeleton-line:nth-child(2) { width: 95%; }
        .skeleton-line:nth-child(3) { width: 80%; }
        .skeleton-line:nth-child(4) { width: 70%; }
        .skeleton-line:nth-child(5) { width: 90%; }
        .skeleton-block {
            height: 120px;
            background: linear-gradient(90deg, var(--border-color) 25%, var(--card-bg) 50%, var(--border-color) 75%);
            background-size: 200% 100%;
            border-radius: 8px;
            animation: shimmer 1.8s infinite;
            margin-top: 20px;
        }
        @keyframes shimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }

        /* ===== Toast 通知 ===== */
        .toast-container {
            position: fixed;
            bottom: 80px;
            right: 30px;
            z-index: 200;
        }
        .toast {
            padding: 10px 20px;
            border-radius: 10px;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-md);
            color: var(--ifm-font-color-base);
            font-size: 0.85rem;
            margin-top: 8px;
            opacity: 0;
            transform: translateY(10px);
            transition: all 0.3s ease;
            max-width: 300px;
        }
        .toast.show {
            opacity: 1;
            transform: translateY(0);
        }
        .toast.success { border-left: 4px solid #1a7f37; }
        .toast.error { border-left: 4px solid #dc3545; }
        .toast.info { border-left: 4px solid var(--ifm-color-primary); }

        /* ===== 响应式 ===== */
        @media (max-width: 1024px) {
            .tableOfContents { display: none; }
            .docMainContainer { max-width: 100%; padding: 20px 24px 40px; }
        }
        @media (max-width: 768px) {
            .navbar { padding: 0 16px; }
            .navbar__toggle { display: block; }
            .navbar__search { width: 80px; font-size: 0.75rem; padding: 4px 10px; }
            .navbar__search:focus { width: 120px; }
            .nav-btn { padding: 4px 8px; font-size: 0.7rem; }
            .nav-btn-icon { width: 28px; height: 28px; font-size: 0.8rem; }
            .font-size-dropdown .dropdown-menu {
                right: auto;
                left: 0;
                min-width: 100px;
            }
            
            .docSidebarContainer {
                position: fixed;
                top: 60px;
                left: -100%;
                width: 280px;
                height: calc(100vh - 60px);
                background: var(--card-bg);
                border-right: 1px solid var(--border-color);
                padding: 16px;
                transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
                z-index: 50;
                overflow-y: auto;
                flex: none;
            }
            .docSidebarContainer.open { left: 0; }
            .sidebar-overlay {
                display: none;
                position: fixed;
                top: 60px; left: 0; right: 0; bottom: 0;
                background: rgba(0,0,0,0.3);
                z-index: 49;
            }
            .sidebar-overlay.active { display: block; }
            
            .docMainContainer { padding: 16px 16px 30px; }
            .doc-header h1 { font-size: 1.6rem; }
            .markdown h1 { font-size: 1.5rem; }
            .markdown h2 { font-size: 1.2rem; }
            .markdown h3 { font-size: 1.05rem; }
            .main-wrapper { padding: 0 16px 30px; }
            .back-to-top { bottom: 20px; right: 20px; width: 38px; height: 38px; font-size: 1rem; }
            .toast-container { bottom: 70px; right: 16px; left: 16px; }
            .toast { max-width: 100%; }
            
            .easymde-wrapper .CodeMirror {
                min-height: 200px !important;
                font-size: 0.8rem !important;
            }
            .easymde-wrapper .editor-toolbar {
                padding: 2px 4px !important;
            }
            .easymde-wrapper .editor-toolbar button {
                padding: 2px 5px !important;
                font-size: 12px !important;
                height: 26px !important;
                min-width: 26px !important;
            }
            .easymde-wrapper .editor-toolbar .fa {
                font-size: 13px !important;
            }
            
            .login-modal {
                padding: 28px 20px 24px;
            }
            .login-modal h2 {
                font-size: 1.2rem;
            }
        }
    </style>
</head>
<body>

<!-- ===== 登录模态框 ===== -->
<div class="login-overlay" id="loginOverlay">
    <div class="login-modal">
        <div class="login-icon">🔐</div>
        <h2>管理员登录</h2>
        <p class="login-sub">请输入用户名和密码以继续操作</p>
        <form id="loginForm" autocomplete="off">
            <div class="form-group">
                <label for="loginUsername">用户名</label>
                <input type="text" id="loginUsername" placeholder="请输入用户名" value="Lin" autofocus>
            </div>
            <div class="form-group">
                <label for="loginPassword">密码</label>
                <input type="password" id="loginPassword" placeholder="请输入密码">
            </div>
            <div class="login-error" id="loginError"></div>
            <button type="submit" class="login-btn" id="loginBtn">登 录</button>
        </form>
        <div style="text-align:center;margin-top:12px;font-size:0.7rem;color:var(--text-muted);">
            用户名: ??? | 密码: ???
        </div>
    </div>
</div>

<!-- ===== 顶部导航 ===== -->
<nav class="navbar" aria-label="主导航">
    <div class="navbar__inner" style="display:flex;align-items:center;justify-content:space-between;width:100%;">
        <div class="navbar__items" style="display:flex;align-items:center;gap:12px;">
            <button class="navbar__toggle" id="sidebarToggle" aria-label="切换导航栏">☰</button>
            <a class="navbar__brand" href="?">
                <svg viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/><path d="M8 8h8v2H8zM8 12h6v2H8zM8 16h4v2H8z"/></svg>
                <b>Markdown CMS</b>
            </a>
        </div>
        <div class="navbar__items--right">
            <input type="text" class="navbar__search" id="navbarSearch" placeholder="搜索..." />
            
            <!-- 字体大小切换 -->
            <div class="font-size-dropdown">
                <button class="nav-btn-icon" id="fontSizeToggle" title="字体大小">Aa</button>
                <div class="dropdown-menu" id="fontSizeMenu">
                    <button class="dropdown-item" data-size="small">🔤 小</button>
                    <button class="dropdown-item active" data-size="medium">🔤 中</button>
                    <button class="dropdown-item" data-size="large">🔤 大</button>
                    <button class="dropdown-item" data-size="xlarge">🔤 特大</button>
                </div>
            </div>
            
            <!-- 主题切换 -->
            <button class="nav-btn-icon" id="themeToggle" title="切换主题">🌓</button>
            
            <!-- 登录状态 -->
            <?php if ($isLoggedIn): ?>
            <span style="font-size:0.7rem;color:var(--text-muted);">👤 <?= htmlspecialchars(ADMIN_USER) ?></span>
            <a href="?action=logout" class="nav-btn" style="font-size:0.7rem;padding:3px 10px;">退出</a>
            <?php else: ?>
            <button class="nav-btn" id="loginBtnNav" style="font-size:0.7rem;padding:3px 10px;">🔑 登录</button>
            <?php endif; ?>
            
            <button class="nav-btn" id="editToggleBtn">✏️ 编辑</button>
        </div>
    </div>
</nav>

<!-- ===== 侧边栏遮罩 ===== -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- ===== 主布局 ===== -->
<div class="main-wrapper">

    <!-- 侧边栏 -->
    <aside class="docSidebarContainer" id="sidebar">
        <!-- 文档列表 -->
        <div class="sidebar-section">
            <div class="sidebar-section-title">
                📚 文档列表
                <button class="nav-btn" id="importMdBtn" style="font-size:0.6rem;padding:2px 8px;">📥 导入</button>
            </div>
            <nav aria-label="文档侧边栏" class="menu">
                <ul class="menu__list" id="docTree">
                    <?php
                    function renderTreePHP($tree, $depth = 0, $currentFile = '', $currentFolder = '') {
                        $html = '';
                        $keys = array_keys($tree);
                        sort($keys);
                        foreach ($keys as $key) {
                            if ($key === '_files') {
                                foreach ($tree['_files'] as $file) {
                                    $isActive = $file === $currentFile;
                                    $name = pathinfo($file, PATHINFO_FILENAME);
                                    global $tagsData;
                                    $fileTags = isset($tagsData[$file]) ? $tagsData[$file] : [];
                                    $tagHtml = !empty($fileTags) ? '<span class="tag-badge">#' . implode(' #', $fileTags) . '</span>' : '';
                                    $html .= '<li class="menu__list-item" draggable="true" data-file="' . htmlspecialchars($file) . '">';
                                    $html .= '<a href="?doc=' . urlencode($file) . '" data-file="' . htmlspecialchars($file) . '" class="menu__link ' . ($isActive ? 'menu__link--active' : '') . '">';
                                    $html .= '<span class="file-icon">📄</span> ' . htmlspecialchars($name);
                                    $html .= $tagHtml;
                                    $html .= '</a>';
                                    $html .= '</li>';
                                }
                            } else {
                                $hasActive = false;
                                $childHtml = renderTreePHP($tree[$key], $depth + 1, $currentFile, $currentFolder);
                                if (strpos($childHtml, 'menu__link--active') !== false) {
                                    $hasActive = true;
                                }
                                if ($key === $currentFolder) $hasActive = true;
                                
                                $openClass = $hasActive ? 'open' : '';
                                $arrowClass = $hasActive ? 'open' : '';
                                $files = isset($tree[$key]['_files']) ? $tree[$key]['_files'] : [];
                                
                                $html .= '<li class="menu__list-item">';
                                $html .= '<div class="menu__folder" data-folder="' . htmlspecialchars($key) . '">';
                                $html .= '<span class="arrow ' . $arrowClass . '">▶</span>';
                                $html .= '<span class="folder-icon">📁</span>';
                                $html .= '<span class="folder-name">' . htmlspecialchars($key) . '</span>';
                                $html .= '<span class="folder-count">' . count($files) . '</span>';
                                $html .= '</div>';
                                $html .= '<ul class="menu__children ' . $openClass . '">';
                                $html .= $childHtml;
                                $html .= '</ul>';
                                $html .= '</li>';
                            }
                        }
                        return $html;
                    }
                    echo renderTreePHP($docTree, 0, $docFile, $currentFolder);
                    ?>
                </ul>
            </nav>
        </div>

        <!-- 最近编辑 -->
        <div class="sidebar-section">
            <div class="sidebar-section-title">🕐 最近编辑</div>
            <ul class="recent-list" id="recentList">
                <?php foreach ($recentData as $file): ?>
                <li><a href="?doc=<?= urlencode($file) ?>" data-file="<?= htmlspecialchars($file) ?>"><?= htmlspecialchars(pathinfo($file, PATHINFO_FILENAME)) ?></a></li>
                <?php endforeach; ?>
                <?php if (empty($recentData)): ?>
                <li style="color:var(--text-muted);font-size:0.78rem;padding:4px 10px;">暂无记录</li>
                <?php endif; ?>
            </ul>
        </div>

        <!-- 标签云 -->
        <div class="sidebar-section">
            <div class="sidebar-section-title">🏷️ 标签</div>
            <div class="tag-cloud" id="tagCloud">
                <?php foreach ($allTags as $tag): ?>
                <button class="tag-item" data-tag="<?= htmlspecialchars($tag) ?>"><?= htmlspecialchars($tag) ?></button>
                <?php endforeach; ?>
                <?php if (empty($allTags)): ?>
                <span style="color:var(--text-muted);font-size:0.78rem;padding:0 8px;">暂无标签</span>
                <?php endif; ?>
            </div>
        </div>

        <div style="margin-top:12px;padding:0 12px;font-size:0.72rem;color:var(--text-muted);">
            📁 共 <?= count($docList) ?> 个文档
            <?php if ($isLoggedIn): ?>
            <span style="float:right;color:#1a7f37;">● 已登录</span>
            <?php else: ?>
            <span style="float:right;color:#dc3545;">○ 未登录</span>
            <?php endif; ?>
        </div>
    </aside>

    <!-- 主内容 -->
    <main class="docMainContainer" id="mainContent">

        <!-- 面包屑 -->
        <nav class="theme-doc-breadcrumbs" aria-label="页面路径">
            <ul class="breadcrumbs">
                <li class="breadcrumbs__item">
                    <a aria-label="主页面" class="breadcrumbs__link" href="?">
                        <svg viewBox="0 0 24 24" class="breadcrumbHomeIcon"><path d="M10 19v-5h4v5c0 .55.45 1 1 1h3c.55 0 1-.45 1-1v-7h1.7c.46 0 .68-.57.33-.87L12.67 3.6c-.38-.34-.96-.34-1.34 0l-8.36 7.53c-.34.3-.13.87.33.87H5v7c0 .55.45 1 1 1h3c.55 0 1-.45 1-1z" fill="currentColor"/></svg>
                    </a>
                </li>
                <?php
                $pathParts = explode('/', $currentPath);
                foreach ($pathParts as $i => $part):
                    if ($i === count($pathParts) - 1) continue;
                ?>
                <li class="breadcrumbs__item">
                    <span class="breadcrumbs__link">📁 <?= htmlspecialchars($part) ?></span>
                </li>
                <?php endforeach; ?>
                <li class="breadcrumbs__item breadcrumbs__item--active">
                    <span class="breadcrumbs__link"><?= htmlspecialchars($title) ?></span>
                </li>
            </ul>
        </nav>

        <!-- 文档头部 -->
        <header class="doc-header">
            <h1 id="docTitleDisplay"><?= htmlspecialchars($title) ?></h1>
            <div class="doc-meta">
                <span>📄 <?= htmlspecialchars($docFile) ?></span>
                <span class="tag"><?= htmlspecialchars($currentDirDisplay) ?></span>
                <span class="separator">·</span>
                <span class="tag">Markdown</span>
                <span class="separator">·</span>
                <span>📝 <?= $wordCount ?> 字</span>
                <span class="separator">·</span>
                <span>🕐 <?= $updateTime ?></span>
                <span class="separator">·</span>
                <span>💾 <?= $fileSize ?></span>
                <?php foreach ($docTags as $tag): ?>
                <span class="doc-tag">#<?= htmlspecialchars($tag) ?></span>
                <?php endforeach; ?>
            </div>
        </header>

        <!-- 文档内容 -->
        <div class="markdown" id="markdownContent">
            <?= $htmlContent ?>
        </div>

        <!-- 骨架屏 -->
        <div class="skeleton" id="skeleton">
            <div class="skeleton-title"></div>
            <div class="skeleton-line"></div>
            <div class="skeleton-line"></div>
            <div class="skeleton-line"></div>
            <div class="skeleton-block"></div>
        </div>

        <!-- 编辑区 -->
        <div class="edit-section">
            <div class="btn-group">
                <button class="btn" id="editorToggleBtn" <?= $isLoggedIn ? '' : 'disabled' ?>>✏️ 编辑此页</button>
                <button class="btn btn-primary" id="saveBtn" <?= $isLoggedIn ? '' : 'disabled' ?>>💾 保存</button>
                <button class="btn" id="exportBtn">📥 导出HTML</button>
                <button class="btn" id="exportMdBtn">📄 导出MD</button>
                <button class="btn" id="newDocBtn" <?= $isLoggedIn ? '' : 'disabled' ?>>➕ 新建</button>
                <button class="btn" id="newFolderBtn" <?= $isLoggedIn ? '' : 'disabled' ?>>📁 新建分类</button>
                <button class="btn btn-danger" id="deleteDocBtn" style="margin-left:auto;" <?= $isLoggedIn ? '' : 'disabled' ?>>🗑 删除</button>
            </div>
            <?php if (!$isLoggedIn): ?>
            <div style="margin-top:8px;font-size:0.82rem;color:var(--text-muted);text-align:center;border:1px dashed var(--border-color);border-radius:8px;padding:8px;">
                🔒 请 <button class="nav-btn" id="loginBtnNav2" style="font-size:0.75rem;padding:2px 12px;">登录</button> 以进行编辑、保存、新建、删除等操作
            </div>
            <?php endif; ?>

            <div class="editor-panel" id="editorPanel">
                <input type="text" id="docTitle" value="<?= htmlspecialchars($title) ?>" placeholder="文档标题" />
                <div style="display:flex;gap:10px;margin-bottom:10px;flex-wrap:wrap;">
                    <input type="text" id="docPath" value="<?= htmlspecialchars($currentDir === '.' ? '' : $currentDir) ?>" placeholder="分类路径（如：产品文档/子分类）" style="flex:1;padding:10px 14px;border:1px solid var(--border-color);border-radius:8px;font-size:0.85rem;outline:none;background:var(--ifm-background-color);color:var(--ifm-font-color-base);" />
                    <span style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;padding:0 8px;">📁 用 / 分隔</span>
                </div>
                <!-- 标签编辑器 -->
                <div class="tag-editor" id="tagEditor">
                    <?php foreach ($docTags as $tag): ?>
                    <span class="tag-pill">#<?= htmlspecialchars($tag) ?> <button class="tag-remove" data-tag="<?= htmlspecialchars($tag) ?>">×</button></span>
                    <?php endforeach; ?>
                    <input type="text" class="tag-input" id="tagInput" placeholder="添加标签..." />
                </div>
                <!-- EasyMDE 编辑器容器 -->
                <div class="easymde-wrapper">
                    <textarea id="docContent"><?= htmlspecialchars($content) ?></textarea>
                </div>
                <div class="editor-actions" style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                    <button class="btn btn-success" id="saveDocBtn">💾 保存</button>
                    <button class="btn" id="cancelEditBtn">取消</button>
                    <span style="font-size:0.78rem;color:var(--text-muted);margin-left:auto;">💡 支持 Markdown 语法，右侧实时预览</span>
                </div>
                <div class="status-msg" id="statusMsg">💡 Ctrl+S 快速保存</div>
            </div>
        </div>

        <!-- 键盘快捷键提示 -->
        <div class="keyboard-hint">
            <kbd>⌘/Ctrl + S</kbd> 保存 · 
            <kbd>⌘/Ctrl + /</kbd> 搜索 · 
            <kbd>Esc</kbd> 关闭
        </div>

    </main>

    <!-- 右侧目录 -->
    <aside class="tableOfContents" id="tocSidebar">
        <div class="toc-title">📋 本页总览</div>
        <ul class="table-of-contents" id="tocList">
            <?php foreach ($tocItems as $item): ?>
            <li><a href="#" class="toc-h2"><?= htmlspecialchars(strip_tags($item)) ?></a></li>
            <?php endforeach; ?>
            <?php if (empty($tocItems)): ?>
            <li style="color:var(--text-muted);font-size:0.82rem;padding:4px 10px;">无章节</li>
            <?php endif; ?>
        </ul>
    </aside>

</div>

<!-- ===== Toast 通知 ===== -->
<div class="toast-container" id="toastContainer"></div>

<!-- ===== 回到顶部 ===== -->
<button class="back-to-top" id="backToTop" aria-label="回到顶部">↑</button>

<!-- ===== 图片放大 ===== -->
<div class="img-overlay" id="imgOverlay">
    <button class="close-btn" id="imgOverlayClose">✕</button>
    <img src="" alt="放大查看" id="imgOverlayTarget" />
</div>

<!-- ===== 隐藏的文件输入 ===== -->
<input type="file" id="mdFileInput" accept=".md" style="display:none">

<script>
(function() {
    "use strict";

    // ---------- DOM 引用 ----------
    const docTreeEl = document.getElementById('docTree');
    const markdownContent = document.getElementById('markdownContent');
    const skeleton = document.getElementById('skeleton');
    const navbarSearch = document.getElementById('navbarSearch');
    const docTitle = document.getElementById('docTitle');
    const docPath = document.getElementById('docPath');
    const docContent = document.getElementById('docContent');
    const docTitleDisplay = document.getElementById('docTitleDisplay');
    const saveBtn = document.getElementById('saveBtn');
    const saveDocBtn = document.getElementById('saveDocBtn');
    const newDocBtn = document.getElementById('newDocBtn');
    const newFolderBtn = document.getElementById('newFolderBtn');
    const deleteDocBtn = document.getElementById('deleteDocBtn');
    const exportBtn = document.getElementById('exportBtn');
    const exportMdBtn = document.getElementById('exportMdBtn');
    const cancelEditBtn = document.getElementById('cancelEditBtn');
    const statusMsg = document.getElementById('statusMsg');
    const editorToggleBtn = document.getElementById('editorToggleBtn');
    const editToggleBtn = document.getElementById('editToggleBtn');
    const editorPanel = document.getElementById('editorPanel');
    const sidebar = document.getElementById('sidebar');
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebarOverlay = document.getElementById('sidebarOverlay');
    const themeToggle = document.getElementById('themeToggle');
    const backToTop = document.getElementById('backToTop');
    const tocList = document.getElementById('tocList');
    const tagCloud = document.getElementById('tagCloud');
    const tagEditor = document.getElementById('tagEditor');
    const toastContainer = document.getElementById('toastContainer');
    const mdFileInput = document.getElementById('mdFileInput');
    const importMdBtn = document.getElementById('importMdBtn');
    const fontSizeToggle = document.getElementById('fontSizeToggle');
    const fontSizeMenu = document.getElementById('fontSizeMenu');

    // 登录相关
    const loginOverlay = document.getElementById('loginOverlay');
    const loginForm = document.getElementById('loginForm');
    const loginUsername = document.getElementById('loginUsername');
    const loginPassword = document.getElementById('loginPassword');
    const loginError = document.getElementById('loginError');
    const loginBtn = document.getElementById('loginBtn');
    const loginBtnNav = document.getElementById('loginBtnNav');
    const loginBtnNav2 = document.getElementById('loginBtnNav2');

    const overlay = document.getElementById('imgOverlay');
    const overlayImg = document.getElementById('imgOverlayTarget');
    const overlayClose = document.getElementById('imgOverlayClose');

    let currentFile = '<?= addslashes($docFile) ?>';
    let currentTags = <?= json_encode($docTags) ?>;
    let isSaving = false;
    let searchKeyword = '';
    let easyMDE = null;
    let isLoggedIn = <?= $isLoggedIn ? 'true' : 'false' ?>;

    // ---------- 登录功能 ----------
    function showLoginModal() {
        loginOverlay.classList.add('active');
        loginError.textContent = '';
        loginUsername.value = 'Lin';
        loginPassword.value = '';
        loginBtn.disabled = false;
        loginBtn.textContent = '登 录';
        setTimeout(() => loginPassword.focus(), 100);
    }

    function hideLoginModal() {
        loginOverlay.classList.remove('active');
    }

    function handleLogin(e) {
        e.preventDefault();
        const username = loginUsername.value.trim();
        const password = loginPassword.value.trim();
        
        if (!username || !password) {
            loginError.textContent = '请输入用户名和密码';
            return;
        }
        
        loginBtn.disabled = true;
        loginBtn.textContent = '登录中...';
        loginError.textContent = '';
        
        const formData = new FormData();
        formData.append('action', 'login');
        formData.append('username', username);
        formData.append('password', password);
        
        fetch(window.location.href, {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(result => {
            if (result.success) {
                isLoggedIn = true;
                hideLoginModal();
                showToast('✅ 登录成功！', 'success');
                // 刷新页面
                setTimeout(() => window.location.reload(), 500);
            } else {
                loginError.textContent = result.message || '登录失败，请重试';
                loginBtn.disabled = false;
                loginBtn.textContent = '登 录';
                loginPassword.value = '';
                loginPassword.focus();
            }
        })
        .catch(err => {
            loginError.textContent = '网络错误，请重试';
            loginBtn.disabled = false;
            loginBtn.textContent = '登 录';
            console.error('Login error:', err);
        });
    }

    // 登录事件
    if (loginForm) {
        loginForm.addEventListener('submit', handleLogin);
    }
    if (loginBtnNav) {
        loginBtnNav.addEventListener('click', showLoginModal);
    }
    if (loginBtnNav2) {
        loginBtnNav2.addEventListener('click', showLoginModal);
    }

    // 点击遮罩关闭（但不关闭，防止误触）
    loginOverlay.addEventListener('click', function(e) {
        if (e.target === this) {
            // 不关闭，防止误触
        }
    });

    // ESC 关闭登录
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && loginOverlay.classList.contains('active')) {
            hideLoginModal();
        }
    });

    // 如果未登录，显示登录提示
    if (!isLoggedIn) {
        // 延迟一点点显示提示
        setTimeout(() => {
            showToast('🔑 请登录以进行编辑操作', 'info');
        }, 500);
    }

    // ---------- 需要登录的操作包装 ----------
    function requireLogin(callback) {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return false;
        }
        if (callback) callback();
        return true;
    }

    // ---------- Toast 通知 ----------
    function showToast(message, type = 'info') {
        const toast = document.createElement('div');
        toast.className = 'toast ' + type;
        toast.textContent = message;
        toastContainer.appendChild(toast);
        setTimeout(() => toast.classList.add('show'), 10);
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 400);
        }, 3000);
    }

    // ---------- 字体大小 ----------
    function setFontSize(size) {
        document.documentElement.setAttribute('data-font-size', size);
        localStorage.setItem('fontSize', size);
        document.querySelectorAll('#fontSizeMenu .dropdown-item').forEach(item => {
            item.classList.toggle('active', item.dataset.size === size);
        });
        fontSizeToggle.textContent = 'Aa';
        const sizes = { small: '0.7rem', medium: '0.85rem', large: '1rem', xlarge: '1.15rem' };
        fontSizeToggle.style.fontSize = sizes[size] || '0.85rem';
    }
    
    const savedFontSize = localStorage.getItem('fontSize') || 'medium';
    setFontSize(savedFontSize);
    
    fontSizeToggle.addEventListener('click', function(e) {
        e.stopPropagation();
        fontSizeMenu.classList.toggle('open');
    });
    
    document.querySelectorAll('#fontSizeMenu .dropdown-item').forEach(item => {
        item.addEventListener('click', function(e) {
            e.stopPropagation();
            setFontSize(this.dataset.size);
            fontSizeMenu.classList.remove('open');
            showToast('字体大小已切换', 'info');
        });
    });
    
    document.addEventListener('click', function() {
        fontSizeMenu.classList.remove('open');
    });

    // ---------- 主题切换 ----------
    function setTheme(theme) {
        document.documentElement.setAttribute('data-theme', theme);
        localStorage.setItem('theme', theme);
        const icons = {
            'light': '🌓',
            'dark': '☀️',
            'sepia': '🕯️'
        };
        themeToggle.textContent = icons[theme] || '🌓';
    }
    
    const themes = ['light', 'dark', 'sepia'];
    let currentThemeIndex = themes.indexOf(localStorage.getItem('theme') || 'light');
    if (currentThemeIndex === -1) currentThemeIndex = 0;
    setTheme(themes[currentThemeIndex]);
    
    themeToggle.addEventListener('click', function() {
        currentThemeIndex = (currentThemeIndex + 1) % themes.length;
        setTheme(themes[currentThemeIndex]);
        if (easyMDE && easyMDE.codemirror) {
            setTimeout(() => easyMDE.codemirror.refresh(), 100);
        }
        showToast('主题已切换: ' + (themes[currentThemeIndex] === 'light' ? '浅色' : themes[currentThemeIndex] === 'dark' ? '深色' : '护眼'), 'info');
    });

    // ---------- 工具函数 ----------
    function setStatus(msg, type) {
        statusMsg.textContent = msg;
        statusMsg.className = 'status-msg' + (type === 'error' ? ' error' : type === 'success' ? ' success' : '');
        if (msg && msg !== '💡 Ctrl+S 快速保存') {
            showToast(msg, type === 'error' ? 'error' : type === 'success' ? 'success' : 'info');
        }
    }

    function showSkeleton(show) {
        skeleton.classList.toggle('active', show);
        markdownContent.style.display = show ? 'none' : 'block';
    }

    // ---------- 目录折叠 ----------
    function initFolderToggle() {
        document.querySelectorAll('.menu__folder').forEach(folder => {
            folder.removeEventListener('click', folder._clickHandler);
            folder._clickHandler = function(e) {
                e.stopPropagation();
                const children = this.parentElement.querySelector('.menu__children');
                const arrow = this.querySelector('.arrow');
                if (children) {
                    children.classList.toggle('open');
                    if (arrow) arrow.classList.toggle('open');
                }
            };
            folder.addEventListener('click', folder._clickHandler);
        });
    }

    // ---------- 拖拽排序 ----------
    let dragData = null;

    function initDragDrop() {
        const items = docTreeEl.querySelectorAll('.menu__list-item[draggable="true"]');
        items.forEach(item => {
            item.removeEventListener('dragstart', handleDragStart);
            item.removeEventListener('dragend', handleDragEnd);
            item.addEventListener('dragstart', handleDragStart);
            item.addEventListener('dragend', handleDragEnd);
        });

        const folders = docTreeEl.querySelectorAll('.menu__folder');
        folders.forEach(folder => {
            folder.removeEventListener('dragover', handleDragOver);
            folder.removeEventListener('dragleave', handleDragLeave);
            folder.removeEventListener('drop', handleDrop);
            folder.addEventListener('dragover', handleDragOver);
            folder.addEventListener('dragleave', handleDragLeave);
            folder.addEventListener('drop', handleDrop);
        });

        const links = docTreeEl.querySelectorAll('.menu__link');
        links.forEach(link => {
            link.removeEventListener('dragover', handleDragOver);
            link.removeEventListener('dragleave', handleDragLeave);
            link.removeEventListener('drop', handleDrop);
            link.addEventListener('dragover', handleDragOver);
            link.addEventListener('dragleave', handleDragLeave);
            link.addEventListener('drop', handleDrop);
        });
    }

    function handleDragStart(e) {
        if (!isLoggedIn) {
            e.preventDefault();
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        const file = this.dataset.file;
        if (!file) return;
        dragData = { file: file };
        this.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', file);
    }

    function handleDragEnd(e) {
        this.classList.remove('dragging');
        document.querySelectorAll('.menu__link.drag-over, .menu__folder.drag-over').forEach(el => {
            el.classList.remove('drag-over');
        });
    }

    function handleDragOver(e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        this.classList.add('drag-over');
    }

    function handleDragLeave(e) {
        this.classList.remove('drag-over');
    }

    function handleDrop(e) {
        e.preventDefault();
        this.classList.remove('drag-over');
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        const targetFile = this.dataset.file;
        const targetFolder = this.dataset.folder;
        if (!dragData) return;

        const sourceFile = dragData.file;
        if (!sourceFile || sourceFile === targetFile) return;

        let targetPath = '';
        if (targetFolder) {
            targetPath = targetFolder + '/' + sourceFile;
        } else if (targetFile) {
            const parts = targetFile.split('/');
            parts.pop();
            targetPath = parts.length ? parts.join('/') + '/' + sourceFile : sourceFile;
        } else {
            return;
        }

        if (targetPath === sourceFile) return;

        if (!confirm('将 "' + sourceFile + '" 移动到 "' + (targetFolder || '根目录') + '" ？')) return;

        apiRequest('load', { file: sourceFile }, function(result) {
            if (result.success) {
                apiRequest('save', {
                    file: targetPath,
                    title: result.title,
                    content: result.content
                }, function(saveResult) {
                    if (saveResult.success) {
                        apiRequest('delete', { file: sourceFile }, function(deleteResult) {
                            if (deleteResult.success) {
                                showToast('✅ 移动成功: ' + sourceFile + ' → ' + targetPath, 'success');
                                loadDocList();
                                setTimeout(() => {
                                    loadDocument(targetPath.split('/').pop());
                                }, 300);
                            }
                        });
                    }
                });
            }
        });
        dragData = null;
    }

    // ---------- AJAX ----------
    function apiRequest(action, data, callback) {
        fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action, ...data })
        })
        .then(res => res.json())
        .then(result => {
            if (result.requireLogin) {
                showLoginModal();
                showToast('🔑 请先登录', 'info');
                return;
            }
            if (callback) callback(result);
        })
        .catch(err => {
            console.error('API Error:', err);
            setStatus('请求失败: ' + err.message, 'error');
        });
    }

    // ---------- 初始化 EasyMDE ----------
    function initEditor(content) {
        if (easyMDE) {
            easyMDE.value(content || '');
            return;
        }
        
        const textarea = document.getElementById('docContent');
        if (!textarea) return;
        
        easyMDE = new EasyMDE({
            element: textarea,
            autoDownloadFontAwesome: false,
            spellChecker: false,
            toolbar: [
                {
                    name: 'bold',
                    action: EasyMDE.toggleBold,
                    className: 'fa fa-bold',
                    title: '加粗 (Ctrl+B)'
                },
                {
                    name: 'italic',
                    action: EasyMDE.toggleItalic,
                    className: 'fa fa-italic',
                    title: '斜体 (Ctrl+I)'
                },
                {
                    name: 'heading',
                    action: EasyMDE.toggleHeadingSmaller,
                    className: 'fa fa-header',
                    title: '标题'
                },
                '|',
                {
                    name: 'quote',
                    action: EasyMDE.toggleBlockquote,
                    className: 'fa fa-quote-left',
                    title: '引用'
                },
                {
                    name: 'unordered-list',
                    action: EasyMDE.toggleUnorderedList,
                    className: 'fa fa-list-ul',
                    title: '无序列表'
                },
                {
                    name: 'ordered-list',
                    action: EasyMDE.toggleOrderedList,
                    className: 'fa fa-list-ol',
                    title: '有序列表'
                },
                '|',
                {
                    name: 'link',
                    action: EasyMDE.drawLink,
                    className: 'fa fa-link',
                    title: '链接'
                },
                {
                    name: 'image',
                    action: EasyMDE.drawImage,
                    className: 'fa fa-image',
                    title: '图片'
                },
                '|',
                {
                    name: 'preview',
                    action: EasyMDE.togglePreview,
                    className: 'fa fa-eye no-mobile',
                    title: '预览'
                },
                {
                    name: 'side-by-side',
                    action: EasyMDE.toggleSideBySide,
                    className: 'fa fa-columns no-mobile',
                    title: '并排预览'
                },
                {
                    name: 'fullscreen',
                    action: EasyMDE.toggleFullScreen,
                    className: 'fa fa-arrows-alt no-mobile',
                    title: '全屏'
                },
                '|',
                {
                    name: 'guide',
                    action: 'https://www.markdownguide.org/basic-syntax/',
                    className: 'fa fa-question-circle',
                    title: 'Markdown 指南'
                }
            ],
            placeholder: '在这里编写 Markdown 内容...',
            renderingConfig: {
                codeSyntaxHighlighting: true,
                hljs: window.hljs
            },
            status: ['lines', 'words', 'cursor'],
            minHeight: '300px',
            maxHeight: '600px',
            sideBySideFullscreen: false,
            previewImagesInEditor: true,
            imageUpload: true,
            imageUploadFunction: function(file, onSuccess, onError) {
                if (!isLoggedIn) {
                    showLoginModal();
                    onError('请先登录');
                    return;
                }
                const formData = new FormData();
                formData.append('action', 'upload_image');
                formData.append('file', file);
                
                fetch('api.php', {
                    method: 'POST',
                    body: formData
                })
                .then(res => res.json())
                .then(result => {
                    if (result.success && result.image) {
                        onSuccess('md/.images/' + result.image.path);
                    } else {
                        onError(result.message || '上传失败');
                    }
                })
                .catch(err => {
                    onError('上传失败: ' + err.message);
                });
            }
        });
        
        if (content !== undefined) {
            easyMDE.value(content);
        }
    }

    // ---------- 加载文档 ----------
    function loadDocument(file) {
        if (!file) return;
        currentFile = file;

        const url = new URL(window.location);
        url.searchParams.set('doc', file);
        window.history.pushState({ file }, '', url);

        showSkeleton(true);
        setStatus('加载中...');

        apiRequest('load', { file }, function(result) {
            showSkeleton(false);
            if (result.success) {
                markdownContent.innerHTML = result.html || parseMarkdown(result.content);
                docTitle.value = result.title;
                docTitleDisplay.textContent = result.title;
                
                if (easyMDE) {
                    easyMDE.value(result.content);
                } else {
                    docContent.value = result.content;
                }

                const pathMatch = result.file.match(/^(.*\/)?([^\/]+)$/);
                if (pathMatch) {
                    docPath.value = pathMatch[1] ? pathMatch[1].replace(/\/$/, '') : '';
                }

                apiRequest('get_tags', { file: file }, function(tagResult) {
                    if (tagResult.success) {
                        currentTags = tagResult.tags || [];
                        renderTagEditor();
                    }
                });

                if (typeof hljs !== 'undefined') {
                    document.querySelectorAll('#markdownContent pre code').forEach(block => {
                        hljs.highlightElement(block);
                    });
                }

                bindImageZoom();
                updateDocListActive(file);
                updateTOC(markdownContent.innerHTML);
                setStatus('✅ 已加载: ' + file, 'success');
            } else {
                markdownContent.innerHTML = '<p style="text-align:center;padding:3rem;color:#dc3545;">❌ ' + result.message + '</p>';
                setStatus('加载失败: ' + result.message, 'error');
            }
        });
    }

    // ---------- 备用解析 ----------
    function parseMarkdown(text) {
        if (!text) return '';
        let html = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        html = html.replace(/^### (.*$)/gm, '<h3>$1</h3>');
        html = html.replace(/^## (.*$)/gm, '<h2>$1</h2>');
        html = html.replace(/^# (.*$)/gm, '<h1>$1</h1>');
        html = html.replace(/```(\w*)\n([\s\S]*?)```/g, function(m, lang, code) {
            return '<pre><code class="language-' + lang + '">' + code + '</code></pre>';
        });
        html = html.replace(/`([^`]+)`/g, '<code>$1</code>');
        html = html.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, '<img src="$2" alt="$1" loading="lazy">');
        html = html.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
        html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/\*(.+?)\*/g, '<em>$1</em>');
        html = html.replace(/^- (.*$)/gm, '<li>$1</li>');
        html = html.replace(/^(\d+)\. (.*$)/gm, '<li>$2</li>');
        html = html.replace(/^> (.*$)/gm, '<blockquote><p>$1</p></blockquote>');
        html = html.replace(/^---$/gm, '<hr>');
        html = html.replace(/\n\n/g, '</p><p>');
        html = '<p>' + html + '</p>';
        html = html.replace(/<p><h/g, '<h');
        html = html.replace(/<\/h[\d]><\/p>/g, '</h>');
        html = html.replace(/<p><ul/g, '<ul');
        html = html.replace(/<\/ul><\/p>/g, '</ul>');
        html = html.replace(/<p><ol/g, '<ol');
        html = html.replace(/<\/ol><\/p>/g, '</ol>');
        html = html.replace(/<p><li/g, '<li');
        html = html.replace(/<\/li><\/p>/g, '</li>');
        html = html.replace(/<p><blockquote/g, '<blockquote');
        html = html.replace(/<\/blockquote><\/p>/g, '</blockquote>');
        html = html.replace(/<p><pre/g, '<pre');
        html = html.replace(/<\/pre><\/p>/g, '</pre>');
        html = html.replace(/<p><hr/g, '<hr');
        html = html.replace(/<hr><\/p>/g, '<hr>');
        return html;
    }

    // ---------- 标签编辑器 ----------
    function renderTagEditor() {
        if (!tagEditor) return;
        const inputs = tagEditor.querySelectorAll('.tag-input');
        const input = inputs.length ? inputs[0] : null;
        tagEditor.innerHTML = '';
        
        currentTags.forEach(tag => {
            const pill = document.createElement('span');
            pill.className = 'tag-pill';
            pill.innerHTML = '#' + tag + ' <button class="tag-remove" data-tag="' + tag + '">×</button>';
            tagEditor.appendChild(pill);
        });
        
        const newInput = document.createElement('input');
        newInput.type = 'text';
        newInput.className = 'tag-input';
        newInput.id = 'tagInput';
        newInput.placeholder = '添加标签...';
        tagEditor.appendChild(newInput);

        document.querySelectorAll('.tag-remove').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                if (!isLoggedIn) {
                    showLoginModal();
                    showToast('🔑 请先登录', 'info');
                    return;
                }
                const tag = this.dataset.tag;
                currentTags = currentTags.filter(t => t !== tag);
                renderTagEditor();
            });
        });

        const tagInputEl = document.getElementById('tagInput');
        if (tagInputEl) {
            tagInputEl.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (!isLoggedIn) {
                        showLoginModal();
                        showToast('🔑 请先登录', 'info');
                        return;
                    }
                    const tag = this.value.trim();
                    if (tag && !currentTags.includes(tag)) {
                        currentTags.push(tag);
                        this.value = '';
                        renderTagEditor();
                    }
                }
            });
            tagInputEl.addEventListener('blur', function() {
                if (!isLoggedIn) return;
                const tag = this.value.trim();
                if (tag && !currentTags.includes(tag)) {
                    currentTags.push(tag);
                    this.value = '';
                    renderTagEditor();
                }
            });
            if (editorPanel.classList.contains('open')) {
                setTimeout(() => tagInputEl.focus(), 100);
            }
        }
    }

    // ---------- 保存 ----------
    function saveDocument() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        if (isSaving) return;
        const title = docTitle.value.trim();
        const path = docPath.value.trim();
        const content = easyMDE ? easyMDE.value() : docContent.value.trim();
        
        if (!title) { setStatus('⚠️ 请输入标题', 'error'); return; }
        if (!content) { setStatus('⚠️ 内容不能为空', 'error'); return; }

        let fullPath = title + '.md';
        if (path) {
            fullPath = path.replace(/\/+$/, '') + '/' + title + '.md';
        }

        isSaving = true;
        saveBtn.textContent = '⏳';
        saveDocBtn.textContent = '⏳ 保存中...';
        setStatus('保存中...');

        apiRequest('save', { file: fullPath, title: title, content: content }, function(result) {
            isSaving = false;
            saveBtn.textContent = '💾 保存';
            saveDocBtn.textContent = '💾 保存';
            if (result.success) {
                apiRequest('save_tags', { file: result.file, tags: currentTags }, function(tagResult) {
                    if (tagResult.success) {
                        setStatus('✅ 保存成功: ' + result.file, 'success');
                        currentFile = result.file;
                        loadDocList();
                        loadDocument(result.file);
                        editorPanel.classList.remove('open');
                        if (easyMDE && easyMDE.isSideBySideActive()) {
                            easyMDE.toggleSideBySide();
                        }
                    } else {
                        setStatus('⚠️ 文档已保存，但标签保存失败', 'error');
                    }
                });
            } else {
                setStatus('❌ 保存失败: ' + result.message, 'error');
            }
        });
    }

    // ---------- 新建文档 ----------
    function newDocument() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        const name = prompt('请输入新文档名称（不含扩展名）:');
        if (!name) return;
        const file = name.trim() + '.md';
        const content = '# ' + name.trim() + '\n\n在这里编写内容...';
        const useCurrentDir = confirm('是否放入当前目录「' + (docPath.value || '根目录') + '」？\n点击「取消」放入根目录。');
        const fullPath = useCurrentDir && docPath.value ? docPath.value + '/' + file : file;
        apiRequest('save', { file: fullPath, title: name.trim(), content: content }, function(result) {
            if (result.success) {
                setStatus('✅ 已创建: ' + result.file, 'success');
                loadDocList();
                loadDocument(result.file);
            } else {
                setStatus('❌ 创建失败: ' + result.message, 'error');
            }
        });
    }

    // ---------- 新建分类 ----------
    function newFolder() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        const name = prompt('请输入新分类名称（如：产品文档/子分类）:');
        if (!name) return;
        const folderName = name.trim().replace(/\/+$/, '');
        const placeholderFile = folderName + '/.keep';
        apiRequest('save', { file: placeholderFile, title: '.keep', content: '' }, function(result) {
            if (result.success) {
                setStatus('✅ 已创建分类: ' + folderName, 'success');
                loadDocList();
                setTimeout(initFolderToggle, 100);
            } else {
                setStatus('❌ 创建失败: ' + result.message, 'error');
            }
        });
    }

    // ---------- 删除 ----------
    function deleteDocument() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        if (!currentFile) return;
        if (!confirm('⚠️ 确定要删除 "' + currentFile + '" 吗？\n此操作不可恢复！')) return;
        apiRequest('delete', { file: currentFile }, function(result) {
            if (result.success) {
                setStatus('🗑 已删除: ' + currentFile, 'info');
                loadDocList();
                const firstLink = document.querySelector('.menu__link');
                if (firstLink) {
                    loadDocument(firstLink.dataset.file);
                } else {
                    markdownContent.innerHTML = '<p style="text-align:center;padding:3rem;color:var(--text-muted);">📭 暂无文档，请新建</p>';
                    docTitle.value = '';
                    docTitleDisplay.textContent = '暂无文档';
                    docContent.value = '';
                }
            } else {
                setStatus('❌ 删除失败: ' + result.message, 'error');
            }
        });
    }

    // ---------- 导出 HTML ----------
    function exportHTML() {
        const content = markdownContent.innerHTML;
        const title = docTitleDisplay.textContent;
        const tags = currentTags.length ? '标签: ' + currentTags.join(', ') : '';
        const html = `<!DOCTYPE html>
<html><head><meta charset="UTF-8"><title>${title}</title>
<style>
body{max-width:820px;margin:40px auto;padding:0 24px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.8;color:#1e1e2a;}
h1{font-size:2.2rem;border-bottom:2px solid #eaeef2;padding-bottom:10px;}
h2{font-size:1.6rem;border-bottom:1px solid #eaeef2;padding-bottom:6px;}
h3{font-size:1.25rem;}
code{background:#eaeef2;padding:0.15rem 0.5rem;border-radius:4px;font-size:0.88em;}
pre{background:#1f2328;color:#f0f6fc;padding:1.2rem 1.5rem;border-radius:10px;overflow:auto;}
pre code{background:transparent;color:inherit;padding:0;}
img{max-width:100%;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,0.06);}
blockquote{border-left:4px solid #4E74DF;background:#f6f8fa;padding:0.6rem 1.4rem;border-radius:0 8px 8px 0;}
table{border-collapse:collapse;width:100%;margin:1.2rem 0;}
th,td{border:1px solid #d0d7de;padding:10px 16px;}
th{background:#f6f8fa;}
hr{border:none;border-top:2px solid #eaeef2;margin:2.2rem 0;}
ul,ol{padding-left:1.8rem;}
.meta{color:#8b949e;font-size:0.85rem;margin-bottom:20px;border-bottom:1px solid #eaeef2;padding-bottom:10px;}
</style>
</head><body><h1>${title}</h1><div class="meta">${tags}</div>${content}</body></html>`;
        const blob = new Blob([html], { type: 'text/html;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = title + '.html';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(a.href);
        setStatus('📥 导出成功', 'success');
    }

    // ---------- 导出 MD ----------
    function exportMD() {
        const content = easyMDE ? easyMDE.value() : docContent.value.trim();
        const title = docTitleDisplay.textContent;
        if (!content) {
            setStatus('⚠️ 内容为空，无法导出', 'error');
            return;
        }
        const blob = new Blob([content], { type: 'text/markdown;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = title + '.md';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(a.href);
        setStatus('📄 MD 导出成功', 'success');
    }

    // ---------- 导入 MD ----------
    function importMD() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        mdFileInput.click();
    }

    mdFileInput.addEventListener('change', function(e) {
        const file = this.files[0];
        if (!file) return;
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            this.value = '';
            return;
        }
        
        const reader = new FileReader();
        reader.onload = function(event) {
            const content = event.target.result;
            const fileName = file.name.replace(/\.md$/i, '');
            const fullPath = fileName + '.md';
            
            const existing = document.querySelector(`.menu__link[data-file="${fullPath}"]`);
            if (existing) {
                if (!confirm('⚠️ 文档 "' + fullPath + '" 已存在，是否覆盖？')) {
                    return;
                }
            }
            
            apiRequest('save', { file: fullPath, title: fileName, content: content }, function(result) {
                if (result.success) {
                    setStatus('✅ 导入成功: ' + result.file, 'success');
                    loadDocList();
                    loadDocument(result.file);
                } else {
                    setStatus('❌ 导入失败: ' + result.message, 'error');
                }
            });
        };
        reader.readAsText(file, 'UTF-8');
        this.value = '';
    });

    // 拖拽导入
    document.addEventListener('dragover', function(e) {
        e.preventDefault();
    });
    document.addEventListener('drop', function(e) {
        e.preventDefault();
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        const files = e.dataTransfer.files;
        if (files.length > 0) {
            const file = files[0];
            if (file.name.endsWith('.md')) {
                const reader = new FileReader();
                reader.onload = function(event) {
                    const content = event.target.result;
                    const fileName = file.name.replace(/\.md$/i, '');
                    const fullPath = fileName + '.md';
                    
                    const existing = document.querySelector(`.menu__link[data-file="${fullPath}"]`);
                    if (existing) {
                        if (!confirm('⚠️ 文档 "' + fullPath + '" 已存在，是否覆盖？')) {
                            return;
                        }
                    }
                    
                    apiRequest('save', { file: fullPath, title: fileName, content: content }, function(result) {
                        if (result.success) {
                            setStatus('✅ 导入成功: ' + result.file, 'success');
                            loadDocList();
                            loadDocument(result.file);
                        } else {
                            setStatus('❌ 导入失败: ' + result.message, 'error');
                        }
                    });
                };
                reader.readAsText(file, 'UTF-8');
                showToast('📥 正在导入: ' + file.name, 'info');
            } else {
                showToast('⚠️ 请拖入 .md 文件', 'error');
            }
        }
    });

    importMdBtn.addEventListener('click', importMD);

    // ---------- 加载文档列表 ----------
    function loadDocList(filter = '') {
        searchKeyword = filter.trim();
        apiRequest('list', { filter: filter }, function(result) {
            if (result.success) {
                const tree = {};
                result.files.forEach(file => {
                    const parts = file.split('/');
                    let current = tree;
                    parts.forEach((part, i) => {
                        if (i === parts.length - 1) {
                            if (!current._files) current._files = [];
                            if (!current._files.includes(part)) {
                                current._files.push(part);
                            }
                        } else {
                            if (!current[part] || typeof current[part] === 'string') {
                                current[part] = {};
                            }
                            current = current[part];
                        }
                    });
                });

                function sortTree(node) {
                    if (node._files) node._files.sort();
                    for (const key in node) {
                        if (key === '_files') continue;
                        if (typeof node[key] === 'object' && node[key] !== null) {
                            sortTree(node[key]);
                        }
                    }
                }
                sortTree(tree);

                function addPaths(node, prefix) {
                    if (typeof node !== 'object' || node === null) return;
                    for (const key in node) {
                        if (key === '_files') continue;
                        if (typeof node[key] === 'object' && node[key] !== null) {
                            node[key]._path = prefix ? prefix + '/' + key : key;
                            addPaths(node[key], node[key]._path);
                        }
                    }
                }
                addPaths(tree, '');

                function highlightText(text) {
                    if (!searchKeyword) return text;
                    const regex = new RegExp('(' + searchKeyword.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
                    return text.replace(regex, '<span class="highlight-match">$1</span>');
                }

                function renderTree(node, depth) {
                    let html = '';
                    const keys = Object.keys(node).filter(k => k !== '_files' && k !== '_path').sort();
                    for (const key of keys) {
                        if (typeof node[key] !== 'object' || node[key] === null) continue;
                        const childNode = node[key];
                        const files = childNode._files || [];
                        const hasActive = files.some(f => f === currentFile);
                        const openClass = hasActive || searchKeyword ? 'open' : '';
                        const arrowClass = hasActive || searchKeyword ? 'open' : '';

                        const childHtml = renderTree(childNode, depth + 1);

                        html += '<li class="menu__list-item">';
                        html += '<div class="menu__folder" data-folder="' + key + '">';
                        html += '<span class="arrow ' + arrowClass + '">▶</span>';
                        html += '<span class="folder-icon">📁</span>';
                        html += '<span class="folder-name">' + highlightText(key) + '</span>';
                        html += '<span class="folder-count">' + files.length + '</span>';
                        html += '</div>';
                        html += '<ul class="menu__children ' + openClass + '">';
                        html += childHtml;
                        files.sort().forEach(file => {
                            const isActive = file === currentFile;
                            const name = file.replace(/\.md$/, '');
                            const fileTags = window.__tagsData && window.__tagsData[file] ? window.__tagsData[file] : [];
                            const tagHtml = fileTags.length ? '<span class="tag-badge">#' + fileTags.join(' #') + '</span>' : '';
                            html += '<li class="menu__list-item" draggable="true" data-file="' + file + '">';
                            html += '<a href="?doc=' + encodeURIComponent(file) + '" data-file="' + file + '" class="menu__link ' + (isActive ? 'menu__link--active' : '') + '">';
                            html += '<span class="file-icon">📄</span> ' + highlightText(name);
                            html += tagHtml;
                            html += '</a>';
                            html += '</li>';
                        });
                        html += '</ul>';
                        html += '</li>';
                    }
                    return html;
                }

                let html = '';
                if (tree._files) {
                    tree._files.sort().forEach(file => {
                        const isActive = file === currentFile;
                        const name = file.replace(/\.md$/, '');
                        const fileTags = window.__tagsData && window.__tagsData[file] ? window.__tagsData[file] : [];
                        const tagHtml = fileTags.length ? '<span class="tag-badge">#' + fileTags.join(' #') + '</span>' : '';
                        html += '<li class="menu__list-item" draggable="true" data-file="' + file + '">';
                        html += '<a href="?doc=' + encodeURIComponent(file) + '" data-file="' + file + '" class="menu__link ' + (isActive ? 'menu__link--active' : '') + '">';
                        html += '<span class="file-icon">📄</span> ' + highlightText(name);
                        html += tagHtml;
                        html += '</a>';
                        html += '</li>';
                    });
                }
                html += renderTree(tree, 0);
                docTreeEl.innerHTML = html || '<li style="color:var(--text-muted);padding:8px;text-align:center;">暂无文档</li>';

                docTreeEl.querySelectorAll('.menu__link').forEach(link => {
                    link.addEventListener('click', function(e) {
                        e.preventDefault();
                        loadDocument(this.dataset.file);
                        if (window.innerWidth <= 768) {
                            sidebar.classList.remove('open');
                            sidebarOverlay.classList.remove('active');
                        }
                    });
                });

                initFolderToggle();
                initDragDrop();
                updateTagCloud();
            }
        });
    }

    // ---------- 更新标签云 ----------
    function updateTagCloud() {
        if (!tagCloud) return;
        const allLinks = docTreeEl.querySelectorAll('.menu__link');
        const tagMap = {};
        allLinks.forEach(link => {
            const tagBadge = link.querySelector('.tag-badge');
            if (tagBadge) {
                const tags = tagBadge.textContent.replace(/^#/, '').split(' #');
                tags.forEach(t => {
                    if (t.trim()) tagMap[t.trim()] = (tagMap[t.trim()] || 0) + 1;
                });
            }
        });
        const sortedTags = Object.keys(tagMap).sort();
        if (sortedTags.length === 0) {
            tagCloud.innerHTML = '<span style="color:var(--text-muted);font-size:0.78rem;padding:0 8px;">暂无标签</span>';
            return;
        }
        let html = '';
        sortedTags.forEach(tag => {
            const count = tagMap[tag];
            html += `<button class="tag-item" data-tag="${tag}">${tag} <span class="tag-count">${count}</span></button>`;
        });
        tagCloud.innerHTML = html;
        tagCloud.querySelectorAll('.tag-item').forEach(btn => {
            btn.addEventListener('click', function() {
                const tag = this.dataset.tag;
                navbarSearch.value = '#' + tag;
                loadDocList('#' + tag);
                this.classList.toggle('active');
            });
        });
    }

    function updateDocListActive(file) {
        docTreeEl.querySelectorAll('.menu__link').forEach(link => {
            link.classList.toggle('menu__link--active', link.dataset.file === file);
        });
    }

    // ---------- 更新目录 ----------
    function updateTOC(html) {
        if (!tocList) return;
        const temp = document.createElement('div');
        temp.innerHTML = html;
        const headings = temp.querySelectorAll('h2, h3');

        if (headings.length === 0) {
            tocList.innerHTML = '<li style="color:var(--text-muted);font-size:0.82rem;padding:4px 10px;">无章节</li>';
            return;
        }

        let html2 = '';
        headings.forEach(h => {
            const level = h.tagName.toLowerCase() === 'h2' ? 'toc-h2' : 'toc-h3';
            const text = h.textContent;
            html2 += `<li><a href="#" class="${level}">${text}</a></li>`;
        });
        tocList.innerHTML = html2;

        tocList.querySelectorAll('a').forEach((link, index) => {
            link.addEventListener('click', function(e) {
                e.preventDefault();
                const headings2 = markdownContent.querySelectorAll('h2, h3');
                if (headings2[index]) {
                    headings2[index].scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });
    }

    // ---------- 搜索 ----------
    let searchTimer;
    navbarSearch.addEventListener('input', function() {
        clearTimeout(searchTimer);
        const val = this.value.trim();
        this.classList.toggle('highlight', val.length > 0);
        searchTimer = setTimeout(() => loadDocList(val), 300);
    });

    // ---------- 图片放大 ----------
    function bindImageZoom() {
        document.querySelectorAll('#markdownContent img').forEach(img => {
            img.removeEventListener('click', handleImageClick);
            img.addEventListener('click', handleImageClick);
        });
    }
    function handleImageClick(e) {
        const src = this.getAttribute('src');
        if (!src) return;
        overlayImg.src = src;
        overlay.classList.add('active');
        document.body.style.overflow = 'hidden';
    }
    function closeImageOverlay() {
        overlay.classList.remove('active');
        document.body.style.overflow = '';
        setTimeout(() => { overlayImg.src = ''; }, 300);
    }
    overlayClose.addEventListener('click', closeImageOverlay);
    overlay.addEventListener('click', function(e) {
        if (e.target === this) closeImageOverlay();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeImageOverlay();
    });

    // ---------- 回到顶部 ----------
    window.addEventListener('scroll', function() {
        backToTop.classList.toggle('visible', window.scrollY > 300);
    });
    backToTop.addEventListener('click', function() {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    // ---------- 侧边栏 ----------
    sidebarToggle.addEventListener('click', function() {
        sidebar.classList.toggle('open');
        sidebarOverlay.classList.toggle('active');
    });
    sidebarOverlay.addEventListener('click', function() {
        sidebar.classList.remove('open');
        sidebarOverlay.classList.remove('active');
    });

    // ---------- 编辑器 ----------
    function toggleEditor() {
        if (!isLoggedIn) {
            showLoginModal();
            showToast('🔑 请先登录', 'info');
            return;
        }
        editorPanel.classList.toggle('open');
        if (editorPanel.classList.contains('open')) {
            initEditor(docContent.value);
            renderTagEditor();
            setTimeout(() => {
                if (easyMDE) {
                    easyMDE.codemirror.focus();
                }
            }, 300);
        } else {
            if (easyMDE && easyMDE.isSideBySideActive()) {
                easyMDE.toggleSideBySide();
            }
        }
    }
    editorToggleBtn.addEventListener('click', toggleEditor);
    editToggleBtn.addEventListener('click', toggleEditor);
    cancelEditBtn.addEventListener('click', function() {
        editorPanel.classList.remove('open');
        if (easyMDE && easyMDE.isSideBySideActive()) {
            easyMDE.toggleSideBySide();
        }
        loadDocument(currentFile);
    });

    // ---------- 快捷键 ----------
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 's') {
            e.preventDefault();
            if (editorPanel.classList.contains('open')) saveDocument();
        }
        if ((e.ctrlKey || e.metaKey) && e.key === '/') {
            e.preventDefault();
            navbarSearch.focus();
            navbarSearch.select();
        }
        if (e.key === 'Escape' && editorPanel.classList.contains('open')) {
            editorPanel.classList.remove('open');
            if (easyMDE && easyMDE.isSideBySideActive()) {
                easyMDE.toggleSideBySide();
            }
        }
        if (e.key === 'Escape' && overlay.classList.contains('active')) {
            closeImageOverlay();
        }
        if (e.key === 'Escape' && loginOverlay.classList.contains('active')) {
            hideLoginModal();
        }
    });

    // ---------- 按钮事件 ----------
    exportBtn.addEventListener('click', exportHTML);
    exportMdBtn.addEventListener('click', exportMD);
    newDocBtn.addEventListener('click', newDocument);
    newFolderBtn.addEventListener('click', newFolder);
    deleteDocBtn.addEventListener('click', deleteDocument);
    saveBtn.addEventListener('click', saveDocument);
    saveDocBtn.addEventListener('click', saveDocument);

    // ---------- 初始化 ----------
    function init() {
        apiRequest('get_all_tags', {}, function(result) {
            if (result.success) {
                window.__tagsData = result.tags || {};
            }
        });

        loadDocList('');
        setTimeout(() => {
            loadDocument(currentFile);
        }, 100);

        window.addEventListener('popstate', function(e) {
            if (e.state && e.state.file) loadDocument(e.state.file);
        });

        // 如果未登录，所有需要登录的按钮加锁样式
        if (!isLoggedIn) {
            document.querySelectorAll('.btn:disabled').forEach(btn => {
                btn.title = '需要登录才能操作';
            });
        }
    }

    const origLoad = loadDocument;
    loadDocument = function(file) {
        origLoad(file);
        setTimeout(() => {
            if (typeof hljs !== 'undefined') {
                document.querySelectorAll('#markdownContent pre code').forEach(block => {
                    hljs.highlightElement(block);
                });
            }
            bindImageZoom();
        }, 100);
    };

    if (document.readyState === 'complete') {
        init();
    } else {
        window.addEventListener('load', init);
    }

    window.__cms = { loadDocument, saveDocument, newDocument, deleteDocument, exportHTML, exportMD, importMD, showLoginModal };
})();
</script>
</body>
</html>