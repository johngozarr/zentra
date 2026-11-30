<?php
declare(strict_types=1);

const LOGIN_CALLBACK = '/api/v1/auth/sso/google/callback';
const CALENDAR_SCOPES = 'https://www.googleapis.com/auth/calendar.events.owned https://www.googleapis.com/auth/calendar.calendars.readonly';
const MEET_SCOPE = 'https://www.googleapis.com/auth/meetings.space.created';
const CALENDAR_CALLBACK = '/api/v1/integrations/google/callback';

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function startGoogle(array $config, bool $calendar): never
{
    $path = $calendar ? CALENDAR_CALLBACK : LOGIN_CALLBACK;
    $state = bin2hex(random_bytes(32));
    $verifier = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'path' => $path, 'time' => time(), 'nonce' => $nonce];
    $parameters = [
        'client_id' => $config['google_client_id'],
        'redirect_uri' => $config['base_url'] . $path,
        'response_type' => 'code',
        'scope' => 'openid email' . ($calendar ? ' ' . CALENDAR_SCOPES . ' ' . MEET_SCOPE : ''),
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'prompt' => $calendar ? 'consent select_account' : 'select_account',
    ];
    if ($calendar) {
        $parameters['access_type'] = 'offline';
        $parameters['login_hint'] = $config['calendar_email'];
    }
    redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($parameters));
}

function googleCallback(PDO $db, array $config, string $path): never
{
    $attempt = $_SESSION['oauth'] ?? [];
    if (($attempt['path'] ?? '') !== $path || ($attempt['time'] ?? 0) < time() - 600
        || !is_string($_GET['state'] ?? null) || !hash_equals($attempt['state'], $_GET['state'])) {
        throw new DomainException('La autorización venció o es inválida. Iníciala de nuevo.');
    }
    unset($_SESSION['oauth']);
    if (!is_string($_GET['code'] ?? null) || $_GET['code'] === '') {
        throw new DomainException('Google no autorizó la solicitud.');
    }
    $token = googleToken([
        'grant_type' => 'authorization_code',
        'code' => $_GET['code'],
        'redirect_uri' => $config['base_url'] . $path,
        'code_verifier' => $attempt['verifier'],
    ], $config);
    $identity = googleIdentity($token, $config['google_client_id'], $attempt['nonce']);
    $email = strtolower($identity['email']);
    if ($path === CALENDAR_CALLBACK) {
        if ($email !== strtolower($config['calendar_email']) || empty($token['refresh_token'])) {
            throw new DomainException('Autoriza el acceso con la cuenta central configurada.');
        }
        $granted = preg_split('/\s+/', (string) ($token['scope'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        if (array_diff(explode(' ', CALENDAR_SCOPES . ' ' . MEET_SCOPE), $granted)) {
            throw new DomainException('Google no concedió todos los permisos de Calendar y Meet solicitados.');
        }
        if (in_array('https://www.googleapis.com/auth/calendar', $granted, true)) {
            throw new DomainException('La cuenta conserva el permiso amplio de Calendar. Revoca la autorización anterior y vuelve a conectar.');
        }
        $calendar = calendarApi($token['access_token'], 'calendars/primary');
        if (!in_array('hangoutsMeet', $calendar['conferenceProperties']['allowedConferenceSolutionTypes'] ?? [], true)) {
            throw new DomainException('El calendario central no anunció compatibilidad con Google Meet.');
        }
        $encrypted = encryptGoogleToken($token['refresh_token'], tokenKey($config));
        $save = $db->prepare('INSERT INTO calendar_connection (id, encrypted_token, permission_version) VALUES (1, ?, 1)
            ON DUPLICATE KEY UPDATE encrypted_token = VALUES(encrypted_token), permission_version = 1,
                encrypted_access_token = NULL, access_expires_at = NULL');
        $save->execute([$encrypted]);
        $_SESSION['notice'] = 'Calendario central conectado.';
        redirect('/?page=admin#integration');
    } else {
        if (!loginProviderMatches(['role' => 'admin', 'email' => $email], 'google', $config)) {
            throw new DomainException('El acceso administrativo requiere una cuenta Gmail autorizada.');
        }
        $bind = $db->prepare("UPDATE users SET google_sub = ?, access_key = COALESCE(access_key, ?)
            WHERE email = ? AND role = 'admin' AND (google_sub IS NULL OR google_sub = ?)");
        $bind->execute([$identity['sub'], bin2hex(random_bytes(32)), $email, $identity['sub']]);
        $lookup = $db->prepare("SELECT access_key FROM users WHERE email = ? AND role = 'admin' AND google_sub = ?");
        $lookup->execute([$email, $identity['sub']]);
        $accessKey = $lookup->fetchColumn();
        if (!$accessKey) {
            throw new DomainException('Este Gmail no está autorizado para Administración. Si eres miembro, inicia sesión con Zoho.');
        }
        session_regenerate_id(true);
        $_SESSION = ['email' => $email, 'access_key' => $accessKey, 'provider' => 'google', 'issued_at' => time(), 'last_seen_at' => time()];
    }
    redirect('/');
}

function loginProviderMatches(array $account, string $provider, array $config): bool
{
    $adminEmail = strtolower(trim(input($config, 'admin_email') ?: input($config, 'calendar_email')));
    return match ($account['role'] ?? '') {
        'admin' => $provider === 'google' && $adminEmail !== '' && strtolower($account['email']) === $adminEmail,
        'member' => $provider === 'zoho' && (int) ($account['zoho_allowed'] ?? 0) === 1,
        default => false,
    };
}

function validEventId(string $id): bool
{
    return preg_match('/\A[a-zA-Z0-9_-]{5,1024}\z/', $id) === 1;
}

function eventOwner(array $event): string
{
    return $event['extendedProperties']['private']['zentra_owner'] ?? '';
}

function canManage(array $event, array $user): bool
{
    return eventOwner($event) !== '' && ($user['role'] === 'admin' || ownsEvent($event, $user));
}

function ownsEvent(array $event, array $user): bool
{
    $ownerId = $event['extendedProperties']['private']['zentra_owner_id'] ?? null;
    return is_string($ownerId) && $ownerId !== '' && $ownerId === ($user['user_id'] ?? null);
}

function eventPath(string $id): string
{
    if (!validEventId($id)) {
        throw new DomainException('Identificador de reunión inválido.');
    }
    return 'calendars/primary/events/' . rawurlencode($id);
}

function calendarGuestPermissions(string $role, array $fields): array
{
    $requested = input($fields, 'guest_options') === '1';
    $permissions = [];
    if ($role !== 'admin' || $requested) {
        $permissions['guestsCanModify'] = $role === 'admin' && input($fields, 'guest_modify') === '1';
        $permissions['guestsCanInviteOthers'] = $role === 'admin' && input($fields, 'guest_invite') === '1';
    }
    if ($requested) {
        $permissions['guestsCanSeeOtherGuests'] = input($fields, 'guest_see') === '1';
    }
    return $permissions;
}

function input(array $source, string $name): string
{
    return is_string($source[$name] ?? null) ? $source[$name] : '';
}

function changeAccountAccess(PDO $db, string $adminEmail, string $targetEmail, bool $grant, bool $allowZoho = false): bool
{
    if (!$grant && $adminEmail === $targetEmail) {
        throw new DomainException('No puedes revocar tu propio acceso.');
    }
    $db->beginTransaction();
    try {
        $admins = $db->query("SELECT email FROM users WHERE role = 'admin' ORDER BY email FOR UPDATE")
            ->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($adminEmail, $admins, true)) {
            throw new DomainException('Tu cuenta ya no tiene permisos de administración.');
        }
        $lookup = $db->prepare('SELECT role, zoho_allowed FROM users WHERE email = ? FOR UPDATE');
        $lookup->execute([$targetEmail]);
        $account = $lookup->fetch(PDO::FETCH_ASSOC);
        $exists = $account !== false;
        if ($grant && ($account['role'] ?? '') === 'admin') {
            throw new DomainException('La cuenta administrativa ingresa con Gmail.');
        }
        $enableZoho = $grant && $allowZoho && (int) ($account['zoho_allowed'] ?? 0) !== 1;
        $changed = $grant !== $exists || $enableZoho;
        if ($changed) {
            if (!$grant) {
                $db->prepare('DELETE FROM users WHERE email = ?')->execute([$targetEmail]);
            } elseif (!$exists) {
                $db->prepare("INSERT INTO users (email, role, zoho_allowed) VALUES (?, 'member', ?)")
                    ->execute([$targetEmail, (int) $allowZoho]);
            } else {
                $db->prepare('UPDATE users SET zoho_allowed = 1 WHERE email = ?')->execute([$targetEmail]);
            }
            $audit = $db->prepare('INSERT INTO access_audit (recorded_at, actor_email, target_email, action)
                VALUES (UTC_TIMESTAMP(), ?, ?, ?)');
            $audit->execute([$adminEmail, $targetEmail, $grant ? 'authorized' : 'revoked']);
        }
        $db->commit();
        return $changed;
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}


/** Export the selected week, current access list and complete stored audit in one CSV. */
function exportAdminCsv(array $rows, array $people, iterable $audit, DateTimeImmutable $week, ?string $sessionWarning): never
{
    $filename = 'zentra-administracion-' . $week->format('Y-m-d') . '.csv';
    $file = fopen('php://output', 'wb');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $columns = ['Sección', 'Fecha', 'Cuenta', 'Acción', 'Referencia', 'Nombre o recurso', 'Estado', 'Inicio', 'Fin',
        'Duración (min)', 'Invitados', 'Enlace Meet', 'Rol', 'Zoho habilitado', 'Solicitud', 'Detalle'];
    $write = static function (array $record) use ($columns, $file): void {
        $cells = [];
        foreach ($columns as $column) {
            $cell = $record[$column] ?? '';
            $cells[] = is_string($cell) && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/', $cell) ? "'" . $cell : $cell;
        }
        fputcsv($file, $cells, escape: '');
    };
    fputcsv($file, $columns, escape: '');
    if ($sessionWarning !== null) {
        $write(['Sección' => 'Sesiones', 'Fecha' => $week->format('Y-m-d'), 'Estado' => 'Datos incompletos', 'Detalle' => $sessionWarning]);
    }
    foreach ($rows as $row) {
        $write(['Sección' => 'Sesiones', 'Cuenta' => $row['owner'], 'Referencia' => $row['id'],
            'Nombre o recurso' => $row['title'], 'Estado' => $row['state'], 'Inicio' => $row['start']->format(DATE_ATOM),
            'Fin' => $row['end']->format(DATE_ATOM), 'Duración (min)' => $row['minutes'], 'Invitados' => $row['guests'],
            'Enlace Meet' => $row['meet']]);
    }
    foreach ($people as $person) {
        $write(['Sección' => 'Accesos', 'Cuenta' => $person['email'], 'Rol' => $person['role'],
            'Zoho habilitado' => (int) $person['zoho_allowed']]);
    }
    foreach ($audit as $entry) {
        $write(['Sección' => 'Auditoría', 'Fecha' => (new DateTimeImmutable($entry['recorded_at'], new DateTimeZone('UTC')))->format(DATE_ATOM),
            'Cuenta' => $entry['actor_email'], 'Acción' => $entry['action'], 'Referencia' => $entry['resource_id'],
            'Nombre o recurso' => $entry['resource_title'], 'Estado' => $entry['outcome'],
            'Solicitud' => $entry['request_id'], 'Detalle' => $entry['details_json']]);
    }
    fclose($file);
    exit;
}
