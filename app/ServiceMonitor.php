<?php
declare(strict_types=1);

namespace Localhost;

/**
 * Optional local service monitor distinguishing between:
 * - unix_socket (FastCGI/daemon socket availability)
 * - tcp_port (listening port reachability)
 * - http_health (HTTP status response)
 * Never fabricates healthy status when unconfigured or unsupported.
 */
final class ServiceMonitor
{
    private const CONNECT_TIMEOUT = 0.35;

    /**
     * @param array<int, array<string, mixed>> $services
     */
    public function __construct(private readonly array $services)
    {
    }

    /**
     * @return array{
     *   configured: bool,
     *   checked_at: int,
     *   summary: array{total: int, healthy: int, down: int, unknown: int},
     *   items: array<int, array<string, mixed>>
     * }
     */
    public function checkAll(): array
    {
        if ($this->services === []) {
            return [
                'configured' => false,
                'checked_at' => time(),
                'summary' => ['total' => 0, 'healthy' => 0, 'down' => 0, 'unknown' => 0],
                'items' => [],
            ];
        }

        $items = [];
        $healthy = 0;
        $down = 0;
        $unknown = 0;

        foreach ($this->services as $svc) {
            $result = $this->checkOne($svc);
            $items[] = $result;
            if ($result['status'] === 'healthy') {
                $healthy++;
            } elseif ($result['status'] === 'down') {
                $down++;
            } else {
                $unknown++;
            }
        }

        return [
            'configured' => true,
            'checked_at' => time(),
            'summary' => [
                'total' => count($items),
                'healthy' => $healthy,
                'down' => $down,
                'unknown' => $unknown,
            ],
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $svc
     * @return array<string, mixed>
     */
    private function checkOne(array $svc): array
    {
        $id = (string)($svc['id'] ?? 'service');
        $name = (string)($svc['name'] ?? $id);
        $type = (string)($svc['type'] ?? '');
        $description = (string)($svc['description'] ?? '');
        $started = microtime(true);

        if ($type === 'tcp_port') {
            $host = (string)($svc['host'] ?? '127.0.0.1');
            $port = (int)($svc['port'] ?? 0);
            if ($port <= 0 || $port > 65535) {
                return $this->formatItem($id, $name, 'Listening port', 'unknown', 'Invalid port configuration.', null, $description);
            }

            $errno = 0;
            $errstr = '';
            $sock = @fsockopen($host, $port, $errno, $errstr, self::CONNECT_TIMEOUT);
            $latencyMs = (int)round((microtime(true) - $started) * 1000);

            if (is_resource($sock)) {
                fclose($sock);
                return $this->formatItem($id, $name, 'Listening port', 'healthy', sprintf('Listening on %s:%d', $host, $port), $latencyMs, $description);
            }

            return $this->formatItem($id, $name, 'Listening port', 'down', sprintf('Not reachable on %s:%d (%s)', $host, $port, $errstr ?: 'refused'), $latencyMs, $description);
        }

        if ($type === 'unix_socket') {
            $path = (string)($svc['path'] ?? '');
            if ($path === '') {
                return $this->formatItem($id, $name, 'Unix socket', 'unknown', 'No socket path configured.', null, $description);
            }
            if (!file_exists($path)) {
                return $this->formatItem($id, $name, 'Unix socket', 'down', 'Socket not found: ' . $path, null, $description);
            }
            if (!is_readable($path)) {
                return $this->formatItem($id, $name, 'Unix socket', 'unknown', 'Socket exists but is not readable by current user.', null, $description);
            }

            $errno = 0;
            $errstr = '';
            $sock = @stream_socket_client('unix://' . $path, $errno, $errstr, self::CONNECT_TIMEOUT);
            $latencyMs = (int)round((microtime(true) - $started) * 1000);
            if (is_resource($sock)) {
                fclose($sock);
                return $this->formatItem($id, $name, 'Unix socket', 'healthy', 'Socket accepting connections', $latencyMs, $description);
            }

            return $this->formatItem($id, $name, 'Unix socket', 'down', 'Socket connection failed: ' . ($errstr ?: 'refused'), $latencyMs, $description);
        }

        if ($type === 'http_health') {
            $url = (string)($svc['url'] ?? '');
            if ($url === '' || !preg_match('#^https?://(127\.0\.0\.1|localhost|\[::1\])(?::\d+)?(/.*)?$#i', $url)) {
                return $this->formatItem($id, $name, 'HTTP health', 'unknown', 'Only loopback HTTP URLs are permitted for health checks.', null, $description);
            }

            $ctx = stream_context_create([
                'http' => [
                    'method' => 'HEAD',
                    'timeout' => 0.5,
                    'ignore_errors' => true,
                ],
            ]);
            $headers = @get_headers($url, false, $ctx);
            $latencyMs = (int)round((microtime(true) - $started) * 1000);
            if (is_array($headers) && isset($headers[0]) && preg_match('#HTTP/\S+\s+(\d{3})#', $headers[0], $m)) {
                $code = (int)$m[1];
                $status = ($code >= 200 && $code < 400) ? 'healthy' : 'down';
                return $this->formatItem($id, $name, 'HTTP health', $status, 'HTTP ' . $code, $latencyMs, $description);
            }

            return $this->formatItem($id, $name, 'HTTP health', 'down', 'No HTTP response received', $latencyMs, $description);
        }

        return $this->formatItem($id, $name, 'Unsupported', 'unknown', 'Unsupported check type: ' . $type, null, $description);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatItem(
        string $id,
        string $name,
        string $signalType,
        string $status,
        string $detail,
        ?int $latencyMs,
        string $description
    ): array {
        return [
            'id' => $id,
            'name' => $name,
            'signal_type' => $signalType,
            'status' => $status,
            'detail' => $detail,
            'latency_ms' => $latencyMs,
            'description' => $description,
        ];
    }
}
