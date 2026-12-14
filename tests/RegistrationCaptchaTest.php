<?php

use App\Libraries\ReCAPTCHA;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APPPATH', dirname(__DIR__) . '/app/');
require_once APPPATH . 'Libraries/Portal_monitor.php';
require APPPATH . 'Libraries/Gate_pass_captcha.php';
require APPPATH . 'Libraries/ReCAPTCHA.php';

function session(): object {
    static $session;
    return $session ??= new class {
        private array $data = [];
        public function get(string $key): ?array { return $this->data[$key] ?? null; }
        public function set(string $key, array $value): void { $this->data[$key] = $value; }
    };
}
function get_setting(string $name): string { return ''; }
function app_lang(string $key): string { return $key; }
function get_uri(string $path): string { return '/' . $path; }

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
};
foreach (['ENABLED', 'REQUIRED', 'SITE_KEY', 'SECRET_KEY', 'PROTOCOL'] as $name) {
    putenv('PODC_RECAPTCHA_' . $name);
}
$key = 'gate_pass_registration_challenges';
foreach (['vendor', 'gate_pass', 'signin'] as $purpose) {
    $captcha = new ReCAPTCHA();
    $issue = static function () use ($captcha, $purpose, $key): array {
        $data = $captcha->registrationData($purpose);
        $id = $data['challenge']['id'];
        return ['captcha_id' => $id, 'captcha_answer' => session()->get($key)[$id]['answer']];
    };
    $check($captcha->registrationMode() === 'local', 'No provider configured');
    $check($captcha->registrationFailure($purpose, [])['success'] === false, 'Missing challenge');
    $post = $issue();
    $check($captcha->registrationFailure($purpose, $post) === null, 'Correct challenge');
    $check($captcha->registrationFailure($purpose, $post)['message'] === 'gp_captcha_expired', 'Replay');
    foreach (array_diff(['vendor', 'gate_pass', 'signin'], [$purpose]) as $other) {
        $check($captcha->registrationFailure($other, $issue())['success'] === false, "Reject $purpose verification on $other");
    }
    $post = $issue();
    $check($captcha->registrationFailure($purpose, ['captcha_answer' => 'wrong'] + $post)['message'] === 'gp_captcha_incorrect', 'Incorrect answer');
    $check($captcha->registrationFailure($purpose, $post)['success'] === false, 'Failed attempt consumes challenge');
    $post = $issue();
    $entries = session()->get($key);
    $entries[$post['captcha_id']]['until'] = time() - 1;
    session()->set($key, $entries);
    $check($captcha->registrationFailure($purpose, $post)['message'] === 'gp_captcha_expired', 'Expired challenge');
    $check($captcha->registrationFailure($purpose, ['captcha_answer' => [], 'captcha_id' => []])['success'] === false, 'Invalid field types');
}
putenv('PODC_RECAPTCHA_ENABLED=false');
$check((new ReCAPTCHA())->registrationMode() === 'local', 'Disabled Google still requires local verification');
putenv('PODC_RECAPTCHA_ENABLED=true');
$check((new ReCAPTCHA())->registrationFailure('vendor', [])['message'] === 'gp_captcha_unavailable', 'Incomplete provider setup blocks submission');
putenv('PODC_RECAPTCHA_SITE_KEY=test-site');
putenv('PODC_RECAPTCHA_SECRET_KEY=test-fixture');
foreach (['v2', 'v3'] as $protocol) {
    putenv('PODC_RECAPTCHA_PROTOCOL=' . $protocol);
    $captcha = new ReCAPTCHA();
    $check($captcha->registrationMode() === 'provider', 'Configured provider selected');
    $check($captcha->registrationFailure('vendor', [])['message'] === 'gp_captcha_provider_retry', 'Missing provider token');
}
echo "$checks registration and sign-in CAPTCHA checks passed.\n";
