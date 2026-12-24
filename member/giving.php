<?php
declare(strict_types=1);

/*
 * A member's own pledges and their project and event contributions. Tithe, thanksgiving, offertory and
 * Good Samaritan giving is deliberately not shown to members.
 */
$pageTitle = 'My Pledges & Support';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_listing.php';
require_once __DIR__ . '/../includes/pledge-types.php';
require_once __DIR__ . '/../includes/member-content-functions.php';
require_permission('member.giving.view');

$memberId = current_member_id();
$tabs = ['pledges' => 'Pledges', 'projects' => 'Project Contributions', 'events' => 'Event Contributions'];
$tab = (string)($_GET['tab'] ?? 'pledges');
if (!isset($tabs[$tab])) $tab = 'pledges';

/** The member's pledges that are not cancelled, with what each is for. */
function my_pledges(mysqli $conn, int $memberId): array
{
    if (!mp_table($conn, 'pledges')) return [];
    $hasProjects = mp_table($conn, 'projects');
    [$typeSelect, $typeJoin] = pledge_purpose_sql($conn);
    return mp_rows($conn, 'SELECT p.*, ' . ($hasProjects ? 'pr.name' : 'NULL') . " AS project_name $typeSelect
        FROM pledges p " . ($hasProjects ? 'LEFT JOIN projects pr ON pr.id=p.project_id' : '') . " $typeJoin
        WHERE p.member_id=? AND p.status<>'Cancelled' ORDER BY p.pledge_date DESC, p.id DESC", 'i', [$memberId]);
}

$rows = [];
$note = '';
if ($tab === 'pledges') {
    $note = 'Pledges you have made and what remains on each.';
    foreach (my_pledges($conn, $memberId) as $p) {
        $rows[] = ['pledge_no' => $p['pledge_no'], 'purpose' => pledge_purpose($p), 'amount_pledged' => $p['amount_pledged'], 'amount_paid' => $p['amount_paid'],
            'balance' => max(0, (float)$p['amount_pledged'] - (float)$p['amount_paid']), 'due_date' => $p['due_date'], 'status' => $p['status']];
    }
} elseif ($tab === 'projects') {
    $note = 'What you have given to church projects and fundraising campaigns.';
    $rows = mc_project_contributions($conn, $memberId);
} else {
    $note = 'Your event pledges and the event fees you have paid.';
    $rows = mc_event_contributions($conn, $memberId);
}

$stats = [['label' => 'Records', 'value' => count($rows), 'icon' => 'fa-list']];
if ($tab === 'pledges') $stats[] = ['label' => 'Balance Remaining', 'value' => array_sum(array_column($rows, 'balance')), 'icon' => 'fa-hourglass-half', 'money' => true];

include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-wrapper"><div class="card">
<div class="card-header"><h3>My Pledges &amp; Support</h3></div>
<div class="card-body"><?php mp_tabs($tabs, $tab); mp_render_listing_page('My ' . $tabs[$tab], $note, $rows, $stats); ?></div>
</div></div></div>
<?php mp_standard_styles(); require_once __DIR__ . '/../includes/footer.php'; ?>
