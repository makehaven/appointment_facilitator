<?php

namespace Drupal\Tests\appointment_facilitator\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;

/**
 * Verifies checkout appointments create and sync tool reservations.
 *
 * @group appointment_facilitator
 */
class AppointmentReservationSyncTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'options',
    'node',
    'taxonomy',
    'datetime',
    'datetime_range',
    'appointment_facilitator',
    'makerspace_reservations',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'appointment_facilitator']);

    foreach ([
      'appointment' => 'Appointment',
      'reservation' => 'Reservation',
      'item' => 'Item',
      'badge_request' => 'Badge request',
    ] as $type => $label) {
      if (!NodeType::load($type)) {
        NodeType::create([
          'type' => $type,
          'name' => $label,
        ])->save();
      }
    }

    if (!Vocabulary::load('badges')) {
      Vocabulary::create([
        'vid' => 'badges',
        'name' => 'Badges',
      ])->save();
    }

    $this->ensureEntityReferenceField('appointment', 'field_appointment_badges', 'taxonomy_term');
    $this->ensureListField('appointment', 'field_appointment_purpose', [
      'informational' => 'General Informational (no badge)',
      'checkout' => 'Badge Checkout',
    ]);
    $this->ensureListField('appointment', 'field_appointment_status', [
      'scheduled' => 'scheduled',
      'canceled' => 'canceled',
      'requested' => 'Requested',
      'declined' => 'Declined',
    ]);
    $this->ensureDateRangeField('appointment', 'field_appointment_timerange');
    $this->ensureEntityReferenceField('item', 'field_member_badges', 'taxonomy_term');
    // The conflict checker walks the item hierarchy through this field.
    $this->ensureEntityReferenceField('item', 'field_item_set', 'node');
    // The prerequisite gate looks up the booking member's badge records.
    $this->ensureEntityReferenceField('badge_request', 'field_member_to_badge', 'user');
    $this->ensureEntityReferenceField('badge_request', 'field_badge_requested', 'taxonomy_term');

    $this->ensureEntityReferenceField('reservation', 'field_reservation_asset', 'node');
    $this->ensureEntityReferenceField('reservation', 'field_source_appointment', 'node');
    $this->ensureDateRangeField('reservation', 'field_reservation_time_range');
    $this->ensureStringField('reservation', 'field_reservation_status');
    // As on live: 'badge' is offered, so checkout reservations use it.
    $this->ensureListField('reservation', 'field_reservation_purpose', [
      'personal' => 'Personal',
      'badge' => 'Badge checkout',
      'education' => 'Education',
    ]);

    // The fixtures use UTC strings; keep the site in UTC so they are not
    // shifted by the kernel test default (Australia/Sydney).
    $this->config('system.date')->set('timezone.default', 'UTC')->save();
  }

  /**
   * Ensures a checkout appointment creates and updates a linked reservation.
   */
  public function testCheckoutAppointmentCreatesAndUpdatesReservation(): void {
    $member = User::create([
      'name' => 'badging_member',
      'mail' => 'badging-member@example.com',
      'status' => 1,
    ]);
    $member->save();

    $badge = Term::create([
      'vid' => 'badges',
      'name' => 'Panel Saw',
    ]);
    $badge->save();

    $tool = Node::create([
      'type' => 'item',
      'title' => 'Panel Saw',
      'status' => 1,
      'field_member_badges' => [['target_id' => $badge->id()]],
    ]);
    $tool->save();

    $appointment = Node::create([
      'type' => 'appointment',
      'uid' => (int) $member->id(),
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'scheduled',
      'field_appointment_timerange' => [[
        'value' => '2026-03-11T19:00:00',
        'end_value' => '2026-03-11T20:00:00',
      ]],
    ]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);

    $reservations = $this->loadLinkedReservations((int) $appointment->id());
    $this->assertCount(1, $reservations, 'A linked reservation was created.');

    /** @var \Drupal\node\Entity\Node $reservation */
    $reservation = reset($reservations);
    $this->assertSame((int) $tool->id(), (int) $reservation->get('field_reservation_asset')->target_id);
    $this->assertSame('confirmed', (string) $reservation->get('field_reservation_status')->value);
    $this->assertSame('badge', (string) $reservation->get('field_reservation_purpose')->value);
    $this->assertSame((int) $member->id(), (int) $reservation->getOwnerId());
    $this->assertSame('2026-03-11T19:00:00', (string) $reservation->get('field_reservation_time_range')->value);
    $this->assertSame('2026-03-11T20:00:00', (string) $reservation->get('field_reservation_time_range')->end_value);

    $reservation_id = (int) $reservation->id();
    $appointment->set('field_appointment_timerange', [[
      'value' => '2026-03-11T19:30:00',
      'end_value' => '2026-03-11T20:30:00',
    ]]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);

    $reloaded = Node::load($reservation_id);
    $this->assertNotNull($reloaded, 'Linked reservation still exists after update.');
    $this->assertSame('2026-03-11T19:30:00', (string) $reloaded->get('field_reservation_time_range')->value);
    $this->assertSame('2026-03-11T20:30:00', (string) $reloaded->get('field_reservation_time_range')->end_value);
  }

  /**
   * Ensures cancelling the appointment cancels the linked reservation.
   */
  public function testCancelledAppointmentCancelsLinkedReservation(): void {
    $badge = Term::create([
      'vid' => 'badges',
      'name' => 'Drill Press',
    ]);
    $badge->save();

    $tool = Node::create([
      'type' => 'item',
      'title' => 'Drill Press',
      'status' => 1,
      'field_member_badges' => [['target_id' => $badge->id()]],
    ]);
    $tool->save();

    $appointment = Node::create([
      'type' => 'appointment',
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'scheduled',
      'field_appointment_timerange' => [[
        'value' => '2026-03-12T10:00:00',
        'end_value' => '2026-03-12T11:00:00',
      ]],
    ]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);

    $reservations = $this->loadLinkedReservations((int) $appointment->id());
    $this->assertCount(1, $reservations, 'Initial linked reservation was created.');

    /** @var \Drupal\node\Entity\Node $reservation */
    $reservation = reset($reservations);
    $appointment->set('field_appointment_status', 'canceled');
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);

    $reloaded = Node::load((int) $reservation->id());
    $this->assertSame('cancelled', (string) $reloaded->get('field_reservation_status')->value);
  }

  /**
   * A request holds no tool until it is accepted, and none once declined.
   */
  public function testOnRequestAppointmentReservesOnlyOnceAccepted(): void {
    [$badge, $tool] = $this->createBadgeWithTool('Wood Lathe');

    $appointment = Node::create([
      'type' => 'appointment',
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'requested',
      'field_appointment_timerange' => [[
        'value' => '2026-03-14T15:00:00',
        'end_value' => '2026-03-14T16:00:00',
      ]],
    ]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);
    $this->assertCount(0, $this->loadLinkedReservations((int) $appointment->id()), 'A request nobody has accepted holds no tool.');

    $appointment->set('field_appointment_status', 'scheduled');
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);
    $reservations = $this->loadLinkedReservations((int) $appointment->id());
    $this->assertCount(1, $reservations, 'Accepting the request reserves the tool.');
    $reservation = reset($reservations);
    $this->assertSame((int) $tool->id(), (int) $reservation->get('field_reservation_asset')->target_id);
    $this->assertSame('confirmed', (string) $reservation->get('field_reservation_status')->value);
  }

  /**
   * A declined request releases a reservation it was holding.
   */
  public function testDeclinedAppointmentCancelsLinkedReservation(): void {
    [$badge] = $this->createBadgeWithTool('Band Saw');

    $appointment = Node::create([
      'type' => 'appointment',
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'scheduled',
      'field_appointment_timerange' => [[
        'value' => '2026-03-15T15:00:00',
        'end_value' => '2026-03-15T16:00:00',
      ]],
    ]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);
    $reservations = $this->loadLinkedReservations((int) $appointment->id());
    $this->assertCount(1, $reservations);
    $reservation_id = (int) reset($reservations)->id();

    foreach (['requested', 'declined'] as $status) {
      $appointment->set('field_appointment_status', $status);
      $appointment->save();
      _appointment_facilitator_sync_tool_reservations($appointment);
      $this->assertSame('cancelled', (string) Node::load($reservation_id)->get('field_reservation_status')->value, "A $status appointment holds no tool.");
    }
  }

  /**
   * The conflict check reports another booking on the tool, not its own.
   */
  public function testToolConflictsReportsOtherReservationsOnly(): void {
    [$badge, $tool] = $this->createBadgeWithTool('Jointer');

    $appointment = Node::create([
      'type' => 'appointment',
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'requested',
      'field_appointment_timerange' => [[
        'value' => '2026-03-16T15:00:00',
        'end_value' => '2026-03-16T16:00:00',
      ]],
    ]);
    $appointment->save();
    $this->assertSame([], appointment_facilitator_tool_conflicts($appointment), 'A free tool has no conflicts.');

    // Someone else books the tool while the request is open.
    $other = Node::create([
      'type' => 'reservation',
      'title' => 'Member project',
      'status' => 1,
      'field_reservation_asset' => [['target_id' => $tool->id()]],
      'field_reservation_status' => 'confirmed',
      'field_reservation_time_range' => [[
        'value' => '2026-03-16T15:30:00',
        'end_value' => '2026-03-16T16:30:00',
      ]],
    ]);
    $other->save();

    $conflicts = appointment_facilitator_tool_conflicts($appointment);
    $this->assertCount(1, $conflicts, 'The overlapping reservation is reported.');
    $this->assertStringContainsString('Jointer', $conflicts[0]);

    // A different time is free.
    $later_start = strtotime('2026-03-16T17:00:00 UTC');
    $this->assertSame([], appointment_facilitator_tool_conflicts($appointment, $later_start, $later_start + 3600));

    // The appointment's own reservation is not a conflict.
    $other->set('field_reservation_status', 'cancelled');
    $other->save();
    $appointment->set('field_appointment_status', 'scheduled');
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);
    $this->assertCount(1, $this->loadLinkedReservations((int) $appointment->id()));
    $this->assertSame([], appointment_facilitator_tool_conflicts($appointment), 'Its own reservation is ignored.');
  }

  /**
   * Creates a badge and the one tool it unlocks.
   *
   * @return array{0: \Drupal\taxonomy\Entity\Term, 1: \Drupal\node\Entity\Node}
   *   The badge term and the tool node.
   */
  protected function createBadgeWithTool(string $label): array {
    $badge = Term::create([
      'vid' => 'badges',
      'name' => $label,
    ]);
    $badge->save();

    $tool = Node::create([
      'type' => 'item',
      'title' => $label,
      'status' => 1,
      'field_member_badges' => [['target_id' => $badge->id()]],
    ]);
    $tool->save();

    return [$badge, $tool];
  }

  /**
   * Ensures ambiguous badge mappings do not reserve every matching tool.
   */
  public function testAmbiguousBadgeDoesNotCreateReservation(): void {
    $badge = Term::create([
      'vid' => 'badges',
      'name' => 'Laser Cutter',
    ]);
    $badge->save();

    foreach (['Laser 1', 'Laser 2'] as $label) {
      $tool = Node::create([
        'type' => 'item',
        'title' => $label,
        'status' => 1,
        'field_member_badges' => [['target_id' => $badge->id()]],
      ]);
      $tool->save();
    }

    $appointment = Node::create([
      'type' => 'appointment',
      'field_appointment_badges' => [['target_id' => $badge->id()]],
      'field_appointment_purpose' => 'checkout',
      'field_appointment_status' => 'scheduled',
      'field_appointment_timerange' => [[
        'value' => '2026-03-13T13:00:00',
        'end_value' => '2026-03-13T14:00:00',
      ]],
    ]);
    $appointment->save();
    _appointment_facilitator_sync_tool_reservations($appointment);

    $this->assertCount(0, $this->loadLinkedReservations((int) $appointment->id()), 'No reservation is created when a badge maps to multiple tools.');
  }

  /**
   * Loads reservations linked to an appointment.
   *
   * @return \Drupal\node\Entity\Node[]
   *   Reservation nodes keyed by nid.
   */
  protected function loadLinkedReservations(int $appointment_id): array {
    $ids = \Drupal::entityQuery('node')
      ->accessCheck(FALSE)
      ->condition('type', 'reservation')
      ->condition('field_source_appointment.target_id', $appointment_id)
      ->execute();

    return Node::loadMultiple($ids);
  }

  /**
   * Ensures an entity reference field exists on the requested bundle.
   */
  protected function ensureEntityReferenceField(string $bundle, string $field_name, string $target_type): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'settings' => [
          'target_type' => $target_type,
        ],
        'cardinality' => -1,
      ])->save();
    }

    if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
      $field = FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $field_name,
        'settings' => [
          'handler' => 'default',
        ],
      ]);
      // makerspace_reservations registers its asset selection plugin in the
      // "default" group, so a node reference is switched to it on create and
      // the presave hook then fails to resolve that handler (uasort() on
      // NULL). Saving as a config sync skips the presave lookup.
      $field->setSyncing(TRUE);
      $field->save();
    }
  }

  /**
   * Ensures a list field exists on the requested bundle.
   */
  protected function ensureListField(string $bundle, string $field_name, array $allowed_values): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'list_string',
        'settings' => [
          'allowed_values' => $allowed_values,
        ],
      ])->save();
    }

    if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $field_name,
      ])->save();
    }
  }

  /**
   * Ensures a daterange field exists on the requested bundle.
   */
  protected function ensureDateRangeField(string $bundle, string $field_name): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'daterange',
        'settings' => [
          'datetime_type' => 'datetime',
        ],
      ])->save();
    }

    if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $field_name,
      ])->save();
    }
  }

  /**
   * Ensures a string field exists on the requested bundle.
   */
  protected function ensureStringField(string $bundle, string $field_name): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'string',
        'settings' => [
          'max_length' => 255,
        ],
      ])->save();
    }

    if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => $field_name,
      ])->save();
    }
  }

}
