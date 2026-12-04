<?php

use GlpiPlugin\Approvalchain\Approval;
use GlpiPlugin\Approvalchain\ApprovalStep;
use GlpiPlugin\Approvalchain\Chain;
use GlpiPlugin\Approvalchain\NotificationTargetApprovalStep;
use GlpiPlugin\Approvalchain\Settings;

/**
 * Install AND upgrade (GLPI calls this again when the plugin version changes):
 * every step is idempotent.
 */
function plugin_approvalchain_install(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_APPROVALCHAIN_VERSION);
    $fresh     = !$DB->tableExists('glpi_plugin_approvalchain_chains');

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();
    $engine    = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

    // ---- tables -------------------------------------------------------
    if (!$DB->tableExists('glpi_plugin_approvalchain_chains')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_approvalchain_chains` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$sign} NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `is_active` tinyint NOT NULL DEFAULT 0,
            `itilcategories_id` int {$sign} NOT NULL DEFAULT 0,
            `forms_forms_id` int {$sign} NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_active` (`is_active`),
            KEY `itilcategories_id` (`itilcategories_id`),
            KEY `forms_forms_id` (`forms_forms_id`)
        ) {$engine}");
    }

    if (!$DB->tableExists('glpi_plugin_approvalchain_chainsteps')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_approvalchain_chainsteps` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_approvalchain_chains_id` int {$sign} NOT NULL DEFAULT 0,
            `position` int NOT NULL DEFAULT 1,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `users_id` int {$sign} NOT NULL DEFAULT 0,
            `groups_id` int {$sign} NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_approvalchain_chains_id` (`plugin_approvalchain_chains_id`),
            KEY `position` (`position`),
            KEY `users_id` (`users_id`),
            KEY `groups_id` (`groups_id`)
        ) {$engine}");
    }

    if (!$DB->tableExists('glpi_plugin_approvalchain_approvals')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_approvalchain_approvals` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `tickets_id` int {$sign} NOT NULL DEFAULT 0,
            `plugin_approvalchain_chains_id` int {$sign} NOT NULL DEFAULT 0,
            `name` varchar(255) DEFAULT NULL,
            `status` tinyint NOT NULL DEFAULT 1,
            `users_id` int {$sign} NOT NULL DEFAULT 0,
            `users_id_cancel` int {$sign} NOT NULL DEFAULT 0,
            `date_cancel` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `tickets_id` (`tickets_id`),
            KEY `plugin_approvalchain_chains_id` (`plugin_approvalchain_chains_id`),
            KEY `status` (`status`),
            KEY `users_id` (`users_id`),
            KEY `users_id_cancel` (`users_id_cancel`)
        ) {$engine}");
    }

    if (!$DB->tableExists('glpi_plugin_approvalchain_approvalsteps')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_approvalchain_approvalsteps` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `plugin_approvalchain_approvals_id` int {$sign} NOT NULL DEFAULT 0,
            `position` int NOT NULL DEFAULT 1,
            `name` varchar(255) DEFAULT NULL,
            `comment` text,
            `users_id` int {$sign} NOT NULL DEFAULT 0,
            `groups_id` int {$sign} NOT NULL DEFAULT 0,
            `status` tinyint NOT NULL DEFAULT 1,
            `users_id_decision` int {$sign} NOT NULL DEFAULT 0,
            `comment_decision` text,
            `date_decision` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_approvalchain_approvals_id` (`plugin_approvalchain_approvals_id`),
            KEY `status` (`status`),
            KEY `users_id` (`users_id`),
            KEY `groups_id` (`groups_id`),
            KEY `users_id_decision` (`users_id_decision`)
        ) {$engine}");
    }

    // ---- upgrades (all no-ops on a fresh install) ----------------------
    $migration->addField('glpi_plugin_approvalchain_chains', 'forms_forms_id', 'fkey'); // 1.3.0
    $migration->addKey('glpi_plugin_approvalchain_chains', 'forms_forms_id');
    $approvals = 'glpi_plugin_approvalchain_approvals';
    $migration->addField($approvals, 'users_id_cancel', 'fkey');
    $migration->addField($approvals, 'date_cancel', 'timestamp');
    $migration->addKey($approvals, 'plugin_approvalchain_chains_id');
    $migration->addKey($approvals, 'users_id');
    $migration->addKey($approvals, 'users_id_cancel');
    $migration->addKey('glpi_plugin_approvalchain_approvalsteps', 'users_id_decision');
    $migration->addKey('glpi_plugin_approvalchain_chainsteps', 'users_id');
    $migration->addKey('glpi_plugin_approvalchain_chainsteps', 'groups_id');
    $migration->executeMigration();

    // ---- settings (never overwrite what an admin already chose) --------
    $existing = Config::getConfigurationValues(Settings::CONTEXT);
    $missing  = array_diff_key(Settings::DEFAULTS, $existing);
    if ($missing) {
        Config::setConfigurationValues(Settings::CONTEXT, $missing);
    }

    // ---- profile rights ------------------------------------------------
    // Rows are created for every profile; only profiles able to update the
    // core configuration get access by default.
    // (first time the rights exist = fresh install OR upgrade from 1.0.0, where every
    // central user could see the tab: keep that visible for ticket technicians)
    $rights_are_new = countElementsInTable('glpi_profilerights', ['name' => Approval::$rightname]) === 0;
    $migration->addRight(Chain::$rightname, READ | UPDATE, ['config' => UPDATE]);
    $migration->addRight(Approval::$rightname, READ | UPDATE, ['config' => UPDATE]);

    if ($rights_are_new) {
        // technicians who can update tickets may *see* chains on tickets (not start/cancel)
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'ticket']]) as $row) {
            if (((int) $row['rights'] & UPDATE) === UPDATE
                && countElementsInTable('glpi_profilerights', [
                    'profiles_id' => $row['profiles_id'],
                    'name'        => Approval::$rightname,
                    'rights'      => 0,
                ]) > 0) {
                ProfileRight::updateProfileRights((int) $row['profiles_id'], [Approval::$rightname => READ]);
            }
        }
    }

    // ---- e-mail notification (template + notification + recipient) -----
    plugin_approvalchain_install_notification();

    // ---- example chain (inactive, approvers unassigned) -----------------
    if ($fresh) {
        $now = date('Y-m-d H:i:s');
        $DB->insert('glpi_plugin_approvalchain_chains', [
            'entities_id'   => 0,
            'is_recursive'  => 1,
            'name'          => 'Student device request (example)',
            'comment'       => 'Example chain. Assign an approver to every step, then activate it.',
            'is_active'     => 0,
            'date_creation' => $now,
            'date_mod'      => $now,
        ]);
        $chain_id = $DB->insertId();

        $steps = [
            ['Validate student record', 'Student is enrolled and in good standing.'],
            ['Validate device status',  'Device is available, functional and not already loaned.'],
            ['Department approval',     'Head of department authorises the loan.'],
            ['Deposit / fees check',    'Deposit paid or fees waived.'],
            ['Final IT release',        'IT hands over the device and records the asset.'],
        ];
        foreach ($steps as $i => [$name, $comment]) {
            $DB->insert('glpi_plugin_approvalchain_chainsteps', [
                'plugin_approvalchain_chains_id' => $chain_id,
                'position'      => $i + 1,
                'name'          => $name,
                'comment'       => $comment,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
        }
    }

    return true;
}

/** Creates the "Approval required" template/notification/target once. */
function plugin_approvalchain_install_notification(): void
{
    /** @var DBmysql $DB */
    global $DB;

    $itemtype = ApprovalStep::class;
    $event    = 'approval_required';

    if (countElementsInTable('glpi_notifications', ['itemtype' => $itemtype, 'event' => $event]) > 0) {
        return;
    }
    $now = date('Y-m-d H:i:s');

    $DB->insert('glpi_notificationtemplates', [
        'name'          => 'Approval required',
        'itemtype'      => $itemtype,
        'date_mod'      => $now,
    ]);
    $template_id = $DB->insertId();

    $DB->insert('glpi_notificationtemplatetranslations', [
        'notificationtemplates_id' => $template_id,
        'language'     => '',
        'subject'      => '##approval.action##: [##approval.ticket.id##] ##approval.ticket.title##',
        'content_text' => "##lang.approval.ticket.title##: ##approval.ticket.title## (##approval.ticket.id##)\n"
            . "##lang.approval.chain.name##: ##approval.chain.name##\n"
            . "##lang.approval.step.name##: ##approval.step.position## - ##approval.step.name##\n"
            . "##lang.approval.step.description##: ##approval.step.description##\n\n"
            . "##lang.approval.url##: ##approval.url##",
        // raw HTML: GLPI >= 11 stores notification HTML unescaped
        'content_html' => '<p><strong>##approval.action##</strong></p>'
            . '<p>##lang.approval.ticket.title##: ##approval.ticket.title## (##approval.ticket.id##)<br>'
            . '##lang.approval.chain.name##: ##approval.chain.name##<br>'
            . '##lang.approval.step.name##: ##approval.step.position## - ##approval.step.name##<br>'
            . '##lang.approval.step.description##: ##approval.step.description##</p>'
            . '<p><a href="##approval.url##">##lang.approval.url##</a></p>',
    ]);

    $DB->insert('glpi_notifications', [
        'name'          => 'Approval required',
        'entities_id'   => 0,
        'itemtype'      => $itemtype,
        'event'         => $event,
        'is_recursive'  => 1,
        'is_active'     => 1,
        'date_creation' => $now,
        'date_mod'      => $now,
    ]);
    $notification_id = $DB->insertId();

    $DB->insert('glpi_notifications_notificationtemplates', [
        'notifications_id'         => $notification_id,
        'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
        'notificationtemplates_id' => $template_id,
    ]);
    $DB->insert('glpi_notificationtargets', [
        'items_id'         => NotificationTargetApprovalStep::APPROVER,
        'type'             => Notification::USER_TYPE,
        'notifications_id' => $notification_id,
    ]);
}

function plugin_approvalchain_uninstall(): bool
{
    /** @var DBmysql $DB */
    global $DB;

    foreach (['approvalsteps', 'approvals', 'chainsteps', 'chains'] as $table) {
        $DB->doQuery("DROP TABLE IF EXISTS `glpi_plugin_approvalchain_{$table}`");
    }

    $config = new Config();
    $config->deleteConfigurationValues(Settings::CONTEXT, array_keys(Settings::DEFAULTS));

    ProfileRight::deleteProfileRights([Chain::$rightname, Approval::$rightname]);

    // notification
    $itemtype = ApprovalStep::class;
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => $itemtype]]) as $n) {
        $DB->delete('glpi_notificationtargets', ['notifications_id' => $n['id']]);
        $DB->delete('glpi_notifications_notificationtemplates', ['notifications_id' => $n['id']]);
        $DB->delete('glpi_notifications', ['id' => $n['id']]);
    }
    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => $itemtype]]) as $t) {
        $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $t['id']]);
        $DB->delete('glpi_notificationtemplates', ['id' => $t['id']]);
    }

    // '%' also matches the namespace backslashes
    $DB->delete('glpi_displaypreferences', ['itemtype' => ['LIKE', 'GlpiPlugin%Approvalchain%']]);
    $DB->delete('glpi_logs', ['itemtype' => ['LIKE', 'GlpiPlugin%Approvalchain%']]);

    return true;
}
