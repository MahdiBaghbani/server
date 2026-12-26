<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\CloudFederationAPI\Tests\Controller;

use OC\Federation\CloudFederationShare;
use OC\Federation\CloudId;
use OC\OCM\OCMSignatoryManager;
use OCA\CloudFederationAPI\Config;
use OCA\CloudFederationAPI\Controller\RequestHandlerController;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\Exceptions\ProviderDoesNotExistsException;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationNotification;
use OCP\Federation\ICloudFederationProvider;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Federation\ISenderDomainAwareCloudFederationNotification;
use OCP\Federation\ISenderDomainAwareCloudFederationProvider;
use OCP\Federation\ISignedCloudFederationProvider;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\OCM\Events\OCMNotificationReceivedEvent;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\Exceptions\IncomingRequestException;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Share\Exceptions\ShareNotFound;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class RequestHandlerControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private IUserManager&MockObject $userManager;
	private ICloudFederationProviderManager&MockObject $providerManager;
	private ICloudFederationProvider&MockObject $provider;
	private SignedSenderDomainAwareCloudFederationProvider&MockObject $senderDomainAwareProvider;
	private Config&MockObject $config;
	private IEventDispatcher&MockObject $dispatcher;
	private ICloudFederationFactory&MockObject $factory;
	private ICloudIdManager&MockObject $cloudIdManager;
	private IOCMDiscoveryService&MockObject $ocmDiscoveryService;
	private RequestHandlerController $controller;
	private string $baseUrl = 'https://local.example';

	/** @var list<Event> */
	private array $dispatchedEvents = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->providerManager = $this->createMock(ICloudFederationProviderManager::class);
		$this->provider = $this->createMock(ICloudFederationProvider::class);
		$this->senderDomainAwareProvider = $this->createMock(SignedSenderDomainAwareCloudFederationProvider::class);
		$this->config = $this->createMock(Config::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->factory = $this->createMock(ICloudFederationFactory::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->ocmDiscoveryService = $this->createMock(IOCMDiscoveryService::class);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')
			->with('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, false, true)
			->willReturn(false);

		$this->providerManager->method('getCloudFederationProvider')
			->willReturnCallback(fn (?string $resourceType): ICloudFederationProvider => match ($resourceType) {
				'file' => $this->provider,
				'circle' => $this->senderDomainAwareProvider,
				default => throw new ProviderDoesNotExistsException($resourceType),
			});
		$this->factory->method('getCloudFederationNotification')->willReturn($this->createMock(ICloudFederationNotification::class));

		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event): void {
				$this->dispatchedEvents[] = $event;
			});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getBaseUrl')->willReturnCallback(fn () => $this->baseUrl);
		$this->request = $this->createMock(IRequest::class);
		$this->controller = new RequestHandlerController(
			'cloud_federation_api',
			$this->request,
			$this->createMock(LoggerInterface::class),
			$this->userManager,
			$this->createMock(IGroupManager::class),
			$urlGenerator,
			$this->providerManager,
			$this->config,
			$this->dispatcher,
			$appConfig,
			$this->factory,
			$this->cloudIdManager,
			$this->ocmDiscoveryService,
		);
	}

	/**
	 * @return list<CriticalActionPerformedEvent>
	 */
	private function getAuditEvents(): array {
		return array_values(array_filter(
			$this->dispatchedEvents,
			static fn (Event $event): bool => $event instanceof CriticalActionPerformedEvent,
		));
	}

	public function testAddShareLogsCriticalAction(): void {
		$this->config->method('getSupportedShareTypes')->with('file')->willReturn(['user']);
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getUser')->willReturn('bob');
		$this->cloudIdManager->method('resolveCloudId')->with('bob@local.example')->willReturn($cloudId);
		$this->userManager->method('getUserNameFromLoginName')->with('bob')->willReturn('bob');
		$this->userManager->method('userExists')->with('bob')->willReturn(true);
		$this->factory->method('getCloudFederationShare')->willReturn($this->createMock(ICloudFederationShare::class));
		$this->provider->expects($this->once())->method('shareReceived');

		$response = $this->controller->addShare(
			'bob@local.example',
			'file.txt',
			null,
			'12',
			'alice@remote.example',
			'Alice',
			null,
			null,
			['name' => 'webdav', 'options' => ['sharedSecret' => 'secret']],
			'user',
			'file',
		);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$auditEvents = $this->getAuditEvents();
		$this->assertCount(1, $auditEvents);
		$this->assertSame('cloud_federation_api.share.received', $auditEvents[0]->getOperation());
		$this->assertSame('A federated share of the %s "%s" with provider ID "%s" owned by "%s" was shared by "%s" with the %s "%s"', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'resourceType' => 'file',
			'name' => 'file.txt',
			'providerId' => '12',
			'owner' => 'alice@remote.example',
			'sharedBy' => 'alice@remote.example',
			'shareType' => 'user',
			'shareWith' => 'bob',
		], $auditEvents[0]->getParameters());
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['É@https://issuer.example/realms/x', 'local.example', true])]
	#[\PHPUnit\Framework\Attributes\TestWith(['alice', 'local.example/path@z', false])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@issuer/realm', 'local.example:8443', true, 'local.example:8443/cloud'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['alice', 'https://local.example/cloud', false, 'local.example/cloud'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['alice', 'https://local.example/cloud@local.example', false, 'local.example/cloud@local.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['alice', 'local_cloud', false])]
	#[\PHPUnit\Framework\Attributes\TestWith(['alice', 'local.example', true, null, 'alice@source.example/cloud', null])]
	public function testIncomingOcmRecipientAndSender(string $user, string $server, bool $ocm, ?string $base = null, string $owner = 'a@issuer/realm@remote.example', ?string $ocmUser = 'a@issuer/realm'): void {
		$this->config->method('getSupportedShareTypes')->willReturn(['user']);
		$base ??= $server;
		$this->baseUrl = 'https://' . $base;
		$address = $user . '@' . $server;
		$this->cloudIdManager->method('removeProtocolFromUrl')->with($this->baseUrl)->willReturn($base);
		$this->cloudIdManager->expects($this->once())->method('resolveCloudId')->with($address, $ocm)
			->willReturn(new CloudId($address, $user, $this->baseUrl));
		$this->userManager->method('getUserNameFromLoginName')->with($user)->willReturn($user);
		$this->userManager->method('userExists')->with($user)->willReturn(true);
		$this->factory->method('getCloudFederationShare')->willReturnCallback(
			static fn ($target, $name, $description, $id, $owner, $display, $sender, $senderDisplay)
				=> new CloudFederationShare($target, $name, $description, $id, $owner, $display, $sender, $senderDisplay)
		);
		$this->provider->expects($this->once())->method('shareReceived')->with(self::callback(
			static fn (ICloudFederationShare $share) => $share->getShareWith() === $user
				&& $share->getOwner() === $owner
				&& $share instanceof CloudFederationShare && $share->hasOcmSender()
				&& $share->getOcmOwner()?->getUser() === $ocmUser
				&& $share->getSharedBy() === 'b@issuer/realm@hub.example'
				&& $share->getSharedByDisplayName() === 'Sender'
		));
		$response = $this->controller->addShare(
			$address, 'file.txt', null, '12', $owner, 'Owner',
			'legacy@remote.example', 'Legacy', ['name' => 'webdav', 'options' => ['sharedSecret' => 'secret']],
			'user', 'file', 'b@issuer/realm@hub.example', 'Sender',
		);
		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	#[\PHPUnit\Framework\Attributes\TestWith([true, 'issuer', false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true, 'unrelated.example', true])]
	#[\PHPUnit\Framework\Attributes\TestWith([false, 'issuer', true])]
	public function testOcmOwnerOriginIsCheckedAgainstSignedBody(bool $sameOwner, string $signer, bool $includeSender): void {
		$owner = 'a@issuer/realm@remote.example:8443';
		$request = $this->createMock(IIncomingSignedRequest::class);
		$request->method('getBody')->willReturn(json_encode(['owner' => $sameOwner ? $owner : 'a@issuer', 'sender' => $includeSender ? $owner : null], JSON_THROW_ON_ERROR));
		$request->method('getOrigin')->willReturn($signer);
		$origin = self::callback(static fn (ICloudId $identity) => $identity->getId() === $owner && $identity->getRemote() === 'https://remote.example:8443');
		$this->ocmDiscoveryService->expects($this->once())->method('getIncomingSignedRequest')->with($origin)->willReturn($request);
		$this->ocmDiscoveryService->expects($sameOwner ? $this->once() : $this->never())->method('confirmRequestOrigin')
			->with($signer, $origin)
			->willThrowException(new IncomingRequestException('wrong origin'));
		$this->provider->expects($this->never())->method('shareReceived');
		$response = $this->controller->addShare('bob@local.example', 'file', null, '12', $owner, null,
			null, null, ['name' => 'webdav', 'options' => ['sharedSecret' => 'secret']], 'user', 'file', $owner);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['source.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['source.example', true])]
	#[\PHPUnit\Framework\Attributes\TestWith(['other.example'])]
	public function testSignedOriginDisambiguatesOwnerPath(string $origin, bool $rfc9421 = false): void {
		$owner = 'a@source.example/team@other.example';
		$signed = $this->createMock(IIncomingSignedRequest::class);
		$signed->method('getBody')->willReturn(json_encode(['owner' => $owner, 'sender' => $owner], JSON_THROW_ON_ERROR));
		$signed->method('getOrigin')->willReturn($origin);
		$this->request->method('getHeader')->with('Signature-Input')->willReturn($rfc9421 ? 'sig' : '');
		$lookup = $this->ocmDiscoveryService->expects($this->once())->method('getIncomingSignedRequest')
			->with(CloudId::fromOcm($owner));
		if ($rfc9421) {
			$lookup->willThrowException(new IncomingRequestException('Unknown signing key'));
			$this->ocmDiscoveryService->expects($this->once())->method('getIncomingSignedRequestFromDomain')
				->with($origin)->willReturn($signed);
		} else {
			$lookup->willReturn($signed);
		}
		$legacy = $origin === 'source.example';
		$this->ocmDiscoveryService->expects($this->once())->method('confirmRequestOrigin')
			->with($origin, $legacy ? $owner : CloudId::fromOcm($owner));
		$this->config->method('getSupportedShareTypes')->willReturn(['user']);
		$this->cloudIdManager->method('resolveCloudId')->willReturn(CloudId::fromOcm('bob@local.example'));
		$this->userManager->method('getUserNameFromLoginName')->willReturn('bob');
		$this->userManager->method('userExists')->willReturn(true);
		$share = new CloudFederationShare(owner: $owner, sharedBy: $owner);
		$this->factory->method('getCloudFederationShare')->willReturn($share);
		$this->provider->expects($this->once())->method('shareReceived')->with($share);

		$response = $this->controller->addShare('bob@local.example', 'file', null, '12', $owner, null,
			null, null, ['name' => 'webdav', 'options' => ['sharedSecret' => 'secret']], 'user', 'file', $owner);
		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
		self::assertSame($owner, $share->getOwner());
		self::assertSame($legacy ? null : 'a@source.example/team', $share->getOcmOwner()?->getUser());
	}

	public function testAddShareWithMissingArgumentsDoesNotLog(): void {
		/** @psalm-suppress NullArgument, InvalidArgument The HTTP layer can pass missing parameters as null */
		$response = $this->controller->addShare(null, null, null, null, 'alice@remote.example', null, null, null, [], 'user', 'file');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->getAuditEvents());
	}

	public function testReceiveNotificationLogsCriticalAction(): void {
		$this->provider->expects($this->once())
			->method('notificationReceived')
			->with('SHARE_ACCEPTED', '12', ['sharedSecret' => 'secret'])
			->willReturn([]);

		$response = $this->controller->receiveNotification('SHARE_ACCEPTED', 'file', '12', ['sharedSecret' => 'secret'], null, null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$auditEvents = $this->getAuditEvents();
		$this->assertCount(1, $auditEvents);
		$this->assertSame('cloud_federation_api.notification.received', $auditEvents[0]->getOperation());
		$this->assertSame('A federated %s notification was received for the %s share with provider ID "%s"', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'notificationType' => 'SHARE_ACCEPTED',
			'resourceType' => 'file',
			'providerId' => '12',
		], $auditEvents[0]->getParameters());
	}

	public function testFileNotificationKeepsResolvedIdentity(): void {
		$identity = CloudId::fromOcm('a@issuer/realm@remote.example');
		$this->provider = $this->createMock(CloudFederationProviderFiles::class);
		$this->provider->method('getNotificationIdentity')->with('secret')->willReturn($identity);
		$this->ocmDiscoveryService->expects($this->once())->method('getIncomingSignedRequest')->with($identity);
		$this->ocmDiscoveryService->expects($this->once())->method('confirmRequestOrigin')->with(null, $identity);

		$response = $this->controller->receiveNotification('SHARE_ACCEPTED', 'file', '12', ['sharedSecret' => 'secret'], null, null);
		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public function testReceiveNotificationForUnknownShareDoesNotLog(): void {
		$this->provider->method('notificationReceived')->willThrowException(new ShareNotFound());

		$response = $this->controller->receiveNotification('SHARE_ACCEPTED', 'file', '12', ['sharedSecret' => 'secret'], null, null);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame([], $this->getAuditEvents());
	}

	/**
	 * @return list<OCMNotificationReceivedEvent>
	 */
	private function getOCMNotificationReceivedEvents(): array {
		return array_values(array_filter(
			$this->dispatchedEvents,
			static fn (Event $event): bool => $event instanceof OCMNotificationReceivedEvent,
		));
	}

	private function mockSignedNotification(): void {
		$signedRequest = $this->createMock(IIncomingSignedRequest::class);
		$signedRequest->method('getOrigin')->willReturn('remote.example');
		$this->ocmDiscoveryService->method('getIncomingSignedRequestFromDomain')->with('remote.example')->willReturn($signedRequest);
	}

	public function testReceiveNotificationWithSenderDomain(): void {
		$this->mockSignedNotification();
		$this->senderDomainAwareProvider->expects($this->once())
			->method('senderDomainAwareNotificationReceived')
			->with('CIRCLES_EVENT', null, ['event' => []], 'remote.example', null)
			->willReturn(['result' => []]);

		$response = $this->controller->receiveNotification('CIRCLES_EVENT', 'circle', null, ['event' => []], 'remote.example', null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['result' => []], $response->getData());
		$events = $this->getOCMNotificationReceivedEvents();
		$this->assertCount(1, $events);
		$notification = $events[0]->getNotification();
		$this->assertInstanceOf(ISenderDomainAwareCloudFederationNotification::class, $notification);
		$this->assertSame('remote.example', $notification->getSenderDomain());
	}

	public function testReceiveNotificationWithSenderDomainConfirmsSharedSecretOrigin(): void {
		$this->mockSignedNotification();
		$this->senderDomainAwareProvider->method('getFederationIdFromSharedSecret')
			->with('secret', ['sharedSecret' => 'secret'])
			->willReturn('bob@remote.example');
		$this->ocmDiscoveryService->expects($this->once())
			->method('confirmRequestOrigin')
			->with('remote.example', 'bob@remote.example');
		$this->senderDomainAwareProvider->expects($this->once())->method('senderDomainAwareNotificationReceived')->willReturn([]);

		$response = $this->controller->receiveNotification('CIRCLES_EVENT', 'circle', null, ['sharedSecret' => 'secret'], 'remote.example', null);

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
	}

	public function testReceiveNotificationWithSenderDomainRejectsSharedSecretFromOtherOrigin(): void {
		$this->mockSignedNotification();
		$this->senderDomainAwareProvider->method('getFederationIdFromSharedSecret')
			->willReturn('bob@other.example');
		$this->ocmDiscoveryService->method('confirmRequestOrigin')
			->with('remote.example', 'bob@other.example')
			->willThrowException(new IncomingRequestException('claimed origin does not match signed origin'));
		$this->senderDomainAwareProvider->expects($this->never())->method('senderDomainAwareNotificationReceived');

		$response = $this->controller->receiveNotification('CIRCLES_EVENT', 'circle', null, ['sharedSecret' => 'secret'], 'remote.example', null);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testReceiveNotificationWithSenderDomainWithoutResourceTypeAndShareType(): void {
		$response = $this->controller->receiveNotification('CIRCLES_EVENT', null, null, [], 'remote.example', null);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testReceiveNotificationWithSenderDomainForProviderNotSenderDomainAware(): void {
		$this->mockSignedNotification();
		$this->provider->expects($this->never())->method('notificationReceived');

		$response = $this->controller->receiveNotification('SHARE_ACCEPTED', 'file', null, [], 'remote.example', null);

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $response->getStatus());
		$this->assertSame([], $this->getOCMNotificationReceivedEvents());
	}

	public function testReceiveNotificationWithSenderDomainWithoutProvider(): void {
		$this->mockSignedNotification();
		$response = $this->controller->receiveNotification('SHARE_ACCEPTED', null, null, [], 'remote.example', 'user');

		$this->assertSame(Http::STATUS_NOT_IMPLEMENTED, $response->getStatus());
		$this->assertCount(1, $this->getOCMNotificationReceivedEvents());
	}
}

interface SignedSenderDomainAwareCloudFederationProvider extends ISenderDomainAwareCloudFederationProvider, ISignedCloudFederationProvider {
}
