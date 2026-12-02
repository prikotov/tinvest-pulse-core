<?php
/**
 * Общий клиент tinvest-pulse-core: HTTP, разбор ответов Пульса Т-Инвестиций,
 * метрики сентимента. PHP 8.4+, ext-curl, mbstring. Без composer.
 *
 * Источник данных — внутренний JSON API tbank.ru (не документирован Т-Банком)
 * и серверные страницы Пульса (состояние в __TRAMVAI_CHILD_STATE__).
 * Контракт разбора: на вход — массив ответа API или HTML страницы,
 * на выход — массив полей. Парсеры не делают сетевых запросов —
 * это позволяет тестировать их на fixtures.
 */
declare(strict_types=1);

final class PulseClient
{
    public const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    public const API = 'https://www.tbank.ru/api/invest-gw/social/v1';
    public const WEB = 'https://www.tbank.ru';
    public const PAUSE_US = 500000;

    /** Обязательные параметры запросов API — без них сервис отвечает отказом. */
    public const API_PARAMS = ['appName' => 'invest', 'origin' => 'web', 'platform' => 'web'];

    /** Бычьи маркеры текста (грубый лексикон; см. references/sentiment.md). */
    public const BULL_WORDS = [
        'рост', 'растет', 'растёт', 'растущ', 'бык', 'бычий', 'отскок', 'отскоч',
        'покупа', 'куплю', 'купил', 'докупа', 'докуплю', 'лонг', 'вверх',
        'целевая', 'перспектив', 'дешев', 'дно', 'откуп', 'дивиденд', 'прибыл',
        'рекорд', 'хорош', 'сильн', 'улучш', 'прорыв', 'максимум', 'надежд', 'радует',
    ];

    /** Медвежьи маркеры текста. */
    public const BEAR_WORDS = [
        'падает', 'падени', 'падал', 'медвед', 'медвежий', 'шорт', 'продал', 'продаю', 'продам',
        'снижен', 'убыток', 'убыточ', 'хуже', 'слаб', 'риск', 'паник', 'страх', 'кризис',
        'слив', 'обвал', 'просадк', 'минус', 'дешевеет', 'негатив', 'угроз', 'штраф',
        'санкци', 'дефолт', 'банкрот', 'вниз', 'разор', 'разочарован',
    ];

    /** Слова действий: что автор делает с бумагой. */
    public const BUY_WORDS = ['покупа', 'куплю', 'купил', 'докупа', 'докуплю', 'в лонг', 'взял лонг', 'открыл лонг'];
    public const SELL_WORDS = ['продал', 'продаю', 'продам', 'сократил', 'вышел', 'закрыл лонг', 'в шорт', 'сбросил', 'избавил'];
    public const HOLD_WORDS = ['держу', 'в портфеле', 'не продаю', 'хожд'];

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** База API; переопределяется только для фикстур тестов. */
    public static function apiBase(): string
    {
        $v = getenv('PULSE_CORE_API_BASE');
        return rtrim(is_string($v) && $v !== '' ? $v : self::API, '/');
    }

    /** База веб-страниц Пульса (профили, посты, хэштеги). */
    public static function webBase(): string
    {
        $v = getenv('PULSE_CORE_WEB_BASE');
        return rtrim(is_string($v) && $v !== '' ? $v : self::WEB, '/');
    }

    public static function pauseUs(): int
    {
        $v = getenv('PULSE_CORE_PAUSE_US');
        return is_string($v) && preg_match('~^\d+$~', $v) === 1 ? (int)$v : self::PAUSE_US;
    }

    /** GET через curl; gzip распаковывается curl или по магии тела. */
    public static function fetch(string $url, int $timeout = 60): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::UA,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        unset($ch);
        if (!is_string($body)) {
            return ['body' => $err, 'status' => 0];
        }
        if (str_starts_with($body, "\x1f\x8b")) {
            $un = gzdecode($body);
            if ($un !== false) {
                $body = $un;
            }
        }
        return ['body' => $body, 'status' => $status];
    }

    /** GET с паузой после запроса — вежливый обход нескольких страниц. */
    public static function fetchSlow(string $url, int $timeout = 60): array
    {
        $r = self::fetch($url, $timeout);
        usleep(self::pauseUs());
        return $r;
    }

    /** URL запроса API: путь + обязательные параметры + параметры вызова. */
    public static function apiUrl(string $path, array $params = []): string
    {
        $query = http_build_query(array_merge(self::API_PARAMS, $params));
        return self::apiBase() . '/' . ltrim($path, '/') . '?' . $query;
    }

    /**
     * Тело ответа API → полезная нагрузка. API отвечает
     * {"status": "Ok", "payload": {...}} или {"status": "Error", "payload": {"message": ...}}.
     */
    public static function decodePayload(string $body): ?array
    {
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['status'] ?? '') !== 'Ok' || !is_array($data['payload'] ?? null)) {
            return null;
        }
        return $data['payload'];
    }

    /** Причина отказа API для fail(): сообщение сервиса или обрыв тела. */
    public static function apiError(string $body): string
    {
        $data = json_decode($body, true);
        $msg = is_array($data) ? (string)($data['payload']['message'] ?? '') : '';
        return $msg !== '' ? 'api: ' . $msg : 'api: неожиданный формат ответа';
    }

    /** Публичный адрес поста Пульса. */
    public static function postUrl(string $nickname, string $id): string
    {
        return self::webBase() . '/invest/social/profile/' . rawurlencode($nickname) . '/' . $id . '/';
    }

    /** Идентификатор поста из URL вида /invest/social/profile/{nick}/{uuid}/; иначе null. */
    public static function extractPostId(string $url): ?string
    {
        if (preg_match('~/invest/social/profile/[^/]+/([0-9a-fA-F-]{36})/?~', $url, $m) === 1) {
            return mb_strtolower($m[1]);
        }
        return null;
    }

    /**
     * Идентификатор хэштега по заголовку — из состояния серверной страницы
     * /invest/social/hashtag/{title}/ (стор investSocialHashtags).
     */
    public static function hashtagIdByTitle(string $html, string $title): ?string
    {
        if (preg_match('~<script id="__TRAMVAI_CHILD_STATE__" type="application/json">(.*?)</script>~s', $html, $m) !== 1) {
            return null;
        }
        $st = json_decode($m[1], true);
        if (!is_array($st)) {
            return null;
        }
        foreach ($st as $child) {
            $tags = $child['stores']['investSocialHashtags'] ?? null;
            if (is_array($tags)) {
                foreach ($tags as $key => $tag) {
                    if ((string)($tag['title'] ?? $key) === $title) {
                        return (string)($tag['id'] ?? '');
                    }
                }
            }
        }
        return null;
    }

    /** Теги-кастеги текста вида {$SBER}. */
    public static function cashtags(string $text): array
    {
        preg_match_all('~\{\$([A-Za-z0-9._-]{1,20})\}~', $text, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    /** Элемент ленты или поста API → нормализованный пост. */
    public static function parsePost(array $item): array
    {
        $content = is_array($item['content'] ?? null) ? $item['content'] : [];
        // В ленте текст лежит в content.text, поле text пустое; в post/{id} — в обоих.
        $text = (string)($item['text'] ?? '');
        if ($text === '') {
            $text = (string)($content['text'] ?? '');
        }
        $owner = is_array($item['owner'] ?? null) ? $item['owner'] : [];
        $nickname = (string)($item['nickname'] ?? $owner['nickname'] ?? '');
        $instruments = [];
        foreach (($item['instruments'] ?? []) as $ins) {
            if (!is_array($ins)) {
                continue;
            }
            $instruments[] = [
                'type' => (string)($ins['type'] ?? ''),
                'ticker' => (string)($ins['ticker'] ?? ''),
                'brief_name' => (string)($ins['briefName'] ?? ''),
                'last_price' => is_numeric($ins['lastPrice'] ?? null) ? (float)$ins['lastPrice'] : null,
                'currency' => (string)($ins['currency'] ?? ''),
                'relative_daily_yield' => is_numeric($ins['relativeDailyYield'] ?? null) ? (float)$ins['relativeDailyYield'] : null,
            ];
        }
        $hashtags = [];
        foreach (($item['hashtags'] ?? []) as $tag) {
            if (is_array($tag) && ($tag['title'] ?? '') !== '') {
                $hashtags[] = (string)$tag['title'];
            }
        }
        $reactions = [];
        foreach ((array)($item['reactions']['counters'] ?? []) as $counter) {
            if (is_array($counter)) {
                $reactions[] = ['type' => (string)($counter['type'] ?? ''), 'count' => (int)($counter['count'] ?? 0)];
            }
        }
        $authorTags = [];
        foreach ((array)($owner['serviceTags'] ?? []) as $tag) {
            if (is_array($tag) && ($tag['id'] ?? '') !== '') {
                $authorTags[] = (string)$tag['id'];
            }
        }
        return [
            'id' => (string)($item['id'] ?? ''),
            'url' => self::postUrl($nickname, (string)($item['id'] ?? '')),
            'author' => $nickname,
            'author_id' => (string)($item['profileId'] ?? $owner['id'] ?? ''),
            'author_tags' => $authorTags,
            'inserted' => (string)($item['inserted'] ?? ''),
            'text' => $text,
            'cashtags' => self::cashtags($text),
            'instruments' => $instruments,
            'hashtags' => $hashtags,
            'images' => count((array)($item['postImages'] ?? [])),
            'likes' => (int)($item['likesCount'] ?? 0),
            'comments_count' => (int)($item['commentsCount'] ?? 0),
            'reactions' => $reactions,
            'status' => (string)($item['status'] ?? ''),
        ];
    }

    /** Элемент списка комментариев API → нормализованный комментарий. */
    public static function parseComment(array $item): array
    {
        $owner = is_array($item['owner'] ?? null) ? $item['owner'] : [];
        $reactions = [];
        foreach ((array)($item['reactions']['counters'] ?? []) as $counter) {
            if (is_array($counter)) {
                $reactions[] = ['type' => (string)($counter['type'] ?? ''), 'count' => (int)($counter['count'] ?? 0)];
            }
        }
        return [
            'id' => (string)($item['id'] ?? ''),
            'author' => (string)($item['nickname'] ?? $owner['nickname'] ?? ''),
            'author_id' => (string)($item['profileId'] ?? $owner['id'] ?? ''),
            'inserted' => (string)($item['inserted'] ?? ''),
            'text' => (string)($item['text'] ?? ''),
            'cashtags' => self::cashtags((string)($item['text'] ?? '')),
            'likes' => (int)($item['likesCount'] ?? 0),
            'reactions' => $reactions,
        ];
    }

    /** Профиль API → нормализованный профиль автора. */
    public static function parseProfile(array $item): array
    {
        $tags = [];
        foreach ((array)($item['serviceTags'] ?? []) as $tag) {
            if (is_array($tag) && ($tag['id'] ?? '') !== '') {
                $tags[] = (string)$tag['id'];
            }
        }
        $nickname = (string)($item['nickname'] ?? '');
        return [
            'id' => (string)($item['id'] ?? ''),
            'nickname' => $nickname,
            'url' => self::webBase() . '/invest/social/profile/' . rawurlencode($nickname) . '/',
            'type' => (string)($item['type'] ?? ''),
            'status' => (string)($item['status'] ?? ''),
            'description' => (string)($item['description'] ?? ''),
            'followers' => (int)($item['followersCount'] ?? 0),
            'following' => (int)($item['followingCount'] ?? 0),
            'tags' => $tags,
        ];
    }

    /** Усечение текста до N символов с многоточием; 0 — без усечения. */
    public static function clampText(string $text, int $max): string
    {
        if ($max <= 0 || mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max)) . '…';
    }

    public static function argv(array $argv, array $flags = []): array
    {
        $opt = [];
        $pos = [];
        $n = count($argv);
        for ($i = 1; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                if (in_array($k, $flags, true)) {
                    $opt[$k] = true;
                } else {
                    $next = $argv[$i + 1] ?? '';
                    $opt[$k] = str_starts_with((string)$next, '--') ? '' : $next;
                    if ($opt[$k] !== '') {
                        $i++;
                    }
                }
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    public static function optString(array $opt, string $key): ?string
    {
        $v = $opt[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function optFlag(array $opt, string $key): bool
    {
        return ($opt[$key] ?? false) === true;
    }

    public static function optInt(array $opt, string $key, int $min, ?int $default = null, ?int $max = null): ?int
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        $range = $max === null ? "целое ≥ {$min}" : "целое {$min}…{$max}";
        if (preg_match('~^-?\d+$~', $v) !== 1 || (int)$v < $min || ($max !== null && (int)$v > $max)) {
            self::fail("--{$key}: ожидалось {$range}, получено «{$v}»");
        }
        return (int)$v;
    }

    public static function requireOpt(array $opt, string $key, string $usage): string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            self::fail("нужна опция --{$key}", ['usage' => $usage]);
        }
        return $v;
    }

    /** Печать результата: JSON в stdout, код выхода 0/1. */
    public static function emit(array $json, int $exit = 0): never
    {
        echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        exit($exit);
    }

    /** Отказ: причина в stderr и в JSON (ok=false, error), код выхода 1. */
    public static function fail(string $error, array $extra = [], int $exit = 1): never
    {
        fwrite(STDERR, 'error: ' . $error . "\n");
        self::emit(['ok' => false, 'error' => $error] + $extra, $exit);
    }

    /**
     * Метрики сентимента по текстам (постам или комментариям).
     * Вход — элементы parsePost/parseComment; поле rating здесь — лайки (см. references/sentiment.md).
     * Форма результата повторяет smartlab-core, чтобы метрики двух навыков сопоставлялись.
     */
    public static function sentiment(array $items): array
    {
        $n = count($items);
        $byAuthor = [];
        $byDay = [];
        $words = 0;
        $questions = 0;
        $exclamations = 0;
        $capsWords = 0;
        $ratingSum = 0;
        $ratingN = 0;
        $bull = 0;
        $bear = 0;
        $buy = 0;
        $sell = 0;
        $hold = 0;
        $withLinks = 0;

        foreach ($items as $c) {
            $text = (string)($c['text'] ?? '');
            $low = mb_strtolower($text);
            $author = (string)($c['author'] ?? '—');
            $byAuthor[$author] = ($byAuthor[$author] ?? 0) + 1;
            $date = null;
            foreach (['inserted', 'date_iso', 'datetime', 'date'] as $k) {
                if (!empty($c[$k]) && is_string($c[$k])) {
                    $date = substr($c[$k], 0, 10);
                    break;
                }
            }
            if ($date !== null && preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) === 1) {
                $byDay[$date] = ($byDay[$date] ?? 0) + 1;
            }
            $w = preg_split('~\s+~u', $text) ?: [];
            $words += count($w);
            if (str_contains($text, '?')) {
                $questions++;
            }
            if (str_contains($text, '!')) {
                $exclamations++;
            }
            foreach ($w as $one) {
                if (mb_strlen($one) >= 4 && preg_match('~^\p{Lu}+~u', $one) === 1) {
                    $capsWords++;
                }
            }
            $likes = $c['likes'] ?? $c['rating'] ?? null;
            if (is_int($likes)) {
                $ratingSum += $likes;
                $ratingN++;
            }
            foreach (self::BULL_WORDS as $word) {
                $bull += mb_substr_count($low, $word);
            }
            foreach (self::BEAR_WORDS as $word) {
                $bear += mb_substr_count($low, $word);
            }
            foreach (self::BUY_WORDS as $word) {
                $buy += mb_substr_count($low, $word);
            }
            foreach (self::SELL_WORDS as $word) {
                $sell += mb_substr_count($low, $word);
            }
            foreach (self::HOLD_WORDS as $word) {
                $hold += mb_substr_count($low, $word);
            }
            if (str_contains($text, 'http') || str_contains($text, 'www.')) {
                $withLinks++;
            }
        }

        ksort($byDay);
        arsort($byAuthor);
        $tone = ($bull + $bear) > 0 ? round(($bull - $bear) / ($bull + $bear), 3) : null;

        return [
            'comments' => $n,
            'authors' => count($byAuthor),
            'top_authors' => array_slice($byAuthor, 0, 5, true),
            'activity_by_day' => $byDay,
            'days' => count($byDay),
            'avg_words' => $n > 0 ? round($words / $n, 1) : null,
            'question_share' => $n > 0 ? round($questions / $n, 3) : null,
            'exclamation_share' => $n > 0 ? round($exclamations / $n, 3) : null,
            'caps_words_per_comment' => $n > 0 ? round($capsWords / $n, 2) : null,
            'rating_sum' => $ratingN > 0 ? $ratingSum : null,
            'rating_avg' => $ratingN > 0 ? round($ratingSum / $ratingN, 2) : null,
            'rating_comments' => $ratingN,
            'lexicon' => ['bull_hits' => $bull, 'bear_hits' => $bear, 'tone_index' => $tone],
            'actions' => ['buy_mentions' => $buy, 'sell_mentions' => $sell, 'hold_mentions' => $hold],
            'link_share' => $n > 0 ? round($withLinks / $n, 3) : null,
            'repost_share' => null,
        ];
    }
}
