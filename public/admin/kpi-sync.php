<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/kpi.php';
kpi_require_owner('kpi-sync');

$shown = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = post('business');
    if (isset(KPI_BUSINESSES[$id])) {
        if (post('do') === 'remove') {
            @unlink(kpi_dir() . '/biz-' . $id . '.json');
            flash(KPI_BUSINESSES[$id]['name'] . ' is back to sample numbers until it syncs again.');
            redirect('kpi-sync.php');
        }
        $shown = [$id, kpi_new_key($id)];
    }
}

$keys = kpi_keys();
$endpoint = site_url('/kpi/sync.php');
kpi_page_head('Connections · KPI Center', 'sync', KPI_VIEWS);
$f = flash();
?>
<main class="wrap kwrap">
  <?php if ($f): ?><p class="flash flash--<?= h($f[0]) ?>"><?= h($f[1]) ?></p><?php endif; ?>
  <div class="khead"><div><h1>Connections</h1>
    <p class="muted">Each business sends its numbers to <code><?= h($endpoint) ?></code> with its own sync key, several times a day.
    The setup steps are in <a href="https://github.com/markbitton/markbitton.com/blob/main/docs/kpi-sync.md" target="_blank" rel="noopener">the sync instructions</a>.</p></div></div>

  <?php if ($shown): ?>
  <section class="card keybox">
    <h2>New sync key for <?= h(KPI_BUSINESSES[$shown[0]]['name']) ?></h2>
    <p>Copy it now. It won't be shown again; any older key for this business stopped working just now.</p>
    <input type="text" readonly value="<?= h($shown[1]) ?>" class="mono" aria-label="Sync key">
    <p class="small muted">Store it as a secret named <code>KPI_SYNC_KEY</code> wherever <?= h(KPI_BUSINESSES[$shown[0]]['name']) ?>'s sync job runs (a server config file outside the website folder, or a GitHub Actions secret). Never put it in code.</p>
  </section>
  <?php endif; ?>

  <div class="tablewrap"><table class="conn">
    <thead><tr><th>Business</th><th>Status</th><th class="hide-sm">Last sync</th><th class="hide-sm">Key</th><th></th></tr></thead>
    <tbody>
    <?php foreach (KPI_BUSINESSES as $id => $b):
        $d = kpi_read('biz-' . $id . '.json');
        $at = $d ? strtotime($d['received_at']) : 0;
        if (!$d) $st = ['muted', 'Showing sample numbers'];
        elseif (time() - $at > KPI_STALE_HOURS * 3600) $st = ['bad', '⚠ Late: no sync in ' . round((time() - $at) / 3600) . ' hours'];
        else $st = ['good', '✓ Live'];
    ?>
      <tr>
        <td><strong><?= h($b['name']) ?></strong><br><small class="muted">id: <code><?= h($id) ?></code></small></td>
        <td><span class="st st--<?= $st[0] ?>"><?= h($st[1]) ?></span></td>
        <td class="hide-sm"><?= $at ? h(date('M j, g:i A', $at)) : '<span class="muted">Never</span>' ?></td>
        <td class="hide-sm"><?= !empty($keys[$id]) ? 'Made ' . h(date('M j, Y', strtotime($keys[$id]['created_at']))) : '<span class="muted">None yet</span>' ?></td>
        <td class="r">
          <form method="post" class="inline"<?= !empty($keys[$id]) ? ' data-confirm="Replace the key? The old one stops working right away."' : '' ?>><?= csrf_field() ?><input type="hidden" name="business" value="<?= h($id) ?>">
            <button class="btn btn--sm <?= !empty($keys[$id]) ? 'btn--ghost' : '' ?>" <?= !empty($keys[$id]) ? '' : '' ?>><?= !empty($keys[$id]) ? 'Replace key' : 'Create key' ?></button></form>
          <?php if ($d): ?><form method="post" class="inline" data-confirm="Clear <?= h($b['name']) ?>'s synced numbers? It shows sample numbers until its next sync."><?= csrf_field() ?><input type="hidden" name="business" value="<?= h($id) ?>"><input type="hidden" name="do" value="remove"><button class="link danger">Clear data</button></form><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</main>
<?php page_foot();
