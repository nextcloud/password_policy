<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Tests\Compliance;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Password_Policy\AuditLog\Operation;
use OCA\Password_Policy\Compliance\Expiration;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\HintException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;

class ExpirationTest extends TestCase {
	private IConfig&MockObject $config;
	private IUser&MockObject $user;
	private IEventDispatcher&MockObject $eventDispatcher;
	private Expiration $expiration;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$policyConfig = $this->createMock(PasswordPolicyConfig::class);
		$policyConfig->method('getExpiryInDays')->willReturn(30);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->user->method('getBackendClassName')->willReturn('Database');
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->expiration = new Expiration(
			$this->config,
			$policyConfig,
			$this->createMock(IUserManager::class),
			$this->eventDispatcher,
			$l10n,
		);
	}

	public function testExpiredPasswordLogsAuditEvent(): void {
		$this->config->method('getUserValue')->willReturn((string)(time() - 31 * 24 * 60 * 60));
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
				$this->assertSame('Login of user %s was denied because the password has expired', $event->getLogMessage());
				$this->assertSame(['userId' => 'alice'], $event->getParameters());
				$this->assertSame(Operation::LoginPasswordExpired->value, $event->getOperation());
			});
		$this->expectException(HintException::class);

		$this->expiration->entryControl($this->user, null);
	}

	public function testValidPasswordLogsNothing(): void {
		$this->config->method('getUserValue')->willReturn((string)time());
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->expiration->entryControl($this->user, null);
	}
}
