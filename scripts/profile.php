<?php
/**
 * tinvest-pulse-core / profile — профиль автора Пульса и его публикации.
 *
 * php scripts/profile.php --nickname NAME [--pages 1..5] [--max-text 600]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/PulseClient.php';

$usage = 'php scripts/profile.php --nickname NAME [--pages 1..5] [--cursor N] [--max-text 600]';
[$pos, $opt] = PulseClient::argv($argv, []);
if ($pos !== []) {
    PulseClient::fail('profile.php не принимает позиционные аргументы', ['usage' => $usage]);
}
$nickname = PulseClient::requireOpt($opt, 'nickname', $usage);
if (preg_match('~^[A-Za-z0-9_.-]{1,64}$~', $nickname) !== 1) {
    PulseClient::fail("--nickname: ожидался ник вида Pulse_Official, получено «{$nickname}»", ['usage' => $usage]);
}
$pages = PulseClient::optInt($opt, 'pages', 1, 1, 5);
$cursor = PulseClient::optInt($opt, 'cursor', 1);
$maxText = PulseClient::optInt($opt, 'max-text', 0, 600);

$infoUrl = PulseClient::apiUrl('profile/nickname/' . rawurlencode($nickname));
$r = PulseClient::fetchSlow($infoUrl);
if ($r['status'] !== 200) {
    PulseClient::fail('профиль: HTTP ' . $r['status'], ['url' => $infoUrl]);
}
$payload = PulseClient::decodePayload($r['body']);
if ($payload === null) {
    PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $infoUrl]);
}
$profile = PulseClient::parseProfile($payload);
if ($profile['id'] === '') {
    PulseClient::fail("профиль «{$nickname}» не найден", ['url' => $infoUrl]);
}

$posts = [];
$seen = [];
$urls = [$infoUrl];
$hasNext = true;
for ($i = 0; $i < $pages && $hasNext; $i++) {
    $params = ['limit' => 30];
    if ($cursor !== null) {
        $params['cursor'] = $cursor;
    }
    $url = PulseClient::apiUrl('profile/' . $profile['id'] . '/post', $params);
    $urls[] = $url;
    $r = PulseClient::fetchSlow($url);
    if ($r['status'] !== 200) {
        PulseClient::fail('публикации профиля: HTTP ' . $r['status'], ['url' => $url]);
    }
    $pPayload = PulseClient::decodePayload($r['body']);
    if ($pPayload === null) {
        PulseClient::fail(PulseClient::apiError($r['body']), ['url' => $url]);
    }
    foreach (($pPayload['items'] ?? []) as $item) {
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
    $hasNext = ($pPayload['hasNext'] ?? false) === true;
    $cursor = $pPayload['nextCursor'] ?? null;
}

usort($posts, static fn(array $a, array $b): int => ($b['inserted'] ?? '') <=> ($a['inserted'] ?? ''));

PulseClient::emit([
    'ok' => true,
    'source' => 't-invest pulse api (profile)',
    'urls' => $urls,
    'profile' => $profile,
    'posts_meta' => ['has_next' => $hasNext, 'next_cursor' => $cursor],
    'posts_fetched' => count($posts),
    'posts' => $posts,
]);
