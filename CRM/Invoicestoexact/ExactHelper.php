<?php

class CRM_Invoicestoexact_ExactHelper {
  // Local override for dry-run mode, independent from Exact settings extension.
  // Set to TRUE only when you want to force dry-run regardless of the Exact Online extension setting.
  public static $dryRunOverride = FALSE;

  // Setting key for logging the outgoing Exact payload while actually sending invoices
  // (as opposed to dry-run, which logs the payload but does not send anything).
  const LOG_PAYLOAD_SETTING = 'bemas_invoicestoexact_log_payload';

  public static function isDebugDryRunEnabled() {
    $exactOL = new CRM_Exactonline_Utils();
    $isSettingDryRunEnabled = method_exists($exactOL, 'getInvoicePayloadDebugEnabled') && $exactOL->getInvoicePayloadDebugEnabled();
    return self::$dryRunOverride || $isSettingDryRunEnabled;
  }

  public static function isPayloadLoggingEnabled() {
    return (bool) Civi::settings()->get(self::LOG_PAYLOAD_SETTING);
  }

  public static function setPayloadLoggingEnabled($value) {
    Civi::settings()->set(self::LOG_PAYLOAD_SETTING, !empty($value) ? 1 : 0);
  }

  /*
   * contact_code
   * item_code
   * unit_price
   * invoice_description
   * line_notes
   */
  static function sendInvoice(CRM_Queue_TaskContext $ctx, $contributionID) {
    $exactOL = new CRM_Exactonline_Utils();
    $isDebugDryRunEnabled = self::isDebugDryRunEnabled();
    if (!$isDebugDryRunEnabled) {
      $exactOL->exactConnection->connect();
    }

    // get the contribution details
    $contribDetails = CRM_Invoicestoexact_Config::singleton()->getContributionDataCustomGroup('table_name');
    $exactContactID = CRM_Invoicestoexact_Config::singleton()->getContributionExactIDCustomField('column_name');
    $invoiceDescription = CRM_Invoicestoexact_Config::singleton()->getContributionDescriptionCustomField('column_name');
    $poNumber = CRM_Invoicestoexact_Config::singleton()->getContributionPOCustomfield('column_name');
    $comment = CRM_Invoicestoexact_Config::singleton()->getContributionCommentCustomfield('column_name');

    // fields for sync feedback
    $orderNumberCustomFieldId = CRM_Invoicestoexact_Config::singleton()->getExactOrderNumberCustomField('id');
    $sentErrorCustomFieldId = CRM_Invoicestoexact_Config::singleton()->getExactSentErrorCustomField('id');
    $errorMessageCustomFieldId = CRM_Invoicestoexact_Config::singleton()->getExactErrorMessageCustomField('id');

    try {
      $sql = "
        SELECT
          cd.$poNumber po
          , cd.$exactContactID exact_id
          , cd.$comment comment
          , cd.$invoiceDescription description
          , ft.name financial_type
        FROM
          civicrm_contribution c
        INNER JOIN
          $contribDetails cd on cd.entity_id = c.id
        INNER JOIN
          civicrm_financial_type ft on c.financial_type_id = ft.id
        WHERE
          c.id = $contributionID
      ";
      $daoContrib = CRM_Core_DAO::executeQuery($sql);
      if ($daoContrib->fetch()) {
        // create the invoice
        $salesInvoice = new \Picqer\Financials\Exact\SalesInvoice($exactOL->exactConnection);
        if ($isDebugDryRunEnabled) {
          // Offline dry run: keep local payer code in payload without resolving Exact GUID.
          $salesInvoice->InvoiceTo = $daoContrib->exact_id;
          $salesInvoice->OrderedBy = $daoContrib->exact_id;
        }
        else {
          // find the customer
          $customerFinder = new \Picqer\Financials\Exact\Account($exactOL->exactConnection);
          $c = $customerFinder->filter("trim(Code) eq '" . $daoContrib->exact_id . "'");
          if (count($c) !== 1) {
            throw new Exception('klant met exact ID = ' . $daoContrib->exact_id . ' niet gevonden');
          }
          $customer = $c[0];
          $salesInvoice->InvoiceTo = $customer->ID;
          $salesInvoice->OrderedBy = $customer->ID;
        }
        $salesInvoice->Description = $daoContrib->description;
        if ($daoContrib->po) {
          $salesInvoice->YourRef = $daoContrib->po;
        }

        // event code fallback for price option lines (see getEventCodeFallback())
        $eventCodeFallback = self::getEventCodeFallback($contributionID, $daoContrib->financial_type);

        // add the invoice lines: catering (CAT-*) lines last, so the first line,
        // which gives the cost center of the whole invoice, is the event line.
        // Without the ORDER BY the lines came in table order, and after a fee
        // change ("Change selections") the new event line has a higher id than
        // the CAT line, so every line got the catering code as cost center.
        $sql = "
          select * from civicrm_line_item
          where contribution_id = $contributionID
          order by (label like 'CAT-%'), id
        ";
        $daoContribLines = CRM_Core_DAO::executeQuery($sql);
        $salesInvoiceLines = [];
        $line = -1;
        while ($daoContribLines->fetch()) {
          // extra check on unit price in case drinks or food = 0, and skip lines with
          // qty = 0: core keeps lines cancelled by a fee change with qty = 0, and they
          // add nothing to the invoice amount (but would fail the article lookup)
          if ($daoContribLines->unit_price > 0 && (float) $daoContribLines->qty != 0) {
            $line++;

            // the article code sent to Exact (also used as cost center below)
            $itemCode = $daoContribLines->label;
            $canFallBackToEventCode = isset($eventCodeFallback['line_ids'][(int) $daoContribLines->id]);

            // create the invoice line
            $salesInvoiceLine = new \Picqer\Financials\Exact\SalesInvoiceLine($exactOL->exactConnection);
            if ($isDebugDryRunEnabled) {
              // Offline dry run: keep local article code in payload without resolving Exact GUID.
              $salesInvoiceLine->Item = $daoContribLines->label;
              if ($canFallBackToEventCode) {
                Civi::log()->debug('Invoicestoexact dry run, contribution ID ' . $contributionID . ', line item ID ' . $daoContribLines->id
                  . ': if article "' . $daoContribLines->label . '" is not found in Exact, event code "' . $eventCodeFallback['event_code'] . '" will be used instead.');
              }
            }
            else {
              // find the product (article)
              $itemFinder = new \Picqer\Financials\Exact\Item($exactOL->exactConnection);
              $i = $itemFinder->filter("Code eq '" . $daoContribLines->label . "'");
              if (count($i) !== 1 && $canFallBackToEventCode) {
                // Price option label (e.g. "Voor werknemers van bedrijven die lid zijn
                // van BEMAS") on a pre-split event registration: Exact does not know it,
                // so retry with the event code. Labels that Exact does know are never
                // replaced, so nothing changes for invoices that already worked.
                $i = $itemFinder->filter("Code eq '" . $eventCodeFallback['event_code'] . "'");
                if (count($i) !== 1) {
                  throw new Exception('artikel ' . $daoContribLines->label . ' niet gevonden (ook niet als eventcode ' . $eventCodeFallback['event_code'] . ')');
                }
                $itemCode = $eventCodeFallback['event_code'];
                Civi::log()->info('Invoicestoexact: contribution ID ' . $contributionID . ', line item ID ' . $daoContribLines->id
                  . ': article "' . $daoContribLines->label . '" not found in Exact, event code "' . $itemCode . '" used instead.');
              }
              if (count($i) !== 1) {
                throw new Exception('artikel ' . $daoContribLines->label . ' niet gevonden');
              }
              $item = $i[0];
              $salesInvoiceLine->Item = $item->ID;
            }
            $salesInvoiceLine->Quantity = $daoContribLines->qty;
            $salesInvoiceLine->UnitPrice = $daoContribLines->unit_price;

            // add cost center (= same as article code)
            if ($line == 0) {
              if ($daoContrib->financial_type == 'Member Dues') {
                $salesInvoiceLine->CostCenter = 'LIDM' . date('y');
              }
              else {
                $salesInvoiceLine->CostCenter = $itemCode;
              }
            }
            else {
              // take the cost center of the first line
              $salesInvoiceLine->CostCenter = $salesInvoiceLines[0]->CostCenter;
            }

            $salesInvoiceLines[] = $salesInvoiceLine;
          }
        }

        // add comment to the last line
        if ($line >= 0 && $daoContrib->comment) {
          $salesInvoiceLines[0]->Notes = $daoContrib->comment;
        }

        // add the line(s) to the invoice
        $salesInvoice->SalesInvoiceLines = $salesInvoiceLines;

        if ($isDebugDryRunEnabled) {
          $invoicePayload = json_decode($salesInvoice->json(0, TRUE), TRUE);
          Civi::log()->debug('Invoicestoexact payload before insert for contribution ID ' . $contributionID . ': ' . print_r($invoicePayload, TRUE));

          // Also surface the payload on-screen (dry run) for quick inspection,
          // in addition to the CiviCRM log.
          $payloadText = json_encode($invoicePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
          CRM_Core_Session::setStatus(
            '<pre>' . htmlspecialchars((string) $payloadText, ENT_QUOTES) . '</pre>',
            ts('Exact payload (dry run) - contribution %1', [1 => $contributionID]),
            'info',
            ['expires' => 0]
          );

          // Dry run mode: log payload but do not send anything to Exact.
          self::saveContributionCustomData($sentErrorCustomFieldId, 0, $contributionID);
          self::saveContributionCustomData($errorMessageCustomFieldId, 'Dry run actief: payload gelogd, factuur niet doorgestuurd naar Exact.', $contributionID);

          return TRUE;
        }

        if (self::isPayloadLoggingEnabled()) {
          // Log the outgoing payload alongside the actual send (not instead of it, like dry run does).
          $invoicePayload = json_decode($salesInvoice->json(0, TRUE), TRUE);
          Civi::log()->debug('Invoicestoexact outgoing payload for contribution ID ' . $contributionID . ': ' . print_r($invoicePayload, TRUE));
        }

        // send to Exact!
        $s = $salesInvoice->insert();

        // save the order number
        self::saveContributionCustomData($orderNumberCustomFieldId, $s['OrderNumber'], $contributionID);
        self::saveContributionCustomData($sentErrorCustomFieldId, 0, $contributionID);
        self::saveContributionCustomData($errorMessageCustomFieldId, '', $contributionID);

        if ($daoContrib->financial_type == 'Member Dues') {
          // update membership status
          self::updateMembershipToCurrent($contributionID);
        }
        elseif ($daoContrib->financial_type == 'Event Fee') {
          // mark the contribution as "Sent to Exact" (or, before the #9 migration, the participant as invoiced)
          self::markEventContributionSentToExact($contributionID);
        }
      }
      else {
        throw new Exception("Kan bijdrage met id = $contributionID niet vinden", -999);
      }
    }
    catch (Exception $e) {
      if ($e->getCode() != -999) {
        // store the error msg in the contrib
        self::saveContributionCustomData($sentErrorCustomFieldId, 1, $contributionID);
        self::saveContributionCustomData($errorMessageCustomFieldId, $e->getMessage(), $contributionID);
      }

      // Surface the failure on-screen. Queued tasks run via AJAX with no per-item
      // page reload, but CiviCRM accumulates session statuses and shows them all
      // on the page the queue runner redirects to once the batch finishes - so
      // this is visible even though errorMode is ERROR_CONTINUE (queue keeps going).
      CRM_Core_Session::setStatus(
        htmlspecialchars((string) $e->getMessage(), ENT_QUOTES),
        ts('Exact fout - bijdrage %1', [1 => $contributionID]),
        'error',
        ['expires' => 0]
      );

      return FALSE;
    }

    return TRUE;
  }

  static function saveContributionCustomData($customFieldId, $value, $contributionId) {
    civicrm_api3('CustomValue', 'create', [
      'entity_id' => $contributionId,
      'entity_table' => 'civicrm_contribution',
      'custom_' . $customFieldId => $value,
    ]);
  }

  static function updateMembershipToCurrent($contributionId) {
    // first get membership id, will be false if not a membership
    $membership = self::getMembershipForContribution($contributionId);
    if ($membership) {
      try {
        $membership['status_id'] = CRM_Invoicestoexact_Config::singleton()->getCurrentMembershipStatusId();
        civicrm_api3('Membership', 'create', $membership);
      }
      catch (CiviCRM_API3_Exception $ex) {
        CRM_Core_Error::debug_log_message(ts('Could not set membership with id ' . $membership['id']
          . ' to current with API Membershio ceate in ' . __METHOD__ . '(extension org.bemas.invoicestoexact)'));
      }
    }
  }

  /**
   * After a successful send of an event invoice.
   *
   * Since the participant/invoicing status split (GitLab #9) the contribution's
   * "Invoicing status" becomes "Sent to Exact": the sales invoice exists in
   * Exact, but it is still a draft until BEMAS processes it there. The move to
   * "Invoiced" ("Cancellation fee invoiced" for a cancelled registration) happens
   * later. The participation status (Registered/Attended/Cancelled…) is left alone.
   *
   * Fallbacks:
   * - "Sent to Exact" option missing: 1.0.8 behaviour, straight to "Invoiced"
   *   ("Cancellation fee invoiced" when it was "Cancellation fee to be invoiced");
   * - invoicing status field missing (environment not migrated): participant
   *   status "Invoiced" (16), as before GitLab #9.
   *
   * @param int $contributionId
   */
  static function markEventContributionSentToExact($contributionId) {
    if (CRM_Invoicestoexact_InvoicingStatus::isAvailable()) {
      if (CRM_Invoicestoexact_InvoicingStatus::set($contributionId, CRM_Invoicestoexact_InvoicingStatus::SENT_TO_EXACT)) {
        return;
      }

      // no "Sent to Exact" option: mark as invoiced right away
      $current = CRM_Invoicestoexact_InvoicingStatus::get($contributionId);
      $new = $current === CRM_Invoicestoexact_InvoicingStatus::CANCELLATION_FEE_TO_BE_INVOICED
        ? CRM_Invoicestoexact_InvoicingStatus::CANCELLATION_FEE_INVOICED
        : CRM_Invoicestoexact_InvoicingStatus::INVOICED;
      if (!CRM_Invoicestoexact_InvoicingStatus::set($contributionId, $new)) {
        // option missing (e.g. cancellation fee options not created): never lose the "invoiced" marker
        CRM_Invoicestoexact_InvoicingStatus::set($contributionId, CRM_Invoicestoexact_InvoicingStatus::INVOICED);
      }
      return;
    }

    self::updateParticipantToInvoiced($contributionId);
  }

  /**
   * Old behaviour (before GitLab #9): participant status "Invoiced" (16).
   * Only used when the contribution invoicing status field doesn't exist.
   *
   * @param int $contributionId
   */
  static function updateParticipantToInvoiced($contributionId) {
    // first get membership id, will be false if not a membership
    $participant = self::getParticipantForContribution($contributionId);
    if ($participant) {
      try {
        // api gives error about role_id?!?, so we do it via SQL
        $sql = 'update civicrm_participant set status_id = %1 where id = %2';
        $sqlParams = [
          1 => [CRM_Invoicestoexact_Config::singleton()->getInvoicedParticipantStatusId(), 'Integer'],
          2 => [$participant['id'], 'Integer'],
        ];
        CRM_Core_DAO::executeQuery($sql, $sqlParams);

        // update the related participants that were invoiced on this contribution;
        // participants registered by this one who have their own contribution
        // (e.g. website orders since websiteapi 2.1.0) are invoiced on that one,
        // and setting them to Invoiced here would make the export refuse it
        // ("Status <> ingeschreven of attended") - same filter as
        // InvoiceExact::getLinkedParticipantCount()
        $sql = '
          update civicrm_participant p
          set p.status_id = %1
          where p.registered_by_id = %2
          and p.status_id in (1, 2)
          and not exists (
            select 1 from civicrm_participant_payment pp
            where pp.participant_id = p.id and pp.contribution_id <> %3
          )
        ';
        $sqlParams = [
          1 => [CRM_Invoicestoexact_Config::singleton()->getInvoicedParticipantStatusId(), 'Integer'],
          2 => [$participant['id'], 'Integer'],
          3 => [$contributionId, 'Integer'],
        ];
        CRM_Core_DAO::executeQuery($sql, $sqlParams);
      }
      catch (CiviCRM_API3_Exception $ex) {
        CRM_Core_Error::debug_log_message(ts('Could not set participant with id ' . $participant['id']
          . ' to ' . $participant['status_id'] . ' with API Participant create in ' . __METHOD__ . '(extension org.bemas.invoicestoexact): ' . $ex->getMessage()));
      }
    }
  }

  /**
   * Method to get membership with contribution id
   *
   * @param $contributionId
   * @return array|bool
   */
  static function getMembershipForContribution($contributionId) {
    try {
      $membershipId = civicrm_api3('MembershipPayment', 'getvalue', [
        'contribution_id' => $contributionId,
        'return' => 'membership_id'
      ]);
      return civicrm_api3('Membership', 'getsingle', ['id' => $membershipId]);
    }
    catch (CiviCRM_API3_Exception $ex) {
      return FALSE;
    }
  }

  static function getParticipantForContribution($contributionId) {
    try {
      $participantId = civicrm_api3('ParticipantPayment', 'getvalue', [
        'contribution_id' => $contributionId,
        'return' => 'participant_id'
      ]);
      return civicrm_api3('Participant', 'getsingle', ['id' => $participantId]);
    }
    catch (CiviCRM_API3_Exception $ex) {
      return FALSE;
    }
  }

  /**
   * Event code fallback for the article lookup of a pre-split event registration.
   *
   * Registrations through a CiviCRM form on an event whose price set has a CAT-*
   * option (e.g. added by the catering automation) keep the price option label on
   * the event line (e.g. "Voor werknemers van bedrijven die lid zijn van BEMAS"),
   * which is not an Exact article. sendInvoice() then retries with the event code,
   * but only for the line items returned here:
   * - financial type Event Fee, and the contribution has a CAT-* line (unit_price > 0),
   *   i.e. the same contributions the invoicing form leaves as they are,
   * - not a CAT-* line itself,
   * - an option of a price set of the participant's event (regular or discount),
   *   so lines of other products/events in the same order are never touched.
   * The participant is chosen as in the invoicing form (highest participant ID).
   *
   * @param int $contributionID
   * @param string $financialType
   *
   * @return array
   *   ['event_code' => string, 'line_ids' => [line item ID => TRUE]], empty when not applicable.
   */
  static function getEventCodeFallback($contributionID, $financialType) {
    $none = ['event_code' => '', 'line_ids' => []];
    if ($financialType !== 'Event Fee') {
      return $none;
    }

    try {
      $hasCateringLine = CRM_Core_DAO::singleValueQuery("
        SELECT COUNT(*) FROM civicrm_line_item
        WHERE contribution_id = %1 AND label LIKE 'CAT-%' AND unit_price > 0
      ", [1 => [(int) $contributionID, 'Integer']]);
      if (!$hasCateringLine) {
        return $none;
      }

      $participant = CRM_Core_DAO::executeQuery("
        SELECT p.event_id, e.title event_title
        FROM civicrm_participant_payment pp
        INNER JOIN civicrm_participant p ON p.id = pp.participant_id
        INNER JOIN civicrm_event e ON e.id = p.event_id
        WHERE pp.contribution_id = %1
        ORDER BY p.id DESC
        LIMIT 1
      ", [1 => [(int) $contributionID, 'Integer']]);
      if (!$participant->fetch()) {
        return $none;
      }

      // same rule as the invoicing form: the code is the part of the title before " - "
      $titleParts = explode(' - ', (string) $participant->event_title);
      $eventCode = trim($titleParts[0]);
      if (count($titleParts) < 2 || $eventCode === '') {
        return $none;
      }

      $lines = CRM_Core_DAO::executeQuery("
        SELECT li.id
        FROM civicrm_line_item li
        INNER JOIN civicrm_price_field pf ON pf.id = li.price_field_id
        WHERE li.contribution_id = %1
          AND li.label NOT LIKE 'CAT-%'
          AND (
            pf.price_set_id IN (
              SELECT pse.price_set_id FROM civicrm_price_set_entity pse
              WHERE pse.entity_table = 'civicrm_event' AND pse.entity_id = %2
            )
            OR pf.price_set_id IN (
              SELECT d.price_set_id FROM civicrm_discount d
              WHERE d.entity_table = 'civicrm_event' AND d.entity_id = %2
            )
          )
      ", [
        1 => [(int) $contributionID, 'Integer'],
        2 => [(int) $participant->event_id, 'Integer'],
      ]);
      $lineIds = [];
      while ($lines->fetch()) {
        $lineIds[(int) $lines->id] = TRUE;
      }

      return $lineIds ? ['event_code' => $eventCode, 'line_ids' => $lineIds] : $none;
    }
    catch (Exception $e) {
      // never block an invoice because of the fallback: behave as before
      Civi::log()->warning('Invoicestoexact: could not determine event code fallback for contribution ID ' . $contributionID . ': ' . $e->getMessage());
      return $none;
    }
  }

  /**
   * Build the "CAT-<letters>" catering code from an event code (the part of
   * an event's title before " - "). This is the single source of truth for
   * the BEMAS catering-code naming convention: TC/OT (two letters) or
   * T/A/E (one letter) prefixes, with TT mapped to CAT-T - both CRM_Invoicestoexact_Form_Task_InvoiceExact::
   * getExactEventAndCateringCodes() (invoicing) and org.bemas.events'
   * catering automation (CRM_Events_BemasCatering, via org.bemas.events'
   * dependency on this extension) call this instead of each keeping their
   * own copy of the whitelist.
   *
   * @param string $eventCode
   * @return string
   *   Empty string when the code doesn't match a known prefix - callers
   *   must treat that as "not a recognised event code", not guess.
   */
  static function buildCateringCode($eventCode) {
    $firstTwoLetters = substr($eventCode, 0, 2);
    $firstLetter = substr($eventCode, 0, 1);

    if ($firstTwoLetters === 'TT') {
      return 'CAT-T'; // exception Emilie dd. 18 September 2026
    }
    if (in_array($firstTwoLetters, ['TC', 'OT'], TRUE)) {
      return 'CAT-' . $firstTwoLetters;
    }
    if (in_array($firstLetter, ['T', 'A', 'E'], TRUE)) {
      return 'CAT-' . $firstLetter;
    }
    return '';
  }

}
