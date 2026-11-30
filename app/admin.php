<?php
$weekQuery = '&amp;week=' . h($week->format('Y-m-d'));
$stateLabels = ['En horario', 'Programada', 'Finalizada por horario'];
$owners = array_values(array_unique(array_column($adminRows, 'owner')));
sort($owners, SORT_NATURAL | SORT_FLAG_CASE);
$guestTotal = array_sum(array_column($adminRows, 'guests'));
$stateCounts = array_count_values(array_column($adminRows, 'state'));
$dataReady = $connected && !$error && !$agendaError;
$googleStateLabel = match ($integrationState) {
    'connected' => 'Conectado', 'reauthorize' => 'Reconectar', 'unavailable' => 'Sin comprobar',
    'saved' => 'Pendiente de comprobar', default => 'Sin conectar',
};
$sessionGroups = [];
$sortedSessions = $adminRows;
usort($sortedSessions, static function (array $a, array $b) use ($now): int {
    $aFinished = $a['end'] <= $now;
    $bFinished = $b['end'] <= $now;
    if ($aFinished !== $bFinished) return $aFinished <=> $bFinished;
    return $aFinished ? $b['start'] <=> $a['start'] : $a['start'] <=> $b['start'];
});
foreach ($sortedSessions as $row) {
    $key = $row['start']->format('Y-m-d');
    $sessionGroups[$key][] = $row;
}
?>
<div class="admin-content admin-editorial" data-admin-workspace>
    <div class="admin-heading editorial-heading">
        <div class="admin-title-tabs">
            <h1 id="admin-heading" class="sr-only">Panel de gestión</h1>
            <nav class="admin-section-tabs" aria-label="Secciones de administración" data-admin-tabs>
                <a id="admin-tab-sessions" href="#admin-sessions" data-admin-tab="admin-sessions">Sesiones</a>
                <a id="admin-tab-hosts" href="#hosts" data-admin-tab="hosts">Accesos</a>
                <a id="admin-tab-audit" href="#audit" data-admin-tab="audit">Auditoría</a>
            </nav>
        </div>
        <div class="actions editorial-top-actions">
            <form id="integration" method="post" action="/" target="_blank" rel="noopener">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <button class="button google-integration-trigger google-state-<?= h($integrationState) ?>" name="action" value="connect"
                        aria-label="Google: <?= h($googleStateLabel) ?>. Autorizar en otra pestaña" title="<?= h($integrationStatus ?? $googleStateLabel) ?> · Autorizar en otra pestaña">
                    <span class="integration-dot" aria-hidden="true"></span>Google
                </button>
            </form>
            <a class="button button-outline admin-export" href="/?page=admin&amp;export=csv<?= $weekQuery ?>"
               aria-label="Descargar CSV de sesiones, accesos y auditoría" title="Sesiones de la semana seleccionada, accesos y auditoría">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2.5v7m-2.5-2.5L8 9.5l2.5-2.5M3 10v2.5h10V10"/></svg>
                <span>CSV</span>
            </a>
        </div>
    </div>
    <?php if ($integrationError): ?>
        <p class="card" role="alert"><?= h($integrationError) ?></p>
    <?php endif; ?>
    <section id="admin-sessions" data-admin-panel aria-label="Sesiones de reuniones">
        <section class="admin-session-card" data-admin-sessions>
            <div class="admin-session-toolbar">
                <div class="editorial-segments" aria-label="Estado de las sesiones" data-admin-state-tabs hidden>
                    <?php foreach (['' => 'Todas', 'Programada' => 'Programadas', 'Finalizada por horario' => 'Finalizadas'] as $state => $label): ?>
                        <button type="button" data-admin-state-filter="<?= h($state) ?>" aria-pressed="<?= $state === '' ? 'true' : 'false' ?>"><?= h($label) ?> <span><?= $dataReady ? ($state === '' ? count($adminRows) : ($state === 'Programada' ? ($stateCounts['Programada'] ?? 0) + ($stateCounts['En horario'] ?? 0) : ($stateCounts[$state] ?? 0))) : '—' ?></span></button>
                    <?php endforeach; ?>
                </div>
                <nav class="editorial-week" aria-label="Semana de sesiones">
                    <a href="/?page=admin&amp;week=<?= h($week->modify('-7 days')->format('Y-m-d')) ?>" aria-label="Semana anterior">‹</a>
                    <span><?= h($week->format('d/m')) ?> – <?= h($week->modify('+6 days')->format('d/m/Y')) ?></span>
                    <a href="/?page=admin&amp;week=<?= h($week->modify('+7 days')->format('Y-m-d')) ?>" aria-label="Semana siguiente">›</a>
                </nav>
            </div>
            <?php if ($dataReady && $adminRows): ?>
                <div class="admin-filters editorial-search-row" data-admin-filters hidden>
                    <label><span class="sr-only">Buscar sesiones</span><input type="search" placeholder="Buscar reunión, enlace o cuenta…" data-admin-search></label>
                    <label class="admin-state-fallback"><span class="sr-only">Estado</span><select data-admin-state><option value="">Todos los estados</option><?php foreach ($stateLabels as $state): ?><option><?= h($state) ?></option><?php endforeach; ?></select></label>
                    <label><span class="sr-only">Cuenta creadora</span><select data-admin-owner><option value="">Todas las cuentas</option><?php foreach ($owners as $owner): ?><option><?= h($owner) ?></option><?php endforeach; ?></select></label>
                </div>
                <?php foreach ($sessionGroups as $items):
                    $groupStart = $items[0]['start'];
                    $groupLabel = $groupStart->format('Y-m-d') < $now->format('Y-m-d')
                        ? mb_strtoupper(formatShortWeekday((int) $groupStart->format('w')) . ' ' . $groupStart->format('j') . ' ' . formatShortMonth((int) $groupStart->format('n')) . ($groupStart->format('Y') !== $now->format('Y') ? ' ' . $groupStart->format('Y') : ''), 'UTF-8')
                        : $items[0]['group_label'];
                ?>
                    <div class="editorial-day-group" data-admin-group>
                        <h2 class="editorial-day-bar<?= $items[0]['today'] ? ' is-today' : '' ?>"><?= h($groupLabel) ?></h2>
                        <?php foreach ($items as $row): ?>
                            <article class="editorial-session-row" data-admin-row data-state="<?= h($row['state']) ?>" data-owner="<?= h($row['owner']) ?>" data-search="<?= h(implode(' ', [$row['title'], $row['owner'], $row['meet'] ?? '', $row['calendar'] ?? '', ...$row['guest_emails']])) ?>">
                                <div class="editorial-time<?= $row['end'] > $now ? ' is-active' : '' ?>"><span class="editorial-time-dot" aria-hidden="true"></span><strong><?= h($row['start']->format('H:i')) ?></strong><span><?= h($row['end']->format('H:i')) ?></span></div>
                                <div class="editorial-session-info">
                                    <h3><?= h($row['title']) ?></h3>
                                    <p><?= h($row['owner']) ?> · <?= $row['guests'] ? (int) $row['guests'] . ($row['guests'] === 1 ? ' invitado' : ' invitados') : 'Sin invitados' ?></p>
                                    <small class="sr-only"><?= h($row['time_range']) ?> · <?= h($row['duration_label']) ?></small>
                                </div>
                                <span class="sr-only editorial-state<?= $row['state'] === 'En horario' ? ' is-live' : '' ?>"><?= h($row['state']) ?></span>
                                <div class="actions editorial-row-actions">
                                    <?php if ($row['meet']): ?>
                                        <a class="button<?= $row['end'] > $now ? '' : ' button-outline' ?> session-link" href="<?= h($row['meet']) ?>" aria-label="Abrir en Meet: <?= h($row['title']) ?>" title="Abrir en Meet"><svg viewBox="0 0 20 20" aria-hidden="true"><rect x="2.5" y="5" width="10" height="10" rx="2"/><path d="M12.5 8l5-3v10l-5-3"/></svg><span class="sr-only">Abrir en Meet</span></a>
                                        <button class="button button-outline" type="button" data-admin-copy="<?= h($row['meet']) ?>" aria-label="Copiar enlace de <?= h($row['title']) ?>" title="Copiar enlace" hidden><svg viewBox="0 0 20 20" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="2"/><path d="M13 7V4a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h3"/></svg></button>
                                    <?php endif; ?>

                                    <a class="button button-outline" href="/?page=form&amp;from=admin<?= $weekQuery ?>&amp;id=<?= h(rawurlencode($row['id'])) ?>" aria-label="Editar reunión: <?= h($row['title']) ?>" title="Editar reunión"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M13 3l4 4L7 17l-4 1 1-4L14 4m-3 1 4 4"/></svg></a>
                                    <details class="row-confirm-menu" data-row-confirm>
                                        <summary class="button button-outline row-confirm-trigger" aria-label="Cancelar reunión: <?= h($row['title']) ?>" title="Cancelar reunión"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg></summary>
                                        <div class="row-confirm-popover">
                                            <p>¿Cancelar <strong><?= h($row['title']) ?></strong>? Se eliminará del calendario y se avisará a los invitados.</p>
                                            <form method="post" action="/" data-confirm-form>
                                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                <input type="hidden" name="id" value="<?= h($row['id']) ?>">
                                                <input type="hidden" name="from" value="admin">
                                                <input type="hidden" name="week" value="<?= h($week->format('Y-m-d')) ?>">
                                                <button class="button button-outline row-confirm-danger" name="action" value="cancel">Confirmar cancelación</button>
                                            </form>
                                        </div>
                                    </details>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <div class="admin-filter-empty" data-admin-empty hidden><p>Sin resultados para estos filtros.</p><button class="button button-outline" type="button" data-admin-clear>Limpiar filtros</button></div>
                <div class="editorial-footer"><p role="status" data-admin-status><?= count($adminRows) ?> sesiones. Los estados se calculan según el horario.</p><nav class="editorial-pager" aria-label="Paginación de sesiones" data-admin-pager hidden></nav></div>
            <?php elseif ($agendaError): ?>
                <p class="editorial-empty" role="status"><?= h($agendaError) ?> La gestión de accesos sigue disponible.</p>
            <?php elseif (!$connected): ?>
                <p class="editorial-empty">Conecta la cuenta central de Google desde <button type="submit" form="integration" name="action" value="connect" class="integration-inline" aria-label="Integración con Google: autorizar en otra pestaña">Integración</button> para consultar las reuniones.</p>
            <?php else: ?>
                <p class="editorial-empty">No hay reuniones para esta semana. <?php if ($week->format('Y-m-d') !== $now->modify('monday this week')->format('Y-m-d')): ?><a href="/?page=admin">Ir a esta semana</a><?php endif; ?></p>
            <?php endif; ?>
        </section>
    </section>
    <?php require __DIR__ . '/admin-hosts.php'; ?>
    <?php
    $activityLabels = [
        'authorized' => 'Autorizó acceso', 'revoked' => 'Revocó acceso',
        'meeting_created' => 'Creó reunión', 'meeting_updated' => 'Actualizó reunión', 'meeting_cancelled' => 'Canceló reunión',
        'link_created' => 'Creó enlace', 'link_removed' => 'Quitó enlace', 'links_cleared' => 'Limpió enlaces',
    ];
    $auditCatCounts = ['all' => count($auditRows), 'meeting' => 0, 'link' => 0, 'access' => 0];
    $auditGroups = [];
    $todayKey = $now->format('Y-m-d');
    $yesterdayKey = $now->modify('-1 day')->format('Y-m-d');
    foreach ($auditRows as $entry) {
        $cat = $entry['category'] ?? 'access';
        if (isset($auditCatCounts[$cat])) {
            $auditCatCounts[$cat] += 1;
        }
        $localAt = (new DateTimeImmutable($entry['recorded_at'], new DateTimeZone('UTC')))->setTimezone($timezone);
        $dayKey = $localAt->format('Y-m-d');
        if (!isset($auditGroups[$dayKey])) {
            $shortMonth = mb_strtoupper(formatShortMonth((int) $localAt->format('n')), 'UTF-8');
            $yearSuffix = $localAt->format('Y') !== $now->format('Y') ? ' ' . $localAt->format('Y') : '';
            $dayLabel = match (true) {
                $dayKey === $todayKey => 'HOY · ' . $localAt->format('j') . ' ' . $shortMonth,
                $dayKey === $yesterdayKey => 'AYER · ' . $localAt->format('j') . ' ' . $shortMonth,
                default => mb_strtoupper(formatShortWeekday((int) $localAt->format('w')), 'UTF-8') . ' ' . $localAt->format('j') . ' ' . $shortMonth . $yearSuffix,
            };
            $auditGroups[$dayKey] = ['label' => $dayLabel, 'is_today' => $dayKey === $todayKey, 'items' => []];
        }
        $entry['_local_at'] = $localAt;
        $auditGroups[$dayKey]['items'][] = $entry;
    }
    ?>
    <section class="admin-audit-card" id="audit" data-admin-panel data-editorial-list aria-labelledby="audit-heading">
        <h2 id="audit-heading" class="sr-only">Auditoría de actividad</h2>
        <div class="audit-toolbar" data-editorial-controls hidden>
            <div class="audit-segments" aria-label="Filtrar por categoría" data-editorial-cat-tabs>
                <?php foreach (['' => ['Todas', $auditCatCounts['all']], 'meeting' => ['Reuniones', $auditCatCounts['meeting']], 'link' => ['Enlaces', $auditCatCounts['link']], 'access' => ['Accesos', $auditCatCounts['access']]] as $catKey => [$catLabel, $catCount]): ?>
                    <button type="button" data-editorial-cat-btn="<?= h($catKey) ?>" aria-pressed="<?= $catKey === '' ? 'true' : 'false' ?>"><?= h($catLabel) ?> <span><?= $catCount ?></span></button>
                <?php endforeach; ?>
            </div>
            <label class="audit-search-field">
                <span class="sr-only">Buscar en auditoría</span>
                <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 10.5L14 14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                <input type="search" placeholder="Buscar usuario, reunión o ID…" data-editorial-search>
            </label>
        </div>
        <?php foreach ($auditGroups as $group): ?>
            <div class="audit-day-group" data-editorial-group>
                <h3 class="editorial-day-bar<?= $group['is_today'] ? ' is-today' : '' ?>"><?= h($group['label']) ?></h3>
                <?php foreach ($group['items'] as $entry):
                    $actionLabel = $activityLabels[$entry['action']] ?? $entry['action'];
                    $detail = json_decode($entry['details_json'], true) ?: [];
                    $outcomeLabel = match ($entry['outcome']) { 'pending' => 'Pendiente de confirmación', 'failed' => 'No completada', 'uncertain' => 'Resultado sin confirmar', default => 'Confirmada' };
                    $isNegative = in_array($entry['action'], ['revoked', 'meeting_cancelled', 'link_removed', 'links_cleared'], true);
                    $displayResource = str_starts_with($entry['resource_title'], 'https://') ? substr($entry['resource_title'], 8) : $entry['resource_title'];
                    $hasDetail = $entry['category'] !== 'access';
                    $localAt = $entry['_local_at'];
                ?>
                    <article class="audit-row-wrap" data-editorial-row data-category="<?= h($entry['category']) ?>" data-search="<?= h($actionLabel . ' ' . $entry['resource_title'] . ' ' . $entry['resource_id'] . ' ' . $entry['request_id'] . ' ' . $entry['actor_email'] . ' ' . $outcomeLabel) ?>">
                        <div class="audit-row-main">
                            <span class="audit-icon-box <?= $isNegative ? 'is-remove' : 'is-add' ?>" aria-hidden="true"><?= $isNegative ? '−' : '＋' ?></span>
                            <div class="audit-row-body">
                                <p class="audit-row-headline"><strong><?= h($actionLabel) ?></strong><span class="audit-sep" aria-hidden="true">·</span><span class="audit-resource"><?= h($displayResource) ?></span></p>
                                <p class="audit-row-actor"><?= h($entry['actor_email']) ?></p>
                                <?php if ($entry['outcome'] !== 'confirmed'): ?><p class="audit-outcome"><?= h($outcomeLabel) ?>. No se registra como cambio confirmado.</p><?php endif; ?>
                            </div>
                            <div class="audit-row-right">
                                <time datetime="<?= h((new DateTimeImmutable($entry['recorded_at'], new DateTimeZone('UTC')))->format(DATE_RFC3339)) ?>"><?= h($localAt->format('H:i')) ?></time>
                                <?php if ($hasDetail): ?>
                                    <button type="button" class="button button-outline audit-chevron-btn" data-audit-toggle aria-expanded="false" aria-label="Ver detalle de <?= h($actionLabel) ?>">
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 6.25L8 9.75l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($hasDetail): ?>
                            <div class="audit-detail-panel" data-audit-detail hidden>
                                <div class="audit-detail-fields">
                                    <p><strong>ID:</strong> <code><?= h($entry['resource_id']) ?></code></p>
                                    <?php if ($entry['request_id'] !== ''): ?><p><strong>Solicitud:</strong> <code><?= h($entry['request_id']) ?></code></p><?php endif; ?>
                                    <?php foreach (['before' => 'Antes', 'after' => 'Después'] as $key => $label): if (!isset($detail[$key])) continue; $snapshot = $detail[$key]; ?>
                                        <p><strong><?= h($label) ?>:</strong> <?= h($snapshot['title']) ?>
                                        <?php if ($snapshot['start'] && $snapshot['end']): ?> · <?= h((new DateTimeImmutable($snapshot['start']))->setTimezone($timezone)->format('d/m/Y H:i')) ?> – <?= h((new DateTimeImmutable($snapshot['end']))->setTimezone($timezone)->format('d/m/Y H:i')) ?><?php endif; ?>
                                        · <?= (int) $snapshot['guest_count'] ?> invitados</p>
                                    <?php endforeach; ?>
                                    <?php if (isset($detail['removed_count'])): ?><p><strong>Enlaces retirados:</strong> <?= (int) $detail['removed_count'] ?></p><?php endif; ?>
                                </div>
                                <?php if ($entry['request_id'] !== ''): ?>
                                    <button type="button" class="button button-outline audit-copy-btn" data-audit-copy="<?= h($entry['request_id']) ?>">
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M10.5 5.5V4A1.5 1.5 0 0 0 9 2.5H4A1.5 1.5 0 0 0 2.5 4v5A1.5 1.5 0 0 0 4 10.5h1.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                                        <span>Copiar solicitud</span>
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <p class="editorial-empty" data-editorial-empty<?= $auditRows ? ' hidden' : '' ?>>No hay registros que coincidan con el filtro.</p>
        <div class="editorial-footer"><p role="status" data-editorial-status><?= count($auditRows) ? '1–' . min(5, count($auditRows)) . ' de ' . count($auditRows) : '0 registros' ?></p><nav class="editorial-pager" aria-label="Paginación de auditoría" data-editorial-pager hidden></nav></div>
    </section>
</div>
