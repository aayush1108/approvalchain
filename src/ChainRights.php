<?php

namespace GlpiPlugin\Approvalchain;

use Session;

/**
 * Chain definitions are governed by the dedicated profile right
 * "plugin_approvalchain_chain": READ to view, UPDATE to create/edit/delete.
 */
trait ChainRights
{
    public static function canView(): bool
    {
        return (bool) Session::haveRight(Chain::$rightname, READ);
    }

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(Chain::$rightname, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return (bool) Session::haveRight(Chain::$rightname, UPDATE);
    }

    public static function canDelete(): bool
    {
        return (bool) Session::haveRight(Chain::$rightname, UPDATE);
    }

    public static function canPurge(): bool
    {
        return (bool) Session::haveRight(Chain::$rightname, UPDATE);
    }
}
