<?php
require '../includes/auth.php';
app_ensure_schema();

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$error = '';
$lines = fn($key) => array_values(array_filter(array_map('trim', explode("\n", (string)($_POST[$key] ?? '')))));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $defaultMax = max(1, (int)($_POST['max_score'] ?? 10));
    $taskFilename = '';

    if (!csrf_ok()) {
        $error = 'Сессия устарела, отправьте форму ещё раз.';
    } elseif ($title === '') {
        $error = 'Введите название хакатона.';
    } elseif (isset($_FILES['task']) && $_FILES['task']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['task']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'doc', 'docx', 'zip', 'rar', '7z', 'txt', 'ppt', 'pptx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg'], true)) {
            $error = 'Этот тип файла нельзя загрузить.';
        } else {
            if (!is_dir('../storage/')) mkdir('../storage/', 0777, true);
            $taskFilename = uniqid('task_') . '.' . $ext;
            if (!move_uploaded_file($_FILES['task']['tmp_name'], '../storage/' . $taskFilename)) $error = 'Ошибка при загрузке файла.';
        }
    }

    if (!$error) {
        $event = R::dispense('events');
        $event->title = $title;
        $event->title_kk = trim($_POST['title_kk'] ?? '');
        $event->description = trim($_POST['description'] ?? '');
        $event->task_start = $_POST['task_start'] ?? '';
        $event->task = $taskFilename;
        $event->max_score = $defaultMax;
        $event->show_leaderboard = isset($_POST['show_leaderboard']) ? 1 : 0;
        $event->show_registration = isset($_POST['show_registration']) ? 1 : 0;
        $event->status = 'active';
        $event->slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
        $event->type = '';
        $newId = R::store($event);

        // Критерии: «Название | 10» — с максимальным баллом, иначе по умолчанию
        foreach ($lines('criteria') as $line) {
            $parts = array_map('trim', explode('|', $line, 2));
            if ($parts[0] === '') continue;
            $c = R::dispense('criteria');
            $c->name = $parts[0];
            $c->event_id = $newId;
            $c->max_score = isset($parts[1]) && (int)$parts[1] > 0 ? (int)$parts[1] : $defaultMax;
            R::store($c);
        }
        foreach ($lines('teams') as $name) {
            $t = R::dispense('teams');
            $t->name = $name;
            $t->event_id = $newId;
            R::store($t);
        }
        foreach ($lines('jury') as $name) {
            $u = R::dispense('users');
            $u->name = $name;
            $u->role = 'jury';
            $u->event_id = $newId;
            $u->jury_code = jury_new_code();
            $u->password_hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            R::store($u);
        }

        $_SESSION['flash'] = ['success', 'Хакатон создан.' . ($lines('jury') ? ' Коды жюри — во вкладке «Жюри».' : '')];
        header('Location: /organizer/event_detail.php?id=' . $newId . ($lines('jury') ? '#jury' : '#criteria'));
        exit();
    }
}

$v = fn($k, $d = '') => htmlspecialchars((string)($_POST[$k] ?? $d));
require '../includes/organizer_header.php';
?>

<div class="container-fluid px-0" style="max-width: 900px;">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="/organizer/">Главная</a></li>
            <li class="breadcrumb-item"><a href="/organizer/events.php">Хакатоны</a></li>
            <li class="breadcrumb-item active">Новый</li>
        </ol>
    </nav>
    <h2 class="h4 fw-bold mb-3">Новый хакатон</h2>

    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="card org-card mb-3">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Название (рус) *</label>
                        <input type="text" name="title" value="<?= $v('title') ?>" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Атауы (қаз)</label>
                        <input type="text" name="title_kk" value="<?= $v('title_kk') ?>" class="form-control">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Описание</label>
                        <textarea name="description" rows="2" class="form-control"><?= $v('description') ?></textarea>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <label class="form-label small fw-semibold">Начало (таймер задания)</label>
                        <input type="datetime-local" name="task_start" value="<?= $v('task_start') ?>" class="form-control">
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <label class="form-label small fw-semibold">Файл задания</label>
                        <input type="file" name="task" class="form-control">
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <label class="form-label small fw-semibold">Макс. балл по умолчанию</label>
                        <input type="number" name="max_score" min="1" value="<?= $v('max_score', '10') ?>" class="form-control">
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="show_registration" id="sw1" <?= $_SERVER['REQUEST_METHOD'] !== 'POST' || isset($_POST['show_registration']) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="sw1">Открыта регистрация</label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="show_leaderboard" id="sw2" <?= isset($_POST['show_leaderboard']) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="sw2">Показывать результаты на сайте</label>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="card org-card h-100"><div class="card-body">
                    <label class="form-label fw-semibold"><i class="bi bi-list-check"></i> Критерии</label>
                    <textarea name="criteria" rows="6" class="form-control" placeholder="Презентация | 10&#10;Код | 20&#10;Дизайн"><?= $v('criteria') ?></textarea>
                    <div class="form-text">По одному в строке. «| 20» — свой макс. балл.</div>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card org-card h-100"><div class="card-body">
                    <label class="form-label fw-semibold"><i class="bi bi-people"></i> Команды</label>
                    <textarea name="teams" rows="6" class="form-control" placeholder="Команда 1&#10;Команда 2"><?= $v('teams') ?></textarea>
                    <div class="form-text">Можно позже — или из одобренных заявок.</div>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card org-card h-100"><div class="card-body">
                    <label class="form-label fw-semibold"><i class="bi bi-person-badge"></i> Жюри (ФИО)</label>
                    <textarea name="jury" rows="6" class="form-control" placeholder="Иванов Иван&#10;Петрова Анна"><?= $v('jury') ?></textarea>
                    <div class="form-text">Каждому создастся 6-значный код.</div>
                </div></div>
            </div>
        </div>

        <button class="btn btn-primary btn-lg"><i class="bi bi-check-lg"></i> Создать хакатон</button>
        <a href="/organizer/events.php" class="btn btn-link text-secondary">Отмена</a>
    </form>
</div>

<?php require '../includes/organizer_footer.php'; ?>
