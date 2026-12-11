<?php
declare(strict_types=1);

final class EmailTemplate
{
    public static function render(
        string $heading,
        string $preheader,
        string $contentHtml,
        array $footer,
        string $logoUrl = ''
    ): string {
        $logo = '';
        if (filter_var($logoUrl, FILTER_VALIDATE_URL) !== false && strtolower((string)parse_url($logoUrl, PHP_URL_SCHEME)) === 'https') {
            $logo = '<img src="' . self::escape($logoUrl) . '" width="48" height="48" alt="Rice Mo’To logo" style="display:block;width:48px;height:48px;border:0;border-radius:8px;background-color:#FFFFFF;padding:4px;">';
        }

        return '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>'
            . self::escape($heading)
            . '</title></head><body style="margin:0;padding:0;background-color:#F8F6F1;font-family:Arial,Helvetica,sans-serif;color:#374151;">'
            . '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">'
            . self::escape($preheader)
            . '</div><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#F8F6F1" style="width:100%;background-color:#F8F6F1;"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;border-collapse:separate;border-spacing:0;border-radius:16px;overflow:hidden;">'
            . '<tr><td bgcolor="#2B2A27" style="padding:20px 24px;background-color:#2B2A27;"><table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr>'
            . ($logo !== '' ? '<td valign="middle" style="padding-right:12px;">' . $logo . '</td>' : '')
            . '<td valign="middle" style="font-family:Arial,Helvetica,sans-serif;font-size:22px;line-height:28px;font-weight:700;color:#FFFFFF;">Rice <span style="color:#F59E0B;">Mo’To</span></td>'
            . '</tr></table></td></tr><tr><td bgcolor="#FFFFFF" style="padding:32px 28px;background-color:#FFFFFF;">'
            . '<h1 style="margin:0 0 20px;font-family:Arial,Helvetica,sans-serif;font-size:26px;line-height:1.25;font-weight:700;color:#2B2A27;">'
            . self::escape($heading)
            . '</h1>'
            . $contentHtml
            . '</td></tr><tr><td bgcolor="#FFFFFF" style="padding:0 28px 28px;background-color:#FFFFFF;color:#6B7280;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.6;">'
            . '<p style="margin:0 0 4px;">' . self::escape((string)($footer['address'] ?? 'Manila, Philippines')) . '</p>'
            . '<p style="margin:0 0 4px;">' . self::escape((string)($footer['business_hours'] ?? 'Daily · 10:00 AM – 10:00 PM')) . '</p>'
            . '<p style="margin:0;">' . self::escape((string)($footer['contact_email'] ?? 'ricemoto.store@gmail.com')) . '</p>'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    public static function verificationContent(string $name, string $code): string
    {
        $safeName = self::escape(self::firstName($name));
        $safeCode = self::escape($code);

        return '<p style="margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Hi '
            . $safeName
            . ',</p><p style="margin:0 0 22px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Use this code to finish creating your Rice Mo’To account:</p>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center" bgcolor="#FFF7E0" style="padding:18px 12px;border:2px dashed #D97706;border-radius:12px;background-color:#FFF7E0;">'
            . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:34px;line-height:1.25;font-weight:700;letter-spacing:8px;color:#7C4A03;">'
            . $safeCode
            . '</div></td></tr></table><p style="margin:20px 0 8px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">This code expires in 15 minutes.</p>'
            . '<p style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Didn’t request this? You can safely ignore this email.</p>';
    }

    public static function passwordResetContent(string $name, string $code): string
    {
        $safeName = self::escape(self::firstName($name));
        $safeCode = self::escape($code);

        return '<p style="margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Hi '
            . $safeName
            . ',</p><p style="margin:0 0 22px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Use this code to reset your Rice Mo’To password:</p>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td align="center" bgcolor="#FFF7E0" style="padding:18px 12px;border:2px dashed #D97706;border-radius:12px;background-color:#FFF7E0;">'
            . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:34px;line-height:1.25;font-weight:700;letter-spacing:8px;color:#7C4A03;">'
            . $safeCode
            . '</div></td></tr></table><p style="margin:20px 0 8px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">This code expires in 15 minutes.</p>'
            . '<p style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">If you did not request a password reset, you can safely ignore this email.</p>';
    }

    public static function accountVerifiedContent(string $name, string $email, string $loginUrl): string
    {
        $safeName = self::escape(trim($name) !== '' ? trim($name) : 'there');
        $safeEmail = self::escape($email);
        $safeLoginUrl = self::escape($loginUrl);

        return '<p style="margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Hi '
            . $safeName
            . ',</p><p style="margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Good news! <strong>Your account in Rice Mo&#39;To has been verified.</strong></p>'
            . '<p style="margin:0 0 22px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Your email address (<strong>'
            . $safeEmail
            . '</strong>) is now active and verified, and you can sign in anytime to browse our menu, place orders, and track your deliveries.</p>'
            . '<p style="margin:0 0 22px;"><a href="'
            . $safeLoginUrl
            . '" style="display:inline-block;padding:13px 22px;border-radius:999px;background-color:#F59E0B;color:#2B2A27;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:700;text-decoration:none;">Sign In to Rice Mo’To</a></p>'
            . '<p style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">Thank you for choosing Rice Mo’To!<br>— Rice Mo’To Team (ricemoto.store@gmail.com)</p>';
    }

    private static function firstName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$parts) {
            return 'there';
        }
        if (in_array(strtolower(rtrim($parts[0], '.')), ['ma'], true) && isset($parts[1])) {
            return $parts[0] . ' ' . $parts[1];
        }
        return $parts[0];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
