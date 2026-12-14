<!doctype html>
<html lang="<?php echo esc(app_lang('language_locale')); ?>" dir="<?php echo app_lang('text_direction') === 'rtl' || app_lang('language_locale') === 'ar' ? 'rtl' : 'ltr'; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?php echo esc(app_lang('gate_pass_security_scan_qr')); ?></title>
</head>
<body>
    <main>
        <p><?php echo esc(app_lang('gp_scan_handoff_help')); ?></p>
        <a id="gp-open-scanner" href="<?php echo esc(get_uri('gate_pass_security_inbox/scan')); ?>"><?php echo esc(app_lang('gate_pass_security_scan_qr')); ?></a>
    </main>
    <script>
    (function () {
        var match = /^#pass=([0-9a-f]{64})$/i.exec(window.location.hash);
        var scanner = document.getElementById('gp-open-scanner');
        try {
            history.replaceState(null, '', location.pathname);
            sessionStorage.removeItem('gatePassPendingScan');
            if (!match) return;
            sessionStorage.setItem('gatePassPendingScan', JSON.stringify({token: match[1], expires: Date.now() + 300000}));
            location.replace(scanner.href);
        } catch (e) {
            // The fixed scanner link also works when the browser blocks storage.
        }
    })();
    </script>
</body>
</html>
