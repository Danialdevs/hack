<?php

require 'rb.php';

// Load .env
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') !== false) {
            [$key, $val] = explode('=', $line, 2);
            $_ENV[trim($key)] = trim($val);
        }
    }
}

$dbType = $_ENV['DB_TYPE'] ?? 'sqlite';

if ($dbType === 'mysql') {
    $host = $_ENV['DB_HOST'] ?? 'localhost';
    $name = $_ENV['DB_NAME'] ?? 'hack';
    $user = $_ENV['DB_USER'] ?? 'root';
    $pass = $_ENV['DB_PASS'] ?? '';
    R::setup("mysql:host=$host;dbname=$name", $user, $pass);
} else {
    $dbPath = __DIR__ . '/../' . ($_ENV['DB_PATH'] ?? 'hack.db');
    R::setup('sqlite:' . $dbPath);
}

R::freeze(false);

// Названия мероприятий на двух языках: [казахское, русское].
// Если казахского нет (или оно совпадает с русским), второе значение пустое.
if (!function_exists('event_titles')) {
    function event_titles($event) {
        $ru = trim((string)$event->title);
        $kk = trim((string)($event->title_kk ?? ''));
        if ($kk === '' || $kk === $ru) return [$ru, ''];
        return [$kk, $ru];
    }
}

// HTML-подпись мероприятия: казахское название, под ним русское.
if (!function_exists('event_title_html')) {
    function event_title_html($event) {
        [$main, $second] = event_titles($event);
        $html = '<span class="block">' . htmlspecialchars($main) . '</span>';
        if ($second !== '') {
            $html .= '<span class="block text-sm font-normal opacity-90">' . htmlspecialchars($second) . '</span>';
        }
        return $html;
    }
}

// Недостающие колонки (критерий: макс. балл; жюри: 6-значный код; команда: место; админ: логин).
if (!function_exists('app_ensure_schema')) {
    function app_ensure_schema() {
        static $done = false;
        if ($done) return;
        $done = true;
        $need = [
            'users'    => ['jury_code' => 'VARCHAR(16)', 'login' => 'VARCHAR(191)', 'remember_token' => 'VARCHAR(191)'],
            'criteria' => ['max_score' => 'INTEGER'],
            'teams'    => ['place' => 'INTEGER'],
            'events'   => ['max_score' => 'INTEGER'],
        ];
        foreach ($need as $table => $cols) {
            try { $have = R::inspect($table); } catch (Exception $e) { continue; }
            if (!$have) continue;
            foreach ($cols as $col => $type) {
                if (!array_key_exists($col, $have)) {
                    try { R::exec("ALTER TABLE `$table` ADD COLUMN `$col` $type"); } catch (Exception $e) {}
                }
            }
        }
    }
}

// Максимальный балл критерия: свой, иначе общий для мероприятия, иначе 10.
if (!function_exists('criteria_max')) {
    function criteria_max($criteria, $event = null) {
        $m = (int)($criteria->max_score ?? 0);
        if ($m > 0) return $m;
        if ($event && (int)$event->max_score > 0) return (int)$event->max_score;
        return 10;
    }
}

// Уникальный 6-значный код жюри.
if (!function_exists('jury_new_code')) {
    function jury_new_code() {
        app_ensure_schema();
        for ($i = 0; $i < 50; $i++) {
            $code = (string)random_int(100000, 999999);
            if (!R::getCell("SELECT COUNT(*) FROM users WHERE jury_code = ?", [$code])) return $code;
        }
        throw new RuntimeException('Не удалось подобрать код');
    }
}

// Мероприятие жюри: своё event_id, иначе первое из старой связки juryevent.
if (!function_exists('jury_event_id')) {
    function jury_event_id($user) {
        if ((int)$user->event_id > 0) return (int)$user->event_id;
        return (int)R::getCell('SELECT event_id FROM juryevent WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$user->id]);
    }
}

// CSRF-токен для форм кабинета (тот же ключ, что в admin.php).
if (!function_exists('csrf_token')) {
    function csrf_token() {
        if (session_status() !== PHP_SESSION_ACTIVE) return '';
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
        return $_SESSION['csrf'];
    }
    function csrf_field() {
        return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token()) . '">';
    }
    function csrf_ok() {
        return hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''));
    }
}
