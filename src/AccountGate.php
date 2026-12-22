<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class AccountGate
{
    public const TOKEN_TTL_SECONDS = 2700;

    public static function appUrl(): string
    {
        return rtrim(Env::get('APP_URL', 'https://www.salavipgsm.com'), '/');
    }

    public static function googleCallbackUrl(): string
    {
        $url = trim(Env::get('GOOGLE_CALLBACK_URL', 'https://www.salavipgsm.com/auth/google/callback'));
        return $url !== '' ? $url : 'https://www.salavipgsm.com/auth/google/callback';
    }

    public static function googleConfigured(): bool
    {
        return Env::get('GOOGLE_CLIENT_ID') !== '' && Env::get('GOOGLE_CLIENT_SECRET') !== '';
    }

    public static function emailConfigured(): bool
    {
        return Env::get('SMTP_HOST') !== ''
            && Env::get('MAIL_FROM') !== ''
            && Env::get('SMTP_USER') !== ''
            && Env::get('SMTP_PASS') !== '';
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function passwordOk(string $password): bool
    {
        return strlen($password) >= 8
            && preg_match('/[A-Za-z]/', $password) === 1
            && preg_match('/\d/', $password) === 1;
    }

    public static function clientIp(): string
    {
        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return $ip !== '' ? $ip : 'unknown';
    }

    public static function tooManyAttempts(string $action, int $limit, int $windowSeconds): bool
    {
        $stmt = Database::pdo()->prepare('SELECT hits, window_start FROM auth_throttle WHERE ip = ? AND action = ?');
        $stmt->execute([self::clientIp(), $action]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }
        $start = strtotime((string) $row['window_start']);
        if ($start === false || (time() - $start) > $windowSeconds) {
            return false;
        }
        return (int) $row['hits'] >= $limit;
    }

    public static function hitAttempt(string $action, int $windowSeconds): void
    {
        $ip = self::clientIp();
        $now = gmdate('c');
        $stmt = Database::pdo()->prepare('SELECT hits, window_start FROM auth_throttle WHERE ip = ? AND action = ?');
        $stmt->execute([$ip, $action]);
        $row = $stmt->fetch();
        $start = $row ? strtotime((string) $row['window_start']) : false;
        if (!$row || $start === false || (time() - $start) > $windowSeconds) {
            Database::pdo()->prepare(
                'INSERT INTO auth_throttle (ip, action, hits, window_start) VALUES (?, ?, 1, ?)
                 ON CONFLICT(ip, action) DO UPDATE SET hits = 1, window_start = excluded.window_start'
            )->execute([$ip, $action, $now]);
            return;
        }
        Database::pdo()->prepare('UPDATE auth_throttle SET hits = hits + 1 WHERE ip = ? AND action = ?')
            ->execute([$ip, $action]);
    }

    public static function whatsappConfirmUrl(string $name, string $email): string
    {
        $phone = preg_replace('/\D+/', '', Env::get('WHATSAPP_RENTAL', '31988122950')) ?: '31988122950';
        $text = 'Olá, cadastrei a conta ' . $name . ' / ' . $email . ' no painel Sala VIP GSM. Peço a liberação do login.';
        return 'https://wa.me/55' . $phone . '?text=' . rawurlencode($text);
    }

    public static function tokenExpiresAt(): string
    {
        return gmdate('c', time() + self::TOKEN_TTL_SECONDS);
    }

    public static function tokenExpired(string $expiresAt): bool
    {
        if ($expiresAt === '') {
            return true;
        }
        $expires = strtotime($expiresAt);
        return $expires === false || $expires < time();
    }

    public static function verifyUrl(string $token): string
    {
        return self::appUrl() . '/auth/verify?token=' . rawurlencode($token);
    }

    public static function sendActivation(string $email, string $name, string $url): bool
    {
        if (!self::emailConfigured()) {
            return false;
        }
        $from = Env::get('MAIL_FROM');
        $subject = 'Libere seu login na Sala VIP GSM';
        $body = "Olá, {$name}.\n\nClique no link para liberar o login da sua conta. Ele vale por 45 minutos e só pode ser usado uma vez:\n{$url}\n\nSe você não criou esta conta, ignore este e-mail.\n";
        return self::smtpSend($email, $from, $subject, $body);
    }

    public static function googleStartUrl(string $state): string
    {
        $query = http_build_query([
            'client_id' => Env::get('GOOGLE_CLIENT_ID'),
            'redirect_uri' => self::googleCallbackUrl(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . $query;
    }

    /** @return array{email:string,name:string,sub:string}|null */
    public static function googleProfile(string $code): ?array
    {
        $token = self::postForm('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => Env::get('GOOGLE_CLIENT_ID'),
            'client_secret' => Env::get('GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => self::googleCallbackUrl(),
            'grant_type' => 'authorization_code',
        ]);
        $access = is_array($token) ? (string) ($token['access_token'] ?? '') : '';
        if ($access === '') {
            return null;
        }
        $profile = self::getJson('https://openidconnect.googleapis.com/v1/userinfo', $access);
        if (!is_array($profile)) {
            return null;
        }
        if (array_key_exists('email_verified', $profile)) {
            $verified = $profile['email_verified'] === true || $profile['email_verified'] === 'true' || $profile['email_verified'] === 1 || $profile['email_verified'] === '1';
            if (!$verified) {
                return null;
            }
        }
        $email = WalletService::normalize((string) ($profile['email'] ?? ''));
        $sub = trim((string) ($profile['sub'] ?? ''));
        if ($email === '' || $sub === '') {
            return null;
        }
        $name = trim((string) ($profile['name'] ?? ''));
        if ($name === '') {
            $name = strstr($email, '@', true) ?: $email;
        }
        return ['email' => $email, 'name' => $name, 'sub' => $sub];
    }

    private static function smtpSend(string $to, string $from, string $subject, string $body): bool
    {
        $host = Env::get('SMTP_HOST');
        $port = (int) Env::get('SMTP_PORT', '587');
        if ($port <= 0) {
            $port = 587;
        }
        $secure = strtolower(Env::get('SMTP_SECURE', $port === 465 ? 'ssl' : 'tls'));
        $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $error, 20, STREAM_CLIENT_CONNECT);
        if (!is_resource($fp)) {
            return false;
        }
        stream_set_timeout($fp, 20);
        try {
            if (!self::smtpExpect($fp, [220])) {
                return false;
            }
            $hello = 'EHLO salavipgsm.com';
            fwrite($fp, $hello . "\r\n");
            if (!self::smtpExpect($fp, [250])) {
                return false;
            }
            if ($secure === 'tls') {
                fwrite($fp, "STARTTLS\r\n");
                if (!self::smtpExpect($fp, [220]) || !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return false;
                }
                fwrite($fp, $hello . "\r\n");
                if (!self::smtpExpect($fp, [250])) {
                    return false;
                }
            }
            fwrite($fp, "AUTH LOGIN\r\n");
            if (!self::smtpExpect($fp, [334])) {
                return false;
            }
            fwrite($fp, base64_encode(Env::get('SMTP_USER')) . "\r\n");
            if (!self::smtpExpect($fp, [334])) {
                return false;
            }
            fwrite($fp, base64_encode(Env::get('SMTP_PASS')) . "\r\n");
            if (!self::smtpExpect($fp, [235])) {
                return false;
            }
            $fromEmail = self::extractEmail($from);
            fwrite($fp, 'MAIL FROM:<' . $fromEmail . ">\r\n");
            if (!self::smtpExpect($fp, [250])) {
                return false;
            }
            fwrite($fp, 'RCPT TO:<' . $to . ">\r\n");
            if (!self::smtpExpect($fp, [250, 251])) {
                return false;
            }
            fwrite($fp, "DATA\r\n");
            if (!self::smtpExpect($fp, [354])) {
                return false;
            }
            $message = 'From: ' . $from . "\r\n"
                . 'To: <' . $to . ">\r\n"
                . 'Subject: ' . $subject . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "\r\n"
                . str_replace("\n.", "\n..", str_replace("\r\n", "\n", $body))
                . "\r\n.\r\n";
            fwrite($fp, $message);
            if (!self::smtpExpect($fp, [250])) {
                return false;
            }
            fwrite($fp, "QUIT\r\n");
            return true;
        } finally {
            fclose($fp);
        }
    }

    /** @param resource $fp */
    /** @param list<int> $codes */
    private static function smtpExpect($fp, array $codes): bool
    {
        $response = '';
        while (($line = fgets($fp, 512)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        return in_array($code, $codes, true);
    }

    private static function extractEmail(string $from): string
    {
        if (preg_match('/<([^>]+)>/', $from, $match)) {
            return trim($match[1]);
        }
        return trim($from);
    }

    /** @param array<string, string> $fields */
    private static function postForm(string $url, array $fields): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        return is_array($data) ? $data : null;
    }

    private static function getJson(string $url, string $accessToken): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $accessToken,
            ],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        return is_array($data) ? $data : null;
    }
}
