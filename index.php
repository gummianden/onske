<?php
declare(strict_types=1);

/*
 * Enkel ønskeliste uden database
 * Kræver PHP 8.1+ og skriveadgang til mappen.
 *
 * Skift adgangskoden her, eller sæt miljøvariablen WISHLIST_ADMIN_PASSWORD.
 */
const DEFAULT_ADMIN_PASSWORD = 'onske';
const DATA_FILE_NAME = 'wishlists.data.php';
const DATA_PREFIX = "<?php exit; ?>\n";

session_start();

function adminPassword(): string
{
    $fromEnvironment = getenv('WISHLIST_ADMIN_PASSWORD');
    return is_string($fromEnvironment) && $fromEnvironment !== ''
        ? $fromEnvironment
        : DEFAULT_ADMIN_PASSWORD;
}

function dataPath(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . DATA_FILE_NAME;
}

function emptyData(): array
{
    return [
        'version' => 1,
        'lists' => [],
    ];
}

function decodeData(string $raw): array
{
    if ($raw === '') {
        return emptyData();
    }

    if (str_starts_with($raw, DATA_PREFIX)) {
        $raw = substr($raw, strlen(DATA_PREFIX));
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['lists']) || !is_array($decoded['lists'])) {
        return emptyData();
    }

    return $decoded;
}

function readData(): array
{
    $handle = @fopen(dataPath(), 'c+');
    if ($handle === false) {
        throw new RuntimeException('Kunne ikke åbne datafilen. Kontrollér mappens skriverettigheder.');
    }

    try {
        if (!flock($handle, LOCK_SH)) {
            throw new RuntimeException('Kunne ikke låse datafilen.');
        }
        rewind($handle);
        $raw = stream_get_contents($handle);
        return decodeData($raw === false ? '' : $raw);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * @param callable(array): array $mutator
 */
function mutateData(callable $mutator): array
{
    $handle = @fopen(dataPath(), 'c+');
    if ($handle === false) {
        throw new RuntimeException('Kunne ikke åbne datafilen. Kontrollér mappens skriverettigheder.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Kunne ikke låse datafilen.');
        }

        rewind($handle);
        $raw = stream_get_contents($handle);
        $data = decodeData($raw === false ? '' : $raw);
        $data = $mutator($data);

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        rewind($handle);
        if (!ftruncate($handle, 0)) {
            throw new RuntimeException('Kunne ikke nulstille datafilen.');
        }
        if (fwrite($handle, DATA_PREFIX . $json . "\n") === false) {
            throw new RuntimeException('Kunne ikke gemme datafilen.');
        }
        fflush($handle);

        return $data;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function textLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function textSlice(string $value, int $start, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : substr($value, $start, $length);
}

function lowerText(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function post(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function isAdmin(): bool
{
    return isset($_SESSION['wishlist_admin']) && $_SESSION['wishlist_admin'] === true;
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function requireCsrf(): void
{
    $token = post('csrf');
    if ($token === '' || !hash_equals(csrfToken(), $token)) {
        throw new RuntimeException('Siden var udløbet. Genindlæs siden og prøv igen.');
    }
}

function randomId(int $bytes = 8): string
{
    return bin2hex(random_bytes($bytes));
}

function slugify(string $text): string
{
    $text = lowerText(trim($text));
    $map = ['æ' => 'ae', 'ø' => 'oe', 'å' => 'aa'];
    $text = strtr($text, $map);
    $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
    $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
    $text = trim($text, '-');
    return $text !== '' ? substr($text, 0, 55) : 'oenskeliste';
}

function uniqueSlug(array $lists, string $title, ?string $ignoreId = null): string
{
    $base = slugify($title);
    $candidate = $base;
    $counter = 2;

    $used = [];
    foreach ($lists as $id => $list) {
        if ($ignoreId !== null && (string)$id === $ignoreId) {
            continue;
        }
        if (isset($list['slug'])) {
            $used[(string)$list['slug']] = true;
        }
    }

    while (isset($used[$candidate])) {
        $candidate = $base . '-' . $counter;
        $counter++;
    }

    return $candidate;
}

function currentBaseUrl(): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/index.php', '?');
    return $scheme . '://' . $host . $path;
}

function redirectTo(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function takeFlash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function reservationCookieName(string $itemId): string
{
    return 'wishlist_res_' . preg_replace('/[^a-zA-Z0-9_]/', '', $itemId);
}

function setReservationCookie(string $itemId, string $token): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(reservationCookieName($itemId), $token, [
        'expires' => time() + 60 * 60 * 24 * 365,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clearReservationCookie(string $itemId): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(reservationCookieName($itemId), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function listBySlug(array $data, string $slug): ?array
{
    foreach ($data['lists'] as $list) {
        if (($list['slug'] ?? '') === $slug) {
            return $list;
        }
    }
    return null;
}

function listIdBySlug(array $data, string $slug): ?string
{
    foreach ($data['lists'] as $id => $list) {
        if (($list['slug'] ?? '') === $slug) {
            return (string)$id;
        }
    }
    return null;
}

function adminUrl(?string $listId = null): string
{
    $url = '?admin=1';
    if ($listId !== null) {
        $url .= '&edit=' . rawurlencode($listId);
    }
    return $url;
}

function publicUrl(string $slug): string
{
    return '?list=' . rawurlencode($slug);
}

function normalizedUrl(string $url): string
{
    if ($url === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

$error = null;

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireCsrf();
        $action = post('action');

        if ($action === 'admin_login') {
            $password = post('password');
            if (hash_equals(adminPassword(), $password)) {
                session_regenerate_id(true);
                $_SESSION['wishlist_admin'] = true;
                setFlash('success', 'Du er logget ind.');
                redirectTo(adminUrl());
            }
            throw new RuntimeException('Forkert adgangskode.');
        }

        if ($action === 'admin_logout') {
            unset($_SESSION['wishlist_admin']);
            setFlash('success', 'Du er logget ud.');
            redirectTo(adminUrl());
        }

        if ($action === 'reserve_item') {
            $slug = post('slug');
            $itemId = post('item_id');
            $name = post('name');

            if (textLength($name) < 2 || textLength($name) > 60) {
                throw new RuntimeException('Skriv dit navn med 2–60 tegn.');
            }

            $token = bin2hex(random_bytes(24));
            mutateData(function (array $data) use ($slug, $itemId, $name, $token): array {
                $listId = listIdBySlug($data, $slug);
                if ($listId === null || !isset($data['lists'][$listId]['items'][$itemId])) {
                    throw new RuntimeException('Gaven findes ikke længere.');
                }

                $item =& $data['lists'][$listId]['items'][$itemId];
                if (!empty($item['reserved_by'])) {
                    throw new RuntimeException('Gaven er netop blevet reserveret af en anden.');
                }

                $item['reserved_by'] = $name;
                $item['reserved_at'] = gmdate('c');
                $item['reservation_token_hash'] = hash('sha256', $token);
                return $data;
            });

            setReservationCookie($itemId, $token);
            setFlash('success', 'Gaven er reserveret i dit navn.');
            redirectTo(publicUrl($slug) . '#gave-' . rawurlencode($itemId));
        }

        if ($action === 'release_item') {
            $slug = post('slug');
            $itemId = post('item_id');
            $cookieName = reservationCookieName($itemId);
            $token = isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) ? $_COOKIE[$cookieName] : '';

            mutateData(function (array $data) use ($slug, $itemId, $token): array {
                $listId = listIdBySlug($data, $slug);
                if ($listId === null || !isset($data['lists'][$listId]['items'][$itemId])) {
                    throw new RuntimeException('Gaven findes ikke længere.');
                }

                $item =& $data['lists'][$listId]['items'][$itemId];
                $storedHash = (string)($item['reservation_token_hash'] ?? '');
                if ($token === '' || $storedHash === '' || !hash_equals($storedHash, hash('sha256', $token))) {
                    throw new RuntimeException('Reservationen kan kun fjernes fra den browser, der oprettede den.');
                }

                $item['reserved_by'] = '';
                $item['reserved_at'] = null;
                $item['reservation_token_hash'] = '';
                return $data;
            });

            clearReservationCookie($itemId);
            setFlash('success', 'Reservationen er fjernet.');
            redirectTo(publicUrl($slug) . '#gave-' . rawurlencode($itemId));
        }

        if (!isAdmin()) {
            throw new RuntimeException('Du skal være logget ind som administrator.');
        }

        if ($action === 'create_list') {
            $title = post('title');
            $description = post('description');
            if (textLength($title) < 2 || textLength($title) > 100) {
                throw new RuntimeException('Listen skal have en titel på 2–100 tegn.');
            }

            $newId = randomId();
            mutateData(function (array $data) use ($newId, $title, $description): array {
                $data['lists'][$newId] = [
                    'id' => $newId,
                    'slug' => uniqueSlug($data['lists'], $title),
                    'title' => $title,
                    'description' => textSlice($description, 0, 1000),
                    'created_at' => gmdate('c'),
                    'items' => [],
                ];
                return $data;
            });

            setFlash('success', 'Ønskelisten er oprettet.');
            redirectTo(adminUrl($newId));
        }

        if ($action === 'update_list') {
            $listId = post('list_id');
            $title = post('title');
            $description = post('description');
            if (textLength($title) < 2 || textLength($title) > 100) {
                throw new RuntimeException('Listen skal have en titel på 2–100 tegn.');
            }

            mutateData(function (array $data) use ($listId, $title, $description): array {
                if (!isset($data['lists'][$listId])) {
                    throw new RuntimeException('Ønskelisten findes ikke.');
                }
                $data['lists'][$listId]['title'] = $title;
                $data['lists'][$listId]['description'] = textSlice($description, 0, 1000);
                return $data;
            });

            setFlash('success', 'Listen er gemt.');
            redirectTo(adminUrl($listId));
        }

        if ($action === 'delete_list') {
            $listId = post('list_id');
            mutateData(function (array $data) use ($listId): array {
                if (!isset($data['lists'][$listId])) {
                    throw new RuntimeException('Ønskelisten findes ikke.');
                }
                unset($data['lists'][$listId]);
                return $data;
            });
            setFlash('success', 'Ønskelisten er slettet.');
            redirectTo(adminUrl());
        }

        if ($action === 'add_item') {
            $listId = post('list_id');
            $title = post('title');
            $details = post('details');
            $url = normalizedUrl(post('url'));
            if (textLength($title) < 2 || textLength($title) > 120) {
                throw new RuntimeException('Gaven skal have en titel på 2–120 tegn.');
            }
            if (post('url') !== '' && $url === '') {
                throw new RuntimeException('Købslinket er ikke en gyldig webadresse.');
            }

            $itemId = randomId();
            mutateData(function (array $data) use ($listId, $itemId, $title, $details, $url): array {
                if (!isset($data['lists'][$listId])) {
                    throw new RuntimeException('Ønskelisten findes ikke.');
                }
                $data['lists'][$listId]['items'][$itemId] = [
                    'id' => $itemId,
                    'title' => $title,
                    'details' => textSlice($details, 0, 1000),
                    'url' => $url,
                    'created_at' => gmdate('c'),
                    'reserved_by' => '',
                    'reserved_at' => null,
                    'reservation_token_hash' => '',
                ];
                return $data;
            });

            setFlash('success', 'Gaven er tilføjet.');
            redirectTo(adminUrl($listId) . '#gaver');
        }

        if ($action === 'update_item') {
            $listId = post('list_id');
            $itemId = post('item_id');
            $title = post('title');
            $details = post('details');
            $url = normalizedUrl(post('url'));
            if (textLength($title) < 2 || textLength($title) > 120) {
                throw new RuntimeException('Gaven skal have en titel på 2–120 tegn.');
            }
            if (post('url') !== '' && $url === '') {
                throw new RuntimeException('Købslinket er ikke en gyldig webadresse.');
            }

            mutateData(function (array $data) use ($listId, $itemId, $title, $details, $url): array {
                if (!isset($data['lists'][$listId]['items'][$itemId])) {
                    throw new RuntimeException('Gaven findes ikke.');
                }
                $item =& $data['lists'][$listId]['items'][$itemId];
                $item['title'] = $title;
                $item['details'] = textSlice($details, 0, 1000);
                $item['url'] = $url;
                return $data;
            });

            setFlash('success', 'Gaven er opdateret.');
            redirectTo(adminUrl($listId) . '#gave-' . rawurlencode($itemId));
        }

        if ($action === 'delete_item') {
            $listId = post('list_id');
            $itemId = post('item_id');
            mutateData(function (array $data) use ($listId, $itemId): array {
                if (!isset($data['lists'][$listId]['items'][$itemId])) {
                    throw new RuntimeException('Gaven findes ikke.');
                }
                unset($data['lists'][$listId]['items'][$itemId]);
                return $data;
            });
            setFlash('success', 'Gaven er slettet.');
            redirectTo(adminUrl($listId) . '#gaver');
        }

        if ($action === 'clear_reservation') {
            $listId = post('list_id');
            $itemId = post('item_id');
            mutateData(function (array $data) use ($listId, $itemId): array {
                if (!isset($data['lists'][$listId]['items'][$itemId])) {
                    throw new RuntimeException('Gaven findes ikke.');
                }
                $item =& $data['lists'][$listId]['items'][$itemId];
                $item['reserved_by'] = '';
                $item['reserved_at'] = null;
                $item['reservation_token_hash'] = '';
                return $data;
            });
            setFlash('success', 'Reservationen er nulstillet.');
            redirectTo(adminUrl($listId) . '#gave-' . rawurlencode($itemId));
        }

        throw new RuntimeException('Ukendt handling.');
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

try {
    $data = readData();
} catch (Throwable $exception) {
    $data = emptyData();
    $error = $exception->getMessage();
}

$flash = takeFlash();
$isAdminPage = isset($_GET['admin']);
$publicSlug = isset($_GET['list']) && is_string($_GET['list']) ? $_GET['list'] : '';
$editListId = isset($_GET['edit']) && is_string($_GET['edit']) ? $_GET['edit'] : '';
$publicList = $publicSlug !== '' ? listBySlug($data, $publicSlug) : null;
$editList = $editListId !== '' && isset($data['lists'][$editListId]) ? $data['lists'][$editListId] : null;

?><!doctype html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= e($publicList['title'] ?? ($isAdminPage ? 'Administration · Ønskeliste' : 'Ønskeliste')) ?></title>
    <style>
        :root {
            --bg: #f5f4ff;
            --surface: rgba(255, 255, 255, .88);
            --surface-solid: #ffffff;
            --text: #1e1b2e;
            --muted: #69657a;
            --border: #e5e1f2;
            --brand: #6d4aff;
            --brand-dark: #5332d8;
            --brand-soft: #eee9ff;
            --success: #16764a;
            --success-soft: #e7f7ef;
            --danger: #b42318;
            --danger-soft: #fff0ee;
            --shadow: 0 18px 50px rgba(54, 43, 99, .11);
            --radius: 22px;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            color: var(--text);
            background:
                radial-gradient(circle at 10% 0%, rgba(180, 164, 255, .35), transparent 35rem),
                radial-gradient(circle at 100% 20%, rgba(255, 193, 209, .28), transparent 30rem),
                var(--bg);
        }
        a { color: inherit; }
        button, input, textarea { font: inherit; }
        button, .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .45rem;
            min-height: 44px;
            padding: .72rem 1rem;
            border: 0;
            border-radius: 12px;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
            transition: transform .16s ease, background .16s ease, box-shadow .16s ease;
        }
        button:hover, .button:hover { transform: translateY(-1px); }
        button:focus-visible, .button:focus-visible, input:focus-visible, textarea:focus-visible {
            outline: 3px solid rgba(109, 74, 255, .28);
            outline-offset: 2px;
        }
        .button-primary, button.button-primary { background: var(--brand); color: white; box-shadow: 0 8px 20px rgba(109, 74, 255, .22); }
        .button-primary:hover, button.button-primary:hover { background: var(--brand-dark); }
        .button-secondary, button.button-secondary { background: var(--brand-soft); color: var(--brand-dark); }
        .button-ghost, button.button-ghost { background: transparent; color: var(--muted); border: 1px solid var(--border); }
        .button-danger, button.button-danger { background: var(--danger-soft); color: var(--danger); }
        .button-small { min-height: 38px; padding: .55rem .8rem; font-size: .9rem; }
        .shell { width: min(1120px, calc(100% - 32px)); margin: 0 auto; }
        header { padding: 24px 0 12px; }
        nav { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; font-weight: 850; text-decoration: none; }
        .brand-mark { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 13px; background: var(--brand); color: white; box-shadow: 0 8px 20px rgba(109, 74, 255, .22); }
        main { padding: 36px 0 70px; }
        .hero { max-width: 760px; margin: 18px auto 34px; text-align: center; }
        .eyebrow { display: inline-flex; padding: .42rem .72rem; border-radius: 999px; background: var(--brand-soft); color: var(--brand-dark); font-size: .82rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        h1, h2, h3 { margin: 0; line-height: 1.08; letter-spacing: -.035em; }
        h1 { margin-top: 15px; font-size: clamp(2.2rem, 7vw, 4.6rem); }
        h2 { font-size: clamp(1.5rem, 4vw, 2.2rem); }
        h3 { font-size: 1.15rem; letter-spacing: -.015em; }
        .lead { max-width: 680px; margin: 18px auto 0; color: var(--muted); font-size: clamp(1rem, 2vw, 1.18rem); line-height: 1.65; white-space: pre-line; }
        .card {
            background: var(--surface);
            border: 1px solid rgba(255, 255, 255, .76);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            backdrop-filter: blur(16px);
        }
        .panel { padding: clamp(20px, 4vw, 34px); }
        .narrow { max-width: 520px; margin: 0 auto; }
        .stack { display: grid; gap: 16px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 18px; }
        .toolbar { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-bottom: 20px; flex-wrap: wrap; }
        .toolbar-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        label { display: grid; gap: 7px; color: var(--text); font-weight: 720; }
        .hint { color: var(--muted); font-size: .86rem; line-height: 1.45; font-weight: 500; }
        input, textarea {
            width: 100%;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: rgba(255, 255, 255, .95);
            color: var(--text);
            padding: .85rem .95rem;
            min-height: 46px;
        }
        textarea { min-height: 112px; resize: vertical; }
        .form-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .alert { margin: 0 auto 20px; max-width: 900px; padding: 13px 15px; border-radius: 13px; font-weight: 650; line-height: 1.45; }
        .alert-success { background: var(--success-soft); color: var(--success); border: 1px solid #bce8d1; }
        .alert-error { background: var(--danger-soft); color: var(--danger); border: 1px solid #ffd0ca; }
        .gift-list { display: grid; gap: 16px; max-width: 850px; margin: 0 auto; }
        .gift-card { position: relative; overflow: hidden; padding: clamp(19px, 3vw, 28px); }
        .gift-card::before { content: ""; position: absolute; inset: 0 auto 0 0; width: 5px; background: var(--brand); }
        .gift-card.is-reserved::before { background: var(--success); }
        .gift-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; }
        .gift-copy { min-width: 0; }
        .gift-details { margin: 9px 0 0; color: var(--muted); line-height: 1.6; white-space: pre-line; }
        .status { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 7px; padding: .42rem .7rem; border-radius: 999px; background: var(--brand-soft); color: var(--brand-dark); font-size: .84rem; font-weight: 800; }
        .status.reserved { background: var(--success-soft); color: var(--success); }
        .gift-actions { display: flex; align-items: end; gap: 10px; margin-top: 20px; flex-wrap: wrap; }
        .gift-actions label { flex: 1 1 220px; }
        .reserved-note { margin-top: 18px; padding: 14px 16px; border-radius: 14px; background: var(--success-soft); color: var(--success); font-weight: 750; }
        .reserved-note strong { font-size: 1.05rem; }
        .empty { padding: 42px 24px; text-align: center; color: var(--muted); }
        .admin-list-card { padding: 22px; }
        .admin-list-card p { margin: 10px 0 18px; color: var(--muted); line-height: 1.55; }
        .meta { color: var(--muted); font-size: .88rem; }
        .copy-row { display: flex; gap: 8px; margin-top: 15px; }
        .copy-row input { min-width: 0; }
        .section-gap { margin-top: 28px; }
        details.editor { border-top: 1px solid var(--border); margin-top: 18px; padding-top: 14px; }
        details.editor summary { cursor: pointer; color: var(--brand-dark); font-weight: 800; }
        .admin-item { padding: 20px; scroll-margin-top: 20px; }
        .admin-item-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
        .admin-status { margin-top: 8px; color: var(--success); font-weight: 700; }
        .inline-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .divider { height: 1px; background: var(--border); margin: 24px 0; }
        .footer-note { max-width: 720px; margin: 28px auto 0; color: var(--muted); text-align: center; font-size: .88rem; line-height: 1.55; }
        .home-actions { display: flex; justify-content: center; gap: 10px; margin-top: 24px; flex-wrap: wrap; }
        code { padding: .16rem .34rem; border-radius: 6px; background: #f0edf9; }
        @media (max-width: 640px) {
            .form-row { grid-template-columns: 1fr; }
            .gift-top, .admin-item-head { display: grid; }
            .status { justify-self: start; }
            nav { align-items: flex-start; }
            .copy-row { display: grid; }
            .toolbar-actions { width: 100%; }
            .toolbar-actions > * { flex: 1; }
        }
    </style>
</head>
<body>
<header>
    <div class="shell">
        <nav>
            <a class="brand" href="<?= $isAdminPage ? e(adminUrl()) : './' ?>">
                <span class="brand-mark" aria-hidden="true">✦</span>
                <span>Ønskelisten</span>
            </a>
            <?php if ($isAdminPage && isAdmin()): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="admin_logout">
                    <button class="button-ghost button-small" type="submit">Log ud</button>
                </form>
            <?php elseif (!$isAdminPage): ?>
                <a class="button button-ghost button-small" href="<?= e(adminUrl()) ?>">Admin</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main>
    <div class="shell">
        <?php if ($flash): ?>
            <div class="alert alert-<?= e($flash['type'] ?? 'success') ?>" role="status"><?= e($flash['message'] ?? '') ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($isAdminPage): ?>
            <?php if (!isAdmin()): ?>
                <section class="hero">
                    <span class="eyebrow">Administration</span>
                    <h1>Log ind</h1>
                    <p class="lead">Opret og administrér ønskelister med den fælles adgangskode.</p>
                </section>
                <section class="card panel narrow">
                    <form class="stack" method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="admin_login">
                        <label>
                            Adgangskode
                            <input type="password" name="password" required autocomplete="current-password" autofocus>
                        </label>
                        <button class="button-primary" type="submit">Log ind</button>
                    </form>
                </section>
            <?php elseif ($editList): ?>
                <div class="toolbar">
                    <div>
                        <div class="meta">Administrér ønskeliste</div>
                        <h2><?= e($editList['title']) ?></h2>
                    </div>
                    <div class="toolbar-actions">
                        <a class="button button-ghost button-small" href="<?= e(adminUrl()) ?>">← Alle lister</a>
                        <a class="button button-secondary button-small" href="<?= e(publicUrl($editList['slug'])) ?>" target="_blank" rel="noopener">Se offentlig liste ↗</a>
                    </div>
                </div>

                <section class="card panel">
                    <form class="stack" method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="update_list">
                        <input type="hidden" name="list_id" value="<?= e($editListId) ?>">
                        <div class="form-row">
                            <label>
                                Titel
                                <input name="title" value="<?= e($editList['title']) ?>" maxlength="100" required>
                            </label>
                            <label>
                                Delbart link
                                <input value="<?= e(currentBaseUrl() . publicUrl($editList['slug'])) ?>" readonly onclick="this.select()">
                            </label>
                        </div>
                        <label>
                            Introduktion
                            <textarea name="description" maxlength="1000" placeholder="Fx ønsker til fødselsdag, praktiske oplysninger eller en personlig hilsen."><?= e($editList['description'] ?? '') ?></textarea>
                        </label>
                        <div class="inline-actions">
                            <button class="button-primary" type="submit">Gem listen</button>
                        </div>
                    </form>
                </section>

                <section class="card panel section-gap" id="gaver">
                    <div class="toolbar">
                        <div>
                            <div class="meta">Nyt ønske</div>
                            <h2>Tilføj en gave</h2>
                        </div>
                    </div>
                    <form class="stack" method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="add_item">
                        <input type="hidden" name="list_id" value="<?= e($editListId) ?>">
                        <div class="form-row">
                            <label>
                                Gave
                                <input name="title" maxlength="120" placeholder="Fx strikket cardigan" required>
                            </label>
                            <label>
                                Link til butik
                                <input name="url" inputmode="url" placeholder="https://…">
                            </label>
                        </div>
                        <label>
                            Beskrivelse
                            <textarea name="details" maxlength="1000" placeholder="Fx mørkeblå, størrelse 128. Alternativt samme model i grå."></textarea>
                        </label>
                        <div><button class="button-primary" type="submit">Tilføj gave</button></div>
                    </form>
                </section>

                <section class="section-gap">
                    <div class="toolbar">
                        <div>
                            <div class="meta"><?= count($editList['items'] ?? []) ?> ønsker</div>
                            <h2>Gaver på listen</h2>
                        </div>
                    </div>
                    <div class="stack">
                        <?php if (empty($editList['items'])): ?>
                            <div class="card empty">Der er endnu ikke tilføjet nogen gaver.</div>
                        <?php else: ?>
                            <?php foreach (array_reverse($editList['items'], true) as $itemId => $item): ?>
                                <article class="card admin-item" id="gave-<?= e($itemId) ?>">
                                    <div class="admin-item-head">
                                        <div>
                                            <h3><?= e($item['title']) ?></h3>
                                            <?php if (!empty($item['reserved_by'])): ?>
                                                <div class="admin-status">Reserveret af <?= e($item['reserved_by']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="inline-actions">
                                            <?php if (!empty($item['url'])): ?>
                                                <a class="button button-ghost button-small" href="<?= e($item['url']) ?>" target="_blank" rel="noopener noreferrer">Åbn link ↗</a>
                                            <?php endif; ?>
                                            <?php if (!empty($item['reserved_by'])): ?>
                                                <form method="post">
                                                    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="clear_reservation">
                                                    <input type="hidden" name="list_id" value="<?= e($editListId) ?>">
                                                    <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
                                                    <button class="button-secondary button-small" type="submit">Nulstil reservation</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php if (!empty($item['details'])): ?>
                                        <p class="gift-details"><?= e($item['details']) ?></p>
                                    <?php endif; ?>
                                    <details class="editor">
                                        <summary>Redigér gave</summary>
                                        <form class="stack section-gap" method="post">
                                            <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="update_item">
                                            <input type="hidden" name="list_id" value="<?= e($editListId) ?>">
                                            <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
                                            <div class="form-row">
                                                <label>
                                                    Gave
                                                    <input name="title" value="<?= e($item['title']) ?>" maxlength="120" required>
                                                </label>
                                                <label>
                                                    Link til butik
                                                    <input name="url" value="<?= e($item['url'] ?? '') ?>" inputmode="url">
                                                </label>
                                            </div>
                                            <label>
                                                Beskrivelse
                                                <textarea name="details" maxlength="1000"><?= e($item['details'] ?? '') ?></textarea>
                                            </label>
                                            <div class="inline-actions">
                                                <button class="button-primary button-small" type="submit">Gem ændringer</button>
                                            </div>
                                        </form>
                                        <form method="post" class="section-gap" onsubmit="return confirm('Vil du slette denne gave permanent?')">
                                            <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="delete_item">
                                            <input type="hidden" name="list_id" value="<?= e($editListId) ?>">
                                            <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
                                            <button class="button-danger button-small" type="submit">Slet gave</button>
                                        </form>
                                    </details>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            <?php else: ?>
                <section class="hero">
                    <span class="eyebrow">Administration</span>
                    <h1>Dine ønskelister</h1>
                    <p class="lead">Opret flere lister, tilføj ønsker og del et unikt link med familie og venner.</p>
                </section>

                <section class="card panel">
                    <div class="toolbar">
                        <div>
                            <div class="meta">Ny liste</div>
                            <h2>Opret ønskeliste</h2>
                        </div>
                    </div>
                    <form class="stack" method="post">
                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="create_list">
                        <div class="form-row">
                            <label>
                                Titel
                                <input name="title" maxlength="100" placeholder="Fx Emmas 8-års fødselsdag" required>
                            </label>
                            <label>
                                Kort introduktion
                                <input name="description" maxlength="1000" placeholder="Fx Her er Emmas ønsker til fødselsdagen.">
                            </label>
                        </div>
                        <div><button class="button-primary" type="submit">Opret liste</button></div>
                    </form>
                </section>

                <section class="section-gap">
                    <div class="toolbar">
                        <div>
                            <div class="meta"><?= count($data['lists']) ?> lister</div>
                            <h2>Eksisterende lister</h2>
                        </div>
                    </div>
                    <div class="grid">
                        <?php if (empty($data['lists'])): ?>
                            <div class="card empty">Du har endnu ikke oprettet en ønskeliste.</div>
                        <?php else: ?>
                            <?php foreach (array_reverse($data['lists'], true) as $listId => $list): ?>
                                <?php
                                    $itemCount = count($list['items'] ?? []);
                                    $reservedCount = count(array_filter($list['items'] ?? [], fn(array $item): bool => !empty($item['reserved_by'])));
                                    $fullUrl = currentBaseUrl() . publicUrl($list['slug']);
                                ?>
                                <article class="card admin-list-card">
                                    <div class="meta"><?= $itemCount ?> ønsker · <?= $reservedCount ?> reserveret</div>
                                    <h3><?= e($list['title']) ?></h3>
                                    <p><?= e($list['description'] ?: 'Ingen beskrivelse endnu.') ?></p>
                                    <div class="inline-actions">
                                        <a class="button button-primary button-small" href="<?= e(adminUrl((string)$listId)) ?>">Administrér</a>
                                        <a class="button button-secondary button-small" href="<?= e(publicUrl($list['slug'])) ?>" target="_blank" rel="noopener">Åbn liste ↗</a>
                                    </div>
                                    <div class="copy-row">
                                        <input value="<?= e($fullUrl) ?>" readonly aria-label="Delbart link">
                                        <button class="button-ghost button-small" type="button" data-copy="<?= e($fullUrl) ?>">Kopiér link</button>
                                    </div>
                                    <form method="post" class="section-gap" onsubmit="return confirm('Vil du slette hele ønskelisten permanent?')">
                                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete_list">
                                        <input type="hidden" name="list_id" value="<?= e((string)$listId) ?>">
                                        <button class="button-danger button-small" type="submit">Slet liste</button>
                                    </form>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

        <?php elseif ($publicSlug !== ''): ?>
            <?php if (!$publicList): ?>
                <section class="hero">
                    <span class="eyebrow">Ikke fundet</span>
                    <h1>Listen findes ikke</h1>
                    <p class="lead">Linket kan være forkert, eller ønskelisten kan være blevet slettet.</p>
                </section>
            <?php else: ?>
                <section class="hero">
                    <span class="eyebrow">Ønskeliste</span>
                    <h1><?= e($publicList['title']) ?></h1>
                    <?php if (!empty($publicList['description'])): ?>
                        <p class="lead"><?= e($publicList['description']) ?></p>
                    <?php endif; ?>
                </section>

                <section class="gift-list">
                    <?php if (empty($publicList['items'])): ?>
                        <div class="card empty">Der er endnu ikke tilføjet nogen ønsker.</div>
                    <?php else: ?>
                        <?php foreach (array_reverse($publicList['items'], true) as $itemId => $item): ?>
                            <?php
                                $reserved = !empty($item['reserved_by']);
                                $cookieName = reservationCookieName((string)$itemId);
                                $token = isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) ? $_COOKIE[$cookieName] : '';
                                $ownsReservation = $reserved
                                    && $token !== ''
                                    && !empty($item['reservation_token_hash'])
                                    && hash_equals((string)$item['reservation_token_hash'], hash('sha256', $token));
                            ?>
                            <article class="card gift-card<?= $reserved ? ' is-reserved' : '' ?>" id="gave-<?= e((string)$itemId) ?>">
                                <div class="gift-top">
                                    <div class="gift-copy">
                                        <h2><?= e($item['title']) ?></h2>
                                        <?php if (!empty($item['details'])): ?>
                                            <p class="gift-details"><?= e($item['details']) ?></p>
                                        <?php endif; ?>
                                    </div>
                                    <span class="status<?= $reserved ? ' reserved' : '' ?>">
                                        <?= $reserved ? '✓ Reserveret' : 'Ledig' ?>
                                    </span>
                                </div>

                                <?php if ($reserved): ?>
                                    <div class="reserved-note">Købt af <strong><?= e($item['reserved_by']) ?></strong></div>
                                    <div class="gift-actions">
                                        <?php if (!empty($item['url'])): ?>
                                            <a class="button button-ghost" href="<?= e($item['url']) ?>" target="_blank" rel="noopener noreferrer">Se varen ↗</a>
                                        <?php endif; ?>
                                        <?php if ($ownsReservation): ?>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="release_item">
                                                <input type="hidden" name="slug" value="<?= e($publicSlug) ?>">
                                                <input type="hidden" name="item_id" value="<?= e((string)$itemId) ?>">
                                                <button class="button-secondary" type="submit">Fortryd min reservation</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <form class="gift-actions" method="post">
                                        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="reserve_item">
                                        <input type="hidden" name="slug" value="<?= e($publicSlug) ?>">
                                        <input type="hidden" name="item_id" value="<?= e((string)$itemId) ?>">
                                        <label>
                                            Dit navn
                                            <input name="name" maxlength="60" autocomplete="name" placeholder="Skriv dit navn" required>
                                        </label>
                                        <button class="button-primary" type="submit">Jeg køber denne</button>
                                        <?php if (!empty($item['url'])): ?>
                                            <a class="button button-ghost" href="<?= e($item['url']) ?>" target="_blank" rel="noopener noreferrer">Se varen ↗</a>
                                        <?php endif; ?>
                                    </form>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>
                <p class="footer-note">Når du reserverer en gave, bliver dit navn synligt på listen. Kun den samme browser kan fortryde reservationen; administratoren kan altid nulstille den.</p>
            <?php endif; ?>

        <?php else: ?>
            <section class="hero">
                <span class="eyebrow">Enkel · Privat · Uden database</span>
                <h1>Del ønsker uden dobbeltgaver</h1>
                <p class="lead">Opret en ønskeliste, del linket og lad gæster reservere gaver med deres navn.</p>
                <div class="home-actions">
                    <a class="button button-primary" href="<?= e(adminUrl()) ?>">Gå til administration</a>
                </div>
            </section>
            <section class="grid">
                <article class="card panel"><h3>1. Opret</h3><p class="gift-details">Lav en eller flere lister og beskriv størrelse, farve, model eller andre detaljer.</p></article>
                <article class="card panel"><h3>2. Del</h3><p class="gift-details">Kopiér det unikke link og send det til familie og venner.</p></article>
                <article class="card panel"><h3>3. Reservér</h3><p class="gift-details">Gæster skriver deres navn, så alle kan se, hvilke gaver der allerede er købt.</p></article>
            </section>
        <?php endif; ?>
    </div>
</main>

<script>
    document.querySelectorAll('[data-copy]').forEach((button) => {
        button.addEventListener('click', async () => {
            const text = button.getAttribute('data-copy');
            try {
                await navigator.clipboard.writeText(text);
                const previous = button.textContent;
                button.textContent = 'Kopieret ✓';
                setTimeout(() => button.textContent = previous, 1600);
            } catch (error) {
                window.prompt('Kopiér linket:', text);
            }
        });
    });
</script>
</body>
</html>
