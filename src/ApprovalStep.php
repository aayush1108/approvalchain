<?php

namespace GlpiPlugin\Approvalchain;

use CommonDBTM;

/**
 * A step of a chain that is running on a ticket (snapshot of the definition).
 * Same access rules as Approval (central interface + ticket visibility), which also
 * keeps decision comments away from the REST API / generic search for other users.
 */
class ApprovalStep extends CommonDBTM
{
    public static string $rightname = 'plugin_approvalchain_approval';
    public bool $dohistory        = false;

    public const WAITING  = 1; // not reached yet
    public const PENDING  = 2; // awaiting decision
    public const APPROVED = 3;
    public const REFUSED  = 4;
    public const SKIPPED  = 5; // never reached (chain refused/cancelled)

    public static function getTypeName($nb = 0): string
    {
        return _n('Approval step', 'Approval steps', $nb, 'approvalchain');
    }

    public static function canView(): bool
    {
        return Approval::canView();
    }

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
        $approval = new Approval();
        return $approval->getFromDB((int) ($this->fields['plugin_approvalchain_approvals_id'] ?? 0))
            && $approval->canViewItem();
    }

    public static function badge(int $status): string
    {
        $map = [
            self::WAITING  => ['secondary', __('Waiting', 'approvalchain')],
            self::PENDING  => ['warning',   __('Pending approval', 'approvalchain')],
            self::APPROVED => ['success',   __('Approved', 'approvalchain')],
            self::REFUSED  => ['danger',    __('Refused', 'approvalchain')],
            self::SKIPPED  => ['secondary', __('Skipped', 'approvalchain')],
        ];
        [$color, $label] = $map[$status] ?? ['secondary', '?'];
        return "<span class='badge bg-{$color}-lt'>" . Util::e($label) . "</span>";
    }
}
