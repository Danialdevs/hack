<?php
/**
 * Общий макет кабинета организатора на Bootstrap 5:
 * боковое меню (на телефоне выезжает), верхняя панель, контент.
 */
// Кабинет только для админа. Жюри работает на отдельной странице /jury/.
$orgLoggedIn = isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'admin';
$orgRole     = $orgLoggedIn ? 'admin' : '';
$orgName     = $_SESSION['user_name'] ?? '';
$orgPage     = basename($_SERVER['SCRIPT_NAME'] ?? '');
$orgEventId  = (int)($_GET['id'] ?? 0);

$orgEvents = $orgLoggedIn ? R::findAll('events', 'ORDER BY id DESC') : [];

$orgNav = [];
if ($orgRole === 'admin') {
    $orgNav = [
        ['index.php',         'bi-speedometer2',    'Главная'],
        ['events.php',        'bi-trophy',          'Хакатоны'],
        ['registrations.php', 'bi-inbox',           'Заявки'],
        ['certificates.php',  'bi-award',           'Сертификаты'],
        ['admin.php',         'bi-database',        'База данных'],
    ];
}

$orgPageTitles = [
    'index.php' => 'Главная', 'events.php' => 'Хакатоны', 'event_add.php' => 'Новый хакатон',
    'event_detail.php' => 'Хакатон', 'event.php' => 'Оценивание', 'team_detail.php' => 'Команда',
    'jury.php' => 'Жюри', 'registrations.php' => 'Заявки', 'reg_list.php' => 'Список заявок',
    'certificates.php' => 'Сертификаты', 'admin.php' => 'База данных',
];
$orgTitle = $orgPageTitles[$orgPage] ?? 'Кабинет';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($orgTitle) ?> · Ekibastuz Hub</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/style.css">
    <style>
        :root { --org-sidebar: 260px; --bs-font-sans-serif: 'Montserrat', system-ui, sans-serif; }
        body { background: #f3f5f9; font-family: 'Montserrat', system-ui, sans-serif; }
        .org-sidebar { --bs-offcanvas-width: var(--org-sidebar); --bs-offcanvas-bg: #111827; --bs-offcanvas-color: #cbd5e1; background: #111827; color: #cbd5e1; }
        .org-sidebar .org-brand { color: #fff; font-weight: 800; letter-spacing: .2px; }
        .org-sidebar .nav-link { color: #cbd5e1; border-radius: .6rem; padding: .6rem .85rem; display: flex; align-items: center; gap: .65rem; font-weight: 500; }
        .org-sidebar .nav-link:hover { background: rgba(255,255,255,.07); color: #fff; }
        .org-sidebar .nav-link.active { background: #2563eb; color: #fff; }
        .org-sidebar .org-section { font-size: .7rem; text-transform: uppercase; letter-spacing: .08em; color: #64748b; padding: 1rem .85rem .35rem; }
        .org-sidebar .org-event-link { font-size: .85rem; white-space: normal; line-height: 1.25; }
        @media (min-width: 992px) {
            .org-sidebar-wrap { position: fixed; top: 0; bottom: 0; left: 0; width: var(--org-sidebar); background: #111827; overflow-y: auto; z-index: 1030; }
            .org-main { margin-left: var(--org-sidebar); }
        }
        .org-topbar { background: #fff; border-bottom: 1px solid #e5e7eb; }
        .org-card { border: 0; border-radius: 1rem; box-shadow: 0 1px 2px rgba(16,24,40,.06), 0 1px 3px rgba(16,24,40,.08); }
        .org-stat-icon { width: 46px; height: 46px; border-radius: .8rem; display: grid; place-items: center; font-size: 1.35rem; }
        .button { display: block; }
    </style>
</head>
<body>
<?php if ($orgLoggedIn): ?>
    <aside class="org-sidebar-wrap">
    <div class="org-sidebar offcanvas-lg offcanvas-start" tabindex="-1" id="orgSidebar">
        <div class="d-flex flex-column h-100 w-100 p-3">
            <div class="d-flex align-items-center justify-content-between mb-3 px-2">
                <a href="/organizer/" class="org-brand text-decoration-none fs-5"><i class="bi bi-lightning-charge-fill text-warning"></i> Ekibastuz Hub</a>
                <button type="button" class="btn-close btn-close-white d-lg-none" data-bs-dismiss="offcanvas" data-bs-target="#orgSidebar" aria-label="Закрыть"></button>
            </div>

            <nav class="nav flex-column gap-1">
                <?php foreach ($orgNav as [$href, $icon, $label]): ?>
                    <a class="nav-link <?= $orgPage === $href ? 'active' : '' ?>" href="/organizer/<?= $href === 'index.php' ? '' : $href ?>">
                        <i class="bi <?= $icon ?>"></i> <?= htmlspecialchars($label) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($orgEvents): ?>
                <div class="org-section">Хакатоны</div>
                <nav class="nav flex-column gap-1">
                    <?php foreach ($orgEvents as $ev): ?>
                        <a class="nav-link org-event-link <?= ($orgPage === 'event_detail.php' && $orgEventId === (int)$ev->id) ? 'active' : '' ?>" href="/organizer/event_detail.php?id=<?= (int)$ev->id ?>">
                            <i class="bi bi-chevron-right small"></i> <span><?= htmlspecialchars(event_titles($ev)[0]) ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <div class="mt-auto pt-3 border-top border-secondary-subtle border-opacity-25">
                <a class="nav-link" href="/" target="_blank"><i class="bi bi-box-arrow-up-right"></i> Открыть сайт</a>
                <a class="nav-link" href="/organizer/?logout=true"><i class="bi bi-box-arrow-right"></i> Выйти</a>
            </div>
        </div>
    </div>
    </aside>

    <div class="org-main d-flex flex-column min-vh-100">
        <header class="org-topbar sticky-top">
            <div class="d-flex align-items-center gap-3 px-3 px-lg-4 py-2">
                <button class="btn btn-outline-secondary d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#orgSidebar" aria-controls="orgSidebar" aria-label="Меню">
                    <i class="bi bi-list"></i>
                </button>
                <h1 class="h5 mb-0 fw-bold text-truncate"><?= htmlspecialchars($orgTitle) ?></h1>
                <div class="ms-auto d-flex align-items-center gap-2">
                    <span class="d-none d-sm-inline text-secondary small">Добрый день,</span>
                    <span class="badge rounded-pill text-bg-light border px-3 py-2">
                        <i class="bi bi-person-circle"></i> <?= htmlspecialchars($orgName) ?>
                    </span>
                </div>
            </div>
        </header>
        <main class="flex-grow-1 p-3 p-lg-4">
<?php else: ?>
    <div class="d-flex flex-column min-vh-100">
        <main class="flex-grow-1 p-3">
<?php endif; ?>
