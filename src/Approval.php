<?php

namespace GlpiPlugin\Approvalchain;

use CommonDBTM;
use CommonGLPI;
use CommonITILActor;
use Dropdown;
use Glpi\RichText\RichText;
use Group;
use Html;
use ITILFollowup;
use ITILSolution;
use NotificationEvent;
use Session;
use Ticket;
use Toolbox;
use User;

/**
 * An approval chain running on a ticket + the engine that drives it.
 *
 * Access control: chain details are for the central interface only, gated by the
 * dedicated profile right (READ = see, UPDATE = start/cancel). The generic
 * can*() overrides below also protect the REST API and generic search.
 */
class Approval extends CommonDBTM
{
    public static string $rightname = 'plugin_approvalchain_approval';
    public bool $dohistory        = false;

    public const IN_PROGRESS = 1;
    public const APPROVED    = 2;
    public const REFUSED     = 3;
    public const CANCELLED   = 4;

    /** URL path of the "my pending approvals" page (relative to the GLPI root). */
    public const PENDING_PATH = '/plugins/approvalchain/front/pending.php';

    /** Last reason start() refused to start a chain (for the UI). */
    public static string $last_error = '';

    public static function getTypeName($nb = 0): string
    {
        return _n('Approval chain', 'Approval chains', $nb, 'approvalchain');
    }

    public static function getIcon(): string
    {
        return 'ti ti-list-check';
    }

    /* ------------------------------------------------------------------
     * Access control
     * ---------------------------------------------------------------- */

    /** Self-service (helpdesk) users must never see chain details. */
    public static function isCentral(): bool
    {
        return Session::getCurrentInterface() === 'central';
    }

    /**
     * Generic surface (REST API list, global search): central interface, plugin right,
     * and the "see all tickets" right, because a listing is not filtered per ticket.
     * Single records are always checked against their ticket (see canViewItem()).
     */
    public static function canView(): bool
    {
        return self::canSeeChains() && Session::haveRight('ticket', Ticket::READALL);
    }

    /** UI: may the user see chains at all (the ticket itself is checked separately)? */
    public static function canSeeChains(): bool
    {
        return self::isCentral()
            && Session::haveRight(self::$rightname, READ)
            && Ticket::canView();
    }

    /** May the current user start / cancel chains? */
    public static function canManage(): bool
    {
        return self::isCentral()
            && Session::haveRight(self::$rightname, UPDATE)
            && Ticket::canUpdate();
    }

    // Records are only ever written by the engine, never through generic CRUD / API.
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    public function canViewItem(): bool
    {
        if (!self::canSeeChains()) {
            return false;
        }
        $ticket = new Ticket();
        return $ticket->getFromDB((int) ($this->fields['tickets_id'] ?? 0)) && $ticket->canViewItem();
    }

    /* ------------------------------------------------------------------
     * Hooks
     * ---------------------------------------------------------------- */

    /** Tickets created by a catalog form: their chain is chosen once the form link exists (see onFormLinkAdd). */
    private static array $deferred = [];
    private static bool $shutdown_registered = false;

    /** Is the current ticket being created by a service-catalog form submission? */
    private static function inFormSubmission(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            if (isset($frame['class']) && str_starts_with($frame['class'], 'Glpi\\Form\\AnswersHandler\\')) {
                return true;
            }
        }
        return false;
    }

    public static function onTicketAdd(Ticket $ticket): void
    {
        try {
            $fresh = new Ticket();
            if (!$fresh->getFromDB((int) $ticket->getID())) {
                Toolbox::logInFile('approvalchain', "onTicketAdd: ticket not found\n");
                return;
            }
            // GLPI links a catalog-form ticket to its form AFTER creating the ticket. When chains tied to a
            // form exist, wait for that link (or, failing that, the end of the request) to choose the chain.
            if (self::inFormSubmission() && Chain::hasFormChains($fresh)) {
                self::$deferred[(int) $fresh->getID()] = true;
                if (!self::$shutdown_registered) {
                    self::$shutdown_registered = true;
                    register_shutdown_function([self::class, 'startDeferred']);
                }
                Toolbox::logInFile('approvalchain', sprintf("ticket #%d created by a form: chain choice deferred until the form link exists\n", $fresh->getID()));
                return;
            }
            self::startMatching($fresh, 0);
        } catch (\Throwable $e) {
            Toolbox::logInFile('approvalchain', 'onTicketAdd error: ' . $e->getMessage() . "\n");
        }
    }

    /** Picks the best chain for the ticket (and form) and starts it. */
    private static function startMatching(Ticket $ticket, int $form_id): void
    {
        $chain_id = Chain::findForTicket($ticket, $form_id);
        Toolbox::logInFile('approvalchain', sprintf(
            "ticket #%d (entity %d, category %d, form %d) -> matching chain id: %d\n",
            $ticket->getID(),
            (int) $ticket->fields['entities_id'],
            (int) $ticket->fields['itilcategories_id'],
            $form_id,
            $chain_id
        ));
        if ($chain_id > 0) {
            $res = self::start($ticket, $chain_id, (int) Session::getLoginUserID());
            Toolbox::logInFile('approvalchain', 'start() returned ' . var_export($res, true)
                . (self::$last_error !== '' ? ' (' . self::$last_error . ')' : '') . "\n");
        }
    }

    /** The catalog form -> ticket link was just created: now we know which form the ticket came from. */
    public static function onFormLinkAdd(CommonDBTM $link): void
    {
        try {
            $data = array_merge((array) ($link->input ?? []), (array) ($link->fields ?? []));
            if (($data['itemtype'] ?? '') !== 'Ticket') {
                return;
            }
            $tid = (int) ($data['items_id'] ?? 0);
            unset(self::$deferred[$tid]);

            $answers = new \Glpi\Form\AnswersSet();
            $ticket  = new Ticket();
            if (!$answers->getFromDB((int) ($data['forms_answerssets_id'] ?? 0)) || !$ticket->getFromDB($tid)) {
                return;
            }
            if (self::getRunning($tid) !== null) {
                return; // a chain is already running (e.g. started by hand)
            }
            self::startMatching($ticket, (int) $answers->fields['forms_forms_id']);
        } catch (\Throwable $e) {
            Toolbox::logInFile('approvalchain', 'onFormLinkAdd error: ' . $e->getMessage() . "\n");
        }
    }

    /** Safety net: tickets still waiting for a form link at the end of the request get the generic chain. */
    public static function startDeferred(): void
    {
        foreach (array_keys(self::$deferred) as $tid) {
            unset(self::$deferred[$tid]);
            try {
                $ticket = new Ticket();
                if ($ticket->getFromDB((int) $tid) && self::getRunning((int) $tid) === null) {
                    self::startMatching($ticket, 0);
                }
            } catch (\Throwable $e) {
                Toolbox::logInFile('approvalchain', 'startDeferred error: ' . $e->getMessage() . "\n");
            }
        }
    }

    /** Statuses that mean "finished" (solved + closed). */
    private static function finishedStatuses(): array
    {
        return array_map('intval', array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()));
    }

    /**
     * POST_PREPAREUPDATE: runs after Ticket::prepareInputForUpdate() (so after business
     * rules), which is why rules that set the status to "Solved" are caught as well.
     */
    public static function onTicketPrepareUpdate(Ticket $ticket): void
    {
        if (!Settings::bool('block_solve') || !is_array($ticket->input)) {
            return;
        }
        $finished = self::finishedStatuses();
        $new      = (int) ($ticket->input['status'] ?? 0);
        $old      = (int) ($ticket->fields['status'] ?? 0);

        // only the transition "not finished" -> "finished" is blocked
        if (!in_array($new, $finished, true) || in_array($old, $finished, true)) {
            return;
        }
        if (self::getRunning((int) $ticket->getID()) !== null) {
            $ticket->input = false;
            Session::addMessageAfterRedirect(
                __('This ticket cannot be solved or closed while its approval chain is in progress.', 'approvalchain'),
                false,
                ERROR
            );
        }
    }

    public static function onSolutionPreAdd(ITILSolution $solution): void
    {
        if (!Settings::bool('block_solve') || ($solution->input['itemtype'] ?? '') !== 'Ticket') {
            return;
        }
        if (self::getRunning((int) ($solution->input['items_id'] ?? 0)) !== null) {
            $solution->input = false;
            Session::addMessageAfterRedirect(
                __('A solution cannot be added while the approval chain is in progress.', 'approvalchain'),
                false,
                ERROR
            );
        }
    }

    public static function onTicketPurge(Ticket $ticket): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::getTable(), 'WHERE' => ['tickets_id' => $ticket->getID()]]) as $row) {
            $DB->delete(ApprovalStep::getTable(), ['plugin_approvalchain_approvals_id' => $row['id']]);
            $DB->delete(self::getTable(), ['id' => $row['id']]);
        }
    }

    /* ------------------------------------------------------------------
     * Engine
     * ---------------------------------------------------------------- */

    public static function getRunning(int $tickets_id): ?array
    {
        global $DB;
        foreach ($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['tickets_id' => $tickets_id, 'status' => self::IN_PROGRESS],
            'LIMIT' => 1,
        ]) as $row) {
            return $row;
        }
        return null;
    }

    private static function fail(string $reason): false
    {
        self::$last_error = $reason;
        return false;
    }

    /** Snapshot a chain onto a ticket and activate step 1. */
    public static function start(Ticket $ticket, int $chains_id, int $users_id = 0): int|false
    {
        global $DB;

        self::$last_error = '';

        if (in_array((int) $ticket->fields['status'], self::finishedStatuses(), true)) {
            return self::fail(__('The ticket is already solved or closed.', 'approvalchain'));
        }
        $chain = new Chain();
        if (!$chain->getFromDB($chains_id)
            || !$chain->fields['is_active']
            || !Chain::isAvailableFor($ticket, $chains_id)) {
            return self::fail(__('This chain is not active or not available for the ticket\'s entity.', 'approvalchain'));
        }
        if (self::getRunning((int) $ticket->getID()) !== null) {
            return self::fail(__('An approval chain is already running on this ticket.', 'approvalchain'));
        }
        $steps = iterator_to_array($DB->request([
            'FROM'  => ChainStep::getTable(),
            'WHERE' => ['plugin_approvalchain_chains_id' => $chains_id],
            'ORDER' => ['position ASC', 'id ASC'],
        ]), false);
        if (!count($steps)) {
            return self::fail(__('The chain has no steps.', 'approvalchain'));
        }

        $approval = new self();
        $id = $approval->add([
            'tickets_id'                     => (int) $ticket->getID(),
            'plugin_approvalchain_chains_id' => $chains_id,
            'name'                           => $chain->fields['name'],
            'status'                         => self::IN_PROGRESS,
            'users_id'                       => $users_id,
        ]);
        if (!$id) {
            return self::fail(__('The approval could not be created.', 'approvalchain'));
        }

        $first = 0;
        foreach (array_values($steps) as $i => $s) {
            $step = new ApprovalStep();
            $sid  = $step->add([
                'plugin_approvalchain_approvals_id' => $id,
                'position'  => $i + 1,
                'name'      => $s['name'],
                'comment'   => $s['comment'],
                'users_id'  => (int) $s['users_id'],
                'groups_id' => (int) $s['groups_id'],
                'status'    => ApprovalStep::WAITING,
            ]);
            if ($i === 0) {
                $first = (int) $sid;
            }
        }
        self::activate($first, $ticket);

        $s0 = $steps[array_key_first($steps)];
        self::followup($ticket, $users_id, sprintf(
            __('Approval required. Chain "%1$s" started: step 1 "%2$s" is awaiting approval from %3$s.', 'approvalchain'),
            $chain->fields['name'],
            $s0['name'],
            Util::approverText((int) $s0['users_id'], (int) $s0['groups_id'])
        ), '');

        if (self::isCentral()) {
            Session::addMessageAfterRedirect(
                sprintf(__('Approval chain "%s" started.', 'approvalchain'), htmlescape($chain->fields['name'])),
                false,
                INFO
            );
        }
        return (int) $id;
    }

    private static function activate(int $step_id, Ticket $ticket): void
    {
        global $DB;
        $DB->update(ApprovalStep::getTable(), ['status' => ApprovalStep::PENDING], ['id' => $step_id]);
        $step = new ApprovalStep();
        if ($step->getFromDB($step_id)) {
            self::notify($step, $ticket);
        }
    }

    /** Requester actors only: a technician who merely *created* the ticket for someone else is not blocked. */
    public static function isRequester(Ticket $ticket, int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        return countElementsInTable('glpi_tickets_users', [
            'tickets_id' => (int) $ticket->getID(),
            'users_id'   => $uid,
            'type'       => CommonITILActor::REQUESTER,
        ]) > 0;
    }

    /** Is the user the step's approver (directly or through the group)? */
    public static function userCanDecide(array $step, int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if ((int) $step['users_id'] === $uid) {
            return true;
        }
        if ((int) $step['groups_id'] > 0) {
            return countElementsInTable('glpi_groups_users', [
                'users_id'  => $uid,
                'groups_id' => (int) $step['groups_id'],
            ]) > 0;
        }
        return false;
    }

    /** Approver AND not blocked by the self-approval rule. */
    public static function canDecide(array $step, Ticket $ticket, int $uid): bool
    {
        if (!self::userCanDecide($step, $uid)) {
            return false;
        }
        return Settings::bool('allow_self_approval') || !self::isRequester($ticket, $uid);
    }

    /** Why the given user cannot decide this pending step (null = they can). */
    public static function blockReason(array $step, Ticket $ticket, int $uid): ?string
    {
        if (self::canDecide($step, $ticket, $uid)) {
            return null;
        }
        if (self::userCanDecide($step, $uid)) {
            // they ARE the approver, so the self-approval rule is what stops them
            return __('You raised this request, so you cannot approve it yourself. (An administrator can allow this in the plugin settings.)', 'approvalchain');
        }
        return sprintf(
            __('Waiting for %s. Only the approver assigned to this step on this ticket can decide it.', 'approvalchain'),
            Util::approverText((int) $step['users_id'], (int) $step['groups_id'])
        );
    }

    /**
     * Change the approver of a step that has not been decided yet. A running chain keeps the approvers
     * it had when it started, so this is how a manager fixes an assignment. Audited with a followup.
     */
    public static function reassign(int $step_id, int $users_id, int $groups_id, int $uid): bool
    {
        global $DB;

        if (!self::canManage()) {
            return self::error(__('You are not allowed to change approvers.', 'approvalchain'));
        }
        if (($users_id > 0) === ($groups_id > 0)) {
            return self::error(__('Select exactly one approver: a user or a group.', 'approvalchain'));
        }
        $step     = new ApprovalStep();
        $approval = new self();
        $ticket   = new Ticket();
        if (!$step->getFromDB($step_id)
            || !$approval->getFromDB((int) $step->fields['plugin_approvalchain_approvals_id'])
            || !$ticket->getFromDB((int) $approval->fields['tickets_id'])
            || (int) $approval->fields['status'] !== self::IN_PROGRESS
            || !in_array((int) $step->fields['status'], [ApprovalStep::WAITING, ApprovalStep::PENDING], true)
            || !$ticket->canUpdateItem()) {
            return self::error(__('The approver of this step can no longer be changed.', 'approvalchain'));
        }

        $old = Util::approverText((int) $step->fields['users_id'], (int) $step->fields['groups_id']);
        $new = Util::approverText($users_id, $groups_id);
        $DB->update(ApprovalStep::getTable(), [
            'users_id'  => $users_id,
            'groups_id' => $groups_id,
            'date_mod'  => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $step_id]);

        self::followup($ticket, $uid, sprintf(
            __('Approver of step %1$d "%2$s" changed from %3$s to %4$s by %5$s.', 'approvalchain'),
            (int) $step->fields['position'],
            $step->fields['name'],
            $old,
            $new,
            User::getFriendlyNameById($uid)
        ), '');

        if ((int) $step->fields['status'] === ApprovalStep::PENDING) {
            $step->getFromDB($step_id);
            self::notify($step, $ticket); // the new approver must hear about it
        }
        Session::addMessageAfterRedirect(__('The approver has been changed.', 'approvalchain'), false, INFO);
        return true;
    }

    private static function setStatus(int $id, int $status, array $extra = []): void
    {
        global $DB;
        $DB->update(self::getTable(), $extra + [
            'status'   => $status,
            'date_mod' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    private static function error(string $msg): bool
    {
        Session::addMessageAfterRedirect($msg, false, ERROR);
        return false;
    }

    public static function decide(int $step_id, bool $approve, string $comment, int $uid): bool
    {
        global $DB;

        $comment  = trim($comment);
        $step     = new ApprovalStep();
        $approval = new self();
        $ticket   = new Ticket();

        if (!$step->getFromDB($step_id)
            || !$approval->getFromDB((int) $step->fields['plugin_approvalchain_approvals_id'])
            || !$ticket->getFromDB((int) $approval->fields['tickets_id'])
            || (int) $step->fields['status'] !== ApprovalStep::PENDING
            || (int) $approval->fields['status'] !== self::IN_PROGRESS) {
            return self::error(__('This step is no longer awaiting a decision.', 'approvalchain'));
        }
        if (!self::userCanDecide($step->fields, $uid)) {
            return self::error(__('You are not an approver for this step.', 'approvalchain'));
        }
        if (!self::canDecide($step->fields, $ticket, $uid)) {
            return self::error(__('You cannot approve your own request.', 'approvalchain'));
        }
        if (!$approve && $comment === '') {
            return self::error(__('Please give a reason when refusing.', 'approvalchain'));
        }

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        // Conditional update => safe against two group members clicking at once
        $DB->update(ApprovalStep::getTable(), [
            'status'            => $approve ? ApprovalStep::APPROVED : ApprovalStep::REFUSED,
            'users_id_decision' => $uid,
            'comment_decision'  => $comment,
            'date_decision'     => $now,
            'date_mod'          => $now,
        ], ['id' => $step_id, 'status' => ApprovalStep::PENDING]);
        if ($DB->affectedRows() !== 1) {
            return self::error(__('This step was already decided.', 'approvalchain'));
        }

        $approval_id = (int) $approval->getID();
        $position    = (int) $step->fields['position'];
        $head = sprintf(
            __('Approval chain "%1$s", step %2$d "%3$s"', 'approvalchain'),
            $approval->fields['name'],
            $position,
            $step->fields['name']
        );
        $who = User::getFriendlyNameById($uid);

        if ($approve) {
            $next = 0;
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => ApprovalStep::getTable(),
                'WHERE'  => ['plugin_approvalchain_approvals_id' => $approval_id, 'position' => ['>', $position]],
                'ORDER'  => 'position ASC',
                'LIMIT'  => 1,
            ]) as $row) {
                $next = (int) $row['id'];
            }
            $text = sprintf(__('%1$s approved by %2$s.', 'approvalchain'), $head, $who);
            if ($next > 0) {
                self::activate($next, $ticket);
                $ns = new ApprovalStep();
                $ns->getFromDB($next);
                $text .= ' ' . sprintf(
                    __('Next: step %1$d "%2$s", awaiting %3$s.', 'approvalchain'),
                    (int) $ns->fields['position'],
                    $ns->fields['name'],
                    Util::approverText((int) $ns->fields['users_id'], (int) $ns->fields['groups_id'])
                );
            } else {
                self::setStatus($approval_id, self::APPROVED);
                $text .= ' ' . __('All steps approved: the chain is complete.', 'approvalchain');
            }
        } else {
            $DB->update(ApprovalStep::getTable(), ['status' => ApprovalStep::SKIPPED], [
                'plugin_approvalchain_approvals_id' => $approval_id,
                'status' => ApprovalStep::WAITING,
            ]);
            self::setStatus($approval_id, self::REFUSED);
            $text = sprintf(__('%1$s refused by %2$s. The chain is stopped.', 'approvalchain'), $head, $who);
        }

        self::followup($ticket, $uid, $text, $comment);
        Session::addMessageAfterRedirect(__('Your decision has been recorded.', 'approvalchain'), false, INFO);
        return true;
    }

    /**
     * Cancel a running chain. Needs the "start/cancel" right, a reason, and leaves a
     * permanent trace (who/when on the record + a followup on the ticket).
     */
    public static function cancel(int $approvals_id, int $uid, string $reason): bool
    {
        global $DB;

        $reason   = trim($reason);
        $approval = new self();
        $ticket   = new Ticket();

        if (!self::canManage()) {
            return self::error(__('You are not allowed to cancel approval chains.', 'approvalchain'));
        }
        if (!$approval->getFromDB($approvals_id)
            || (int) $approval->fields['status'] !== self::IN_PROGRESS
            || !$ticket->getFromDB((int) $approval->fields['tickets_id'])
            || !$ticket->canUpdateItem()) {
            return self::error(__('This approval chain cannot be cancelled.', 'approvalchain'));
        }
        if ($reason === '') {
            return self::error(__('Please give a reason for cancelling.', 'approvalchain'));
        }

        $DB->update(ApprovalStep::getTable(), ['status' => ApprovalStep::SKIPPED], [
            'plugin_approvalchain_approvals_id' => $approvals_id,
            'status' => [ApprovalStep::WAITING, ApprovalStep::PENDING],
        ]);
        self::setStatus($approvals_id, self::CANCELLED, [
            'users_id_cancel' => $uid,
            'date_cancel'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        self::followup($ticket, $uid, sprintf(
            __('Approval chain "%1$s" was cancelled by %2$s.', 'approvalchain'),
            $approval->fields['name'],
            User::getFriendlyNameById($uid)
        ), $reason);
        Session::addMessageAfterRedirect(__('The approval chain has been cancelled.', 'approvalchain'), false, INFO);
        return true;
    }

    private static function followup(Ticket $ticket, int $uid, string $text, string $comment): void
    {
        try {
            $html = '<p><strong>' . Util::e($text) . '</strong></p>';
            if ($comment !== '') {
                $html .= '<p>' . nl2br(Util::e($comment)) . '</p>';
            }
            $fup = new ITILFollowup();
            $fup->add([
                'itemtype'   => 'Ticket',
                'items_id'   => (int) $ticket->getID(),
                'content'    => $html,
                'is_private' => Settings::bool('followups_private') ? 1 : 0,
                'users_id'   => $uid,
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('approvalchain', 'followup: ' . $e->getMessage() . "\n");
        }
    }

    /** E-mail the approver(s) through GLPI's notification framework (see NotificationTargetApprovalStep). */
    private static function notify(ApprovalStep $step, Ticket $ticket): void
    {
        try {
            NotificationEvent::raiseEvent('approval_required', $step, [
                'entities_id' => (int) $ticket->fields['entities_id'],
            ]);
        } catch (\Throwable $e) {
            Toolbox::logInFile('approvalchain', 'notify: ' . $e->getMessage() . "\n");
        }
    }

    /* ------------------------------------------------------------------
     * UI: ticket tab (central interface only)
     * ---------------------------------------------------------------- */

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string|array
    {
        if ($item instanceof Ticket && $item->getID() > 0 && self::canSeeChains()) {
            $nb = countElementsInTable(self::getTable(), ['tickets_id' => $item->getID()]);
            return self::createTabEntry(__('Approval chain', 'approvalchain'), $nb);
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if ($item instanceof Ticket && self::canSeeChains() && $item->canViewItem()) {
            self::showForTicket($item);
        }
        return true;
    }

    public static function showForTicket(Ticket $ticket): void
    {
        global $DB;

        $tid = (int) $ticket->getID();
        $uid = (int) Session::getLoginUserID();

        echo "<div class='p-3'>";
        if (self::getRunning($tid) === null && self::canManage()) {
            self::showStartForm($ticket);
        }
        $any = false;
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['tickets_id' => $tid], 'ORDER' => 'id DESC']) as $row) {
            $any = true;
            self::showCard($row, $ticket, $uid);
        }
        if (!$any) {
            echo "<div class='text-muted'>" . __('No approval chain on this ticket.', 'approvalchain') . "</div>";
        }
        echo "</div>";
    }

    private static function showStartForm(Ticket $ticket): void
    {
        global $DB;

        $chains = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => Chain::getTable(),
            'WHERE'  => ['is_active' => 1] + getEntitiesRestrictCriteria(Chain::getTable(), 'entities_id', (int) $ticket->fields['entities_id'], true),
            'ORDER'  => 'name',
        ]) as $c) {
            $chains[(int) $c['id']] = $c['name'];
        }
        if (!$chains) {
            echo "<div class='alert alert-info'>" . __('No active approval chain is available for this ticket\'s entity.', 'approvalchain') . "</div>";
            return;
        }
        echo "<form method='post' action='" . self::getFormURL() . "' class='d-flex gap-2 align-items-center mb-3'>";
        echo "<input type='hidden' name='tickets_id' value='" . (int) $ticket->getID() . "'>";
        Dropdown::showFromArray('plugin_approvalchain_chains_id', $chains);
        echo "<button type='submit' name='start' class='btn btn-primary'><i class='ti ti-player-play'></i> " . __('Start approval chain', 'approvalchain') . "</button>";
        Html::closeForm();
    }

    private static function showCard(array $row, Ticket $ticket, int $uid): void
    {
        global $DB;

        $aid     = (int) $row['id'];
        $running = ((int) $row['status'] === self::IN_PROGRESS);
        $labels  = [
            self::IN_PROGRESS => ['warning', __('In progress', 'approvalchain')],
            self::APPROVED    => ['success', __('Approved', 'approvalchain')],
            self::REFUSED     => ['danger',  __('Refused', 'approvalchain')],
            self::CANCELLED   => ['secondary', __('Cancelled', 'approvalchain')],
        ];
        [$color, $label] = $labels[(int) $row['status']];

        echo "<div class='card mb-3'><div class='card-header'><div class='card-title'>" . Util::e($row['name']) . "</div>";
        echo "<div class='ms-auto'><span class='badge bg-{$color}-lt'>" . Util::e($label) . "</span></div></div>";
        if ((int) $row['status'] === self::CANCELLED && (int) $row['users_id_cancel'] > 0) {
            echo "<div class='card-body py-2 text-muted small'>" . Util::e(sprintf(
                __('Cancelled by %1$s on %2$s', 'approvalchain'),
                User::getFriendlyNameById((int) $row['users_id_cancel']),
                Html::convDateTime($row['date_cancel'])
            )) . "</div>";
        }
        echo "<div class='list-group list-group-flush'>";

        foreach ($DB->request([
            'FROM'  => ApprovalStep::getTable(),
            'WHERE' => ['plugin_approvalchain_approvals_id' => $aid],
            'ORDER' => 'position ASC',
        ]) as $s) {
            echo "<div class='list-group-item'><div class='row align-items-center'>";
            echo "<div class='col-auto'><span class='badge bg-blue-lt'>" . (int) $s['position'] . "</span></div>";
            echo "<div class='col'><strong>" . Util::e($s['name']) . "</strong>";
            if ($s['comment'] !== null && $s['comment'] !== '') {
                echo "<div class='text-muted small'>" . Util::e($s['comment']) . "</div>";
            }
            echo "<div class='small'>" . __('Approver', 'approvalchain') . ": " . Util::approver((int) $s['users_id'], (int) $s['groups_id']) . "</div>";
            if ((int) $s['users_id_decision'] > 0) {
                echo "<div class='small text-muted'>" . Util::e(User::getFriendlyNameById((int) $s['users_id_decision']))
                    . " &middot; " . Util::e(Html::convDateTime($s['date_decision']));
                if ($s['comment_decision'] !== null && $s['comment_decision'] !== '') {
                    echo " &mdash; " . Util::e($s['comment_decision']);
                }
                echo "</div>";
            }
            echo "</div><div class='col-auto'>" . ApprovalStep::badge((int) $s['status']) . "</div></div>";

            if ($running && (int) $s['status'] === ApprovalStep::PENDING) {
                $reason = self::blockReason($s, $ticket, $uid);
                if ($reason === null) {
                    self::decisionForm((int) $s['id']);
                } else {
                    echo "<div class='alert alert-warning mt-2 mb-0 py-2'>" . Util::e($reason) . "</div>";
                }
            }
            if ($running && self::canManage()
                && in_array((int) $s['status'], [ApprovalStep::WAITING, ApprovalStep::PENDING], true)) {
                self::reassignForm($s);
            }
            echo "</div>";
        }
        echo "</div>";

        if ($running && self::canManage()) {
            echo "<div class='card-footer'><form method='post' action='" . self::getFormURL() . "' class='d-flex gap-2 align-items-center'>";
            echo "<input type='hidden' name='id' value='{$aid}'>";
            echo "<input type='text' name='comment' required class='form-control' placeholder='" . Util::e(__('Reason for cancelling (required)', 'approvalchain')) . "'>";
            echo "<button type='submit' name='cancel' class='btn btn-outline-danger text-nowrap'>" . __('Cancel chain', 'approvalchain') . "</button>";
            Html::closeForm();
            echo "</div>";
        }
        echo "</div>";
    }

    private static function reassignForm(array $s): void
    {
        $rand = mt_rand();
        echo "<details class='mt-2'><summary class='small text-muted'>" . __('Change approver', 'approvalchain') . "</summary>";
        echo "<form method='post' action='" . self::getFormURL() . "' class='row g-2 align-items-end mt-1'>";
        echo "<input type='hidden' name='step_id' value='" . (int) $s['id'] . "'>";
        echo "<div class='col-md-4'><label class='form-label'>" . User::getTypeName(1) . "</label>";
        User::dropdown(['name' => 'users_id', 'value' => (int) $s['users_id'], 'right' => 'all', 'rand' => $rand]);
        echo "</div><div class='col-md-4'><label class='form-label'>" . Group::getTypeName(1) . "</label>";
        Group::dropdown(['name' => 'groups_id', 'value' => (int) $s['groups_id'], 'rand' => $rand + 1]);
        echo "</div><div class='col-auto'><button type='submit' name='reassign' class='btn btn-outline-primary'>" . _sx('button', 'Save') . "</button></div>";
        echo "<div class='col-12 small text-muted'>" . __('Choose either a user or a group (clear the other one).', 'approvalchain') . "</div>";
        Html::closeForm();
        echo "</details>";
    }

    public static function decisionForm(int $step_id): void
    {
        echo "<form method='post' action='" . self::getFormURL() . "' class='mt-2'>";
        echo "<input type='hidden' name='step_id' value='{$step_id}'>";
        echo "<textarea name='comment' rows='2' class='form-control mb-2' placeholder='" . Util::e(__('Comment (required when refusing)', 'approvalchain')) . "'></textarea>";
        echo "<button type='submit' name='approve' class='btn btn-success me-2'><i class='ti ti-check'></i> " . __('Approve', 'approvalchain') . "</button>";
        echo "<button type='submit' name='refuse' class='btn btn-danger'><i class='ti ti-x'></i> " . __('Refuse', 'approvalchain') . "</button>";
        Html::closeForm();
    }

    /* ------------------------------------------------------------------
     * UI: "My pending approvals" page
     * ---------------------------------------------------------------- */

    public static function showPending(int $uid): void
    {
        global $DB;

        $gids = [];
        foreach ($DB->request(['SELECT' => ['groups_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['users_id' => $uid]]) as $r) {
            $gids[] = (int) $r['groups_id'];
        }
        $who = $gids
            ? ['OR' => [['users_id' => $uid], ['groups_id' => $gids]]]
            : ['users_id' => $uid];

        echo "<div class='container-xl'><h2 class='mb-3'>" . __('My pending approvals', 'approvalchain') . "</h2>";
        $any = false;
        foreach ($DB->request([
            'FROM'  => ApprovalStep::getTable(),
            'WHERE' => ['status' => ApprovalStep::PENDING] + $who,
            'ORDER' => 'date_creation ASC',
        ]) as $s) {
            $approval = new self();
            $ticket   = new Ticket();
            if (!$approval->getFromDB((int) $s['plugin_approvalchain_approvals_id'])
                || !$ticket->getFromDB((int) $approval->fields['tickets_id'])) {
                continue;
            }
            $any    = true;
            $reason = self::blockReason($s, $ticket, $uid);
            echo "<div class='card mb-3'><div class='card-header'><div class='card-title'>";
            echo "<a href='" . Ticket::getFormURLWithID($ticket->getID()) . "'>#" . (int) $ticket->getID() . " &ndash; " . Util::e($ticket->fields['name']) . "</a></div>";
            echo "<div class='ms-auto text-muted'>" . Util::e($approval->fields['name']) . "</div></div>";
            echo "<div class='card-body'><p><strong>" . sprintf(__('Step %1$d: %2$s', 'approvalchain'), (int) $s['position'], Util::e($s['name'])) . "</strong>";
            if ($s['comment'] !== null && $s['comment'] !== '') {
                echo "<br><span class='text-muted'>" . Util::e($s['comment']) . "</span>";
            }
            echo "</p><div class='border rounded p-2 mb-3'>" . RichText::getSafeHtml($ticket->fields['content']) . "</div>";
            if ($reason === null) {
                self::decisionForm((int) $s['id']);
            } else {
                echo "<div class='alert alert-warning mb-0'>" . Util::e($reason) . "</div>";
            }
            echo "</div></div>";
        }
        if (!$any) {
            echo "<div class='alert alert-success'>" . __('Nothing is waiting for your approval.', 'approvalchain') . "</div>";
        }
        echo "</div>";
    }
}
