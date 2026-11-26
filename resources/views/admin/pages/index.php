<?php /** @var list<array{key:string,title:string,url:string,custom:array<string,?array>}> $pages */ ?>
<div class="admin-toolbar">
    <p class="muted small"><?= e(__('site_pages.help')) ?></p>
</div>
<div class="table-wrap">
    <table class="table site-pages-list">
        <thead><tr>
            <th scope="col"><?= e(__('site_pages.col_page')) ?></th>
            <th scope="col"><?= e(__('site_pages.col_ar')) ?></th>
            <th scope="col"><?= e(__('site_pages.col_en')) ?></th>
            <th scope="col"><span class="visually-hidden"><?= e(__('admin.actions')) ?></span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($pages as $p): ?>
            <tr>
                <td><a href="<?= e(route('admin.pages.edit', ['key' => $p['key']])) ?>"><?= e($p['title']) ?></a> <code class="xsmall ltr"><?= e(parse_url($p['url'], PHP_URL_PATH) ?: $p['url']) ?></code></td>
                <?php foreach (['ar', 'en'] as $loc): $c = $p['custom'][$loc]; ?>
                <td><?php if ($c): ?><span class="badge badge--success"><?= e(__('site_pages.state_custom')) ?></span> <span class="muted xsmall ltr"><?= e(substr((string) $c['updated_at'], 0, 16)) ?> UTC</span>
                    <?php else: ?><span class="badge badge--warning"><?= e(__('site_pages.state_default')) ?></span><?php endif; ?></td>
                <?php endforeach; ?>
                <td class="nowrap">
                    <a class="btn btn--secondary btn--sm" href="<?= e(route('admin.pages.edit', ['key' => $p['key']])) ?>"><?= icon('pen', 'icon--sm') ?><?= e(__('site_pages.edit')) ?></a>
                    <a class="btn btn--ghost btn--sm" href="<?= e($p['url']) ?>" target="_blank" rel="noopener"><?= icon('eye', 'icon--sm') ?><?= e(__('site_pages.view')) ?></a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
