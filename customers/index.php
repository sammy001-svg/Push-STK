<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

Auth::start();
Auth::requireLogin();

// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    verifyCsrf();
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        Database::query("UPDATE customers SET status = 0 WHERE id = ?", [$id]);
        flash('success', 'Customer deactivated successfully.');
        logActivity(Auth::userId(), 'customer_delete', 'customers', "Deactivated customer ID {$id}");
    }
    redirect(APP_URL . '/customers/index.php');
}

// Search / filter. An array in the query string (?q[]=x) would turn
// trim()/customerFilter() into a fatal, so anything non-scalar becomes
// the default. Read each key once into a local: testing $_GET['q'] and
// then casting $_GET['q'] warns on every request that omits it.
$qstr = function (string $key, string $default = '') {
    $raw = $_GET[$key] ?? $default;
    return is_scalar($raw) ? (string)$raw : $default;
};
$search    = trim($qstr('q'));
$group     = trim($qstr('group'));
$status    = $qstr('status', '1');
$page      = max(1, (int)($_GET['page'] ?? 1));
$perPage   = 20;
$offset    = ($page - 1) * $perPage;

// Built by the shared helper so the bulk-action API resolves
// "all matching this filter" to exactly the rows listed here.
$activeFilters = ['q' => $search, 'group' => $group, 'status' => $status];
$filter        = customerFilter($activeFilters);
$whereStr      = $filter['sql'];
$params        = $filter['params'];
$canHardDelete = Auth::hasRole('super_admin', 'admin');

$total     = Database::count("SELECT COUNT(*) FROM customers WHERE {$whereStr}", $params);
$customers = Database::fetchAll(
    "SELECT * FROM customers WHERE {$whereStr} ORDER BY created_at DESC LIMIT {$perPage} OFFSET {$offset}",
    $params
);
$groups    = Database::fetchAll("SELECT DISTINCT group_name FROM customers WHERE group_name IS NOT NULL AND group_name != '' ORDER BY group_name");
$totalPages = (int)ceil($total / $perPage);

$pageTitle    = 'Customers';
$pageSubtitle = 'Manage &rsaquo; Customers';
require __DIR__ . '/../templates/header.php';
?>

<!-- Page Header -->
<div class="page-header">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div>
      <h1><i class="fas fa-users" style="color:var(--secondary);margin-right:8px"></i>Customers</h1>
      <p>Manage STK push recipients &mdash; <?= number_format($total) ?> records found</p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <?php if ($canHardDelete && $total > 0): ?>
        <button type="button" class="btn btn-outline-danger" onclick="openBulkDelete('filter')"
                title="Permanently delete every contact matching the current filter">
          <i class="fas fa-trash-alt"></i> Delete All Matching (<?= number_format($total) ?>)
        </button>
      <?php endif; ?>
      <a href="<?= APP_URL ?>/customers/import.php" class="btn btn-outline-primary">
        <i class="fas fa-file-import"></i> Import CSV
      </a>
      <a href="<?= APP_URL ?>/customers/add.php" class="btn btn-secondary">
        <i class="fas fa-user-plus"></i> Add Customer
      </a>
    </div>
  </div>
</div>

<!-- Filters -->
<div class="card mb-3">
  <div class="card-body" style="padding:16px 22px">
    <form method="GET" action="">
      <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
        <div style="flex:1;min-width:200px">
          <label class="form-label" style="margin-bottom:5px">Search</label>
          <div class="input-group">
            <span class="input-group-text"><i class="fas fa-search" style="color:#94a3b8"></i></span>
            <input type="text" name="q" class="form-control" placeholder="Name, phone, email…" value="<?= e($search) ?>"/>
          </div>
        </div>
        <div style="min-width:160px">
          <label class="form-label" style="margin-bottom:5px">Group</label>
          <select name="group" class="form-select">
            <option value="">All Groups</option>
            <?php foreach ($groups as $g): ?>
              <option value="<?= e($g['group_name']) ?>" <?= $group === $g['group_name'] ? 'selected' : '' ?>>
                <?= e($g['group_name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="min-width:130px">
          <label class="form-label" style="margin-bottom:5px">Status</label>
          <select name="status" class="form-select">
            <option value=""  <?= $status === '' ? 'selected' : '' ?>>All</option>
            <option value="1" <?= $status === '1' ? 'selected' : '' ?>>Active</option>
            <option value="0" <?= $status === '0' ? 'selected' : '' ?>>Inactive</option>
          </select>
        </div>
        <div style="display:flex;gap:8px">
          <button type="submit" class="btn btn-primary">
            <i class="fas fa-filter"></i> Filter
          </button>
          <a href="?" class="btn btn-light">Clear</a>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- Customers Table -->
<div class="card">
  <div class="card-header">
    <div class="card-title"><i class="fas fa-list"></i> Customer List</div>
    <div style="font-size:13px;color:var(--text-muted)">
      Showing <?= min($offset + 1, $total) ?>–<?= min($offset + $perPage, $total) ?> of <?= number_format($total) ?>
    </div>
  </div>
  <div class="table-wrapper">
    <?php if (empty($customers)): ?>
      <div class="empty-state">
        <div class="empty-icon"><i class="fas fa-users-slash"></i></div>
        <h3>No customers found</h3>
        <p>Try adjusting your filters or add new customers</p>
        <div style="margin-top:16px;display:flex;gap:10px;justify-content:center">
          <a href="<?= APP_URL ?>/customers/add.php" class="btn btn-secondary btn-sm">
            <i class="fas fa-plus"></i> Add Customer
          </a>
          <a href="<?= APP_URL ?>/customers/import.php" class="btn btn-outline-primary btn-sm">
            <i class="fas fa-file-import"></i> Import CSV
          </a>
        </div>
      </div>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr>
            <th style="width:34px">
              <input type="checkbox" id="check-all" title="Select all on this page" style="accent-color:var(--secondary)"/>
            </th>
            <th>Customer</th>
            <th>Phone</th>
            <th>Account #</th>
            <th>Group</th>
            <th>Status</th>
            <th>Added</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($customers as $c): ?>
          <tr>
            <td>
              <input type="checkbox" class="row-check" value="<?= $c['id'] ?>"
                     data-id="<?= $c['id'] ?>" data-status="<?= (int)$c['status'] ?>"
                     style="accent-color:var(--secondary)"/>
            </td>
            <td>
              <div class="customer-cell">
                <div class="customer-avatar"><?= strtoupper(substr($c['name'], 0, 1)) ?></div>
                <div>
                  <div class="customer-name"><?= e($c['name']) ?></div>
                  <?php if ($c['email']): ?>
                    <div class="customer-phone"><?= e($c['email']) ?></div>
                  <?php endif; ?>
                </div>
              </div>
            </td>
            <td>
              <div style="font-weight:600"><?= e($c['phone_formatted']) ?></div>
              <?php if ($c['phone'] !== $c['phone_formatted']): ?>
                <div style="font-size:11px;color:var(--text-muted)"><?= e($c['phone']) ?></div>
              <?php endif; ?>
            </td>
            <td style="color:var(--text-muted)"><?= e($c['account_number'] ?: '—') ?></td>
            <td>
              <?php if ($c['group_name']): ?>
                <span class="badge badge-primary" style="font-size:11px"><?= e($c['group_name']) ?></span>
              <?php else: ?>
                <span style="color:var(--text-muted)">—</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($c['status']): ?>
                <span class="badge badge-success">Active</span>
              <?php else: ?>
                <span class="badge badge-secondary">Inactive</span>
              <?php endif; ?>
            </td>
            <td style="font-size:12px;color:var(--text-muted)"><?= date('d M Y', strtotime($c['created_at'])) ?></td>
            <td>
              <div class="actions">
                <a href="<?= APP_URL ?>/customers/edit.php?id=<?= $c['id'] ?>" class="btn btn-outline-primary btn-sm btn-icon" title="Edit">
                  <i class="fas fa-edit"></i>
                </a>
                <form method="POST" action="" style="display:inline" onsubmit="return confirm('Deactivate this customer?')">
                  <input type="hidden" name="action" value="delete"/>
                  <input type="hidden" name="id" value="<?= $c['id'] ?>"/>
                  <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
                  <button type="submit" class="btn btn-danger btn-sm btn-icon" title="Deactivate">
                    <i class="fas fa-ban"></i>
                  </button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <!-- Pagination -->
  <?php if ($totalPages > 1): ?>
    <div class="card-footer" style="display:flex;justify-content:center">
      <div class="pagination">
        <?php if ($page > 1): ?>
          <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>" class="page-link">
            <i class="fas fa-chevron-left"></i>
          </a>
        <?php else: ?>
          <span class="page-link disabled"><i class="fas fa-chevron-left"></i></span>
        <?php endif; ?>

        <?php
        $start = max(1, $page - 2);
        $end   = min($totalPages, $page + 2);
        for ($i = $start; $i <= $end; $i++): ?>
          <a href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"
             class="page-link <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
        <?php endfor; ?>

        <?php if ($page < $totalPages): ?>
          <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>" class="page-link">
            <i class="fas fa-chevron-right"></i>
          </a>
        <?php else: ?>
          <span class="page-link disabled"><i class="fas fa-chevron-right"></i></span>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</div>

<!-- ─── Floating Bulk Action Bar ──────────────────────────── -->
<div id="bulk-bar" style="display:none;position:fixed;bottom:22px;left:50%;transform:translateX(-50%);z-index:1000;
     background:#0D2B55;color:#fff;border-radius:14px;padding:10px 18px;
     box-shadow:0 8px 32px rgba(13,43,85,0.45);align-items:center;gap:12px;flex-wrap:wrap;max-width:94vw">
  <div style="display:flex;flex-direction:column;gap:2px">
    <span id="bulk-sel-count" style="font-weight:700;font-size:14px">0 selected</span>
    <a href="javascript:void(0)" id="bulk-scope-toggle"
       style="font-size:11px;color:#7DD3FC;text-decoration:underline"></a>
  </div>
  <div style="flex:1;min-width:12px"></div>
  <button id="btn-bulk-deactivate" class="btn btn-sm" style="background:#F59E0B;color:#fff;border:none"
          onclick="bulkCustomerAction('deactivate')">
    <i class="fas fa-ban"></i> Deactivate
  </button>
  <button id="btn-bulk-activate" class="btn btn-sm" style="background:#00A651;color:#fff;border:none"
          onclick="bulkCustomerAction('activate')">
    <i class="fas fa-check"></i> Activate
  </button>
  <?php if ($canHardDelete): ?>
    <button id="btn-bulk-delete" class="btn btn-sm" style="background:#DC2626;color:#fff;border:none"
            onclick="openBulkDelete()">
      <i class="fas fa-trash-alt"></i> Delete…
    </button>
  <?php endif; ?>
  <button class="btn btn-sm" style="background:rgba(255,255,255,0.15);color:#fff;border:none"
          onclick="clearBulkSelection()">
    <i class="fas fa-times-circle"></i> Clear
  </button>
</div>

<?php if ($canHardDelete): ?>
<!-- ─── Permanent Delete Confirmation ─────────────────────── -->
<div class="modal-backdrop" id="bulk-delete-modal">
  <div class="modal" style="max-width:480px">
    <div class="modal-header">
      <div class="modal-title" style="color:var(--danger)">
        <i class="fas fa-triangle-exclamation" style="margin-right:6px"></i>Delete Contacts Permanently
      </div>
      <button class="modal-close" onclick="Modal.close('bulk-delete-modal')">&times;</button>
    </div>
    <div class="modal-body">
      <div class="alert alert-danger" style="margin-bottom:18px">
        <i class="fas fa-circle-exclamation"></i>
        <span>This cannot be undone. <strong id="bd-target">0 contacts</strong> will be erased.</span>
      </div>

      <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px">
        Contacts that appear in a campaign cannot be erased without destroying that
        campaign's record of who was pushed to, so they are handled separately:
      </p>

      <label style="display:flex;gap:10px;align-items:flex-start;font-size:13px;margin-bottom:18px;cursor:pointer">
        <input type="checkbox" id="bd-keep-history" checked style="margin-top:3px;accent-color:var(--secondary)"/>
        <span>
          <strong>Deactivate contacts with campaign history</strong><br/>
          <span style="color:var(--text-muted)">Uncheck to leave them untouched instead.</span>
        </span>
      </label>

      <div class="form-group" style="margin-bottom:0">
        <label class="form-label">Type <strong>DELETE</strong> to confirm</label>
        <input type="text" id="bd-confirm" class="form-control" placeholder="DELETE"
               autocomplete="off" spellcheck="false"/>
      </div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-light" onclick="Modal.close('bulk-delete-modal')">Cancel</button>
      <button type="button" class="btn btn-danger" id="bd-submit" disabled onclick="confirmBulkDelete()">
        <i class="fas fa-trash-alt"></i> Delete Permanently
      </button>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
// ─── Bulk contact actions ───────────────────────────────────
const BULK = {
  total:    <?= (int)$total ?>,          // rows matching the current filter
  filters:  <?= json_encode($activeFilters, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  scope:    'selected',                  // 'selected' = ticked rows | 'filter' = every match
  deleting: 'selected',                  // scope the open delete modal applies to
};

function bulkCheckboxes() {
  return [...document.querySelectorAll('.row-check')];
}
function bulkCheckedIds() {
  return bulkCheckboxes().filter(cb => cb.checked).map(cb => parseInt(cb.dataset.id, 10));
}

function updateBulkBar() {
  const bar = document.getElementById('bulk-bar');
  if (!bar) return;

  const checked = bulkCheckedIds();
  if (BULK.scope === 'selected' && checked.length === 0) {
    bar.style.display = 'none';
    return;
  }
  bar.style.display = 'flex';

  const count  = document.getElementById('bulk-sel-count');
  const toggle = document.getElementById('bulk-scope-toggle');

  if (BULK.scope === 'filter') {
    count.textContent  = BULK.total.toLocaleString() + ' matching this filter selected';
    toggle.textContent = 'Use only the rows I ticked';
    toggle.onclick     = () => setBulkScope('selected');
    toggle.style.display = '';
  } else {
    count.textContent = checked.length.toLocaleString() + ' selected';
    if (BULK.total > checked.length) {
      toggle.textContent = 'Select all ' + BULK.total.toLocaleString() + ' matching this filter';
      toggle.onclick     = () => setBulkScope('filter');
      toggle.style.display = '';
    } else {
      toggle.style.display = 'none';
    }
  }

  // Only offer the state change that would actually do something.
  const rows = BULK.scope === 'filter'
    ? bulkCheckboxes()
    : bulkCheckboxes().filter(cb => cb.checked);
  const hasActive   = BULK.scope === 'filter' ? BULK.filters.status !== '0' : rows.some(cb => cb.dataset.status === '1');
  const hasInactive = BULK.scope === 'filter' ? BULK.filters.status !== '1' : rows.some(cb => cb.dataset.status === '0');

  const deact = document.getElementById('btn-bulk-deactivate');
  const act   = document.getElementById('btn-bulk-activate');
  if (deact) deact.style.display = hasActive   ? '' : 'none';
  if (act)   act.style.display   = hasInactive ? '' : 'none';
}

function setBulkScope(scope) {
  BULK.scope = scope;
  if (scope === 'filter') {
    const master = document.getElementById('check-all');
    bulkCheckboxes().forEach(cb => { cb.checked = true; });
    if (master) { master.checked = true; master.indeterminate = false; }
  }
  updateBulkBar();
}

function clearBulkSelection() {
  BULK.scope = 'selected';
  bulkCheckboxes().forEach(cb => { cb.checked = false; });
  const master = document.getElementById('check-all');
  if (master) { master.checked = false; master.indeterminate = false; }
  updateBulkBar();
}

(function initBulkCheckboxes() {
  const master = document.getElementById('check-all');
  if (master) {
    master.addEventListener('change', () => {
      BULK.scope = 'selected';
      bulkCheckboxes().forEach(cb => { cb.checked = master.checked; });
      master.indeterminate = false;
      updateBulkBar();
    });
  }
  bulkCheckboxes().forEach(cb => {
    cb.addEventListener('change', () => {
      BULK.scope = 'selected';
      const all     = bulkCheckboxes();
      const checked = all.filter(c => c.checked).length;
      if (master) {
        master.checked       = checked === all.length && all.length > 0;
        master.indeterminate = checked > 0 && checked < all.length;
      }
      updateBulkBar();
    });
  });
})();

function bulkPayload(action, extra = {}) {
  const payload = { action, scope: BULK.scope, ...extra };
  if (BULK.scope === 'filter') payload.filters = BULK.filters;
  else                         payload.ids     = bulkCheckedIds();
  return payload;
}

async function postBulk(payload, buttons) {
  buttons.forEach(b => { b.disabled = true; });
  try {
    const res = await apiFetch((window.APP_URL || '') + '/api/bulk_customer_action.php', payload);
    if (res.success) {
      Toast.success(res.message, 'Done');
      setTimeout(() => location.reload(), 1200);
      return true;
    }
    Toast.error(res.message || 'Action failed.', 'Error');
  } catch (_) {
    Toast.error('Network error — nothing was changed.', 'Error');
  }
  buttons.forEach(b => { b.disabled = false; });
  return false;
}

async function bulkCustomerAction(action) {
  const verb  = action === 'activate' ? 'Activate' : 'Deactivate';
  const count = BULK.scope === 'filter' ? BULK.total : bulkCheckedIds().length;
  if (!count) return;
  if (!confirm(verb + ' ' + count.toLocaleString() + ' contact(s)?')) return;

  const btn = document.getElementById('btn-bulk-' + action);
  const orig = btn ? btn.innerHTML : '';
  if (btn) btn.innerHTML = '<span class="spinner spinner-sm"></span> Working…';
  const ok = await postBulk(bulkPayload(action), [...document.querySelectorAll('#bulk-bar button')]);
  if (!ok && btn) btn.innerHTML = orig;
}

// ─── Permanent delete ───────────────────────────────────────
function openBulkDelete(scope) {
  // Called with 'filter' from the page header, with no argument from the bulk bar.
  if (!document.getElementById('bulk-delete-modal')) {
    Toast.error('Only an admin can permanently delete contacts.', 'Not permitted');
    return;
  }
  BULK.deleting = scope || BULK.scope;

  const count = BULK.deleting === 'filter' ? BULK.total : bulkCheckedIds().length;
  if (!count) { Toast.warning('Select at least one contact first.', 'Nothing selected'); return; }

  document.getElementById('bd-target').textContent =
    count.toLocaleString() + (count === 1 ? ' contact' : ' contacts')
    + (BULK.deleting === 'filter' ? ' matching the current filter' : '');

  const input  = document.getElementById('bd-confirm');
  const submit = document.getElementById('bd-submit');
  input.value     = '';
  submit.disabled = true;
  submit.innerHTML = '<i class="fas fa-trash-alt"></i> Delete Permanently';
  input.oninput = () => { submit.disabled = input.value.trim().toUpperCase() !== 'DELETE'; };

  Modal.open('bulk-delete-modal');
  setTimeout(() => input.focus(), 150);
}

async function confirmBulkDelete() {
  const input  = document.getElementById('bd-confirm');
  const submit = document.getElementById('bd-submit');
  if (input.value.trim().toUpperCase() !== 'DELETE') return;

  const payload = {
    action:       'delete',
    scope:        BULK.deleting,
    confirm:      'DELETE',
    keep_history: document.getElementById('bd-keep-history').checked,
  };
  if (BULK.deleting === 'filter') payload.filters = BULK.filters;
  else                            payload.ids     = bulkCheckedIds();

  submit.innerHTML = '<span class="spinner spinner-sm"></span> Deleting…';
  const ok = await postBulk(payload, [submit]);
  if (ok) Modal.close('bulk-delete-modal');
  else    submit.innerHTML = '<i class="fas fa-trash-alt"></i> Delete Permanently';
}
</script>

<?php require __DIR__ . '/../templates/footer.php'; ?>
