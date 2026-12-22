# Changelog

## 1.0.10

- **PO hold (GitLab #27, Odoo 15517, agreed with BEMAS 15/12/2026).** The export holds a contribution (event or membership) instead of sending it to Exact when:
  - its PO status (contribution field `_PO_requested`, label "PO status") is "PO will follow later": "PO volgt later: vul het PO-nummer in en zet de PO status op "PO number provided"";
  - its invoicing status is "PO requested": "PO aangevraagd (facturatiestatus "PO requested"): wacht op het PO-nummer".
  Once the PO number is filled in and the status is changed, the contribution can be sent as usual. Field and options are looked up by name/label; where they don't exist, nothing is held.

## 1.0.9

- **"Sent to Exact" instead of "Invoiced" (GitLab #9, confirmed by BEMAS 14/12/2026).** After a successful send, an event contribution's invoicing status becomes "Sent to Exact". BEMAS sets "Invoiced" (or "Cancellation fee invoiced") by hand once Exact has sent the invoice to the client. When the "Sent to Exact" option doesn't exist, the 1.0.8 behaviour is kept (straight to "Invoiced" / "Cancellation fee invoiced").
- The export refuses contributions on "Sent to Exact" with "Reeds naar Exact gestuurd" (was "Reeds gefactureerd"), so they are not sent twice.

## 1.0.8

- **Invoicing status on the contribution (GitLab #9).** Where the contribution custom field "Invoicing status" (group `bemas_contribution_data`) exists:
  - after a successful send, the contribution's invoicing status becomes "Invoiced" ("Cancellation fee invoiced" when it was "Cancellation fee to be invoiced"); the participant status (Registered/Attended/…) is no longer changed to "Invoiced" (16);
  - the export refuses contributions whose invoicing status is "Invoiced", "Cancellation fee invoiced" or "Sent to Exact" ("Reeds gefactureerd", also without an Exact order number, e.g. manual invoices), "No invoice needed" or "No cancellation fee";
  - a cancelled registration (status Cancelled) can be invoiced when its contribution is "Cancellation fee to be invoiced".
  The field and options are looked up by name/label (IDs differ per environment). Where the field doesn't exist (environment not migrated yet), the previous behaviour is kept: participant status "Invoiced" (16), see next point.
- After an event invoice is sent (previous behaviour, only without the invoicing status field), participants registered by this participant (`registered_by_id`) are only set to "Invoiced" when they were invoiced on this contribution. Participants with **their own contribution** (website orders since org.bemas.websiteapi 2.1.0, e.g. a participant who registers a colleague) keep their status, so their own invoice is not refused with "Status <> ingeschreven of attended". Same filter as the participant count/list fixed in 1.0.7.
- Invoice lines are sent with the catering (CAT-*) lines last. The first line sets the cost center of the whole invoice; after a fee change ("Change selections") the new event line came after the CAT line, so every line got e.g. `CAT-TC` as cost center instead of the event code. Amounts, articles and the other lines are unchanged.

## 1.0.7

Fixes in the event invoice preparation (`InvoiceExact::addOrReplaceLineItems()`, used when the lines are not already split into event + CAT-* lines):

- The catering line added to a single event line was charged for **one day** only, while catering for **all days** was subtracted from the event line, so invoices were too low by catering × (days − 1). The catering line now uses price per day × catering days.
- Participants registered by this participant (`registered_by_id`) who have **their own contribution** (e.g. website orders) are no longer added to this invoice's quantity or participant list. They were invoiced twice: once here and once on their own contribution.
- A contribution that pays for **several participants** (website orders, one fee line per participant) is no longer reshaped by position, which turned the second participant's fee line into the catering line. Without catering, the lines keep their amounts and only get the event code as label; with catering, the contribution is refused with "Meerdere deelnemers op één bijdrage zonder aparte cateringlijnen, manueel nakijken".
- Lines cancelled by a fee change (quantity 0) are no longer reshaped and brought back to life; only active lines are used.
- The "Gratis deelname" and "Deelnameprijs min de cateringkost is negatief" checks now compare with catering × days instead of one day.

## 1.0.6

- Fixed event invoices failing with "artikel ... niet gevonden" when the event's price set has a CAT-* catering option (e.g. added by the catering automation) and the registration was made through a CiviCRM form: the event line kept the price option label (e.g. "Voor werknemers van bedrijven die lid zijn van BEMAS"), which is not an Exact article. When Exact does not know such a label, the event code is now used as article and cost center instead. This only applies to options of the participant's own event price set (regular or discount) on contributions with a CAT-* line; labels that Exact does know are never replaced. Every fallback is written to the CiviCRM log, and dry-run logs which lines would fall back.
- Line items with quantity 0 (kept by CiviCRM when a fee selection is changed after registration) are no longer sent to Exact. They added nothing to the invoice amount, but made the article lookup fail.

## 1.0.5

- New "Catering days" and "Catering rate" (25/65/Exception) custom fields were added to support automated catering line-item pricing; the invoicing fallback now uses catering days (falling back to total event days) instead of always using total event days for catering calculations.
- The catering article code rules (including the TT → CAT-T exception) now live in a single shared helper, also used by the org.bemas.events catering automation.
- Removed the obsolete "invoicestoexact-webhook" page, which led to an error page. The "Versturen facturen naar Exact" menu item pointing to it should be removed by hand from the navigation menu: invoices are sent from the contribution search results via Actions → "Send invoices to Exact".

## 1.0.4

- Added a settings checkbox ("Log outgoing Exact payload to CiviCRM log", under `civicrm/invoicestoexact/settings`) to log the outgoing invoice payload to the CiviCRM log alongside an actual send to Exact, independent of dry-run mode.

## 1.0.3

- Restored an on-screen error notification when sending a contribution to Exact fails (e.g. item or cost centre not found): previously the failure was only recorded silently on the contribution's custom fields, with no visible warning that nothing was sent to Exact.

## 1.0.1

- Label translation was generalized in invoice-note generation: the helper now translates multiple predefined labels by language (including both the training-date label and the participant label), with Dutch as fallback.

## 1.0.0

- Dry-run mode was introduced and hardened for safer testing: activation via variable, no Exact connection during dry runs, clearer output, and minor bug fixes.
- Training dates were added to invoice notes, with improved formatting/fallback behavior and language-aware labels based on contact preferred language (Dutch/English/French, defaulting to Dutch when unset or unsupported).
- Event contribution line-item processing was reworked to prevent overlapping event and catering lines.
- Dev branch metadata was aligned for ongoing development.

