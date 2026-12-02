<?php
/**
 * Офлайн-тесты tinvest-pulse-core: структура SKILL.md. Сеть не трогают.
 * Запуск: php tests/docs/skill-md.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

// SKILL.md: frontmatter и обязательные разделы
$skill = (string)file_get_contents(dirname(__DIR__, 2) . '/SKILL.md');
$lines = explode("\n", $skill);
check(($lines[0] ?? '') === '---', 'SKILL.md: frontmatter открывается');
check(str_starts_with($lines[1] ?? '', 'name: tinvest-pulse-core'), 'SKILL.md: name');
check(str_starts_with($lines[2] ?? '', 'description: '), 'SKILL.md: description');
check(array_search('---', array_slice($lines, 1, 20), true) !== false, 'SKILL.md: frontmatter закрывается');
foreach (['Когда использовать', 'Как использовать', 'Результат', 'Правила для агента'] as $h) {
    check(str_contains($skill, '## ' . $h), "SKILL.md: раздел {$h}");
}
check(substr_count($skill, "\n") <= 500, 'SKILL.md: до 500 строк — рекомендация Agent Skills');
check((bool)preg_match('/^hash: [0-9a-f]{64}$/m', $skill), 'SKILL.md: hash заполнен');
check(!str_contains($skill, '{{'), 'SKILL.md: плейсхолдеры заполнены');

// Frontmatter: description с «: » обязан быть в кавычках — иначе YAML ломается
// и навык молча не загружается (поймано тестовой сессией smartlab-core 2026-12-01).
$descLine = '';
foreach ($lines as $line) {
    if (str_starts_with($line, 'description:')) {
        $descLine = trim(substr($line, strlen('description:')));
        break;
    }
}
check($descLine !== '', 'SKILL.md: description найден');
if (str_contains($descLine, ': ')) {
    check(preg_match('~^".*"$~u', $descLine) === 1 || preg_match("~^'.*'$~u", $descLine) === 1,
        'SKILL.md: description с «: » взят в кавычки');
}
$inFront = false;
foreach ($lines as $line) {
    if ($line === '---') {
        $inFront = !$inFront;
        continue;
    }
    if (!$inFront || preg_match('~^[A-Za-z_-]+:\s~', $line) !== 1) {
        continue;
    }
    $value = trim(substr($line, (int)strpos($line, ':') + 1));
    $quoted = preg_match('~^(".*"|\'.*\')$~u', $value) === 1;
    if (str_contains($value, ': ') && !$quoted) {
        check(false, 'SKILL.md: значение с «: » без кавычек: ' . $line);
    }
}

testFinish('docs');
