<?php

use GlpiPlugin\Approvalchain\Approval;

Session::checkLoginUser();
$uid = (int) Session::getLoginUserID();

if (isset($_POST['start'])) {
    $ticket = new Ticket();
    if (!Approval::canManage()
        || !$ticket->getFromDB((int) ($_POST['tickets_id'] ?? 0))
        || !$ticket->canUpdateItem()) {
        Session::addMessageAfterRedirect(__('You cannot start an approval chain on this ticket.', 'approvalchain'), false, ERROR);
        Html::back();
    }
    if (!Approval::start($ticket, (int) ($_POST['plugin_approvalchain_chains_id'] ?? 0), $uid)) {
        Session::addMessageAfterRedirect(htmlescape(Approval::$last_error ?: __('The approval chain could not be started.', 'approvalchain')), false, ERROR);
    }
} elseif (isset($_POST['approve']) || isset($_POST['refuse'])) {
    Approval::decide((int) ($_POST['step_id'] ?? 0), isset($_POST['approve']), (string) ($_POST['comment'] ?? ''), $uid);
} elseif (isset($_POST['reassign'])) {
    Approval::reassign((int) ($_POST['step_id'] ?? 0), (int) ($_POST['users_id'] ?? 0), (int) ($_POST['groups_id'] ?? 0), $uid);
} elseif (isset($_POST['cancel'])) {
    Approval::cancel((int) ($_POST['id'] ?? 0), $uid, (string) ($_POST['comment'] ?? ''));
}
Html::back();
