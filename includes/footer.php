</main>

<footer class="text-center text-sm text-gray-500 py-4 mt-8">
    <?php $studyYear = (date('n') >= 8) ? date('Y') . '-' . (date('Y') + 1) : (date('Y') - 1) . '-' . date('Y'); ?>
    <p class="font-medium">&copy; <?= $studyYear ?> оқу жылы</p>
    <p class="text-xs"><?= $studyYear ?> учебный год</p>
</footer>
</body>
</html>
