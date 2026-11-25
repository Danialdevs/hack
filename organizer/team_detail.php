<?php
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$eventId = (int)($_GET['event_id'] ?? 0);
$teamId = (int)($_GET['team_id'] ?? 0);
$event = R::load('events', $eventId);
$team = R::load('teams', $teamId);
if (!$event->id || !$team->id || (int)$team->event_id !== $eventId) {
    header('Location: /organizer/events.php');
    exit();
}
$self = "/organizer/team_detail.php?event_id=$eventId&team_id=$teamId";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
    $role = ($_POST['role'] ?? '') === 'mentor' ? 'mentor' : 'participant';
    $fullName = trim($_POST['full_name'] ?? '');
    switch ($_POST['action'] ?? '') {
        case 'add_member':
            if ($fullName !== '') {
                $m = R::dispense('teamuser');
                $m->team_id = $teamId;
                $m->event_id = $eventId;
                $m->full_name = $fullName;
                $m->role = $role;
                R::store($m);
            }
            break;
        case 'update_member':
            $m = R::load('teamuser', (int)($_POST['member_id'] ?? 0));
            if ($m->id && (int)$m->team_id === $teamId && $fullName !== '') {
                $m->full_name = $fullName;
                $m->role = $role;
                R::store($m);
            }
            break;
        case 'delete_member':
            $m = R::load('teamuser', (int)($_POST['member_id'] ?? 0));
            if ($m->id && (int)$m->team_id === $teamId) R::trash($m);
            break;
        case 'rename':
            $name = trim($_POST['team_name'] ?? '');
            if ($name !== '') { $team->name = $name; R::store($team); }
            break;
    }
    header('Location: ' . $self);
    exit();
}

$members = R::findAll('teamuser', 'team_id = ? ORDER BY id', [$teamId]);
$h = fn($v) => htmlspecialchars((string)$v);
require '../includes/organizer_header.php';
?>

<div class="container-fluid px-0" style="max-width: 900px;">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="/organizer/events.php">Хакатоны</a></li>
            <li class="breadcrumb-item"><a href="/organizer/event_detail.php?id=<?= $eventId ?>#teams"><?= $h(event_titles($event)[0]) ?></a></li>
            <li class="breadcrumb-item active"><?= $h($team->name) ?></li>
        </ol>
    </nav>

    <div class="card org-card mb-3">
        <div class="card-body">
            <form method="POST" class="row g-2 align-items-center">
                <?= csrf_field() ?><input type="hidden" name="action" value="rename">
                <div class="col"><input type="text" name="team_name" value="<?= $h($team->name) ?>" class="form-control form-control-lg fw-bold" required></div>
                <div class="col-auto"><button class="btn btn-outline-primary" title="Сохранить название"><i class="bi bi-check-lg"></i></button></div>
            </form>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <span class="badge text-bg-light border"><i class="bi bi-people"></i> Участников: <?= count($members) ?></span>
                <?php if ($team->place): ?><span class="badge text-bg-warning"><i class="bi bi-trophy"></i> Место: <?= (int)$team->place ?></span><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card org-card">
        <div class="card-body">
            <h3 class="h6 fw-bold mb-3">Участники</h3>
            <form method="POST" class="row g-2 mb-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="add_member">
                <div class="col-sm"><input type="text" name="full_name" placeholder="ФИО" class="form-control" required></div>
                <div class="col-7 col-sm-auto">
                    <select name="role" class="form-select"><option value="participant">Участник</option><option value="mentor">Руководитель</option></select>
                </div>
                <div class="col-5 col-sm-auto"><button class="btn btn-primary w-100"><i class="bi bi-plus-lg"></i> Добавить</button></div>
            </form>

            <?php if (!$members): ?>
                <p class="text-secondary mb-0">Нет участников.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <tbody>
                            <?php foreach ($members as $m): $fid = 'mf' . (int)$m->id; ?>
                                <tr>
                                    <td><input form="<?= $fid ?>" type="text" name="full_name" value="<?= $h($m->full_name) ?>" class="form-control form-control-sm" required></td>
                                    <td style="width: 10rem">
                                        <select form="<?= $fid ?>" name="role" class="form-select form-select-sm">
                                            <option value="participant" <?= $m->role !== 'mentor' ? 'selected' : '' ?>>Участник</option>
                                            <option value="mentor" <?= $m->role === 'mentor' ? 'selected' : '' ?>>Руководитель</option>
                                        </select>
                                    </td>
                                    <td class="text-end text-nowrap" style="width: 6rem">
                                        <form method="POST" id="<?= $fid ?>" class="d-inline">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="update_member"><input type="hidden" name="member_id" value="<?= (int)$m->id ?>">
                                            <button class="btn btn-sm btn-outline-primary" title="Сохранить"><i class="bi bi-check-lg"></i></button>
                                        </form>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Удалить участника?')">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_member"><input type="hidden" name="member_id" value="<?= (int)$m->id ?>">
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

<?php require '../includes/organizer_footer.php'; ?>
