<?php
declare(strict_types=1);$pageTitle='My Children Records';require_once __DIR__.'/../includes/header.php';require_once __DIR__.'/_helpers.php';require_once __DIR__.'/_listing.php';require_permission('member.children.view');$mid=current_member_id();$tab=(string)($_GET['tab']??'baptism');$tabs=['baptism'=>'Baptism Register','sunday'=>'Sunday School','youth'=>'Youth Registry'];if(!isset($tabs[$tab]))$tab='baptism';$rows=[];
$labels=[];$feesOutstanding=null;
if($tab==='baptism'&&mp_table($conn,'baptisms')){
    require_once __DIR__.'/../includes/baptism-payment.php';
    bap_payment_ensure_columns($conn);
    $cols=mp_cols($conn,'baptisms');$where=in_array('guardian_member_id',$cols,true)?'b.guardian_member_id=?':'b.member_id=?';
    $statusCol=in_array('status',$cols,true)?',b.status':'';
    $rows=[];$feesOutstanding=0.0;
    foreach(mp_rows($conn,"SELECT b.baptism_no,b.candidate_name,b.baptism_type,b.baptism_date{$statusCol},b.fee_amount,b.amount_paid,b.fee_waived FROM baptisms b WHERE $where ORDER BY b.baptism_date DESC",'i',[$mid]) as $r){
        $status=bap_payment_status($r);$balance=bap_payment_balance($r);$feesOutstanding+=$balance;
        $r['payment_status']=['Paid'=>'Paid','Partial'=>'Partly paid','Unpaid'=>'Not paid','Waived'=>'Fee waived','No Fee'=>'No fee'][$status]??$status;
        $r['balance']=$balance;
        $r['certificate']=bap_payment_allows_certificate($r)?'Available from the church office':'Locked until the fee is paid';
        if($status==='Waived'||$status==='No Fee'){$r['fee_amount']=null;$r['amount_paid']=null;}
        unset($r['fee_waived']);
        $rows[]=$r;
    }
    $labels=['baptism_no'=>'Baptism No','candidate_name'=>'Child','fee_amount'=>'Baptism Fee','amount_paid'=>'Amount Paid','balance'=>'Balance','payment_status'=>'Payment','certificate'=>'Certificate'];
}elseif($tab==='sunday'&&mp_table($conn,'sunday_school_pupils')){$rows=mp_rows($conn,"SELECT p.pupil_no,CONCAT(p.full_name) pupil_name,c.class_name,p.parent_guardian,p.status FROM sunday_school_pupils p LEFT JOIN sunday_school_classes c ON c.id=p.class_id WHERE p.parent_member_id=? ORDER BY p.full_name",'i',[$mid]);}elseif($tab==='youth'&&mp_table($conn,'youth')){$cols=mp_cols($conn,'youth');$where=in_array('guardian_member_id',$cols,true)?'y.guardian_member_id=?':'y.member_id=?';$rows=mp_rows($conn,"SELECT y.youth_no,m.full_name youth_name,y.status FROM youth y LEFT JOIN members m ON m.id=y.member_id WHERE $where ORDER BY youth_name",'i',[$mid]);}
$stats=[['label'=>'Linked Records','value'=>count($rows),'icon'=>'fa-children'],['label'=>'Active','value'=>count(array_filter($rows,fn($r)=>strtolower((string)($r['status']??''))==='active')),'icon'=>'fa-user-check'],['label'=>'Categories','value'=>count(array_unique(array_filter(array_column($rows,'baptism_type')))),'icon'=>'fa-tags']];
if($feesOutstanding!==null)$stats[]=['label'=>'Baptism Fees Outstanding','value'=>$feesOutstanding,'icon'=>'fa-coins','money'=>true];
include __DIR__.'/../includes/sidebar.php';?><div class="main-content"><?php include __DIR__.'/../includes/topbar.php';?><div class="content-wrapper"><div class="card"><div class="card-header"><h3>My Children Records</h3></div><div class="card-body"><?php mp_tabs($tabs,$tab);mp_render_listing_page($tabs[$tab],'These records are limited to children linked to your member account.'.($tab==='baptism'?' A baptism certificate is issued once the baptism fee is paid in full; please pay any balance at the church office.':''),$rows,$stats,$labels);?></div></div></div></div><?php mp_standard_styles();require_once __DIR__.'/../includes/footer.php';?>
