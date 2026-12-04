<?php

namespace GlpiPlugin\Approvalchain;

use CommonGLPI;
use Html;
use Profile;
use Session;

/**
 * "Approval Chain" tab on profiles: the plugin's two rights.
 */
class ProfileTab extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return __('Approval Chain', 'approvalchain');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string|array
    {
        if ($item instanceof Profile && $item->getID() > 0 && ($item->fields['interface'] ?? '') === 'central') {
            return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if ($item instanceof Profile) {
            self::showForm($item);
        }
        return true;
    }

    private static function showForm(Profile $profile): void
    {
        if (!Session::haveRight('profile', READ)) {
            return;
        }
        $canedit = Session::haveRight('profile', UPDATE);

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . Profile::getFormURL() . "'>";
        }
        $profile->displayRightsChoiceMatrix([
            [
                'label'  => __('Approval chain definitions', 'approvalchain'),
                'field'  => Chain::$rightname,
                'rights' => [READ => __('Read'), UPDATE => __('Create / update / delete', 'approvalchain')],
            ],
            [
                'label'  => __('Approval chain on tickets', 'approvalchain'),
                'field'  => Approval::$rightname,
                'rights' => [READ => __('See on tickets', 'approvalchain'), UPDATE => __('Start / cancel', 'approvalchain')],
            ],
        ], ['canedit' => $canedit, 'title' => self::getTypeName()]);

        if ($canedit) {
            echo "<div class='text-center'><input type='hidden' name='id' value='" . (int) $profile->getID() . "'>";
            echo "<button type='submit' name='update' class='btn btn-primary'>" . _sx('button', 'Save') . "</button></div>";
            Html::closeForm();
        }
        echo "</div>";
    }
}
