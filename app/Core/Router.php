<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

final class Router
{
    /** @var array<string, Closure(Request): Response> */
    private array $routes = [];

    /**
     * @param callable(Request): Response $handler
     */
    public function add(string $method, string $path, callable $handler): void
    {
        $key = strtoupper($method) . ' ' . $this->normalizePath($path);
        $this->routes[$key] = Closure::fromCallable($handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function dispatch(Request $request): Response
    {
        $key = $request->method() . ' ' . $this->normalizePath($request->path());
        $handler = $this->routes[$key] ?? null;

        if ($handler === null) {
            throw new HttpException(404, 'not_found', 'مسیر موردنظر پیدا نشد.');
        }

        return $handler($request);
    }

    private function normalizePath(string $path): string
    {
        if ($path === '/') {
            return '/';
        }

        return '/' . trim($path, '/');
    }
}
