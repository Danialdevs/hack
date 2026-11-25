<?php
/**
 * Страница жюри: вход по 6-значному коду и оценивание своего хакатона.
 * Ничего лишнего: одно мероприятие, список команд, баллы сохраняются сами.
 */
require __DIR__ . '/../includes/auth.php';
app_ensure_schema();

if (empty($_SESSION['jury_csrf'])) $_SESSION['jury_csrf'] = bin2hex(random_bytes(16));

if (isset($_GET['logout'])) {
    unset($_SESSION['jury_id']);
    header('Location: /jury/');
    exit();
}

$ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 64);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['code'])) {
    $code = preg_replace('/\D/', '', (string)$_POST['code']);
    $recentFails = 0;
    try {
        R::exec('DELETE FROM loginfail WHERE created < ?', [time() - 3600]);
        $recentFails = (int)R::getCell('SELECT COUNT(*) FROM loginfail WHERE ip = ? AND created > ?', [$ip, time() - 900]);
    } catch (Exception $e) { /* таблицы ещё нет */ }

    if ($recentFails >= 15) {
        $error = 'Слишком много попыток. Подождите 15 минут.';
    } else {
        $user = strlen($code) === 6 ? R::findOne('users', "role = 'jury' AND jury_code = ?", [$code]) : null;
        if ($user && jury_event_id($user)) {
            session_regenerate_id(true);
            $_SESSION['jury_id'] = (int)$user->id;
            header('Location: /jury/');
            exit();
        }
        $f = R::dispense('loginfail');
        $f->ip = $ip;
        $f->created = time();
        R::store($f);
        $error = 'Код не найден. Проверьте цифры.';
    }
}

$jury = null;
$event = null;
if (!empty($_SESSION['jury_id'])) {
    $jury = R::load('users', (int)$_SESSION['jury_id']);
    if (!$jury->id || $jury->role !== 'jury' || $jury->jury_code === null || $jury->jury_code === '') {
        unset($_SESSION['jury_id']);
        $jury = null;
    } else {
        $event = R::load('events', jury_event_id($jury));
        if (!$event->id) { unset($_SESSION['jury_id']); $jury = null; $event = null; }
    }
}

if ($jury) {
    $criteria = array_values(R::findAll('criteria', 'event_id = ? ORDER BY id', [$event->id]));
    $teams = array_values(R::findAll('teams', 'event_id = ? ORDER BY id', [$event->id]));
    $myScores = [];
    foreach (R::getAll('SELECT s.team_id, s.criteria_id, s.score FROM scores s JOIN teams t ON t.id = s.team_id WHERE t.event_id = ? AND s.jury_id = ?', [$event->id, $jury->id]) as $row) {
        $myScores[$row['team_id']][$row['criteria_id']] = (int)$row['score'];
    }
    $maxTotal = 0;
    foreach ($criteria as $c) $maxTotal += criteria_max($c, $event);
    [$titleMain, $titleSecond] = event_titles($event);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0d6efd">
    <title>Жюри<?= $jury ? ' · ' . htmlspecialchars($titleMain) : '' ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background: #f3f5f9; }
        .code-input { font-size: 2.2rem; letter-spacing: .5em; text-align: center; font-variant-numeric: tabular-nums; padding-left: 1.2rem; }
        .score-input { width: 5.5rem; font-size: 1.25rem; text-align: center; font-weight: 600; }
        .score-input.is-saved { border-color: #198754; }
        .score-input.is-saving { border-color: #fd7e14; }
        .score-input.is-error { border-color: #dc3545; background: #fff5f5; }
        .team-card { scroll-margin-top: 4.5rem; }
        .crit-name { line-height: 1.2; }
        .save-bar { font-size: .85rem; }
    </style>
</head>
<body>

<?php if (!$jury): ?>
    <main class="container py-5" style="max-width: 420px;">
        <div class="text-center mb-4">
            <div class="d-inline-grid bg-primary text-white rounded-4 mb-3" style="width:64px;height:64px;place-items:center;font-size:1.8rem"><i class="bi bi-clipboard-check"></i></div>
            <h1 class="h3 fw-bold mb-1">Жюри</h1>
            <p class="text-secondary mb-0">Қазылар алқасы</p>
        </div>
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <?php if ($error): ?>
                    <div class="alert alert-danger py-2"><i class="bi bi-exclamation-triangle"></i> <?= htmlspecialchars($error) ?></div>
                <?php endif; ?>
                <form method="POST" autocomplete="off">
                    <label for="code" class="form-label fw-semibold">Введите ваш код</label>
                    <input type="text" id="code" name="code" class="form-control form-control-lg code-input mb-3"
                           inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="••••••" required autofocus>
                    <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold">Войти</button>
                </form>
                <p class="text-secondary small text-center mt-3 mb-0">Код из 6 цифр выдаёт организатор</p>
            </div>
        </div>
    </main>
    <script>
        // Вход сразу после 6-й цифры
        const ci = document.getElementById('code');
        ci.addEventListener('input', () => {
            ci.value = ci.value.replace(/\D/g, '').slice(0, 6);
            if (ci.value.length === 6) ci.form.submit();
        });
    </script>

<?php else: ?>
    <nav class="navbar bg-white border-bottom sticky-top">
        <div class="container" style="max-width: 720px;">
            <div class="d-flex flex-column lh-sm overflow-hidden me-2">
                <span class="fw-bold text-truncate"><?= htmlspecialchars($titleMain) ?></span>
                <span class="small text-secondary text-truncate"><i class="bi bi-person"></i> <?= htmlspecialchars($jury->name) ?></span>
            </div>
            <a href="?logout=1" class="btn btn-outline-secondary btn-sm flex-shrink-0"><i class="bi bi-box-arrow-right"></i> Выйти</a>
        </div>
        <div class="container save-bar pb-2" style="max-width: 720px;">
            <span id="saveStatus" class="text-success"><i class="bi bi-check-circle"></i> Все оценки сохранены</span>
            <span class="text-secondary float-end" id="progress"></span>
        </div>
    </nav>

    <main class="container py-3" style="max-width: 720px;">
        <?php if (!$criteria || !$teams): ?>
            <div class="alert alert-info">
                <?= !$criteria ? 'Критерии оценки ещё не добавлены.' : 'Команды ещё не добавлены.' ?>
                Обратитесь к организатору.
            </div>
        <?php endif; ?>

        <?php if ($criteria && $teams): ?>
            <p class="text-secondary small mb-3">Введите баллы — они сохраняются автоматически.</p>
        <?php endif; ?>

        <?php foreach ($teams as $i => $team):
            $teamTotal = 0;
            foreach ($criteria as $c) $teamTotal += $myScores[$team->id][$c->id] ?? 0;
        ?>
            <div class="card border-0 shadow-sm rounded-4 mb-3 team-card" id="team-<?= (int)$team->id ?>" data-team="<?= (int)$team->id ?>">
                <div class="card-header bg-white border-0 pt-3 d-flex align-items-center gap-2">
                    <span class="badge text-bg-light border"><?= $i + 1 ?></span>
                    <h2 class="h6 fw-bold mb-0 flex-grow-1"><?= htmlspecialchars($team->name) ?></h2>
                    <span class="badge rounded-pill text-bg-primary fs-6"><span class="team-total"><?= $teamTotal ?></span> / <?= $maxTotal ?></span>
                </div>
                <div class="card-body pt-1 pb-2">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                        <?php foreach ($criteria as $c):
                            $max = criteria_max($c, $event);
                            $val = $myScores[$team->id][$c->id] ?? null;
                        ?>
                            <tr>
                                <td class="crit-name"><?= htmlspecialchars($c->name) ?><div class="small text-secondary">0–<?= $max ?></div></td>
                                <td class="text-end" style="width: 6.5rem;">
                                    <input type="number" class="form-control score-input ms-auto <?= $val !== null ? 'is-saved' : '' ?>"
                                           inputmode="numeric" min="0" max="<?= $max ?>" step="1"
                                           data-team="<?= (int)$team->id ?>" data-criteria="<?= (int)$c->id ?>" data-max="<?= $max ?>"
                                           value="<?= $val !== null ? $val : '' ?>" placeholder="–">
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>

        <p class="text-center text-secondary small mt-4 mb-5">Ekibastuz Hub · жюри</p>
    </main>

    <script>
    (() => {
        const csrf = <?= json_encode($_SESSION['jury_csrf']) ?>;
        const statusEl = document.getElementById('saveStatus');
        const progressEl = document.getElementById('progress');
        const inputs = [...document.querySelectorAll('.score-input')];
        const timers = new Map();
        const pending = new Set();
        const failing = new Set();

        function setStatus() {
            if (failing.size) {
                statusEl.className = 'text-danger';
                statusEl.innerHTML = '<i class="bi bi-wifi-off"></i> Нет связи — повторяем сохранение…';
            } else if (pending.size) {
                statusEl.className = 'text-warning-emphasis';
                statusEl.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Сохранение…';
            } else {
                statusEl.className = 'text-success';
                statusEl.innerHTML = '<i class="bi bi-check-circle"></i> Все оценки сохранены';
            }
        }

        function updateTotals() {
            let done = 0;
            document.querySelectorAll('.team-card').forEach(card => {
                const ins = card.querySelectorAll('.score-input');
                let sum = 0, filled = 0;
                ins.forEach(i => { if (i.value !== '') { sum += parseInt(i.value, 10) || 0; filled++; } });
                card.querySelector('.team-total').textContent = sum;
                if (filled === ins.length) done++;
            });
            const total = document.querySelectorAll('.team-card').length;
            if (total) progressEl.textContent = 'Оценено команд: ' + done + ' из ' + total;
        }

        async function save(input, attempt = 0) {
            const key = input.dataset.team + ':' + input.dataset.criteria;
            pending.add(key);
            input.classList.remove('is-saved', 'is-error');
            input.classList.add('is-saving');
            setStatus();
            const body = new URLSearchParams({ team_id: input.dataset.team, criteria_id: input.dataset.criteria, score: input.value, csrf });
            try {
                const r = await fetch('/jury/save.php', { method: 'POST', body, credentials: 'same-origin' });
                const data = await r.json().catch(() => ({}));
                if (r.status === 401) { location.href = '/jury/'; return; }
                if (!r.ok || data.status !== 'ok') {
                    if (r.status >= 400 && r.status < 500) {
                        pending.delete(key);
                        failing.delete(key);
                        input.classList.remove('is-saving');
                        input.classList.add('is-error');
                        alert(data.message || 'Ошибка сохранения');
                        setStatus();
                        return;
                    }
                    throw new Error('server');
                }
                pending.delete(key);
                failing.delete(key);
                input.classList.remove('is-saving');
                input.classList.add('is-saved');
                setStatus();
            } catch (e) {
                failing.add(key);
                input.classList.remove('is-saving');
                input.classList.add('is-error');
                setStatus();
                setTimeout(() => save(input, attempt + 1), Math.min(15000, 2000 * (attempt + 1)));
            }
        }

        inputs.forEach(input => {
            input.addEventListener('focus', () => input.select());
            input.addEventListener('input', () => {
                const max = parseInt(input.dataset.max, 10);
                if (input.value !== '') {
                    let v = parseInt(input.value, 10);
                    if (isNaN(v) || v < 0) v = 0;
                    if (v > max) v = max;
                    if (String(v) !== input.value) input.value = v;
                }
                updateTotals();
                clearTimeout(timers.get(input));
                timers.set(input, setTimeout(() => { timers.delete(input); save(input); }, 700));
            });
            input.addEventListener('blur', () => {
                if (timers.has(input)) { clearTimeout(timers.get(input)); timers.delete(input); }
                else return;
                save(input);
            });
            input.addEventListener('keydown', e => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    const next = inputs[inputs.indexOf(input) + 1];
                    next ? next.focus() : input.blur();
                }
            });
        });

        window.addEventListener('beforeunload', e => { if (pending.size) { e.preventDefault(); e.returnValue = ''; } });
        updateTotals();
    })();
    </script>
<?php endif; ?>

</body>
</html>
