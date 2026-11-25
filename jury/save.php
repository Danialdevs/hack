<?php
/**
 * Сохранение балла жюри. Проверяет, что команда и критерий из его мероприятия
 * и что балл в пределах максимума критерия. Пустое значение — удалить балл.
 */
require __DIR__ . '/../includes/auth.php';
app_ensure_schema();
header('Content-Type: application/json; charset=utf-8');

function out($code, $data) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit(); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['status' => 'error', 'message' => 'POST only']);
if (empty($_SESSION['jury_id'])) out(401, ['status' => 'error', 'message' => 'Войдите заново']);
if (!hash_equals($_SESSION['jury_csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) out(403, ['status' => 'error', 'message' => 'Обновите страницу']);

$jury = R::load('users', (int)$_SESSION['jury_id']);
if (!$jury->id || $jury->role !== 'jury' || (string)$jury->jury_code === '') out(401, ['status' => 'error', 'message' => 'Войдите заново']);
$eventId = jury_event_id($jury);
$event = R::load('events', $eventId);

$team = R::load('teams', (int)($_POST['team_id'] ?? 0));
$criteria = R::load('criteria', (int)($_POST['criteria_id'] ?? 0));
if (!$event->id || !$team->id || !$criteria->id || (int)$team->event_id !== $eventId || (int)$criteria->event_id !== $eventId) {
    out(400, ['status' => 'error', 'message' => 'Команда или критерий не из вашего мероприятия']);
}

$raw = trim((string)($_POST['score'] ?? ''));
$existing = R::findOne('scores', 'team_id = ? AND criteria_id = ? AND jury_id = ?', [$team->id, $criteria->id, $jury->id]);

if ($raw === '') {
    if ($existing) R::trash($existing);
    out(200, ['status' => 'ok']);
}

if (!preg_match('/^\d+$/', $raw)) out(400, ['status' => 'error', 'message' => 'Введите целое число']);
$score = (int)$raw;
$max = criteria_max($criteria, $event);
if ($score < 0 || $score > $max) out(400, ['status' => 'error', 'message' => "Балл должен быть от 0 до $max"]);

try {
    $entry = $existing ?: R::dispense('scores');
    $entry->team_id = $team->id;
    $entry->criteria_id = $criteria->id;
    $entry->jury_id = $jury->id;
    $entry->score = $score;
    R::store($entry);
} catch (Exception $e) {
    out(500, ['status' => 'error', 'message' => 'Ошибка базы данных']);
}
out(200, ['status' => 'ok']);
