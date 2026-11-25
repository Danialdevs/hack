<?php
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$filterEvent = (int)($_GET['event'] ?? 0);
$filterStatus = in_array($_GET['status'] ?? '', ['pending', 'approved', 'rejected'], true) ? $_GET['status'] : '';
$selfUrl = '/organizer/registrations.php?' . http_build_query(array_filter(['event' => $filterEvent ?: null, 'status' => $filterStatus ?: null]));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = null;
    $reg = R::load('registration', (int)($_POST['id'] ?? 0));
    if (!csrf_ok()) {
        $flash = ['danger', 'Сессия устарела, повторите действие.'];
    } elseif ($reg->id) {
        switch ($_POST['action'] ?? '') {
            case 'approve':
                if ($reg->status === 'pending') {
                    $team = R::dispense('teams');
                    $team->name = $reg->team_name;
                    $team->event_id = $reg->event_id;
                    $teamId = R::store($team);

                    $leader = R::dispense('teamuser');
                    $leader->team_id = $teamId;
                    $leader->full_name = $reg->leader_name;
                    $leader->role = 'mentor';
                    $leader->event_id = $reg->event_id;
                    R::store($leader);

                    foreach (R::findAll('regmember', 'registration_id = ?', [$reg->id]) as $m) {
                        $tu = R::dispense('teamuser');
                        $tu->team_id = $teamId;
                        $tu->full_name = $m->full_name;
                        $tu->role = 'participant';
                        $tu->event_id = $reg->event_id;
                        R::store($tu);
                    }
                    $reg->status = 'approved';
                    R::store($reg);
                    $flash = ['success', 'Заявка одобрена, команда «' . $reg->team_name . '» создана.'];
                }
                break;
            case 'reject':
                if ($reg->status === 'pending') {
                    $reg->status = 'rejected';
                    R::store($reg);
                    $flash = ['secondary', 'Заявка «' . $reg->team_name . '» отклонена.'];
                }
                break;
            case 'delete':
                R::exec('DELETE FROM regmember WHERE registration_id = ?', [$reg->id]);
                R::trash($reg);
                $flash = ['secondary', 'Заявка удалена.'];
                break;
        }
    }
    if ($flash) $_SESSION['flash'] = $flash;
    header('Location: ' . $selfUrl);
    exit();
}

$events = R::findAll('events', 'ORDER BY id DESC');

$where = [];
$params = [];
if ($filterEvent) { $where[] = 'event_id = ?'; $params[] = $filterEvent; }
$counts = ['' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach (R::getAll('SELECT status, COUNT(*) c FROM registration' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' GROUP BY status', $params) as $r) {
    $counts[$r['status']] = (int)$r['c'];
    $counts[''] += (int)$r['c'];
}
if ($filterStatus) { $where[] = 'status = ?'; $params[] = $filterStatus; }
$registrations = R::findAll('registration', ($where ? implode(' AND ', $where) . ' ' : '') . 'ORDER BY id DESC', $params);

$membersByReg = [];
if ($registrations) {
    $ids = array_keys($registrations);
    foreach (R::findAll('regmember', 'registration_id IN (' . R::genSlots($ids) . ') ORDER BY id', $ids) as $m) {
        $membersByReg[$m->registration_id][] = $m;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$h = fn($v) => htmlspecialchars((string)$v);
$statusInfo = ['pending' => ['warning', 'Ожидает'], 'approved' => ['success', 'Одобрена'], 'rejected' => ['danger', 'Отклонена']];

require '../includes/organizer_header.php';
?>

<div class="container-fluid px-0" style="max-width: 1200px;">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 class="h4 fw-bold mb-0 me-auto">Заявки на регистрацию</h2>
        <?php if ($filterEvent): ?>
            <a href="/organizer/event_detail.php?id=<?= $filterEvent ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> К хакатону</a>
        <?php endif; ?>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show">
            <?= $h($flash[1]) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card org-card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center gap-2">
            <form method="GET" class="flex-grow-1" style="max-width: 420px">
                <?php if ($filterStatus): ?><input type="hidden" name="status" value="<?= $h($filterStatus) ?>"><?php endif; ?>
                <select name="event" class="form-select" onchange="this.form.submit()">
                    <option value="">Все хакатоны</option>
                    <?php foreach ($events as $ev): ?>
                        <option value="<?= (int)$ev->id ?>" <?= $filterEvent === (int)$ev->id ? 'selected' : '' ?>><?= $h(event_titles($ev)[0]) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <div class="btn-group flex-wrap" role="group">
                <?php foreach (['' => 'Все', 'pending' => 'Ожидают', 'approved' => 'Одобрены', 'rejected' => 'Отклонены'] as $st => $label): ?>
                    <a href="?<?= http_build_query(array_filter(['event' => $filterEvent ?: null, 'status' => $st ?: null])) ?>"
                       class="btn btn-sm <?= $filterStatus === $st ? 'btn-primary' : 'btn-outline-primary' ?>">
                        <?= $label ?> <span class="badge <?= $filterStatus === $st ? 'text-bg-light' : 'text-bg-secondary' ?>"><?= $counts[$st] ?? 0 ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if (!$registrations): ?>
        <div class="card org-card"><div class="card-body text-center text-secondary py-5"><i class="bi bi-inbox fs-1 d-block mb-2"></i>Заявок нет</div></div>
    <?php else: ?>
        <div class="card org-card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Команда</th>
                            <?php if (!$filterEvent): ?><th class="d-none d-lg-table-cell">Хакатон</th><?php endif; ?>
                            <th class="d-none d-md-table-cell">Школа</th>
                            <th class="d-none d-md-table-cell">Руководитель</th>
                            <th class="text-center">Уч.</th>
                            <th class="text-center">Статус</th>
                            <th class="text-end"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($registrations as $reg):
                            $members = $membersByReg[$reg->id] ?? [];
                            [$sc, $sl] = $statusInfo[$reg->status] ?? ['secondary', $reg->status];
                            $regEvent = $filterEvent ? null : ($events[$reg->event_id] ?? null);
                        ?>
                            <tr role="button" data-bs-toggle="collapse" data-bs-target="#reg<?= (int)$reg->id ?>">
                                <td>
                                    <div class="fw-semibold"><?= $h($reg->team_name) ?></div>
                                    <div class="small text-secondary"><?= $h($reg->created_at) ?></div>
                                </td>
                                <?php if (!$filterEvent): ?><td class="d-none d-lg-table-cell small"><?= $h($regEvent ? event_titles($regEvent)[0] : '—') ?></td><?php endif; ?>
                                <td class="d-none d-md-table-cell small"><?= $h($reg->school) ?></td>
                                <td class="d-none d-md-table-cell small"><?= $h($reg->leader_name) ?></td>
                                <td class="text-center"><?= count($members) ?></td>
                                <td class="text-center"><span class="badge text-bg-<?= $sc ?>"><?= $h($sl) ?></span></td>
                                <td class="text-end text-nowrap" onclick="event.stopPropagation()">
                                    <?php if ($reg->status === 'pending'): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Одобрить заявку и создать команду?')">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int)$reg->id ?>">
                                            <button class="btn btn-sm btn-success" title="Одобрить"><i class="bi bi-check-lg"></i><span class="d-none d-xl-inline"> Одобрить</span></button>
                                        </form>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Отклонить заявку?')">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= (int)$reg->id ?>">
                                            <button class="btn btn-sm btn-outline-warning" title="Отклонить"><i class="bi bi-x-lg"></i></button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Удалить заявку навсегда?')">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$reg->id ?>">
                                        <button class="btn btn-sm btn-outline-danger" title="Удалить"><i class="bi bi-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                            <tr class="collapse" id="reg<?= (int)$reg->id ?>">
                                <td colspan="7" class="bg-body-tertiary">
                                    <div class="row g-3 small py-1">
                                        <div class="col-md-5">
                                            <div class="text-secondary">Руководитель</div>
                                            <div class="fw-semibold"><?= $h($reg->leader_name) ?></div>
                                            <?php if ($reg->leader_phone): ?><div><i class="bi bi-telephone"></i> <a href="tel:<?= $h($reg->leader_phone) ?>"><?= $h($reg->leader_phone) ?></a></div><?php endif; ?>
                                            <?php if ($reg->leader_email): ?><div><i class="bi bi-envelope"></i> <?= $h($reg->leader_email) ?></div><?php endif; ?>
                                            <div class="text-secondary mt-2">Школа</div>
                                            <div><?= $h($reg->school) ?></div>
                                        </div>
                                        <div class="col-md-7">
                                            <div class="text-secondary">Участники (<?= count($members) ?>)</div>
                                            <ol class="mb-0 ps-3">
                                                <?php foreach ($members as $m): ?>
                                                    <li><span class="fw-semibold"><?= $h($m->full_name) ?></span><?php if ($m->birth_date): ?> <span class="text-secondary"><?= $h($m->birth_date) ?></span><?php endif; ?></li>
                                                <?php endforeach; ?>
                                            </ol>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <p class="text-secondary small mt-2">Нажмите на строку, чтобы увидеть участников и контакты.</p>
    <?php endif; ?>
</div>

<?php require '../includes/organizer_footer.php'; ?>
