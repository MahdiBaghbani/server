<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Collaboration\Collaborators;

use OC\Core\AppInfo\ConfigLexicon;
use OC\Federation\CloudId;
use OC\Federation\CloudIdManager;
use OCA\Federation\TrustedServers;
use OCP\Collaboration\Collaborators\ISearchPlugin;
use OCP\Collaboration\Collaborators\ISearchResult;
use OCP\Collaboration\Collaborators\SearchResultType;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\Federation\ICloudId;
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
	public function search(string $search, int $limit, int $offset, ISearchResult $searchResult, bool $ocmContacts = false): bool {
		$resultType = new SearchResultType('remotes');
		$allowSelection = $ocmContacts && $this->appConfig->getValueBool('core', ConfigLexicon::OCM_IDENTITY_WRITES);
		$cardLimit = $ocmContacts ? max($limit, Constants::SHARING_MAX_AUTOCOMPLETE_RESULTS_DEFAULT) : $limit;
		$cardOffset = $ocmContacts ? 0 : $offset;
		$matches = $exact = $ids = [];
		$hiddenMatch = false;

		// CardDAV pages each book separately. Count distinct suggestions across those batches.
		do {
			$contacts = $this->contactsManager->search(mb_strcut($search, 0, 254), ['CLOUD', 'FN', 'EMAIL'], [
				'types' => true,
				'limit' => $ocmContacts ? $cardLimit + 1 : $cardLimit,
				'offset' => $cardOffset,
				'enumeration' => false,
				'fullmatch' => false,
			]);
			[$batch, $moreCards, $hidden] = $this->contactMatches($contacts, $search, $cardLimit, $ocmContacts, $allowSelection);
			$hiddenMatch = $hiddenMatch || $hidden;
			if (!$this->shareeEnumeration) {
				$batch['wide'] = [];
			}
			if (!$ocmContacts) {
				break;
			}

			$previous = count($matches);
			$ids += array_diff_key($batch['id'], $matches);
			$exact += $ids + array_diff_key($batch['exact'], $matches);
			$matches += $exact + $batch['wide'];
			$cardOffset += $cardLimit;

			// A batch without eligible addresses ends the current page, even for an empty query.
			if ($moreCards && count($matches) === $previous) {
				$matches = array_pad($matches, $previous + $limit - $previous % $limit, null);
			}
		} while ($moreCards && count($matches) < $offset + $limit);

		if ($ocmContacts) {
			$page = array_filter(array_slice($matches, $offset, $limit));
			$exact = array_intersect_key($page, $exact);
			$wide = array_diff_key($page, $exact);
		} else {
			$ids = $batch['id'];
			$exact = $ids + $batch['exact'];
			$wide = array_slice(array_diff_key($batch['wide'], $exact), $offset, $limit);
		}
		if (array_intersect_key($exact, $ids)) {
			$searchResult->markExactIdMatch($resultType);
		}

		if ($offset === 0 && !$hiddenMatch && !$searchResult->hasExactIdMatch($resultType) && $this->cloudIdManager->isValidCloudId($search)) {
			try {
				[$remoteUser, $serverUrl] = $this->splitUserRemote($search);
				$localUser = $this->userManager->get($remoteUser);
				if (($localUser === null || $search !== $localUser->getCloudId())
					&& (!$moreCards || !self::hasMarkedAddress($this->contactsManager, $search))) {
					$exact[] = [
						'label' => $remoteUser . " ($serverUrl)",
						'uuid' => $remoteUser,
						'name' => $remoteUser,
						'value' => $this->remoteValue($search, $serverUrl, $ocmContacts ? $remoteUser : null),
					];
				}
			} catch (\InvalidArgumentException $e) {
			}
		}

		$searchResult->addResultSet($resultType, array_values($wide), array_values($exact));

		return !$ocmContacts || $moreCards || count($matches) > $offset + $limit;
	}

	private function contactMatches(array $contacts, string $search, int $cardLimit, bool $ocmContacts, bool $allowSelection): array {
		$result = ['id' => [], 'exact' => [], 'wide' => []];
		$hiddenMatch = false;
		$moreCards = !$ocmContacts && count($contacts) >= $cardLimit;
		$lowerSearch = strtolower($search);
		$bookCounts = [];
		foreach ($contacts as $index => $contact) {
			$book = $contact['addressbook-key'] ?? '';
			$bookCounts[$book] = ($bookCounts[$book] ?? 0) + 1;
			if ($ocmContacts && $bookCounts[$book] > $cardLimit) {
				$moreCards = true;
				continue;
			}
			if (!isset($contact['UID']) || isset($contact['isLocalSystemBook']) || isset($contact['isVirtualAddressbook'])) {
				continue;
			}
			$canSelect = $allowSelection && isset($contact['addressbook-key']);
			$emails = [];
			foreach ((array)($contact['EMAIL'] ?? []) as $email) {
				$email = is_array($email) ? ($email['value'] ?? null) : $email;
				if (is_string($email) && $email !== '') {
					$emails[] = $email;
				}
			}
			$name = $contact['FN'] ?? '';
			$contactMatch = strtolower($name) === $lowerSearch || in_array($lowerSearch, array_map('strtolower', $emails), true);
			foreach ((array)($contact['CLOUD'] ?? []) as $entry) {
				$cloudId = is_array($entry) ? ($entry['value'] ?? null) : $entry;
				if (!is_string($cloudId)) {
					continue;
				}
				$marked = ($entry[IManager::CLOUD_OCM] ?? null) === '1';
				$idMatch = $marked ? self::matchesAddress($cloudId, $search) : strtolower($cloudId) === $lowerSearch;
				try {
					$target = $this->resolveContact($cloudId, $marked, $canSelect);
				} catch (\InvalidArgumentException) {
					$hiddenMatch = $hiddenMatch || ($marked && $idMatch);
					continue;
				}
				$remoteUser = $target->getUser();
				$serverUrl = $this->cloudIdManager->removeProtocolFromUrl($target->getRemote(), true);
				$serverKey = $ocmContacts ? self::serverKey($target->getRemote()) : $serverUrl;
				$key = ($ocmContacts ? '' : $index) . "\0" . $remoteUser . "\0" . $serverKey;
				$bucket = $idMatch ? 'id' : ($contactMatch ? 'exact' : 'wide');
				if (isset($result[$bucket][$key])) {
					continue;
				}
				$localUser = $this->userManager->get($remoteUser);
				if ($localUser !== null && $localUser->isEnabled() && $remoteUser !== $this->userId && $cloudId === $localUser->getCloudId()) {
					$result['wide']['local' . $key] = [
						'label' => $name,
						'uuid' => $contact['UID'],
						'value' => [
							'shareType' => IShare::TYPE_USER,
							'shareWith' => $remoteUser,
						],
						'shareWithDisplayNameUnique' => $emails[0] ?? $contact['UID'],
					];
				}
				$value = $this->remoteValue($cloudId, $serverUrl, $ocmContacts ? $remoteUser : null);
				if ($marked && $canSelect) {
					$value['ocmContact'] = self::ocmContactId($contact['addressbook-key'], $contact['UID'], $cloudId);
				}
				$result[$bucket][$key] = [
					'label' => $name . " ($cloudId)",
					'uuid' => $contact['UID'],
					'name' => $name,
					'type' => $entry['type'] ?? '',
					'value' => $value,
				];
			}
		}

		return [$result, $moreCards, $hiddenMatch];
	}

	private static function serverKey(string $server): string {
		$parts = parse_url(str_contains($server, '://') ? $server : 'https://' . $server);
		if (!isset($parts['host'])) {
			return $server;
		}
		$parts['host'] = strtolower($parts['host']);
		if (($parts['scheme'] ?? null) === 'https' && ($parts['port'] ?? null) === 443) {
			unset($parts['port']);
		}
		$parts['path'] = rtrim($parts['path'] ?? '', '/');
		return serialize($parts);
	}

	private function remoteValue(string $address, string $server, ?string $user): array {
		$value = [
			'shareType' => IShare::TYPE_REMOTE,
			'shareWith' => $address,
			'server' => $server,
			'isTrustedServer' => $this->trustedServers?->isTrustedServer($server) ?? false,
		];
		if ($user !== null) {
			$value['user'] = $user;
		}
		return $value;
	}

	private function resolveContact(string $address, bool $marked, bool $canSelect): ICloudId {
		if (!$marked) {
			return $this->cloudIdManager->resolveCloudId($address);
		}
		$target = CloudId::fromOcm($address);
		if (mb_strlen($address) > 255) {
			throw new \InvalidArgumentException('Share recipient exceeds 255 characters');
		}
		if ($this->cloudIdManager instanceof CloudIdManager) {
			$registered = $this->cloudIdManager->resolveWithRegisteredResolver($address);
			if ($registered !== null) {
				return $registered;
			}
		}
		if (!$canSelect && !CloudId::matches($target, $this->cloudIdManager->resolveCloudId($address))) {
			throw new \InvalidArgumentException('OCM contact selection required');
		}
		return $target;
	}

	private static function matchesAddress(string $address, string $search): bool {
		$at = strrpos($address, '@');
		return $at !== false && str_starts_with($search, substr($address, 0, $at + 1))
			&& strcasecmp(substr($address, $at + 1), substr($search, $at + 1)) === 0;
	}

	public static function ocmContactId(string $book, string $uid, string $address): string {
		return 'ocm:' . hash('sha256', json_encode([$book, $uid, $address], JSON_THROW_ON_ERROR));
	}

	public static function isOcmContact(IManager $contacts, string $selection, string $address): bool {
		if ($selection === '' || mb_strlen($address) > 255) {
			return false;
		}
		try {
			CloudId::fromOcm($address);
		} catch (\InvalidArgumentException) {
			return false;
		}
		return self::hasMarkedAddress($contacts, $address, $selection);
	}

	private static function hasMarkedAddress(IManager $contacts, string $address, ?string $selection = null): bool {
		// CardDAV indexes only the first 254 bytes. Compare the complete value on the card.
		$matches = $contacts->search(mb_strcut($address, 0, 254), ['CLOUD'], [
			'types' => true,
			'enumeration' => false,
			'fullmatch' => false,
			'strict_search' => $selection !== null,
		]);
		foreach ($matches as $contact) {
			if (!isset($contact['addressbook-key'], $contact['UID']) || isset($contact['isLocalSystemBook']) || isset($contact['isVirtualAddressbook'])) {
				continue;
			}
			if ($selection !== null && self::ocmContactId($contact['addressbook-key'], $contact['UID'], $address) !== $selection) {
				continue;
			}
			foreach ((array)($contact['CLOUD'] ?? []) as $entry) {
				if (($entry[IManager::CLOUD_OCM] ?? null) === '1'
					&& ($selection === null ? self::matchesAddress($entry['value'], $address) : $entry['value'] === $address)) {
					return true;
				}
			}
		}
		return false;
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
