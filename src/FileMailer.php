<?php

declare(strict_types=1);

namespace UptimeMonitor;

/** Appends mails as JSON lines to a file instead of sending them. For local testing only. */
final class FileMailer implements Mailer
{
    public function __construct(private readonly string $file)
    {
    }

    public function send(string $subject, string $body): void
    {
        $line = json_encode(['subject' => $subject, 'body' => $body], JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write mail file {$this->file}");
        }
    }
}
