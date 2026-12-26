<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Federation;

use OC\Federation\CloudId;
use OC\Federation\CloudIdManager;
use OCP\Federation\ICloudIdManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CloudIdTest extends TestCase {
	protected CloudIdManager&MockObject $cloudIdManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->cloudIdManager = $this->createMock(CloudIdManager::class);
		$this->overwriteService(ICloudIdManager::class, $this->cloudIdManager);
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['A@dept.example', 'cloud.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['A@https://cloud.example/realms/x', 'cloud.example:8443'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['É/測:0@index.php/x', '[2001:db8::1]:443'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['0', 'cloud.example'])]
	public function testOcmAddress(string $user, string $server): void {
		$id = $user . '@' . $server;
		$target = CloudId::fromOcm($id);
		self::assertSame($id, $target->getId());
		self::assertSame($user, $target->getUser());
		self::assertSame('https://' . $server, $target->getRemote());
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['@cloud.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@https://cloud.example'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@cloud.example/path'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@cloud.example:65536'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['a@cloud.example?query'])]
	public function testInvalidOcmAddress(string $id): void {
		$this->expectException(\InvalidArgumentException::class);
		CloudId::fromOcm($id);
	}

	public static function dataGetDisplayCloudId(): array {
		return [
			['test@example.com', 'test', 'example.com', 'test@example.com'],
			['test@http://example.com', 'test', 'http://example.com', 'test@example.com'],
			['test@https://example.com', 'test', 'https://example.com', 'test@example.com'],
			['test@https://example.com', 'test', 'https://example.com', 'Beloved Amy@example.com', 'Beloved Amy'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataGetDisplayCloudId')]
	public function testGetDisplayCloudId(string $id, string $user, string $remote, string $display, ?string $addressbookName = null): void {
		$this->cloudIdManager->expects($this->once())
			->method('getDisplayNameFromContact')
			->willReturn($addressbookName);

		$cloudId = new CloudId($id, $user, $remote);
		$this->assertEquals($display, $cloudId->getDisplayId());
	}
}
