<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Tests\Listener;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Password_Policy\Compliance\LoginPasswordCheck;
use OCA\Password_Policy\Listener\LoginPasswordCheckListener;
use OCP\IUser;
use OCP\User\Events\UserLoggedInEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class LoginPasswordCheckListenerTest extends TestCase {
	private LoginPasswordCheck&MockObject $check;
	private LoggerInterface&MockObject $logger;
	private IUser&MockObject $user;
	private LoginPasswordCheckListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->check = $this->createMock(LoginPasswordCheck::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->user = $this->createMock(IUser::class);
		$this->listener = new LoginPasswordCheckListener($this->check, $this->logger);
	}

	public function testPasswordLoginIsChecked(): void {
		$this->check->expects($this->once())
			->method('onLogin')
			->with($this->user, 'secret');

		$this->listener->handle(new UserLoggedInEvent($this->user, 'alice', 'secret', false));
	}

	public static function dataSkippedLogins(): array {
		return [
			'app token' => ['secret', true],
			'no password' => [null, false],
			'empty password' => ['', false],
		];
	}

	#[DataProvider('dataSkippedLogins')]
	public function testSkippedLogins(?string $password, bool $isTokenLogin): void {
		$this->check->expects($this->never())->method('onLogin');

		$this->listener->handle(new UserLoggedInEvent($this->user, 'alice', $password, $isTokenLogin));
	}

	public function testFailingCheckDoesNotBreakLogin(): void {
		$this->check->method('onLogin')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new UserLoggedInEvent($this->user, 'alice', 'secret', false));
	}
}
