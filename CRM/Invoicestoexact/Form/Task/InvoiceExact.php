<?php
/**
 * Class to process contribution search task Send Invoices to Exact
 *
 * @author Erik Hommel <hommel@ee-atwork>
 * @date 21 Dec 2017
 * @license AGPL-3.0
 */

class CRM_Invoicestoexact_Form_Task_InvoiceExact extends CRM_Contribute_Form_Task {
  private $_data = [];
  private $_correctElements = [];
  private $_errorElements = [];

  private $_orgExactIdColumn = '';
  private $_orderNumberColumn = '';
  private $_orgDetTableName = '';
  private $_partDetTableName = '';
  private $_partExactIdColumn = '';
  private $_partPOColumn = '';
  private $_eventDetTableName = '';
  private $_eventFoodCostColumn = '';
  private $_eventNumDaysColumn = '';
  private $_eventCateringDaysColumn = '';
  private $_contDataTableName = '';
  private $_invoiceOptionGroupId = '';
  private $_trainingDateEventFields = [
    'Activiteit_status.Datum_dag_1',
    'Activiteit_status.Datum_dag_2',
    'Activiteit_status.Datum_dag_3',
    'Activiteit_status.Datum_dag_4',
    'Activiteit_status.Datum_dag_5',
    'Activiteit_status.Datum_dag_6',
  ];

  public function __construct() {
    // get custom fields
    $this->_orgExactIdColumn = CRM_Invoicestoexact_Config::singleton()->getPopsyIdCustomField('column_name');
    $this->_orderNumberColumn = CRM_Invoicestoexact_Config::singleton()->getExactOrderNumberCustomField('column_name');
    $this->_orgDetTableName = CRM_Invoicestoexact_Config::singleton()->getOrganizationDetailsCustomGroup('table_name');
    $this->_contDataTableName = CRM_Invoicestoexact_Config::singleton()->getContributionDataCustomGroup('table_name');
    $this->_invoiceOptionGroupId = CRM_Invoicestoexact_Config::singleton()->getItemsExactOptionGroup('id');
    $this->_partDetTableName = CRM_Invoicestoexact_Config::singleton()->getParticipantDetailsCustomGroup('table_name');
    $this->_partExactIdColumn = CRM_Invoicestoexact_Config::singleton()->getParticipantExactIdCustomField('column_name');
    $this->_partPOColumn = CRM_Invoicestoexact_Config::singleton()->getParticipantPOCustomField('column_name');
    $this->_eventDetTableName = CRM_Invoicestoexact_Config::singleton()->getEventDetailsCustomGroup('table_name');
    $this->_eventFoodCostColumn = CRM_Invoicestoexact_Config::singleton()->getEventFoodCostCustomField('column_name');
    $this->_eventNumDaysColumn = CRM_Invoicestoexact_Config::singleton()->getEventNumDaysCustomField('column_name');
    $this->_eventCateringDaysColumn = CRM_Invoicestoexact_Config::singleton()->getEventCateringDaysCustomField('column_name');
    parent::__construct();
  }

  /**
   * Method to build the form
   */
  public function buildQuickForm() {
    // preprocess all selected contributions and store in this->_correctElements and _errorElements
    $this->buildData();

    $this->assign('correctElements', $this->_correctElements);
    $this->assign('errorElements', $this->_errorElements);

    $this->addButtons([
      ['type' => 'next', 'name' => ts('Confirm'), 'isDefault' => TRUE],
      ['type' => 'cancel', 'name' => ts('Cancel')]
    ]);
  }

  /**
   * Method to build the form element for a correct contribution
   *
   * @param $contributionId
   */
  private function buildCorrectElement($contributionId) {
    $contactElement = 'contact_' . $contributionId;
    $dataElement = 'data_' . $contributionId;
    $this->_correctElements[$contributionId] = [
      'contact' => $contactElement,
      'data' => $dataElement,
    ];
    $this->add('text', $contactElement);
    $this->add('text', $dataElement);
  }

  /**
   * Method to set default values
   *
   * @return array|NULL
   */
  public function setDefaultValues() {
    $defaults = [];
    foreach ($this->_correctElements as $correctId => $correct) {
      $defaults[$correct['contact']] = $this->_data[$correctId]['display_name'];
      $defaults[$correct['data']] = 'Contact code: ' . $this->_data[$correctId]['contact_code'] . ', item code: ' .
        $this->_data[$correctId]['item_code'] . ' met bedrag ' . CRM_Utils_Money::format($this->_data[$correctId]['unit_price']);
    }
    foreach ($this->_errorElements as $errorId => $error) {
      if ($this->_data[$errorId]['entity_table'] == 'civicrm_membership') {
        $entityLine = 'Lidmaatschap';
      }
      else if ($this->_data[$errorId]['entity_table'] == 'civicrm_participant') {
        $entityLine = '- deelname BEMAS evenement';
      }
      else {
        $entityLine = '';
      }
      $defaults[$error['contact']] = $this->_data[$errorId]['display_name'] . ' ' . $entityLine;
      $defaults[$error['message']] = $this->_data[$errorId]['error_message'];
    }
    return $defaults;
  }

  /**
   * Method to build the form element for an error contribution
   *
   * @param $contributionId
   */
  private function buildErrorElement($contributionId) {
    $contactElement = 'contact_' . $contributionId;
    $messageElement = 'message_' . $contributionId;
    $this->_errorElements[$contributionId] = [
      'contact' => $contactElement,
      'message' => $messageElement,
    ];
    $this->add('text', $contactElement);
    $this->add('text', $messageElement);
  }

  /**
   * Method to build the relevant data for all potential invoices
   */
  private function buildData() {
    $canInvoiceBeSent = FALSE;

    if (count($this->_contributionIds) > 0) {
      // get all selected contributions
      $sql = "
        SELECT
          c.id contribution_id
          , ft.name financial_type
        FROM
          civicrm_contribution c
        INNER JOIN
          civicrm_financial_type ft on c.financial_type_id = ft.id
        WHERE
          c.id IN (" . implode(', ', $this->_contributionIds) . ')';
      $dao = CRM_Core_DAO::executeQuery($sql);
      while ($dao->fetch()) {
        // process the contribution based on its financial type
        if ($dao->financial_type == 'Member Dues') {
          $canInvoiceBeSent = $this->buildDataMembership($dao->contribution_id);
        }
        elseif ($dao->financial_type == 'Event Fee') {
          $canInvoiceBeSent = $this->buildDataParticipant($dao->contribution_id);
        }
        else {
          $this->_data[$dao->contribution_id]['error_message'] = 'Het financieel type van de bijdrage (' . $dao->financial_type . ') wordt nog niet ondersteund.';
          $canInvoiceBeSent = FALSE;
        }

        // store the contrib in the "Correct" or "Error" array
        if ($canInvoiceBeSent) {
          // OK, the contrib is complete
          $this->buildCorrectElement($dao->contribution_id);
        }
        else {
          // Nope, the contrib is not ready for invoicing
          $this->buildErrorElement($dao->contribution_id);
          if (($key = array_search($dao->contribution_id, $this->_contributionIds)) !== FALSE) {
            unset($this->_contributionIds[$key]);
          }
        }
      }
    }
  }

  private function buildDataParticipant($contributionID) {
    $retval = TRUE;

    // get the contribution and the participant-related data
    // 2022-11-16: the order by pid desc is an ugly hack because sometimes the join returns 2 records!
    $sql = "
      SELECT
        c.id contribution_id
        , contact_a.id contact_id
        , contact_a.preferred_language contact_preferred_language
        , concat(contact_a.first_name, ' ', contact_a.last_name) participant_name
        , empl.id employer_id
        , empl.organization_name employer_name
        , empl_det.{$this->_orgExactIdColumn} employer_exact_id
        , part_det.{$this->_partExactIdColumn} participant_exact_id
        , part_det.{$this->_partPOColumn} participant_po_number
        , c_det.{$this->_orderNumberColumn} order_number
        , e.title event_title
        , e.id event_id
        , e.start_date event_start_date
        , p.id participant_id
        , p.fee_amount event_all_in_price
        , p.role_id
        , p.status_id
        , ifnull(e_det.{$this->_eventFoodCostColumn}, 0) event_food_price
        , ifnull(e_det.{$this->_eventCateringDaysColumn}, ifnull(e_det.{$this->_eventNumDaysColumn}, 1)) event_num_days
      FROM
        civicrm_contribution c
      INNER JOIN
        civicrm_contact contact_a on contact_a.id = c.contact_id
      INNER JOIN
        civicrm_participant_payment pp on pp.contribution_id = c.id
      INNER JOIN
        civicrm_participant p on p.id = pp.participant_id
      LEFT OUTER JOIN
        civicrm_contact empl on empl.id = contact_a.employer_id
      LEFT OUTER JOIN
        {$this->_orgDetTableName} empl_det ON empl.id = empl_det.entity_id
      LEFT OUTER JOIN
        {$this->_partDetTableName} part_det ON p.id = part_det.entity_id
      LEFT OUTER JOIN
        civicrm_event e on e.id = p.event_id
      LEFT OUTER JOIN
        {$this->_eventDetTableName} e_det ON e.id = e_det.entity_id
      LEFT OUTER JOIN
        {$this->_contDataTableName} c_det ON c.id = c_det.entity_id
      WHERE
        c.id = $contributionID
      ORDER BY
        p.id DESC
    ";

    try {
      $dao = CRM_Core_DAO::executeQuery($sql);
      if ($dao->fetch()) {
        // validate the contribution
        if ($dao->role_id != 1) {
          throw new Exception('Rol <> deelnemer');
        }
        // contribution invoicing status (GitLab #9); NULL where the field doesn't exist yet
        $invoicingStatus = NULL;
        if (CRM_Invoicestoexact_InvoicingStatus::isAvailable()) {
          $invoicingStatus = CRM_Invoicestoexact_InvoicingStatus::get($contributionID);
          $refusal = CRM_Invoicestoexact_InvoicingStatus::refusalMessage($invoicingStatus);
          if ($refusal) {
            throw new Exception($refusal);
          }
        }
        // PO hold (GitLab #27): PO will follow later / invoicing status "PO requested"
        $poHold = CRM_Invoicestoexact_PoStatus::holdMessage($contributionID);
        if ($poHold) {
          throw new Exception($poHold);
        }
        // a cancelled registration is only invoiced for its cancellation fee
        $allowedStatuses = [1, 2];
        if ($invoicingStatus === CRM_Invoicestoexact_InvoicingStatus::CANCELLATION_FEE_TO_BE_INVOICED) {
          $allowedStatuses[] = 4;
        }
        if (!in_array((int) $dao->status_id, $allowedStatuses, TRUE)) {
          throw new Exception('Status <> ingeschreven of attended');
        }
        if ($dao->order_number) {
          throw new Exception('Reeds gefactureerd');
        }
        // catering per participant = price per day x number of catering days
        $cateringPerParticipant = $dao->event_food_price * ($dao->event_num_days ?: 1);
        if ($dao->event_all_in_price == 0 || ($dao->event_all_in_price - $cateringPerParticipant == 0)) {
          throw new Exception('Gratis deelname');
        }
        if ($dao->event_all_in_price - $cateringPerParticipant < 0) {
          throw new Exception( 'Deelnameprijs min de cateringkost is negatief');
        }
        if (empty($dao->participant_exact_id) && empty($dao->employer_exact_id)) {
          throw new Exception( 'Geen Exact klant ID ingevuld bij werkgever of deelname');
        }

        // get the registrations linked to this one
        $extraParticipantCount = $this->getLinkedParticipantCount($dao->participant_id, $contributionID);
        $participantList = $this->getFormattedParticipantList($dao->participant_id, $dao->participant_name, $dao->employer_name, $dao->contact_preferred_language, $contributionID);
        $trainingDates = $this->getFormattedTrainingDates($dao->event_id, $dao->event_start_date);
        if (!empty($trainingDates)) {
          $participantList .= "\n" . $this->translateLabel($dao->contact_preferred_language, 'Datum(s) opleiding') . ': ' . $trainingDates;
        }

        // get the event code and add the line items
        $eventExactCodes = $this->getExactEventAndCateringCodes($dao->event_title);
        $this->addOrReplaceLineItems($contributionID, $dao->participant_id, $eventExactCodes, $dao->event_all_in_price, $dao->event_food_price, $dao->event_num_days, $extraParticipantCount);

        // add the PO, exact id of the payer, and invoice description
        $f = CRM_Invoicestoexact_Config::singleton()->getContributionExactIDCustomField('id');
        $this->saveContributionCustomData($f,$dao->participant_exact_id ? $dao->participant_exact_id : $dao->employer_exact_id, $contributionID);

        $f = CRM_Invoicestoexact_Config::singleton()->getContributionPOCustomfield('id');
        if ($dao->participant_po_number) {
          $this->saveContributionCustomData($f, $dao->participant_po_number, $contributionID);
        }

        $f = CRM_Invoicestoexact_Config::singleton()->getContributionCommentCustomfield('id');
        $this->saveContributionCustomData($f, $participantList, $contributionID);

        $f = CRM_Invoicestoexact_Config::singleton()->getContributionDescriptionCustomfield('id');
        $this->saveContributionCustomData($f, 'BEMAS - ' . $eventExactCodes['event_code'], $contributionID);

        // store in array of "good" contributions
        $this->_data[$dao->contribution_id] = [
          'display_name' => $dao->participant_name . ' (' . $dao->employer_name . ')',
          'entity_table' => 'civicrm_participant',
          'invoice_description' => $dao->participant_po_number,
          'unit_price' => $dao->event_all_in_price, // . ', waarvan € ' . $dao->event_food_price . ' catering',
          'contact_code' => $dao->participant_exact_id ? $dao->participant_exact_id : $dao->employer_exact_id,
          'item_code' => $eventExactCodes['event_code'],
        ];
      }
      else {
        throw new Exception('Bijdrage en aanverwante info niet gevonden');
      }
    }
    catch (Exception $e) {
      // set error message
      $this->_data[$dao->contribution_id] = [
        'display_name' => $dao->participant_name . ' (' . $dao->employer_name . ')',
        'entity_table' => 'civicrm_participant',
        'invoice_description' => $dao->participant_po_number,
        'unit_price' => $dao->event_all_in_price, // . ', waarvan € ' . $dao->event_food_price . ' catering',
        'contact_code' => $dao->participant_exact_id ? $dao->participant_exact_id : $dao->employer_exact_id,
        'item_code' => $eventExactCodes['event_code'],
        'error_message' => $e->getMessage(),
      ];

      $retval = FALSE;
    }

    return $retval;
  }

  private function getLinkedParticipantCount($participant_id, $contributionID) {
    // get the other participants linked to this registration with status registered or attended with a fee amount > 0
    // that are paid through this contribution: participants with their own contribution
    // (e.g. website orders) are invoiced on that one and must not be counted twice
    $sql = "
      select
        count(*)
      from
        civicrm_participant p
      where
        p.fee_amount > 0
      and
        p.status_id in (1, 2)
      and
        p.registered_by_id = $participant_id
      and
        not exists (
          select 1 from civicrm_participant_payment pp
          where pp.participant_id = p.id and pp.contribution_id <> " . (int) $contributionID . "
        )
    ";

    $count = CRM_Core_DAO::singleValueQuery($sql);

    return $count;
  }

  private function getFormattedParticipantList($participant_id, $participant_name, $employer_name, $preferredLanguage = NULL, $contributionID = 0) {
    // create array with key = employer, and value = array or participants
    $empl = [];
    $empl[$employer_name] = [$participant_name];

    // get the name and employer of the participants linked to this registration
    $sql = "
      select
        concat(c.first_name, ' ', c.last_name) participant_name
        , c.organization_name employer_name
      from
        civicrm_participant p
      inner join
        civicrm_contact c on c.id = p.contact_id
      where
        p.status_id in (1, 2)
      and
        p.registered_by_id = $participant_id
      and
        not exists (
          select 1 from civicrm_participant_payment pp
          where pp.participant_id = p.id and pp.contribution_id <> " . (int) $contributionID . "
        )
    ";
    $dao = CRM_Core_DAO::executeQuery($sql);

    // add the extra participants (if any) to the array
    while ($dao->fetch()) {
      if (array_key_exists($dao->employer_name, $empl)) {
        // add item to existing array
        $empl[$dao->employer_name][] = $dao->participant_name;
      }
      else {
        // add new employer
        $empl[$dao->employer_name] = [$dao->participant_name];
      }
    }

    // format the participant list
    // e.g. Participant(s): XYZ - Jef, Jos; ABC - Annick
    $participantList = '';
    foreach ($empl as $k => $v) {
      if ($participantList != '') {
        // add separator
        $participantList .= '; ';
      }

      $participantList .= $k . ' - ' . implode(', ', $v);
    }
    $participantList = $this->translateLabel($preferredLanguage, 'Participant(s)') . ': ' . $participantList;

    return $participantList;
  }

  private function getFormattedTrainingDates($eventId, $eventStartDate) {
    if (!$this->shouldIncludeTrainingDates($eventStartDate)) {
      return '';
    }

    try {
      $event = \Civi\Api4\Event::get(FALSE)
        ->addSelect(...$this->_trainingDateEventFields)
        ->addWhere('id', '=', (int) $eventId)
        ->execute()
        ->first();
    }
    catch (Exception $e) {
      return '';
    }

    if (!$event) {
      return '';
    }

    $dateIndex = [];
    foreach ($this->_trainingDateEventFields as $fieldName) {
      if (!empty($event[$fieldName])) {
        $timestamp = strtotime($event[$fieldName]);
        if ($timestamp) {
          $sortable = date('Y-m-d', $timestamp);
          $dateIndex[$sortable] = $this->formatLocalizedDate($timestamp);
        }
      }
    }

    if (empty($dateIndex)) {
      return '';
    }

    ksort($dateIndex);
    return implode(', ', $dateIndex);
  }

  /**
   * Format a training date for display in the invoice notes.
   *
   * Supported values for $format:
   *   'numeric' (default) - d/m/Y, e.g. 24/06/2026
   *   'civi'              - full month name via CiviCRM + nl_BE locale switch, e.g. 24 juni 2026
   *   'intl'              - full month name via PHP Intl extension + nl_BE, e.g. 24 juni 2026
   *
   * 'civi' and 'intl' fall back to 'numeric' when the required extension/class is unavailable.
   *
   * @param int $timestamp Unix timestamp.
   * @param string $format One of 'numeric', 'civi', 'intl'.
   * @return string
   */
  private function formatLocalizedDate($timestamp, $format = 'numeric') {
    if (empty($timestamp) || !is_numeric($timestamp)) {
      return '';
    }

    $timestamp = (int) $timestamp;

    if ($format === 'civi' && class_exists('CRM_Utils_Date') && class_exists('CRM_Core_I18n')) {
      $originalLocale = CRM_Core_I18n::getLocale();
      $formatted = NULL;

      try {
        CRM_Core_I18n::singleton()->setLocale('nl_BE');
        $result = CRM_Utils_Date::customFormat(date('Y-m-d H:i:s', $timestamp), '%e %B %Y');
        if (!empty($result)) {
          $formatted = preg_replace('/\s+/', ' ', trim($result));
        }
      }
      catch (Exception $e) {
      }
      finally {
        CRM_Core_I18n::singleton()->setLocale($originalLocale);
      }

      if (!empty($formatted)) {
        return $formatted;
      }
    }

    if ($format === 'intl' && class_exists('\\IntlDateFormatter')) {
      $formatter = new \IntlDateFormatter(
        'nl_BE',
        \IntlDateFormatter::LONG,
        \IntlDateFormatter::NONE,
        date_default_timezone_get(),
        \IntlDateFormatter::GREGORIAN,
        'd MMMM y'
      );
      if ($formatter) {
        $result = $formatter->format($timestamp);
        if ($result !== FALSE) {
          return $result;
        }
      }
    }

    return date('d/m/Y', $timestamp);
  }

  private function shouldIncludeTrainingDates($eventStartDate) {
    if (empty($eventStartDate)) {
      return FALSE;
    }

    $year = (int) date('Y', strtotime($eventStartDate));
    return $year >= 2026;
  }

  /**
   * Translate predefined invoice labels based on preferred language.
   *
   * Falls back to Dutch when no French or English preference is detected.
   * Returns the original label when no translation mapping exists.
   *
   * @param string|null $preferredLanguage Contact preferred language code (e.g. nl_BE, fr_FR, en_GB).
   * @param string $label Source label key.
   * @return string
   */
  private function translateLabel($preferredLanguage, $label) {
    $language = strtolower((string) $preferredLanguage);

    $translations = [
      'Datum(s) opleiding' => [
        'fr' => 'Date(s) de formation',
        'en' => 'Training date(s)',
        'nl' => 'Datum(s) opleiding',
      ],
      'Participant(s)' => [
        'fr' => 'Participant(s)',
        'en' => 'Participant(s)',
        'nl' => 'Deelnemer(s)',
      ],
    ];

    if (!isset($translations[$label])) {
      return $label;
    }

    $labelTranslations = $translations[$label];

    if (strpos($language, 'fr') === 0) {
      return $labelTranslations['fr'];
    }
    if (strpos($language, 'en') === 0) {
      return $labelTranslations['en'];
    }

    return $labelTranslations['nl'];
  }

  private function addOrReplaceLineItems($contributionID, $participantId, $eventExactCodes, $event_all_in_price, $event_food_price, $event_num_days, $extraParticipantcount) {
    $sql = "select * from civicrm_line_item where contribution_id = $contributionID order by id";
    $dao = CRM_Core_DAO::executeQuery($sql);

    $lineItems = [];
    while ($dao->fetch()) {
      $lineItems[] = [
        'id' => (int) $dao->id,
        'label' => (string) $dao->label,
        'unit_price' => (float) $dao->unit_price,
        'qty' => (float) $dao->qty,
        'entity_table' => (string) $dao->entity_table,
        'entity_id' => (int) $dao->entity_id,
      ];
    }

    // Scenario 1 (compatibility mode): if line items are already split upstream
    // (event + CAT-* line), keep them as-is and do not re-shape in this extension.
    if ($this->hasPreSplitEventAndCateringLines($lineItems)
      || $this->hasPreparedSingleEventLine($lineItems, $eventExactCodes['event_code'], $event_food_price)) {
      return;
    }

    // make sure the number of days is a number
    if ($event_num_days == '') {
      $event_num_days = 1;
    }

    // Only reshape active lines. Lines cancelled by a fee change keep qty = 0 and
    // line_total = 0 (core keeps them for the history) and must stay cancelled.
    $activeLineItems = array_values(array_filter($lineItems, function ($lineItem) {
      return $lineItem['qty'] != 0 && $lineItem['unit_price'] > 0;
    }));

    // A contribution that pays for several participants (website orders create
    // one fee line per participant) must not be reshaped by position: the second
    // participant's fee line would become the catering line.
    $participantsWithLines = [];
    foreach ($activeLineItems as $lineItem) {
      if ($lineItem['entity_table'] === 'civicrm_participant') {
        $participantsWithLines[$lineItem['entity_id']] = TRUE;
      }
    }
    if (count($participantsWithLines) > 1) {
      if ($event_food_price > 0) {
        throw new Exception('Meerdere deelnemers op één bijdrage zonder aparte cateringlijnen, manueel nakijken');
      }
      // No catering: only replace the price option labels by the event code,
      // amounts stay as they are (one line per participant).
      foreach ($activeLineItems as $lineItem) {
        if (stripos($lineItem['label'], 'CAT-') === 0) {
          continue;
        }
        CRM_Core_DAO::executeQuery('update civicrm_line_item set label = %2 where id = %1', [
          1 => [$lineItem['id'], 'Integer'],
          2 => [$eventExactCodes['event_code'], 'String'],
        ]);
      }
      return;
    }

    $i = 0;
    foreach ($activeLineItems as $lineItem) {
      $i++;

      if ($i == 1) {
        // the first line item is the event subscription
        $unitPrice = $event_all_in_price - ($event_food_price * $event_num_days);
        $sqlUpdate = "update civicrm_line_item set label = %2, qty = %3, unit_price = %4, line_total = %5 where id = %1";
        $sqlUpdateParams = [
          1 => [$lineItem['id'], 'Integer'],
          2 => [$eventExactCodes['event_code'], 'String'],
          3 => [1 + $extraParticipantcount, 'Integer'],
          4 => [$unitPrice, 'Money'],
          5 => [$unitPrice * (1 + $extraParticipantcount), 'Money'],
        ];
        CRM_Core_DAO::executeQuery($sqlUpdate, $sqlUpdateParams);
      }
      elseif ($i == 2) {
        // the second line item is catering
        $sqlUpdate = "update civicrm_line_item set label = %2, qty = %3, unit_price = %4, line_total = %5, price_field_id = 1 where id = %1";
        $sqlUpdateParams = [
          1 => [$lineItem['id'], 'Integer'],
          2 => [$eventExactCodes['catering_food'], 'String'],
          3 => [1 + $extraParticipantcount, 'Integer'],
          4 => [$event_food_price * $event_num_days, 'Money'],
          5 => [$event_food_price * $event_num_days * (1 + $extraParticipantcount), 'Money'],
        ];
        CRM_Core_DAO::executeQuery($sqlUpdate, $sqlUpdateParams);
      }
    }

    // if don't have 2...
    if ($i == 0) {
      throw new Exception('Bijdrage ' . $contributionID . ' heeft geen (actieve) line items');
    }
    if ($i == 1) {
      // add food: catering per participant = price per day x number of catering
      // days, the same amount that was subtracted from the event line above
      if ($event_food_price > 0) {
        $params = [
          'entity_id' => $participantId,
          'entity_table' => 'civicrm_participant',
          'contribution_id' => $contributionID,
          'financial_type_id' => 4, // event fee
          'price_field_id' => 1, // Contribution Amount
          'label' => $eventExactCodes['catering_food'],
          'unit_price' => $event_food_price * $event_num_days,
          'qty' => 1 + $extraParticipantcount,
          'line_total' => $event_food_price * $event_num_days * (1 + $extraParticipantcount),
        ];
        civicrm_api3('LineItem', 'create', $params);
      }
    }
  }

  /**
   * Detect if contribution line-items are already split into event and catering lines.
   *
   * @param array $lineItems
   * @return bool
   */
  private function hasPreSplitEventAndCateringLines($lineItems) {
    $hasEventLine = FALSE;
    $hasCateringLine = FALSE;

    foreach ($lineItems as $lineItem) {
      if ((float) ($lineItem['unit_price'] ?? 0) <= 0) {
        continue;
      }

      $label = strtoupper(trim((string) ($lineItem['label'] ?? '')));
      if (strpos($label, 'CAT-') === 0) {
        $hasCateringLine = TRUE;
      }
      else {
        $hasEventLine = TRUE;
      }

      if ($hasEventLine && $hasCateringLine) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Detect if contribution is already correctly prepared for no-catering scenario.
   *
   * @param array $lineItems
   * @param string $eventCode
   * @param float|int|string $eventFoodPrice
   * @return bool
   */
  private function hasPreparedSingleEventLine($lineItems, $eventCode, $eventFoodPrice) {
    if ((float) $eventFoodPrice > 0) {
      return FALSE;
    }

    $positiveLines = [];
    foreach ($lineItems as $lineItem) {
      if ((float) ($lineItem['unit_price'] ?? 0) > 0) {
        $positiveLines[] = $lineItem;
      }
    }

    if (count($positiveLines) !== 1) {
      return FALSE;
    }

    $label = trim((string) ($positiveLines[0]['label'] ?? ''));
    return strtoupper($label) === strtoupper((string) $eventCode);
  }

  private function buildDataMembership($contributionID) {
    $retval = TRUE;

    // get the contribution and the membership-related data
    $sql = "
      select
        c.id contribution_id,
        c.contact_id,
        year(c.receive_date) contribution_year,
        cont.display_name,
        li.id line_item_id,
        ov.value item_code,
        d1.{$this->_orgExactIdColumn} contact_code,
        d2.{$this->_orderNumberColumn} exact_order_number
      from
        civicrm_contribution c
      left outer join
        civicrm_contact cont on cont.id = c.contact_id
      left outer join
        civicrm_line_item li on li.contribution_id = c.id
      left outer join
        civicrm_membership_payment p on p.contribution_id = c.id
      left outer join
        civicrm_membership m on m.id = p.membership_id
      left outer join
        civicrm_membership_type mt on mt.id = m.membership_type_id
      left outer join
        civicrm_option_value ov ON mt.name = ov.label AND ov.option_group_id = {$this->_invoiceOptionGroupId}
      LEFT JOIN
        {$this->_orgDetTableName} d1 ON c.contact_id = d1.entity_id
      LEFT JOIN
        {$this->_contDataTableName} d2 ON c.id = d2.entity_id
      WHERE
        c.id = $contributionID
    ";

    try {
      $dao = CRM_Core_DAO::executeQuery($sql);
      if ($dao->fetch()) {
        // validate the contribution
        if (!empty($dao->exact_order_number)) {
          throw new Exception('Bijdrage heeft al een Exact ordernummer en de factuur is al verstuurd naar Exact.');
        }
        // PO hold (GitLab #27): PO will follow later / invoicing status "PO requested"
        $poHold = CRM_Invoicestoexact_PoStatus::holdMessage($contributionID);
        if ($poHold) {
          throw new Exception($poHold);
        }
        if (empty($dao->contact_code)) {
          throw new Exception('Contact heeft geen Exact contact code');
        }
        if (empty($dao->item_code)) {
          throw new Exception('Lidmaatschapstype heeft geen Exact artikel code');
        }

        // invoice description
        $invoiceDescription = 'Lidmaatschap/ Membership/ Cotisation BEMAS ' . $dao->contribution_year;
        $f = CRM_Invoicestoexact_Config::singleton()->getContributionDescriptionCustomfield('id');
        $this->saveContributionCustomData($f, $invoiceDescription, $contributionID);

        // update the line item code
        $params = [
          'id' => $dao->line_item_id,
          'label' => $dao->item_code,
        ];
        civicrm_api3('LineItem', 'Create', $params);

        // store the exact id of the payer
        $f = CRM_Invoicestoexact_Config::singleton()->getContributionExactIDCustomField('id');
        $this->saveContributionCustomData($f, $dao->contact_code, $contributionID);

        // update the members contacts of this organization
        $memberContacts = $this->generateLineNotes($dao->contact_id);
        $f = CRM_Invoicestoexact_Config::singleton()->getContributionCommentCustomfield('id');
        $this->saveContributionCustomData($f, $memberContacts, $contributionID);

        $this->_data[$dao->contribution_id] = [
          'contact_id' => $dao->contact_id,
          'display_name' => $dao->display_name,
          'entity_table' => $dao->entity_table,
          'invoice_description' => $invoiceDescription,
          'unit_price' => $dao->unit_price,
          'contact_code' => $dao->{$this->_orgExactIdColumn},
          'exact_order_number' => $dao->{$this->_orderNumberColumn},
          'item_code' => $dao->item_code,
        ];
      }
      else {
        throw new Exception('Bijdrage en aanverwante info niet gevonden');
      }
    }
    catch (Exception $e) {
      // set error message
      $this->_data[$dao->contribution_id] = [
        'contact_id' => $dao->contact_id,
        'display_name' => $dao->display_name,
        'entity_table' => $dao->entity_table,
        'invoice_description' => $invoiceDescription,
        'unit_price' => $dao->unit_price,
        'contact_code' => $dao->{$this->_orgExactIdColumn},
        'item_code' => $dao->item_code,
        'error_message' => $e->getMessage(),
      ];

      $retval = FALSE;
    }

    return $retval;
  }

  /**
   * Method to generate line notes based on members of organization
   *
   * @param $contactId
   * @return string
   */
  private function generateLineNotes($contactId) {
    $primaryLines = [];
    $memberLines = [];

    // add standard general conditions
    $lineNotes = "Het bedrijfslidmaatschap bij BEMAS wordt automatisch verlengd per kalenderjaar en is jaarlijks opzegbaar vóór 31/12. Alle werknemers kunnen aan ledentarief deelnemen aan de studiesessies en opleidingen. De hieronder vermelde lidcontacten ontvangen ook de magazines, het jaarboek en alle communicatie gericht naar onze leden. De lidcontacten kunnen ten allen tijde gewijzigd worden via e-mail naar office@bemas.org\n
Sans avis de désaffiliation avant le 31/12, l’affiliation d'entreprise à la BEMAS est prolongée automatiquement par année calendrier. Tous les employé(e)s de l'entreprise peuvent assister aux activités et formations au tarif membre. Les contacts affiliés, mentionnés ci-dessous, reçoivent également les magazines, l’annuaire et toute communication destinée à nos membres. Les contacts affiliés peuvent être modifiés à tout moment par courrier électronique à office@bemas.org.\n
The corporate membership of BEMAS is renewed automatically for one calendar year and can be terminated annually before Dec 31st. All employees can participate at the member activities and trainings at a special member rate. The member contacts listed below also receive the magazine(s), the yearbook and all communications addressed to our members. The member contacts can be changed at all times by sending an email to office@bemas.org.\n
Werknemer(s) die momenteel als lidcontact is (zijn) genoteerd:\n
Employé(s) actuellement noté(s) en tant que contact(s) affilié(s):\n
Employee(s) currently designated as member contact(s) in our records:\n\n";

    // find all employees of the contact where type of member contact is m1 or mc
    $sqlArray = $this->getMemberContactsQuery($contactId);
    if (isset($sqlArray['query']) && !empty($sqlArray['query']) && isset($sqlArray['queryParams'])) {
      $dao = CRM_Core_DAO::executeQuery($sqlArray['query'], $sqlArray['queryParams']);
      while ($dao->fetch()) {
        switch ($dao->relationship_type_id) {
          case CRM_Invoicestoexact_Config::singleton()->getPrimaryMemberContactRelationshipTypeId():
            $primaryLines[] = $dao->display_name;
            break;
          case CRM_Invoicestoexact_Config::singleton()->getMemberContactRelationshipTypeId():
            $memberLines[] = $dao->display_name;
            break;
        }
      }
      if (!empty($primaryLines)) {
        $lineNotes .= implode(",\n", $primaryLines) . "\n";
      }
      if (!empty($memberLines)) {
        $lineNotes .= implode(",\n", $memberLines);
      }
    }
    return $lineNotes;
  }

  /**
   * Method to build query for member contacts
   *
   * @param $contactId
   * @return array
   *
   */
  private function getMemberContactsQuery($contactId) {
    $typeOfMemberContactColumn = CRM_Invoicestoexact_Config::singleton()->getTypesOfMemberContactCustomField('column_name');

    $result = [];
    $result['query'] = "
      SELECT
        emp.display_name, rel.relationship_type_id
      FROM
        civicrm_relationship AS rel
      INNER JOIN
        civicrm_contact AS emp ON rel.contact_id_a = emp.id
      WHERE
        rel.relationship_type_id in (%1, %2)
      AND
        rel.contact_id_b = %3
      and
        rel.is_active = 1
      and
        ifnull(rel.end_date, '2099-12-31') > NOW()
      ORDER BY
        emp.display_name";
    $result['queryParams'] = [
      1 => [CRM_Invoicestoexact_Config::singleton()->getPrimaryMemberContactRelationshipTypeId(), 'Integer'],
      2 => [CRM_Invoicestoexact_Config::singleton()->getMemberContactRelationshipTypeId(), 'Integer'],
      3 => [$contactId, 'Integer'],
    ];
    return $result;
  }

  public function postProcess() {
    // the queue name is based on the logged in user
    $queueName = 'synccontribution_' . CRM_Core_Session::getLoggedInContactID();

    // create the queue
    $queue = CRM_Queue_Service::singleton()->create([
      'type' => 'Sql',
      'name' => $queueName,
      'reset' => TRUE, // flush queue upon creation
    ]);

    // add all id's to the queue
    foreach ($this->_contributionIds as $contributionId) {
      $task = new CRM_Queue_Task(['CRM_Invoicestoexact_ExactHelper', 'sendInvoice'], [$contributionId]);
      $queue->createItem($task);
    }

    if ($queue->numberOfItems() > 0) {
      // run the queue
      $runner = new CRM_Queue_Runner([
        'title' => 'BEMAS Exact Sync',
        'queue' => $queue,
        'errorMode'=> CRM_Queue_Runner::ERROR_CONTINUE,
        'onEndUrl' => CRM_Utils_System::url('civicrm/contribute/search', 'reset=1'),
      ]);
      $runner->runAllViaWeb();
    }
    else {
      CRM_Core_Session::setStatus('Geen bijdragen te synchroniseren', 'Fout', 'error');
    }

    parent::postProcess();
  }

  /**
   * Method to save contribution custom data values
   *
   * @param $customFieldId
   * @param $value
   * @param $contributionId
   */
  private function saveContributionCustomData($customFieldId, $value, $contributionId) {
    try {
      civicrm_api3('CustomValue', 'create', [
        'entity_id' => $contributionId,
        'entity_table' => 'civicrm_contribution',
        'custom_' . $customFieldId => $value,
      ]);
    }
    catch (CiviCRM_API3_Exception $ex) {
      CRM_Core_Error::debug_log_message('Could not set contribution custom value for custom field id '
        . $customFieldId . ' and contribution ' . $contributionId . ' in ' . __METHOD__ . '(extension org.bemas.invoicestoexact)');
    }
  }

  private function getExactEventAndCateringCodes($eventTitle) {
    $returnArr = [];

    // the exact code is stored in the first part of the event title e.g. T180523V -  The Fundamentals of pump repair
    $eventCode = explode(' - ', $eventTitle);
    if (count($eventCode) < 2) {
      throw new Exception( 'Kan de event code niet uit de titel halen: ' . $eventTitle);
    }

    // store the event code in the return array
    $returnArr['event_code'] = $eventCode[0];

    // make sure the code starts with TT, TC, T, A, E
    $cateringCode = CRM_Invoicestoexact_ExactHelper::buildCateringCode($eventCode[0]);
    if ($cateringCode === '') {
      // not valid
      throw new Exception( 'De event code begint niet met TC, TT, OT, T, E of A: ' . $eventCode[0]);
    }
    $returnArr['catering_food'] = $cateringCode;

    return $returnArr;
  }

}
