<?php

use GlpiPlugin\Approvalchain\Approval;
use GlpiPlugin\Approvalchain\Chain;

Session::checkLoginUser();

$title = __('My pending approvals', 'approvalchain');
$helpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($helpdesk) {
    Html::helpHeader($title);
} else {
    Html::header($title, $_SERVER['PHP_SELF'], 'tools', strtolower(Chain::class));
}
Approval::showPending((int) Session::getLoginUserID());
$helpdesk ? Html::helpFooter() : Html::footer();
