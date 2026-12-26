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

	public static function fromOcm(string $address): self {
		$separator = strrpos($address, '@');
		if ($separator === false || $separator === 0 || !mb_check_encoding($address, 'UTF-8')
			|| preg_match('/[\x00-\x1f\x7f]/', $address)) {
			throw new \InvalidArgumentException('Invalid OCM address');
		}

		$server = substr($address, $separator + 1);
		if (!self::isValidOcmServer($server)) {
			throw new \InvalidArgumentException('Invalid OCM server');
		}

		return new self($address, substr($address, 0, $separator), 'https://' . $server);
	}

	public static function hasOcmServer(string $address): bool {
		$separator = strrpos($address, '@');
		return $separator !== false && self::isValidOcmServer(substr($address, $separator + 1));
	}

	public static function isValidOcmServer(string $server): bool {
		if (!preg_match('/^(\[[^\]]+\]|[^:]+)(?::([0-9]{1,5}))?$/D', $server, $parts)
			|| (isset($parts[2]) && ((int)$parts[2] < 1 || (int)$parts[2] > 65535))) {
			return false;
		}

		$host = $parts[1];
		return str_starts_with($host, '[')
			? str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
			: filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}

	/** Discovery verifies the server using a legacy cloud ID, which cannot encode an opaque user. */
	public function getOriginAddress(): string {
		return 'ocm@' . $this->getRemote();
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
