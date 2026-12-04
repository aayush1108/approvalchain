<?php
/**
 * Integration smoke test. Run on a THROWAWAY GLPI 11 test instance (fresh install, default users),
 * with the plugin freshly installed:  php plugins/approvalchain/tests/smoke.php
 * It creates tickets/categories/entities and edits the example chain.
 */
use Glpi\Application\Environment;
use Glpi\Kernel\Kernel;
use GlpiPlugin\Approvalchain\{Approval, ApprovalStep, Chain, ChainStep};

require __DIR__ . '/../../../vendor/autoload.php';
$kernel = new Kernel(Environment::PRODUCTION->value);
$kernel->boot();
global $DB, $CFG_GLPI;

$auth = new Auth();
if (!$auth->login('glpi', 'glpi', true)) { echo "LOGIN FAILED\n"; exit(1); }
Session::init($auth);

$fails = 0;
function t(string $name, bool $ok, string $extra = ''): void { global $fails; echo ($ok ? "PASS" : "FAIL") . "  $name" . ($extra && !$ok ? "  [$extra]" : '') . "\n"; if (!$ok) $fails++; }

// fixtures
$cat = new ITILCategory(); $catid = $cat->add(['name' => 'Student device loan', 'entities_id' => 0, 'is_recursive' => 1]);
$chain = new Chain(); $chain->getFromDB(1);
$ids = array_column(iterator_to_array($DB->request(['FROM' => ChainStep::getTable(), 'ORDER' => 'position'])), 'id');
t('seed chain has 5 steps', count($ids) === 5);

// activation refused while steps have no approver
$chain->update(['id' => 1, 'is_active' => 1, 'itilcategories_id' => $catid]);
$chain->getFromDB(1);
t('cannot activate chain with unassigned steps', (int)$chain->fields['is_active'] === 0);

// step validation: exactly one approver
$s = new ChainStep();
t('step update rejects user+group both empty', $s->update(['id' => $ids[0], 'users_id' => 0, 'groups_id' => 0]) === false);
// assign approvers: 2=glpi, 4=tech, 5=normal, requester=3 (post-only) on step 4
$assign = [$ids[0] => 2, $ids[1] => 4, $ids[2] => 5, $ids[3] => 3, $ids[4] => 2];
foreach ($assign as $sid => $uid) { $DB->update(ChainStep::getTable(), ['users_id' => $uid, 'groups_id' => 0], ['id' => $sid]); }
$chain->update(['id' => 1, 'is_active' => 1]); $chain->getFromDB(1);
t('chain activates once all steps assigned', (int)$chain->fields['is_active'] === 1);

// mail on
Config::setConfigurationValues('core', ['use_notifications' => 1, 'notifications_mailing' => 1, 'admin_email' => 'noreply@example.com']);
foreach ([2, 3, 4, 5] as $uid) { $DB->update('glpi_useremails', ['email' => "u$uid@example.com"], ['users_id' => $uid]); if (!countElementsInTable('glpi_useremails', ['users_id' => $uid])) $DB->insert('glpi_useremails', ['users_id' => $uid, 'email' => "u$uid@example.com", 'is_default' => 1, 'is_dynamic' => 0]); }

// ticket created by requester 3 in the trigger category
$tk = new Ticket();
$tid = $tk->add(['name' => 'Laptop for <b>Jane</b>', 'content' => 'Need device', 'itilcategories_id' => $catid, 'entities_id' => 0, '_users_id_requester' => 3]);
t('ticket created', $tid > 0);
$run = Approval::getRunning((int)$tid);
t('chain auto-started on ticket creation', $run !== null);
$steps = iterator_to_array($DB->request(['FROM' => ApprovalStep::getTable(), 'WHERE' => ['plugin_approvalchain_approvals_id' => $run['id']], 'ORDER' => 'position']), false);
t('5 steps snapshotted, step1 pending, others waiting', count($steps) === 5 && (int)$steps[0]['status'] === 2 && (int)$steps[1]['status'] === 1);
$fu = iterator_to_array($DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['items_id' => $tid, 'itemtype' => 'Ticket']]), false);
t('start followup written and PRIVATE', count($fu) === 1 && (int)$fu[0]['is_private'] === 1);
$q = countElementsInTable('glpi_queuednotifications') ;
t('approval e-mail queued via notification framework', $q > 0, "queued=$q");
$rcpt = iterator_to_array($DB->request(['SELECT'=>['recipient','name'],'FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => ApprovalStep::class]]), false);
t('e-mail addressed to step-1 approver (u2@example.com)', count($rcpt) >= 1 && $rcpt[0]['recipient'] === 'u2@example.com', json_encode($rcpt));

// block solving while running
$tk->getFromDB($tid);
$tk->update(['id' => $tid, 'status' => Ticket::SOLVED]);
$tk->getFromDB($tid);
t('solving blocked while chain running', (int)$tk->fields['status'] !== Ticket::SOLVED, 'status=' . $tk->fields['status']);
$sol = new ITILSolution();
t('solution blocked while chain running', !$sol->add(['itemtype' => 'Ticket', 'items_id' => $tid, 'content' => 'x']));

// decisions
t('wrong user cannot decide step1', Approval::decide((int)$steps[0]['id'], true, '', 4) === false);
t('refusal needs a comment', Approval::decide((int)$steps[0]['id'], false, '', 2) === false);
t('step1 approved by user 2', Approval::decide((int)$steps[0]['id'], true, 'ok', 2) === true);
$st2 = new ApprovalStep(); $st2->getFromDB((int)$steps[1]['id']);
t('step2 now pending', (int)$st2->fields['status'] === 2);
t('step1 cannot be decided twice', Approval::decide((int)$steps[0]['id'], true, '', 2) === false);
Approval::decide((int)$steps[1]['id'], true, '', 4);
Approval::decide((int)$steps[2]['id'], true, '', 5);
// step 4 approver IS the requester (3) -> self approval blocked
t('requester cannot approve own request', Approval::decide((int)$steps[3]['id'], true, '', 3) === false);
GlpiPlugin\Approvalchain\Settings::save(['allow_self_approval' => 1]);
t('self-approval allowed when setting enabled', Approval::decide((int)$steps[3]['id'], true, '', 3) === true);
Approval::decide((int)$steps[4]['id'], true, '', 2);
$a = new Approval(); $a->getFromDB((int)$run['id']);
t('chain APPROVED after last step', (int)$a->fields['status'] === Approval::APPROVED);
$tk->update(['id' => $tid, 'status' => Ticket::SOLVED]); $tk->getFromDB($tid);
t('ticket can be solved after approval', (int)$tk->fields['status'] === Ticket::SOLVED);

// start on solved ticket refused
t('cannot start chain on solved ticket', Approval::start($tk, 1, 2) === false && Approval::$last_error !== '');

// refusal + cancel flow on a second ticket
GlpiPlugin\Approvalchain\Settings::save(['allow_self_approval' => 0]);
$t2 = new Ticket(); $tid2 = $t2->add(['name' => 'Second', 'content' => 'c', 'itilcategories_id' => $catid, 'entities_id' => 0]);
$r2 = Approval::getRunning((int)$tid2);
t('second chain started', $r2 !== null);
t('cancel needs a reason', Approval::cancel((int)$r2['id'], 2, '') === false);
t('cancel with reason works (central super-admin)', Approval::cancel((int)$r2['id'], 2, 'duplicate') === true);
$a2 = new Approval(); $a2->getFromDB((int)$r2['id']);
t('cancel records who/when', (int)$a2->fields['users_id_cancel'] === 2 && !empty($a2->fields['date_cancel']));
$fu2 = countElementsInTable('glpi_itilfollowups', ['items_id' => $tid2, 'itemtype' => 'Ticket']);
t('cancel leaves a followup trail', $fu2 >= 2, "followups=$fu2");

// interface gating (REST/API + tab)
$_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
t('Approval::canView false for self-service', Approval::canView() === false);
t('ApprovalStep::canView false for self-service', ApprovalStep::canView() === false);
t('cancel refused for self-service', Approval::cancel((int)$r2['id'], 2, 'x') === false);
$_SESSION['glpiactiveprofile']['interface'] = 'central';
t('Approval::canView true for central admin', Approval::canView() === true);

// entity check on manual start
$e = new Entity(); $eid = $e->add(['name' => 'Other entity', 'entities_id' => 0]);
$ch2 = new Chain(); $c2 = $ch2->add(['name' => 'Other', 'entities_id' => $eid, 'is_recursive' => 0]);
$DB->update(Chain::getTable(), ['is_active' => 1], ['id' => $c2]);
$t3 = new Ticket(); $tid3 = $t3->add(['name' => 'Third', 'content' => 'c', 'entities_id' => 0]);
$t3->getFromDB($tid3);
t('manual start refused for chain of another entity', Approval::start($t3, (int)$c2, 2) === false);

// XSS: chain name with markup is escaped in flash message
$_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
$DB->update(Chain::getTable(), ['name' => '<img src=x onerror=alert(1)>'], ['id' => 1]);
$t4 = new Ticket(); $t4->add(['name' => 'Fourth', 'content' => 'c', 'itilcategories_id' => $catid, 'entities_id' => 0]);
$msgs = json_encode($_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []);
t('flash message does not contain raw markup', !str_contains($msgs, '<img'), $msgs);

// --- block reasons + reassign (running chain keeps its snapshot of approvers)
$t5 = new Ticket(); $tid5 = $t5->add(['name' => 'Fifth', 'content' => 'c', 'itilcategories_id' => $catid, 'entities_id' => 0, '_users_id_requester' => 3]);
$t5->getFromDB($tid5); $r5 = Approval::getRunning((int)$tid5);
$s5 = $DB->request(['FROM' => ApprovalStep::getTable(), 'WHERE' => ['plugin_approvalchain_approvals_id' => $r5['id'], 'position' => 1]])->current();
t('non-approver gets a "waiting for" reason', str_contains((string)Approval::blockReason($s5, $t5, 4), 'Waiting for'));
t('approver sees no block reason', Approval::blockReason($s5, $t5, 2) === null);
$DB->update(ApprovalStep::getTable(), ['users_id' => 3], ['id' => $s5['id']]); $s5['users_id'] = 3;
t('approver who is the requester gets the self-approval reason', str_contains((string)Approval::blockReason($s5, $t5, 3), 'cannot approve it yourself'));
$DB->update(ApprovalStep::getTable(), ['users_id' => 2], ['id' => $s5['id']]);
$q0 = countElementsInTable('glpi_queuednotifications');
t('reassign rejects user+group both set', Approval::reassign((int)$s5['id'], 4, 1, 2) === false);
t('reassign pending step 1 from user 2 to user 4', Approval::reassign((int)$s5['id'], 4, 0, 2) === true);
$n5 = new ApprovalStep(); $n5->getFromDB((int)$s5['id']);
t('step approver changed and still pending', (int)$n5->fields['users_id'] === 4 && (int)$n5->fields['status'] === ApprovalStep::PENDING);
t('new approver is notified on reassign', countElementsInTable('glpi_queuednotifications') > $q0);
t('old approver can no longer decide', Approval::decide((int)$s5['id'], true, '', 2) === false);
t('new approver can decide', Approval::decide((int)$s5['id'], true, '', 4) === true);
t('decided step cannot be reassigned', Approval::reassign((int)$s5['id'], 5, 0, 2) === false);
$_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
t('reassign refused for self-service', Approval::reassign((int)$s5['id'], 5, 0, 2) === false);
$_SESSION['glpiactiveprofile']['interface'] = 'central';

// ===== same category, different catalog forms => different chains =====
use Glpi\Form\Form;
use Glpi\Form\AnswersHandler\AnswersHandler;
use Glpi\Form\Destination\CommonITILField\ITILCategoryField;

$cat2 = (new ITILCategory())->add(['name' => 'Shared sub category', 'entities_id' => 0, 'is_recursive' => 1]);
$mkChain = function (string $name, int $form_id, int $nsteps) use ($DB, $cat2): int {
    $c = new Chain(); $cid = $c->add(['name' => $name, 'itilcategories_id' => $cat2, 'forms_forms_id' => $form_id, 'entities_id' => 0, 'is_recursive' => 1]);
    for ($i = 1; $i <= $nsteps; $i++) { (new ChainStep())->add(['plugin_approvalchain_chains_id' => $cid, 'name' => "$name step $i", 'users_id' => 2]); }
    $c->update(['id' => $cid, 'is_active' => 1]);
    return $cid;
};
$mkForm = function (string $name, int $category) use ($DB): Form {
    $f = new Form(); $fid = $f->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1, 'is_active' => 1]);
    $dest = $DB->request(['FROM' => 'glpi_forms_destinations_formdestinations', 'WHERE' => ['forms_forms_id' => $fid]])->current();
    $DB->update('glpi_forms_destinations_formdestinations', ['config' => json_encode([
        ITILCategoryField::getKey() => ['strategy' => 'specific_value', 'specific_itilcategory_id' => $category],
    ])], ['id' => $dest['id']]);
    $f->getFromDB($fid);
    return $f;
};
$F1 = $mkForm('Laptop request', $cat2); $F2 = $mkForm('Software request', $cat2); $F3 = $mkForm('Other request', $cat2);
$cA = $mkChain('Chain A (laptop)', (int)$F1->getID(), 2);
$cB = $mkChain('Chain B (software)', (int)$F2->getID(), 3);
$cG = $mkChain('Chain G (generic)', 0, 1);
t('three chains share one category (A and B tied to forms, G generic)', $cA > 0 && $cB > 0 && $cG > 0);

$submit = function (Form $f) use ($DB): Ticket {
    $set = AnswersHandler::getInstance()->saveAnswers($f, [], 2, []);
    $link = $DB->request(['FROM' => 'glpi_forms_destinations_answerssets_formdestinationitems', 'WHERE' => ['forms_answerssets_id' => $set->getID(), 'itemtype' => 'Ticket']])->current();
    $tk = new Ticket(); $tk->getFromDB((int)$link['items_id']); return $tk;
};
$runName = function (Ticket $tk): ?string { $r = Approval::getRunning((int)$tk->getID()); return $r['name'] ?? null; };
$runCount = fn(Ticket $tk): int => countElementsInTable(Approval::getTable(), ['tickets_id' => $tk->getID()]);

$tA = $submit($F1); $tB = $submit($F2); $tC = $submit($F3);
t('form tickets really carry the shared category', (int)$tA->fields['itilcategories_id'] === $cat2 && (int)$tB->fields['itilcategories_id'] === $cat2 && (int)$tC->fields['itilcategories_id'] === $cat2);
t('form 1 (laptop) ticket gets Chain A', $runName($tA) === 'Chain A (laptop)', (string)$runName($tA));
t('form 2 (software) ticket gets Chain B', $runName($tB) === 'Chain B (software)', (string)$runName($tB));
t('form 3 (no tied chain) falls back to generic Chain G', $runName($tC) === 'Chain G (generic)', (string)$runName($tC));
t('each form ticket got exactly ONE chain (no double start)', $runCount($tA) === 1 && $runCount($tB) === 1 && $runCount($tC) === 1);
$stepsA = countElementsInTable(ApprovalStep::getTable(), ['plugin_approvalchain_approvals_id' => Approval::getRunning((int)$tA->getID())['id']]);
$stepsB = countElementsInTable(ApprovalStep::getTable(), ['plugin_approvalchain_approvals_id' => Approval::getRunning((int)$tB->getID())['id']]);
t('the chains really are different (2 vs 3 steps)', $stepsA === 2 && $stepsB === 3);

$tm = new Ticket(); $tmid = $tm->add(['name' => 'Typed by hand', 'content' => 'c', 'itilcategories_id' => $cat2, 'entities_id' => 0]); $tm->getFromDB($tmid);
t('ticket NOT from a form in the same category gets the generic chain only', $runName($tm) === 'Chain G (generic)', (string)$runName($tm));

// matching rules, directly
$other = new Ticket(); $other->fields = ['itilcategories_id' => $catid + 9999, 'entities_id' => 0];
$cat2t = new Ticket(); $cat2t->fields = ['itilcategories_id' => $cat2, 'entities_id' => 0];
t('match: category + form 1 -> A', Chain::findForTicket($cat2t, (int)$F1->getID()) === $cA);
t('match: category + form 2 -> B', Chain::findForTicket($cat2t, (int)$F2->getID()) === $cB);
t('match: category + unknown form -> generic', Chain::findForTicket($cat2t, 999999) === $cG);
t('match: category, no form -> generic (form chains never apply)', Chain::findForTicket($cat2t, 0) === $cG);
t('match: other category + form 1 -> no chain', Chain::findForTicket($other, (int)$F1->getID()) === 0);
t('hasFormChains true for the shared category, false elsewhere', Chain::hasFormChains($cat2t) === true && Chain::hasFormChains($other) === false);

// shutdown safety net: a deferred ticket that never got its form link still gets the generic chain
$tl = new Ticket(); $tlid = $tl->add(['name' => 'Deferred', 'content' => 'c', 'itilcategories_id' => $cat2, 'entities_id' => 0]);
Approval::cancel((int)Approval::getRunning((int)$tlid)['id'], 2, 'test'); // undo the immediate start
$ref = new ReflectionProperty(Approval::class, 'deferred'); $ref->setAccessible(true); $ref->setValue(null, [(int)$tlid => true]);
Approval::startDeferred();
t('deferred ticket without a form link gets the generic chain at shutdown', ($n = Approval::getRunning((int)$tlid)['name'] ?? null) === 'Chain G (generic)', (string)$n);
t('deferred list is emptied', $ref->getValue() === []);

// manual start can still pick any available chain (e.g. to override)
t('manual start of chain B on a generic ticket is allowed (entity-wise)', Chain::isAvailableFor($cat2t, $cB) === true);

echo "\n" . ($fails ? "$fails FAILED" : "ALL PASSED") . "\n";
