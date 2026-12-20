<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * @phpstan-type Route array{method:string, regex:string, params:list<string>, handler:array{0:class-string,1:string}, auth:bool, capability:?string, csrf:bool, sudo:bool, live:bool, session:bool}
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /**
     * @param array{0:class-string,1:string} $handler
     * @param array{auth?:bool, capability?:string, csrf?:bool, sudo?:bool, live?:bool, session?:bool} $opts
     */
    public function add(string $method, string $pattern, array $handler, array $opts = []): void
    {
        $params = [];
        $regex = preg_replace_callback('#\{(\w+)(?::([^}]+))?\}#', static function (array $m) use (&$params): string {
            $params[] = $m[1];
            $sub = $m[2] ?? '[^/]+';
            return '(' . $sub . ')';
        }, $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            // D: "$" is the very end. Without it "$" also matches before a final newline, so "/admin%0A" opened the
            // dashboard while every check that reads the path whole (isolationGuard, "/install" once installed) saw
            // another address.
            'regex' => '#^' . $regex . '$#uD',
            'params' => $params,
            'handler' => $handler,
            'auth' => $opts['auth'] ?? false,
            'capability' => $opts['capability'] ?? null,
            'csrf' => $opts['csrf'] ?? (strtoupper($method) !== 'GET'),
            'sudo' => $opts['sudo'] ?? false,
            // Live previews: refusals come back as a page the editor's preview frame can show.
            'live' => $opts['live'] ?? false,
            // false: the panel's session is not opened (an address reached from another site, where the session
            // cookie does not come along and a new session would replace the browser's own).
            'session' => $opts['session'] ?? true,
        ];
    }

    /**
     * @param array{0:class-string,1:string} $handler
     * @param array{auth?:bool, capability?:string, csrf?:bool, sudo?:bool, live?:bool, session?:bool} $opts
     */
    public function get(string $pattern, array $handler, array $opts = []): void
    {
        $this->add('GET', $pattern, $handler, $opts);
    }

    /**
     * @param array{0:class-string,1:string} $handler
     * @param array{auth?:bool, capability?:string, csrf?:bool, sudo?:bool, live?:bool, session?:bool} $opts
     */
    public function post(string $pattern, array $handler, array $opts = []): void
    {
        $this->add('POST', $pattern, $handler, $opts);
    }

    /**
     * @return array{route: Route, params: array<string,string>}|null
     */
    public function match(string $method, string $path): ?array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match($route['regex'], $path, $m) === 1) {
                $params = [];
                foreach ($route['params'] as $i => $name) {
                    $params[$name] = $m[$i + 1];
                }
                return ['route' => $route, 'params' => $params];
            }
        }
        return null;
    }
}
