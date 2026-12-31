<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy;

use OCA\Password_Policy\AppInfo\Application;
use OCA\Password_Policy\AuditLog\Operation;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class FailedLoginCompliance {

	public function __construct(
		private IUserConfig $config,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private PasswordPolicyConfig $passwordPolicyConfig,
		private LockoutService $lockoutService,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	public function onFailedLogin(string $uid): void {
		$user = $this->userManager->get($uid);

		if (!($user instanceof IUser)) {
			return;
		}

		if ($user->isEnabled() === false) {
			// Just ignore this user then
			return;
		}

		$allowedAttempts = $this->passwordPolicyConfig->getMaximumLoginAttempts();

		if ($allowedAttempts === 0) {
			// 0 is the max
			return;
		}

		$attempts = $this->getAttempts($uid);
		$attempts++;

		if ($attempts >= $allowedAttempts) {
			$this->setAttempts($uid, 0);
			$this->lockoutService->lockout($user);
			$this->logger->warning(
				'Too many consecutive failed login attempts, locking out user',
				['app' => Application::APP_ID, 'uid' => $uid]
			);
			$this->eventDispatcher->dispatchTyped(Operation::UserLockedOut->event('User %s was locked out after %d consecutive failed login attempts', [
				'userId' => $uid,
				'attempts' => $attempts,
			]));
			if ($this->passwordPolicyConfig->getNotifyUserOnLockout()) {
				$this->lockoutService->notifyMail($user);
			}
			return;
		}

		$this->setAttempts($uid, $attempts);
	}

	public function onSuccessfulLogin(IUser $user): void {
		$this->setAttempts($user->getUID(), 0);
	}

	private function getAttempts(string $uid): int {
		return (int)$this->config->getValueString($uid, Application::APP_ID, 'failedLoginAttempts', '0');
	}

	private function setAttempts(string $uid, int $attempts): void {
		$this->config->setValueString($uid, Application::APP_ID, 'failedLoginAttempts', (string)$attempts);
	}
}
