<?php
declare(strict_types=1);

final class WriteLimitReached extends DomainException
{
}

function sessionExpired(array $session, int $now): bool
{
    $issued = $session['issued_at'] ?? 0;
    $last = $session['last_seen_at'] ?? 0;
    return $now - $issued >= 28800 || $now - $last >= 1800;
}

function reserveWriteBudget(PDO $db, string $email, string $kind, int $guests): void
{
    $window = intdiv(time(), 3600) * 3600;
    $rules = [
        ['global:' . $kind, 1, 60],
        ['account:' . $kind . ':' . $email, 1, 10],
    ];
    if ($guests > 0) {
        $rules[] = ['global:guests', $guests, 300];
        $rules[] = ['account:guests:' . $email, $guests, 100];
    }
    $ensure = $db->prepare('INSERT INTO operation_limits (bucket, window_start, used) VALUES (?, ?, 0)
        ON DUPLICATE KEY UPDATE bucket = VALUES(bucket)');
    $read = $db->prepare('SELECT window_start, used FROM operation_limits WHERE bucket = ? FOR UPDATE');
    $write = $db->prepare('UPDATE operation_limits SET window_start = ?, used = ? WHERE bucket = ?');
    foreach ($rules as [$key, $cost, $limit]) {
        $bucket = hash('sha256', $key);
        $ensure->execute([$bucket, $window]);
        $read->execute([$bucket]);
        $entry = $read->fetch(PDO::FETCH_ASSOC);
        $used = (int) $entry['window_start'] === $window ? (int) $entry['used'] : 0;
        if ($used + $cost > $limit) {
            throw new WriteLimitReached('Se alcanzó el límite de esta hora. Inténtalo al comenzar la siguiente.');
        }
        $write->execute([$window, $used + $cost, $bucket]);
    }
}

/**
 * Reserve each new request once. Calendar can retry a stale operation because
 * the remote event ID is stable. Meet has no such ID, so uncertain calls stop.
 */
function beginCreation(PDO $db, string $email, string $kind, string $requestId, array $payload, int $guests = 0): array
{
    $id = hash('sha256', $kind . ':' . $email . ':' . $requestId);
    $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    $now = time();
    $db->beginTransaction();
    try {
        $insert = $db->prepare('INSERT IGNORE INTO creation_operations (id, payload_hash, started_at) VALUES (?, ?, ?)');
        $insert->execute([$id, $hash, $now]);
        if ($insert->rowCount()) {
            reserveWriteBudget($db, $email, $kind, $guests);
            $result = null;
        } else {
            $read = $db->prepare('SELECT payload_hash, started_at, result FROM creation_operations WHERE id = ? FOR UPDATE');
            $read->execute([$id]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!hash_equals($row['payload_hash'], $hash)) {
                throw new DomainException('Este envío ya se usó con otros datos. Abre un formulario nuevo.');
            }
            $result = $row['result'];
            if ($result === null) {
                if ($kind !== 'event' || $now - (int) $row['started_at'] < 60) {
                    throw new DomainException($kind === 'event'
                        ? 'El envío anterior sigue pendiente. Espera un minuto antes de reintentar.'
                        : 'Google pudo haber creado la sala. Zentra evitó repetir la misma solicitud.');
                }
                $db->prepare('UPDATE creation_operations SET started_at = ? WHERE id = ?')->execute([$now, $id]);
            }
        }
        $db->commit();
        return [$id, $result];
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function finishCreation(PDO $db, string $id, string $result): void
{
    $db->prepare('UPDATE creation_operations SET result = ? WHERE id = ?')->execute([$result, $id]);
}

function releaseRejectedCreation(PDO $db, string $id): void
{
    $db->prepare('DELETE FROM creation_operations WHERE id = ? AND result IS NULL')->execute([$id]);
}


function chargeWriteBudget(PDO $db, string $email, string $kind, int $guests = 0): void
{
    $db->beginTransaction();
    try {
        reserveWriteBudget($db, $email, $kind, $guests);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function meetingConfirmation(array $event): array
{
    $url = meetUrl($event);
    $state = match (true) {
        $url !== null => 'ready',
        !$event => 'unknown',
        ($event['extendedProperties']['private']['zentra_meet'] ?? '') === 'off' => 'off',
        ($event['conferenceData']['createRequest']['status']['statusCode'] ?? '') === 'failure' => 'failed',
        default => 'pending',
    };
    return ['state' => $state, 'url' => $url];
}

function saveMeetLink(PDO $db, string $operationId, string $userId, string $url): void
{
    if (meetUrl(['hangoutLink' => $url]) === null) {
        throw new DomainException('Google no devolvió un enlace de Meet válido.');
    }
    $db->beginTransaction();
    try {
        $insert = $db->prepare('INSERT IGNORE INTO meet_links (id, user_id, meeting_url, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())');
        $insert->execute([$operationId, $userId, $url]);
        $read = $db->prepare('SELECT user_id, meeting_url FROM meet_links WHERE id = ?');
        $read->execute([$operationId]);
        $saved = $read->fetch(PDO::FETCH_ASSOC);
        if (!$saved || $saved['user_id'] !== $userId || $saved['meeting_url'] !== $url) {
            throw new DomainException('No se pudo verificar la propiedad del enlace.');
        }
        $actorQuery = $db->prepare('SELECT email FROM users WHERE user_id = ?');
        $actorQuery->execute([$userId]);
        $actorEmail = $actorQuery->fetchColumn();
        if (!is_string($actorEmail)) throw new DomainException('La cuenta ya no tiene acceso.');
        confirmedLocalActivity($db, ['user_id' => $userId, 'email' => $actorEmail], 'link_created', $operationId, $url, [], 'link:create:' . $operationId);
        finishCreation($db, $operationId, $url);
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}

function savedMeetLinks(PDO $db, string $userId, int $page = 1, int $limit = 5, string $query = ''): array
{
    $limit = max(1, min($limit, 100));
    $offset = (max(1, min($page, 10000)) - 1) * $limit;
    if ($query !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
        $read = $db->prepare('SELECT id, meeting_url, created_at FROM meet_links
            WHERE user_id = ? AND LOWER(meeting_url) LIKE LOWER(?) ESCAPE \'\\\\\'
            ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $read->execute([$userId, $like]);
        return $read->fetchAll(PDO::FETCH_ASSOC);
    }
    $read = $db->prepare('SELECT id, meeting_url, created_at FROM meet_links WHERE user_id = ?
        ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    $read->execute([$userId]);
    return $read->fetchAll(PDO::FETCH_ASSOC);
}

function countSavedMeetLinks(PDO $db, string $userId, string $query = ''): int
{
    if ($query !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
        $count = $db->prepare('SELECT COUNT(*) FROM meet_links
            WHERE user_id = ? AND LOWER(meeting_url) LIKE LOWER(?) ESCAPE \'\\\\\'');
        $count->execute([$userId, $like]);
        return (int) $count->fetchColumn();
    }
    $count = $db->prepare('SELECT COUNT(*) FROM meet_links WHERE user_id = ?');
    $count->execute([$userId]);
    return (int) $count->fetchColumn();
}

/** Delete only the caller's saved link and commit its audit entry atomically. */
function deleteSavedMeetLink(PDO $db, string $userId, string $linkId): bool
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $linkId)) throw new DomainException('Identificador de enlace inválido.');
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT l.meeting_url, u.email FROM meet_links l JOIN users u ON u.user_id = l.user_id WHERE l.id = ? AND l.user_id = ? FOR UPDATE');
        $query->execute([$linkId, $userId]);
        $link = $query->fetch(PDO::FETCH_ASSOC);
        if (!$link) { $db->commit(); return false; }
        $db->prepare('DELETE FROM meet_links WHERE id = ? AND user_id = ?')->execute([$linkId, $userId]);
        confirmedLocalActivity($db, ['user_id' => $userId, 'email' => $link['email']], 'link_removed', $linkId, $link['meeting_url']);
        $db->commit();
        return true;
    } catch (Throwable $failure) { $db->rollBack(); throw $failure; }
}

/** Clear older local links, retaining the latest and recording the affected count. */
function clearPreviousMeetLinks(PDO $db, string $userId): int
{
    $db->beginTransaction();
    try {
        $read = $db->prepare('SELECT l.id, u.email FROM meet_links l JOIN users u ON u.user_id = l.user_id
            WHERE l.user_id = ? ORDER BY l.created_at DESC, l.id DESC FOR UPDATE');
        $read->execute([$userId]);
        $links = $read->fetchAll(PDO::FETCH_ASSOC);
        if (count($links) < 2) { $db->commit(); return 0; }
        $delete = $db->prepare('DELETE FROM meet_links WHERE user_id = ? AND id <> ?');
        $delete->execute([$userId, $links[0]['id']]);
        $removed = $delete->rowCount();
        if ($removed) confirmedLocalActivity($db, ['user_id' => $userId, 'email' => $links[0]['email']],
            'links_cleared', $userId, 'Limpieza de enlaces anteriores', ['removed_count' => $removed]);
        $db->commit();
        return $removed;
    } catch (Throwable $failure) { $db->rollBack(); throw $failure; }
}
