<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Support\Logger;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;
use Throwable;

/**
 * SMTP mail via PHPMailer. Configured from config/mail.php, which the admin
 * panel can override at runtime. When unconfigured, callers should degrade
 * gracefully (registration stays auto-verified, forgot-password stays quiet).
 */
final class Mailer
{
    public static function configured(): bool
    {
        return (string) Config::get('mail.host', '') !== ''
            && (string) Config::get('mail.from_address', '') !== '';
    }

    public static function sendPasswordReset(string $to, string $name, string $link, int $ttlMinutes): void
    {
        self::send($to, $name, 'Reset your password', self::wrap(
            'Reset your password',
            "<p>Hi " . self::e($name) . ",</p>
             <p>Someone asked to reset the password for this account. If that was you, click below —
             the link works for {$ttlMinutes} minutes.</p>"
            . self::button('Choose a new password', $link)
            . "<p style=\"color:#8591a7;font-size:13px\">If this wasn't you, you can safely ignore this email;
             your password has not changed.</p>",
        ));
    }

    public static function sendVerification(string $to, string $name, string $link, int $ttlMinutes): void
    {
        self::send($to, $name, 'Verify your email address', self::wrap(
            'Welcome to ' . self::appName(),
            "<p>Hi " . self::e($name) . ",</p>
             <p>Confirm this email address to activate your account. The link works for "
            . round($ttlMinutes / 60) . " hours.</p>"
            . self::button('Verify my email', $link),
        ));
    }

    public static function sendTest(string $to): void
    {
        self::send($to, '', self::appName() . ' test email', self::wrap(
            'It works 🎉',
            '<p>This is a test email from your ' . self::e(self::appName()) . ' installation.
             SMTP is configured correctly.</p>',
        ));
    }

    /** @throws RuntimeException with a human-readable SMTP error */
    public static function send(string $to, string $name, string $subject, string $html): void
    {
        if (! self::configured()) {
            throw new RuntimeException('Mail is not configured. Set SMTP details in Admin → Settings.');
        }

        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host       = (string) Config::get('mail.host');
            $mail->Port       = (int) Config::get('mail.port', 587);
            $mail->Timeout    = 15;
            $mail->CharSet    = PHPMailer::CHARSET_UTF8;

            $username = (string) Config::get('mail.username', '');

            if ($username !== '') {
                $mail->SMTPAuth = true;
                $mail->Username = $username;
                $mail->Password = (string) Config::get('mail.password', '');
            }

            $mail->SMTPSecure = match ((string) Config::get('mail.encryption', 'tls')) {
                'ssl'   => PHPMailer::ENCRYPTION_SMTPS,
                'tls'   => PHPMailer::ENCRYPTION_STARTTLS,
                default => '',
            };

            $mail->setFrom((string) Config::get('mail.from_address'), (string) Config::get('mail.from_name', ''));
            $mail->addAddress($to, $name);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->AltBody = strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', "\n", $html) ?? $html);

            $mail->send();
        } catch (Throwable $e) {
            Logger::error('Mail send failed', ['to' => $to, 'subject' => $subject, 'error' => $e->getMessage()]);

            throw new RuntimeException('Could not send email: ' . $e->getMessage(), 0, $e);
        }
    }

    // ------------------------------------------------------------ template

    private static function appName(): string
    {
        return (string) Config::get('app.name', 'Photos.mv');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private static function button(string $label, string $url): string
    {
        return '<p style="margin:28px 0">
            <a href="' . self::e($url) . '"
               style="background:#17809d;border-radius:10px;color:#fff;display:inline-block;
                      font-weight:600;padding:12px 22px;text-decoration:none">'
            . self::e($label) . '</a></p>
            <p style="color:#8591a7;font-size:12px;word-break:break-all">Or paste this link: ' . self::e($url) . '</p>';
    }

    private static function wrap(string $heading, string $body): string
    {
        return '<!doctype html><html><body style="background:#f6f7f9;margin:0;padding:32px 16px;
                font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#23272f">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
              <tr><td align="center">
                <table role="presentation" width="520" cellpadding="0" cellspacing="0"
                       style="background:#fff;border-radius:16px;box-shadow:0 4px 24px rgba(22,24,29,.08);max-width:100%">
                  <tr><td style="padding:36px 40px">
                    <p style="font-size:22px;margin:0 0 4px">📷 <strong>' . self::e(self::appName()) . '</strong></p>
                    <h1 style="font-size:19px;margin:20px 0 12px">' . self::e($heading) . '</h1>
                    <div style="font-size:15px;line-height:1.6">' . $body . '</div>
                  </td></tr>
                </table>
                <p style="color:#b0b8c7;font-size:12px;margin-top:16px">' . self::e(self::appName()) . '</p>
              </td></tr>
            </table></body></html>';
    }
}
