<?php
use App\Libraries\Gate_pass_form;
use App\Libraries\Upload_security;

$labels = array_map('app_lang', Gate_pass_form::LABELS);
?>
<script>
$(function () {
    var form = document.getElementById(<?php echo json_encode($form_id); ?>);
    if (!form || !$.validator) return;
    var labels = <?php echo json_encode($labels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
    var maxBytes = <?php echo Upload_security::GATE_PASS_MAX_BYTES; ?>;
    var required = <?php echo json_encode(app_lang('gp_field_required')); ?>;
    $(form.elements).each(function () {
        if (labels[this.name]) $(this).attr('data-msg-required', required.replace('%s', labels[this.name]));
    });

    function fileError(input) {
        var f = input.files && input.files[0];
        if (!f) return '';
        var types = input.accept.toLowerCase().split(',');
        var extension = /\.[^.]+$/.exec(f.name.toLowerCase());
        var mime = (f.type || '').toLowerCase();
        if (mime === 'image/pjpeg' || mime === 'image/jpg') mime = 'image/jpeg';
        if (mime === 'application/x-pdf') mime = 'application/pdf';
        var message = '';
        if (f.size > maxBytes) {
            message = <?php echo json_encode(app_lang('gp_upload_too_large')); ?>;
        } else if (!f.size || !extension || types.indexOf(extension[0]) === -1 ||
            (mime && mime !== 'application/octet-stream' && types.indexOf(mime) === -1)) {
            message = input.name === 'photo_attachment_path' ? <?php echo json_encode(app_lang('gp_photo_invalid')); ?> : <?php echo json_encode(app_lang('gp_document_invalid')); ?>;
        }
        return message.replace('%s', labels[input.name]);
    }
    $.validator.addMethod('gatepassupload', function (_, input) { return !fileError(input); },
        function (_, input) { return fileError(input); });
    $(form).find('input[type=file]').attr('data-rule-gatepassupload', 'true').on('change.gpValidation', function () {
        $(this).valid();
    });
});
</script>
