<?php

use Civi\Api4\AccountContact;
use Civi\Api4\AccountInvoice;
use Civi\Api4\Address;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\Email;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for the "did anything actually change" guard in
 * accountsync_civicrm_post()/accountsync_civicrm_pre().
 *
 * Background: CiviCRM's hook_civicrm_post fires whenever a tracked entity
 * is saved, even if the save didn't change any field value (e.g. a routine
 * resave by an unrelated scheduled job, such as address geocoding retries
 * or CiviMail bounce processing touching an Email record). Without a
 * real-change check, accountsync would flag the linked contact's
 * AccountContact row (accounts_needs_update = 1) - or, for a Contribution,
 * its AccountInvoice row - on every such resave, regardless of whether
 * there's anything new to push to the accounts package. This is what
 * caused a stable set of already-synced contacts/invoices to be silently
 * re-queued for push every day with no user-visible edit ever having
 * happened.
 *
 * There are two structurally separate trigger points in
 * accountsync_civicrm_post() with the same defect, covered here
 * separately: the Contact/Email/Phone/Address -> AccountContact trigger
 * (the testEmail, testAddress and testContact methods below), and the
 * Contribution -> AccountInvoice trigger (the testContribution methods
 * below).
 *
 * @group headless
 */
class PostHookChangeDetectionTest extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  use EntityTrait;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * hook_civicrm_accountsync_plugins - registers 'xero' as the only enabled
   * plugin, matching what nz.co.fuzion.civixero would register in
   * production. Without at least one enabled plugin,
   * _accountsync_create_account_contact() is a no-op (its per-plugin loop
   * never executes), which would make every test in this file pass for the
   * wrong reason.
   */
  public function hook_civicrm_accountsync_plugins(&$plugins) {
    $plugins[] = 'xero';
  }

  /**
   * Create an individual contact.
   *
   * @param array $values
   * @param string $identifier
   *
   * @return int
   */
  private function createIndividual(array $values = [], string $identifier = 'individual_0'): int {
    return (int) $this->createTestEntity('Contact', array_merge([
      'contact_type' => 'Individual',
      'first_name' => 'Anthony',
      'last_name' => 'Anderson',
    ], $values), $identifier)['id'];
  }

  /**
   * Create a primary Home email for the contact.
   *
   * @param int $contactID
   * @param string $email
   *
   * @return int
   */
  private function createEmail(int $contactID, string $email): int {
    return (int) $this->createTestEntity('Email', [
      'contact_id' => $contactID,
      'email' => $email,
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
    ])['id'];
  }

  /**
   * Update an Email with only the given values.
   *
   * @param int $emailID
   * @param array $values
   */
  private function updateEmail(int $emailID, array $values): void {
    Email::update(FALSE)
      ->addWhere('id', '=', $emailID)
      ->setValues($values)
      ->execute();
  }

  /**
   * Create a primary Home address for the contact.
   *
   * @param int $contactID
   * @param array $values
   *
   * @return int
   */
  private function createAddress(int $contactID, array $values): int {
    return (int) $this->createTestEntity('Address', array_merge([
      'contact_id' => $contactID,
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
    ], $values))['id'];
  }

  /**
   * Update an Address with only the given values.
   *
   * @param int $addressID
   * @param array $values
   */
  private function updateAddress(int $addressID, array $values): void {
    Address::update(FALSE)
      ->addWhere('id', '=', $addressID)
      ->setValues($values)
      ->execute();
  }

  /**
   * Create a contact plus an AccountContact row representing a contact
   * that has already been synced and is not currently queued for update.
   *
   * @param int $contactID
   *
   * @return int
   *   The AccountContact id.
   */
  private function createSyncedAccountContact(int $contactID): int {
    return (int) $this->createTestEntity('AccountContact', [
      'contact_id' => $contactID,
      'plugin' => 'xero',
      'connector_id' => 0,
      'accounts_contact_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
      'accounts_needs_update' => FALSE,
    ])['id'];
  }

  private function getAccountsNeedsUpdate(int $accountContactID): int {
    return (int) AccountContact::get(FALSE)
      ->addWhere('id', '=', $accountContactID)
      ->execute()->single()['accounts_needs_update'];
  }

  /**
   * A no-op resave of an Email (identical field values, as a background
   * job doing an unconditional resave would produce) must NOT re-flag an
   * already-synced contact for update.
   */
  public function testEmailNoOpResaveDoesNotFlagContactForUpdate(): void {
    $contactID = $this->createIndividual();
    $emailID = $this->createEmail($contactID, 'unchanged@example.org');
    $accountContactID = $this->createSyncedAccountContact($contactID);

    // Resave with exactly the same values - e.g. a scheduled job that
    // touches the row (bounce processing, etc.) without actually changing
    // anything relevant to accounts sync.
    $this->updateEmail($emailID, [
      'contact_id' => $contactID,
      'email' => 'unchanged@example.org',
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
    ]);

    $this->assertEquals(0, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A real change to an Email's address must still flag the contact for
   * update, exactly as before this fix.
   */
  public function testEmailRealChangeFlagsContactForUpdate(): void {
    $contactID = $this->createIndividual();
    $emailID = $this->createEmail($contactID, 'old@example.org');
    $accountContactID = $this->createSyncedAccountContact($contactID);

    $this->updateEmail($emailID, [
      'contact_id' => $contactID,
      'email' => 'new@example.org',
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
    ]);

    $this->assertEquals(1, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A no-op resave of an Address must NOT re-flag an already-synced
   * contact for update. This is the specific case that a recurring
   * "retry failed geocodes" job would trigger every run for any address
   * that can never successfully geocode.
   */
  public function testAddressNoOpResaveDoesNotFlagContactForUpdate(): void {
    $contactID = $this->createIndividual();
    $addressValues = [
      'street_address' => '123 Test Street',
      'city' => 'Perth',
      'postal_code' => '6000',
    ];
    $addressID = $this->createAddress($contactID, $addressValues);
    $accountContactID = $this->createSyncedAccountContact($contactID);

    $this->updateAddress($addressID, $addressValues + [
      'contact_id' => $contactID,
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
    ]);

    $this->assertEquals(0, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A real change to an Address must still flag the contact for update,
   * exactly as before this fix.
   */
  public function testAddressRealChangeFlagsContactForUpdate(): void {
    $contactID = $this->createIndividual();
    $addressID = $this->createAddress($contactID, [
      'street_address' => '123 Test Street',
      'city' => 'Perth',
      'postal_code' => '6000',
    ]);
    $accountContactID = $this->createSyncedAccountContact($contactID);

    $this->updateAddress($addressID, [
      'contact_id' => $contactID,
      'location_type_id:name' => 'Home',
      'is_primary' => TRUE,
      'street_address' => '456 New Street',
      'city' => 'Perth',
      'postal_code' => '6000',
    ]);

    $this->assertEquals(1, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A no-op resave of the Contact itself (e.g. re-saving with identical
   * name fields) must NOT re-flag an already-synced contact for update.
   */
  public function testContactNoOpResaveDoesNotFlagContactForUpdate(): void {
    $contactID = $this->createIndividual([
      'first_name' => 'Jane',
      'last_name' => 'Citizen',
    ]);
    $accountContactID = $this->createSyncedAccountContact($contactID);

    Contact::update(FALSE)
      ->addWhere('id', '=', $contactID)
      ->setValues([
        'first_name' => 'Jane',
        'last_name' => 'Citizen',
      ])
      ->execute();

    $this->assertEquals(0, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A real change to the Contact's name must still flag it for update,
   * exactly as before this fix.
   */
  public function testContactRealChangeFlagsContactForUpdate(): void {
    $contactID = $this->createIndividual([
      'first_name' => 'Jane',
      'last_name' => 'Citizen',
    ]);
    $accountContactID = $this->createSyncedAccountContact($contactID);

    Contact::update(FALSE)
      ->addWhere('id', '=', $contactID)
      ->setValues([
        'first_name' => 'Janet',
        'last_name' => 'Citizen',
      ])
      ->execute();

    $this->assertEquals(1, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * A no-op resave of an Email that OMITS one of the tracked fields (here,
   * is_primary) from its own params must still not be misread as a real
   * change. Regression test for a bug caught in CI review: the "after"
   * value used to be read straight off hook_civicrm_post's $objectRef,
   * which only carries whatever fields were present in that save's own
   * params - not a full row - so an omitted field read as NULL there and
   * was wrongly compared against its real (non-empty) "before" value.
   * Fixed by re-fetching the saved record via API instead of trusting
   * $objectRef. See testContributionNoOpResaveOmittingATrackedFieldDoesNotFlagInvoiceForUpdate()
   * for the invoice-side counterpart, which is what CI actually caught.
   */
  public function testEmailNoOpResaveOmittingATrackedFieldDoesNotFlagContactForUpdate(): void {
    $contactID = $this->createIndividual();
    $emailID = $this->createEmail($contactID, 'unchanged@example.org');
    $accountContactID = $this->createSyncedAccountContact($contactID);

    // Deliberately omit is_primary and location_type_id here - a partial
    // update that doesn't touch them, not a change to them.
    $this->updateEmail($emailID, [
      'contact_id' => $contactID,
      'email' => 'unchanged@example.org',
    ]);

    $this->assertEquals(0, $this->getAccountsNeedsUpdate($accountContactID));
  }

  /**
   * Creating a brand new Contact, Email, Phone or Address (an 'edit'/
   * 'update' op does not apply - there is no "before" state to compare
   * against) must always be treated as a real change. This guards against
   * the "did it change" check accidentally suppressing legitimate creates.
   * Tested directly against the function rather than end-to-end: whether
   * a plain new Contact actually gets auto-queued for sync also depends on
   * the (separately configurable, and cached per test run)
   * account_sync_queue_contacts setting, which isn't what this guard is
   * about.
   */
  public function testNewEntityCreationAlwaysReportsChanged(): void {
    $this->assertTrue(_accountsync_entity_has_relevant_change('contact', 'create', 'Contact', 999999));
    $this->assertTrue(_accountsync_entity_has_relevant_change('contact', 'restore', 'Contact', 999999));
  }

  /**
   * _accountsync_entity_has_relevant_change() must fail "open" (assume
   * changed) when no pre-save snapshot was captured for the given entity
   * id - e.g. because hook_civicrm_pre never ran for it in this request.
   * This is what keeps the optimisation safe: it can only ever suppress
   * an unnecessary flag, never miss a real one.
   */
  public function testChangeDetectionFailsSafeWithNoCapturedSnapshot(): void {
    $this->assertTrue(
      _accountsync_entity_has_relevant_change('contact', 'edit', 'Email', 999999)
    );
  }

  /**
   * Entities we don't have a known sync-relevant field list for (e.g.
   * Contribution) are always treated as changed - the "did it change"
   * optimisation only applies to Contact/Email/Phone/Address.
   */
  public function testChangeDetectionAlwaysTrueForUnknownEntityType(): void {
    $this->assertTrue(
      _accountsync_entity_has_relevant_change('contact', 'edit', 'Contribution', 999999)
    );
  }

  /**
   * Regression test for a bug flagged in review: an unrecognised $purpose
   * used to fall through to indexing a missing array key, which is a
   * silent NULL (with only a PHP warning) in production but a hard failure
   * under PHPUnit's convertWarningsToExceptions. Fixed by validating
   * $purpose explicitly and throwing a clear, immediately-attributed
   * exception - every real call site only ever passes a literal 'contact'
   * or 'invoice', so this can only fire on a future typo, and should fail
   * loudly and obviously when it does rather than silently misbehaving.
   */
  public function testGetSyncRelevantFieldsThrowsOnUnrecognisedPurpose(): void {
    $this->expectException(\InvalidArgumentException::class);
    _accountsync_get_sync_relevant_fields('not-a-real-purpose');
  }

  /**
   * Regression test for a bug flagged in review: the pre-save snapshot
   * used to be stored in a static registry keyed by purpose+entity+id.
   * Two overlapping saves of the same entity id (e.g. a nested save
   * starting and finishing while an outer save's own hook_civicrm_post is
   * still pending) would then either clobber each other's snapshot (the
   * original single-slot version) or, once fixed with a stack, silently
   * assume the pre/post pairs are always strictly nested (LIFO) - which
   * isn't guaranteed and was flagged again in a later review pass.
   *
   * Fixed by stashing the snapshot directly on the same $params array
   * hook_civicrm_pre() received, which CiviCRM threads through unchanged to
   * hook_civicrm_post()'s 5th argument for every entity accountsync tracks.
   * That leaves no shared state at all to clobber or mis-pair: this test
   * captures into two independent $params arrays for the same entity id and
   * confirms each reads back its own value regardless of the other, with no
   * ordering assumption involved.
   */
  public function testCaptureAndCheckAreScopedToTheirOwnParamsArrayNotSharedState(): void {
    $contactID = $this->createIndividual();
    $emailID = $this->createEmail($contactID, 'first@example.org');

    // Two "saves" of the same email id capture into their OWN $params
    // array, exactly as two real overlapping saves each get their own.
    $paramsA = [];
    _accountsync_capture_pre_save_values('contact', 'edit', 'Email', $emailID, $paramsA);
    $paramsB = [];
    _accountsync_capture_pre_save_values('contact', 'edit', 'Email', $emailID, $paramsB);

    $this->assertEquals('first@example.org', $paramsA['_accountsync_before']['contact']['email']);
    $this->assertEquals('first@example.org', $paramsB['_accountsync_before']['contact']['email']);

    $this->updateEmail($emailID, [
      'contact_id' => $contactID,
      'email' => 'second@example.org',
    ]);

    // Reading back via either $params array reports the same (real)
    // change, in whichever order they're checked - neither read consumes
    // or disturbs the other's snapshot.
    $this->assertTrue(_accountsync_entity_has_relevant_change('contact', 'edit', 'Email', $emailID, $paramsB));
    $this->assertTrue(_accountsync_entity_has_relevant_change('contact', 'edit', 'Email', $emailID, $paramsA));
  }

  /**
   * Regression test for a bug flagged in review: hook_civicrm_pre() used to
   * unconditionally capture a "before" snapshot even when
   * accountsync_civicrm_post() was about to bail out before ever reading it
   * (the PR #62 case: an accounts provider creating a Contribution in
   * CiviCRM). With the snapshot stored in a static registry, that capture
   * was never cleaned up - a leak for the lifetime of the request. Now that
   * the snapshot lives on $params itself, a stray capture can no longer
   * leak (it dies with that array), but the capture is still pointless
   * work, so accountsync_civicrm_pre() skips it outright when it can tell
   * accountsync_civicrm_post() won't read it.
   */
  public function testPreHookSkipsCaptureWhenPostHookIsSuppressed(): void {
    $contactID = $this->createIndividual();
    $emailID = $this->createEmail($contactID, 'first@example.org');

    \Civi::$statics['data.accountsync.createcontribution']['createnew'] = FALSE;
    try {
      $params = ['id' => $emailID, 'contact_id' => $contactID, 'email' => 'second@example.org'];
      accountsync_civicrm_pre('edit', 'Email', $emailID, $params);
    }
    finally {
      unset(\Civi::$statics['data.accountsync.createcontribution']);
    }

    $this->assertArrayNotHasKey('_accountsync_before', $params);
  }

  /**
   * Create a Contribution eligible for invoice creation (per the default
   * account_sync_push_contribution_status setting: Completed/Pending,
   * non-test, non-zero amount).
   *
   * @param int $contactID
   * @param array $overrides
   *
   * @return array
   *   The created Contribution.
   */
  private function createEligibleContribution(int $contactID, array $overrides = []): array {
    return $this->createTestEntity('Contribution', array_merge($this->getEligibleContributionValues($contactID), $overrides));
  }

  /**
   * Values for an eligible contribution.
   *
   * @param int $contactID
   *
   * @return array
   */
  private function getEligibleContributionValues(int $contactID): array {
    return [
      'contact_id' => $contactID,
      'financial_type_id:name' => 'Donation',
      'contribution_status_id:name' => 'Completed',
      'total_amount' => 100,
      'receive_date' => '2024-01-01 00:00:00',
      'trxn_id' => 'TXN-1',
      'source' => 'Test Source',
    ];
  }

  /**
   * Update a Contribution with only the given values.
   *
   * @param int $contributionID
   * @param array $values
   */
  private function updateContribution(int $contributionID, array $values): void {
    Contribution::update(FALSE)
      ->addWhere('id', '=', $contributionID)
      ->setValues($values)
      ->execute();
  }

  /**
   * Create an AccountInvoice row representing a contribution that has
   * already been synced and is not currently queued for update. Updates
   * any row accountsync's own post hook may already have auto-created for
   * this contribution, rather than colliding with the unique index on
   * (contribution_id, connector_id, plugin).
   *
   * @param int $contributionID
   *
   * @return int
   *   The AccountInvoice id.
   */
  private function createSyncedAccountInvoice(int $contributionID): int {
    $existing = AccountInvoice::get(FALSE)
      ->addWhere('contribution_id', '=', $contributionID)
      ->addWhere('connector_id', '=', 0)
      ->addWhere('plugin', '=', 'xero')
      ->execute();
    $values = [
      'contribution_id' => $contributionID,
      'plugin' => 'xero',
      'connector_id' => 0,
      'accounts_invoice_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
      'accounts_needs_update' => FALSE,
    ];
    if ($existing->count() > 0) {
      $values['id'] = $existing->first()['id'];
    }
    return (int) AccountInvoice::save(FALSE)
      ->addRecord($values)
      ->execute()->single()['id'];
  }

  private function getInvoiceAccountsNeedsUpdate(int $accountInvoiceID): int {
    return (int) AccountInvoice::get(FALSE)
      ->addWhere('id', '=', $accountInvoiceID)
      ->execute()->single()['accounts_needs_update'];
  }

  /**
   * A no-op resave of a Contribution (identical field values, as a
   * background job doing an unconditional resave would produce) must NOT
   * re-flag an already-synced invoice for update. This is the invoice-side
   * counterpart of testEmailNoOpResaveDoesNotFlagContactForUpdate() - a
   * structurally separate code path in accountsync_civicrm_post() that had
   * the same "flags on every save, not just real changes" defect.
   */
  public function testContributionNoOpResaveDoesNotFlagInvoiceForUpdate(): void {
    $contactID = $this->createIndividual();
    $contribution = $this->createEligibleContribution($contactID);
    $accountInvoiceID = $this->createSyncedAccountInvoice((int) $contribution['id']);

    $this->updateContribution($contribution['id'], $this->getEligibleContributionValues($contactID));

    $this->assertEquals(0, $this->getInvoiceAccountsNeedsUpdate($accountInvoiceID));
  }

  /**
   * A no-op resave of a Contribution that OMITS one of the tracked fields
   * (here, currency) from its own params must still not be misread as a
   * real change. This is the exact bug caught in CI: the "after" value
   * used to be read straight off hook_civicrm_post's $objectRef, which
   * only carries whatever fields were present in that save's own params -
   * not a full row - so the omitted currency read as NULL there and was
   * wrongly compared against its real (non-empty) "before" value, making
   * every partial update look like a change. Fixed by re-fetching the
   * saved record via API instead of trusting $objectRef.
   */
  public function testContributionNoOpResaveOmittingATrackedFieldDoesNotFlagInvoiceForUpdate(): void {
    $contactID = $this->createIndividual();
    $contribution = $this->createEligibleContribution($contactID, ['currency' => 'AUD']);
    $accountInvoiceID = $this->createSyncedAccountInvoice((int) $contribution['id']);

    // Deliberately omit currency (and everything else not being asserted
    // on) here - a partial update that doesn't touch it, not a change to it.
    $this->updateContribution($contribution['id'], [
      'contact_id' => $contactID,
      'total_amount' => 100,
    ]);

    $this->assertEquals(0, $this->getInvoiceAccountsNeedsUpdate($accountInvoiceID));
  }

  /**
   * A real change to a Contribution's amount must still flag its invoice
   * for update, exactly as before this fix.
   */
  public function testContributionRealChangeFlagsInvoiceForUpdate(): void {
    $contactID = $this->createIndividual();
    $contribution = $this->createEligibleContribution($contactID);
    $accountInvoiceID = $this->createSyncedAccountInvoice((int) $contribution['id']);

    $this->updateContribution($contribution['id'], ['total_amount' => 150]);

    $this->assertEquals(1, $this->getInvoiceAccountsNeedsUpdate($accountInvoiceID));
  }

  /**
   * Reassigning a Contribution to a different contact, with no other
   * field changed, must still flag its invoice for update. Regression
   * test flagged in review: contact_id was missing from the invoice-side
   * relevant-fields list, so this exact case (amount/status/date/etc. all
   * unchanged, only contact_id different) would silently fail to queue the
   * invoice, leaving the accounts package pointing at the wrong contact.
   */
  public function testContributionContactReassignmentFlagsInvoiceForUpdate(): void {
    $originalContactID = $this->createIndividual();
    $newContactID = $this->createIndividual(['first_name' => 'Betty'], 'individual_1');
    $contribution = $this->createEligibleContribution($originalContactID);
    $accountInvoiceID = $this->createSyncedAccountInvoice((int) $contribution['id']);

    $this->updateContribution($contribution['id'], ['contact_id' => $newContactID]);

    $this->assertEquals(1, $this->getInvoiceAccountsNeedsUpdate($accountInvoiceID));
  }

  /**
   * Creating a brand new, eligible Contribution must still queue its
   * invoice for creation (an 'edit' op does not apply - there is no
   * "before" state to compare against), same as before this fix.
   */
  public function testNewContributionCreationStillQueuesInvoice(): void {
    $contactID = $this->createIndividual();
    $contribution = $this->createEligibleContribution($contactID);

    $accountInvoice = AccountInvoice::get(FALSE)
      ->addWhere('contribution_id', '=', $contribution['id'])
      ->addWhere('plugin', '=', 'xero')
      ->execute()->single();

    $this->assertTrue($accountInvoice['accounts_needs_update']);
  }

  /**
   * _accountsync_entity_has_relevant_change('invoice', ...) must fail
   * "open" (assume changed) when no pre-save snapshot was captured -
   * mirrors testChangeDetectionFailsSafeWithNoCapturedSnapshot() for the
   * invoice side.
   */
  public function testInvoiceChangeDetectionFailsSafeWithNoCapturedSnapshot(): void {
    $this->assertTrue(
      _accountsync_entity_has_relevant_change('invoice', 'edit', 'Contribution', 999999)
    );
  }

  /**
   * LineItem is deliberately not covered by the invoice-side "did it
   * change" field list (see _accountsync_get_sync_relevant_fields()) - it
   * only appears via an internal per-connector substitution, so it's
   * always treated as changed, same as before this fix.
   */
  public function testInvoiceChangeDetectionAlwaysTrueForUnknownEntityType(): void {
    $this->assertTrue(
      _accountsync_entity_has_relevant_change('invoice', 'edit', 'LineItem', 999999)
    );
  }

}
