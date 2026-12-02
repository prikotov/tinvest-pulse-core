<?php
/**
 * Офлайн-тесты tinvest-pulse-core: scripts/profile.php — разбор профиля и публикаций, CLI.
 * Сеть не трогают. Запуск: php tests/scripts/profile.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/PulseClient.php';

$skill = dirname(__DIR__, 2);

// Профиль: подписчики, тип, теги
$fixture = (string)file_get_contents($skill . '/tests/fixtures/profile_pulse_official.json');
check($fixture !== '', 'fixture профиля прочитана');
$payload = PulseClient::decodePayload($fixture);
check(is_array($payload), 'fixture профиля — ответ API со status Ok');
$pr = PulseClient::parseProfile($payload);
check($pr['id'] === 'e953fa0b-ecf9-4dfa-8432-659d9054472e', 'profile: id');
check($pr['nickname'] === 'Pulse_Official', 'profile: ник');
check($pr['type'] === 'corporate', 'profile: тип');
check($pr['status'] === 'open', 'profile: статус');
check($pr['followers'] === 2295225, 'profile: подписчики');
check($pr['following'] === 62, 'profile: подписки');
check(in_array('verified', $pr['tags'], true), 'profile: тег verified');
check(str_contains($pr['url'], '/invest/social/profile/Pulse_Official/'), 'profile: url');

// Публикации профиля: текст берётся из content.text (поле text пустое)
$pFixture = (string)file_get_contents($skill . '/tests/fixtures/profile_posts.json');
$pPayload = PulseClient::decodePayload($pFixture);
check(is_array($pPayload) && count($pPayload['items'] ?? []) === 2, 'profile: две публикации в фикстуре');
$a = PulseClient::parsePost($pPayload['items'][0]);
check($a['author'] === 'Pulse_Official', 'profile: автор публикации');
check($a['inserted'] === '2026-12-02T04:49:49.608Z', 'profile: дата публикации');
check($a['likes'] === 162 && $a['comments_count'] === 39, 'profile: счётчики публикации');
check($a['text'] !== '', 'profile: текст взят из content.text');
$b = PulseClient::parsePost($pPayload['items'][1]);
check($b['inserted'] === '2026-12-01T05:01:05.575Z', 'profile: дата второй публикации');
check($b['text'] !== '', 'profile: текст второй публикации');

// CLI-контракт: отказ до обращения к сети
exec('php ' . escapeshellarg($skill . '/scripts/profile.php') . ' 2>/dev/null', $o, $rc);
check($rc === 1, 'profile.php без опций: код выхода 1');
check(str_contains(implode("\n", $o), '"ok": false'), 'profile.php без опций: JSON ok=false');

exec('php ' . escapeshellarg($skill . '/scripts/profile.php') . ' --nickname "bad nick!" 2>/dev/null', $o2, $rc2);
check($rc2 === 1, 'profile.php с плохим ником: код выхода 1');

exec('php ' . escapeshellarg($skill . '/scripts/profile.php') . ' --nickname Pulse_Official --pages 99 2>/dev/null', $o3, $rc3);
check($rc3 === 1, 'profile.php с pages=99: код выхода 1');

testFinish('scripts/profile');
