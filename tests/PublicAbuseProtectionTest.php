<?php

$root = dirname(__DIR__);
$captcha = (string) file_get_contents($root . '/app/Libraries/ReCAPTCHA.php');
$signin = (string) file_get_contents($root . '/app/Controllers/Signin.php');
$guestVendor = (string) file_get_contents($root . '/app/Controllers/Guest_vendor.php');
$guestGate = (string) file_get_contents($root . '/app/Controllers/Guest_gate_pass.php');
$vendorView = (string) file_get_contents($root . '/app/Views/guest_vendor/index.php');
$gateView = (string) file_get_contents($root . '/app/Views/guest_gate_pass/index.php');
$widget = (string) file_get_contents($root . '/app/Views/includes/public/registration_captcha.php');
$externalTickets = (string) file_get_contents($root . '/app/Controllers/External_tickets.php');
$collectLeads = (string) file_get_contents($root . '/app/Controllers/Collect_leads.php');
$requestEstimate = (string) file_get_contents($root . '/app/Controllers/Request_estimate.php');

$fail = static function (string $message): void {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};
$contains = static function (string $needle, string $haystack, string $message) use ($fail): void {
    if (strpos($haystack, $needle) === false) {
        $fail($message . ' Missing: ' . $needle);
    }
};

$contains('PODC_RECAPTCHA_ENABLED', $captcha, 'CAPTCHA can be explicitly disabled for current deployment testing');
$contains('PODC_RECAPTCHA_REQUIRED', $captcha, 'CAPTCHA can be made fail-closed again when production keys are ready');
$contains('PODC_RECAPTCHA_SECRET_KEY', $captcha, 'CAPTCHA secret supports environment provisioning');
$contains('CURLOPT_SSL_VERIFYPEER => true', $captcha, 'provider TLS certificates must be verified');
$contains('CURLOPT_CONNECTTIMEOUT => 3', $captcha, 'provider requests need a bounded connection timeout');
$contains('CURLOPT_FOLLOWLOCATION => false', $captcha, 'CAPTCHA verification must not follow provider redirects');
$contains('PODC_RECAPTCHA_EXPECTED_HOSTNAME', $captcha, 'CAPTCHA responses are bound to the deployed hostname');
$contains('PODC_RECAPTCHA_EXPECTED_ACTION', $captcha, 'v3 CAPTCHA responses are bound to the intended action');
$contains('PODC_RECAPTCHA_MIN_SCORE', $captcha, 'v3 CAPTCHA risk threshold is explicitly configurable');
$contains("registrationData('signin')", $signin, 'login issues a sign-in challenge');
$contains("registrationFailure('signin',", $signin, 'login verifies a sign-in challenge');
$signinView = (string) file_get_contents($root . '/app/Views/signin/signin_form.php');
$contains('view("includes/public/registration_captcha"', $signinView, 'login displays verification');
$contains('$form.trigger("renewCaptcha")', $signinView, 'login refreshes verification after failure');
foreach (['vendor' => [$guestVendor, $vendorView], 'gate_pass' => [$guestGate, $gateView]] as $purpose => [$controller, $view]) {
    $contains("registrationData('$purpose')", $controller, "$purpose registration issues a form-specific challenge");
    $contains("registrationFailure('$purpose',", $controller, "$purpose registration checks the challenge");
    $contains('view("includes/public/registration_captcha"', $view, "$purpose registration renders verification");
}
$contains('view("signin/re_captcha"', $widget, 'Registration supports configured Google verification');
$contains('name="captcha_answer"', $widget, 'Registration has a local challenge when Google is disabled');
$contains("external_ticket_", $externalTickets, 'public ticket submission is IP rate limited');
$contains('validate_recaptcha()', $externalTickets, 'public ticket submission requires human verification');
$contains("public_lead_", $collectLeads, 'public lead submission is IP rate limited');
$contains('validate_recaptcha()', $collectLeads, 'all public lead modes require human verification');
$contains("public_estimate_", $requestEstimate, 'public estimate submission is IP rate limited');
$contains('validate_recaptcha()', $requestEstimate, 'public estimate submission requires human verification');

echo 'Public abuse protection contracts passed.' . PHP_EOL;
