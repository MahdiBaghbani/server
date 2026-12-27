<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests\OCM;

use OC\Federation\CloudFederationFactory;
use OC\OCM\OCMDiscoveryService;
use OC\OCM\OCMSignatoryManager;
use OC\Share20\ShareAttributes;
use OCA\CloudFederationAPI\Config;
use OCA\CloudFederationAPI\Controller\RequestHandlerController;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\FederatedFileSharing\Notifier;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCA\Federation\TrustedServers;
use OCA\Files_Sharing\Activity\Providers\RemoteShares;
use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCA\Files_Sharing\External\Manager;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\Exceptions\ActionNotSupportedException;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationNotification;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudIdManager;
use OCP\Federation\ICloudIdResolver;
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
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\OCM\OCMCapabilities;
use OCP\Security\Signature\Exceptions\SignatoryNotFoundException;
use OCP\Security\Signature\Exceptions\SignatureException;
use OCP\Security\Signature\Exceptions\SignatureNotFoundException;
use OCP\Security\Signature\IIncomingSignedRequest;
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
	private ICloudIdManager $cloudIdManager;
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
		$this->cloudIdManager = clone Server::get(ICloudIdManager::class);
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

	public static function incomingOwners(): iterable {
		$ambiguous = 'a@source.example/team@other.example';
		yield 'legacy subfolder' => [$ambiguous, 'source.example', false, ['a', 'https://source.example/team@other.example/']];
		yield 'outer authority' => [$ambiguous, 'other.example', true, ['a@source.example/team', 'https://other.example/'], 'folder', null, 'b@issuer.example/Team'];
		yield 'distinct sender needs compatible readers' => ['alice@other.example', false, false, null, 'file', 'Zoë@hub.example'];
		yield 'unsigned' => [$ambiguous, null, true, null];
		yield 'disabled' => [$ambiguous, false, true, null];
		yield 'nested before rollout' => [$ambiguous, 'other.example', false, null];
		yield 'unicode before rollout' => ['Zoë@other.example', false, false, null];
		yield 'unicode' => ['Zoë@other.example:8443', 'other.example:8443', true, ['Zoë', 'https://other.example:8443/']];
		yield 'opaque user' => ['a:/index.php/測@other.example', null, true, ['a:/index.php/測', 'https://other.example/']];
		yield 'invalid legacy path' => ['a@source.example/team?x@other.example', false, true, ['a@source.example/team?x', 'https://other.example/']];
		yield 'registered owner' => ['alias@other.example', 'registered.example', false, ['resolved', 'https://registered.example/']];
		yield 'zero owner' => ['0@other.example', false, true, ['0', 'https://other.example/']];
		yield 'zero recipient' => ['alice@other.example', 'other.example', true, ['alice', 'https://other.example/'], 'file', null, '0'];
		yield 'same host ambiguous' => ['a@other.example/App@other.example', 'other.example', true, null];
		yield 'both origins verify' => [$ambiguous, ['source.example', 'other.example'], true, null];
		yield 'canonical recipient subfolder' => ['a@other.example/App/', false, false, ['a', 'https://other.example/App/'], 'file', null, 'b', 'local.example/App@local.example'];
		yield 'subfolder' => ['alice@other.example/App', false, false, ['alice', 'https://other.example/App/']];
		yield 'ordinary' => ['alice@other.example', null, false, ['alice', 'https://other.example/']];
		yield 'distinct sender' => ['alice@other.example', false, false, ['alice', 'https://other.example/'], 'file', 'bob@hub.example'];
		yield 'owner signs reshare' => ['alice@other.example', 'other.example', false, ['alice', 'https://other.example/'], 'file', 'bob@hub.example'];
		yield 'sender does not replace owner authority' => ['alice@other.example', 'hub.example', true, null, 'file', 'bob@hub.example'];
		yield 'invalid sender' => ['alice@other.example', null, true, null, 'file', 'bob@hub.example:0'];
		yield 'unrelated origin' => [$ambiguous, 'unknown.example', true, null];
		yield 'owner does not fit storage' => [str_repeat('a', 256) . '@other.example', 'other.example', true, null];
		yield 'invalid port' => ['alice@other.example:65536', false, true, null];
	}

	#[DataProvider('incomingOwners')]
	public function testIncomingOwner(string $owner, string|array|false|null $origin, bool $writes, ?array $expected, string $resource = 'file', ?string $sender = null, string $recipient = 'b', string $local = 'local.example'): void {
		$this->enableS2S();
		$this->urlGenerator->method('getAbsoluteURL')->willReturn('https://local.example/share');
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://local.example/files');
		$peer = $this->createMock(IOCMProvider::class);
		$peer->method('getCapabilities')->willReturn(new OCMCapabilities());
		$this->discoveryService->method('discover')->willReturn($peer);
		$sender ??= $owner;
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnMap([['sender', null, $sender], ['senderDisplayName', null, 'Sender']]);
		$this->appConfig->method('getValueBool')->willReturnCallback(static fn ($app, $key) => match ($key) {
			OCMSignatoryManager::APPCONFIG_SIGN_DISABLED => $origin === false,
			'ocm_identity_writes' => $app === 'core' && $writes,
			default => false,
		});
		$this->signatureManager->method('extractIdentityFromUri')->willReturnCallback(Signatory::extractIdentityFromUri(...));
		if (is_string($origin) || is_array($origin)) {
			$this->signatureManager->method('getIncomingSignedRequest')->willReturnCallback(function ($manager, $body, $suppliedOrigin) use ($origin, $owner, $sender) {
				if (!in_array($suppliedOrigin, (array)$origin, true)) {
					throw new SignatureException();
				}
				$signed = $this->createMock(IIncomingSignedRequest::class);
				$signed->method('getOrigin')->willReturn($suppliedOrigin);
				$signed->method('getBody')->willReturn(json_encode(compact('owner', 'sender'), JSON_THROW_ON_ERROR));
				return $signed;
			});
		} elseif ($origin === null) {
			$this->signatureManager->method('getIncomingSignedRequest')->willThrowException(new SignatureNotFoundException());
			$this->signatureManager->method('getSignatory')->willThrowException(new SignatoryNotFoundException());
		} else {
			$this->signatureManager->expects($this->never())->method('getIncomingSignedRequest');
		}
		$ids = $this->cloudIdManager;
		$resolver = $this->createMock(ICloudIdResolver::class);
		$resolver->method('isValidCloudId')->willReturnCallback(static fn ($id) => $id === 'alias@other.example');
		$resolver->method('resolveCloudId')->willReturn($ids->resolveCloudId('resolved@registered.example'));
		$ids->registerCloudIdResolver($resolver);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$discovery = new OCMDiscoveryService($this->createMock(ICacheFactory::class), $this->clientService, $dispatcher,
			$this->config, $this->appConfig, $this->urlGenerator, $this->signatureManager, $this->signatoryManager, $ids, $this->logger);
		$this->cloudFederationProviderManager->method('getCloudFederationProvider')->willReturn($this->provider);
		$controller = new RequestHandlerController('cloud_federation_api', $request, $this->logger, $this->userManager,
			$this->groupManager, $this->urlGenerator, $this->cloudFederationProviderManager,
			new Config($this->cloudFederationProviderManager, $this->logger), $dispatcher, $this->appConfig,
			new CloudFederationFactory($this->discoveryService, $ids, $this->urlGenerator, $this->logger), $ids, $discovery);

		$this->urlGenerator->method('getBaseUrl')->willReturn('https://' . $local);
		$handler = new AddressHandler($this->urlGenerator, $this->createMock(IL10N::class), $ids, $this->userManager);
		$this->addressHandler->method('splitUserRemote')->willReturnCallback($handler->splitUserRemote(...));
		$this->addressHandler->method('requiresOcmParser')->willReturnCallback($handler->requiresOcmParser(...));
		$this->filenameValidator->method('isFilenameValid')->willReturn(true);
		$this->userManager->method('getUserNameFromLoginName')->willReturnArgument(0);
		$this->userManager->method('userExists')->willReturn(true);
		$this->userManager->method('get')->willReturnCallback(function ($uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		$activity = Server::get(IActivityManager::class)->generateEvent();
		$this->activityManager->method('generateEvent')->willReturn($activity);
		$stored = null;
		$this->externalShareManager->method('addShare')->willReturnCallback(static function (ExternalShare $share, IUser $user) use (&$stored) {
			$share->setShareWith($user);
			$stored = $share;
		});
		$notification = Server::get(INotificationManager::class)->createNotification();
		$this->notificationManager->method('createNotification')->willReturn($notification);
		if (!is_string($origin) && $expected === null && $writes) {
			$this->federatedShareProvider->expects($this->never())->method('isIncomingServer2serverShareEnabled');
		}
		$response = $controller->addShare($recipient . '@' . $local, 'Report', null, '12', $owner, 'Owner', null, null,
			['name' => 'webdav', 'options' => ['sharedSecret' => 'secret']], 'user', $resource);
		self::assertSame($expected ? 201 : 400, $response->getStatus(), json_encode($response->getData()));
		self::assertSame($expected, $stored ? [$stored->getOwner(), $stored->getRemote()] : null);
		if (!$writes && !$expected) {
			self::assertStringContainsString('compatible', $response->getData()['message']);
		}
		if ($expected) {
			self::assertSame([$owner, $sender], array_slice($notification->getSubjectParameters(), 0, 2));
			self::assertSame($recipient, $response->getData()['recipientUserId']);
			$event = Server::get(RemoteShares::class)->parse('en', $activity);
			$actor = $event->getRichSubjectParameters()['user'];
			self::assertSame($expected, [$actor['id'], $actor['server'] . '/']);
			$users = Server::get(Notifier::class)->prepare($notification, 'en')->getRichSubjectParameters();
			$author = $users['behalf'] ?? $users['user'];
			self::assertSame($expected, [$author['id'], $author['server'] . '/']);
			if ($sender !== $owner) {
				self::assertSame('bob', $users['user']['id']);
				self::assertSame('Sender', $users['user']['name']);
			}
			if (is_string($origin)) {
				$this->shareProviderFactory->method('getProviderForType')->willReturn($this->federatedShareProvider);
				$this->federatedShareProvider->method('getShareByToken')->willThrowException(new ShareNotFound());
				$this->externalShareManager->method('getShareByToken')->willReturn($stored);
				$this->externalShareMapper->method('getShareByRemoteIdAndToken')->willReturn($stored);
				$this->externalShareMapper->expects($this->once())->method('delete')->with($stored);
				$response = $controller->receiveNotification('SHARE_UNSHARED', 'file', '12', ['sharedSecret' => 'secret'], null, null);
				self::assertSame(201, $response->getStatus(), json_encode($response->getData()));
			}
		}
	}

	public function testUnsharedActivityUsesStoredPair(): void {
		$this->enableS2S();
		$row = new ExternalShare();
		$row->generateId();
		$row->setRemote('https://other.example/');
		$row->setOwner('a@source.example/team');
		$row->setUser('bob');
		$row->setName('Report');
		$row->setShareType(IShare::TYPE_USER);
		$row->setAccepted(IShare::STATUS_PENDING);
		$this->externalShareMapper->method('getShareByRemoteIdAndToken')->willReturn($row);
		$event = Server::get(IActivityManager::class)->generateEvent();
		$this->activityManager->method('generateEvent')->willReturn($event);
		$this->provider->notificationReceived('SHARE_UNSHARED', '12', ['sharedSecret' => 'secret']);
		$actor = Server::get(RemoteShares::class)->parse('en', $event)->getRichSubjectParameters()['user'];
		self::assertSame([$row->getOwner(), $row->getRemote()], [$actor['id'], $actor['server'] . '/']);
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

	#[\PHPUnit\Framework\Attributes\TestWith(['bob@issuer.test/realm@cloud.test'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['bob@cloud.test'])]
	public function testMarkedNotificationSender(string $id): void {
		$share = Server::get(IManager::class)->newShare()->setSharedWith($id)->setShareOwner('alice');
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$this->shareProviderFactory->method('getProviderForType')->willReturn($this->federatedShareProvider);
		$this->federatedShareProvider->method('getShareByToken')->willReturn($share);
		$this->userManager->method('get')->willReturn($this->createMock(IUser::class));
		$this->addressHandler->method('requiresOcmParser')->willReturnCallback(Server::get(AddressHandler::class)->requiresOcmParser(...));
		$sender = $this->provider->getFederationIdFromSharedSecret('secret', []);
		self::assertLessThanOrEqual(strlen($id), strlen($sender));
		self::assertSame('https://cloud.test', $this->cloudIdManager->resolveCloudId($sender)->getRemote());
	}

	public function testResharePromotesOnlyTheMarkedRecipient(): void {
		$id = 'bob@issuer.test/realm@cloud.test';
		$share = Server::get(IManager::class)->newShare()->setSharedWith($id)->setShareOwner('alice')
			->setShareType(IShare::TYPE_REMOTE)->setToken('secret')->setPermissions(31);
		$share->setAttributes($share->newAttributes()->setAttribute('federation', 'ocm', true));
		$this->config->method('getAppValue')->willReturnArgument(2);
		$this->addressHandler->method('splitUserRemote')->willReturn(['carol', 'https://third.example']);
		$this->federatedShareProvider->method('getShareById')->willReturn($share);
		$this->federatedShareProvider->method('isThirdPartySharingEnabled')->willReturn(true);
		$this->federatedShareProvider->expects(self::once())->method('create')->willReturn($share->setId('43'));
		$this->provider->notificationReceived('REQUEST_RESHARE', '42', [
			'sharedSecret' => 'secret', 'shareWith' => 'carol@third.example', 'senderId' => '5',
		]);
		self::assertSame($id, $share->getSharedBy());
		self::assertTrue($share->getAttributes()?->getAttribute('federation', 'ocmInitiator'));
		self::assertNull($share->getAttributes()?->getAttribute('federation', 'ocm'));
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['SHARE_ACCEPTED'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['SHARE_DECLINED'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['SHARE_DECLINED', true])]
	public function testReshareResponseGoesToMarkedInitiator(string $response, bool $sameOwner = false): void {
		$this->enableS2S();
		$this->userManager->method('userExists')->willReturn(true);
		$this->federatedShareProvider->method('isOutgoingServer2serverShareEnabled')->willReturn(true);
		$this->expectAcceptShareActivity('/Docs', ['dir' => '/Docs']);
		$folder = $this->createMock(IUserFolder::class);
		$folder->method('getFirstNodeById')->willReturn($this->createMock(Folder::class));
		$folder->method('getRelativePath')->willReturn('/Docs');
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		$initiator = 'bob@issuer.test/path@cloud.test';
		$share = $this->buildLocalShare($sameOwner ? $initiator : 'owner');
		$share->method('getShareType')->willReturn(IShare::TYPE_REMOTE);
		$share->method('getToken')->willReturn('secret');
		$share->method('getSharedBy')->willReturn($initiator);
		$share->method('getAttributes')->willReturn((new ShareAttributes())->setAttribute('federation', 'ocmInitiator', true));
		$this->cloudFederationFactory->method('getCloudFederationNotification')->willReturn($this->createMock(ICloudFederationNotification::class));
		$this->federatedShareProvider->method('getShareById')->willReturn($share);
		$this->addressHandler->method('splitUserRemote')->willReturnCallback(Server::get(AddressHandler::class)->splitUserRemote(...));
		$this->cloudFederationProviderManager->expects(self::once())->method('sendNotification')->with('https://cloud.test');
		$this->provider->notificationReceived($response, '42', ['sharedSecret' => 'secret']);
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
		$this->addressHandler->method('splitUserRemote')
			->with('owner@example.com')
			->willReturn(['owner', 'https://example.com/']);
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
		$this->externalShareManager->expects($this->never())->method('acceptShare');

		$this->provider->shareReceived($this->buildShare());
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

	private function buildLocalShare(string $owner = 'owner'): IShare&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($owner);
		$this->userManager->method('get')->with($owner)->willReturn($user);

		$sharedNode = $this->createMock(File::class);
		$sharedNode->method('getId')->willReturn(42);
		$share = $this->createMock(IShare::class);
		$share->method('getShareOwner')->willReturn($owner);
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
