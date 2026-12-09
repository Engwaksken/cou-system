<?php
declare(strict_types=1);
$pageTitle = 'My Event Certificates';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../events/certificate-functions.php';
require_permission('events.view');
$memberId = current_member_id();
$certificates=[];
if(event_certificate_tables_ready($conn)){
    event_certificate_ensure_payment_columns($conn);
    $stmt = $conn->prepare('SELECT ec.id,ec.certificate_no,ec.issued_at,e.title,e.event_type,e.event_date,e.venue,COALESCE(e.participation_fee,0) participation_fee,COALESCE(ea.amount_paid,0) amount_paid,COALESCE(ea.fee_waived,0) fee_waived FROM event_certificates ec JOIN events e ON e.id=ec.event_id JOIN event_attendance ea ON ea.event_id=ec.event_id AND ea.member_id=ec.member_id AND ea.attended=1 WHERE ec.member_id=? ORDER BY ec.issued_at DESC');
    $stmt->bind_param('i',$memberId);$stmt->execute();$result=$stmt->get_result();while($row=$result->fetch_assoc()){$fee=(float)$row['participation_fee'];$paid=(float)$row['amount_paid'];$waived=(int)$row['fee_waived']===1;$row['payment_status']=event_certificate_payment_status($fee,$paid,$waived);$row['unlocked']=event_certificate_payment_allows($fee,$paid,$waived);$row['balance']=max(0,$fee-$paid);$certificates[]=$row;}$stmt->close();
}
$lockedCount=count(array_filter($certificates,static fn($c)=>!$c['unlocked']));
$paymentCell=static function(array $c): string {
    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    $fee=(float)$c['participation_fee'];
    switch($c['payment_status']){
        case 'Free': return '<span class="badge badge-secondary">Free event</span>';
        case 'Waived': return '<span class="badge badge-info">Fee waived</span>';
        case 'Paid': return '<span class="badge badge-success">Paid</span><br><small class="text-muted">UGX '.$e(number_format((float)$c['amount_paid'])).'</small>';
        case 'Partial': return '<span class="badge badge-warning">Partly paid</span><br><small class="text-muted">Paid UGX '.$e(number_format((float)$c['amount_paid'])).' of '.$e(number_format($fee)).'<br>Balance: UGX '.$e(number_format((float)$c['balance'])).'</small>';
        default: return '<span class="badge badge-danger">Not paid</span><br><small class="text-muted">Fee: UGX '.$e(number_format($fee)).'</small>';
    }
};
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php';?><div class="content-area">
<div class="page-header"><h2><i class="fas fa-certificate"></i> My Event Certificates</h2><p class="text-muted">Certificates issued for events where your attendance was recorded. For paid events, a certificate unlocks once the participation fee is paid in full.</p></div>
<?php if($lockedCount>0):?><div class="alert alert-warning"><i class="fas fa-lock"></i> <?=$lockedCount===1?'1 certificate is':$lockedCount.' certificates are'?> waiting for payment. Please pay the balance at the church office, then your certificate will be available here.</div><?php endif;?>
<div class="card"><div class="table-responsive"><table class="table"><thead><tr><th>Event</th><th>Type</th><th>Event date</th><th>Certificate no.</th><th>Issued</th><th>Payment</th><th>Action</th></tr></thead><tbody>
<?php if(!$certificates):?><tr><td colspan="7" class="text-center text-muted">No event certificates have been issued to you yet.</td></tr><?php else:foreach($certificates as $certificate):?><tr><td><?=htmlspecialchars((string)$certificate['title'],ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars((string)$certificate['event_type'],ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars(date('d M Y',strtotime((string)$certificate['event_date'])),ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars((string)$certificate['certificate_no'],ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars(date('d M Y',strtotime((string)$certificate['issued_at'])),ENT_QUOTES,'UTF-8')?></td><td><?=$paymentCell($certificate)?></td><td><?php if(!$certificate['unlocked']):?><span class="btn btn-secondary btn-sm disabled" aria-disabled="true" title="Pay the participation fee to unlock this certificate"><i class="fas fa-lock"></i> Locked until paid</span><?php else:?><a class="btn btn-primary btn-sm" href="<?=htmlspecialchars(BASE_URL.'events/certificate.php?certificate_id='.(int)$certificate['id'],ENT_QUOTES,'UTF-8')?>"><i class="fas fa-eye"></i> View</a> <a class="btn btn-outline-secondary btn-sm" href="<?=htmlspecialchars(BASE_URL.'events/certificate.php?certificate_id='.(int)$certificate['id'].'&pdf=1',ENT_QUOTES,'UTF-8')?>"><i class="fas fa-download"></i> Download PDF</a><?php endif;?></td></tr><?php endforeach;endif;?>
</tbody></table></div></div>
</div></div><?php require_once __DIR__ . '/../includes/footer.php'; ?>
