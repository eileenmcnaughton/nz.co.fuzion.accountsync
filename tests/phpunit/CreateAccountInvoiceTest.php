<?php

use Civi\Api4\AccountInvoice;
use Civi\Api4\Contribution;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class CreateAccountInvoiceTest extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  use EntityTrait;

  /**
   * Should AccountInvoice writes be sabotaged? Set per test.
   *
   * @var bool
   */
  private $breakAccountInvoiceWrites = FALSE;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Without at least one enabled plugin _accountsync_create_account_invoice()
   * is a no-op (its per-plugin loop never executes), which would make these
   * tests pass for the wrong reason.
   */
  public function hook_civicrm_accountsync_plugins(&$plugins) {
    $plugins[] = 'xero';
  }

  /**
   * Simulate the AccountInvoice write failing.
   */
  public function hook_civicrm_pre($op, $objectName, $id, &$params) {
    if ($this->breakAccountInvoiceWrites && $objectName === 'AccountInvoice') {
      throw new CRM_Core_Exception('Simulated AccountInvoice write failure');
    }
  }

  private function createEligibleContribution(): array {
    $contactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Anthony',
      'last_name' => 'Anderson',
    ])['id'];
    return $this->createTestEntity('Contribution', [
      'contact_id' => $contactID,
      'financial_type_id:name' => 'Donation',
      'contribution_status_id:name' => 'Completed',
      'total_amount' => 100,
      'receive_date' => '2024-01-01 00:00:00',
    ]);
  }

  /**
   * A new eligible Contribution gets an AccountInvoice flagged for sync.
   */
  public function testContributionQueuesInvoiceForSync(): void {
    $contribution = $this->createEligibleContribution();

    $accountInvoice = AccountInvoice::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addWhere('plugin', '=', 'xero')
      ->execute()->single();

    $this->assertTrue($accountInvoice['accounts_needs_update']);
  }

  /**
   * A failure flagging the AccountInvoice must not take the contribution down
   * with it - the payment the user made is what matters, the sync flag can be
   * recovered later.
   */
  public function testAccountInvoiceWriteFailureDoesNotLoseTheContribution(): void {
    $this->breakAccountInvoiceWrites = TRUE;
    $contribution = $this->createEligibleContribution();
    $this->breakAccountInvoiceWrites = FALSE;

    $persisted = Contribution::get(FALSE)
      ->addWhere('id', '=', $contribution['id'])
      ->execute()->single();
    $this->assertEquals(100, $persisted['total_amount']);
    $this->assertCount(0, AccountInvoice::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->execute());
  }

}
