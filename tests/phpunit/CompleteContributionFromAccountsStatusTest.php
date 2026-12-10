<?php

use Civi\Api4\AccountInvoice;
use Civi\Api4\Contribution;
use Civi\Api4\Payment;
use Civi\Test\Api3TestTrait;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\ContactTestTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * AccountInvoice.update_contribution with accounts status "completed".
 *
 * Uses the 'accountsynctest' plugin, whose accounts data action
 * (tests/phpunit/Civi/Api4/Action/AccountInvoice/GetAccountsDataAccountsynctest.php)
 * returns each AccountInvoice's accounts_data as given.
 *
 * @group headless
 */
class CompleteContributionFromAccountsStatusTest extends TestCase implements HeadlessInterface, TransactionalInterface {

  use Api3TestTrait;
  use ContactTestTrait;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Each invoice's payment carries only its own accounts data.
   */
  public function testPaymentDoesNotTakeThePreviousInvoicesReference(): void {
    $contactID = $this->individualCreate();
    $first = $this->createCompletedAccountInvoice($contactID, [
      'invoice_id' => 'INV-FIRST',
      'total_amount' => 100,
      'paid_date' => '2026-01-05 00:00:00',
      'invoice_contribution_status_name' => 'Completed',
    ]);
    $second = $this->createCompletedAccountInvoice($contactID, [
      'total_amount' => 100,
      'paid_date' => '2026-01-06 00:00:00',
      'invoice_contribution_status_name' => 'Completed',
    ]);

    $this->runCompleteJob();

    $this->assertSame(['INV-FIRST'], $this->getPayments($first['contribution_id'])->column('order_reference'));
    $this->assertSame([NULL], $this->getPayments($second['contribution_id'])->column('order_reference'));
  }

  /**
   * An invoice whose payment is already recorded gets no second payment,
   * wherever it falls in the run.
   */
  public function testNoDuplicatePaymentWhenPaymentAlreadyRecorded(): void {
    $contactID = $this->individualCreate();
    $first = $this->createCompletedAccountInvoice($contactID, [
      'invoice_id' => 'INV-FIRST',
      'total_amount' => 100,
      'paid_date' => '2026-01-05 00:00:00',
      'invoice_contribution_status_name' => 'Completed',
    ]);
    $second = $this->createCompletedAccountInvoice($contactID, [
      'invoice_id' => 'INV-SECOND',
      'total_amount' => 100,
      'paid_date' => '2026-01-06 00:00:00',
      'invoice_contribution_status_name' => 'Completed',
    ]);
    Payment::create(FALSE)
      ->setValues([
        'contribution_id' => $second['contribution_id'],
        'total_amount' => 100,
        'trxn_date' => '2026-01-06 00:00:00',
        'order_reference' => 'INV-SECOND',
      ])
      ->execute();
    // Payment::create() completes the contribution; put it back to Pending,
    // the state the job's duplicate-payment check exists for.
    CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id = %2', [
      1 => [CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Pending'), 'Integer'],
      2 => [$second['contribution_id'], 'Integer'],
    ]);

    $this->runCompleteJob();

    $this->assertCount(1, $this->getPayments($first['contribution_id']));
    $this->assertCount(1, $this->getPayments($second['contribution_id']));
  }

  private function createCompletedAccountInvoice(int $contactID, array $accountsData): array {
    $contribution = Contribution::create(FALSE)
      ->setValues([
        'contact_id' => $contactID,
        'financial_type_id:name' => 'Donation',
        'contribution_status_id:name' => 'Pending',
        'total_amount' => 100,
        'receive_date' => '2026-01-01 00:00:00',
      ])
      ->execute()
      ->single();
    return AccountInvoice::create(FALSE)
      ->setValues([
        'plugin' => 'accountsynctest',
        'contribution_id' => $contribution['id'],
        'accounts_status_id:name' => 'completed',
        'accounts_data' => json_encode($accountsData),
      ])
      ->execute()
      ->single();
  }

  private function runCompleteJob(): void {
    $this->callAPISuccess('AccountInvoice', 'update_contribution', [
      'accounts_status_id' => CRM_Core_PseudoConstant::getKey('CRM_Accountsync_BAO_AccountInvoice', 'accounts_status_id', 'completed'),
    ]);
  }

  private function getPayments(int $contributionID): \Civi\Api4\Generic\Result {
    return Payment::get(FALSE)
      ->addWhere('contribution_id', '=', $contributionID)
      ->execute();
  }

}
