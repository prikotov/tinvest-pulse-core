<?php
/**
 * Офлайн-тесты tinvest-pulse-core: scripts/feed.php — разбор ленты и CLI-контракт.
 * Сеть не трогают. Запуск: php tests/scripts/feed.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/PulseClient.php';

$skill = dirname(__DIR__, 2);
$fixture = (string)file_get_contents($skill . '/tests/fixtures/feed_sber.json');
check($fixture !== '', 'fixture ленты прочитана');
$payload = PulseClient::decodePayload($fixture);
check(is_array($payload), 'fixture ленты — ответ API со status Ok');
check(count($payload['items'] ?? []) === 2, 'feed: два элемента в фикстуре');
check(($payload['hasNext'] ?? false) === true, 'feed: hasNext');
check(is_int($payload['nextCursor'] ?? null), 'feed: nextCursor — целое');

// Разбор элемента ленты: текст лежит в content.text, поле text пустое
$p = PulseClient::parsePost($payload['items'][0]);
check($p['id'] !== '', 'feed: id поста');
check($p['author'] === 'sirotanya', 'feed: автор');
check($p['inserted'] === '2026-12-02T07:08:00.580Z', 'feed: дата UTC ISO');
check(str_starts_with($p['text'], '**Каждый инвестор'), 'feed: текст взят из content.text');
check($p['likes'] === 0 && $p['comments_count'] === 0, 'feed: счётчики ленты');
check(array_column($p['instruments'], 'ticker') === ['BRK.B', 'GS', 'MSFT', 'SBER', 'TMON@', 'TMOS@'], 'feed: тикеры инструментов');
check($p['instruments'][0]['brief_name'] !== '', 'feed: краткое имя инструмента');
check(is_float($p['instruments'][0]['last_price']), 'feed: цена инструмента — число');
check(str_contains($p['url'], '/invest/social/profile/sirotanya/' . $p['id'] . '/'), 'feed: url поста');

// Кастеги {$TICKER} из текста второго элемента
$p2 = PulseClient::parsePost($payload['items'][1]);
check(in_array('MXZ6', $p2['cashtags'], true), 'feed: кастег {$MXZ6} из текста');
check($p2['author'] === 'Catpain007', 'feed: автор второго элемента');

// Хэштег: заголовок → id из состояния серверной страницы
$tagHtml = (string)file_get_contents($skill . '/tests/fixtures/hashtag_disclosure.html');
check($tagHtml !== '', 'fixture страницы хэштега прочитана');
check(PulseClient::hashtagIdByTitle($tagHtml, 'disclosure') === '02980329-eabb-4279-b1b5-d98b6548783d', 'feed: хэштег disclosure → id');
check(PulseClient::hashtagIdByTitle($tagHtml, 'нет_такого') === null, 'feed: неизвестный хэштег → null');
check(PulseClient::hashtagIdByTitle('<html></html>', 'disclosure') === null, 'feed: страница без состояния → null');

// CLI-контракт: отказ до обращения к сети
exec('php ' . escapeshellarg($skill . '/scripts/feed.php') . ' 2>/dev/null', $o, $rc);
check($rc === 1, 'feed.php без опций: код выхода 1');
check(str_contains(implode("\n", $o), '"ok": false'), 'feed.php без опций: JSON ok=false');

exec('php ' . escapeshellarg($skill . '/scripts/feed.php') . ' --ticker "bad ticker" 2>/dev/null', $o2, $rc2);
check($rc2 === 1, 'feed.php с плохим тикером: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/feed.php') . ' --ticker SBER --hashtag disclosure 2>/dev/null', $o3, $rc3);
check($rc3 === 1, 'feed.php с двумя источниками: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/feed.php') . ' --ticker SBER --pages 99 2>/dev/null', $o4, $rc4);
check($rc4 === 1, 'feed.php с pages=99: код выхода 1');

testFinish('scripts/feed');
