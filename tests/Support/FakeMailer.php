<?php

declare(strict_types=1);

namespace UptimeMonitor\Tests\Support;

use UptimeMonitor\Mailer;

final class FakeMailer implements Mailer
{
    /** @var list<array{subject: string, body: string}> */
    public array $sent = [];
    public bool $fail = false;

    public function send(string $subject, string $body): void
    {
        if ($this->fail) {
            throw new \RuntimeException('SMTP down');
        }
        $this->sent[] = ['subject' => $subject, 'body' => $body];
    }

    public function body(int $i): string
    {
        return $this->sent[$i]['body'] ?? '';
    }

    /** @return list<string> */
    public function subjects(): array
    {
        return array_column($this->sent, 'subject');
    }
}
