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
// Stats & usage tracking
// ---------------------------------------------------------------------------

function fetchStatsSnapshot(string $accessToken, string $service): ?array
{
    try {
        $resp = requestJson('GET', 'https://api.data365.co/v1.1/stats/usage', [
            'access_token' => $accessToken,
            'from_date'    => date('Y-m-d', strtotime('-1 month')),
            'to_date'      => date('Y-m-d', strtotime('+1 day')),
        ]);
        return $resp['data']['services'][$service]['summary'] ?? ['total_credits' => 0, 'total_tasks_finished' => 0];
    } catch (RuntimeException) {
        return null;
    }
}

function appendUsageRecord(string $platform, array $record): void
{
    $dir = __DIR__ . '/../../usages';
    @mkdir($dir, 0755, true);
    $path     = $dir . '/' . $platform . '_api_usage.json';
    $existing = file_exists($path) ? (json_decode(file_get_contents($path), true) ?? []) : [];
    $existing[] = $record;
    file_put_contents($path, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

function callApi1PostUpdate(string $basePath, array $commonQueryParams): void
{
    $result = requestJson('POST', $basePath . '/update', $commonQueryParams, null, [202]);
    echo "API 1 result:\n";
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function callApi2CheckStatus(string $basePath, array $commonQueryParams): string
{
    $apiCallNumber = 0;

    while ($apiCallNumber <= 1000) {
        $statusResp = requestJson('GET', $basePath . '/update', $commonQueryParams);
        $status     = $statusResp['data']['status'] ?? null;
        echo "API 2 status: $status\n";

        if ($status === 'created' || $status === 'pending') {
            $apiCallNumber++;
            sleep(5);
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

function callApi3FetchPosts(string $basePath, array $commonQueryParams): void
{
    global $httpStats;
    $resp  = requestJson('GET', $basePath . '/posts', $commonQueryParams);
    $items = $resp['data']['items'] ?? [];
    $httpStats['result'] = array_map(fn($item) => [
        'id'         => $item['id'],
        'text'       => $item['text'] ?? null,
        'created_at' => $item['created_time'] ?? null,
        'url'        => 'https://www.facebook.com/' . ($item['author_username'] ?? '') . '/posts/' . ($item['id'] ?? ''),
    ], $items);
}

// ---------------------------------------------------------------------------
// Log file — all echo output is written to file instead of screen
// ---------------------------------------------------------------------------

$runDir = __DIR__ . '/results/' . date('Ymd_His');
@mkdir($runDir, 0755, true);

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

$batchStartAt = date('Y-m-d H:i:s');
$batchStart   = microtime(true);
$statsBefore  = fetchStatsSnapshot($accessToken, 'facebook');
$clipResults  = [];

foreach ($clips as $clip) {
    $clipId         = $clip['id'];
    $clipStartedAt  = date('Y-m-d H:i:s');
    $clipTotalStart = microtime(true);
    $allPosts       = [];
    $keywordResults = [];

    echo "\n" . str_repeat('=', 60) . "\n";
    echo "Clip #{$clipId} | Keywords: " . implode(', ', $clip['keywords']) . "\n";
    echo str_repeat('=', 60) . "\n";

    foreach ($clip['keywords'] as $keyword) {
        echo "\n  [Keyword: {$keyword}]\n";

        $httpStats         = ['result' => null];
        $basePath          = 'https://api.data365.co/v1.1/facebook/search/' . rawurlencode($keyword) . '/posts/latest';
        $commonQueryParams = [
            'access_token' => $accessToken,
            'max_posts'    => 100,
            'from_date'    => date('Y-m-d', strtotime('-1 month')),
            'to_date'      => date('Y-m-d', strtotime('now')),
        ];
        $kwStart  = microtime(true);
        $kwStatus = 'error';

        try {
            if (!$skipPostApi) {
                callApi1PostUpdate($basePath, $commonQueryParams);
            } else {
                echo "  Skipping API 1 (post update) due to --skip-post-api flag.\n";
            }
            $kwStatus = callApi2CheckStatus($basePath, $commonQueryParams);
            if ($kwStatus === 'finished') {
                callApi3FetchPosts($basePath, $commonQueryParams);
            }
        } catch (RuntimeException $e) {
            fwrite(STDERR, "\033[31mError [#{$clipId}: {$keyword}]:\033[0m " . $e->getMessage() . "\n");
        } finally {
            $kwMs = (int) round((microtime(true) - $kwStart) * 1000);
            foreach ($httpStats['result'] ?? [] as $post) {
                $allPosts[$post['id']] = $post;
            }
            $keywordResults[] = ['keyword' => $keyword, 'status' => $kwStatus, 'total_ms' => $kwMs, 'result_count' => count($httpStats['result'] ?? [])];
        }
    }

    $clipTotalMs = (int) round((microtime(true) - $clipTotalStart) * 1000);
    $mergedPosts = array_values($allPosts);
    $httpStats   = ['result' => $mergedPosts];
    $clipStatus  = count(array_filter($keywordResults, fn($r) => $r['status'] === 'finished')) > 0 ? 'finished' : 'error';
    $logParams   = ['keywords' => $clip['keywords'], 'search_type' => 'latest', 'max_posts' => 100];

    echo "  → Merged " . count($mergedPosts) . " posts from " . count($clip['keywords']) . " keyword(s)\n";
    writeConsolidatedResult(
        $httpStats, $logParams, 'facebook', $clipId, implode(', ', $clip['keywords']),
        $clipStartedAt, $clipTotalMs, $runDir
    );
    $clipResults[] = ['clip_id' => $clipId, 'keywords' => $clip['keywords'], 'status' => $clipStatus, 'total_ms' => $clipTotalMs, 'result_count' => count($mergedPosts), 'keyword_results' => $keywordResults];
}

$batchTotalMs = (int) round((microtime(true) - $batchStart) * 1000);
$statsAfter    = fetchStatsSnapshot($accessToken, 'facebook');
$creditsUsed   = ($statsAfter['total_credits'] ?? 0) - ($statsBefore['total_credits'] ?? 0);
$tasksFinished = ($statsAfter['total_tasks_finished'] ?? 0) - ($statsBefore['total_tasks_finished'] ?? 0);
appendUsageRecord('facebook', [
    'run_at'          => $batchStartAt,
    'total_ms'        => $batchTotalMs,
    'clips_processed' => count($clips),
    'credits_used'    => $creditsUsed,
    'tasks_finished'  => $tasksFinished,
    'stats_before'    => $statsBefore,
    'stats_after'     => $statsAfter,
    'clip_results'    => $clipResults,
]);
echo "Credits used this batch: {$creditsUsed} (tasks: {$tasksFinished})\n";
echo "Usage appended to usages/facebook_api_usage.json\n";
file_put_contents(
    $runDir . '/summary.json',
    json_encode([
        'platform'             => 'facebook',
        'run_at'               => $batchStartAt,
        'total_ms'             => $batchTotalMs,
        'clips_processed'      => count($clipResults),
        'total_credits_used'   => $creditsUsed,
        'total_tasks_finished' => $tasksFinished,
        'clip_results'         => $clipResults,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);
echo "Summary saved to summary.json\n";
