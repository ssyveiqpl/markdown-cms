<?php
// api.php - 完整版 API（支持标签、拖拽移动）

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit(0);

$mdDir = __DIR__ . '/md/';
if (!is_dir($mdDir)) mkdir($mdDir, 0755, true);

// 标签存储
$tagsFile = $mdDir . '.tags.json';
$tagsData = file_exists($tagsFile) ? json_decode(file_get_contents($tagsFile), true) : [];
if (!is_array($tagsData)) $tagsData = [];

// 最近编辑
$recentFile = $mdDir . '.recent.json';
$recentData = file_exists($recentFile) ? json_decode(file_get_contents($recentFile), true) : [];
if (!is_array($recentData)) $recentData = [];

// 图像库
$imagesDir = $mdDir . '.images/';
if (!is_dir($imagesDir)) mkdir($imagesDir, 0755, true);

// 版本控制存储
$versionsDir = $mdDir . '.versions/';
if (!is_dir($versionsDir)) mkdir($versionsDir, 0755, true);

$useParsedown = file_exists(__DIR__ . '/Parsedown.php');
if ($useParsedown) require_once __DIR__ . '/Parsedown.php';

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);
if (!$input) $input = $_POST ?: $_GET;

$action = $input['action'] ?? $_GET['action'] ?? $_POST['action'] ?? '';
$response = ['success' => false, 'message' => '未知操作'];

// ===== 工具函数 =====
function safeFilePath($name) {
    $name = preg_replace('/^(\.\.\/|\.\/)/', '', $name);
    $name = preg_replace('/\/+/', '/', $name);
    if (preg_match('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}\/.]/u', $name)) return false;
    if (!preg_match('/\.md$/', $name)) return false;
    return $name;
}

function getMdFiles($dir, $prefix = '') {
    $result = [];
    if (!is_dir($dir)) return $result;
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === '.tags.json' || $item === '.recent.json' || $item === '.image_list.json' || $item === '.versions' || $item === '.images') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            $result = array_merge($result, getMdFiles($path, $prefix . $item . '/'));
        } elseif (pathinfo($item, PATHINFO_EXTENSION) === 'md' && $item !== '.keep') {
            $result[] = $prefix . $item;
        }
    }
    return $result;
}

function createDir($path) {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

// ===== 处理请求 =====
switch ($action) {

    // ---------- 列表 ----------
    case 'list':
        $files = getMdFiles($mdDir);
        sort($files);
        if (!empty($input['filter']) || !empty($_GET['filter'])) {
            $filter = $input['filter'] ?? $_GET['filter'] ?? '';
            $files = array_filter($files, function($f) use ($filter) {
                return stripos($f, $filter) !== false;
            });
            $files = array_values($files);
        }
        $response = ['success' => true, 'files' => $files];
        break;

    // ---------- 加载 ----------
    case 'load':
        $file = $input['file'] ?? $_GET['file'] ?? '';
        $file = preg_replace('/^(\.\.\/|\.\/)/', '', $file);
        $file = basename($file);
        if (empty($file) || !preg_match('/\.md$/', $file)) {
            $response = ['success' => false, 'message' => '无效的文件名'];
            break;
        }
        $foundPath = null;
        $allFiles = getMdFiles($mdDir);
        foreach ($allFiles as $f) {
            if (basename($f) === $file) { $foundPath = $f; break; }
        }
        if (!$foundPath) {
            $response = ['success' => false, 'message' => '文件不存在'];
            break;
        }
        $fullPath = $mdDir . $foundPath;
        if (!file_exists($fullPath)) {
            $response = ['success' => false, 'message' => '文件不存在'];
            break;
        }
        $content = file_get_contents($fullPath);
        $title = pathinfo($file, PATHINFO_FILENAME);
        $html = '';
        if ($useParsedown) {
            $parsedown = new Parsedown();
            $parsedown->setSafeMode(true);
            $html = $parsedown->text($content);
        } else {
            $html = '<pre>' . htmlspecialchars($content) . '</pre>';
        }
        $response = [
            'success' => true,
            'content' => $content,
            'title' => $title,
            'file' => $file,
            'path' => $foundPath,
            'html' => $html
        ];
        break;

    // ---------- 保存 ----------
    case 'save':
        $file = $input['file'] ?? '';
        $title = $input['title'] ?? '';
        $content = $input['content'] ?? '';
        
        if (empty($file)) {
            $response = ['success' => false, 'message' => '文件名不能为空'];
            break;
        }
        
        $safeFile = preg_replace('/^(\.\.\/|\.\/)/', '', $file);
        $safeFile = preg_replace('/\/+/', '/', $safeFile);
        
        // 检查文件扩展名
        if (!preg_match('/\.md$/', $safeFile)) {
            $safeFile .= '.md';
        }
        
        $fullPath = $mdDir . $safeFile;
        createDir($fullPath);
        
        // 防止目录遍历攻击
        $realPath = realpath(dirname($fullPath));
        $realMdDir = realpath($mdDir);
        if ($realPath === false || strpos($realPath, $realMdDir) !== 0) {
            $response = ['success' => false, 'message' => '非法文件路径'];
            break;
        }
        
        file_put_contents($fullPath, $content);
        
        // 更新最近编辑
        $recentData = array_filter($recentData, function($f) use ($safeFile) { 
            return $f !== $safeFile; 
        });
        array_unshift($recentData, $safeFile);
        $recentData = array_slice(array_unique($recentData), 0, 10);
        file_put_contents($mdDir . '.recent.json', json_encode($recentData));
        
        $response = ['success' => true, 'message' => '保存成功', 'file' => basename($safeFile), 'path' => $safeFile];
        break;

    // ---------- 删除 ----------
    case 'delete':
        $file = $input['file'] ?? $_GET['file'] ?? '';
        $file = preg_replace('/^(\.\.\/|\.\/)/', '', $file);
        if (empty($file)) {
            $response = ['success' => false, 'message' => '文件名不能为空'];
            break;
        }
        $foundPath = null;
        $allFiles = getMdFiles($mdDir);
        foreach ($allFiles as $f) {
            if (basename($f) === $file) { $foundPath = $f; break; }
        }
        if (!$foundPath) {
            $response = ['success' => false, 'message' => '文件不存在'];
            break;
        }
        $fullPath = $mdDir . $foundPath;
        if (!file_exists($fullPath)) {
            $response = ['success' => false, 'message' => '文件不存在'];
            break;
        }
        unlink($fullPath);
        // 删除标签
        if (isset($tagsData[$file])) {
            unset($tagsData[$file]);
            file_put_contents($mdDir . '.tags.json', json_encode($tagsData));
        }
        // 删除最近记录
        $recentData = array_filter($recentData, function($f) use ($file) { return $f !== $file; });
        file_put_contents($mdDir . '.recent.json', json_encode($recentData));
        // 尝试删除空目录
        $dir = dirname($fullPath);
        if (is_dir($dir) && count(scandir($dir)) <= 2) rmdir($dir);
        $response = ['success' => true, 'message' => '删除成功'];
        break;

    // ---------- 获取标签 ----------
    case 'get_tags':
        $file = $input['file'] ?? $_GET['file'] ?? '';
        $file = basename($file);
        $tags = isset($tagsData[$file]) ? $tagsData[$file] : [];
        $response = ['success' => true, 'tags' => $tags];
        break;

    // ---------- 保存标签 ----------
    case 'save_tags':
        $file = $input['file'] ?? '';
        $file = basename($file);
        $tags = $input['tags'] ?? [];
        if (!is_array($tags)) $tags = [];
        $tags = array_values(array_unique(array_filter($tags, function($t) { return trim($t) !== ''; })));
        if (empty($file)) {
            $response = ['success' => false, 'message' => '文件名不能为空'];
            break;
        }
        $tagsData[$file] = $tags;
        file_put_contents($mdDir . '.tags.json', json_encode($tagsData));
        $response = ['success' => true, 'message' => '标签保存成功', 'tags' => $tags];
        break;

    // ---------- 获取所有标签 ----------
    case 'get_all_tags':
        $allTags = [];
        foreach ($tagsData as $file => $tags) {
            foreach ($tags as $tag) {
                if (!in_array($tag, $allTags)) $allTags[] = $tag;
            }
        }
        sort($allTags);
        $response = ['success' => true, 'tags' => $tagsData, 'allTags' => $allTags];
        break;

    // ---------- 获取最近编辑 ----------
    case 'get_recent':
        $response = ['success' => true, 'recent' => $recentData];
        break;

    // ---------- 版本控制 ----------
    case 'get_version':
        $file = $input['file'] ?? '';
        $file = basename($file);
        $version = $input['version'] ?? 'latest';
        
        if (empty($file)) {
            $response = ['success' => false, 'message' => '文件名不能为空'];
            break;
        }
        
        $fileVersionDir = $versionsDir . $file;
        if (!is_dir($fileVersionDir)) {
            $response = ['success' => false, 'message' => '文件暂无版本历史'];
            break;
        }
        
        $versionFile = $fileVersionDir . '/' . ($version === 'latest' ? 'latest.json' : ($version . '.json'));
        if (!file_exists($versionFile)) {
            $response = ['success' => false, 'message' => '版本不存在'];
            break;
        }
        
        $versionData = json_decode(file_get_contents($versionFile), true);
        $response = ['success' => true, 'version' => $versionData];
        break;

    case 'restore_version':
        $file = $input['file'] ?? '';
        $version = $input['version'] ?? 'latest';
        
        $file = basename($file);
        $fileVersionDir = $versionsDir . $file;
        $versionFile = $fileVersionDir . '/' . ($version === 'latest' ? 'latest.json' : ($version . '.json'));
        
        if (!file_exists($versionFile)) {
            $response = ['success' => false, 'message' => '版本文件不存在'];
            break;
        }
        
        $versionData = json_decode(file_get_contents($versionFile), true);
        
        if (!isset($versionData['content']) || !isset($versionData['timestamp'])) {
            $response = ['success' => false, 'message' => '版本数据无效'];
            break;
        }
        
        $fullPath = $mdDir . $file;
        createDir($fullPath);
        file_put_contents($fullPath, $versionData['content']);
        
        // 更新最近编辑
        $recentData = array_filter($recentData, function($f) use ($file) { return $f !== $file; });
        array_unshift($recentData, $file);
        $recentData = array_slice(array_unique($recentData), 0, 10);
        file_put_contents($mdDir . '.recent.json', json_encode($recentData));
        
        $response = ['success' => true, 'message' => '版本恢复成功', 'timestamp' => $versionData['timestamp']];
        break;

    case 'get_versions':
        $file = $input['file'] ?? '';
        $file = basename($file);
        
        $fileVersionDir = $versionsDir . $file;
        if (!is_dir($fileVersionDir)) {
            $response = ['success' => true, 'versions' => []];
            break;
        }
        
        $versionFiles = glob($fileVersionDir . '/*.json');
        $versions = [];
        
        foreach ($versionFiles as $versionFile) {
            $versionName = basename($versionFile, '.json');
            $versionData = json_decode(file_get_contents($versionFile), true);
            
            if ($versionName === 'latest') {
                $versionName = '最新版本';
            }
            
            $versions[] = [
                'name' => $versionName,
                'timestamp' => $versionData['timestamp'] ?? '',
                'content' => $versionData['content'] ?? '',
                'size' => strlen($versionData['content'] ?? ''),
                'changes' => $versionData['changes'] ?? ''
            ];
        }
        
        usort($versions, function($a, $b) {
            return strtotime($b['timestamp']) - strtotime($a['timestamp']);
        });
        
        $response = ['success' => true, 'versions' => $versions];
        break;

    // ---------- 导出/备份 ----------
    case 'export':
        $format = $input['format'] ?? $_GET['format'] ?? 'json';
        $includeContent = $input['includeContent'] ?? $_GET['includeContent'] ?? true;
        
        $allFiles = getMdFiles($mdDir);
        $backupData = [];
        
        foreach ($allFiles as $filePath) {
            $fullPath = $mdDir . $filePath;
            if (file_exists($fullPath)) {
                $content = file_get_contents($fullPath);
                $info = pathinfo($filePath);
                $fileInfo = [
                    'name' => $info['filename'],
                    'path' => $filePath,
                    'size' => filesize($fullPath),
                    'modified' => filemtime($fullPath),
                    'title' => $info['filename']
                ];
                
                if ($includeContent) {
                    $fileInfo['content'] = $content;
                    if ($useParsedown) {
                        $parsedown = new Parsedown();
                        $parsedown->setSafeMode(true);
                        $fileInfo['html'] = $parsedown->text($content);
                    } else {
                        $fileInfo['html'] = '<pre>' . htmlspecialchars($content) . '</pre>';
                    }
                }
                
                // 添加标签
                $fileName = basename($filePath);
                $fileInfo['tags'] = isset($tagsData[$fileName]) ? $tagsData[$fileName] : [];
                
                $backupData['files'][] = $fileInfo;
            }
        }
        
        // 添加元数据
        $backupData['metadata'] = [
            'version' => '1.0',
            'created' => date('Y-m-d H:i:s'),
            'totalFiles' => count($allFiles),
            'withContent' => $includeContent
        ];
        
        if ($format === 'html') {
            $html = '<!DOCTYPE html>'
                . '<html lang="zh-CN">'
                . '<head>'
                . '<meta charset="utf-8">'
                . '<title>Markdown 备份</title>'
                . '<style>'
                . 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 40px; line-height: 1.6; }'
                . 'h1 { color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }'
                . 'h2 { color: #34495e; margin-top: 30px; }'
                . '.file-section { margin-bottom: 40px; padding: 20px; border: 1px solid #e0e0e0; border-radius: 8px; background: #f9f9f9; }'
                . '.file-title { font-size: 1.4em; color: #2980b9; margin-bottom: 10px; }'
                . '.file-path { color: #7f8c8d; font-family: monospace; font-size: 0.9em; margin-bottom: 15px; }'
                . '.content { background: white; padding: 20px; border-radius: 4px; margin: 15px 0; white-space: pre-wrap; }'
                . '.tags { margin: 10px 0; }'
                . '.tag { display: inline-block; background: #e67e22; color: white; padding: 2px 8px; border-radius: 12px; margin: 2px; font-size: 0.85em; }'
                . '.metadata { background: #ecf0f1; padding: 20px; border-radius: 8px; margin-bottom: 30px; }'
                . '</style>'
                . '</head>'
                . '<body>'
                . '<h1>Markdown 备份</h1>'
                . '<div class="metadata">'
                . '<h2>元数据</h2>'
                . '<pre>' . json_encode($backupData['metadata'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . '</pre>'
                . '</div>';
                
            foreach ($backupData['files'] as $fileInfo) {
                $html .= '<div class="file-section">'
                    . '<div class="file-title">📄 ' . htmlspecialchars($fileInfo['name']) . '</div>'
                    . '<div class="file-path">📁 ' . htmlspecialchars($fileInfo['path']) . '</div>'
                    . '<div>📅 修改时间：' . date('Y-m-d H:i:s', $fileInfo['modified']) . '</div>'
                    . '<div>📊 文件大小：' . round($fileInfo['size'] / 1024, 2) . ' KB</div>'
                    . ($fileInfo['tags'] ? '<div class="tags">' . '<span class="tag">🏷️ 标签：</span>' : '')
                    . implode('', array_map(function($tag) {
                        return '<span class="tag">' . htmlspecialchars($tag) . '</span>';
                    }, $fileInfo['tags']))
                    . ($fileInfo['tags'] ? '</div>' : '')
                    . ($includeContent ? '<h3>📝 Markdown 内容：</h3><div class="content"><pre>' . htmlspecialchars($fileInfo['content']) . '</pre></div>' : '')
                    . ($includeContent ? '<h3>🌐 HTML 内容：</h3><div class="content">' . $fileInfo['html'] . '</div>' : '')
                    . '</div>';
            }
            
            $html .= '</body></html>';
            $response = ['success' => true, 'message' => 'HTML 备份生成成功', 'data' => $html, 'filename' => 'markdown-backup-' . date('Y-m-d-H-i-s') . '.html'];
        } elseif ($format === 'md') {
            $mdContent = '# Markdown 备份\n\n';
            $mdContent .= '生成时间：' . date('Y-m-d H:i:s') . '\n';
            $mdContent .= '总文件数：' . count($backupData['files']) . '\n\n';
            
            foreach ($backupData['files'] as $fileInfo) {
                $mdContent .= '## 📄 ' . $fileInfo['name'] . '\n';
                $mdContent .= '路径：`'. $fileInfo['path'] . '`\n';
                $mdContent .= '修改时间：' . date('Y-m-d H:i:s', $fileInfo['modified']) . '\n';
                $mdContent .= '文件大小：' . round($fileInfo['size'] / 1024, 2) . ' KB\n';
                
                if ($fileInfo['tags']) {
                    $mdContent .= '标签：' . implode(', ', $fileInfo['tags']) . '\n';
                }
                
                if ($includeContent) {
                    $mdContent .= '\n### 📝 Markdown 内容\n\n' . $fileInfo['content'] . '\n\n';
                }
                
                $mdContent .= '---\n\n';
            }
            
            $response = ['success' => true, 'message' => 'Markdown 备份生成成功', 'data' => $mdContent, 'filename' => 'markdown-backup-' . date('Y-m-d-H-i-s') . '.md'];
        } else {
            $response = ['success' => true, 'message' => 'JSON 备份生成成功', 'data' => $backupData, 'filename' => 'markdown-backup-' . date('Y-m-d-H-i-s') . '.json'];
        }
        break;

    // ---------- 搜索 ----------
    case 'search':
        $query = $input['query'] ?? $_GET['query'] ?? '';
        $filter = $input['filter'] ?? $_GET['filter'] ?? '';
        $includeContent = $input['includeContent'] ?? $_GET['includeContent'] ?? true;
        
        if (empty($query)) {
            $response = ['success' => false, 'message' => '请输入搜索关键词'];
            break;
        }
        
        $results = [];
        $allFiles = getMdFiles($mdDir);
        
        foreach ($allFiles as $filePath) {
            $fullPath = $mdDir . $filePath;
            if (file_exists($fullPath)) {
                $content = file_get_contents($fullPath);
                $fileName = basename($filePath);
                $title = pathinfo($fileName, PATHINFO_FILENAME);
                
                $matchScore = 0;
                $matchedContent = '';
                $matchedLines = [];
                
                if ($filter === 'all' || $filter === 'title') {
                    if (stripos($title, $query) !== false) {
                        $matchScore += 10;
                        if ($matchedContent === '') $matchedContent = $title;
                    }
                }
                
                if ($filter === 'all' || $filter === 'content') {
                    $contentLines = explode("\n", $content);
                    foreach ($contentLines as $lineNum => $line) {
                        if (stripos($line, $query) !== false) {
                            $matchScore += 3;
                            $matchedLines[] = [
                                'line' => $lineNum + 1,
                                'content' => $line,
                                'context' => trim($line)
                            ];
                        }
                    }
                }
                
                if ($filter === 'all') {
                    if (stripos($content, $query) !== false) {
                        $matchScore += 5;
                        if (empty($matchedContent)) {
                            $matchedContent = mb_substr($content, 0, 200) . (mb_strlen($content) > 200 ? '...' : '');
                        }
                    }
                }
                
                if ($matchScore > 0) {
                    $result = [
                        'path' => $filePath,
                        'name' => $fileName,
                        'title' => $title,
                        'score' => $matchScore,
                        'matchedContent' => $matchedContent,
                        'matchedLines' => $matchedLines,
                        'size' => filesize($fullPath),
                        'modified' => filemtime($fullPath)
                    ];
                    
                    if ($includeContent) {
                        if ($useParsedown) {
                            $parsedown = new Parsedown();
                            $parsedown->setSafeMode(true);
                            $result['html'] = $parsedown->text($content);
                        } else {
                            $result['html'] = '<pre>' . htmlspecialchars($content) . '</pre>';
                        }
                    }
                    
                    // 获取标签
                    $result['tags'] = isset($tagsData[$fileName]) ? $tagsData[$fileName] : [];
                    
                    $results[] = $result;
                }
            }
        }
        
        usort($results, function($a, $b) {
            return $b['score'] - $a['score'];
        });
        
        $response = [
            'success' => true,
            'query' => $query,
            'filter' => $filter,
            'total' => count($results),
            'results' => $results
        ];
        break;

    // ---------- 保存版本 ----------
    case 'save_version':
        $file = $input['file'] ?? '';
        $title = $input['title'] ?? '';
        $content = $input['content'] ?? '';
        $changes = $input['changes'] ?? '';
        $file = basename($file);
        
        if (empty($file) || !preg_match('/\.md$/', $file)) {
            $response = ['success' => false, 'message' => '无效的文件名'];
            break;
        }
        
        $fullPath = $mdDir . $file;
        if (!file_exists($fullPath)) {
            $response = ['success' => false, 'message' => '文件不存在'];
            break;
        }
        
        $fileVersionDir = $versionsDir . $file;
        if (!is_dir($fileVersionDir)) mkdir($fileVersionDir, 0755, true);
        
        $versionData = [
            'timestamp' => date('Y-m-d H:i:s'),
            'content' => $content,
            'changes' => $changes
        ];
        
        $versionFile = $fileVersionDir . '/latest.json';
        file_put_contents($versionFile, json_encode($versionData, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        
        $response = ['success' => true, 'message' => '版本保存成功', 'timestamp' => $versionData['timestamp']];
        break;

    // ---------- 上传图片 ----------
    case 'upload_image':
        if (!isset($_FILES['file'])) {
            $response = ['success' => false, 'message' => '未选择文件'];
            break;
        }
        
        $file = $_FILES['file'];
        $fileName = $file['name'] ?? '';
        $fileType = $file['type'] ?? '';
        $fileData = $file['tmp_name'] ?? '';
        
        if (empty($fileName) || empty($fileData)) {
            $response = ['success' => false, 'message' => '无效的文件'];
            break;
        }
        
        // 验证文件类型
        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml'];
        if (!in_array($fileType, $allowedTypes)) {
            $response = ['success' => false, 'message' => '不支持的文件类型，仅支持 JPEG、PNG、GIF、WebP 和 SVG'];
            break;
        }
        
        // 生成安全的文件名
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $baseName = pathinfo($fileName, PATHINFO_FILENAME);
        $safeBaseName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $baseName);
        $originalTime = date('Ymd_His');
        $safeFileName = $safeBaseName . '_' . $originalTime . '.' . $ext;
        
        // 检查文件大小（最大 5MB）
        $maxSize = 5 * 1024 * 1024;
        if (filesize($fileData) > $maxSize) {
            $response = ['success' => false, 'message' => '文件太大，最大支持 5MB'];
            break;
        }
        
        // 保存文件
        $targetPath = $imagesDir . $safeFileName;
        if (move_uploaded_file($fileData, $targetPath)) {
            // 获取图片信息
            $info = @getimagesize($targetPath);
            
            $imageInfo = [
                'name' => $safeFileName,
                'originalName' => $fileName,
                'path' => $safeFileName,
                'thumbnail' => 'thumb_' . $safeFileName,
                'size' => filesize($targetPath),
                'mimeType' => $fileType,
                'extension' => $ext,
                'width' => $info[0] ?? 0,
                'height' => $info[1] ?? 0,
                'uploaded' => date('Y-m-d H:i:s'),
                'alt' => ''
            ];
            
            // 保存到图像列表
            $imageListFile = $imagesDir . 'image_list.json';
            $imageList = file_exists($imageListFile) ? json_decode(file_get_contents($imageListFile), true) : [];
            $imageList[] = $imageInfo;
            file_put_contents($imageListFile, json_encode($imageList, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            
            $response = ['success' => true, 'message' => '上传成功', 'image' => $imageInfo];
        } else {
            $response = ['success' => false, 'message' => '文件上传失败'];
        }
        break;

    // ---------- 获取图片列表 ----------
    case 'get_images':
        $page = (int)($input['page'] ?? 1);
        $limit = (int)($input['limit'] ?? 20);
        $search = $input['search'] ?? '';
        
        $imageListFile = $imagesDir . 'image_list.json';
        $images = file_exists($imageListFile) ? json_decode(file_get_contents($imageListFile), true) : [];
        
        // 搜索过滤
        if (!empty($search)) {
            $images = array_filter($images, function($img) use ($search) {
                return stripos($img['name'], $search) !== false || 
                       stripos($img['originalName'], $search) !== false;
            });
        }
        
        // 分页
        $total = count($images);
        $offset = ($page - 1) * $limit;
        $images = array_slice($images, $offset, $limit);
        
        $response = [
            'success' => true,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'images' => $images
        ];
        break;

    // ---------- 删除图片 ----------
    case 'delete_image':
        $name = $input['name'] ?? '';
        
        if (empty($name)) {
            $response = ['success' => false, 'message' => '文件名不能为空'];
            break;
        }
        
        $imagePath = $imagesDir . $name;
        $thumbnailPath = $imagesDir . 'thumb_' . $name;
        
        if (file_exists($imagePath)) {
            unlink($imagePath);
        }
        
        if (file_exists($thumbnailPath)) {
            unlink($thumbnailPath);
        }
        
        // 从列表中删除
        $imageListFile = $imagesDir . 'image_list.json';
        $imageList = file_exists($imageListFile) ? json_decode(file_get_contents($imageListFile), true) : [];
        $imageList = array_filter($imageList, function($img) use ($name) {
            return $img['name'] !== $name && $img['thumbnail'] !== $name;
        });
        
        file_put_contents($imageListFile, json_encode(array_values($imageList), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        
        $response = ['success' => true, 'message' => '删除成功'];
        break;

    default:
        $response = ['success' => false, 'message' => '请指定 action 参数 (list/load/save/delete/get_tags/save_tags/get_all_tags/get_recent/export/search/save_version/get_version/restore_version/get_versions/upload_image/get_images/delete_image)'];
}

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);