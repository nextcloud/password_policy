<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Tests;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Password_Policy\AuditLog\Operation;
use OCA\Password_Policy\FailedLoginCompliance;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class FailedLoginComplianceTest extends TestCase {
	private IConfig&MockObject $config;
	private IUser&MockObject $user;
	private IEventDispatcher&MockObject $eventDispatcher;
	private FailedLoginCompliance $compliance;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('isEnabled')->willReturn(true);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->with('alice')->willReturn($this->user);
		$policyConfig = $this->createMock(PasswordPolicyConfig::class);
		$policyConfig->method('getMaximumLoginAttempts')->willReturn(3);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);

		$this->compliance = new FailedLoginCompliance(
			$this->config,
			$userManager,
			$this->createMock(LoggerInterface::class),
			$policyConfig,
			$this->eventDispatcher,
		);
	}

	public function testLockoutLogsAuditEvent(): void {
		$this->config->method('getUserValue')->willReturn('2');
		$this->user->expects($this->once())->method('setEnabled')->with(false);
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
				$this->assertSame('User %s was disabled after %d consecutive failed login attempts', $event->getLogMessage());
				$this->assertSame(['userId' => 'alice', 'attempts' => 3], $event->getParameters());
				$this->assertSame(Operation::UserLockedOut->value, $event->getOperation());
			});

		$this->compliance->onFailedLogin('alice');
	}

	public function testFailedLoginBelowLimitLogsNothing(): void {
		$this->config->method('getUserValue')->willReturn('0');
		$this->user->expects($this->never())->method('setEnabled');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->compliance->onFailedLogin('alice');
	}
}
