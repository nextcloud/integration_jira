<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Jira\Tests;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Jira\AppInfo\Application;
use OCA\Jira\Service\NetworkService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NetworkServiceTest extends TestCase {

	/** @var list<string> */
	private array $warnings = [];

	/** @var list<string> */
	private array $posted = [];

	/** @var list<string> */
	private array $authorizations = [];

	private function networkServiceAnswering(string $body): NetworkService {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$client->method('post')->willReturn($response);
		return $this->networkServiceWithClient($client);
	}

	private function networkServiceWithClient(IClient $client): NetworkService {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('');
		return new NetworkService(
			$this->createMock(IAppConfig::class),
			$config,
			$clientService,
			$logger,
			$this->createMock(ICrypto::class),
			$l10n,
		);
	}

	/**
	 * The dashboard widgets only ask to connect again when Jira refused the request, so the callers
	 * have to know whether it did.
	 *
	 * @dataProvider provideFailures
	 */
	public function testAFailedRequestSaysWhetherJiraAnswered(\Exception $failure, int $status): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException($failure);
		$service = $this->networkServiceWithClient($client);
		$error = ['error' => $failure->getMessage(), 'status' => $status];

		$this->assertSame($error, $service->basicRequest('https://jira.example.com', 'dXNlcjpwYXNz', 'rest/api/2/search'));
		$this->assertSame($error, $service->oauthRequest('user1', 'ex/jira/cloud-a/rest/api/3/search/jql'));
	}

	/**
	 * @return array<string, array{\Exception, int}>
	 */
	public static function provideFailures(): array {
		$request = new Request('GET', 'https://jira.example.com/rest/api/2/search');
		return [
			'the account is refused' => [new ClientException('401 Unauthorized', $request, new Response(401)), 401],
			'Jira has an outage' => [new ServerException('503 Service Unavailable', $request, new Response(503)), 503],
			'no connection' => [new ConnectException('Connection timed out', $request), 502],
			'no DNS record' => [new LocalServerException('No DNS record found for jira.example.com'), 502],
		];
	}

	/**
	 * A link or a search term can name an issue that does not exist, this is no problem of the server.
	 */
	public function testOnlyAnIssueThatDoesNotExistIsNotLoggedAsAWarning(): void {
		$warning = ['Network API error : the answer'];
		$answers = [
			['rest/api/2/issue/UTF-8', 404, []],
			['rest/api/3/issue/NCT-999', 404, []],
			['rest/api/2/issue/NCT-1', 401, $warning],
			['rest/api/2/issue/NCT-1', 500, $warning],
			// the address of Jira is wrong
			['rest/api/2/search', 404, $warning],
		];
		foreach ($answers as [$endPoint, $status, $warnings]) {
			$this->warnings = [];
			$client = $this->createMock(IClient::class);
			$client->method('get')->willThrowException(new ClientException('refused', new Request('GET', $endPoint), new Response($status, [], 'the answer')));

			$result = $this->networkServiceWithClient($client)->basicRequest('https://jira.example.com', 'dXNlcjpwYXNz', $endPoint);

			$this->assertSame(['error' => 'refused', 'status' => $status], $result);
			$this->assertSame($warnings, $this->warnings, "$status for $endPoint");
		}
	}

	/**
	 * A proxy in front of Jira can answer with an HTML page and status 200; that is no answer
	 * from Jira, and the callers expect an array.
	 *
	 * @dataProvider provideAnswersThatAreNoJsonObject
	 */
	public function testABasicRequestAnsweredWithoutAJsonObjectIsAnError(string $body): void {
		$result = $this->networkServiceAnswering($body)->basicRequest('https://jira.example.com', 'dXNlcjpwYXNz', 'rest/api/2/serverInfo');

		$this->assertSame(['error' => 'Unexpected answer from Jira'], $result);
		$this->assertSame(['Unexpected answer from Jira to rest/api/2/serverInfo'], $this->warnings);
	}

	public static function provideAnswersThatAreNoJsonObject(): array {
		return [
			'an HTML page' => ['<!DOCTYPE html><html><body>Request blocked</body></html>'],
			'a JSON string' => ['"maintenance"'],
			'a JSON number' => ['42'],
			'nothing' => [''],
		];
	}

	public function testABasicRequestAnsweredWithAJsonObjectReturnsIt(): void {
		$result = $this->networkServiceAnswering('{"baseUrl":"https://jira.example.com"}')->basicRequest('https://jira.example.com', 'dXNlcjpwYXNz', 'rest/api/2/serverInfo');

		$this->assertSame(['baseUrl' => 'https://jira.example.com'], $result);
		$this->assertSame([], $this->warnings);
	}

	/**
	 * The same for the token request, which the OAuth redirect and the token refresh make; its
	 * callers expect an array too.
	 *
	 * @dataProvider provideAnswersThatAreNoJsonObject
	 */
	public function testAnOAuthTokenRequestAnsweredWithoutAJsonObjectIsAnError(string $body): void {
		$result = $this->networkServiceAnswering($body)->requestOAuthAccessToken(['grant_type' => 'refresh_token']);

		$this->assertSame(['error' => 'Unexpected answer from Jira'], $result);
		$this->assertSame(['Unexpected answer from Jira to oauth/token'], $this->warnings);
	}

	/**
	 * A Jira Cloud connection made with OAuth: the token endpoint answers the refresh with
	 * $tokenBody and the API answers with $apiBody, both with status 200; the API's answer
	 * carries the account id header that oauthRequest() reads.
	 */
	private function oauthServiceAnswering(string $tokenBody, string $apiBody, bool $tokenExpired): NetworkService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(
			fn (string $key, string $default = '', bool $lazy = false): string => ['client_id' => 'the-client-id', 'client_secret' => 'encrypted:the-client-secret'][$key] ?? $default
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'token' => 'encrypted:the-access-token',
				'refresh_token' => 'encrypted:the-refresh-token',
				'token_expires_at' => $tokenExpired ? '1' : '',
				default => $default,
			}
		);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(fn (string $value): string => substr($value, strlen('encrypted:')));
		$answering = function (string $body, array $headers = []): IResponse {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn($body);
			$response->method('getHeaders')->willReturn($headers);
			return $response;
		};
		$tokenAnswer = $answering($tokenBody);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $uri) use ($tokenAnswer): IResponse {
			$this->posted[] = $uri;
			return $tokenAnswer;
		});
		$apiAnswer = $answering($apiBody, ['x-aaccountid' => ['account-1']]);
		$client->method('get')->willReturnCallback(function (string $uri, array $options) use ($apiAnswer): IResponse {
			$this->authorizations[] = $options['headers']['Authorization'] ?? '';
			return $apiAnswer;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});
		return new NetworkService($appConfig, $config, $clientService, $logger, $crypto, $l10n);
	}

	/**
	 * The token refresh happens inside oauthRequest(): an answer to it that is no JSON object
	 * is logged, and the request goes on with the token it has.
	 *
	 * @dataProvider provideAnswersThatAreNoJsonObject
	 */
	public function testAnOAuthRequestGoesOnWhenTheTokenRefreshIsAnsweredWithoutAJsonObject(string $body): void {
		$result = $this->oauthServiceAnswering($body, '{"accountId":"account-1"}', true)->oauthRequest('user1', 'ex/jira/cloud1/rest/api/2/myself');

		$this->assertSame([Application::JIRA_AUTH_URL . 'oauth/token'], $this->posted);
		$this->assertSame(['Bearer the-access-token'], $this->authorizations);
		$this->assertSame(['accountId' => 'account-1', 'my_account_id' => 'account-1'], $result);
		$this->assertSame(['Unexpected answer from Jira to oauth/token'], $this->warnings);
	}

	/**
	 * @dataProvider provideAnswersThatAreNoJsonObject
	 */
	public function testAnOAuthRequestAnsweredWithoutAJsonObjectIsAnError(string $body): void {
		$result = $this->oauthServiceAnswering('', $body, false)->oauthRequest('user1', 'ex/jira/cloud1/rest/api/2/myself');

		$this->assertSame(['error' => 'Unexpected answer from Jira'], $result);
		$this->assertSame(['Unexpected answer from Jira to ex/jira/cloud1/rest/api/2/myself'], $this->warnings);
	}

	public function testAnOAuthTokenRequestAnsweredWithAJsonObjectReturnsIt(): void {
		$result = $this->networkServiceAnswering('{"access_token":"a","refresh_token":"r","expires_in":3600}')->requestOAuthAccessToken(['grant_type' => 'refresh_token']);

		$this->assertSame(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600], $result);
		$this->assertSame([], $this->warnings);
	}

	public function testAnExpiredTokenIsRefreshedWithTheStoredClientCredentials(): void {
		// answer like the server once the app values are stored lazy: a read
		// without lazy: true only sees the non-lazy values, so it gets the default
		$lazyValues = [
			'client_id' => 'the-client-id',
			'client_secret' => 'encrypted:the-client-secret',
		];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(
			fn (string $key, string $default = '', bool $lazy = false): string => $lazy ? ($lazyValues[$key] ?? $default) : $default
		);
		$appConfig->method('getAppValue')->willReturnCallback(fn (string $key, string $default = ''): string => $default);
		$config = $this->createMock(IConfig::class);
		// a legacy read of a lazy key gets the default on the server
		$config->method('getAppValue')->willReturnCallback(fn ($app, $key, $default = '') => $default);
		$config->method('getUserValue')->willReturnCallback(
			fn ($userId, $appName, $key, $default = '') => match ($key) {
				'token' => 'encrypted:the-access-token',
				'refresh_token' => 'encrypted:the-refresh-token',
				'token_expires_at' => '1',
				default => $default,
			}
		);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(fn (string $value): string => substr($value, strlen('encrypted:')));

		$refused = $this->createMock(IResponse::class);
		$refused->method('getStatusCode')->willReturn(401);
		$posted = [];
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $uri, array $options) use (&$posted, $refused): IResponse {
			$posted[] = [$uri, $options['body'] ?? null];
			return $refused;
		});
		$client->method('get')->willReturn($refused);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$service = new NetworkService(
			$appConfig,
			$config,
			$clientService,
			$this->createMock(LoggerInterface::class),
			$crypto,
			$this->createMock(IL10N::class),
		);

		$service->oauthRequest('user1', 'oauth/token/accessible-resources');

		$this->assertSame([[
			Application::JIRA_AUTH_URL . 'oauth/token',
			[
				'client_id' => 'the-client-id',
				'client_secret' => 'the-client-secret',
				'grant_type' => 'refresh_token',
				'refresh_token' => 'the-refresh-token',
			],
		]], $posted);
	}
}
