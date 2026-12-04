<?php

use GlpiPlugin\Approvalchain\Chain;
use GlpiPlugin\Approvalchain\Settings;

Session::checkRight(Chain::$rightname, UPDATE);

if (isset($_POST['update'])) {
    Settings::save($_POST);
    Session::addMessageAfterRedirect(__('Settings saved.', 'approvalchain'), false, INFO);
    Html::back();
}

Html::header(__('Approval Chain settings', 'approvalchain'), $_SERVER['PHP_SELF'], 'tools', strtolower(Chain::class));
Settings::showForm();
Html::footer();
