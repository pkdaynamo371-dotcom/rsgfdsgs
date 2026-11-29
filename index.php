<?php
declare(strict_types=1);

/*
 * TikTok Link Manager - single-file PHP application
 * Safe version: records anonymous link visits only.
 * It does NOT access a visitor's camera, microphone, local IP, or private data.
 */

date_default_timezone_set('Africa/Algiers');

const DB_FILE = __DIR__ . '/tracker_custom_bg.db';
const UPLOAD_DIR = __DIR__ . '/uploads/';
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

session_start();

ini_set('display_errors', '0');
error_reporting(E_ALL);

function e(?string $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function setFlash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function getFlash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(): void {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals(csrfToken(), $token)) {
        http_response_code(403);
        exit('Invalid security token. Refresh the page and try again.');
    }
}

function validHttpUrl(string $url): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true);
}

function isTikTokUrl(string $url): bool {
    if (!validHttpUrl($url)) {
        return false;
    }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $allowed = [
        'tiktok.com',
        'www.tiktok.com',
        'm.tiktok.com',
        'vm.tiktok.com',
        'vt.tiktok.com'
    ];
    return in_array($host, $allowed, true) || str_ends_with($host, '.tiktok.com');
}

function safeImageUrl(string $url): string {
    return validHttpUrl($url) ? $url : '';
}

function uploadImage(string $field, string $prefix): ?string {
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
        return null;
    }

    $file = $_FILES[$field];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The image upload failed.');
    }
    if (($file['size'] ?? 0) <= 0 || $file['size'] > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('Each image must be smaller than 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];

    if (!isset($extensions[$mime]) || @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException('Only JPG, PNG, WEBP, and GIF images are allowed.');
    }

    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0755, true) && !is_dir(UPLOAD_DIR)) {
        throw new RuntimeException('Could not create the uploads folder.');
    }

    $filename = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
    $destination = UPLOAD_DIR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }

    return 'uploads/' . $filename;
}

function fetchTikTokMeta(string $url): array {
    $fallback = [
        'title' => 'TikTok Video',
        'image' => 'https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=600&auto=format&fit=crop&q=60'
    ];

    if (!function_exists('curl_init')) {
        return $fallback;
    }

    $endpoint = 'https://www.tiktok.com/oembed?url=' . rawurlencode($url);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; LinkManager/1.0)',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json']
    ]);

    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($response) || $status < 200 || $status >= 300) {
        return $fallback;
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        return $fallback;
    }

    if (!empty($data['title']) && is_string($data['title'])) {
        $fallback['title'] = mb_substr(trim($data['title']), 0, 250);
    }
    if (!empty($data['thumbnail_url']) && is_string($data['thumbnail_url'])) {
        $image = safeImageUrl($data['thumbnail_url']);
        if ($image !== '') {
            $fallback['image'] = $image;
        }
    }

    return $fallback;
}

function currentBaseUrl(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $scheme = $https ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return $scheme . '://' . $host;
}

try {
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('The PHP PDO_SQLite extension is not enabled by your hosting provider.');
    }

    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0755, true) && !is_dir(UPLOAD_DIR)) {
        throw new RuntimeException('The uploads folder could not be created.');
    }

    $db = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    $db->exec("
        CREATE TABLE IF NOT EXISTS links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            target_url TEXT NOT NULL,
            sender_name TEXT NOT NULL,
            sender_avatar TEXT NOT NULL DEFAULT '',
            bg_image TEXT NOT NULL DEFAULT '',
            meta_title TEXT NOT NULL DEFAULT '',
            meta_image TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS visits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(code) REFERENCES links(code)
        )
    ");
} catch (Throwable $ex) {
    http_response_code(500);
    exit('Application setup error: ' . e($ex->getMessage()));
}

/* Public link page */
if (isset($_GET['r'])) {
    $code = preg_replace('/[^a-zA-Z0-9]/', '', (string)$_GET['r']);
    $stmt = $db->prepare('SELECT * FROM links WHERE code = ? LIMIT 1');
    $stmt->execute([$code]);
    $link = $stmt->fetch();

    if (!$link) {
        http_response_code(404);
        exit('Link not found.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['open_video'])) {
        verifyCsrf();
        $visit = $db->prepare('INSERT INTO visits (code) VALUES (?)');
        $visit->execute([$code]);

        header('Location: ' . $link['target_url'], true, 302);
        exit;
    }

    $title = (string)$link['meta_title'];
    $image = safeImageUrl((string)$link['meta_image']);
    $background = safeImageUrl((string)$link['bg_image']) ?: $image;
    $avatar = safeImageUrl((string)$link['sender_avatar']);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($title) ?></title>
        <meta property="og:title" content="<?= e($title) ?>">
        <?php if ($image !== ''): ?><meta property="og:image" content="<?= e($image) ?>"><?php endif; ?>
        <meta name="description" content="A TikTok video link was shared with you.">
        <style>
            *{box-sizing:border-box}
            body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#080808;color:#111;font-family:system-ui,sans-serif}
            .backdrop{position:fixed;inset:0;background:linear-gradient(#0008,#000b),url("<?= e($background) ?>") center/cover;filter:blur(8px);transform:scale(1.05)}
            .modal{position:relative;width:min(100%,360px);padding:30px 22px 24px;text-align:center;background:#fff;border-radius:24px;box-shadow:0 20px 60px #0008}
            .avatar{width:82px;height:82px;margin:-62px auto 18px;border-radius:50%;overflow:hidden;border:4px solid #fff;background:#eee}
            .avatar img{width:100%;height:100%;object-fit:cover}
            h1{font-size:21px;margin:8px 0}
            p{font-size:14px;line-height:1.55;color:#666;margin:0 0 22px}
            button{width:100%;border:0;border-radius:12px;padding:14px;background:#fe2c55;color:white;font-size:15px;font-weight:700;cursor:pointer}
            .note{font-size:11px;color:#777;margin-top:14px}
        </style>
    </head>
    <body>
        <div class="backdrop" aria-hidden="true"></div>
        <main class="modal">
            <?php if ($avatar !== ''): ?><div class="avatar"><img src="<?= e($avatar) ?>" alt="Sender avatar"></div><?php endif; ?>
            <h1>Watch this video</h1>
            <p><strong><?= e($link['sender_name']) ?></strong> shared a TikTok video with you.</p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <button type="submit" name="open_video" value="1">Open TikTok</button>
            </form>
            <div class="note">Continue to TikTok only if you trust the person who shared this link.</div>
        </main>
    </body>
    </html>
    <?php
    exit;
}

/* Admin actions */
$generatedLink = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    try {
        verifyCsrf();

        $targetUrl = trim((string)($_POST['target_url'] ?? ''));
        if (!preg_match('~^https?://~i', $targetUrl)) {
            $targetUrl = 'https://' . $targetUrl;
        }
        if (!isTikTokUrl($targetUrl)) {
            throw new RuntimeException('Please enter a valid TikTok video URL.');
        }

        $senderName = trim((string)($_POST['sender_name'] ?? ''));
        if ($senderName === '') {
            $senderName = 'User';
        }
        $senderName = mb_substr($senderName, 0, 80);

        $avatarUpload = uploadImage('avatar_file', 'avatar');
        $backgroundUpload = uploadImage('bg_file', 'background');

        $avatarUrl = $avatarUpload ?? safeImageUrl(trim((string)($_POST['sender_avatar_url'] ?? '')));
        $backgroundUrl = $backgroundUpload ?? safeImageUrl(trim((string)($_POST['bg_image_url'] ?? '')));

        if ($avatarUrl === '') {
            $avatarUrl = 'https://images.unsplash.com/photo-1535713875002-d1d0cf377fde?w=100&auto=format&fit=crop&q=60';
        }

        $meta = fetchTikTokMeta($targetUrl);
        $code = bin2hex(random_bytes(4));

        $insert = $db->prepare("
            INSERT INTO links (code, target_url, sender_name, sender_avatar, bg_image, meta_title, meta_image)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $insert->execute([
            $code,
            $targetUrl,
            $senderName,
            $avatarUrl,
            $backgroundUrl,
            $meta['title'],
            $meta['image']
        ]);

        $generatedLink = currentBaseUrl() . strtok((string)$_SERVER['REQUEST_URI'], '?') . '?r=' . $code;
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

$filterCode = preg_replace('/[^a-zA-Z0-9]/', '', (string)($_GET['track'] ?? ''));
if ($filterCode !== '') {
    $query = $db->prepare("
        SELECT l.code, l.sender_name, l.target_url, l.created_at,
               COUNT(v.id) AS visit_count,
               MAX(v.created_at) AS last_visit
        FROM links l LEFT JOIN visits v ON v.code = l.code
        WHERE l.code = ?
        GROUP BY l.code
        ORDER BY l.id DESC
    ");
    $query->execute([$filterCode]);
    $links = $query->fetchAll();
} else {
    $links = $db->query("
        SELECT l.code, l.sender_name, l.target_url, l.created_at,
               COUNT(v.id) AS visit_count,
               MAX(v.created_at) AS last_visit
        FROM links l LEFT JOIN visits v ON v.code = l.code
        GROUP BY l.code
        ORDER BY l.id DESC
        LIMIT 50
    ")->fetchAll();
}

$flash = getFlash();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Control Panel - TikTok Link Manager</title>
<style>
:root{--bg:#0b0f17;--card:#131b2e;--border:#263247;--text:#e2e8f0;--muted:#94a3b8;--accent:#6366f1;--danger:#ef4444}
*{box-sizing:border-box}
body{margin:0;padding:28px 15px;min-height:100vh;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,sans-serif}
.wrapper{max-width:1050px;margin:auto;display:grid;gap:22px}
.section{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:24px;box-shadow:0 10px 25px #0003}
h1{font-size:23px;margin:0 0 8px}
h2{font-size:14px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin:0 0 18px;padding-bottom:10px;border-bottom:1px solid var(--border)}
.form-grid{display:grid;gap:12px}
input{width:100%;padding:12px 14px;border:1px solid var(--border);border-radius:8px;background:#020617;color:#fff;font-size:14px}
label{display:block;margin:4px 0 6px;color:var(--muted);font-size:12px}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 20px;border:0;border-radius:8px;background:var(--accent);color:#fff;font-weight:650;text-decoration:none;cursor:pointer}
.btn:hover{filter:brightness(1.1)}
.btn-secondary{background:#334155}
.btn-danger{background:var(--danger)}
.result,.notice{margin-top:15px;padding:14px;border:1px solid var(--border);border-radius:9px;background:#020617}
.notice{margin:0 0 18px}
.error{border-color:#7f1d1d;color:#fecaca}
.success{border-color:#14532d;color:#bbf7d0}
.row{display:flex;gap:8px}
.row input{flex:1;min-width:0}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{text-align:left;padding:12px;border-bottom:1px solid var(--border);vertical-align:top}
th{color:var(--muted);font-weight:600}
a{color:#a5b4fc}
.muted{color:var(--muted)}
footer{text-align:center;color:var(--muted);font-size:12px;padding:22px}
@media(max-width:600px){.section{padding:17px}.row{flex-direction:column}.row .btn{width:100%}}
</style>
<script>
function copyLink(){
    const field=document.getElementById('generated-link');
    if(!field)return;
    field.select();
    field.setSelectionRange(0,field.value.length);
    if(navigator.clipboard && window.isSecureContext){
        navigator.clipboard.writeText(field.value).then(()=>alert('Link copied.'));
    }else{
        document.execCommand('copy');
        alert('Link copied.');
    }
}
</script>
</head>
<body>
<div class="wrapper">
    <section class="section">
        <h1>TikTok Link Manager</h1>
        <p class="muted">Create share links and view anonymous visit counts.</p>
    </section>

    <?php if ($error !== ''): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>

    <section class="section">
        <h2>Generate TikTok Link</h2>
        <form method="post" enctype="multipart/form-data" class="form-grid">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="url" name="target_url" placeholder="https://www.tiktok.com/..." required>
            <input type="text" name="sender_name" placeholder="Sender name (optional)" maxlength="80">
            <div>
                <label>Sender avatar image (optional)</label>
                <input type="file" name="avatar_file" accept="image/jpeg,image/png,image/webp,image/gif">
                <input type="url" name="sender_avatar_url" placeholder="Or paste an avatar image URL" style="margin-top:8px">
            </div>
            <div>
                <label>Background image (optional)</label>
                <input type="file" name="bg_file" accept="image/jpeg,image/png,image/webp,image/gif">
                <input type="url" name="bg_image_url" placeholder="Or paste a background image URL" style="margin-top:8px">
            </div>
            <button type="submit" name="create" value="1" class="btn">Generate Link</button>
        </form>

        <?php if ($generatedLink !== ''): ?>
        <div class="result">
            <label for="generated-link">Your share link</label>
            <div class="row">
                <input id="generated-link" type="text" readonly value="<?= e($generatedLink) ?>">
                <button type="button" class="btn btn-secondary" onclick="copyLink()">Copy</button>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <section class="section">
        <h2>Links and Visit Statistics</h2>
        <form method="get" class="row" style="margin-bottom:16px">
            <input type="text" name="track" placeholder="Filter by link code" value="<?= e($filterCode) ?>">
            <button type="submit" class="btn">Filter</button>
            <?php if ($filterCode !== ''): ?><a href="<?= e(strtok((string)$_SERVER['REQUEST_URI'], '?')) ?>" class="btn btn-danger">Reset</a><?php endif; ?>
        </form>

        <?php if (!$links): ?>
            <p class="muted">No links found.</p>
        <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Code</th><th>Sender</th><th>Visits</th><th>Created</th><th>Last visit</th><th>Target</th></tr></thead>
                <tbody>
                <?php foreach ($links as $item): ?>
                    <tr>
                        <td><strong><?= e($item['code']) ?></strong></td>
                        <td><?= e($item['sender_name']) ?></td>
                        <td><?= (int)$item['visit_count'] ?></td>
                        <td><?= e($item['created_at']) ?></td>
                        <td><?= e($item['last_visit'] ?? '—') ?></td>
                        <td><a href="<?= e($item['target_url']) ?>" target="_blank" rel="noopener noreferrer">Open TikTok</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <p class="muted" style="font-size:12px;margin-top:14px">Privacy: this application stores the link code and visit time only. It does not take photos or collect IP addresses, local network details, or device fingerprints.</p>
    </section>
</div>
<footer>Core Engine <strong>azeez</strong> &copy; <?= date('Y') ?></footer>
</body>
</html>
