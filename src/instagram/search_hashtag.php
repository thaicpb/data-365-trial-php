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
        $ignoreKeywords = isset($row[2]) ? array_values(array_filter(
            array_map('trim', explode(',', $row[2])),
            fn($k) => $k !== ''
        )) : [];
        if ($id !== '' && !empty($keywords)) {
            $clips[] = ['id' => $id, 'keywords' => $keywords, 'ignore_keywords' => $ignoreKeywords];
        }
    }

    fclose($handle);
    return $clips;
}

// ---------------------------------------------------------------------------
// Query builder
// ---------------------------------------------------------------------------

/**
 * Build a search query from include/exclude keyword lists.
 * Same logic as X: quoted terms, OR between groups, - prefix for exclusions.
 *
 * Example:
 *   keywords       = ['ランソン ウィンブルドン', 'ランソンシャンパン']
 *   ignoreKeywords = ['spam']
 *   → ("ランソン" "ウィンブルドン") OR "ランソンシャンパン" -"spam"
 */
function buildHashtagQuery(array $keywords, array $ignoreKeywords = []): string
{
    $toPhrase = function (string $kw): string {
        $words  = array_values(array_filter(
            array_map('trim', explode(' ', $kw)),
            fn($w) => $w !== ''
        ));
        $quoted = array_map(fn($w) => '"' . $w . '"', $words);
        return count($quoted) === 1 ? $quoted[0] : '(' . implode(' ', $quoted) . ')';
    };

    $includeParts = [];
    foreach ($keywords as $kw) {
        $kw = trim($kw);
        if ($kw === '') {
            continue;
        }
        $includeParts[] = $toPhrase($kw);
    }

    $excludeParts = [];
    foreach ($ignoreKeywords as $kw) {
        $kw = trim($kw);
        if ($kw === '') {
            continue;
        }
        $excludeParts[] = '-' . $toPhrase($kw);
    }

    $parts = array_filter(array_merge(
        [implode(' OR ', $includeParts)],
        $excludeParts
    ));

    return implode(' ', $parts);
}

// ---------------------------------------------------------------------------
// API calls — Instagram hashtag search
// ---------------------------------------------------------------------------

function callApi1HashtagUpdate(string $tagId, array $queryParams): void
{
    $url    = 'https://api.data365.co/v1.1/instagram/tag/' . rawurlencode($tagId) . '/update';
    $result = requestJson('POST', $url, $queryParams, null, [202]);
    echo "API 1 result:\n";
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function callApi2HashtagCheckStatus(string $tagId, array $queryParams): string
{
    $url           = 'https://api.data365.co/v1.1/instagram/tag/' . rawurlencode($tagId) . '/update';
    $apiCallNumber = 0;

    while ($apiCallNumber <= 1000) {
        $statusResp = requestJson('GET', $url, $queryParams);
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
            fwrite(STDERR, "\033[31mInvalid hashtag search request\033[0m\n");
            return 'unknown';
        }

        fwrite(STDERR, "Unexpected status: $status\n");
        return 'unexpected';
    }

    return 'unexpected';
}

function callApi3HashtagCheckTaskDetail(string $tagId, array $queryParams): bool
{
    $url        = 'https://api.data365.co/v1.1/instagram/tag/' . rawurlencode($tagId);
    $detailResp = requestJson('GET', $url, $queryParams);
    $hasPosts   = (bool) ($detailResp['data']['has_posts'] ?? false);
    echo "API 3 has_posts: " . ($hasPosts ? 'true' : 'false') . "\n";
    return $hasPosts;
}

function callApi4HashtagFetchPosts(string $tagId, array $queryParams): void
{
    global $httpStats;
    $url   = 'https://api.data365.co/v1.1/instagram/tag/' . rawurlencode($tagId) . '/posts';
    $resp  = requestJson('GET', $url, $queryParams);
    $items = $resp['data']['items'] ?? [];
    $httpStats['result'] = array_map(fn($item) => [
        'id'         => $item['id'],
        'text'       => $item['text'] ?? null,
        'created_at' => $item['created_time'] ?? null,
        'url'        => 'https://www.instagram.com/p/' . ($item['shortcode'] ?? $item['id'] ?? ''),
    ], $items);
}

// ---------------------------------------------------------------------------
// Log file — all echo output is written to file instead of screen
// ---------------------------------------------------------------------------

$runDir = __DIR__ . '/results_hashtag/' . date('Ymd_His');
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
$statsBefore  = fetchStatsSnapshot($accessToken, 'instagram');
$clipResults  = [];

$sortType = 'recent';
$fromDate = date('Y-m-d', strtotime('-1 month'));

foreach ($clips as $clip) {
    $clipId         = $clip['id'];
    $clipQuery      = buildHashtagQuery($clip['keywords'], $clip['ignore_keywords'] ?? []);

    foreach ($clip['keywords'] as $keyword) {
        $tagId = ltrim($keyword, '#'); // strip leading # if present

        echo "\n" . str_repeat('=', 60) . "\n";
        echo "Clip #{$clipId} | Hashtag: #{$tagId}\n";
        if ($clipQuery !== '') {
            echo "Query    : {$clipQuery}\n";
        }
        echo str_repeat('=', 60) . "\n";

        $httpStats = [
            'result' => null,
        ];

        $updateParams = [
            'access_token'  => $accessToken,
            'from_date'     => $fromDate,
            'sort_type'     => $sortType,
            'load_posts'    => 'true',
            'max_posts'     => 100,
            'load_comments' => 'false',
            'load_replies'  => 'false',
        ];

        $statusParams = ['access_token' => $accessToken];

        $postsParams = [
            'access_token'  => $accessToken,
            'sort_type'     => $sortType,
            'from_date'     => $fromDate,
            'order_by'      => 'id_desc',
            'max_page_size' => 100,
        ];
        if ($clipQuery !== '') {
            $postsParams['query'] = $clipQuery;
        }

        $startedAt  = date('Y-m-d H:i:s');
        $totalStart = microtime(true);
        $clipStatus = 'error';

        try {
            if (!$skipPostApi) {
                callApi1HashtagUpdate($tagId, $updateParams);
            } else {
                echo "Skipping API 1 (hashtag update) due to --skip-post-api flag.\n";
            }

            $clipStatus = callApi2HashtagCheckStatus($tagId, $statusParams);
            if ($clipStatus !== 'finished') {
                continue;
            }

            $hasPosts = callApi3HashtagCheckTaskDetail($tagId, $statusParams);
            if (!$hasPosts) {
                echo "No posts found for hashtag: #{$tagId}. Skipping API 4.\n";
                continue;
            }

            callApi4HashtagFetchPosts($tagId, $postsParams);
        } catch (RuntimeException $e) {
            fwrite(STDERR, "\033[31mError [#{$clipId}: #{$tagId}]:\033[0m " . $e->getMessage() . "\n");
        } finally {
            $totalMs   = (int) round((microtime(true) - $totalStart) * 1000);
            $logParams = array_diff_key($updateParams, ['access_token' => '']);
            if ($clipQuery !== '') {
                $logParams['query'] = $clipQuery;
            }
            writeConsolidatedResult(
                $httpStats, $logParams, 'instagram_hashtag', $clipId, $tagId,
                $startedAt, $totalMs, $runDir
            );
            $clipResults[] = ['clip_id' => $clipId, 'hashtag' => $tagId, 'status' => $clipStatus, 'total_ms' => $totalMs, 'result_count' => count($httpStats['result'] ?? [])];
        }
    }
}

$batchTotalMs  = (int) round((microtime(true) - $batchStart) * 1000);
$statsAfter    = fetchStatsSnapshot($accessToken, 'instagram');
$creditsUsed   = ($statsAfter['total_credits'] ?? 0) - ($statsBefore['total_credits'] ?? 0);
$tasksFinished = ($statsAfter['total_tasks_finished'] ?? 0) - ($statsBefore['total_tasks_finished'] ?? 0);
appendUsageRecord('instagram_hashtag', [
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
echo "Usage appended to usages/instagram_hashtag_api_usage.json\n";
file_put_contents(
    $runDir . '/summary.json',
    json_encode([
        'platform'             => 'instagram_hashtag',
        'run_at'               => $batchStartAt,
        'total_ms'             => $batchTotalMs,
        'clips_processed'      => count($clipResults),
        'total_credits_used'   => $creditsUsed,
        'total_tasks_finished' => $tasksFinished,
        'clip_results'         => $clipResults,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);
echo "Summary saved to summary.json\n";
