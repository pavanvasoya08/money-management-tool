<?php
/** @var list<array<string, mixed>> $history @var array<string, mixed> $f @var string $event @var list<array<string, mixed>> $options @var list<array<string, mixed>> $platforms @var list<string> $events */
use App\Services\Ecommerce\SellerAccountHistory;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Seller account history</h1><p>Every change to seller accounts, configuration, connection status, mappings, credentials (never their values), documents and user assignments. Entries are never edited or deleted.</p></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.sellers.history')) ?>" role="search">
        <select class="form-select toolbar-select" name="platform" aria-label="Platform"><option value="">All platforms</option><?php foreach ($platforms as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $sel('platform', $p['id']) ?>><?= e($p['name']) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="account" aria-label="Seller account"><option value="">All seller accounts</option><?php foreach ($options as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('account', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="event" aria-label="Event"><option value="">Any event</option><?php foreach ($events as $ev): ?><option value="<?= e($ev) ?>" <?= $event === $ev ? 'selected' : '' ?>><?= e(SellerAccountHistory::label($ev)) ?></option><?php endforeach; ?></select>
        <input class="form-control toolbar-select" type="date" name="from" value="<?= e($f['from']) ?>" aria-label="From">
        <input class="form-control toolbar-select" type="date" name="to" value="<?= e($f['to']) ?>" aria-label="To">
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f) || $event !== ''): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.sellers.history')) ?>">Clear</a><?php endif; ?>
    </form>
    <?= $view->partial('ecommerce/sellers/_history', ['history' => $history, 'showAccount' => true, 'seePartners' => \App\Core\App::fields()->access(auth_user(), 'ecommerce_seller_accounts', 'partner_mappings')->canView()]) ?>
</div>
