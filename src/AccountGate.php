<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class AccountGate
{
    public static function appUrl(): string
    {
        return rtrim(Env::get('APP_URL', 'https://www.salavipgsm.com'), '/');
    }

    public static function googleConfigured(): bool
    {
        return Env::get('GOOGLE_CLIENT_ID') !== '' && Env::get('GOOGLE_CLIENT_SECRET') !== '';
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    public static function verifyUrl(string $token): string
    {
        return self::appUrl() . '/auth/verify?token=' . rawurlencode($token);
    }

    public static function sendActivation(string $email, string $name, string $url): bool
    {
        $from = Env::get('MAIL_FROM', 'Sala VIP GSM <noreply@salavipgsm.com>');
        $subject = 'Libere seu login na Sala VIP GSM';
        $body = "Olá, {$name}.\n\nClique no link para liberar o login da sua conta:\n{$url}\n\nSe você não criou esta conta, ignore este e-mail.\n";
        $headers = [
            'From: ' . $from,
            'Content-Type: text/plain; charset=UTF-8',
        ];
        return @mail($email, $subject, $body, implode("\r\n", $headers));
    }

    public static function googleStartUrl(string $state): string
    {
        $query = http_build_query([
            'client_id' => Env::get('GOOGLE_CLIENT_ID'),
            'redirect_uri' => self::appUrl() . '/auth/google/callback',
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
            'redirect_uri' => self::appUrl() . '/auth/google/callback',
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
        $email = WalletService::normalize((string) ($profile['email'] ?? ''));
        $verified = ($profile['email_verified'] ?? false) === true || ($profile['email_verified'] ?? '') === 'true';
        $sub = trim((string) ($profile['sub'] ?? ''));
        if ($email === '' || !$verified || $sub === '') {
            return null;
        }
        $name = trim((string) ($profile['name'] ?? ''));
        if ($name === '') {
            $name = strstr($email, '@', true) ?: $email;
        }
        return ['email' => $email, 'name' => $name, 'sub' => $sub];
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
