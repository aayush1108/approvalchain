# Approval Chain for GLPI 11

Sequential, multi-step approvals on tickets. Step N+1 opens only after step N is approved; a refusal stops the chain.
Licence: GPL-2.0-or-later (see `LICENSE`). Requires GLPI 11.0.x and PHP 8.2+.

| GLPI | Status |
|---|---|
| 11.0.0 - 11.0.8 | works; solving/closing is guarded with `pre_item_update` (blocks manual status changes and solutions, **not** a status set by a business rule) |
| 11.0.9 and later | full guard via `post_prepareupdate` (business rules caught too) |

## Install / upgrade
(Upgrading: after replacing the folder GLPI shows the plugin as *To update*: click **Update**, then **Activate**. 1.3.0 adds the `forms_forms_id` column automatically; existing chains keep working unchanged.)

1. Copy this folder to `<glpi>/plugins/approvalchain` (the folder name must be exactly `approvalchain`).
2. `php bin/console plugin:install approvalchain` then `php bin/console plugin:activate approvalchain`
   (or Setup > Plugins). Upgrading from 1.0.0: replace the folder and click *Update* - the installer is
   migration-based and idempotent (adds the cancel-audit columns, indexes, rights, settings, notification).
3. Set your name in `setup.php` (`author`).

## Use
1. **Tools > Approval chains > +** create a chain; optionally pick a trigger ITIL category (empty = any) and a
   **trigger form** (service catalog item, see below). Leave *Child entities* = Yes if tickets live in sub-entities.
2. **Steps** tab: add steps in order (e.g. Validate student record -> Validate device status -> Department
   approval -> Deposit/fees check -> Final IT release). One approver per step: a user, or a group (any member decides).
3. Set **Active = Yes** (needs >= 1 step and an approver on every step). An inactive example chain is seeded.
4. A new ticket matching entity + category starts the chain automatically. A chain can also be started by hand from
   the ticket's **Approval chain** tab (same entity rules apply; not on solved/closed tickets).
5. Approvers decide on the ticket tab, or on **My pending approvals** (inbox icon in the menu / link in the e-mail).

## Several chains for the same category (service catalog)
A chain is chosen from the ticket's **entity, category and the catalog form that created it**. To give catalog items that
share one category their own approval process, create one chain per item and set its **Trigger form**:

| Chain | Category | Trigger form | Starts for |
|---|---|---|---|
| A | Hardware / Laptop | *Laptop request* | tickets created by that form |
| B | Hardware / Laptop | *Software request* | tickets created by that form |
| G | Hardware / Laptop | *(none)* | everything else in the category (fallback) |

Rules: a chain tied to the ticket's form beats a generic one; then a specific category beats "any category"; a chain tied to a
form never starts for tickets created another way (typed by hand, e-mail, API...), those get the generic chain, or can be
started by hand from the ticket tab (any available chain can be picked there).
Notes: GLPI links a form to its ticket just *after* creating the ticket, so for form tickets the choice is made at that
moment (a safety net starts the generic chain at the end of the request if no link ever appears). Category matching is exact:
a chain on a parent category does not cover its sub-categories.

## Rights (Administration > Profiles > *Approval Chain* tab)
| Right | READ | UPDATE |
|---|---|---|
| Approval chain definitions | view chains | create / edit / delete chains |
| Approval chain on tickets | see the tab on tickets | start / cancel a chain |

On install, profiles that can update the core configuration get everything; profiles that can update tickets get
"see on tickets". Self-service users never see chains: tab, REST API and search are blocked for the helpdesk interface.

## Settings (Setup > Plugins > Approval Chain, or the menu cog)
- Keep chain followups private (default **yes**: hidden from self-service requesters)
- Block solving/closing while a chain is running (default **yes**; also catches business rules, via `post_prepareupdate`)
- Allow a requester to approve their own request (default **no**)
- Show "My pending approvals" in the self-service menu (default **no**)

## Behaviour notes
- A running chain is a **snapshot**; editing the definition later does not change tickets in flight, **including its approvers**.
  To fix a ticket already running: users with *Start / cancel* use **Change approver** on the step (only for steps not yet decided;
  audited with a followup; the new approver is notified), or cancel the chain and start it again.
- If you cannot decide a pending step, the ticket tab / pending page now says why (not the assigned approver, or you raised
  the request yourself and self-approval is off) instead of just hiding the buttons.
- Cancelling needs the *Start / cancel* right and a reason, records who/when, and writes a followup.
- Notification: event `approval_required` through GLPI's notification framework (template, notification and
  "Step approver(s)" recipient are created on install; edit them under Setup > Notifications). Sent immediately
  when mail notifications are enabled.
- Diagnostics: every ticket creation logs the matching chain to `files/_log/approvalchain.log`.
- Self-approval check looks at *requester actors* only (a technician who merely created the ticket is not blocked);
  requester **groups** are not considered.

## Troubleshooting
- **Plugin switches itself off right after activation**: GLPI deactivates any plugin whose init function throws.
  Look in `files/_log/php-errors.log` for `Error while loading plugin approvalchain: ...`. (v1.1.0 did this on GLPI < 11.0.9
  because it referenced `Hooks::POST_PREPAREUPDATE`; fixed in 1.1.1, and each hook registration is now isolated and logged
  to `files/_log/approvalchain.log` instead.)
- **A ticket got no approval**: `files/_log/approvalchain.log` says which chain matched (or none) for every created ticket;
  usual causes are an inactive chain, another entity (tick *Child entities*), or a different category.

## Verification
Run **end-to-end on fresh installs of GLPI 11.0.0, 11.0.6 and 11.0.11 (+ MariaDB); the 61-check smoke test passes on all three (UI test on 11.0.6 and 11.0.11)**:
`tests/smoke.php` (61 checks, including 3 real catalog forms sharing one category: auto-start, sequencing, race-safe decisions, private followups, queued e-mail to the
right recipient, solve/solution blocking, cancel audit, change approver, block-reason messages, per-form chain selection, self-approval, self-service gating, entity check, XSS) and
`tests/ui_smoke.php` (every screen renders, profile tab, menu), plus install -> uninstall -> reinstall -> re-run
installer, and saving the rights matrix through core `Profile::update`. Run them only on a throwaway test instance.
**Not covered:** real browser/HTTP posting through the front controllers (CSRF round trip), actual SMTP delivery,
and other GLPI versions than 11.0.11.

## Known limits / next ideas
Legacy PHP-rendered forms (output escaped by one helper) rather than Twig; no conditional/parallel steps,
escalation, substitutes or requester's-supervisor approver; translations: `locales/approvalchain.pot` only.
