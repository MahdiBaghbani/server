<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\CloudFederationAPI\Tests\Controller;

use OC\OCM\OCMDiscoveryService;
use OC\OCM\OCMSignatoryManager;
use OCA\CloudFederationAPI\Controller\OCMRequestController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use OCP\Security\Signature\Exceptions\IncomingRequestException;
use OCP\Security\Signature\Exceptions\SignatureNotFoundException;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Security\Signature\ISignatureManager;
use OCP\Security\Signature\Model\Signatory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class OCMRequestControllerTest extends TestCase {
	public static function dataSender(): array {
		$invite = ['recipientProvider' => 'cloud.example'];
		return [
			'invite' => [$invite, 'cloud.example', true, true],
			'invite, server with a port' => [['recipientProvider' => 'cloud.example:8443'], 'cloud.example:8443', true, true],
			'invite, server as URL' => [['recipientProvider' => 'https://cloud.example/'], 'cloud.example', true, true],
			'invite signed by another server' => [$invite, 'other.example', true, false],
			'invite signed by another server, older signature' => [$invite, 'other.example', false, false],
			'invite signed by another server that names itself as sender' => [$invite + ['sender' => 'bob@other.example'], 'other.example', true, false],
			'invite, not signed' => [$invite, null, true, true],
			'owner' => [['owner' => 'bob@cloud.example'], 'cloud.example', true, true],
			'sender' => [['sender' => 'bob@cloud.example'], 'cloud.example', true, true],
			'sharedBy' => [['sharedBy' => 'bob@cloud.example'], 'cloud.example', true, true],
			'sender of another server' => [['sender' => 'bob@cloud.example'], 'other.example', true, false],
		];
	}

	/**
	 * @param string|null $signer server that signed the request
	 * @param bool $needsOrigin whether the signature can only be verified with the name of the sender (RFC 9421)
	 */
	#[DataProvider('dataSender')]
	public function testSender(array $body, ?string $signer, bool $needsOrigin, bool $accepted): void {
		$signatureManager = $this->createMock(ISignatureManager::class);
		$signatureManager->method('extractIdentityFromUri')->willReturnCallback(Signatory::extractIdentityFromUri(...));
		$signatureManager->method('getIncomingSignedRequest')
			->willReturnCallback(function ($signatoryManager, $content, ?string $origin) use ($body, $signer, $needsOrigin): IIncomingSignedRequest {
				if ($signer === null) {
					throw new SignatureNotFoundException();
				}
				if ($needsOrigin && $origin !== $signer) {
					throw new IncomingRequestException('no key of the sender');
				}
				$signedRequest = $this->createMock(IIncomingSignedRequest::class);
				$signedRequest->method('getOrigin')->willReturn($signer);
				$signedRequest->method('getBody')->willReturn(json_encode($body));
				return $signedRequest;
			});
		$discoveryService = new OCMDiscoveryService(
			$this->createMock(ICacheFactory::class),
			$this->createMock(IClientService::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(IURLGenerator::class),
			$signatureManager,
			$this->createMock(OCMSignatoryManager::class),
			Server::get(ICloudIdManager::class),
			$this->createMock(LoggerInterface::class),
		);
		$request = $this->createMock(IRequest::class);
		$request->method('getMethod')->willReturn('POST');
		$request->method('getParams')->willReturn($body);
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->expects($this->exactly($accepted ? 1 : 0))->method('dispatchTyped')
			->willReturnCallback(static fn (OCMEndpointRequestEvent $event) => $event->setResponse(new Response()));
		$controller = new OCMRequestController('cloud_federation_api', $request, $eventDispatcher, $discoveryService, $this->createMock(LoggerInterface::class));

		$response = $controller->manageOCMRequests('invite-accepted');

		$this->assertSame($accepted ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST, $response->getStatus());
	}
}
