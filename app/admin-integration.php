        <?php
        [$integrationLabel, $integrationAction] = match ($integrationState) {
            'connected' => ['Conectado', 'Volver a autorizar'],
            'reauthorize' => ['Requiere reconexión', 'Reconectar Google'],
            'unavailable' => ['No se pudo comprobar la conexión', null],
            'saved' => ['Credencial guardada', 'Volver a autorizar'],
            default => ['Sin conectar', 'Conectar Google'],
        };
        ?>
        <section class="card" id="integration">
            <h2 id="integration-heading">Integración con Google</h2>
            <p><strong><?= h($integrationLabel) ?></strong></p>
            <p><?= h($integrationStatus ?? ($connected ? 'La conexión aún no se ha comprobado.' : 'Autoriza la cuenta central para habilitar Calendar y Meet.')) ?></p>
            <?php if ($integrationAction): ?>
                <form method="post" action="/">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <button class="button<?= in_array($integrationState, ['connected', 'saved'], true) ? ' button-outline' : '' ?>" name="action" value="connect"><?= h($integrationAction) ?></button>
                </form>
            <?php else: ?>
                <p><a class="button button-outline" href="/?page=admin<?= $weekQuery ?>#integration">Volver a comprobar</a></p>
            <?php endif; ?>
        </section>
