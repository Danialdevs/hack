<?php
// Оценивание теперь у жюри на /jury/, результаты — во вкладке «Результаты» хакатона.
require '../includes/auth.php';
$id = (int)($_GET['id'] ?? 0);
if (($_SESSION['user_role'] ?? '') === 'admin' && $id) {
    header('Location: /organizer/event_detail.php?id=' . $id . '#results');
} else {
    header('Location: /jury/');
}
exit();
