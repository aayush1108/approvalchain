<?php

namespace GlpiPlugin\Approvalchain;

use Html;
use Notification;
use NotificationTarget;
use User;

/**
 * Notification target for the "approval_required" event, raised on an ApprovalStep
 * when a step becomes active. Recipients: the step's approver user / group members,
 * plus anything an administrator adds in Setup > Notifications.
 */
class NotificationTargetApprovalStep extends NotificationTarget
{
    /** Custom target id (core ids are < 100). */
    public const APPROVER = 1000;

    public function getEvents()
    {
        return ['approval_required' => __('Approval required', 'approvalchain')];
    }

    public function getEventsToSendImmediately(): array
    {
        return ['approval_required'];
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::APPROVER, __('Step approver(s)', 'approvalchain'));
    }

    public function addSpecificTargets($data, $options)
    {
        if ((int) $data['type'] !== Notification::USER_TYPE || (int) $data['items_id'] !== self::APPROVER) {
            return;
        }
        $uid = (int) ($this->obj->fields['users_id'] ?? 0);
        $gid = (int) ($this->obj->fields['groups_id'] ?? 0);

        if ($uid > 0) {
            $user = new User();
            if ($user->getFromDB($uid)) {
                $this->addToRecipientsList(['language' => $user->fields['language'], 'users_id' => $uid]);
            }
        }
        if ($gid > 0) {
            $this->addForGroup(0, $gid);
        }
    }

    public function addDataForTemplate($event, $options = [])
    {
        $step     = $this->obj;
        $approval = new Approval();
        $ticket   = new \Ticket();
        $approval->getFromDB((int) $step->fields['plugin_approvalchain_approvals_id']);
        $ticket->getFromDB((int) ($approval->fields['tickets_id'] ?? 0));

        $this->data['##approval.action##']           = $this->getAllEvents()[$event] ?? $event;
        $this->data['##approval.ticket.id##']        = (int) $ticket->getID();
        $this->data['##approval.ticket.title##']     = $ticket->fields['name'] ?? '';
        $this->data['##approval.chain.name##']       = $approval->fields['name'] ?? '';
        $this->data['##approval.step.position##']    = (int) $step->fields['position'];
        $this->data['##approval.step.name##']        = $step->fields['name'] ?? '';
        $this->data['##approval.step.description##'] = $step->fields['comment'] ?? '';
        $this->data['##approval.url##']              = $this->getUrlBase() . Approval::PENDING_PATH;

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public function getTags()
    {
        $tags = [
            'approval.action'           => __('Event', 'approvalchain'),
            'approval.ticket.id'        => __('Ticket ID', 'approvalchain'),
            'approval.ticket.title'     => __('Ticket title', 'approvalchain'),
            'approval.chain.name'       => __('Approval chain', 'approvalchain'),
            'approval.step.position'    => __('Step number', 'approvalchain'),
            'approval.step.name'        => __('Step', 'approvalchain'),
            'approval.step.description' => __('Step description', 'approvalchain'),
            'approval.url'              => __('Link to my pending approvals', 'approvalchain'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        asort($this->tag_descriptions);
    }
}
