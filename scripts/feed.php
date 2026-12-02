<?php
/**
 * tinvest-pulse-core / feed — лента Пульса по тикеру или хэштегу: посты, реакции.
 *
 * php scripts/feed.php --ticker SBER [--pages 2] [--max-text 600] [--sentiment]
 * php scripts/feed.php --hashtag disclosure [--pages 2]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/PulseClient.php';

$usage = 'php scripts/feed.php (--ticker SBER | --hashtag TITLE_OR_UUID) [--pages 1..10] [--cursor N] [--max-text 600] [--sentiment]';
[$pos, $opt] = PulseClient::argv($argv, ['sentiment']);
if ($pos !== []) {
    PulseClient::fail('feed.php не принимает позиционные аргументы', ['usage' => $usage]);
}
$ticker = PulseClient::optString($opt, 'ticker');
$hashtag = PulseClient::optString($opt, 'hashtag');
if (($ticker === null) === ($hashtag === null)) {
    PulseClient::fail('нужна ровно одна опция источника: --ticker или --hashtag', ['usage' => $usage]);
}
$pages = PulseClient::optInt($opt, 'pages', 1, 1, 10);
$cursor = PulseClient::optInt($opt, 'cursor', 1);
$maxText = PulseClient::optInt($opt, 'max-text', 0, 600);
$withSentiment = PulseClient::optFlag($opt, 'sentiment');

if ($ticker !== null) {
    if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,19}$~', $ticker) !== 1) {
        PulseClient::fail("--ticker: ожидался тикер вида SBER, получено «{$ticker}»", ['usage' => $usage]);
    }
    $path = 'post/instrument/' . rawurlencode($ticker);
    $sourceLabel = 't-invest pulse api (post/instrument)';
} else {
    if (preg_match('~^[0-9a-fA-F-]{36}$~', $hashtag) === 1) {
        $hashtagId = mb_strtolower($hashtag);
    } elseif (preg_match('~^[A-Za-z0-9_а-яА-ЯёЁ-]{1,64}$~u', $hashtag) === 1) {
        // Заголовок хэштега → id из состояния серверной страницы /invest/social/hashtag/{title}/.
        $pageUrl = PulseClient::webBase() . '/invest/social/hashtag/' . rawurlencode($hashtag) . '/';
        $r = PulseClient::fetchSlow($pageUrl);
        if ($r['status'] !== 200) {
            PulseClient::fail('страница хэштега: HTTP ' . $r['status'], ['url' => $pageUrl]);
        }
        $hashtagId = PulseClient::hashtagIdByTitle($r['body'], $hashtag);
        if ($hashtagId === null || $hashtagId === '') {
            PulseClient::fail("хэштег «{$hashtag}» не найден на странице", ['url' => $pageUrl]);
        }
    } else {
        PulseClient::fail("--hashtag: ожидался заголовок вида disclosure или UUID, получено «{$hashtag}»", ['usage' => $usage]);
    }
    $path = 'post/hashtag/' . $hashtagId;
    $sourceLabel = 't-invest pulse api (post/hashtag)';
}

$posts = [];
$seen = [];
$urls = [];
$hasNext = true;
for ($i = 0; $i < $pages && $hasNext; $i++) {
    $params = ['limit' => 30];
    if ($cursor !== null) {
        $params['cursor'] = $cursor;
    }
    $url = PulseClient::apiUrl($path, $params);
    $urls[] = $url;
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
        $post['text'] = PulseClient::clampText($post['text'], $maxText);
        $posts[] = $post;
    }
    $hasNext = ($payload['hasNext'] ?? false) === true;
    $cursor = $payload['nextCursor'] ?? null;
}

usort($posts, static fn(array $a, array $b): int => ($b['inserted'] ?? '') <=> ($a['inserted'] ?? ''));

$out = [
    'ok' => true,
    'source' => $sourceLabel,
    'ticker' => $ticker,
    'hashtag' => $hashtag,
    'urls' => $urls,
    'posts_meta' => ['has_next' => $hasNext, 'next_cursor' => $cursor],
    'posts_fetched' => count($posts),
    'posts' => $posts,
];
if ($withSentiment) {
    $out['sentiment'] = PulseClient::sentiment($posts);
}
PulseClient::emit($out);
