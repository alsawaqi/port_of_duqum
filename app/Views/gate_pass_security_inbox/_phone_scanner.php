<?php
$phone_scan_messages = [];
foreach (['starting', 'ready', 'paused', 'reading', 'found', 'https', 'unsupported', 'denied', 'missing', 'busy', 'failed', 'load_failed', 'image_failed', 'image_large', 'camera_label'] as $message) {
    $phone_scan_messages[$message] = app_lang('gate_pass_scan_phone_' . $message);
}
?>
<section id="gp-phone-scanner" class="card mb15 gp-pro-card gp-phone-scanner" hidden
         aria-labelledby="gp-phone-title"
         data-scanner-url="<?php echo esc(base_url('assets/js/qr-scanner/qr-scanner.min.js')); ?>"
         data-messages="<?php echo esc(json_encode($phone_scan_messages, JSON_UNESCAPED_UNICODE)); ?>">
    <div class="p15">
        <div class="gp-phone-heading">
            <div>
                <h2 id="gp-phone-title" class="gp-sec-page-title"><?php echo app_lang('gate_pass_scan_phone'); ?></h2>
                <p class="text-off mb0"><?php echo app_lang('gate_pass_scan_phone_hint'); ?></p>
            </div>
            <button type="button" id="gp-phone-close" class="btn btn-default"><?php echo app_lang('gate_pass_scan_phone_close'); ?></button>
        </div>
        <p id="gp-phone-status" class="mt15" role="status" aria-live="polite"></p>
        <div id="gp-phone-error" class="alert alert-warning" role="alert" hidden></div>
        <div class="gp-phone-preview" id="gp-phone-preview" hidden>
            <video id="gp-phone-video" muted playsinline autoplay aria-label="<?php echo app_lang('gate_pass_scan_phone_preview'); ?>"></video>
        </div>
        <div class="gp-phone-controls mt10">
            <button type="button" id="gp-phone-start" class="btn btn-primary"><?php echo app_lang('gate_pass_scan_phone_start'); ?></button>
            <div id="gp-phone-camera-field" hidden>
                <label for="gp-phone-camera"><?php echo app_lang('gate_pass_scan_phone_camera'); ?></label>
                <select id="gp-phone-camera" class="form-control"></select>
            </div>
        </div>
        <div class="gp-phone-photo mt15">
            <label for="gp-phone-file"><strong><?php echo app_lang('gate_pass_scan_phone_photo'); ?></strong></label>
            <input type="file" id="gp-phone-file" class="form-control" accept="image/*" aria-describedby="gp-phone-photo-hint">
            <small class="text-off" id="gp-phone-photo-hint"><?php echo app_lang('gate_pass_scan_phone_photo_hint'); ?></small>
        </div>
    </div>
</section>
<style>
.gp-phone-scanner[hidden], .gp-phone-scanner [hidden] { display: none !important; }
.gp-phone-heading, .gp-phone-controls { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
.gp-phone-heading h2 { font-size: 1.15rem; }
.gp-phone-preview { position: relative; max-width: 520px; margin: 12px auto; overflow: hidden; border-radius: 12px; background: #102b40; }
.gp-phone-preview video { display: block; width: 100%; max-height: 50vh; object-fit: cover; }
.gp-phone-controls { justify-content: flex-start; }
.gp-phone-scanner button, .gp-phone-scanner select, .gp-phone-scanner input[type="file"] { min-height: 44px; }
.gp-phone-controls .form-control { max-width: 100%; }
.gp-phone-photo { max-width: 520px; }
@media (max-width: 576px) {
    .gp-phone-heading { align-items: flex-start; }
    .gp-phone-controls > div { width: 100%; }
    .gp-phone-preview video { max-height: 42vh; }
}
</style>
