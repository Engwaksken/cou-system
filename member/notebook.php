<?php
declare(strict_types=1);

$pageTitle = 'My Notebook';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_church_engagement.php';
require_permission('member.profile.view');
ce_install($conn);
$memberId = current_member_id();
// Colours and pins need database/notes_and_word_reading.sql; before that every note gets a colour by its number.
$noteColors = ['yellow' => 'Yellow', 'pink' => 'Pink', 'blue' => 'Blue', 'green' => 'Green', 'orange' => 'Orange', 'purple' => 'Purple'];
$hasColors = $conn->query("SHOW COLUMNS FROM member_notebook LIKE 'is_pinned'")->num_rows > 0;
$todayDate = church_now()->format('Y-m-d');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ce_check_csrf();
        $action = (string)($_POST['action'] ?? 'save');
        $id = (int)($_POST['id'] ?? 0);

        if ($action === 'delete') {
            $stmt = $conn->prepare('DELETE FROM member_notebook WHERE id=? AND member_id=?');
            $stmt->bind_param('ii', $id, $memberId);
            $stmt->execute();
            $deleted = $stmt->affected_rows > 0;
            $stmt->close();
            ce_redirect('notebook.php', $deleted ? 'Note deleted.' : 'Note was not found.');
        }

        if ($action === 'pin' && $hasColors) {
            // updated_at is kept: pinning is not an edit.
            $stmt = $conn->prepare('UPDATE member_notebook SET is_pinned=1-is_pinned, updated_at=updated_at WHERE id=? AND member_id=?');
            $stmt->bind_param('ii', $id, $memberId);
            $stmt->execute();
            $stmt->close();
            ce_redirect('notebook.php');
        }

        if ($action !== 'save') throw new RuntimeException('Invalid notebook action.');
        $title = trim((string)($_POST['title'] ?? ''));
        $note = trim((string)($_POST['note_text'] ?? ''));
        $date = trim((string)($_POST['note_date'] ?? $todayDate));
        $parsedDate = DateTime::createFromFormat('!Y-m-d', $date);
        if ($title === '' || mb_strlen($title) > 180 || $note === '') throw new RuntimeException('Enter a title (up to 180 characters) and note.');
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) throw new RuntimeException('Enter a valid note date.');

        if ($id > 0) {
            $stmt = $conn->prepare('UPDATE member_notebook SET title=?,note_text=?,note_date=? WHERE id=? AND member_id=?');
            $stmt->bind_param('sssii', $title, $note, $date, $id, $memberId);
            $message = 'Note updated.';
        } else {
            $stmt = $conn->prepare('INSERT INTO member_notebook(member_id,title,note_text,note_date) VALUES(?,?,?,?)');
            $stmt->bind_param('isss', $memberId, $title, $note, $date);
            $message = 'Note saved.';
        }
        $stmt->execute();
        if ($id <= 0) $id = (int)$conn->insert_id;
        $stmt->close();
        $color = (string)($_POST['color'] ?? '');
        if ($hasColors && isset($noteColors[$color])) {
            $stmt = $conn->prepare('UPDATE member_notebook SET color=? WHERE id=? AND member_id=?');
            $stmt->bind_param('sii', $color, $id, $memberId);
            $stmt->execute();
            $stmt->close();
        }
        ce_redirect('notebook.php', $message);
    }
} catch (Throwable $e) {
    $_SESSION['ce_flash'] = ['message' => $e->getMessage(), 'type' => 'danger'];
}

$rows = mp_rows($conn, 'SELECT id,title,note_text,note_date,updated_at,' . ($hasColors ? 'color,is_pinned' : "NULL AS color,0 AS is_pinned") . ' FROM member_notebook WHERE member_id=? ORDER BY is_pinned DESC,note_date DESC,id DESC', 'i', [$memberId]);
foreach ($rows as &$row) if (!isset($noteColors[(string)$row['color']])) $row['color'] = array_keys($noteColors)[(int)$row['id'] % count($noteColors)];
unset($row);
$weekStart = church_now()->modify('-' . church_now()->format('w') . ' days')->format('Y-m-d');
$stats = [
    ['label' => 'All notes', 'value' => count($rows), 'icon' => 'fa-note-sticky'],
    ['label' => 'Pinned', 'value' => count(array_filter($rows, fn($n) => (int)$n['is_pinned'] === 1)), 'icon' => 'fa-thumbtack'],
    ['label' => 'This week', 'value' => count(array_filter($rows, fn($n) => $n['note_date'] >= $weekStart && $n['note_date'] <= $todayDate)), 'icon' => 'fa-calendar-week'],
    ['label' => 'This month', 'value' => count(array_filter($rows, fn($n) => str_starts_with((string)$n['note_date'], substr($todayDate, 0, 7)))), 'icon' => 'fa-calendar-days'],
];
if (!$hasColors) unset($stats[1]);
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content">
    <?php include __DIR__ . '/../includes/topbar.php'; ?>
    <div class="content-area notebook-page">
        <?php ce_flash(); ?>
        <div class="mh-greet"><div><h2>My Notes</h2><p>What God is teaching you. Only you can see your notes.</p></div><button type="button" class="btn btn-primary" id="addNotebookNote"><i class="fas fa-plus" aria-hidden="true"></i> Add Note</button></div>

        <?php if (!$rows): ?>
            <div class="mf-empty"><i class="fas fa-note-sticky" aria-hidden="true"></i><h3>No notes yet</h3><p>Write down a verse, a prayer or something you learnt on Sunday.</p><button type="button" class="btn btn-primary" data-open-note><i class="fas fa-plus"></i> Create your first note</button></div>
        <?php else: ?>
            <?php mp_render_stats($stats); ?>
            <label class="mf-search nb-search"><i class="fas fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-feed-search placeholder="Search my notes" aria-label="Search my notes"></label>
            <div class="nb-board">
                <?php foreach ($rows as $row):
                    $pinned = (int)$row['is_pinned'] === 1;
                    $noteData = json_encode(['id'=>(int)$row['id'],'title'=>(string)$row['title'],'note_text'=>(string)$row['note_text'],'note_date'=>(string)$row['note_date'],'color'=>$row['color']], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                ?>
                    <article class="nb-note nb-<?= mp_h($row['color']) ?><?= $pinned ? ' pinned' : '' ?>" data-search="<?= mp_h(mb_strtolower($row['title'] . ' ' . $row['note_text'])) ?>">
                        <?php if ($hasColors): ?>
                        <form method="post" class="nb-pin">
                            <input type="hidden" name="csrf_token" value="<?= mp_h(ce_csrf()) ?>"><input type="hidden" name="action" value="pin"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                            <button type="submit" aria-pressed="<?= $pinned ? 'true' : 'false' ?>" title="<?= $pinned ? 'Unpin' : 'Pin to the top' ?>" aria-label="<?= $pinned ? 'Unpin' : 'Pin to the top' ?>: <?= mp_h($row['title']) ?>"><i class="fas fa-thumbtack" aria-hidden="true"></i></button>
                        </form>
                        <?php else: ?><span class="nb-pin"><i class="fas fa-thumbtack" aria-hidden="true"></i></span><?php endif; ?>
                        <h3><?= mp_h($row['title']) ?></h3>
                        <div class="mf-text" data-clamp><?= nl2br(mp_h($row['note_text'])) ?></div>
                        <footer>
                            <time datetime="<?= mp_h($row['note_date']) ?>"><?= mp_h(mp_date($row['note_date'])) ?></time>
                            <button type="button" data-edit-note="<?= mp_h($noteData ?: '{}') ?>" aria-label="Edit: <?= mp_h($row['title']) ?>" title="Edit"><i class="fas fa-pen" aria-hidden="true"></i></button>
                            <button type="button" data-delete-note="<?= (int)$row['id'] ?>" data-delete-title="<?= mp_h($row['title']) ?>" aria-label="Delete: <?= mp_h($row['title']) ?>" title="Delete"><i class="fas fa-trash" aria-hidden="true"></i></button>
                        </footer>
                    </article>
                <?php endforeach; ?>
            </div>
            <p class="mh-empty" data-no-match hidden>No note matches your search.</p>
        <?php endif; ?>
    </div>
</div>

<div class="notebook-backdrop" id="notebookBackdrop"></div>
<section class="notebook-modal" id="noteEditor" role="dialog" aria-modal="true" aria-labelledby="noteEditorTitle" aria-hidden="true">
    <div class="notebook-dialog">
        <form method="post" id="noteForm">
            <input type="hidden" name="csrf_token" value="<?= mp_h(ce_csrf()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="noteId" value="0">
            <div class="notebook-modal-head"><div><h2 id="noteEditorTitle">Add a note</h2><p>Your notes are private to your member account.</p></div><button type="button" class="notebook-close" data-close-note aria-label="Close">&times;</button></div>
            <div class="notebook-modal-body">
                <label>Title<input class="form-control" name="title" id="noteTitle" maxlength="180" required></label>
                <label>Date<input class="form-control" type="date" name="note_date" id="noteDate" value="<?= $todayDate ?>" required></label>
                <label>Note<textarea class="form-control" name="note_text" id="noteText" rows="9" required></textarea></label>
                <?php if ($hasColors): ?><fieldset class="nb-colors"><legend>Colour</legend><?php foreach ($noteColors as $key => $label): ?><label class="nb-<?= $key ?>" title="<?= $label ?>"><input type="radio" name="color" value="<?= $key ?>" aria-label="<?= $label ?>"><span></span></label><?php endforeach; ?></fieldset><?php endif; ?>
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
  function addNote(){form.reset();id.value='0';const all=[...form.querySelectorAll('[name=color]')];if(all.length)all[document.querySelectorAll('.nb-note').length%all.length].checked=true;date.value='<?= $todayDate ?>';document.getElementById('noteEditorTitle').textContent='Add a note';open(editor);}
  document.getElementById('addNotebookNote')?.addEventListener('click',addNote);
  document.querySelector('[data-open-note]')?.addEventListener('click',addNote);
  document.querySelectorAll('[data-edit-note]').forEach(button=>button.addEventListener('click',()=>{let note={};try{note=JSON.parse(button.dataset.editNote||'{}')}catch(e){}form.reset();id.value=note.id||'0';title.value=note.title||'';text.value=note.note_text||'';pick(note.color);date.value=note.note_date||'<?= $todayDate ?>';document.getElementById('noteEditorTitle').textContent='Edit note';open(editor);}));
  document.querySelectorAll('[data-delete-note]').forEach(button=>button.addEventListener('click',()=>{document.getElementById('deleteNoteId').value=button.dataset.deleteNote||'';document.getElementById('deleteNoteName').textContent=button.dataset.deleteTitle||'this note';open(deleter);}));
  backdrop.addEventListener('click',close);document.querySelectorAll('[data-close-note]').forEach(button=>button.addEventListener('click',close));
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&(editor.classList.contains('open')||deleter.classList.contains('open')))close();});
})();
</script>
<?php mp_standard_styles();ce_styles();require_once __DIR__ . '/../includes/footer.php'; ?>
