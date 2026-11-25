<?php
require '../includes/auth.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: /organizer/');
    exit();
}

$events = R::findAll('events', 'ORDER BY id DESC');
$filterEvent = (int)($_GET['event'] ?? 0);
if (!$filterEvent && $events) $filterEvent = (int)array_key_first($events); // по умолчанию — самый новый хакатон
$tabParam = ($_GET['tab'] ?? '') === 'diploma' ? 'diploma' : 'certificate';

function cert_back($eventId, $tab, $type, $msg) {
    $_SESSION['flash'] = [$type, $msg];
    header('Location: /organizer/certificates.php?event=' . (int)$eventId . '&tab=' . $tab);
    exit();
}
function fk_checks($on) {
    try { R::exec('SET FOREIGN_KEY_CHECKS = ' . ($on ? 1 : 0)); } catch (Exception $e) { /* SQLite */ }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $eventId = (int)($_POST['event_id'] ?? $filterEvent);
    $docType = ($_POST['doc_type'] ?? '') === 'diploma' ? 'diploma' : 'certificate';
    if (!csrf_ok()) cert_back($eventId, $docType, 'danger', 'Сессия устарела, повторите действие.');

    switch ($_POST['action'] ?? '') {
        // --- Шаблон: фон и элементы ---
        case 'save_template':
            $template = R::findOne('certificatetemplate', 'event_id = ? AND doc_type = ?', [$eventId, $docType]);
            if (!$template) {
                $template = R::dispense('certificatetemplate');
                $template->event_id = $eventId;
                $template->doc_type = $docType;
            }
            $msg = 'Шаблон сохранён.';
            if (isset($_FILES['background']) && $_FILES['background']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['background']['error'] !== UPLOAD_ERR_OK) cert_back($eventId, $docType, 'danger', 'Файл не загрузился (возможно, слишком большой).');
                $ext = strtolower(pathinfo($_FILES['background']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png'], true) || !@getimagesize($_FILES['background']['tmp_name'])) {
                    cert_back($eventId, $docType, 'danger', 'Фон должен быть картинкой JPG или PNG.');
                }
                if (!is_dir('../storage/')) mkdir('../storage/', 0777, true);
                $fn = uniqid('bg_') . '.' . $ext;
                if (!move_uploaded_file($_FILES['background']['tmp_name'], '../storage/' . $fn)) cert_back($eventId, $docType, 'danger', 'Ошибка при сохранении файла.');
                $template->background = $fn;
                $msg = 'Фон загружен. Расставьте текст и нажмите «Сохранить шаблон».';
            }
            $elements = json_decode($_POST['elements_json'] ?? '', true);
            if (is_array($elements)) $template->elements = json_encode($elements, JSON_UNESCAPED_UNICODE);
            R::store($template);
            cert_back($eventId, $docType, 'success', $msg);

        // --- Сертификаты участникам ---
        case 'generate_certificates':
            $template = R::findOne('certificatetemplate', 'event_id = ? AND doc_type = ?', [$eventId, 'certificate']);
            if (!$template || !$template->background) cert_back($eventId, 'certificate', 'danger', 'Сначала загрузите фон и сохраните шаблон сертификата.');
            $optionText = trim($_POST['option_text'] ?? '');
            fk_checks(false);
            $created = $updated = 0;
            foreach (R::findAll('teamuser', 'event_id = ?', [$eventId]) as $tu) {
                $exists = R::getRow('SELECT id FROM certificates WHERE team_user_id = ? AND type = ?', [$tu->id, 'team_user']);
                if ($exists) {
                    R::exec('UPDATE certificates SET template_id = ?, option_text = ? WHERE id = ?', [$template->id, $optionText, $exists['id']]);
                    $updated++;
                } else {
                    $code = 'CERT-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 6));
                    R::exec('INSERT INTO certificates (template_id, team_id, team_user_id, type, option_text, code) VALUES (?, ?, ?, ?, ?, ?)',
                        [$template->id, $tu->team_id, $tu->id, 'team_user', $optionText, $code]);
                    $created++;
                }
            }
            fk_checks(true);
            cert_back($eventId, 'certificate', 'success', "Сертификатов создано: $created, обновлено: $updated.");

        // --- Дипломы командам ---
        case 'generate_diplomas':
            $template = R::findOne('certificatetemplate', 'event_id = ? AND doc_type = ?', [$eventId, 'diploma']);
            if (!$template || !$template->background) cert_back($eventId, 'diploma', 'danger', 'Сначала загрузите фон и сохраните шаблон диплома.');
            $optionText = trim($_POST['option_text'] ?? '');
            fk_checks(false);
            $created = $updated = 0;
            foreach (R::findAll('teams', 'event_id = ?', [$eventId]) as $t) {
                $exists = R::getRow('SELECT id FROM certificates WHERE team_id = ? AND type = ?', [$t->id, 'team']);
                if ($exists) {
                    R::exec('UPDATE certificates SET template_id = ?, option_text = ? WHERE id = ?', [$template->id, $optionText, $exists['id']]);
                    $updated++;
                } else {
                    $code = 'DIPL-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 6));
                    R::exec('INSERT INTO certificates (template_id, team_id, team_user_id, type, option_text, code) VALUES (?, ?, ?, ?, ?, ?)',
                        [$template->id, $t->id, 0, 'team', $optionText, $code]);
                    $created++;
                }
            }
            fk_checks(true);
            cert_back($eventId, 'diploma', 'success', "Дипломов создано: $created, обновлено: $updated.");

        case 'delete_cert':
            $cert = R::load('certificates', (int)($_POST['cert_id'] ?? 0));
            if ($cert->id) R::trash($cert);
            cert_back($eventId, $docType, 'secondary', 'Документ удалён.');
    }
    cert_back($eventId, $docType, 'secondary', 'Неизвестное действие.');
}

// --- Данные для страницы ---
$event = $filterEvent ? R::load('events', $filterEvent) : null;
$templateCert = $filterEvent ? R::findOne('certificatetemplate', 'event_id = ? AND doc_type = ?', [$filterEvent, 'certificate']) : null;
$templateDipl = $filterEvent ? R::findOne('certificatetemplate', 'event_id = ? AND doc_type = ?', [$filterEvent, 'diploma']) : null;

$certificates = $filterEvent ? R::getAll('
    SELECT c.*, tu.full_name AS person_name, t.name AS team_name
    FROM certificates c
    LEFT JOIN teams t ON c.team_id = t.id
    LEFT JOIN teamuser tu ON c.team_user_id = tu.id
    WHERE t.event_id = ?
    ORDER BY c.type, c.id DESC', [$filterEvent]) : [];
$countCert = count(array_filter($certificates, fn($c) => $c['type'] === 'team_user'));
$countDipl = count($certificates) - $countCert;
$countMembers = $filterEvent ? R::count('teamuser', 'event_id = ?', [$filterEvent]) : 0;
$countTeams = $filterEvent ? R::count('teams', 'event_id = ?', [$filterEvent]) : 0;

$defaultCert = [
    ['text' => '{full_name}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 48, 'color' => '#000000', 'center_x' => 800, 'center_y' => 500],
    ['text' => '{mentor_name}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 32, 'color' => '#333333', 'center_x' => 800, 'center_y' => 600],
    ['text' => '{option_text}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 28, 'color' => '#333333', 'center_x' => 800, 'center_y' => 700],
];
$defaultDipl = [
    ['text' => '{team_name}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 48, 'color' => '#000000', 'center_x' => 800, 'center_y' => 500],
    ['text' => '{mentor_name}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 32, 'color' => '#333333', 'center_x' => 800, 'center_y' => 600],
    ['text' => '{option_text}', 'font' => 'satpaev2/Montserrat-SemiBold.ttf', 'size' => 28, 'color' => '#333333', 'center_x' => 800, 'center_y' => 700],
];
$safeJson = function ($stored, $default) {
    $data = $stored ? json_decode($stored, true) : null;
    return json_encode(is_array($data) ? $data : $default, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
};
$docs = [
    'certificate' => ['prefix' => 'cert', 'label' => 'Сертификат', 'who' => 'участникам', 'bg' => $templateCert->background ?? '', 'json' => $safeJson($templateCert->elements ?? null, $defaultCert), 'action' => 'generate_certificates', 'count' => $countCert, 'target' => $countMembers, 'targetLabel' => 'участников'],
    'diploma'     => ['prefix' => 'dipl', 'label' => 'Диплом',     'who' => 'командам',  'bg' => $templateDipl->background ?? '', 'json' => $safeJson($templateDipl->elements ?? null, $defaultDipl), 'action' => 'generate_diplomas',     'count' => $countDipl, 'target' => $countTeams,   'targetLabel' => 'команд'],
];

$fonts = ['satpaev2/Montserrat-SemiBold.ttf'];
if (is_dir('../storage/')) {
    foreach (glob('../storage/{,*/,*/*/}*.ttf', GLOB_BRACE) ?: [] as $f) {
        $rel = str_replace('../storage/', '', $f);
        if (!in_array($rel, $fonts, true)) $fonts[] = $rel;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$h = fn($v) => htmlspecialchars((string)$v);

require '../includes/organizer_header.php';
?>

<style>
    .editor-canvas-wrap { position: relative; display: inline-block; max-width: 100%; background: repeating-conic-gradient(#e9ecef 0% 25%, #fff 0% 50%) 50% / 20px 20px; border: 2px solid #dee2e6; border-radius: .75rem; overflow: hidden; touch-action: none; }
    .editor-canvas-wrap img.bg-img { display: block; max-width: 100%; height: auto; pointer-events: none; user-select: none; }
    .canvas-element { position: absolute; cursor: move; user-select: none; white-space: nowrap; border: 2px solid transparent; padding: 2px 6px; border-radius: 4px; line-height: 1.2; }
    .canvas-element:hover { border-color: rgba(13, 110, 253, .5); }
    .canvas-element.selected { border-color: #0d6efd; box-shadow: 0 0 0 2px rgba(13, 110, 253, .25); z-index: 10; }
    .canvas-element.dragging { opacity: .85; z-index: 20; }
    .qr-placeholder { position: absolute; cursor: move; border: 2px dashed #6f42c1; background: rgba(111, 66, 193, .08); display: flex; align-items: center; justify-content: center; font-size: 11px; color: #6f42c1; font-weight: 600; border-radius: 4px; user-select: none; }
    .qr-placeholder:hover, .qr-placeholder.selected { background: rgba(111, 66, 193, .15); box-shadow: 0 0 0 2px rgba(111, 66, 193, .3); }
    .coord-badge { font-size: 10px; background: rgba(0,0,0,.65); color: #fff; padding: 1px 6px; border-radius: 4px; position: absolute; bottom: -18px; left: 50%; transform: translateX(-50%); white-space: nowrap; pointer-events: none; opacity: 0; }
    .canvas-element:hover .coord-badge, .canvas-element.selected .coord-badge, .canvas-element.dragging .coord-badge, .qr-placeholder:hover .coord-badge, .qr-placeholder.selected .coord-badge { opacity: 1; }
    .el-item { border: 2px solid var(--bs-border-color); cursor: pointer; }
    .el-item.active { border-color: #0d6efd; background: #f0f6ff; }
    .el-item .form-label { font-size: .7rem; margin-bottom: .1rem; color: var(--bs-secondary-color); }
    .dropzone { border: 2px dashed #adb5bd; border-radius: .75rem; background: #f8f9fa; min-height: 320px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .5rem; cursor: pointer; color: #6c757d; text-align: center; padding: 2rem; transition: background .15s, border-color .15s; }
    .dropzone:hover, .is-dragover .dropzone, .dropzone.is-dragover { border-color: #0d6efd; background: #eef5ff; color: #0d6efd; }
    .canvas-drop.is-dragover::after { content: 'Отпустите, чтобы заменить фон'; position: absolute; inset: 0; display: grid; place-items: center; background: rgba(13,110,253,.15); color: #0d6efd; font-weight: 700; font-size: 1.1rem; border-radius: .75rem; z-index: 30; }
    .elements-panel { max-height: 640px; overflow-y: auto; }
</style>

<div class="container-fluid px-0" style="max-width: 1400px;">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 class="h4 fw-bold mb-0 me-auto">Сертификаты и дипломы</h2>
        <form method="GET" style="min-width: 260px; max-width: 420px" class="flex-grow-1 flex-md-grow-0">
            <select name="event" class="form-select" onchange="this.form.submit()">
                <?php foreach ($events as $ev): ?>
                    <option value="<?= (int)$ev->id ?>" <?= $filterEvent === (int)$ev->id ? 'selected' : '' ?>><?= $h(event_titles($ev)[0]) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <?php if (!$event || !$event->id): ?>
        <div class="card org-card"><div class="card-body text-secondary">Сначала создайте хакатон.</div></div>
    <?php else: ?>

    <ul class="nav nav-tabs" role="tablist">
        <?php foreach ($docs as $type => $d): ?>
            <li class="nav-item">
                <button type="button" class="nav-link fw-semibold <?= $tabParam === $type ? 'active' : '' ?>" id="tab-<?= $type ?>" onclick="switchTab('<?= $type ?>')">
                    <i class="bi <?= $type === 'certificate' ? 'bi-person-vcard' : 'bi-trophy' ?>"></i> <?= $d['label'] ?>
                    <span class="badge text-bg-light border ms-1"><?= $d['count'] ?></span>
                </button>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php foreach ($docs as $type => $d): $p = $d['prefix']; ?>
    <div id="editor-<?= $type ?>" class="editor-pane" style="<?= $tabParam === $type ? '' : 'display:none' ?>">
        <div class="card org-card rounded-top-0 mb-3">
            <div class="card-body">
                <div class="row g-4">
                    <!-- Холст / загрузка фона -->
                    <div class="col-xl-8">
                        <form method="POST" enctype="multipart/form-data" id="<?= $p ?>-bg-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="save_template">
                            <input type="hidden" name="event_id" value="<?= $filterEvent ?>">
                            <input type="hidden" name="doc_type" value="<?= $type ?>">
                            <input type="hidden" name="elements_json" id="<?= $p ?>-bg-elements-json">
                            <input type="file" name="background" accept="image/jpeg,image/png" class="d-none" id="<?= $p ?>-bg-file" onchange="uploadBackground('<?= $type ?>')">
                        </form>

                        <?php if ($d['bg']): ?>
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                <span class="fw-semibold small">Предпросмотр</span>
                                <span class="text-secondary small" id="<?= $p ?>-canvas-size"></span>
                                <button type="button" class="btn btn-outline-secondary btn-sm ms-auto" onclick="document.getElementById('<?= $p ?>-bg-file').click()"><i class="bi bi-image"></i> Заменить фон</button>
                            </div>
                            <div class="editor-canvas-wrap canvas-drop" id="<?= $p ?>-canvas" data-type="<?= $type ?>">
                                <img src="/storage/<?= $h($d['bg']) ?>" class="bg-img" id="<?= $p ?>-bg-img" onload="editorInit('<?= $type ?>')" alt="">
                            </div>
                            <div class="form-text">Перетаскивайте надписи мышкой. Новый фон можно просто перетащить на картинку.</div>
                        <?php else: ?>
                            <div class="dropzone canvas-drop" id="<?= $p ?>-canvas" data-type="<?= $type ?>" onclick="document.getElementById('<?= $p ?>-bg-file').click()">
                                <i class="bi bi-cloud-arrow-up display-4"></i>
                                <div class="fw-semibold fs-5">Перетащите сюда фон «<?= $d['label'] ?>а»</div>
                                <div>или нажмите, чтобы выбрать файл · JPG или PNG</div>
                            </div>
                        <?php endif; ?>
                        <div class="progress mt-2 d-none" id="<?= $p ?>-progress" style="height: 6px"><div class="progress-bar progress-bar-striped progress-bar-animated w-100"></div></div>
                    </div>

                    <!-- Элементы -->
                    <div class="col-xl-4 d-flex flex-column">
                        <div class="d-flex align-items-center mb-2">
                            <span class="fw-semibold small me-auto">Надписи на <?= mb_strtolower($d['label']) ?>е</span>
                            <div class="btn-group btn-group-sm">
                                <button type="button" onclick="addTextElement('<?= $type ?>')" class="btn btn-outline-primary"><i class="bi bi-fonts"></i> Текст</button>
                                <button type="button" onclick="toggleQR('<?= $type ?>')" class="btn btn-outline-secondary" id="<?= $p ?>-qr-toggle"><i class="bi bi-qr-code"></i> QR</button>
                            </div>
                        </div>
                        <div class="elements-panel d-grid gap-2 mb-3" id="<?= $p ?>-elements-list"></div>
                        <div class="small text-secondary mb-3">
                            Подстановки: <code>{<?= $type === 'certificate' ? 'full_name' : 'team_name' ?>}</code> <code>{mentor_name}</code> <code>{option_text}</code>
                        </div>
                        <form method="POST" class="mt-auto">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="save_template">
                            <input type="hidden" name="event_id" value="<?= $filterEvent ?>">
                            <input type="hidden" name="doc_type" value="<?= $type ?>">
                            <input type="hidden" name="elements_json" id="<?= $p ?>-elements-json">
                            <button type="submit" onclick="document.getElementById('<?= $p ?>-elements-json').value=getElementsJSON('<?= $type ?>')" class="btn btn-primary w-100" <?= $d['bg'] ? '' : 'disabled' ?>>
                                <i class="bi bi-save"></i> Сохранить шаблон
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- Выпуск -->
        <div class="card org-card mb-3">
            <div class="card-body">
                <form method="POST" class="row g-2 align-items-end" onsubmit="return confirm('Выпустить документы <?= $d['who'] ?>? Уже выпущенные обновятся.')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $d['action'] ?>">
                    <input type="hidden" name="event_id" value="<?= $filterEvent ?>">
                    <div class="col-md">
                        <label class="form-label small fw-semibold">Строка {option_text}</label>
                        <input type="text" name="option_text" class="form-control" placeholder="например: за участие в хакатоне">
                    </div>
                    <div class="col-md-auto">
                        <button class="btn btn-success w-100" <?= $d['bg'] ? '' : 'disabled' ?>><i class="bi bi-magic"></i> Выпустить <?= $d['who'] ?> (<?= $d['target'] ?> <?= $d['targetLabel'] ?>)</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

    <!-- Документы -->
    <div class="card org-card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <h3 class="h6 fw-bold mb-0 me-auto">Выпущенные документы (<?= count($certificates) ?>)</h3>
                <span class="small text-secondary">Проверка подлинности: <a href="/verify.php" target="_blank">/verify.php</a></span>
            </div>
            <?php if (!$certificates): ?>
                <p class="text-secondary mb-0">Пока ничего не выпущено.</p>
            <?php else: ?>
                <div class="table-responsive" style="max-height: 520px">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top"><tr><th>Тип</th><th>ФИО / Команда</th><th>Код</th><th class="text-end"></th></tr></thead>
                        <tbody>
                            <?php foreach ($certificates as $c): $isCert = $c['type'] === 'team_user'; ?>
                                <tr>
                                    <td><span class="badge <?= $isCert ? 'text-bg-success' : 'text-bg-primary' ?>"><?= $isCert ? 'Сертификат' : 'Диплом' ?></span></td>
                                    <td class="fw-semibold"><?= $h(($isCert ? $c['person_name'] : $c['team_name']) ?: '—') ?><?php if ($isCert && $c['team_name']): ?> <span class="text-secondary fw-normal small">· <?= $h($c['team_name']) ?></span><?php endif; ?></td>
                                    <td class="font-monospace small"><?= $h($c['code']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <a href="/certificate.php?id=<?= (int)$c['id'] ?>" target="_blank" class="btn btn-sm btn-outline-primary" title="Скачать"><i class="bi bi-download"></i></a>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Удалить этот документ?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_cert">
                                            <input type="hidden" name="event_id" value="<?= $filterEvent ?>">
                                            <input type="hidden" name="doc_type" value="<?= $isCert ? 'certificate' : 'diploma' ?>">
                                            <input type="hidden" name="cert_id" value="<?= (int)$c['id'] ?>">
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
    <?php endif; ?>
</div>

<?php if ($event && $event->id): ?>
<script>
var editors = {
    certificate: { elements: [], scale: 1, naturalW: 0, naturalH: 0, selectedIdx: -1, hasQR: false },
    diploma:     { elements: [], scale: 1, naturalW: 0, naturalH: 0, selectedIdx: -1, hasQR: false }
};
var fontsAvailable = <?= json_encode($fonts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
var PREFIX = { certificate: 'cert', diploma: 'dipl' };

(function () {
    var data = { certificate: <?= $docs['certificate']['json'] ?>, diploma: <?= $docs['diploma']['json'] ?> };
    ['certificate', 'diploma'].forEach(function (type) {
        var texts = [], qr = null;
        (data[type] || []).forEach(function (el) { if (el.data) qr = el; else texts.push(el); });
        editors[type].elements = texts;
        editors[type].hasQR = !!qr;
        editors[type].qr = qr || { data: '{certificate_url}', size: 150, x: 100, y: 100 };
    });
})();

function switchTab(type) {
    ['certificate', 'diploma'].forEach(function (t) {
        document.getElementById('editor-' + t).style.display = t === type ? '' : 'none';
        document.getElementById('tab-' + t).classList.toggle('active', t === type);
    });
    var url = new URL(location.href); url.searchParams.set('tab', type); history.replaceState(null, '', url);
    editorInit(type);
}

// ---- Загрузка фона: выбор файла или перетаскивание ----
function uploadBackground(type) {
    var p = PREFIX[type];
    var input = document.getElementById(p + '-bg-file');
    if (!input.files.length) return;
    var f = input.files[0];
    if (!/^image\/(jpeg|png)$/.test(f.type)) { alert('Нужна картинка JPG или PNG'); input.value = ''; return; }
    document.getElementById(p + '-bg-elements-json').value = getElementsJSON(type);
    document.getElementById(p + '-progress').classList.remove('d-none');
    document.getElementById(p + '-bg-form').submit();
}
document.querySelectorAll('.canvas-drop').forEach(function (zone) {
    var type = zone.dataset.type, p = PREFIX[type];
    ['dragenter', 'dragover'].forEach(function (ev) {
        zone.addEventListener(ev, function (e) { if (e.dataTransfer && [...e.dataTransfer.types].includes('Files')) { e.preventDefault(); zone.classList.add('is-dragover'); } });
    });
    ['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function () { zone.classList.remove('is-dragover'); }); });
    zone.addEventListener('drop', function (e) {
        e.preventDefault();
        if (!e.dataTransfer.files.length) return;
        var input = document.getElementById(p + '-bg-file');
        input.files = e.dataTransfer.files;
        uploadBackground(type);
    });
});
// Не открывать картинку в браузере, если промахнулись мимо зоны
window.addEventListener('dragover', function (e) { e.preventDefault(); });
window.addEventListener('drop', function (e) { e.preventDefault(); });

// ---- Редактор ----
function editorInit(type) {
    var p = PREFIX[type];
    var img = document.getElementById(p + '-bg-img');
    var ed = editors[type];
    if (img && img.naturalWidth && img.clientWidth) {
        ed.naturalW = img.naturalWidth;
        ed.naturalH = img.naturalHeight;
        ed.scale = img.clientWidth / img.naturalWidth;
        var sizeLabel = document.getElementById(p + '-canvas-size');
        if (sizeLabel) sizeLabel.textContent = ed.naturalW + '×' + ed.naturalH + ' px · ' + Math.round(ed.scale * 100) + '%';
    }
    renderCanvas(type);
    renderElementsList(type);
    updateQRToggle(type);
}

function renderCanvas(type) {
    var canvas = document.getElementById(PREFIX[type] + '-canvas');
    var ed = editors[type];
    if (!canvas) return;
    canvas.querySelectorAll('.canvas-element, .qr-placeholder').forEach(function (el) { el.remove(); });
    if (!ed.naturalW || !document.getElementById(PREFIX[type] + '-bg-img')) return;

    var samples = { full_name: 'Иванов Иван', team_name: 'Команда Альфа', mentor_name: 'Петров П.П.', option_text: 'за участие', certificate_url: 'URL' };
    ed.elements.forEach(function (el, idx) {
        var div = document.createElement('div');
        div.className = 'canvas-element' + (idx === ed.selectedIdx ? ' selected' : '');
        div.textContent = String(el.text).replace(/\{(\w+)\}/g, function (m, k) { return samples[k] || m; });
        div.style.fontSize = (el.size * ed.scale) + 'px';
        div.style.color = el.color;
        div.style.fontWeight = '600';
        div.style.fontFamily = 'Montserrat, sans-serif';
        div.style.left = (el.center_x * ed.scale) + 'px';
        div.style.top = (el.center_y * ed.scale) + 'px';
        div.style.transform = 'translate(-50%, -50%)';
        var badge = document.createElement('span');
        badge.className = 'coord-badge';
        badge.textContent = el.center_x + ', ' + el.center_y;
        div.appendChild(badge);
        div.addEventListener('pointerdown', function (e) { startDrag(e, type, idx, 'text'); });
        canvas.appendChild(div);
    });

    if (ed.hasQR) {
        var qr = ed.qr, qs = qr.size * ed.scale;
        var q = document.createElement('div');
        q.className = 'qr-placeholder' + (ed.selectedIdx === -2 ? ' selected' : '');
        q.style.width = qs + 'px'; q.style.height = qs + 'px';
        q.style.left = (qr.x * ed.scale) + 'px'; q.style.top = (qr.y * ed.scale) + 'px';
        q.innerHTML = 'QR<span class="coord-badge">' + qr.x + ', ' + qr.y + ' (' + qr.size + 'px)</span>';
        q.addEventListener('pointerdown', function (e) { startDrag(e, type, -2, 'qr'); });
        canvas.appendChild(q);
    }
}

function field(label, inputHtml, col) {
    return '<div class="' + (col || 'col') + '"><label class="form-label">' + label + '</label>' + inputHtml + '</div>';
}

function renderElementsList(type) {
    var list = document.getElementById(PREFIX[type] + '-elements-list');
    var ed = editors[type];
    var T = "'" + type + "'";
    var html = '';

    ed.elements.forEach(function (el, idx) {
        var on = 'onclick="event.stopPropagation()"';
        html += '<div class="el-item rounded-3 p-2 ' + (idx === ed.selectedIdx ? 'active' : '') + '" onclick="selectElement(' + T + ',' + idx + ')">';
        html += '<div class="d-flex gap-2 mb-2">';
        html += '<input type="text" value="' + escHtml(el.text) + '" class="form-control form-control-sm font-monospace" onchange="updateEl(' + T + ',' + idx + ',\'text\',this.value)" ' + on + '>';
        html += '<button type="button" class="btn btn-sm btn-outline-danger" title="Удалить" onclick="event.stopPropagation();removeElement(' + T + ',' + idx + ')"><i class="bi bi-x-lg"></i></button>';
        html += '</div><div class="row g-1">';
        html += field('Размер', '<input type="number" value="' + el.size + '" class="form-control form-control-sm" onchange="updateEl(' + T + ',' + idx + ',\'size\',+this.value)" ' + on + '>');
        html += field('Цвет', '<input type="color" value="' + escHtml(el.color || '#000000') + '" class="form-control form-control-sm form-control-color w-100" onchange="updateEl(' + T + ',' + idx + ',\'color\',this.value)" ' + on + '>');
        html += field('X', '<input type="number" value="' + el.center_x + '" class="form-control form-control-sm" onchange="updateEl(' + T + ',' + idx + ',\'center_x\',+this.value)" ' + on + '>');
        html += field('Y', '<input type="number" value="' + el.center_y + '" class="form-control form-control-sm" onchange="updateEl(' + T + ',' + idx + ',\'center_y\',+this.value)" ' + on + '>');
        var opts = fontsAvailable.map(function (f) { return '<option value="' + escHtml(f) + '"' + (el.font === f ? ' selected' : '') + '>' + escHtml(f.split('/').pop()) + '</option>'; }).join('');
        html += field('Шрифт', '<select class="form-select form-select-sm" onchange="updateEl(' + T + ',' + idx + ',\'font\',this.value)" ' + on + '>' + opts + '</select>', 'col-12');
        html += '</div></div>';
    });

    if (ed.hasQR) {
        var qr = ed.qr, on2 = 'onclick="event.stopPropagation()"';
        html += '<div class="el-item rounded-3 p-2 ' + (ed.selectedIdx === -2 ? 'active' : '') + '" onclick="selectElement(' + T + ',-2)">';
        html += '<div class="d-flex align-items-center mb-2"><span class="fw-semibold small text-primary-emphasis me-auto"><i class="bi bi-qr-code"></i> QR-код проверки</span>';
        html += '<button type="button" class="btn btn-sm btn-outline-danger" title="Убрать QR" onclick="event.stopPropagation();toggleQR(' + T + ')"><i class="bi bi-x-lg"></i></button></div><div class="row g-1">';
        html += field('Размер', '<input type="number" value="' + qr.size + '" class="form-control form-control-sm" onchange="updateQR(' + T + ',\'size\',+this.value)" ' + on2 + '>');
        html += field('X', '<input type="number" value="' + qr.x + '" class="form-control form-control-sm" onchange="updateQR(' + T + ',\'x\',+this.value)" ' + on2 + '>');
        html += field('Y', '<input type="number" value="' + qr.y + '" class="form-control form-control-sm" onchange="updateQR(' + T + ',\'y\',+this.value)" ' + on2 + '>');
        html += '</div></div>';
    }

    if (!ed.elements.length && !ed.hasQR) html = '<div class="text-center text-secondary small py-4">Нет надписей. Нажмите «Текст».</div>';
    list.innerHTML = html;
}

function selectElement(type, idx) { editors[type].selectedIdx = idx; renderCanvas(type); renderElementsList(type); }
function updateEl(type, idx, prop, val) { editors[type].elements[idx][prop] = val; renderCanvas(type); renderElementsList(type); }
function updateQR(type, prop, val) { editors[type].qr[prop] = val; renderCanvas(type); renderElementsList(type); }

function addTextElement(type) {
    var ed = editors[type];
    ed.elements.push({ text: '{option_text}', font: fontsAvailable[0], size: 32, color: '#000000',
        center_x: ed.naturalW ? Math.round(ed.naturalW / 2) : 800, center_y: ed.naturalH ? Math.round(ed.naturalH / 2) : 500 });
    ed.selectedIdx = ed.elements.length - 1;
    renderCanvas(type); renderElementsList(type);
}
function removeElement(type, idx) {
    editors[type].elements.splice(idx, 1);
    editors[type].selectedIdx = -1;
    renderCanvas(type); renderElementsList(type);
}
function toggleQR(type) {
    var ed = editors[type];
    ed.hasQR = !ed.hasQR;
    if (!ed.hasQR && ed.selectedIdx === -2) ed.selectedIdx = -1;
    updateQRToggle(type); renderCanvas(type); renderElementsList(type);
}
function updateQRToggle(type) {
    var btn = document.getElementById(PREFIX[type] + '-qr-toggle');
    if (!btn) return;
    btn.classList.toggle('active', editors[type].hasQR);
}

// ---- Перетаскивание (мышь и палец) ----
var dragState = null;
function startDrag(e, type, idx, kind) {
    e.preventDefault(); e.stopPropagation();
    var ed = editors[type];
    var el = kind === 'qr' ? ed.qr : ed.elements[idx];
    selectElement(type, idx);
    dragState = { type: type, idx: idx, kind: kind, mx: e.clientX, my: e.clientY,
        sx: kind === 'qr' ? el.x : el.center_x, sy: kind === 'qr' ? el.y : el.center_y, scale: ed.scale };
    document.addEventListener('pointermove', onDrag);
    document.addEventListener('pointerup', endDrag);
}
function onDrag(e) {
    if (!dragState) return;
    var ed = editors[dragState.type];
    var nx = Math.max(0, Math.min(ed.naturalW, Math.round(dragState.sx + (e.clientX - dragState.mx) / dragState.scale)));
    var ny = Math.max(0, Math.min(ed.naturalH, Math.round(dragState.sy + (e.clientY - dragState.my) / dragState.scale)));
    if (dragState.kind === 'qr') { ed.qr.x = nx; ed.qr.y = ny; }
    else { ed.elements[dragState.idx].center_x = nx; ed.elements[dragState.idx].center_y = ny; }
    renderCanvas(dragState.type);
}
function endDrag() {
    document.removeEventListener('pointermove', onDrag);
    document.removeEventListener('pointerup', endDrag);
    if (dragState) renderElementsList(dragState.type);
    dragState = null;
}

function getElementsJSON(type) {
    var ed = editors[type];
    var result = ed.elements.map(function (el) {
        return { text: el.text, font: el.font, size: el.size, color: el.color, center_x: el.center_x, center_y: el.center_y };
    });
    if (ed.hasQR) result.push({ data: '{certificate_url}', size: ed.qr.size, x: ed.qr.x, y: ed.qr.y });
    return JSON.stringify(result);
}
function escHtml(s) { var d = document.createElement('div'); d.textContent = String(s); return d.innerHTML.replace(/"/g, '&quot;'); }

window.addEventListener('load', function () { editorInit('certificate'); editorInit('diploma'); });
window.addEventListener('resize', function () { editorInit('certificate'); editorInit('diploma'); });
document.addEventListener('pointerdown', function (e) {
    if (e.target.classList && (e.target.classList.contains('editor-canvas-wrap') || e.target.classList.contains('bg-img'))) {
        ['certificate', 'diploma'].forEach(function (t) {
            if (editors[t].selectedIdx !== -1) { editors[t].selectedIdx = -1; renderCanvas(t); renderElementsList(t); }
        });
    }
});
</script>
<?php endif; ?>

<?php require '../includes/organizer_footer.php'; ?>
