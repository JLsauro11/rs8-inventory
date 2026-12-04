<?php
declare(strict_types=1);
/** Personal notifications are projections of committed workflow records and the audit log.
 * No inventory state, authorization rules, or audit timestamps are written by this module.
 */
function rs8_notifications_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notification_reads' AND COLUMN_NAME IN ('user_id','notification_key','read_at')")===3
            && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notification_reads' AND INDEX_NAME='PRIMARY' AND COLUMN_NAME IN ('user_id','notification_key')")===2;
    } catch(Throwable $e){return false;}
}
function rs8_notification_ddl(): string {
    return "CREATE TABLE IF NOT EXISTS notification_reads (
        user_id INT UNSIGNED NOT NULL,
        notification_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(user_id,notification_key),
        CONSTRAINT fk_notification_reader FOREIGN KEY(user_id) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}
/** Admin's optional inventory filter must not hide approval alerts. All other roles use live assignments. */
function rs8_notification_scope(string $column): string {return is_role('admin')?'1=1':scope_condition($column);}
function rs8_notification_entities(): array {
    $out=[
        'receiving'=>['from'=>'receivings x','location'=>'x.location_id','ref'=>'x.doc_no','owner'=>'x.created_by','page'=>'receiving','label'=>'Receiving'],
        'outbound'=>['from'=>'outbounds x','location'=>'x.location_id','ref'=>'x.doc_no','owner'=>'x.created_by','page'=>'releasing','label'=>'Releasing'],
        'return'=>['from'=>'return_cases x JOIN outbounds o ON o.id=x.outbound_id','location'=>'o.location_id','ref'=>'x.doc_no','owner'=>'x.created_by','page'=>'returns','label'=>'Return'],
        'audit'=>['from'=>'audits x JOIN bins b ON b.id=x.bin_id','location'=>'b.location_id','ref'=>'x.audit_no','owner'=>'x.created_by','page'=>'audit','label'=>'Audit'],
    ];
    if(is_role('admin','warehouse_supervisor')&&rs8_adjustments_schema_ready())$out['adjustment']=['from'=>rs8_adjustment_batch_schema_ready()?'(SELECT * FROM inventory_adjustments WHERE batch_id IS NULL OR id=batch_id) x':'inventory_adjustments x','location'=>'x.location_id','ref'=>'x.doc_no','owner'=>'x.created_by','page'=>'adjustment','label'=>'Adjustment batch'];
    if(rs8_intake_schema_ready())$out['product_intake']=['from'=>'product_intake_drafts x','location'=>'x.location_id','ref'=>"COALESCE(NULLIF(x.document_ref,''),CONCAT('Draft #',x.id))",'owner'=>'x.created_by','page'=>'product_requests','label'=>'Product verification'];
    if(function_exists('rs8_void_schema_ready')&&rs8_void_schema_ready())$out['transfer']=['from'=>'transfers x JOIN bins fb ON fb.id=x.from_bin_id JOIN bins tb ON tb.id=x.to_bin_id','location'=>'fb.location_id','ref'=>'x.transfer_no','owner'=>'x.created_by','page'=>'transfer','label'=>'Stock transfer'];
    return $out;
}
function rs8_notification_key(string $identity): string {return hash('sha256','rs8-notification-v699:'.$identity);}
function rs8_notification_add(array &$out,string $identity,string $kind,string $title,string $body,string $time,string $link,string $warehouse=''): void {
    $key=rs8_notification_key($identity);
    $out[$key]=['key'=>$key,'kind'=>$kind,'title'=>$title,'body'=>$body,'created_at'=>$time,'link'=>$link,'warehouse'=>$warehouse,'read'=>false];
}
/** New tasks disappear as soon as their source status changes. Stable identities prevent repeated alerts on refresh. */
function rs8_notification_tasks(array &$out,array $entities,int $uid,bool $reviewer,bool $admin): void {
    $prechecked=rs8_prechecked_schema_ready();$cancel=rs8_supervisor_schema_ready();
    // [status, recipient policy, title, instruction]. Legacy stages remain distinct from prechecked review.
    $rules=[
        'receiving'=>[
            ['expected','owner','Physical receiving count required','Record and verify actual quantities before posting.'],
            ['counted','reviewer','Receiving awaiting approval / posting','Review verified quantities and evidence before posting the Item Receipt.'],
        ],
        'outbound'=>[
            ['requested','reviewer','Release awaiting approval','Review the release request, stock availability and supporting document.'],
            ['approved','owner','Release ready for physical picking','Record the actual pick quantities.'],
            ['picking','owner','Release needs quantity check','Verify the picked quantities and Delivery Receipt.'],
            ['checked','owner','Release ready for dispatch','Confirm the verified dispatch.'],
            ['dispatched','owner','Proof of delivery required','Upload actual Proof of Delivery separately from the original invoice, then confirm delivery.'],
        ],
        'return'=>[
            ['requested','reviewer_or_owner','Return awaiting authorization','Review the return or failed delivery case.'],
            ['authorized','owner','Return awaiting physical receipt','Record actual returned goods only when physically received.'],
            ['in_transit','owner','Return awaiting physical receipt','Follow up the physical return.'],
            ['received','owner','Return needs inspection','Inspect and classify the physically received items.'],
            ['inspected','reviewer_or_owner','Return ready for posting','Review the disposition and post the verified Item Receipt.'],
        ],
        'audit'=>[
            ['investigating','audit_owner','Audit requires investigation','Complete variance explanations and submit the physical count.'],
            ['pending_approval','audit_reviewer','Physical count awaiting approval','Review the variance and evidence independently.'],
            ['approved','audit_owner','Approved audit ready to close','Retain evidence and close the completed audit.'],
        ],
        'adjustment'=>[
            ['draft','owner','Legacy adjustment draft needs processing','Open the batch to submit or post the verified count.'],
            ['pending_approval','adjustment_admin','Adjustment batch awaiting Admin approval','Review the verified Short / Over batch.'],
        ],
    ];
    foreach($rules as $entity=>$stages){
        if(!isset($entities[$entity]))continue;$e=$entities[$entity];$scope=rs8_notification_scope($e['location']);
        $where=[];$byStatus=[];
        foreach($stages as [$status,$policy,$title,$body]){
            $recipient=match($policy){
                'owner'=>"x.created_by=$uid",
                'reviewer'=>$reviewer?'1=1':'1=0',
                'audit_owner'=>"(x.created_by=$uid OR x.counted_by=$uid)",
                'reviewer_or_owner'=>$reviewer?'1=1':"x.created_by=$uid",
                'reviewer_or_legacy_owner'=>$reviewer?'1=1':"(x.created_by=$uid AND x.workflow_mode='legacy')",
                'audit_reviewer'=>$reviewer?"COALESCE(x.counted_by,0)<>$uid":'1=0',
                'independent_reviewer'=>$reviewer?"x.created_by<>$uid":'1=0',
                'adjustment_admin'=>$admin?"x.created_by<>$uid":'1=0',
                default=>'1=0',
            };
            if($recipient==='1=0')continue;
            $where[]="(x.status='$status' AND $recipient)";$byStatus[$status]=[$title,$body];
        }
        if(!$where)continue;
        $excludeCancellation=$cancel?" AND NOT EXISTS (SELECT 1 FROM cancellation_requests c WHERE c.record_type='$entity' AND c.record_id=x.id AND c.status='pending')":'';
        $extra=$entity==='outbound'?" AND (x.status<>'dispatched' OR x.dr_voided=0)":'';
        $revision=$cancel?"(SELECT COALESCE(MAX(c.id),0) FROM cancellation_requests c WHERE c.record_type='$entity' AND c.record_id=x.id AND c.status='rejected')":'0';
        $rows=all("SELECT x.id,x.status,x.created_at,$revision AS revision,{$e['ref']} AS doc,l.name AS warehouse FROM {$e['from']} JOIN locations l ON l.id={$e['location']} WHERE $scope AND (".implode(' OR ',$where).")$excludeCancellation$extra");
        foreach($rows as $r){[$title,$body]=$byStatus[$r['status']];$id=(int)$r['id'];$doc=(string)($r['doc']?:'#'.$id);
            rs8_notification_add($out,"task:$entity:$id:{$r['status']}:{$r['revision']}",'task',$title.' — '.$doc,$body,(string)$r['created_at'],url($e['page'],['id'=>$id]),(string)$r['warehouse']);
        }
    }
    if(isset($entities['product_intake'])){
        $scope=rs8_notification_scope('x.location_id');
        $eligible=$admin?"li.status IN ('pending_supervisor','pending_admin')":($reviewer?"(li.status='pending_supervisor' OR (li.status='pending_admin' AND owner.role='admin_officer' AND (li.supervisor_by IS NULL OR li.supervisor_by=$uid))) AND x.created_by<>$uid":'1=0');
        $rows=all("SELECT x.id,x.status,x.created_by,x.updated_at,x.document_ref,l.name AS warehouse,
            EXISTS(SELECT 1 FROM product_intake_lines li WHERE li.draft_id=x.id AND ($eligible)) AS reviewable,
            (SELECT COALESCE(MAX(a.id),0) FROM activity_log a WHERE a.entity_type='product_intake' AND a.entity_id=x.id AND a.action IN ('product_intake_submitted','product_intake_revised','product_intake_supervisor','product_intake_final_approval','product_intake_ready')) AS revision
            FROM product_intake_drafts x JOIN locations l ON l.id=x.location_id JOIN users owner ON owner.id=x.created_by
            WHERE $scope AND x.status IN ('pending_supervisor','pending_admin','needs_revision','ready') AND (x.created_by=$uid OR EXISTS(SELECT 1 FROM product_intake_lines li WHERE li.draft_id=x.id AND ($eligible)))");
        foreach($rows as $r){$id=(int)$r['id'];$doc=(string)($r['document_ref']?:'Draft #'.$id);$link=url('product_requests',['id'=>$id]);$warehouse=(string)$r['warehouse'];$time=(string)$r['updated_at'];$rev=(int)$r['revision'];
            if((int)$r['reviewable']===1)rs8_notification_add($out,"task:product:$id:review:$rev",'task','Product verification awaiting review — '.$doc,'Verify the unresolved product lines against the source document.',$time,$link,$warehouse);
            if((int)$r['created_by']===$uid && in_array($r['status'],['needs_revision','ready'],true)){
                $ready=$r['status']==='ready';
                rs8_notification_add($out,"task:product:$id:{$r['status']}:$rev",'task',($ready?'Product verified; resume transaction':'Product request requires revision').' — '.$doc,$ready?'Resume the saved Receiving/Releasing transaction. No stock has moved yet.':'Review rejected lines, correct the details and resubmit.',$time,$link,$warehouse);
            }
        }
    }
}
/** Committed decisions are delivered to the actual requester/counter, not every user in the warehouse. */
function rs8_notification_results(array &$out,array $entities,int $uid): void {
    $actions=[
        'receiving'=>['prechecked_receiving_approved_posted'=>'Receiving approved and posted','item_receipt_posted'=>'Item Receipt posted'],
        'outbound'=>['prechecked_release_approved_dispatched'=>'Release approved and dispatched','outbound_approved'=>'Release approved','item_fulfillment_dispatched'=>'Release dispatched','pod_confirmed'=>'Proof of delivery confirmed'],
        'return'=>['return_authorized'=>'Return authorized','return_physically_received'=>'Return physically received','return_inspected'=>'Return inspected','return_item_receipt_posted'=>'Return approved and posted'],
        'audit'=>['audit_approved_adjusted'=>'Physical count approved','audit_closed'=>'Audit closed'],
        'adjustment'=>['adjustment_posted'=>'Stock adjustment approved and posted','adjustment_rejected'=>'Stock adjustment rejected'],
        'product_intake'=>['product_intake_supervisor'=>'Product review updated','product_intake_final_approval'=>'Product verification decision','product_intake_cancelled'=>'Product verification draft cancelled'],
    ];
    foreach($actions as $entity=>$labels){
        if(!isset($entities[$entity]))continue;$e=$entities[$entity];$scope=rs8_notification_scope($e['location']);
        $in="'".implode("','",array_keys($labels))."'";
        $owner=$entity==='audit'?"(x.created_by=$uid OR x.counted_by=$uid OR EXISTS(SELECT 1 FROM activity_log sub WHERE sub.entity_type='audit' AND sub.entity_id=x.id AND sub.action='audit_submitted' AND sub.user_id=$uid))":"x.created_by=$uid";
        $rows=all("SELECT a.id AS event_id,a.action,a.details,a.created_at,x.id,{$e['ref']} AS doc,l.name AS warehouse,u.full_name AS actor FROM {$e['from']} JOIN locations l ON l.id={$e['location']} JOIN activity_log a ON a.entity_type='$entity' AND a.entity_id=x.id JOIN users u ON u.id=a.user_id WHERE $scope AND $owner AND a.user_id<>$uid AND a.action IN ($in) AND a.created_at>=DATE_SUB(NOW(),INTERVAL 90 DAY)");
        foreach($rows as $r){$id=(int)$r['id'];$doc=(string)($r['doc']?:'#'.$id);$title=$labels[$r['action']];$kind=$r['action']==='adjustment_rejected'?'rejected':'result';
            if($entity==='product_intake' && preg_match('/\bdecision\s+(reject|create|approve|match|endorse)\b/i',(string)$r['details'],$m)){
                $kind=strtolower($m[1])==='reject'?'rejected':'result';$title=match(strtolower($m[1])){'reject'=>'Product line rejected — revision required','create','approve'=>'Product line approved','match'=>'Product matched to catalog','endorse'=>'Product endorsed for Admin review'};
            }
            rs8_notification_add($out,'event:'.(int)$r['event_id'],$kind,$title.' — '.$doc,'By '.$r['actor'].'. '.(string)$r['details'],(string)$r['created_at'],url($e['page'],['id'=>$id]),(string)$r['warehouse']);
        }
    }
}
function rs8_notification_cancellations(array &$out,array $entities,int $uid,bool $reviewer,bool $admin): void {
    if(!rs8_supervisor_schema_ready())return;
    foreach($entities as $kind=>$e){if($kind==='product_intake')continue;
        $scope=rs8_notification_scope('c.location_id').' AND '.rs8_notification_scope($e['location']);
        if($kind==='transfer')$scope.=' AND '.rs8_notification_scope('tb.location_id');
        $mayReview=$admin?'1=1':'1=0'; // Admin-only queue decisions; Supervisors can resolve eligible unposted requests on the original document.
        $rows=all("SELECT c.id,c.record_id,c.status,c.created_at,c.reason,c.review_note,c.reviewed_at,c.reviewed_by,c.requested_by,x.created_by,{$e['ref']} AS doc,l.name AS warehouse,reviewer.full_name AS actor FROM {$e['from']} JOIN cancellation_requests c ON x.id=c.record_id JOIN locations l ON l.id=c.location_id LEFT JOIN users reviewer ON reviewer.id=c.reviewed_by WHERE c.record_type='$kind' AND $scope AND ((c.status='pending' AND $mayReview) OR (c.status IN ('approved','rejected') AND c.reviewed_at>=DATE_SUB(NOW(),INTERVAL 90 DAY) AND (c.requested_by=$uid OR x.created_by=$uid) AND COALESCE(c.reviewed_by,0)<>$uid))");
        foreach($rows as $r){$id=(int)$r['id'];$record=(int)$r['record_id'];$doc=(string)($r['doc']?:'#'.$record);$warehouse=(string)$r['warehouse'];
            if($r['status']==='pending')rs8_notification_add($out,"cancel:$id:pending",'task','Cancellation awaiting review — '.$doc,(string)$r['reason'],(string)$r['created_at'],url('approvals',['cancellation'=>$id]). '#cancellation-request-'.$id,$warehouse);
            else {$approved=$r['status']==='approved';rs8_notification_add($out,"cancel:$id:{$r['status']}",$approved?'result':'rejected',($approved?'Cancellation approved':'Cancellation rejected').' — '.$doc,'By '.($r['actor']??'authorized reviewer').'. '.(string)$r['review_note'],(string)$r['reviewed_at'],url($e['page'],['id'=>$record]),$warehouse);}
        }
    }
}
/** All open tasks (no age cut-off), plus decision history for 90 days. Current scope is enforced on every request. */
function rs8_notifications_feed(): array {
    if(!me()||!rs8_notifications_schema_ready()||!warehouse_schema_ready())return [];
    $uid=u_id();$out=[];$entities=rs8_notification_entities();$reviewer=can_supervise();$admin=is_role('admin');
    if(can_transact())rs8_notification_tasks($out,$entities,$uid,$reviewer,$admin);
    rs8_notification_results($out,$entities,$uid);
    rs8_notification_cancellations($out,$entities,$uid,$reviewer,$admin);
    if(!$out)return [];
    $dismissReady=function_exists('rs8_notification_dismiss_ready')&&rs8_notification_dismiss_ready();
    foreach(all('SELECT notification_key'.($dismissReady?',dismissed_at':'').' FROM notification_reads WHERE user_id=?',[$uid]) as $r){$key=$r['notification_key'];if(!empty($r['dismissed_at']))unset($out[$key]);elseif(isset($out[$key]))$out[$key]['read']=true;}
    $out=array_values($out);
    usort($out,static fn($a,$b)=>($a['read']<=>$b['read']) ?: (($b['kind']==='task')<=>($a['kind']==='task')) ?: strcmp($b['created_at'],$a['created_at']) ?: strcmp($b['key'],$a['key']));
    return $out;
}
/** Select only keys belonging to the currently authenticated, scoped inbox. */
function rs8_notification_selected_keys(array $feed,array $requested,bool $all=false): array {
    $keys=[];
    foreach($feed as $row)if($all||isset($requested[$row['key']]))$keys[]=$row['key'];
    return $keys;
}
function rs8_notifications_mark(): never {
    needs_auth();
    if(!rs8_notifications_schema_ready())throw new RuntimeException('Notifications require the v6.99 database upgrade.');
    $mode=req('notification_mode',20);if(!in_array($mode,['read','open','all','delete','delete_selected'],true))throw new RuntimeException('Invalid notification action.');
    $deleting=in_array($mode,['delete','delete_selected'],true);
    if($deleting&&!rs8_notification_dismiss_ready())throw new RuntimeException('Notification deletion requires the v7.01 database upgrade.');
    $feed=rs8_notifications_feed();$uid=u_id();$target=null;$requested=[];
    if($mode==='delete_selected'){
        $raw=$_POST['notification_keys']??[];
        if(!is_array($raw)||count($raw)>1000)throw new RuntimeException('Invalid notification selection.');
        foreach($raw as $k){if(!is_string($k)||!preg_match('/^[0-9a-f]{64}$/D',$k))throw new RuntimeException('Invalid notification key.');$requested[$k]=true;}
        if(!$requested)throw new RuntimeException('Select at least one notification.');
    }elseif($mode!=='all'){$key=req('notification_key',64);$requested[$key]=true;}
    $keys=rs8_notification_selected_keys($feed,$requested,$mode==='all');
    if($mode==='open')foreach($feed as $row)if(isset($requested[$row['key']])){$target=$row['link'];break;}
    if($mode!=='all'&&!$keys){flash('warning','The selected notification(s) have changed or are no longer available.');jump(url('notifications'));}
    if($keys)tx(static function()use($uid,$keys,$deleting){
        foreach($keys as $k){
            if($deleting)q('INSERT INTO notification_reads(user_id,notification_key,dismissed_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE dismissed_at=NOW()',[$uid,$k]);
            else q('INSERT INTO notification_reads(user_id,notification_key) VALUES(?,?) ON DUPLICATE KEY UPDATE read_at=read_at',[$uid,$k]);
        }
    });
    if($deleting)flash('success',count($keys).' notification(s) deleted from your inbox. No transaction or audit history changed.');
    jump($target??url('notifications'));
}
