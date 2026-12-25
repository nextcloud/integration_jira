<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Jira\Tests;

use OCA\Jira\Controller\JiraAPIController;
use OCA\Jira\Service\JiraAPIService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JiraAPIControllerTest extends TestCase {

	private JiraAPIService $apiService;
	private JiraAPIController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->apiService = $this->createMock(JiraAPIService::class);
		$this->controller = new JiraAPIController(
			'integration_jira',
			$this->createMock(IRequest::class),
			$this->apiService,
			'user1'
		);
	}

	public function testGetNotificationsWithoutAJiraAccount(): void {
		$this->apiService->method('isUserConnected')->with('user1')->willReturn(false);
		$this->apiService->expects($this->never())->method('getNotifications');

		$this->assertSame(400, $this->controller->getNotifications()->getStatus());
	}

	public function testGetNotificationsWithAJiraAccount(): void {
		$issues = [['key' => 'FIRST-1']];
		$this->apiService->method('isUserConnected')->with('user1')->willReturn(true);
		$this->apiService->expects($this->once())
			->method('getNotifications')
			->with('user1', null, 7, true)
			->willReturn($issues);

		$response = $this->controller->getNotifications(null, true);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame($issues, $response->getData());
	}

	/**
	 * @return array<string, array{array<string, string|int>, int}> error of the service, status for the dashboard widget
	 */
	public static function provideErrors(): array {
		return [
			'Jira refuses the account' => [['error' => '401 Unauthorized', 'status' => 401], 401],
			'Jira refuses the request' => [['error' => '403 Forbidden', 'status' => 403], 401],
			'Jira has an outage' => [['error' => '503 Service Unavailable', 'status' => 503], 502],
			'no answer from Jira' => [['error' => 'Connection timed out', 'status' => 502], 502],
			'an error of the app itself' => [['error' => 'Unauthorized Jira instance URL'], 401],
		];
	}

	/**
	 * @param array<string, string|int> $error
	 */
	#[DataProvider('provideErrors')]
	public function testGetNotificationsDoesNotAskToConnectAgainDuringAnOutage(array $error, int $status): void {
		$this->apiService->method('isUserConnected')->with('user1')->willReturn(true);
		$this->apiService->method('getNotifications')->willReturn($error);

		$response = $this->controller->getNotifications();

		$this->assertSame($status, $response->getStatus());
		$this->assertSame($error, $response->getData());
	}
}
