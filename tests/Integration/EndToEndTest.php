<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use UptimeMonitor\Tests\Support\TestCase as UnitTestCase;

/** Ping endpoint, status page and check script against PHP's built-in server and a temporary database. */
final class EndToEndTest extends TestCase
{
    private static string $dir;
    private static string $url;
    /** @var resource */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/uptime-monitor-test-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        $config = UnitTestCase::configArray();
        $config['database'] = self::$dir . '/monitor.sqlite';
        $config['title'] = 'Home <Lab>';
        $config['mail'] = ['to' => 'admin@example.org', 'from' => 'monitor@example.org', 'transport' => 'file', 'file' => self::$dir . '/mails.jsonl'];
        file_put_contents(self::$dir . '/config.php', '<?php return ' . var_export($config, true) . ';');
        putenv('MONITOR_CONFIG=' . self::$dir . '/config.php');

        $port = self::freePort();
        self::$url = "http://127.0.0.1:$port";
        $root = dirname(__DIR__, 2);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        self::$server = $server;
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        array_map('unlink', glob(self::$dir . '/*') ?: []);
        rmdir(self::$dir);
        putenv('MONITOR_CONFIG');
    }

    public function testPingCheckAndRecovery(): void
    {
        self::assertSame(401, $this->request('/ping.php')['status'], 'no token');
        self::assertSame(401, $this->request('/ping.php', ['Authorization: Bearer wrong'])['status'], 'invalid token');
        self::assertSame(401, $this->request('/ping.php?token=token-main')['status'], 'query string is ignored');

        self::assertSame(204, $this->request('/ping.php', ['Authorization: Bearer token-main'])['status']);
        self::assertSame(204, $this->request('/ping.php', [], "token=token-main%0A")['status'], 'POST field, trailing newline from a token file');
        $db = new PDO('sqlite:' . self::$dir . '/monitor.sqlite');
        self::assertSame('online', $db->query("SELECT status FROM host_state WHERE host_id = 'main'")->fetchColumn());

        // Pretend the last heartbeat was 21 minutes ago.
        $db->exec("UPDATE host_state SET last_seen = last_seen - 1260 WHERE host_id = 'main'");
        self::assertSame(0, $this->check());
        self::assertSame(0, $this->check());
        self::assertSame(['[Home <Lab>] Main offline'], $this->mails());

        self::assertSame(204, $this->request('/ping.php', ['Authorization: Bearer token-main'])['status']);
        self::assertSame(['[Home <Lab>] Main offline', '[Home <Lab>] Main back online (down 21 min)'], $this->mails());
    }

    public function testStatusPageRequiresLogin(): void
    {
        $r = $this->request('/');
        self::assertSame(303, $r['status']);
        self::assertStringContainsString('Location: login.php', $r['headers']);

        $r = $this->request('/login.php');
        self::assertSame(200, $r['status']);
        self::assertStringContainsString('<title>Sign in - Home &lt;Lab&gt;</title>', $r['body']);
        self::assertStringContainsString('<h1>Home &lt;Lab&gt;</h1>', $r['body']);
        self::assertStringContainsString('<link rel="icon" href="assets/icon.svg"', $r['body'], 'neutral icon, no status before sign-in');
        self::assertStringContainsString("Content-Security-Policy: default-src 'self'", $r['headers']);
        self::assertStringContainsString('X-Frame-Options: DENY', $r['headers']);
        self::assertStringContainsString('SameSite=Strict', $r['headers']);
        self::assertStringContainsString('HttpOnly', $r['headers']);

        // Full login with CSRF token and session cookie.
        $cookie = self::find('/monitor_session=([^;]+)/', $r['headers']);
        $csrf = self::find('/name="csrf" value="([^"]+)"/', $r['body']);
        $cookieHeader = "Cookie: monitor_session=$cookie";
        $bad = $this->request('/login.php', [$cookieHeader], 'csrf=wrong&username=admin&password=correct+horse+battery');
        self::assertStringContainsString('session expired', $bad['body']);
        $ok = $this->request('/login.php', [$cookieHeader], "csrf=$csrf&username=admin&password=correct+horse+battery");
        self::assertSame(303, $ok['status']);
        $newCookie = self::find('/monitor_session=([^;]+)/', $ok['headers']);
        self::assertStringContainsString('Max-Age=2592000', $ok['headers'], 'cookie survives closing the browser');
        self::assertFileExists(self::$dir . "/sessions/sess_$newCookie", 'sessions are kept next to the database');
        self::assertNotSame($cookie, $newCookie, 'session id regenerated');

        $page = $this->request('/', ["Cookie: monitor_session=$newCookie"]);
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('Main', $page['body']);
        self::assertMatchesRegularExpression('/<title>(\\(\\d+ down\\) )?Home &lt;Lab&gt;<\/title>/', $page['body']);
        self::assertMatchesRegularExpression('/<link rel="icon" href="assets\/(up|down)\.svg"/', $page['body']);
        self::assertMatchesRegularExpression('/Updated \\d\\d:\\d\\d - refreshes every minute/', $page['body']);
        self::assertStringContainsString('<html lang="en" data-theme="auto">', $page['body']);
        $dark = $this->request('/', ["Cookie: monitor_session=$newCookie; theme=dark"]);
        self::assertStringContainsString('<html lang="en" data-theme="dark">', $dark['body']);
        self::assertStringContainsString('aria-label="Theme: dark"', $dark['body']);
        $bogus = $this->request('/', ["Cookie: monitor_session=$newCookie; theme=%22%3E"]);
        self::assertStringContainsString('<html lang="en" data-theme="auto">', $bogus['body']);
        self::assertStringContainsString('<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">', $page['body']);
        self::assertStringContainsString('<link rel="manifest" href="assets/manifest.json">', $page['body']);
        self::assertMatchesRegularExpression('/Last seen <span class="ago" tabindex="0" data-tip="\w{3} \d{4}-\d\d-\d\d \d\d:\d\d UTC[+-]\d+">[^<]+ ago<\/span>/', $page['body']);
        self::assertStringNotContainsString('http://', str_replace(self::$url, '', $page['body']), 'no external resources');
        self::assertStringNotContainsString('https://', $page['body']);

        // Changing the password in the config ends the session.
        $configFile = self::$dir . '/config.php';
        $original = (string) file_get_contents($configFile);
        $config = require $configFile;
        $config['users']['admin'] = password_hash('new password', PASSWORD_DEFAULT);
        file_put_contents($configFile, '<?php return ' . var_export($config, true) . ';');
        try {
            $page = $this->request('/', ["Cookie: monitor_session=$newCookie"]);
            self::assertSame(303, $page['status']);
            self::assertStringContainsString('Location: login.php', $page['headers']);
        } finally {
            file_put_contents($configFile, $original);
        }
    }

    /** @phpstan-impure */
    private function check(): int
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/check.php') . ' 2>&1', $out, $code);
        return $code;
    }

    /**
     * @phpstan-impure
     * @return list<string>
     */
    private function mails(): array
    {
        $file = self::$dir . '/mails.jsonl';
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) ?: [] : [];
        // The first cron run also sends the weekly report; only alerts matter here.
        $subjects = array_map(fn ($l) => json_decode($l, true)['subject'], $lines);
        return array_values(array_filter($subjects, fn ($s) => !str_contains($s, 'Weekly report')));
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: string, body: string}
     */
    private function request(string $path, array $headers = [], ?string $post = null): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST',
            'header' => [...$headers, ...($post === null ? [] : ['Content-Type: application/x-www-form-urlencoded'])],
            'content' => $post ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $body = (string) file_get_contents(self::$url . $path, false, $ctx);
        $h = http_get_last_response_headers() ?? [];
        preg_match('/^HTTP\/\S+ (\d+)/', $h[0] ?? '', $m);
        return ['status' => (int) ($m[1] ?? 0), 'headers' => implode("\n", $h), 'body' => $body];
    }

    private static function find(string $re, string $subject): string
    {
        self::assertSame(1, preg_match($re, $subject, $m), "no match for $re");
        return $m[1] ?? '';
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($s);
        $port = (int) parse_url('tcp://' . stream_socket_get_name($s, false), PHP_URL_PORT);
        fclose($s);
        return $port;
    }
}
