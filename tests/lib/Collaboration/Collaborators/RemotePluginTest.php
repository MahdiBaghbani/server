<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Collaboration\Collaborators;

use OC\Collaboration\Collaborators\RemoteGroupPlugin;
use OC\Collaboration\Collaborators\RemotePlugin;
use OC\Collaboration\Collaborators\SearchResult;
use OC\Federation\CloudIdManager;
use OCA\Federation\TrustedServers;
use OCP\Collaboration\Collaborators\SearchResultType;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationProvider;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudIdManager;
use OCP\Federation\ICloudIdResolver;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class RemotePluginTest extends TestCase {
	/** @var IUserManager|\PHPUnit\Framework\MockObject\MockObject */
	protected $userManager;

	/** @var IConfig|\PHPUnit\Framework\MockObject\MockObject */
	protected $config;

	/** @var IManager|\PHPUnit\Framework\MockObject\MockObject */
	protected $contactsManager;

	/** @var ICloudIdManager|\PHPUnit\Framework\MockObject\MockObject */
	protected $cloudIdManager;

	protected IAppConfig|MockObject $appConfig;
	protected ICloudIdManager|MockObject $trustedServers;

	/** @var RemotePlugin */
	protected $plugin;

	/** @var SearchResult */
	protected $searchResult;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->contactsManager = $this->createMock(IManager::class);
		$this->cloudIdManager = new CloudIdManager(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->contactsManager,
			$this->createMock(IURLGenerator::class),
			$this->createMock(IUserManager::class),
		);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->trustedServers = $this->createMock(TrustedServers::class);
		$this->searchResult = new SearchResult();
	}

	public function instantiatePlugin() {
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())
			->method('getUID')
			->willReturn('admin');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->expects($this->any())
			->method('getUser')
			->willReturn($user);
		$this->plugin = new RemotePlugin($this->contactsManager, $this->cloudIdManager, $this->config, $this->userManager, $userSession, $this->appConfig, $this->trustedServers);
	}

	/**
	 *
	 * @param string $searchTerm
	 * @param array $contacts
	 * @param bool $shareeEnumeration
	 * @param array $expected
	 * @param bool $exactIdMatch
	 * @param bool $reachedEnd
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataGetRemote')]
	public function testSearch($searchTerm, array $contacts, $shareeEnumeration, array $expected, $exactIdMatch, $reachedEnd): void {
		$this->config->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(
				function ($appName, $key, $default) use ($shareeEnumeration) {
					if ($appName === 'core' && $key === 'shareapi_allow_share_dialog_user_enumeration') {
						return $shareeEnumeration ? 'yes' : 'no';
					}
					return $default;
				}
			);

		$this->instantiatePlugin();

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturnCallback(function ($search, $searchAttributes) use ($searchTerm, $contacts) {
				if ($search === $searchTerm) {
					return $contacts;
				}
				return [];
			});

		$moreResults = $this->plugin->search($searchTerm, 2, 0, $this->searchResult);
		$result = $this->searchResult->asArray();

		$this->assertSame($exactIdMatch, $this->searchResult->hasExactIdMatch(new SearchResultType('remotes')));
		$this->assertEquals($expected, $result);
		$this->assertSame($reachedEnd, $moreResults);
	}

	/**
	 *
	 * @param string $remote
	 * @param string $expectedUser
	 * @param string $expectedUrl
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestSplitUserRemote')]
	public function testSplitUserRemote($remote, $expectedUser, $expectedUrl): void {
		$this->instantiatePlugin();

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		[$remoteUser, $remoteUrl] = $this->plugin->splitUserRemote($remote);
		$this->assertSame($expectedUser, $remoteUser);
		$this->assertSame($expectedUrl, $remoteUrl);
	}

	/**
	 * @param string $id
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataTestSplitUserRemoteError')]
	public function testSplitUserRemoteError($id): void {
		$this->expectException(\Exception::class);

		$this->instantiatePlugin();
		$this->plugin->splitUserRemote($id);
	}

	public function testMixedCloudValuesOnOneCard(): void {
		$this->appConfig->method('getValueBool')->with('core', 'ocm_identity_writes')->willReturn(true);
		$this->instantiatePlugin();
		$id = 'alice@issuer.example/realm@cloud.example';
		$this->contactsManager->method('search')->willReturn([[
			'UID' => 'card', 'addressbook-key' => 'book', 'FN' => 'Alice',
			'CLOUD' => [
				['value' => $id, 'type' => '', 'X-OCM' => '1'],
				['value' => $id, 'type' => ''],
				['value' => 'alice@cloud.example', 'type' => '', 'X-OCM' => '1'],
				['value' => 'alice@cloud.example', 'type' => ''],
			],
		]]);

		$this->plugin->search('Alice', 10, 0, $this->searchResult, true);
		$values = array_column($this->searchResult->asArray()['exact']['remotes'], 'value');
		self::assertSame(['cloud.example', 'issuer.example/realm@cloud.example', 'cloud.example'], array_column($values, 'server'));
		self::assertSame(['alice@issuer.example/realm', 'alice', 'alice'], array_column($values, 'user'));
		self::assertSame($id, $values[0]['shareWith']);
		self::assertNotEmpty($values[0]['ocmContact']);
		self::assertNotEmpty($values[2]['ocmContact']);
		self::assertArrayNotHasKey('ocmContact', $values[1]);

		$legacy = new SearchResult();
		$this->plugin->search($id, 10, 0, $legacy);
		self::assertSame(['issuer.example/realm@cloud.example'], array_column(array_column($legacy->asArray()['exact']['remotes'], 'value'), 'server'));
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false, true])]
	#[\PHPUnit\Framework\Attributes\TestWith([true, false])]
	public function testHiddenContactBeyondPagePreventsFallback(bool $optIn, bool $writes): void {
		$this->appConfig->method('getValueBool')->willReturn($writes);
		$this->instantiatePlugin();
		$id = 'alice@issuer.example/realm@cloud.example';
		$this->contactsManager->method('search')->willReturnCallback(static function ($search, $fields, $options) use ($id) {
			$contacts = [
				['UID' => 'other', 'FN' => 'Other'],
				['UID' => 'card', 'FN' => 'Alice', 'addressbook-key' => 'book',
					'CLOUD' => [['value' => $id, 'type' => '', 'X-OCM' => '1']]],
			];
			return array_slice($contacts, $options['offset'] ?? 0, $options['limit'] ?? null);
		});

		$this->plugin->search($id, 1, 0, $this->searchResult, $optIn);
		self::assertSame([], $this->searchResult->asArray()['exact']['remotes']);
		self::assertFalse($this->searchResult->hasExactIdMatch(new SearchResultType('remotes')));
	}

	private function searchBooks(array ...$books): void {
		$this->config->method('getAppValue')->willReturn('yes');
		$this->appConfig->method('getValueBool')->willReturn(true);
		$this->instantiatePlugin();
		$this->contactsManager->method('search')->willReturnCallback(static function ($search, $fields, $options) use ($books) {
			$contacts = [];
			foreach ($books as $key => $book) {
				foreach (array_slice($book, $options['offset'], $options['limit']) as $card) {
					$contacts[] = $card + ['addressbook-key' => (string)$key];
				}
			}
			return $contacts;
		});
	}

	public function testLegacyPagesKeepSeparateCards(): void {
		$alice = ['FN' => 'Alice', 'CLOUD' => 'alice@one.example'];
		$this->searchBooks([['UID' => 'a'] + $alice], [
			['UID' => 'b0'] + $alice, ['UID' => 'b1'] + $alice, ['UID' => 'b2'] + $alice,
		]);
		$this->plugin->search('Alice', 2, 0, $this->searchResult);
		self::assertSame(['a', 'b0', 'b1'], array_column($this->searchResult->asArray()['exact']['remotes'], 'uuid'));
		$next = new SearchResult();
		$this->plugin->search('Alice', 2, 2, $next);
		self::assertSame(['b2'], array_column($next->asArray()['exact']['remotes'], 'uuid'));
	}

	public function testOnlyOptInMergesEquivalentServers(): void {
		$distinct = ['Alice@EXAMPLE.org:443/Cloud', 'alice@example.org/Cloud', 'Alice@example.org/cloud',
			'Alice@http://example.org/Cloud', 'Alice@example.org:8443/Cloud'];
		$addresses = [...$distinct, 'Alice@example.org:443/Cloud', 'Alice@EXAMPLE.org/Cloud'];
		$this->searchBooks([['UID' => 'a', 'FN' => 'Alice', 'CLOUD' => $addresses]]);

		foreach ([true, false] as $optIn) {
			$result = new SearchResult();
			$this->plugin->search('Alice', 10, 0, $result, $optIn);
			$values = array_column($result->asArray()['exact']['remotes'], 'value');
			self::assertSame($optIn ? $distinct : $addresses, array_column($values, 'shareWith'));
			self::assertSame('EXAMPLE.org:443/Cloud', $values[0]['server']);
		}
	}

	public function testExactContactInAnotherBookWins(): void {
		$this->searchBooks([
			['UID' => 'a', 'FN' => 'Alice A', 'CLOUD' => 'alice@one.example'],
			['UID' => 'b', 'FN' => 'Alice B', 'CLOUD' => 'b@one.example'],
			['UID' => 'c', 'FN' => 'Alice C', 'CLOUD' => 'c@one.example'],
		], [
			['UID' => 'exact', 'FN' => 'Alice', 'CLOUD' => 'alice@one.example'],
		]);
		$this->plugin->search('Alice', 2, 0, $this->searchResult, true);
		$result = $this->searchResult->asArray();
		self::assertSame(['exact'], array_column($result['exact']['remotes'], 'uuid'));
		self::assertNotContains('a', array_column($result['remotes'], 'uuid'));
	}

	public function testOcmContactOnSecondPage(): void {
		$this->searchBooks([
			['UID' => 'empty', 'FN' => 'Alison'],
			['UID' => '1', 'FN' => 'Alice', 'CLOUD' => ['alice@one.example', 'ali@one.example']],
			['UID' => '2', 'FN' => 'Alina',
				'CLOUD' => [['value' => 'alina@id.example/a@two.example', 'X-OCM' => '1', 'type' => '']]],
			['UID' => '3', 'FN' => 'Aline', 'CLOUD' => 'aline@three.example'],
		]);
		self::assertTrue($this->plugin->search('Ali', 2, 0, $this->searchResult, true));
		self::assertSame(['Alice', 'Alice'], array_column($this->searchResult->asArray()['remotes'], 'name'));
		$next = new SearchResult();
		self::assertFalse($this->plugin->search('Ali', 2, 2, $next, true));
		self::assertSame(['Alina', 'Aline'], array_column($next->asArray()['remotes'], 'name'));
	}

	public function testSparseBooksPageDistinctDestinations(): void {
		$this->searchBooks([
			['UID' => 'empty', 'FN' => 'Alice'],
			['UID' => 'one', 'FN' => 'Alice', 'CLOUD' => ['a@one.example', 'b@one.example', 'c@one.example']],
		], [
			['UID' => 'other', 'FN' => 'Alice', 'CLOUD' => ['a@one.example', 'd@one.example']],
		]);
		$users = [];
		foreach ([0, 2] as $offset) {
			$page = new SearchResult();
			self::assertSame($offset === 0, $this->plugin->search('Alice', 2, $offset, $page, true));
			$rows = $page->asArray()['exact']['remotes'];
			self::assertCount(2, $rows);
			$users = array_merge($users, array_column(array_column($rows, 'value'), 'user'));
		}
		self::assertEqualsCanonicalizing(['a', 'b', 'c', 'd'], $users);
	}

	public function testSparsePageAcrossCardBatches(): void {
		$cards = array_fill(0, Constants::SHARING_MAX_AUTOCOMPLETE_RESULTS_DEFAULT - 1, ['FN' => 'Alice']);
		$cards[] = ['UID' => 'a', 'FN' => 'Alice', 'CLOUD' => 'a@one.example'];
		$cards[] = ['UID' => 'b', 'FN' => 'Alice', 'CLOUD' => ['a@one.example', 'b@one.example', 'c@one.example']];
		$this->searchBooks($cards);
		self::assertTrue($this->plugin->search('Ali', 2, 0, $this->searchResult, true));
		self::assertSame(['a', 'b'], array_column($this->searchResult->asArray()['remotes'], 'uuid'));
		$next = new SearchResult();
		self::assertFalse($this->plugin->search('Ali', 2, 2, $next, true));
		self::assertSame(['c'], array_column(array_column($next->asArray()['remotes'], 'value'), 'user'));
	}

	public function testRegisteredResolverOnLegacySearch(): void {
		$id = 'alias@other.example';
		$resolver = $this->createMock(ICloudIdResolver::class);
		$resolver->method('isValidCloudId')->willReturn(true);
		$resolver->expects(self::once())->method('resolveCloudId')->with($id)
			->willReturn($this->cloudIdManager->createCloudId($id, 'alice', 'https://cloud.example'));
		$this->cloudIdManager->registerCloudIdResolver($resolver);
		$this->searchBooks([['UID' => 'a', 'CLOUD' => [['value' => $id, 'X-OCM' => '1']]]]);
		$this->plugin->search($id, 1, 0, $this->searchResult);
		self::assertSame('cloud.example', $this->searchResult->asArray()['exact']['remotes'][0]['value']['server']);
	}

	public function testInvalidRemoteGroupDoesNotPreventUserMatch(): void {
		$id = 'Zoë@cloud.example';
		$this->searchBooks([['UID' => 'card', 'CLOUD' => [['value' => $id, 'X-OCM' => '1']]]]);
		$provider = $this->createMock(ICloudFederationProvider::class);
		$provider->method('getSupportedShareTypes')->willReturn(['group']);
		$manager = $this->createMock(ICloudFederationProviderManager::class);
		$manager->method('getCloudFederationProvider')->willReturn($provider);
		$groups = new RemoteGroupPlugin($manager, $this->cloudIdManager);

		$this->plugin->search($id, 2, 0, $this->searchResult, true);
		$groups->search($id, 2, 0, $this->searchResult);
		$exact = $this->searchResult->asArray()['exact'];
		self::assertSame([], $exact['remote_groups']);
		self::assertSame('Zoë', $exact['remotes'][0]['value']['user']);
	}

	public function testTrustedServerMetadata(): void {
		$this->config->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(
				function ($appName, $key, $default) {
					if ($appName === 'core' && $key === 'shareapi_allow_share_dialog_user_enumeration') {
						return 'yes';
					}
					return $default;
				}
			);

		$this->trustedServers->expects($this->any())
			->method('isTrustedServer')
			->willReturnCallback(function ($serverUrl) {
				return $serverUrl === 'trustedserver.com';
			});

		$this->instantiatePlugin();

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->plugin->search('test@trustedserver.com', 2, 0, $this->searchResult);
		$result = $this->searchResult->asArray();

		$this->assertNotEmpty($result['exact']['remotes']);
		$this->assertTrue($result['exact']['remotes'][0]['value']['isTrustedServer']);
	}

	public function testEmailSearchInContacts(): void {
		$this->config->expects($this->any())
			->method('getAppValue')
			->willReturnCallback(
				function ($appName, $key, $default) {
					if ($appName === 'core' && $key === 'shareapi_allow_share_dialog_user_enumeration') {
						return 'yes';
					}
					return $default;
				}
			);

		$this->trustedServers->expects($this->any())
			->method('isTrustedServer')
			->willReturnCallback(function ($serverUrl) {
				return $serverUrl === 'trustedserver.com';
			});

		$this->instantiatePlugin();

		$this->contactsManager->expects($this->once())
			->method('search')
			->with('john@gmail.com', ['CLOUD', 'FN', 'EMAIL'])
			->willReturn([
				[
					'FN' => 'John Doe',
					'EMAIL' => [['value' => 'john@gmail.com']],
					'CLOUD' => 'john@trustedserver.com',
					'UID' => 'john-contact-id'
				]
			]);

		$this->plugin->search('john@gmail.com', 2, 0, $this->searchResult);
		$result = $this->searchResult->asArray();

		$this->assertNotEmpty($result['exact']['remotes']);
		$this->assertEquals('john@trustedserver.com', $result['exact']['remotes'][0]['value']['shareWith']);
		$this->assertTrue($result['exact']['remotes'][0]['value']['isTrustedServer']);
	}

	public static function dataGetRemote() {
		return [
			['test', [], true, ['remotes' => [], 'exact' => ['remotes' => []]], false, true],
			['test', [], false, ['remotes' => [], 'exact' => ['remotes' => []]], false, true],
			[
				'test@remote',
				[],
				true,
				['remotes' => [], 'exact' => ['remotes' => [['label' => 'test (remote)', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'test@remote', 'server' => 'remote', 'isTrustedServer' => false], 'uuid' => 'test', 'name' => 'test']]]],
				false,
				true,
			],
			[
				'test@remote',
				[],
				false,
				['remotes' => [], 'exact' => ['remotes' => [['label' => 'test (remote)', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'test@remote', 'server' => 'remote', 'isTrustedServer' => false], 'uuid' => 'test', 'name' => 'test']]]],
				false,
				true,
			],
			[
				'test',
				[
					[
						'UID' => 'uid',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid1',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				true,
				['remotes' => [['name' => 'User @ Localhost', 'label' => 'User @ Localhost (username@localhost)', 'uuid' => 'uid1', 'type' => '', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'username@localhost', 'server' => 'localhost', 'isTrustedServer' => false]]], 'exact' => ['remotes' => []]],
				false,
				true,
			],
			[
				'test',
				[
					[
						'UID' => 'uid',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				false,
				['remotes' => [], 'exact' => ['remotes' => []]],
				false,
				true,
			],
			[
				'test@remote',
				[
					[
						'UID' => 'uid',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				true,
				['remotes' => [['name' => 'User @ Localhost', 'label' => 'User @ Localhost (username@localhost)', 'uuid' => 'uid', 'type' => '', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'username@localhost', 'server' => 'localhost', 'isTrustedServer' => false]]], 'exact' => ['remotes' => [['label' => 'test (remote)', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'test@remote', 'server' => 'remote', 'isTrustedServer' => false], 'uuid' => 'test', 'name' => 'test']]]],
				false,
				true,
			],
			[
				'test@remote',
				[
					[
						'UID' => 'uid',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				false,
				['remotes' => [], 'exact' => ['remotes' => [['label' => 'test (remote)', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'test@remote', 'server' => 'remote', 'isTrustedServer' => false], 'uuid' => 'test', 'name' => 'test']]]],
				false,
				true,
			],
			[
				'username@localhost',
				[
					[
						'UID' => 'uid3',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => '2',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid1',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				true,
				['remotes' => [], 'exact' => ['remotes' => [['name' => 'User @ Localhost', 'label' => 'User @ Localhost (username@localhost)', 'uuid' => 'uid1', 'type' => '', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'username@localhost', 'server' => 'localhost', 'isTrustedServer' => false]]]]],
				true,
				true,
			],
			[
				'username@localhost',
				[
					[
						'UID' => 'uid3',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid2',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid1',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				false,
				['remotes' => [], 'exact' => ['remotes' => [['name' => 'User @ Localhost', 'label' => 'User @ Localhost (username@localhost)', 'uuid' => 'uid1', 'type' => '', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'username@localhost', 'server' => 'localhost', 'isTrustedServer' => false]]]]],
				true,
				true,
			],
			// contact with space
			[
				'user name@localhost',
				[
					[
						'UID' => 'uid1',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid2',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid3',
						'FN' => 'User Name @ Localhost',
						'CLOUD' => [
							'user name@localhost',
						],
					],
				],
				false,
				['remotes' => [], 'exact' => ['remotes' => [['name' => 'User Name @ Localhost', 'label' => 'User Name @ Localhost (user name@localhost)', 'uuid' => 'uid3', 'type' => '', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'user name@localhost', 'server' => 'localhost', 'isTrustedServer' => false]]]]],
				true,
				true,
			],
			// remote with space, no contact
			[
				'user space@remote',
				[
					[
						'UID' => 'uid3',
						'FN' => 'User3 @ Localhost',
					],
					[
						'UID' => 'uid2',
						'FN' => 'User2 @ Localhost',
						'CLOUD' => [
						],
					],
					[
						'UID' => 'uid1',
						'FN' => 'User @ Localhost',
						'CLOUD' => [
							'username@localhost',
						],
					],
				],
				false,
				['remotes' => [], 'exact' => ['remotes' => [['label' => 'user space (remote)', 'value' => ['shareType' => IShare::TYPE_REMOTE, 'shareWith' => 'user space@remote', 'server' => 'remote', 'isTrustedServer' => false], 'uuid' => 'user space', 'name' => 'user space']]]],
				false,
				true,
			],
		];
	}

	public static function dataTestSplitUserRemote(): array {
		$userPrefix = ['user@name', 'username'];
		$protocols = ['', 'http://', 'https://'];
		$remotes = [
			'localhost',
			'local.host',
			'dev.local.host',
			'dev.local.host/path',
			'dev.local.host/at@inpath',
			'127.0.0.1',
			'::1',
			'::192.0.2.128',
			'::192.0.2.128/at@inpath',
		];

		$testCases = [];
		foreach ($userPrefix as $user) {
			foreach ($remotes as $remote) {
				foreach ($protocols as $protocol) {
					$baseUrl = $user . '@' . $protocol . $remote;

					if ($protocol === 'https://') {
						// https:// protocol is not expected in the final result
						$protocol = '';
					}

					$testCases[] = [$baseUrl, $user, $protocol . $remote];
					$testCases[] = [$baseUrl . '/', $user, $protocol . $remote];
					$testCases[] = [$baseUrl . '/index.php', $user, $protocol . $remote];
					$testCases[] = [$baseUrl . '/index.php/s/token', $user, $protocol . $remote];
				}
			}
		}
		return $testCases;
	}

	public static function dataTestSplitUserRemoteError(): array {
		return [
			// Invalid path
			['user@'],

			// Invalid user
			['@server'],
			['us/er@server'],
			['us:er@server'],

			// Invalid splitting
			['user'],
			[''],
			['us/erserver'],
			['us:erserver'],
		];
	}
}
