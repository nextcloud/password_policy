<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy\Notification;

use OCA\Password_Policy\AppInfo\Application;
use OCA\Password_Policy\Compliance\LoginPasswordCheck;
use OCA\Password_Policy\PasswordPolicyConfig;
use OCA\Password_Policy\Validator\CommonPasswordsValidator;
use OCA\Password_Policy\Validator\HIBPValidator;
use OCA\Password_Policy\Validator\LengthValidator;
use OCA\Password_Policy\Validator\NumericCharacterValidator;
use OCA\Password_Policy\Validator\SpecialCharactersValidator;
use OCA\Password_Policy\Validator\UpperCaseLoweCaseValidator;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;
use OCP\Security\PasswordContext;

class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private PasswordPolicyConfig $policyConfig,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Password policy');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID
			|| $notification->getSubject() !== LoginPasswordCheck::NOTIFICATION_SUBJECT) {
			throw new UnknownNotificationException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		/** @var list<string> $violations */
		$violations = $notification->getSubjectParameters()['violations'] ?? [];
		$reasons = [];
		foreach ($violations as $violation) {
			$reason = $this->getReason($l, $violation);
			if ($reason !== null) {
				$reasons[] = $reason;
			}
		}

		$user = $this->userManager->get($notification->getUser());
		if ($user?->canChangePassword()) {
			$reasons[] = $l->t('Please change your password in the security settings.');
			$notification->setLink($this->urlGenerator->linkToRouteAbsolute('settings.PersonalSettings.index', ['section' => 'security']));
		} else {
			$reasons[] = $l->t('Please change your password.');
		}

		$notification->setParsedSubject($l->t('Your password does not meet the password policy'))
			->setParsedMessage(implode(' ', $reasons))
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('core', 'actions/password.svg')));

		return $notification;
	}

	private function getReason(IL10N $l, string $violation): ?string {
		return match ($violation) {
			LoginPasswordCheck::VIOLATION_KEYS[CommonPasswordsValidator::class] => $l->t('Password is among the 1,000,000 most common ones. Please make it unique.'),
			LoginPasswordCheck::VIOLATION_KEYS[LengthValidator::class] => $l->t('Password needs to be at least %s characters long.', [$this->policyConfig->getMinLength(PasswordContext::ACCOUNT)]),
			LoginPasswordCheck::VIOLATION_KEYS[NumericCharacterValidator::class] => $l->t('Password needs to contain at least one numeric character.'),
			LoginPasswordCheck::VIOLATION_KEYS[UpperCaseLoweCaseValidator::class] => $l->t('Password needs to contain at least one lower and one upper case character.'),
			LoginPasswordCheck::VIOLATION_KEYS[SpecialCharactersValidator::class] => $l->t('Password needs to contain at least one special character.'),
			LoginPasswordCheck::VIOLATION_KEYS[HIBPValidator::class] => $l->t('Password is present in compromised password list. Please choose a different password.'),
			default => null,
		};
	}
}
