<?php
require_once __DIR__ . '/../Config/db.php';
require_once __DIR__ . '/../Config/auth.php';
require_once __DIR__ . '/../Config/security.php';
require_once __DIR__ . '/../Config/notify.php';
require_login();
$user=current_user();
$role=strtolower((string)$user['role']);
if(!in_array($role,['mle','mqp'],true)){http_response_code(403);exit('Akses persetujuan tidak diizinkan.');}
if($_SERVER['REQUEST_METHOD']!=='POST'||!verify_csrf_token($_POST['csrf_token']??null)){http_response_code(403);exit('Permintaan tidak valid. Muat ulang halaman.');}
$id=(int)($_POST['ticket_id']??0);$decision=(string)($_POST['decision']??'');$note=trim((string)($_POST['note']??''));
if($id<1||!in_array($decision,['approve','reject'],true)||($decision==='reject'&&$note==='')){header('Location: ../ticketing_portal.php?category=PO+Procurement');exit;}
$stage=$role; $status=$decision==='approve'?'approved':'rejected';$actor=(int)$user['id'];
$conn->begin_transaction();
try{
 $q=$conn->prepare("SELECT id,category,flow_stage FROM crm_tickets WHERE id=? FOR UPDATE");$q->bind_param('i',$id);$q->execute();$ticket=$q->get_result()->fetch_assoc();$q->close();
 if(!$ticket||$ticket['category']!=='PO Procurement'||in_array($ticket['flow_stage'],['3. Sent to Customer','4. Customer Approved'],true))throw new RuntimeException('Tiket tidak tersedia untuk persetujuan.');
 $ins=$conn->prepare("INSERT IGNORE INTO po_ticket_approvals(ticket_id,approval_stage,status) VALUES(?, 'mle','pending'), (?, 'mqp','pending')");$ins->bind_param('ii',$id,$id);$ins->execute();$ins->close();
 $check=$conn->prepare("SELECT status FROM po_ticket_approvals WHERE ticket_id=? AND approval_stage=? FOR UPDATE");$check->bind_param('is',$id,$stage);$check->execute();$current=$check->get_result()->fetch_assoc();$check->close();
 if(!$current||$current['status']!=='pending')throw new RuntimeException('Tahap ini sudah diproses oleh approver lain.');
 $up=$conn->prepare("UPDATE po_ticket_approvals SET status=?, approver_user_id=?, note=?, decided_at=NOW() WHERE ticket_id=? AND approval_stage=? AND status='pending'");$up->bind_param('sisis',$status,$actor,$note,$id,$stage);$up->execute();if($up->affected_rows!==1)throw new RuntimeException('Persetujuan telah diproses oleh pengguna lain.');$up->close();
 $logText=strtoupper($stage).' '.$status.($note!==''?': '.$note:'');$label=$user['name'].' ('.$role.')';$log=$conn->prepare("INSERT INTO ticket_logs(ticket_id,stage_changed_to,action_note,updated_by) VALUES(?,?,?,?)");$logStage=$status==='rejected'?'5. Rejected/Revision':'2. GMF Internal Review';$log->bind_param('isss',$id,$logStage,$logText,$label);$log->execute();$log->close();
 if($status==='rejected'){$newStage='5. Rejected/Revision';$u=$conn->prepare("UPDATE crm_tickets SET flow_stage=?, eo_reply_note=? WHERE id=?");$u->bind_param('ssi',$newStage,$note,$id);$u->execute();$u->close();}
 else {
  $both=$conn->prepare("SELECT COUNT(*) AS total FROM po_ticket_approvals WHERE ticket_id=? AND status='approved'");$both->bind_param('i',$id);$both->execute();$n=(int)$both->get_result()->fetch_assoc()['total'];$both->close();
  if($n===2){$sent='3. Sent to Customer';$u=$conn->prepare("UPDATE crm_tickets SET flow_stage=?,has_new_eo_reply=1,has_new_customer_reply=0 WHERE id=? AND category='PO Procurement'");$u->bind_param('si',$sent,$id);$u->execute();$u->close();$logText='MLE dan MQP approved; ticket auto-sent to Customer PIC';$log=$conn->prepare("INSERT INTO ticket_logs(ticket_id,stage_changed_to,action_note,updated_by) VALUES(?,?,?,?)");$log->bind_param('isss',$id,$sent,$logText,$label);$log->execute();$log->close();notify_ticket_sent($conn,$id);}
  else {$review='2. GMF Internal Review';$u=$conn->prepare("UPDATE crm_tickets SET flow_stage=? WHERE id=? AND category='PO Procurement'");$u->bind_param('si',$review,$id);$u->execute();$u->close();}
 }
 $conn->commit();
}catch(Throwable $e){$conn->rollback();http_response_code(409);exit(h($e->getMessage()));}
header('Location: ../ticketing_portal.php?category='.urlencode('PO Procurement').'&ticket='.$id);exit;
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
