<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy;

use OCA\Password_Policy\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

class LockoutService {

	public const LOCKOUT_TIME_KEY = 'lockout_time';

	public function __construct(
		private IUserConfig $userConfig,
		private IMailer $mailer,
		private IFactory $languageFactory,
		private PasswordPolicyConfig $policyConfig,
		private LoggerInterface $logger,
	) {
	}

	public function lockout(IUser $user): void {
		$this->userConfig->setValueString($user->getUID(), Application::APP_ID, self::LOCKOUT_TIME_KEY, (string)time());
	}

	public function unlock(IUser $user): void {
		$this->userConfig->deleteUserConfig($user->getUID(), Application::APP_ID, self::LOCKOUT_TIME_KEY);
	}

	public function getLockoutTime(IUser $user): ?int {
		$lockoutTime = $this->userConfig->getValueString($user->getUID(), Application::APP_ID, self::LOCKOUT_TIME_KEY, '');
		if ($lockoutTime === '') {
			return null;
		}
		return (int)$lockoutTime;
	}

	/**
	 * @return list<string> ids of the users having a lockout time stored
	 */
	public function getAppUsers(): array {
		$values = $this->userConfig->getValuesByUsers(Application::APP_ID, self::LOCKOUT_TIME_KEY);
		return array_map('strval', array_keys($values)); // keys are uids, need to cast numeric ones
	}

	/**
	 * Notify the user via email
	 * @param IUser $user the user to notify
	 * @return void
	 */
	public function notifyMail(IUser $user): void {
		$email = $user->getEMailAddress();
		if (empty($email)) {
				$this->logger->info('User without email address, skipping lockout mail notification',
						[ 'app' => Application::APP_ID, 'uid' => $user->getUID()]);
				return;
		}
		try {
			$template = $this->mailer->createEMailTemplate('password_policy.Lockout', [
				'user' => $user->getDisplayName(),
			]);

			$language = $this->languageFactory->getUserLanguage($user);
			$l = $this->languageFactory->get(Application::APP_ID, $language, $this->userConfig->getValueString($user->getUID(), 'core', 'locale'));

			$duration = $this->policyConfig->getFailedLoginLockoutDuration();

			$template->setSubject($l->t('Too many consecutive failed login attempts'));
			$template->addHeader();
			$template->addHeading($l->t('Multiple failed login attempts detected on your account (\'%1s\').', [$user->getDisplayName()]));
			if ($duration === 0) {
				$template->addBodyText($l->t('Your account has been locked.'));
			} else {
				$template->addBodyText($l->t('Your account has been temporarily locked for %1d minutes.', [ $duration ]));
			}
			$template->addBodyText($l->t('If you did not attempt to log in, please check with your administrator how securing your account. You can also request your administrator to unlock your account.'));
			$template->addFooter();

			$message = $this->mailer->createMessage();
			$message->setTo([$email => $user->getDisplayName()]);
			$message->useTemplate($template);
			$failedRecipients = $this->mailer->send($message);
			if (!empty($failedRecipients)) {
				$this->logger->warning('Could not send lockout mail notification',
					['app' => Application::APP_ID, 'uid' => $user->getUID()]);
			}
		} catch (\Exception $e) {
			$this->logger->error('Failed to send lockout mail notification', [
				'app' => Application::APP_ID,
				'uid' => $user->getUID(),
				'exception' => $e,
			]);
		}
	}

}
