<?php
/** Seller account activation waiting for approval: what approval does and a link to the account. @var array<string, mixed> $req */
use App\Core\App;
use App\Services\Ecommerce\SellerAccountScope;
use App\Services\Ecommerce\SellerAccountService;

if ($req['subject_type'] !== SellerAccountService::SUBJECT) {
    return;
}
$a = App::db()->first('SELECT a.id, a.account_code, a.name, p.name AS platform_name FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id WHERE a.id = ?', [$req['subject_id']]);
if ($a === null) {
    return;
}
$me = auth_user() ?? [];
$visible = $me !== [] && can('ecommerce_seller_accounts.view') && SellerAccountScope::allows($me, (int) $a['id']);
?>
<div class="alert alert-secondary small d-flex justify-content-between align-items-center gap-2"><span><i data-lucide="user-round" class="icon-sm"></i> Seller account <?= e($a['account_code'] . ' · ' . $a['name']) ?> on <?= e($a['platform_name']) ?>. Approving makes the account active; rejecting returns it to its previous status.</span><?php if ($visible): ?><a class="btn btn-sm btn-light" href="<?= e(route('ecommerce.sellers.show', ['id' => $a['id']])) ?>">Open account</a><?php endif; ?></div>
