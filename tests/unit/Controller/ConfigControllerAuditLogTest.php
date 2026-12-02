<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Jira\Tests;

use OCA\Jira\AuditLog\AuditLogger;
use OCA\Jira\AuditLog\Operation;
use OCA\Jira\Controller\ConfigController;
use OCA\Jira\Service\NetworkService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * Drives ConfigController with the requests the settings pages send and checks
 * every entry it writes to the audit log.
 */
class ConfigControllerAuditLogTest extends TestCase {
	private const OAUTH_TOKEN = 'oauth-access-token';
	private const REFRESH_TOKEN = 'oauth-refresh-token';
	private const PASSWORD = 'the-password-or-api-token';
	private const CLIENT_ID = 'the-client-id';
	private const CLIENT_SECRET = 'the-client-secret';

	/** @var array<string, string> */
	private array $userValues = [];
	/** @var array<string, string> */
	private array $appValues = [];
	/** @var list<array{Operation, string, array<string, mixed>, string, array<string, string>, array<string, string>}> operation, message, parameters, the message as admin_audit writes it, the user values and the app values at that moment */
	private array $entries = [];
	/** @var array<string, mixed> Jira's answer to rest/api/2/myself */
	private array $myself = ['accountId' => 'account-1', 'displayName' => 'Jane Doe'];

	private function createController(): ConfigController {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($u, $a, $k, $d = '') => $this->userValues[$k] ?? $d);
		$config->method('setUserValue')->willReturnCallback(function ($u, $a, $k, $v): void {
			$this->userValues[$k] = (string)$v;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($u, $a, $k): void {
			unset($this->userValues[$k]);
		});

		$appConfig = $this->createMock(IAppConfig::class);
		// the admin values are stored lazily, so like on the server a read without lazy: true gets the default
		$appConfig->method('getAppValueString')->willReturnCallback(fn ($k, $d = '', $lazy = false) => $lazy ? ($this->appValues[$k] ?? $d) : $d);
		$appConfig->method('setAppValueString')->willReturnCallback(function ($k, $v, $lazy = false, $sensitive = false): bool {
			$changed = ($this->appValues[$k] ?? null) !== $v;
			$this->appValues[$k] = $v;
			return $changed;
		});

		// ICrypto::encrypt() uses a random IV, so the same value never encrypts to the same string twice
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . bin2hex(random_bytes(4)) . ':' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(function (string $v): string {
			if (!str_starts_with($v, 'enc:')) {
				throw new \Exception('HMAC does not match.');
			}
			return base64_decode(explode(':', $v, 3)[2]);
		});

		$networkService = $this->createMock(NetworkService::class);
		$networkService->method('requestOAuthAccessToken')->willReturn(['access_token' => self::OAUTH_TOKEN, 'refresh_token' => self::REFRESH_TOKEN, 'expires_in' => 3600]);
		$networkService->method('oauthRequest')->willReturnCallback(fn ($userId, string $endPoint) => match ($endPoint) {
			'oauth/token/accessible-resources' => [['id' => 'cloud-1', 'url' => 'https://example.atlassian.net']],
			'ex/jira/cloud-1/rest/api/2/myself' => $this->myself,
		});
		$networkService->method('basicRequest')->willReturnCallback(fn ($url, $header, string $endPoint) => match ($endPoint) {
			'rest/api/2/myself' => $this->myself,
			'rest/api/2/serverInfo' => ['baseUrl' => $url],
		});

		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			// the real AuditLogger formats the message, and admin_audit runs vsprintf() on it with the parameters
			$events = [];
			$dispatcher = $this->createMock(IEventDispatcher::class);
			$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});
			(new AuditLogger($dispatcher))->log($operation, $message, $parameters);
			$written = vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters()));
			$this->entries[] = [$operation, $message, $parameters, $written, $this->userValues, $this->appValues];
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/route');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ConfigController(
			'integration_jira',
			$this->createMock(IRequest::class),
			$appConfig,
			$config,
			$urlGenerator,
			$l10n,
			$networkService,
			$crypto,
			$auditLogger,
			'alice',
		);
	}

	/** @return list<array{Operation, array<string, mixed>}> */
	private function operationsAndParameters(): array {
		return array_map(static fn (array $entry) => [$entry[0], $entry[2]], $this->entries);
	}

	private function connectWithOauth(): void {
		$this->appValues['client_id'] = self::CLIENT_ID;
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);
		// PersonalSettings.vue onOAuthClick(), then Atlassian redirects back
		$this->createController()->setConfig(['oauth_state' => 'state', 'url' => '', 'redirect_uri' => 'https://cloud.example/apps/integration_jira/oauth-redirect']);
		$this->createController()->oauthRedirect('code', 'state');
	}

	private function connectToSelfHostedJira(): void {
		$this->myself = ['key' => 'jdoe', 'displayName' => 'Jane Doe'];
		// PersonalSettings.vue onSelfHostedAuth()
		$this->createController()->connectToSoftware('https://jira.example.com', 'jdoe', self::PASSWORD);
	}

	public function testOauthConnectWritesOneConnectedEntry(): void {
		$this->connectWithOauth();

		$this->assertSame([[Operation::AccountConnected, ['jira_user' => 'Jane Doe', 'jira_user_id' => 'account-1', 'method' => 'oauth']]], $this->operationsAndParameters());
		$this->assertSame('User connected the Jira Cloud account Jane Doe with OAuth', $this->entries[0][3]);
		// written after the connection is stored
		$this->assertSame('Jane Doe', $this->entries[0][4]['user_name'] ?? null);
	}

	public function testOauthConnectWithoutTheAccountWritesNoEntry(): void {
		$this->myself = ['error' => 'Unauthorized'];

		$this->connectWithOauth();

		$this->assertSame([], $this->entries);
	}

	public function testOauthConnectWithAnEmptyNameWritesNoEntry(): void {
		// the settings page shows an account without a name as not connected
		$this->myself = ['accountId' => 'account-1', 'displayName' => ''];

		$this->connectWithOauth();

		$this->assertSame([], $this->entries);
	}

	public function testOauthRedirectWithAWrongStateWritesNoEntry(): void {
		$this->appValues['client_id'] = self::CLIENT_ID;
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);
		$this->userValues['oauth_state'] = 'state';

		$this->createController()->oauthRedirect('code', 'forged');

		$this->assertSame([], $this->entries);
	}

	public function testSelfHostedConnectWritesOneConnectedEntry(): void {
		$this->connectToSelfHostedJira();

		$this->assertSame([[Operation::AccountConnected, ['jira_user' => 'Jane Doe', 'jira_url' => 'https://jira.example.com', 'jira_user_id' => 'jdoe', 'method' => 'basic']]], $this->operationsAndParameters());
		$this->assertSame('User connected the Jira account Jane Doe at https://jira.example.com with basic authentication', $this->entries[0][3]);
		// written after the connection is stored
		$this->assertSame('Jane Doe', $this->entries[0][4]['user_name'] ?? null);
		$this->assertArrayHasKey('basic_auth_header', $this->entries[0][4]);
	}

	public function testJiraCloudConnectWithAnApiTokenWritesTheAccountId(): void {
		$this->createController()->connectToSoftware('https://example.atlassian.net', 'jane@example.com', self::PASSWORD);

		$this->assertSame([[Operation::AccountConnected, ['jira_user' => 'Jane Doe', 'jira_url' => 'https://example.atlassian.net', 'jira_user_id' => 'account-1', 'method' => 'basic']]], $this->operationsAndParameters());
	}

	public function testConnectToTheForcedInstanceNamesIt(): void {
		$this->appValues['forced_instance_url'] = 'https://forced.example.com';

		$this->connectToSelfHostedJira();

		$this->assertSame('https://forced.example.com', $this->entries[0][2]['jira_url']);
	}

	public function testFailedConnectWritesNoEntry(): void {
		$this->myself = ['error' => 'Unauthorized'];

		$this->createController()->connectToSoftware('https://jira.example.com', 'jdoe', 'wrong');

		$this->assertSame([], $this->entries);
	}

	public function testConnectWithAnEmptyNameWritesNoEntry(): void {
		$this->myself = ['key' => 'jdoe', 'displayName' => ''];

		$this->createController()->connectToSoftware('https://jira.example.com', 'jdoe', self::PASSWORD);

		$this->assertSame([], $this->entries);
	}

	public function testDisconnectWritesOneDisconnectedEntry(): void {
		$this->connectWithOauth();
		$this->entries = [];

		// PersonalSettings.vue onLogoutClick()
		$this->createController()->setConfig(['user_name' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['jira_user' => 'Jane Doe', 'jira_user_id' => 'account-1']]], $this->operationsAndParameters());
		$this->assertSame('User disconnected the Jira account Jane Doe', $this->entries[0][3]);
		// written after the connection is removed
		$this->assertArrayNotHasKey('token', $this->entries[0][4]);
	}

	public function testDisconnectFromSelfHostedJiraWritesTheAccountKey(): void {
		$this->connectToSelfHostedJira();
		$this->entries = [];

		$this->createController()->setConfig(['user_name' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['jira_user' => 'Jane Doe', 'jira_user_id' => 'jdoe']]], $this->operationsAndParameters());
	}

	public function testDisconnectWhileNotConnectedWritesNoEntry(): void {
		$this->createController()->setConfig(['user_name' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testUserPreferencesWriteNoEntry(): void {
		// the page shows these only to connected users
		$this->connectWithOauth();
		$this->entries = [];

		$this->createController()->setConfig(['link_preview_enabled' => '0']);
		$this->createController()->setConfig(['dashboard_jira_projects' => '["10000"]']);

		$this->assertSame([], $this->entries);
	}

	public function testAdminLinkPreviewSwitchWritesOneEntryWithItsValue(): void {
		$this->createController()->setAdminConfig(['link_preview_enabled' => '0']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'link_preview_enabled', 'config_value' => '0']]], $this->operationsAndParameters());
		$this->assertSame('Jira admin setting link_preview_enabled was changed to 0', $this->entries[0][3]);
	}

	public function testAdminLinkPreviewSwitchThatDidNotChangeWritesNoEntry(): void {
		// link previews are on until an admin turns them off
		$this->createController()->setAdminConfig(['link_preview_enabled' => '1']);
		$this->appValues['link_preview_enabled'] = '0';
		$this->createController()->setAdminConfig(['link_preview_enabled' => '0']);

		$this->assertSame([], $this->entries);
	}

	public function testSensitiveAdminConfigWritesAnEntryOnlyForTheValuesThatChanged(): void {
		$this->appValues = ['client_id' => self::CLIENT_ID, 'client_secret' => 'enc:0:' . base64_encode(self::CLIENT_SECRET), 'forced_instance_url' => '', 'link_preview_enabled' => '1'];

		// AdminSettings.vue onInput() always sends all values, and the secret once it was typed
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'forced_instance_url' => 'https://jira.example.com', 'link_preview_enabled' => '1', 'client_secret' => 'the-new-secret']);

		$this->assertSame([
			[Operation::AdminConfigUpdated, ['config_key' => 'forced_instance_url', 'config_value' => 'https://jira.example.com']],
			[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']],
		], $this->operationsAndParameters());
		$this->assertSame('Jira admin setting forced_instance_url was changed to https://jira.example.com', $this->entries[0][3]);
		$this->assertSame('Jira admin setting client_secret was changed', $this->entries[1][3]);
		// written after the new secret is stored
		$this->assertStringEndsWith(':' . base64_encode('the-new-secret'), $this->entries[1][5]['client_secret'] ?? '');
	}

	public function testTheSameSecretTypedAgainWritesNoEntry(): void {
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);

		$this->createController()->setSensitiveAdminConfig(['client_secret' => self::CLIENT_SECRET]);

		$this->assertSame([], $this->entries);
	}

	public function testSensitiveAdminConfigOnAFreshInstall(): void {
		// the admin page shows link previews off until they are stored (Settings/Admin.php),
		// so its first save turns them off, and the empty secret is sent along with the client ID
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'forced_instance_url' => '', 'link_preview_enabled' => '0', 'client_secret' => '']);

		$this->assertSame([
			[Operation::AdminConfigUpdated, ['config_key' => 'client_id']],
			[Operation::AdminConfigUpdated, ['config_key' => 'link_preview_enabled', 'config_value' => '0']],
		], $this->operationsAndParameters());
		$this->assertSame('Jira admin setting client_id was changed', $this->entries[0][3]);
	}

	public function testClearingTheSecretWritesOneEntry(): void {
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);

		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertSame('', $this->appValues['client_secret']);
	}

	public function testASecretThatCannotBeDecryptedCanStillBeReplaced(): void {
		$this->appValues['client_secret'] = 'not-a-ciphertext';

		$this->createController()->setSensitiveAdminConfig(['client_secret' => 'the-new-secret']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
		$this->assertStringStartsWith('enc:', $this->appValues['client_secret']);
	}

	public function testClearingASecretThatCannotBeDecryptedWritesNoEntry(): void {
		// a stored secret that cannot be decrypted counts as empty
		$this->appValues['client_secret'] = 'not-a-ciphertext';

		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);

		$this->assertSame([], $this->entries);
	}

	public function testNoSecretReachesTheAuditLog(): void {
		$this->connectWithOauth();
		$this->createController()->setConfig(['user_name' => '']);
		$this->connectToSelfHostedJira();
		$this->createController()->setSensitiveAdminConfig(['client_id' => 'another-client-id', 'client_secret' => 'another-secret']);

		$this->assertCount(5, $this->entries);
		$written = json_encode(array_map(static fn (array $e) => [$e[2], $e[3]], $this->entries), JSON_UNESCAPED_SLASHES);
		// the client ID is not a secret, but the README says that only the name of that setting is written
		foreach ([self::OAUTH_TOKEN, self::REFRESH_TOKEN, self::PASSWORD, base64_encode('jdoe:' . self::PASSWORD), self::CLIENT_ID, self::CLIENT_SECRET, 'another-client-id', 'another-secret'] as $secret) {
			$this->assertStringNotContainsString($secret, $written);
		}
	}
}
