<?php
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

// Удаление хакатона со всеми данными
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete' && csrf_ok()) {
    $id = (int)($_POST['id'] ?? 0);
    $event = R::load('events', $id);
    if ($event->id) {
        $criteriaIds = R::getCol('SELECT id FROM criteria WHERE event_id = ?', [$id]);
        $teamIds = R::getCol('SELECT id FROM teams WHERE event_id = ?', [$id]);
        if ($criteriaIds) R::exec('DELETE FROM scores WHERE criteria_id IN (' . R::genSlots($criteriaIds) . ')', $criteriaIds);
        if ($teamIds) {
            R::exec('DELETE FROM scores WHERE team_id IN (' . R::genSlots($teamIds) . ')', $teamIds);
            R::exec('DELETE FROM teamuser WHERE team_id IN (' . R::genSlots($teamIds) . ')', $teamIds);
        }
        R::exec('DELETE FROM criteria WHERE event_id = ?', [$id]);
        R::exec('DELETE FROM teams WHERE event_id = ?', [$id]);
        R::exec('DELETE FROM juryevent WHERE event_id = ?', [$id]);
        R::exec("DELETE FROM users WHERE role = 'jury' AND event_id = ?", [$id]);
        R::trash($event);
        $_SESSION['flash'] = ['secondary', 'Хакатон удалён.'];
    }
    header('Location: /organizer/events.php');
    exit();
}

$events = R::findAll('events', 'ORDER BY id DESC');
$stats = [];
foreach (R::getAll('SELECT event_id, COUNT(*) c FROM teams GROUP BY event_id') as $r) $stats[$r['event_id']]['teams'] = (int)$r['c'];
foreach (R::getAll("SELECT event_id, COUNT(*) c FROM users WHERE role = 'jury' GROUP BY event_id") as $r) $stats[$r['event_id']]['jury'] = (int)$r['c'];
foreach (R::getAll("SELECT event_id, COUNT(*) c FROM registration WHERE status = 'pending' GROUP BY event_id") as $r) $stats[$r['event_id']]['pending'] = (int)$r['c'];

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$h = fn($v) => htmlspecialchars((string)$v);
$statusInfo = ['active' => ['success', 'Активен'], 'pending' => ['warning', 'Ожидает'], 'archived' => ['secondary', 'Архив']];

require '../includes/organizer_header.php';
?>

<div class="container-fluid px-0" style="max-width: 1200px;">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 class="h4 fw-bold mb-0 me-auto">Хакатоны</h2>
        <a href="/organizer/event_add.php" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Новый хакатон</a>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <?php if (!$events): ?>
        <div class="card org-card"><div class="card-body text-center text-secondary py-5">Хакатонов пока нет. <a href="/organizer/event_add.php">Создайте первый</a>.</div></div>
    <?php else: ?>
        <div class="card org-card">
            <div class="list-group list-group-flush rounded-4">
                <?php foreach ($events as $ev):
                    [$tMain, $tSecond] = event_titles($ev);
                    [$sc, $sl] = $statusInfo[$ev->status ?: 'active'] ?? ['secondary', $ev->status];
                    $st = $stats[$ev->id] ?? [];
                ?>
                    <div class="list-group-item d-flex flex-wrap align-items-center gap-3 py-3">
                        <a href="/organizer/event_detail.php?id=<?= (int)$ev->id ?>" class="flex-grow-1 text-decoration-none text-body" style="min-width: 240px">
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <span class="badge text-bg-<?= $sc ?>"><?= $h($sl) ?></span>
                                <span class="fw-bold"><?= $h($tMain) ?></span>
                            </div>
                            <?php if ($tSecond !== ''): ?><div class="small text-secondary"><?= $h($tSecond) ?></div><?php endif; ?>
                            <div class="d-flex flex-wrap gap-3 small text-secondary mt-1">
                                <span><i class="bi bi-people"></i> <?= $st['teams'] ?? 0 ?> команд</span>
                                <span><i class="bi bi-person-badge"></i> <?= $st['jury'] ?? 0 ?> жюри</span>
                                <?php if (!empty($st['pending'])): ?><span class="text-warning-emphasis"><i class="bi bi-inbox"></i> <?= $st['pending'] ?> новых заявок</span><?php endif; ?>
                                <?php if ($ev->task_start && strtotime($ev->task_start)): ?><span><i class="bi bi-calendar-event"></i> <?= date('d.m.Y H:i', strtotime($ev->task_start)) ?></span><?php endif; ?>
                            </div>
                        </a>
                        <div class="d-flex gap-2">
                            <a href="/organizer/event_detail.php?id=<?= (int)$ev->id ?>" class="btn btn-sm btn-primary"><i class="bi bi-gear"></i> Управление</a>
                            <a href="/event.php?id=<?= (int)$ev->id ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="На сайте"><i class="bi bi-eye"></i></a>
                            <form method="POST" onsubmit="return confirm('Удалить хакатон «<?= $h(addslashes($tMain)) ?>» со всеми командами, жюри и баллами? Это нельзя отменить.')">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$ev->id ?>">
                                <button class="btn btn-sm btn-outline-danger" title="Удалить"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require '../includes/organizer_footer.php'; ?>
