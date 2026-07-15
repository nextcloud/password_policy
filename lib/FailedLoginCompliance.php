<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Password_Policy;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class FailedLoginCompliance {
	private const APP_ID = 'password_policy';
	private const CONFIG_KEY = 'failedLoginAttempts';

	public function __construct(
		private IConfig $config,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private PasswordPolicyConfig $passwordPolicyConfig,
		private IDBConnection $connection,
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

		$attempts = $this->incrementAttempts($uid);

		if ($attempts >= $allowedAttempts) {
			$this->setAttempts($uid, 0);
			$user->setEnabled(false);
			$this->logger->warning(
				'Too many consecutive failed login attempts, disabling user',
				['app' => self::APP_ID, 'uid' => $uid]
			);
			return;
		}
	}

	public function onSuccessfulLogin(IUser $user): void {
		$this->setAttempts($user->getUID(), 0);
	}

	/**
	 * Atomically increment the failed-login counter and return the new value.
	 *
	 * The increment happens in a single UPDATE statement so that concurrent
	 * failed logins for the same user cannot read-modify-write the same base
	 * value. The read-back may be slightly stale under concurrency, but the
	 * counter only ever moves up between resets, so the returned value is
	 * always >= this call's own increment — i.e. the only residual race
	 * disables the user slightly early, never late.
	 */
	private function incrementAttempts(string $uid): int {
		$updated = $this->doAtomicIncrement($uid);

		if ($updated === 0) {
			// No row yet: try to create it with value 1.
			try {
				$insert = $this->connection->getQueryBuilder();
				$insert->insert('preferences')
					->values([
						'userid' => $insert->createNamedParameter($uid),
						'appid' => $insert->createNamedParameter(self::APP_ID),
						'configkey' => $insert->createNamedParameter(self::CONFIG_KEY),
						'configvalue' => $insert->createNamedParameter('1'),
					]);
				$insert->executeStatement();

				// Keep IConfig's in-memory cache in sync for the rest of the request.
				$this->config->getUserValue($uid, self::APP_ID, self::CONFIG_KEY, '0');
				return 1;
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				// Another request inserted the row first: increment it instead.
				$this->doAtomicIncrement($uid);
			}
		}

		return $this->readAttempts($uid);
	}

	/**
	 * @return int number of rows affected (0 if the row does not exist yet)
	 */
	private function doAtomicIncrement(string $uid): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('preferences')
			->set('configvalue', $qb->createFunction(
				'CAST(' . $qb->getColumnName('configvalue') . ' AS ' . $this->getIntCastType() . ') + 1'
			))
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(self::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::CONFIG_KEY)));

		return $qb->executeStatement();
	}

	/**
	 * Read the counter directly from the DB, bypassing IConfig's request-level
	 * cache (which the raw UPDATE above does not invalidate).
	 */
	private function readAttempts(string $uid): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('configvalue')
			->from('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(self::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::CONFIG_KEY)));

		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();

		return (int)($value === false ? 0 : $value);
	}

	private function setAttempts(string $uid, int $attempts): void {
		// Goes through IConfig so its cache stays correct; used for resets only.
		$this->config->setUserValue($uid, self::APP_ID, self::CONFIG_KEY, (string)$attempts);
	}

	private function getIntCastType(): string {
		// oc_preferences.configvalue is a text column, so the DB must be told
		// to treat it as an integer for the arithmetic.
		return $this->connection->getDatabaseProvider() === IDBConnection::PLATFORM_MYSQL
			? 'SIGNED'
			: 'INTEGER';
	}
}