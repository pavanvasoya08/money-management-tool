<?php
/** API health monitoring. @var list<array<string, mixed>> $rows @var list<array<string, mixed>> $throttles */
use App\Support\IntegrationView as V;

?>
<div class="page-head"><div><h1>API health</h1><p>Measured from the ERP's own calls: success and failure times, latency, consecutive failures, token expiry and rate limiting. Nothing here is estimated.</p></div></div>
<div class="card app-card mb-4">
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'activity', 'text' => 'No integrations yet.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Integration</th><th>Health</th><th>Last 24 h</th><th>Last success / failure</th><th>Tokens</th><th>Rate limit</th></tr></thead><tbody>
    <?php foreach ($rows as $h): ?><tr>
        <td data-label="Integration"><a class="fw-semibold" href="<?= e(route('ecommerce.integrations.show', ['id' => $h['id']])) ?>"><?= e($h['name']) ?></a> <?= V::env((string) $h['environment']) ?><span class="d-block small text-secondary"><?= e(V::adapter((string) $h['adapter'])) ?> · <?= e($h['account_name']) ?></span></td>
        <td data-label="Health"><?= V::pill((string) ($h['health'] ?? 'unknown')) ?> <?= V::connection((string) $h['connection_state']) ?><?= (int) $h['consecutive_failures'] > 0 ? '<span class="d-block small text-danger">' . (int) $h['consecutive_failures'] . ' failure(s) in a row' . ($h['last_error_category'] ? ' · ' . e($h['last_error_category']) : '') . '</span>' : '' ?></td>
        <td data-label="Last 24 h" class="small"><?= (int) $h['calls_24h'] ?> call(s) · <?= (int) $h['errors_24h'] ?> failed<span class="d-block text-secondary"><?= $h['avg_ms_24h'] !== null ? 'avg ' . (int) round((float) $h['avg_ms_24h']) . ' ms' : 'no timing yet' ?><?= $h['last_latency_ms'] !== null ? ' · last ' . (int) $h['last_latency_ms'] . ' ms' : '' ?></span></td>
        <td data-label="Last success / failure" class="small"><?= V::when($h['last_success_at']) ?><span class="d-block text-secondary"><?= $h['last_failure_at'] ? 'failed ' . V::when($h['last_failure_at']) : 'no failures' ?></span></td>
        <td data-label="Tokens" class="small"><?= V::auth($h['auth_status']) ?><?= $h['access_expires_at'] ? '<span class="d-block text-secondary">access until ' . V::when($h['access_expires_at']) . '</span>' : '' ?><?= $h['refresh_expires_at'] ? '<span class="d-block text-secondary">refresh until ' . V::when($h['refresh_expires_at']) . '</span>' : '' ?></td>
        <td data-label="Rate limit" class="small"><?= (int) $h['throttles_24h'] ?> throttle(s) in 24 h<?= $h['throttled_until'] && $h['throttled_until'] > now() ? '<span class="d-block text-warning-emphasis">waiting until ' . V::when($h['throttled_until']) . '</span>' : '' ?><?= $h['rate_limit_state'] ? '<span class="d-block text-secondary">' . e($h['rate_limit_state']) . '</span>' : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<div class="card app-card"><div class="card-header">Recent rate-limit events</div>
    <?php if ($throttles === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'gauge', 'text' => 'No rate limiting recorded.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>When</th><th>Integration</th><th>Endpoint</th><th>Waited</th><th>Limit info</th></tr></thead><tbody>
    <?php foreach ($throttles as $t): ?><tr><td data-label="When" class="small text-nowrap"><?= V::when($t['created_at']) ?></td><td data-label="Integration"><?= e($t['integration_name']) ?></td><td data-label="Endpoint" class="small text-mono text-break"><?= e((string) $t['endpoint']) ?><?= $t['http_status'] ? ' · HTTP ' . (int) $t['http_status'] : '' ?></td>
        <td data-label="Waited" class="small"><?= $t['retry_after_seconds'] !== null ? (int) $t['retry_after_seconds'] . ' s' : '—' ?></td><td data-label="Limit info" class="small"><?= e((string) $t['limit_state']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
