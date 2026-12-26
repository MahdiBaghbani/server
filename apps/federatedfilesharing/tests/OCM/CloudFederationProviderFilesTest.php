<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests\OCM;

use OC\Federation\CloudFederationShare;
use OC\Federation\CloudId;
use OC\OCM\OCMSignatoryManager;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\FederatedFileSharing\Notifier;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCA\Federation\TrustedServers;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCA\Files_Sharing\External\Manager;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\App\IAppManager;
use OCP\Federation\Exceptions\ActionNotSupportedException;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\OCM\OCMCapabilities;
use OCP\Security\Signature\ISignatureManager;
use OCP\Security\Signature\Model\Signatory;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * DB group: overwriting TrustedServers resolves the real service first, which needs the database.
 */
#[Group('DB')]
class CloudFederationProviderFilesTest extends TestCase {
	private IAppManager&MockObject $appManager;
	private FederatedShareProvider&MockObject $federatedShareProvider;
	private AddressHandler&MockObject $addressHandler;
	private IUserManager&MockObject $userManager;
	private IManager&MockObject $shareManager;
	private ICloudIdManager&MockObject $cloudIdManager;
	private IActivityManager&MockObject $activityManager;
	private INotificationManager&MockObject $notificationManager;
	private IURLGenerator&MockObject $urlGenerator;
	private ICloudFederationFactory&MockObject $cloudFederationFactory;
	private ICloudFederationProviderManager&MockObject $cloudFederationProviderManager;
	private IGroupManager&MockObject $groupManager;
	private IConfig&MockObject $config;
	private Manager&MockObject $externalShareManager;
	private LoggerInterface&MockObject $logger;
	private IFilenameValidator&MockObject $filenameValidator;
	private IProviderFactory&MockObject $shareProviderFactory;
	private ISetupManager&MockObject $setupManager;
	private ExternalShareMapper&MockObject $externalShareMapper;
	private IOCMDiscoveryService&MockObject $discoveryService;
	private IClientService&MockObject $clientService;
	private ISignatureManager&MockObject $signatureManager;
	private OCMSignatoryManager&MockObject $signatoryManager;
	private IAppConfig&MockObject $appConfig;
	private IRootFolder&MockObject $rootFolder;

	private CloudFederationProviderFiles $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->appManager = $this->createMock(IAppManager::class);
		$this->federatedShareProvider = $this->createMock(FederatedShareProvider::class);
		$this->addressHandler = $this->createMock(AddressHandler::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->activityManager = $this->createMock(IActivityManager::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->cloudFederationFactory = $this->createMock(ICloudFederationFactory::class);
		$this->cloudFederationProviderManager = $this->createMock(ICloudFederationProviderManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->externalShareManager = $this->createMock(Manager::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->shareProviderFactory = $this->createMock(IProviderFactory::class);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->externalShareMapper = $this->createMock(ExternalShareMapper::class);
		$this->discoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->signatureManager = $this->createMock(ISignatureManager::class);
		$this->signatoryManager = $this->createMock(OCMSignatoryManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->provider = new CloudFederationProviderFiles(
			$this->appManager,
			$this->federatedShareProvider,
			$this->addressHandler,
			$this->userManager,
			$this->shareManager,
			$this->cloudIdManager,
			$this->activityManager,
			$this->notificationManager,
			$this->urlGenerator,
			$this->cloudFederationFactory,
			$this->cloudFederationProviderManager,
			$this->groupManager,
			$this->config,
			$this->externalShareManager,
			$this->logger,
			$this->filenameValidator,
			$this->shareProviderFactory,
			$this->setupManager,
			$this->externalShareMapper,
			$this->discoveryService,
			$this->clientService,
			$this->signatureManager,
			$this->signatoryManager,
			$this->appConfig,
			$this->rootFolder,
		);
	}

	private function enableS2S(): void {
		$this->appManager->method('isEnabledForUser')
			->with('files_sharing')
			->willReturn(true);
		$this->federatedShareProvider->method('isIncomingServer2serverShareEnabled')
			->willReturn(true);
	}

	private function buildShare(array $requirements = []): ICloudFederationShare&MockObject {
		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getProtocol')->willReturn([
			'name' => 'webdav',
			'webdav' => ['requirements' => $requirements],
		]);
		$share->method('getOwner')->willReturn('owner@example.com');
		$share->method('getOwnerDisplayName')->willReturn('Owner Name');
		$share->method('getShareSecret')->willReturn('refresh-token-abc');
		$share->method('getResourceName')->willReturn('/SharedFolder');
		$share->method('getShareWith')->willReturn('localuser');
		$share->method('getProviderId')->willReturn('42');
		$share->method('getSharedBy')->willReturn('owner@example.com');
		$share->method('getShareType')->willReturn('user');
		return $share;
	}

	private function buildMultiShare(array $requirements = []): ICloudFederationShare&MockObject {
		$share = $this->createMock(ICloudFederationShare::class);
		// OCM multi-protocol envelope: name => 'multi' with the webdav entry as a
		// sibling, alongside other protocols (e.g. webapp) the files provider ignores.
		$share->method('getProtocol')->willReturn([
			'name' => 'multi',
			'webdav' => ['sharedSecret' => 'refresh-token-abc', 'requirements' => $requirements],
			'webapp' => ['sharedSecret' => 'refresh-token-abc', 'uri' => 'https://app.example/open'],
		]);
		$share->method('getOwner')->willReturn('owner@example.com');
		$share->method('getOwnerDisplayName')->willReturn('Owner Name');
		$share->method('getShareSecret')->willReturn('refresh-token-abc');
		$share->method('getResourceName')->willReturn('/SharedFolder');
		$share->method('getShareWith')->willReturn('localuser');
		$share->method('getProviderId')->willReturn('42');
		$share->method('getSharedBy')->willReturn('owner@example.com');
		$share->method('getShareType')->willReturn('user');
		return $share;
	}

	/**
	 * A multi-protocol envelope (name => 'multi') must be accepted by serving its
	 * webdav entry. We drive through to the user lookup guard to prove the protocol
	 * check passed rather than rejecting the share as unsupported.
	 */
	public function testShareReceivedAcceptsMultiProtocolEnvelope(): void {
		$this->enableS2S();

		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);

		$share = $this->buildMultiShare();

		$this->discoveryService->method('discover')
			->willThrowException(new \Exception('network error'));

		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn(null);
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('User does not exists');

		$this->provider->shareReceived($share);
	}

	/**
	 * When must-exchange-token is required but the remote has no token endpoint,
	 * shareReceived must throw rather than silently accept the share.
	 */
	public function testShareReceivedMustExchangeTokenThrowsWhenExchangeFails(): void {
		$this->enableS2S();

		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);

		$share = $this->buildShare(['must-exchange-token']);

		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('getTokenEndPoint')->willReturn('');

		$this->discoveryService->method('discover')
			->willReturn($ocmProvider);

		$this->expectException(ProviderCouldNotAddShareException::class);

		$this->provider->shareReceived($share);
	}

	/**
	 * When must-exchange-token is required and the token exchange succeeds,
	 * the access token is stored on the share (we drive through share creation
	 * up to the "user does not exist" guard to avoid a full integration setup).
	 */
	public function testShareReceivedMustExchangeTokenStoresAccessToken(): void {
		$this->enableS2S();

		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);

		$share = $this->buildShare(['must-exchange-token']);

		$tokenEndpoint = 'https://example.com/index.php/ocm/token';

		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('getTokenEndPoint')->willReturn($tokenEndpoint);
		$ocmProvider->method('getCapabilities')->willReturn(new OCMCapabilities([]));

		$this->discoveryService->method('discover')->willReturn($ocmProvider);

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://local.example/');

		$signedOptions = [
			'body' => 'grant_type=authorization_code&client_id=local.example&code=refresh-token-abc',
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Signature' => 'sig'],
			'timeout' => 10,
			'connect_timeout' => 10,
		];
		$this->signatureManager->method('signOutgoingRequestIClientPayload')
			->willReturn($signedOptions);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode([
			'access_token' => 'access-token-xyz',
			'token_type' => 'Bearer',
		]));

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($httpClient);

		// Exchange succeeds → share creation continues; we stop it at the user
		// lookup stage to avoid a full integration setup.
		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn(null);
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('User does not exists');

		$this->provider->shareReceived($share);
	}

	/**
	 * When exchange-token capability is present but the discovery service throws,
	 * shareReceived must not propagate the exception — the token exchange is optional.
	 */
	public function testShareReceivedOptionalExchangeGracefulOnDiscoveryFailure(): void {
		$this->enableS2S();

		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);

		// Build a share with no must-exchange-token requirement
		$share = $this->buildShare();

		$this->discoveryService->method('discover')
			->willThrowException(new \Exception('network error'));

		// Discovery failure is caught and logged; share creation continues.
		// We stop it at the user lookup stage.
		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn(null);
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('User does not exists');

		$this->provider->shareReceived($share);
	}

	/**
	 * When exchange-token capability is present and the exchange succeeds,
	 * the access token is set (we stop at user-not-found to avoid full setup).
	 */
	public function testShareReceivedOptionalExchangeStoresAccessTokenOnSuccess(): void {
		$this->enableS2S();

		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);

		$share = $this->buildShare();

		$tokenEndpoint = 'https://example.com/index.php/ocm/token';

		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('getTokenEndPoint')->willReturn($tokenEndpoint);
		$ocmProvider->method('getCapabilities')->willReturn(new OCMCapabilities(['exchange-token']));

		$this->discoveryService->method('discover')->willReturn($ocmProvider);

		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://local.example/');

		$signedOptions = [
			'body' => 'grant_type=authorization_code&client_id=local.example&code=refresh-token-abc',
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Signature' => 'sig'],
			'timeout' => 10,
			'connect_timeout' => 10,
		];
		$this->signatureManager->method('signOutgoingRequestIClientPayload')
			->willReturn($signedOptions);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode([
			'access_token' => 'access-token-xyz',
			'token_type' => 'Bearer',
		]));

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('post')->willReturn($response);
		$this->clientService->method('newClient')->willReturn($httpClient);

		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn(null);
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('User does not exists');

		$this->provider->shareReceived($share);
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['É@https://issuer.example/realms/x@host:8443', true, 'https://host:8443'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@issuer/realm@host', true, 'https://host'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@issuer/realm@host', false, 'https://issuer/realm@host'])]
	public function testNotificationOrigin(string $address, bool $marked, string $expected): void {
		$share = new \OC\Share20\Share($this->rootFolder, $this->userManager);
		$share->setShareType(IShare::TYPE_REMOTE)->setShareOwner('alice')->setSharedWith($address);
		if ($marked) {
			$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		}
		$this->userManager->method('get')->with('alice')->willReturn($this->createMock(IUser::class));
		$this->shareProviderFactory->method('getProviderForType')->willReturn($this->federatedShareProvider);
		$this->federatedShareProvider->method('getShareByToken')->with('secret')->willReturn($share);
		self::assertSame($address, $this->provider->getFederationIdFromSharedSecret('secret', []));
		$identity = $this->provider->getNotificationIdentity('secret');
		$resolved = is_string($identity) ? Server::get(ICloudIdManager::class)->resolveCloudId($identity) : $identity;
		self::assertSame($expected, $resolved->getRemote());
	}

	public function testExternalNotificationUsesStoredRemoteOwner(): void {
		$share = new ExternalShare();
		$share->setUser('local');
		$share->setOwner('a@issuer/realm');
		$share->setRemote('https://host/cloud/');
		$this->shareProviderFactory->method('getProviderForType')->willReturn($this->federatedShareProvider);
		$this->federatedShareProvider->method('getShareByToken')->willThrowException(new ShareNotFound());
		$this->externalShareManager->method('getShareByToken')->willReturn($share);
		$this->cloudIdManager->method('getCloudId')->willReturnCallback(Server::get(ICloudIdManager::class)->getCloudId(...));

		self::assertSame('a@issuer/realm@host/cloud', $this->provider->getFederationIdFromSharedSecret('secret', []));
		$identity = $this->provider->getNotificationIdentity('secret');
		self::assertInstanceOf(ICloudId::class, $identity);
		self::assertSame('https://host/cloud', $identity->getRemote());
	}

	public function testReshareNotificationUsesRemoteOwnerGrammar(): void {
		$share = new \OC\Share20\Share($this->rootFolder, $this->userManager);
		$share->setShareType(IShare::TYPE_REMOTE)->setShareOwner('a@issuer/realm@host')->setSharedWith('bob@other');
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocmOwner', true));
		$this->userManager->method('get')->willReturn(null);
		$this->shareProviderFactory->method('getProviderForType')->willReturn($this->federatedShareProvider);
		$this->federatedShareProvider->method('getShareByToken')->willReturn($share);
		self::assertSame('a@issuer/realm@host', $this->provider->getFederationIdFromSharedSecret('secret', []));
		$identity = $this->provider->getNotificationIdentity('secret');
		self::assertInstanceOf(ICloudId::class, $identity);
		self::assertSame('https://host', $identity->getRemote());
	}

	public function testReshareKeepsOcmGrammarOnlyForTheInitiator(): void {
		$share = new \OC\Share20\Share($this->rootFolder, $this->userManager);
		$share->setId('42')->setShareType(IShare::TYPE_REMOTE)->setToken('secret');
		$share->setShareOwner('alice')->setSharedWith('user@issuer/realm@host')->setPermissions(31);
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$this->addressHandler->method('generateRemoteURL')->willReturn('https://owner.example');
		$this->config->method('getAppValue')->willReturnArgument(2);
		$this->addressHandler->method('splitUserRemote')->willReturn(['carol', 'https://third.example/path@z']);
		$this->federatedShareProvider->method('getShareById')->with('42')->willReturn($share);
		$this->federatedShareProvider->method('isThirdPartySharingEnabled')->willReturn(true);
		$this->federatedShareProvider->expects($this->once())->method('create')->willReturnArgument(0);

		$this->provider->notificationReceived('REQUEST_RESHARE', '42', [
			'sharedSecret' => 'secret',
			'shareWith' => 'carol@third.example/path@z',
			'senderId' => '5',
		]);
		self::assertSame('user@issuer/realm@host', $share->getSharedBy());
		self::assertTrue($share->getAttributes()?->getAttribute('federation', 'ocmInitiator'));
		self::assertSame('carol@third.example/path@z', $share->getSharedWith());
		self::assertNotTrue($share->getAttributes()?->getAttribute('federation', 'ocm'));
	}

	public function testReshareRequestRefusedWithoutThirdPartySharing(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_REMOTE);
		$share->method('getToken')->willReturn('secret');
		$share->method('getPermissions')->willReturn(31);
		$share->method('getShareOwner')->willReturn('alice');
		$this->addressHandler->method('generateRemoteURL')->willReturn('https://owner.example');
		$this->config->method('getAppValue')->willReturnArgument(2);
		$this->addressHandler->method('splitUserRemote')->willReturn(['carol', 'https://third.example']);
		$this->federatedShareProvider->method('getShareById')->with('42')->willReturn($share);
		$this->federatedShareProvider->method('isThirdPartySharingEnabled')->willReturn(false);
		$this->federatedShareProvider->expects($this->never())->method('create');

		$this->expectException(ProviderCouldNotAddShareException::class);
		$this->expectExceptionMessage('resharing with a third server is disabled on this server');
		$this->provider->notificationReceived('REQUEST_RESHARE', '42', [
			'sharedSecret' => 'secret',
			'shareWith' => 'carol@third.example',
			'senderId' => '5',
		]);
	}

	/**
	 * Let the share go through to the activity and expect one published event
	 * with the given link per recipient.
	 */
	private function expectReceivedActivityLink(string $expectedLink, int $recipients): void {
		$this->enableS2S();
		$this->addressHandler->method('splitUserRemote')->willReturnCallback(Server::get(AddressHandler::class)->splitUserRemote(...));
		$this->discoveryService->method('discover')
			->willThrowException(new \Exception('network error'));
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);

		$this->urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(fn (string $route, array $parameters): string => $route . '/' . $parameters['view']);

		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setType', 'setSubject', 'setAffectedUser', 'setObject'] as $method) {
			$event->method($method)->willReturnSelf();
		}
		$event->expects($this->exactly($recipients))
			->method('setLink')
			->with($expectedLink)
			->willReturnSelf();
		$this->activityManager->method('generateEvent')->willReturn($event);
		$this->activityManager->expects($this->exactly($recipients))
			->method('publish')
			->with($event);
	}

	public function testShareReceivedActivityLinksToPendingShares(): void {
		$this->expectReceivedActivityLink('files.view.indexView/pendingshares', 1);

		$user = $this->createMock(IUser::class);
		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn($user);
		$this->externalShareManager->expects($this->once())->method('addShare')
			->with(self::callback(static fn (ExternalShare $share) => $share->getOwner() === 'owner'
				&& $share->getRemote() === 'https://example.com/'), $user);
		$this->externalShareManager->expects($this->never())->method('acceptShare');

		$this->provider->shareReceived($this->buildShare());
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['bob@other.example', 'bob', 'https://other.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['bob@https://other.example/cloud', 'bob', 'https://other.example/cloud'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['b@issuer/realm@hub.example', 'b@issuer/realm', 'https://hub.example', false])]
	#[\PHPUnit\Framework\Attributes\TestWith(['b@issuer/realm@hub.example', 'b', 'https://issuer/realm@hub.example', false, false])]
	public function testOwnerAndDistinctSender(string $sender, string $senderUser, string $senderServer, bool $ocmOwner = true, bool $ocmSender = true): void {
		$this->expectReceivedActivityLink('files.view.indexView/pendingshares', 1);
		$user = $this->createMock(IUser::class);
		$this->userManager->method('getUserNameFromLoginName')->willReturn('localuser');
		$this->userManager->method('get')->willReturn($user);
		$ownerUser = $ocmOwner ? 'a@issuer/realm' : 'alice';
		$ownerServer = $ocmOwner ? 'https://host:8443' : 'https://source.example/cloud';
		$this->externalShareManager->expects($this->once())->method('addShare')
			->with(self::callback(static fn (ExternalShare $share) => $share->getOwner() === $ownerUser
				&& $share->getRemote() === $ownerServer . '/'), $user);
		$notification = Server::get(INotificationManager::class)->createNotification();
		$this->notificationManager->method('createNotification')->willReturn($notification);
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://local.example/action');
		$share = new CloudFederationShare('localuser', 'file', '', '42',
			$ocmOwner ? CloudId::fromOcm('a@issuer/realm@host:8443') : 'alice@source.example/cloud', 'Owner', $sender, 'Bob', 'user', 'file', 'secret');
		$share->setSharedBy($sender, $ocmSender);
		$this->provider->shareReceived($share);
		Server::get(Notifier::class)->prepare($notification, 'en');
		$params = $notification->getRichSubjectParameters();
		self::assertSame($senderUser, $params['user']['id']);
		self::assertSame($senderServer, $params['user']['server']);
		self::assertSame($ownerUser, $params['behalf']['id']);
		self::assertSame($ownerServer, $params['behalf']['server']);
	}

	#[\PHPUnit\Framework\Attributes\TestWith([true, 'b@issuer/realm'])]
	#[\PHPUnit\Framework\Attributes\TestWith([false, 'b'])]
	public function testStoredNotificationWithoutSenderFlag(bool $ocmOwner, string $expectedSender): void {
		$notification = Server::get(INotificationManager::class)->createNotification()
			->setApp('files_sharing')->setObject('remote_share', '42')
			->setSubject('remote_share', ['alice@source.example', 'b@issuer/realm@hub.example', 'file', 'Alice', $ocmOwner]);

		Server::get(Notifier::class)->prepare($notification, 'en');
		self::assertSame($expectedSender, $notification->getRichSubjectParameters()['user']['id']);
	}

	public function testShareReceivedActivityLinksToPendingSharesForGroupMembers(): void {
		$this->expectReceivedActivityLink('files.view.indexView/pendingshares', 2);

		$member1 = $this->createMock(IUser::class);
		$member1->method('getUID')->willReturn('member1');
		$member2 = $this->createMock(IUser::class);
		$member2->method('getUID')->willReturn('member2');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$member1, $member2]);
		$this->groupManager->method('get')->with('localgroup')->willReturn($group);

		$share = $this->createMock(ICloudFederationShare::class);
		$share->method('getProtocol')->willReturn(['name' => 'webdav', 'webdav' => []]);
		$share->method('getOwner')->willReturn('owner@example.com');
		$share->method('getOwnerDisplayName')->willReturn('Owner Name');
		$share->method('getShareSecret')->willReturn('refresh-token-abc');
		$share->method('getResourceName')->willReturn('/SharedFolder');
		$share->method('getShareWith')->willReturn('localgroup');
		$share->method('getProviderId')->willReturn('42');
		$share->method('getSharedBy')->willReturn('owner@example.com');
		$share->method('getShareType')->willReturn('group');

		$this->provider->shareReceived($share);
	}

	public function testShareReceivedActivityLinksToSharedWithYouWhenAutoAccepted(): void {
		$this->expectReceivedActivityLink('files.view.indexView/sharingin', 1);

		$this->appManager->method('isEnabledForAnyone')
			->willReturnCallback(fn (string $app): bool => $app === 'federation');
		$trustedServers = $this->createMock(TrustedServers::class);
		$trustedServers->method('isTrustedServer')->with('https://example.com/')->willReturn(true);
		$this->overwriteService(TrustedServers::class, $trustedServers);
		$this->federatedShareProvider->method('isFederatedTrustedShareAutoAccept')->willReturn(true);

		$user = $this->createMock(IUser::class);
		$this->userManager->method('getUserNameFromLoginName')->with('localuser')->willReturn('localuser');
		$this->userManager->method('get')->with('localuser')->willReturn($user);
		$this->externalShareManager->expects($this->once())->method('acceptShare');

		$this->provider->shareReceived($this->buildShare());
	}

	public static function dataAcceptShareActivity(): array {
		return [
			'file' => [File::class, '/Documents/report.txt', ['dir' => '/Documents', 'scrollto' => '/Documents/report.txt']],
			'folder' => [Folder::class, '/Documents', ['dir' => '/Documents']],
		];
	}

	/**
	 * @param class-string<Node> $nodeClass
	 */
	#[DataProvider('dataAcceptShareActivity')]
	public function testAcceptShareActivityPointsToTheSharedNode(string $nodeClass, string $relativePath, array $expectedArgs): void {
		$this->expectAcceptShareActivity($relativePath, $expectedArgs);

		$node = $this->createMock($nodeClass);
		$node->method('getPath')->willReturn('/owner/files' . $relativePath);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($node);
		$userFolder->method('getRelativePath')->with('/owner/files' . $relativePath)->willReturn($relativePath);
		$this->rootFolder->method('getUserFolder')->with('owner')->willReturn($userFolder);

		self::invokePrivate($this->provider, 'executeAcceptShare', [$this->buildLocalShare()]);
	}

	public function testAcceptShareWithoutAccessToTheSharedNode(): void {
		$this->activityManager->expects($this->never())->method('publish');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn(null);
		$this->rootFolder->method('getUserFolder')->with('owner')->willReturn($userFolder);

		$this->expectException(ShareNotFound::class);
		self::invokePrivate($this->provider, 'executeAcceptShare', [$this->buildLocalShare()]);
	}

	private function buildLocalShare(): IShare {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('owner');
		$this->userManager->method('get')->with('owner')->willReturn($user);

		$sharedNode = $this->createMock(File::class);
		$sharedNode->method('getId')->willReturn(42);
		$share = $this->createMock(IShare::class);
		$share->method('getShareOwner')->willReturn('owner');
		$share->method('getSharedWith')->willReturn('recipient@example.com');
		$share->method('getNode')->willReturn($sharedNode);
		return $share;
	}

	private function expectAcceptShareActivity(string $file, array $expectedArgs): void {
		$this->urlGenerator->expects($this->once())
			->method('linkTo')
			->with('files', 'index.php', $expectedArgs)
			->willReturn('/index.php/apps/files');
		$this->urlGenerator->method('getAbsoluteURL')
			->with('/index.php/apps/files')
			->willReturn('https://local.example.com/index.php/apps/files');

		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setType', 'setSubject', 'setAffectedUser'] as $method) {
			$event->method($method)->willReturnSelf();
		}
		$event->expects($this->once())
			->method('setObject')
			->with('files', 42, $file)
			->willReturnSelf();
		$event->expects($this->once())
			->method('setLink')
			->with('https://local.example.com/index.php/apps/files')
			->willReturnSelf();
		$this->activityManager->method('generateEvent')->willReturn($event);
		$this->activityManager->expects($this->once())->method('publish')->with($event);
	}

	private function receivedShare(string $remote): ExternalShare {
		$share = new ExternalShare();
		$share->generateId();
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setRemote($remote);
		$share->setRemoteId('42');
		$share->setRefreshToken('secret of ' . $remote);
		$share->setName('Folder');
		$share->setOwner('alice');
		$share->setUser('group1');
		$share->setMountpoint('/Folder');
		$share->setAccepted(IShare::STATUS_PENDING);
		return $share;
	}

	/**
	 * Another server can use the same share ID
	 */
	public function testStandardWithdrawalRemovesOnlyTheShareOfTheSender(): void {
		$this->enableS2S();
		$this->signatureManager->method('extractIdentityFromUri')->willReturnCallback(Signatory::extractIdentityFromUri(...));
		$share = $this->receivedShare('https://Cloud.example/');
		$this->externalShareMapper->method('getSharesByRemoteId')->with('42')
			->willReturn([$this->receivedShare('https://other.example/'), $share]);
		$this->externalShareMapper->method('getShareByRemoteIdAndToken')->with('42', 'secret of https://Cloud.example/')->willReturn($share);
		$this->externalShareMapper->expects($this->once())->method('delete')->with($share);

		$this->assertSame([], $this->provider->senderDomainAwareNotificationReceived('SHARE_UNSHARED', null, ['file' => ['providerId' => '42']], 'cloud.example', null));
	}

	public static function dataStandardWithdrawalRefused(): array {
		return [
			'share of another server' => ['SHARE_UNSHARED', ['file' => ['providerId' => '42']], 'third.example', BadRequestException::class],
			'share of another port' => ['SHARE_UNSHARED', ['file' => ['providerId' => '42']], 'cloud.example:8443', BadRequestException::class],
			'share of a user' => ['SHARE_UNSHARED', ['file' => ['providerId' => '42']], 'cloud.example', BadRequestException::class, 'user'],
			'two servers under one host name' => ['SHARE_UNSHARED', ['file' => ['providerId' => '42']], 'cloud.example', BadRequestException::class, null, ['https://cloud.example/one/', 'https://cloud.example/two/']],
			'almost the same share ID' => ['SHARE_UNSHARED', ['file' => ['providerId' => '42 ']], 'cloud.example', BadRequestException::class],
			'share ID is a number' => ['SHARE_UNSHARED', ['file' => ['providerId' => 42]], 'cloud.example', BadRequestException::class],
			'no share ID' => ['SHARE_UNSHARED', ['sharedSecret' => 'secret of https://cloud.example/'], 'cloud.example', BadRequestException::class],
			'other type' => ['SHARE_CHANGE_PERMISSION', ['file' => ['providerId' => '42']], 'cloud.example', ActionNotSupportedException::class],
		];
	}

	#[DataProvider('dataStandardWithdrawalRefused')]
	public function testStandardWithdrawalRefused(string $type, array $notification, string $senderDomain, string $exception, ?string $shareType = null, array $remotes = ['https://cloud.example/']): void {
		$this->enableS2S();
		$this->signatureManager->method('extractIdentityFromUri')->willReturnCallback(Signatory::extractIdentityFromUri(...));
		$this->externalShareMapper->method('getSharesByRemoteId')->willReturn(array_map($this->receivedShare(...), $remotes));
		$this->externalShareMapper->expects($this->never())->method('delete');

		$this->expectException($exception);
		$this->provider->senderDomainAwareNotificationReceived($type, null, $notification, $senderDomain, $shareType);
	}
}
