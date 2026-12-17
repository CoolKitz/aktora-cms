<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Forms;

use Aktora\Notify\Email;
use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends notifications: plain text, or an Email (HTML with its plain-text twin, multipart/alternative). Uses SMTP
 * when configured (recommended: most hosts reject or spam-flag mail()), otherwise PHP's mail().
 */
final class Mailer
{
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /** @var callable(string $to, string $subject, string $body, string $headers): bool */
    private $transport;
    private string $lastError = '';
    private int $timeout = 15;

    /**
     * @param null|callable(string, string, string, string): bool $transport mail() replacement (tests)
     * @param array{host:string, port:int, encryption:string, username:string, password:string}|null $smtp
     * @param string $logoUrl the small Aktora mark in HTML emails (an https address on the site, or empty)
     */
    public function __construct(
        private string $fromAddress,
        private string $fromName,
        ?callable $transport = null,
        private ?array $smtp = null,
        private string $logoUrl = '',
    ) {
        $this->transport = $transport ?? static fn(string $to, string $subject, string $body, string $headers): bool => mail($to, $subject, $body, $headers);
    }

    /** Same mailer with a shorter SMTP timeout, for background notifications that must not hold the request. */
    public function withTimeout(int $seconds): self
    {
        $clone = clone $this;
        $clone->timeout = max(1, $seconds);
        return $clone;
    }

    public function usesSmtp(): bool
    {
        return $this->smtp !== null;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    /**
     * @param list<string> $recipients
     * @param list<array{name: string, mime: string, data: string}> $attachments files to attach (e.g. the monthly statistics)
     */
    public function send(array $recipients, string $subject, string|Email $body, ?string $replyTo = null, array $attachments = []): bool
    {
        $this->lastError = '';
        $recipients = array_values(array_filter($recipients, fn($r) => filter_var($r, FILTER_VALIDATE_EMAIL) !== false));
        if ($recipients === []) {
            $this->lastError = 'Nessun destinatario valido.';
            return false;
        }
        if (filter_var($this->fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            $this->lastError = 'Indirizzo mittente non valido: impostalo in Impostazioni.';
            return false;
        }
        if ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
            $replyTo = null;
        }
        $html = null;
        if ($body instanceof Email) {
            $html = $body->html(self::headerSafe($this->fromName), $this->logoUrl);
            $body = $body->text();
        }
        return $this->smtp !== null
            ? $this->sendSmtp($recipients, $subject, $body, $replyTo, $attachments, $html)
            : $this->sendMail($recipients, $subject, $body, $replyTo, $attachments, $html);
    }

    /**
     * @param list<string> $recipients
     * @param list<array{name: string, mime: string, data: string}> $attachments
     */
    private function sendMail(array $recipients, string $subject, string $body, ?string $replyTo, array $attachments = [], ?string $html = null): bool
    {
        // Encoded words of at most 75 characters, folded on several lines (RFC 2047): a long subject never makes a
        // header line longer than the 998 characters a mail server accepts.
        $encodedSubject = mb_encode_mimeheader(self::headerSafe($subject), 'UTF-8', 'B', "\r\n");
        $fromName = mb_encode_mimeheader(self::headerSafe($this->fromName), 'UTF-8', 'B', "\r\n");
        $headers = "From: $fromName <{$this->fromAddress}>\r\n";
        if ($replyTo !== null) {
            $headers .= "Reply-To: $replyTo\r\n";
        }
        // The text part, alone or with its HTML twin (base64, so long lines and any character travel safely).
        // A line over 998 bytes (a long message from a form) may be refused or cut by a mail server: then the text
        // goes as quoted-printable, which keeps every line short; otherwise as it is.
        $long = preg_match('/^[^\n]{999,}/m', $body) === 1;
        $encoding = $long ? 'quoted-printable' : '8bit';
        if ($long) {
            $body = quoted_printable_encode(str_replace(["\r\n", "\r"], "\n", $body));
        }
        $textPart = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: $encoding\r\n\r\n" . $body . "\r\n";
        if ($html !== null) {
            $alt = 'aktora-alt-' . bin2hex(random_bytes(12));
            $textPart = "Content-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n--$alt\r\n" . $textPart
                . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$alt--\r\n";
        }
        if ($attachments === [] && $html === null) {
            $headers .= "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: $encoding\r\nX-Mailer: Aktora\r\n";
        } elseif ($attachments === []) {
            [$head, $rest] = explode("\r\n\r\n", $textPart, 2);
            $headers .= "MIME-Version: 1.0\r\n" . $head . "\r\nX-Mailer: Aktora\r\n";
            $body = $rest;
        } else {
            $boundary = 'aktora-' . bin2hex(random_bytes(12));
            $headers .= "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$boundary\"\r\nX-Mailer: Aktora\r\n";
            $parts = "--$boundary\r\n" . $textPart;
            foreach ($attachments as $a) {
                $name = self::fileName($a['name']);
                $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#D', $a['mime']) === 1 ? $a['mime'] : 'application/octet-stream';
                $parts .= "--$boundary\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n"
                    . chunk_split(base64_encode($a['data'])) . "\r\n";
            }
            $body = $parts . "--$boundary--\r\n";
        }
        $ok = ($this->transport)(implode(', ', $recipients), $encodedSubject, $body, $headers);
        if (!$ok) {
            $this->lastError = 'La funzione mail() del server ha rifiutato il messaggio: configura un server SMTP.';
        }
        return $ok;
    }

    /**
     * @param list<string> $recipients
     * @param list<array{name: string, mime: string, data: string}> $attachments
     */
    private function sendSmtp(array $recipients, string $subject, string $body, ?string $replyTo, array $attachments = [], ?string $html = null): bool
    {
        $cfg = $this->smtp ?? [];
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $cfg['host'];
            $mail->Port = $cfg['port'];
            $mail->Timeout = $this->timeout;
            // Timeout only covers connecting: replies are awaited up to Timelimit (300 s by default), so a
            // server that accepts and stays silent would otherwise hold the request for minutes.
            $mail->getSMTPInstance()->Timelimit = $this->timeout;
            $mail->SMTPDebug = 0;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
            $mail->XMailer = \Aktora\Core\Brand::NAME;
            if ($cfg['username'] !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $cfg['username'];
                $mail->Password = $cfg['password'];
            }
            if ($cfg['encryption'] === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($cfg['encryption'] === 'tls') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }
            $mail->setFrom($this->fromAddress, self::headerSafe($this->fromName));
            foreach ($recipients as $r) {
                $mail->addAddress($r);
            }
            if ($replyTo !== null) {
                $mail->addReplyTo($replyTo);
            }
            $mail->Subject = self::headerSafe($subject);
            if ($html !== null) {
                $mail->isHTML(true);
                $mail->Body = $html;
                $mail->AltBody = $body;
            } else {
                $mail->isHTML(false);
                $mail->Body = $body;
            }
            foreach ($attachments as $a) {
                $mail->addStringAttachment($a['data'], self::fileName($a['name']), PHPMailer::ENCODING_BASE64, $a['mime']);
            }
            return $mail->send();
        } catch (MailerException $e) {
            // ErrorInfo never contains the password; it is safe to show to the administrator.
            $this->lastError = $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
            return false;
        }
    }

    /** A file name safe in a MIME header: letters, digits, dot, dash and underscore. */
    private static function fileName(string $v): string
    {
        $v = (string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $v);
        return trim($v, '.-') !== '' ? mb_substr($v, 0, 100) : 'allegato';
    }

    private static function headerSafe(string $v): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $v));
    }
}
