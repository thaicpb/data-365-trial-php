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
    'result' => null,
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
 * @param  int[]  $okStatuses
 * @return array<mixed>
 */
function requestJson(string $method, string $url, array $query = [], ?array $body = null, array $okStatuses = [200]): array
{
    $fullUrl = buildUrl($url, $query);

    $options = [
        'http_errors' => false,
        'headers'     => [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ],
    ];

    if ($body !== null) {
        $options['json'] = $body;
    }

    $client   = new \GuzzleHttp\Client();
    $response = $client->request($method, $fullUrl, $options);

    $statusCode   = $response->getStatusCode();
    $responseBody = (string) $response->getBody();
    $decoded      = $responseBody ? json_decode($responseBody, true) : null;

    if (!in_array($statusCode, $okStatuses, true)) {
        throw new RuntimeException("HTTP $statusCode: $responseBody");
    }

    return $decoded ?? [];
}

// ---------------------------------------------------------------------------
// Utilities
// ---------------------------------------------------------------------------

function writeConsolidatedResult(
    array  $httpStats,
    array  $queryParams,
    string $platform,
    string $clipId,
    string $keyword,
    string $startedAt,
    int    $totalMs,
    string $outputDir
): void {
    $data = [
        'platform'     => $platform,
        'clip_id'      => $clipId,
        'keyword'      => $keyword,
        'started_at'   => $startedAt,
        'total_ms'     => $totalMs,
        'query_params' => $queryParams,
        'result'       => $httpStats['result'],
    ];

    @mkdir($outputDir, 0755, true);
    $fileName = 'result_' . $clipId . '_' . date('Ymd_His') . '.json';
    file_put_contents(
        $outputDir . '/' . $fileName,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    echo "Result saved to $fileName\n";
}

// ---------------------------------------------------------------------------
// Clips (from CSV)
// ---------------------------------------------------------------------------

/**
 * @return array<array{id: string, keywords: string[]}>
 */
function loadClips(string $csvPath): array
{
    if (!file_exists($csvPath)) {
        throw new RuntimeException("Missing clips.csv at $csvPath");
    }

    $clips  = [];
    $handle = fopen($csvPath, 'r');

    fgetcsv($handle); // skip header row

    while (($row = fgetcsv($handle)) !== false) {
        if (count($row) < 2 || trim($row[1]) === '') {
            continue;
        }
        $id       = trim($row[0]);
        $keywords = array_values(array_filter(
            array_map('trim', explode(',', $row[1])),
            fn($k) => $k !== ''
        ));
        if ($id !== '' && !empty($keywords)) {
            $clips[] = ['id' => $id, 'keywords' => $keywords];
        }
    }

    fclose($handle);
    return $clips;
}

// ---------------------------------------------------------------------------
// API calls
// ---------------------------------------------------------------------------

function callApi1PostUpdate(array $queryParams): void
{
    $result = requestJson('POST', 'https://api.data365.co/v1.1/instagram/search/post/update', $queryParams, null, [202]);
    echo "API 1 result:\n";
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function callApi2CheckStatus(array $queryParams): string
{
    $apiCallNumber = 0;

    while ($apiCallNumber <= 1000) {
        $statusResp = requestJson('GET', 'https://api.data365.co/v1.1/instagram/search/post/update', $queryParams);
        $status     = $statusResp['data']['status'] ?? null;
        echo "API 2 status: $status\n";

        if ($status === 'created' || $status === 'pending') {
            $apiCallNumber++;
            sleep(1);
            continue;
        }

        if (in_array($status, ['finished', 'fail', 'canceled'], true)) {
            return $status;
        }

        if ($status === 'unknown') {
            fwrite(STDERR, "\033[31mInvalid search request\033[0m\n");
            return 'unknown';
        }

        fwrite(STDERR, "Unexpected status: $status\n");
        return 'unexpected';
    }

    return 'unexpected';
}

function callApi3CheckTaskDetail(array $queryParams): bool
{
    $detailResp = requestJson('GET', 'https://api.data365.co/v1.1/instagram/search/post', $queryParams);
    $hasPosts   = (bool) ($detailResp['data']['has_posts'] ?? false);
    echo "API 3 has_posts: " . ($hasPosts ? 'true' : 'false') . "\n";
    return $hasPosts;
}

function callApi4FetchItems(array $queryParams): void
{
    global $httpStats;
    $httpStats['result'] = requestJson('GET', 'https://api.data365.co/v1.1/instagram/search/post/items', $queryParams);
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

$clips       = loadClips(__DIR__ . '/../../clips.csv');
$skipPostApi = in_array('--skip-post-api', $argv ?? [], true);
$runAll      = in_array('--all', $argv ?? [], true);

if (empty($clips)) {
    fwrite(STDERR, "No clips found in clips.csv\n");
    exit(1);
}

if (!$runAll) {
    $clips = [$clips[array_rand($clips)]];
}

echo ($runAll ? "Running all " . count($clips) . " clips" : "Running 1 random clip") . " from clips.csv\n";

foreach ($clips as $clip) {
    $clipId = $clip['id'];

    foreach ($clip['keywords'] as $keyword) {
        echo "\n" . str_repeat('=', 60) . "\n";
        echo "Clip #{$clipId} | Keyword: {$keyword}\n";
        echo str_repeat('=', 60) . "\n";

        $httpStats = [
            'result' => null,
        ];

        $updateParams = [
            'access_token'  => $accessToken,
            'keywords'      => $keyword,
            'max_posts'     => 100,
            'load_comments' => 'false',
            'load_replies'  => 'false',
        ];

        $statusParams = ['access_token' => $accessToken, 'keywords' => $keyword];

        $itemsParams = [
            'access_token'  => $accessToken,
            'keywords'      => $keyword,
            'order_by'      => 'id_desc',
            'max_page_size' => 25,
        ];

        $startedAt  = date('Y-m-d H:i:s');
        $totalStart = microtime(true);

        try {
            if (!$skipPostApi) {
                callApi1PostUpdate($updateParams);
            } else {
                echo "Skipping API 1 (post update) due to --skip-post-api flag.\n";
            }

            $status = callApi2CheckStatus($statusParams);
            if ($status !== 'finished') {
                continue;
            }

            $hasPosts = callApi3CheckTaskDetail($statusParams);
            if (!$hasPosts) {
                echo "No posts found for keyword: {$keyword}. Skipping API 4.\n";
                continue;
            }

            callApi4FetchItems($itemsParams);
        } catch (RuntimeException $e) {
            fwrite(STDERR, "\033[31mError [#{$clipId}: {$keyword}]:\033[0m " . $e->getMessage() . "\n");
        } finally {
            $totalMs = (int) round((microtime(true) - $totalStart) * 1000);
            $logParams = array_diff_key($updateParams, ['access_token' => '']);
            writeConsolidatedResult(
                $httpStats, $logParams, 'instagram', $clipId, $keyword,
                $startedAt, $totalMs, __DIR__ . '/results'
            );
            ob_flush();
        }
    }
}
