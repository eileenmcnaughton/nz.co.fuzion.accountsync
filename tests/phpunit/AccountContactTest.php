<?php

use Civi\Api4\AccountContact;
use Civi\Test;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the AccountContact entity.
 *
 * @group headless
 */
class AccountContactTest extends TestCase implements HeadlessInterface, TransactionalInterface {

  use EntityTrait;

  public function setUpHeadless(): CiviEnvBuilder {
    return Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Test create, update, get and delete.
   */
  public function testActions(): void {
    $contactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Anthony',
      'last_name' => 'Anderson',
    ])['id'];
    $id = $this->createTestEntity('AccountContact', [
      'contact_id' => $contactID,
      'accounts_display_name' => 'ballerina',
    ])['id'];

    $created = AccountContact::get(FALSE)
      ->addWhere('id', '=', $id)
      ->execute()->single();
    $this->assertEquals('ballerina', $created['accounts_display_name']);
    $this->assertEquals($contactID, $created['contact_id']);

    AccountContact::update(FALSE)
      ->addWhere('id', '=', $id)
      ->addValue('last_sync_date', '2024-01-01')
      ->execute();
    $updated = AccountContact::get(FALSE)
      ->addWhere('id', '=', $id)
      ->execute()->single();
    $this->assertEquals('2024-01-01 00:00:00', $updated['last_sync_date']);
    $this->assertEquals('ballerina', $updated['accounts_display_name']);

    AccountContact::delete(FALSE)
      ->addWhere('id', '=', $id)
      ->execute();
    $this->assertCount(0, AccountContact::get(FALSE)
      ->addWhere('id', '=', $id)
      ->execute());
  }

  /**
   * savesuggestions must only link unlinked rows.
   *
   * An already-linked accounts contact whose name matches a different
   * CiviCRM contact must not be re-pointed at that contact.
   */
  public function testSaveSuggestionsDoesNotRelinkLinkedContacts(): void {
    $linkedContactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Anthony',
      'last_name' => 'Anderson',
    ], 'linked')['id'];
    $sameNameContactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Jane',
      'last_name' => 'Doe',
    ], 'same_name')['id'];
    $linkedID = $this->createTestEntity('AccountContact', [
      'contact_id' => $linkedContactID,
      'plugin' => 'xero',
      'accounts_contact_id' => 'linked-xero-id',
      'accounts_display_name' => 'Jane Doe',
    ], 'linked')['id'];
    $unlinkedID = $this->createTestEntity('AccountContact', [
      'plugin' => 'xero',
      'accounts_contact_id' => 'unlinked-xero-id',
      'accounts_display_name' => 'Jane Doe',
    ], 'unlinked')['id'];

    civicrm_api3('AccountContact', 'savesuggestions', ['suggestion_type' => 'link_contact']);

    $accountContacts = AccountContact::get(FALSE)
      ->addWhere('id', 'IN', [$linkedID, $unlinkedID])
      ->execute()->indexBy('id');
    $this->assertEquals($linkedContactID, $accountContacts[$linkedID]['contact_id']);
    $this->assertEquals($sameNameContactID, $accountContacts[$unlinkedID]['contact_id']);
  }

  /**
   * Test the key field metadata derived from schema/AccountContact.entityType.php.
   */
  public function testGetFields(): void {
    // default_value is only populated for the create action.
    $fields = (array) AccountContact::getFields(FALSE)
      ->setAction('create')
      ->setLoadOptions(FALSE)
      ->execute()
      ->indexBy('name');

    $expected = [
      'id' => ['data_type' => 'Integer', 'readonly' => TRUE],
      'contact_id' => ['data_type' => 'Integer', 'readonly' => FALSE, 'fk_entity' => 'Contact'],
      'accounts_contact_id' => ['data_type' => 'String', 'readonly' => FALSE],
      'accounts_display_name' => ['data_type' => 'String', 'readonly' => TRUE],
      'last_sync_date' => ['data_type' => 'Timestamp', 'readonly' => TRUE],
      'accounts_modified_date' => ['data_type' => 'Timestamp', 'readonly' => TRUE],
      'accounts_data' => ['data_type' => 'Text', 'readonly' => TRUE],
      'error_data' => ['data_type' => 'Text', 'readonly' => TRUE],
      'accounts_needs_update' => ['data_type' => 'Boolean', 'readonly' => FALSE, 'default_value' => TRUE],
      'connector_id' => ['data_type' => 'Integer', 'readonly' => TRUE, 'default_value' => 0],
      'plugin' => ['data_type' => 'String', 'readonly' => TRUE],
      'do_not_sync' => ['data_type' => 'Boolean', 'readonly' => FALSE, 'default_value' => FALSE],
      'is_error_resolved' => ['data_type' => 'Boolean', 'readonly' => FALSE, 'default_value' => FALSE],
    ];
    $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($fields));
    foreach ($expected as $fieldName => $expectedSpec) {
      $this->assertEquals($expectedSpec, array_intersect_key($fields[$fieldName], $expectedSpec), $fieldName);
    }
  }

}
