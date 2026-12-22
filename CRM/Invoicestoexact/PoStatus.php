<?php

/**
 * PO hold for the Exact export (GitLab crm.bemas.org#27, Odoo 15517).
 *
 * Agreed with BEMAS on 15/12/2026: a contribution is not sent to Exact while
 *  - its "PO status" (contribution custom field `_PO_requested`, group
 *    "bemas_contribution_data") is "PO will follow later", or
 *  - its invoicing status is "PO requested".
 * The export shows the reason instead, so the contribution can be sent once
 * the PO number is filled in and the status is changed.
 *
 * Field and options are resolved by name/label at runtime (IDs differ per
 * environment). When the PO status field doesn't exist, only the invoicing
 * status check applies; when neither exists, nothing is held.
 */
class CRM_Invoicestoexact_PoStatus {

  const PROVIDED = 'provided';
  const WILL_FOLLOW_LATER = 'will_follow_later';
  const NOT_REQUIRED = 'not_required';

  /**
   * @var array|null
   *   ['column_name', 'table_name', 'options' => [key => value]] or [] when missing.
   */
  private static $field = NULL;

  /**
   * Resolve the PO status field once per request.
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
        // the name/column are stable; the label was "PO requested" until it is
        // renamed to "PO status" (agreed 15/12/2026)
        $isPoStatus = self::normalize($field['name']) === 'porequested'
          || strpos(strtolower((string) $field['column_name']), '_po_requested') === 0
          || self::normalize($field['label']) === 'postatus';
        if (!$isPoStatus || empty($field['option_group_id'])) {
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
          'column_name' => $field['column_name'],
          'table_name' => $field['custom_group_id.table_name'],
          'options' => $options,
        ];
        break;
      }
    }
    catch (\Throwable $e) {
      Civi::log()->warning('Invoicestoexact: could not resolve the contribution PO status field: ' . $e->getMessage());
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
      'ponumberprovided' => self::PROVIDED,
      'powillfollowlater' => self::WILL_FOLLOW_LATER,
      'noporequired' => self::NOT_REQUIRED,
    ];
    return $map[self::normalize($text)] ?? NULL;
  }

  /**
   * TRUE when the contribution's PO status is "PO will follow later".
   *
   * @param int $contributionId
   *
   * @return bool
   */
  public static function isWaitingForPo($contributionId) {
    $field = self::getField();
    if (empty($field['column_name']) || !isset($field['options'][self::WILL_FOLLOW_LATER])) {
      return FALSE;
    }
    $value = CRM_Core_DAO::singleValueQuery(
      "SELECT `{$field['column_name']}` FROM `{$field['table_name']}` WHERE entity_id = %1",
      [1 => [(int) $contributionId, 'Integer']]
    );
    if ($value === NULL || $value === '') {
      return FALSE;
    }
    // a multi-select field stores \x01value\x01; a single select the bare value
    $values = array_filter(explode(CRM_Core_DAO::VALUE_SEPARATOR, (string) $value), 'strlen');
    return in_array($field['options'][self::WILL_FOLLOW_LATER], $values, TRUE);
  }

  /**
   * Reason why the contribution is held back from the export.
   *
   * @param int $contributionId
   *
   * @return string|null
   *   NULL when the contribution may be sent.
   */
  public static function holdMessage($contributionId) {
    if (CRM_Invoicestoexact_InvoicingStatus::isAvailable()
      && CRM_Invoicestoexact_InvoicingStatus::get($contributionId) === CRM_Invoicestoexact_InvoicingStatus::PO_REQUESTED) {
      return 'PO aangevraagd (facturatiestatus "PO requested"): wacht op het PO-nummer';
    }
    if (self::isWaitingForPo($contributionId)) {
      return 'PO volgt later: vul het PO-nummer in en zet de PO status op "PO number provided"';
    }
    return NULL;
  }

}
