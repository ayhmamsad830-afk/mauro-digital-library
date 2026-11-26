<?php
/**
 * @var bool $enabled @var string|null $enabledAt @var int $recoveryLeft @var list<string>|null $recoveryOnce
 * @var bool $hasPassword @var string|null $error @var string|null $secretGroups @var string|null $qrDataUri
 */
?>
<div class="admin-narrow-form twofa">
    <?php if (!empty($error)): ?><?= component('alert', ['type' => 'danger', 'text' => (string) $error]) ?><?php endif; ?>

    <?php if (!empty($recoveryOnce)): ?>
    <section class="card card--pad twofa-recovery" aria-labelledby="rc-title">
        <h2 id="rc-title" class="h4"><?= icon('alert', 'icon--sm') ?> <?= e(__('twofa.recovery_title')) ?></h2>
        <p><?= e(__('twofa.recovery_once')) ?></p>
        <ol class="twofa-recovery__list ltr" dir="ltr"><?php foreach ($recoveryOnce as $c): ?><li><code><?= e($c) ?></code></li><?php endforeach; ?></ol>
        <p class="help"><?= e(__('twofa.recovery_help')) ?></p>
    </section>
    <?php endif; ?>

    <section class="card card--pad" aria-labelledby="twofa-status">
        <h2 id="twofa-status" class="h4"><?= e(__('twofa.status_title')) ?></h2>
        <?php if ($enabled): ?>
            <p><span class="badge badge--success"><?= icon('check', 'icon--sm') ?> <?= e(__('twofa.status_on')) ?></span>
                <?php if ($enabledAt): ?><span class="muted xsmall ltr"><?= e(substr((string) $enabledAt, 0, 16)) ?> UTC</span><?php endif; ?></p>
            <p class="small"><?= e(__('twofa.on_text')) ?></p>
            <p class="small"><strong><?= e(__('twofa.recovery_left', ['n' => $recoveryLeft])) ?></strong></p>
        <?php else: ?>
            <p><span class="badge badge--warning"><?= e(__('twofa.status_off')) ?></span></p>
            <p class="small"><?= e(__('twofa.off_text')) ?></p>
        <?php endif; ?>
    </section>

    <?php if (!$enabled): ?>
    <section class="card card--pad" aria-labelledby="twofa-setup">
        <h2 id="twofa-setup" class="h4"><?= e(__('twofa.setup_title')) ?></h2>
        <ol class="twofa-steps">
            <li><?= e(__('twofa.step_app')) ?></li>
            <li>
                <?= e(__('twofa.step_scan')) ?>
                <div class="twofa-qr"><img src="<?= e((string) $qrDataUri) ?>" width="220" height="220" alt="<?= e(__('twofa.qr_label')) ?>"></div>
                <p class="small"><?= e(__('twofa.manual_key')) ?></p>
                <p><code class="twofa-key ltr" dir="ltr" data-testid="twofa-secret"><?= e((string) $secretGroups) ?></code></p>
            </li>
            <li><?= e(__('twofa.step_confirm')) ?></li>
        </ol>
        <form method="post" action="<?= e(route('admin.security.enable')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="enable-code"><?= e(__('twofa.code_label')) ?></label>
                <input class="input ltr twofa-code" id="enable-code" name="code" type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required>
            </div>
            <button class="btn btn--primary" type="submit" data-loading-on-submit><?= icon('shield', 'icon--sm') ?><?= e(__('twofa.enable')) ?></button>
        </form>
    </section>
    <?php else: ?>
    <section class="card card--pad" aria-labelledby="twofa-rc">
        <h2 id="twofa-rc" class="h4"><?= e(__('twofa.regenerate_title')) ?></h2>
        <p class="small"><?= e(__('twofa.regenerate_text')) ?></p>
        <form method="post" action="<?= e(route('admin.security.recovery')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label class="label" for="rc-code"><?= e(__('twofa.code_label')) ?></label>
                <input class="input ltr twofa-code" id="rc-code" name="code" type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required>
            </div>
            <button class="btn btn--secondary" type="submit"><?= e(__('twofa.regenerate')) ?></button>
        </form>
    </section>

    <section class="card card--pad" aria-labelledby="twofa-off">
        <h2 id="twofa-off" class="h4"><?= e(__('twofa.disable_title')) ?></h2>
        <p class="small"><?= e(__('twofa.disable_text')) ?></p>
        <form method="post" action="<?= e(route('admin.security.disable')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($hasPassword): ?>
            <div class="field">
                <label class="label" for="off-password"><?= e(__('admin_auth.current_password')) ?></label>
                <input class="input" id="off-password" name="password" type="password" dir="ltr" autocomplete="current-password" maxlength="1024" required>
            </div>
            <?php endif; ?>
            <div class="field">
                <label class="label" for="off-code"><?= e(__('twofa.code_label')) ?></label>
                <input class="input ltr twofa-code" id="off-code" name="code" type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required>
            </div>
            <button class="btn btn--danger" type="submit"><?= e(__('twofa.disable')) ?></button>
        </form>
    </section>
    <?php endif; ?>
</div>
