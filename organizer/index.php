<?php
include '../includes/auth.php';
app_ensure_schema();

// Кабинет только для админа: старую сессию жюри здесь сбрасываем
if (isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') !== 'admin') {
    unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_role'], $_SESSION['user_event_id']);
    setcookie('remember_token', '', time() - 3600, '/');
    $error = 'Жюри входят по 6-значному коду на странице /jury/';
}

if (isset($_GET['logout'])) {
    // Удаляем remember-токен из БД
    if (isset($_SESSION['user_id'])) {
        $logoutUser = R::load('users', $_SESSION['user_id']);
        if ($logoutUser->id) {
            $logoutUser->remember_token = null;
            R::store($logoutUser);
        }
    }
    setcookie('remember_token', '', time() - 3600, '/');
    session_unset();
    session_destroy();
    header('Location: /organizer/');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    if (isset($_SESSION['user_id'])) {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        $newLogin = trim((string)($_POST['new_login'] ?? ''));
        $user = R::load('users', $_SESSION['user_id']);
        $loginTaken = $newLogin !== '' && R::getCell('SELECT COUNT(*) FROM users WHERE LOWER(login) = ? AND id <> ?', [mb_strtolower($newLogin), $user->id]);

        if (!password_verify($currentPassword, $user->password_hash)) {
            $passError = 'Неверный текущий пароль.';
        } elseif ($newLogin === '') {
            $passError = 'Логин не может быть пустым.';
        } elseif ($loginTaken) {
            $passError = 'Такой логин уже занят.';
        } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
            $passError = 'Новый пароль должен быть не менее 6 символов.';
        } elseif ($newPassword !== $confirmPassword) {
            $passError = 'Пароли не совпадают.';
        } else {
            $user->login = $newLogin;
            if ($newPassword !== '') $user->password_hash = password_hash($newPassword, PASSWORD_DEFAULT);
            R::store($user);
            $passSuccess = $newPassword !== '' ? 'Логин и пароль сохранены.' : 'Логин сохранён.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $login = mb_strtolower(trim((string)$_POST['login']));
    $password = (string)($_POST['password'] ?? '');
    $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 64);
    $fails = 0;
    try { $fails = (int)R::getCell('SELECT COUNT(*) FROM loginfail WHERE ip = ? AND created > ?', [$ip, time() - 900]); } catch (Exception $e) {}

    // Вход по логину (или ФИО) + пароль; только администраторы
    $user = null;
    if ($fails < 15 && $login !== '') {
        foreach (R::findAll('users', "role = 'admin'") as $u) {
            if (mb_strtolower(trim((string)$u->login)) === $login || mb_strtolower(trim((string)$u->name)) === $login) { $user = $u; break; }
        }
    }

    if ($fails >= 15) {
        $error = 'Слишком много попыток. Подождите 15 минут.';
    } elseif ($user && password_verify($password, $user->password_hash)) {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user->id;
        $_SESSION['user_name'] = $user->name;
        $_SESSION['user_role'] = $user->role;
        $_SESSION['user_event_id'] = $user->event_id ?? 0;

        // Remember-токен на 30 дней
        $token = bin2hex(random_bytes(32));
        $user->remember_token = $token;
        R::store($user);
        setcookie('remember_token', $token, time() + 2592000, '/');

        header('Location: /organizer/');
        exit();
    } else {
        $f = R::dispense('loginfail');
        $f->ip = $ip;
        $f->created = time();
        R::store($f);
        $error = 'Неверный логин или пароль.';
    }
}

include '../includes/organizer_header.php';

$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
?>

<?php if (!isset($_SESSION['user_id'])): ?>
    <div class="container" style="max-width: 440px;">
        <div class="text-center mt-5 mb-4">
            <div class="org-stat-icon bg-primary text-white mb-3 mx-auto" style="width:64px;height:64px;font-size:1.8rem"><i class="bi bi-lightning-charge-fill"></i></div>
            <h1 class="h3 fw-bold mb-1">Ekibastuz Hub</h1>
            <p class="text-secondary mb-0">Кабинет организатора</p>
        </div>
        <div class="card org-card">
            <div class="card-body p-4">
                <h2 class="h5 fw-semibold mb-3">Вход</h2>
                <?php if (isset($error)): ?>
                    <div class="alert alert-danger py-2 small"><i class="bi bi-exclamation-triangle"></i> <?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <form method="POST" action="">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Логин</label>
                        <input type="text" name="login" class="form-control form-control-lg" autocomplete="username" autocapitalize="none" required autofocus value="<?= htmlspecialchars($_POST['login'] ?? '') ?>">
                    </div>
                    <div class="mb-4">
                        <label class="form-label small fw-semibold">Пароль</label>
                        <input type="password" name="password" class="form-control form-control-lg" autocomplete="current-password" placeholder="••••••" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold"><i class="bi bi-box-arrow-in-right"></i> Войти</button>
                </form>
            </div>
        </div>
        <p class="text-center mt-3 small">
            <a href="/jury/" class="text-decoration-none"><i class="bi bi-clipboard-check"></i> Вход для жюри по коду</a>
            <span class="text-secondary mx-2">·</span>
            <a href="/" class="text-secondary text-decoration-none">На сайт</a>
        </p>
    </div>

<?php else:
    // Мероприятия: новые сверху. Жюри видит только свои.
    $events = $orgEvents;

    if ($isAdmin) {
        $stats = [
            ['Хакатоны',       R::count('events'),                                  'bi-trophy',       'primary',  '/organizer/events.php'],
            ['Команды',        R::count('teams'),                                   'bi-people',       'success',  '/organizer/admin.php?table=teams'],
            ['Новые заявки',   R::count('registration', 'status = ?', ['pending']), 'bi-inbox',        'warning',  '/organizer/registrations.php'],
            ['Жюри',           R::count('users', 'role = ?', ['jury']),             'bi-person-badge', 'info',     '/organizer/events.php'],
        ];
    }
?>
    <div class="container-fluid px-0" style="max-width: 1200px;">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
            <div>
                <h2 class="h3 fw-bold mb-1">Добрый день, <?= htmlspecialchars($_SESSION['user_name']) ?></h2>
                <p class="text-secondary mb-0">Управление хакатонами, жюри и заявками</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($isAdmin): ?>
                    <a href="/organizer/event_add.php" class="btn btn-primary fw-semibold"><i class="bi bi-plus-lg"></i> Новый хакатон</a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#passwordModal"><i class="bi bi-key"></i> Логин и пароль</button>
            </div>
        </div>

        <?php if ($isAdmin): ?>
            <div class="row g-3 mb-4">
                <?php foreach ($stats as [$label, $value, $icon, $color, $href]): ?>
                    <div class="col-6 col-xl-3">
                        <a href="<?= $href ?>" class="card org-card h-100 text-decoration-none text-body">
                            <div class="card-body d-flex align-items-center gap-3">
                                <div class="org-stat-icon bg-<?= $color ?>-subtle text-<?= $color ?>-emphasis"><i class="bi <?= $icon ?>"></i></div>
                                <div>
                                    <div class="fs-3 fw-bold lh-1"><?= (int)$value ?></div>
                                    <div class="text-secondary small"><?= $label ?></div>
                                </div>
                            </div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h3 class="h5 fw-bold mb-3">Мероприятия</h3>
        <?php if (!$events): ?>
            <div class="card org-card"><div class="card-body text-secondary">Пока нет мероприятий<?= $isAdmin ? '' : ', назначенных вам' ?>.</div></div>
        <?php endif; ?>
        <div class="row g-3">
            <?php foreach ($events as $event):
                [$titleMain, $titleSecond] = event_titles($event);
                $teamCount = R::count('teams', 'event_id = ?', [$event->id]);
                $status = $event->status ?: 'active';
                $statusBadge = ['active' => ['success', 'Активен'], 'pending' => ['warning', 'Ожидает'], 'archived' => ['secondary', 'Архив']][$status] ?? ['secondary', $status];
                $date = '';
                if (!empty($event->task_start) && strtotime($event->task_start)) {
                    $date = date('d.m.Y H:i', strtotime($event->task_start));
                }
            ?>
                <div class="col-12 col-md-6 col-xl-4">
                    <div class="card org-card h-100">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <span class="badge text-bg-<?= $statusBadge[0] ?>"><?= htmlspecialchars($statusBadge[1]) ?></span>
                                <span class="text-secondary small">#<?= (int)$event->id ?></span>
                            </div>
                            <h4 class="h6 fw-bold mb-1"><?= htmlspecialchars($titleMain) ?></h4>
                            <?php if ($titleSecond !== ''): ?>
                                <p class="text-secondary small mb-2"><?= htmlspecialchars($titleSecond) ?></p>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-3 text-secondary small mb-3">
                                <span><i class="bi bi-people"></i> <?= $teamCount ?> команд</span>
                                <?php if ($date): ?><span><i class="bi bi-calendar-event"></i> <?= $date ?></span><?php endif; ?>
                            </div>
                            <div class="mt-auto d-flex flex-wrap gap-2">
                                <a href="/organizer/event_detail.php?id=<?= (int)$event->id ?>" class="btn btn-primary btn-sm fw-semibold"><i class="bi bi-gear"></i> Управление</a>
                                <a href="/organizer/event_detail.php?id=<?= (int)$event->id ?>#results" class="btn btn-outline-success btn-sm"><i class="bi bi-bar-chart"></i> Результаты</a>
                                <a href="/event.php?id=<?= (int)$event->id ?>" target="_blank" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye"></i> На сайте</a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Смена пароля -->
    <div class="modal fade" id="passwordModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="">
                    <input type="hidden" name="change_password" value="1">
                    <div class="modal-header">
                        <h5 class="modal-title fw-semibold"><i class="bi bi-key"></i> Логин и пароль</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
                    </div>
                    <div class="modal-body">
                        <?php if (isset($passError)): ?>
                            <div class="alert alert-danger py-2 small"><?= htmlspecialchars($passError) ?></div>
                        <?php endif; ?>
                        <?php if (isset($passSuccess)): ?>
                            <div class="alert alert-success py-2 small"><?= htmlspecialchars($passSuccess) ?></div>
                        <?php endif; ?>
                        <?php $me = R::load('users', $_SESSION['user_id']); ?>
                        <label class="form-label small fw-semibold">Логин для входа</label>
                        <input type="text" name="new_login" value="<?= htmlspecialchars($me->login ?: $me->name) ?>" required class="form-control mb-3" autocapitalize="none" autocomplete="username">
                        <label class="form-label small fw-semibold">Новый пароль <span class="text-secondary fw-normal">(пусто — не менять)</span></label>
                        <input type="password" name="new_password" placeholder="Новый пароль" class="form-control mb-2" autocomplete="new-password">
                        <input type="password" name="confirm_password" placeholder="Повторите новый пароль" class="form-control mb-3" autocomplete="new-password">
                        <label class="form-label small fw-semibold">Текущий пароль</label>
                        <input type="password" name="current_password" placeholder="Для подтверждения" required class="form-control" autocomplete="current-password">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php if (isset($passError) || isset($passSuccess)): ?>
        <script>document.addEventListener('DOMContentLoaded', () => new bootstrap.Modal('#passwordModal').show());</script>
    <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/organizer_footer.php'; ?>
