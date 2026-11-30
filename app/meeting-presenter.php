<?php
declare(strict_types=1);

function formatShortMonth(int $month): string
{
    static $months = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    return $months[$month] ?? '';
}

function formatShortWeekday(int $dayOfWeek): string
{
    static $days = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
    return $days[$dayOfWeek] ?? '';
}

function formatDurationLabel(int $minutes): string
{
    if ($minutes < 60) {
        return $minutes . ' min';
    }
    $hours = intdiv($minutes, 60);
    $remainder = $minutes % 60;
    return $remainder > 0 ? "{$hours} h {$remainder} min" : "{$hours} h";
}

/** Check that a timed event has valid, ordered provider timestamps. */
function validEventTimes(array $event): bool
{
    $dates = [];
    foreach (['start', 'end'] as $field) {
        $value = $event[$field]['dateTime'] ?? null;
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?\z/', $value)) {
            return false;
        }
        try {
            $dates[] = new DateTimeImmutable($value);
            if (DateTimeImmutable::getLastErrors() !== false) {
                return false;
            }
        } catch (Exception) {
            return false;
        }
    }
    return $dates[0] < $dates[1];
}

function presentEvents(array $events, DateTimeImmutable $now, ?callable $onInvalid = null): array
{
    $events = array_values(array_filter($events, static function (array $event) use ($onInvalid): bool {
        if (validEventTimes($event) && is_string($event['id'] ?? null)) {
            return true;
        }
        if ($onInvalid) {
            $onInvalid($event);
        }
        return false;
    }));
    $todayKey = $now->format('Y-m-d');
    $tomorrowKey = $now->modify('+1 day')->format('Y-m-d');
    return array_map(static function (array $event) use ($now, $todayKey, $tomorrowKey): array {
        $zone = $now->getTimezone();
        $start = (new DateTimeImmutable($event['start']['dateTime']))->setTimezone($zone);
        $end = (new DateTimeImmutable($event['end']['dateTime']))->setTimezone($zone);
        $day = $start->format('Y-m-d');
        $startLabel = $start->format('d/m · H:i');
        $minutes = (int) (($end->getTimestamp() - $start->getTimestamp()) / 60);
        $hourRange = $start->format('H:i') . ' – ' . $end->format($end->format('Y-m-d') === $day ? 'H:i' : 'd/m H:i');
        $calendar = $event['htmlLink'] ?? null;
        if (!is_string($calendar) || !preg_match('~\Ahttps://(?:calendar\.google\.com/|www\.google\.com/calendar/)[^\x00-\x20\x7f]*\z~', $calendar)) {
            $calendar = null;
        }
        $isTodayBucket = $day <= $todayKey;
        $groupKey = $isTodayBucket ? $todayKey : $day;
        $shortMonth = formatShortMonth((int) $start->format('n'));
        $shortWeekday = formatShortWeekday((int) $start->format('w'));
        $yearSuffix = $start->format('Y') !== $now->format('Y') ? ' ' . $start->format('Y') : '';
        $groupLabel = match (true) {
            $isTodayBucket => 'HOY · ' . $now->format('j') . ' ' . mb_strtoupper(formatShortMonth((int) $now->format('n')), 'UTF-8'),
            $day === $tomorrowKey => 'MAÑANA · ' . $start->format('j') . ' ' . mb_strtoupper($shortMonth, 'UTF-8'),
            default => mb_strtoupper($shortWeekday, 'UTF-8') . ' ' . $start->format('j') . ' ' . mb_strtoupper($shortMonth, 'UTF-8') . $yearSuffix,
        };
        $nextBadge = match (true) {
            $isTodayBucket => 'Hoy · ' . $start->format('H:i'),
            $day === $tomorrowKey => 'Mañana · ' . $start->format('H:i'),
            default => $shortWeekday . ' ' . $start->format('j') . ' ' . $shortMonth . ' · ' . $start->format('H:i'),
        };
        $createdDayPrefix = match (true) {
            $day === $todayKey => 'Hoy, ' . $start->format('j') . ' ' . $shortMonth,
            $day === $tomorrowKey => 'Mañana, ' . $start->format('j') . ' ' . $shortMonth,
            default => $shortWeekday . ', ' . $start->format('j') . ' ' . $shortMonth . $yearSuffix,
        };
        return [
            'id' => $event['id'],
            'title' => $event['summary'] ?? 'Reunión',
            'owner' => eventOwner($event),
            'start' => $start,
            'end' => $end,
            'minutes' => $minutes,
            'duration_label' => formatDurationLabel($minutes),
            'hour_range' => $hourRange,
            'guests' => count($event['attendees'] ?? []),
            'state' => $start > $now ? 'Programada' : ($end > $now ? 'En horario' : 'Finalizada por horario'),
            'start_label' => $startLabel,
            'time_range' => $startLabel . ' – ' . $end->format($end->format('Y-m-d') === $day ? 'H:i' : 'd/m H:i'),
            'today' => $day === $todayKey,
            'upcoming' => $start > $now,
            'agenda_bucket' => $isTodayBucket ? 'today' : 'upcoming',
            'group_key' => $groupKey,
            'group_label' => $groupLabel,
            'group_is_today' => $isTodayBucket,
            'next_badge' => $nextBadge,
            'created_time_label' => $createdDayPrefix . ' · ' . $hourRange . ' · Lima',
            'recurring' => isset($event['recurringEventId']) || !empty($event['recurrence']),
            'guest_emails' => array_column($event['attendees'] ?? [], 'email'),
            'calendar' => $calendar,
            'meet' => meetUrl($event),
        ];
    }, $events);
}
