<?php

declare(strict_types=1);

namespace UptimeMonitor;

/** HTTP helpers shared by the pages in public/. */
final class Web
{
    /** Sessions end this long after sign-in, even when in use. */
    public const SESSION_SECONDS = 30 * 86400;

    public static function isHttps(): bool
    {
        // PHP's built-in server (local development and integration tests) has no TLS.
        return ($_SERVER['HTTPS'] ?? '') === 'on' || PHP_SAPI === 'cli-server';
    }

    /** Security headers, HTTPS redirect and session; returns the app or ends the request on boot errors. */
    public static function page(): App
    {
        self::securityHeaders();
        if (!self::isHttps()) {
            header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
            exit;
        }
        $app = self::boot();
        session_name('monitor_session');
        session_set_cookie_params(['lifetime' => self::SESSION_SECONDS, 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
        ini_set('session.use_strict_mode', '1');
        // Own directory next to the database: the hoster's shared default may be
        // cleaned after minutes, by its own garbage collection or other apps'.
        $dir = dirname($app->config->database) . '/sessions';
        if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create session directory $dir");
        }
        session_save_path($dir);
        ini_set('session.gc_maxlifetime', (string) self::SESSION_SECONDS);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_start();
        if (isset($_SESSION['user']) && !self::sessionValid($_SESSION, $app->config, $app->clock->now())) {
            $_SESSION = [];
        }
        return $app;
    }

    /** Starts the signed-in session; call after a successful Login::attempt(). */
    public static function signIn(App $app, string $user): void
    {
        session_regenerate_id(true);
        $_SESSION = ['user' => $user, 'since' => $app->clock->now(), 'pw' => self::passwordFingerprint($app->config, $user)];
    }

    /**
     * A session ends SESSION_SECONDS after sign-in, and when its user is removed
     * from the config or their password hash changes.
     *
     * @param array<mixed> $session
     */
    public static function sessionValid(array $session, Config $config, int $now): bool
    {
        $user = $session['user'] ?? null;
        return is_string($user) && isset($config->users[$user])
            && is_int($session['since'] ?? null)
            && $now - $session['since'] < self::SESSION_SECONDS
            && is_string($session['pw'] ?? null)
            && hash_equals(self::passwordFingerprint($config, $user), $session['pw']);
    }

    private static function passwordFingerprint(Config $config, string $user): string
    {
        return hash('sha256', $config->users[$user] ?? '');
    }

    public static function boot(): App
    {
        try {
            return App::boot();
        } catch (\Throwable $e) {
            error_log('uptime-monitor: ' . $e->getMessage());
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Service unavailable\n";
            exit;
        }
    }

    public static function securityHeaders(): void
    {
        header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        if (($_SERVER['HTTPS'] ?? '') === 'on') {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function checkCsrf(): bool
    {
        $sent = $_POST['csrf'] ?? null;
        return is_string($sent) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
    }

    public static function redirect(string $to): never
    {
        header("Location: $to", true, 303);
        exit;
    }

    /** Theme chosen with the switch on the status page: auto, light or dark. */
    public static function theme(): string
    {
        $t = $_COOKIE['theme'] ?? null;
        return in_array($t, ['light', 'dark'], true) ? $t : 'auto';
    }

    public static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
