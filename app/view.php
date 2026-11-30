<?php
$csrf = h($_SESSION['csrf'] ?? '');
$isAdmin = ($user['role'] ?? '') === 'admin';
$adminReturn ??= null;
$field = static fn(string $name): string => h(input($values, $name));
$zentraPublicDir = defined('ZENTRA_PUBLIC_DIR') ? ZENTRA_PUBLIC_DIR : dirname(__DIR__) . '/public';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Zentra</title>
    <?php if ($page === 'form'): ?>
    <link rel="stylesheet" href="/flatpickr.min.css?v=4.6.13">
    <script src="/flatpickr.min.js?v=4.6.13" defer></script>
    <script src="/flatpickr-es.js?v=4.6.13" defer></script>
    <?php endif; ?>
    <link rel="stylesheet" href="/style.css?v=<?= filemtime($zentraPublicDir . '/style.css') ?>">
    <script src="/app.js?v=<?= filemtime($zentraPublicDir . '/app.js') ?>" defer></script>
</head>
<body<?= !$user ? ' class="login-page"' : '' ?>>
<header class="site-header<?= $user && $page === 'form' ? ' form-site-header' : ($user && $page === 'admin' && $isAdmin ? ' admin-site-header' : '') ?>">
    <div class="header-identity">
        <a class="brand site-brand" href="/">
            <span class="site-brand-icon" aria-hidden="true">
                <svg viewBox="0 0 20 20"><rect x="2.5" y="5.5" width="10.5" height="9" rx="2.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M13 8.8l4-2.3v7l-4-2.3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="7.75" cy="10" r="1.2" fill="currentColor"/></svg>
            </span>
            <span class="site-brand-wordmark">zentra<span class="brand-dot">.</span></span>
        </a>
        <?php if ($user && $page === 'form'): ?><span class="header-divider" aria-hidden="true">/</span><span class="header-context"><?= $field('id') !== '' ? 'Editar reunión' : 'Programar reunión' ?></span><?php endif; ?>
    </div>
    <?php if ($user): ?>
        <nav aria-label="Navegación principal">
            <?php if (!$isAdmin && !in_array($page, ['form', 'admin'], true)): ?>
                <a class="button schedule-action" href="/?page=form">＋ Programar reunión</a>
            <?php endif; ?>
            <?php if ($page === 'form'): ?>
                <a class="button button-outline header-back" href="<?= h($adminReturn ?? $agendaReturn ?? ($isAdmin ? '/?page=admin' : '/')) ?>"><span aria-hidden="true">‹</span> Volver</a>
            <?php endif; ?>
            <?php
            if ($isAdmin) {
                $accountDisplayName = 'Administrador';
                $accountInitial = 'A';
            } else {
                $localPart = explode('@', $user['email'], 2)[0];
                $nameWords = array_values(array_filter(preg_split('/[._-]+/', $localPart) ?: [], static fn(string $part): bool => $part !== ''));
                $accountDisplayName = $nameWords
                    ? implode(' ', array_map(static fn(string $word): string => mb_strtoupper(mb_substr($word, 0, 1)) . mb_substr($word, 1), $nameWords))
                    : $localPart;
                $accountInitial = mb_strtoupper(mb_substr($accountDisplayName, 0, 1));
            }
            ?>
            <details class="account-menu" data-account-menu>
                <summary aria-label="Cuenta conectada: <?= h($user['email']) ?>">
                    <span class="account-avatar" aria-hidden="true"><?= h($accountInitial) ?></span>
                    <span class="account-name"><?= h($accountDisplayName) ?></span>
                    <span class="account-chevron" aria-hidden="true">
                        <svg viewBox="0 0 16 16"><path d="M4.5 6.25L8 9.75l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </summary>
                <div class="account-popover">
                    <div class="account-identity<?= $isAdmin ? ' is-admin-identity' : '' ?>">
                        <div class="account-identity-top">
                            <p class="account-role"><?= $isAdmin ? 'Administrador' : 'Cuenta Zoho' ?></p>
                            <span class="account-status"><span class="account-online-dot" aria-hidden="true"></span>Activa</span>
                        </div>
                        <?php if (!$isAdmin): ?><p class="account-display-name"><?= h($accountDisplayName) ?></p><?php endif; ?>
                        <strong><?= h($user['email']) ?></strong>
                    </div>
                    <form method="post" action="/" class="account-logout-form">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <span class="account-logout-icon" aria-hidden="true">
                            <svg viewBox="0 0 16 16"><path d="M6.5 2.5h-2.5A1.5 1.5 0 0 0 2.5 4v8A1.5 1.5 0 0 0 4 13.5h2.5M10.5 11l3-3-3-3M13.5 8H6" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        <button class="account-logout" name="action" value="logout">Cerrar sesión</button>
                    </form>
                </div>
            </details>
        </nav>
    <?php endif; ?>
</header>
<main class="page-<?= h($page) ?><?= $page === 'admin' && $isAdmin ? ' admin-main' : '' ?>">
    <?php if (!$user): ?>
        <section class="login-shell" aria-label="Acceso a Zentra">
            <div class="login-story">
                <a class="brand login-brand" href="/" aria-label="Zentra, inicio"><span class="zentra-logo" aria-hidden="true"><?php readfile($zentraPublicDir . '/zentra-mark.svg'); ?></span><span>Zentra</span></a>
                <div class="login-story-copy">
                    <p class="login-eyebrow">MENOS PASOS. MÁS CONVERSACIONES.</p>
                    <h2>El próximo encuentro<br>empieza aquí.</h2>
                    <p>Crea, comparte y organiza tus reuniones.<br>Todo desde un mismo lugar.</p>
                </div>
                <div class="login-art" aria-hidden="true">
                    <div class="login-art-orbit"></div>
                    <div class="login-art-card login-art-back"><span class="login-art-icon">＋</span><span>Un momento para conectar.<small>Programa tu próxima reunión</small></span></div>
                    <div class="login-art-card login-art-front"><span class="login-art-icon"><span class="camera-icon"></span></span><span>Un enlace. Una conversación.<small>Comparte tu Google Meet</small></span><span class="login-art-check">✓</span></div>
                </div>
                <p class="login-story-footer">Tu agenda, con espacio para lo importante.</p>
            </div>
            <div class="login-access">
                <div class="login-access-content">
                    <div class="login-tabs" role="tablist" aria-label="Tipo de acceso" data-login-tabs hidden>
                        <button type="button" id="login-user-tab" role="tab" aria-selected="true" aria-controls="login-user-panel" tabindex="0">Usuarios</button>
                        <button type="button" id="login-admin-tab" role="tab" aria-selected="false" aria-controls="login-admin-panel" tabindex="-1">Administración</button>
                    </div>
                    <div id="login-user-panel" data-login-panel>
                        <h1 id="login-heading">Inicia sesión</h1>
                        <p class="login-intro">Usa tu cuenta Zoho para<br>programar y compartir reuniones.</p>
                        <?php if ($status < 500): ?>
                            <form method="post" action="/" class="login-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <?php if (!empty($config) && zohoEnabled($config)): ?>
                                    <button class="button login-primary" name="action" value="login_zoho">
                                        <svg class="login-btn-icon" viewBox="0 0 20 20" aria-hidden="true"><rect x="2.5" y="5.5" width="10.5" height="9" rx="2" fill="none" stroke="currentColor" stroke-width="1.65"/><path d="M13 8.8l4-2.3v7l-4-2.3" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linejoin="round"/></svg>
                                        <span>Continuar con Zoho</span>
                                        <svg class="login-btn-arrow" viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8h9M9 4.5L12.5 8 9 11.5" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    </button>
                                <?php else: ?>
                                    <p>El acceso con Zoho está pendiente de configuración.</p>
                                <?php endif; ?>
                                <p class="login-account-hint">
                                    <svg class="login-lock-svg" viewBox="0 0 16 16" aria-hidden="true"><rect x="3.5" y="7" width="9" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.35"/><path d="M5.5 7V5.25a2.5 2.5 0 0 1 5 0V7" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/></svg>
                                    <span>Solo cuentas con acceso habilitado</span>
                                </p>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div id="login-admin-panel" data-login-panel>
                        <h1>Inicia sesión</h1>
                        <p class="login-intro">Usa tu cuenta Gmail para<br>supervisar sesiones y accesos.</p>
                        <?php if ($status < 500): ?>
                            <form method="post" action="/" class="login-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <button class="button login-primary" name="action" value="login">
                                    <svg class="login-btn-icon" viewBox="0 0 20 20" aria-hidden="true"><path d="M16.5 10.2c0-.55-.05-1.1-.15-1.6H10v3.05h3.65a3.1 3.1 0 0 1-1.35 2.05v1.7h2.2c1.28-1.18 2-2.92 2-5.2zM10 17c1.82 0 3.35-.6 4.47-1.63l-2.2-1.7c-.6.4-1.38.65-2.27.65-1.75 0-3.23-1.18-3.76-2.77H3.98v1.75A6.99 6.99 0 0 0 10 17zM6.24 11.55a4.2 4.2 0 0 1 0-3.1V6.7H3.98a7 7 0 0 0 0 6.6l2.26-1.75zM10 5.68c1 0 1.88.34 2.58 1l1.93-1.93A6.97 6.97 0 0 0 3.98 6.7l2.26 1.75C6.77 6.86 8.25 5.68 10 5.68z" fill="currentColor"/></svg>
                                    <span>Continuar con Gmail</span>
                                    <svg class="login-btn-arrow" viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8h9M9 4.5L12.5 8 9 11.5" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </button>
                                <p class="login-account-hint">
                                    <svg class="login-lock-svg" viewBox="0 0 16 16" aria-hidden="true"><rect x="3.5" y="7" width="9" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.35"/><path d="M5.5 7V5.25a2.5 2.5 0 0 1 5 0V7" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/></svg>
                                    <span>Solo para la cuenta autorizada</span>
                                </p>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    <?php elseif ($page === 'link'): ?>
        <section class="card meeting-form link-result result-panel" aria-labelledby="link-result-heading">
            <?php if ($quickLink): ?><div class="result-mark" aria-hidden="true">✓</div><?php endif; ?>
            <h1 id="link-result-heading"><?= $quickLink ? 'Enlace listo para compartir' : 'Crear solo un enlace' ?></h1>
            <?php if ($quickLink): ?>
                <p class="result-description">Comparte este enlace con las personas que quieras invitar.</p>
                <label>Enlace de Google Meet<input data-meet-url type="url" readonly value="<?= h($quickLink) ?>"></label>
                <div class="actions">
                    <button type="button" class="button" data-copy-meet hidden>Copiar enlace</button>
                    <a class="button button-outline" href="<?= h($quickLink) ?>">Abrir en Meet</a>
                </div>
                <p role="status" data-copy-status></p>
            <?php endif; ?>
            <div class="result-footer"><a class="button button-outline" href="/">Volver a la agenda</a></div>
        </section>
    <?php elseif ($page === 'created'): ?>
        <?php
        $confirmation = meetingConfirmation($created);
        $meet = $confirmation['url'];
        $createdPresentation = $created ? (presentEvents([$created], $now, $onInvalidMeeting)[0] ?? null) : null;
        $message = match ($confirmation['state']) {
            'ready' => 'Guardada en tu agenda con enlace de Meet',
            'off' => 'Guardada en tu agenda sin videoconferencia',
            'failed' => 'Guardada en tu agenda. Google no pudo generar el enlace.',
            'pending' => 'Guardada en tu agenda. Google prepara el enlace de Meet…',
            default => 'Guardada en tu agenda. Por ahora no se pudo consultar su enlace.',
        };
        $receiptQuery = !empty($receipt) ? '&receipt=' . rawurlencode($receipt) : '';
        $returnContext = $adminReturn ? '&from=admin&week=' . rawurlencode(input($_GET, 'week')) : '';
        ?>
        <section class="card meeting-form result-panel created-receipt" aria-labelledby="created-heading"
                 data-confirmation="<?= h($confirmation['state']) ?>"
                 data-confirmation-url="<?= h('/?page=meeting-status' . $receiptQuery) ?>">
            <div class="created-heading">
                <span class="created-check" aria-hidden="true">
                    <svg viewBox="0 0 20 20"><path d="M5.5 10.5l3 3 6-6.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <div>
                    <h1 id="created-heading">Reunión creada</h1>
                    <p role="status" class="created-subtitle" data-confirmation-message><?= h($message) ?></p>
                </div>
            </div>
            <div class="created-summary-card">
                <div class="created-event-box">
                    <?php if ($created): ?><p class="created-title"><?= h($created['summary'] ?? 'Reunión') ?></p><?php endif; ?>
                    <?php if ($createdPresentation): ?>
                        <p class="created-time">
                            <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" stroke-width="1.35"/><path d="M8 4.8V8l2.2 1.4" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            <span><?= h($createdPresentation['created_time_label']) ?></span>
                        </p>
                    <?php endif; ?>
                </div>
                <div class="created-meet-row" data-confirmation-actions <?= $meet ? '' : 'hidden' ?>>
                    <span class="created-meet-icon" aria-hidden="true">
                        <svg viewBox="0 0 20 20"><rect x="2.5" y="5.5" width="10.5" height="9" rx="2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M13 8.8l4-2.3v7l-4-2.3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
                    </span>
                    <input id="created-meet-url" type="url" data-meet-url readonly value="<?= h($meet ?? '') ?>" aria-label="Enlace de Google Meet">
                    <button class="button created-copy-btn" type="button" data-copy-meet hidden>
                        <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M10.5 5.5V4A1.5 1.5 0 0 0 9 2.5H4A1.5 1.5 0 0 0 2.5 4v5A1.5 1.5 0 0 0 4 10.5h1.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                        <span>Copiar</span>
                    </button>
                    <a class="button button-outline created-open-btn" data-confirmation-open href="<?= h($meet ?? '#') ?>" aria-label="Abrir en Google Meet" title="Abrir en Google Meet">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M9.5 2.5h4v4M13.5 2.5L7.5 8.5M12 9.5v3A1.5 1.5 0 0 1 10.5 14h-7A1.5 1.5 0 0 1 2 12.5v-7A1.5 1.5 0 0 1 3.5 4h3" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </a>
                </div>
            </div>
            <p class="sr-only" role="status" data-copy-status></p>
            <?php if (in_array($confirmation['state'], ['pending', 'unknown'], true)): ?>
                <div class="created-refresh-wrap"><a class="button button-outline" href="<?= h('/?page=created' . $receiptQuery . $returnContext) ?>" data-confirmation-refresh>Comprobar enlace</a></div>
            <?php endif; ?>
            <div class="actions result-footer created-footer">
                <a href="<?= h($adminReturn ?? '/') ?>"><span aria-hidden="true">‹</span> <?= $adminReturn ? 'Volver a Administración' : 'Volver a la agenda' ?></a>
                <?php if (!$isAdmin): ?><a class="created-another" href="<?= h('/?page=form' . $returnContext) ?>"><span aria-hidden="true">＋</span> Crear otra</a><?php endif; ?>
            </div>
        </section>
    <?php elseif ($page === 'admin' && $user['role'] === 'admin'): ?>
        <?php require __DIR__ . '/admin.php'; ?>
    <?php elseif ($page === 'form'): ?>
        <?php
        $editing = $field('id') !== '';
        $guestPermissions = $isAdmin ? [
            'guest_modify' => 'Modificar el evento',
            'guest_invite' => 'Invitar a otras personas',
        ] : [];
        $guestPermissions['guest_see'] = 'Ver la lista de invitados';
        $permissionValues = [];
        $permissionsChanged = false;
        foreach ($guestPermissions as $permission => $label) {
            $default = $permission !== 'guest_modify';
            $checked = array_key_exists('guest_options', $values)
                ? input($values, $permission) === '1' : $default;
            $permissionValues[$permission] = $checked;
            $permissionsChanged = $permissionsChanged || $checked !== $default;
        }
        // Retained submitted values also expose validation errors in these fields.
        $showMoreOptions = input($values, 'location') !== '' || input($values, 'description') !== ''
            || (array_key_exists('transparency', $values) && input($values, 'transparency') !== 'opaque')
            || $permissionsChanged;
        ?>
        <?php if ($connected && $values): ?>
            <form method="post" action="/" class="event-editor editor-stacked" data-meeting-form aria-labelledby="editor-heading">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="id" value="<?= $field('id') ?>">
                <?php if ($field('id') !== ''): ?><input type="hidden" name="etag" value="<?= $field('etag') ?>"><?php endif; ?>
                <?php if ($adminReturn): ?>
                    <input type="hidden" name="from" value="admin">
                    <input type="hidden" name="week" value="<?= h(input($_POST ?: $_GET, 'week')) ?>">
                <?php elseif ($agendaReturn ?? null): ?>
                    <input type="hidden" name="from" value="agenda">
                    <input type="hidden" name="week" value="<?= h(input($_POST ?: $_GET, 'week')) ?>">
                <?php endif; ?>
                <input type="hidden" name="request_id" value="<?= $field('request_id') ?>">
                <div class="editor-header">
                    <div class="editor-topline">
                        <h1 id="editor-heading"><?= $editing ? 'Editar reunión' : 'Programar reunión' ?></h1>
                        <a class="button button-outline editor-reunions" href="/" data-open-editor-agenda>Reuniones <span data-drawer-count hidden></span></a>
                    </div>
                    <div class="editor-title-row">
                        <label class="editor-title">
                            <span>Título</span>
                            <input name="title" aria-label="Título de la reunión" placeholder="Ej. Reunión de equipo" value="<?= $field('title') ?>" required maxlength="200">
                        </label>
                    </div>
                    <div class="editor-times">
                        <label>Inicio<input name="start" type="datetime-local" value="<?= $field('start') ?>" required></label>
                        <label>Fin<input name="end" type="datetime-local" value="<?= $field('end') ?>" aria-describedby="meeting-end-error" required>
                        </label>
                        <span class="time-zone">Lima · GMT-5 <strong data-duration-text></strong></span>
                    </div>
                    <span id="meeting-end-error" class="field-error" role="status" hidden>La fecha y hora de fin deben ser posteriores al inicio.</span>
                    <div class="actions" data-duration-options hidden aria-label="Duración de la reunión">
                        <?php foreach ([15 => '15 min', 30 => '30 min', 45 => '45 min', 60 => '1 h', 90 => '1 h 30 min', 120 => '2 h', 150 => '2 h 30 min', 180 => '3 h'] as $minutes => $label): ?>
                            <button type="button" class="button button-outline" data-minutes="<?= $minutes ?>" aria-pressed="false"><?= $label ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="editor-columns">
                    <section class="editor-card" aria-labelledby="details-heading">
                        <h2 id="details-heading" class="sr-only">Videoconferencia</h2>
                        <div class="provider-card">
                            <span class="provider-icon" aria-hidden="true"><span class="camera-icon"></span></span>
                            <div>
                                <strong>Google Meet</strong>
                                <?php if (!$editing): ?><small class="provider-tag sr-only" data-meet-tag>Automático</small><?php endif; ?>
                                <p data-meet-hint><?= $editing ? 'La videoconferencia se conserva al editar.' : 'Enlace automático al guardar.' ?></p>
                                <?php if ($isAdmin && $event): $editorCalendar = presentEvents([$event], $now)[0]['calendar']; ?>
                                    <?php if ($editorCalendar): ?><a class="editor-calendar-link" href="<?= h($editorCalendar) ?>">Ver en Calendar</a><?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <?php if (!$editing): ?>
                                <input type="hidden" name="conference_option" value="1">
                                <label class="meet-switch"><span class="sr-only">Generar enlace de Google Meet</span>
                                    <input type="checkbox" role="switch" name="with_meet" value="1" <?= !isset($values['conference_option']) || isset($values['with_meet']) ? 'checked' : '' ?>>
                                </label>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="editor-card" aria-labelledby="guests-heading">
                        <h2 id="guests-heading" class="editor-section-heading">Invitados</h2>
                        <label data-guest-fallback>Correos de los invitados
                            <small>Separa los correos con comas.</small>
                            <textarea name="attendees" rows="3"><?= $field('attendees') ?></textarea>
                        </label>
                        <div data-guest-controls hidden>
                            <label class="sr-only" for="guest-email">Correo del invitado</label>
                            <div class="guest-entry">
                                <input id="guest-email" type="email" inputmode="email" autocomplete="off" placeholder="correo@example.test">
                                <button class="button" type="button" data-add-guest>Añadir</button>
                            </div>
                            <p role="status" data-guest-status></p>
                            <ul class="guest-list" data-guest-list aria-label="Invitados añadidos"></ul>
                            <div class="guest-empty" data-guest-empty>
                                <p>Sin invitados todavía.</p>
                            </div>
                        </div>
                    </section>
                    <details class="editor-card editor-options"<?= $showMoreOptions ? ' open' : '' ?>>
                        <summary>Más opciones</summary>
                        <div class="editor-options-fields">
                            <div class="editor-fields">
                                <label><span>Ubicación <small>Opcional</small></span>
                                    <input name="location" value="<?= $field('location') ?>" maxlength="200" placeholder="Sala, oficina o dirección">
                                </label>
                                <label>Disponibilidad
                                    <select name="transparency">
                                        <option value="opaque">Ocupado</option>
                                        <option value="transparent" <?= $field('transparency') === 'transparent' ? 'selected' : '' ?>>Disponible</option>
                                    </select>
                                </label>
                            </div>
                            <label><span class="description-heading">Descripción <small>Opcional</small><span data-description-count></span></span>
                                <textarea name="description" rows="4" maxlength="3000" placeholder="Temas o indicaciones para la reunión"><?= $field('description') ?></textarea>
                            </label>
                            <fieldset class="guest-permissions">
                                <legend>Permisos de los invitados</legend>
                                <input type="hidden" name="guest_options" value="1">
                                <?php foreach ($guestPermissions as $permission => $label): ?>
                                    <label><input type="checkbox" name="<?= h($permission) ?>" value="1" <?= $permissionValues[$permission] ? 'checked' : '' ?>> <?= h($label) ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                        </div>
                    </details>
                </div>
                <div class="editor-form-actions">
                    <a class="button button-outline" href="<?= h($adminReturn ?? $agendaReturn ?? '/') ?>"><?= $editing ? 'Descartar cambios' : 'Cancelar' ?></a>
                    <?php if ($event): ?>
                        <details class="row-confirm-menu editor-cancel-menu" data-row-confirm>
                            <summary class="button button-outline row-confirm-trigger editor-cancel-trigger">Cancelar reunión</summary>
                            <div class="row-confirm-popover">
                                <p>Se eliminará <strong><?= h($event['summary'] ?? 'esta reunión') ?></strong> del calendario y se notificará a los invitados.</p>
                                <button class="button row-confirm-danger" type="submit" form="cancel-meeting-form" name="action" value="cancel" formnovalidate>Confirmar cancelación</button>
                            </div>
                        </details>
                    <?php endif; ?>
                    <button class="button editor-save" name="action" value="save"><?= $editing ? 'Guardar cambios' : 'Crear reunión' ?></button>
                </div>
            </form>
            <dialog class="editor-agenda" data-editor-agenda aria-labelledby="drawer-heading"
                    data-agenda-url="<?= h('/?page=agenda-preview' . ($adminReturn ? '&from=admin&week=' . $week->format('Y-m-d') : '')) ?>">
                <div class="drawer-heading">
                    <h2 id="drawer-heading">Reuniones programadas</h2>
                    <form method="dialog"><button class="editor-close" aria-label="Cerrar agenda">×</button></form>
                </div>
                <label>Buscar reuniones<input type="search" placeholder="Buscar por título" data-drawer-search></label>
                <p role="status" data-drawer-status></p>
                <button type="button" class="button button-outline" data-drawer-retry hidden>Reintentar</button>
                <ul class="drawer-events" data-drawer-events></ul>
                <a class="button button-outline" href="<?= h($adminReturn ?? '/') ?>"><?= $adminReturn ? 'Volver a Administración' : 'Ver agenda completa' ?></a>
            </dialog>
        <?php elseif (!$error): ?>
            <section class="card editor-disconnected">
                <h2>Programar reunión</h2>
                <p><?= h($integrationStatus ?? 'La cuenta central de Google debe estar conectada para habilitar la programación.') ?></p>
                <?php if ($isAdmin): ?>
                    <p><a class="button" href="/?page=admin">Configurar conexión</a></p>
                <?php else: ?>
                    <p>Contacta con el administrador de Zentra.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($event): ?>
            <form method="post" action="/" id="cancel-meeting-form" data-confirm-form>
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="id" value="<?= $field('id') ?>">
                <?php if ($adminReturn): ?>
                    <input type="hidden" name="from" value="admin">
                    <input type="hidden" name="week" value="<?= h(input($_POST ?: $_GET, 'week')) ?>">
                <?php elseif ($agendaReturn ?? null): ?>
                    <input type="hidden" name="from" value="agenda">
                    <input type="hidden" name="week" value="<?= h(input($_POST ?: $_GET, 'week')) ?>">
                <?php endif; ?>
            </form>
        <?php endif; ?>
    <?php elseif ($page === 'agenda'): ?>
        <?php require __DIR__ . '/dashboard.php'; ?>
    <?php endif; ?>
    <?php if ($incompleteMeetings ?? false): ?>
        <p class="card" role="status">La lista está incompleta. Google devolvió datos inválidos para algunas reuniones.</p>
    <?php endif; ?>
</main>
<?php
$toastMessage = $error ?: ($page === 'created' ? null : $notice);
$toastType = $error ? 'error' : 'success';
if (!$error && $notice && (str_contains($notice, 'ya tiene acceso') || str_contains($notice, 'ya no estaba') || str_contains($notice, 'No había'))) $toastType = 'info';
?>
<div class="zentra-toast" data-toast data-toast-type="<?= h($toastType) ?>" role="<?= $error ? 'alert' : 'status' ?>" aria-live="<?= $error ? 'assertive' : 'polite' ?>" aria-atomic="true"<?= $toastMessage ? '' : ' hidden' ?>>
    <span class="toast-icon" data-toast-icon aria-hidden="true"><?= $error ? '!' : ($toastType === 'info' ? 'i' : '✓') ?></span>
    <span class="toast-message" data-toast-message><?= h($toastMessage ?? '') ?></span>
    <button type="button" class="toast-close" data-toast-close aria-label="Cerrar notificación" hidden><span aria-hidden="true">×</span></button>
</div>
<noscript><p class="sr-only">Los avisos permanecen visibles al estar JavaScript desactivado.</p></noscript>
</body>
</html>
