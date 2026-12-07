<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Jira\Tests\AppInfo;

use PHPUnit\Framework\TestCase;

class RoutesTest extends TestCase {

	public static function provideRoutes(): array {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$cases = [];
		foreach ($routes['routes'] as $route) {
			$cases[$route['name']] = [$route['name']];
		}
		return $cases;
	}

	/**
	 * @dataProvider provideRoutes
	 */
	public function testRoutePointsToAPublicControllerMethod(string $name): void {
		// the server turns 'jiraAPI#getProjects' into JiraAPIController::getProjects
		[$controller, $method] = explode('#', $name);
		$class = 'OCA\\Jira\\Controller\\' . ucfirst($controller) . 'Controller';
		$this->assertTrue(class_exists($class), $class . ' does not exist');
		$this->assertTrue(method_exists($class, $method) && (new \ReflectionMethod($class, $method))->isPublic(), $class . '::' . $method . ' is not a public method');
	}
}
