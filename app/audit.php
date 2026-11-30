<?php
declare(strict_types=1);

/** Snapshot only business fields; never retain credentials, descriptions or guest addresses. */
function auditMeetingSnapshot(array $event): array
{
    return [
        'title' => $event['summary'] ?? '',
        'start' => $event['start']['dateTime'] ?? null,
        'end' => $event['end']['dateTime'] ?? null,
        'guest_count' => count($event['attendees'] ?? []),
    ];
}

/** Persist an attempt before a remote write. Stable keys deduplicate creation retries. */
function beginActivityAudit(PDO $db, array $user, string $action, string $resourceId, string $title, array $details = [], ?string $stableKey = null): string
{
    $key = hash('sha256', $stableKey ?? bin2hex(random_bytes(32)));
    $trace = $GLOBALS['requestTrace'] ?? '';
    if (!is_string($trace) || !preg_match('/\A[a-f0-9]{16}\z/', $trace)) $trace = bin2hex(random_bytes(8));
    $query = $db->prepare('INSERT INTO activity_audit
        (event_key, actor_id, actor_email, action, resource_id, resource_title, request_id, details_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE event_key = VALUES(event_key)');
    $query->execute([$key, $user['user_id'] ?? null, $user['email'], $action, $resourceId,
        mb_substr($title, 0, 512), $trace, json_encode($details, JSON_THROW_ON_ERROR)]);
    return $key;
}

/** Keep uncertain remote outcomes distinct from confirmed changes. */
function finishActivityAudit(PDO $db, string $key, string $outcome): void
{
    if (!in_array($outcome, ['confirmed', 'failed', 'uncertain'], true)) throw new InvalidArgumentException('Estado de auditoría inválido.');
    $db->prepare("UPDATE activity_audit SET outcome = ?, completed_at = UTC_TIMESTAMP(6)
        WHERE event_key = ? AND outcome <> 'confirmed'")->execute([$outcome, $key]);
}

/** Wrap authorized Calendar writes; a DB outage before the attempt prevents the remote write. */
function auditedCalendarChange(PDO $db, array $user, string $action, string $resourceId, string $title, array $details, callable $write, ?string $stableKey = null, ?callable $afterConfirm = null): void
{
    $key = beginActivityAudit($db, $user, $action, $resourceId, $title, $details, $stableKey);
    try {
        $write();
    } catch (Throwable $failure) {
        $outcome = $failure instanceof DomainException || ($failure instanceof RemoteError && in_array($failure->getCode(), [400, 401, 403, 404, 410, 412, 429], true))
            ? 'failed' : 'uncertain';
        try { finishActivityAudit($db, $key, $outcome); }
        catch (Throwable $auditFailure) { logRequestFailure($auditFailure, $GLOBALS['requestTrace'] ?? 'audit', 'record_outcome', 'mariadb'); }
        throw $failure;
    }
    $db->beginTransaction();
    try {
        if ($afterConfirm) $afterConfirm();
        finishActivityAudit($db, $key, 'confirmed');
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        // The previously committed pending attempt survives a post-Calendar DB failure.
        throw $failure;
    }
}

/** Record local changes inside the same transaction as their business write. */
function confirmedLocalActivity(PDO $db, array $user, string $action, string $resourceId, string $title, array $details = [], ?string $stableKey = null): void
{
    $key = beginActivityAudit($db, $user, $action, $resourceId, $title, $details, $stableKey);
    finishActivityAudit($db, $key, 'confirmed');
}

/** Merge immutable access history with new meeting/link activity without fabricating old events. */
function recentActivityAudit(PDO $db): array
{
    return iterator_to_array(activityAudit($db, true), false);
}

/** Iterate the unified audit, optionally limited to the dashboard window. */
function activityAudit(PDO $db, bool $recentOnly = false): iterable
{
    $statement = $db->query("SELECT recorded_at, actor_email, action, resource_id, resource_title, outcome, request_id, details_json, category FROM (
        SELECT recorded_at, actor_email, action, resource_id, resource_title, outcome, request_id, details_json,
            CASE WHEN action LIKE 'meeting_%' THEN 'meeting' ELSE 'link' END AS category, id AS sort_id, 1 AS source_order
        FROM activity_audit
        UNION ALL
        SELECT recorded_at, actor_email, action, target_email AS resource_id, target_email AS resource_title,
            'confirmed' AS outcome, '' AS request_id, '{}' AS details_json, 'access' AS category, id AS sort_id, 0 AS source_order
        FROM access_audit
    ) AS history ORDER BY recorded_at DESC, source_order DESC, sort_id DESC" . ($recentOnly ? " LIMIT 100" : ""));
    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
        yield $row;
    }
}
