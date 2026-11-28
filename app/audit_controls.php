<?php
declare(strict_types=1);
/** RS8 v5.9: audit cancellation / manually added item controls. */
function rs8_audit_controls_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audits' AND COLUMN_NAME IN ('cancel_reason','cancelled_by','cancelled_at')")===3
            && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_lines' AND COLUMN_NAME='is_unexpected'")===1
            && str_contains((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audits' AND COLUMN_NAME='status'"),"'cancelled'");
    } catch (Throwable $e) { return false; }
}
function rs8_audit_is_cancellable(string $status): bool {
    return in_array($status,['counting','investigating','pending_approval'],true);
}
function rs8_audit_can_remove_line(string $auditStatus,bool $manual,int $snapshot): bool {
    return in_array($auditStatus,['counting','investigating'],true) && $manual && $snapshot===0;
}
function rs8_can_cancel_audit(array $audit): bool {
    return can_transact() && rs8_audit_is_cancellable((string)$audit['status']);
}
/** A single reuseable native dialog: no JS needed for server-side permissions or validation. */
function rs8_audit_cancel_dialog(): string {
    $out='<dialog closedby="closerequest" id="rs8-audit-cancel-dialog" class="rs8-native-dialog" aria-labelledby="rs8-cancel-heading">';
    $out.='<div class="rs8-dialog-heading"><div><span class="eyebrow">AUDIT CONTROL</span><h2 id="rs8-cancel-heading">Cancel audit</h2></div><button type="button" class="rs8-dialog-close" data-close-dialog aria-label="Close">&times;</button></div>';
    $out.='<p class="rs8-dialog-help">'.(is_role('admin')?'Admin submission cancels the unposted audit immediately after validation.':'Submit an audit cancellation request for Admin approval.').' No stock will be adjusted.</p>';
    $out.=form_open('cancellation_request','stack-form');
    $out.='<input type="hidden" name="record_type" value="audit"><input type="hidden" name="id" value="" data-audit-cancel-id>';
    $out.='<label class="field"><span>Reason for cancellation <strong aria-hidden="true">*</strong></span><textarea name="cancel_reason" required minlength="8" maxlength="500" rows="3" placeholder="e.g. Wrong warehouse/bin selected or count started by mistake"></textarea></label>';
    $out.='<div class="rs8-dialog-footer"><button type="button" class="btn secondary" data-close-dialog>Go back</button><button type="submit" class="btn danger">'.(is_role('admin')?'Approve and cancel audit':'Submit cancellation request').'</button></div></form></dialog>';
    return $out;
}
