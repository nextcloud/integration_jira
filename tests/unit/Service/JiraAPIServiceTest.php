<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Jira\Tests;

use OC\Http\Client\ClientService;
use OCA\Jira\AppInfo\Application;
use OCA\Jira\Service\JiraAPIService;
use OCA\Jira\Service\NetworkService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class JiraAPIServiceTest extends TestCase {

	private IUserManager $userManager;
	private ICrypto $crypto;
	private IAppConfig&MockObject $appConfig;
	private IConfig $config;
	private INotificationManager $notificationManager;
	private NetworkService $networkService;
	private IClientService $clientService;

	private JiraAPIService $apiService;

	public function testDummy() {
		$app = new Application();
		$this->assertEquals('integration_jira', $app::APP_ID);
	}

	public function setUp(): void {
		parent::setUp();

		$this->setupDummies();
	}

	private function setupDummies(): void {
		$this->userManager = $this->createMock(IUserManager::class);
		$this->crypto = $this->createMock(ICrypto::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValue')->willReturnCallback(fn (string $key, string $default = ''): string => $default);
		$this->config = $this->createMock(IConfig::class);
		// a legacy read of a lazy key gets the default on the server
		$this->config->method('getAppValue')->willReturnCallback(fn ($app, $key, $default = '') => $default);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->networkService = $this->createMock(NetworkService::class);
		$this->clientService = $this->createMock(ClientService::class);

		$this->apiService = new JiraAPIService(
			$this->userManager,
			$this->appConfig,
			$this->config,
			$this->notificationManager,
			$this->networkService,
			$this->crypto,
			$this->clientService
		);
	}

	public function testSearch() {
		$this->networkService->method('oauthRequest')->willReturnCallback(function (
			string $userId, string $endPoint, array $params = [], string $method = 'GET',
		) {
			if (str_contains($endPoint, 'rest/api/3/search/jql')) {
				$this->assertSame('*all', $params['fields'] ?? null);
				return json_decode(file_get_contents('tests/data/search.json'), true);
			}
			return 'dummy';
		});

		$this->config->method('getUserValue')->willReturnCallback(function (
			$userId, $appName, $key, $default = '',
		) {
			if ($key === 'url') {
				return 'jira_url';
			}
			if ($key == 'resources') {
				return "[{\"id\":\"7dc26f20-c097-4ca6-8d41-d8617d9b258e\",\"url\":\"https:\\\/\\\/ncintegration.atlassian.net\",\"name\":\"ncintegration\",\"scopes\":[\"manage:jira-project\",\"manage:jira-configuration\",\"manage:jira-data-provider\",\"read:jira-work\",\"write:jira-work\",\"read:jira-user\"],\"avatarUrl\":\"https:\\\/\\\/site-admin-avatar-cdn.prod.public.atl-paas.net\\\/avatars\\\/240\\\/koala.png\"}]";
			}
			return '';
		});

		$expected = $this->apiService->search('admin', 'zop', 0, 5);
		$this->assertEquals(1, sizeof($expected));
		$this->assertEquals('FIRST-1', $expected[0]['key']);
	}

	/**
	 * @dataProvider provideProjectFilters
	 */
	public function testSelfHostedNotificationsAreFilteredByTheSavedProjectIds(
		string $savedProjects,
		bool $filterProjects,
		array $expectedKeys,
	): void {
		$this->crypto->method('decrypt')->willReturn('Basic dXNlcjpwYXNz');
		$this->storeLazyAppValues([]);
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => 'https://jira.example.com',
				'dashboard_jira_projects' => $savedProjects,
				default => $default,
			}
		);
		$this->networkService->method('basicRequest')->willReturn([
			'issues' => [
				[
					'key' => 'NC-1',
					'fields' => [
						'project' => ['id' => '10000', 'name' => 'Nextcloud'],
						'updated' => '2026-09-18T10:00:00.000+0000',
					],
				],
				[
					'key' => 'TALK-1',
					'fields' => [
						'project' => ['id' => '10001', 'name' => 'Talk'],
						'updated' => '2026-09-18T11:00:00.000+0000',
					],
				],
			],
		]);

		$notifications = $this->apiService->getNotifications('admin', null, null, $filterProjects);

		$this->assertSame($expectedKeys, array_column($notifications, 'key'));
	}

	public static function provideProjectFilters(): array {
		return [
			'one project' => ['["10000"]', true, ['NC-1']],
			'the other project' => ['["10001"]', true, ['TALK-1']],
			'both projects' => ['["10000","10001"]', true, ['TALK-1', 'NC-1']],
			'nothing saved' => ['[]', true, ['TALK-1', 'NC-1']],
			'the unfiltered widget' => ['["10000"]', false, ['TALK-1', 'NC-1']],
		];
	}

	/**
	 * @dataProvider provideProjectFilters
	 */
	public function testJiraCloudNotificationsAreFilteredByTheSavedProjectIds(
		string $savedProjects,
		bool $filterProjects,
		array $expectedKeys,
	): void {
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => '',
				'resources' => '[{"id":"cloud-id","url":"https://ncintegration.atlassian.net"}]',
				'dashboard_jira_projects' => $savedProjects,
				default => $default,
			}
		);
		$this->networkService->method('oauthRequest')->willReturn([
			'issues' => [
				[
					'key' => 'NC-1',
					'fields' => [
						'project' => ['id' => '10000', 'name' => 'Nextcloud'],
						'updated' => '2026-09-18T10:00:00.000+0000',
					],
				],
				[
					'key' => 'TALK-1',
					'fields' => [
						'project' => ['id' => '10001', 'name' => 'Talk'],
						'updated' => '2026-09-18T11:00:00.000+0000',
					],
				],
			],
		]);

		$notifications = $this->apiService->getNotifications('admin', null, null, $filterProjects);

		$this->assertSame($expectedKeys, array_column($notifications, 'key'));
	}

	private function stubUserConfig(string $token, string $basicAuthHeader): void {
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'token' => $token,
				'basic_auth_header' => $basicAuthHeader,
				default => $default,
			}
		);
	}

	public function testUserWithoutAnyJiraAccountIsNotConnected(): void {
		$this->stubUserConfig('', '');
		$this->assertFalse($this->apiService->isUserConnected('user1'));
	}

	public function testUserWithAJiraCloudTokenIsConnected(): void {
		$this->stubUserConfig('encrypted-token', '');
		$this->assertTrue($this->apiService->isUserConnected('user1'));
	}

	public function testUserWithSelfHostedJiraCredentialsIsConnected(): void {
		$this->stubUserConfig('', 'encrypted-basic-auth-header');
		$this->assertTrue($this->apiService->isUserConnected('user1'));
	}

	/**
	 * Answer like the server once the app values are stored lazy: a read without
	 * lazy: true only sees the non-lazy values, so it gets the default.
	 */
	private function storeLazyAppValues(array $values): void {
		$this->appConfig->method('getAppValueString')->willReturnCallback(
			fn (string $key, string $default = '', bool $lazy = false): string => $lazy ? ($values[$key] ?? $default) : $default
		);
	}

	/**
	 * @dataProvider provideSelfHostedRequests
	 */
	public function testSelfHostedRequestsAreRefusedForAnInstanceOtherThanTheForcedOne(string $method, array $arguments): void {
		$this->storeLazyAppValues(['forced_instance_url' => 'https://forced.example.com']);
		$this->crypto->method('decrypt')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => 'https://jira.example.com',
				default => $default,
			}
		);
		$this->networkService->expects($this->never())->method('basicRequest');

		$this->assertSame(['error' => 'Unauthorized Jira instance URL'], $this->apiService->$method(...$arguments));
	}

	/**
	 * @dataProvider provideSelfHostedRequests
	 */
	public function testSelfHostedRequestsGoToTheUsersInstanceWithoutAForcedOne(string $method, array $arguments): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => 'https://jira.example.com',
				default => $default,
			}
		);
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with('https://jira.example.com', 'dXNlcjpwYXNz')
			->willReturn(['error' => 'Bad credentials']);

		$this->assertSame(['error' => 'Bad credentials'], $this->apiService->$method(...$arguments));
	}

	/**
	 * A user connected with login and password (or an API token) to the given site.
	 */
	private function stubBasicAuthConnection(string $jiraUrl): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->with('encrypted')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => $jiraUrl,
				default => $default,
			}
		);
	}

	private const UPDATED_ISSUE = ['key' => 'NCT-1', 'fields' => ['updated' => '2026-10-22T08:00:00.000+0000']];

	/**
	 * Jira Cloud removed rest/api/2/search (CHANGE-2046) and answers 410 Gone there, so a Cloud
	 * site connected with an API token is searched like the OAuth connection does it.
	 *
	 * @dataProvider provideJiraCloudUrls
	 */
	public function testNotificationsOfAJiraCloudSiteConnectedWithAnApiTokenUseTheJqlSearch(string $url): void {
		$this->stubBasicAuthConnection($url);
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with($url, 'dXNlcjpwYXNz', 'rest/api/3/search/jql', ['jql' => 'assignee = currentUser() ORDER BY updated DESC', 'fields' => '*all'])
			->willReturn(['issues' => [self::UPDATED_ISSUE]]);

		$issues = $this->apiService->getNotifications('user1');

		$this->assertSame(['NCT-1'], array_column($issues, 'key'));
		$this->assertSame($url, $issues[0]['jiraUrl']);
	}

	/**
	 * @dataProvider provideSelfHostedUrls
	 */
	public function testNotificationsOfASelfHostedJiraKeepTheV2Search(string $url): void {
		$this->stubBasicAuthConnection($url);
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with($url, 'dXNlcjpwYXNz', 'rest/api/2/search', [])
			->willReturn(['issues' => [self::UPDATED_ISSUE]]);

		$this->assertSame(['NCT-1'], array_column($this->apiService->getNotifications('user1'), 'key'));
	}

	/**
	 * @dataProvider provideJiraCloudUrls
	 */
	public function testSearchOnAJiraCloudSiteConnectedWithAnApiTokenUsesTheJqlSearch(string $url): void {
		$this->stubBasicAuthConnection($url);
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with($url, 'dXNlcjpwYXNz', 'rest/api/3/search/jql', ['jql' => 'text ~ "live* test*"', 'limit' => 10, 'fields' => '*all'])
			->willReturn(['issues' => [self::UPDATED_ISSUE]]);

		$this->assertSame(['NCT-1'], array_column($this->apiService->search('user1', 'live test'), 'key'));
	}

	/**
	 * @dataProvider provideSelfHostedUrls
	 */
	public function testSearchOnASelfHostedJiraKeepsTheV2Search(string $url): void {
		$this->stubBasicAuthConnection($url);
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with($url, 'dXNlcjpwYXNz', 'rest/api/2/search', ['jql' => 'text ~ "live* test*"', 'limit' => 10])
			->willReturn(['issues' => [self::UPDATED_ISSUE]]);

		$this->assertSame(['NCT-1'], array_column($this->apiService->search('user1', 'live test'), 'key'));
	}

	/**
	 * Jira finds NCT-1 and NCT-3 by their text, and has the issues NCT-1, NCT-2 and MOVED-7, which was OLD-7 before.
	 *
	 * @param list<string> $asked the endpoints of the requests
	 */
	private function answerOfJira(string $endPoint, array &$asked): array {
		$asked[] = $endPoint;
		$issue = static fn (string $key): array => ['key' => $key, 'fields' => ['summary' => 'Summary of ' . $key]];
		return match (basename($endPoint)) {
			'search', 'jql' => ['issues' => [$issue('NCT-1'), $issue('NCT-3')]],
			'NCT-1', 'NCT-2', 'NCT-3' => $issue(basename($endPoint)),
			'OLD-7' => $issue('MOVED-7'),
			'DOWN-1' => ['error' => 'Internal Server Error', 'status' => 500],
			default => ['error' => 'Issue does not exist', 'status' => 404],
		};
	}

	public static function provideSearchTerms(): array {
		return [
			'key' => ['NCT-2', 'NCT-2', ['NCT-2', 'NCT-1', 'NCT-3']],
			'key in lower case, with spaces' => [' nct-2 ', 'NCT-2', ['NCT-2', 'NCT-1', 'NCT-3']],
			'key of an issue that the text search finds too' => ['NCT-3', 'NCT-3', ['NCT-3', 'NCT-1']],
			'old key of a moved issue' => ['OLD-7', 'OLD-7', ['MOVED-7', 'NCT-1', 'NCT-3']],
			'looks like a key' => ['UTF-8', 'UTF-8', ['NCT-1', 'NCT-3']],
			'the request for the issue fails' => ['DOWN-1', 'DOWN-1', ['NCT-1', 'NCT-3']],
			'key with digits and an underscore' => ['A1_B-20', 'A1_B-20', ['NCT-1', 'NCT-3']],
			'key and more text' => ['NCT-2 test', null, ['NCT-1', 'NCT-3']],
			'path' => ['../NCT-2', null, ['NCT-1', 'NCT-3']],
			'project only' => ['NCT-', null, ['NCT-1', 'NCT-3']],
			'number first' => ['2-2', null, ['NCT-1', 'NCT-3']],
			'word' => ['test', null, ['NCT-1', 'NCT-3']],
		];
	}

	/**
	 * @dataProvider provideSearchTerms
	 */
	public function testSearchFindsAnIssueByItsKey(string $term, ?string $askedKey, array $expectedKeys): void {
		foreach (['https://jira.example.com' => 'rest/api/2/search', 'https://site.atlassian.net' => 'rest/api/3/search/jql'] as $url => $searchEndPoint) {
			$this->setupDummies();
			$this->stubBasicAuthConnection($url);
			$asked = [];
			$this->networkService->method('basicRequest')->willReturnCallback(
				function (string $requestUrl, string $authHeader, string $endPoint) use ($url, &$asked): array {
					$this->assertSame([$url, 'dXNlcjpwYXNz'], [$requestUrl, $authHeader]);
					return $this->answerOfJira($endPoint, $asked);
				}
			);

			$issues = $this->apiService->search('user1', $term);

			$this->assertSame($expectedKeys, array_column($issues, 'key'));
			$this->assertSame([$url], array_values(array_unique(array_column($issues, 'jiraUrl'))));
			$this->assertSame($askedKey === null ? [$searchEndPoint] : [$searchEndPoint, 'rest/api/2/issue/' . $askedKey], $asked);
		}
	}

	public function testSearchFindsAnIssueByItsKeyOnEveryConnectedSite(): void {
		$this->config->method('getUserValue')->willReturnCallback(static fn ($userId, $appName, $key, $default = '') => $key === 'resources'
			? '[{"id": "cloud-a", "url": "https://a.atlassian.net"}, {"id": "cloud-b", "url": "https://b.atlassian.net"}]'
			: $default);
		$asked = [];
		$this->networkService->method('oauthRequest')->willReturnCallback(
			function (string $userId, string $endPoint) use (&$asked): array {
				$result = $this->answerOfJira($endPoint, $asked);
				// only the second site has the issue
				return str_ends_with($endPoint, 'cloud-a/rest/api/2/issue/NCT-2') ? ['error' => 'Issue does not exist', 'status' => 404] : $result;
			}
		);

		$issues = $this->apiService->search('user1', 'NCT-2');

		$this->assertSame(
			[['https://b.atlassian.net', 'NCT-2'], ['https://a.atlassian.net', 'NCT-1'], ['https://a.atlassian.net', 'NCT-3'], ['https://b.atlassian.net', 'NCT-1'], ['https://b.atlassian.net', 'NCT-3']],
			array_map(static fn (array $issue): array => [$issue['jiraUrl'], $issue['key']], $issues),
		);
		$this->assertSame([
			'ex/jira/cloud-a/rest/api/3/search/jql', 'ex/jira/cloud-a/rest/api/2/issue/NCT-2',
			'ex/jira/cloud-b/rest/api/3/search/jql', 'ex/jira/cloud-b/rest/api/2/issue/NCT-2',
		], $asked);
		// the next page goes on after the first one
		$this->assertSame(['NCT-3', 'NCT-1'], array_column($this->apiService->search('user1', 'NCT-2', 2, 2), 'key'));
	}

	/**
	 * A service whose HTTP client records the URL and the headers of every GET.
	 *
	 * @param list<array{string, array}> $requests
	 */
	private function serviceRecordingRequests(array &$requests): JiraAPIService {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn('image data');
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options) use (&$requests, $response) {
			$requests[] = [$url, $options['headers'] ?? []];
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		return new JiraAPIService(
			$this->userManager,
			$this->appConfig,
			$this->config,
			$this->notificationManager,
			$this->networkService,
			$this->crypto,
			$clientService,
		);
	}

	/**
	 * Jira Cloud serves most avatars from secure.gravatar.com or Atlassian's avatar CDN, which
	 * need no credentials and must not get the user's API token. A self-hosted Jira can be
	 * reached under an address other than the base URL it builds its avatar links with, and
	 * both of its hosts get the credentials.
	 *
	 * @dataProvider provideAvatarsForABasicAuthConnection
	 */
	public function testAvatarsGetTheBasicAuthCredentialsOnlyFromTheJiraSite(string $jiraUrl, ?string $baseUrl, string $avatarUrl, bool $withCredentials): void {
		$this->stubAvatarOfABasicAuthConnection($jiraUrl, '', $baseUrl === null ? ['error' => 'Client error: 404'] : ['baseUrl' => $baseUrl], $avatarUrl);
		$requests = [];

		$avatar = $this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame('image data', $avatar);
		$this->assertCount(1, $requests);
		$this->assertSame($avatarUrl, $requests[0][0]);
		$this->assertSame($withCredentials ? 'Basic dXNlcjpwYXNz' : null, $requests[0][1]['Authorization'] ?? null);
	}

	public function testTheBaseUrlIsNotAskedForAnAvatarOnTheConnectedHost(): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', '', ['baseUrl' => 'https://jira.example.com'], 'http://10.0.0.5:8080/secure/useravatar?avatarId=1');
		$requests = [];

		$this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame(['rest/api/2/user'], $this->askedEndpoints);
		$this->assertSame('Basic dXNlcjpwYXNz', $requests[0][1]['Authorization'] ?? null);
		$this->assertSame([], $this->storedUserValues);
	}

	/**
	 * An avatar on another host than Jira's gets no credentials; if that host then refuses it,
	 * the user gets no avatar rather than a server error.
	 */
	public function testAnAvatarItsHostRefusesIsNoAvatar(): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', '', ['error' => 'Unexpected answer from Jira'], 'https://jira.example.com/secure/useravatar?avatarId=1');
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \Exception('Client error: `GET https://jira.example.com/secure/useravatar?avatarId=1` resulted in a `401 Unauthorized` response'));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$service = new JiraAPIService($this->userManager, $this->appConfig, $this->config, $this->notificationManager, $this->networkService, $this->crypto, $clientService);

		$this->assertNull($service->getJiraAvatar('user1', '712020:abc', ''));
	}

	public function testAnAvatarUrlWithoutAHostGetsNoCredentialsAndAsksNothing(): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', '', ['baseUrl' => 'https://jira.example.com'], '/secure/useravatar?avatarId=1');
		$requests = [];

		$this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame(['rest/api/2/user'], $this->askedEndpoints);
		$this->assertNull($requests[0][1]['Authorization'] ?? null);
	}

	public function testTheBaseUrlJiraAnswersIsKept(): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', '', ['baseUrl' => 'https://jira.example.com', 'deploymentType' => 'Server'], 'https://jira.example.com/secure/useravatar?avatarId=1');
		$requests = [];

		$this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame(['rest/api/2/user', 'rest/api/2/serverInfo'], $this->askedEndpoints);
		$this->assertSame('Basic dXNlcjpwYXNz', $requests[0][1]['Authorization'] ?? null);
		$this->assertSame(['base_url' => 'https://jira.example.com'], $this->storedUserValues);
	}

	/**
	 * An error or an answer without a non-empty base URL string gives no other host the
	 * credentials and is not kept, so Jira is asked again for the next avatar on another host.
	 *
	 * @dataProvider provideUnusableServerInfoAnswers
	 */
	public function testAnUnusableServerInfoAnswerGivesNoOtherHostTheCredentials(array $serverInfo): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', '', $serverInfo, 'https://jira.example.com/secure/useravatar?avatarId=1');
		$requests = [];

		$avatar = $this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame('image data', $avatar);
		$this->assertSame(['rest/api/2/user', 'rest/api/2/serverInfo'], $this->askedEndpoints);
		$this->assertNull($requests[0][1]['Authorization'] ?? null);
		$this->assertSame([], $this->storedUserValues);
	}

	public static function provideUnusableServerInfoAnswers(): array {
		return [
			'an error' => [['error' => 'Unexpected answer from Jira']],
			'no base URL' => [['version' => '10.3.0']],
			'an empty base URL' => [['baseUrl' => '']],
			'a base URL that is a list' => [['baseUrl' => ['https://jira.example.com']]],
			'a base URL that is a number' => [['baseUrl' => 8080]],
		];
	}

	/** @var list<string> the endpoints the stubbed Jira was asked */
	private array $askedEndpoints = [];

	/** @var array<string, string> the user values stored */
	private array $storedUserValues = [];

	/**
	 * A user connected with login and password (or API token) to $jiraUrl, whose Jira answers
	 * serverInfo with $serverInfo and the account with an avatar at $avatarUrl; $storedBaseUrl
	 * is a base URL kept from before.
	 */
	private function stubAvatarOfABasicAuthConnection(string $jiraUrl, string $storedBaseUrl, array $serverInfo, string $avatarUrl): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->with('encrypted')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => $jiraUrl,
				'base_url' => $this->storedUserValues['base_url'] ?? $storedBaseUrl,
				default => $default,
			}
		);
		$this->config->method('setUserValue')->willReturnCallback(
			function ($userId, $appName, $key, $value): void {
				$this->storedUserValues[$key] = $value;
			}
		);
		$this->networkService->method('basicRequest')->willReturnCallback(
			function (string $url, string $authHeader, string $endPoint, array $params = []) use ($jiraUrl, $serverInfo, $avatarUrl): array {
				$this->assertSame([$jiraUrl, 'dXNlcjpwYXNz'], [$url, $authHeader]);
				$this->askedEndpoints[] = $endPoint;
				return match ($endPoint) {
					'rest/api/2/user' => ['avatarUrls' => ['48x48' => $avatarUrl]],
					'rest/api/2/serverInfo' => $serverInfo,
				};
			}
		);
	}

	/**
	 * A connection through Atlassian's API gateway that has no base URL kept gets its site's link
	 * previews once an avatar on another host made the app ask Jira for the base URL.
	 */
	public function testTheBaseUrlAnAvatarAskedForNamesTheSiteOfTheLinkPreviews(): void {
		$this->stubAvatarOfABasicAuthConnection('https://api.atlassian.com/ex/jira/cloud-a', '', ['baseUrl' => 'https://site-a.atlassian.net'], 'https://secure.gravatar.com/avatar/abc');
		$requests = [];
		$service = $this->serviceRecordingRequests($requests);

		$this->assertFalse($service->isConnectedToSite('user1', 'site-a.atlassian.net'));
		$service->getJiraAvatar('user1', '712020:abc', '');
		$this->assertTrue($service->isConnectedToSite('user1', 'site-a.atlassian.net'));
		$this->assertSame(['rest/api/2/user', 'rest/api/2/serverInfo'], $this->askedEndpoints);
		$this->assertArrayNotHasKey('Authorization', $requests[0][1]);
	}

	public function testAKeptBaseUrlIsNotAskedAgain(): void {
		$this->stubAvatarOfABasicAuthConnection('http://10.0.0.5:8080', 'https://jira.example.com', ['baseUrl' => 'https://other.example.com'], 'https://jira.example.com/secure/useravatar?avatarId=1');
		$requests = [];

		$this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertSame(['rest/api/2/user'], $this->askedEndpoints);
		$this->assertSame('Basic dXNlcjpwYXNz', $requests[0][1]['Authorization'] ?? null);
		$this->assertSame([], $this->storedUserValues);
	}

	public static function provideAvatarsForABasicAuthConnection(): array {
		return [
			'Jira Cloud, gravatar' => ['https://example.atlassian.net', 'https://example.atlassian.net', 'https://secure.gravatar.com/avatar/4c09?d=x', false],
			'Jira Cloud, Atlassian avatar CDN' => ['https://example.atlassian.net', 'https://example.atlassian.net', 'https://avatar-management--avatars.us-west-2.prod.public.atl-paas.net/initials/ZW-1.png', false],
			'self-hosted, avatar on the site' => ['https://jira.example.com', 'https://jira.example.com', 'https://jira.example.com/secure/useravatar?avatarId=10122', true],
			'self-hosted, same host in other case' => ['https://jira.example.com', 'https://jira.example.com', 'https://JIRA.example.com./secure/useravatar?avatarId=10122', true],
			'self-hosted, avatar elsewhere' => ['https://jira.example.com', 'https://jira.example.com', 'https://www.gravatar.com/avatar/4c09', false],
			'self-hosted, host that only starts like the site' => ['https://jira.example.com', 'https://jira.example.com', 'https://jira.example.com.example.org/avatar.png', false],
			'self-hosted, host that only ends like the site' => ['https://jira.example.com', 'https://jira.example.com', 'https://xjira.example.com/avatar.png', false],
			'self-hosted, site stored in other case' => ['https://JIRA.Example.com./', 'https://JIRA.Example.com./', 'https://jira.example.com/secure/useravatar?avatarId=10122', true],
			'self-hosted reached under an internal address, avatar on its base URL' => ['http://10.0.0.5:8080', 'https://jira.example.com/', 'https://jira.example.com/secure/useravatar?avatarId=10122', true],
			'self-hosted reached under an internal address, avatar on that address' => ['http://10.0.0.5:8080', 'https://jira.example.com/', 'http://10.0.0.5:8080/secure/useravatar?avatarId=10122', true],
			'self-hosted reached under an internal address, base URL in other case' => ['http://10.0.0.5:8080', 'https://JIRA.Example.com./', 'https://jira.example.com/secure/useravatar?avatarId=10122', true],
			'self-hosted reached under an internal address, avatar elsewhere' => ['http://10.0.0.5:8080', 'https://jira.example.com/', 'https://www.gravatar.com/avatar/4c09', false],
			'self-hosted without a base URL, avatar on another name' => ['http://10.0.0.5:8080', null, 'https://jira.example.com/secure/useravatar?avatarId=10122', false],
		];
	}

	/**
	 * @dataProvider provideAvatarsForAnOAuthConnection
	 */
	public function testAvatarsGetTheOAuthTokenOnlyFromAtlassiansApi(string $avatarUrl, bool $withToken): void {
		$this->crypto->method('decrypt')->willReturnCallback(fn (string $value): string => 'decrypted-' . $value);
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'token' => 'token',
				'refresh_token' => 'refresh',
				'resources' => '[{"id":"cloud-1","url":"https://example.atlassian.net"}]',
				default => $default,
			}
		);
		$this->networkService->method('oauthRequest')
			->with('user1', 'ex/jira/cloud-1/rest/api/2/user', ['accountId' => '712020:abc'])
			->willReturn(['avatarUrls' => ['48x48' => $avatarUrl]]);
		$requests = [];

		$this->serviceRecordingRequests($requests)->getJiraAvatar('user1', '712020:abc', '');

		$this->assertCount(1, $requests);
		$this->assertSame($withToken ? 'Bearer decrypted-token' : null, $requests[0][1]['Authorization'] ?? null);
	}

	public static function provideAvatarsForAnOAuthConnection(): array {
		return [
			'gravatar' => ['https://secure.gravatar.com/avatar/4c09?d=x', false],
			'the Jira Cloud site' => ['https://example.atlassian.net/secure/useravatar?avatarId=1', false],
			'Atlassian avatar CDN' => ['https://avatar-cdn.atlassian.com/a3ba/128', false],
			'host that only ends like the API' => ['https://xapi.atlassian.com/avatar/1', false],
			'Atlassian API' => ['https://api.atlassian.com/ex/jira/cloud-1/avatar/1', true],
		];
	}

	/**
	 * Runs the open tickets job for one user whose search returns these issues.
	 *
	 * @param array<string, string> $written receives the user values the job stored
	 * @return list<array> the parameters of every notification sent
	 */
	private function runOpenTicketsJob(array $userValues, array $issues, array &$written = []): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->userManager->method('callForAllUsers')->willReturnCallback(function (\Closure $callback) use ($user): void {
			$callback($user);
		});
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => $userValues[$key] ?? $default
		);
		$this->config->method('setUserValue')->willReturnCallback(
			function ($userId, $appName, $key, $value) use (&$written): void {
				$written[$key] = $value;
			}
		);
		// like Jira Cloud: only the JQL search is left, the v2 one answers 410 Gone
		$this->networkService->method('basicRequest')->willReturnCallback(
			fn (string $url, string $authHeader, string $endPoint) => $endPoint === 'rest/api/3/search/jql'
				? ['issues' => $issues]
				: ['error' => 'Client error: `GET ' . $url . '/' . $endPoint . '` resulted in a `410 Gone` response']
		);
		$sent = [];
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject'] as $setter) {
			$notification->method($setter)->willReturnSelf();
		}
		$notification->method('setSubject')->willReturnCallback(function (string $subject, array $params) use (&$sent, $notification) {
			$sent[] = [$subject, $params];
			return $notification;
		});
		$this->notificationManager->method('createNotification')->willReturn($notification);

		$this->apiService->checkOpenTickets();
		return $sent;
	}

	private static function issueAssignedTo(string $key, string $accountId, string $statusCategory): array {
		return ['key' => $key, 'fields' => [
			'updated' => '2026-10-22T08:00:00.000+0000',
			'assignee' => ['accountId' => $accountId],
			'status' => ['statusCategory' => ['key' => $statusCategory]],
		]];
	}

	/**
	 * Jira Cloud's assignees carry an account id and no key, so the job counts a user's open
	 * issues only with the account id stored when the site was connected.
	 */
	public function testTheOpenTicketsJobNotifiesAJiraCloudUserConnectedWithAnApiToken(): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->willReturn('dXNlcjpwYXNz');
		$written = [];
		$sent = $this->runOpenTicketsJob(
			['notification_enabled' => '1', 'basic_auth_header' => 'encrypted', 'url' => 'https://example.atlassian.net', 'user_account_id' => '712020:me'],
			[
				self::issueAssignedTo('NCT-1', '712020:me', 'new'),
				self::issueAssignedTo('NCT-2', '712020:me', 'indeterminate'),
				self::issueAssignedTo('NCT-3', '712020:me', 'done'),
				self::issueAssignedTo('NCT-4', '712020:someone-else', 'new'),
			],
			$written,
		);

		$this->assertSame([['new_open_tickets', ['nbOpen' => 2, 'link' => 'https://example.atlassian.net']]], $sent);
		$this->assertSame(['last_open_check' => '2026-10-22T08:00:00.000+0000'], $written);
	}

	/**
	 * A connection made before the account id was stored gets no notification until the
	 * user connects again.
	 */
	public function testTheOpenTicketsJobSkipsAConnectionWithoutAnyAccountIdentifier(): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->willReturn('dXNlcjpwYXNz');
		$written = [];
		$sent = $this->runOpenTicketsJob(
			['notification_enabled' => '1', 'basic_auth_header' => 'encrypted', 'url' => 'https://example.atlassian.net', 'user_key' => ''],
			[self::issueAssignedTo('NCT-1', '712020:me', 'new')],
			$written,
		);

		$this->assertSame([], $sent);
		// skipped before anything is counted, so the issue is still new for the next run after reconnecting
		$this->assertSame([], $written);
	}

	public static function provideJiraCloudUrls(): array {
		return [
			'site' => ['https://example.atlassian.net'],
			'trailing slash' => ['https://example.atlassian.net/'],
			'upper case' => ['https://Example.Atlassian.NET'],
			'trailing dot' => ['https://example.atlassian.net./'],
		];
	}

	public static function provideSelfHostedUrls(): array {
		return [
			'own domain' => ['https://jira.example.com'],
			'atlassian.net inside the host' => ['https://example.atlassian.net.example.com'],
			'atlassian.net in the path' => ['https://jira.example.com/example.atlassian.net'],
			'a domain ending in atlassian.net' => ['https://jira.notatlassian.net'],
		];
	}

	private const TWO_SITES = '[{"id":"cloud-a","url":"https://site-a.atlassian.net","name":"site-a"},'
		. '{"id":"cloud-b","url":"https://site-b.atlassian.net","name":"site-b"}]';

	/**
	 * A user connected with OAuth to the given sites (the resources Atlassian answered).
	 */
	private function stubOAuthConnection(string $token, string $resources): void {
		$this->storeLazyAppValues([]);
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'token' => $token,
				'resources' => $resources,
				default => $default,
			}
		);
	}

	/**
	 * @dataProvider provideHostsOfTwoOAuthSites
	 */
	public function testAUserIsConnectedOnlyToTheSitesItAuthorisedWithOAuth(string $host, bool $connected): void {
		$this->stubOAuthConnection('encrypted-token', self::TWO_SITES);

		$this->assertSame($connected, $this->apiService->isConnectedToSite('user1', $host));
	}

	public static function provideHostsOfTwoOAuthSites(): array {
		return [
			'the first site' => ['site-a.atlassian.net', true],
			'the second site' => ['site-b.atlassian.net', true],
			'upper case' => ['Site-B.Atlassian.NET', true],
			'another site' => ['site-c.atlassian.net', false],
			'a site host inside another host' => ['site-a.atlassian.net.example.com', false],
			'a host ending in a site host' => ['xsite-a.atlassian.net', false],
			'the end of a site host' => ['a.atlassian.net', false],
			'a subdomain of a site host' => ['x.site-a.atlassian.net', false],
		];
	}

	public function testAUserWhoseOAuthTokenIsGoneIsConnectedToNoSite(): void {
		$this->stubOAuthConnection('', self::TWO_SITES);

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	public function testSitesWithoutAnIdOrAUrlAreSkipped(): void {
		$this->stubOAuthConnection('encrypted-token', '[{"id":"cloud-a"},{"url":"https://site-b.atlassian.net"},'
			. '{"id":7,"url":"https://site-c.atlassian.net"},{"id":"cloud-d","url":["https://site-d.atlassian.net"]}]');
		$this->networkService->expects($this->never())->method('oauthRequest');

		foreach (['site-a', 'site-b', 'site-c', 'site-d'] as $site) {
			$this->assertFalse($this->apiService->isConnectedToSite('user1', $site . '.atlassian.net'), $site);
			$this->assertNull($this->apiService->getIssueInfo('user1', 'NC-1', $site . '.atlassian.net'), $site);
		}
	}

	/**
	 * @dataProvider provideHostsOfAnApiTokenSite
	 */
	public function testAUserConnectedWithAnApiTokenIsConnectedOnlyToItsSite(string $host, bool $connected): void {
		$this->stubBasicAuthConnection('https://site-a.atlassian.net/');

		$this->assertSame($connected, $this->apiService->isConnectedToSite('user1', $host));
	}

	public static function provideHostsOfAnApiTokenSite(): array {
		return [
			'its site' => ['site-a.atlassian.net', true],
			'upper case' => ['SITE-A.atlassian.net', true],
			'another site' => ['site-b.atlassian.net', false],
			'a host ending in its site host' => ['xsite-a.atlassian.net', false],
			'its site host inside another host' => ['site-a.atlassian.net.atlassian.net', false],
			'a subdomain of its site host' => ['x.site-a.atlassian.net', false],
			'the end of its site host' => ['a.atlassian.net', false],
		];
	}

	/**
	 * @dataProvider provideConnectedUrlsOfASite
	 */
	public function testTheConnectedUrlIsComparedByItsHost(string $jiraUrl): void {
		$this->stubBasicAuthConnection($jiraUrl);

		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	public static function provideConnectedUrlsOfASite(): array {
		return [
			'upper case' => ['https://SITE-A.Atlassian.NET'],
			'a trailing dot' => ['https://site-a.atlassian.net./'],
			'a path' => ['https://site-a.atlassian.net/jira'],
		];
	}

	/**
	 * A renamed site, for example: connected under its old name, Jira's base URL has the new one.
	 */
	public function testAnApiTokenIsConnectedToTheConnectedHostAndToTheBaseUrlHost(): void {
		$this->stubApiTokenConnection('https://old-name.atlassian.net', 'https://new-name.atlassian.net');

		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'old-name.atlassian.net'));
		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'new-name.atlassian.net'));
	}

	public function testAConnectedHostThatOnlyStartsWithASiteHostIsNotThatSite(): void {
		$this->stubBasicAuthConnection('https://site-a.atlassian.net.example.com');

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	public function testAnAuthorisedSiteIsComparedByTheHostOfItsUrl(): void {
		$this->stubOAuthConnection('encrypted-token', '[{"id":"cloud-a","url":"https://Site-A.Atlassian.NET./","name":"Site A"}]');

		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	/**
	 * Gateway URLs of different sites share their host, so the forced instance is compared as a URL.
	 */
	private function stubGatewayConnectionWithAForcedOne(string $cloudId, string $baseUrl): void {
		$this->storeLazyAppValues(['forced_instance_url' => 'https://api.atlassian.com/ex/jira/cloud-a']);
		$this->crypto->method('decrypt')->with('encrypted')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => 'https://api.atlassian.com/ex/jira/' . $cloudId,
				'base_url' => $baseUrl,
				default => $default,
			}
		);
	}

	public function testTheForcedInstanceGetsItsIssues(): void {
		$this->stubGatewayConnectionWithAForcedOne('cloud-a', 'https://site-a.atlassian.net');
		$issue = ['key' => 'NC-1', 'fields' => ['summary' => 'An issue']];
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with('https://api.atlassian.com/ex/jira/cloud-a', 'dXNlcjpwYXNz', 'rest/api/3/issue/NC-1')
			->willReturn($issue);

		$this->assertSame($issue, $this->apiService->getIssueInfo('user1', 'NC-1', 'site-a.atlassian.net'));
	}

	public function testAnotherGatewaySiteThanTheForcedOneIsRefused(): void {
		$this->stubGatewayConnectionWithAForcedOne('cloud-b', 'https://site-b.atlassian.net');
		$this->networkService->expects($this->never())->method('basicRequest');

		$this->assertSame(['error' => 'Unauthorized Jira instance URL'], $this->apiService->getIssueInfo('user1', 'NC-1', 'site-b.atlassian.net'));
	}

	public function testAnApiTokenWithoutAUrlIsConnectedToNoSite(): void {
		$this->stubBasicAuthConnection('');

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	/**
	 * @dataProvider provideHostsOfAGatewayConnection
	 */
	public function testAnApiTokenIsConnectedToTheHostOfTheKeptBaseUrl(string $baseUrl, string $host, bool $connected): void {
		$this->stubApiTokenConnection('https://api.atlassian.com/ex/jira/cloud-a', $baseUrl);

		$this->assertSame($connected, $this->apiService->isConnectedToSite('user1', $host));
	}

	public static function provideHostsOfAGatewayConnection(): array {
		return [
			'the site of the base URL' => ['https://site-a.atlassian.net', 'site-a.atlassian.net', true],
			'a base URL in upper case' => ['https://Site-A.Atlassian.NET/', 'site-a.atlassian.net', true],
			'a base URL with a trailing dot' => ['https://site-a.atlassian.net./', 'site-a.atlassian.net', true],
			'another site' => ['https://site-a.atlassian.net', 'site-b.atlassian.net', false],
			'a host ending in the site host' => ['https://site-a.atlassian.net', 'xsite-a.atlassian.net', false],
			'the site host inside another host' => ['https://site-a.atlassian.net', 'site-a.atlassian.net.atlassian.net', false],
			'a subdomain of the site host' => ['https://site-a.atlassian.net', 'x.site-a.atlassian.net', false],
			'the end of the site host' => ['https://site-a.atlassian.net', 'a.atlassian.net', false],
			'no base URL kept' => ['', 'site-a.atlassian.net', false],
			'no host and no base URL kept' => ['', '', false],
		];
	}

	/**
	 * Resources are whatever the user's settings hold, and the link preview asks for every Jira link.
	 *
	 * @dataProvider provideResourcesThatAreNoArray
	 */
	public function testResourcesThatAreNoArrayAreNoSite(string $resources): void {
		$this->stubOAuthConnection('encrypted-token', $resources);

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	public static function provideResourcesThatAreNoArray(): array {
		return [
			'a number' => ['5'],
			'true' => ['true'],
			'a string' => ['"https://site-a.atlassian.net"'],
			'no JSON' => ['site-a'],
		];
	}

	public function testAUserWithoutAJiraAccountIsConnectedToNoSite(): void {
		$this->stubUserConfig('', '');

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
	}

	/**
	 * @dataProvider provideHostsOfTwoOAuthSitesWithTheirCloudIds
	 */
	public function testAnIssueIsAskedOnlyFromTheOAuthSiteOfItsLink(string $host, string $cloudId): void {
		$this->stubOAuthConnection('encrypted-token', self::TWO_SITES);
		$issue = ['key' => 'NC2T-1', 'fields' => ['summary' => 'An issue']];
		$this->networkService->expects($this->once())
			->method('oauthRequest')
			->with('user1', 'ex/jira/' . $cloudId . '/rest/api/3/issue/NC2T-1')
			->willReturn($issue);

		$this->assertSame($issue, $this->apiService->getIssueInfo('user1', 'NC2T-1', $host));
	}

	public static function provideHostsOfTwoOAuthSitesWithTheirCloudIds(): array {
		return [
			'the first site' => ['site-a.atlassian.net', 'cloud-a'],
			'the second site' => ['site-b.atlassian.net', 'cloud-b'],
		];
	}

	public function testAnIssueOfAnotherSiteIsNotAskedWithOAuth(): void {
		$this->stubOAuthConnection('encrypted-token', self::TWO_SITES);
		$this->networkService->expects($this->never())->method('oauthRequest');

		$this->assertNull($this->apiService->getIssueInfo('user1', 'NC-1', 'site-c.atlassian.net'));
	}

	public function testAnIssueIsAskedFromTheSiteOfAnApiToken(): void {
		$this->stubBasicAuthConnection('https://site-a.atlassian.net');
		$issue = ['key' => 'NC2T-1', 'fields' => ['summary' => 'An issue']];
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with('https://site-a.atlassian.net', 'dXNlcjpwYXNz', 'rest/api/3/issue/NC2T-1')
			->willReturn($issue);

		$this->assertSame($issue, $this->apiService->getIssueInfo('user1', 'NC2T-1', 'site-a.atlassian.net'));
	}

	public function testAnIssueOfAnotherSiteIsNotAskedWithAnApiToken(): void {
		$this->stubApiTokenConnection('https://site-a.atlassian.net', 'https://site-a.atlassian.net');
		$this->networkService->expects($this->never())->method('basicRequest');

		$this->assertNull($this->apiService->getIssueInfo('user1', 'NC-1', 'site-b.atlassian.net'));
	}

	/**
	 * The link preview asks for every Jira link in every app whether the user is connected to its
	 * site, so the answer comes from the stored values alone: no request, no decryption.
	 *
	 * @dataProvider provideForcedInstances
	 */
	public function testTheSiteCheckOfAnApiTokenAsksNothing(string $forcedInstanceUrl): void {
		$this->storeLazyAppValues(['forced_instance_url' => $forcedInstanceUrl]);
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => 'https://api.atlassian.com/ex/jira/cloud-a',
				default => $default,
			}
		);
		$this->crypto->expects($this->never())->method('decrypt');
		$this->networkService->expects($this->never())->method('basicRequest');

		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'api.atlassian.com'));
	}

	public static function provideForcedInstances(): array {
		return [
			'no forced instance' => [''],
			'another forced instance' => ['https://forced.example.com'],
		];
	}

	/**
	 * A user connected with an API token to the given URL, with the base URL Jira gave and an OAuth
	 * token as stored.
	 */
	private function stubApiTokenConnection(string $jiraUrl, string $baseUrl = '', string $token = ''): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->with('encrypted')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => 'encrypted',
				'url' => $jiraUrl,
				'base_url' => $baseUrl,
				'token' => $token,
				'resources' => self::TWO_SITES,
				default => $default,
			}
		);
	}

	/**
	 * Atlassian's API gateway, which scoped API tokens need, serves a Jira Cloud site under
	 * api.atlassian.com, while its issue links name the site.
	 */
	public function testAnApiTokenThroughTheGatewayIsConnectedToTheSiteOfTheKeptBaseUrl(): void {
		$this->stubApiTokenConnection('https://api.atlassian.com/ex/jira/cloud-a', 'https://site-a.atlassian.net');
		$issue = ['key' => 'NC-1', 'fields' => ['summary' => 'An issue']];
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with('https://api.atlassian.com/ex/jira/cloud-a', 'dXNlcjpwYXNz', 'rest/api/3/issue/NC-1')
			->willReturn($issue);

		$this->assertTrue($this->apiService->isConnectedToSite('user1', 'site-a.atlassian.net'));
		$this->assertFalse($this->apiService->isConnectedToSite('user1', 'site-b.atlassian.net'));
		$this->assertSame($issue, $this->apiService->getIssueInfo('user1', 'NC-1', 'site-a.atlassian.net'));
	}

	public function testAnApiTokenWinsOverAStoredOAuthToken(): void {
		$this->stubApiTokenConnection('https://site-a.atlassian.net', token: 'encrypted-token');
		$issue = ['key' => 'NC-1', 'fields' => ['summary' => 'An issue']];
		$this->networkService->expects($this->never())->method('oauthRequest');
		$this->networkService->expects($this->once())
			->method('basicRequest')
			->with('https://site-a.atlassian.net', 'dXNlcjpwYXNz', 'rest/api/3/issue/NC-1')
			->willReturn($issue);

		$this->assertSame($issue, $this->apiService->getIssueInfo('user1', 'NC-1', 'site-a.atlassian.net'));
	}

	/**
	 * @dataProvider provideAnswersThatAreNoIssue
	 */
	public function testAnAnswerThatIsNoIssueIsPassedOnOnlyAsAnError(array $answer, ?array $expected): void {
		$this->stubOAuthConnection('encrypted-token', self::TWO_SITES);
		$this->networkService->method('oauthRequest')->willReturn($answer);

		$this->assertSame($expected, $this->apiService->getIssueInfo('user1', 'NC-1', 'site-a.atlassian.net'));
	}

	public static function provideAnswersThatAreNoIssue(): array {
		return [
			'an error' => [['error' => 'Bad credentials'], ['error' => 'Bad credentials']],
			'no fields' => [['key' => 'NC-1'], null],
		];
	}

	public static function provideSelfHostedRequests(): array {
		return [
			'notifications' => ['getNotifications', ['user1']],
			'projects' => ['getProjects', ['user1']],
			'search' => ['search', ['user1', 'crash']],
			'issue info' => ['getIssueInfo', ['user1', 'NC-1', 'jira.example.com']],
			'account info' => ['getAccountInfo', ['user1', '', 'jdoe']],
		];
	}

	/**
	 * A user connected with OAuth to one site, or with an API token to a Jira Cloud site, with the given saved
	 * project filter of the dashboard widget.
	 */
	private function stubConnection(string $connection, string $savedProjects = '[]'): void {
		$this->storeLazyAppValues([]);
		$this->crypto->method('decrypt')->willReturn('dXNlcjpwYXNz');
		$this->config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'basic_auth_header' => $connection === 'API token' ? 'encrypted' : '',
				'url' => 'https://example.atlassian.net',
				'token' => $connection === 'OAuth' ? 'encrypted-token' : '',
				'resources' => '[{"id":"cloud-a","url":"https://example.atlassian.net","name":"example"}]',
				'dashboard_jira_projects' => $savedProjects,
				default => $default,
			}
		);
	}

	/**
	 * Answer every request of the given connection with the callback, which gets the request's parameters.
	 *
	 * @param callable(array): array $answer
	 */
	private function answerRequests(string $connection, callable $answer): void {
		if ($connection === 'API token') {
			$this->networkService->method('basicRequest')->willReturnCallback(
				fn (string $url, string $auth, string $endPoint, array $params = []) => $answer($params)
			);
		} else {
			$this->networkService->method('oauthRequest')->willReturnCallback(
				fn (string $userId, string $endPoint, array $params = []) => $answer($params)
			);
		}
	}

	public static function provideConnections(): array {
		return [
			'OAuth' => ['OAuth'],
			'API token' => ['API token'],
		];
	}

	/**
	 * @return list<array{id: string, key: string}>
	 */
	private static function projects(int $from, int $count): array {
		return array_map(fn (int $n): array => ['id' => (string)(10000 + $n), 'key' => 'P' . $n], range($from, $from + $count - 1));
	}

	/**
	 * Jira answers the projects page by page, 50 by default, and says with isLast whether more pages follow.
	 *
	 * @dataProvider provideConnections
	 */
	public function testProjectsOfEveryPageAreListed(string $connection): void {
		$this->stubConnection($connection);
		$requests = [];
		$this->answerRequests($connection, function (array $params) use (&$requests): array {
			$requests[] = $params;
			return match ($params['startAt'] ?? null) {
				0 => ['values' => self::projects(0, 50), 'isLast' => false],
				50 => ['values' => self::projects(50, 50), 'isLast' => false],
				100 => ['values' => self::projects(100, 7), 'isLast' => true],
				default => ['error' => 'unexpected page'],
			};
		});

		$projects = $this->apiService->getProjects('user1');

		$this->assertSame([
			['startAt' => 0, 'maxResults' => 50],
			['startAt' => 50, 'maxResults' => 50],
			['startAt' => 100, 'maxResults' => 50],
		], $requests);
		$this->assertCount(107, $projects);
		$this->assertSame(array_column(self::projects(0, 107), 'key'), array_column($projects, 'key'));
		$this->assertSame(['https://example.atlassian.net'], array_values(array_unique(array_column($projects, 'jiraUrl'))));
	}

	/**
	 * Jira may answer fewer projects than asked for; the next page starts after the last project it answered.
	 *
	 * @dataProvider provideConnections
	 */
	public function testProjectPagingContinuesAfterTheProjectsJiraAnswered(string $connection): void {
		$this->stubConnection($connection);
		$starts = [];
		$this->answerRequests($connection, function (array $params) use (&$starts): array {
			$starts[] = $params['startAt'];
			return ['values' => self::projects($params['startAt'], 20), 'isLast' => $params['startAt'] >= 40];
		});

		$projects = $this->apiService->getProjects('user1');

		$this->assertSame([0, 20, 40], $starts);
		$this->assertSame(array_column(self::projects(0, 60), 'key'), array_column($projects, 'key'));
	}

	/**
	 * @dataProvider provideLastPages
	 */
	public function testProjectPagingEndsOnTheLastPage(string $connection, array $secondPage, int $expectedRequests, array|int $expected): void {
		$this->stubConnection($connection);
		$requests = 0;
		$this->answerRequests($connection, function (array $params) use (&$requests, $secondPage): array {
			$requests++;
			return ($params['startAt'] ?? 0) === 0 ? ['values' => self::projects(0, 50), 'isLast' => false] : $secondPage;
		});

		$projects = $this->apiService->getProjects('user1');

		$this->assertSame($expectedRequests, $requests);
		if (is_int($expected)) {
			$this->assertCount($expected, $projects);
		} else {
			$this->assertSame($expected, $projects);
		}
	}

	public static function provideLastPages(): array {
		$cases = [];
		foreach (['OAuth', 'API token'] as $connection) {
			$cases += [
				"$connection: isLast" => [$connection, ['values' => self::projects(50, 3), 'isLast' => true], 2, 53],
				"$connection: no isLast" => [$connection, ['values' => self::projects(50, 3)], 2, 53],
				"$connection: an empty page" => [$connection, ['values' => [], 'isLast' => false], 2, 50],
				"$connection: no values" => [$connection, ['isLast' => false], 2, 50],
				"$connection: an error" => [$connection, ['error' => 'Bad credentials'], 2, ['error' => 'Bad credentials']],
			];
		}
		return $cases;
	}

	/**
	 * @dataProvider provideConnections
	 */
	public function testProjectPagingStopsAfterAHundredPages(string $connection): void {
		$this->stubConnection($connection);
		$requests = 0;
		$this->answerRequests($connection, function (array $params) use (&$requests): array {
			$requests++;
			return ['values' => self::projects($params['startAt'], 1), 'isLast' => false];
		});

		$this->assertCount(100, $this->apiService->getProjects('user1'));
		$this->assertSame(100, $requests);
	}

	public function testProjectsOfEveryOAuthSiteAreListed(): void {
		$this->stubOAuthConnection('encrypted-token', self::TWO_SITES);
		$this->networkService->method('oauthRequest')->willReturnCallback(
			fn (string $userId, string $endPoint, array $params = []) => match ([$endPoint, $params['startAt']]) {
				['ex/jira/cloud-a/rest/api/3/project/search', 0] => ['values' => self::projects(0, 50), 'isLast' => false],
				['ex/jira/cloud-a/rest/api/3/project/search', 50] => ['values' => self::projects(50, 1), 'isLast' => true],
				['ex/jira/cloud-b/rest/api/3/project/search', 0] => ['values' => self::projects(200, 2), 'isLast' => true],
				default => ['error' => 'unexpected request'],
			}
		);

		$projects = $this->apiService->getProjects('user1');

		$this->assertCount(53, $projects);
		$this->assertSame(['https://site-a.atlassian.net' => 51, 'https://site-b.atlassian.net' => 2], array_count_values(array_column($projects, 'jiraUrl')));
	}

	/**
	 * The widgets get one page of issues from Jira Cloud, so the query itself orders them by date and, for the
	 * filtered widget, keeps only the saved projects.
	 *
	 * @dataProvider provideWidgetQueries
	 */
	public function testTheWidgetQueryFiltersByTheSavedProjectsAndOrdersByDate(string $connection, string $savedProjects, bool $filterProjects, string $expectedJql): void {
		$this->stubConnection($connection, $savedProjects);
		$queries = [];
		$this->answerRequests($connection, function (array $params) use (&$queries): array {
			$queries[] = $params['jql'] ?? null;
			return ['issues' => []];
		});

		$this->apiService->getNotifications('user1', null, null, $filterProjects);

		$this->assertSame([$expectedJql], $queries);
	}

	public static function provideWidgetQueries(): array {
		$cases = [];
		foreach (['OAuth', 'API token'] as $connection) {
			$cases += [
				"$connection: two saved projects" => [$connection, '["10000","10001"]', true, 'assignee = currentUser() AND project in (10000, 10001) ORDER BY updated DESC'],
				"$connection: the unfiltered widget" => [$connection, '["10000"]', false, 'assignee = currentUser() ORDER BY updated DESC'],
				"$connection: nothing saved" => [$connection, '[]', true, 'assignee = currentUser() ORDER BY updated DESC'],
				"$connection: values that are not project ids" => [$connection, '["10000"," 1","1) OR project is not EMPTY","",["10001"],10002,-3]', true, 'assignee = currentUser() AND project in (10000, 10002) ORDER BY updated DESC'],
				"$connection: no list saved" => [$connection, '"10000"', true, 'assignee = currentUser() ORDER BY updated DESC'],
			];
		}
		return $cases;
	}
}
