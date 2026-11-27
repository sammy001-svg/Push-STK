<?php
/**
 * Bulk Customer (contact) Action
 *
 * POST JSON:
 * {
 *   action:       'deactivate' | 'activate' | 'delete',
 *   scope:        'selected' | 'filter',
 *   ids:          [1,2,3],                       // scope = selected
 *   filters:      { q, group, status },          // scope = filter
 *   confirm:      'DELETE',                      // required when action = delete
 *   keep_history: true                           // delete: deactivate (instead of
 *                                                // skipping) contacts that are
 *                                                // referenced by a campaign
 * }
 *
 * Why 'delete' is not a plain DELETE:
 *   campaign_recipients.customer_id is a FOREIGN KEY onto customers(id) with no
 *   ON DELETE action, so erasing a contact that has ever been pushed to would
 *   either fail or (with a CASCADE) silently destroy campaign history. Those
 *   contacts are therefore excluded from the DELETE and reported back — either
 *   deactivated or left untouched, per keep_history.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');
Auth::start();
if (!Auth::isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Unauthorized.'], 401);
}
verifyCsrf();

const MAX_SELECTED_IDS = 2000;

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? '';
$scope  = $input['scope']  ?? 'selected';

if (!in_array($action, ['deactivate', 'activate', 'delete'], true)) {
    jsonResponse(['success' => false, 'message' => 'Unknown action.']);
}
if (!in_array($scope, ['selected', 'filter'], true)) {
    jsonResponse(['success' => false, 'message' => 'Unknown scope.']);
}

// Permanently erasing records is restricted, matching settings/index.php.
if ($action === 'delete' && !Auth::hasRole('super_admin', 'admin')) {
    jsonResponse([
        'success' => false,
        'message' => 'Only an admin can permanently delete contacts. You can deactivate them instead.',
    ], 403);
}
// Typed confirmation guards against an accidental "delete everything".
if ($action === 'delete' && strtoupper(trim((string)($input['confirm'] ?? ''))) !== 'DELETE') {
    jsonResponse(['success' => false, 'message' => 'Type DELETE to confirm permanent deletion.']);
}

// ── Resolve the target set into a reusable WHERE fragment ─────
// customers is always aliased `c` so the fragment stays unambiguous when
// embedded in a subquery against transactions (which also has status/phone).
if ($scope === 'filter') {
    $raw    = (array)($input['filters'] ?? []);
    $scalar = static fn($v) => is_scalar($v) ? (string)$v : '';
    $status = $scalar($raw['status'] ?? '');
    // Reject rather than coerce: '' means "active and inactive", so quietly
    // falling back to it would widen the target set instead of narrowing it.
    if (!in_array($status, ['', '0', '1'], true)) {
        jsonResponse(['success' => false, 'message' => 'Invalid status filter.']);
    }
    $filters = [
        'q'      => $scalar($raw['q']     ?? ''),
        'group'  => $scalar($raw['group'] ?? ''),
        'status' => $status,
    ];
    $f           = customerFilter($filters, 'c');
    $targetSql   = $f['sql'];
    $targetParam = $f['params'];
    $scopeLabel  = customerFilterLabel($filters);
} else {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', (array)($input['ids'] ?? []))
    )));
    if (!$ids) {
        jsonResponse(['success' => false, 'message' => 'No contacts selected.']);
    }
    if (count($ids) > MAX_SELECTED_IDS) {
        jsonResponse([
            'success' => false,
            'message' => 'Select at most ' . MAX_SELECTED_IDS . ' contacts at once, '
                       . 'or use "Apply to all matching this filter".',
        ]);
    }
    $ph          = implode(',', array_fill(0, count($ids), '?'));
    $targetSql   = "c.id IN ({$ph})";
    $targetParam = $ids;
    $scopeLabel  = count($ids) . ' selected contact(s)';
}

$matched = Database::count("SELECT COUNT(*) FROM customers c WHERE {$targetSql}", $targetParam);
if ($matched === 0) {
    jsonResponse(['success' => false, 'message' => 'No contacts matched — nothing was changed.']);
}

// ── Deactivate / Activate (reversible) ────────────────────────
if ($action === 'deactivate' || $action === 'activate') {
    $to   = $action === 'activate' ? 1 : 0;
    $from = $to === 1 ? 0 : 1;

    $affected = Database::query(
        "UPDATE customers c SET c.status = ? WHERE {$targetSql} AND c.status = ?",
        array_merge([$to], $targetParam, [$from])
    )->rowCount();

    $verb = $action === 'activate' ? 'activated' : 'deactivated';

    if ($affected === 0) {
        jsonResponse([
            'success'  => true,
            'affected' => 0,
            'message'  => "All {$matched} matching contact(s) were already "
                        . ($to === 1 ? 'active' : 'inactive') . '.',
        ]);
    }

    logActivity(Auth::userId(), "bulk_customer_{$action}", 'customers',
        "Bulk {$verb} {$affected} contact(s) — {$scopeLabel}");

    jsonResponse([
        'success'  => true,
        'affected' => $affected,
        'matched'  => $matched,
        'message'  => "{$affected} contact(s) {$verb}.",
    ]);
}

// ── Permanent delete ──────────────────────────────────────────
$keepHistory = (bool)($input['keep_history'] ?? true);

// Contacts referenced by a campaign cannot be erased without losing the
// campaign's own record of who was pushed to.
$linkedSql = "EXISTS (SELECT 1 FROM campaign_recipients r WHERE r.customer_id = c.id)";
$linked    = Database::count(
    "SELECT COUNT(*) FROM customers c WHERE {$targetSql} AND {$linkedSql}",
    $targetParam
);

$deleted = $deactivated = 0;

Database::beginTransaction();
try {
    // transactions.customer_id has no FK, so clear the pointer first instead of
    // leaving rows referencing an id that no longer exists. The transaction
    // itself (phone, amount, receipt) is preserved for reporting.
    Database::query(
        "UPDATE transactions SET customer_id = NULL
          WHERE customer_id IN (
              SELECT c.id FROM customers c WHERE {$targetSql} AND NOT {$linkedSql}
          )",
        $targetParam
    );

    $deleted = Database::query(
        "DELETE c FROM customers c WHERE {$targetSql} AND NOT {$linkedSql}",
        $targetParam
    )->rowCount();

    // Whatever is left in the target set is campaign-linked.
    if ($keepHistory && $linked > 0) {
        $deactivated = Database::query(
            "UPDATE customers c SET c.status = 0 WHERE {$targetSql} AND c.status = 1",
            $targetParam
        )->rowCount();
    }

    Database::commit();
} catch (Throwable $e) {
    Database::rollback();
    error_log('bulk_customer_action delete failed: ' . $e->getMessage());
    jsonResponse([
        'success' => false,
        'message' => 'Delete failed — no contacts were removed. Please try again.',
    ], 500);
}

$kept = $linked - $deactivated;

$parts = [];
if ($deleted > 0)     $parts[] = "{$deleted} contact(s) permanently deleted";
if ($deactivated > 0) $parts[] = "{$deactivated} deactivated instead (has campaign history)";
if ($kept > 0)        $parts[] = "{$kept} kept (has campaign history)";
$message = $parts ? ucfirst(implode(', ', $parts)) . '.' : 'Nothing was changed.';

logActivity(Auth::userId(), 'bulk_customer_delete', 'customers',
    "Bulk delete — {$scopeLabel}: {$deleted} deleted, {$deactivated} deactivated, {$kept} kept");

jsonResponse([
    'success'     => true,
    'matched'     => $matched,
    'deleted'     => $deleted,
    'deactivated' => $deactivated,
    'kept'        => $kept,
    'message'     => $message,
]);
