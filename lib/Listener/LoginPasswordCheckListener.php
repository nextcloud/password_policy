<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Listener;

use OCA\Password_Policy\Compliance\LoginPasswordCheck;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserLoggedInEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<UserLoggedInEvent>
 */
class LoginPasswordCheckListener implements IEventListener {
	public function __construct(
		private LoginPasswordCheck $loginPasswordCheck,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserLoggedInEvent)) {
			return;
		}

		// Token logins carry the password from when the token was created
		$password = $event->getPassword();
		if ($event->isTokenLogin() || $password === null || $password === '') {
			return;
		}

		// A failing check must never prevent the login
		try {
			$this->loginPasswordCheck->onLogin($event->getUser(), $password);
		} catch (\Throwable $e) {
			$this->logger->error('Could not check the login password against the password policy', ['exception' => $e]);
		}
	}
}
