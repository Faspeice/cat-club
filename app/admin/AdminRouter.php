<?php

declare(strict_types=1);

/**
 * Простой маршрутизатор административного API.
 * Шаблон /posts/{id} превращается в регулярное выражение, {id} — только целое число.
 */
final class AdminRouter
{
    /** @var list<array{method:string,regex:string,handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $template, callable $handler): void
    {
        $pattern = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static fn(array $m): string => '(?P<' . $m[1] . '>\d+)',
            $template
        );
        $pattern = '#^' . $pattern . '$#';
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => $pattern,
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $path): void
    {
        $method = strtoupper($method);
        $path = '/' . ltrim($path, '/');
        $allowed = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = ctype_digit((string)$value) ? (int)$value : (string)$value;
                }
            }
            ($route['handler'])($params);
            return;
        }

        if ($allowed !== []) {
            header('Allow: ' . implode(', ', array_values(array_unique($allowed))));
            AdminResponse::error('Метод не поддерживается для этого адреса', 405);
        }
        AdminResponse::error('Адрес не найден', 404);
    }
}
