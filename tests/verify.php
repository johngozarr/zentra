<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $fixture = getenv('ZENTRA_HTTP_FIXTURE');
    if (!$fixture || realpath($_SERVER['DOCUMENT_ROOT']) !== $fixture . '/public') {
        http_response_code(500);
        exit;
    }
    $meetingCalendar = static function (string $access, string $path, string $method = 'GET', ?array $body = null, int $timeoutMs = 12000, ?string $ifMatch = null) use ($fixture): array {
        if ($access !== 'fixture-token') {
            throw new RuntimeException('Credencial inesperada para el simulador');
        }
        if (is_file($fixture . '/calendar-unavailable')) {
            throw new RemoteError('Calendar simulado no disponible', 503);
        }
        $route = parse_url($path, PHP_URL_PATH);
        if ($route === 'calendars/primary') {
            return ['conferenceProperties' => ['allowedConferenceSolutionTypes' =>
                is_file($fixture . '/calendar-no-meet') ? [] : ['hangoutsMeet']]];
        }
        $root = 'calendars/primary/events';
        if ($route === $root && is_file($fixture . '/calendar-list-unavailable')) {
            throw new RemoteError('Listado simulado no disponible', 503);
        }
        $eventsFile = $fixture . '/events.json';
        $events = json_decode(file_get_contents($eventsFile), true, flags: JSON_THROW_ON_ERROR);
        if ($route === $root && $method === 'GET') {
            return ['items' => array_values($events)];
        }
        if ($route === $root && $method === 'POST') {
            $id = $body['id'];
            if (isset($events[$id])) {
                throw new RemoteError('Evento existente', 409);
            }
            $events[$id] = $body + [
                'etag' => '"fixture-original"',
                'hangoutLink' => 'https://meet.google.com/abc-defg-hij',
                'htmlLink' => 'https://www.google.com/calendar/event?eid=fixture',
            ];
            file_put_contents($eventsFile, json_encode($events, JSON_THROW_ON_ERROR));
            return $events[$id];
        }
        $id = basename($route);
        if (!isset($events[$id])) {
            throw new RemoteError('Evento no encontrado', 404);
        }
        if ($method === 'GET') {
            return $events[$id];
        }
        if ($method === 'PATCH') {
            if ($ifMatch !== ($events[$id]['etag'] ?? null) || $ifMatch === null || is_file($fixture . '/etag-conflict')) {
                throw new RemoteError('Versión anterior', 412);
            }
            $body['etag'] = '"' . bin2hex(random_bytes(8)) . '"';
            $events[$id] = array_replace($events[$id], $body);
        } elseif ($method === 'DELETE') {
            unset($events[$id]);
        } else {
            throw new RuntimeException('Método inesperado en el simulador');
        }
        file_put_contents($eventsFile, json_encode($events, JSON_THROW_ON_ERROR));
        return $events[$id] ?? [];
    };
    $zohoRequest = static function (string $url, string $method, array $body, bool $form, string $providerName): never {
        if ($url !== ZOHO_ISSUER . '/oauth/v2/token' || $method !== 'POST' || ($body['code'] ?? '') !== 'fixture'
            || !$form || $providerName !== 'Zoho') {
            throw new LogicException('Intercambio Zoho inesperado');
        }
        throw new RemoteError('Zoho simulado no disponible', 503);
    };
    require $fixture . '/public/index.php';
    return;
}

require __DIR__ . '/../app/services.php';
require __DIR__ . '/../app/actions.php';
require __DIR__ . '/../app/operations.php';
require __DIR__ . '/../app/meetings.php';
require __DIR__ . '/../app/zoho.php';
require __DIR__ . '/../app/meeting-presenter.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$memberPermissions = ['guestsCanModify' => false, 'guestsCanInviteOthers' => false];
check(calendarGuestPermissions('member', []) === $memberPermissions, 'Miembro sin opciones de invitados');
$guestFields = ['guest_modify' => '1', 'guest_invite' => '1', 'guest_see' => '1'];
check(calendarGuestPermissions('member', $guestFields) === $memberPermissions, 'Miembro con campos de delegación sin marcador');
$guestFields['guest_options'] = '1';
check(calendarGuestPermissions('member', $guestFields) === $memberPermissions + ['guestsCanSeeOtherGuests' => true],
    'Miembro con campos de delegación en el POST');
check(calendarGuestPermissions('admin', $guestFields) === [
    'guestsCanModify' => true, 'guestsCanInviteOthers' => true, 'guestsCanSeeOtherGuests' => true,
], 'Administración conserva los permisos elegidos');

$clock = 1_000_000;
check(!sessionExpired(['issued_at' => $clock, 'last_seen_at' => $clock], $clock + 1799), 'Sesión activa');
check(sessionExpired(['issued_at' => $clock, 'last_seen_at' => $clock], $clock + 1800), 'Vencimiento por inactividad');
check(sessionExpired(['issued_at' => $clock, 'last_seen_at' => $clock + 28799], $clock + 28800), 'Vencimiento absoluto');
check(sessionExpired([], $clock), 'Las sesiones anteriores requieren nuevo acceso');
check(meetingConfirmation([])['state'] === 'unknown', 'Confirmación con Google inaccesible');
check(meetingConfirmation(['hangoutLink' => 'https://meet.google.com/abc-defg-hij'])['state'] === 'ready', 'Enlace válido');
check(meetingConfirmation(['extendedProperties' => ['private' => ['zentra_meet' => 'off']]])['state'] === 'off', 'Evento sin Meet');
check(!canManage(['extendedProperties' => ['private' => ['zentra_owner' => 'other@example.test']]], ['role' => 'member', 'email' => 'user@example.test']), 'Visibilidad por miembro');
$legacyOwner = ['zentra_owner' => 'user@example.test'];
$legacy = ['extendedProperties' => ['private' => $legacyOwner]];
$owned = ['extendedProperties' => ['private' => $legacyOwner + ['zentra_owner_id' => 'fixture-original']]];
$owner = ['role' => 'member', 'email' => 'user@example.test', 'user_id' => 'fixture-original'];
$replacement = array_replace($owner, ['user_id' => 'fixture-replacement']);
check(canManage($owned, $owner), 'Propietario inmutable conserva acceso');
check(!canManage($owned, $replacement), 'Cuenta nueva con el mismo correo no hereda reuniones');
check(!canManage($legacy, $owner), 'Histórico disponible solo en Administración');
check(canManage($legacy, ['role' => 'admin']), 'Administración conserva los históricos de Zentra');
check(!canManage([], ['role' => 'admin']), 'Se excluyen los eventos ajenos a Zentra');
echo "Pruebas de sesión, permisos y confirmación completadas.\n";

const FIXTURE_ADMIN_EMAIL = 'admin-owner@example.test';
$authConfig = ['admin_email' => FIXTURE_ADMIN_EMAIL, 'calendar_email' => 'calendar@example.test'];
$admin = ['role' => 'admin', 'email' => FIXTURE_ADMIN_EMAIL, 'zoho_allowed' => 1];
$member = ['role' => 'member', 'email' => 'member@example.test', 'zoho_allowed' => 1];
check(loginProviderMatches($admin, 'google', $authConfig) && !loginProviderMatches($admin, 'zoho', $authConfig), 'Administrador solo con Gmail');
check(loginProviderMatches($member, 'zoho', $authConfig) && !loginProviderMatches($member, 'google', $authConfig), 'Miembro solo con Zoho');
check(!loginProviderMatches(['role' => 'admin', 'email' => 'other@example.test'], 'google', $authConfig), 'Otro Gmail no puede acceder como administrador');
check(!loginProviderMatches($member, '', $authConfig), 'Sesión anterior sin proveedor se invalida');
check(!loginProviderMatches(['role' => 'admin', 'email' => 'admin@example.test'], 'google', $authConfig), 'Administración exige Gmail');

check(loginProviderMatches($admin, 'google', ['calendar_email' => FIXTURE_ADMIN_EMAIL]), 'Configuración anterior conserva el administrador cuando coincide con Calendar');
check(!loginProviderMatches(['role' => 'admin', 'email' => 'calendar@example.test'], 'google', $authConfig),
    'La cuenta de Calendar no sustituye al administrador explícito');
check(!loginProviderMatches($admin, 'google', []), 'Administración denegada sin identidad configurada');

$unusedDb = new class extends PDO {
    public function __construct() {}
};
$zohoConfig = ['zoho_client_id' => 'fixture', 'zoho_client_secret' => 'fixture'];
$attempt = ['state' => 'expected', 'time' => time()];
foreach ([
    [['state' => 'wrong'], $attempt, 'El intento de acceso con Zoho no es válido o venció.'],
    [['state' => 'expected'], ['state' => 'expected', 'time' => time() - 601], 'El intento de acceso con Zoho no es válido o venció.'],
    [['state' => 'expected'], $attempt, 'Zoho no autorizó el inicio de sesión.'],
] as [$callbackQuery, $savedAttempt, $expectedError]) {
    $_SESSION['zoho_attempt'] = $savedAttempt;
    $_GET = $callbackQuery;
    try {
        zohoCallback($unusedDb, $zohoConfig);
        throw new RuntimeException('El callback debía detenerse antes del intercambio remoto');
    } catch (DomainException $exception) {
        check($exception->getMessage() === $expectedError, 'Error esperado del callback de Zoho');
        check($_SESSION['zoho_attempt'] === $savedAttempt, 'El callback inválido conserva el intento');
    }
}
unset($_SESSION['zoho_attempt']);
$_GET = [];

$private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$details = openssl_pkey_get_details($private)['rsa'];
$b64url = static fn(string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
$jwtHeader = $b64url(json_encode(['kid' => 'test-key', 'alg' => 'RS256'], JSON_THROW_ON_ERROR));
$jwtClaims = $b64url(json_encode([
    'iss' => ZOHO_ISSUER, 'aud' => 'test-client', 'exp' => time() + 60,
    'email_verified' => true, 'email' => 'zoho@example.test', 'sub' => 'test-zoho-sub',
], JSON_THROW_ON_ERROR));
$unsigned = $jwtHeader . '.' . $jwtClaims;
check(openssl_sign($unsigned, $signature, $private, OPENSSL_ALGO_SHA256), 'Firma de prueba Zoho');
$jwk = ['kid' => 'test-key', 'kty' => 'RSA', 'n' => $b64url($details['n']), 'e' => $b64url($details['e'])];
check(validateZohoToken($unsigned . '.' . $b64url($signature), [$jwk], 'test-client', 'test-nonce')['sub'] === 'test-zoho-sub',
    'Firma OIDC Zoho verificada');

$dsn = getenv('ZENTRA_TEST_DSN');
if (!$dsn) {
    echo "Pruebas MariaDB omitidas. Define ZENTRA_TEST_DSN para una base desechable.\n";
    exit;
}

$db = new PDO($dsn, getenv('ZENTRA_TEST_DB_USER') ?: '', getenv('ZENTRA_TEST_DB_PASSWORD') ?: '');
check($db->query('SHOW TABLES')->fetchColumn() === false, 'Las pruebas requieren una base vacía y desechable');
$db->exec(file_get_contents(__DIR__ . '/../schema.sql'));
$db->exec(file_get_contents(__DIR__ . '/../migrations/003-operational-controls.sql'));
$db->exec(file_get_contents(__DIR__ . '/../migrations/007-activity-audit.sql'));
$auditUser = ['user_id' => '11111111-1111-4111-8111-111111111111', 'email' => 'qa-audit@example.test'];
foreach ([403 => 'failed', 503 => 'uncertain'] as $remoteCode => $expectedOutcome) {
    try {
        auditedCalendarChange($db, $auditUser, 'meeting_updated', 'test-remote-' . $remoteCode, 'Prueba sintética', [],
            static function () use ($remoteCode): void { throw new RemoteError('Fallo simulado', $remoteCode); });
        throw new RuntimeException('Se ignoró el fallo remoto');
    } catch (RemoteError) {}
    $auditRead = $db->prepare('SELECT outcome FROM activity_audit WHERE resource_id = ?');
    $auditRead->execute(['test-remote-' . $remoteCode]);
    check($auditRead->fetchColumn() === $expectedOutcome, 'Auditoría distingue fallo confirmado y resultado incierto: ' . $remoteCode);
}
$remoteWasCalled = false;
try {
    auditedCalendarChange($db, $auditUser, 'meeting_updated', 'post-remote-db-failure', 'Prueba sintética', [],
        static function () use (&$remoteWasCalled): void { $remoteWasCalled = true; }, null,
        static function (): void { throw new RuntimeException('Fallo de confirmación simulado'); });
    throw new LogicException('Se ignoró el fallo de confirmación');
} catch (RuntimeException $failure) { check($failure->getMessage() === 'Fallo de confirmación simulado', 'Propaga fallo tras la escritura remota'); }
check($remoteWasCalled && $db->query("SELECT outcome FROM activity_audit WHERE resource_id = 'post-remote-db-failure'")->fetchColumn() === 'pending',
    'Un fallo posterior a Calendar conserva el intento pendiente, sin éxito ficticio');
$db->exec('RENAME TABLE activity_audit TO activity_audit_qa_backup');
$remoteWasCalled = false;
try {
    auditedCalendarChange($db, $auditUser, 'meeting_updated', 'missing-audit-table', 'Prueba sintética', [],
        static function () use (&$remoteWasCalled): void { $remoteWasCalled = true; });
    throw new RuntimeException('Se aceptó una escritura sin auditoría');
} catch (PDOException) {
    check(!$remoteWasCalled, 'Sin almacenamiento de auditoría no se envía la escritura a Calendar');
} finally { $db->exec('RENAME TABLE activity_audit_qa_backup TO activity_audit'); }
echo "Pruebas de auditoría: fallos remotos, resultado incierto y persistencia previa verificadas.\n";

$email = 'test@example.test';

[$id, $result] = beginCreation($db, $email, 'event', 'first', ['title' => 'Primera'], 2);
check($result === null, 'Primera creación reservada');
finishCreation($db, $id, 'event-id');
[, $result] = beginCreation($db, $email, 'event', 'first', ['title' => 'Primera'], 2);
check($result === 'event-id', 'Reintento devuelve el resultado previo');
try {
    beginCreation($db, $email, 'event', 'first', ['title' => 'Otra'], 2);
    throw new RuntimeException('Aceptó datos cambiados');
} catch (DomainException) {
}
for ($i = 0; $i < 9; $i++) {
    beginCreation($db, $email, 'event', 'event-' . $i, [], 1);
}
try {
    beginCreation($db, $email, 'event', 'overflow', []);
    throw new RuntimeException('Excedió el límite horario');
} catch (WriteLimitReached) {
}
beginCreation($db, $email, 'link', 'uncertain', []);
try {
    beginCreation($db, $email, 'link', 'uncertain', []);
    throw new RuntimeException('Repitió una solicitud Meet incierta');
} catch (DomainException) {
}
$key = random_bytes(32);
$db->exec("INSERT INTO calendar_connection (id, encrypted_token) VALUES (1, 'old')");
try {
    calendarAccess($db, []);
    throw new RuntimeException('Aceptó el permiso anterior');
} catch (GoogleReconnectRequired) {
}
$db->prepare('UPDATE calendar_connection SET permission_version = 1, encrypted_access_token = ?, access_expires_at = ? WHERE id = 1')
    ->execute([encryptGoogleToken('fixture-token', $key), time() + 600]);
check(calendarAccess($db, ['token_key' => base64_encode($key)]) === 'fixture-token', 'Reutilización de token cifrado');
echo "Pruebas MariaDB de cuotas, reintentos, migración y credenciales completadas.\n";

$db->exec("INSERT INTO users (email, role, zoho_allowed) VALUES ('zoho@example.test', 'member', 1), ('google@example.test', 'member', 0)");
$zohoAccess = bindZohoIdentity($db, 'zoho@example.test', 'test-zoho-sub');
check(strlen($zohoAccess) === 64 && bindZohoIdentity($db, 'zoho@example.test', 'test-zoho-sub') === $zohoAccess, 'Identidad Zoho persistente');
$originalId = $db->query("SELECT user_id FROM users WHERE email = 'zoho@example.test'")->fetchColumn();
try {
    bindZohoIdentity($db, 'google@example.test', 'other-zoho-sub');
    throw new RuntimeException('Permitió Zoho sin autorización explícita');
} catch (DomainException) {
}
$db->exec("DELETE FROM users WHERE email = 'zoho@example.test'");
check($db->query('SELECT COUNT(*) FROM zoho_identities')->fetchColumn() === 0, 'La revocación elimina la vinculación Zoho');
$db->exec("INSERT INTO users (email, role, zoho_allowed) VALUES ('zoho@example.test', 'member', 1)");
$replacementId = $db->query("SELECT user_id FROM users WHERE email = 'zoho@example.test'")->fetchColumn();
check(is_string($originalId) && strlen($originalId) === 36 && is_string($replacementId)
    && strlen($replacementId) === 36 && $originalId !== $replacementId, 'Un alta nueva obtiene otro identificador');
echo "Pruebas Zoho de vinculación y revocación completadas.\n";

$db->exec("INSERT INTO users (email, role, zoho_allowed) VALUES ('admin@example.test', 'admin', 1)");
try {
    bindZohoIdentity($db, 'admin@example.test', 'admin-zoho-sub');
    throw new RuntimeException('Zoho permitió el acceso administrativo');
} catch (DomainException) {
}
echo "Separación de acceso administrativo y de miembros verificada.\n";

function verifyMeetingHttpFlow(PDO $db, string $dsn, string $key): void
{
    $fixture = realpath(sys_get_temp_dir()) . '/zentra-http-' . bin2hex(random_bytes(8));
    mkdir($fixture, 0700);
    $server = null;
    try {
        foreach (['app', 'public', 'sessions'] as $directory) {
            mkdir($fixture . '/' . $directory, 0700);
        }
        foreach (['app', 'public'] as $directory) {
            foreach (glob(__DIR__ . '/../' . $directory . '/*') as $source) {
                copy($source, $fixture . '/' . $directory . '/' . basename($source));
            }
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('No se pudo reservar un puerto para la prueba HTTP.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $baseUrl = 'http://' . $address;
        $config = [
            'zoho_client_id' => 'fixture', 'zoho_client_secret' => 'fixture',
            'admin_email' => FIXTURE_ADMIN_EMAIL,
            'base_url' => $baseUrl, 'dsn' => $dsn, 'token_key' => base64_encode($key),
            'db_user' => getenv('ZENTRA_TEST_DB_USER') ?: '', 'db_password' => getenv('ZENTRA_TEST_DB_PASSWORD') ?: '',
        ];
        file_put_contents($fixture . '/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
        file_put_contents($fixture . '/events.json', '[]');
        $db->exec('UPDATE calendar_connection SET access_expires_at = ' . (time() + 600) . ' WHERE id = 1');

        $sessions = [];
        foreach (['member' => 'http-member@example.test', 'admin' => FIXTURE_ADMIN_EMAIL] as $role => $email) {
            $accessKey = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO users (email, role, access_key, zoho_allowed) VALUES (?, ?, ?, 1)')
                ->execute([$email, $role, $accessKey]);
            $sessionId = bin2hex(random_bytes(16));
            $csrf = bin2hex(random_bytes(32));
            $encoded = '';
            foreach (['email' => $email, 'access_key' => $accessKey, 'provider' => $role === 'admin' ? 'google' : 'zoho',
                'issued_at' => time(), 'last_seen_at' => time(), 'csrf' => $csrf,
                'zoho_attempt' => ['state' => 'fixture-state', 'time' => time(), 'verifier' => 'fixture-verifier', 'nonce' => 'fixture-nonce']] as $name => $value) {
                $encoded .= $name . '|' . serialize($value);
            }
            file_put_contents($fixture . '/sessions/sess_' . $sessionId, $encoded);
            $sessions[$role] = [$sessionId, $csrf];
        }
        $server = proc_open([PHP_BINARY, '-d', 'session.serialize_handler=php', '-d', 'session.save_path=' . $fixture . '/sessions',
            '-S', $address, '-t', $fixture . '/public', __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $fixture . '/server.log', 'a'], 2 => ['file', $fixture . '/server.log', 'a']],
            $pipes, $fixture, ['ZENTRA_HTTP_FIXTURE' => $fixture] + getenv());
        check(is_resource($server), 'Servidor HTTP de prueba iniciado');
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $probe = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(20_000);
        }
        check($ready, 'Servidor HTTP de prueba responde');

        $request = static function (string $role, string $path, ?array $fields = null) use ($sessions, $baseUrl, $fixture): array {
            [$sessionId, $csrf] = $sessions[$role];
            $location = '';
            $trace = '';
            $curl = curl_init($baseUrl . $path);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_COOKIE => 'zentra_session=' . $sessionId,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$location, &$trace): int {
                    if (stripos($header, 'Location: ') === 0) {
                        $location = trim(substr($header, 10));
                    } elseif (stripos($header, 'X-Request-ID: ') === 0) {
                        $trace = trim(substr($header, 14));
                    }
                    return strlen($header);
                },
            ]);
            if ($fields !== null) {
                if (($fields['action'] ?? '') === 'save' && isset($fields['id']) && !isset($fields['etag'])) {
                    $events = json_decode(file_get_contents($fixture . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
                    $fields['etag'] = $events[$fields['id']]['etag'] ?? '';
                }
                curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query(['csrf' => $csrf] + $fields));
            }
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            check(is_string($body), 'Respuesta HTTP disponible');
            return [$status, $location, $body, $trace];
        };

        $week = (new DateTimeImmutable('monday next week', new DateTimeZone('America/Lima')))->format('Y-m-d');
        $title = 'Reunión HTTP de prueba';
        $fields = ['action' => 'save', 'request_id' => bin2hex(random_bytes(16)), 'title' => $title,
            'start' => $week . 'T10:00', 'end' => $week . 'T11:00'];
        [$status, , $adminHome] = $request('admin', '/');
        check($status === 200 && str_contains($adminHome, 'id="admin-heading"')
            && !str_contains($adminHome, '＋ Programar reunión'), 'El administrador entra a su consola sin programar');
        check(str_contains($adminHome, 'data-admin-tab="admin-sessions"') && str_contains($adminHome, 'data-admin-tab="hosts"')
            && str_contains($adminHome, 'data-admin-tab="audit"'), 'Administración ofrece Sesiones, Accesos y Auditoría en pestañas');
        check(str_contains($adminHome, 'id="hosts" data-admin-panel') && str_contains($adminHome, 'id="audit" data-admin-panel')
            && str_contains($adminHome, 'name="csrf"') && str_contains($adminHome, 'value="add_user"'), 'Paneles accesibles sin JS conservan CSRF y alta real');
        [$status, , $deniedForm] = $request('admin', '/?page=form');
        check($status === 403, 'El administrador no abre el formulario de creación');
        check(substr_count($deniedForm, 'data-toast data-toast-type=') === 1
            && str_contains($deniedForm, 'data-toast-type="error" role="alert"')
            && !str_contains($deniedForm, 'class="alert alert-error"'), 'Errores usan un único toast accesible sin franja antigua');
        [$status] = $request('admin', '/', $fields);
        check($status === 403, 'Un POST manipulado no permite al administrador crear reuniones');
        [$status] = $request('admin', '/', ['action' => 'create_link']);
        check($status === 403, 'El administrador no crea enlaces instantáneos');
        check(str_contains($adminHome, 'Cuenta conectada: ' . FIXTURE_ADMIN_EMAIL)
            && str_contains($adminHome, 'account-role">Administrador</p>')
            && str_contains($adminHome, 'value="logout">Cerrar sesión</button>'), 'El menú identifica al administrador y conserva cerrar sesión');
        [$status, , $createForm] = $request('member', '/?page=form');
        check(str_contains($createForm, 'Cuenta conectada: http-member@example.test')
            && str_contains($createForm, 'account-role">Cuenta Zoho</p>'), 'El menú identifica al miembro conectado');
        check($status === 200 && str_contains($createForm, '<h1 id="editor-heading">Programar reunión</h1>')
            && str_contains($createForm, 'Título de la reunión') && str_contains($createForm, 'value="save">Crear reunión</button>'),
            'El formulario identifica el campo y la acción de creación');
        check(preg_match('~<textarea name="attendees"[^>]*>http-member@example\.test</textarea>~', $createForm) === 1,
            'Una reunión nueva precarga al miembro conectado como invitado');
        check(str_contains($createForm, '<details class="editor-card editor-options">')
            && str_contains($createForm, '<summary>Más opciones</summary>'), 'Las opciones empiezan cerradas');
        [$status, , $invalidForm] = $request('member', '/', $fields + ['transparency' => '']);
        check($status === 422 && str_contains($invalidForm, 'Selecciona una disponibilidad válida.')
            && str_contains($invalidForm, '<details class="editor-card editor-options" open>'),
            'Las opciones se abren al rechazar una disponibilidad vacía');
        [$status, , $emptyCurrent] = $request('member', '/');
        [$otherStatus, , $emptyOther] = $request('member', '/?week=' . $week);
        check($status === 200 && $otherStatus === 200
            && str_contains($emptyCurrent, '<h2 id="summary-title">Tus reuniones</h2>')
            && str_contains($emptyCurrent, 'class="meetings-count" title="Reuniones en esta página">0</span>')
            && !str_contains($emptyCurrent, 'Recurrentes')
            && !str_contains($emptyCurrent, 'week-navigation')
            && str_contains($emptyCurrent, 'No hay reuniones vigentes programadas.')
            && str_contains($emptyOther, 'No hay reuniones vigentes programadas.')
            && !str_contains($emptyOther, 'Ir a esta semana'),
            'La agenda muestra Tus reuniones con contadores generales y sin navegación semanal');
        check(!str_contains($emptyOther, 'data-agenda-search') && !str_contains($emptyOther, 'data-agenda-filters')
            && !str_contains($emptyOther, 'data-agenda-clear'), 'Una agenda vacía no presenta filtros ni búsqueda');
        $linkOwner = $db->query("SELECT user_id FROM users WHERE email = 'http-member@example.test'")->fetchColumn();
        $otherOwner = $db->query("SELECT user_id FROM users WHERE email = '" . FIXTURE_ADMIN_EMAIL . "'")->fetchColumn();
        $linkOperation = hash('sha256', 'fixture-saved-link');
        $db->prepare('INSERT INTO creation_operations (id, payload_hash, started_at) VALUES (?, ?, ?)')
            ->execute([$linkOperation, hash('sha256', '[]'), time()]);
        $savedUrl = 'https://meet.google.com/saved-link-qa';
        saveMeetLink($db, $linkOperation, $linkOwner, $savedUrl);
        saveMeetLink($db, $linkOperation, $linkOwner, $savedUrl);
        check(count(savedMeetLinks($db, $linkOwner)) === 1 && savedMeetLinks($db, $otherOwner) === [],
            'Los enlaces se guardan una sola vez y se aíslan por ID de usuario');
        [$status, , $savedCurrent] = $request('member', '/');
        [$otherStatus, , $savedOther] = $request('member', '/?week=' . $week);
        check($status === 200 && $otherStatus === 200 && str_contains($savedCurrent, $savedUrl)
            && str_contains($savedOther, $savedUrl) && str_contains($savedOther, 'No hay reuniones vigentes programadas.'),
            'Los enlaces aparecen incluso con agenda vacía');
        check(!str_contains($savedCurrent, 'data-instant-copy>') && !str_contains($savedOther, 'data-instant-copy>')
            && str_contains($savedCurrent, 'value="" placeholder="Aún no has creado un enlace"'),
            'Los enlaces históricos no rellenan la tarjeta ni muestran Copiar');
        // Simula únicamente el resultado de creación ya confirmado por el servidor.
        file_put_contents($fixture . '/sessions/sess_' . $sessions['member'][0],
            'instant_created_url|' . serialize($savedUrl), FILE_APPEND);
        [$status, , $justCreated] = $request('member', '/');
        check($status === 200 && str_contains($justCreated, 'value="' . $savedUrl . '" placeholder=')
            && str_contains($justCreated, 'data-instant-copy>Copiar'), 'Solo una creación confirmada muestra el enlace y Copiar');
        [$status, , $freshAgenda] = $request('member', '/');
        check($status === 200 && !str_contains($freshAgenda, 'data-instant-copy>')
            && str_contains($freshAgenda, $savedUrl), 'La tarjeta se reinicia y el historial conserva el enlace');
        $db->exec("INSERT INTO users (email, role) VALUES ('link-cascade@example.test', 'member')");
        $cascadeOwner = $db->query("SELECT user_id FROM users WHERE email = 'link-cascade@example.test'")->fetchColumn();
        $cascadeOperation = hash('sha256', 'fixture-cascade-link');
        saveMeetLink($db, $cascadeOperation, $cascadeOwner, 'https://meet.google.com/cascade-link-qa');

        foreach (['a', 'b'] as $suffix) saveMeetLink($db, hash('sha256', 'fixture-link-extra-' . $suffix), $cascadeOwner, 'https://meet.google.com/fixture-extra-' . $suffix);
        $linkAuditCount = $db->prepare("SELECT COUNT(*) FROM activity_audit WHERE resource_id = ? AND action = 'link_removed'");
        check(!deleteSavedMeetLink($db, $otherOwner, $cascadeOperation), 'No se permite borrar el enlace de otro usuario');
        $linkAuditCount->execute([$cascadeOperation]);
        check((int) $linkAuditCount->fetchColumn() === 0, 'Borrado ajeno rechazado no genera auditoría de éxito');
        check(deleteSavedMeetLink($db, $cascadeOwner, $cascadeOperation) && !deleteSavedMeetLink($db, $cascadeOwner, $cascadeOperation), 'Borrado propio e idempotencia de enlace');
        $linkAuditCount->execute([$cascadeOperation]);
        check((int) $linkAuditCount->fetchColumn() === 1, 'Un borrado de enlace genera un solo registro');
        check(clearPreviousMeetLinks($db, $cascadeOwner) === 1 && count(savedMeetLinks($db, $cascadeOwner)) === 1
            && clearPreviousMeetLinks($db, $cascadeOwner) === 0, 'Limpiar enlaces conserva el más reciente sin repetir cambios');
        $clearAudit = $db->prepare("SELECT details_json FROM activity_audit WHERE actor_id = ? AND action = 'links_cleared'");
        $clearAudit->execute([$cascadeOwner]);
        $clearRecords = $clearAudit->fetchAll(PDO::FETCH_COLUMN);
        check(count($clearRecords) === 1 && json_decode($clearRecords[0], true)['removed_count'] === 1, 'Limpieza auditada con número de enlaces retirados');
        $db->prepare('DELETE FROM users WHERE user_id = ?')->execute([$cascadeOwner]);
        check(savedMeetLinks($db, $cascadeOwner) === [], 'Revocar elimina la lista del propietario');
        $retainedAudit = $db->prepare('SELECT actor_id FROM activity_audit WHERE resource_id = ?');
        $retainedAudit->execute([$cascadeOperation]);
        check($retainedAudit->fetchColumn() === $cascadeOwner, 'Revocar cuenta conserva su auditoría con ID inmutable');

        [$status, $created] = $request('member', '/', $fields + ['location' => 'Sala de pruebas']);
        check($status === 303 && str_starts_with($created, '/?page=created&receipt='), 'Crear redirige a su confirmación');
        [$status, , $confirmation] = $request('member', $created);
        check($status === 200 && str_contains($confirmation, $title) && str_contains($confirmation, 'meet.google.com/abc-defg-hij'),
            'Confirmación HTML muestra el evento y el enlace simulado');
        check(preg_match('~<div class="zentra-toast"[^>]* hidden>~', $confirmation) === 1,
            'La tarjeta de reunión creada no duplica su confirmación en un toast');
        $statusRoute = str_replace('page=created', 'page=meeting-status', $created);
        [$status, , $confirmationJson] = $request('member', $statusRoute);
        check($status === 200 && json_decode($confirmationJson, true)['state'] === 'ready', 'Confirmación JSON lista');
        $events = json_decode(file_get_contents($fixture . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
        $id = array_key_first($events);
        $meetingAudit = $db->prepare('SELECT action, actor_id, actor_email, resource_title, outcome, details_json, request_id FROM activity_audit WHERE resource_id = ? ORDER BY id');
        $meetingAudit->execute([$id]);
        $createdAudit = $meetingAudit->fetchAll(PDO::FETCH_ASSOC);
        check(count($createdAudit) === 1 && $createdAudit[0]['action'] === 'meeting_created' && $createdAudit[0]['outcome'] === 'confirmed'
            && $createdAudit[0]['actor_id'] === $linkOwner && $createdAudit[0]['actor_email'] === 'http-member@example.test'
            && $createdAudit[0]['resource_title'] === $title && preg_match('/\A[a-f0-9]{16}\z/', $createdAudit[0]['request_id']),
            'Crear reunión registra actor, ID inmutable, título, solicitud y confirmación');
        [$retryStatus] = $request('member', '/', $fields + ['location' => 'Sala de pruebas']);
        $meetingAudit->execute([$id]);
        check($retryStatus === 303 && count($meetingAudit->fetchAll()) === 1, 'Reintentar creación no duplica auditoría');

        check(!empty($events[$id]['extendedProperties']['private']['zentra_owner_id'])
            && $events[$id]['guestsCanModify'] === false && $events[$id]['guestsCanInviteOthers'] === false,
            'El adaptador recibe propiedad por ID y la política para miembros');
        [$status, , $memberEditor] = $request('member', '/?page=form&from=agenda&week=' . $week . '&id=' . rawurlencode($id));
        check($status === 200 && str_contains($memberEditor, 'Confirmar cancelación'), 'El propietario puede editar y confirmar cancelación');
        check(str_contains($memberEditor, 'name="etag" value="&quot;fixture-original&quot;"'), 'El editor conserva el ETag original');
        [$status] = $request('member', '/', ['id' => $id, 'etag' => '"anterior"'] + $fields);
        check($status === 409, 'El servidor rechaza una edición con versión obsoleta');
        [$status, $memberReturn] = $request('member', '/', ['id' => $id, 'from' => 'agenda', 'week' => $week,
            'guest_modify' => '1', 'guest_invite' => '1', 'guest_options' => '1'] + $fields);
        check($status === 303 && $memberReturn === '/?page=agenda&week=' . $week, 'Editar reunión propia conserva la semana');
        $events = json_decode(file_get_contents($fixture . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
        check($events[$id]['guestsCanModify'] === false && $events[$id]['guestsCanInviteOthers'] === false,
            'POST manipulado del miembro no eleva permisos al editar');
        $meetingAudit->execute([$id]);
        $afterEditAudit = $meetingAudit->fetchAll(PDO::FETCH_ASSOC);
        $editSnapshot = json_decode($afterEditAudit[1]['details_json'] ?? '{}', true);
        check(count($afterEditAudit) === 2 && $afterEditAudit[1]['action'] === 'meeting_updated' && $afterEditAudit[1]['outcome'] === 'confirmed'
            && $editSnapshot['before']['title'] === $title && $editSnapshot['after']['title'] === $title
            && !isset($editSnapshot['before']['attendees']), 'Editar registra antes/después sin copiar correos de invitados');

        touch($fixture . '/etag-conflict');
        [$status] = $request('member', '/', ['id' => $id, 'etag' => $events[$id]['etag']] + $fields);
        unlink($fixture . '/etag-conflict');
        check($status === 409, 'Calendar 412 se informa como conflicto de edición');
        $meetingAudit->execute([$id]);
        check(array_column($meetingAudit->fetchAll(PDO::FETCH_ASSOC), 'outcome') === ['confirmed', 'confirmed', 'failed'],
            'El conflicto remoto queda registrado como fallo confirmado');

        $foreignId = 'foreign123';
        $events[$foreignId] = $events[$id];
        $events[$foreignId]['id'] = $foreignId;
        $events[$foreignId]['extendedProperties']['private']['zentra_owner_id'] = 'another-owner';
        file_put_contents($fixture . '/events.json', json_encode($events, JSON_THROW_ON_ERROR));
        [$status] = $request('member', '/', ['action' => 'cancel', 'id' => $foreignId]);
        check($status >= 400, 'El miembro no cancela una reunión de otra cuenta');
        $deniedAudit = $db->prepare("SELECT COUNT(*) FROM activity_audit WHERE resource_id = ? AND action = 'meeting_cancelled'");
        $deniedAudit->execute([$foreignId]);
        check((int) $deniedAudit->fetchColumn() === 0, 'Una cancelación ajena rechazada no se registra como realizada');

        unset($events[$foreignId]);
        file_put_contents($fixture . '/events.json', json_encode($events, JSON_THROW_ON_ERROR));

        $adminWeek = '/?page=admin&week=' . $week;
        $context = ['id' => $id, 'from' => 'admin', 'week' => $week];
        [$status, , $editForm] = $request('admin', '/?page=form&from=admin&week=' . $week . '&id=' . rawurlencode($id));
        check($status === 200 && str_contains($editForm, '<h1 id="editor-heading">Editar reunión</h1>')
            && str_contains($editForm, 'value="save">Guardar cambios</button>'), 'El formulario distingue la edición');
        check(str_contains($editForm, '>Descartar cambios</a>') && str_contains($editForm, 'editor-cancel-trigger">Cancelar reunión</summary>')
            && str_contains($editForm, 'form="cancel-meeting-form" name="action" value="cancel" formnovalidate')
            && str_contains($editForm, 'id="cancel-meeting-form" data-confirm-form')
            && !str_contains($editForm, 'class="editor-return"') && !str_contains($editForm, 'class="card meeting-cancellation"'),
            'Edición agrupa acciones distintas sin retorno inferior ni formularios anidados');
        preg_match('~<form\b[^>]*data-meeting-form[^>]*>(.*?)</form>~s', $editForm, $editorFormMarkup);
        check(!str_contains($editorFormMarkup[1] ?? '', '<form '), 'La confirmación de cancelación no anida formularios');

        check(str_contains($editForm, '<details class="editor-card editor-options" open>')
            && str_contains($editForm, 'name="location" value="Sala de pruebas"'), 'Las opciones muestran el valor guardado al editar');
        [$status, $edited] = $request('admin', '/', ['title' => 'Reunión HTTP editada'] + $context + $fields);
        check($status === 303 && $edited === $adminWeek, 'Editar devuelve a la semana seleccionada');
        [$status, , $agenda] = $request('admin', $edited);
        check($status === 200 && str_contains($agenda, 'Reunión HTTP editada'), 'La agenda refleja la edición');

        $pastId = 'past12345';
        $events = json_decode(file_get_contents($fixture . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
        $pastStart = (new DateTimeImmutable('-3 hours', new DateTimeZone('America/Lima')))->format(DATE_RFC3339);
        $pastEnd = (new DateTimeImmutable('-2 hours', new DateTimeZone('America/Lima')))->format(DATE_RFC3339);
        $events[$pastId] = [
            'id' => $pastId,
            'summary' => 'Reunión finalizada oculta',
            'start' => ['dateTime' => $pastStart],
            'end' => ['dateTime' => $pastEnd],
            'extendedProperties' => ['private' => ['zentra_owner' => 'http-member@example.test', 'zentra_owner_id' => $linkOwner]],
            'hangoutLink' => 'https://meet.google.com/abc-defg-hij',
        ];
        file_put_contents($fixture . '/events.json', json_encode($events, JSON_THROW_ON_ERROR));
        [$status, , $memberAgenda] = $request('member', '/');
        check($status === 200 && str_contains($memberAgenda, 'Reunión HTTP editada')
            && !str_contains($memberAgenda, 'Reunión finalizada oculta'),
            'Agenda del miembro muestra reuniones vigentes de cualquier semana y excluye finalizadas');
        [$historicalStatus, , $historicalAdmin] = $request('admin', '/?page=admin');
        $pastDay = new DateTimeImmutable($pastStart);
        if ($pastDay->format('Y-m-d') < (new DateTimeImmutable('now', new DateTimeZone('America/Lima')))->format('Y-m-d')) {
            $pastLabel = mb_strtoupper(formatShortWeekday((int) $pastDay->format('w')) . ' ' . $pastDay->format('j') . ' ' . formatShortMonth((int) $pastDay->format('n')), 'UTF-8');
            check($historicalStatus === 200 && str_contains($historicalAdmin, h($pastLabel)), 'Administración agrupa eventos históricos por su fecha real');
        }
        unset($events[$pastId]);
        file_put_contents($fixture . '/events.json', json_encode($events, JSON_THROW_ON_ERROR));
        check(str_contains($memberAgenda, 'data-agenda-group') && str_contains($memberAgenda, 'class="agenda-day-bar'),
            'Agenda agrupa reuniones por fecha');
        check(str_contains($memberAgenda, 'data-filter="all"') && str_contains($memberAgenda, 'data-filter="today"')
            && str_contains($memberAgenda, 'data-filter="upcoming"') && !str_contains($memberAgenda, 'data-filter="recurring"'),
            'Agenda usa filtros Todas, Hoy y Próximas sin Recurrentes');
        check(preg_match('~<a\b[^>]*href="https://meet\.google\.com/abc-defg-hij"[^>]*target="_blank" rel="noopener"[^>]*data-meet-link[^>]*>.*?Abrir en Meet.*?</a>~s', $memberAgenda) === 1
            && !str_contains($memberAgenda, '>Ver en Calendar</a>'), 'Los miembros abren Meet sin acceso al calendario central');
        check(str_contains($memberAgenda, 'data-agenda-search') && str_contains($memberAgenda, 'data-agenda-filters')
            && str_contains($memberAgenda, 'name="agenda_q"') && !str_contains($memberAgenda, '>Buscar</button>'),
            'Los filtros y la búsqueda se envían al servidor');
        $originalEvents = file_get_contents($fixture . '/events.json');
        $paged = [];
        for ($i = 0; $i < 7; $i++) {
            $date = new DateTimeImmutable('+' . ($i + 2) . ' days', new DateTimeZone('America/Lima'));
            $paged['p02-' . $i] = [
                'id' => 'p02-' . $i, 'summary' => 'Sesión P02 ' . $i,
                'start' => ['dateTime' => $date->format(DATE_RFC3339)],
                'end' => ['dateTime' => $date->modify('+1 hour')->format(DATE_RFC3339)],
                'extendedProperties' => ['private' => ['zentra_owner' => 'http-member@example.test', 'zentra_owner_id' => $linkOwner]],
            ];
        }
        $broken = $paged['p02-6'];
        $broken['id'] = 'invalid-date';
        $broken['start']['dateTime'] = 'invalid-date';
        $paged['invalid-date'] = $broken;
        file_put_contents($fixture . '/events.json', json_encode($paged, JSON_THROW_ON_ERROR));
        [$status, , $firstPage] = $request('member', '/?page=agenda&agenda_filter=upcoming');
        check($status === 200 && substr_count($firstPage, '<article class="agenda-row"') === 5
            && !str_contains($firstPage, '<h4>Sesión P02 5</h4>'), 'Agenda limita el HTML a cinco reuniones');
        check(preg_match('~href="([^"]+)">Siguiente</a>~', $firstPage, $match) === 1, 'Agenda ofrece continuación nativa');
        $nextUrl = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        [$status, , $secondPage] = $request('member', $nextUrl);
        check($status === 200 && substr_count($secondPage, '<article class="agenda-row"') === 2
            && str_contains($secondPage, 'La lista está incompleta.') && str_contains($secondPage, '<h4>Sesión P02 5</h4>') && str_contains($secondPage, '>Anterior</a>'),
            'Agenda conserva el filtro y continúa sin repetir las primeras filas');
        [$status, , $searchPage] = $request('member', '/?page=agenda&agenda_q=' . rawurlencode('sesion P02 6'));
        check($status === 200 && substr_count($searchPage, '<article class="agenda-row"') === 1
            && str_contains($searchPage, '<h4>Sesión P02 6</h4>'), 'Búsqueda encuentra filas fuera de la primera página');
        [$status, , $todayPage] = $request('member', '/?page=agenda&agenda_filter=today');
        check($status === 200 && !str_contains($todayPage, '<article class="agenda-row"')
            && str_contains($todayPage, 'Limpiar filtros'), 'Hoy excluye fechas futuras y permite limpiar el filtro');
        [$status] = $request('admin', $nextUrl);
        check($status === 422, 'El cursor no se comparte entre sesiones');
        file_put_contents($fixture . '/events.json', $originalEvents);
        check(!str_contains($agenda, '<summary>Ver estadísticas</summary>') && str_contains($agenda, 'data-admin-row')
            && str_contains($agenda, 'data-admin-pager') && str_contains($agenda, 'data-admin-state-filter="Programada"'), 'El panel muestra sesiones reales, filtros y paginación sin estadísticas');
        [$status, , $preview] = $request('member', '/?page=agenda-preview&week=' . $week);
        $previewRows = json_decode($preview, true, flags: JSON_THROW_ON_ERROR);
        check($status === 200 && count($previewRows) === 1, 'Panel lateral lista el mismo evento');
        $expectedPresentation = [
            'time_range' => (new DateTimeImmutable($week))->format('d/m') . ' · 10:00 – 11:00',
            'state' => 'Programada',
            'meet' => 'https://meet.google.com/abc-defg-hij',
            'calendar' => 'https://www.google.com/calendar/event?eid=fixture',
        ];
        foreach ($expectedPresentation as $field => $value) {
            check($previewRows[0][$field] === $value, 'Panel lateral normaliza ' . $field);
            $html = in_array($field, ['meet', 'calendar'], true) ? 'href="' . h($value) . '"' : h($value);
            check(str_contains($field === 'calendar' ? $editForm : $agenda, $html), 'Administración conserva los datos del presentador: ' . $field);
            if ($field === 'meet') check(str_contains($memberAgenda, $html), 'Agenda conserva la URL real de Meet');
            if ($field === 'calendar') check(!str_contains($memberAgenda, $html), 'Calendar no se ofrece como enlace al miembro');
            if ($field === 'time_range') {
                $datePresentation = presentEvents([json_decode(file_get_contents($fixture . '/events.json'), true)[$id]], new DateTimeImmutable('now', new DateTimeZone('America/Lima')))[0];
                check(str_contains($memberAgenda, h($datePresentation['hour_range'])) && str_contains($memberAgenda, h($datePresentation['group_label'])),
                    'Agenda muestra el mismo horario con fecha agrupada y rango de horas separado');
            }
        }

        preg_match('/data-search="([^"]*)"/', $memberAgenda, $searchData);
        check(str_contains(html_entity_decode($searchData[1] ?? '', ENT_QUOTES, 'UTF-8'), $expectedPresentation['calendar']),
            'La búsqueda indexa la URL completa de Calendar');
        [$status, , $adminAgenda] = $request('admin', '/?page=agenda');
        $editFromAgenda = '/?page=form&from=agenda&id=' . rawurlencode($id);
        check($status === 200 && str_contains($adminAgenda, h($editFromAgenda)), 'Agenda enlaza al editor con contexto de agenda');
        [$status, , $agendaEditForm] = $request('admin', $editFromAgenda);
        check($status === 200 && str_contains($agendaEditForm, 'name="from" value="agenda"'), 'El formulario conserva el contexto de Agenda');
        $movedDay = (new DateTimeImmutable($week))->modify('+7 days')->format('Y-m-d');
        [$status, $agendaReturn] = $request('admin', '/', [
            'from' => 'agenda', 'id' => $id,
            'start' => $movedDay . 'T10:00', 'end' => $movedDay . 'T11:00',
        ] + $fields);
        check($status === 303 && $agendaReturn === '/?page=agenda',
            'Editar desde Agenda vuelve a la agenda de reuniones vigentes');
        $savedEvents = json_decode(file_get_contents($fixture . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
        check(str_starts_with($savedEvents[$id]['start']['dateTime'], $movedDay), 'La nueva fecha se guarda aunque el retorno conserve la semana');
        [$csvStatus, , $csv] = $request('admin', $adminWeek . '&export=csv');
        check($csvStatus === 200 && str_contains($csv, 'Sesiones,') && str_contains($csv, 'Accesos,')
            && str_contains($csv, 'Auditoría,'), 'Un solo CSV reúne las tres secciones');
        [$csvStatus] = $request('member', $adminWeek . '&export=csv');
        check($csvStatus === 403, 'La exportación sigue restringida a Administración');
        [$status, $location] = $request('admin', CALENDAR_CALLBACK . '?state=invalid');
        check($status === 303 && $location === '/?page=admin#integration', 'Callback inválido vuelve al panel');
        [$status, , $callbackAdmin] = $request('admin', $location);
        check(str_contains($callbackAdmin, 'La autorización venció o es inválida'), 'El panel explica el fallo de OAuth');
        touch($fixture . '/calendar-no-meet');
        [$status, , $noMeet] = $request('admin', $adminWeek);
        unlink($fixture . '/calendar-no-meet');
        check(str_contains($noMeet, 'google-state-reauthorize'), 'Calendario incompatible no se marca en verde');
        touch($fixture . '/calendar-list-unavailable');
        [$status, , $listOutage] = $request('admin', $adminWeek);
        unlink($fixture . '/calendar-list-unavailable');
        check(str_contains($listOutage, 'google-state-connected')
            && str_contains($listOutage, 'No se pudieron consultar las sesiones'), 'Una caída del listado no invalida la comprobación de Google');
        touch($fixture . '/calendar-unavailable');
        [$csvStatus, , $csv] = $request('admin', $adminWeek . '&export=csv');
        check($csvStatus === 200 && str_contains($csv, 'Datos incompletos')
            && str_contains($csv, 'Accesos,') && str_contains($csv, 'Auditoría,'), 'El CSV identifica la caída de Calendar y conserva los datos locales');
        [$status, , $degradedAdmin, $calendarTrace] = $request('admin', $adminWeek);
        check($status === 200 && str_contains($degradedAdmin, 'Google no está disponible temporalmente.')
            && str_contains($degradedAdmin, 'name="email"')
            && str_contains($degradedAdmin, 'target="_blank" rel="noopener"')
            && str_contains($degradedAdmin, 'google-state-unavailable')
            && str_contains($degradedAdmin, 'name="action" value="connect"')
            && str_contains($degradedAdmin, 'La gestión de accesos sigue disponible.')
            && !str_contains($degradedAdmin, 'class="admin-metrics"')
            && !str_contains($degradedAdmin, '<summary>Ver estadísticas</summary>'), 'Administración conserva los controles de acceso sin Calendar');
        $newEmail = 'calendar-outage@example.test';
        [$status, $location] = $request('admin', '/', ['action' => 'add_user', 'email' => $newEmail]);
        check($status === 303 && $location === '/?page=admin#hosts'
            && (int) $db->query("SELECT zoho_allowed FROM users WHERE email = 'calendar-outage@example.test'")->fetchColumn() === 1,
            'El administrador autoriza una cuenta durante el fallo de Calendar');
        [$status, , $degradedAdmin] = $request('admin', $location);
        check($status === 200 && str_contains($degradedAdmin, '<strong>' . $newEmail . '</strong>')
            && str_contains($degradedAdmin, '<details class="revoke-access">')
            && str_contains($degradedAdmin, 'value="revoke_user">Confirmar revocación</button>'), 'La confirmación nativa para la cuenta autorizada aparece durante el fallo de Calendar');
        $accountQuery = $db->prepare('SELECT * FROM users WHERE email = ?');
        $accountQuery->execute([$newEmail]);
        $accountBefore = $accountQuery->fetch(PDO::FETCH_ASSOC);
        $auditQuery = $db->prepare('SELECT COUNT(*) FROM access_audit WHERE target_email = ?');
        $auditQuery->execute([$newEmail]);
        $auditBefore = (int) $auditQuery->fetchColumn();
        [$status, $duplicateLocation] = $request('admin', '/', ['action' => 'add_user', 'email' => strtoupper($newEmail)]);
        check($status === 303, 'Autorizar una cuenta activa conserva la redirección');
        [$status, , $duplicatePage] = $request('admin', $duplicateLocation);
        $accountQuery->execute([$newEmail]);
        $auditQuery->execute([$newEmail]);
        check($status === 200 && str_contains($duplicatePage, 'Esta cuenta ya tiene acceso')
            && !str_contains($duplicatePage, '>Cuenta autorizada.</p>')
            && $accountQuery->fetch(PDO::FETCH_ASSOC) === $accountBefore
            && (int) $auditQuery->fetchColumn() === $auditBefore,
            'El alta duplicada informa el estado sin cambiar cuenta ni auditoría');
        check(str_contains($duplicatePage, 'data-toast-type="info" role="status"')
            && substr_count($duplicatePage, 'data-toast data-toast-type=') === 1,
            'Cuenta ya autorizada muestra una sola notificación informativa');
        [$status] = $request('admin', '/', ['action' => 'revoke_user', 'email' => $newEmail]);
        check($status === 303 && (int) $db->query("SELECT COUNT(*) FROM users WHERE email = 'calendar-outage@example.test' AND zoho_allowed = 1")->fetchColumn() === 0,
            'El administrador revoca el acceso durante el fallo de Calendar');
        unlink($fixture . '/calendar-unavailable');

        [$status, , $zohoError, $zohoTrace] = $request('member', ZOHO_CALLBACK . '?state=fixture-state&code=fixture');
        check($status === 502 && str_contains($zohoError, 'Zoho simulado no disponible'), 'El callback devuelve el fallo simulado de Zoho');
        $loggedFailures = [];
        foreach (file($fixture . '/server.log', FILE_IGNORE_NEW_LINES) as $line) {
            $start = strpos($line, '{"provider":');
            if ($start !== false) {
                $loggedFailures[] = json_decode(substr($line, $start), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        foreach (['zoho' => ['oauth_callback', $zohoTrace], 'google_calendar' => ['admin_google_check', $calendarTrace]] as $provider => [$operation, $trace]) {
            $matches = array_values(array_filter($loggedFailures, static fn (array $entry): bool =>
                $entry['provider'] === $provider && $entry['operation'] === $operation && $entry['request_id'] === $trace));
            check($matches && $matches[0]['error_code'] === 503
                && preg_match('/\A[0-9a-f]{16}\z/', $matches[0]['request_id']),
                'Registro estructurado de fallo para ' . $provider);
        }

        [$status, $memberCancelled] = $request('member', '/', ['action' => 'cancel', 'id' => $id, 'from' => 'agenda', 'week' => $week]);
        check($status === 303 && $memberCancelled === '/?page=agenda&week=' . $week, 'El miembro cancela su reunión y conserva la semana');
        [$status, , $afterMemberCancel] = $request('member', $memberCancelled);
        check($status === 200 && !str_contains($afterMemberCancel, 'Reunión HTTP editada'), 'La agenda del propietario refleja la cancelación');
        [$status, $cancelled] = $request('admin', '/', ['action' => 'cancel'] + $context);
        check($status === 303 && $cancelled === $adminWeek, 'Cancelar devuelve a la semana seleccionada');
        [$status, , $agenda] = $request('admin', $cancelled);
        preg_match_all('~<article\b[^>]*data-admin-row\b[^>]*>(.*?)</article>~s', $agenda, $sessionArticles);
        check($status === 200 && !str_contains(implode('', $sessionArticles[1]), 'Reunión HTTP editada'), 'Sesiones deja de mostrar el evento cancelado aunque permanezca en auditoría');

        $cancelAudit = $db->prepare("SELECT COUNT(*) FROM activity_audit WHERE resource_id = ? AND action = 'meeting_cancelled' AND outcome = 'confirmed'");
        $cancelAudit->execute([$id]);
        check((int) $cancelAudit->fetchColumn() === 1, 'Cancelar registra un éxito y repetir no lo duplica');
        [$status, , $activityPage] = $request('admin', '/?page=admin#audit');
        check($status === 200 && str_contains($activityPage, 'Auditoría de actividad') && str_contains($activityPage, 'Creó reunión')
            && str_contains($activityPage, 'Actualizó reunión') && str_contains($activityPage, 'Canceló reunión')
            && str_contains($activityPage, 'Autorizó acceso'), 'Auditoría unifica reuniones con el historial real de accesos');
        check(!str_contains($activityPage, '<summary>Ver estadísticas</summary>') && !str_contains($activityPage, '>Administración</h1>'),
            'No se muestran estadísticas ni título redundante');
        echo "Flujos HTTP con MariaDB, Google y Zoho simulados verificados.\n";
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($fixture);
    }
}

verifyMeetingHttpFlow($db, $dsn, $key);
