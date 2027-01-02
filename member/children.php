<?php
declare(strict_types=1);$pageTitle='My Children Records';require_once __DIR__.'/../includes/header.php';require_once __DIR__.'/_helpers.php';require_once __DIR__.'/_listing.php';require_once __DIR__.'/../includes/family-church-functions.php';require_permission('member.children.view');$mid=current_member_id();$tab=(string)($_GET['tab']??'baptism');$tabs=FAMILY_SECTIONS;if(!isset($tabs[$tab]))$tab='baptism';$rows=fc_rows($conn,$tab,$mid);
$labels=[];$feesOutstanding=null;
if($tab==='baptism'){
    $feesOutstanding=(float)array_sum(array_column($rows,'balance'));
    $labels=['baptism_no'=>'Baptism No','candidate_name'=>'Child','fee_amount'=>'Baptism Fee','amount_paid'=>'Amount Paid','balance'=>'Balance','payment_status'=>'Payment','certificate'=>'Certificate'];
}
$stats=[['label'=>'Linked Records','value'=>count($rows),'icon'=>'fa-children'],['label'=>'Active','value'=>count(array_filter($rows,fn($r)=>strtolower((string)($r['status']??''))==='active')),'icon'=>'fa-user-check'],['label'=>'Categories','value'=>count(array_unique(array_filter(array_column($rows,'baptism_type')))),'icon'=>'fa-tags']];
if($feesOutstanding!==null)$stats[]=['label'=>'Baptism Fees Outstanding','value'=>$feesOutstanding,'icon'=>'fa-coins','money'=>true];
include __DIR__.'/../includes/sidebar.php';?><div class="main-content"><?php include __DIR__.'/../includes/topbar.php';?><div class="content-wrapper"><div class="card"><div class="card-header"><h3>My Children Records</h3></div><div class="card-body"><?php mp_tabs($tabs,$tab);mp_render_listing_page($tabs[$tab],'These records are limited to children linked to your member account.'.($tab==='baptism'?' A baptism certificate is issued once the baptism fee is paid in full; please pay any balance at the church office.':''),$rows,$stats,$labels);?></div></div></div></div><?php mp_standard_styles();require_once __DIR__.'/../includes/footer.php';?>
