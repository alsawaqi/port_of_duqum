<?php

namespace App\Libraries;

/** Local, best-effort operational records. Never accept request data as context. */
final class Portal_monitor
{
    private const HEADER = "<?php exit; ?>\n";
    private const MAX_BYTES = 8388608;
    private const WINDOW = 900;
    private const EVENTS = [
        'signin' => ['attempt', 'validation', 'failed', 'locked', 'throttled', 'success', 'denied', 'mfa_failed', 'logout'],
        'vendor' => ['attempt', 'validation', 'identity', 'duplicate', 'documents', 'upload_rejected', 'throttled', 'saved'],
        'gate_pass' => ['attempt', 'validation', 'identity', 'duplicate', 'throttled', 'saved', 'missing_file', 'incomplete_file', 'oversize', 'upload_rejected'],
        'captcha' => ['refresh_throttled', 'audio_unavailable'],
        'qr' => ['throttled', 'rejected', 'verified', 'action_rejected', 'action_saved'],
        'payment' => ['signature_rejected'],
        'upload' => ['rejected'],
    ];
    private const CAPTCHA = ['captcha_passed', 'captcha_missing', 'captcha_expired', 'captcha_incorrect', 'captcha_rejected'];
    private const ALERTS = [
        'system.error', 'system.critical', 'system.alert', 'system.emergency', 'system.log_failed',
        'signin.captcha_unavailable', 'vendor.captcha_unavailable', 'gate_pass.captcha_unavailable',
        'signin.delivery_failed', 'signin.audit_failed', 'vendor.save_failed', 'vendor.checkout_failed',
        'gate_pass.save_failed', 'gate_pass.audit_failed', 'gate_pass.storage_failed', 'qr.action_failed',
        'payment.failed', 'sms.failed', 'email.failed',
    ];
    private static bool $busy = false;
    private static ?string $requestId = null;

    private static function severity(string $event): ?string
    {
        if (in_array($event, self::ALERTS, true)) {
            return 'alert';
        }
        [$area, $result] = array_pad(explode('.', $event, 2), 2, '');
        if (in_array($result, self::EVENTS[$area] ?? [], true)
            || (in_array($area, ['signin', 'vendor', 'gate_pass'], true) && in_array($result, self::CAPTCHA, true))) {
            return 'event';
        }
        return null;
    }

    public static function record(string $event): void
    {
        if (self::$busy || !defined('WRITEPATH')) {
            return;
        }
        self::$busy = true;
        try {
            $severity = self::severity($event);
            if ($severity === null) {
                return;
            }
            $now = time();
            self::$requestId ??= bin2hex(random_bytes(8));
            $line = "$now $severity $event " . self::$requestId . "\n";
            if ($severity === 'alert') {
                self::notify(trim($line));
            }
            if (!self::append($now, $line)) {
                self::lost($severity === 'alert' ? null : $line);
            }
        } catch (\Throwable $ignored) {
            self::lost();
        } finally {
            self::$busy = false;
        }
    }

    private static function notify(string $message): void
    {
        try {
            @error_log('[portal-monitor] ' . $message);
        } catch (\Throwable $ignored) {
            // The host error log can also be unavailable.
        }
    }

    private static function lost(?string $line = null): void
    {
        self::notify('monitor.write_failed' . ($line !== null ? ' ' . trim($line) : ''));
        try {
            $marker = WRITEPATH . 'logs/portal-monitor-loss.php';
            if (!is_link($marker)) {
                @touch($marker);
            }
        } catch (\Throwable $ignored) {
        }
    }

    private static function path(int $now): string
    {
        return WRITEPATH . 'logs/portal-monitor-' . gmdate('Y-m-d', $now) . '.php';
    }

    private static function append(int $now, string $line): bool
    {
        $path = self::path($now);
        if (is_link($path) || !($file = @fopen($path, 'c+b'))) {
            return false;
        }
        try {
            // Jitter keeps concurrent workers from retrying in lockstep.
            $deadline = hrtime(true) + 250000000;
            while (!@flock($file, LOCK_EX | LOCK_NB)) {
                if (hrtime(true) >= $deadline) {
                    return false;
                }
                usleep(random_int(500, 1800));
            }
            $stat = fstat($file);
            if (!$stat || $stat['size'] + strlen($line) > self::MAX_BYTES) {
                return false;
            }
            $size = $stat['size'];
            if ($size === 0) {
                @chmod($path, 0640);
                $line = self::HEADER . $line;
            } elseif (fgets($file, 32) !== self::HEADER) {
                return false;
            }
            if (fseek($file, 0, SEEK_END) !== 0) {
                return false;
            }
            if (@fwrite($file, $line) !== strlen($line) || !@fflush($file)) {
                @ftruncate($file, $size);
                return false;
            }
        } finally {
            @flock($file, LOCK_UN);
            fclose($file);
        }
        if ($size === 0) {
            self::expire($now);
        }
        return true;
    }

    private static function expire(int $now): void
    {
        $cutoff = self::path($now - 6 * 86400);
        foreach (glob(WRITEPATH . 'logs/portal-monitor-????-??-??.php') ?: [] as $old) {
            if (str_replace('\\', '/', $old) >= str_replace('\\', '/', $cutoff) || is_link($old)
                || !preg_match('/^portal-monitor-\d{4}-\d\d-\d\d\.php$/D', basename($old))) {
                continue;
            }
            if (@file_get_contents($old, false, null, 0, strlen(self::HEADER)) === self::HEADER) {
                @unlink($old);
            }
        }
    }

    /** Ignore arbitrary file contents. Only known event labels may reach an operator. */
    public static function summary(): array
    {
        $now = time();
        $start = $now - self::WINDOW;
        $counts = [];
        $alerts = 0;
        $degraded = false;
        try {
            clearstatcache();
            $dir = WRITEPATH . 'logs/';
            $marker = $dir . 'portal-monitor-loss.php';
            $degraded = !is_dir($dir) || !is_writable($dir) || !is_readable($dir)
                || (file_exists($marker) && filemtime($marker) >= $start);
            foreach (array_unique([self::path($start), self::path($now)]) as $path) {
                if (!file_exists($path) && !is_link($path)) {
                    continue;
                }
                if (is_link($path) || !is_file($path) || !is_readable($path)
                    || ($path === self::path($now) && (!is_writable($path) || filesize($path) >= self::MAX_BYTES - 80))) {
                    $degraded = true;
                }
                if (is_link($path) || !is_file($path) || !($file = @fopen($path, 'rb'))) {
                    $degraded = true;
                    continue;
                }
                try {
                    // Snapshot the length under a short lock. Do not block writers while counting.
                    if (!flock($file, LOCK_SH | LOCK_NB)) {
                        $degraded = true;
                        continue;
                    }
                    $size = fstat($file)['size'];
                    flock($file, LOCK_UN);
                    if ($size > self::MAX_BYTES || fgets($file, 32) !== self::HEADER) {
                        $degraded = true;
                        continue;
                    }
                    while (ftell($file) < $size && ($line = fgets($file, 128)) !== false) {
                        $fields = explode(' ', rtrim($line, "\n"));
                        if (count($fields) !== 4 || !ctype_digit($fields[0]) || self::severity($fields[2]) !== $fields[1]
                            || !preg_match('/^[0-9a-f]{16}$/D', $fields[3])) {
                            $degraded = true;
                            continue;
                        }
                        if ((int)$fields[0] >= $start && (int)$fields[0] <= $now) {
                            $counts[$fields[2]] = ($counts[$fields[2]] ?? 0) + 1;
                            $alerts += (int)($fields[1] === 'alert');
                        }
                    }
                    if (ftell($file) < $size) {
                        $degraded = true;
                    }
                } finally {
                    fclose($file);
                }
            }
        } catch (\Throwable $ignored) {
            $degraded = true;
        }
        ksort($counts);
        return ['status' => $degraded ? 'degraded' : ($alerts ? 'alert' : ($counts ? 'ok' : 'no recent events')),
            'utc' => gmdate('Y-m-d H:i:s', $now), 'alerts' => $alerts, 'counts' => $counts];
    }
}
