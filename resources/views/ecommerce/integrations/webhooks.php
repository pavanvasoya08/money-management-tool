<?php
/**
 * Webhook management: endpoints and setup per integration, received events and the delivery log.
 * @var array<string, string> $f @var list<array<string, mixed>> $integrations @var list<array<string, mixed>> $events @var list<array<string, mixed>> $deliveries @var array<int, string> $options
 */
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\WebhookService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$here = '/ecommerce/integrations/webhooks' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '');
?>
<div class="page-head">
    <div><h1>Webhooks</h1><p>Shopify and WooCommerce can notify the ERP of new orders and product changes. Each delivery is verified by its HMAC signature, accepted once (duplicates and replays are ignored) and processed in the background. Amazon SP-API has no HTTP webhooks — its orders are synced on a schedule.</p></div>
</div>
<div class="card app-card mb-4"><div class="card-header">Endpoints</div>
    <?php if ($integrations === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'webhook', 'text' => 'No Shopify or WooCommerce integration yet.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Integration</th><th>Endpoint (register on the platform)</th><th>Topics</th><th>Signature secret</th><th></th></tr></thead><tbody>
    <?php foreach ($integrations as $i): ?><tr>
        <td data-label="Integration"><a class="fw-semibold" href="<?= e(route('ecommerce.integrations.show', ['id' => $i['id']])) ?>"><?= e($i['name']) ?></a> <?= V::env((string) $i['environment']) ?><span class="d-block"><?= V::status((string) $i['status']) ?></span></td>
        <td data-label="Endpoint" class="small text-mono text-break"><?= e(IntegrationService::webhookUrl($i)) ?></td>
        <td data-label="Topics" class="small"><?= e(implode(', ', array_keys(WebhookService::TOPICS[$i['adapter']] ?? []))) ?></td>
        <td data-label="Signature secret" class="small"><?= $i['adapter'] === 'shopify' ? 'The app\'s client secret' : 'The “webhook secret” credential' ?></td>
        <td class="text-end"><?php if ($i['status'] === 'active' && can($P . 'manage_webhooks')): ?><form method="post" action="<?= e(route('ecommerce.integrations.sync', ['id' => $i['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="job_type" value="webhook_process"><input type="hidden" name="mode" value="incremental"><button class="btn btn-sm btn-light" type="submit">Process queued now</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
    <div class="card-body small text-secondary pt-2"><b>Shopify:</b> subscribe the topics in the app configuration (shopify.app.toml or the Dev Dashboard) with this endpoint as the URI. <b>WooCommerce:</b> WooCommerce → Settings → Advanced → Webhooks → Add webhook, delivery URL = endpoint, a secret of your choice (save the same value as the webhook secret credential). The endpoint must be reachable over HTTPS.</div><?php endif; ?>
</div>

<form class="card app-card mb-4" method="get" action="<?= e(route('ecommerce.integrations.webhooks')) ?>"><div class="card-body row g-2 align-items-end">
    <div class="col-md-5 col-xl-4"><label class="form-label small" for="w-int">Integration</label><select class="form-select" id="w-int" name="integration"><option value="">All</option><?php foreach ($options as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3 col-xl-2"><label class="form-label small" for="w-st">Event status</label><select class="form-select" id="w-st" name="status"><option value="">Any</option><?php foreach (WebhookService::EVENT_STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3 col-xl-3"><label class="form-label small" for="w-out">Delivery outcome</label><select class="form-select" id="w-out" name="outcome"><option value="">Any</option><?php foreach (WebhookService::OUTCOMES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('outcome', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1 col-xl-2"><button class="btn btn-primary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button></div>
</div></form>

<div class="row g-4">
<div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Events</div>
    <?php if ($events === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'webhook', 'text' => 'No webhook events received.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Event</th><th>Status</th><th>Received</th></tr></thead><tbody>
    <?php foreach ($events as $ev): ?><tr><td data-label="Event"><b><?= e($ev['topic']) ?></b><span class="d-block small text-secondary text-mono text-break"><?= e($ev['external_event_id']) ?></span><span class="small text-secondary"><?= e($ev['integration_name']) ?></span></td>
        <td data-label="Status"><?= V::pill((string) $ev['status'], WebhookService::EVENT_STATUSES[$ev['status']] ?? null) ?><?= $ev['error'] ? '<span class="d-block small text-secondary">' . e(mb_strimwidth((string) $ev['error'], 0, 90, '…')) . '</span>' : '' ?>
            <?php if ($ev['status'] === 'failed' && can($P . 'manage_webhooks')): ?><form method="post" action="<?= e(route('ecommerce.integrations.webhooks.requeue', ['event' => $ev['id']])) ?>" class="mt-1"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><button class="btn btn-sm btn-link p-0" type="submit">Queue again</button></form><?php endif; ?></td>
        <td data-label="Received" class="small text-nowrap"><?= V::when($ev['received_at']) ?><?= $ev['processed_at'] ? '<span class="d-block text-secondary">done ' . V::when($ev['processed_at']) . '</span>' : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
<div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Delivery log</div>
    <?php if ($deliveries === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'scroll-text', 'text' => 'No deliveries logged.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Delivery</th><th>Outcome</th><th>When</th></tr></thead><tbody>
    <?php foreach ($deliveries as $d): ?><tr><td data-label="Delivery"><?= e((string) ($d['topic'] ?? '—')) ?><span class="d-block small text-secondary"><?= e($d['integration_name'] ?? 'Unknown endpoint') ?><?= $d['remote_ip'] ? ' · ' . e($d['remote_ip']) : '' ?></span></td>
        <td data-label="Outcome"><?= V::pill((string) $d['outcome'], WebhookService::OUTCOMES[$d['outcome']] ?? null) ?> <span class="small text-secondary">HTTP <?= (int) $d['http_status'] ?></span><span class="d-block small text-secondary"><?= e((string) $d['message']) ?></span></td>
        <td data-label="When" class="small text-nowrap"><?= V::when($d['received_at']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
</div>
