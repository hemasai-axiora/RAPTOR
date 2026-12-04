<?php
$err = $errorMsg ?? null;
$rep = $report ?? null;
$summary = $rep['summary'] ?? [];
$totals = $summary['totals'] ?? [];
$campaigns = $summary['campaigns'] ?? [];
$comp = $summary['comparison'] ?? [];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars((string)($rep['title'] ?? 'Shared Campaign Report'), ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
        body { font-family: system-ui, -apple-system, Arial, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; padding: 24px; }
        .wrap { max-width: 1080px; margin: 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 24px; box-shadow: 0 2px 10px rgba(15,23,42,.05); }
        .hdr { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; border-bottom: 1px solid #e2e8f0; padding-bottom: 14px; margin-bottom: 18px; }
        .badge { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 12px; background: #e0f2fe; color: #0369a1; font-weight: 600; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(125px, 1fr)); gap: 10px; margin-bottom: 18px; }
        .kpi { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; text-align: center; }
        .kpi small { display: block; color: #64748b; font-size: 11px; text-transform: uppercase; }
        .kpi strong { font-size: 18px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 10px; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 8px 6px; text-align: left; }
        th { background: #f1f5f9; font-size: 12px; color: #475569; }
        .num { text-align: right; }
        .btn { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 12px; text-decoration: none; font-weight: 600; border: 1px solid #cbd5e1; color: #0f172a; background: #fff; }
        .btn-pri { background: #2563eb; color: #fff; border-color: #2563eb; }
        .err { padding: 32px; text-align: center; color: #991b1b; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; }
    </style>
</head>
<body>
<div class="wrap">
    <?php if ($err): ?>
        <div class="err">
            <h2 style="margin-top:0;">Report Unavailable</h2>
            <p><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    <?php else: ?>
        <div class="hdr">
            <div>
                <span class="badge">Read-Only Aggregate Report</span>
                <h2 style="margin:6px 0 2px;"><?php echo htmlspecialchars((string)$rep['title'], ENT_QUOTES, 'UTF-8'); ?></h2>
                <div style="color:#64748b;font-size:12px;">
                    Range: <?php echo htmlspecialchars((string)($rep['date_from'] ?: 'All'), ENT_QUOTES, 'UTF-8'); ?> to <?php echo htmlspecialchars((string)($rep['date_to'] ?: 'All'), ENT_QUOTES, 'UTF-8'); ?>
                    &bull; Generated UTC: <?php echo htmlspecialchars((string)$rep['executed_at'], ENT_QUOTES, 'UTF-8'); ?>
                    &bull; Link Expires UTC: <?php echo htmlspecialchars((string)$rep['expires_at'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            </div>
            <div>
                <a class="btn" href="index.php?route=shared_report/download&token=<?php echo urlencode((string)($rawToken ?? '')); ?>&format=csv">Download CSV</a>
                <a class="btn btn-pri" href="index.php?route=shared_report/download&token=<?php echo urlencode((string)($rawToken ?? '')); ?>&format=pdf">Download PDF</a>
            </div>
        </div>

        <div class="grid">
            <div class="kpi"><small>Recipients</small><strong><?php echo number_format((int)($totals['total_recipients'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Sent</small><strong><?php echo number_format((int)($totals['sent'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Delivered</small><strong><?php echo number_format((int)($totals['delivered'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Bounced</small><strong><?php echo number_format((int)($totals['bounced'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Complaints</small><strong><?php echo number_format((int)($totals['complaints'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Unsubscribed</small><strong><?php echo number_format((int)($totals['unsubscribed'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Failed</small><strong><?php echo number_format((int)($totals['failed'] ?? 0)); ?></strong></div>
            <div class="kpi"><small>Open Rate</small><strong><?php echo (float)($totals['open_rate'] ?? 0); ?>%</strong></div>
            <div class="kpi"><small>Click Rate</small><strong><?php echo (float)($totals['click_rate'] ?? 0); ?>%</strong></div>
        </div>

        <div style="font-size:12px;color:#475569;margin-bottom:10px;">
            Portfolio Open Benchmark: <strong><?php echo (float)($comp['benchmark_open_rate'] ?? 0); ?>%</strong> |
            Top Performer: <strong><?php echo htmlspecialchars((string)($comp['top_performer_name'] ?? '—'), ENT_QUOTES, 'UTF-8'); ?></strong> (<?php echo (float)($comp['top_performer_open'] ?? 0); ?>%)
        </div>

        <table>
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Status</th>
                    <th class="num">Recipients</th>
                    <th class="num">Sent</th>
                    <th class="num">Delivered</th>
                    <th class="num">Bounced</th>
                    <th class="num">Compl.</th>
                    <th class="num">Unsub.</th>
                    <th class="num">Failed</th>
                    <th class="num">Open %</th>
                    <th class="num">Click %</th>
                    <th>Comparison</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($campaigns)): ?>
                    <tr><td colspan="12" style="text-align:center;color:#64748b;padding:20px;">No campaigns matched this report snapshot.</td></tr>
                <?php else: ?>
                    <?php foreach ($campaigns as $c): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars((string)$c['campaign_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                            <td><?php echo htmlspecialchars((string)$c['status'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td class="num"><?php echo number_format((int)$c['total_recipients']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['sent']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['delivered']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['bounced']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['complaints']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['unsubscribed']); ?></td>
                            <td class="num"><?php echo number_format((int)$c['failed']); ?></td>
                            <td class="num"><?php echo (float)$c['open_rate']; ?>%</td>
                            <td class="num"><?php echo (float)$c['click_rate']; ?>%</td>
                            <td><?php echo htmlspecialchars((string)($c['performance_band'] ?? 'Benchmark'), ENT_QUOTES, 'UTF-8'); ?> (<?php echo sprintf('%+.1f%%', (float)($c['delta_open_rate'] ?? 0)); ?>)</td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
</body>
</html>
