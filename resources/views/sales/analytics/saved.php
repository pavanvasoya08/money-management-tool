<?php /** Saved report filters of the user. @var list<array<string, mixed>> $rows */
use App\Services\Sales\Analytics\SavedReportService;
?>
<div class="page-head"><div><h1>Saved Reports</h1><p>Your saved filter sets. They are private to you, re-checked against your permissions every time, and one per report can open by default.</p></div></div>
<div class="card app-card list-card">
<?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'bookmark', 'text' => 'Nothing saved yet. Use "Save these filters" under the filters of any analytics page or report.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Name</th><th>Report</th><th>Filters</th><th>Default</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): $fl = (array) json_decode((string) $r['filters'], true); ?><tr>
        <td data-label="Name"><a class="fw-semibold" href="<?= e(route('sales.analytics.saved.open', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a></td>
        <td data-label="Report"><?= e(SavedReportService::label((string) $r['report_key'])) ?></td>
        <td data-label="Filters" class="small text-secondary"><?= e($fl === [] ? 'Default period' : implode(', ', array_map(static fn ($k, $v) => str_replace('_', ' ', (string) $k) . ': ' . $v, array_keys($fl), $fl))) ?></td>
        <td data-label="Default"><?= (int) $r['is_default'] ? '<span class="badge text-bg-primary">Default</span>' : '' ?></td>
        <td class="text-end text-nowrap"><?php if (can('sales_analytics.manage_saved_reports')): ?>
            <form method="post" action="<?= e(route('sales.analytics.saved.action', ['id' => $r['id']])) ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="default"><button class="btn btn-sm btn-light" type="submit"><?= (int) $r['is_default'] ? 'Unset default' : 'Make default' ?></button></form>
            <form method="post" action="<?= e(route('sales.analytics.saved.action', ['id' => $r['id']])) ?>" class="d-inline" data-confirm="Delete this saved report?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-light text-danger" type="submit">Delete</button></form>
        <?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div>
