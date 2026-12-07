</main>
</div>

<!-- Footer bar (hidden in print) -->
<footer class="bg-white border-top py-3 text-center text-muted fs-8 no-print mt-auto">
    <div class="container-fluid">
        <span>&copy; <?= date('Y') ?> <?= APP_NAME ?> &bull; Institutional Academic &amp; Research Reporting Portal</span>
    </div>
</footer>

<!-- Bootstrap 5 Bundle JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- TinyMCE Rich Text Editor CDN -->
<script src="https://cdn.jsdelivr.net/npm/tinymce@6.8.3/tinymce.min.js"></script>

<!-- Application Main JS -->
<script src="<?= base_url('assets/js/main.js') ?>?v=<?= @filemtime(BASE_PATH . '/assets/js/main.js') ?: APP_VERSION ?>"></script>

<script>
// Responsive mobile sidebar toggle
document.addEventListener('DOMContentLoaded', function () {
    const toggleBtn = document.getElementById('sidebarToggleBtn');
    const backdrop  = document.getElementById('sidebarBackdrop');

    if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            document.body.classList.toggle('sidebar-open');
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', function () {
            document.body.classList.remove('sidebar-open');
        });
    }
});

// Global TinyMCE initializer for textareas with .tinymce-editor class
if (typeof tinymce !== 'undefined') {
    tinymce.init({
        selector: '.tinymce-editor',
        height: 360,
        menubar: false,
        plugins: 'advlist autolink lists link image charmap preview anchor searchreplace visualblocks code fullscreen insertdatetime media table wordcount',
        toolbar: 'undo redo | blocks | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | table link | code fullscreen',
        content_style: 'body { font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 1.65; color: #0f172a; }'
    });
}
</script>

</body>
</html>
