<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy;

use OCP\IConfig;
use OCP\IUser;
use OCP\Config\IUserConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class FailedLoginCompliance {

	public function __construct(
		private IUserConfig $userConfig,
		private IConfig $config,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private PasswordPolicyConfig $passwordPolicyConfig,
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

		$attempts = $this->userConfig->atomicIncrement($uid, 'password_policy', 'failedLoginAttempts', 1);
		$allowedAttempts = $this->passwordPolicyConfig->getMaximumLoginAttempts();

		if ($allowedAttempts === 0) {
			// 0 is the max
			return;
		}

		if ($attempts >= $allowedAttempts) {
			$this->userConfig->setValueInt($uid, 'password_policy', 'failedLoginAttempts', 0);
			$user->setEnabled(false);
			$this->logger->warning(
				'Too many consecutive failed login attempts, disabling user',
				['app' => 'password_policy', 'uid' => $uid]
			);
			return;
		}
	}

	public function onSuccessfulLogin(IUser $user): void {
		$this->userConfig->setValueInt($user->getUID(), 'password_policy', 'failedLoginAttempts', 0);
	}

	private function getAttempts(string $uid): int {
		return (int)$this->config->getUserValue($uid, 'password_policy', 'failedLoginAttempts', '0');
	}

	private function setAttempts(string $uid, int $attempts): void {
		$this->config->setUserValue($uid, 'password_policy', 'failedLoginAttempts', (string)$attempts);
	}
}