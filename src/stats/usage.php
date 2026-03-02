<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Load .env
// ---------------------------------------------------------------------------

function loadEnv(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (str_starts_with(trim($line), '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        if (preg_match('/^"(.*)"$/s', $value, $m) || preg_match("/^'(.*)'$/s", $value, $m)) {
            $value = $m[1];
        }
        $_ENV[$key] = $value;
        putenv("$key=$value");
    }
}

loadEnv(__DIR__ . '/../../.env');

require __DIR__ . '/../../vendor/autoload.php';

$accessToken = $_ENV['ACCESS_TOKEN'] ?? getenv('ACCESS_TOKEN') ?: '';
if (!$accessToken) {
    fwrite(STDERR, "Missing ACCESS_TOKEN in .env\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Timing stats
// ---------------------------------------------------------------------------

$httpStats = [
    'GET'   => ['count' => 0, 'total_ms' => 0],
    'calls' => [],
];

// ---------------------------------------------------------------------------
// HTTP helper
// ---------------------------------------------------------------------------

function buildUrl(string $base, array $query = []): string
{
    $params = [];
    foreach ($query as $k => $v) {
        if ($v === null) {
            continue;
        }
        if (is_array($v)) {
            foreach ($v as $item) {
                $params[] = urlencode($k) . '=' . urlencode((string) $item);
            }
        } else {
            $params[] = urlencode($k) . '=' . urlencode((string) $v);
        }
    }
    return $params ? $base . '?' . implode('&', $params) : $base;
}

/**
 * @return array<mixed>
 */
function requestJson(string $url, array $query = []): array
{
    global $httpStats;

    $fullUrl = buildUrl($url, $query);

    $start    = microtime(true);
    $client   = new \GuzzleHttp\Client();
    $response = $client->get($fullUrl, [
        'http_errors' => false,
        'headers'     => ['Accept' => 'application/json'],
    ]);
    $ms = (int) round((microtime(true) - $start) * 1000);

    $statusCode   = $response->getStatusCode();
    $responseBody = (string) $response->getBody();

    $httpStats['GET']['count']++;
    $httpStats['GET']['total_ms'] += $ms;
    $httpStats['calls'][] = [
        'seq'    => count($httpStats['calls']) + 1,
        'url'    => $url,
        'status' => $statusCode,
        'ms'     => $ms,
    ];

    if ($statusCode !== 200) {
        throw new RuntimeException("HTTP $statusCode: $responseBody");
    }

    return $responseBody ? json_decode($responseBody, true) : [];
}

function writeTimingReport(array $httpStats, int $totalMs, string $outputDir): void
{
    $sep  = str_repeat('-', 60);
    $sep2 = str_repeat('=', 60);

    $lines = [
        $sep2,
        'Timing Report  ' . date('Y-m-d H:i:s'),
        $sep2,
        '',
        $sep,
        'Individual HTTP calls:',
        $sep,
    ];

    foreach ($httpStats['calls'] as $call) {
        $lines[] = sprintf(
            '  #%-3d GET  HTTP %-3d  %6d ms  %s',
            $call['seq'],
            $call['status'],
            $call['ms'],
            $call['url']
        );
    }

    $c = $httpStats['GET']['count'];
    if ($c > 0) {
        $t   = $httpStats['GET']['total_ms'];
        $avg = (int) round($t / $c);
        $lines[] = '';
        $lines[] = $sep;
        $lines[] = 'Totals:';
        $lines[] = $sep;
        $lines[] = sprintf('  GET    calls: %3d  total: %6d ms  avg: %5d ms', $c, $t, $avg);
    }

    $lines[] = '';
    $lines[] = $sep2;
    $lines[] = sprintf('  Total end-to-end : %d ms', $totalMs);
    $lines[] = $sep2;

    @mkdir($outputDir, 0755, true);
    $fileName = 'timing_' . date('Ymd_His') . '.txt';
    file_put_contents($outputDir . '/' . $fileName, implode("\n", $lines) . "\n");
    echo "Timing report saved to $fileName\n";
}

// ---------------------------------------------------------------------------
// Config
// ---------------------------------------------------------------------------

function loadConfig(): array
{
    $configPath = __DIR__ . '/config.json';
    if (!file_exists($configPath)) {
        return [];
    }
    return json_decode(file_get_contents($configPath), true) ?? [];
}

// ---------------------------------------------------------------------------
// Log file — all echo output is written to file instead of screen
// ---------------------------------------------------------------------------

@mkdir(__DIR__ . '/results', 0755, true);
$logPath = __DIR__ . '/results/run_' . date('Ymd_His') . '.log';
$logFh   = fopen($logPath, 'w');

ob_start(function (string $buffer) use ($logFh): string {
    fwrite($logFh, $buffer);
    return '';
});

register_shutdown_function(function () use ($logFh, $logPath): void {
    ob_end_flush();
    fclose($logFh);
    fwrite(STDOUT, "Log: {$logPath}\n");
});

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

$totalStart = microtime(true);

try {
    $config = loadConfig();

    $defaultFromDate = '2026-02-01';
    $defaultToDate   = date('Y-m-d', strtotime('+1 day'));

    $queryParams = array_filter([
        'access_token' => $accessToken,
        'from_date'    => $config['from_date'] ?? $defaultFromDate,
        'to_date'      => $config['to_date']   ?? $defaultToDate,
        'services'     => $config['services']  ?? null,
    ], fn($v) => $v !== null);

    $resp = requestJson('https://api.data365.co/v1.1/stats/usage', $queryParams);
    echo json_encode($resp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    $totalMs = (int) round((microtime(true) - $totalStart) * 1000);
    writeTimingReport($httpStats, $totalMs, __DIR__ . '/results');
} catch (RuntimeException $e) {
    fwrite(STDERR, "\033[31mError:\033[0m " . $e->getMessage() . "\n");
    exit(1);
}
