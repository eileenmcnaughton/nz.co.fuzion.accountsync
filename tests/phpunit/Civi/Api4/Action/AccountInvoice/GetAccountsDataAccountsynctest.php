<?php

namespace Civi\Api4\Action\AccountInvoice;

use Civi\Api4\Generic\DAOGetAction;
use Civi\Api4\Generic\Result;

/**
 * Accounts data for the test plugin 'accountsynctest'.
 *
 * Returns the AccountInvoice's accounts_data JSON as the standard keys, so a
 * test controls exactly what completeContributionFromAccountsStatus() sees.
 */
class GetAccountsDataAccountsynctest extends DAOGetAction {

  public function _run(Result $result) {
    $this->addWhere('plugin', '=', 'accountsynctest');
    parent::_run($result);
    $rows = [];
    foreach ($result as $row) {
      $rows[] = ['account_invoice_id' => $row['id'], 'contribution_id' => $row['contribution_id']]
        + json_decode($row['accounts_data'], TRUE);
    }
    $result->exchangeArray($rows);
  }

}
