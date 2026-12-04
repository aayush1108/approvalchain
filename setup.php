<?php

/**
 * Approval Chain plugin for GLPI 11
 *
 * Sequential, multi-step approval workflows for tickets.
 *
 * @license GPL-2.0-or-later
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Approvalchain\Approval;
use GlpiPlugin\Approvalchain\ApprovalStep;
use GlpiPlugin\Approvalchain\Chain;
use GlpiPlugin\Approvalchain\ProfileTab;
use GlpiPlugin\Approvalchain\Settings;

define('PLUGIN_APPROVALCHAIN_VERSION', '1.3.0');

function plugin_version_approvalchain(): array
{
    return [
        'name'         => 'Approval Chain',
        'version'      => PLUGIN_APPROVALCHAIN_VERSION,
        'author'       => 'Approval Chain contributors', // TODO: put your name/organisation here
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => ['min' => '11.0.0', 'max' => '13.0.0'],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_init_approvalchain(): void
{
    global $PLUGIN_HOOKS;

    if (!Plugin::isPluginActive('approvalchain')) {
        return;
    }

    // GLPI deactivates a plugin whose init function throws. Each registration below is therefore
    // isolated: a problem with one (e.g. a hook missing in an older GLPI 11.0.x) is logged to
    // files/_log/approvalchain.log instead of switching the whole plugin off.
    $safely = static function (string $what, callable $register): void {
        try {
            $register();
        } catch (\Throwable $e) {
            Toolbox::logInFile('approvalchain', "init [$what] failed: " . $e->getMessage() . "\n");
        }
    };

    // "Approval chain" tab on tickets, notification template type, rights tab on profiles
    $safely('classes', static function (): void {
        Plugin::registerClass(Approval::class, ['addtabon' => ['Ticket']]);
        Plugin::registerClass(ApprovalStep::class, ['notificationtemplates_types' => true]);
        Plugin::registerClass(ProfileTab::class, ['addtabon' => ['Profile']]);
    });

    // Menu: Tools > Approval chains (+ "my pending approvals" shortcut) and settings page
    $safely('menu', static function () use (&$PLUGIN_HOOKS): void {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['approvalchain']  = ['tools' => Chain::class];
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['approvalchain'] = 'front/config.php';
    });

    // Optional menu entry for self-service approvers (off by default)
    $safely('helpdesk menu', static function () use (&$PLUGIN_HOOKS): void {
        if (Settings::bool('helpdesk_menu_entry')) {
            $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY]['approvalchain']      = 'front/pending.php';
            $PLUGIN_HOOKS[Hooks::HELPDESK_MENU_ENTRY_ICON]['approvalchain'] = 'ti ti-list-check';
        }
    });

    // Start a chain automatically when a ticket is created
    $safely('ticket add', static function () use (&$PLUGIN_HOOKS): void {
        $PLUGIN_HOOKS[Hooks::ITEM_ADD]['approvalchain'] = [
            'Ticket' => [Approval::class, 'onTicketAdd'],
            // service-catalog forms: the form -> ticket link is written right after the ticket
            'Glpi\\Form\\Destination\\AnswersSet_FormDestinationItem' => [Approval::class, 'onFormLinkAdd'],
        ];
    });

    // Block solving/closing while a chain is running.
    // GLPI >= 11.0.9 has POST_PREPAREUPDATE, which runs after Ticket::prepareInputForUpdate()
    // (i.e. after business rules), so rules that set the status to "Solved" are caught too.
    // Older 11.0.x cores neither define nor fire it: fall back to PRE_ITEM_UPDATE, which still
    // blocks every manual status change and solution, but not a status set by a business rule.
    $safely('solve guard', static function () use (&$PLUGIN_HOOKS): void {
        $update_hook = defined(Hooks::class . '::POST_PREPAREUPDATE')
            ? constant(Hooks::class . '::POST_PREPAREUPDATE')
            : Hooks::PRE_ITEM_UPDATE;
        $PLUGIN_HOOKS[$update_hook]['approvalchain'] = [
            'Ticket' => [Approval::class, 'onTicketPrepareUpdate'],
        ];
        $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['approvalchain'] = [
            'ITILSolution' => [Approval::class, 'onSolutionPreAdd'],
        ];
    });

    // Clean up when a ticket is purged
    $safely('ticket purge', static function () use (&$PLUGIN_HOOKS): void {
        $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['approvalchain'] = [
            'Ticket' => [Approval::class, 'onTicketPurge'],
        ];
    });
}
