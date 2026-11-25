<?php
// Отключено: жюри сохраняет баллы через /jury/save.php, места ставит админ во вкладке «Результаты».
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['status' => 'error', 'message' => 'Этот адрес больше не используется'], JSON_UNESCAPED_UNICODE);
