<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy;

use OCA\Password_Policy\Validator\CommonPasswordsValidator;
use OCA\Password_Policy\Validator\HIBPValidator;
use OCA\Password_Policy\Validator\IValidator;
use OCA\Password_Policy\Validator\LengthValidator;
use OCA\Password_Policy\Validator\LookupFailedException;
use OCA\Password_Policy\Validator\NumericCharacterValidator;
use OCA\Password_Policy\Validator\SpecialCharactersValidator;
use OCA\Password_Policy\Validator\UpperCaseLoweCaseValidator;
use OCP\HintException;
use OCP\Security\PasswordContext;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class PasswordValidator {

	public function __construct(
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * check if the given password matches the conditions defined by the admin
	 *
	 * @throws HintException
	 */
	public function validate(string $password, ?PasswordContext $context = null): void {
		$violations = $this->getViolations($password, $context);
		if (!empty($violations)) {
			throw new HintException(
				implode(' ', array_map(static fn (HintException $e): string => $e->getMessage(), $violations)),
				implode(' ', array_map(static fn (HintException $e): string => $e->getHint(), $violations)),
			);
		}
	}

	/**
	 * Get the rules the given password breaks, keyed by the validator class
	 *
	 * @param bool $failOnLookupError Throw instead of treating a rule as passed when its external service is unavailable
	 * @return array<class-string<IValidator>, HintException>
	 * @throws LookupFailedException
	 */
	public function getViolations(string $password, ?PasswordContext $context = null, bool $failOnLookupError = false): array {
		$validators = [
			CommonPasswordsValidator::class,
			LengthValidator::class,
			NumericCharacterValidator::class,
			UpperCaseLoweCaseValidator::class,
			SpecialCharactersValidator::class,
			HIBPValidator::class,
		];

		$violations = [];
		foreach ($validators as $validator) {
			try {
				/** @var IValidator $instance */
				$instance = $this->container->get($validator);
			} catch (ContainerExceptionInterface $e) {
				//ignore and continue
				$this->logger->info('Could not get validator from container', ['validator' => $validator, 'exception' => $e]);
				continue;
			}

			try {
				$instance->validate($password, $context);
			} catch (HintException $e) {
				$violations[$validator] = $e;
			} catch (LookupFailedException $e) {
				if ($failOnLookupError) {
					throw $e;
				}
			}
		}

		return $violations;
	}
}
