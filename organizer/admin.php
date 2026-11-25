<?php
/**
 * Админка базы данных в стиле xCRUD: автоматически показывает все таблицы,
 * поиск, сортировку, добавление, редактирование, удаление и выгрузку в Excel (CSV).
 * Доступ только у пользователей с ролью admin.
 */
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    die('Доступ запрещен');
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

// Понятные названия таблиц
$tableLabels = [
    'events'              => 'Мероприятия',
    'teams'               => 'Команды',
    'teamuser'            => 'Участники команд',
    'criteria'            => 'Критерии',
    'scores'              => 'Оценки',
    'users'               => 'Пользователи (админы, жюри)',
    'juryevent'           => 'Жюри ↔ мероприятия',
    'registration'        => 'Заявки на регистрацию',
    'regmember'           => 'Участники заявок',
    'certificatetemplate' => 'Шаблоны сертификатов',
    'certificates'        => 'Сертификаты',
    'olympiad'            => 'Олимпиады',
    'olyparticipant'      => 'Участники олимпиад',
    'olytask'             => 'Задания олимпиад',
    'olyanswer'           => 'Ответы олимпиад',
];

// Связи: колонка => [таблица, поле для отображения]
$relations = [
    'event_id'        => ['events', 'title'],
    'team_id'         => ['teams', 'name'],
    'user_id'         => ['users', 'name'],
    'jury_id'         => ['users', 'name'],
    'criteria_id'     => ['criteria', 'name'],
    'registration_id' => ['registration', 'team_name'],
    'template_id'     => ['certificatetemplate', 'doc_type'],
    'team_user_id'    => ['teamuser', 'full_name'],
    'olympiad_id'     => ['olympiad', 'title'],
    'participant_id'  => ['olyparticipant', 'full_name'],
    'task_id'         => ['olytask', 'title'],
];

// Секретные колонки: не показываем и не редактируем напрямую
$secretColumns = ['password_hash', 'remember_token'];

$writer = R::getWriter();
$q = function ($name) use ($writer) { return $writer->esc($name); };

$allTables = R::inspect();
sort($allTables);

$table = $_GET['table'] ?? '';
if ($table !== '' && !in_array($table, $allTables, true)) {
    $table = '';
}

$columns = $table ? R::inspect($table) : [];
$colNames = array_keys($columns);

$relationOptions = function ($col) use ($relations, $allTables, $q) {
    static $cache = [];
    if (!isset($relations[$col])) return null;
    [$relTable, $relField] = $relations[$col];
    if (!in_array($relTable, $allTables, true)) return null;
    if (!array_key_exists($relField, R::inspect($relTable))) return null;
    if (!isset($cache[$col])) {
        $rows = R::getAll('SELECT id, ' . $q($relField) . ' AS label FROM ' . $q($relTable) . ' ORDER BY id DESC LIMIT 2000');
        $cache[$col] = [];
        foreach ($rows as $r) $cache[$col][$r['id']] = $r['label'];
    }
    return $cache[$col];
};

$isIntColumn = function ($type) {
    return (bool)preg_match('/int|numeric|decimal|double|float|real/i', (string)$type);
};

// Условие поиска
$search = trim($_GET['search'] ?? '');
$where = '';
$whereParams = [];
if ($table && $search !== '') {
    $parts = [];
    foreach ($colNames as $c) {
        if (in_array($c, $secretColumns, true)) continue;
        $parts[] = $q($c) . ' LIKE ?';
        $whereParams[] = '%' . $search . '%';
    }
    if ($parts) $where = ' WHERE (' . implode(' OR ', $parts) . ')';
}

// Сортировка
$sort = $_GET['sort'] ?? 'id';
if (!in_array($sort, $colNames, true)) $sort = in_array('id', $colNames, true) ? 'id' : ($colNames[0] ?? 'id');
$dir = strtolower($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

$visibleCols = array_values(array_filter($colNames, fn($c) => !in_array($c, $secretColumns, true)));

// ---------- Выгрузка в Excel (CSV) ----------
if ($table && isset($_GET['export'])) {
    $rows = R::getAll('SELECT * FROM ' . $q($table) . $where . ' ORDER BY ' . $q($sort) . ' ' . $dir, $whereParams);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $table . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM, чтобы Excel открыл кириллицу
    $header = [];
    foreach ($visibleCols as $c) {
        $header[] = $c;
        if ($relationOptions($c) !== null) $header[] = $c . ' (название)';
    }
    fputcsv($out, $header, ';', '"', '');
    foreach ($rows as $row) {
        $line = [];
        foreach ($visibleCols as $c) {
            $line[] = $row[$c];
            $opts = $relationOptions($c);
            if ($opts !== null) $line[] = $opts[$row[$c]] ?? '';
        }
        fputcsv($out, $line, ';', '"', '');
    }
    fclose($out);
    exit();
}

$flash = $_SESSION['admin_flash'] ?? '';
unset($_SESSION['admin_flash']);
$error = '';

$backUrl = function () use ($table) {
    $params = ['table' => $table];
    foreach (['search', 'sort', 'dir', 'page'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') $params[$k] = $_GET[$k];
    }
    return 'admin.php?' . http_build_query($params);
};

// ---------- Сохранение / удаление ----------
if ($table && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        die('Сессия устарела, обновите страницу.');
    }

    if (isset($_POST['delete_id'])) {
        R::exec('DELETE FROM ' . $q($table) . ' WHERE id = ?', [(int)$_POST['delete_id']]);
        $_SESSION['admin_flash'] = 'Запись #' . (int)$_POST['delete_id'] . ' удалена.';
        header('Location: ' . $backUrl());
        exit();
    }

    if (isset($_POST['save'])) {
        $id = (int)($_POST['id'] ?? 0);
        $set = [];
        $params = [];
        foreach ($colNames as $c) {
            if ($c === 'id' || in_array($c, $secretColumns, true)) continue;
            if (!array_key_exists('f_' . $c, $_POST)) continue;
            $val = $_POST['f_' . $c];
            if ($val === '' && $isIntColumn($columns[$c])) $val = null;
            $set[$c] = $val;
        }
        // Новый пароль для пользователя
        if (in_array('password_hash', $colNames, true) && trim($_POST['new_password'] ?? '') !== '') {
            $set['password_hash'] = password_hash(trim($_POST['new_password']), PASSWORD_DEFAULT);
        }

        if ($id > 0) {
            if ($set) {
                $sql = 'UPDATE ' . $q($table) . ' SET ' . implode(', ', array_map(fn($c) => $q($c) . ' = ?', array_keys($set))) . ' WHERE id = ?';
                R::exec($sql, array_merge(array_values($set), [$id]));
            }
            $_SESSION['admin_flash'] = 'Запись #' . $id . ' сохранена.';
        } else {
            if ($set) {
                $sql = 'INSERT INTO ' . $q($table) . ' (' . implode(', ', array_map($q, array_keys($set))) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')';
                R::exec($sql, array_values($set));
                $_SESSION['admin_flash'] = 'Запись #' . R::getInsertID() . ' добавлена.';
            }
        }
        header('Location: ' . $backUrl());
        exit();
    }
}

// ---------- Данные для вывода ----------
$mode = 'list';
$editRow = null;
if ($table && isset($_GET['edit'])) {
    $mode = 'edit';
    $editId = (int)$_GET['edit'];
    if ($editId > 0) {
        $editRow = R::getRow('SELECT * FROM ' . $q($table) . ' WHERE id = ?', [$editId]);
        if (!$editRow) { $mode = 'list'; $error = 'Запись не найдена.'; }
    }
}

$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$total = 0;
$rows = [];
if ($table && $mode === 'list') {
    $total = (int)R::getCell('SELECT COUNT(*) FROM ' . $q($table) . $where, $whereParams);
    $offset = ($page - 1) * $perPage;
    $rows = R::getAll('SELECT * FROM ' . $q($table) . $where . ' ORDER BY ' . $q($sort) . ' ' . $dir . ' LIMIT ' . $perPage . ' OFFSET ' . $offset, $whereParams);
}
$pages = max(1, (int)ceil($total / $perPage));

$counts = [];
foreach ($allTables as $t) {
    $counts[$t] = (int)R::getCell('SELECT COUNT(*) FROM ' . $q($t));
}

$url = function (array $override = []) use ($table, $search, $sort, $dir, $page) {
    $params = array_merge(['table' => $table, 'search' => $search, 'sort' => $sort, 'dir' => strtolower($dir), 'page' => $page], $override);
    return 'admin.php?' . http_build_query(array_filter($params, fn($v) => $v !== '' && $v !== null));
};

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$short = function ($v, $len = 60) use ($h) {
    $v = (string)$v;
    return mb_strlen($v) > $len ? $h(mb_substr($v, 0, $len)) . '…' : $h($v);
};

require '../includes/organizer_header.php';

$tableIcons = [
    'events' => 'bi-trophy', 'teams' => 'bi-people', 'teamuser' => 'bi-person-lines-fill', 'criteria' => 'bi-list-check',
    'scores' => 'bi-star', 'users' => 'bi-person-gear', 'juryevent' => 'bi-diagram-3', 'registration' => 'bi-inbox',
    'regmember' => 'bi-person-vcard', 'certificatetemplate' => 'bi-file-earmark-richtext', 'certificates' => 'bi-award',
    'olympiad' => 'bi-mortarboard', 'olyparticipant' => 'bi-person', 'olytask' => 'bi-journal-text', 'olyanswer' => 'bi-chat-left-text',
];
?>

<div class="container-fluid px-0" style="max-width: 1400px;">
    <div class="row g-3">
        <!-- Список таблиц -->
        <div class="col-12 col-lg-3 col-xxl-2">
            <div class="card org-card">
                <div class="card-header bg-white fw-semibold border-0 pt-3"><i class="bi bi-database"></i> Таблицы</div>
                <div class="list-group list-group-flush rounded-bottom-4">
                    <?php foreach ($allTables as $t): ?>
                        <a href="admin.php?table=<?= $h($t) ?>"
                           class="list-group-item list-group-item-action d-flex justify-content-between align-items-center small <?= $t === $table ? 'active' : '' ?>">
                            <span><i class="bi <?= $tableIcons[$t] ?? 'bi-table' ?> me-1"></i> <?= $h($tableLabels[$t] ?? $t) ?></span>
                            <span class="badge rounded-pill <?= $t === $table ? 'text-bg-light' : 'text-bg-secondary bg-opacity-25 text-secondary-emphasis' ?>"><?= $counts[$t] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-9 col-xxl-10">
            <?php if ($flash): ?>
                <div class="alert alert-success alert-dismissible fade show org-card" role="alert">
                    <i class="bi bi-check-circle"></i> <?= $h($flash) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Закрыть"></button>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger org-card"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?></div>
            <?php endif; ?>

            <?php if (!$table): ?>
                <div class="row g-3">
                    <?php foreach ($allTables as $t): ?>
                        <div class="col-6 col-md-4 col-xl-3">
                            <a href="admin.php?table=<?= $h($t) ?>" class="card org-card h-100 text-decoration-none text-body">
                                <div class="card-body d-flex align-items-center gap-3">
                                    <div class="org-stat-icon bg-primary-subtle text-primary-emphasis"><i class="bi <?= $tableIcons[$t] ?? 'bi-table' ?>"></i></div>
                                    <div class="min-w-0">
                                        <div class="fw-semibold small text-truncate"><?= $h($tableLabels[$t] ?? $t) ?></div>
                                        <div class="text-secondary small"><?= $counts[$t] ?> записей</div>
                                    </div>
                                </div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

            <?php elseif ($mode === 'edit'): ?>
                <div class="card org-card">
                    <div class="card-header bg-white border-0 pt-3 d-flex align-items-center justify-content-between">
                        <h2 class="h5 fw-bold mb-0">
                            <i class="bi <?= $tableIcons[$table] ?? 'bi-table' ?>"></i>
                            <?= $h($tableLabels[$table] ?? $table) ?>
                            <span class="text-secondary fw-normal">· <?= $editRow ? 'запись #' . (int)$editRow['id'] : 'новая запись' ?></span>
                        </h2>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="<?= $h($backUrl()) ?>">
                            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="save" value="1">
                            <input type="hidden" name="id" value="<?= $editRow ? (int)$editRow['id'] : 0 ?>">
                            <div class="row g-3">
                                <?php foreach ($colNames as $c):
                                    if ($c === 'id' || in_array($c, $secretColumns, true)) continue;
                                    $val = $editRow[$c] ?? '';
                                    $opts = $relationOptions($c);
                                    $long = mb_strlen((string)$val) > 80 || in_array($c, ['description', 'elements', 'answer_text'], true);
                                ?>
                                    <div class="<?= $long ? 'col-12' : 'col-md-6' ?>">
                                        <label class="form-label small fw-semibold mb-1"><?= $h($c) ?> <span class="text-secondary fw-normal">· <?= $h($columns[$c]) ?></span></label>
                                        <?php if ($opts !== null): ?>
                                            <select name="f_<?= $h($c) ?>" class="form-select">
                                                <option value="">—</option>
                                                <?php foreach ($opts as $oid => $olabel): ?>
                                                    <option value="<?= $h($oid) ?>" <?= (string)$oid === (string)$val ? 'selected' : '' ?>>#<?= $h($oid) ?> <?= $short($olabel, 80) ?></option>
                                                <?php endforeach; ?>
                                                <?php if ($val !== '' && $val !== null && !isset($opts[$val])): ?>
                                                    <option value="<?= $h($val) ?>" selected>#<?= $h($val) ?> (не найдено)</option>
                                                <?php endif; ?>
                                            </select>
                                        <?php elseif ($long): ?>
                                            <textarea name="f_<?= $h($c) ?>" rows="5" class="form-control font-monospace small"><?= $h($val) ?></textarea>
                                        <?php else: ?>
                                            <input type="text" name="f_<?= $h($c) ?>" value="<?= $h($val) ?>" class="form-control">
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>

                                <?php if (in_array('password_hash', $colNames, true)): ?>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-semibold mb-1"><i class="bi bi-key"></i> Новый пароль <span class="text-secondary fw-normal">· пусто = не менять</span></label>
                                        <input type="password" name="new_password" autocomplete="new-password" class="form-control">
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex gap-2 mt-4">
                                <button type="submit" class="btn btn-primary fw-semibold px-4"><i class="bi bi-check-lg"></i> Сохранить</button>
                                <a href="<?= $h($backUrl()) ?>" class="btn btn-light px-4">Отмена</a>
                            </div>
                        </form>
                    </div>
                </div>

            <?php else: ?>
                <div class="card org-card">
                    <div class="card-header bg-white border-0 pt-3">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <h2 class="h5 fw-bold mb-0">
                                <i class="bi <?= $tableIcons[$table] ?? 'bi-table' ?>"></i>
                                <?= $h($tableLabels[$table] ?? $table) ?>
                                <span class="badge rounded-pill text-bg-light border ms-1"><?= $total ?></span>
                            </h2>
                            <div class="d-flex flex-wrap gap-2">
                                <a href="<?= $h($url(['edit' => 0, 'page' => null])) ?>" class="btn btn-primary btn-sm fw-semibold"><i class="bi bi-plus-lg"></i> Добавить</a>
                                <a href="<?= $h($url(['export' => 1, 'page' => null])) ?>" class="btn btn-success btn-sm fw-semibold"><i class="bi bi-file-earmark-excel"></i> Скачать в Excel</a>
                            </div>
                        </div>
                        <form method="GET" class="mt-3">
                            <input type="hidden" name="table" value="<?= $h($table) ?>">
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" value="<?= $h($search) ?>" placeholder="Поиск по всем полям…" class="form-control">
                                <?php if ($search !== ''): ?>
                                    <a href="admin.php?table=<?= $h($table) ?>" class="btn btn-outline-secondary" title="Сбросить"><i class="bi bi-x-lg"></i></a>
                                <?php endif; ?>
                                <button class="btn btn-primary">Найти</button>
                            </div>
                        </form>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <?php foreach ($visibleCols as $c):
                                        $nextDir = ($sort === $c && $dir === 'ASC') ? 'desc' : 'asc';
                                    ?>
                                        <th class="text-nowrap">
                                            <a href="<?= $h($url(['sort' => $c, 'dir' => $nextDir, 'page' => null])) ?>" class="text-reset text-decoration-none">
                                                <?= $h($c) ?>
                                                <?php if ($sort === $c): ?><i class="bi bi-caret-<?= $dir === 'ASC' ? 'up' : 'down' ?>-fill text-primary"></i><?php endif; ?>
                                            </a>
                                        </th>
                                    <?php endforeach; ?>
                                    <th class="text-end">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$rows): ?>
                                    <tr><td colspan="<?= count($visibleCols) + 1 ?>" class="text-center text-secondary py-5"><i class="bi bi-inbox fs-3 d-block mb-1"></i> Нет записей</td></tr>
                                <?php endif; ?>
                                <?php foreach ($rows as $row): ?>
                                    <tr>
                                        <?php foreach ($visibleCols as $c):
                                            $opts = $relationOptions($c);
                                        ?>
                                            <td>
                                                <?php if ($c === 'id'): ?>
                                                    <span class="text-secondary">#<?= (int)$row[$c] ?></span>
                                                <?php else: ?>
                                                    <?= $short($row[$c]) ?>
                                                    <?php if ($opts !== null && isset($opts[$row[$c]])): ?>
                                                        <div class="text-secondary" style="font-size:.75rem"><?= $short($opts[$row[$c]], 40) ?></div>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="text-end text-nowrap">
                                            <a href="<?= $h($url(['edit' => (int)$row['id']])) ?>" class="btn btn-outline-primary btn-sm" title="Изменить"><i class="bi bi-pencil"></i></a>
                                            <form method="POST" action="<?= $h($backUrl()) ?>" class="d-inline" onsubmit="return confirm('Удалить запись #<?= (int)$row['id'] ?>? Это нельзя отменить.')">
                                                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                                                <input type="hidden" name="delete_id" value="<?= (int)$row['id'] ?>">
                                                <button class="btn btn-outline-danger btn-sm" title="Удалить"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($pages > 1): ?>
                        <div class="card-footer bg-white border-0 py-3">
                            <ul class="pagination pagination-sm flex-wrap mb-0">
                                <?php for ($p = 1; $p <= $pages; $p++): ?>
                                    <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= $h($url(['page' => $p])) ?>"><?= $p ?></a></li>
                                <?php endfor; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require '../includes/organizer_footer.php'; ?>
