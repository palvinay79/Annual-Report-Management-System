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
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

    tinymce.init({
        selector: '.tinymce-editor',
        height: 360,
        menubar: false,
        plugins: 'advlist autolink lists link image charmap preview anchor searchreplace visualblocks code fullscreen insertdatetime media table wordcount',
        toolbar: 'undo redo | blocks | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | table link image | code fullscreen',
        automatic_uploads: true,
        file_picker_types: 'image',
        images_file_types: 'jpg,jpeg,png,gif,webp',
        relative_urls: false,
        convert_urls: false,
        remove_script_host: false,
        image_caption: true,
        images_upload_handler: function (blobInfo, progress) {
            return new Promise(function (resolve, reject) {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', <?= json_encode(base_url('api/upload-image.php')) ?>);
                if (csrfToken) {
                    xhr.setRequestHeader('X-CSRF-Token', csrfToken);
                }
                xhr.upload.onprogress = function (e) {
                    if (e.lengthComputable) {
                        progress((e.loaded / e.total) * 100);
                    }
                };
                xhr.onload = function () {
                    let json = null;
                    try {
                        json = JSON.parse(xhr.responseText);
                    } catch (err) {
                        reject('Invalid server response during image upload.');
                        return;
                    }
                    if (xhr.status < 200 || xhr.status >= 300 || !json || !json.location) {
                        reject((json && json.error) ? json.error : ('Image upload failed (HTTP ' + xhr.status + ').'));
                        return;
                    }
                    resolve(json.location);
                };
                xhr.onerror = function () {
                    reject('Network error while uploading image.');
                };
                const formData = new FormData();
                formData.append('file', blobInfo.blob(), blobInfo.filename());
                if (csrfToken) {
                    formData.append('csrf_token', csrfToken);
                }
                xhr.send(formData);
            });
        },
        content_style: 'body { font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 1.65; color: #0f172a; } img { max-width: 100%; height: auto; border-radius: 6px; margin: 8px 0; }'
    });
}
</script>

</body>
</html>
