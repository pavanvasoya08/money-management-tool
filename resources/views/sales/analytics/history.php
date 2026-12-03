<?php /** Report execution history. @var list<array<string, mixed>> $rows @var bool $all */
use App\Services\Sales\Analytics\SalesReportService;
use App\Support\BusinessDate;
use App\Support\SalesView;

$me = (int) auth_user()['id'];
?>
<div class="page-head"><div><h1>Report Execution History</h1><p><?= $all ? 'Every export, print and scheduled run (latest 200).' : 'Your exports, prints and the scheduled reports produced for you (latest 200).' ?> A scheduled file can be downloaded only by the person it was produced for.</p></div></div>
<div class="card app-card list-card">
<?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'history', 'text' => 'No report has been exported, printed or scheduled yet.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>When</th><th>Report</th><th>Trigger</th><th>For</th><th>Period</th><th>Format</th><th class="text-end">Rows</th><th>Result</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr>
        <td data-label="When" class="small"><?= e(format_datetime($r['created_at'])) ?></td>
        <td data-label="Report"><?= e(SalesReportService::REPORTS[$r['report_key']][0] ?? $r['report_key']) ?><?= $r['schedule_name'] ? '<span class="d-block small text-secondary">' . e($r['schedule_name']) . '</span>' : '' ?></td>
        <td data-label="Trigger"><?= e(['export' => 'Export', 'print' => 'Print', 'scheduled' => 'Scheduled', 'run_now' => 'Run now'][$r['trigger_type']] ?? $r['trigger_type']) ?></td>
        <td data-label="For"><?= e($r['user_name'] ?? '—') ?></td>
        <td data-label="Period" class="small"><?= e(BusinessDate::format((string) $r['period_from']) . ' – ' . BusinessDate::format((string) $r['period_to'])) ?></td>
        <td data-label="Format"><?= e(strtoupper((string) $r['format'])) ?></td>
        <td data-label="Rows" class="text-end"><?= (int) $r['row_count'] ?></td>
        <td data-label="Result"><?= SalesView::pill(['success' => 'active', 'failed' => 'cancelled', 'skipped' => 'on_hold'][$r['status']] ?? 'draft', ucfirst((string) $r['status'])) ?><?= $r['message'] ? '<span class="d-block small text-secondary">' . e($r['message']) . '</span>' : '' ?><?= (int) $r['email_sent'] ? '<span class="d-block small">Notice e-mailed</span>' : '' ?></td>
        <td class="text-end"><?php if ($r['stored_name'] !== null && (int) $r['user_id'] === $me): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.analytics.download', ['id' => $r['id']])) ?>"><i data-lucide="download" class="icon-sm"></i>Download</a><?php endif; ?></td>
    </tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div>
