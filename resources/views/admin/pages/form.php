<?php
/** @var string $key @var array<string,array{title:string,body:string,custom:bool,updated_at:?string}> $values @var string $publicUrl */
$anyCustom = $values['ar']['custom'] || $values['en']['custom'];
?>
<div class="admin-toolbar">
    <p class="muted small"><?= e(__('site_pages.form_help')) ?></p>
    <a class="btn btn--ghost btn--sm" href="<?= e($publicUrl) ?>" target="_blank" rel="noopener"><?= icon('eye', 'icon--sm') ?><?= e(__('site_pages.view')) ?></a>
</div>

<form class="card card--pad admin-narrow-form site-pages-form" method="post" action="<?= e(route('admin.pages.update', ['key' => $key])) ?>" novalidate>
    <?= csrf_field() ?>
    <?php foreach (['ar' => 'rtl', 'en' => 'ltr'] as $loc => $dir):
        $v = $values[$loc];
        $tErr = field_error("title_$loc");
        $bErr = field_error("body_$loc"); ?>
    <fieldset>
        <legend><?= e(__('site_pages.lang_' . $loc)) ?>
            <?php if ($v['custom']): ?><span class="badge badge--success"><?= e(__('site_pages.state_custom')) ?></span><?php else: ?><span class="badge badge--warning"><?= e(__('site_pages.state_default')) ?></span><?php endif; ?>
        </legend>
        <div class="field">
            <label class="label" for="p-title-<?= e($loc) ?>"><?= e(__('site_pages.field_title')) ?><span class="req" aria-hidden="true">*</span></label>
            <input class="input" id="p-title-<?= e($loc) ?>" name="title_<?= e($loc) ?>" lang="<?= e($loc) ?>" dir="<?= e($dir) ?>" maxlength="<?= e(\App\Models\SitePage::TITLE_MAX) ?>" required
                   value="<?= e((string) old("title_$loc", $v['title'])) ?>"<?= $tErr ? ' aria-invalid="true" aria-describedby="p-title-' . e($loc) . '-err"' : '' ?>>
            <?php if ($tErr): ?><p class="error-text" id="p-title-<?= e($loc) ?>-err"><?= icon('alert', 'icon--sm') ?><?= e($tErr) ?></p><?php endif; ?>
        </div>
        <div class="field">
            <label class="label" for="p-body-<?= e($loc) ?>"><?= e(__('site_pages.field_body')) ?><span class="req" aria-hidden="true">*</span></label>
            <textarea class="textarea" id="p-body-<?= e($loc) ?>" name="body_<?= e($loc) ?>" lang="<?= e($loc) ?>" dir="<?= e($dir) ?>" rows="16" maxlength="<?= e(\App\Models\SitePage::BODY_MAX) ?>" required
                      aria-describedby="p-markup-help<?= $bErr ? ' p-body-' . e($loc) . '-err' : '' ?>"<?= $bErr ? ' aria-invalid="true"' : '' ?>><?= e((string) old("body_$loc", $v['body'])) ?></textarea>
            <?php if ($bErr): ?><p class="error-text" id="p-body-<?= e($loc) ?>-err"><?= icon('alert', 'icon--sm') ?><?= e($bErr) ?></p><?php endif; ?>
        </div>
    </fieldset>
    <?php endforeach; ?>
    <p class="help" id="p-markup-help"><?= e(__('site_pages.markup_help')) ?></p>
    <div class="form-actions">
        <button class="btn btn--primary" type="submit" data-loading-on-submit><?= e(__('site_pages.save')) ?></button>
        <a class="btn btn--ghost" href="<?= e(route('admin.pages.index')) ?>"><?= e(__('styleguide.cancel')) ?></a>
    </div>
</form>

<?php if ($anyCustom): ?>
<form class="card card--pad admin-narrow-form site-pages-reset" method="post" action="<?= e(route('admin.pages.reset', ['key' => $key])) ?>">
    <?= csrf_field() ?>
    <p class="small"><?= e(__('site_pages.reset_text')) ?></p>
    <button class="btn btn--danger btn--sm" type="submit"><?= e(__('site_pages.reset')) ?></button>
</form>
<?php endif; ?>
