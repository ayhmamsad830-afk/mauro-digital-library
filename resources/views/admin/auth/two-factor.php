<?php /** @var string $redirectTo @var string|null $error */ ?>
<div class="auth auth--admin">
    <div class="auth__card card card--raised">
        <span class="auth__mark"><?= icon('shield', 'icon--lg') ?></span>
        <h1 class="auth__title"><?= e(__('twofa.challenge_title')) ?></h1>
        <p class="muted"><?= e(__('twofa.challenge_intro')) ?></p>

        <?php if (!empty($error)): ?><?= component('alert', ['type' => 'danger', 'text' => (string) $error]) ?><?php endif; ?>

        <form class="auth__form" method="post" action="<?= e(route('admin.2fa.verify')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="redirect" value="<?= e($redirectTo) ?>">
            <div class="field">
                <label class="label" for="twofa-code"><?= e(__('twofa.code_label')) ?></label>
                <input class="input ltr twofa-code" id="twofa-code" name="code" type="text" dir="ltr" inputmode="numeric"
                       autocomplete="one-time-code" autocapitalize="none" spellcheck="false" maxlength="20" required autofocus aria-describedby="twofa-code-help">
                <p class="help" id="twofa-code-help"><?= e(__('twofa.code_help')) ?></p>
            </div>
            <button class="btn btn--primary btn--lg btn--block" type="submit" data-loading-on-submit><?= icon('check', 'icon--sm') ?><?= e(__('twofa.verify')) ?></button>
        </form>

        <p class="xsmall muted"><?= icon('info', 'icon--sm') ?> <?= e(__('twofa.lost_device')) ?></p>
        <form class="inline-form" method="post" action="<?= e(route('logout')) ?>"><?= csrf_field() ?>
            <button class="btn btn--ghost btn--sm" type="submit"><?= icon('logout', 'icon--sm') ?><?= e(__('admin_auth.sign_out')) ?></button>
        </form>
    </div>
</div>
