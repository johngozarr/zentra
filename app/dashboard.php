<?php
$agendaFilter ??= 'all';
$agendaQuery ??= '';
$agendaNextUrl ??= null;
$agendaPreviousUrl ??= null;
$agendaHasContinuation ??= false;
$agendaFiltered = $agendaFilter !== 'all' || $agendaQuery !== '';
$agendaControls = (bool) $rows || $agendaHasContinuation || $agendaPreviousUrl || $agendaFiltered;
$groups = [];
foreach ($rows as $row) {
    $groupKey = $row['group_key'];
    if (!isset($groups[$groupKey])) {
        $groups[$groupKey] = [
            'label' => $row['group_label'],
            'is_today' => $row['group_is_today'],
            'items' => [],
        ];
    }
    $groups[$groupKey]['items'][] = $row;
}
$next = !$agendaFiltered && !$agendaPreviousUrl ? ($rows[0] ?? null) : null;
?>
<?php $latestMeet = $instantCreatedUrl ?? null; ?>
<?php if (!$isAdmin): ?>
<div class="dashboard-grid">
    <section class="instant-panel">
        <div>
            <h1>Crea un enlace para compartir</h1>
            <p>Google Meet, sin elegir fecha ni hora.</p>
        </div>
            <div class="instant-link-bar">
                <label class="sr-only" for="latest-meet-url">Enlace de Google Meet</label>
                <input id="latest-meet-url" type="url" readonly value="<?= h($latestMeet ?? '') ?>" placeholder="Aún no has creado un enlace" data-instant-url>
                <?php if ($latestMeet): ?><button type="button" class="button" data-instant-copy>Copiar</button><?php endif; ?>
            </div>
            <p class="sr-only" role="status" data-instant-copy-status></p>
        <?php if ($linkRequest): ?>
            <form method="post" action="/" class="instant-actions" data-instant-form>
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="link_request" value="<?= h($linkRequest) ?>">
                <span class="instant-placeholder" role="status" data-instant-status hidden></span>
                <button class="button" name="action" value="create_link">Crear enlace</button>
            </form>
        <?php else: ?>
            <p>La cuenta central de Google está pendiente de conexión.</p>
        <?php endif; ?>
    </section>
</div>
<?php endif; ?>

<section class="dashboard-agenda" aria-labelledby="summary-title" data-agenda data-agenda-per-page="5">
    <div class="meetings-card">
        <div class="meetings-card-header">
            <div class="meetings-card-top">
                <div class="meetings-card-title">
                    <h2 id="summary-title">Tus reuniones</h2>
                    <span class="meetings-count" title="Reuniones en esta página"><?= $connected && !$error ? count($rows) : '—' ?></span>
                </div>
                <?php if ($next): ?>
                    <span class="next-meeting-pill"><span class="next-meeting-dot" aria-hidden="true"></span>Próxima: <?= h($next['next_badge']) ?></span>
                <?php endif; ?>
            </div>
            <?php if ($agendaControls): ?>
                <form method="get" action="/#summary-title" class="meetings-card-controls" data-agenda-server-search>
                    <input type="hidden" name="page" value="agenda">
                    <input type="hidden" name="agenda_filter" value="<?= h($agendaFilter) ?>">
                    <label class="meetings-search" data-agenda-search>
                        <span class="sr-only">Buscar reuniones</span>
                        <input type="search" name="agenda_q" maxlength="100" value="<?= h($agendaQuery) ?>" placeholder="Buscar título, enlace o invitado…">
                    </label>
                    <nav class="meetings-segmented" aria-label="Filtrar reuniones" data-agenda-filters>
                        <?php foreach (['all' => 'Todas', 'today' => 'Hoy', 'upcoming' => 'Próximas'] as $key => $label): ?>
                            <a class="button button-outline" data-filter="<?= h($key) ?>"<?= $agendaFilter === $key ? ' aria-current="page"' : '' ?> href="<?= h('/?' . http_build_query(['page' => 'agenda', 'agenda_filter' => $key, 'agenda_q' => $agendaQuery]) . '#summary-title') ?>"><?= h($label) ?></a>
                        <?php endforeach; ?>
                    </nav>
                </form>
            <?php endif; ?>
        </div>

        <div data-agenda-results>
        <?php if (!$rows && !$error): ?>
            <div class="meetings-empty" data-agenda-empty>
                <p><?php if (!$connected): ?>La agenda se habilitará al conectar la cuenta central.
                <?php elseif ($agendaHasContinuation): ?>Sin coincidencias en este tramo. Continúa con Siguiente para revisar más reuniones.
                <?php elseif ($agendaFiltered || $agendaPreviousUrl): ?>No hay más coincidencias para estos filtros.
                <?php else: ?>No hay reuniones vigentes programadas.<?php endif; ?></p>
                <?php if ($agendaFiltered): ?><a class="button button-outline" href="/?page=agenda#summary-title" data-agenda-clear>Limpiar filtros</a><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($rows): ?>
            <?php $rowIndex = 0; ?>
            <?php foreach ($groups as $group): ?>
                <div class="agenda-day-group" data-agenda-group>
                    <h3 class="agenda-day-bar<?= $group['is_today'] ? ' is-today' : '' ?>"><?= h($group['label']) ?></h3>
                    <?php foreach ($group['items'] as $row):
                        $meet = $row['meet'];
                        $title = $row['title'];
                        $isFirst = $rowIndex === 0;
                        $rowIndex += 1;
                    ?>
                        <article class="agenda-row" data-agenda-row
                                 data-today="<?= $row['agenda_bucket'] === 'today' ? '1' : '0' ?>"
                                 data-upcoming="<?= $row['agenda_bucket'] === 'upcoming' ? '1' : '0' ?>"
                                 data-search="<?= h(implode(' ', [$title, $meet ?? '', $row['calendar'] ?? '', ...$row['guest_emails']])) ?>">
                            <span class="agenda-time-pill<?= $isFirst ? ' is-next' : '' ?>"><?= h($row['hour_range']) ?></span>
                            <div class="agenda-info">
                                <h4><?= h($title) ?></h4>
                                <p><?= $row['guests'] ?> <?= $row['guests'] === 1 ? 'invitado' : 'invitados' ?> · <?= h($row['duration_label']) ?><?php if ($row['state'] === 'En horario'): ?> · En horario<?php endif; ?></p>
                                <?php if ($isAdmin && $row['calendar']): ?><a href="<?= h($row['calendar']) ?>">Ver en Calendar</a><?php endif; ?>
                            </div>
                            <div class="actions agenda-actions">
                                <?php if ($meet): ?>
                                    <a class="button<?= $isFirst ? '' : ' button-outline' ?> agenda-meet-btn" href="<?= h($meet) ?>" target="_blank" rel="noopener" title="Abrir Meet en otra pestaña" data-meet-link>
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M9.5 2.5h4v4M13.5 2.5L7.5 8.5M12 9.5v3A1.5 1.5 0 0 1 10.5 14h-7A1.5 1.5 0 0 1 2 12.5v-7A1.5 1.5 0 0 1 3.5 4h3" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                        <span class="sr-only">Abrir en Meet</span>
                                    </a>
                                    <button class="button button-outline agenda-icon-btn" type="button" data-copy-url="<?= h($meet) ?>" aria-label="Copiar enlace de <?= h($title) ?>" title="Copiar enlace">
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M10.5 5.5V4A1.5 1.5 0 0 0 9 2.5H4A1.5 1.5 0 0 0 2.5 4v5A1.5 1.5 0 0 0 4 10.5h1.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                                    </button>
                                <?php endif; ?>
                                <a class="button button-outline agenda-icon-btn" href="/?page=form&amp;from=agenda&amp;id=<?= h(rawurlencode($row['id'])) ?>" aria-label="Editar <?= h($title) ?>" title="Editar reunión">
                                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M11.3 2.5l2.2 2.2-7.7 7.7-2.8.6.6-2.8 7.7-7.7z" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linejoin="round"/></svg>
                                </a>
                                <details class="row-confirm-menu" data-row-confirm>
                                    <summary class="button button-outline agenda-icon-btn row-confirm-trigger" aria-label="Cancelar <?= h($title) ?>" title="Cancelar reunión">
                                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg>
                                    </summary>
                                    <div class="row-confirm-popover">
                                        <p>¿Cancelar <strong><?= h($title) ?></strong>? Se eliminará del calendario y se avisará a los invitados.</p>
                                        <form method="post" action="/" data-confirm-form>
                                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                            <input type="hidden" name="id" value="<?= h($row['id']) ?>">
                                            <input type="hidden" name="from" value="agenda">
                                            <button class="button button-outline row-confirm-danger" name="action" value="cancel">Confirmar cancelación</button>
                                        </form>
                                    </div>
                                </details>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($rows || $agendaNextUrl || $agendaPreviousUrl): ?>
            <footer class="meetings-footer">
                <span data-agenda-showing><?= count($rows) ?> <?= count($rows) === 1 ? 'reunión en esta página' : 'reuniones en esta página' ?> · Sin límite de fecha futura</span>
                <nav class="saved-links-pager" aria-label="Paginación de reuniones" data-agenda-pager>
                    <?php if ($agendaPreviousUrl): ?><a class="button button-outline" href="<?= h($agendaPreviousUrl) ?>">Anterior</a><?php endif; ?>
                    <?php if ($agendaNextUrl): ?><a class="button button-outline" href="<?= h($agendaNextUrl) ?>">Siguiente</a><?php endif; ?>
                    <?php if ($agendaPreviousUrl): ?><a class="button button-outline" href="<?= h('/?' . http_build_query(['page' => 'agenda', 'agenda_filter' => $agendaFilter, 'agenda_q' => $agendaQuery]) . '#summary-title') ?>">Inicio</a><?php endif; ?>
                </nav>
            </footer>
        <?php endif; ?>
    </div>
    </div>
    <p class="sr-only" role="status" data-agenda-status></p>
</section>

<?php if (!$isAdmin): ?>
<?php
$linksPerPage = 5;
$visibleSavedLinks = [];
foreach ($savedLinks as $link) {
    $url = meetUrl(['hangoutLink' => $link['meeting_url']]);
    if (!$url) {
        continue;
    }
    $createdAt = (new DateTimeImmutable($link['created_at'], new DateTimeZone('UTC')))->setTimezone($timezone);
    $createdDay = $createdAt->format('Y-m-d');
    $todayKey = $now->format('Y-m-d');
    $yesterdayKey = $now->modify('-1 day')->format('Y-m-d');
    $datePrefix = match (true) {
        $createdDay === $todayKey => 'Hoy',
        $createdDay === $yesterdayKey => 'Ayer',
        $createdAt->format('Y') === $now->format('Y') => $createdAt->format('d/m'),
        default => $createdAt->format('d/m/Y'),
    };
    $visibleSavedLinks[] = [
        'id' => $link['id'],
        'url' => $url,
        'display' => substr($url, 8),
        'time_label' => $datePrefix . ' · ' . $createdAt->format('H:i'),
    ];
}
$savedTotalCount = max($savedLinksTotal ?? 0, count($visibleSavedLinks));
$savedBadgeCount = $savedLinksAllTotal ?? $savedTotalCount;
$linksTotalPages = max(1, (int) ceil($savedTotalCount / $linksPerPage));
$rangeStart = $visibleSavedLinks ? (($linksPage - 1) * $linksPerPage + 1) : 0;
$rangeEnd = $visibleSavedLinks ? ($rangeStart + count($visibleSavedLinks) - 1) : 0;
$linkPageUrl = static function (int $targetPage) use ($linksQuery): string {
    $params = ['links_page' => $targetPage];
    if ($linksQuery !== '') {
        $params['links_q'] = $linksQuery;
    }
    return '/?' . http_build_query($params) . '#saved-links-heading';
};
$pagerPages = [];
if ($linksTotalPages <= 7) {
    $pagerPages = range(1, $linksTotalPages);
} else {
    $pagerPages = [1];
    $windowStart = max(2, $linksPage - 1);
    $windowEnd = min($linksTotalPages - 1, $linksPage + 1);
    if ($windowStart > 2) {
        $pagerPages[] = null;
    }
    for ($p = $windowStart; $p <= $windowEnd; $p++) {
        $pagerPages[] = $p;
    }
    if ($windowEnd < $linksTotalPages - 1) {
        $pagerPages[] = null;
    }
    $pagerPages[] = $linksTotalPages;
}
?>
<section class="saved-links" aria-labelledby="saved-links-heading" data-saved-links data-saved-total="<?= $savedTotalCount ?>" data-saved-query="<?= h($linksQuery) ?>">
    <div class="saved-links-card">
        <div class="saved-links-header">
            <div class="saved-links-title">
                <h2 id="saved-links-heading">Tus Enlaces</h2>
                <span class="saved-links-count"><?= $savedBadgeCount ?></span>
            </div>
            <?php if ($savedBadgeCount > 0): ?>
                <div class="saved-links-tools">
                    <form method="get" action="/#saved-links-heading" class="saved-links-search-form" data-saved-search-form>
                        <label class="saved-links-search">
                            <span class="sr-only">Filtrar código de enlace</span>
                            <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 10.5L14 14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                            <input type="search" name="links_q" value="<?= h($linksQuery) ?>" placeholder="Filtrar código…" data-saved-search>
                        </label>
                    </form>
                    <?php if ($savedBadgeCount > 1): ?>
                        <details class="saved-links-clear" data-saved-clear>
                            <summary>Limpiar</summary>
                            <div class="saved-links-clear-popover">
                                <p>Se quitarán del historial todos los enlaces excepto el más reciente.</p>
                                <form method="post" action="/">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <button class="button button-outline" name="action" value="clear_previous_meet_links">Confirmar limpieza</button>
                                </form>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if (!$visibleSavedLinks): ?>
            <p class="saved-links-empty"><?= $linksQuery !== '' ? 'No hay enlaces que coincidan con ese código.' : 'Todavía no hay enlaces guardados.' ?></p>
        <?php else: ?>
            <ul class="saved-links-list" data-saved-list>
            <?php foreach ($visibleSavedLinks as $index => $link): ?>
                <?php $isRecent = $linksQuery === '' && $linksPage === 1 && $index === 0; ?>
                <li class="saved-link-item" data-saved-row data-saved-code="<?= h(strtolower($link['display'])) ?>">
                    <span class="saved-link-icon<?= $isRecent ? ' is-recent' : '' ?>" aria-hidden="true">
                        <svg viewBox="0 0 20 20"><rect x="2.5" y="5.5" width="10.5" height="9" rx="2" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M13 8.8l4-2.3v7l-4-2.3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>
                    </span>
                    <div class="saved-link-meta">
                        <div class="saved-link-primary">
                            <span class="saved-link-url"><?= h($link['display']) ?></span>
                            <?php if ($isRecent): ?><span class="saved-link-badge">Reciente</span><?php endif; ?>
                        </div>
                        <p><?= h($link['time_label']) ?></p>
                    </div>
                    <div class="saved-link-actions">
                        <button class="button<?= $isRecent ? '' : ' button-outline' ?> saved-link-copy" type="button" data-saved-copy="<?= h($link['url']) ?>" hidden>
                            <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M10.5 5.5V4A1.5 1.5 0 0 0 9 2.5H4A1.5 1.5 0 0 0 2.5 4v5A1.5 1.5 0 0 0 4 10.5h1.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                            <span>Copiar</span>
                        </button>
                        <a class="button button-outline saved-link-open" href="<?= h($link['url']) ?>" target="_blank" rel="noopener" data-saved-url aria-label="Abrir <?= h($link['display']) ?> en Meet" title="Abrir Meet en otra pestaña">
                            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M9.5 2.5h4v4M13.5 2.5L7.5 8.5M12 9.5v3A1.5 1.5 0 0 1 10.5 14h-7A1.5 1.5 0 0 1 2 12.5v-7A1.5 1.5 0 0 1 3.5 4h3" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </a>
                        <details class="row-confirm-menu" data-row-confirm>
                            <summary class="button button-outline saved-link-open row-confirm-trigger" aria-label="Quitar <?= h($link['display']) ?>" title="Quitar del historial">
                                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg>
                            </summary>
                            <div class="row-confirm-popover">
                                <p>¿Quitar este enlace de tu historial?</p>
                                <form method="post" action="/" data-confirm-form>
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="link_id" value="<?= h($link['id']) ?>">
                                    <button class="button button-outline row-confirm-danger" name="action" value="delete_meet_link">Quitar enlace</button>
                                </form>
                            </div>
                        </details>
                    </div>
                </li>
            <?php endforeach; ?>
            </ul>
            <p class="saved-links-empty" data-saved-filter-empty hidden>No hay enlaces que coincidan con ese código.</p>
            <footer class="saved-links-footer">
                <span data-saved-showing>Mostrando <?= $rangeStart === $rangeEnd ? $rangeStart : ($rangeStart . '–' . $rangeEnd) ?> de <?= $savedTotalCount ?></span>
                <?php if ($linksTotalPages > 1): ?>
                    <nav class="saved-links-pager" aria-label="Paginación de enlaces">
                        <?php if ($linksPage > 1): ?>
                            <a class="pager-btn" href="<?= h($linkPageUrl($linksPage - 1)) ?>" aria-label="Página anterior">‹</a>
                        <?php else: ?>
                            <span class="pager-btn is-disabled" aria-disabled="true">‹</span>
                        <?php endif; ?>
                        <?php foreach ($pagerPages as $pageNumber): ?>
                            <?php if ($pageNumber === null): ?>
                                <span class="pager-ellipsis" aria-hidden="true">…</span>
                            <?php elseif ($pageNumber === $linksPage): ?>
                                <span class="pager-btn is-active" aria-current="page"><?= $pageNumber ?></span>
                            <?php else: ?>
                                <a class="pager-btn" href="<?= h($linkPageUrl($pageNumber)) ?>"><?= $pageNumber ?></a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($linksPage < $linksTotalPages): ?>
                            <a class="pager-btn" href="<?= h($linkPageUrl($linksPage + 1)) ?>" aria-label="Página siguiente">›</a>
                        <?php else: ?>
                            <span class="pager-btn is-disabled" aria-disabled="true">›</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </footer>
        <?php endif; ?>
    </div>
    <p class="sr-only" role="status" data-saved-copy-status></p>
</section>
<?php endif; ?>
