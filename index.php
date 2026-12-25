<?php
$baseDir = '/var/www/html';
$file = $baseDir . '/data.json';
$uploadDir = '/icons/';
$bgFile = $baseDir . '/backgrounds/daily.jpg';

if (!is_dir($baseDir . $uploadDir)) mkdir($baseDir . $uploadDir, 0755, true);
if (!is_dir($baseDir . '/backgrounds/')) mkdir($baseDir . '/backgrounds/', 0755, true);

function resolveUrl($ico, $baseUrl, $target) {
    if (preg_match('~^https?://|data:~i', $ico)) return $ico;
    $p = parse_url($target);
    if (strpos($ico, '//') === 0) return ($p['scheme']??'http') . ':' . $ico;
    if (strpos($ico, '/') === 0) return $baseUrl . $ico;
    return rtrim($target, '/') . '/' . $ico;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action'])) {
    header('Content-Type: application/json');
    $raw = file_get_contents('php://input');

    if ($_GET['action'] === 'save') {
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) { echo json_encode(['status' => 'error']); exit; }
        $oldRaw = file_exists($file) ? file_get_contents($file) : '';
        if ($raw === $oldRaw) { echo json_encode(['status' => 'no_change']); exit; }
        file_put_contents($file, $raw, LOCK_EX);
        echo json_encode(['status' => 'ok']);
    } 
    elseif ($_GET['action'] === 'fetch_icon_list') {
        $target = json_decode($raw, true)['url'] ?? '';
        if (!preg_match('~^https?://~i', $target)) { $target = (preg_match('/^\d+$/', $target)) ? 'http://127.0.0.1:' . $target : 'http://' . $target; }
        $opts = ['http'=>['header'=>"User-Agent: Mozilla/5.0\r\n",'timeout'=>5], 'ssl'=>["verify_peer"=>false,"verify_peer_name"=>false]];
        $ctx = stream_context_create($opts);
        $html = @file_get_contents($target, false, $ctx);
        $p = parse_url($target);
        $baseUrl = ($p['scheme']??'http') . '://' . ($p['host']??'') . (isset($p['port'])?':'.$p['port']:'');
        $icons = [];
        if ($html) {
            if (preg_match_all('/<link\b[^>]*>/i', $html, $linkTags)) {
                foreach ($linkTags[0] as $tag) {
                    if (!preg_match('/\brel\s*=\s*["\']([^"\']*icon[^"\']*)["\']/i', $tag, $relM)) continue;
                    if (!preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $hrefM)) continue;
                    $href = html_entity_decode(trim($hrefM[1]), ENT_QUOTES);
                    $fullUrl = trim(resolveUrl($href, $baseUrl, $target));
                    if ($fullUrl !== '') $icons[] = $fullUrl;
                }
            }
        }
        $icons[] = $baseUrl . '/favicon.ico';
        $icons = array_values(array_unique(array_filter($icons, fn($u) => is_string($u) && trim($u) !== '')));
        echo json_encode(['status' => 'ok', 'icons' => $icons]);
        exit;
    }
    elseif ($_GET['action'] === 'download_icon') {
        $url = json_decode($raw, true)['url'] ?? '';
        if (!$url) { echo json_encode(['status' => 'error', 'msg' => 'empty url']); exit; }

        $img = false;

        if (preg_match('~^data:image/[a-zA-Z0-9.+-]+;base64,~i', $url)) {
            $comma = strpos($url, ',');
            $b64 = $comma !== false ? substr($url, $comma + 1) : '';
            $img = base64_decode($b64, true);
        }
        elseif (preg_match('~^data:image/[a-zA-Z0-9.+-]+,(.+)$~is', $url, $m)) {
            $img = rawurldecode($m[1]);
        }
        else {
            $url = preg_replace_callback('/(?:%[0-9a-f]{2})|[^\x21-\x7e]/i', function ($m) {
                return (isset($m[0][0]) && $m[0][0] === '%') ? $m[0] : rawurlencode($m[0]);
            }, $url);

            $opts = ['http' => [
                'header' => "User-Agent: Mozilla/5.0\r\nAccept: image/*,*/*;q=0.8\r\n",
                'timeout' => 10,
                'follow_location' => 1,
                'max_redirects' => 3
            ], 'ssl' => ["verify_peer" => false, "verify_peer_name" => false]];
            $ctx = stream_context_create($opts);
            $img = @file_get_contents($url, false, $ctx, 0, 5 * 1024 * 1024);
        }

        if (!$img || strlen($img) === 0) {
            echo json_encode(['status' => 'error', 'msg' => 'download failed']); exit;
        }

        $ext = 'png';
        $info = @getimagesizefromstring($img);
        if ($info && !empty($info[2])) {
            $typeMap = [1 => 'gif', 2 => 'jpg', 3 => 'png', 6 => 'bmp', 17 => 'ico', 18 => 'webp'];
            if (isset($typeMap[$info[2]])) $ext = $typeMap[$info[2]];
        } else {
            $head = ltrim(substr($img, 0, 512));
            if (stripos($head, '<svg') !== false || stripos($head, '<?xml') === 0) $ext = 'svg';
            elseif (substr($img, 0, 4) === "\x00\x00\x01\x00") $ext = 'ico';
            else { echo json_encode(['status' => 'error', 'msg' => 'not an image']); exit; }
        }

        $uniqueName = 'fav_' . substr(md5($url), 0, 8) . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (@file_put_contents($baseDir . $uploadDir . $uniqueName, $img) === false) {
            echo json_encode(['status' => 'error', 'msg' => 'write failed']); exit;
        }
        echo json_encode(['status' => 'ok', 'path' => $uploadDir . $uniqueName]);
        exit;
    }
    elseif ($_GET['action'] === 'upload') {
        if (isset($_FILES['image'])) {
            $n = 'up_'.time().'_' . bin2hex(random_bytes(4)) . '.' . pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
            if(move_uploaded_file($_FILES['image']['tmp_name'], $baseDir . $uploadDir . $n)) echo json_encode(['status' => 'ok', 'path' => $uploadDir . $n]);
        }
        exit;
    }
    elseif ($_GET['action'] === 'update_bg') {
        $api = "https://www.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN";
        $d = json_decode(@file_get_contents($api), true);
        if (isset($d['images'][0]['url'])) {
            $img = @file_get_contents("https://www.bing.com" . $d['images'][0]['url']);
            if ($img) { file_put_contents($bgFile, $img); echo json_encode(['status' => 'ok']); exit; }
        }
        echo json_encode(['status' => 'error']); exit;
    }
    exit;
}

$db = [["id" => "f_default", "name" => "默认", "sections" => [["id" => "s_def", "title" => "默认区块", "col" => 0, "items" => []]]]];
if (file_exists($file)) { $loaded = json_decode(file_get_contents($file), true); if (is_array($loaded)) $db = $loaded; }

function upgradeStructure(&$db) {
    foreach ($db as &$f) {
        if (!isset($f['id'])) $f['id'] = 'f_' . bin2hex(random_bytes(4));
        if (!isset($f['sections'])) { $f['sections'] = [['id' => 's_' . bin2hex(random_bytes(4)), 'title' => '默认区块', 'col' => 0, 'items' => isset($f['items']) ? $f['items'] : []]]; unset($f['items']); }
        foreach ($f['sections'] as &$s) {
            if (!isset($s['id'])) $s['id'] = 's_' . bin2hex(random_bytes(4));
            if (!isset($s['title'])) $s['title'] = '默认区块';
            if (!isset($s['col'])) $s['col'] = 0;
            if (!isset($s['items'])) $s['items'] = [];
            foreach ($s['items'] as &$item) {
                if (!isset($item['id'])) $item['id'] = 'i_' . bin2hex(random_bytes(4));
                if (!isset($item['type'])) $item['type'] = 'link';
                if ($item['type'] === 'folder') {
                    if (!isset($item['sections'])) { $item['sections'] = [['id' => 's_sub_' . bin2hex(random_bytes(4)), 'title' => '默认区块', 'col' => 0, 'items' => isset($item['children']) ? $item['children'] : []]]; unset($item['children']); }
                    $tempArr = [$item]; upgradeStructure($tempArr); $item = $tempArr[0];
                }
            }
        }
    }
}
upgradeStructure($db);
?>
<!DOCTYPE html>
<html lang="zh">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>ARM Dashboard</title>
    <style>
        :root { --glass: rgba(255, 255, 255, 0.88); --glass-strong: rgba(255, 255, 255, 0.95); --accent: #007bff; --danger: #ff4d4f; --success: #10b981; }
        body { margin: 0; font-family: system-ui, -apple-system, sans-serif; min-height: 100vh; background: url('/backgrounds/daily.jpg?t=<?=time()?>') no-repeat center center fixed; background-size: cover; user-select: none; overflow-x: hidden; }
        body::before { content: ''; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.15); backdrop-filter: blur(15px); z-index: -1; }
        .navbar { position: fixed; top: 0; width: 100%; height: 60px; background: var(--glass); display: flex; align-items: center; padding: 0 15px; box-sizing: border-box; z-index: 100; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .tabs { display: flex; gap: 8px; overflow-x: auto; flex: 1; scrollbar-width: none; }
        .tab { cursor: pointer; padding: 6px 18px; border-radius: 20px; font-size: 13px; background: rgba(0,0,0,0.05); white-space: nowrap; font-weight: bold; transition: 0.2s; }
        .tab.active { background: var(--accent); color: white; }
        .tab.drag-hover { background: rgba(0, 123, 255, 0.4) !important; color: white; transform: scale(1.05); }
        .container { max-width: 1000px; margin: 80px auto; padding: 0 15px; }
        .section-block { margin-bottom: 30px; transition: all 0.2s; border-radius: 16px; padding-bottom: 10px; }

        /* ===== 左右分栏布局 ===== */
        .split-row { display: flex; gap: 20px; align-items: flex-start; margin-bottom: 30px; }
        .split-row .section-block { flex: 1; min-width: 0; margin-bottom: 0; }
        .split-row .grid { grid-template-columns: repeat(auto-fill, minmax(84px, 1fr)); }
        .split-row .folder-grid { grid-template-columns: repeat(auto-fill, minmax(70px, 1fr)); }
        @media (max-width: 640px) {
            .split-row { flex-direction: column; gap: 0; }
            .split-row .section-block { margin-bottom: 30px; }
        }

        .section-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; padding: 8px 12px; border-radius: 12px; transition: all 0.2s; }
        .section-header.draggable { cursor: grab; background: rgba(255,255,255,0.1); backdrop-filter: blur(4px); }
        .section-header.draggable:active { cursor: grabbing; }
        .section-header.dragging { opacity: 0.4; }

        .section-title { font-size: 15px; font-weight: 700; color: #fff; text-shadow: 0 1px 3px rgba(0,0,0,0.3); letter-spacing: 0.5px; pointer-events: auto; cursor: pointer; }
        .col-tag { font-size: 9px; background: rgba(0,123,255,0.55); color: #fff; padding: 1px 6px; border-radius: 8px; margin-left: 6px; vertical-align: middle; }

        .section-actions { display: flex; gap: 8px; }
        .btn-icon { background: rgba(255,255,255,0.2); border: none; color: white; width: 28px; height: 28px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 14px; backdrop-filter: blur(4px); transition: 0.2s; }
        .btn-icon:hover { background: rgba(255,255,255,0.4); }

        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(90px, 1fr)); gap: 15px; min-height: 120px; transition: padding 0.15s; }
        body.dragging-item .grid, body.dragging-section .grid { padding-bottom: 100px; }
        .folder-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 8px; min-height: 120px; }
        .folder-grid .card { padding: 10px 2px; border-radius: 16px; }
        .folder-grid .card span { font-size: 11px; line-height: 1.2; }
        @media (max-width: 480px) { .folder-grid { overflow-x: auto; padding-bottom: 10px; } }

        .card { background: var(--glass); border-radius: 20px; text-align: center; padding: 15px 5px; cursor: pointer; border: 2.3px solid transparent; transition: all 0.2s; position: relative; }
        .card.pending-edit { border-color: var(--accent) !important; background: rgba(0,123,255,0.15) !important; transform: scale(1.05); }
        .card.selected { border-color: var(--danger) !important; background: rgba(255,77,79,0.15) !important; transform: scale(0.95); }
        .card.multi-drag-src { border-color: var(--success) !important; }
        /* 拖动悬停专区时的高亮样式 */
        .card.drag-hover { background: rgba(0, 123, 255, 0.25) !important; border-color: var(--accent) !important; transform: scale(1.03); box-shadow: 0 0 0 3px rgba(0,123,255,0.3); }
        .edit-badge { position: absolute; top: -6px; right: -6px; width: 26px; height: 26px; border-radius: 50%; display: none; align-items: center; justify-content: center; font-size: 14px; border: 2px solid white; z-index: 11; }
        .card.pending-edit .edit-badge { display: flex; background: var(--accent); color: white; }
        .card.selected .edit-badge { display: flex; background: var(--danger); color: white; }
        .card img { width: 45px; height: 45px; border-radius: 12px; margin-bottom: 5px; pointer-events: none; object-fit: cover; background: #fff; }
        .card span { display: block; font-size: 12px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #222; pointer-events: none; }
        .add-card { border: 2px dashed rgba(255,255,255,0.6) !important; background: rgba(255,255,255,0.3) !important; display:flex; flex-direction:column; align-items:center; justify-content:center; color:#fff; font-size:24px; font-weight:bold; text-shadow: 0 1px 2px rgba(0,0,0,0.2); }
        .add-card span { font-size: 11px; margin-top: 4px; font-weight: 600; }

        .drop-target { outline: 3px dashed var(--accent) !important; outline-offset: -3px; background: rgba(0, 123, 255, 0.15) !important; }
        .card.dragging, .section-header.dragging { opacity: 0.4; }
        .marquee { position: fixed; border: 2px dashed var(--accent); background: rgba(0, 123, 255, 0.1); z-index: 999; pointer-events: none; display: none; }

        .folder-icon-preview { width: 45px; height: 45px; display: grid; grid-template-columns: 1fr 1fr; grid-template-rows: 1fr 1fr; gap: 3px; padding: 4px; background: rgba(255,255,255,0.9); border-radius: 12px; box-sizing: border-box; margin: 0 auto 5px; pointer-events: none; }
        .folder-icon-preview.modal-preview { width: 55px; height: 55px; padding: 6px; gap: 4px; margin-bottom: 15px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .folder-icon-preview img { width: 100%; height: 100%; border-radius: 4px; object-fit: cover; background: #e5e7eb; }

        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); z-index: 1000; align-items: center; justify-content: center; backdrop-filter: blur(8px); opacity: 0; transition: opacity 0.2s ease; }
        .modal.show { display: flex; opacity: 1; }
        .modal-content { background: white; padding: 25px; border-radius: 28px; width: 85%; max-width: 380px; transform: scale(0.95); transition: transform 0.2s ease; box-shadow: 0 15px 40px rgba(0,0,0,0.2); max-height: 90vh; overflow-y: auto; }
        .modal.show .modal-content { transform: scale(1); }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-size: 11px; color: #888; margin: 0 0 5px 5px; font-weight: bold; }
        .form-group input[type=text], .form-group input[type=file], .form-group select { width: 100%; padding: 12px; border: 1px solid #f0f0f0; border-radius: 14px; box-sizing: border-box; outline: none; background: #f9f9f9; font-size: 14px; transition: border-color 0.2s, background 0.2s; }
        @keyframes shake { 0%,100% { transform: translateX(0); } 20%,60% { transform: translateX(-6px); } 40%,80% { transform: translateX(6px); } }
        .field-shake { animation: shake 0.4s ease-in-out; border-color: var(--danger) !important; background: rgba(255,77,79,0.08) !important; }
        .req-star { color: var(--danger); margin-left: 2px; }
        .btn { border: none; padding: 11px 18px; border-radius: 14px; cursor: pointer; font-weight: bold; font-size: 13px; transition: 0.2s; }
        .btn:active { transform: scale(0.96); }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-p { background: var(--accent); color: white; }
        .btn-s { background: #f2f2f2; color: #555; }
        .btn-d { background: var(--danger); color: white; }
        .btn-move { background: rgba(255,255,255,0.2); color: #333; backdrop-filter: blur(4px); }
        .btn-move.active { background: var(--success); color: white; }

        /* ===== 统一弹窗 UI（可复用） ===== */
        .dlg-actions { display: flex; gap: 10px; margin-top: 18px; }
        .dlg-actions .btn { flex: 1; }
        .dlg-msg { color: #555; line-height: 1.6; font-size: 14px; margin: 8px 0; }
        .dlg-subtitle { font-size: 12px; color: #888; margin: -8px 0 12px; }
        .mgr-row { display: flex; align-items: center; justify-content: space-between; padding: 10px 12px; background: #f9f9f9; border-radius: 12px; margin-bottom: 8px; gap: 8px; }
        .mgr-row .mgr-name { font-weight: bold; font-size: 14px; max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .mgr-row select { padding: 6px 8px; border: 1px solid #eee; border-radius: 10px; font-size: 12px; background: #fff; outline: none; }
        .radio-row { display: flex; gap: 14px; padding: 4px 2px 8px; }
        .radio-opt { display: flex !important; align-items: center; gap: 6px; font-size: 13px !important; color: #444 !important; font-weight: 600 !important; cursor: pointer; margin: 0 !important; }
        .radio-opt input { accent-color: var(--accent); width: 16px; height: 16px; cursor: pointer; }

        #adminPanel { display: none; background: var(--glass); padding: 15px; border-radius: 22px; margin-bottom: 20px; gap: 10px; border: 1px solid rgba(255,255,255,0.5); flex-wrap: wrap; }
        #drawer { position: fixed; top: 0; right: -340px; width: 320px; height: 100vh; background: rgba(255,255,255,0.95); backdrop-filter: blur(20px); z-index: 2000; transition: right 0.3s cubic-bezier(0.4, 0, 0.2, 1); box-shadow: -5px 0 25px rgba(0,0,0,0.1); padding: 25px; box-sizing: border-box; display: flex; flex-direction: column; gap: 15px; }
        #drawer.open { right: 0; }
        #drawerOverlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.3); z-index: 1999; display: none; backdrop-filter: blur(4px); }
        #drawerOverlay.show { display: block; }
        .drop-zone { border: 2px dashed #ccc; border-radius: 16px; padding: 25px 15px; text-align: center; color: #666; cursor: pointer; transition: all 0.2s; background: #fafafa; }
        .drop-zone:hover, .drop-zone.drag-over { border-color: var(--accent); background: rgba(0,123,255,0.05); color: var(--accent); }
        #backBtn.drag-hover { background: rgba(0, 123, 255, 0.2) !important; border-color: var(--accent) !important; transform: scale(1.05); }

        .toast { position: fixed; top: 80px; left: 50%; transform: translateX(-50%) translateY(-20px); background: rgba(0,0,0,0.85); color: white; padding: 12px 24px; border-radius: 24px; font-size: 14px; font-weight: 500; z-index: 3000; opacity: 0; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); pointer-events: none; backdrop-filter: blur(8px); box-shadow: 0 4px 15px rgba(0,0,0,0.2); }
        .toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
        .toast.error { background: rgba(255, 77, 79, 0.95); }
        .toast.success { background: rgba(16, 185, 129, 0.95); }

        .icon-picker-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 15px; max-height: 200px; overflow-y: auto; padding: 5px; }
        .icon-picker-item { width: 100%; aspect-ratio: 1; border: 2px solid #eee; border-radius: 12px; cursor: pointer; transition: all 0.2s; display: flex; align-items: center; justify-content: center; background: #f9f9f9; overflow: hidden; }
        .icon-picker-item:hover { border-color: #ccc; transform: scale(1.05); }
        .icon-picker-item.selected { border-color: var(--accent); background: rgba(0,123,255,0.1); box-shadow: 0 0 0 3px rgba(0,123,255,0.2); }
        .icon-picker-item img { width: 80%; height: 80%; object-fit: contain; }
    </style>
</head>
<body onclick="handleBodyClick(event)">

<div class="navbar">
    <div class="tabs" id="tabBar"></div>
    <div style="display:flex; gap:8px;">
        <button class="btn btn-move" id="moveBtn" onclick="toggleMoveMode()">移动</button>
        <button class="btn btn-d" id="delBtn" style="display:none" onclick="batchDelConfirm()">删除</button>
        <button class="btn btn-s" id="modeBtn" onclick="toggleEditMode()">管理</button>
        <button class="btn btn-s" onclick="toggleDrawer()">☰</button>
    </div>
</div>

<div class="container" id="mainContainer">
    <div id="adminPanel">
        <button class="btn btn-p" onclick="openAddModal()">+ 添加</button>
        <button class="btn btn-s" onclick="openFolderMgr()">分栏管理</button>
        <button class="btn btn-s" onclick="openSectionMgr()">区块管理</button>
        <button class="btn btn-s" onclick="updateWallpaper()">更新壁纸</button>
    </div>
    <div id="contentArea"></div>
</div>

<div class="marquee" id="marquee"></div>
<div class="toast" id="toast"></div>
<div class="modal" id="uiModal"><div class="modal-content" id="uiModalBody"></div></div>

<div id="drawerOverlay" onclick="toggleDrawer()"></div>
<div id="drawer">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <h3 style="margin:0;font-size:18px;">🗂️ 数据管理</h3>
        <button class="btn btn-s" style="padding:6px 12px;" onclick="toggleDrawer()">✕</button>
    </div>
    <button class="btn btn-p" onclick="exportData()">📤 一键导出 JSON</button>
    <div class="drop-zone" id="dropZone" onclick="document.getElementById('importFile').click()">
        <div style="font-size:24px;margin-bottom:8px;">📥</div>
        <div style="font-weight:bold;">点击 或 拖拽</div>
        <div style="font-size:12px;margin-top:4px;">JSON 文件到此处导入</div>
        <input type="file" id="importFile" accept=".json" style="display:none" onchange="importData(this.files[0])">
    </div>
</div>

<script>
    let db = <?php echo json_encode($db); ?>;
    let lastSavedDbString = JSON.stringify(db);
    let saveTimer = null;

    let activeIdx = parseInt(localStorage.getItem('activeIdx')) || 0;
    if (activeIdx >= db.length) activeIdx = 0;
    let activeFolder = null;

    let isEditMode = false;
    let isMoveMode = false;

    let pendingEditItem = null;
    let selectedIds = new Set();
    let lastClickedId = null;

    let pickerStats = null;

    let isMarqueeActive = false;
    let marqueeStartX = 0, marqueeStartY = 0;

    let dragType = null;
    let currentlyDraggedId = null;
    let currentlyDraggedSectionId = null;
    let draggedIds = [];
    let isDropped = false;

    let tabHoverTimer = null;
    let currentHoverTabIdx = -1;
    let backHoverTimer = null;
    let currentHoverBack = false;

    // ===== 拖动体验优化相关变量 =====
    const HOVER_DELAY = 500;          // 统一悬停延迟（ms），tab/返回/进入专区共用
    let folderHoverTimer = null;      // 专区悬停定时器
    let currentHoverFolderId = null;  // 当前悬停的专区ID
    let currentScrollSpeed = 15;      // 当前滚动速度（动态）
    let currentScrollDirection = 0;   // 当前滚动方向（-1/0/1）

    const EDGE_THRESHOLD = 120;       // 边缘触发区域（像素）
    const MAX_SCROLL_SPEED = 25;      // 最大滚动速度（px/帧）
    const MIN_SCROLL_SPEED = 5;       // 最小滚动速度（px/帧）

    let scrollInterval = null;

    // 变速自动滚动：direction=-1向上/+1向下，speed为每帧滚动像素数
    function startAutoScroll(direction, speed) {
        currentScrollDirection = direction;
        currentScrollSpeed = speed !== undefined ? speed : 15;
        if (scrollInterval) return; // 已存在则只更新速度/方向
        scrollInterval = setInterval(() => {
            if (currentScrollDirection !== 0) {
                window.scrollBy(0, currentScrollDirection * currentScrollSpeed);
            }
        }, 16);
    }
    function stopAutoScroll() {
        if (scrollInterval) { clearInterval(scrollInterval); scrollInterval = null; }
        currentScrollDirection = 0;
    }

    // 根据鼠标距边缘距离计算滚动速度（越靠近边缘越快，有上下限）
    function calcEdgeScrollSpeed(mousePos, edgeThreshold) {
        const ratio = 1 - (mousePos / edgeThreshold); // 0(阈值边界) ~ 1(紧贴边缘)
        const speed = MIN_SCROLL_SPEED + (MAX_SCROLL_SPEED - MIN_SCROLL_SPEED) * Math.pow(ratio, 1.5);
        return Math.round(Math.min(MAX_SCROLL_SPEED, Math.max(MIN_SCROLL_SPEED, speed)));
    }

    function showToast(msg, type = 'info') {
        const toast = document.getElementById('toast');
        toast.innerText = msg;
        toast.className = 'toast ' + type;
        setTimeout(() => toast.classList.add('show'), 10);
        setTimeout(() => toast.classList.remove('show'), 3000);
    }

    function shakeField(el) {
        if (!el) return;
        el.classList.remove('field-shake');
        void el.offsetWidth;
        el.classList.add('field-shake');
        setTimeout(() => el.classList.remove('field-shake'), 600);
        try { el.focus(); } catch (e) {}
    }

    function escHtml(s) { return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

    /* ================= 统一风格弹窗 UI（可复用） ================= */
    function dlgShell(title, titleColor, bodyHtml, actionsHtml) {
        return `<h3 style="margin-top:0;color:${titleColor || '#222'}">${title}</h3>${bodyHtml}<div class="dlg-actions">${actionsHtml}</div>`;
    }
    function openAlert(title, msg, color = 'var(--danger)') {
        showUI(dlgShell(`⚠️ ${title}`, color, `<p class="dlg-msg">${msg}</p>`, `<button class="btn btn-p" onclick="closeUI()">知道了</button>`));
    }
    function showError(msg) { openAlert('提示', msg); }
    function openConfirm({ title = '确认操作', message = '', danger = true, confirmText = '确定', cancelText = '取消', onOk }) {
        window.__confirmOk = onOk;
        showUI(dlgShell(title, danger ? 'var(--danger)' : '#222', `<p class="dlg-msg">${message}</p>`,
            `<button class="btn btn-s" onclick="closeUI()">${cancelText}</button>
             <button class="btn ${danger ? 'btn-d' : 'btn-p'}" onclick="if(window.__confirmOk()!==false)closeUI()">${confirmText}</button>`));
    }
    function openPrompt({ title = '输入', label = '内容', value = '', maxlength = 7, placeholder = '', confirmText = '确定', onOk }) {
        window.__promptOk = onOk;
        showUI(dlgShell(title, '#222',
            `<div class="form-group"><label>${label}<span class="req-star">*</span></label>
             <input type="text" id="pInput" value="${escHtml(value)}" maxlength="${maxlength}" placeholder="${escHtml(placeholder)}"></div>`,
            `<button class="btn btn-s" onclick="closeUI()">取消</button>
             <button class="btn btn-p" onclick="submitPrompt()">${confirmText}</button>`));
        setTimeout(() => {
            const el = document.getElementById('pInput');
            if (el) { el.focus(); el.select(); el.addEventListener('keydown', e => { if (e.key === 'Enter') submitPrompt(); }); }
        }, 60);
    }
    function submitPrompt() {
        const el = document.getElementById('pInput');
        if (window.__promptOk(el.value.trim()) !== false) closeUI();
    }

    /* ================= 数据结构升级 ================= */
    function upgradeStructureJS(data) {
        if (!Array.isArray(data)) return;
        data.forEach(f => {
            if (!f.id) f.id = 'f_' + Math.random().toString(36).substr(2, 9);
            if (!f.sections) { f.sections = [{ id: 's_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: f.items || [] }]; delete f.items; }
            f.sections.forEach(s => {
                if (!s.id) s.id = 's_' + Math.random().toString(36).substr(2, 9);
                if (!s.title) s.title = '默认区块';
                if (s.col === undefined) s.col = 0;
                if (!s.items) s.items = [];
                s.items.forEach(item => {
                    if (!item.id) item.id = 'i_' + Math.random().toString(36).substr(2, 9);
                    if (!item.type) item.type = 'link';
                    if (item.type === 'folder') {
                        if (!item.sections) { item.sections = [{ id: 's_sub_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: item.children || [] }]; delete item.children; }
                        upgradeStructureJS([item]);
                    }
                });
            });
        });
    }

    function getCurrentContext() { return activeFolder ? activeFolder : db[activeIdx]; }
    function findItemById(id, context = db) {
        for (let ctx of context) {
            if (ctx.sections) {
                for (let s of ctx.sections) {
                    for (let item of s.items) {
                        if (item.id === id) return item;
                        if (item.type === 'folder') { const found = findItemById(id, [item]); if (found) return found; }
                    }
                }
            }
        }
        return null;
    }
    function findContainerOfSection(sectionId) {
        for (let f of db) {
            if (f.sections.some(s => s.id === sectionId)) return f;
            for (let s of f.sections) {
                for (let item of s.items) {
                    if (item.type === 'folder' && item.sections.some(s => s.id === sectionId)) return item;
                }
            }
        }
        return null;
    }
    function findSectionById(sectionId) {
        for (let f of db) {
            for (let s of f.sections) {
                if (s.id === sectionId) return s;
                for (let item of s.items) {
                    if (item.type === 'folder' && item.sections) {
                        for (let subS of item.sections) { if (subS.id === sectionId) return subS; }
                    }
                }
            }
        }
        return null;
    }

    function renderFolderIconHTML(folderItem, sizeClass = '') {
        let allItems = [];
        if (folderItem && folderItem.sections) folderItem.sections.forEach(s => { allItems = allItems.concat(s.items); });
        let iconsHtml = '';
        for (let i = 0; i < 4; i++) {
            const item = allItems[i];
            let src = item ? (item.icon || '/icons/default.png') : '';
            if (src && !src.startsWith('http') && !src.startsWith('data:') && !src.startsWith('/')) src = '/' + src.replace(/^\//, '');
            iconsHtml += `<img src="${src}" onerror="this.style.visibility='hidden'">`;
        }
        return `<div class="folder-icon-preview ${sizeClass}">${iconsHtml}</div>`;
    }

    function renderTabs() {
        const bar = document.getElementById('tabBar');
        bar.innerHTML = db.map((f, i) => `<div class="tab ${i===activeIdx?'active':''}" onclick="switchFolder(${i})" ondblclick="openRenameModal(${i})">${f.name}</div>`).join('') + `<div class="tab" onclick="openAddFolderModal()">+</div>`;
    }

    /* ================= 渲染（含左右分栏） ================= */
    function sectionBlockHtml(section) {
        const ctx = getCurrentContext();
        const sectionHeaderDragAttr = isMoveMode ? `draggable="true" ondragstart="handleSectionDS(event, '${section.id}')" ondragend="this.classList.remove('dragging')"` : '';
        const sectionGridDropAttr = isMoveMode ? `ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)" ondrop="handleDropOnGrid(event, '${section.id}')"` : '';
        const sectionHeaderDropAttr = isMoveMode ? `ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)" ondrop="handleDropOnSectionHeader(event, '${section.id}')"` : '';

        let html = `<div class="section-block"><div class="section-header ${isMoveMode ? 'draggable' : ''}" id="sec-head-${section.id}" ${sectionHeaderDragAttr} ${sectionHeaderDropAttr}>`;
        const titleDblClick = isEditMode ? `ondblclick="event.stopPropagation();editSection('${section.id}')"` : '';
        const colTag = section.col === 1 ? '<span class="col-tag">左栏</span>' : section.col === 2 ? '<span class="col-tag">右栏</span>' : '';
        html += `<span class="section-title" ${titleDblClick} oncontextmenu="event.preventDefault();event.stopPropagation();editSection('${section.id}')">${section.title}${colTag}</span>`;

        if (isEditMode) {
            html += `<div class="section-actions">`;
            html += `<button class="btn-icon" title="切换分栏：全宽→左栏→右栏" onclick="event.stopPropagation();cycleSectionCol('${section.id}')">⇄</button>`;
            html += `<button class="btn-icon" onclick="event.stopPropagation();editSection('${section.id}')">✎</button>`;
            if (ctx.sections.length > 1) html += `<button class="btn-icon" style="background:rgba(255,77,79,0.2);color:#ff4d4f;" onclick="event.stopPropagation();deleteSection('${section.id}')">🗑</button>`;
            html += `</div>`;
        }
        html += `</div>`;

        html += `<div class="${activeFolder ? 'grid folder-grid' : 'grid'}" id="section-${section.id}" ${sectionGridDropAttr}>`;
        section.items.forEach(item => {
            const isPending = pendingEditItem === item;
            const isSelected = selectedIds.has(item.id);
            const isFolder = item.type === 'folder';
            const iconHtml = isFolder ? renderFolderIconHTML(item) : `<img src="${item.icon || '/icons/default.png'}">`;
            const itemDragAttr = isMoveMode ? `draggable="true" ondragstart="handleItemDS(event, '${item.id}')"` : '';
            let cardDropAttr = '';
            if (isMoveMode) cardDropAttr = `ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)" ondrop="handleDropOnCard(event, '${item.id}', '${section.id}', '${isFolder ? 'folder' : 'link'}')"`;

            html += `<div class="card ${isPending?'pending-edit':''} ${isSelected?'selected':''}" data-id="${item.id}" ${itemDragAttr} ${cardDropAttr} onclick="handleIconClick(event, '${item.id}')" oncontextmenu="handleIconContext(event, '${item.id}')">`;
            html += `<div class="edit-badge">✎</div>${iconHtml}<span>${item.name}</span>`;
            if (isFolder) html += `<div style="position:absolute;bottom:4px;right:4px;font-size:8px;background:rgba(0,0,0,0.5);color:white;padding:1px 4px;border-radius:3px;font-weight:bold;">专区</div>`;
            html += `</div>`;
        });
        if (isEditMode && !isMoveMode) html += `<div class="card add-card" onclick="openAddModalToSection('${section.id}')">+<span>添加</span></div>`;
        html += `</div></div>`;
        return html;
    }

    function renderContent() {
        if (!isMoveMode) document.body.classList.remove('dragging-item', 'dragging-section');
        const ctx = getCurrentContext();
        const isRoot = activeFolder === null;
        const container = document.getElementById('contentArea');
        let html = '';

        if (!isRoot) {
            const backDropAttr = isMoveMode ? `ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)" ondrop="handleDropOnBack(event)"` : '';
            html += `<div class="section-block" style="text-align:center;margin-bottom:20px;"><button class="btn btn-s" id="backBtn" onclick="activeFolder=null; renderContent();" style="padding:8px 20px;" ${backDropAttr}>🔙 返回上级分栏</button></div>`;
        }

        let i = 0;
        while (i < ctx.sections.length) {
            const s = ctx.sections[i];
            if (s.col === 1) {
                const n = ctx.sections[i + 1];
                if (n && n.col === 2) { html += `<div class="split-row">${sectionBlockHtml(s)}${sectionBlockHtml(n)}</div>`; i += 2; continue; }
                html += `<div class="split-row">${sectionBlockHtml(s)}</div>`; i += 1; continue;
            }
            if (s.col === 2) { html += `<div class="split-row">${sectionBlockHtml(s)}</div>`; i += 1; continue; }
            html += sectionBlockHtml(s); i += 1;
        }

        if (isEditMode && !isMoveMode) {
            html += `<div class="section-block" style="text-align:center;margin-top:10px;">
                <button class="btn" onclick="addNewSection()" style="border:2px dashed rgba(255,255,255,0.6);background:rgba(255,255,255,0.2);color:#fff;width:100%;padding:14px;border-radius:16px;font-weight:bold;backdrop-filter:blur(4px);font-size:14px;">+ 添加新区块</button>
            </div>`;
        }

        container.innerHTML = html;
        updateDelBtn();
    }

    /* ================= 选择逻辑（编辑/移动共用） ================= */
    function applySelect(e, id, openOnSecondClick) {
        const isShift = e.shiftKey;
        if (isShift && lastClickedId) {
            const items = getCurrentContext().sections.flatMap(s => s.items);
            const startIdx = items.findIndex(i => i.id === lastClickedId);
            const endIdx = items.findIndex(i => i.id === id);
            if (startIdx !== -1 && endIdx !== -1) {
                const min = Math.min(startIdx, endIdx), max = Math.max(startIdx, endIdx);
                for (let k = min; k <= max; k++) selectedIds.add(items[k].id);
            }
            pendingEditItem = null;
            return false;
        }
        if (openOnSecondClick && selectedIds.has(id) && selectedIds.size === 1 && lastClickedId === id) {
            selectedIds.clear(); pendingEditItem = null; renderContent();
            openAddModal(findItemById(id));
            return true;
        }
        if (selectedIds.has(id)) selectedIds.delete(id); else selectedIds.add(id);
        lastClickedId = id; pendingEditItem = null;
        return false;
    }

    function handleIconClick(e, id) {
        e.stopPropagation();
        const item = findItemById(id);
        if (!item) return;

        if (isMoveMode) { applySelect(e, id, false); renderContent(); return; }

        if (isEditMode) {
            if (applySelect(e, id, true)) return;
            renderContent();
        } else {
            if (item.type === 'folder') { activeFolder = item; renderContent(); }
            else {
                let url = item.url;
                if (/^\d+$/.test(url)) url = window.location.protocol + '//' + window.location.hostname + ':' + url;
                else if (!url.includes('://')) url = 'http://' + url;
                window.open(url, '_blank');
            }
        }
    }

    function handleIconContext(e, id) {
        e.preventDefault(); e.stopPropagation();
        const item = findItemById(id);
        if (!item) return;
        openAddModal(item);
    }

    function handleBodyClick(e) {
        if (!e.target.closest('.card') && !e.target.closest('.modal') && !e.target.closest('.btn') && !e.target.closest('.navbar') && pendingEditItem !== null) {
            pendingEditItem = null; renderContent();
        }
    }

    document.addEventListener('mousedown', (e) => {
        if (!isEditMode && !isMoveMode) return;
        if (e.button !== 0) return;
        if (e.target.closest('.card') || e.target.closest('.btn') || e.target.closest('.modal') || e.target.closest('.navbar') || e.target.closest('.section-header') || e.target.closest('#backBtn')) return;

        isMarqueeActive = true; marqueeStartX = e.clientX; marqueeStartY = e.clientY;
        const marqueeEl = document.getElementById('marquee');
        marqueeEl.style.display = 'block'; marqueeEl.style.left = e.clientX + 'px'; marqueeEl.style.top = e.clientY + 'px';
        marqueeEl.style.width = '0px'; marqueeEl.style.height = '0px';

        selectedIds.clear(); pendingEditItem = null;
        document.querySelectorAll('.card').forEach(c => c.classList.remove('selected', 'pending-edit'));
        updateDelBtn();
    });

    document.addEventListener('mousemove', (e) => {
        if (!isMarqueeActive) return;
        const x = Math.min(e.clientX, marqueeStartX); const y = Math.min(e.clientY, marqueeStartY);
        const w = Math.abs(e.clientX - marqueeStartX); const h = Math.abs(e.clientY - marqueeStartY);
        const marqueeEl = document.getElementById('marquee');
        marqueeEl.style.left = x + 'px'; marqueeEl.style.top = y + 'px'; marqueeEl.style.width = w + 'px'; marqueeEl.style.height = h + 'px';

        const marqueeRect = { left: x, top: y, right: x + w, bottom: y + h };
        document.querySelectorAll('.card').forEach(card => {
            const rect = card.getBoundingClientRect();
            if (!(rect.right < marqueeRect.left || rect.left > marqueeRect.right || rect.bottom < marqueeRect.top || rect.top > marqueeRect.bottom)) {
                const id = card.getAttribute('data-id');
                if (id) { selectedIds.add(id); card.classList.add('selected'); card.classList.remove('pending-edit'); }
            }
        });
        pendingEditItem = null; updateDelBtn();
    });

    document.addEventListener('mouseup', () => {
        if (isMarqueeActive) { isMarqueeActive = false; document.getElementById('marquee').style.display = 'none'; updateDelBtn(); }
    });

    function batchDelConfirm() {
        if (selectedIds.size === 0) return;
        openConfirm({ title: '批量删除', message: `确认删除选中的 <b>${selectedIds.size}</b> 个项目吗？`, confirmText: '确定删除', onOk: actBatchDel });
    }
    function actBatchDel() {
        for (let f of db) {
            for (let s of f.sections) {
                s.items = s.items.filter(i => !selectedIds.has(i.id));
                for (let item of s.items) { if (item.type === 'folder' && item.sections) { for (let subS of item.sections) { subS.items = subS.items.filter(i => !selectedIds.has(i.id)); } } }
            }
        }
        if (activeFolder && selectedIds.has(activeFolder.id)) activeFolder = null;
        selectedIds.clear(); pendingEditItem = null; closeUI(); saveRefresh();
    }
    function updateDelBtn() {
        const btn = document.getElementById('delBtn');
        if (btn) { btn.style.display = (isEditMode && selectedIds.size > 0) ? 'block' : 'none'; btn.innerText = `删除(${selectedIds.size})`; }
        const mb = document.getElementById('moveBtn');
        if (mb) mb.innerText = (isMoveMode && selectedIds.size > 0) ? `移动(${selectedIds.size})` : '移动';
    }

    function toggleMoveMode() {
        isMoveMode = !isMoveMode;
        document.getElementById('moveBtn').classList.toggle('active', isMoveMode);
        pendingEditItem = null; selectedIds.clear();
        if (!isMoveMode) document.body.classList.remove('dragging-item', 'dragging-section');
        renderContent();
    }
    function toggleEditMode() {
        isEditMode = !isEditMode;
        if (isEditMode) { isMoveMode = false; document.getElementById('moveBtn').classList.remove('active'); }
        document.body.classList.remove('dragging-item', 'dragging-section');
        pendingEditItem = null; selectedIds.clear();
        document.getElementById('adminPanel').style.display = isEditMode ? 'flex' : 'none';
        document.getElementById('modeBtn').innerText = isEditMode ? '完成' : '管理';
        renderContent();
    }

    /* ================= 拖拽移动（支持多选） ================= */
    function handleItemDS(event, id) {
        dragType = 'item'; currentlyDraggedId = id; currentlyDraggedSectionId = null; isDropped = false;
        draggedIds = (selectedIds.has(id) && selectedIds.size > 1) ? [...selectedIds] : [id];
        event.dataTransfer.setData('text/plain', id);
        event.target.classList.add('dragging');
        document.body.classList.add('dragging-item');
    }
    function handleSectionDS(event, sectionId) {
        dragType = 'section'; currentlyDraggedSectionId = sectionId; currentlyDraggedId = null; isDropped = false;
        draggedIds = [];
        event.dataTransfer.setData('text/plain', sectionId);
        event.currentTarget.classList.add('dragging');
        document.body.classList.add('dragging-section');
    }

    function handleDragOver(event) { if (!isMoveMode) return; event.preventDefault(); document.querySelectorAll('.drop-target').forEach(el => el.classList.remove('drop-target')); event.currentTarget.classList.add('drop-target'); }
    function handleDragLeave(event) { event.currentTarget.classList.remove('drop-target'); }
    function clearDropTargets() { document.querySelectorAll('.drop-target').forEach(el => el.classList.remove('drop-target')); }

    function handleDropOnCard(event, targetId, sectionId, targetType) {
        event.preventDefault(); event.stopPropagation();
        const draggedId = event.dataTransfer.getData('text/plain');
        if (!draggedId) return;
        isDropped = true;
        if (dragType === 'item') {
            const ids = draggedIds.length ? draggedIds : [draggedId];
            for (const did of ids) {
                if (did === targetId) continue;
                const it = findItemById(did);
                if (!it) continue;
                if (targetType === 'folder') { if (it.type !== 'folder') moveItem(did, 'folder', targetId, null); }
                else moveItem(did, 'section', sectionId, targetId);
            }
        } else if (dragType === 'section') {
            if (targetType === 'folder') moveSection(draggedId, 'append_to_folder', targetId);
            else moveSection(draggedId, 'before_section', sectionId);
        }
        selectedIds.clear();
        clearDropTargets();
        document.body.classList.remove('dragging-item', 'dragging-section');
        renderContent(); saveDB();
    }

    function handleDropOnGrid(event, sectionId) {
        event.preventDefault(); event.stopPropagation();
        const draggedId = event.dataTransfer.getData('text/plain');
        if (!draggedId) return;
        isDropped = true;
        if (dragType === 'item') {
            const ids = draggedIds.length ? draggedIds : [draggedId];
            ids.forEach(did => moveItem(did, 'section', sectionId, null));
        } else if (dragType === 'section' && draggedId !== sectionId) {
            moveSection(draggedId, 'after_section', sectionId);
        }
        selectedIds.clear();
        clearDropTargets();
        document.body.classList.remove('dragging-item', 'dragging-section');
        renderContent(); saveDB();
    }

    function handleDropOnSectionHeader(event, targetSectionId) {
        event.preventDefault(); event.stopPropagation();
        const draggedId = event.dataTransfer.getData('text/plain');
        if (!draggedId || draggedId === targetSectionId || dragType !== 'section') return;
        isDropped = true; moveSection(draggedId, 'before_section', targetSectionId);
        clearDropTargets();
        document.body.classList.remove('dragging-item', 'dragging-section');
        renderContent(); saveDB();
    }

    function handleDropOnBack(event) {
        event.preventDefault(); event.stopPropagation();
        const draggedId = event.dataTransfer.getData('text/plain');
        if (!draggedId) return;
        isDropped = true;
        if (dragType === 'item') {
            if (db[activeIdx].sections.length > 0) {
                const ids = draggedIds.length ? draggedIds : [draggedId];
                ids.forEach(did => moveItem(did, 'section', db[activeIdx].sections[0].id, null));
            }
        } else if (dragType === 'section') { moveSection(draggedId, 'append_to_parent', null); }
        selectedIds.clear();
        clearDropTargets();
        document.body.classList.remove('dragging-item', 'dragging-section');
        renderContent(); saveDB();
    }

    function moveItem(draggedId, targetContextType, targetContextId, beforeId) {
        let movedItem = null;
        for (let f of db) {
            for (let s of f.sections) {
                let idx = s.items.findIndex(i => i.id === draggedId);
                if (idx !== -1) { movedItem = s.items.splice(idx, 1)[0]; break; }
                for (let item of s.items) {
                    if (item.type === 'folder' && item.id !== draggedId && item.sections) {
                        for (let subS of item.sections) { let subIdx = subS.items.findIndex(i => i.id === draggedId); if (subIdx !== -1) { movedItem = subS.items.splice(subIdx, 1)[0]; break; } }
                    }
                    if (movedItem) break;
                }
            }
            if (movedItem) break;
        }
        if (!movedItem) return;

        if (targetContextType === 'section') {
            const targetSection = findSectionById(targetContextId);
            if (targetSection) {
                if (beforeId) { let idx = targetSection.items.findIndex(i => i.id === beforeId); if (idx !== -1) targetSection.items.splice(idx, 0, movedItem); else targetSection.items.push(movedItem); }
                else targetSection.items.push(movedItem);
            }
        } else if (targetContextType === 'folder') {
            const folder = findItemById(targetContextId);
            if (folder && folder.type === 'folder') {
                if (!folder.sections) folder.sections = [{id: 's_sub_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: []}];
                folder.sections[0].items.push(movedItem);
            }
        }
    }

    function moveSection(sectionId, action, targetId, containerType) {
        let movedSection = null; let sourceContainer = null;
        for (let f of db) {
            let idx = f.sections.findIndex(s => s.id === sectionId);
            if (idx !== -1) { movedSection = f.sections.splice(idx, 1)[0]; sourceContainer = f; break; }
            for (let s of f.sections) {
                for (let item of s.items) {
                    if (item.type === 'folder') { let subIdx = item.sections.findIndex(s => s.id === sectionId); if (subIdx !== -1) { movedSection = item.sections.splice(subIdx, 1)[0]; sourceContainer = item; break; } }
                }
                if (movedSection) break;
            }
            if (movedSection) break;
        }
        if (!movedSection || !sourceContainer) return;

        if (sourceContainer.sections.length === 0) sourceContainer.sections.push({ id: 's_auto_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: [] });

        if (action === 'append_to_parent') { db[activeIdx].sections.push(movedSection); }
        else if (action === 'append_to_container') {
            if (containerType === 'folder') { const folder = findItemById(targetId); if (folder && folder.sections) folder.sections.push(movedSection); }
            else { const tabIdx = parseInt(targetId.replace('tab_', '')); if (!isNaN(tabIdx) && db[tabIdx]) db[tabIdx].sections.push(movedSection); }
        } else if (action === 'append_to_folder') { const folder = findItemById(targetId); if (folder && folder.sections) folder.sections.push(movedSection); }
        else if (action === 'before_section') { const targetContainer = findContainerOfSection(targetId); if (targetContainer) { let idx = targetContainer.sections.findIndex(s => s.id === targetId); if (idx !== -1) targetContainer.sections.splice(idx, 0, movedSection); else targetContainer.sections.push(movedSection); } }
        else if (action === 'after_section') { const targetContainer = findContainerOfSection(targetId); if (targetContainer) { let idx = targetContainer.sections.findIndex(s => s.id === targetId); if (idx !== -1) targetContainer.sections.splice(idx + 1, 0, movedSection); else targetContainer.sections.push(movedSection); } }
    }

    /* ================= 分栏管理（统一 UI） ================= */
    function openAddFolderModal() {
        if (db.length >= 10) return showError("分栏数量已达上限 (10个)");
        openPrompt({ title: '添加分栏', label: '分栏名称 (最多7字)', placeholder: '请输入名称', confirmText: '确定', onOk: (n) => {
            if (!n) { shakeField(document.getElementById('pInput')); showToast('名称不能为空', 'error'); return false; }
            if (db.some(f => f.name === n)) { shakeField(document.getElementById('pInput')); showToast(`分栏名 [${n}] 已存在`, 'error'); return false; }
            db.push({ id: 'f_' + Math.random().toString(36).substr(2, 9), name: n, sections: [{ id: 's_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: [] }] });
            activeIdx = db.length - 1; saveRefresh();
        }});
    }
    function openRenameModal(i) {
        openPrompt({ title: '重命名分栏', label: '新名称 (最多7字)', value: db[i].name, confirmText: '保存', onOk: (n) => {
            if (!n || n === db[i].name) return true;
            if (db.some((f, idx) => f.name === n && idx !== i)) { shakeField(document.getElementById('pInput')); showToast(`分栏名 [${n}] 已存在`, 'error'); return false; }
            db[i].name = n; saveRefresh();
        }});
    }
    function openFolderMgr() {
        const list = db.map((f, i) => `<div class="mgr-row"><span class="mgr-name">${escHtml(f.name)}</span><div style="display:flex;gap:6px"><button class="btn btn-s" style="padding:6px 10px" onclick="moveF(${i},-1)">↑</button><button class="btn btn-s" style="padding:6px 10px" onclick="moveF(${i},1)">↓</button><button class="btn btn-d" style="padding:6px 10px" onclick="confirmDelFolder(${i})">删</button></div></div>`).join('');
        showUI(dlgShell('分栏管理', '#222', `<div style="max-height:300px;overflow-y:auto;">${list}</div>`, `<button class="btn btn-s" onclick="closeUI()">关闭</button>`));
    }
    function actDelFolder(i) { db.splice(i, 1); if (activeIdx >= db.length) activeIdx = db.length - 1; localStorage.setItem('activeIdx', activeIdx); saveDB(); renderTabs(); renderContent(); openFolderMgr(); }
    function moveF(i, dir) { const t = i + dir; if (t < 0 || t >= db.length) return; const curId = db[activeIdx].id; [db[i], db[t]] = [db[t], db[i]]; activeIdx = db.findIndex(f => f.id === curId); localStorage.setItem('activeIdx', activeIdx); saveDB(); renderTabs(); openFolderMgr(); }
    function confirmDelFolder(i) {
        if (db.length <= 1) return showError("至少需要保留一个分栏");
        openConfirm({ title: '删除分栏？', message: `分栏 [<b>${escHtml(db[i].name)}</b>] 及其内部所有专区和图标将永久丢失。`, confirmText: '确认删除', cancelText: '取消', onOk: () => actDelFolder(i) });
    }

    /* ================= 区块管理 + 分栏切换 ================= */
    function addNewSection() { getCurrentContext().sections.push({ id: 's_' + Math.random().toString(36).substr(2, 9), title: '新区块', col: 0, items: [] }); saveRefresh(); }
    function editSection(sectionId) {
        const section = findSectionById(sectionId);
        if (!section) return;
        openPrompt({ title: '重命名区块', label: '区块名称 (最多7字)', value: section.title, confirmText: '保存', onOk: (n) => {
            if (!n) { shakeField(document.getElementById('pInput')); showToast('名称不能为空', 'error'); return false; }
            section.title = n; saveRefresh();
        }});
    }
    function deleteSection(sectionId) {
        openConfirm({ title: '删除区块？', message: '该区块内的所有图标和专区将被永久删除。', confirmText: '确认删除', onOk: () => {
            const ctx = getCurrentContext(); ctx.sections = ctx.sections.filter(s => s.id !== sectionId); saveRefresh();
        }});
    }
    function cycleSectionCol(sectionId) {
        const s = findSectionById(sectionId);
        if (!s) return;
        s.col = ((s.col || 0) + 1) % 3;
        const names = ['全宽', '左栏', '右栏'];
        showToast(`区块 [${s.title}] 布局：${names[s.col]}`, 'success');
        saveDB(); renderContent();
    }
    function setSectionCol(sectionId, v) {
        const s = findSectionById(sectionId);
        if (s) { s.col = parseInt(v) || 0; saveDB(); renderContent(); openSectionMgr(); }
    }
    function openSectionMgr() {
        const ctx = getCurrentContext();
        const list = ctx.sections.map(s => `<div class="mgr-row"><span class="mgr-name">${escHtml(s.title)}</span><div style="display:flex;gap:6px;align-items:center">
            <select onchange="setSectionCol('${s.id}', this.value)">
                <option value="0" ${(!s.col)?'selected':''}>全宽</option>
                <option value="1" ${(s.col===1)?'selected':''}>左栏</option>
                <option value="2" ${(s.col===2)?'selected':''}>右栏</option>
            </select>
            <button class="btn btn-s" style="padding:6px 10px" onclick="closeUI();setTimeout(()=>editSection('${s.id}'),100)">✎</button>
            ${ctx.sections.length > 1 ? `<button class="btn btn-d" style="padding:6px 10px" onclick="closeUI();setTimeout(()=>deleteSection('${s.id}'),100)">删</button>` : ''}
        </div></div>`).join('');
        showUI(dlgShell('区块管理', '#222',
            `<p class="dlg-subtitle">当前: ${activeFolder ? '专区 ['+escHtml(activeFolder.name)+']' : '分栏 ['+escHtml(db[activeIdx].name)+']'} ｜ 相邻的「左栏+右栏」区块将左右分栏显示</p>
             <div style="max-height:300px;overflow-y:auto;">${list}</div>`,
            `<button class="btn btn-p" onclick="closeUI();setTimeout(addNewSection,100)">+ 添加新区块</button>
             <button class="btn btn-s" onclick="closeUI()">关闭</button>`));
    }

    /* ================= 添加/编辑弹窗（图标来源：保存 / URL 单选） ================= */
    function openAddModalToSection(sectionId) { window.tempTargetSectionId = sectionId; openAddModal(null); }

    function openAddModal(existingItem = null) {
        const isNew = !existingItem;
        const initialType = existingItem ? existingItem.type : 'link';
        window.currentEditingItem = existingItem;
        const ctx = getCurrentContext();
        const defaultTarget = window.tempTargetSectionId || (isNew && ctx.sections.length===1 ? ctx.sections[0].id : '');
        window.tempTargetSectionId = null;
        const sectionOptions = ctx.sections.map(s => `<option value="${s.id}" ${s.id === defaultTarget ? 'selected' : ''}>${s.title}</option>`).join('');

        const curIcon = existingItem && existingItem.icon ? existingItem.icon : '';
        const initIconMode = /^(https?:|data:)/i.test(curIcon) ? 'url' : 'save';

        const typeSelector = isNew ? `<div class="form-group"><label>类型</label><select id="mType" onchange="toggleFormFields()"><option value="link" ${initialType==='link'?'selected':''}>🔗 链接</option><option value="folder" ${initialType==='folder'?'selected':''}>📁 专区</option></select></div>` : `<input type="hidden" id="mType" value="${initialType}">`;

        const iconArea = `
            <div class="form-group" id="uploadGroup" ${initialType==='folder' ? 'style="display:none"' : ''}>
                <label>自定义图片（可选）</label>
                <div class="radio-row">
                    <label class="radio-opt"><input type="radio" name="iconMode" value="save" ${initIconMode==='save'?'checked':''} onchange="switchIconMode()"> 上传/保存到本地</label>
                    <label class="radio-opt"><input type="radio" name="iconMode" value="url" ${initIconMode==='url'?'checked':''} onchange="switchIconMode()"> 直接使用URL</label>
                </div>
                <div id="iconSaveArea" style="${initIconMode==='url'?'display:none':''}">
                    <input type="file" id="mF" accept="image/*" onchange="uploadFile()">
                </div>
                <div id="iconUrlArea" style="${initIconMode==='url'?'':'display:none'}">
                    <div style="display:flex;gap:8px">
                        <input type="text" id="iconUrlInput" placeholder="https://... 图标地址" value="${initIconMode==='url' ? escHtml(curIcon) : ''}">
                        <button class="btn btn-s" style="white-space:nowrap;" onclick="applyIconUrl()">应用</button>
                    </div>
                </div>
            </div>`;

        showUI(`
            <h3 style="margin-top:0;text-align:center;">${isNew ? '添加项目' : '编辑项目'}</h3>
            <div id="previewContainer" style="text-align:center;">
                ${initialType === 'folder' ? renderFolderIconHTML(existingItem, 'modal-preview') : `<img id="pI" src="${existingItem ? (existingItem.icon || '/icons/default.png') : '/icons/default.png'}" style="width:55px;height:55px;display:block;margin:0 auto 15px;background:#f8f8f8;padding:10px;border-radius:16px;object-fit:cover;box-shadow:0 2px 8px rgba(0,0,0,0.05);">`}
            </div>
            <input type="hidden" id="tP" value="${existingItem ? (existingItem.icon || '') : ''}">
            ${typeSelector}
            ${isNew ? `<div class="form-group"><label>添加到区块</label><select id="targetSection">${sectionOptions}</select></div>` : ''}
            <div class="form-group"><label>名称 (最多7字)<span class="req-star">*</span></label><input type="text" id="mN" value="${existingItem ? escHtml(existingItem.name) : ''}" maxlength="7" placeholder="输入名称"></div>
            <div class="form-group" id="urlGroup" ${initialType==='folder' ? 'style="display:none"' : ''}><label>链接 / 端口<span class="req-star">*</span></label><div style="display:flex;gap:8px"><input type="text" id="mU" value="${existingItem ? escHtml(existingItem.url || '') : ''}" placeholder="http:// 或 端口号"><button class="btn btn-s" id="fBtn" onclick="autoFetch()" style="white-space:nowrap;">抓取</button></div></div>
            ${iconArea}
            <div class="dlg-actions"><button class="btn btn-s" onclick="closeUI()">取消</button><button class="btn btn-p" id="saveBtn" onclick="saveItem(${isNew}, '${existingItem ? existingItem.id : 'new'}')">保存</button></div>
        `);
    }

    function toggleFormFields() {
        const type = document.getElementById('mType').value;
        const isFolder = type === 'folder';
        document.getElementById('urlGroup').style.display = isFolder ? 'none' : 'block';
        document.getElementById('uploadGroup').style.display = isFolder ? 'none' : 'block';
        const previewContainer = document.getElementById('previewContainer');
        if (isFolder) { previewContainer.innerHTML = renderFolderIconHTML(window.currentEditingItem || {sections:[]}, 'modal-preview'); }
        else {
            const currentIcon = window.currentEditingItem ? (window.currentEditingItem.icon || '/icons/default.png') : '/icons/default.png';
            previewContainer.innerHTML = `<img id="pI" src="${currentIcon}" style="width:55px;height:55px;display:block;margin:0 auto 15px;background:#f8f8f8;padding:10px;border-radius:16px;object-fit:cover;box-shadow:0 2px 8px rgba(0,0,0,0.05);">`;
            document.getElementById('tP').value = currentIcon;
        }
    }

    function getIconMode() { const r = document.querySelector('input[name="iconMode"]:checked'); return r ? r.value : 'save'; }
    function setIconMode(mode) {
        const r = document.querySelector(`input[name="iconMode"][value="${mode}"]`);
        if (r) r.checked = true;
        switchIconMode();
    }
    function switchIconMode() {
        const mode = getIconMode();
        const sa = document.getElementById('iconSaveArea'), ua = document.getElementById('iconUrlArea');
        if (sa) sa.style.display = mode === 'save' ? 'block' : 'none';
        if (ua) ua.style.display = mode === 'url' ? 'block' : 'none';
    }
    function renderIconPreview(src) {
        const pc = document.getElementById('previewContainer');
        if (!pc) return;
        pc.innerHTML = `<img id="pI" src="${src}" style="width:55px;height:55px;display:block;margin:0 auto 15px;background:#f8f8f8;padding:10px;border-radius:16px;object-fit:cover;box-shadow:0 2px 8px rgba(0,0,0,0.05);">`;
    }
    function applyIconUrl() {
        const input = document.getElementById('iconUrlInput');
        const v = input.value.trim();
        if (!/^(https?:\/\/|data:image\/)/i.test(v)) { shakeField(input); showToast('请输入有效的图片 URL（http/https/data:）', 'error'); return; }
        document.getElementById('tP').value = v;
        renderIconPreview(v);
        showToast('已应用 URL 图标', 'success');
    }

    function saveItem(isNew, id) {
        const nInput = document.getElementById('mN');
        const uInput = document.getElementById('mU');
        const n = nInput ? nInput.value.trim() : '';
        const type = document.getElementById('mType').value;
        const u = (type === 'link' && uInput) ? uInput.value.trim() : '';
        const p = document.getElementById('tP').value;
        const targetSectionId = isNew ? document.getElementById('targetSection').value : null;

        const missing = [];
        if (!n) { shakeField(nInput); missing.push('名称'); }
        if (type === 'link' && !u) { shakeField(uInput); missing.push('链接'); }
        if (missing.length > 0) { showToast("请填写必填项：" + missing.join('、'), "error"); return; }

        if (isNew) {
            const section = getCurrentContext().sections.find(s => s.id === targetSectionId);
            if (!section) { showToast("未找到目标区块", "error"); return; }
            const newItem = { id: 'i_' + Math.random().toString(36).substr(2, 9), name: n, type: type, url: u };
            if (type === 'link') newItem.icon = p || '/icons/default.png';
            if (type === 'folder') newItem.sections = [{ id: 's_sub_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: [] }];
            section.items.push(newItem);
        } else {
            const item = findItemById(id);
            if (item) {
                item.name = n; item.type = type; item.url = u;
                if (type === 'link') { item.icon = p || item.icon || '/icons/default.png'; delete item.sections; }
                else if (type === 'folder') { delete item.icon; if(!item.sections) item.sections = [{ id: 's_sub_' + Math.random().toString(36).substr(2, 9), title: '默认区块', col: 0, items: [] }]; }
            }
        }
        saveRefresh();
    }

    async function uploadFile() {
        const f = document.getElementById('mF').files[0];
        if (!f) return;
        setModalLoading(true);
        const fd = new FormData();
        fd.append('image', f);
        try {
            const res = await fetch('?action=upload', { method: 'POST', body: fd });
            const d = await res.json();
            if (d.status === 'ok') {
                document.getElementById('tP').value = d.path;
                renderIconPreview(d.path);
                showToast("图片上传成功", "success");
            } else { showToast("上传失败", "error"); }
        } finally { setModalLoading(false); }
    }

    async function autoFetch() {
        const u = document.getElementById('mU').value.trim();
        if (!u) return;
        const fBtn = document.getElementById('fBtn');
        const origText = fBtn.innerText;
        fBtn.innerText = "探测中..."; fBtn.disabled = true;
        let targetUrl = u;
        if (!targetUrl.startsWith('http')) targetUrl = 'http://' + targetUrl;
        try { await fetch(targetUrl, { method: 'HEAD', mode: 'no-cors' }); }
        catch (e) { showToast("目标站点无法抵达", "error"); fBtn.innerText = origText; fBtn.disabled = false; return; }
        fBtn.innerText = "获取中...";
        try {
            const res = await fetch('?action=fetch_icon_list', { method: 'POST', body: JSON.stringify({ url: targetUrl }) });
            const d = await res.json();
            if (d.status === 'ok' && Array.isArray(d.icons) && d.icons.length > 0) { showIconPicker(d.icons); }
            else { const ug = document.getElementById('uploadGroup'); if (ug) ug.style.display = 'block'; showToast("未找到可用图标，请手动上传", "error"); }
        } catch (e) { showToast("获取图标列表失败", "error"); }
        finally { fBtn.innerText = origText; fBtn.disabled = false; }
    }

    function showIconPicker(icons) {
        const previewContainer = document.getElementById('previewContainer');
        pickerStats = { total: icons.length, loaded: 0, failed: 0 };
        let gridHtml = '<div class="icon-picker-grid">';
        icons.forEach((url) => {
            const safe = String(url).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
            gridHtml += `<div class="icon-picker-item" data-url="${safe}" onclick="selectPickerIcon(this)" style="display:none;">
                <img src="${safe}" onload="onPickerIconLoad(this)" onerror="onPickerIconError(this, ${icons.length})">
            </div>`;
        });
        gridHtml += `</div>
            <div style="display:flex;gap:8px;">
                <button class="btn btn-s" style="flex:1" onclick="cancelIconPicker()">取消</button>
                <button class="btn btn-s" style="flex:1" onclick="applyPickerIcon(false)">用URL</button>
                <button class="btn btn-p" style="flex:1" onclick="applyPickerIcon(true)">存本地</button>
            </div>`;
        previewContainer.innerHTML = gridHtml;
    }

    function onPickerIconLoad(img) {
        const item = img.parentElement;
        item.style.display = 'flex';
        const ug = document.getElementById('uploadGroup');
        if (ug) ug.style.display = 'none';
        if (!document.querySelector('.icon-picker-item.selected')) item.click();
        if (pickerStats) pickerStats.loaded++;
    }
    function onPickerIconError(img, total) {
        img.parentElement.remove();
        if (!pickerStats) return;
        pickerStats.failed++;
        if (pickerStats.loaded === 0 && pickerStats.failed >= total) {
            const ug = document.getElementById('uploadGroup');
            if (ug) ug.style.display = 'block';
            showToast("图标全部加载失败，请手动上传", "error");
        }
    }
    function selectPickerIcon(el) {
        document.querySelectorAll('.icon-picker-item').forEach(i => i.classList.remove('selected'));
        el.classList.add('selected');
    }
    function cancelIconPicker() {
        const initialType = document.getElementById('mType').value;
        const previewContainer = document.getElementById('previewContainer');
        const currentIcon = window.currentEditingItem ? (window.currentEditingItem.icon || '/icons/default.png') : '/icons/default.png';
        if (initialType === 'folder') { previewContainer.innerHTML = renderFolderIconHTML(window.currentEditingItem || {sections:[]}, 'modal-preview'); }
        else { previewContainer.innerHTML = `<img id="pI" src="${currentIcon}" style="width:55px;height:55px;display:block;margin:0 auto 15px;background:#f8f8f8;padding:10px;border-radius:16px;object-fit:cover;box-shadow:0 2px 8px rgba(0,0,0,0.05);">`; }
        const ug = document.getElementById('uploadGroup');
        if (ug) ug.style.display = 'block';
    }

    async function applyPickerIcon(download) {
        const selected = document.querySelector('.icon-picker-item.selected');
        if (!selected) { showToast("请先选择一个图标", "error"); return; }
        const url = selected.getAttribute('data-url');
        const ug = document.getElementById('uploadGroup');

        if (!download) {
            document.getElementById('tP').value = url;
            setIconMode('url');
            const ui = document.getElementById('iconUrlInput');
            if (ui) ui.value = url;
            renderIconPreview(url);
            if (ug) ug.style.display = 'block';
            showToast("已直接使用图标 URL", "success");
            return;
        }

        const fBtn = document.getElementById('fBtn');
        fBtn.innerText = "下载中..."; fBtn.disabled = true;
        try {
            const res = await fetch('?action=download_icon', { method: 'POST', body: JSON.stringify({ url: url }) });
            const d = await res.json();
            if (d.status === 'ok') {
                document.getElementById('tP').value = d.path;
                setIconMode('save');
                renderIconPreview(d.path);
                if (ug) ug.style.display = 'block';
                showToast("图标保存成功", "success");
            } else {
                if (ug) ug.style.display = 'block';
                showToast("图标下载失败，可改用「用URL」或手动上传", "error");
            }
        } catch (e) {
            if (ug) ug.style.display = 'block';
            showToast("网络请求失败", "error");
        } finally { fBtn.innerText = "抓取"; fBtn.disabled = false; }
    }

    function setModalLoading(isLoading) { const btn = document.getElementById('saveBtn'); const fBtn = document.getElementById('fBtn'); if(btn) btn.disabled = isLoading; if(fBtn && fBtn.innerText !== "抓取") fBtn.innerText = isLoading ? "..." : "抓取"; }

    function saveRefresh() { saveDB(); closeUI(); renderTabs(); renderContent(); }
    function showUI(h){ document.getElementById('uiModalBody').innerHTML=h; const modal = document.getElementById('uiModal'); modal.style.display='flex'; setTimeout(() => modal.classList.add('show'), 10); }
    function closeUI(){ const modal = document.getElementById('uiModal'); modal.classList.remove('show'); setTimeout(() => modal.style.display='none', 200); }
    function switchFolder(i){ activeIdx=i; activeFolder = null; localStorage.setItem('activeIdx',i); pendingEditItem = null; selectedIds.clear(); renderTabs(); renderContent(); }

    async function updateWallpaper() { const b = event.target; const orig = b.innerText; b.innerText = "更新中..."; b.disabled = true; try { const res = await fetch('?action=update_bg', {method:'POST'}); if((await res.json()).status==='ok') location.reload(); else { b.innerText = "失败"; showToast("壁纸更新失败", "error"); } } catch(e) { b.innerText = "失败"; } finally { b.disabled = false; if(b.innerText==="失败") setTimeout(()=>b.innerText=orig, 2000); } }

    function saveDB() {
        if (saveTimer) clearTimeout(saveTimer);
        saveTimer = setTimeout(async () => {
            const curString = JSON.stringify(db);
            if (curString === lastSavedDbString) return;
            lastSavedDbString = curString;
            try { await fetch('?action=save', { method: 'POST', body: curString }); } catch (e) { console.error('Save failed:', e); }
        }, 250);
    }

    function toggleDrawer() { document.getElementById('drawer').classList.toggle('open'); document.getElementById('drawerOverlay').classList.toggle('show'); }
    function exportData() { const dataStr = "data:text/json;charset=utf-8," + encodeURIComponent(JSON.stringify(db, null, 2)); const a = document.createElement('a'); a.href = dataStr; a.download = "dashboard_backup_" + new Date().toISOString().slice(0,10) + ".json"; document.body.appendChild(a); a.click(); a.remove(); }

    function importData(file) {
        if (!file) return;
        const reader = new FileReader();
        reader.onload = function(e) {
            try {
                const imported = JSON.parse(e.target.result);
                if (Array.isArray(imported)) {
                    db = imported; upgradeStructureJS(db); lastSavedDbString = JSON.stringify(db);
                    activeIdx = Math.min(activeIdx, db.length - 1); activeFolder = null;
                    saveRefresh(); toggleDrawer(); showToast("✅ 数据导入成功！", "success");
                } else showToast("无效的 JSON 格式", "error");
            } catch (err) { showToast("解析 JSON 失败: " + err.message, "error"); }
        };
        reader.readAsText(file);
    }

    document.addEventListener('dragenter', (e) => {
        if (e.dataTransfer && e.dataTransfer.types && e.dataTransfer.types.includes('Files')) {
            e.preventDefault();
            if (!document.getElementById('drawer').classList.contains('open')) toggleDrawer();
            const dz = document.getElementById('dropZone'); if(dz) dz.classList.add('drag-over');
        }
    });

    /* ===== 核心：dragover 事件 —— 变速滚动 + 专区悬停进入 + 统一延迟 ===== */
    document.addEventListener('dragover', (e) => {
        // 文件拖拽处理
        if (e.dataTransfer && e.dataTransfer.types && e.dataTransfer.types.includes('Files')) {
            e.preventDefault();
            const dz = document.getElementById('dropZone'); if(dz) dz.classList.add('drag-over');
            return;
        }

        // 元素拖拽处理
        if (!isMoveMode || (!currentlyDraggedId && !currentlyDraggedSectionId)) return;
        e.preventDefault();

        // 【变速边缘滚动】根据鼠标距边缘距离动态计算速度
        const y = e.clientY;
        const h = window.innerHeight;
        if (y < EDGE_THRESHOLD) {
            const distFromTop = y;
            const speed = calcEdgeScrollSpeed(distFromTop, EDGE_THRESHOLD);
            startAutoScroll(-1, speed);
        } else if (y > h - EDGE_THRESHOLD) {
            const distFromBottom = h - y;
            const speed = calcEdgeScrollSpeed(distFromBottom, EDGE_THRESHOLD);
            startAutoScroll(1, speed);
        } else {
            stopAutoScroll();
        }

        // 元素检测
        const el = document.elementFromPoint(e.clientX, e.clientY);
        if (!el) return;

        // tab 悬停切换（统一延迟 HOVER_DELAY）
        const tab = el.closest('.tab');
        if (tab) {
            const tabs = document.querySelectorAll('.tab');
            const idx = Array.from(tabs).indexOf(tab);
            if (idx !== -1 && idx !== activeIdx && idx < db.length) {
                if (currentHoverTabIdx !== idx) {
                    clearTimeout(tabHoverTimer);
                    currentHoverTabIdx = idx;
                    tabs.forEach(t => t.classList.remove('drag-hover'));
                    tab.classList.add('drag-hover');
                    tabHoverTimer = setTimeout(() => {
                        activeIdx = idx; activeFolder = null; localStorage.setItem('activeIdx', idx);
                        renderTabs(); renderContent();
                    }, HOVER_DELAY); // ← 统一延迟
                }
                return;
            }
        }

        // backBtn 悬停返回（统一延迟 HOVER_DELAY）
        const backBtn = el.closest('#backBtn');
        if (backBtn && activeFolder) {
            if (!currentHoverBack) {
                clearTimeout(backHoverTimer);
                currentHoverBack = true;
                backBtn.classList.add('drag-hover');
                backHoverTimer = setTimeout(() => { activeFolder = null; renderContent(); }, HOVER_DELAY); // ← 统一延迟
            }
            return;
        }

        // 【专区悬停进入】拖动到专区卡片上方停留 HOVER_DELAY 后自动进入
        const card = el.closest('.card');
        if (card && isMoveMode) {
            const id = card.getAttribute('data-id');
            const item = findItemById(id);
            if (item && item.type === 'folder') {
                if (currentHoverFolderId !== id) {
                    clearTimeout(folderHoverTimer);
                    currentHoverFolderId = id;
                    card.classList.add('drag-hover');
                    folderHoverTimer = setTimeout(() => {
                        activeFolder = item;
                        renderContent();
                        showToast(`已进入专区「${item.name}」，继续拖动到目标位置`, 'success');
                        currentHoverFolderId = null;
                    }, HOVER_DELAY); // ← 统一延迟
                }
                return;
            }
        }

        // 离开所有悬停目标时清除状态
        if (currentHoverTabIdx !== -1) {
            clearTimeout(tabHoverTimer);
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('drag-hover'));
            currentHoverTabIdx = -1;
        }
        if (currentHoverBack) {
            clearTimeout(backHoverTimer);
            const btn = document.getElementById('backBtn');
            if (btn) btn.classList.remove('drag-hover');
            currentHoverBack = false;
        }
        // 清除专区悬停状态
        if (currentHoverFolderId) {
            clearTimeout(folderHoverTimer);
            const prevCard = document.querySelector(`.card[data-id="${currentHoverFolderId}"]`);
            if (prevCard) prevCard.classList.remove('drag-hover');
            currentHoverFolderId = null;
        }
    });

    document.addEventListener('dragleave', (e) => {
        const dz = document.getElementById('dropZone'); if(dz) dz.classList.remove('drag-over');
    });

    document.addEventListener('dragend', (e) => {
        stopAutoScroll();
        document.body.classList.remove('dragging-item', 'dragging-section');
        if (!isDropped) { renderContent(); }
        dragType = null; currentlyDraggedId = null; currentlyDraggedSectionId = null; isDropped = false; draggedIds = [];
        document.querySelectorAll('.dragging').forEach(el => el.classList.remove('dragging'));
        document.querySelectorAll('.tab').forEach(t => t.classList.remove('drag-hover'));
        const backBtn = document.getElementById('backBtn');
        if (backBtn) backBtn.classList.remove('drag-hover');
        // 清除专区悬停状态
        if (currentHoverFolderId) {
            clearTimeout(folderHoverTimer);
            const prevCard = document.querySelector(`.card[data-id="${currentHoverFolderId}"]`);
            if (prevCard) prevCard.classList.remove('drag-hover');
            currentHoverFolderId = null;
        }
        clearDropTargets();
    });

    document.addEventListener('drop', (e) => {
        e.preventDefault();
        stopAutoScroll();
        const dz = document.getElementById('dropZone'); if(dz) dz.classList.remove('drag-over');
        if (e.dataTransfer.files.length > 0) {
            const file = e.dataTransfer.files[0];
            if (file.name.endsWith('.json')) importData(file);
            else showToast("请拖入 .json 格式文件", "error");
        }
    });

    renderTabs(); renderContent();
</script>
</body>
</html>
