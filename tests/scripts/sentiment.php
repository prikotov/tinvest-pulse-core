<?php
/**
 * Офлайн-тесты tinvest-pulse-core: scripts/sentiment.php — метрики и CLI-контракт.
 * Сеть не трогают (проверяется и режим --file). Запуск: php tests/scripts/sentiment.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/PulseClient.php';

$skill = dirname(__DIR__, 2);

// Метрики по комментариям фикстуры: 3 автора, лайки 61+2+2
$cFixture = (string)file_get_contents($skill . '/tests/fixtures/post_cf4fdee1_comments.json');
$cPayload = PulseClient::decodePayload($cFixture);
$comments = array_map([PulseClient::class, 'parseComment'], $cPayload['items']);
$s = PulseClient::sentiment($comments);
check($s['comments'] === 3, 'sentiment: три текста');
check($s['authors'] === 3, 'sentiment: три автора');
check(($s['activity_by_day']['2024-11-18'] ?? 0) === 3, 'sentiment: активность по дням');
check($s['rating_sum'] === 65, 'sentiment: сумма лайков 61+2+2');
check(abs((float)$s['rating_avg'] - 21.67) < 0.01, 'sentiment: средние лайки');
check($s['rating_comments'] === 3, 'sentiment: число оценённых текстов');
check($s['lexicon']['tone_index'] === null || abs((float)$s['lexicon']['tone_index']) <= 1, 'sentiment: tone_index в диапазоне');
check(is_int($s['lexicon']['bull_hits']) && is_int($s['lexicon']['bear_hits']), 'sentiment: счётчики лексикона');
check(array_key_exists('buy_mentions', $s['actions']) && array_key_exists('sell_mentions', $s['actions']), 'sentiment: слова действий');

// Метрики по постам фикстуры ленты (тексты в content.text, лайки в likes)
$fixture = (string)file_get_contents($skill . '/tests/fixtures/feed_sber.json');
$payload = PulseClient::decodePayload($fixture);
$posts = array_map([PulseClient::class, 'parsePost'], $payload['items']);
$sp = PulseClient::sentiment($posts);
check($sp['comments'] === 2, 'sentiment: два поста разобраны');
check($sp['rating_sum'] === 0, 'sentiment: сумма лайков постов фикстуры');

// Режим --file работает без сети: сохранённый JSON (вывод feed.php/post.php)
$tmp = tempnam(sys_get_temp_dir(), 'pulse-test-');
file_put_contents($tmp, json_encode([
    'comments' => [
        ['text' => 'растёт и радует, докупаю', 'author' => 'a', 'likes' => 3, 'inserted' => '2026-12-01T10:00:00.000Z'],
        ['text' => 'падает, продал всё', 'author' => 'b', 'likes' => 1, 'inserted' => '2026-12-02T10:00:00.000Z'],
    ],
], JSON_UNESCAPED_UNICODE));
exec('php ' . escapeshellarg($skill . '/scripts/sentiment.php') . ' --file ' . escapeshellarg($tmp) . ' 2>/dev/null', $o, $rc);
unlink($tmp);
check($rc === 0, 'sentiment.php --file: код выхода 0');
$out = implode("\n", $o);
check(str_contains($out, '"ok": true'), 'sentiment.php --file: JSON ok=true');
check(str_contains($out, '"comments": 2'), 'sentiment.php --file: два текста');
check(str_contains($out, '"bull_hits"'), 'sentiment.php --file: лексикон в выводе');

// CLI-контракт: отказы
exec('php ' . escapeshellarg($skill . '/scripts/sentiment.php') . ' 2>/dev/null', $o2, $rc2);
check($rc2 === 1, 'sentiment.php без источника: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/sentiment.php') . ' --ticker SBER --id cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0 2>/dev/null', $o3, $rc3);
check($rc3 === 1, 'sentiment.php с двумя источниками: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/sentiment.php') . ' --file /no/such/file.json 2>/dev/null', $o4, $rc4);
check($rc4 === 1, 'sentiment.php с несуществующим файлом: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/sentiment.php') . ' --ticker "bad ticker" 2>/dev/null', $o5, $rc5);
check($rc5 === 1, 'sentiment.php с плохим тикером: код выхода 1');

testFinish('scripts/sentiment');
