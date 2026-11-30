<?php
declare(strict_types=1);

$zentraPublicDir = __DIR__;
$zentraAppRoot = getenv('ZENTRA_APP_ROOT') ?: null;
if ($zentraAppRoot === null || !is_dir($zentraAppRoot . '/app')) {
    $zentraAppRoot = null;
    foreach ([
        dirname(__DIR__),
        dirname(__DIR__, 2) . '/apps/zentra',
    ] as $zentraCandidateRoot) {
        if (is_dir($zentraCandidateRoot . '/app')) {
            $zentraAppRoot = $zentraCandidateRoot;
            break;
        }
    }
}
if ($zentraAppRoot === null) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Zentra no encontró el directorio privado app/.');
}
if (!defined('ZENTRA_APP_ROOT')) {
    define('ZENTRA_APP_ROOT', $zentraAppRoot);
}
if (!defined('ZENTRA_PUBLIC_DIR')) {
    define('ZENTRA_PUBLIC_DIR', $zentraPublicDir);
}

require ZENTRA_APP_ROOT . '/app/services.php';
require ZENTRA_APP_ROOT . '/app/actions.php';
require ZENTRA_APP_ROOT . '/app/operations.php';
require ZENTRA_APP_ROOT . '/app/meetings.php';
require ZENTRA_APP_ROOT . '/app/zoho.php';
require ZENTRA_APP_ROOT . '/app/meeting-presenter.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self' https://accounts.google.com https://accounts.zoho.com; base-uri 'none'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');

$meetingCalendar ??= 'calendarApi';
$timezone = new DateTimeZone('America/Lima');
$now = new DateTimeImmutable('now', $timezone);
$error = null;
$notice = null;
$user = null;
$week = new DateTimeImmutable('monday this week', $timezone);
$rows = [];
$event = null;
$connected = false;
$page = 'agenda';
$status = 200;
$values = [];
$people = [];
$adminRows = [];
$auditRows = [];
$created = null;
$receipt = null;
$adminReturn = null;
$agendaReturn = null;
$quickLink = null;
$instantCreatedUrl = null;
$savedLinks = [];
$savedLinksTotal = 0;
$savedLinksAllTotal = 0;
$linksPage = 1;
$linksQuery = '';
$linkRequest = null;
$integrationStatus = null;
$integrationError = null;
$integrationState = 'disconnected';
$agendaError = null;
$agendaFilter = 'all';
$agendaQuery = '';
$agendaNextUrl = null;
$agendaPreviousUrl = null;
$agendaHasContinuation = false;
$requestTrace = bin2hex(random_bytes(8));
header('X-Request-ID: ' . $requestTrace);
$incompleteMeetings = false;
$onInvalidMeeting = static function (array $event) use (&$incompleteMeetings, $requestTrace): void {
    $incompleteMeetings = true;
    logRequestFailure(new DomainException('Evento inválido', 422), $requestTrace, 'present_event', 'google_calendar');
};
$provider = 'application';
$operation = 'bootstrap';

try {
    if (!is_file(ZENTRA_APP_ROOT . '/config.php')) {
        throw new RuntimeException('Falta config.php.');
    }

    $config = require ZENTRA_APP_ROOT . '/config.php';
    $base = parse_url($config['base_url']);
    if (($base['scheme'] ?? '') !== 'https' && !(
        ($base['scheme'] ?? '') === 'http' && in_array($base['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)
    )) {
        throw new RuntimeException('Zentra requiere HTTPS fuera de localhost.');
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_name('zentra_session');
    session_set_cookie_params([
        'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => str_starts_with($config['base_url'], 'https://'),
    ]);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $operation = 'connect';
    $db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $operation = 'load_session';
    if (isset($_SESSION['email']) && sessionExpired($_SESSION, time())) {
        $_SESSION = ['csrf' => bin2hex(random_bytes(32)), 'notice' => 'Tu sesión venció. Vuelve a iniciar sesión.'];
        session_regenerate_id(true);
    }
    if (isset($_SESSION['email'])) {
        $query = $db->prepare('SELECT email, role, zoho_allowed, user_id FROM users WHERE email = ? AND access_key = ?');
        $query->execute([$_SESSION['email'], $_SESSION['access_key'] ?? '']);
        $user = $query->fetch() ?: null;
        if (!$user || !loginProviderMatches($user, input($_SESSION, 'provider'), $config)) {
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            if ($user) {
                $_SESSION['notice'] = 'Vuelve a entrar con el proveedor asignado a tu cuenta.';
                $user = null;
            }
            session_regenerate_id(true);
        } else {
            $_SESSION['last_seen_at'] = time();
        }
    }
    $admin = ($user['role'] ?? '') === 'admin';
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'];
    $originFields = $method === 'POST' ? $_POST : $_GET;
    if ($admin && input($originFields, 'from') === 'admin') {
        $returnWeek = input($originFields, 'week');
        $adminReturn = '/?page=admin' . (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $returnWeek)
            ? '&week=' . rawurlencode($returnWeek) : '');
    }
    if ($user && input($originFields, 'from') === 'agenda') {
        $returnWeek = input($originFields, 'week');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $returnWeek)) {
            $returnWeek = localDate($returnWeek . 'T00:00', $timezone)->modify('monday this week')->format('Y-m-d');
            $agendaReturn = '/?page=agenda&week=' . $returnWeek;
        } else {
            $agendaReturn = '/?page=agenda';
        }
    }
    $liveAgenda = $method === 'GET' && input($_GET, 'page') === 'agenda' && input($_GET, 'agenda_live') === '1';
    if (!$liveAgenda) {
        $notice = $_SESSION['notice'] ?? null;
        unset($_SESSION['notice']);
    }

    if ($method === 'GET' && $path === ZOHO_CALLBACK) {
        $provider = 'zoho';
        $operation = 'oauth_callback';
        zohoCallback($db, $config, $zohoRequest ?? 'requestJson');
    }
    if ($method === 'GET' && ($path === LOGIN_CALLBACK || $path === CALENDAR_CALLBACK)) {
        if ($path === CALENDAR_CALLBACK && !$admin) {
            throw new DomainException('Solo un administrador puede conectar Calendar.');
        }
        $provider = $path === CALENDAR_CALLBACK ? 'google_calendar' : 'google_auth';
        $operation = 'oauth_callback';
        try {
            googleCallback($db, $config, $path);
        } catch (Throwable $failure) {
            if ($path !== CALENDAR_CALLBACK) {
                throw $failure;
            }
            logRequestFailure($failure, $requestTrace, $operation, $provider);
            $_SESSION['integration_error'] = $failure instanceof DomainException || $failure instanceof RemoteError
                ? $failure->getMessage()
                : 'No se pudo guardar la conexión con Google. Referencia: ' . $requestTrace;
            redirect('/?page=admin#integration');
        }
    }
    if ($path !== '/' || !in_array($method, ['GET', 'POST'], true)) {
        $status = 404;
        throw new DomainException('Página no encontrada.');
    }
    if ($method === 'POST') {
        if (!hash_equals($_SESSION['csrf'], input($_POST, 'csrf'))) {
            $status = 403;
            throw new DomainException('La sesión del formulario venció. Recarga la página.');
        }
        $action = input($_POST, 'action');
        if ($action === 'login_zoho' && !$user) {
            $provider = 'zoho';
            $operation = 'oauth_start';
            startZoho($config);
        }
        if ($action === 'login' && !$user) {
            startGoogle($config, false);
        }
        if (!$user) {
            $status = 403;
            throw new DomainException('Inicia sesión para continuar.');
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            redirect('/');
        }
        if ($action === 'connect' && $admin) {
            $provider = 'google_calendar';
            $operation = 'oauth_start';
            startGoogle($config, true);
        }
        if (in_array($action, ['add_user', 'revoke_user'], true) && $admin) {
            $page = 'admin';
            $email = strtolower(trim(input($_POST, 'email')));
            if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new DomainException('Ingresa un correo válido.');
            }
            $grant = $action === 'add_user';
            $operation = $action;
            $changed = changeAccountAccess($db, $user['email'], $email, $grant, $grant);
            $_SESSION['notice'] = $grant
                ? ($changed ? 'Cuenta autorizada.' : 'Esta cuenta ya tiene acceso')
                : 'Acceso revocado.';
            redirect('/?page=admin#hosts');
        }
        if ($admin && (in_array($action, ['create_link', 'delete_meet_link', 'clear_previous_meet_links'], true) || ($action === 'save' && input($_POST, 'id') === ''))) {
            $status = 403;
            throw new DomainException('Administración gestiona las reuniones. La creación está reservada a los miembros.');
        }
        if ($action === 'delete_meet_link') {
            $operation = 'delete_saved_meet_link';
            $removed = deleteSavedMeetLink($db, $user['user_id'], input($_POST, 'link_id'));
            $_SESSION['notice'] = $removed ? 'Enlace eliminado de tu historial.' : 'Ese enlace ya no estaba en tu historial.';
            redirect('/?page=agenda#saved-links-heading');
        }
        if ($action === 'clear_previous_meet_links') {
            $operation = 'clear_previous_meet_links';
            $removed = clearPreviousMeetLinks($db, $user['user_id']);
            $_SESSION['notice'] = $removed > 0 ? 'Enlaces anteriores eliminados del historial.' : 'No había enlaces anteriores para limpiar.';
            redirect('/?page=agenda#saved-links-heading');
        }
        if ($action === 'create_link') {
            $page = 'link';
            $requestId = input($_POST, 'link_request');
            $requests = &$_SESSION['link_requests'];
            if (!isset($requests[$requestId])) {
                throw new DomainException('Vuelve a abrir el formulario para crear el enlace.');
            }
            if ($requests[$requestId]['url'] === null) {
                [$operationId, $previous] = beginCreation($db, $user['email'], 'link', $user['user_id'] . ':' . $requestId, []);
                if ($previous === null) {
                    try {
                        $provider = 'google_calendar';
                        $operation = 'load_calendar_access';
                        $access = calendarAccess($db, $config) ?? throw new DomainException('Conecta primero la cuenta central.');
                    } catch (Throwable $failure) {
                        releaseRejectedCreation($db, $operationId);
                        throw $failure;
                    }
                    try {
                        $provider = 'google_meet';
                        $operation = 'create_space';
                        $previous = createMeetLink($access);
                    } catch (RemoteError $failure) {
                        if (in_array($failure->getCode(), [400, 401, 403, 404, 429], true)) {
                            releaseRejectedCreation($db, $operationId);
                            throw $failure;
                        }
                        throw new DomainException('Google pudo haber creado la sala. Zentra evitó repetir la solicitud.', 0, $failure);
                    }
                }
                saveMeetLink($db, $operationId, $user['user_id'], $previous);
                $requests[$requestId]['url'] = $previous;
            }
            $_SESSION['instant_created_url'] = $requests[$requestId]['url'];
            $_SESSION['notice'] = 'Enlace instantáneo creado.';
            redirect('/?page=agenda');
        }
        if ($action === 'save' || $action === 'cancel') {
            $page = $action === 'save' ? 'form' : 'agenda';
            $connected = true;
            $values = $_POST;
            if ($action === 'save') {
                $fields = [];
                foreach (['id', 'etag', 'request_id', 'title', 'description', 'start', 'end', 'attendees', 'location', 'transparency',
                    'guest_options', 'guest_modify', 'guest_invite', 'guest_see', 'conference_option', 'with_meet'] as $name) {
                    if (array_key_exists($name, $_POST)) {
                        $fields[$name] = input($_POST, $name);
                    }
                }
                $provider = 'google_calendar';
                $operation = 'save_meeting';
                $meetingId = saveMeeting($db, $config, $user, $timezone, $fields, $meetingCalendar);
                if (input($_POST, 'id') === '') {
                    $receipt = bin2hex(random_bytes(16));
                    $_SESSION['meeting_receipts'][$receipt] = $meetingId;
                    $_SESSION['meeting_receipts'] = array_slice($_SESSION['meeting_receipts'], -20, preserve_keys: true);
                    redirect('/?page=created&receipt=' . $receipt . ($adminReturn ? '&from=admin&week=' . rawurlencode(input($_POST, 'week')) : ''));
                }
                $_SESSION['notice'] = 'Reunión guardada en Google Calendar.';
                redirect($adminReturn ?? $agendaReturn ?? '/?' . http_build_query(['page' => 'agenda', 'week' => substr(input($_POST, 'start'), 0, 10)]));
            }
            $provider = 'google_calendar';
            $operation = 'cancel_meeting';
            cancelMeeting($db, $config, $user, input($_POST, 'id'), $meetingCalendar);
            $_SESSION['notice'] = 'La reunión ya no está en el calendario.';
            redirect($adminReturn ?? $agendaReturn ?? '/?page=agenda');
        }
        throw new DomainException('Acción no disponible.');
    }

    if ($user) {
        $requestedDate = input($_GET, 'week');
        if ($requestedDate !== '') {
            $week = localDate($requestedDate . 'T00:00', $timezone)->modify('monday this week');
        }
        $operation = 'load_calendar_connection';
        $permissionVersion = $db->query('SELECT permission_version FROM calendar_connection WHERE id = 1')->fetchColumn();
        $connected = $permissionVersion !== false;
        $integrationState = $connected ? 'saved' : 'disconnected';
        if ($connected && (int) $permissionVersion !== 1) {
            $integrationStatus = 'Requiere reconexión para aplicar los permisos reducidos.';
        }
        $requestedPage = input($_GET, 'page');
        $page = $requestedPage ?: ($admin ? 'admin' : 'agenda');
        if (!$admin && $page === 'agenda' && !$liveAgenda) {
            $instantCreatedUrl = meetUrl(['hangoutLink' => $_SESSION['instant_created_url'] ?? '']);
            unset($_SESSION['instant_created_url']);
            $linksQuery = mb_substr(trim(input($_GET, 'links_q')), 0, 100);
            $linksPage = max(1, min(10000, (int) input($_GET, 'links_page')));
            $operation = 'list_saved_meet_links';
            $savedLinksAllTotal = countSavedMeetLinks($db, $user['user_id']);
            $savedLinksTotal = $linksQuery !== '' ? countSavedMeetLinks($db, $user['user_id'], $linksQuery) : $savedLinksAllTotal;
            $linksTotalPages = max(1, (int) ceil($savedLinksTotal / 5));
            $linksPage = min($linksPage, $linksTotalPages);
            $savedLinks = savedMeetLinks($db, $user['user_id'], $linksPage, 5, $linksQuery);
        }
        if ($admin && $page === 'form' && input($_GET, 'id') === '') {
            $status = 403;
            $page = 'admin';
            throw new DomainException('La creación de reuniones está reservada a los miembros.');
        }
        if ($page === 'agenda-preview') {
            header('Content-Type: application/json; charset=utf-8');
            try {
                $items = $connected ? weekMeetings($db, $config, $user, $week, $meetingCalendar) : [];
                echo json_encode(array_map(static function (array $item) use ($admin, $adminReturn, $week): array {
                    return [
                        'title' => $item['title'],
                        'start' => $item['start_label'],
                        'time_range' => $item['time_range'],
                        'state' => $item['state'],
                        'calendar' => $item['calendar'],
                        'edit' => '/?page=form&id=' . rawurlencode($item['id'])
                            . ($adminReturn ? '&from=admin&week=' : '&from=agenda&week=') . $week->format('Y-m-d'),
                        'meet' => $item['meet'],
                    ];
                }, presentEvents($items, $now, $onInvalidMeeting)), JSON_THROW_ON_ERROR);
            } catch (Throwable $exception) {
                logRequestFailure($exception, $requestTrace, 'agenda_preview', 'google_calendar');
                http_response_code(502);
                echo '{"error":"No se pudo cargar la agenda."}';
            }
            exit;
        }
        if ($requestedPage === 'link' && isset($_SESSION['link_requests'][input($_GET, 'result')]['url'])) {
            $page = 'link';
            $quickLink = $_SESSION['link_requests'][input($_GET, 'result')]['url'];
        } elseif (in_array($requestedPage, ['created', 'meeting-status'], true)) {
            $receipt = input($_GET, 'receipt');
            $confirmedId = $_SESSION['meeting_receipts'][$receipt] ?? ($receipt === '' ? ($_SESSION['last_meeting'] ?? null) : null);
            if (!$confirmedId) {
                $page = 'agenda';
                $status = 404;
                throw new DomainException('Esta confirmación ya no está disponible. Consulta la agenda.');
            }
            $page = 'created';
            $created = [];
            try {
                $created = loadMeetingConfirmation($db, $config, $user, $confirmedId, $meetingCalendar);
            } catch (Throwable $failure) {
                logRequestFailure($failure, $requestTrace, 'meeting_confirmation_lookup', 'google_calendar');
            }
            if ($requestedPage === 'meeting-status') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(meetingConfirmation($created), JSON_THROW_ON_ERROR);
                exit;
            }
        } elseif (!$admin && $requestedPage === 'admin') {
            $status = 403;
            throw new DomainException('Acceso reservado al administrador.');
        } elseif ($page === 'admin' && $admin) {
            $operation = 'load_admin_access';
            $people = $db->query('SELECT email, role, zoho_allowed FROM users ORDER BY email')->fetchAll();
            $exportCsv = input($_GET, 'export') === 'csv';
            if (!$exportCsv) {
                $auditRows = recentActivityAudit($db);
            }
            if (!$exportCsv) {
                $integrationError = $_SESSION['integration_error'] ?? null;
                unset($_SESSION['integration_error']);
            }
            if ($connected) {
                try {
                    $access = calendarAccess($db, $config)
                        ?? throw new GoogleReconnectRequired('Conecta la cuenta central de Google.');
                    $calendar = $meetingCalendar($access, 'calendars/primary', timeoutMs: 5000);
                    requireMeetCompatibleCalendar($calendar);
                    $integrationStatus = 'Credencial válida y calendario compatible con Google Meet.';
                    $integrationState = 'connected';
                } catch (Throwable $failure) {
                    $needsAuthorization = $failure instanceof GoogleReconnectRequired
                        || in_array($failure->getCode(), [401, 403], true);
                    $integrationStatus = $failure instanceof GoogleReconnectRequired ? $failure->getMessage()
                        : ($needsAuthorization ? 'Google rechazó la credencial. Revisa los permisos de la cuenta central.'
                            : 'Google no está disponible temporalmente.');
                    $integrationState = $needsAuthorization ? 'reauthorize' : 'unavailable';
                    $agendaError = $integrationStatus;
                    logRequestFailure($failure->getPrevious() ?? $failure, $requestTrace, 'admin_google_check', 'google_calendar');
                }
                if ($integrationState === 'connected') {
                    try {
                        $adminRows = presentEvents(weekMeetings($db, $config, $user, $week, $meetingCalendar), $now, $onInvalidMeeting);
                    } catch (Throwable $failure) {
                        $agendaError = 'No se pudieron consultar las sesiones de la semana.';
                        if (in_array($failure->getCode(), [401, 403], true)) {
                            $integrationState = 'reauthorize';
                            $integrationStatus = 'Google rechazó el acceso a las reuniones. Revisa los permisos.';
                        }
                        logRequestFailure($failure, $requestTrace, 'admin_agenda_lookup', 'google_calendar');
                    }
                }
            }
            if ($exportCsv) {
                $sessionWarning = $agendaError ?? (!$connected ? 'Google Calendar no está conectado.'
                    : ($incompleteMeetings ? 'Google devolvió datos inválidos para algunas reuniones.' : null));
                exportAdminCsv($adminRows, $people, activityAudit($db), $week, $sessionWarning);
            }
        } elseif ($page === 'form' && $connected) {
            $id = input($_GET, 'id');
            if ($id !== '') {
                try {
                    $provider = 'google_calendar';
                    $operation = 'load_meeting_for_edit';
                    $event = loadMeetingForEdit($db, $config, $user, $id, $meetingCalendar);
                } catch (MeetingEditDenied $failure) {
                    $status = 403;
                    throw $failure;
                }
                if (!validEventTimes($event)) {
                    $onInvalidMeeting($event);
                    throw new DomainException('Google devolvió un horario inválido para esta reunión.');
                }
                $values = [
                    'id' => $id, 'etag' => $event['etag'] ?? '', 'title' => $event['summary'] ?? '',
                    'description' => $event['description'] ?? '',
                    'location' => $event['location'] ?? '',
                    'transparency' => $event['transparency'] ?? 'opaque',
                    'guest_options' => '1',
                    'guest_modify' => ($event['guestsCanModify'] ?? false) ? '1' : '0',
                    'guest_invite' => ($event['guestsCanInviteOthers'] ?? true) ? '1' : '0',
                    'guest_see' => ($event['guestsCanSeeOtherGuests'] ?? true) ? '1' : '0',
                    'start' => (new DateTimeImmutable($event['start']['dateTime']))->setTimezone($timezone)->format('Y-m-d\TH:i'),
                    'end' => (new DateTimeImmutable($event['end']['dateTime']))->setTimezone($timezone)->format('Y-m-d\TH:i'),
                    'attendees' => implode(', ', array_column($event['attendees'] ?? [], 'email')),
                ];
            } elseif ($integrationStatus === null) {
                $nextHour = (new DateTimeImmutable('now', $timezone))->modify('+1 hour');
                $start = $nextHour->setTime((int) $nextHour->format('H'), 0);
                $values = [
                    'attendees' => $user['email'],
                    'request_id' => bin2hex(random_bytes(16)), 'start' => $start->format('Y-m-d\TH:i'),
                    'end' => $start->modify('+1 hour')->format('Y-m-d\TH:i'),
                ];
            }
        } elseif ($page === 'agenda' && $connected) {
            $provider = 'google_calendar';
            $operation = 'load_agenda';
            $agendaFilter = input($_GET, 'agenda_filter') ?: 'all';
            $agendaQuery = trim(input($_GET, 'agenda_q'));
            if (!in_array($agendaFilter, ['all', 'today', 'upcoming'], true) || mb_strlen($agendaQuery) > 100) {
                throw new DomainException('Revisa los filtros de la agenda.');
            }
            $cursors = &$_SESSION['agenda_cursors'];
            $cursors = array_filter($cursors ?? [], static fn(array $entry): bool => $entry['expires'] > time());
            $cursorId = input($_GET, 'agenda_cursor');
            if ($cursorId !== '') {
                $state = $cursors[$cursorId] ?? null;
                if (!$state || $state['owner'] !== $user['user_id'] || $state['filter'] !== $agendaFilter || $state['query'] !== $agendaQuery) {
                    throw new DomainException('La paginación venció o cambió el filtro. Vuelve al inicio de la agenda.');
                }
            } else {
                $cursorId = bin2hex(random_bytes(16));
                $state = ['owner' => $user['user_id'], 'filter' => $agendaFilter, 'query' => $agendaQuery,
                    'as_of' => $now->format(DATE_RFC3339), 'scan' => [], 'back' => null, 'expires' => time() + 1800];
                $cursors[$cursorId] = $state;
            }
            $agendaPage = activeMeetingPage($db, $config, $user, new DateTimeImmutable($state['as_of']),
                $agendaFilter, $agendaQuery, $state['scan'], $meetingCalendar, $onInvalidMeeting);
            $rows = presentEvents($agendaPage['events'], $now, $onInvalidMeeting);
            $agendaPageUrl = static fn(string $id): string => '/?' . http_build_query([
                'page' => 'agenda', 'agenda_filter' => $agendaFilter, 'agenda_q' => $agendaQuery, 'agenda_cursor' => $id,
            ]) . '#summary-title';
            if ($state['back'] !== null && isset($cursors[$state['back']])) $agendaPreviousUrl = $agendaPageUrl($state['back']);
            if ($agendaPage['next'] !== null) {
                $nextId = bin2hex(random_bytes(16));
                $cursors[$nextId] = array_replace($state, ['scan' => $agendaPage['next'], 'back' => $cursorId]);
                $agendaNextUrl = $agendaPageUrl($nextId);
                $agendaHasContinuation = true;
            }
            $cursors = array_slice($cursors, -40, preserve_keys: true);
            if (!$liveAgenda) {
                $linkRequest = bin2hex(random_bytes(16));
                $_SESSION['link_requests'][$linkRequest] = ['url' => null];
                $_SESSION['link_requests'] = array_slice($_SESSION['link_requests'], -12, preserve_keys: true);
            }
        } elseif (!in_array($page, ['agenda', 'form'], true)) {
            $status = 404;
            throw new DomainException('Página no encontrada.');
        }
    }
} catch (DomainException | RemoteError $exception) {
    if ($provider !== 'application') {
        logRequestFailure($exception->getPrevious() ?? $exception, $requestTrace, $operation, $provider);
    }
    $error = $exception->getMessage();
    if ($status === 200) {
        $status = match (true) {
            $exception instanceof WriteLimitReached => 429,
            $exception instanceof MeetingVersionConflict => 409,
            $exception instanceof RemoteError => 502,
            default => 422,
        };
        if ($status === 429) {
            header('Retry-After: ' . (3600 - time() % 3600));
        }
    }
} catch (Throwable $exception) {
    logRequestFailure($exception, $requestTrace, $operation, $provider);
    $error = 'Zentra no pudo completar la operación. Revisa la configuración del servidor.';
    $status = 500;
}

http_response_code($status);
$renderBufferLevel = ob_get_level();
ob_start();
try {
    require ZENTRA_APP_ROOT . '/app/view.php';
    ob_end_flush();
} catch (Throwable $failure) {
    while (ob_get_level() > $renderBufferLevel) {
        ob_end_clean();
    }
    logRequestFailure($failure, $requestTrace, 'render_view', 'application');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Zentra no pudo mostrar la página. Referencia: ' . $requestTrace;
}
