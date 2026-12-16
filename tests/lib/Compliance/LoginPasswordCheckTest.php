<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Tests\Compliance;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Password_Policy\Compliance\LoginPasswordCheck;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCA\Password_Policy\PasswordValidator;
use OCA\Password_Policy\Validator\CommonPasswordsValidator;
use OCA\Password_Policy\Validator\HIBPValidator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\HintException;
use OCP\IUser;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Security\PasswordContext;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;

class LoginPasswordCheckTest extends TestCase {
	private PasswordPolicyConfig&MockObject $policyConfig;
	private PasswordValidator&MockObject $validator;
	private IUserConfig&MockObject $userConfig;
	private INotificationManager&MockObject $notificationManager;
	private ITimeFactory&MockObject $timeFactory;
	private IUser&MockObject $user;
	private LoginPasswordCheck $check;

	/** @var array<string, mixed> */
	private array $storedConfig = [];
	private bool $enabled = true;
	private int $now = 1_800_000_000;
	/** @var list<INotification> */
	private array $notified = [];
	/** @var list<INotification> */
	private array $processed = [];

	protected function setUp(): void {
		parent::setUp();

		$this->policyConfig = $this->createMock(PasswordPolicyConfig::class);
		$this->policyConfig->method('getCheckPasswordOnLogin')->willReturnCallback(fn (): bool => $this->enabled);
		$this->validator = $this->createMock(PasswordValidator::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');

		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->userConfig->method('getValueInt')
			->willReturnCallback(fn (string $uid, string $app, string $key, int $default = 0): int => $this->storedConfig[$key] ?? $default);
		$this->userConfig->method('getValueArray')
			->willReturnCallback(fn (string $uid, string $app, string $key, array $default = []): array => $this->storedConfig[$key] ?? $default);
		$this->userConfig->method('setValueInt')
			->willReturnCallback(function (string $uid, string $app, string $key, int $value): bool {
				$this->storedConfig[$key] = $value;
				return true;
			});
		$this->userConfig->method('setValueArray')
			->willReturnCallback(function (string $uid, string $app, string $key, array $value): bool {
				$this->storedConfig[$key] = $value;
				return true;
			});
		$this->userConfig->method('deleteUserConfig')
			->willReturnCallback(function (string $uid, string $app, string $key): void {
				unset($this->storedConfig[$key]);
			});

		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->notificationManager->method('createNotification')
			->willReturnCallback(static fn (): INotification => Server::get(INotificationManager::class)->createNotification());
		$this->notificationManager->method('notify')
			->willReturnCallback(function (INotification $notification): void {
				$this->notified[] = $notification;
			});
		$this->notificationManager->method('markProcessed')
			->willReturnCallback(function (INotification $notification): void {
				$this->processed[] = $notification;
			});

		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->timeFactory->method('getDateTime')->willReturnCallback(fn (): \DateTime => new \DateTime('@' . $this->now));

		$this->check = new LoginPasswordCheck(
			$this->policyConfig,
			$this->validator,
			$this->userConfig,
			$this->notificationManager,
			$this->timeFactory,
		);
	}

	/**
	 * @param list<class-string> $validators
	 */
	private function failing(array $validators): array {
		return array_fill_keys($validators, new HintException('violation'));
	}

	public function testWeakPasswordNotifiesUser(): void {
		$this->validator->expects($this->once())
			->method('getViolations')
			->with('secret', PasswordContext::ACCOUNT, true)
			->willReturn($this->failing([CommonPasswordsValidator::class, HIBPValidator::class]));

		$this->check->onLogin($this->user, 'secret');

		$this->assertCount(1, $this->notified);
		$notification = $this->notified[0];
		$this->assertSame('password_policy', $notification->getApp());
		$this->assertSame('alice', $notification->getUser());
		$this->assertSame(LoginPasswordCheck::NOTIFICATION_SUBJECT, $notification->getSubject());
		$this->assertSame(['violations' => ['common', 'hibp']], $notification->getSubjectParameters());
	}

	public function testPassedCheckIsRepeatedOnlyAfterInterval(): void {
		$this->validator->expects($this->exactly(2))
			->method('getViolations')
			->willReturnOnConsecutiveCalls([], $this->failing([HIBPValidator::class]));

		$this->check->onLogin($this->user, 'secret');
		$this->now += LoginPasswordCheck::RECHECK_INTERVAL_PASSED - 1;
		$this->check->onLogin($this->user, 'secret');
		$this->assertSame([], $this->notified);

		$this->now += 1;
		$this->check->onLogin($this->user, 'secret');
		$this->assertCount(1, $this->notified);
	}

	public function testFailedCheckIsRepeatedWithoutNotifyingAgain(): void {
		$this->validator->expects($this->exactly(2))
			->method('getViolations')
			->willReturn($this->failing([HIBPValidator::class]));

		$this->check->onLogin($this->user, 'secret');
		$this->now += LoginPasswordCheck::RECHECK_INTERVAL_FAILED - 1;
		$this->check->onLogin($this->user, 'secret');
		$this->now += 1;
		$this->check->onLogin($this->user, 'secret');

		$this->assertCount(1, $this->notified);
	}

	public function testChangedViolationsReplaceNotification(): void {
		$this->validator->method('getViolations')
			->willReturnOnConsecutiveCalls(
				$this->failing([HIBPValidator::class]),
				$this->failing([CommonPasswordsValidator::class]),
			);

		$this->check->onLogin($this->user, 'secret');
		$this->now += LoginPasswordCheck::RECHECK_INTERVAL_FAILED;
		$this->processed = [];
		$this->check->onLogin($this->user, 'other');

		$this->assertCount(1, $this->processed);
		$this->assertCount(2, $this->notified);
		$this->assertSame(['violations' => ['common']], $this->notified[1]->getSubjectParameters());
	}

	public function testFixedPasswordDismissesNotification(): void {
		$this->validator->method('getViolations')
			->willReturnOnConsecutiveCalls($this->failing([HIBPValidator::class]), []);

		$this->check->onLogin($this->user, 'secret');
		$this->now += LoginPasswordCheck::RECHECK_INTERVAL_FAILED;
		$this->processed = [];
		$this->check->onLogin($this->user, 'better');

		$this->assertCount(1, $this->notified);
		$this->assertCount(1, $this->processed);
		$this->assertSame(LoginPasswordCheck::NOTIFICATION_OBJECT, $this->processed[0]->getObjectType());
		$this->assertSame('alice', $this->processed[0]->getObjectId());
	}

	public function testPasswordUpdateStartsOver(): void {
		$this->validator->expects($this->exactly(2))
			->method('getViolations')
			->willReturn($this->failing([HIBPValidator::class]));

		$this->check->onLogin($this->user, 'secret');
		$this->processed = [];
		$this->check->update($this->user, 'new');
		$this->assertCount(1, $this->processed);

		$this->check->onLogin($this->user, 'new');
		$this->assertCount(2, $this->notified);
	}

	public function testDisabledCheckDoesNothing(): void {
		$this->enabled = false;

		$this->validator->expects($this->never())->method('getViolations');
		$this->check->onLogin($this->user, 'secret');

		$this->assertSame([], $this->notified);
		$this->assertSame([], $this->processed);
	}

	public function testDisablingCheckClearsPreviousResult(): void {
		$this->validator->method('getViolations')->willReturn($this->failing([HIBPValidator::class]));
		$this->check->onLogin($this->user, 'secret');

		$this->enabled = false;
		$this->processed = [];
		$this->check->onLogin($this->user, 'secret');

		$this->assertCount(1, $this->processed);
		$this->assertSame([], $this->storedConfig);
	}
}
