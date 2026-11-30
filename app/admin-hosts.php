<?php
$adminAccounts = array_values(array_filter($people, static fn(array $person): bool => $person['role'] === 'admin'));
$memberAccounts = array_values(array_filter($people, static fn(array $person): bool => $person['role'] === 'member'));
?>
<section class="admin-access-panel" id="hosts" data-admin-panel data-editorial-list aria-labelledby="hosts-heading">
    <section class="editorial-admin-banner" aria-labelledby="access-admin-heading">
        <span class="admin-shield-icon" aria-hidden="true">
            <svg viewBox="0 0 20 20"><path d="M10 2.5l6 2.5v4.8c0 3.7-2.6 6.8-6 7.7-3.4-.9-6-4-6-7.7V5l6-2.5z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
        </span>
        <div class="admin-banner-info">
            <h3 id="access-admin-heading">Administrador</h3>
            <?php foreach ($adminAccounts as $person): ?>
                <p><?= h($person['email']) ?></p>
            <?php endforeach; ?>
        </div>
        <span class="admin-fixed-badge">
            <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="3.5" y="7" width="9" height="6.5" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.35"/><path d="M5.5 7V5.25a2.5 2.5 0 0 1 5 0V7" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round"/></svg>
            <span>Fijo</span>
        </span>
    </section>

    <div class="admin-access-card">
        <div class="editorial-access-header">
            <h2 id="hosts-heading">Cuentas autorizadas <span class="editorial-count"><?= count($memberAccounts) ?></span></h2>
            <div class="editorial-access-search" data-editorial-controls hidden>
                <label class="access-search-field">
                    <span class="sr-only">Buscar cuentas autorizadas</span>
                    <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="7" cy="7" r="4.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 10.5L14 14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <input type="search" placeholder="Filtrar correo…" data-editorial-search>
                </label>
            </div>
        </div>
        <form method="post" action="/" class="editorial-authorize" data-access-form>
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <label><span class="sr-only">Correo electrónico</span><input name="email" type="email" required maxlength="254" placeholder="Agregar correo Zoho (ej. equipo@example.test)"></label>
            <button class="button" name="action" value="add_user">＋ Autorizar</button>
        </form>
        <h3 class="sr-only" id="access-member-heading">Cuentas con acceso</h3>
        <ul class="account-list editorial-account-list" aria-labelledby="access-member-heading">
            <?php foreach ($memberAccounts as $person): ?>
                <li data-editorial-row data-search="<?= h($person['email']) ?>">
                    <span class="editorial-avatar" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($person['email'], 0, 1))) ?></span>
                    <div class="editorial-account-info">
                        <strong><?= h($person['email']) ?></strong>
                        <?php if (empty($person['zoho_allowed'])): ?><small>Acceso pendiente de autorizar</small><?php endif; ?>
                    </div>
                    <?php if ($person['email'] !== $user['email']): ?>
                        <details class="revoke-access">
                            <summary class="button button-outline revoke-icon-trigger row-confirm-trigger" aria-label="Revocar acceso de <?= h($person['email']) ?>" title="Revocar acceso">
                                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round"/></svg>
                            </summary>
                            <div class="row-confirm-popover">
                                <p>Se revocará el acceso de <strong><?= h($person['email']) ?></strong>.</p>
                                <form method="post" action="/" data-access-form>
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="email" value="<?= h($person['email']) ?>">
                                    <button class="button button-outline row-confirm-danger" name="action" value="revoke_user">Confirmar revocación</button>
                                </form>
                            </div>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="editorial-empty" data-editorial-empty hidden>No hay cuentas que coincidan con la búsqueda.</p>
        <div class="editorial-footer"><p role="status" data-editorial-status></p><nav class="editorial-pager" aria-label="Paginación de accesos" data-editorial-pager hidden></nav></div>
    </div>
</section>
