<?php

declare(strict_types=1);

namespace UptimeMonitor;

use PHPMailer\PHPMailer\PHPMailer;

final class SmtpMailer implements Mailer
{
    /** @param array<string, mixed> $mail validated mail section of the config */
    public function __construct(private readonly array $mail)
    {
    }

    public function send(string $subject, string $body): void
    {
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $this->mail['smtp_host'];
        $m->Port = $this->mail['smtp_port'];
        $m->SMTPAuth = true;
        $m->Username = $this->mail['smtp_user'];
        $m->Password = $this->mail['smtp_pass'];
        $m->SMTPSecure = $this->mail['smtp_secure'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $m->Timeout = 15;
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->setFrom($this->mail['from']);
        $m->addAddress($this->mail['to']);
        $m->Subject = $subject;
        $m->Body = $body;
        $m->send();
    }
}
