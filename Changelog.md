# Changelog

## 1.0.6

- Fixed event invoices failing with "artikel ... niet gevonden" when the event's price set has a CAT-* catering option (e.g. added by the catering automation) and the registration was made through a CiviCRM form: the event line kept the price option label (e.g. "Voor werknemers van bedrijven die lid zijn van BEMAS"), which is not an Exact article. When Exact does not know such a label, the event code is now used as article and cost center instead. This only applies to options of the participant's own event price set (regular or discount) on contributions with a CAT-* line; labels that Exact does know are never replaced. Every fallback is written to the CiviCRM log, and dry-run logs which lines would fall back.
- Line items with quantity 0 (kept by CiviCRM when a fee selection is changed after registration) are no longer sent to Exact. They added nothing to the invoice amount, but made the article lookup fail.
- Sending an event invoice to Exact no longer sets the participant status to "Invoiced": participants stay Registered/Attended and the Exact order number on the contribution marks them as invoiced (part of the participant/invoicing status clean-up).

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

