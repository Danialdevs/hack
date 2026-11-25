        </main>
        <footer class="text-center text-secondary small py-3">
            <?php $orgStudyYear = (date('n') >= 8) ? date('Y') . '-' . (date('Y') + 1) : (date('Y') - 1) . '-' . date('Y'); ?>
            &copy; <?= $orgStudyYear ?> оқу жылы · учебный год
        </footer>
    </div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
