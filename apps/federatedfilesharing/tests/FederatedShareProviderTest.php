<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing\Tests;

use LogicException;
use OC\Federation\CloudIdManager;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\FederatedFileSharing\Notifications;
use OCA\FederatedFileSharing\TokenHandler;
use OCA\Files_Sharing\External\Storage as ExternalStorage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Contacts\IManager as IContactsManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Federation\ICloudIdResolver;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Class FederatedShareProviderTest
 *
 * @package OCA\FederatedFileSharing\Tests
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class FederatedShareProviderTest extends \Test\TestCase {
	protected IDBConnection $connection;
	protected AddressHandler&MockObject $addressHandler;
	protected Notifications&MockObject $notifications;
	protected TokenHandler&MockObject $tokenHandler;
	protected IL10N $l;
	protected LoggerInterface $logger;
	protected IRootFolder&MockObject $rootFolder;
	protected IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private bool $thirdPartySharing = true;
	private bool $identityWrites = false;
	private ?string $localUid = null;
	protected IUserManager&MockObject $userManager;
	protected \OCP\GlobalScale\IConfig&MockObject $gsConfig;
	protected IManager $shareManager;
	protected FederatedShareProvider $provider;
	protected IContactsManager&MockObject $contactsManager;
	private ICloudIdManager $cloudIdManager;
	private ICloudFederationProviderManager&MockObject $cloudFederationProviderManager;

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->notifications = $this->createMock(Notifications::class);
		$this->tokenHandler = $this->createMock(TokenHandler::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueBool')->willReturnCallback(fn ($app, $key) => match ([$app, $key]) {
			['files_sharing', 'federated_third_party_sharing_enabled'] => $this->thirdPartySharing,
			['core', 'ocm_identity_writes'] => $this->identityWrites,
		});
		$this->userManager = $this->createMock(IUserManager::class);
		//$this->addressHandler = new AddressHandler(\OC::$server->getURLGenerator(), $this->l);
		$this->addressHandler = $this->createMock(AddressHandler::class);
		$this->contactsManager = $this->createMock(IContactsManager::class);
		$this->cloudIdManager = new CloudIdManager(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IEventDispatcher::class),
			$this->contactsManager,
			$this->createMock(IURLGenerator::class),
			$this->userManager,
		);
		$this->gsConfig = $this->createMock(\OCP\GlobalScale\IConfig::class);

		$this->userManager->method('userExists')->willReturnCallback(fn (string $userId): bool => $userId === $this->localUid || !str_contains($userId, '@'));

		$this->cloudFederationProviderManager = $this->createMock(ICloudFederationProviderManager::class);

		$this->provider = new FederatedShareProvider(
			$this->connection,
			$this->addressHandler,
			$this->notifications,
			$this->tokenHandler,
			$this->l,
			$this->rootFolder,
			$this->config,
			$this->userManager,
			$this->cloudIdManager,
			$this->gsConfig,
			$this->cloudFederationProviderManager,
			$this->logger,
			Server::get(ITimeFactory::class),
			$this->appConfig,
		);

		$this->shareManager = Server::get(IManager::class);
	}

	protected function tearDown(): void {
		$this->connection->getQueryBuilder()->delete('share')->executeStatement();
		$this->connection->getQueryBuilder()->delete('federated_reshares')->executeStatement();

		parent::tearDown();
	}

	public static function dataTestCreate(): array {
		return [
			[null, null],
			[new \DateTime('2020-03-01T01:02:03'), '2020-03-01 01:02:03'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestCreate')]
	public function testCreate(?\DateTime $expirationDate, ?string $expectedDataDate): void {
		$share = $this->shareManager->newShare();

		/** @var File&MockObject $node */
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setExpirationDate($expirationDate)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost',
				IShare::TYPE_REMOTE,
				19
			)
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->provider->create($share);

		$qb = $this->connection->getQueryBuilder();
		$stmt = $qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($share->getId())))
			->executeQuery();

		$data = $stmt->fetchAssociative();
		$stmt->closeCursor();

		$expected = [
			'share_type' => IShare::TYPE_REMOTE,
			'share_with' => 'user@server.com',
			'uid_owner' => 'shareOwner',
			'uid_initiator' => 'sharedBy',
			'item_type' => 'file',
			'item_source' => 42,
			'file_source' => 42,
			'permissions' => 19,
			'accepted' => 0,
			'token' => 'token',
			'expiration' => $expectedDataDate,
		];
		foreach (array_keys($expected) as $key) {
			$this->assertEquals($expected[$key], $data[$key], "Assert that value for key '$key' is the same");
		}

		$this->assertEquals($data['id'], $share->getId());
		$this->assertEquals(IShare::TYPE_REMOTE, $share->getShareType());
		$this->assertEquals('user@server.com', $share->getSharedWith());
		$this->assertEquals('sharedBy', $share->getSharedBy());
		$this->assertEquals('shareOwner', $share->getShareOwner());
		$this->assertEquals('file', $share->getNodeType());
		$this->assertEquals(42, $share->getNodeId());
		$this->assertEquals(19, $share->getPermissions());
		$this->assertEquals('token', $share->getToken());
		$this->assertEquals($expirationDate, $share->getExpirationDate());
	}

	public function testCreateSameNameAsMountedFederatedShare(): void {
		// shareOwner has a federated share mounted at /myFile, but the shared node is another one with the same name
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share_external')
			->values([
				'id' => $qb->createNamedParameter(1000, IQueryBuilder::PARAM_INT),
				'remote' => $qb->createNamedParameter('https://remote.test'),
				'remote_id' => $qb->createNamedParameter('10'),
				'refresh_token' => $qb->createNamedParameter('remoteToken'),
				'name' => $qb->createNamedParameter('/myFile'),
				'owner' => $qb->createNamedParameter('remoteOwner'),
				'user' => $qb->createNamedParameter('shareOwner'),
				'mountpoint' => $qb->createNamedParameter('/myFile'),
				'mountpoint_hash' => $qb->createNamedParameter(md5('/myFile')),
				'accepted' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();

		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');
		$node->method('getInternalPath')->willReturn('myFile');
		$node->method('getStorage')->willReturn($this->createMock(IStorage::class));

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('/myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->never())
			->method('requestReShare');
		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->willReturn(true);

		try {
			$share = $this->provider->create($share);
		} finally {
			$this->connection->getQueryBuilder()->delete('share_external')->executeStatement();
		}

		$this->assertEquals('shareOwner', $share->getShareOwner());
		$this->assertEquals('token', $share->getToken());
	}

	public static function dataCreateWithoutThirdPartySharing(): array {
		return [
			'root of a received share' => [ExternalStorage::class, '', false],
			'item inside a received share' => [ExternalStorage::class, 'myFile', false],
			'own file' => [IStorage::class, 'myFile', true],
		];
	}

	/**
	 * @param class-string<IStorage> $storageClass
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataCreateWithoutThirdPartySharing')]
	public function testCreateWithoutThirdPartySharing(string $storageClass, string $internalPath, bool $created): void {
		$this->thirdPartySharing = false;
		$storage = $this->createMock($storageClass);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === $storageClass);
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');
		$node->method('getInternalPath')->willReturn($internalPath);
		$node->method('getStorage')->willReturn($storage);
		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node);
		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->method('generateRemoteURL')->willReturn('http://localhost/');

		$this->notifications->expects($this->never())->method('requestReShare');
		$this->notifications->expects($this->exactly($created ? 1 : 0))->method('sendRemoteShare')->willReturn(true);
		if (!$created) {
			// other exceptions reach the user as "Failed to create share."
			$this->expectExceptionObject(new GenericShareException('Resharing files received from another server is not allowed on this server'));
		}

		$this->provider->create($share);
	}

	public function testCreateCouldNotFindServer(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willReturn(false);

		$this->rootFolder->method('getById')
			->with('42')
			->willReturn([$node]);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Sharing myFile failed, could not find user@server.com, maybe the server is currently unreachable or uses a self-signed certificate.', $e->getMessage());
		}

		$share->getId();
	}

	public function testCreateException(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');
		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willThrowException(new \Exception('dummy'));

		$this->rootFolder->method('getById')
			->with('42')
			->willReturn([$node]);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Sharing myFile failed, could not find user@server.com, maybe the server is currently unreachable or uses a self-signed certificate.', $e->getMessage());
		}

		$share->getId();
	}

	public function testCreateShareWithSelf(): void {
		$this->expectException(LogicException::class);
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('compareAddresses')
			->willReturn(true);

		$shareWith = 'sharedBy@localhost';

		$share->setSharedWith($shareWith)
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setNode($node);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->rootFolder->expects($this->never())->method($this->anything());

		try {
			$share = $this->provider->create($share);
			$this->fail();
		} catch (\Exception $e) {
			$this->assertEquals('Not allowed to create a federated share to the same account', $e->getMessage());
		}

		$share->getId();
	}

	private function destinationShare(string $id): IShare {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$handler = new AddressHandler($this->createMock(IURLGenerator::class), $this->l, $this->cloudIdManager, $this->userManager);
		$this->addressHandler->method('requiresOcmParser')->willReturnCallback($handler->requiresOcmParser(...));
		$this->addressHandler->method('splitUserRemote')->willReturnCallback($handler->splitUserRemote(...));
		return $this->shareManager->newShare()->setSharedWith($id)->setNode($node)
			->setShareOwner('owner')->setSharedBy('owner')->setToken('share')
			->setShareType(IShare::TYPE_REMOTE)->setPermissions(1);
	}

	public function testMarkedRecipientAlongsideLegacySubfolder(): void {
		$this->identityWrites = true;
		$share = $this->destinationShare('a@issuer.test/Team@cloud.test:8443');
		$this->notifications->expects(self::exactly(2))->method('sendRemoteShare')->willReturn(true);
		$legacy = $this->provider->create($share);
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$id = $this->provider->create($share)->getId();
		$this->identityWrites = false;
		$stored = $this->provider->getShareById($id);
		$this->notifications->expects(self::once())->method('sendPermissionChangeToRecipient')
			->with('https://cloud.test:8443', $id, 3);
		$this->provider->update($stored->setPermissions(3)->setAttributes(null));
		$this->notifications->expects(self::once())->method('sendRemoteUnShare')->with('https://cloud.test:8443', $id);
		$this->provider->delete($stored);
		self::assertNull($this->provider->getShareById($legacy->getId())->getAttributes());
	}

	private function registerAlias(ICloudId $target): void {
		$resolver = $this->createMock(ICloudIdResolver::class);
		$resolver->method('isValidCloudId')->willReturnCallback(static fn ($id) => $id === 'alias@other.test');
		$resolver->method('resolveCloudId')->willReturn($target);
		$this->cloudIdManager->registerCloudIdResolver($resolver);
	}

	#[\PHPUnit\Framework\Attributes\TestWith([null])]
	#[\PHPUnit\Framework\Attributes\TestWith(['ocm'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['ocmInitiator'])]
	public function testRejectsAliasThatWouldChangeServerOnReload(?string $marker): void {
		$this->identityWrites = true;
		$this->registerAlias($this->cloudIdManager->getCloudId('Zoë', 'https://issuer.test/Team@peer.test'));
		$share = $this->destinationShare('alias@other.test');
		if ($marker === 'ocmInitiator') {
			$share->setSharedBy('alias@other.test')->setSharedWith('bob@third.test');
		}
		if ($marker !== null) {
			$share->setAttributes($share->newAttributes()->setAttribute('federation', $marker, true));
		}
		$this->notifications->expects(self::never())->method('sendRemoteShare');
		$this->expectException(GenericShareException::class);
		$this->provider->create($share);
	}

	#[\PHPUnit\Framework\Attributes\TestWith([IShare::TYPE_REMOTE, IShare::TYPE_REMOTE_GROUP])]
	#[\PHPUnit\Framework\Attributes\TestWith([IShare::TYPE_REMOTE_GROUP, IShare::TYPE_REMOTE])]
	public function testGroupAndUserCannotRepeatAnAlias(int $first, int $second): void {
		$this->config->method('getAppValue')->willReturn('yes');
		$this->registerAlias($this->cloudIdManager->resolveCloudId('resolved@registered.test/Team'));
		$this->notifications->method('sendRemoteShare')->willReturn(true);
		$share = $this->destinationShare('alias@other.test');
		$this->provider->create($share->setShareType($first));
		$this->expectExceptionMessage('already shared');
		$this->provider->create($share->setSharedWith('alias@other.test')->setShareType($second));
	}

	public function testMarkedAliasUsesRegisteredSubfolder(): void {
		$share = $this->destinationShare('alias@other.test');
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$this->registerAlias($this->cloudIdManager->resolveCloudId('resolved@registered.test/Team'));
		$this->notifications->method('sendRemoteShare')->willReturn(true);
		$created = $this->provider->create($share);
		self::assertSame('resolved@registered.test/Team', $created->getSharedWith());
		$this->notifications->expects(self::once())->method('sendRemoteUnShare')->with('https://registered.test/Team');
		$this->provider->delete($created);
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['ocm', 'a@issuer.test/realm@cloud.test'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['ocm', 'alice@cloud.test'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['ocmInitiator', 'a@issuer.test/realm@cloud.test'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['ocmInitiator', 'alice@cloud.test'])]
	public function testMarkedWriteDisabled(string $marker, string $id): void {
		$share = $this->destinationShare($marker === 'ocm' ? $id : 'bob@third.test');
		if ($marker === 'ocmInitiator') {
			$share->setSharedBy($id);
		}
		$share->setAttributes($share->newAttributes()->setAttribute('federation', $marker, true));
		$this->notifications->expects(self::never())->method('sendRemoteShare');
		$this->expectException(GenericShareException::class);
		$this->expectExceptionMessage('compatible');
		$this->provider->create($share);
	}

	public function testReshareKeepsInitiatorOnReload(): void {
		$this->identityWrites = true;
		$this->localUid = 'a@issuer.test/realm@cloud.test';
		$share = $this->destinationShare('bob@third.test')->setSharedBy($this->localUid);
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocmInitiator', true));
		$this->notifications->method('sendRemoteShare')->willReturn(true);
		$id = $this->provider->create($share)->getId();
		$this->provider->storeRemoteId($id, '7');
		$this->identityWrites = false;
		$this->notifications->expects(self::once())->method('sendPermissionChange')->with('https://cloud.test', '7');
		$this->notifications->expects(self::once())->method('sendRevokeShare')->with('https://cloud.test', '7');
		$this->provider->update($this->provider->getShareById($id)->setPermissions(3)->setAttributes(null));
		$this->provider->delete($this->provider->getShareById($id)->setAttributes(null));
	}

	public function testRecipientStorageLimitCountsCharacters(): void {
		$this->identityWrites = true;
		$id = str_repeat('é', 250) . '@host';
		$share = $this->destinationShare($id);
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$this->notifications->expects(self::once())->method('sendRemoteShare')->willReturn(true);
		self::assertSame($id, $this->provider->create($share)->getSharedWith());
		$this->expectException(GenericShareException::class);
		$this->provider->create($share->setSharedWith('x' . $id));
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['user@server.com', false])]
	#[\PHPUnit\Framework\Attributes\TestWith(['user@SERVER.com', true])]
	#[\PHPUnit\Framework\Attributes\TestWith(['user@server.com:443', false])]
	public function testCreateAlreadyShared(string $recipient, bool $marked): void {
		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');

		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				'shareOwner',
				'shareOwner@http://localhost',
				'sharedBy',
				'sharedBy@http://localhost'
			)->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$this->provider->create($share);

		$share->setSharedWith($recipient);
		if ($marked) {
			$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		}
		$this->expectExceptionMessage('Sharing myFile failed, because this item is already shared with the account ' . $recipient);
		$this->provider->create($share);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestUpdate')]
	public function testUpdate(string $owner, string $sharedBy, ?\DateTime $expirationDate): void {
		$this->provider = $this->getMockBuilder(FederatedShareProvider::class)
			->setConstructorArgs(
				[
					$this->connection,
					$this->addressHandler,
					$this->notifications,
					$this->tokenHandler,
					$this->l,
					$this->rootFolder,
					$this->config,
					$this->userManager,
					$this->cloudIdManager,
					$this->gsConfig,
					$this->cloudFederationProviderManager,
					$this->logger,
					Server::get(ITimeFactory::class),
					$this->appConfig,
				]
			)
			->onlyMethods(['sendPermissionUpdate'])
			->getMock();

		$share = $this->shareManager->newShare();

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturn(['user', 'server.com']);

		$share->setSharedWith('user@server.com')
			->setSharedBy($sharedBy)
			->setShareOwner($owner)
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setExpirationDate(new \DateTime('2019-02-01T01:02:03'))
			->setNode($node)
			->setTarget('');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->expects($this->any())->method('generateRemoteURL')
			->willReturn('http://localhost/');

		$this->notifications->expects($this->once())
			->method('sendRemoteShare')
			->with(
				$this->equalTo('token'),
				$this->equalTo('user@server.com'),
				$this->equalTo('myFile'),
				$this->anything(),
				$owner,
				$owner . '@http://localhost',
				$sharedBy,
				$sharedBy . '@http://localhost'
			)->willReturn(true);

		$this->provider->expects($this->never())->method('sendPermissionUpdate');

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->provider->create($share);

		$share->setPermissions(1);
		$share->setExpirationDate($expirationDate);
		$this->provider->update($share);

		$share = $this->provider->getShareById($share->getId());

		$this->assertEquals(1, $share->getPermissions());
		$this->assertEquals($expirationDate, $share->getExpirationDate());
	}

	public static function dataTestUpdate(): array {
		return [
			['sharedBy', 'shareOwner', new \DateTime('2020-03-01T01:02:03')],
			['shareOwner', 'shareOwner', null],
		];
	}

	public static function dataUpdateNotifiesTheRecipient(): array {
		return [
			'permissions changed' => ['shareOwner', 1, 1],
			'permissions unchanged' => ['shareOwner', 19, 0],
			'offered by the server of the owner' => ['shareOwner@owner.example', 1, 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataUpdateNotifiesTheRecipient')]
	public function testUpdateNotifiesTheRecipient(string $owner, int $permissions, int $notified): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');
		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner($owner)
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node);
		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->addressHandler->method('generateRemoteURL')->willReturn('http://localhost/');
		$this->addressHandler->method('splitUserRemote')->willReturn(['user', 'server.com']);
		$this->notifications->method('sendRemoteShare')->willReturn(true);
		$share = $this->provider->create($share);
		$this->provider->storeRemoteId($share->getId(), '7');

		$this->notifications->expects($this->exactly($notified))->method('sendPermissionChangeToRecipient')
			->with('server.com', $share->getId(), $permissions);
		$share->setPermissions($permissions);
		$this->provider->update($share);
	}

	public function testGetSharedBy(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->never())->method('splitUserRemote');

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy2')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('sharedBy', IShare::TYPE_REMOTE, null, false, -1, 0);

		$this->assertCount(1, $shares);
		$this->assertEquals('user@server.com', $shares[0]->getSharedWith());
		$this->assertEquals('sharedBy', $shares[0]->getSharedBy());
	}

	public function testGetSharedByWithNode(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$node2 = $this->getMockBuilder(File::class)->getMock();
		$node2->method('getId')->willReturn(43);
		$node2->method('getName')->willReturn('myOtherFile');

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node2)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('sharedBy', IShare::TYPE_REMOTE, $node2, false, -1, 0);

		$this->assertCount(1, $shares);
		$this->assertEquals(43, $shares[0]->getNodeId());
	}

	public function testGetSharedByWithReshares(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('shareOwner')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('shareOwner', IShare::TYPE_REMOTE, null, true, -1, 0);

		$this->assertCount(2, $shares);
	}

	public function testGetSharedByWithLimit(): void {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getName')->willReturn('myFile');

		$this->addressHandler->expects($this->any())->method('splitUserRemote')
			->willReturnCallback(function ($uid) {
				if ($uid === 'user@server.com') {
					return ['user', 'server.com'];
				}
				return ['user2', 'server.com'];
			});

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->rootFolder->expects($this->never())->method($this->anything());

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share = $this->shareManager->newShare();
		$share->setSharedWith('user@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy('sharedBy')
			->setShareOwner('shareOwner')
			->setPermissions(19)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($node)
			->setTarget('');
		$this->provider->create($share2);

		$shares = $this->provider->getSharesBy('shareOwner', IShare::TYPE_REMOTE, null, true, 1, 1);

		$this->assertCount(1, $shares);
		$this->assertEquals('user2@server.com', $shares[0]->getSharedWith());
	}

	public static function dataDeleteUser(): array {
		return [
			['a', 'b', 'c', 'a', true],
			['a', 'b', 'c', 'b', false],
			// The recipient is non local.
			['a', 'b', 'c', 'c', false],
			['a', 'b', 'c', 'd', false],
		];
	}

	/**
	 *
	 * @param string $owner The owner of the share (uid)
	 * @param string $initiator The initiator of the share (uid)
	 * @param string $recipient The recipient of the share (uid/gid/pass)
	 * @param string $deletedUser The user that is deleted
	 * @param bool $rowDeleted Is the row deleted in this setup
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataDeleteUser')]
	public function testDeleteUser(string $owner, string $initiator, string $recipient, string $deletedUser, bool $rowDeleted): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share')
			->setValue('share_type', $qb->createNamedParameter(IShare::TYPE_REMOTE))
			->setValue('uid_owner', $qb->createNamedParameter($owner))
			->setValue('uid_initiator', $qb->createNamedParameter($initiator))
			->setValue('share_with', $qb->createNamedParameter($recipient))
			->setValue('item_type', $qb->createNamedParameter('file'))
			->setValue('item_source', $qb->createNamedParameter(42))
			->setValue('file_source', $qb->createNamedParameter(42))
			->executeStatement();

		$id = $qb->getLastInsertId();

		$this->provider->userDeleted($deletedUser, IShare::TYPE_REMOTE);

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id))
			);
		$cursor = $qb->executeQuery();
		$data = $cursor->fetchAllAssociative();
		$cursor->closeCursor();

		$this->assertCount($rowDeleted ? 0 : 1, $data);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsOutgoingServer2serverShareEnabled')]
	public function testIsOutgoingServer2serverShareEnabled(bool $internalOnly, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('onlyInternalFederation')
			->willReturn($internalOnly);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'outgoing_server2server_share_enabled', 'yes')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isOutgoingServer2serverShareEnabled()
		);
	}

	public static function dataTestIsOutgoingServer2serverShareEnabled(): array {
		return [
			[false, 'yes', true],
			[false, 'no', false],
			[true, 'yes', false],
			[true, 'no', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsIncomingServer2serverShareEnabled')]
	public function testIsIncomingServer2serverShareEnabled(bool $onlyInternal, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('onlyInternalFederation')
			->willReturn($onlyInternal);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'incoming_server2server_share_enabled', 'yes')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isIncomingServer2serverShareEnabled()
		);
	}

	public static function dataTestIsIncomingServer2serverShareEnabled(): array {
		return [
			[false, 'yes', true],
			[false, 'no', false],
			[true, 'yes', false],
			[true, 'no', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsLookupServerQueriesEnabled')]
	public function testIsLookupServerQueriesEnabled(bool $gsEnabled, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('isGlobalScaleEnabled')
			->willReturn($gsEnabled);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'lookupServerEnabled', 'no')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isLookupServerQueriesEnabled()
		);
	}

	public static function dataTestIsLookupServerQueriesEnabled(): array {
		return [
			[true, 'yes', true],
			[true, 'no', true],
			// TODO: reenable if we use the lookup server for non-global scale
			// [false, 'yes', true],
			// [false, 'no', false],
			[false, 'no', false],
			[false, 'yes', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestIsLookupServerUploadEnabled')]
	public function testIsLookupServerUploadEnabled(bool $gsEnabled, string $isEnabled, bool $expected): void {
		$this->gsConfig->expects($this->once())->method('isGlobalScaleEnabled')
			->willReturn($gsEnabled);
		$this->config->expects($this->any())->method('getAppValue')
			->with('files_sharing', 'lookupServerUploadEnabled', 'no')
			->willReturn($isEnabled);

		$this->assertSame($expected,
			$this->provider->isLookupServerUploadEnabled()
		);
	}

	public static function dataTestIsLookupServerUploadEnabled(): array {
		return [
			[true, 'yes', false],
			[true, 'no', false],
			// TODO: reenable if we use the lookup server again
			// [false, 'yes', true],
			// [false, 'no', false],
			[false, 'yes', false],
			[false, 'no', false],
		];
	}

	public function testGetSharesInFolder(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$u1 = $userManager->createUser('testFed', md5((string)time()));
		$u2 = $userManager->createUser('testFed2', md5((string)time()));

		$folder1 = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');
		$file1 = $folder1->newFile('bar1');
		$file2 = $folder1->newFile('bar2');

		$this->tokenHandler->method('generateToken')->willReturn('token');
		$this->notifications
			->method('sendRemoteShare')
			->willReturn(true);

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user@server.com')
			->setSharedBy($u2->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file2)
			->setTarget('');
		$this->provider->create($share2);

		$result = $this->provider->getSharesInFolder($u1->getUID(), $folder1, false);
		$this->assertCount(1, $result);
		$this->assertCount(1, $result[$file1->getId()]);

		$result = $this->provider->getSharesInFolder($u1->getUID(), $folder1, true);
		$this->assertCount(2, $result);
		$this->assertCount(1, $result[$file1->getId()]);
		$this->assertCount(1, $result[$file2->getId()]);

		$u1->delete();
		$u2->delete();
	}

	public function testGetAccessList(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$u1 = $userManager->createUser('testFed', md5((string)time()));

		$folder1 = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');
		$file1 = $folder1->newFile('bar1');

		$this->tokenHandler->expects($this->exactly(2))
			->method('generateToken')
			->willReturnOnConsecutiveCalls('token1', 'token2');
		$this->notifications->expects($this->atLeastOnce())
			->method('sendRemoteShare')
			->willReturn(true);

		$this->contactsManager->expects($this->any())
			->method('search')
			->willReturn([]);

		$result = $this->provider->getAccessList([$file1], true);
		$this->assertEquals(['remote' => []], $result);

		$result = $this->provider->getAccessList([$file1], false);
		$this->assertEquals(['remote' => false], $result);

		$this->addressHandler->method('generateRemoteURL')
			->willReturn('remoteurl.com');

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('foobar@localhost')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setShareType(IShare::TYPE_REMOTE)
			->setNode($file1)
			->setTarget('');
		$this->provider->create($share2);

		$result = $this->provider->getAccessList([$file1], true);
		$this->assertEquals(['remote' => [
			'user@server.com' => [
				'token' => 'token1',
				'node_id' => $file1->getId(),
			],
			'foobar@localhost' => [
				'token' => 'token2',
				'node_id' => $file1->getId(),
			],
		]], $result);

		$result = $this->provider->getAccessList([$file1], false);
		$this->assertEquals(['remote' => true], $result);

		$u1->delete();
	}
}
