<?php

declare(strict_types=1);

namespace Drupal\Tests\appointment_facilitator\Unit;

use Drupal\appointment_facilitator\ToolHelpers\ToolHelpers;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;

/**
 * Members are only sent to sign-off people who still facilitate, or staff.
 *
 * @group appointment_facilitator
 */
class AskableIssuersTest extends UnitTestCase {

  /**
   * A badge's former facilitators are not offered to answer questions.
   */
  public function testOnlyFacilitatorsAndStaff(): void {
    $accounts = [];
    foreach ([
      10 => ['member'],
      11 => ['member', 'facilitator'],
      12 => ['manager'],
    ] as $uid => $roles) {
      $account = $this->createMock(UserInterface::class);
      $account->method('getRoles')->willReturn($roles);
      $account->method('hasRole')->willReturnCallback(static fn($role): bool => in_array($role, $roles, TRUE));
      $accounts[$uid] = $account;
    }
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn($accounts);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturn($storage);

    $helpers = $this->getMockBuilder(ToolHelpers::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['issuerUids'])
      ->getMock();
    // 13 signs off the badge but no longer has an account.
    $helpers->method('issuerUids')->willReturn([10, 11, 12, 13]);
    (new \ReflectionProperty(ToolHelpers::class, 'entityTypeManager'))->setValue($helpers, $manager);

    $this->assertSame([11, 12], $helpers->askableIssuerUids($this->createMock(NodeInterface::class)));
  }

}
