<?php
/**
 * tinvest-pulse-core / post — пост Пульса с комментариями: текст, реакции, ветка.
 *
 * php scripts/post.php --id UUID [--comments 2] [--max-text 600] [--sentiment]
 * php scripts/post.php --url https://www.tbank.ru/invest/social/profile/{nick}/{uuid}/
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/PulseClient.php';

$usage = 'php scripts/post.php (--id UUID | --url https://www.tbank.ru/invest/social/profile/{nick}/{uuid}/) [--comments 1..10] [--cursor N] [--max-text 600] [--sentiment]';
[$pos, $opt] = PulseClient::argv($argv, ['sentiment']);
if ($pos !== []) {
    PulseClient::fail('post.php не принимает позиционные аргументы', ['usage' => $usage]);
}
$id = PulseClient::optString($opt, 'id');
$url = PulseClient::optString($opt, 'url');
if (($id === null) === ($url === null)) {
    PulseClient::fail('нужна ровно одна опция: --id или --url', ['usage' => $usage]);
}
if ($url !== null) {
    $id = PulseClient::extractPostId($url);
    if ($id === null) {
        PulseClient::fail("--url: не нашёл идентификатор поста в адресе «{$url}»", ['usage' => $usage]);
    }
} elseif (preg_match('~^[0-9a-fA-F-]{36}$~', $id) !== 1) {
    PulseClient::fail("--id: ожидался UUID поста, получено «{$id}»", ['usage' => $usage]);
}
$id = mb_strtolower($id);
$commentPages = PulseClient::optInt($opt, 'comments', 1, 1, 10);
$cursor = PulseClient::optInt($opt, 'cursor', 1);
$maxText = PulseClient::optInt($opt, 'max-text', 0, 600);
$withSentiment = PulseClient::optFlag($opt, 'sentiment');

$postUrl = PulseClient::apiUrl("post/{$id}");
$r = PulseClient::fetchSlow($postUrl);
if ($r['status'] !== 200) {
    PulseClient::fail('пост: HTTP ' . $r['status'], ['url' => $postUrl]);
}
$payload = PulseClient::decodePayload($r['body']);
if ($payload === null) {
    PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $postUrl]);
}
$post = PulseClient::parsePost($payload);
$post['text'] = PulseClient::clampText($post['text'], $maxText);

$comments = [];
$seen = [];
$urls = [$postUrl];
$hasNext = true;
for ($i = 0; $i < $commentPages && $hasNext; $i++) {
    $params = ['limit' => 30];
    if ($cursor !== null) {
        $params['cursor'] = $cursor;
    }
    $url = PulseClient::apiUrl("post/{$id}/comment", $params);
    $urls[] = $url;
    $r = PulseClient::fetchSlow($url);
    if ($r['status'] !== 200) {
        PulseClient::fail('комментарии: HTTP ' . $r['status'], ['url' => $url]);
    }
    $cPayload = PulseClient::decodePayload($r['body']);
    if ($cPayload === null) {
        PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $url]);
    }
    foreach (($cPayload['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $c = PulseClient::parseComment($item);
        if ($c['id'] === '' || isset($seen[$c['id']])) {
            continue;
        }
        $seen[$c['id']] = true;
        $c['text'] = PulseClient::clampText($c['text'], $maxText);
        $comments[] = $c;
    }
    $hasNext = ($cPayload['hasNext'] ?? false) === true;
    $cursor = $cPayload['nextCursor'] ?? null;
}

usort($comments, static fn(array $a, array $b): int => ($a['inserted'] ?? '') <=> ($b['inserted'] ?? ''));

$out = [
    'ok' => true,
    'source' => 't-invest pulse api (post)',
    'urls' => $urls,
    'post' => $post,
    'comments_meta' => ['has_next' => $hasNext, 'next_cursor' => $cursor],
    'comments_fetched' => count($comments),
    'comments' => $comments,
];
if ($withSentiment) {
    $out['sentiment'] = PulseClient::sentiment($comments);
}
PulseClient::emit($out);
