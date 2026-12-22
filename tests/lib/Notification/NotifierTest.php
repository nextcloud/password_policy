<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Tests\Notification;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\Password_Policy\Compliance\LoginPasswordCheck;
use OCA\Password_Policy\Notification\Notifier;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCA\Password_Policy\Validator\CommonPasswordsValidator;
use OCA\Password_Policy\Validator\HIBPValidator;
use OCA\Password_Policy\Validator\LengthValidator;
use OCA\Password_Policy\Validator\NumericCharacterValidator;
use OCA\Password_Policy\Validator\SpecialCharactersValidator;
use OCA\Password_Policy\Validator\UpperCaseLoweCaseValidator;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class NotifierTest extends TestCase {
	private IURLGenerator&MockObject $urlGenerator;
	private IUserManager&MockObject $userManager;
	private Notifier $notifier;

	protected function setUp(): void {
		parent::setUp();

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l);

		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings/user/security');
		$this->urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => 'https://cloud.example' . $url);
		$this->urlGenerator->method('imagePath')->willReturn('/core/img/actions/password.svg');

		$this->userManager = $this->createMock(IUserManager::class);

		$policyConfig = $this->createMock(PasswordPolicyConfig::class);
		$policyConfig->method('getMinLength')->willReturn(12);

		$this->notifier = new Notifier($l10nFactory, $this->urlGenerator, $this->userManager, $policyConfig);
	}

	private function createNotification(string $app = 'password_policy', string $subject = LoginPasswordCheck::NOTIFICATION_SUBJECT, array $violations = ['length', 'hibp', 'removed_rule']): INotification {
		$notification = Server::get(INotificationManager::class)->createNotification();
		$notification->setApp($app)
			->setUser('alice')
			->setDateTime(new \DateTime())
			->setObject(LoginPasswordCheck::NOTIFICATION_OBJECT, 'alice')
			->setSubject($subject, ['violations' => $violations]);
		return $notification;
	}

	private function mockUser(bool $canChangePassword): void {
		$user = $this->createMock(IUser::class);
		$user->method('canChangePassword')->willReturn($canChangePassword);
		$this->userManager->method('get')->with('alice')->willReturn($user);
	}

	public function testPrepareListsViolationsAndLinksSettings(): void {
		$this->mockUser(true);

		$notification = $this->notifier->prepare($this->createNotification(), 'en');

		$this->assertSame('Your password does not meet the password policy', $notification->getParsedSubject());
		$this->assertSame(
			'Password needs to be at least 12 characters long. '
			. 'Password is present in compromised password list. Please choose a different password. '
			. 'Please change your password in the security settings.',
			$notification->getParsedMessage(),
		);
		$this->assertSame('https://cloud.example/settings/user/security', $notification->getLink());
	}

	public function testPrepareWithoutPasswordChangeInNextcloud(): void {
		$this->mockUser(false);

		$notification = $this->notifier->prepare($this->createNotification(), 'en');

		$this->assertStringEndsWith('Please change your password.', $notification->getParsedMessage());
		$this->assertSame('', $notification->getLink());
	}

	public static function dataViolations(): array {
		return [
			[CommonPasswordsValidator::class, 'Password is among the 1,000,000 most common ones. Please make it unique.'],
			[LengthValidator::class, 'Password needs to be at least 12 characters long.'],
			[NumericCharacterValidator::class, 'Password needs to contain at least one numeric character.'],
			[UpperCaseLoweCaseValidator::class, 'Password needs to contain at least one lower and one upper case character.'],
			[SpecialCharactersValidator::class, 'Password needs to contain at least one special character.'],
			[HIBPValidator::class, 'Password is present in compromised password list. Please choose a different password.'],
		];
	}

	#[DataProvider('dataViolations')]
	public function testPrepareExplainsEveryRule(string $validator, string $reason): void {
		$this->mockUser(false);

		$violations = [LoginPasswordCheck::VIOLATION_KEYS[$validator]];
		$notification = $this->notifier->prepare($this->createNotification(violations: $violations), 'en');

		$this->assertStringStartsWith($reason, $notification->getParsedMessage());
	}

	public static function dataUnknownNotification(): array {
		return [
			'other app' => ['spreed', LoginPasswordCheck::NOTIFICATION_SUBJECT],
			'other subject' => ['password_policy', 'other'],
		];
	}

	#[DataProvider('dataUnknownNotification')]
	public function testPrepareUnknownNotification(string $app, string $subject): void {
		$this->expectException(UnknownNotificationException::class);
		$this->notifier->prepare($this->createNotification($app, $subject), 'en');
	}
}
