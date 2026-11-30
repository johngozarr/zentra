<?php
declare(strict_types=1);

const ZOHO_ISSUER = 'https://accounts.zoho.com';
const ZOHO_CALLBACK = '/api/v1/auth/sso/zoho/callback';

function zohoEnabled(array $config): bool
{
    return !empty($config['zoho_client_id']) && !empty($config['zoho_client_secret']);
}

function startZoho(array $config): never
{
    if (!zohoEnabled($config)) {
        throw new DomainException('El acceso con Zoho aún no está configurado.');
    }
    $state = bin2hex(random_bytes(32));
    $verifier = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['zoho_attempt'] = compact('state', 'verifier', 'nonce') + ['time' => time()];
    redirect(ZOHO_ISSUER . '/oauth/v2/auth?' . http_build_query([
        'response_type' => 'code',
        'client_id' => $config['zoho_client_id'],
        'redirect_uri' => $config['base_url'] . ZOHO_CALLBACK,
        'scope' => 'email',
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]));
}

function zohoCallback(PDO $db, array $config, ?callable $request = null): never
{
    $attempt = $_SESSION['zoho_attempt'] ?? null;
    if (!zohoEnabled($config) || !$attempt || time() - $attempt['time'] > 600
        || !hash_equals($attempt['state'], input($_GET, 'state'))) {
        throw new DomainException('El intento de acceso con Zoho no es válido o venció.');
    }
    $code = input($_GET, 'code');
    if ($code === '') {
        throw new DomainException('Zoho no autorizó el inicio de sesión.');
    }
    $accountsServer = input($_GET, 'accounts-server');
    if ($accountsServer !== '' && $accountsServer !== ZOHO_ISSUER) {
        throw new DomainException('Esta cuenta Zoho pertenece a una región que Zentra aún no admite.');
    }
    $request ??= 'requestJson';

    unset($_SESSION['zoho_attempt']);
    $token = $request(ZOHO_ISSUER . '/oauth/v2/token', 'POST', [
        'client_id' => $config['zoho_client_id'],
        'client_secret' => $config['zoho_client_secret'],
        'grant_type' => 'authorization_code',
        'redirect_uri' => $config['base_url'] . ZOHO_CALLBACK,
        'code_verifier' => $attempt['verifier'],
        'code' => $code,
    ], form: true, providerName: 'Zoho');
    $keys = $request(ZOHO_ISSUER . '/oauth/v2/keys', providerName: 'Zoho');
    $claims = validateZohoToken($token['id_token'] ?? '', $keys['keys'] ?? [], $config['zoho_client_id'], $attempt['nonce']);
    $accessKey = bindZohoIdentity($db, strtolower($claims['email']), $claims['sub']);
    session_regenerate_id(true);
    $_SESSION = ['email' => strtolower($claims['email']), 'access_key' => $accessKey, 'provider' => 'zoho', 'issued_at' => time(), 'last_seen_at' => time()];
    redirect('/');
}

function zohoBase64(string $value): string
{
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    if ($decoded === false || $decoded === '') {
        throw new DomainException('Zoho devolvió un token o una clave inválida.');
    }
    return $decoded;
}

function zohoDer(int $tag, string $value): string
{
    $length = strlen($value);
    $encoded = ltrim(pack('N', $length), "\0");
    return chr($tag) . ($length < 128 ? chr($length) : chr(128 | strlen($encoded)) . $encoded) . $value;
}

function zohoRsaKey(array $key): string
{
    $integer = static function (string $value): string {
        $bytes = ltrim(zohoBase64($value), "\0");
        if ($bytes === '') {
            throw new DomainException('Clave RSA inválida.');
        }
        return zohoDer(2, (ord($bytes[0]) >= 128 ? "\0" : '') . $bytes);
    };
    $rsa = zohoDer(48, $integer($key['n'] ?? '') . $integer($key['e'] ?? ''));
    $rsaEncryption = hex2bin('300d06092a864886f70d0101010500');
    $spki = zohoDer(48, $rsaEncryption . zohoDer(3, "\0" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function validateZohoToken(string $jwt, array $keys, string $clientId, string $nonce): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new DomainException('Zoho no devolvió un token de identidad válido.');
    }
    [$encodedHeader, $encodedClaims, $signature] = $parts;
    $header = json_decode(zohoBase64($encodedHeader), true, flags: JSON_THROW_ON_ERROR);
    $claims = json_decode(zohoBase64($encodedClaims), true, flags: JSON_THROW_ON_ERROR);
    $kid = $header['kid'] ?? $header['key_id'] ?? null;
    $algorithm = match ($header['alg'] ?? null) {
        'RS256' => OPENSSL_ALGO_SHA256,
        'RS384' => OPENSSL_ALGO_SHA384,
        default => null,
    };
    $valid = false;
    foreach ($keys as $key) {
        if ($algorithm && is_string($kid) && ($key['kid'] ?? $key['key_id'] ?? null) === $kid
            && ($key['kty'] ?? '') === 'RSA' && ($key['use'] ?? 'sig') === 'sig'
            && ($key['alg'] ?? $header['alg']) === $header['alg']) {
            $valid = openssl_verify($encodedHeader . '.' . $encodedClaims, zohoBase64($signature), zohoRsaKey($key), $algorithm) === 1;
            break;
        }
    }
    if (!$valid || !in_array($claims['iss'] ?? '', [ZOHO_ISSUER, 'accounts.zoho.com'], true)
        || ($claims['aud'] ?? null) !== $clientId
        || ($claims['azp'] ?? $clientId) !== $clientId
        || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
        || (array_key_exists('nonce', $claims) && $claims['nonce'] !== $nonce)
        || ($claims['email_verified'] ?? false) !== true
        || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
        || !filter_var($claims['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('No se pudo verificar la identidad de Zoho.');
    }
    return $claims;
}

function bindZohoIdentity(PDO $db, string $email, string $subject): string
{
    $db->beginTransaction();
    try {
        $account = $db->prepare("SELECT access_key FROM users WHERE email = ? AND role = 'member' AND zoho_allowed = 1 FOR UPDATE");
        $account->execute([$email]);
        $accessKey = $account->fetchColumn();
        if ($accessKey === false) {
            throw new DomainException('Esta cuenta Zoho no está autorizada como miembro de Zentra.');
        }
        $identity = $db->prepare('SELECT subject FROM zoho_identities WHERE email = ?');
        $identity->execute([$email]);
        $bound = $identity->fetchColumn();
        if ($bound === false) {
            $db->prepare('INSERT INTO zoho_identities (subject, email) VALUES (?, ?)')->execute([$subject, $email]);
        } elseif (!hash_equals($bound, $subject)) {
            throw new DomainException('La cuenta Zoho no coincide con la identidad vinculada en Zentra.');
        }
        if ($accessKey === null) {
            $accessKey = bin2hex(random_bytes(32));
            $db->prepare('UPDATE users SET access_key = ? WHERE email = ?')->execute([$accessKey, $email]);
        }
        $db->commit();
        return $accessKey;
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}
