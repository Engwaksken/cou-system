<?php
declare(strict_types=1);

$pageTitle = 'My Notes';
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/member-feed.php';
require_once __DIR__ . '/../includes/notebook-functions.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_church_engagement.php';
require_permission('member.notebook.manage');
nb_install($conn);
$memberId = current_member_id();
$hasColors = nb_has_colors($conn);
$todayDate = church_now()->format('Y-m-d');
// A note to open in the editor: from a "Note" link (?new=1&title=...), or one that could not be saved.
$draft = isset($_GET['new']) ? ['id' => 0, 'title' => mb_substr(trim(is_string($_GET['title'] ?? '') ? $_GET['title'] ?? '' : ''), 0, 180), 'text' => '', 'date' => $todayDate, 'color' => ''] : null;

// Handled before the page header is sent, so the redirect works on servers without output buffering.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    $id = (int)($_POST['id'] ?? 0);
    $message = '';
    try {
        ce_check_csrf();
        if ($action === 'delete') {
            $message = nb_delete($conn, $memberId, $id) ? 'Note deleted.' : 'Note was not found.';
        } elseif ($action === 'pin') {
            nb_toggle_pin($conn, $memberId, $id);
        } elseif ($action === 'save') {
            nb_save($conn, $memberId, $id, (string)($_POST['title'] ?? ''), (string)($_POST['note_text'] ?? ''), (string)($_POST['note_date'] ?? $todayDate), (string)($_POST['color'] ?? ''));
            $message = $id > 0 ? 'Note updated.' : 'Note saved.';
        } else {
            throw new RuntimeException('Invalid notebook action.');
        }
        ce_redirect('notebook.php', $message);
    } catch (Throwable $e) {
        $known = $e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !$e instanceof mysqli_sql_exception);
        if (!$known) error_log('[Notebook] ' . $e->getMessage());
        $_SESSION['ce_flash'] = ['message' => $known ? $e->getMessage() : 'Your note could not be saved. Please try again.', 'type' => 'danger'];
        // Keep what the member wrote.
        if ($action === 'save') $draft = ['id' => $id, 'title' => (string)($_POST['title'] ?? ''), 'text' => (string)($_POST['note_text'] ?? ''), 'date' => (string)($_POST['note_date'] ?? $todayDate), 'color' => (string)($_POST['color'] ?? '')];
    }
}

require_once __DIR__ . '/../includes/header.php';
$rows = $memberId > 0 ? nb_notes($conn, $memberId) : [];
$json = static fn(array $note): string => (string)json_encode($note, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
$weekStart = church_now()->modify('-' . church_now()->format('w') . ' days')->format('Y-m-d');
$stats = [
    ['label' => 'All notes', 'value' => count($rows), 'icon' => 'fa-note-sticky'],
    ['label' => 'Pinned', 'value' => count(array_filter($rows, fn($n) => $n['pinned'])), 'icon' => 'fa-thumbtack'],
    ['label' => 'This week', 'value' => count(array_filter($rows, fn($n) => $n['date'] >= $weekStart && $n['date'] <= $todayDate)), 'icon' => 'fa-calendar-week'],
    ['label' => 'This month', 'value' => count(array_filter($rows, fn($n) => str_starts_with((string)$n['date'], substr($todayDate, 0, 7)))), 'icon' => 'fa-calendar-days'],
];
if (!$hasColors) unset($stats[1]);
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content">
    <?php include __DIR__ . '/../includes/topbar.php'; ?>
    <div class="content-area notebook-page">
        <?php ce_flash(); ?>
        <?php if ($memberId <= 0): ?>
            <div class="mf-empty"><i class="fas fa-note-sticky" aria-hidden="true"></i><h3>Notes are for church members</h3><p>Your login is not linked to a member record. Ask the church office to link it.</p></div>
        <?php else: ?>
        <div class="mh-greet"><div><h2>My Notes</h2><p>What God is teaching you. Only you can see your notes.</p></div><button type="button" class="btn btn-primary" id="addNotebookNote"><i class="fas fa-plus" aria-hidden="true"></i> Add Note</button></div>

        <?php if (!$rows): ?>
            <div class="mf-empty"><i class="fas fa-note-sticky" aria-hidden="true"></i><h3>No notes yet</h3><p>Write down a verse, a prayer or something you learnt on Sunday.</p><button type="button" class="btn btn-primary" data-open-note><i class="fas fa-plus"></i> Create your first note</button></div>
        <?php else: ?>
            <?php mp_render_stats($stats); ?>
            <label class="mf-search nb-search"><i class="fas fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-feed-search placeholder="Search my notes" aria-label="Search my notes"></label>
            <div class="nb-board">
                <?php foreach ($rows as $row):
                    $pinned = $row['pinned'];
                ?>
                    <article class="nb-note nb-<?= mp_h($row['color']) ?><?= $pinned ? ' pinned' : '' ?>" data-search="<?= mp_h(mb_strtolower($row['title'] . ' ' . $row['text'])) ?>">
                        <?php if ($hasColors): ?>
                        <form method="post" class="nb-pin">
                            <input type="hidden" name="csrf_token" value="<?= mp_h(ce_csrf()) ?>"><input type="hidden" name="action" value="pin"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                            <button type="submit" aria-pressed="<?= $pinned ? 'true' : 'false' ?>" title="<?= $pinned ? 'Unpin' : 'Pin to the top' ?>" aria-label="<?= $pinned ? 'Unpin' : 'Pin to the top' ?>: <?= mp_h($row['title']) ?>"><i class="fas fa-thumbtack" aria-hidden="true"></i></button>
                        </form>
                        <?php else: ?><span class="nb-pin"><i class="fas fa-thumbtack" aria-hidden="true"></i></span><?php endif; ?>
                        <h3><?= mp_h($row['title']) ?></h3>
                        <div class="mf-text" data-clamp><?= nl2br(mp_h($row['text'])) ?></div>
                        <footer>
                            <time datetime="<?= mp_h($row['date']) ?>"><?= mp_h(mp_date($row['date'])) ?></time>
                            <?php member_share_button($row['title'] . "\n\n" . $row['text'], 'nb-share'); ?>
                            <button type="button" data-edit-note="<?= mp_h($json($row)) ?>" aria-label="Edit: <?= mp_h($row['title']) ?>" title="Edit"><i class="fas fa-pen" aria-hidden="true"></i></button>
                            <button type="button" data-delete-note="<?= (int)$row['id'] ?>" data-delete-title="<?= mp_h($row['title']) ?>" aria-label="Delete: <?= mp_h($row['title']) ?>" title="Delete"><i class="fas fa-trash" aria-hidden="true"></i></button>
                        </footer>
                    </article>
                <?php endforeach; ?>
            </div>
            <p class="mh-empty" data-no-match hidden>No note matches your search.</p>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="notebook-backdrop" id="notebookBackdrop"></div>
<section class="notebook-modal" id="noteEditor"<?= $draft && $memberId > 0 ? ' data-draft="' . mp_h($json($draft)) . '"' : '' ?> role="dialog" aria-modal="true" aria-labelledby="noteEditorTitle" aria-hidden="true">
    <div class="notebook-dialog">
        <form method="post" id="noteForm">
            <input type="hidden" name="csrf_token" value="<?= mp_h(ce_csrf()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="noteId" value="0">
            <div class="notebook-modal-head"><div><h2 id="noteEditorTitle">Add a note</h2><p>Your notes are private to your member account.</p></div><button type="button" class="notebook-close" data-close-note aria-label="Close">&times;</button></div>
            <div class="notebook-modal-body">
                <label>Title<input class="form-control" name="title" id="noteTitle" maxlength="180" required></label>
                <label>Date<input class="form-control" type="date" name="note_date" id="noteDate" value="<?= $todayDate ?>" required></label>
                <label>Note<textarea class="form-control" name="note_text" id="noteText" rows="9" maxlength="<?= NB_MAX_TEXT ?>" required></textarea></label>
                <?php if ($hasColors): ?><fieldset class="nb-colors"><legend>Colour</legend><?php foreach (NB_COLORS as $key => $label): ?><label class="nb-<?= $key ?>" title="<?= $label ?>"><input type="radio" name="color" value="<?= $key ?>" aria-label="<?= $label ?>"><span></span></label><?php endforeach; ?></fieldset><?php endif; ?>
            </div>
            <div class="notebook-modal-foot"><button type="button" class="btn btn-light" data-close-note>Cancel</button><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Note</button></div>
        </form>
    </div>
</section>
<section class="notebook-modal" id="noteDeleteModal" role="dialog" aria-modal="true" aria-labelledby="noteDeleteTitle" aria-hidden="true">
    <div class="notebook-dialog notebook-dialog-small">
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= mp_h(ce_csrf()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteNoteId">
            <div class="notebook-modal-head"><div><h2 id="noteDeleteTitle">Delete note?</h2><p>This note will be permanently removed.</p></div><button type="button" class="notebook-close" data-close-note aria-label="Close">&times;</button></div>
            <div class="notebook-modal-body"><p>Delete <strong id="deleteNoteName"></strong>?</p></div>
            <div class="notebook-modal-foot"><button type="button" class="btn btn-light" data-close-note>Cancel</button><button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Delete Note</button></div>
        </form>
    </div>
</section>

<script>
(function(){
  const editor=document.getElementById('noteEditor'), deleter=document.getElementById('noteDeleteModal'), backdrop=document.getElementById('notebookBackdrop'), form=document.getElementById('noteForm');
  const title=document.getElementById('noteTitle'), text=document.getElementById('noteText'), date=document.getElementById('noteDate'), id=document.getElementById('noteId');
  function close(){editor.classList.remove('open');deleter.classList.remove('open');backdrop.classList.remove('open');editor.setAttribute('aria-hidden','true');deleter.setAttribute('aria-hidden','true');document.body.classList.remove('notebook-modal-open');}
  function open(modal){backdrop.classList.add('open');modal.classList.add('open');modal.setAttribute('aria-hidden','false');document.body.classList.add('notebook-modal-open');modal.querySelector('input:not([type=hidden]),textarea,button')?.focus();}
  function pick(color){const box=form.querySelector('[name=color][value="'+color+'"]');if(box)box.checked=true;}
  function addNote(){form.reset();id.value='0';title.value='';text.value='';const all=[...form.querySelectorAll('[name=color]')];if(all.length)all[document.querySelectorAll('.nb-note').length%all.length].checked=true;date.value='<?= $todayDate ?>';document.getElementById('noteEditorTitle').textContent='Add a note';open(editor);}
  function fill(note){addNote();id.value=note.id||'0';title.value=note.title;text.value=note.text;pick(note.color);date.value=note.date;if(note.id)document.getElementById('noteEditorTitle').textContent='Edit note';if(title.value)text.focus();}
  document.getElementById('addNotebookNote')?.addEventListener('click',addNote);
  document.querySelector('[data-open-note]')?.addEventListener('click',addNote);
  document.querySelectorAll('[data-edit-note]').forEach(button=>button.addEventListener('click',()=>fill(JSON.parse(button.dataset.editNote))));
  document.querySelectorAll('[data-delete-note]').forEach(button=>button.addEventListener('click',()=>{document.getElementById('deleteNoteId').value=button.dataset.deleteNote||'';document.getElementById('deleteNoteName').textContent=button.dataset.deleteTitle||'this note';open(deleter);}));
  backdrop.addEventListener('click',close);document.querySelectorAll('[data-close-note]').forEach(button=>button.addEventListener('click',close));
  if(editor.dataset.draft){fill(JSON.parse(editor.dataset.draft));history.replaceState(null,'',location.pathname);}
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&(editor.classList.contains('open')||deleter.classList.contains('open')))close();});
})();
</script>
<?php mp_standard_styles();ce_styles();require_once __DIR__ . '/../includes/footer.php'; ?>
