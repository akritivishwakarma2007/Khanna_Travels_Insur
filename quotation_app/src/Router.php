<?php
/**
 * quotation_app/src/Router.php
 * Lightweight, high-performance REST API router.
 */

class Router {
    private array $routes = [];
    private array $middleware = [];
    private ?array $parsedJsonBody = null;

    /**
     * Registers a route for one or more HTTP methods.
     */
    public function add(string|array $methods, string $pattern, callable|string $handler, array $middleware = []): self {
        $methods = (array)$methods;
        $regex = $this->compilePattern($pattern);

        foreach ($methods as $m) {
            $this->routes[strtoupper($m)][] = [
                'pattern'    => $pattern,
                'regex'      => $regex,
                'handler'    => $handler,
                'middleware' => $middleware,
            ];
        }

        return $this;
    }

    public function get(string $pattern, callable|string $handler, array $middleware = []): self {
        return $this->add('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable|string $handler, array $middleware = []): self {
        return $this->add('POST', $pattern, $handler, $middleware);
    }

    public function put(string $pattern, callable|string $handler, array $middleware = []): self {
        return $this->add('PUT', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, callable|string $handler, array $middleware = []): self {
        return $this->add('PATCH', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, callable|string $handler, array $middleware = []): self {
        return $this->add('DELETE', $pattern, $handler, $middleware);
    }

    /**
     * Translates a route path with parameters (e.g. /api/companies/:id/plans/:pid)
     * into a regular expression.
     */
    private function compilePattern(string $pattern): string {
        $clean = rtrim($pattern, '/');
        if ($clean === '') $clean = '/';

        // Escape slashes and replace named tokens :param with capture groups
        $escaped = preg_replace('#:([a-zA-Z0-9_]+)#', '(?P<$1>[^/]+)', $clean);
        return '#^' . $escaped . '/?$#i';
    }

    /**
     * Extracts and caches the JSON request body.
     */
    public function getJsonBody(): array {
        if ($this->parsedJsonBody !== null) {
            return $this->parsedJsonBody;
        }

        $input = file_get_contents('php://input');
        if ($input === false || trim($input) === '') {
            $this->parsedJsonBody = [];
            return $this->parsedJsonBody;
        }

        $decoded = json_decode($input, true);
        $this->parsedJsonBody = is_array($decoded) ? $decoded : [];
        return $this->parsedJsonBody;
    }

    /**
     * Dispatches the incoming HTTP request.
     */
    public function dispatch(): void {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $rawUri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($rawUri, PHP_URL_PATH) ?? '/';

        // Apply CORS headers
        $this->applyCors($method);

        // Preflight OPTIONS requests exit immediately after CORS headers
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $matchedRoutes = $this->routes[$method] ?? [];

        foreach ($matchedRoutes as $route) {
            if (preg_match($route['regex'], $path, $matches)) {
                // Extract named parameter captures
                $params = [];
                foreach ($matches as $key => $val) {
                    if (is_string($key)) {
                        $params[$key] = urldecode($val);
                    }
                }

                // Execute route-specific middleware
                foreach ($route['middleware'] as $mw) {
                    if (is_callable($mw)) {
                        $result = $mw($params);
                        if ($result === false) return;
                    }
                }

                // Execute handler
                $handler = $route['handler'];
                if (is_callable($handler)) {
                    $handler($params);
                    return;
                } elseif (is_string($handler) && file_exists($handler)) {
                    $requestParams = $params;
                    require $handler;
                    return;
                }
            }
        }

        // Unmatched API endpoint returns JSON 404 (exact Node match)
        Response::error('API endpoint not found', 404);
    }

    /**
     * Configures CORS headers.
     */
    private function applyCors(string $method): void {
        $corsConfig = $GLOBALS['config']['cors'] ?? [];
        $allowedOrigin = trim($corsConfig['frontend_url'] ?? '');
        $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (!empty($allowedOrigin)) {
            header("Access-Control-Allow-Origin: {$allowedOrigin}");
            header('Access-Control-Allow-Credentials: true');
        } elseif (!empty($requestOrigin)) {
            // Local development or private LAN testing
            $host = parse_url($requestOrigin, PHP_URL_HOST);
            if ($host === 'localhost' || $host === '127.0.0.1' || str_starts_with($host, '192.168.') || str_starts_with($host, '10.')) {
                header("Access-Control-Allow-Origin: {$requestOrigin}");
                header('Access-Control-Allow-Credentials: true');
            }
        }

        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, x-agent-id, X-Agent-Id, x-admin-token, X-Admin-Token, Origin, Accept, X-Requested-With');
        header('Access-Control-Expose-Headers: Content-Disposition');
    }
}
