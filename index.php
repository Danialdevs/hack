<?php
include 'includes/db.php';
include 'includes/header.php';
?>

<div class="bg-white max-w-2xl w-full mx-auto mt-6 p-6 rounded-lg shadow-lg text-center">
    <h3 class="text-xl font-semibold">Іс-шараны таңдаңыз</h3>
    <p class="text-gray-500 text-base">Выберите мероприятие</p>
    <?php
    $events = R::findAll('events', 'ORDER BY task_start DESC');
    foreach ($events as $event) {
        if ($event->type === 'no_access') {
            echo '<a href="#" class="button bg-gray-500" disabled>' . event_title_html($event) . '</a>';
        } else {
            echo '<a href="event.php?id=' . $event->id . '" class="button">' . event_title_html($event) . '</a>';
        }
    }
    ?>
</div>

<?php include 'includes/footer.php'; ?>
