<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Compliance;

use OCA\Password_Policy\AppInfo\Application;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCA\Password_Policy\PasswordValidator;
use OCA\Password_Policy\Validator\CommonPasswordsValidator;
use OCA\Password_Policy\Validator\HIBPValidator;
use OCA\Password_Policy\Validator\LengthValidator;
use OCA\Password_Policy\Validator\LookupFailedException;
use OCA\Password_Policy\Validator\NumericCharacterValidator;
use OCA\Password_Policy\Validator\SpecialCharactersValidator;
use OCA\Password_Policy\Validator\UpperCaseLoweCaseValidator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IUser;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\PasswordContext;

/**
 * Notifies users whose login password breaks the account policy. Only the names of
 * the broken rules are stored, so a changed password is noticed at the next check.
 */
class LoginPasswordCheck implements IUpdatable {
	public const string NOTIFICATION_OBJECT = 'login_password';
	public const string NOTIFICATION_SUBJECT = 'weak_password';

	public const array VIOLATION_KEYS = [
		CommonPasswordsValidator::class => 'common',
		LengthValidator::class => 'length',
		NumericCharacterValidator::class => 'numeric',
		UpperCaseLoweCaseValidator::class => 'upper_lower',
		SpecialCharactersValidator::class => 'special',
		HIBPValidator::class => 'hibp',
	];

	public const int RECHECK_INTERVAL_PASSED = 14 * 24 * 60 * 60;
	/** Short, so the notification goes away soon after the password was changed elsewhere */
	public const int RECHECK_INTERVAL_FAILED = 5 * 60;

	private const string KEY_LAST_CHECK = 'loginCheckTime';
	private const string KEY_VIOLATIONS = 'loginCheckViolations';

	public function __construct(
		private PasswordPolicyConfig $policyConfig,
		private PasswordValidator $validator,
		private IUserConfig $userConfig,
		private INotificationManager $notificationManager,
		private ITimeFactory $timeFactory,
	) {
	}

	public function onLogin(IUser $user, string $password): void {
		if (!$this->policyConfig->getCheckPasswordOnLogin()) {
			$this->reset($user);
			return;
		}

		$uid = $user->getUID();
		$lastCheck = $this->userConfig->getValueInt($uid, Application::APP_ID, self::KEY_LAST_CHECK);
		$storedViolations = $this->userConfig->getValueArray($uid, Application::APP_ID, self::KEY_VIOLATIONS);
		$interval = empty($storedViolations) ? self::RECHECK_INTERVAL_PASSED : self::RECHECK_INTERVAL_FAILED;
		$now = $this->timeFactory->getTime();
		if ($lastCheck + $interval > $now) {
			return;
		}

		// Saved before checking, so parallel logins do not notify twice
		$this->userConfig->setValueInt($uid, Application::APP_ID, self::KEY_LAST_CHECK, $now);
		try {
			$failed = $this->validator->getViolations($password, PasswordContext::ACCOUNT, true);
		} catch (LookupFailedException) {
			// An unreachable service must not clear a previous result
			return;
		}

		$violations = [];
		foreach (self::VIOLATION_KEYS as $validator => $key) {
			if (isset($failed[$validator])) {
				$violations[] = $key;
			}
		}

		if ($violations === $storedViolations) {
			return;
		}

		$this->dismissNotification($uid);
		if (empty($violations)) {
			$this->userConfig->deleteUserConfig($uid, Application::APP_ID, self::KEY_VIOLATIONS);
			return;
		}

		$this->userConfig->setValueArray($uid, Application::APP_ID, self::KEY_VIOLATIONS, $violations);
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($uid)
			->setDateTime($this->timeFactory->getDateTime())
			->setObject(self::NOTIFICATION_OBJECT, $uid)
			->setSubject(self::NOTIFICATION_SUBJECT, ['violations' => $violations]);
		$this->notificationManager->notify($notification);
	}

	/**
	 * Forgets the result, the next login checks the new password
	 */
	#[\Override]
	public function update(IUser $user, string $password): void {
		$this->reset($user);
	}

	private function reset(IUser $user): void {
		$uid = $user->getUID();
		if ($this->userConfig->getValueInt($uid, Application::APP_ID, self::KEY_LAST_CHECK) === 0) {
			return;
		}

		$this->userConfig->deleteUserConfig($uid, Application::APP_ID, self::KEY_LAST_CHECK);
		$this->userConfig->deleteUserConfig($uid, Application::APP_ID, self::KEY_VIOLATIONS);
		$this->dismissNotification($uid);
	}

	private function dismissNotification(string $uid): void {
		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($uid)
			->setObject(self::NOTIFICATION_OBJECT, $uid);
		$this->notificationManager->markProcessed($notification);
	}
}
