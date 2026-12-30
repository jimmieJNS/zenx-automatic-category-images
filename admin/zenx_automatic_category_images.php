<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Automatic Category Images — admin (v1.0.2).
 * Audit (missing / broken / shared), preview-first bulk assignment with
 * batched apply + progress, per-category manual pick, audit log with undo,
 * settings. Original zenX code; image files are never modified.
 */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxAutomaticCategoryImagesManager.php';

use ZenxAutomaticCategoryImagesManager as ACI;

function zaci_e($v): string
{
    return ACI::e($v);
}

function zaci_redirect(string $params): void
{
    // zen_href_link() returns an HTML-escaped URL (&amp; separators); a
    // Location header needs the raw & form or tab/action/cat_id are lost.
    zen_redirect(html_entity_decode(
        zen_href_link(FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES, $params),
        ENT_QUOTES, 'UTF-8'));
}

/**
 * URL for an href/action attribute. zen_href_link() already escapes &
 * to &amp; for HTML; escaping it again (zaci_e) produces &amp;amp;,
 * which the browser sends as amp;tab / amp;cat_id -- the click then
 * just reloads the Audit tab and Manual pick appears dead. Normalize
 * to exactly one level of escaping.
 */
function zaci_link(string $params): string
{
    return htmlspecialchars(html_entity_decode(
        zen_href_link(FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES, $params),
        ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
}

function zaci_thumb(string $image, string $alt = ''): string
{
    if ($image === '') {
        return '<span class="zaci-nothumb">no image</span>';
    }
    if (!ACI::imageFileExists($image)) {
        return '<span class="zaci-nothumb zaci-broken-thumb">broken file</span>';
    }
    return '<img class="zaci-thumb" src="' . zaci_e(ACI::imageUrl($image)) . '" alt="'
        . zaci_e($alt) . '" loading="lazy">';
}

function zaci_state_badge(string $state): string
{
    $map = [
        'missing' => ['text-bg-warning', 'Missing'],
        'broken' => ['text-bg-danger', 'Broken file'],
        'shared' => ['text-bg-info', 'Shared'],
        'ok' => ['text-bg-success', 'OK'],
    ];
    [$class, $label] = $map[$state] ?? ['text-bg-secondary', $state];
    return '<span class="badge ' . $class . '">' . zaci_e($label) . '</span>';
}

/** Options from the request, falling back to saved settings. */
function zaci_options(array $src): array
{
    $o = ACI::defaultOptions();
    if (isset($src['mode']) && in_array($src['mode'], ACI::MODES, true)) {
        $o['mode'] = $src['mode'];
    }
    foreach (['include_subcategories', 'logo_fallback', 'skip_empty', 'active_only'] as $key) {
        if (isset($src[$key])) {
            $o[$key] = $src[$key] === '1' || $src[$key] === 'true' || $src[$key] === 1;
        }
    }
    if (isset($src['prefer']) && in_array($src['prefer'], ['product', 'logo'], true)) {
        $o['prefer'] = $src['prefer'];
    }
    if (isset($src['batch_size'])) {
        $o['batch_size'] = max(1, min(500, (int)$src['batch_size']));
    }
    return $o;
}

function zaci_filters(array $src): array
{
    $parentId = (int)($src['parent_id'] ?? 0);
    $parentIdInput = (int)($src['parent_id_input'] ?? 0);
    if ($parentIdInput > 0) {
        $parentId = $parentIdInput;
    }
    $state = (string)($src['state'] ?? 'needs_image');
    if (!in_array($state, ['needs_image', 'missing', 'broken', 'shared', 'ok', 'all'], true)) {
        $state = 'needs_image';
    }
    return [
        'parent_id' => $parentId,
        'search' => trim((string)($src['q'] ?? '')),
        'state' => $state,
    ];
}

ACI::ensureTables();
$tab = (string)($_GET['tab'] ?? 'audit');
if (!in_array($tab, ['audit', 'preview', 'manual', 'history', 'settings'], true)) {
    $tab = 'audit';
}
$action = (string)($_GET['action'] ?? '');
$token = $_SESSION['securityToken'] ?? '';
$adminId = (int)($_SESSION['admin_id'] ?? 0);

// ------------------------------------------------------------ POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        if ($action === 'apply_chunk') {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Security token mismatch. Reload the page and try again.']);
            exit;
        }
        $messageStack->add_session('Security token mismatch', 'error');
        zaci_redirect('tab=' . $tab);
    }

    if ($action === 'preview') {
        $options = zaci_options($_POST);
        $filters = zaci_filters($_POST);
        $limit = max(1, min(1000, (int)($_POST['limit'] ?? 100)));
        $result = ACI::preview($options, $filters, $limit);
        $_SESSION['zenx_aci_preview'] = [
            'token' => bin2hex(random_bytes(8)),
            'options' => $options,
            'filters' => $filters,
            'limit' => $limit,
            'rows' => $result['rows'],
            'skipped' => $result['skipped'],
            'considered' => $result['considered'],
            'batch_id' => '',
            'created' => date('Y-m-d H:i:s'),
        ];
        unset($_SESSION['zenx_aci_apply_result']);
        $messageStack->add_session('Dry-run preview ready: ' . count($result['rows'])
            . ' proposed assignment(s). Nothing has been changed yet.', 'success');
        zaci_redirect('tab=preview');
    }

    if ($action === 'apply_chunk' || $action === 'apply_all') {
        $preview = $_SESSION['zenx_aci_preview'] ?? null;
        $fail = static function (string $msg) use ($action, $tab) {
            if ($action === 'apply_chunk') {
                header('Content-Type: application/json');
                echo json_encode(['error' => $msg]);
                exit;
            }
            global $messageStack;
            $messageStack->add_session($msg, 'error');
            zaci_redirect('tab=preview');
        };
        if (!ACI::isEnabled()) {
            $fail('zenX Automatic Category Images is switched off in Settings; applying is blocked.');
        }
        if (!$preview || empty($preview['rows'])
            || (string)($_POST['preview_token'] ?? '') !== (string)($preview['token'] ?? '')) {
            $fail('This preview has expired. Run the dry-run preview again, then apply.');
        }
        $ids = array_map('intval', is_array($_POST['apply_id'] ?? null) ? $_POST['apply_id'] : []);
        if (!$ids) {
            $fail('No categories were ticked to apply.');
        }
        $byId = [];
        foreach ($preview['rows'] as $row) {
            $byId[(int)$row['categories_id']] = $row;
        }
        $items = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $items[] = [
                'categories_id' => $id,
                'image' => $byId[$id]['proposed_image'],
                'source_type' => $byId[$id]['source_type'],
                'source_id' => $byId[$id]['source_id'],
            ];
        }
        $batchId = (string)($preview['batch_id'] ?? '');
        if ($batchId === '') {
            $batchId = ACI::newBatchId();
            $_SESSION['zenx_aci_preview']['batch_id'] = $batchId;
        }
        $mode = $preview['options']['mode'] ?? 'fix_broken';
        $chunkSize = max(1, (int)($preview['options']['batch_size'] ?? 50));
        if ($action === 'apply_all') {
            $applied = 0;
            $results = [];
            foreach (array_chunk($items, $chunkSize) as $chunk) {
                $res = ACI::applyBatch($chunk, $mode, $adminId, $batchId, 'apply');
                $applied += $res['applied'];
                $results = array_merge($results, $res['results']);
            }
            $_SESSION['zenx_aci_apply_result'] = [
                'batch_id' => $batchId, 'applied' => $applied, 'results' => $results,
            ];
            // Applied rows leave the preview so they cannot be applied twice.
            $doneIds = array_flip($ids);
            $_SESSION['zenx_aci_preview']['rows'] = array_values(array_filter(
                $preview['rows'],
                static fn($row) => !isset($doneIds[(int)$row['categories_id']])
            ));
            $messageStack->add_session("Applied $applied category image(s) in batch $batchId. "
                . 'Undo is on the History & Undo tab.', $applied ? 'success' : 'warning');
            zaci_redirect('tab=preview');
        }
        $res = ACI::applyBatch($items, $mode, $adminId, $batchId, 'apply');
        header('Content-Type: application/json');
        echo json_encode([
            'batch_id' => $batchId,
            'applied' => $res['applied'],
            'results' => $res['results'],
        ]);
        exit;
    }

    if ($action === 'manual_apply' || $action === 'manual_clear') {
        if (!ACI::isEnabled()) {
            $messageStack->add_session('zenX Automatic Category Images is switched off in Settings; applying is blocked.', 'error');
            zaci_redirect('tab=manual&cat_id=' . (int)($_POST['cat_id'] ?? 0));
        }
        $catId = (int)($_POST['cat_id'] ?? 0);
        $cat = ACI::category($catId);
        if (!$cat) {
            $messageStack->add_session('Pick a category first.', 'error');
            zaci_redirect('tab=manual');
        }
        if ($action === 'manual_clear') {
            $res = ACI::applyBatch([[
                'categories_id' => $catId, 'image' => '',
                'source_type' => 'manual_clear', 'source_id' => 0,
            ]], 'overwrite', $adminId, '', 'manual');
            $messageStack->add_session($res['applied']
                ? 'Category image cleared for ' . $cat['name'] . ' (batch ' . $res['batch_id'] . ', undo on History tab).'
                : 'Nothing changed: ' . ($res['results'][0]['message'] ?? 'unknown'),
                $res['applied'] ? 'success' : 'warning');
            zaci_redirect('tab=manual&cat_id=' . $catId);
        }
        $pick = json_decode((string)base64_decode((string)($_POST['pick'] ?? ''), true), true);
        if (!is_array($pick) || empty($pick['image'])) {
            $messageStack->add_session('Pick an image first, then Apply.', 'error');
            zaci_redirect('tab=manual&cat_id=' . $catId);
        }
        $res = ACI::applyBatch([[
            'categories_id' => $catId,
            'image' => (string)$pick['image'],
            'source_type' => (string)($pick['source_type'] ?? 'manual'),
            'source_id' => (int)($pick['source_id'] ?? 0),
        ]], 'overwrite', $adminId, '', 'manual');
        $messageStack->add_session($res['applied']
            ? 'Category image set for ' . $cat['name'] . ' (batch ' . $res['batch_id'] . ', undo on History tab).'
            : 'Nothing changed: ' . ($res['results'][0]['message'] ?? 'unknown'),
            $res['applied'] ? 'success' : 'warning');
        zaci_redirect('tab=manual&cat_id=' . $catId);
    }

    if ($action === 'undo') {
        $batchId = trim((string)($_POST['batch_id'] ?? ''));
        if ($batchId === '') {
            $batchId = ACI::lastUndoableBatch();
        }
        if ($batchId === '') {
            $messageStack->add_session('There is no batch left to undo.', 'warning');
            zaci_redirect('tab=history');
        }
        $res = ACI::undoBatch($batchId, $adminId);
        $skipped = count($res['results']) - $res['restored'];
        $messageStack->add_session("Undo of batch $batchId: restored {$res['restored']} category image(s)"
            . ($skipped ? ", $skipped left as-is (changed since, or category gone)" : '') . '.',
            $res['restored'] ? 'success' : 'warning');
        zaci_redirect('tab=history&batch_id=' . urlencode($batchId));
    }

    if ($action === 'settings') {
        global $db;
        $bools = ['ZENX_AUTO_CAT_IMG_ENABLED', 'ZENX_AUTO_CAT_IMG_INCLUDE_SUBCATS',
            'ZENX_AUTO_CAT_IMG_LOGO_FALLBACK', 'ZENX_AUTO_CAT_IMG_SKIP_EMPTY',
            'ZENX_AUTO_CAT_IMG_ACTIVE_ONLY'];
        foreach ($bools as $key) {
            $val = (($_POST[$key] ?? 'false') === 'true') ? 'true' : 'false';
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '$val',"
                . " last_modified = NOW() WHERE configuration_key = '$key'");
        }
        $mode = in_array($_POST['ZENX_AUTO_CAT_IMG_DEFAULT_MODE'] ?? '', ACI::MODES, true)
            ? $_POST['ZENX_AUTO_CAT_IMG_DEFAULT_MODE'] : 'fix_broken';
        $prefer = in_array($_POST['ZENX_AUTO_CAT_IMG_PREFER'] ?? '', ['product', 'logo'], true)
            ? $_POST['ZENX_AUTO_CAT_IMG_PREFER'] : 'product';
        $batch = max(1, min(500, (int)($_POST['ZENX_AUTO_CAT_IMG_BATCH_SIZE'] ?? 50)));
        $patterns = trim((string)($_POST['ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS'] ?? ''));
        $updates = [
            'ZENX_AUTO_CAT_IMG_DEFAULT_MODE' => $mode,
            'ZENX_AUTO_CAT_IMG_PREFER' => $prefer,
            'ZENX_AUTO_CAT_IMG_BATCH_SIZE' => (string)$batch,
            'ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS' => $patterns,
        ];
        foreach ($updates as $key => $val) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '"
                . zen_db_input($val) . "', last_modified = NOW() WHERE configuration_key = '$key'");
        }
        $messageStack->add_session('zenX Automatic Category Images settings saved.', 'success');
        zaci_redirect('tab=settings');
    }
}

$stats = ACI::auditStats();
$defaults = ACI::defaultOptions();
$tabs = ['audit' => 'Audit', 'preview' => 'Preview & Apply', 'manual' => 'Manual Pick',
    'history' => 'History & Undo', 'settings' => 'Settings'];
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-aci-admin form { display: block; }
.zenx-aci-admin input[type="hidden"] { display: none !important; }
.zenx-aci-admin .form-label { display: block; font-weight: 600; margin-bottom: .25rem; }
.zenx-aci-admin .zaci-thumb { display: block; width: 72px !important; max-width: 72px; height: 50px !important; object-fit: cover; border-radius: 4px; border: 1px solid #ccc; background: #fff; }
.zenx-aci-admin .zaci-thumb-lg { width: 120px !important; max-width: 120px; height: 84px !important; }
.zenx-aci-admin .zaci-nothumb { display: inline-flex; align-items: center; justify-content: center; width: 72px; height: 50px; border: 1px dashed #999; border-radius: 4px; font-size: .72rem; color: #666; text-align: center; }
.zenx-aci-admin .zaci-broken-thumb { border-color: #c00; color: #c00; }
.zenx-aci-admin .zaci-path { font-size: .78rem; word-break: break-all; }
.zenx-aci-admin .zaci-pick-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .75rem; }
.zenx-aci-admin .zaci-pick { border: 1px solid #ccc; border-radius: 6px; padding: .5rem; cursor: pointer; display: block; }
.zenx-aci-admin .zaci-pick img { display: block; width: 100% !important; max-width: 100%; height: 90px !important; object-fit: cover; border-radius: 4px; background: #fff; }
.zenx-aci-admin .zaci-pick input { margin-right: .35rem; }
body.zenx-dark .zenx-aci-admin .card,
body.zenx-dark .zenx-aci-admin .zaci-pick { background: #1e2430; border-color: #3a4356; color: #e8ecf3; }
body.zenx-dark .zenx-aci-admin .table { color: #e8ecf3; }
body.zenx-dark .zenx-aci-admin .table > :not(caption) > * > * { background-color: transparent; color: #e8ecf3; border-color: #3a4356; }
body.zenx-dark .zenx-aci-admin .form-label,
body.zenx-dark .zenx-aci-admin label,
body.zenx-dark .zenx-aci-admin h1, body.zenx-dark .zenx-aci-admin h2,
body.zenx-dark .zenx-aci-admin h3 { color: #e8ecf3; }
body.zenx-dark .zenx-aci-admin .text-muted,
body.zenx-dark .zenx-aci-admin .form-text { color: #aab4c4 !important; }
body.zenx-dark .zenx-aci-admin .form-control,
body.zenx-dark .zenx-aci-admin .form-select { background: #141922; color: #e8ecf3; border-color: #3a4356; }
body.zenx-dark .zenx-aci-admin .zaci-nothumb { color: #aab4c4; border-color: #55617a; }
body.zenx-dark .zenx-aci-admin .nav-tabs .nav-link { color: #aab4c4; }
body.zenx-dark .zenx-aci-admin .nav-tabs .nav-link.active { background: #1e2430; color: #fff; border-color: #3a4356 #3a4356 transparent; }
.zxmg-help{border:1px solid #dbe3ec;border-radius:12px;background:#fff;color:#1c2733;padding:12px 16px;margin:14px 0}
.zxmg-help>summary{cursor:pointer;font-weight:700;font-size:16px;list-style:none}
.zxmg-help>summary::-webkit-details-marker{display:none}
.zxmg-help>summary:before{content:"\25B8 ";color:#2b6cb0}
.zxmg-help[open]>summary:before{content:"\25BE "}
.zxmg-help div{margin-top:8px}
.zxmg-badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
.zxmg-badge.good{background:#dff2e2;color:#14532d}
.zxmg-badge.warn{background:#fdf0d3;color:#713f12}
.zxmg-badge.bad{background:#fbe0e0;color:#7f1d1d}
.zxmg-badge.muted{background:#e5e7eb;color:#374151}
.zxmg-savebar{position:sticky;bottom:0;z-index:25;display:flex;gap:14px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:13px 16px;margin-top:16px;box-shadow:0 -2px 10px rgba(0,0,0,.08);color:#1c2733}
.zxmg-unsaved{display:none;font-weight:700;color:#92400e;background:#fef3c7;border-radius:999px;padding:5px 13px}
.zxmg-unsaved.on{display:inline-block}
body.zenx-admin-skin.zenx-dark .zxmg-help{background:#1e242e;border-color:#39434f;color:#e2e8f0}
body.zenx-admin-skin.zenx-dark .zxmg-badge{background:#31435a;color:#d6e7f8}
body.zenx-admin-skin.zenx-dark .zxmg-badge.good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zxmg-badge.warn{background:#4a3a17;color:#f5dfae}
body.zenx-admin-skin.zenx-dark .zxmg-badge.bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zxmg-badge.muted{background:#374151;color:#e5e7eb}
body.zenx-admin-skin.zenx-dark .zxmg-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
body.zenx-admin-skin.zenx-dark .zxmg-unsaved{color:#fde68a;background:#4a3a17}
body.zenx-dark .zxmg-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
body.zenx-dark .zxmg-unsaved{color:#fde68a;background:#4a3a17}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-aci-admin">
  <h1 class="h3">zenX Automatic Category Images <small class="text-muted"><?= ACI::VERSION ?></small></h1>
  <p class="text-muted">Audit category images, preview automatic assignments (dry run first),
     apply in batches, pick manually per category, and undo any batch.
     Image files are never modified; existing category images are only replaced in overwrite mode or by a manual pick.</p>
  <?php if (!ACI::isEnabled()) { ?>
  <div class="alert alert-warning">This module is switched <strong>off</strong> in Settings — audit and preview work, applying is blocked.</div>
  <?php } ?>
  <div class="row g-3 mb-3">
    <?php
    $cards = [
        ['Categories (active)', number_format($stats['active']) . ' / ' . number_format($stats['total'])],
        ['Missing image (active)', number_format($stats['missing_active'])],
        ['Broken image file', number_format($stats['broken'])],
        ['Shared image files', number_format($stats['shared_files']) . ' (' . number_format($stats['shared_categories']) . ' categories)'],
        ['With an image', number_format($stats['with_image'])],
        ['Active coverage', $stats['coverage_pct'] . '%'],
    ];
    foreach ($cards as [$label, $num]) { ?>
    <div class="col-6 col-md-2"><div class="card h-100"><div class="card-body">
      <div class="h5 mb-0"><?= zaci_e($num) ?></div>
      <div class="text-muted small"><?= zaci_e($label) ?></div>
    </div></div></div>
    <?php } ?>
  </div>
  <ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => $label) { ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $key ? ' active' : '' ?>"
      href="<?= zaci_link('tab=' . $key) ?>"><?= zaci_e($label) ?></a></li>
    <?php } ?>
  </ul>
<?php
// Shared filter-form pieces -------------------------------------------------
$topCategories = [];
foreach (ACI::categories() as $cat) {
    if ($cat['parent_id'] === 0) {
        $topCategories[] = $cat;
    }
}
usort($topCategories, static fn($a, $b) => strcmp($a['name'], $b['name']));

function zaci_parent_select(array $topCategories, int $selected): void
{
    ?>
    <label class="form-label">Parent category (includes its subcategories)</label>
    <select class="form-select" name="parent_id">
      <option value="0">All categories</option>
      <?php foreach ($topCategories as $top) { ?>
      <option value="<?= (int)$top['id'] ?>"<?= $selected === (int)$top['id'] ? ' selected' : '' ?>>
        <?= zaci_e($top['name']) ?> (#<?= (int)$top['id'] ?>)</option>
      <?php } ?>
    </select>
    <div class="form-text">Or type any category ID below to scope to that branch.</div>
    <?php
}

function zaci_options_fields(array $o): void
{
    ?>
    <div class="col-md-3"><label class="form-label">Apply mode</label>
      <select class="form-select" name="mode">
        <option value="fill_missing"<?= $o['mode'] === 'fill_missing' ? ' selected' : '' ?>>Fill missing only</option>
        <option value="fix_broken"<?= $o['mode'] === 'fix_broken' ? ' selected' : '' ?>>Fill missing + fix broken files</option>
        <option value="overwrite"<?= $o['mode'] === 'overwrite' ? ' selected' : '' ?>>Overwrite existing images too</option>
      </select>
      <div class="form-text">Existing images are never replaced unless overwrite is chosen.</div></div>
    <div class="col-md-2"><label class="form-label">Prefer</label>
      <select class="form-select" name="prefer">
        <option value="product"<?= $o['prefer'] === 'product' ? ' selected' : '' ?>>Best product image</option>
        <option value="logo"<?= $o['prefer'] === 'logo' ? ' selected' : '' ?>>Manufacturer logo</option>
      </select></div>
    <div class="col-md-2"><label class="form-label">Include subcategories</label>
      <select class="form-select" name="include_subcategories">
        <option value="1"<?= $o['include_subcategories'] ? ' selected' : '' ?>>Yes</option>
        <option value="0"<?= !$o['include_subcategories'] ? ' selected' : '' ?>>No — direct products only</option>
      </select></div>
    <div class="col-md-2"><label class="form-label">Logo / product fallback</label>
      <select class="form-select" name="logo_fallback">
        <option value="1"<?= $o['logo_fallback'] ? ' selected' : '' ?>>Yes</option>
        <option value="0"<?= !$o['logo_fallback'] ? ' selected' : '' ?>>No</option>
      </select></div>
    <div class="col-md-2"><label class="form-label">Skip empty categories</label>
      <select class="form-select" name="skip_empty">
        <option value="1"<?= $o['skip_empty'] ? ' selected' : '' ?>>Yes</option>
        <option value="0"<?= !$o['skip_empty'] ? ' selected' : '' ?>>No</option>
      </select></div>
    <div class="col-md-1"><label class="form-label">Active only</label>
      <select class="form-select" name="active_only">
        <option value="1"<?= $o['active_only'] ? ' selected' : '' ?>>Yes</option>
        <option value="0"<?= !$o['active_only'] ? ' selected' : '' ?>>No</option>
      </select></div>
    <?php
}

if ($tab === 'audit') {
    $filters = zaci_filters($_GET);
    $pageNum = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $cats = ACI::categories();
    $directCounts = ACI::directProductCounts();
    $scopeIds = null;
    if ($filters['parent_id'] > 0 && isset($cats[$filters['parent_id']])) {
        $scopeIds = array_flip(ACI::descendantIds($filters['parent_id']));
    }
    $search = strtolower($filters['search']);
    $matched = [];
    foreach ($cats as $id => $cat) {
        if ($scopeIds !== null && !isset($scopeIds[$id])) {
            continue;
        }
        $state = ACI::imageState($cat);
        if ($filters['state'] === 'needs_image' && $state !== 'missing' && $state !== 'broken') {
            continue;
        }
        if (in_array($filters['state'], ['missing', 'broken', 'shared', 'ok'], true) && $state !== $filters['state']) {
            continue;
        }
        if ($search !== '' && strpos(strtolower(ACI::categoryPath($id)), $search) === false
            && (string)$id !== $search) {
            continue;
        }
        $matched[] = ['cat' => $cat, 'state' => $state, 'path' => ACI::categoryPath($id)];
    }
    usort($matched, static fn($a, $b) => strcmp($a['path'], $b['path']));
    $totalMatched = count($matched);
    $pages = max(1, (int)ceil($totalMatched / $perPage));
    if ($pageNum > $pages) {
        $pageNum = $pages;
    }
    $pageRows = array_slice($matched, ($pageNum - 1) * $perPage, $perPage);
    $baseParams = 'tab=audit&state=' . $filters['state'] . '&parent_id=' . $filters['parent_id']
        . '&q=' . urlencode($filters['search']);
?>
  <form method="get" class="row g-2 mb-3">
    <input type="hidden" name="cmd" value="zenx_automatic_category_images">
    <input type="hidden" name="tab" value="audit">
    <div class="col-md-3"><label class="form-label">Show</label>
      <select class="form-select" name="state">
        <?php foreach (['needs_image' => 'Needs an image (missing + broken)', 'missing' => 'Missing image',
            'broken' => 'Broken image file', 'shared' => 'Shared image', 'ok' => 'OK (own working image)',
            'all' => 'All categories'] as $value => $label) { ?>
        <option value="<?= $value ?>"<?= $filters['state'] === $value ? ' selected' : '' ?>><?= zaci_e($label) ?></option>
        <?php } ?>
      </select></div>
    <div class="col-md-3"><?php zaci_parent_select($topCategories, $filters['parent_id']); ?></div>
    <div class="col-md-2"><label class="form-label">Parent category ID</label>
      <input class="form-control" type="number" min="0" name="parent_id_input" value=""
        placeholder="optional"></div>
    <div class="col-md-2"><label class="form-label">Search name / path / ID</label>
      <input class="form-control" name="q" value="<?= zaci_e($filters['search']) ?>"></div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Audit</button></div>
  </form>
  <p class="text-muted"><?= number_format($totalMatched) ?> categor<?= $totalMatched === 1 ? 'y' : 'ies' ?>
     — page <?= $pageNum ?> of <?= $pages ?>. “Would assign” uses your saved settings and changes nothing.</p>
  <div class="table-responsive"><table class="table table-striped align-middle">
    <thead><tr><th>Current</th><th>Category</th><th>State</th><th>Products / children</th>
      <th>Would assign (preview)</th><th></th></tr></thead>
    <tbody>
    <?php if (!$pageRows) { ?><tr><td colspan="6" class="text-muted">Nothing matches these filters.</td></tr><?php } ?>
    <?php foreach ($pageRows as $row) {
        $cat = $row['cat'];
        $proposal = null;
        if ($row['state'] === 'missing' || $row['state'] === 'broken') {
            $proposal = ACI::propose((int)$cat['id'], $defaults);
        }
        $sharedBy = ACI::imageCategoryUseCount($cat['image']);
    ?>
    <tr>
      <td><?= zaci_thumb($cat['image'], $cat['name']) ?>
        <?php if ($cat['image'] !== '') { ?><div class="zaci-path text-muted"><?= zaci_e($cat['image']) ?></div><?php } ?></td>
      <td><?= zaci_e($row['path']) ?>
        <div class="small text-muted">#<?= (int)$cat['id'] ?><?= $cat['status'] ? '' : ' · switched off' ?></div></td>
      <td><?= zaci_state_badge($row['state']) ?>
        <?php if ($sharedBy > 1) { ?><div class="small text-muted">shared by <?= $sharedBy ?> categories</div><?php } ?></td>
      <td><?= number_format($directCounts[(int)$cat['id']] ?? 0) ?> direct<br>
        <span class="text-muted small"><?= count(ACI::childIds((int)$cat['id'])) ?> subcategories</span></td>
      <td><?php if ($proposal) { ?>
          <?= zaci_thumb($proposal['image'], $proposal['source_name']) ?>
          <div class="small"><?= zaci_e($proposal['source_name']) ?></div>
          <div class="zaci-path text-muted"><?= zaci_e($proposal['image']) ?></div>
        <?php } elseif ($row['state'] === 'missing' || $row['state'] === 'broken') { ?>
          <span class="text-muted">No usable product image or logo found</span>
        <?php } else { ?><span class="text-muted">—</span><?php } ?></td>
      <td><a class="btn btn-outline-secondary btn-sm"
        href="<?= zaci_link('tab=manual&cat_id=' . (int)$cat['id']) ?>">Manual pick</a></td>
    </tr>
    <?php } ?>
    </tbody></table></div>
  <?php if ($pages > 1) { ?>
  <p>
    <?php if ($pageNum > 1) { ?><a class="btn btn-outline-secondary btn-sm"
      href="<?= zaci_link($baseParams . '&page=' . ($pageNum - 1)) ?>">← Prev</a><?php } ?>
    <?php if ($pageNum < $pages) { ?><a class="btn btn-outline-secondary btn-sm"
      href="<?= zaci_link($baseParams . '&page=' . ($pageNum + 1)) ?>">Next →</a><?php } ?>
  </p>
  <?php } ?>

<?php } elseif ($tab === 'preview') {
    $preview = $_SESSION['zenx_aci_preview'] ?? null;
    $applyResult = $_SESSION['zenx_aci_apply_result'] ?? null;
    $formOptions = $preview['options'] ?? $defaults;
    $formFilters = $preview['filters'] ?? ['parent_id' => 0, 'search' => '', 'state' => 'needs_image'];
    $formLimit = (int)($preview['limit'] ?? 100);
?>
  <div class="card mb-3"><div class="card-body">
    <h2 class="h5">1. Dry-run preview (changes nothing)</h2>
    <form method="post" action="<?= zaci_link('tab=preview&action=preview') ?>">
      <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
      <div class="row g-2">
        <?php zaci_options_fields($formOptions); ?>
        <div class="col-md-3"><?php zaci_parent_select($topCategories, (int)$formFilters['parent_id']); ?></div>
        <div class="col-md-2"><label class="form-label">Parent category ID</label>
          <input class="form-control" type="number" min="0" name="parent_id_input" value="" placeholder="optional"></div>
        <div class="col-md-2"><label class="form-label">Show</label>
          <select class="form-select" name="state">
            <?php foreach (['needs_image' => 'Needs an image', 'missing' => 'Missing only',
                'broken' => 'Broken only', 'shared' => 'Shared image', 'all' => 'All categories'] as $value => $label) { ?>
            <option value="<?= $value ?>"<?= $formFilters['state'] === $value ? ' selected' : '' ?>><?= zaci_e($label) ?></option>
            <?php } ?>
          </select></div>
        <div class="col-md-2"><label class="form-label">Search name / path / ID</label>
          <input class="form-control" name="q" value="<?= zaci_e($formFilters['search']) ?>"></div>
        <div class="col-md-1"><label class="form-label">Max rows</label>
          <select class="form-select" name="limit">
            <?php foreach ([25, 50, 100, 250, 500, 1000] as $n) { ?>
            <option value="<?= $n ?>"<?= $formLimit === $n ? ' selected' : '' ?>><?= $n ?></option>
            <?php } ?>
          </select></div>
        <div class="col-md-2"><label class="form-label">Batch size</label>
          <input class="form-control" type="number" min="1" max="500" name="batch_size"
            value="<?= (int)$formOptions['batch_size'] ?>">
          <div class="form-text">Applied per chunk, with progress.</div></div>
      </div>
      <button class="btn btn-primary mt-3">Run dry-run preview</button>
      <span class="text-muted ms-2">Preview only — no category is changed until you apply below.</span>
    </form>
  </div></div>

  <?php if ($applyResult) { ?>
  <div class="card mb-3"><div class="card-body">
    <h2 class="h5">Last apply — batch <?= zaci_e($applyResult['batch_id']) ?></h2>
    <p><?= (int)$applyResult['applied'] ?> applied, <?= count($applyResult['results']) - (int)$applyResult['applied'] ?> skipped.
       <a href="<?= zaci_link('tab=history&batch_id=' . urlencode($applyResult['batch_id'])) ?>">View / undo this batch</a></p>
    <div class="table-responsive"><table class="table table-sm align-middle">
      <thead><tr><th>Category</th><th>Assigned image</th><th>Result</th></tr></thead><tbody>
      <?php foreach ($applyResult['results'] as $res) { ?>
      <tr><td>#<?= (int)$res['categories_id'] ?> <?= zaci_e(ACI::categoryPath((int)$res['categories_id'])) ?></td>
        <td class="zaci-path"><?= zaci_e($res['image']) ?></td>
        <td><?= zaci_e($res['status']) ?> — <?= zaci_e($res['message']) ?></td></tr>
      <?php } ?>
      </tbody></table></div>
  </div></div>
  <?php } ?>

  <?php if ($preview) { ?>
  <div class="card"><div class="card-body">
    <h2 class="h5">2. Review and apply</h2>
    <p class="text-muted">Preview from <?= zaci_e($preview['created']) ?> · mode
      <strong><?= zaci_e($preview['options']['mode']) ?></strong> ·
      <?= count($preview['rows']) ?> proposed, <?= (int)$preview['considered'] ?> considered.
      Untick anything you do not want. Applying writes the category image, logs the previous
      value for undo, and clears stale thumbnails. Image files are never modified.</p>
    <?php if (!empty($preview['skipped'])) { ?>
    <ul class="text-muted">
      <?php foreach ($preview['skipped'] as $reason => $count) { ?>
      <li><?= number_format($count) ?> skipped — <?= zaci_e($reason) ?></li>
      <?php } ?>
    </ul>
    <?php } ?>
    <?php if (!$preview['rows']) { ?>
    <p class="text-muted">No assignments proposed with these options. Try including subcategories,
       the manufacturer-logo fallback, or a wider parent category.</p>
    <?php } else { ?>
    <form id="zaci-apply-form" method="post"
      action="<?= zaci_link('tab=preview&action=apply_all') ?>"
      data-chunk-size="<?= max(1, (int)$preview['options']['batch_size']) ?>"
      data-chunk-url="<?= zaci_link('tab=preview&action=apply_chunk') ?>">
      <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
      <input type="hidden" name="preview_token" value="<?= zaci_e($preview['token']) ?>">
      <div class="mb-2">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="zaci-check-all">Tick all</button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="zaci-check-none">Untick all</button>
        <span class="text-muted ms-2" id="zaci-selected-count"></span>
      </div>
      <div class="table-responsive"><table class="table table-striped align-middle">
        <thead><tr><th>Apply</th><th>Category</th><th>Current</th><th>Proposed</th><th>Why</th></tr></thead>
        <tbody>
        <?php foreach ($preview['rows'] as $row) { ?>
        <tr>
          <td><input class="form-check-input zaci-apply-check" type="checkbox" name="apply_id[]"
            value="<?= (int)$row['categories_id'] ?>" checked></td>
          <td><?= zaci_e($row['path']) ?>
            <div class="small text-muted">#<?= (int)$row['categories_id'] ?><?= $row['status'] ? '' : ' · switched off' ?></div></td>
          <td><?= zaci_thumb($row['current_image'], $row['name']) ?> <?= zaci_state_badge($row['current_state']) ?>
            <?php if ($row['current_image'] !== '') { ?><div class="zaci-path text-muted"><?= zaci_e($row['current_image']) ?></div><?php } ?></td>
          <td><?= zaci_thumb($row['proposed_image'], $row['source_name']) ?>
            <div class="zaci-path text-muted"><?= zaci_e($row['proposed_image']) ?></div>
            <?php if ((int)$row['shared_by'] > 0) { ?>
            <div class="small text-muted">Already used by <?= (int)$row['shared_by'] ?> categor<?= (int)$row['shared_by'] === 1 ? 'y' : 'ies' ?> (path assignment only — file untouched)</div>
            <?php } ?></td>
          <td><?= zaci_e($row['reason']) ?><div class="small text-muted"><?= zaci_e($row['source_name']) ?></div></td>
        </tr>
        <?php } ?>
        </tbody></table></div>
      <div class="zxmg-savebar"><div style="flex:1 1 100%">
      <div class="progress mb-2" id="zaci-progress-wrap" style="display:none">
        <div class="progress-bar" id="zaci-progress" role="progressbar" style="width:0%">0%</div>
      </div>
      <div id="zaci-apply-status" class="mb-2"></div>
      <button class="btn btn-success" id="zaci-apply-btn"
        onclick="return confirm('Apply the ticked category images? Previous values are logged and the batch can be undone.')">
        Apply ticked assignments</button>
      <span class="text-muted ms-2">Runs in batches of <?= max(1, (int)$preview['options']['batch_size']) ?> with progress.</span>
      <span class="zxmg-unsaved" id="zaci-unsaved">Tick changes not applied yet</span>
      </div></div>
    </form>
    <?php } ?>
  </div></div>
  <?php } ?>

<?php } elseif ($tab === 'manual') {
    $catId = (int)($_GET['cat_id'] ?? 0);
    $cat = $catId > 0 ? ACI::category($catId) : null;
    $includeSub = isset($_GET['include_subcategories'])
        ? $_GET['include_subcategories'] === '1' : $defaults['include_subcategories'];
    $searchQ = trim((string)($_GET['q'] ?? ''));
    $matches = [];
    if ($searchQ !== '') {
        $needle = strtolower($searchQ);
        foreach (ACI::categories() as $id => $c) {
            if (strpos(strtolower(ACI::categoryPath($id)), $needle) !== false || (string)$id === $searchQ) {
                $matches[] = ['cat' => $c, 'path' => ACI::categoryPath($id), 'state' => ACI::imageState($c)];
                if (count($matches) >= 40) {
                    break;
                }
            }
        }
        usort($matches, static fn($a, $b) => strcmp($a['path'], $b['path']));
    }
?>
  <form method="get" class="row g-2 mb-3">
    <input type="hidden" name="cmd" value="zenx_automatic_category_images">
    <input type="hidden" name="tab" value="manual">
    <div class="col-md-6"><label class="form-label">Find a category (name, path or ID)</label>
      <input class="form-control" name="q" value="<?= zaci_e($searchQ) ?>" placeholder="Start typing a category name…"></div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Find category</button></div>
  </form>
  <?php if ($searchQ !== '' && !$cat) { ?>
    <?php if (!$matches) { ?><p class="text-muted">No categories match “<?= zaci_e($searchQ) ?>”.</p><?php } ?>
    <div class="list-group mb-3">
      <?php foreach ($matches as $m) { ?>
      <a class="list-group-item list-group-item-action"
         href="<?= zaci_link('tab=manual&cat_id=' . (int)$m['cat']['id']) ?>">
        <?= zaci_thumb($m['cat']['image'], $m['cat']['name']) ?>
        <?= zaci_e($m['path']) ?> <span class="text-muted">#<?= (int)$m['cat']['id'] ?></span>
        <?= zaci_state_badge($m['state']) ?></a>
      <?php } ?>
    </div>
  <?php } ?>
  <?php if ($cat) {
      $candidates = ACI::productImageCandidates($catId, $includeSub, 48);
      $logos = ACI::manufacturerLogos($catId, $includeSub);
      $state = ACI::imageState($cat);
  ?>
  <div class="card mb-3"><div class="card-body">
    <h2 class="h5"><?= zaci_e(ACI::categoryPath($catId)) ?> <span class="text-muted">#<?= $catId ?></span></h2>
    <div class="row g-3 align-items-center">
      <div class="col-md-3">
        <?= zaci_thumb($cat['image'], $cat['name']) ?> <?= zaci_state_badge($state) ?>
        <div class="zaci-path text-muted"><?= zaci_e($cat['image'] !== '' ? $cat['image'] : '(no image set)') ?></div>
        <?php if (ACI::imageCategoryUseCount($cat['image']) > 1) { ?>
        <div class="small text-muted">This image file is shared by <?= ACI::imageCategoryUseCount($cat['image']) ?>
          categories. Changing this category only changes its assignment — the file is never touched.</div>
        <?php } ?>
      </div>
      <div class="col-md-5">
        <form method="get" class="row g-2">
          <input type="hidden" name="cmd" value="zenx_automatic_category_images">
          <input type="hidden" name="tab" value="manual">
          <input type="hidden" name="cat_id" value="<?= $catId ?>">
          <div class="col-8"><label class="form-label">Product images from</label>
            <select class="form-select" name="include_subcategories">
              <option value="1"<?= $includeSub ? ' selected' : '' ?>>This category + subcategories</option>
              <option value="0"<?= !$includeSub ? ' selected' : '' ?>>This category only</option>
            </select></div>
          <div class="col-4 d-flex align-items-end"><button class="btn btn-outline-primary w-100">Refresh</button></div>
        </form>
      </div>
      <div class="col-md-4">
        <form method="post"
          action="<?= zaci_link('tab=manual&action=manual_clear') ?>"
          onsubmit="return confirm('Clear this category image? The previous value is logged and can be undone.')">
          <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
          <input type="hidden" name="cat_id" value="<?= $catId ?>">
          <button class="btn btn-outline-danger"<?= $cat['image'] === '' ? ' disabled' : '' ?>>Clear category image</button>
        </form>
      </div>
    </div>
  </div></div>

  <form method="post"
    action="<?= zaci_link('tab=manual&action=manual_apply') ?>"
    onsubmit="return confirm('Set this category image to the picked image? The previous value is logged and can be undone.')">
    <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
    <input type="hidden" name="cat_id" value="<?= $catId ?>">
    <h3 class="h6">Product images in this category<?= $includeSub ? ' and subcategories' : '' ?>
      (<?= count($candidates) ?> usable, best first)</h3>
    <?php if (!$candidates) { ?>
    <p class="text-muted">No usable product images found<?= $includeSub ? '' : ' — try including subcategories' ?>.
       Placeholder “no picture” images are never offered.</p>
    <?php } else { ?>
    <div class="zaci-pick-grid mb-3">
      <?php foreach ($candidates as $cand) {
          $value = base64_encode(json_encode([
              'image' => $cand['image'], 'source_type' => 'manual_product',
              'source_id' => $cand['products_id'],
          ]));
      ?>
      <label class="zaci-pick">
        <input type="radio" name="pick" value="<?= zaci_e($value) ?>">
        <img src="<?= zaci_e(ACI::imageUrl($cand['image'])) ?>" alt="<?= zaci_e($cand['name']) ?>" loading="lazy">
        <div class="small"><?= zaci_e($cand['name']) ?><?= $cand['model'] !== '' ? ' [' . zaci_e($cand['model']) . ']' : '' ?></div>
        <div class="zaci-path text-muted"><?= zaci_e($cand['image']) ?></div>
        <div class="small text-muted"><?= $cand['direct'] ? 'Direct product' : 'Subcategory product' ?>
          <?= $cand['width'] ? ' · ' . (int)$cand['width'] . 'x' . (int)$cand['height'] : '' ?>
          <?= $cand['uses'] > 1 ? ' · used by ' . (int)$cand['uses'] . ' products here' : '' ?></div>
      </label>
      <?php } ?>
    </div>
    <?php } ?>
    <h3 class="h6">Manufacturer logos present here (<?= count($logos) ?>)</h3>
    <?php if (!$logos) { ?>
    <p class="text-muted">No manufacturer logos available for the products in this category.</p>
    <?php } else { ?>
    <div class="zaci-pick-grid mb-3">
      <?php foreach ($logos as $logo) {
          $value = base64_encode(json_encode([
              'image' => $logo['image'], 'source_type' => 'manual_logo',
              'source_id' => $logo['manufacturers_id'],
          ]));
      ?>
      <label class="zaci-pick">
        <input type="radio" name="pick" value="<?= zaci_e($value) ?>">
        <img src="<?= zaci_e(ACI::imageUrl($logo['image'])) ?>" alt="<?= zaci_e($logo['name']) ?>" loading="lazy">
        <div class="small"><?= zaci_e($logo['name']) ?> logo</div>
        <div class="zaci-path text-muted"><?= zaci_e($logo['image']) ?></div>
        <div class="small text-muted"><?= (int)$logo['products'] ?> product<?= (int)$logo['products'] === 1 ? '' : 's' ?> here</div>
      </label>
      <?php } ?>
    </div>
    <?php } ?>
    <button class="btn btn-success">Apply picked image to this category</button>
    <span class="text-muted ms-2">A manual pick replaces the current image; the previous value is logged for undo.</span>
  </form>
  <?php } elseif ($searchQ === '') { ?>
  <p class="text-muted">Search for a category above, or use “Manual pick” from the Audit tab.</p>
  <?php } ?>

<?php } elseif ($tab === 'history') {
    $batches = ACI::batches(25);
    $lastBatch = ACI::lastUndoableBatch();
    $viewBatch = trim((string)($_GET['batch_id'] ?? ''));
    $logRows = ACI::logRows($viewBatch, 100);
?>
  <?php if ($lastBatch !== '') { ?>
  <form method="post" class="mb-3"
    action="<?= zaci_link('tab=history&action=undo') ?>"
    onsubmit="return confirm('Undo the last batch (<?= zaci_e($lastBatch) ?>) and restore the previous category images?')">
    <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
    <input type="hidden" name="batch_id" value="<?= zaci_e($lastBatch) ?>">
    <button class="btn btn-warning">Undo last batch (<?= zaci_e($lastBatch) ?>)</button>
    <span class="text-muted ms-2">Restores previous values. Anything changed since that batch is left alone.</span>
  </form>
  <?php } else { ?>
  <p class="text-muted">No batches to undo yet. Applied assignments will appear here with their previous values.</p>
  <?php } ?>
  <h2 class="h5">Batches</h2>
  <div class="table-responsive mb-3"><table class="table table-striped align-middle">
    <thead><tr><th>Batch</th><th>Started</th><th>Type</th><th>Rows</th><th>Undone</th><th></th></tr></thead>
    <tbody>
    <?php if (!$batches) { ?><tr><td colspan="6" class="text-muted">No batches logged yet.</td></tr><?php } ?>
    <?php foreach ($batches as $batch) { ?>
    <tr>
      <td><a href="<?= zaci_link('tab=history&batch_id=' . urlencode($batch['batch_id'])) ?>"><?= zaci_e($batch['batch_id']) ?></a></td>
      <td><?= zaci_e($batch['started']) ?></td>
      <td><?= zaci_e($batch['action']) ?></td>
      <td><?= (int)$batch['rows_total'] ?></td>
      <td><?= (int)$batch['rows_undone'] ?></td>
      <td><?php if ((int)$batch['rows_undone'] < (int)$batch['rows_total']) { ?>
        <form method="post"
          action="<?= zaci_link('tab=history&action=undo') ?>"
          onsubmit="return confirm('Undo batch <?= zaci_e($batch['batch_id']) ?>?')">
          <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
          <input type="hidden" name="batch_id" value="<?= zaci_e($batch['batch_id']) ?>">
          <button class="btn btn-outline-warning btn-sm">Undo</button>
        </form><?php } ?></td>
    </tr>
    <?php } ?>
    </tbody></table></div>
  <h2 class="h5"><?= $viewBatch !== '' ? 'Batch ' . zaci_e($viewBatch) : 'Most recent assignments' ?></h2>
  <div class="table-responsive"><table class="table table-striped align-middle">
    <thead><tr><th>When</th><th>Category</th><th>Previous image</th><th>Assigned image</th><th>Source</th><th>Status</th></tr></thead>
    <tbody>
    <?php if (!$logRows) { ?><tr><td colspan="6" class="text-muted">No assignments logged.</td></tr><?php } ?>
    <?php foreach ($logRows as $log) { ?>
    <tr>
      <td><?= zaci_e($log['date_added']) ?><div class="small text-muted"><?= zaci_e($log['batch_id']) ?></div></td>
      <td>#<?= (int)$log['categories_id'] ?> <?= zaci_e(ACI::categoryPath((int)$log['categories_id'])) ?></td>
      <td><?= zaci_thumb(ACI::normalizeImage($log['previous_image'] ?? '')) ?>
        <div class="zaci-path text-muted"><?= zaci_e($log['previous_image'] ?? '(none)') ?></div></td>
      <td><?= zaci_thumb(ACI::normalizeImage($log['new_image'] ?? '')) ?>
        <div class="zaci-path text-muted"><?= zaci_e($log['new_image'] ?? '(cleared)') ?></div></td>
      <td><?= zaci_e($log['source_type']) ?><?= (int)$log['source_id'] ? ' #' . (int)$log['source_id'] : '' ?>
        <div class="small text-muted"><?= zaci_e($log['action']) ?></div></td>
      <td><?= !empty($log['undone_at']) ? 'Undone ' . zaci_e($log['undone_at']) : 'In effect' ?></td>
    </tr>
    <?php } ?>
    </tbody></table></div>

<?php } elseif ($tab === 'settings') {
    $boolFields = [
        'ZENX_AUTO_CAT_IMG_ENABLED' => ['Module enabled (off blocks applying, audit/preview still work)', true],
        'ZENX_AUTO_CAT_IMG_INCLUDE_SUBCATS' => ['Include subcategories when looking for images', true],
        'ZENX_AUTO_CAT_IMG_LOGO_FALLBACK' => ['Manufacturer-logo / product fallback', true],
        'ZENX_AUTO_CAT_IMG_SKIP_EMPTY' => ['Skip empty categories in bulk runs', true],
        'ZENX_AUTO_CAT_IMG_ACTIVE_ONLY' => ['Active categories only in bulk runs', true],
    ];
?>
  <form method="post" action="<?= zaci_link('tab=settings&action=settings') ?>">
    <input type="hidden" name="securityToken" value="<?= zaci_e($token) ?>">
    <div class="row g-3">
      <?php foreach ($boolFields as $key => [$label, $default]) { ?>
      <div class="col-md-4"><label class="form-label"><?= zaci_e($label) ?></label>
        <select class="form-select" name="<?= $key ?>">
          <option value="true"<?= ACI::enabled($key, $default) ? ' selected' : '' ?>>Yes</option>
          <option value="false"<?= !ACI::enabled($key, $default) ? ' selected' : '' ?>>No</option>
        </select></div>
      <?php } ?>
      <div class="col-md-4"><label class="form-label">Default apply mode</label>
        <select class="form-select" name="ZENX_AUTO_CAT_IMG_DEFAULT_MODE">
          <option value="fill_missing"<?= $defaults['mode'] === 'fill_missing' ? ' selected' : '' ?>>Fill missing only</option>
          <option value="fix_broken"<?= $defaults['mode'] === 'fix_broken' ? ' selected' : '' ?>>Fill missing + fix broken files</option>
          <option value="overwrite"<?= $defaults['mode'] === 'overwrite' ? ' selected' : '' ?>>Overwrite existing images too</option>
        </select>
        <div class="form-text">The preview form can override this per run.</div></div>
      <div class="col-md-4"><label class="form-label">Prefer</label>
        <select class="form-select" name="ZENX_AUTO_CAT_IMG_PREFER">
          <option value="product"<?= $defaults['prefer'] === 'product' ? ' selected' : '' ?>>Best product image first</option>
          <option value="logo"<?= $defaults['prefer'] === 'logo' ? ' selected' : '' ?>>Manufacturer logo first</option>
        </select></div>
      <div class="col-md-4"><label class="form-label">Apply batch size</label>
        <input class="form-control" type="number" min="1" max="500" name="ZENX_AUTO_CAT_IMG_BATCH_SIZE"
          value="<?= (int)$defaults['batch_size'] ?>">
        <div class="form-text">Categories per chunk while applying, with progress between chunks.</div></div>
      <div class="col-md-8"><label class="form-label">Placeholder image patterns</label>
        <input class="form-control" name="ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS"
          value="<?= zaci_e(ACI::setting('ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS', 'nopicture,no-picture,no_picture,picture-coming,coming-soon,placeholder,noimage,no-image')) ?>">
        <div class="form-text">Comma-separated filename fragments. Matching product images are never proposed.</div></div>
    </div>
    <p class="text-muted mt-3">Safety, always on: image files are never created, modified or deleted;
       existing category images are only replaced in overwrite mode or by a manual pick;
       every apply logs the previous value and can be undone; stale thumbnails are cleared after a change.</p>
    <button class="btn btn-success">Save settings</button>
  </form>
<?php } ?>
</div>
<script>
(function () {
  var form = document.getElementById('zaci-apply-form');
  if (!form) return;
  var checks = Array.prototype.slice.call(form.querySelectorAll('.zaci-apply-check'));
  var countEl = document.getElementById('zaci-selected-count');
  function refreshCount() {
    var n = checks.filter(function (c) { return c.checked; }).length;
    if (countEl) countEl.textContent = n + ' of ' + checks.length + ' ticked';
  }
  var dirty = false;
  function markDirty() { dirty = true; var u = document.getElementById('zaci-unsaved'); if (u) u.classList.add('on'); }
  checks.forEach(function (c) { c.addEventListener('change', function () { refreshCount(); markDirty(); }); });
  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  refreshCount();
  var all = document.getElementById('zaci-check-all');
  var none = document.getElementById('zaci-check-none');
  if (all) all.addEventListener('click', function () { checks.forEach(function (c) { c.checked = true; }); refreshCount(); markDirty(); });
  if (none) none.addEventListener('click', function () { checks.forEach(function (c) { c.checked = false; }); refreshCount(); markDirty(); });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    dirty = false;
    var ids = checks.filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
    if (!ids.length) { alert('Tick at least one category to apply.'); return; }
    var chunkSize = parseInt(form.getAttribute('data-chunk-size'), 10) || 50;
    var url = form.getAttribute('data-chunk-url');
    var token = form.querySelector('input[name="securityToken"]').value;
    var previewToken = form.querySelector('input[name="preview_token"]').value;
    var btn = document.getElementById('zaci-apply-btn');
    var wrap = document.getElementById('zaci-progress-wrap');
    var bar = document.getElementById('zaci-progress');
    var status = document.getElementById('zaci-apply-status');
    btn.disabled = true;
    wrap.style.display = 'block';
    var chunks = [];
    for (var i = 0; i < ids.length; i += chunkSize) chunks.push(ids.slice(i, i + chunkSize));
    var done = 0, applied = 0, skipped = 0, batchId = '';
    function setProgress() {
      var pct = ids.length ? Math.round(100 * done / ids.length) : 100;
      bar.style.width = pct + '%';
      bar.textContent = pct + '%';
      status.textContent = 'Applying… ' + done + ' of ' + ids.length +
        ' (' + applied + ' applied, ' + skipped + ' skipped)' + (batchId ? ' · batch ' + batchId : '');
    }
    setProgress();
    function next(idx) {
      if (idx >= chunks.length) {
        status.innerHTML = 'Done: ' + applied + ' applied, ' + skipped + ' skipped, batch ' + batchId +
          '. <a href="' + window.location.pathname + '?cmd=zenx_automatic_category_images&tab=history&batch_id=' +
          encodeURIComponent(batchId) + '">View / undo this batch</a> · Reloading the audit…';
        setTimeout(function () {
          window.location.href = window.location.pathname + '?cmd=zenx_automatic_category_images&tab=audit';
        }, 2500);
        return;
      }
      var body = new URLSearchParams();
      body.append('securityToken', token);
      body.append('preview_token', previewToken);
      chunks[idx].forEach(function (id) { body.append('apply_id[]', id); });
      fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.error) throw new Error(data.error);
          batchId = data.batch_id || batchId;
          applied += data.applied || 0;
          skipped += (data.results ? data.results.length : chunks[idx].length) - (data.applied || 0);
          done += chunks[idx].length;
          setProgress();
          next(idx + 1);
        })
        .catch(function (err) {
          btn.disabled = false;
          status.textContent = 'Stopped: ' + err.message + ' (' + applied + ' applied so far' +
            (batchId ? ', batch ' + batchId + ' can be undone on History & Undo' : '') + ')';
        });
    }
    next(0);
  });
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
