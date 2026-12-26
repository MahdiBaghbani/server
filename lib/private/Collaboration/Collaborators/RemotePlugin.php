<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Collaboration\Collaborators;

use OC\Federation\CloudId;
use OCA\Federation\TrustedServers;
use OCP\Collaboration\Collaborators\ISearchPlugin;
use OCP\Collaboration\Collaborators\ISearchResult;
use OCP\Collaboration\Collaborators\SearchResultType;
use OCP\Contacts\IManager;
use OCP\Federation\ICloudIdManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IShare;

class RemotePlugin implements ISearchPlugin {
	protected bool $shareeEnumeration;

	private string $userId;

	public function __construct(
		private IManager $contactsManager,
		private ICloudIdManager $cloudIdManager,
		private IConfig $config,
		private IUserManager $userManager,
		IUserSession $userSession,
		private IAppConfig $appConfig,
		private ?TrustedServers $trustedServers,
	) {
		$this->userId = $userSession->getUser()?->getUID() ?? '';
		$this->shareeEnumeration = $this->config->getAppValue('core', 'shareapi_allow_share_dialog_user_enumeration', 'yes') === 'yes';
	}

	#[\Override]
	public function search(string $search, int $limit, int $offset, ISearchResult $searchResult): bool {
		$result = ['wide' => [], 'exact' => []];
		$resultType = new SearchResultType('remotes');

		// Search in contacts
		$addressBookContacts = $this->contactsManager->search(mb_strcut($search, 0, 254), ['CLOUD', 'FN', 'EMAIL'], [
			'types' => true,
			'limit' => $limit,
			'offset' => $offset,
			'enumeration' => false,
			'fullmatch' => false,
		]);
		if ($offset === 0 && str_contains($search, '@')) {
			// A marked address outside this page must still take precedence over a synthetic result.
			foreach (self::matchingOcmContacts($this->contactsManager, $search, forSearch: true) as $contact) {
				$addressBookContacts[] = $contact;
			}
		}
		$seen = [];
		$lowerSearch = strtolower($search);
		foreach ($addressBookContacts as $contact) {
			if (isset($contact['isLocalSystemBook']) || isset($contact['isVirtualAddressbook'])) {
				continue;
			}
			$emails = [];
			foreach ((array)($contact['EMAIL'] ?? []) as $email) {
				$email = is_array($email) ? ($email['value'] ?? null) : $email;
				if (is_string($email) && $email !== '') {
					$emails[] = $email;
				}
			}
			$contactMatch = strtolower($contact['FN'] ?? '') === $lowerSearch
				|| in_array($lowerSearch, array_map('strtolower', $emails), true);
			foreach ((array)($contact['CLOUD'] ?? []) as $entry) {
				$cloudId = is_array($entry) ? ($entry['value'] ?? null) : $entry;
				if (!is_string($cloudId) || !isset($contact['UID'])) {
					continue;
				}
				$marked = self::isOcmValue($entry);
				if ($marked && $cloudId === $search) {
					$searchResult->markExactIdMatch($resultType);
				}
				$ocm = $marked && !$this->isLegacyProviderUrl($cloudId);
				try {
					if ($ocm) {
						if (!isset($contact['addressbook-key']) || mb_strlen($cloudId) > 255) {
							continue;
						}
						$target = CloudId::fromOcm($cloudId);
						$remoteUser = $target->getUser();
						$serverUrl = $this->cloudIdManager->removeProtocolFromUrl($target->getRemote(), true);
					} else {
						[$remoteUser, $serverUrl] = $this->splitUserRemote($cloudId);
					}
				} catch (\InvalidArgumentException) {
					continue;
				}

				if ($marked && isset($contact['addressbook-key'])) {
					$selection = self::ocmContactId($contact['addressbook-key'], $contact['UID'], $cloudId);
					if (isset($seen[$selection])) {
						continue;
					}
					$seen[$selection] = true;
				}

				$localUser = $ocm ? null : $this->userManager->get($remoteUser);
				if ($localUser !== null && $localUser->isEnabled() && $remoteUser !== $this->userId && $cloudId === $localUser->getCloudId()) {
					$result['wide'][] = [
						'label' => $contact['FN'],
						'uuid' => $contact['UID'],
						'value' => [
							'shareType' => IShare::TYPE_USER,
							'shareWith' => $remoteUser,
						],
						'shareWithDisplayNameUnique' => $emails[0] ?? $contact['UID'],
					];
				}

				$idMatch = $ocm ? self::matchesOcmAddress($cloudId, $search) : strtolower($cloudId) === $lowerSearch;
				if ($idMatch) {
					$searchResult->markExactIdMatch($resultType);
				}
				$suggestion = [
					'label' => $contact['FN'] . " ($cloudId)",
					'uuid' => $contact['UID'],
					'name' => $contact['FN'],
					'type' => $entry['type'] ?? '',
					'value' => [
						'shareType' => IShare::TYPE_REMOTE,
						'shareWith' => $cloudId,
						'server' => $serverUrl,
						'isTrustedServer' => $this->trustedServers?->isTrustedServer($serverUrl) ?? false,
					],
				];
				if ($ocm) {
					$suggestion['value']['user'] = $remoteUser;
					$suggestion['value']['ocmContact'] = $selection;
					$suggestion['shareWithDisplayNameUnique'] = $cloudId;
				}
				$result[$contactMatch || $idMatch ? 'exact' : 'wide'][] = $suggestion;
			}
		}

		if (!$this->shareeEnumeration) {
			$result['wide'] = [];
		} else {
			$result['wide'] = array_slice($result['wide'], $offset, $limit);
		}

		if (!$searchResult->hasExactIdMatch($resultType) && $this->cloudIdManager->isValidCloudId($search) && $offset === 0) {
			try {
				[$remoteUser, $serverUrl] = $this->splitUserRemote($search);
				$localUser = $this->userManager->get($remoteUser);
				if ($localUser === null || $search !== $localUser->getCloudId()) {
					$result['exact'][] = [
						'label' => $remoteUser . " ($serverUrl)",
						'uuid' => $remoteUser,
						'name' => $remoteUser,
						'value' => [
							'shareType' => IShare::TYPE_REMOTE,
							'shareWith' => $search,
							'server' => $serverUrl,
							'isTrustedServer' => $this->trustedServers?->isTrustedServer($serverUrl) ?? false,
						],
					];
				}
			} catch (\InvalidArgumentException $e) {
			}
		}

		$searchResult->addResultSet($resultType, $result['wide'], $result['exact']);

		return true;
	}

	private static function isOcmValue(mixed $entry): bool {
		return is_array($entry) && ($entry['X-OCM'] ?? null) === '1';
	}

	private function isLegacyProviderUrl(string $address): bool {
		// Older Contacts versions also marked providers installed in a subfolder.
		$separator = strrpos($address, '@');
		if ($separator === false || $separator > strcspn($address, ':/\\')) {
			return false;
		}
		$remote = substr($address, $separator + 1);
		if (!str_contains($remote, '/') || !mb_check_encoding($remote, 'UTF-8') || preg_match('/[?#\\\\\x00-\x20\x7f]/', $remote)) {
			return false;
		}
		return CloudId::isValidOcmServer(explode('/', $this->cloudIdManager->removeProtocolFromUrl($remote), 2)[0]);
	}

	public static function ocmContactId(string $book, string $uid, string $address): string {
		return 'ocm:' . hash('sha256', json_encode([$book, $uid, $address], JSON_THROW_ON_ERROR));
	}

	public static function isOcmContact(IManager $contactsManager, string $selection, string $address): bool {
		foreach (self::matchingOcmContacts($contactsManager, $address) as $contact) {
			if (self::ocmContactId($contact['addressbook-key'], $contact['UID'], $address) === $selection) {
				return true;
			}
		}
		return false;
	}

	private static function matchesOcmAddress(string $address, string $search): bool {
		$separator = strrpos($address, '@');
		return $separator !== false
			&& str_starts_with($search, substr($address, 0, $separator + 1))
			&& strcasecmp(substr($address, $separator + 1), substr($search, $separator + 1)) === 0;
	}

	private static function matchingOcmContacts(IManager $contactsManager, string $address, bool $forSearch = false): \Generator {
		$matchProvider = $forSearch && CloudId::hasOcmServer($address);
		$contacts = $contactsManager->search(mb_strcut($address, 0, 254), ['CLOUD'], [
			'types' => true,
			'strict_search' => !$matchProvider,
			'enumeration' => false,
			'fullmatch' => false,
		]);
		foreach ($contacts as $contact) {
			if (!isset($contact['addressbook-key'], $contact['UID']) || isset($contact['isLocalSystemBook']) || isset($contact['isVirtualAddressbook'])) {
				continue;
			}
			foreach ((array)($contact['CLOUD'] ?? []) as $entry) {
				if (!self::isOcmValue($entry) || !is_string($entry['value'] ?? null)) {
					continue;
				}
				if ($matchProvider ? self::matchesOcmAddress($entry['value'], $address) : $entry['value'] === $address) {
					$contact['CLOUD'] = [$entry];
					yield $contact;
					break;
				}
			}
		}
	}

	/**
	 * split user and remote from federated cloud id
	 *
	 * @param string $address federated share address
	 * @return array [user, remoteURL]
	 * @throws \InvalidArgumentException
	 */
	public function splitUserRemote(string $address): array {
		try {
			$cloudId = $this->cloudIdManager->resolveCloudId($address);
			return [$cloudId->getUser(), $this->cloudIdManager->removeProtocolFromUrl($cloudId->getRemote(), true)];
		} catch (\InvalidArgumentException $e) {
			throw new \InvalidArgumentException('Invalid Federated Cloud ID', 0, $e);
		}
	}
}
