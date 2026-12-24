<?php
declare(strict_types=1);
require_once '../config/config.php';
require_once '../includes/fellowship-functions.php';
requireLogin();
require_permission('faith_content.manage');

$pageTitle = 'Faith Lessons';
require_once '../includes/header.php';
require_once '../includes/sidebar.php';
require_once '../church_admin/common.php';

$ready = mc_tables_ready($conn, ['faith_content']);
$show = isset(FAITH_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$rows = $ready ? ce_query_all($conn, 'SELECT * FROM faith_content' . ($show !== '' ? " WHERE content_type='$show'" : '') . ' ORDER BY content_type, content_date DESC, series, lesson_no, id DESC') : [];
$series = array_values(array_unique(array_filter(array_column($rows, 'series'))));
$fields = ['content_type', 'title', 'series', 'lesson_no', 'content_date', 'scripture_reference', 'body', 'questions', 'prayer_point', 'status'];
$flags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
$hidden = static function (string $action, int $id = 0): void { ?><input type="hidden" name="csrf_token" value="<?= ce_h(ce_csrf()) ?>"><input type="hidden" name="action" value="<?= $action ?>"><input type="hidden" name="resource" value="faith"><?php if ($id): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; };
?>
<link rel="stylesheet" href="../assets/css/church-admin.css"><link rel="stylesheet" href="../assets/css/church-manager.css">
<div class="main-content"><?php include '../includes/topbar.php'; ?><div class="content-area">
<?php ce_show_flash(); ?>
<div class="church-page-head">
    <div><h2><i class="fas fa-seedling"></i> Faith Lessons</h2><p>Daily devotionals, weekly Scripture readings, Bible studies and discipleship lessons for members.</p></div>
    <?php if ($ready): ?><button type="button" class="btn btn-primary" id="addBtn"><i class="fas fa-plus"></i> Add</button><?php endif; ?>
</div>
<?php mc_worship_tabs('faith'); ?>
<?php if (!$ready): ?>
<div class="alert alert-warning"><strong>Setup required.</strong> Run <code>database/faith_growth.sql</code> first.</div>
<?php else: ?>
<div class="church-stats"><?php foreach (FAITH_TYPES as $key => $t): ?>
    <a class="church-stat" href="?type=<?= $show === $key ? '' : $key ?>"><div class="church-stat-icon"><i class="fas <?= $t['icon'] ?>"></i></div><div class="church-stat-content"><b><?= count(array_filter($rows, fn($r) => $r['content_type'] === $key && $r['status'] === 'Published')) ?></b><span><?= ce_h($t['label']) ?></span></div></a>
<?php endforeach; ?></div>
<div class="church-card"><div class="page-toolbar">
    <div class="page-toolbar-search"><i class="fas fa-search"></i><input type="search" id="recordSearch" class="form-control" placeholder="Search lessons..."></div>
    <div class="page-toolbar-actions"><button type="button" class="btn btn-outline-primary page-toolbar-refresh" id="refreshRecords"><i class="fas fa-rotate-right"></i> Refresh</button></div>
</div><div class="church-table-wrap"><table class="church-table">
    <thead><tr><th>Lesson</th><th>Kind</th><th>Date or lesson</th><th>Scripture</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $published = $r['status'] === 'Published'; $record = ['id' => (int)$r['id']] + array_map('strval', array_intersect_key($r, array_flip($fields))); $type = FAITH_TYPES[$r['content_type']]; ?>
    <tr data-search="<?= ce_h(mb_strtolower(implode(' ', $record))) ?>">
        <td class="wrap"><b><?= ce_h($r['title']) ?></b><?php if ((string)$r['series'] !== ''): ?><br><small><?= ce_h($r['series']) ?></small><?php endif; ?></td>
        <td><?= ce_h($type['one']) ?></td>
        <td><?= $type['dated'] ? ce_h(ce_date($r['content_date'])) . ($published && (string)$r['content_date'] > church_now()->format('Y-m-d') ? '<br><small>Shows on that day</small>' : '') : ($r['lesson_no'] ? 'Lesson ' . (int)$r['lesson_no'] : '-') ?></td>
        <td class="wrap"><?= ce_h($r['scripture_reference'] ?: '-') ?></td>
        <td><span class="church-badge <?= $published ? 'church-badge-success' : 'church-badge-warning' ?>"><?= ce_h($r['status']) ?></span></td>
        <td><div class="church-table-actions">
            <button type="button" class="btn btn-info btn-sm js-view" title="View" data-record='<?= ce_h(json_encode($record, $flags)) ?>'><i class="fas fa-eye"></i></button>
            <button type="button" class="btn btn-primary btn-sm js-edit" title="Edit" data-record='<?= ce_h(json_encode($record, $flags)) ?>'><i class="fas fa-edit"></i></button>
            <form method="post" action="process.php" class="mc-inline-form"><?php $hidden('set_status', (int)$r['id']); ?><input type="hidden" name="status" value="<?= $published ? 'Draft' : 'Published' ?>"><button class="btn btn-outline btn-sm" title="<?= $published ? 'Unpublish' : 'Publish' ?>"><i class="fas <?= $published ? 'fa-eye-slash' : 'fa-upload' ?>"></i></button></form>
            <button type="button" class="btn btn-danger btn-sm js-delete" title="Delete" data-id="<?= (int)$r['id'] ?>" data-name="<?= ce_h($r['title']) ?>"><i class="fas fa-trash"></i></button>
        </div></td>
    </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="church-empty">Nothing has been added yet.</td></tr><?php endif; ?>
    </tbody></table></div></div>
<?php endif; ?>
<div class="church-modal-backdrop" id="backdrop"></div>
<div class="church-modal" id="formModal"><div class="church-modal-dialog church-modal-dialog-lg"><form method="post" action="process.php" id="recordForm">
    <?php $hidden('save'); ?><input type="hidden" name="id" id="recordId">
    <div class="church-modal-header"><h3 id="formTitle">Add Lesson</h3><button type="button" class="church-modal-close js-close">&times;</button></div>
    <div class="church-modal-body"><div class="church-form">
        <div class="church-form-row"><label>Kind<select name="content_type" id="content_type"><?php foreach (FAITH_TYPES as $key => $t): ?><option value="<?= $key ?>"<?= $key === $show ? ' selected' : '' ?>><?= ce_h($t['one']) ?></option><?php endforeach; ?></select></label>
            <label data-kind="dated"><span id="dateLabel">Day</span><input type="date" name="content_date" id="content_date"></label></div>
        <div class="church-form-row" data-kind="lesson"><label>Study or programme<input name="series" id="series" maxlength="180" list="seriesList" placeholder="e.g. New Believers"></label><label>Lesson number<input type="number" name="lesson_no" id="lesson_no" min="1" max="999"></label></div>
        <datalist id="seriesList"><?php foreach ($series as $name): ?><option value="<?= ce_h($name) ?>"><?php endforeach; ?></datalist>
        <label>Title<input name="title" id="title" maxlength="200" required></label>
        <label>Scripture<input name="scripture_reference" id="scripture_reference" maxlength="255" placeholder="e.g. John 15:1-8"></label>
        <label><span id="bodyLabel">Message</span><textarea name="body" id="body" rows="8" maxlength="60000" required></textarea></label>
        <label>Reflection questions<textarea name="questions" id="questions" rows="3" maxlength="5000" placeholder="One question on each line"></textarea></label>
        <label>Prayer<textarea name="prayer_point" id="prayer_point" rows="3" maxlength="5000"></textarea></label>
        <label>Status<select name="status" id="status"><option value="Draft">Draft</option><option value="Published">Published</option></select></label>
    </div></div>
    <div class="church-modal-footer"><button type="button" class="btn btn-outline js-close">Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save</button></div>
</form></div></div>
<div class="church-modal" id="viewModal"><div class="church-modal-dialog church-modal-dialog-lg"><div class="church-modal-header"><h3>Lesson</h3><button type="button" class="church-modal-close js-close">&times;</button></div><div class="church-modal-body"><div class="modal-detail-grid" id="details"></div></div><div class="church-modal-footer"><button type="button" class="btn btn-outline js-close">Close</button></div></div></div>
<div class="church-modal" id="deleteModal"><div class="church-modal-dialog church-modal-dialog-sm"><form method="post" action="process.php"><?php $hidden('delete'); ?><input type="hidden" name="id" id="deleteId"><div class="church-modal-header"><h3>Delete lesson</h3><button type="button" class="church-modal-close js-close">&times;</button></div><div class="church-modal-body">Delete <strong id="deleteName"></strong>? Members will no longer see it.</div><div class="church-modal-footer"><button type="button" class="btn btn-outline js-close">Cancel</button><button class="btn btn-danger"><i class="fas fa-trash"></i> Delete</button></div></form></div></div>
<?php include '../includes/member-content-staff-assets.php'; ?>
<script>
const faithTypes = <?= json_encode(FAITH_TYPES, $flags) ?>;
function faithKind() {
    const kind = $('#content_type').value, dated = faithTypes[kind].dated;
    $$('[data-kind]').forEach(el => { el.hidden = (el.dataset.kind === 'dated') !== dated; });
    $('#content_date').required = dated; $('#series').required = !dated;
    $('#dateLabel').textContent = kind === 'reading' ? 'First day of the week' : 'Day';
    $('#bodyLabel').textContent = kind === 'reading' ? 'Readings for each day' : 'Message';
}
$('#content_type').addEventListener('change', faithKind);
mcBindTable({addTitle: 'Add Lesson', editTitle: 'Edit Lesson', fields: <?= json_encode($fields) ?>, onReset: faithKind, onEdit: faithKind,
    view: r => ({'Kind': faithTypes[r.content_type].one, 'Title': r.title, 'Study or programme': r.series, 'Lesson': r.lesson_no, 'Date': r.content_date, 'Scripture': r.scripture_reference, 'Message': r.body, 'Reflection questions': r.questions, 'Prayer': r.prayer_point, 'Status': r.status})});
faithKind();
</script>
</div></div><?php require_once '../includes/footer.php'; ?>
