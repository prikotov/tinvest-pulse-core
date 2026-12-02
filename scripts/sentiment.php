<?php
/**
 * tinvest-pulse-core / sentiment — числовые метрики настроения по текстам Пульса.
 *
 * php scripts/sentiment.php --ticker SBER [--pages 2]
 * php scripts/sentiment.php --id UUID [--comments 2]
 * php scripts/sentiment.php --file /path/pulse.json
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/PulseClient.php';

$usage = 'php scripts/sentiment.php (--ticker SBER | --id UUID | --file PATH) [--pages 1..10] [--comments 1..10]';
[$pos, $opt] = PulseClient::argv($argv, []);
if ($pos !== []) {
    PulseClient::fail('sentiment.php не принимает позиционные аргументы', ['usage' => $usage]);
}
$ticker = PulseClient::optString($opt, 'ticker');
$id = PulseClient::optString($opt, 'id');
$file = PulseClient::optString($opt, 'file');
$sources = array_filter([$ticker, $id, $file], static fn($v) => $v !== null);
if (count($sources) !== 1) {
    PulseClient::fail('нужна ровно одна опция источника: --ticker, --id или --file', ['usage' => $usage]);
}
$pages = PulseClient::optInt($opt, 'pages', 1, 1, 10);
$commentPages = PulseClient::optInt($opt, 'comments', 1, 1, 10);

if ($ticker !== null) {
    // Тексты — посты ленты тикера.
    if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,19}$~', $ticker) !== 1) {
        PulseClient::fail("--ticker: ожидался тикер вида SBER, получено «{$ticker}»", ['usage' => $usage]);
    }
    $posts = [];
    $seen = [];
    $cursor = null;
    $hasNext = true;
    for ($i = 0; $i < $pages && $hasNext; $i++) {
        $params = ['limit' => 30];
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $url = PulseClient::apiUrl('post/instrument/' . rawurlencode($ticker), $params);
        $r = PulseClient::fetchSlow($url);
        if ($r['status'] !== 200) {
            PulseClient::fail('лента: HTTP ' . $r['status'], ['url' => $url]);
        }
        $payload = PulseClient::decodePayload($r['body']);
        if ($payload === null) {
            PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $url]);
        }
        foreach (($payload['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $post = PulseClient::parsePost($item);
            if ($post['id'] === '' || isset($seen[$post['id']])) {
                continue;
            }
            $seen[$post['id']] = true;
            $posts[] = $post;
        }
        $hasNext = ($payload['hasNext'] ?? false) === true;
        $cursor = $payload['nextCursor'] ?? null;
    }
    $items = $posts;
    $source = 't-invest pulse api (посты ленты тикера)';
} elseif ($id !== null) {
    // Тексты — комментарии поста.
    if (preg_match('~^[0-9a-fA-F-]{36}$~', $id) !== 1) {
        PulseClient::fail("--id: ожидался UUID поста, получено «{$id}»", ['usage' => $usage]);
    }
    $id = mb_strtolower($id);
    $items = [];
    $seen = [];
    $cursor = null;
    $hasNext = true;
    for ($i = 0; $i < $commentPages && $hasNext; $i++) {
        $params = ['limit' => 30];
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $url = PulseClient::apiUrl("post/{$id}/comment", $params);
        $r = PulseClient::fetchSlow($url);
        if ($r['status'] !== 200) {
            PulseClient::fail('комментарии: HTTP ' . $r['status'], ['url' => $url]);
        }
        $payload = PulseClient::decodePayload($r['body']);
        if ($payload === null) {
            PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $url]);
        }
        foreach (($payload['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $c = PulseClient::parseComment($item);
            if ($c['id'] === '' || isset($seen[$c['id']])) {
                continue;
            }
            $seen[$c['id']] = true;
            $items[] = $c;
        }
        $hasNext = ($payload['hasNext'] ?? false) === true;
        $cursor = $payload['nextCursor'] ?? null;
    }
    $source = 't-invest pulse api (комментарии поста)';
} else {
    // Офлайн: сохранённый JSON — вывод feed.php (posts) или post.php (comments).
    $raw = @file_get_contents((string)$file);
    if ($raw === false) {
        PulseClient::fail("не смог прочитать файл «{$file}»");
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        PulseClient::fail("файл «{$file}» — не JSON");
    }
    $items = [];
    foreach (['comments', 'posts'] as $key) {
        foreach ((array)($data[$key] ?? []) as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }
    }
    if ($items === []) {
        PulseClient::fail("в файле «{$file}» нет ни posts, ни comments");
    }
    $source = 'файл: ' . $file;
}

PulseClient::emit([
    'ok' => true,
    'source' => $source,
    'ticker' => $ticker,
    'post_id' => $id,
    'items_fetched' => count($items),
    'sentiment' => PulseClient::sentiment($items),
]);
