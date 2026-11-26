<?php
/**
 * A site page written by the owner (Admin → Pages). Everything is escaped: the body markup
 * only produces headings, paragraphs and bullet lists.
 * @var string $key @var string $title @var list<array> $blocks @var string|null $contactEmail
 */
?>
<div class="page-head<?= $key === 'about' ? ' page-head--about' : '' ?>">
    <div class="container container--narrow">
        <?= component('breadcrumbs', ['items' => [[__('nav.home'), route('home')], [$title, null]]]) ?>
        <h1 class="page-head__title<?= $key === 'about' ? ' display' : '' ?>"><?= e($title) ?></h1>
    </div>
</div>
<div class="container container--narrow section prose site-page" data-site-page="<?= e($key) ?>">
    <?php foreach ($blocks as $i => $b): ?>
        <?php if ($b['type'] === 'h'): ?>
            <h2><?= e($b['text']) ?></h2>
        <?php elseif ($b['type'] === 'ul'): ?>
            <ul><?php foreach ($b['items'] as $item): ?><li><?= e($item) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <p<?= $i === 0 ? ' class="lead"' : '' ?>><?= nl2br(e($b['text']), false) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!empty($contactEmail)): ?>
        <h2><?= e(__('pages.contact_title')) ?></h2>
        <p><?= e(__('pages.contact_text')) ?> <a class="ltr" href="mailto:<?= e($contactEmail) ?>"><?= e($contactEmail) ?></a></p>
    <?php endif; ?>
    <?php if ($key === 'about'): ?>
    <div class="about__cta">
        <a class="btn btn--primary btn--lg" href="<?= e(route('books.index')) ?>"><?= icon('book', 'icon--sm') ?><?= e(__('about.cta_browse')) ?></a>
        <a class="btn btn--secondary btn--lg" href="<?= e(route('contact')) ?>"><?= icon('mail', 'icon--sm') ?><?= e(__('about.cta_contact')) ?></a>
    </div>
    <?php endif; ?>
</div>
