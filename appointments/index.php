<?php
declare(strict_types=1);
$pageTitle='Appointment Requests';
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../includes/appointment-functions.php';
appointment_ensure_table($conn);
$userId=(int)($_SESSION['user_id']??0);
if($userId<=0){http_response_code(403);exit('Access denied.');}
$memberId=function_exists('current_member_id')?current_member_id():0;
if(empty($_SESSION['appointment_csrf']))$_SESSION['appointment_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['appointment_csrf'];

if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!hash_equals($csrf,(string)($_POST['csrf_token']??'')))throw new RuntimeException('Your form session expired. Refresh and try again.');
        $requestId=(int)($_POST['request_id']??0);
        $request=appointment_rows($conn,'SELECT * FROM appointment_requests WHERE id=? LIMIT 1','i',[$requestId])[0]??null;
        if(($_POST['action']??'')==='delete'){
            if(!is_super_admin())throw new RuntimeException('Only an administrator can delete appointment requests.');
            if(!$request)throw new RuntimeException('This request has already been deleted.');
            require_once __DIR__.'/../includes/activity-logger.php';
            if(!activity_log($conn,$userId,'appointment_deleted','Deleted appointment request: '.$request['subject'],['request'=>$request]))throw new RuntimeException('The request was not deleted, because it could not be written to the activity log.');
            $stmt=$conn->prepare('DELETE FROM appointment_requests WHERE id=?');$stmt->bind_param('i',$requestId);
            if(!$stmt->execute())throw new RuntimeException('The request could not be deleted.');
            $stmt->close();
            $_SESSION['appointment_flash']=['type'=>'success','message'=>'Appointment request deleted.'];
            header('Location: '.BASE_URL.'appointments/');exit;
        }
        if(!$request||!appointment_can_review($conn,$request))throw new RuntimeException('You are not authorized to review this request.');
        if($request['status']!=='Pending')throw new RuntimeException('This request has already been reviewed.');
        $decision=(string)($_POST['decision']??'');$comment=trim((string)($_POST['review_comment']??''));
        if(!in_array($decision,['Approved','Rejected'],true))throw new RuntimeException('Choose approve or reject.');
        if($comment===''||mb_strlen($comment)>3000)throw new RuntimeException('A review comment is required (up to 3,000 characters).');
        $stmt=$conn->prepare("UPDATE appointment_requests SET status=?,review_comment=?,reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='Pending'");
        $stmt->bind_param('ssii',$decision,$comment,$userId,$requestId);$stmt->execute();$changed=$stmt->affected_rows;$stmt->close();
        if(!$changed)throw new RuntimeException('This request has already been reviewed.');
        $member=appointment_rows($conn,'SELECT m.email,m.full_name,u.email AS user_email FROM members m LEFT JOIN users u ON u.id=m.user_id WHERE m.id=? LIMIT 1','i',[(int)$request['member_id']])[0]??[];
        $to=trim((string)($member['email']?:($member['user_email']??'')));
        $notice='Your appointment request "'.$request['subject'].'" was '.strtolower($decision).'. Reviewer comment: '.$comment;
        $emailSent=$to!==''&&appointment_send_email($conn,$to,trim((string)($member['full_name']??''))?:'Member','Appointment request '.$decision,$notice);
        $_SESSION['appointment_flash']=['type'=>'success','message'=>$emailSent?'Appointment request '.$decision.'. The member was emailed and can also view the response in My Appointments.':'Appointment request '.$decision.'. The member can view the response in My Appointments; email delivery was unavailable.'];
    }catch(Throwable $e){$_SESSION['appointment_flash']=['type'=>'danger','message'=>$e->getMessage()];}
    header('Location: '.BASE_URL.'appointments/');exit;
}

$isGlobal=appointment_is_global_reviewer();
$rows=$isGlobal
    ? appointment_rows($conn,'SELECT ar.*,m.full_name AS member_full_name,m.member_no FROM appointment_requests ar JOIN members m ON m.id=ar.member_id ORDER BY ar.status="Pending" DESC,ar.created_at DESC')
    : appointment_rows($conn,'SELECT ar.*,m.full_name AS member_full_name,m.member_no FROM appointment_requests ar JOIN members m ON m.id=ar.member_id WHERE ar.recipient_user_id=? OR ar.recipient_member_id=? ORDER BY ar.status="Pending" DESC,ar.created_at DESC','ii',[$userId,$memberId]);

require_once __DIR__.'/../includes/header.php';
require_once __DIR__.'/../includes/sidebar.php';
$flash=$_SESSION['appointment_flash']??null;unset($_SESSION['appointment_flash']);
?>
<div class="main-content"><?php include __DIR__.'/../includes/topbar.php';?><div class="content-area appointment-review-page">
<?php if(is_array($flash)):?><div class="alert alert-<?=htmlspecialchars((string)$flash['type'],ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars((string)$flash['message'],ENT_QUOTES,'UTF-8')?></div><?php endif;?>
<div class="appointment-review-heading"><div><h2><i class="fas fa-calendar-check"></i> Appointment Requests</h2><p><?= $isGlobal?'Review requests across the church.':'Review requests addressed to you.' ?></p></div></div>
<?php if(!$rows):?><div class="appointment-review-empty"><i class="fas fa-inbox"></i><h3>No appointment requests</h3><p>Requests addressed to you will appear here.</p></div><?php else:?>
<div class="table-responsive"><table class="table appointment-review-table"><thead><tr><th>Date</th><th>Member</th><th>Subject</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($rows as $request):$viewData=['title'=>(string)$request['subject'],'date'=>date('d M Y',strtotime((string)$request['created_at'])),'member'=>trim((string)($request['member_full_name']??'')).' ('.(string)($request['member_no']??'').')','recipient'=>appointment_official_label((string)$request['recipient_label']),'message'=>(string)$request['message'],'preferred'=>!empty($request['preferred_at'])?date('d M Y, g:i A',strtotime((string)$request['preferred_at'])):'Not specified','status'=>(string)$request['status'],'comment'=>(string)($request['review_comment']??'')];?><tr><td><?=htmlspecialchars(date('d M Y',strtotime((string)$request['created_at'])),ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars(trim((string)($request['member_full_name']??'')),ENT_QUOTES,'UTF-8')?></td><td><?=htmlspecialchars((string)$request['subject'],ENT_QUOTES,'UTF-8')?></td><td><span class="appointment-review-status <?=strtolower((string)$request['status'])?>"><?=htmlspecialchars((string)$request['status'],ENT_QUOTES,'UTF-8')?></span></td><td><button type="button" class="btn btn-outline-primary btn-sm appointment-view-details" aria-label="View appointment details" title="View details" data-details="<?=htmlspecialchars(json_encode($viewData,JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP),ENT_QUOTES,'UTF-8')?>"><i class="fas fa-eye" aria-hidden="true"></i></button> <?php if($request['status']==='Pending'):?><button type="button" class="btn btn-primary btn-sm appointment-open-review" data-request-id="<?=(int)$request['id']?>" data-subject="<?=htmlspecialchars((string)$request['subject'],ENT_QUOTES,'UTF-8')?>">Review</button><?php endif;?><?php if(is_super_admin()):?> <form method="post" style="display:inline" onsubmit="return confirm('Delete this appointment request? This cannot be undone.')"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf,ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="request_id" value="<?=(int)$request['id']?>"><button type="submit" class="btn btn-danger btn-sm" title="Delete"><i class="fas fa-trash" aria-hidden="true"></i></button></form><?php endif;?></td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</div></div>
<?php if($rows):?><dialog class="appointment-review-modal" id="appointmentReviewModal"><form method="post" class="appointment-decision-form"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf,ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="request_id" id="appointmentReviewRequestId"><header><h3 id="appointmentReviewTitle">Review appointment</h3><button type="button" class="appointment-modal-close" aria-label="Close">&times;</button></header><label>Comment to member <textarea class="form-control" name="review_comment" rows="4" maxlength="3000" required placeholder="Explain your decision or suggest another time."></textarea></label><div><button class="btn btn-success" name="decision" value="Approved">Approve</button><button class="btn btn-danger" name="decision" value="Rejected">Reject</button></div></form></dialog><script>(function(){const modal=document.getElementById('appointmentReviewModal');const form=modal.querySelector('form');document.querySelectorAll('.appointment-open-review').forEach(button=>button.addEventListener('click',()=>{document.getElementById('appointmentReviewRequestId').value=button.dataset.requestId;document.getElementById('appointmentReviewTitle').textContent='Review: '+button.dataset.subject;form.querySelector('textarea').value='';modal.showModal();form.querySelector('textarea').focus()}));modal.querySelector('.appointment-modal-close').addEventListener('click',()=>modal.close());modal.addEventListener('click',event=>{if(event.target===modal)modal.close()})})();</script><?php endif;?>
<dialog class="appointment-details-modal" id="appointmentDetailsModal"><div class="appointment-details-content"><header><h3 id="appointmentDetailsTitle">Appointment details</h3><button type="button" class="appointment-modal-close" aria-label="Close">&times;</button></header><dl><dt>Date</dt><dd data-detail="date"></dd><dt>Member</dt><dd data-detail="member"></dd><dt>Recipient</dt><dd data-detail="recipient"></dd><dt>Preferred time</dt><dd data-detail="preferred"></dd><dt>Status</dt><dd data-detail="status"></dd><dt>Request</dt><dd data-detail="message"></dd><dt>Review comment</dt><dd data-detail="comment"></dd></dl></div></dialog><script>(function(){const modal=document.getElementById('appointmentDetailsModal');document.querySelectorAll('.appointment-view-details').forEach(button=>button.addEventListener('click',()=>{let d={};try{d=JSON.parse(button.dataset.details||'{}')}catch(e){};document.getElementById('appointmentDetailsTitle').textContent=d.title||'Appointment details';modal.querySelectorAll('[data-detail]').forEach(el=>{el.textContent=d[el.dataset.detail]||'Not available'});modal.showModal()}));modal.querySelector('.appointment-modal-close').addEventListener('click',()=>modal.close());modal.addEventListener('click',event=>{if(event.target===modal)modal.close()})})();</script>
<style>
.appointment-review-heading{margin-bottom:18px}.appointment-review-heading h2{margin:0 0 5px}.appointment-review-heading p{margin:0;color:#667085}.appointment-review-table{min-width:650px}.appointment-review-table thead th{text-align:left}.appointment-review-table td{vertical-align:top;overflow-wrap:anywhere}.appointment-review-status{display:inline-flex;padding:4px 9px;border-radius:999px;background:#fff7e6;color:#9a6700;font-size:10px;font-weight:800;text-transform:uppercase;white-space:nowrap}.appointment-review-status.approved{background:#e8f7ee;color:#167044}.appointment-review-status.rejected{background:#feeceb;color:#b42318}.appointment-decision-form{display:grid;gap:8px;min-width:190px}.appointment-decision-form label{display:grid;gap:6px;font-size:12px;font-weight:700}.appointment-decision-form>div{display:flex;gap:8px;flex-wrap:wrap}.appointment-review-empty{text-align:center;padding:50px 18px;border:1px dashed #cbd2de;border-radius:14px;background:#fff;color:#667085}.appointment-review-empty i{font-size:30px;color:#4a1e8f}.appointment-review-modal,.appointment-details-modal{position:fixed;inset:0;margin:auto;width:min(540px,calc(100% - 28px));max-height:calc(100% - 28px);overflow:auto;padding:0;border:0;border-radius:14px;box-shadow:0 20px 70px #10182844}.appointment-review-modal::backdrop,.appointment-details-modal::backdrop{background:#10182899}.appointment-review-modal form{padding:22px}.appointment-review-modal header,.appointment-details-content header{display:flex;align-items:center;justify-content:space-between;gap:10px}.appointment-review-modal header h3,.appointment-details-content h3{margin:0}.appointment-review-modal label{display:grid;gap:7px;font-weight:700}.appointment-review-modal form>div{display:flex;justify-content:flex-end;gap:8px}.appointment-details-content{padding:22px}.appointment-details-content dl{display:grid;grid-template-columns:130px 1fr;gap:10px;margin:20px 0 0}.appointment-details-content dt{font-weight:700;color:#475467}.appointment-details-content dd{margin:0;white-space:pre-wrap;overflow-wrap:anywhere}.appointment-modal-close{border:0;background:transparent;font-size:28px;line-height:1;cursor:pointer}
</style>
<?php require_once __DIR__.'/../includes/footer.php';?>
