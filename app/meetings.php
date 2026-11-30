<?php
declare(strict_types=1);

final class MeetingVersionConflict extends DomainException {}

final class MeetingEditDenied extends DomainException
{
}

function parseMeetingFields(array $fields, DateTimeZone $timezone): array
{
    $transparency = null;
    $title = trim(input($fields, 'title'));
    $description = trim(input($fields, 'description'));
    $location = trim(input($fields, 'location'));
    $start = localDate(input($fields, 'start'), $timezone);
    $end = localDate(input($fields, 'end'), $timezone);
    if ($title === '' || mb_strlen($title) > 200 || mb_strlen($description) > 3000 || $end <= $start) {
        throw new DomainException('Revisa el título, la descripción y el orden de las horas.');
    }
    $addresses = array_values(array_unique(array_filter(array_map(
        static fn(string $email): string => strtolower(trim($email)),
        preg_split('/[,;\r\n]+/', input($fields, 'attendees'))
    ))));
    if (count($addresses) > 50) {
        throw new DomainException('Puedes agregar hasta 50 invitados.');
    }
    foreach ($addresses as $address) {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Revisa los correos de los invitados.');
        }
    }
    if (array_key_exists('location', $fields) && mb_strlen($location) > 200) {
        throw new DomainException('La ubicación admite hasta 200 caracteres.');
    }
    if (array_key_exists('transparency', $fields)) {
        $transparency = input($fields, 'transparency');
        if (!in_array($transparency, ['opaque', 'transparent'], true)) {
            throw new DomainException('Selecciona una disponibilidad válida.');
        }
    }
    return compact('title', 'description', 'location', 'start', 'end', 'addresses', 'transparency');
}

function buildCalendarPayload(array $meeting, array $fields, string $role): array
{
    ['title' => $title, 'description' => $description, 'start' => $start, 'end' => $end,
        'addresses' => $addresses] = $meeting;
    $body = [
        'summary' => $title,
        'description' => $description,
        'start' => ['dateTime' => $start->format(DATE_RFC3339), 'timeZone' => $start->getTimezone()->getName()],
        'end' => ['dateTime' => $end->format(DATE_RFC3339), 'timeZone' => $start->getTimezone()->getName()],
        'attendees' => array_map(static fn(string $email): array => ['email' => $email], $addresses),
    ];
    if (array_key_exists('location', $fields)) {
        $body['location'] = $meeting['location'];
    }
    if (array_key_exists('transparency', $fields)) {
        $body['transparency'] = $meeting['transparency'];
    }
    $body += calendarGuestPermissions($role, $fields);
    return $body;
}

function buildNewCalendarEvent(array $body, array $user, string $id, array $fields): array
{
    $body['id'] = $id;
    $body['extendedProperties'] = ['private' => [
        'zentra_owner' => $user['email'],
        'zentra_owner_id' => $user['user_id'],
    ]];
    $withMeet = input($fields, 'conference_option') !== '1' || input($fields, 'with_meet') === '1';
    if ($withMeet) {
        $body['conferenceData'] = ['createRequest' => [
            'requestId' => $id,
            'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
        ]];
    } else {
        $body['extendedProperties']['private']['zentra_meet'] = 'off';
    }
    return $body;
}

function saveMeeting(PDO $db, array $config, array $user, DateTimeZone $timezone, array $fields, ?callable $calendar = null): string
{
    $calendar ??= 'calendarApi';
    $id = input($fields, 'id');
    $meeting = parseMeetingFields($fields, $timezone);
    $body = buildCalendarPayload($meeting, $fields, $user['role']);
    if ($id !== '') {
        return updateMeeting($db, $config, $user, $id, $body, $meeting['addresses'], $calendar, input($fields, 'etag'));
    }
    return createMeeting($db, $config, $user, $fields, $body, count($meeting['addresses']), $calendar);
}

function updateMeeting(PDO $db, array $config, array $user, string $id, array $body, array $addresses, callable $calendar, string $etag): string
{
    $query = '?conferenceDataVersion=1&sendUpdates=all';
    $access = calendarAccess($db, $config) ?? throw new DomainException('Conecta primero el calendario central.');
    $path = eventPath($id);
    $existing = $calendar($access, $path);
    if (!canManage($existing, $user)) {
        throw new DomainException('No tienes acceso para editar esta reunión.');
    }
    if (!preg_match('/\A"[\x21\x23-\x7e]{1,250}"\z/', $etag) || ($existing['etag'] ?? null) !== $etag) {
        throw new MeetingVersionConflict('La reunión cambió o su versión venció. Vuelve a abrirla antes de guardar.');
    }
    $existingGuests = array_column($existing['attendees'] ?? [], null, 'email');
    $body['attendees'] = array_map(static fn(string $email): array =>
        isset($existingGuests[$email]['responseStatus'])
            ? ['email' => $email, 'responseStatus' => $existingGuests[$email]['responseStatus']]
            : ['email' => $email], $addresses);
    chargeWriteBudget($db, $user['email'], 'edit', count($addresses));
    try {
        auditedCalendarChange($db, $user, 'meeting_updated', $id, $body['summary'],
            ['before' => auditMeetingSnapshot($existing), 'after' => auditMeetingSnapshot($body)],
            static fn() => $calendar($access, $path . $query, 'PATCH', $body, ifMatch: $etag));
    } catch (RemoteError $failure) {
        if ($failure->getCode() === 412) {
            throw new MeetingVersionConflict('Otra edición cambió la reunión. Vuelve a abrirla antes de guardar.', 0, $failure);
        }
        throw $failure;
    }
    return $id;
}

function createMeeting(PDO $db, array $config, array $user, array $fields, array $body, int $guestCount, callable $calendar): string
{
    $query = '?conferenceDataVersion=1&sendUpdates=all';
    $requestId = input($fields, 'request_id');
    if (!preg_match('/\A[a-f0-9]{32}\z/', $requestId)) {
        throw new DomainException('Abre de nuevo el formulario de reunión.');
    }
    $ownerId = $user['user_id'];
    $scopedRequestId = $ownerId . ':' . $requestId;
    $id = hash('sha256', $scopedRequestId);
    $body = buildNewCalendarEvent($body, $user, $id, $fields);
    [$operationId, $previous] = beginCreation($db, $user['email'], 'event', $scopedRequestId, $body, $guestCount);
    if ($previous !== null) {
        return $previous;
    }
    try {
        $access = calendarAccess($db, $config) ?? throw new DomainException('Conecta primero el calendario central.');
    } catch (Throwable $error) {
        releaseRejectedCreation($db, $operationId);
        throw $error;
    }
    $requestProof = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
    $body['extendedProperties']['private']['zentra_request'] = $requestProof;
    auditedCalendarChange($db, $user, 'meeting_created', $id, $body['summary'],
        ['after' => auditMeetingSnapshot($body)], static function () use ($calendar, $access, $query, $body, $db, $operationId, $id, $user, $requestProof): void {
        try {
            $calendar($access, 'calendars/primary/events' . $query, 'POST', $body);
        } catch (RemoteError $error) {
            if ($error->getCode() !== 409) {
                if (in_array($error->getCode(), [400, 401, 403, 404, 429], true)) {
                    releaseRejectedCreation($db, $operationId);
                }
                throw $error;
            }
            $existing = $calendar($access, eventPath($id));
            if (!ownsEvent($existing, $user)
                || ($existing['extendedProperties']['private']['zentra_request'] ?? '') !== $requestProof) {
                throw new DomainException('Existe un evento con ese identificador. Revisa la agenda antes de repetirlo.');
            }
        }
        }, 'meeting:create:' . $id, static fn() => finishCreation($db, $operationId, $id));
    return $id;
}

function cancelMeeting(PDO $db, array $config, array $user, string $id, ?callable $calendar = null): void
{
    $calendar ??= 'calendarApi';
    $path = eventPath($id);
    $access = calendarAccess($db, $config) ?? throw new DomainException('Conecta primero el calendario central.');
    try {
        $target = $calendar($access, $path);
        if (!canManage($target, $user)) {
            throw new DomainException('No tienes acceso para cancelar esta reunión.');
        }
        chargeWriteBudget($db, $user['email'], 'cancel');
        auditedCalendarChange($db, $user, 'meeting_cancelled', $id, $target['summary'] ?? 'Reunión',
            ['before' => auditMeetingSnapshot($target)],
            static fn() => $calendar($access, $path . '?sendUpdates=all', 'DELETE'));
    } catch (RemoteError $remote) {
        if (!in_array($remote->getCode(), [404, 410], true)) {
            throw $remote;
        }
    }
}

function loadMeetingConfirmation(PDO $db, array $config, array $user, string $id, ?callable $calendar = null): array
{
    $calendar ??= 'calendarApi';
    $access = calendarAccess($db, $config);
    if (!$access) {
        return [];
    }
    $event = $calendar($access, eventPath($id));
    return canManage($event, $user) ? $event : [];
}

function loadMeetingForEdit(PDO $db, array $config, array $user, string $id, ?callable $calendar = null): array
{
    $calendar ??= 'calendarApi';
    $access = calendarAccess($db, $config) ?? throw new DomainException('Conecta primero el calendario central.');
    $event = $calendar($access, eventPath($id));
    if (!canManage($event, $user)) {
        throw new MeetingEditDenied('No tienes acceso para editar esta reunión.');
    }
    return $event;
}

function weekMeetings(PDO $db, array $config, array $user, DateTimeImmutable $week, ?callable $calendar = null): array
{
    $calendar ??= 'calendarApi';
    $deadline = hrtime(true) + 15_000_000_000;
    $access = calendarAccess($db, $config);
    if (!$access) {
        return [];
    }
    $params = [
        'singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => 100,
        'timeMin' => $week->format(DATE_RFC3339), 'timeMax' => $week->modify('+7 days')->format(DATE_RFC3339),
    ];
    if ($user['role'] !== 'admin') {
        $params['privateExtendedProperty'] = 'zentra_owner_id=' . $user['user_id'];
    }
    $events = [];
    do {
        $remainingMs = (int) (($deadline - hrtime(true)) / 1_000_000);
        if ($remainingMs < 1) {
            throw new RemoteError('Google tardó demasiado al cargar la agenda.', 504);
        }
        $result = $calendar($access, 'calendars/primary/events?' . http_build_query($params), timeoutMs: $remainingMs);
        foreach ($result['items'] ?? [] as $item) {
            if (isset($item['start']['dateTime'], $item['end']['dateTime']) && canManage($item, $user)) {
                $events[] = $item;
            }
        }
        $params['pageToken'] = $result['nextPageToken'] ?? null;
    } while ($params['pageToken'] !== null);
    return $events;
}

/** Normalize the text indexed by Agenda without sending search terms to Google. */
function agendaSearchText(string $value): string
{
    return strtr(mb_strtolower($value, 'UTF-8'), [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
    ]);
}

/** Fetch at most five visible events, scanning at most three remote pages per request.
 * The continuation retains a remote page and offset, including sparse search results.
 * No future horizon is imposed; recurring series can be traversed without expansion in memory.
 */
function activeMeetingPage(PDO $db, array $config, array $user, DateTimeImmutable $now,
    string $filter = 'all', string $query = '', array $cursor = [], ?callable $calendar = null, ?callable $onInvalid = null): array
{
    $calendar ??= 'calendarApi';
    if (!in_array($filter, ['all', 'today', 'upcoming'], true) || mb_strlen($query) > 100) {
        throw new DomainException('Revisa los filtros de la agenda.');
    }
    $access = calendarAccess($db, $config);
    if (!$access) return ['events' => [], 'next' => null];
    $deadline = hrtime(true) + 10_000_000_000;
    $tomorrow = $now->modify('tomorrow')->setTime(0, 0);
    $params = [
        'singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => 50,
        'timeMin' => ($filter === 'upcoming' ? $tomorrow : $now)->format(DATE_RFC3339),
    ];
    if ($filter === 'today') $params['timeMax'] = $tomorrow->format(DATE_RFC3339);
    if ($user['role'] !== 'admin') $params['privateExtendedProperty'] = 'zentra_owner_id=' . $user['user_id'];
    $token = $cursor['token'] ?? null;
    $offset = $cursor['offset'] ?? 0;
    $events = [];
    $needle = agendaSearchText(trim($query));
    for ($page = 0; $page < 3; $page++) {
        $remainingMs = (int) (($deadline - hrtime(true)) / 1_000_000);
        if ($remainingMs < 1) {
            return ['events' => $events, 'next' => ['token' => $token, 'offset' => $offset]];
        }
        if ($token !== null) $params['pageToken'] = $token;
        else unset($params['pageToken']);
        try {
            $result = $calendar($access, 'calendars/primary/events?' . http_build_query($params), timeoutMs: $remainingMs);
        } catch (RemoteError $failure) {
            if ($failure->getCode() === 410) {
                throw new DomainException('La paginación de Google venció. Vuelve al inicio de la agenda.', 0, $failure);
            }
            throw $failure;
        }
        $items = $result['items'] ?? [];
        $nextToken = $result['nextPageToken'] ?? null;
        for ($i = $offset, $count = count($items); $i < $count; $i++) {
            $item = $items[$i];
            if (($item['status'] ?? '') === 'cancelled'
                || !isset($item['start']['dateTime'], $item['end']['dateTime']) || !canManage($item, $user)) continue;
            if (!validEventTimes($item)) {
                if ($onInvalid) {
                    $onInvalid($item);
                }
                continue;
            }
            $start = (new DateTimeImmutable($item['start']['dateTime']))->setTimezone($now->getTimezone());
            $end = new DateTimeImmutable($item['end']['dateTime']);
            if ($end <= $now || ($filter === 'today' && $start >= $tomorrow)
                || ($filter === 'upcoming' && $start < $tomorrow)) continue;
            $search = implode(' ', [$item['summary'] ?? '', meetUrl($item) ?? '', $item['htmlLink'] ?? '',
                ...array_column($item['attendees'] ?? [], 'email')]);
            if ($needle !== '' && !str_contains(agendaSearchText($search), $needle)) continue;
            $events[] = $item;
            if (count($events) === 5) {
                $next = $i + 1 < $count ? ['token' => $token, 'offset' => $i + 1]
                    : ($nextToken !== null ? ['token' => $nextToken, 'offset' => 0] : null);
                return ['events' => $events, 'next' => $next];
            }
        }
        if ($nextToken === null) return ['events' => $events, 'next' => null];
        $token = $nextToken;
        $offset = 0;
    }
    return ['events' => $events, 'next' => ['token' => $token, 'offset' => 0]];
}
