<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\DAV;
use OC\OCM\OCMSignatoryManager;
use OC\OCM\Rfc9421SignatoryManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\Security\Signature\ISignatureManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DAVTest extends TestCase {
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();

		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->overwriteService(IClientService::class, $clientService);
	}

	protected function tearDown(): void {
		Server::get(IConfig::class)->deleteSystemValue('davstorage_allow_local_address');
		$this->restoreService(IClientService::class);
		parent::tearDown();
	}

	private function createStorage(?IOCMDiscoveryService $discovery = null): TestDAVStorage {
		return new TestDAVStorage([
			'host' => 'nas.local',
			'user' => 'user',
			'password' => 'password',
			'root' => '/',
			'secure' => false,
			'discoveryService' => $discovery,
		]);
	}

	public static function allowLocalAddressProvider(): array {
		return [
			'not configured' => [null, false],
			'disabled' => [false, false],
			'enabled' => [true, true],
		];
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testFopenReadPassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(fopen('php://memory', 'r'));

		$this->client->expects($this->once())
			->method('get')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			)
			->willReturn($response);

		$this->assertIsResource($this->createStorage()->fopen('file.txt', 'r'));
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testUploadFilePassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$this->client->expects($this->once())
			->method('put')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			);

		$source = Server::get(ITempManager::class)->getTemporaryFile();
		$this->createStorage()->callUploadFile($source, 'file.txt');
	}

	public static function tokenRequestSignatureProvider(): array {
		return [
			'signing enabled' => [false, Rfc9421SignatoryManager::class],
			'signing disabled' => [true, OCMSignatoryManager::class],
		];
	}

	#[DataProvider(methodName: 'tokenRequestSignatureProvider')]
	public function testTokenRequestSignature(bool $disabled, string $expected): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')
			->with('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, false, true)
			->willReturn($disabled);
		$this->overwriteService(IAppConfig::class, $appConfig);

		$provider = $this->createMock(IOCMProvider::class);
		$provider->method('getTokenEndPoint')->willReturn('https://nas.local/token');
		$discovery = $this->createMock(IOCMDiscoveryService::class);
		$discovery->method('discover')->willReturn($provider);

		$signatureManager = $this->createMock(ISignatureManager::class);
		$signatureManager->expects($this->once())
			->method('signOutgoingRequestIClientPayload')
			->with($this->isInstanceOf($expected))
			->willReturn(['signed']);
		$this->overwriteService(ISignatureManager::class, $signatureManager);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('{"access_token":"new","token_type":"Bearer"}');
		$this->client->expects($this->once())
			->method('post')
			->with('https://nas.local/token', ['signed'])
			->willReturn($response);

		$this->assertSame('new', $this->createStorage($discovery)->callExchangeRefreshToken());
	}
}

class TestDAVStorage extends DAV {
	public function callExchangeRefreshToken(): string {
		return $this->exchangeRefreshToken();
	}

	public function callUploadFile(string $path, string $target): void {
		$this->uploadFile($path, $target);
	}

	#[\Override]
	protected function removeCachedFile(string $path): void {
	}
}
