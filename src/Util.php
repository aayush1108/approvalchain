<?php

namespace GlpiPlugin\Approvalchain;

use Dropdown;
use User;

final class Util
{
    /** Escape for HTML text/attributes. */
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Escape for a JS string literal (safe inside an HTML attribute). */
    public static function js(mixed $value): string
    {
        if (function_exists('jsescape')) {
            return jsescape($value);
        }
        return trim(json_encode((string) $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), '"');
    }

    /** HTML-safe label for an approver (user or group). */
    public static function approver(int $users_id, int $groups_id): string
    {
        if ($users_id > 0) {
            return self::e(User::getFriendlyNameById($users_id));
        }
        if ($groups_id > 0) {
            return self::e(sprintf(
                __('Group: %s', 'approvalchain'),
                Dropdown::getDropdownName('glpi_groups', $groups_id)
            ));
        }
        return '<span class="text-danger">' . self::e(__('Not assigned', 'approvalchain')) . '</span>';
    }

    /** Plain-text approver label (for followups). */
    public static function approverText(int $users_id, int $groups_id): string
    {
        return html_entity_decode(strip_tags(self::approver($users_id, $groups_id)), ENT_QUOTES, 'UTF-8');
    }
}
