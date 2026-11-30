<?php
declare(strict_types=1);

require_once __DIR__ . '/audit.php';

final class RemoteError extends RuntimeException
{
}

final class GoogleReconnectRequired extends DomainException
{
}

function logRequestFailure(Throwable $failure, string $requestId, string $operation, string $provider): void
{
    if ($failure instanceof PDOException) {
        $provider = 'mariadb';
    }
    $code = $failure->getCode();
    error_log(json_encode([
        'provider' => $provider,
        'operation' => $operation,
        'error_code' => $code ?: get_class($failure),
        'request_id' => $requestId,
    ], JSON_THROW_ON_ERROR));
}

function requestJson(string $url, string $method = 'GET', array|object|null $body = null, array $headers = [], bool $form = false, int $timeoutMs = 12000, string $providerName = 'Google'): array
{
    $handle = curl_init($url);
    $headers[] = 'Accept: application/json';
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => min(4000, $timeoutMs),
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_PROTOCOLS_STR => 'HTTPS',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
        $options[CURLOPT_POSTFIELDS] = $form ? http_build_query($body) : json_encode($body, JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($handle, $options);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if ($response === false || $status < 200 || $status >= 300) {
        throw new RemoteError($providerName . ' no pudo completar la operación. Inténtalo de nuevo.', $status ?: curl_errno($handle));
    }
    return $response === '' ? [] : json_decode($response, true, 512, JSON_THROW_ON_ERROR);
}

function googleToken(array $parameters, array $config): array
{
    return requestJson('https://oauth2.googleapis.com/token', 'POST', $parameters + [
        'client_id' => $config['google_client_id'],
        'client_secret' => $config['google_client_secret'],
    ], form: true);
}

function googleIdentity(array $token, string $clientId, string $nonce): array
{
    // The ID token comes directly from Google's token endpoint over verified TLS.
    $segments = explode('.', $token['id_token'] ?? '');
    $payload = count($segments) === 3 ? base64_decode(strtr($segments[1], '-_', '+/'), true) : false;
    $claims = $payload === false ? null : json_decode($payload, true);
    if (!in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
        || ($claims['aud'] ?? '') !== $clientId || ($claims['nonce'] ?? '') !== $nonce
        || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
        || empty($claims['sub']) || empty($token['access_token'])) {
        throw new DomainException('No se pudo validar la identidad emitida por Google.');
    }
    $identity = requestJson('https://openidconnect.googleapis.com/v1/userinfo', headers: [
        'Authorization: Bearer ' . $token['access_token'],
    ]);
    if (($identity['email_verified'] ?? false) !== true || ($identity['sub'] ?? '') !== $claims['sub']
        || !filter_var($identity['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Google no devolvió una identidad verificada.');
    }
    return $identity;
}

function calendarApi(string $accessToken, string $path, string $method = 'GET', ?array $body = null, int $timeoutMs = 12000, ?string $ifMatch = null): array
{
    $headers = ['Authorization: Bearer ' . $accessToken];
    if ($ifMatch !== null) {
        $headers[] = 'If-Match: ' . $ifMatch;
    }
    return requestJson('https://www.googleapis.com/calendar/v3/' . $path, $method, $body, $headers, timeoutMs: $timeoutMs);
}

/** Validate the conference capability reported by the central calendar. */
function requireMeetCompatibleCalendar(array $calendar): void
{
    if (!in_array('hangoutsMeet', $calendar['conferenceProperties']['allowedConferenceSolutionTypes'] ?? [], true)) {
        throw new GoogleReconnectRequired('El calendario central no anunció compatibilidad con Google Meet.');
    }
}

function tokenKey(array $config): string
{
    $key = base64_decode($config['token_key'], true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Configura una clave de cifrado válida.');
    }
    return $key;
}

function encryptGoogleToken(string $token, string $key): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($token, $nonce, $key));
}

function decryptGoogleToken(string $token, string $key): string
{
    $binary = base64_decode($token, true);
    if ($binary !== false && strlen($binary) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        $plaintext = sodium_crypto_secretbox_open(
            substr($binary, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($binary, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );
        if ($plaintext !== false) {
            return $plaintext;
        }
    }
    throw new GoogleReconnectRequired('La cuenta central requiere reconexión.');
}

function calendarAccess(PDO $db, array $config): ?string
{
    $sql = 'SELECT encrypted_token, encrypted_access_token, access_expires_at, permission_version
        FROM calendar_connection WHERE id = 1';
    $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    if ((int) $row['permission_version'] !== 1) {
        throw new GoogleReconnectRequired('Reconecta la cuenta central para aplicar los permisos reducidos.');
    }
    $key = tokenKey($config);
    if ($row['encrypted_access_token'] && (int) $row['access_expires_at'] > time() + 90) {
        return decryptGoogleToken($row['encrypted_access_token'], $key);
    }

    $db->beginTransaction();
    try {
        $row = $db->query($sql . ' FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['permission_version'] !== 1) {
            throw new GoogleReconnectRequired('La cuenta central requiere reconexión.');
        }
        if ($row['encrypted_access_token'] && (int) $row['access_expires_at'] > time() + 90) {
            $access = decryptGoogleToken($row['encrypted_access_token'], $key);
        } else {
            $refresh = decryptGoogleToken($row['encrypted_token'], $key);
            try {
                $token = googleToken(['grant_type' => 'refresh_token', 'refresh_token' => $refresh], $config);
            } catch (RemoteError $error) {
                if (in_array($error->getCode(), [400, 401], true)) {
                    throw new GoogleReconnectRequired('Google rechazó la credencial. Reconecta la cuenta central.', 0, $error);
                }
                throw $error;
            }
            $access = $token['access_token'];
            $storedRefresh = isset($token['refresh_token']) ? encryptGoogleToken($token['refresh_token'], $key) : $row['encrypted_token'];
            $db->prepare('UPDATE calendar_connection SET encrypted_token = ?, encrypted_access_token = ?, access_expires_at = ? WHERE id = 1')
                ->execute([$storedRefresh, encryptGoogleToken($access, $key), time() + (int) $token['expires_in']]);
        }
        $db->commit();
        return $access;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function localDate(string $input, DateTimeZone $timezone): DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input, $timezone);
    if (!$date || $date->format('Y-m-d\TH:i') !== $input) {
        throw new DomainException('Ingresa una fecha y hora válidas.');
    }
    return $date;
}

function meetUrl(array $event): ?string
{
    $url = $event['hangoutLink'] ?? '';
    return preg_match('~\Ahttps://meet\.google\.com/[a-z0-9-]+\z~i', $url) ? $url : null;
}


function createMeetLink(string $accessToken): string
{
    try {
        $space = requestJson('https://meet.googleapis.com/v2/spaces', 'POST', (object) [], [
            'Authorization: Bearer ' . $accessToken,
        ]);
    } catch (RemoteError $exception) {
        if ($exception->getCode() === 403) {
            throw new RemoteError('Google no autorizó crear la sala. Pide al administrador que revise la API de Meet y reconecte la cuenta central.', 403, $exception);
        }
        throw $exception;
    }
    return meetUrl(['hangoutLink' => $space['meetingUri'] ?? ''])
        ?? throw new DomainException('Google no devolvió un enlace de Meet válido.');
}
