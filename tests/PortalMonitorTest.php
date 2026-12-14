<?php

use App\Libraries\Portal_monitor;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (defined('WRITEPATH')) {
    throw new RuntimeException('This test needs a private temporary WRITEPATH.');
}
define('WRITEPATH', sys_get_temp_dir() . '/monitor-' . bin2hex(random_bytes(8)) . '/');
define('ENVIRONMENT', 'production');
require_once __DIR__ . '/../app/Libraries/Portal_monitor.php';
require_once __DIR__ . '/../system/Log/Handlers/HandlerInterface.php';
require_once __DIR__ . '/../system/Log/Handlers/BaseHandler.php';
require_once __DIR__ . '/../system/Log/Handlers/FileHandler.php';
require_once __DIR__ . '/../app/Config/SecurityLogHandler.php';
mkdir(WRITEPATH, 0700);
$dir = WRITEPATH . 'logs/';
$host = WRITEPATH . 'host.log';
ini_set('error_log', $host);
$checks = 0;
$check = static function ($ok, $label) use (&$checks) {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
};
try {
    Portal_monitor::record('signin.attempt');
    $check(Portal_monitor::summary()['status'] === 'degraded', 'Missing storage');
    $check(str_contains(file_get_contents($host), 'monitor.write_failed'), 'Independent fallback');
    mkdir($dir, 0700);
    $check(Portal_monitor::summary()['status'] === 'no recent events', 'No activity reported as such');
    $path = $dir . 'portal-monitor-' . gmdate('Y-m-d') . '.php';
    $old = $dir . 'portal-monitor-' . gmdate('Y-m-d', time() - 8 * 86400) . '.php';
    file_put_contents($old, "<?php exit; ?>\n");
    file_put_contents($dir . 'log-2020-01-01.php', 'unrelated');
    Portal_monitor::record('signin.attempt');
    Portal_monitor::record('signin.captcha_incorrect');
    Portal_monitor::record('vendor.captcha_expired');
    Portal_monitor::record('gate_pass.captcha_missing');
    Portal_monitor::record("vendor.saved\nprivate-placeholder");
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    $check($lines[0] === '<?php exit; ?>' && count($lines) === 5, 'Guard and event allowlist');
    $check(!is_file($old) && is_file($dir . 'log-2020-01-01.php'), 'Bounded retention');
    $check(explode(' ', $lines[1])[3] === explode(' ', $lines[2])[3], 'Correlation within request');
    $check(Portal_monitor::summary()['status'] === 'ok', 'Rejected input is not a service outage');
    $handler = new Config\SecurityLogHandler(['handles' => ['error'], 'fileExtension' => 'php', 'path' => $dir,
        'filePermissions' => 0640]);
    $check($handler->handle('error', 'password=private-placeholder'), 'Existing log writer');
    $check(!str_contains(file_get_contents($dir . 'log-' . date('Y-m-d') . '.php'), 'private-placeholder'), 'Framework masking');
    Portal_monitor::record('signin.audit_failed');
    $summary = Portal_monitor::summary();
    $check($summary['alerts'] === 2 && $summary['status'] === 'alert', 'System and audit alerts');
    $check(str_contains(file_get_contents($host), 'signin.audit_failed'), 'High severity host message');
    $check(!str_contains(file_get_contents($host) . file_get_contents($path), 'private-placeholder'), 'Private input excluded');
    $fp = fopen($path, 'r+b');
    flock($fp, LOCK_EX);
    Portal_monitor::record('vendor.saved');
    flock($fp, LOCK_UN);
    fclose($fp);
    $check(Portal_monitor::summary()['status'] === 'degraded', 'Contention is reported');
    touch($dir . 'portal-monitor-loss.php', time() - 1000);
    $check(Portal_monitor::summary()['status'] === 'alert', 'Recovery after loss window');
    file_put_contents($path, (time() - 1000) . " event vendor.saved 0123456789abcdef\n", FILE_APPEND);
    $check(!isset(Portal_monitor::summary()['counts']['vendor.saved']), 'Time window');
    file_put_contents($path, time() . " event private-placeholder 0123456789abcdef\n", FILE_APPEND);
    $summary = Portal_monitor::summary();
    $check($summary['status'] === 'degraded' && !str_contains(json_encode($summary), 'private-placeholder'), 'Damaged rows stay private');
    $fp = fopen($path, 'r+b');
    ftruncate($fp, 8388608);
    fclose($fp);
    Portal_monitor::record('vendor.saved');
    clearstatcache();
    $check(filesize($path) === 8388608 && filemtime($dir . 'portal-monitor-loss.php') >= time() - 5, 'File cap');
    echo "$checks monitoring checks passed.\n";
} finally {
    ini_restore('error_log');
    foreach (glob($dir . '*') as $file) {
        unlink($file);
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
    if (is_file($host)) {
        unlink($host);
    }
    rmdir(WRITEPATH);
}
