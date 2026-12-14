<div class="registration-captcha">
    <?php if ($captcha_mode === 'local') { ?>
        <label for="captcha_answer"><?php echo app_lang('gp_captcha_prompt'); ?> <span class="text-danger">*</span></label>
        <div class="d-flex flex-wrap gap-2 align-items-center my-2">
            <img id="gp-captcha-image" alt="<?php echo esc(app_lang('gp_captcha_image')); ?>" width="196" height="58"<?php if ($challenge['image']) { ?> src="<?php echo esc($challenge['image']); ?>"<?php } else { ?> hidden<?php } ?>>
            <button id="gp-captcha-refresh" type="button" class="btn btn-default"><?php echo app_lang('gp_captcha_refresh'); ?></button>
        </div>
        <label for="gp-captcha-audio"><?php echo app_lang('gp_captcha_listen'); ?></label>
        <audio id="gp-captcha-audio" class="d-block mb-2 mw-100" controls preload="none" src="<?php echo esc($challenge['audio']); ?>"></audio>
        <input type="hidden" name="captcha_id" id="captcha_id" value="<?php echo esc($challenge['id']); ?>">
        <input type="text" name="captcha_answer" id="captcha_answer" class="form-control bg-white border py-2" placeholder="<?php echo esc(app_lang('captcha_six_digits')); ?>" minlength="6" maxlength="6" data-msg-minlength="<?php echo esc(app_lang('gp_captcha_prompt')); ?>" data-msg-required="<?php echo esc(app_lang('gp_captcha_prompt')); ?>" inputmode="numeric" autocomplete="off" dir="ltr" required>
    <?php } elseif ($captcha_mode === 'provider') { ?>
        <?php echo view("signin/re_captcha", ['gate_pass_registration' => true]); ?>
    <?php } else { ?>
        <p class="alert alert-warning" role="alert"><?php echo app_lang('gp_captcha_unavailable'); ?></p>
    <?php } ?>
</div>
<script>
$(function () {
    var $form = $(".registration-captcha").closest("form");
    $form.on("renewCaptcha", renewCaptcha);
    <?php if ($captcha_mode === 'provider') { ?>
    $form[0].addEventListener("submit", function (event) {
        var token = $form.find("[name='g-recaptcha-response'], [name='re_captcha_token']").val();
        if (token) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        appAlert.error(<?php echo json_encode(app_lang('gp_captcha_provider_retry')); ?>);
        renewCaptcha();
    }, true);
    <?php } ?>

    function renewCaptcha() {
        if (!$("#captcha_id").length) {
            if (window.gpResetRegistrationCaptcha) window.gpResetRegistrationCaptcha();
            return;
        }
        var $button = $("#gp-captcha-refresh");
        if ($button.prop("disabled")) return;
        $button.prop("disabled", true);
        $("#captcha_answer, #captcha_id").val("");
        $.post(<?php echo json_encode(get_uri("guest_gate_pass/captcha_refresh")); ?>, {
            <?php echo json_encode(csrf_token()); ?>: $form.find("input[name=" + <?php echo json_encode(csrf_token()); ?> + "]").val(),
            purpose: <?php echo json_encode($captcha_purpose); ?>
        }, null, "json").done(function (next) {
            $("#captcha_id").val(next.id);
            $("#gp-captcha-image").attr("src", next.image || null).prop("hidden", !next.image);
            $("#gp-captcha-audio").attr("src", next.audio);
        }).fail(function (xhr) {
            $("#gp-captcha-image").prop("hidden", true);
            $("#gp-captcha-audio").removeAttr("src");
            appAlert.error(xhr.status === 429 ? <?php echo json_encode(app_lang('gp_verification_busy')); ?> : <?php echo json_encode(app_lang('gp_captcha_refresh_failed')); ?>);
        }).always(function () { $button.prop("disabled", false); });
    }

    $("#gp-captcha-refresh").on("click", renewCaptcha);
});
</script>
