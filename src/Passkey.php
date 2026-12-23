<?php

declare(strict_types=1);

namespace SalaVipGsm;

use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;

final class Passkey
{
    public static function rpId(): string
    {
        $host = strtolower((string) (parse_url(AccountGate::appUrl(), PHP_URL_HOST) ?: 'www.salavipgsm.com'));
        if (str_starts_with($host, 'www.')) {
            return substr($host, 4);
        }
        return $host !== '' ? $host : 'salavipgsm.com';
    }

    public static function client(): WebAuthn
    {
        return new WebAuthn('Sala VIP GSM', self::rpId(), ['none', 'packed', 'apple', 'android-key', 'android-safetynet', 'tpm', 'fido-u2f'], true);
    }

    /** @return array<string, mixed> */
    public static function createOptions(array $user): array
    {
        $webauthn = self::client();
        $exclude = [];
        foreach (self::credentialsForUser((int) $user['id']) as $row) {
            $exclude[] = self::decode((string) $row['credential_id']);
        }
        $args = $webauthn->getCreateArgs(
            (string) $user['id'],
            (string) $user['email'],
            (string) ($user['name'] ?: $user['email']),
            60,
            false,
            'preferred',
            false,
            $exclude
        );
        $_SESSION['webauthn_challenge'] = $webauthn->getChallenge()->getBinaryString();
        $_SESSION['webauthn_mode'] = 'create';
        return json_decode(json_encode($args), true) ?: [];
    }

    /** @param array<string, mixed> $body */
    public static function storeCredential(array $user, array $body): void
    {
        $challenge = (string) ($_SESSION['webauthn_challenge'] ?? '');
        if ($challenge === '' || ($_SESSION['webauthn_mode'] ?? '') !== 'create') {
            throw new \RuntimeException('Pedido de biometria expirado. Tente de novo.');
        }
        $clientData = self::decode((string) ($body['clientDataJSON'] ?? ''));
        $attestation = self::decode((string) ($body['attestationObject'] ?? ''));
        if ($clientData === '' || $attestation === '') {
            throw new \RuntimeException('Não foi possível ler a biometria do aparelho.');
        }
        $data = self::client()->processCreate($clientData, $attestation, $challenge, false, true, false);
        $credentialId = self::encode($data->credentialId);
        $publicKey = (string) $data->credentialPublicKey;
        $signCount = (int) ($data->signatureCounter ?? 0);
        Database::pdo()->prepare(
            'INSERT INTO webauthn_credentials (user_id, credential_id, public_key, sign_count, created_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([(int) $user['id'], $credentialId, $publicKey, $signCount, gmdate('c')]);
        unset($_SESSION['webauthn_challenge'], $_SESSION['webauthn_mode']);
    }

    /** @return array<string, mixed> */
    public static function loginOptions(string $email = ''): array
    {
        $ids = [];
        if ($email !== '') {
            $user = self::userByEmail($email);
            if ($user) {
                foreach (self::credentialsForUser((int) $user['id']) as $row) {
                    $ids[] = self::decode((string) $row['credential_id']);
                }
            }
        }
        $webauthn = self::client();
        $args = $webauthn->getGetArgs($ids, 60, true, true, true, true, true, 'preferred');
        $_SESSION['webauthn_challenge'] = $webauthn->getChallenge()->getBinaryString();
        $_SESSION['webauthn_mode'] = 'get';
        return json_decode(json_encode($args), true) ?: [];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function login(array $body): array
    {
        $challenge = (string) ($_SESSION['webauthn_challenge'] ?? '');
        if ($challenge === '' || ($_SESSION['webauthn_mode'] ?? '') !== 'get') {
            throw new \RuntimeException('Pedido de biometria expirado. Tente de novo.');
        }
        $credentialId = self::normalizeId((string) ($body['id'] ?? ''));
        $stmt = Database::pdo()->prepare('SELECT * FROM webauthn_credentials WHERE credential_id = ?');
        $stmt->execute([$credentialId]);
        $cred = $stmt->fetch();
        if (!$cred) {
            throw new \RuntimeException('Biometria não cadastrada neste aparelho.');
        }
        $userStmt = Database::pdo()->prepare('SELECT * FROM users WHERE id = ?');
        $userStmt->execute([(int) $cred['user_id']]);
        $user = $userStmt->fetch();
        if (!$user || (int) ($user['verified'] ?? 0) !== 1) {
            throw new \RuntimeException('Login ainda não liberado.');
        }
        $clientData = self::decode((string) ($body['clientDataJSON'] ?? ''));
        $authData = self::decode((string) ($body['authenticatorData'] ?? ''));
        $signature = self::decode((string) ($body['signature'] ?? ''));
        self::client()->processGet(
            $clientData,
            $authData,
            $signature,
            (string) $cred['public_key'],
            $challenge,
            (int) $cred['sign_count'],
            false,
            true
        );
        Database::pdo()->prepare('UPDATE webauthn_credentials SET sign_count = sign_count + 1 WHERE id = ?')
            ->execute([(int) $cred['id']]);
        unset($_SESSION['webauthn_challenge'], $_SESSION['webauthn_mode']);
        return $user;
    }

    public static function hasCredential(int $userId): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM webauthn_credentials WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private static function credentialsForUser(int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM webauthn_credentials WHERE user_id = ?');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    private static function userByEmail(string $email): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([WalletService::normalize($email)]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private static function encode(mixed $value): string
    {
        if ($value instanceof ByteBuffer) {
            $value = $value->getBinaryString();
        }
        return rtrim(strtr(base64_encode((string) $value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $b64 = strtr($value, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($b64, true);
        return is_string($raw) ? $raw : '';
    }

    private static function normalizeId(string $value): string
    {
        return rtrim(strtr(trim($value), '+/', '-_'), '=');
    }
}
