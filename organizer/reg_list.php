<?php
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$event_id = (int)($_GET['event'] ?? 0);
$event = R::load('events', $event_id);

if (!$event->id) {
    header('Location: /organizer/events.php');
    exit();
}

// Get approved registrations for this event
$registrations = R::findAll('registration', 'event_id = ? AND status = ? ORDER BY id', [$event_id, 'approved']);

// Build flat list of participants
$rows = [];
foreach ($registrations as $reg) {
    $members = R::findAll('regmember', 'registration_id = ? ORDER BY id', [$reg->id]);
    foreach ($members as $m) {
        $rows[] = [
            'full_name'    => $m->full_name,
            'school'       => $reg->school,
            'birth_date'   => $m->birth_date,
            'team_name'    => $reg->team_name,
            'leader'       => $reg->leader_name . ', ' . $reg->leader_phone,
        ];
    }
}

// --- WORD DOWNLOAD ---
if (isset($_GET['download'])) {
    $title = $event->title;
    $html = '
    <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">
    <head><meta charset="UTF-8">
    <!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View></w:WordDocument></xml><![endif]-->
    <!--[if gte mso 9]><xml><w:Section><w:SectionPr><w:PgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:PgMar w:top="850" w:right="850" w:bottom="850" w:left="850"/></w:SectionPr></w:Section></xml><![endif]-->
    <style>
        @page WordSection1 { size: 297mm 210mm; mso-page-orientation: landscape; margin: 1.5cm; }
        div.WordSection1 { page: WordSection1; }
        body { font-family: "Times New Roman", serif; font-size: 12pt; }
        h2 { text-align: center; font-size: 14pt; margin-bottom: 4pt; }
        h3 { text-align: center; font-size: 12pt; font-weight: normal; margin-top: 0; color: #555; }
        table { border-collapse: collapse; width: 100%; margin-top: 12pt; }
        th, td { border: 1px solid #000; padding: 4pt 6pt; font-size: 11pt; vertical-align: top; }
        th { background-color: #f0f0f0; text-align: center; font-weight: bold; }
        td.center { text-align: center; }
    </style>
    </head><body><div class="WordSection1">
    <h2>Список участников</h2>
    <h3>' . htmlspecialchars($title) . '</h3>
    <table>
        <tr>
            <th style="width:30px">&#8470;</th>
            <th>Ф.И.О. участника</th>
            <th>Район/город, школа</th>
            <th style="width:90px">Дата рождения</th>
            <th>Название команды</th>
            <th>Ф.И.О. руководителя, контакты</th>
            <th style="width:70px">Подпись</th>
        </tr>';

    $n = 0;
    foreach ($rows as $r) {
        $n++;
        $html .= '<tr>
            <td class="center">' . $n . '</td>
            <td>' . htmlspecialchars($r['full_name']) . '</td>
            <td>' . htmlspecialchars($r['school']) . '</td>
            <td class="center">' . htmlspecialchars($r['birth_date']) . '</td>
            <td>' . htmlspecialchars($r['team_name']) . '</td>
            <td>' . htmlspecialchars($r['leader']) . '</td>
            <td></td>
        </tr>';
    }

    $html .= '</table></div></body></html>';

    $filename = 'participants_' . $event_id . '.doc';
    header('Content-Type: application/msword; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    echo $html;
    exit();
}

require '../includes/organizer_header.php';
$h = fn($v) => htmlspecialchars((string)$v);
?>

<div class="container-fluid px-0">
    <nav aria-label="breadcrumb" class="d-print-none">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="/organizer/events.php">Хакатоны</a></li>
            <li class="breadcrumb-item"><a href="/organizer/event_detail.php?id=<?= $event_id ?>"><?= $h(event_titles($event)[0]) ?></a></li>
            <li class="breadcrumb-item active">Лист участников</li>
        </ol>
    </nav>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <div class="me-auto">
            <h2 class="h4 fw-bold mb-0">Список участников</h2>
            <div class="text-secondary small"><?= $h($event->title) ?> — <?= count($rows) ?> участников</div>
        </div>
        <div class="d-flex gap-2 d-print-none">
            <?php if ($rows): ?>
                <a href="?event=<?= $event_id ?>&download=1" class="btn btn-primary btn-sm"><i class="bi bi-file-earmark-word"></i> Скачать Word</a>
            <?php endif; ?>
            <button onclick="window.print()" class="btn btn-outline-secondary btn-sm"><i class="bi bi-printer"></i> Печать</button>
        </div>
    </div>

    <?php if (!$rows): ?>
        <div class="card org-card"><div class="card-body text-center text-secondary py-5">
            Нет одобренных заявок. Одобрите их в <a href="/organizer/registrations.php?event=<?= $event_id ?>">разделе заявок</a>.
        </div></div>
    <?php else: ?>
        <div class="card org-card">
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle mb-0" id="reg-table">
                    <thead class="table-light">
                        <tr>
                            <th class="text-center" style="width:2.5rem">№</th>
                            <th>Ф.И.О. участника</th>
                            <th>Район/город, школа</th>
                            <th class="text-center">Дата рождения</th>
                            <th>Название команды</th>
                            <th>Ф.И.О. руководителя, контакты</th>
                            <th class="text-center" style="width:5rem">Подпись</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $prevTeam = null; foreach ($rows as $n => $r): ?>
                            <tr class="<?= $prevTeam !== null && $r['team_name'] !== $prevTeam ? 'team-start' : '' ?>">
                                <td class="text-center"><?= $n + 1 ?></td>
                                <td class="fw-semibold"><?= $h($r['full_name']) ?></td>
                                <td><?= $h($r['school']) ?></td>
                                <td class="text-center"><?= $h($r['birth_date']) ?></td>
                                <td class="fw-semibold"><?= $h($r['team_name']) ?></td>
                                <td><?= $h($r['leader']) ?></td>
                                <td></td>
                            </tr>
                        <?php $prevTeam = $r['team_name']; endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<style>
#reg-table tr.team-start td { border-top: 2px solid #adb5bd; }
@page { size: landscape; margin: 1cm; }
@media print {
    body { background: #fff !important; }
    .org-sidebar-wrap, .org-topbar, footer { display: none !important; }
    .org-main { margin: 0 !important; }
    .org-card { box-shadow: none !important; }
    #reg-table { font-size: 9pt; }
}
</style>

<?php require '../includes/organizer_footer.php'; ?>
