<?php

/**
 * Contribution "Invoicing status" (GitLab crm.bemas.org#9).
 *
 * Since the participant/invoicing status split, whether a registration has
 * been invoiced is kept on the CONTRIBUTION (custom field "Invoicing status"
 * in the "bemas_contribution_data" group), no longer as participant status
 * "Invoiced" (16).
 *
 * The field and its options are resolved by name/label at runtime because the
 * IDs differ per environment. When the field does not exist (an environment
 * where the #9 migration hasn't run yet), isAvailable() returns FALSE and the
 * callers keep the old participant-status behaviour.
 */
class CRM_Invoicestoexact_InvoicingStatus {

  const INVOICED = 'invoiced';
  const TO_BE_INVOICED = 'to_be_invoiced';
  const CANCELLATION_FEE_TO_BE_INVOICED = 'cancellation_fee_to_be_invoiced';
  const CANCELLATION_FEE_INVOICED = 'cancellation_fee_invoiced';
  const NO_CANCELLATION_FEE = 'no_cancellation_fee';
  const NO_INVOICE_NEEDED = 'no_invoice_needed';
  const SENT_TO_EXACT = 'sent_to_exact';
  // "PO requested" (GitLab #27): the export holds these, see CRM_Invoicestoexact_PoStatus
  const PO_REQUESTED = 'po_requested';

  /**
   * Statuses for which the Exact export must refuse the contribution
   * (see refusalMessage()).
   */
  const DONE = [
    self::INVOICED,
    self::CANCELLATION_FEE_INVOICED,
    self::SENT_TO_EXACT,
    self::NO_INVOICE_NEEDED,
    self::NO_CANCELLATION_FEE,
  ];

  /**
   * @var array|null
   *   ['id', 'column_name', 'table_name', 'options' => [key => value]] or [] when missing.
   */
  private static $field = NULL;

  /**
   * Resolve the custom field once per request.
   *
   * @return array
   */
  private static function getField() {
    if (self::$field !== NULL) {
      return self::$field;
    }
    self::$field = [];
    try {
      $fields = \Civi\Api4\CustomField::get(FALSE)
        ->addSelect('id', 'name', 'label', 'column_name', 'option_group_id', 'custom_group_id.table_name')
        ->addWhere('custom_group_id:name', '=', 'bemas_contribution_data')
        ->addWhere('is_active', '=', TRUE)
        ->execute();
      foreach ($fields as $field) {
        $name = self::normalize($field['name']);
        $label = self::normalize($field['label']);
        $isInvoicingStatus = strpos(strtolower((string) $field['column_name']), 'invoicing_status') === 0
          || in_array($name, ['invoicingstatus', 'statusinvoicing'], TRUE)
          || in_array($label, ['invoicingstatus', 'statusinvoicing'], TRUE);
        if (!$isInvoicingStatus || empty($field['option_group_id'])) {
          continue;
        }

        $options = [];
        $optionValues = \Civi\Api4\OptionValue::get(FALSE)
          ->addSelect('value', 'name', 'label')
          ->addWhere('option_group_id', '=', $field['option_group_id'])
          ->execute();
        foreach ($optionValues as $optionValue) {
          foreach ([$optionValue['name'], $optionValue['label']] as $candidate) {
            $key = self::keyFor($candidate);
            if ($key && !isset($options[$key])) {
              $options[$key] = (string) $optionValue['value'];
            }
          }
        }

        self::$field = [
          'id' => (int) $field['id'],
          'column_name' => $field['column_name'],
          'table_name' => $field['custom_group_id.table_name'],
          'options' => $options,
        ];
        break;
      }
    }
    catch (\Throwable $e) {
      Civi::log()->warning('Invoicestoexact: could not resolve the contribution invoicing status field: ' . $e->getMessage());
      self::$field = [];
    }
    return self::$field;
  }

  private static function normalize($text) {
    return preg_replace('/[^a-z0-9]/', '', strtolower((string) $text));
  }

  /**
   * Map an option name or label onto one of the class keys.
   */
  private static function keyFor($text) {
    $map = [
      'invoiced' => self::INVOICED,
      'tobeinvoiced' => self::TO_BE_INVOICED,
      'cancellationfeetobeinvoiced' => self::CANCELLATION_FEE_TO_BE_INVOICED,
      'cancellationfeeinvoiced' => self::CANCELLATION_FEE_INVOICED,
      'nocancellationfee' => self::NO_CANCELLATION_FEE,
      'noinvoiceneeded' => self::NO_INVOICE_NEEDED,
      'senttoexact' => self::SENT_TO_EXACT,
      'porequested' => self::PO_REQUESTED,
    ];
    return $map[self::normalize($text)] ?? NULL;
  }

  /**
   * TRUE when the field exists and at least "Invoiced" can be resolved.
   */
  public static function isAvailable() {
    $field = self::getField();
    return !empty($field['id']) && isset($field['options'][self::INVOICED]);
  }

  /**
   * Current status of a contribution, as one of the class keys.
   *
   * @param int $contributionId
   *
   * @return string|null
   *   NULL when empty, unknown or the field is missing.
   */
  public static function get($contributionId) {
    $field = self::getField();
    if (empty($field['id'])) {
      return NULL;
    }
    $value = CRM_Core_DAO::singleValueQuery(
      "SELECT `{$field['column_name']}` FROM `{$field['table_name']}` WHERE entity_id = %1",
      [1 => [(int) $contributionId, 'Integer']]
    );
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $key = array_search((string) $value, $field['options'], TRUE);
    return $key === FALSE ? NULL : $key;
  }

  /**
   * Set the status of a contribution.
   *
   * @param int $contributionId
   * @param string $key
   *   One of the class keys.
   *
   * @return bool
   *   FALSE when the field or the option is missing.
   */
  public static function set($contributionId, $key) {
    $field = self::getField();
    if (empty($field['id']) || !isset($field['options'][$key])) {
      Civi::log()->warning('Invoicestoexact: invoicing status "' . $key . '" not available, contribution ' . $contributionId . ' not updated.');
      return FALSE;
    }
    civicrm_api3('CustomValue', 'create', [
      'entity_id' => (int) $contributionId,
      'entity_table' => 'civicrm_contribution',
      'custom_' . $field['id'] => $field['options'][$key],
    ]);
    return TRUE;
  }

  /**
   * Human-readable reason for the export when the status means "don't invoice".
   *
   * @param string|null $key
   *
   * @return string|null
   *   NULL when the contribution may be invoiced.
   */
  public static function refusalMessage($key) {
    switch ($key) {
      case self::INVOICED:
      case self::CANCELLATION_FEE_INVOICED:
        return 'Reeds gefactureerd';

      case self::SENT_TO_EXACT:
        return 'Reeds naar Exact gestuurd';

      case self::NO_INVOICE_NEEDED:
        return 'Geen factuur nodig (facturatiestatus)';

      case self::NO_CANCELLATION_FEE:
        return 'Geen annulatiekost (facturatiestatus)';
    }
    return NULL;
  }

}
