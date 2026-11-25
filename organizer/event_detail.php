<?php
/**
 * Управление хакатоном: настройки, критерии (свой макс. балл), команды,
 * жюри (аккаунт на этот хакатон с 6-значным кодом), результаты и места.
 */
require '../includes/auth.php';
app_ensure_schema();

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$id = (int)($_GET['id'] ?? 0);
$event = R::load('events', $id);
if (!$event->id) {
    header('Location: /organizer/events.php');
    exit();
}

$defaultMax = (int)$event->max_score > 0 ? (int)$event->max_score : 10;
$self = '/organizer/event_detail.php?id=' . $id;

function back($tab, $flash = null, $type = 'success') {
    global $self;
    if ($flash) $_SESSION['flash'] = [$type, $flash];
    header('Location: ' . $self . '#' . $tab);
    exit();
}

// Жюри этого хакатона: свои аккаунты + старые (через juryevent) + все, кто уже ставил баллы.
function event_jury_ids($eventId) {
    $ids = R::getCol("SELECT id FROM users WHERE role = 'jury' AND event_id = ?", [$eventId]);
    $ids = array_merge($ids, R::getCol('SELECT user_id FROM juryevent WHERE event_id = ?', [$eventId]));
    $ids = array_merge($ids, R::getCol('SELECT DISTINCT s.jury_id FROM scores s JOIN teams t ON t.id = s.team_id WHERE t.event_id = ?', [$eventId]));
    return array_values(array_unique(array_map('intval', $ids)));
}

// ---------- POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) back('settings', 'Сессия устарела, повторите действие.', 'danger');
    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'settings':
            $title = trim($_POST['title'] ?? '');
            if ($title === '') back('settings', 'Название обязательно.', 'danger');
            $event->title = $title;
            $event->title_kk = trim($_POST['title_kk'] ?? '');
            $event->description = trim($_POST['description'] ?? '');
            $event->status = in_array($_POST['status'] ?? '', ['active', 'pending', 'archived'], true) ? $_POST['status'] : 'active';
            $event->max_score = max(1, (int)($_POST['max_score'] ?? 10));
            $event->task_start = $_POST['task_start'] ?? '';
            $event->show_leaderboard = isset($_POST['show_leaderboard']) ? 1 : 0;
            $event->show_registration = isset($_POST['show_registration']) ? 1 : 0;
            if (isset($_FILES['task']) && $_FILES['task']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['task']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['pdf', 'doc', 'docx', 'zip', 'rar', '7z', 'txt', 'ppt', 'pptx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg'], true)) {
                    back('settings', 'Этот тип файла нельзя загрузить.', 'danger');
                }
                if (!is_dir('../storage/')) mkdir('../storage/', 0777, true);
                $fn = uniqid('task_') . '.' . $ext;
                if (move_uploaded_file($_FILES['task']['tmp_name'], '../storage/' . $fn)) $event->task = $fn;
            }
            R::store($event);
            back('settings', 'Настройки сохранены.');

        case 'add_criteria':
            $name = trim($_POST['name'] ?? '');
            if ($name === '') back('criteria', 'Введите название критерия.', 'danger');
            $c = R::dispense('criteria');
            $c->name = $name;
            $c->event_id = $id;
            $c->max_score = max(1, (int)($_POST['max_score'] ?? $defaultMax));
            R::store($c);
            back('criteria', 'Критерий добавлен.');

        case 'update_criteria':
            $c = R::load('criteria', (int)($_POST['criteria_id'] ?? 0));
            if (!$c->id || (int)$c->event_id !== $id) back('criteria');
            $name = trim($_POST['name'] ?? '');
            if ($name === '') back('criteria', 'Название не может быть пустым.', 'danger');
            $newMax = max(1, (int)($_POST['max_score'] ?? $defaultMax));
            $over = (int)R::getCell('SELECT COUNT(*) FROM scores WHERE criteria_id = ? AND score > ?', [$c->id, $newMax]);
            $c->name = $name;
            $c->max_score = $newMax;
            R::store($c);
            back('criteria', $over ? "Сохранено. Внимание: $over оценок выше нового максимума — жюри стоит их исправить." : 'Критерий сохранён.', $over ? 'warning' : 'success');

        case 'delete_criteria':
            $c = R::load('criteria', (int)($_POST['criteria_id'] ?? 0));
            if ($c->id && (int)$c->event_id === $id) {
                R::exec('DELETE FROM scores WHERE criteria_id = ?', [$c->id]);
                R::trash($c);
            }
            back('criteria', 'Критерий удалён.');

        case 'add_team':
            $names = array_filter(array_map('trim', explode("\n", (string)($_POST['name'] ?? ''))));
            if (!$names) back('teams', 'Введите название команды.', 'danger');
            foreach ($names as $name) {
                $t = R::dispense('teams');
                $t->name = $name;
                $t->event_id = $id;
                R::store($t);
            }
            back('teams', count($names) > 1 ? 'Добавлено команд: ' . count($names) : 'Команда добавлена.');

        case 'update_team':
            $t = R::load('teams', (int)($_POST['team_id'] ?? 0));
            $name = trim($_POST['name'] ?? '');
            if ($t->id && (int)$t->event_id === $id && $name !== '') {
                $t->name = $name;
                R::store($t);
            }
            back('teams', 'Команда сохранена.');

        case 'delete_team':
            $t = R::load('teams', (int)($_POST['team_id'] ?? 0));
            if ($t->id && (int)$t->event_id === $id) {
                R::exec('DELETE FROM scores WHERE team_id = ?', [$t->id]);
                R::exec('DELETE FROM teamuser WHERE team_id = ?', [$t->id]);
                R::trash($t);
            }
            back('teams', 'Команда удалена.');

        case 'add_jury':
            $name = trim($_POST['name'] ?? '');
            $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
            if ($name === '') back('jury', 'Введите ФИО жюри.', 'danger');
            if ($code !== '' && strlen($code) !== 6) back('jury', 'Код должен состоять из 6 цифр.', 'danger');
            if ($code !== '' && R::getCell('SELECT COUNT(*) FROM users WHERE jury_code = ?', [$code])) back('jury', 'Такой код уже занят, выберите другой.', 'danger');
            $u = R::dispense('users');
            $u->name = $name;
            $u->role = 'jury';
            $u->event_id = $id;
            $u->jury_code = $code !== '' ? $code : jury_new_code();
            $u->password_hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            R::store($u);
            back('jury', 'Жюри «' . $name . '» добавлено. Код для входа: ' . $u->jury_code);

        case 'set_code':
            $u = R::load('users', (int)($_POST['jury_id'] ?? 0));
            if (!$u->id || $u->role !== 'jury' || !in_array((int)$u->id, event_jury_ids($id), true)) back('jury');
            $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
            if ($code === '') $code = jury_new_code();
            if (strlen($code) !== 6) back('jury', 'Код должен состоять из 6 цифр.', 'danger');
            if (R::getCell('SELECT COUNT(*) FROM users WHERE jury_code = ? AND id <> ?', [$code, $u->id])) back('jury', 'Такой код уже занят, выберите другой.', 'danger');
            if ((int)$u->event_id === 0) $u->event_id = $id; // старый аккаунт жюри привязываем к этому хакатону
            $u->jury_code = $code;
            if (isset($_POST['name']) && trim($_POST['name']) !== '') $u->name = trim($_POST['name']);
            R::store($u);
            back('jury', 'Новый код для «' . $u->name . '»: ' . $code);

        case 'delete_jury':
            $u = R::load('users', (int)($_POST['jury_id'] ?? 0));
            if ($u->id && $u->role === 'jury' && in_array((int)$u->id, event_jury_ids($id), true)) {
                R::exec('DELETE FROM scores WHERE jury_id = ? AND team_id IN (SELECT id FROM teams WHERE event_id = ?)', [$u->id, $id]);
                R::exec('DELETE FROM juryevent WHERE user_id = ? AND event_id = ?', [$u->id, $id]);
                $otherEvents = (int)R::getCell('SELECT COUNT(*) FROM juryevent WHERE user_id = ?', [$u->id]);
                if ((int)$u->event_id === $id || !$otherEvents) {
                    R::exec('DELETE FROM juryevent WHERE user_id = ?', [$u->id]);
                    R::trash($u);
                }
            }
            back('jury', 'Жюри удалено вместе с его оценками.');

        case 'places':
            foreach ((array)($_POST['place'] ?? []) as $teamId => $place) {
                $t = R::load('teams', (int)$teamId);
                if (!$t->id || (int)$t->event_id !== $id) continue;
                $place = trim((string)$place);
                $t->place = ($place === '' || (int)$place < 1) ? null : (int)$place;
                R::store($t);
            }
            back('results', 'Места сохранены.');
    }
    back('settings');
}

// ---------- ДАННЫЕ ----------
$criteriaList = array_values(R::findAll('criteria', 'event_id = ? ORDER BY id', [$id]));
$teams = array_values(R::findAll('teams', 'event_id = ? ORDER BY id', [$id]));
$juryIds = event_jury_ids($id);
$juryList = $juryIds ? array_values(R::findAll('users', 'id IN (' . R::genSlots($juryIds) . ') ORDER BY id', $juryIds)) : [];

$scores = []; // [team][jury][criteria] = score
foreach (R::getAll('SELECT s.team_id, s.jury_id, s.criteria_id, s.score FROM scores s JOIN teams t ON t.id = s.team_id WHERE t.event_id = ?', [$id]) as $r) {
    $scores[$r['team_id']][$r['jury_id']][$r['criteria_id']] = (int)$r['score'];
}
$memberCounts = [];
foreach (R::getAll('SELECT team_id, COUNT(*) c FROM teamuser WHERE event_id = ? OR team_id IN (SELECT id FROM teams WHERE event_id = ?) GROUP BY team_id', [$id, $id]) as $r) {
    $memberCounts[$r['team_id']] = (int)$r['c'];
}

// Жюри, которые реально ставили баллы > 0 (как в публичной таблице) — для среднего.
$activeJury = [];
foreach ($scores as $byJury) foreach ($byJury as $jid => $byCrit) if (array_sum($byCrit) > 0) $activeJury[$jid] = true;
$activeJuryCount = count($activeJury);

$results = [];
foreach ($teams as $t) {
    $perJury = [];
    $total = 0;
    foreach ($juryList as $j) {
        $s = array_sum($scores[$t->id][$j->id] ?? []);
        $perJury[$j->id] = $s;
        $total += $s;
    }
    $results[] = [
        'team' => $t, 'perJury' => $perJury, 'total' => $total,
        'avg' => $activeJuryCount ? round($total / $activeJuryCount, 1) : 0,
        'place' => $t->place ? (int)$t->place : null,
    ];
}
usort($results, function ($a, $b) {
    if ($a['place'] && $b['place']) return $a['place'] <=> $b['place'];
    if ($a['place'] xor $b['place']) return $a['place'] ? -1 : 1;
    return [$b['avg'], $b['total']] <=> [$a['avg'], $a['total']];
});

// Сколько команд оценил каждый жюри полностью
$juryProgress = [];
foreach ($juryList as $j) {
    $done = 0;
    foreach ($teams as $t) if (count($scores[$t->id][$j->id] ?? []) >= count($criteriaList) && $criteriaList) $done++;
    $juryProgress[$j->id] = $done;
}

// ---------- ЭКСПОРТ В EXCEL (CSV) ----------
if (isset($_GET['export'])) {
    [$tMain] = event_titles($event);
    $fn = 'results_' . $id . '_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fn . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [$tMain], ';', '"', '');
    $head = ['Место', '№', 'Команда'];
    foreach ($juryList as $j) {
        foreach ($criteriaList as $c) $head[] = $j->name . ': ' . $c->name . ' (макс ' . criteria_max($c, $event) . ')';
        $head[] = $j->name . ': итого';
    }
    $head[] = 'Общий балл';
    $head[] = 'Средний балл';
    fputcsv($out, $head, ';', '"', '');
    foreach ($results as $n => $r) {
        $row = [$r['place'] ?: '', $n + 1, $r['team']->name];
        foreach ($juryList as $j) {
            foreach ($criteriaList as $c) $row[] = $scores[$r['team']->id][$j->id][$c->id] ?? '';
            $row[] = $r['perJury'][$j->id];
        }
        $row[] = $r['total'];
        $row[] = str_replace('.', ',', (string)$r['avg']);
        fputcsv($out, $row, ';', '"', '');
    }
    fclose($out);
    exit();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
[$titleMain, $titleSecond] = event_titles($event);
$status = $event->status ?: 'active';
$statusBadge = ['active' => ['success', 'Активен'], 'pending' => ['warning', 'Ожидает'], 'archived' => ['secondary', 'Архив']][$status] ?? ['secondary', $status];
$maxTotal = 0;
foreach ($criteriaList as $c) $maxTotal += criteria_max($c, $event);
$juryUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/jury/';
$h = fn($v) => htmlspecialchars((string)$v);

require '../includes/organizer_header.php';
?>

<div class="container-fluid px-0" style="max-width: 1200px;">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="/organizer/">Главная</a></li>
            <li class="breadcrumb-item"><a href="/organizer/events.php">Хакатоны</a></li>
            <li class="breadcrumb-item active text-truncate" style="max-width: 50vw"><?= $h($titleMain) ?></li>
        </ol>
    </nav>

    <div class="card org-card mb-3">
        <div class="card-body d-flex flex-wrap align-items-start gap-3">
            <div class="flex-grow-1" style="min-width: 240px">
                <span class="badge text-bg-<?= $statusBadge[0] ?> mb-2"><?= $h($statusBadge[1]) ?></span>
                <h2 class="h4 fw-bold mb-1"><?= $h($titleMain) ?></h2>
                <?php if ($titleSecond !== ''): ?><p class="text-secondary mb-0"><?= $h($titleSecond) ?></p><?php endif; ?>
                <div class="d-flex flex-wrap gap-3 text-secondary small mt-2">
                    <span><i class="bi bi-list-check"></i> <?= count($criteriaList) ?> критериев · макс. <?= $maxTotal ?></span>
                    <span><i class="bi bi-people"></i> <?= count($teams) ?> команд</span>
                    <span><i class="bi bi-person-badge"></i> <?= count($juryList) ?> жюри</span>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a href="/organizer/registrations.php?event=<?= $id ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-inbox"></i> Заявки</a>
                <a href="/organizer/reg_list.php?event=<?= $id ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-list-ul"></i> Лист участников</a>
                <a href="/organizer/certificates.php?event=<?= $id ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-award"></i> Сертификаты</a>
                <a href="/event.php?id=<?= $id ?>" target="_blank" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye"></i> На сайте</a>
            </div>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show">
            <?= $h($flash[1]) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <ul class="nav nav-pills flex-nowrap overflow-auto mb-3 gap-1" id="eventTabs" role="tablist">
        <?php foreach ([['results', 'bi-bar-chart', 'Результаты'], ['jury', 'bi-person-badge', 'Жюри'], ['criteria', 'bi-list-check', 'Критерии'], ['teams', 'bi-people', 'Команды'], ['settings', 'bi-gear', 'Настройки']] as $i => [$tab, $icon, $label]): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link text-nowrap <?= $i === 0 ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#tab-<?= $tab ?>" data-tab="<?= $tab ?>" type="button" role="tab"><i class="bi <?= $icon ?>"></i> <?= $label ?></button>
            </li>
        <?php endforeach; ?>
    </ul>

    <div class="tab-content">

        <!-- РЕЗУЛЬТАТЫ -->
        <div class="tab-pane fade show active" id="tab-results" role="tabpanel">
            <div class="card org-card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <h3 class="h5 fw-bold mb-0 me-auto">Результаты</h3>
                        <a href="<?= $self ?>&export=1" class="btn btn-success btn-sm"><i class="bi bi-file-earmark-excel"></i> Скачать Excel</a>
                    </div>
                    <?php if (!$teams): ?>
                        <p class="text-secondary mb-0">Добавьте команды во вкладке «Команды».</p>
                    <?php else: ?>
                        <form method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="places">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 5.5rem">Место</th>
                                            <th>Команда</th>
                                            <?php foreach ($juryList as $j): ?>
                                                <th class="text-center small text-nowrap" title="<?= $h($j->name) ?>"><?= $h(mb_strimwidth($j->name, 0, 18, '…')) ?></th>
                                            <?php endforeach; ?>
                                            <th class="text-center">Общий</th>
                                            <th class="text-center">Средний</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($results as $r): $p = $r['place']; ?>
                                            <tr class="<?= $p === 1 ? 'table-warning' : '' ?>">
                                                <td><input type="number" min="1" name="place[<?= (int)$r['team']->id ?>]" value="<?= $p ?: '' ?>" class="form-control form-control-sm text-center fw-bold" placeholder="—"></td>
                                                <td class="fw-semibold"><?= $p && $p <= 3 ? ['', '🥇', '🥈', '🥉'][$p] . ' ' : '' ?><?= $h($r['team']->name) ?></td>
                                                <?php foreach ($juryList as $j): ?>
                                                    <td class="text-center <?= $r['perJury'][$j->id] ? '' : 'text-body-tertiary' ?>"><?= $r['perJury'][$j->id] ?></td>
                                                <?php endforeach; ?>
                                                <td class="text-center fw-bold"><?= $r['total'] ?></td>
                                                <td class="text-center fw-bold text-success"><?= $r['avg'] ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <button class="btn btn-primary"><i class="bi bi-trophy"></i> Сохранить места</button>
                                <span class="text-secondary small">Места ставите вы; команды с местом показываются первыми. Пусто — без места.</span>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ЖЮРИ -->
        <div class="tab-pane fade" id="tab-jury" role="tabpanel">
            <div class="row g-3">
                <div class="col-lg-4">
                    <div class="card org-card mb-3">
                        <div class="card-body">
                            <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-plus"></i> Добавить жюри</h3>
                            <form method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="add_jury">
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold">ФИО</label>
                                    <input type="text" name="name" class="form-control" required placeholder="Иванов Иван Иванович">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Код (6 цифр)</label>
                                    <input type="text" name="code" class="form-control font-monospace" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="пусто — создать автоматически">
                                </div>
                                <button class="btn btn-primary w-100"><i class="bi bi-plus-lg"></i> Создать аккаунт</button>
                            </form>
                        </div>
                    </div>
                    <div class="card org-card">
                        <div class="card-body small">
                            <div class="fw-semibold mb-1"><i class="bi bi-phone"></i> Как входит жюри</div>
                            <p class="text-secondary mb-2">Открывает на телефоне ссылку и вводит свой код — сразу видит команды этого хакатона.</p>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control" value="<?= $h($juryUrl) ?>" readonly id="juryUrl">
                                <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('juryUrl').value);this.innerHTML='<i class=&quot;bi bi-check2&quot;></i>'"><i class="bi bi-clipboard"></i></button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-8">
                    <div class="card org-card">
                        <div class="card-body">
                            <div class="d-flex align-items-center mb-3">
                                <h3 class="h6 fw-bold mb-0 me-auto">Жюри хакатона</h3>
                                <?php if ($juryList): ?><button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Печать кодов</button><?php endif; ?>
                            </div>
                            <?php if (!$juryList): ?>
                                <p class="text-secondary mb-0">Пока нет жюри. Добавьте первого слева.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table align-middle mb-0" id="juryTable">
                                        <thead class="table-light">
                                            <tr><th>ФИО</th><th>Код</th><th class="text-center d-print-none">Оценено</th><th class="text-end d-print-none"></th></tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($juryList as $j): $hasCode = (string)$j->jury_code !== ''; ?>
                                                <tr>
                                                    <td class="fw-semibold"><?= $h($j->name) ?><?= $j->role !== 'jury' ? ' <span class="badge text-bg-light border">' . $h($j->role) . '</span>' : '' ?></td>
                                                    <td>
                                                        <?php if ($hasCode): ?>
                                                            <span class="font-monospace fs-5 fw-bold letter-spacing"><?= $h($j->jury_code) ?></span>
                                                        <?php else: ?>
                                                            <span class="text-secondary small">нет кода</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center d-print-none">
                                                        <span class="badge <?= $teams && $juryProgress[$j->id] >= count($teams) ? 'text-bg-success' : 'text-bg-light border' ?>"><?= $juryProgress[$j->id] ?> / <?= count($teams) ?></span>
                                                    </td>
                                                    <td class="text-end text-nowrap d-print-none">
                                                        <?php if ($j->role === 'jury'): ?>
                                                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#jedit<?= (int)$j->id ?>" title="Изменить"><i class="bi bi-pencil"></i></button>
                                                            <form method="POST" class="d-inline" onsubmit="return confirm('Удалить жюри «<?= $h(addslashes($j->name)) ?>» и все его оценки в этом хакатоне?')">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="delete_jury">
                                                                <input type="hidden" name="jury_id" value="<?= (int)$j->id ?>">
                                                                <button class="btn btn-sm btn-outline-danger" title="Удалить"><i class="bi bi-trash"></i></button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                                <?php if ($j->role === 'jury'): ?>
                                                <tr class="collapse d-print-none" id="jedit<?= (int)$j->id ?>">
                                                    <td colspan="4" class="bg-body-tertiary">
                                                        <form method="POST" class="row g-2 align-items-end">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="set_code">
                                                            <input type="hidden" name="jury_id" value="<?= (int)$j->id ?>">
                                                            <div class="col-sm-6">
                                                                <label class="form-label small mb-1">ФИО</label>
                                                                <input type="text" name="name" class="form-control form-control-sm" value="<?= $h($j->name) ?>">
                                                            </div>
                                                            <div class="col-sm-3">
                                                                <label class="form-label small mb-1">Новый код</label>
                                                                <input type="text" name="code" class="form-control form-control-sm font-monospace" inputmode="numeric" maxlength="6" placeholder="авто">
                                                            </div>
                                                            <div class="col-sm-3">
                                                                <button class="btn btn-sm btn-primary w-100">Сохранить</button>
                                                            </div>
                                                        </form>
                                                    </td>
                                                </tr>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <p class="text-secondary small mt-3 mb-0 d-print-none">Если жюри забыл код — откройте «Изменить» и сохраните с пустым полем кода: будет новый код, старый перестанет работать.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- КРИТЕРИИ -->
        <div class="tab-pane fade" id="tab-criteria" role="tabpanel">
            <div class="card org-card">
                <div class="card-body">
                    <h3 class="h5 fw-bold mb-3">Критерии оценки</h3>
                    <form method="POST" class="row g-2 mb-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add_criteria">
                        <div class="col-sm"><input type="text" name="name" class="form-control" placeholder="Новый критерий, например «Презентация»" required></div>
                        <div class="col-6 col-sm-auto">
                            <div class="input-group">
                                <span class="input-group-text">макс.</span>
                                <input type="number" name="max_score" min="1" value="<?= $defaultMax ?>" class="form-control" style="width: 5rem">
                            </div>
                        </div>
                        <div class="col-6 col-sm-auto"><button class="btn btn-primary w-100"><i class="bi bi-plus-lg"></i> Добавить</button></div>
                    </form>

                    <?php if (!$criteriaList): ?>
                        <p class="text-secondary mb-0">Критериев пока нет.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead class="table-light"><tr><th style="width:3rem">#</th><th>Название</th><th style="width:8rem">Макс. балл</th><th class="text-end" style="width:7rem"></th></tr></thead>
                                <tbody>
                                    <?php foreach ($criteriaList as $n => $c): $fid = 'cf' . (int)$c->id; ?>
                                        <tr>
                                            <td class="text-secondary"><?= $n + 1 ?></td>
                                            <td><input form="<?= $fid ?>" type="text" name="name" value="<?= $h($c->name) ?>" class="form-control form-control-sm" required></td>
                                            <td><input form="<?= $fid ?>" type="number" name="max_score" min="1" value="<?= criteria_max($c, $event) ?>" class="form-control form-control-sm text-center"></td>
                                            <td class="text-end text-nowrap">
                                                <form method="POST" id="<?= $fid ?>" class="d-inline">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="update_criteria">
                                                    <input type="hidden" name="criteria_id" value="<?= (int)$c->id ?>">
                                                    <button class="btn btn-sm btn-outline-primary" title="Сохранить"><i class="bi bi-check-lg"></i></button>
                                                </form>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Удалить критерий и все баллы по нему?')">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="delete_criteria">
                                                    <input type="hidden" name="criteria_id" value="<?= (int)$c->id ?>">
                                                    <button class="btn btn-sm btn-outline-danger" title="Удалить"><i class="bi bi-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><td></td><td class="text-end fw-semibold">Максимум за команду от одного жюри</td><td class="text-center fw-bold"><?= $maxTotal ?></td><td></td></tr></tfoot>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- КОМАНДЫ -->
        <div class="tab-pane fade" id="tab-teams" role="tabpanel">
            <div class="card org-card">
                <div class="card-body">
                    <h3 class="h5 fw-bold mb-3">Команды</h3>
                    <form method="POST" class="row g-2 mb-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add_team">
                        <div class="col-sm"><textarea name="name" rows="1" class="form-control" placeholder="Название команды (можно несколько — каждую с новой строки)" required></textarea></div>
                        <div class="col-sm-auto"><button class="btn btn-primary w-100"><i class="bi bi-plus-lg"></i> Добавить</button></div>
                    </form>
                    <p class="text-secondary small">Команды также создаются автоматически при одобрении <a href="/organizer/registrations.php?event=<?= $id ?>">заявки</a>.</p>

                    <?php if (!$teams): ?>
                        <p class="text-secondary mb-0">Команд пока нет.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead class="table-light"><tr><th style="width:3rem">#</th><th>Название</th><th class="text-center">Участники</th><th class="text-end" style="width:10rem"></th></tr></thead>
                                <tbody>
                                    <?php foreach ($teams as $n => $t): $fid = 'tf' . (int)$t->id; ?>
                                        <tr>
                                            <td class="text-secondary"><?= $n + 1 ?></td>
                                            <td><input form="<?= $fid ?>" type="text" name="name" value="<?= $h($t->name) ?>" class="form-control form-control-sm" required></td>
                                            <td class="text-center"><?= $memberCounts[$t->id] ?? 0 ?></td>
                                            <td class="text-end text-nowrap">
                                                <form method="POST" id="<?= $fid ?>" class="d-inline">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="update_team">
                                                    <input type="hidden" name="team_id" value="<?= (int)$t->id ?>">
                                                    <button class="btn btn-sm btn-outline-primary" title="Сохранить название"><i class="bi bi-check-lg"></i></button>
                                                </form>
                                                <a href="/organizer/team_detail.php?event_id=<?= $id ?>&team_id=<?= (int)$t->id ?>" class="btn btn-sm btn-outline-secondary" title="Участники"><i class="bi bi-people"></i></a>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Удалить команду, её участников и баллы?')">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="delete_team">
                                                    <input type="hidden" name="team_id" value="<?= (int)$t->id ?>">
                                                    <button class="btn btn-sm btn-outline-danger" title="Удалить"><i class="bi bi-trash"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- НАСТРОЙКИ -->
        <div class="tab-pane fade" id="tab-settings" role="tabpanel">
            <div class="card org-card">
                <div class="card-body">
                    <h3 class="h5 fw-bold mb-3">Настройки</h3>
                    <form method="POST" enctype="multipart/form-data">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="settings">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Название (рус)</label>
                                <input type="text" name="title" value="<?= $h($event->title) ?>" class="form-control" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Атауы (қаз)</label>
                                <input type="text" name="title_kk" value="<?= $h($event->title_kk) ?>" class="form-control">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Описание</label>
                                <textarea name="description" rows="3" class="form-control"><?= $h($event->description) ?></textarea>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label small fw-semibold">Статус</label>
                                <select name="status" class="form-select">
                                    <?php foreach (['active' => 'Активен', 'pending' => 'Ожидает', 'archived' => 'Архив'] as $v => $l): ?>
                                        <option value="<?= $v ?>" <?= $status === $v ? 'selected' : '' ?>><?= $l ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label small fw-semibold">Начало (таймер задания)</label>
                                <input type="datetime-local" name="task_start" value="<?= $h($event->task_start) ?>" class="form-control">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label small fw-semibold">Макс. балл по умолчанию</label>
                                <input type="number" name="max_score" min="1" value="<?= $defaultMax ?>" class="form-control">
                                <div class="form-text">Для новых критериев</div>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label small fw-semibold">Файл задания</label>
                                <input type="file" name="task" class="form-control">
                                <?php if ($event->task): ?><div class="form-text"><a href="/storage/<?= $h($event->task) ?>" target="_blank">Текущий файл</a></div><?php endif; ?>
                            </div>
                            <div class="col-12 d-flex flex-wrap gap-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" name="show_registration" id="sw1" <?= ($event->show_registration === null || $event->show_registration) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="sw1">Открыта регистрация</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" name="show_leaderboard" id="sw2" <?= $event->show_leaderboard ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="sw2">Показывать результаты на сайте</label>
                                </div>
                            </div>
                            <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> Сохранить</button></div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    .org-sidebar-wrap, .org-topbar, .breadcrumb, #eventTabs, .alert, footer, .org-card .btn, .tab-pane:not(#tab-jury), #tab-jury .col-lg-4 { display: none !important; }
    #tab-jury { display: block !important; opacity: 1 !important; }
    .org-main { margin: 0 !important; }
    .tab-content > .tab-pane:not(#tab-jury) { display: none !important; }
}
</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabs = document.querySelectorAll('#eventTabs [data-tab]');
    const fromHash = location.hash.slice(1);
    tabs.forEach(btn => {
        if (btn.dataset.tab === fromHash) bootstrap.Tab.getOrCreateInstance(btn).show();
        btn.addEventListener('shown.bs.tab', () => history.replaceState(null, '', '#' + btn.dataset.tab));
    });
});
</script>

<?php require '../includes/organizer_footer.php'; ?>
