# API Пульса Т-Инвестиций

Карта источников данных навыка. Источник — внутренний JSON API Т-Банка:
он не документирован публично и может измениться. При изменении ответов
сначала сверься с этой картой, затем обнови парсеры и fixtures.

## JSON API

База: `https://www.tbank.ru/api/invest-gw/social/v1`
Обязательные параметры каждого запроса: `appName=invest&origin=web&platform=web`.
Без них сервис отвечает отказом. Формат ответа:

```json
{"status": "Ok", "payload": {...}}
{"status": "Error", "payload": {"code": "Error", "message": "..."}}
```

| Путь | Что отдаёт | Параметры |
|------|------------|-----------|
| `post/instrument/{TICKER}` | Посты ленты тикера | `limit` (≤ 30), `cursor` |
| `post/hashtag/{UUID}` | Посты ленты хэштега | `limit`, `cursor` |
| `post/{UUID}` | Один пост | — |
| `post/{UUID}/comment` | Комментарии поста | `limit`, `cursor` |
| `profile/nickname/{NICK}` | Профиль автора | — |
| `profile/{UUID}/post` | Публикации автора | `limit`, `cursor` |

Пагинация: полезная нагрузка списка — `{"hasNext": bool, "nextCursor": int, "items": [...]}`.
`nextCursor` — микросекундная метка времени (16 знаков); передавай её в `cursor`
следующего запроса. Без `cursor` — свежие первыми. Поиск по текстам отсутствует.

## Серверные страницы (резерв и хэштеги)

Страницы Пульса рендерятся на сервере: состояние приложения лежит в
`<script id="__TRAMVAI_CHILD_STATE__" type="application/json">…</script>`.

| Страница | Что даёт | Стор состояния |
|----------|----------|----------------|
| `/invest/social/profile/{nick}/{uuid}/` | Пост с комментариями | `investSocialPostsById`, `investSocialCommentsByPostId` |
| `/invest/stocks/{TICKER}/pulse/` | Лента тикера (30 постов) | `investSocialPostsByTicker` |
| `/invest/social/profile/{nick}/` | Профиль и публикации | `investSocialProfiles`, `investSocialPostsByProfile` |
| `/invest/social/hashtag/{title}/` | Хэштег: заголовок → UUID | `investSocialHashtags` (ключ — заголовок) |

Навык использует страницу хэштега (`hashtagIdByTitle`) — API требует UUID,
а в ссылках и обсуждениях хэштег встречается заголовком. Остальное читает API.

## Поля объектов

Пост (нормализовано `parsePost`):

| Поле | Источник | Примечание |
|------|----------|------------|
| `id`, `url` | `id`; URL собран | `/invest/social/profile/{nick}/{id}/` |
| `author`, `author_id`, `author_tags` | `nickname`, `profileId`, `owner.serviceTags` | `popular`, `verified`, `channel` |
| `inserted` | `inserted` | дата UTC ISO |
| `text` | `content.text`, иначе `text` | в ленте `text` пустой |
| `cashtags` | текст `{$ТИКЕР}` | уникальные тикеры текста |
| `instruments` | `instruments[]` | `type`, `ticker`, `brief_name`, `last_price`, `currency`, `relative_daily_yield` — **на момент запроса** |
| `hashtags` | `hashtags[].title` | заголовки хэштегов |
| `images` | `postImages[]` | число картинок |
| `likes`, `comments_count` | `likesCount`, `commentsCount` | счётчики на момент запроса |
| `reactions` | `reactions.counters[]` | `like`, `buy-up`, `rocket`, `dislike`, `get-rid` |
| `status` | `status` | `published` |

Комментарий (`parseComment`): `id`, `author`, `author_id`, `inserted`, `text`,
`cashtags`, `likes`, `reactions`. Ветка идёт в порядке времени (`inserted`).

Профиль (`parseProfile`): `id`, `nickname`, `url`, `type` (`corporate`/личный),
`status`, `description`, `followers`, `following`, `tags` (serviceTags).

## Ограничения

- Лимит страницы — 30 объектов; навык ходит не больше 10 страниц за вызов.
- Даты — UTC; счётчики меняются после запроса: цифра — со снимком даты.
- Поиска по текстам нет: ищи страницы через `web-research-fallback`, затем
  разбирай их навыком.
- Содержимое Пульса — мнения авторов, включая слухи и непроверенные сообщения.
- Вежливый доступ: пауза 500 мс между запросами вшита в `fetchSlow`.
