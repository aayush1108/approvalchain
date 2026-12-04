<?php

namespace GlpiPlugin\Approvalchain;

use Config;
use Dropdown;
use Html;
use Session;

/**
 * Plugin settings, stored with Config::setConfigurationValues('plugin:approvalchain').
 */
final class Settings
{
    public const CONTEXT = 'plugin:approvalchain';

    public const DEFAULTS = [
        'followups_private'   => 1, // chain followups hidden from self-service users
        'block_solve'         => 1, // refuse solving/closing while a chain is running
        'allow_self_approval' => 0, // may a requester approve their own request?
        'helpdesk_menu_entry' => 0, // "My approvals" entry in the self-service menu
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            try {
                $stored = Config::getConfigurationValues(self::CONTEXT);
            } catch (\Throwable) {
                $stored = [];
            }
            self::$cache = array_merge(self::DEFAULTS, $stored);
        }
        return self::$cache;
    }

    public static function bool(string $key): bool
    {
        return (bool) (self::all()[$key] ?? false);
    }

    public static function save(array $input): void
    {
        $values = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            if (isset($input[$key])) {
                $values[$key] = (int) (bool) $input[$key];
            }
        }
        Config::setConfigurationValues(self::CONTEXT, $values);
        self::$cache = null;
    }

    public static function showForm(): void
    {
        $labels = [
            'followups_private'   => __('Keep chain followups private (hidden from self-service users)', 'approvalchain'),
            'block_solve'         => __('Block solving/closing a ticket while its chain is in progress', 'approvalchain'),
            'allow_self_approval' => __('Allow a requester to approve their own request', 'approvalchain'),
            'helpdesk_menu_entry' => __('Show "My pending approvals" in the self-service menu', 'approvalchain'),
        ];
        $all = self::all();

        echo "<div class='container-xl'><form method='post' action='/plugins/approvalchain/front/config.php' class='card'>";
        echo "<div class='card-header'><div class='card-title'>" . __('Approval Chain settings', 'approvalchain') . "</div></div>";
        echo "<div class='card-body'>";
        foreach ($labels as $key => $label) {
            echo "<div class='mb-3 row'><label class='col-sm-8 col-form-label'>" . Util::e($label) . "</label><div class='col-sm-4'>";
            Dropdown::showYesNo($key, (int) $all[$key]);
            echo "</div></div>";
        }
        echo "</div><div class='card-footer'><button type='submit' name='update' class='btn btn-primary'>" . _sx('button', 'Save') . "</button></div>";
        Html::closeForm();
        echo "</div>";
    }
}
