<?php
/**
 * Integration smoke test. Run on a THROWAWAY GLPI 11 test instance (fresh install, default users),
 * with the plugin freshly installed:  php plugins/approvalchain/tests/ui_smoke.php
 * It creates tickets/categories/entities and edits the example chain.
 */
use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use GlpiPlugin\Approvalchain\{Approval, ApprovalStep, Chain, ChainStep, ProfileTab, Settings};

require __DIR__ . '/../../../vendor/autoload.php';
$kernel = new Kernel(Environment::PRODUCTION->value); $kernel->boot();
global $DB;
set_error_handler(function ($no, $str, $file, $line) { echo "PHP-NOTICE: $str @ " . basename($file) . ":$line\n"; return true; });
$auth = new Auth(); $auth->login('glpi', 'glpi', true); Session::init($auth);

$fails = 0;
function render(string $name, callable $fn, array $must = [], array $mustnot = []): string {
    global $fails;
    ob_start();
    try { $fn(); $out = ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); echo "FAIL  $name: " . $e->getMessage() . " @ " . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fails++; return ''; }
    $ok = strlen($out) > 30;
    foreach ($must as $m) { $ok = $ok && str_contains($out, $m); }
    foreach ($mustnot as $m) { $ok = $ok && !str_contains($out, $m); }
    echo ($ok ? 'PASS' : 'FAIL') . "  $name (" . strlen($out) . " bytes)\n"; if (!$ok) { $fails++; echo substr(strip_tags($out), 0, 300) . "\n"; }
    return $out;
}

// fixtures: assigned + active chain, a running ticket
$catid = (new ITILCategory())->add(['name' => 'UI cat', 'entities_id' => 0, 'is_recursive' => 1]);
$DB->update(ChainStep::getTable(), ['users_id' => 2, 'groups_id' => 0], ['plugin_approvalchain_chains_id' => 1]);
$DB->update(Chain::getTable(), ['is_active' => 1, 'itilcategories_id' => $catid, 'name' => 'Student device request (example)'], ['id' => 1]);
$tk = new Ticket(); $tid = $tk->add(['name' => 'UI ticket', 'content' => '<p>hello</p>', 'itilcategories_id' => $catid, 'entities_id' => 0, '_users_id_requester' => 3]);
$tk->getFromDB($tid);

$chain = new Chain(); $chain->getFromDB(1);
render('Chain::showForm (edit)', fn() => $chain->showForm(1), ['name=\'name\'', 'Trigger category', 'Trigger form']);
render('Chain::showForm (new)', fn() => (new Chain())->showForm(-1), ['Add the steps first']);
render('ChainStep tab (editable)', fn() => ChainStep::showForChain($chain), ['Validate student record', 'name=\'add\'', 'move_down', "name='update'"]);
render('Ticket tab: running chain, admin', fn() => Approval::showForTicket($tk), ['Validate student record', 'name=\'approve\'', 'Cancel chain', 'Pending approval', 'name=\'reassign\'']);
render('Pending page for approver (user 2)', fn() => Approval::showPending(2), ['UI ticket', 'name=\'approve\'']);
render('Pending page for non-approver (user 4)', fn() => Approval::showPending(4), ['Nothing is waiting'], ['name=\'approve\'']);
render('Pending page explains why own request cannot be approved (requester 3 as approver)', function () use ($DB) {
    $DB->update(ApprovalStep::getTable(), ['users_id' => 3], ['status' => ApprovalStep::PENDING]);
    Approval::showPending(3);
}, ['cannot approve it yourself'], ["name='approve'"]);
render('Ticket tab tells a non-approver who the step is waiting for', fn() => Approval::showForTicket($tk), ['Waiting for', 'Only the approver assigned'], []);
render('Settings form', fn() => Settings::showForm(), ['allow_self_approval', 'helpdesk_menu_entry']);
$pt = new Profile(); $pt->getFromDB(4);
$tab = (new ProfileTab())->getTabNameForItem($pt);
echo (!empty($tab) ? 'PASS' : 'FAIL') . "  Profile tab name present\n"; if (empty($tab)) $fails++;
render('Profile rights matrix (super-admin)', fn() => ProfileTab::displayTabContentForItem($pt), ['plugin_approvalchain_chain', 'plugin_approvalchain_approval']);
$menu = Chain::getMenuContent();
echo (!empty($menu['page']) && str_contains(json_encode($menu), 'pending.php') && str_contains(json_encode($menu), 'config.php') ? 'PASS' : 'FAIL') . "  menu content (no deprecated getWebDir)\n";
$tabname = (new Approval())->getTabNameForItem($tk);
echo (!empty($tabname) ? 'PASS' : 'FAIL') . "  ticket tab visible to central admin\n";
$_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
echo (empty((new Approval())->getTabNameForItem($tk)) ? 'PASS' : 'FAIL') . "  ticket tab hidden from self-service\n";
ob_start(); Approval::displayTabContentForItem($tk); $o = ob_get_clean();
echo (!str_contains($o, 'Validate student record') ? 'PASS' : 'FAIL') . "  tab content empty for self-service\n";
$_SESSION['glpiactiveprofile']['interface'] = 'central';

echo "\n" . ($fails ? "$fails FAILED" : "UI ALL PASSED") . "\n";
