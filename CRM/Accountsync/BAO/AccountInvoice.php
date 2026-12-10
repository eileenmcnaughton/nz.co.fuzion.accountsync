<?php

use Civi\Api4\AccountInvoice;
use Civi\Api4\Contribution;
use Civi\Api4\Payment;
use CRM_AccountSync_ExtensionUtil as E;

class CRM_Accountsync_BAO_AccountInvoice extends CRM_Accountsync_DAO_AccountInvoice {

  /**
   * Create a new AccountInvoice based on array-data.
   *
   * @param array $params key-value pairs
   *
   * @return CRM_Accountsync_DAO_AccountInvoice|NULL
   */
  public static function create(array $params) {
    $className = 'CRM_Accountsync_DAO_AccountInvoice';
    $entityName = 'AccountInvoice';
    $hook = empty($params['id']) ? 'create' : 'edit';

    CRM_Utils_Hook::pre($hook, $entityName, $params['id'] ?? NULL, $params);
    $instance = new $className();
    $instance->copyValues($params);
    $instance->save();
    CRM_Utils_Hook::post($hook, $entityName, $instance->id, $instance);

    return $instance;
  }

  /**
   * Get a 'complex' invoice.
   *
   * Only call this via the api... I made it public static because of the move
   * away from 'real' BAO classes in preparation for doctrine but the api is
   * the way to go.
   *
   * @param array $params
   *
   * @return array
   */
  public static function getDerived($params) {
    try {
      // ok this chaining is a bit heavy but it would be good to work towards API returning this more efficiently
      // ie. not keen on the fact you can't easily get line items for contributions related to participants
      // & TBH the communication with Xero takes 90% of the script time ...
      // @todo - set return properties on contribution.get
      // @todo at the moment we use getsingle because we are only dealing with 1 but should alter to 'get'
      // as in theory any params could be passed in - resulting in many - there are some api
      // issues around getfields to resolve though - see notes on api
      $contribution = civicrm_api3('contribution', 'getsingle', array_merge([
        'api.participant_payment.get' => [
          'return' => 'api.participant., participant_id',
          'api.participant.get' => [
            'api.line_item.get' => 1,
            'return' => 'participant_source, event_id, financial_type_id',
          ],
        ],
      ], $params));
      $accountContact = \Civi\Api4\AccountContact::get(FALSE)
        ->addSelect('accounts_contact_id')
        ->addWhere('contact_id', '=', $contribution['contact_id'])
        ->execute()
        ->first();
      if (!empty($accountContact['accounts_contact_id'])) {
        $contribution['accounts_contact_id'] = $accountContact['accounts_contact_id'];
      }

      // There is a chaining bug on line item because chaining passes contribution_id along as entity_id.
      // CRM-16522.
      $contribution['api.line_item.get'] = civicrm_api3('line_item', 'get', [
        'contribution_id' => $contribution['id'],
        'options' => ['limit' => 0],
      ]);

      if ($contribution['api.line_item.get']['count']) {
        $contribution['line_items'] = $contribution['api.line_item.get']['values'];
      }
      else {
        //we'll keep the participant record for anyone trying to do hooks
        $contribution['participant'] = $contribution['api.participant_payment.get']['values'][0]['api.participant.get']['values'][0];
        $contribution['line_items'] = $contribution['participant']['api.line_item.get']['values'];
        //if multiple participants one line item each
        self::_getAdditionalParticipanLineItems($contribution);
      }

      foreach ($contribution['line_items'] as &$lineItem) {
        $lineItem['accounting_code'] = CRM_Financial_BAO_FinancialAccount::getAccountingCode($lineItem['financial_type_id']);
        $lineItem['accounts_contact_id'] = self::getAccountsContact($lineItem['financial_type_id']);
        if (!isset($lineItem['contact_id'])) {
          //this would have been set for a secondary participant above so we are ensuring primary ones have it
          // for conformity & ease downstream
          $lineItem['contact_id'] = $contribution['contact_id'];
        }
        if (!isset($lineItem['display_name'])) {
          //this would have been set for a secondary participant above so we are ensuring primary ones have it
          // for conformity & ease downstream
          $lineItem['display_name'] = $contribution['display_name'];
        }
      }

      // In 4.6 this might be more reliable as Monish did some tidy up on BAO_Search stuff.
      // Relying on it being unique makes me nervous...
      if (empty($contribution['payment_instrument_id'])) {
        $paymentInstruments = civicrm_api3('contribution', 'getoptions', ['field' => 'payment_instrument_id']);
        $contribution['payment_instrument_id'] = array_search($contribution['payment_instrument'], $paymentInstruments['values']);
      }

      $contribution['payment_instrument_financial_account_id'] = CRM_Financial_BAO_FinancialTypeAccount::getInstrumentFinancialAccount($contribution['payment_instrument_id']);
      $contribution['payment_instrument_accounting_code'] = civicrm_api3('financial_account', 'getvalue', [
        'id' => $contribution['payment_instrument_financial_account_id'],
        'return' => 'accounting_code',
      ]);

      return [$contribution['id'] => $contribution];
    }
    catch (Exception $e) {
      // probably shouldn't catch & let calling class catch
      \Civi::log()->error('AccountInvoice.Getderived: for ' . print_r($params, TRUE) . $e->getMessage());
      return [];
    }
  }

  /**
   * Get Line items for invoice.
   *
   * At this stage only secondary participants are being fetched here.
   *
   * @param array $invoice Invoice array being prepared for Xero
   *
   * @return array|null
   *   Line items if there are some else null
   */
  protected static function _getAdditionalParticipanLineItems(&$invoice) {
    $rowsTotal = 0;
    if (!is_array($invoice['line_items'])) {
      // this seems to occur when the participant record has been deleted & not the contribution record
      $invoice['line_items'] = [];
      return;
    }
    foreach ($invoice['line_items'] as $line_item) {
      $rowsTotal .= $line_item['line_total'];
    }

    if ($invoice['total_amount'] > $rowsTotal) {
      // api let us down use direct sql
      // @TODO get api to accept the below
      // $otherParticipants = civicrm_api('Participant','Get',array('version' =>3,'participant_registered_by_id' =>$invoice['participant_id']));
      $sql = "SELECT p.id, contact_id, display_name FROM civicrm_participant p
      LEFT JOIN civicrm_contact c ON c.id = p.contact_id
      WHERE registered_by_id = %1";
      $dao = CRM_Core_DAO::executeQuery($sql, [
        1 => [
          $invoice['participant']['id'],
          'Integer',
        ],
      ]);
      while ($dao->fetch()) {
        $lineItems = civicrm_api3('line_item', 'get', [
          'sequential' => 1,
          'entity_id' => $dao->id,
          'entity_table' => 'civicrm_participant',
        ]);
        $invoice['line_items'][] = array_merge($lineItems['values'][0], [
          'contact_id' => $dao->contact_id,
          'display_name' => $dao->display_name,
        ]);
      }
    }
  }

  /**
   * Update contributions in civicrm based on their status in Xero.
   *
   * @return void
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\NotImplementedException
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function completeContributionFromAccountsStatus(): void {
    $receiptParams = [];
    // Get send receipt override
    switch (Civi::settings()->get('account_sync_send_receipt')) {
      case 'send':
        $receiptParams['notificationForCompleteOrder'] = TRUE;
        break;

      case 'do_not_send':
        $receiptParams['notificationForCompleteOrder'] = FALSE;
        break;

      case 'no_override':
      default:
        break;
    }

    $completedAccountInvoices = AccountInvoice::get(FALSE)
      ->addSelect('id', 'plugin', 'contribution_id', 'contribution_id.receive_date', 'contribution_id.total_amount')
      ->addJoin('Contribution AS contribution', 'LEFT')
      ->addWhere('accounts_status_id:name', '=', 'completed')
      ->addWhere('contribution_id.contribution_status_id:name', '=', 'Pending')
      ->execute()
      ->indexBy('id');

    $accountsDataParamsToMap = [
      'paid_date' => 'trxn_date',
      'total_amount' => 'total_amount',
      'invoice_id' => 'order_reference',
    ];
    foreach ($completedAccountInvoices as $completedAccountInvoice) {
      // First, set default/generic payment params
      $paymentCreateParams = $receiptParams;
      $paymentGetWhereParams = [];
      $paymentCreateParams['contribution_id'] = $completedAccountInvoice['contribution_id'];
      // @fixme receive_date/total amount should be retrieved from accounts_data otherwise they may not be accurate.
      //   But this requires plugin specific parsing? eg. accounts_data is different for Xero and Quickbooks?
      $paymentCreateParams['trxn_date'] = $completedAccountInvoice['contribution_id.receive_date'];
      $paymentCreateParams['total_amount'] = $completedAccountInvoice['contribution_id.total_amount'];

      // Now try to retrieve the actual params from the accounts data
      $accountsDataActionName = 'getAccountsData' . ucfirst($completedAccountInvoice['plugin']);
      if (class_exists('\Civi\Api4\Action\AccountInvoice\GetAccountsData' . ucfirst($completedAccountInvoice['plugin']))) {
        $accountsData = civicrm_api4('AccountInvoice', $accountsDataActionName, [
          'where' => [
            ['id', '=', $completedAccountInvoice['id']]
          ]], 0);
        foreach ($accountsDataParamsToMap as $accountsDataParam => $paymentParam) {
          if (!empty($accountsData[$accountsDataParam])) {
            $paymentCreateParams[$paymentParam] = $accountsData[$accountsDataParam];
            $paymentGetWhereParams[] = [$paymentParam, '=', $accountsData[$accountsDataParam]];
          }
        }
      }
      else {
        // We should retrieve this from accounts data. But accounts extension has not implemented
        //   AccountInvoice::getAccountsData{plugin} so we have to assume it is completed.
        $accountsData = ['invoice_contribution_status_name' => 'Completed'];
      }

      try {
        if ($accountsData['invoice_contribution_status_name'] === 'Completed') {
          // Check we don't already have an existing payment recorded (or we don't have any params to check with)
          if (empty($paymentGetWhereParams)
            || empty(Payment::get(FALSE)
              ->setWhere($paymentGetWhereParams)
              ->execute()
              ->first()
            )) {
            // We don't have an existing payment recorded, so record one.
            Payment::create(FALSE)
              ->setValues($paymentCreateParams)
              ->execute();
          }
          else {
            \Civi::log()->warning('AccountInvoice::completeContributionFromAccountsStatus: Contribution ID: ' . $paymentCreateParams['contribution_id'] . ' is not Completed but payment has been recorded!');
          }
        }
      }
      catch (CRM_Core_Exception $e) {
        // CiviCRM failed to complete the contribution.
        $error = 'AccountSync completeContributionFromAccountsStatus failed: ' . $e->getMessage();
        AccountInvoice::update(FALSE)
          ->addValue('error_data', json_encode([$error]))
          ->addValue('is_error_resolved', FALSE)
          ->addWhere('id', '=', $completedAccountInvoice['id'])
          ->execute();
      }
    }
  }

  /**
   * Cancel contribution in Civi based on Xero Status.
   *
   * @todo - I don't believe this will adequately cancel related entities
   *
   * @return void
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  public static function cancelContributionFromAccountsStatus(): void {
    $cancelledAccountInvoices = AccountInvoice::get(FALSE)
      ->addSelect('contribution_id', 'contribution_id.contribution_status_id:name')
      ->addJoin('Contribution AS contribution', 'LEFT')
      ->addWhere('contribution_id', 'IS NOT EMPTY')
      ->addWhere('contribution_id.contribution_status_id:name', '!=', 'Cancelled')
      ->addWhere('accounts_status_id:name', '=', 'cancelled')
      ->execute()
      ->indexBy('id')
      ->column('contribution_id');

    Contribution::update(FALSE)
      ->addValue('contribution_status_id:name', 'Cancelled')
      ->addWhere('id', 'IN', $cancelledAccountInvoices)
      ->execute();
  }

  /**
   * Get the financial_contact from the financial type id.
   *
   * @param int $financialTypeID
   *
   * @return mixed
   */
  public static function getAccountsContact($financialTypeID) {
    static $contacts = [];
    if (empty($contacts[$financialTypeID])) {
      $accountingCode = self::getAccountCode($financialTypeID);
      $contacts[$financialTypeID] = CRM_Core_DAO::singleValueQuery(
        "SELECT contact_id FROM civicrm_financial_account
         WHERE accounting_code = %1
        ",
        [1 => [$accountingCode, 'String']]
      );
    }
    return $contacts[$financialTypeID];
  }

  /**
   * Get the accounting code from the financial type id.
   *
   * @param int $financialTypeID *
   *
   * @return string
   * @throws \CRM_Core_Exception
   */
  public static function getAccountCode($financialTypeID) {
    static $codes = [];
    if (!in_array($financialTypeID, $codes)) {
      $codes[$financialTypeID] = CRM_Financial_BAO_FinancialAccount::getAccountingCode($financialTypeID);
    }
    if ($codes[$financialTypeID] === NULL) {
      throw new CRM_Core_Exception("No Income Account code configured for financial type $financialTypeID");
    }
    return $codes[$financialTypeID];
  }

  /**
   * Get the options for the receipting setting.
   *
   * @return string[]
   */
  public static function receiptOptions(): array {
    return [
      'no_override' => 'No override',
      'send' => 'Send',
      'do_not_send' => 'Do not send',
    ];
  }

  /**
   * Get the options for the receipting setting.
   *
   * @return string[]
   */
  public static function getAccountStatuses(): array {
    return [
      ['id' => 0, 'name' => 'unknown', 'label' => E::ts('Unknown')],
      ['id' => 1, 'name' => 'completed', 'label' => E::ts('Completed')],
      ['id' => 2, 'name' => 'pending', 'label' => E::ts('Pending')],
      ['id' => 3, 'name' => 'cancelled', 'label' => E::ts('Cancelled')],
    ];
  }

}
