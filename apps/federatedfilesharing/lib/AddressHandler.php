<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing;

use OC\Federation\CloudId;
use OC\Federation\CloudIdManager;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\HintException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Class AddressHandler - parse, modify and construct federated sharing addresses
 *
 * @package OCA\FederatedFileSharing
 */
class AddressHandler {

	/**
	 * AddressHandler constructor.
	 */
	public function __construct(
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
		private readonly ICloudIdManager $cloudIdManager,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * Split user and remote from federated cloud id.
	 *
	 * @param string $address federated share address
	 * @return array<string> [user, remoteURL]
	 * @throws HintException
	 */
	public function splitUserRemote(string $address, bool $ocm = false): array {
		try {
			$cloudId = $ocm ? self::resolveOcm($this->cloudIdManager, $address) : $this->cloudIdManager->resolveCloudId($address);
			return [$cloudId->getUser(), $cloudId->getRemote()];
		} catch (\InvalidArgumentException $e) {
			$hint = $this->l->t('Invalid Federated Cloud ID');
			throw new HintException('Invalid Federated Cloud ID', $hint, 0, $e);
		}
	}

	public static function resolveOcm(ICloudIdManager $manager, string $address): ICloudId {
		$registered = $manager instanceof CloudIdManager ? $manager->resolveWithRegisteredResolver($address) : null;
		return $registered ?? CloudId::fromOcm($address);
	}

	public function requiresOcmParser(ICloudId $identity): bool {
		try {
			$legacy = $this->cloudIdManager->resolveCloudId($identity->getId());
			return !CloudId::matches($identity, $legacy);
		} catch (\InvalidArgumentException) {
			return true;
		}
	}

	/**
	 * Generate remote URL part of federated ID
	 *
	 * @return string url of the current server
	 */
	public function generateRemoteURL(): string {
		return $this->urlGenerator->getAbsoluteURL('/');
	}

	/**
	 * Check if two federated cloud IDs refer to the same user
	 *
	 * @return bool true if both users and servers are the same
	 */
	public function compareAddresses(string $user1, string $server1, string $user2, string $server2): bool {
		if (!self::sameServer($server1, $server2, true)) {
			return false;
		}

		$user1 = $this->userManager->getUserNameFromLoginName($user1);
		$user2 = $this->userManager->getUserNameFromLoginName($user2);
		return $user1 === $user2;
	}

	public static function sameServer(string $first, string $second, bool $ignoreScheme = false): bool {
		$normalize = static function (string $url) use ($ignoreScheme): array {
			$parts = parse_url(str_contains($url, '://') ? $url : 'https://' . $url);
			if (!isset($parts['host'])) {
				return [$url];
			}
			$parts['host'] = strtolower($parts['host']);
			if (($parts['scheme'] ?? null) === 'https' && ($parts['port'] ?? null) === 443) {
				unset($parts['port']);
			}
			if ($ignoreScheme) {
				unset($parts['scheme']);
			}
			$parts['path'] = rtrim($parts['path'] ?? '', '/');
			return $parts;
		};
		return $normalize($first) === $normalize($second);
	}

	/**
	 * Remove protocol from URL
	 */
	public function removeProtocolFromUrl(string $url): string {
		if (str_starts_with($url, 'https://')) {
			return substr($url, strlen('https://'));
		} elseif (str_starts_with($url, 'http://')) {
			return substr($url, strlen('http://'));
		}

		return $url;
	}

	/**
	 * Check if the url contain the protocol (http or https).
	 */
	public function urlContainProtocol(string $url): bool {
		return str_starts_with($url, 'https://') || str_starts_with($url, 'http://');
	}
}
