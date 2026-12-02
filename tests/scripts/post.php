<?php
/**
 * Офлайн-тесты tinvest-pulse-core: scripts/post.php — разбор поста и комментариев, CLI.
 * Сеть не трогают. Запуск: php tests/scripts/post.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/PulseClient.php';

$skill = dirname(__DIR__, 2);

// Пост: счётчики, реакции, текст в поле text
$fixture = (string)file_get_contents($skill . '/tests/fixtures/post_cf4fdee1.json');
check($fixture !== '', 'fixture поста прочитана');
$payload = PulseClient::decodePayload($fixture);
check(is_array($payload), 'fixture поста — ответ API со status Ok');
$p = PulseClient::parsePost($payload);
check($p['id'] === 'cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0', 'post: id поста');
check($p['author'] === 'Pulse_Official', 'post: автор');
check($p['author_id'] === 'e953fa0b-ecf9-4dfa-8432-659d9054472e', 'post: id автора');
check($p['inserted'] === '2024-11-18T08:41:47.976Z', 'post: дата UTC ISO');
check(str_starts_with($p['text'], 'Привет!'), 'post: текст поста');
check($p['likes'] === 239, 'post: лайки');
check($p['comments_count'] === 152, 'post: число комментариев');
check(count($p['reactions']) === 5, 'post: пять типов реакций');
check(($p['reactions'][0]['type'] ?? '') === 'like' && ($p['reactions'][0]['count'] ?? 0) === 172, 'post: реакция like=172');
check($p['images'] === 1, 'post: одно изображение');
check(str_contains($p['url'], '/invest/social/profile/Pulse_Official/cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0/'), 'post: url поста');

// Комментарии: три элемента, текст, лайки
$cFixture = (string)file_get_contents($skill . '/tests/fixtures/post_cf4fdee1_comments.json');
$cPayload = PulseClient::decodePayload($cFixture);
check(is_array($cPayload) && count($cPayload['items'] ?? []) === 3, 'post: три комментария в фикстуре');
check(($cPayload['hasNext'] ?? false) === true, 'post: у комментариев есть следующая страница');
$c = PulseClient::parseComment($cPayload['items'][0]);
check($c['author'] === 'NIYLIM', 'post: автор комментария');
check($c['likes'] === 61, 'post: лайки комментария');
check($c['inserted'] === '2024-11-18T08:42:13.274Z', 'post: дата комментария');
check($c['text'] === 'Еще больше 💩 в общении🤣', 'post: текст комментария');

// URL → id поста
check(PulseClient::extractPostId('https://www.tbank.ru/invest/social/profile/Pulse_Official/cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0/') === 'cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0', 'post: id из URL');
check(PulseClient::extractPostId('https://www.tbank.ru/invest/social/profile/Pulse_Official/') === null, 'post: URL профиля без id → null');

// CLI-контракт: отказ до обращения к сети
exec('php ' . escapeshellarg($skill . '/scripts/post.php') . ' 2>/dev/null', $o, $rc);
check($rc === 1, 'post.php без опций: код выхода 1');
check(str_contains(implode("\n", $o), '"ok": false'), 'post.php без опций: JSON ok=false');

exec('php ' . escapeshellarg($skill . '/scripts/post.php') . ' --id not-a-uuid 2>/dev/null', $o2, $rc2);
check($rc2 === 1, 'post.php с плохим id: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/post.php') . ' --url https://www.tbank.ru/invest/social/profile/Pulse_Official/ 2>/dev/null', $o3, $rc3);
check($rc3 === 1, 'post.php с URL профиля: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/post.php') . ' --id cf4fdee1-661d-424d-9f0f-d4f3ac20e4e0 --comments 99 2>/dev/null', $o4, $rc4);
check($rc4 === 1, 'post.php с comments=99: код выхода 1');

testFinish('scripts/post');
