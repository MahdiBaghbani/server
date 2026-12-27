<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Federation;

use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Server;

class CloudId implements ICloudId {
	public function __construct(
		protected string $id,
		protected string $user,
		protected string $remote,
		protected ?string $displayName = null,
	) {
	}

	public static function fromOcm(string $id): self {
		$at = strrpos($id, '@');
		if (!$at || !mb_check_encoding($id, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $id)) {
			throw new \InvalidArgumentException('Invalid OCM address');
		}
		$authority = substr($id, $at + 1);
		if (!self::isValidAuthority($authority)) {
			throw new \InvalidArgumentException('Invalid OCM authority');
		}
		return new self($id, substr($id, 0, $at), 'https://' . $authority);
	}

	public static function isValidAuthority(string $authority): bool {
		if (!preg_match('/^(\[[0-9a-fA-F:.]+\]|[^:]+)(?::([0-9]{1,5}))?$/D', $authority, $parts)) {
			return false;
		}
		if (isset($parts[2]) && ((int)$parts[2] < 1 || (int)$parts[2] > 65535)) {
			return false;
		}
		return $parts[1][0] === '['
			? filter_var(substr($parts[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
			: filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}

	public static function matches(ICloudId $left, ICloudId $right): bool {
		return $left->getUser() === $right->getUser() && $left->getRemote() === $right->getRemote();
	}

	/**
	 * The full remote cloud id
	 *
	 * @return string
	 */
	#[\Override]
	public function getId(): string {
		return $this->id;
	}

	#[\Override]
	public function getDisplayId(): string {
		if ($this->displayName === null) {
			/** @var CloudIdManager $cloudIdManager */
			$cloudIdManager = Server::get(ICloudIdManager::class);
			$this->displayName = $cloudIdManager->getDisplayNameFromContact($this->getId());
		}

		$atHost = str_replace(['http://', 'https://'], '', $this->getRemote());

		if ($this->displayName) {
			return $this->displayName . '@' . $atHost;
		}
		return $this->getUser() . '@' . $atHost;
	}

	/**
	 * The username on the remote server
	 *
	 * @return string
	 */
	#[\Override]
	public function getUser(): string {
		return $this->user;
	}

	/**
	 * The base address of the remote server
	 *
	 * @return string
	 */
	#[\Override]
	public function getRemote(): string {
		return $this->remote;
	}
}
