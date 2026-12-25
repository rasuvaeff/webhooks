# rasuvaeff/webhooks

[![Stable Version](https://poser.pugx.org/rasuvaeff/webhooks/v/stable)](https://packagist.org/packages/rasuvaeff/webhooks)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/webhooks/downloads)](https://packagist.org/packages/rasuvaeff/webhooks)
[![Build](https://github.com/rasuvaeff/webhooks/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/webhooks/actions)
[![Static analysis](https://github.com/rasuvaeff/webhooks/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/webhooks/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/webhooks/level.svg)](https://shepherd.dev/github/rasuvaeff/webhooks)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/webhooks/php)](https://packagist.org/packages/rasuvaeff/webhooks)
[![License](https://poser.pugx.org/rasuvaeff/webhooks/license)](https://packagist.org/packages/rasuvaeff/webhooks)
[English version](README.md)

Инфраструктура webhook-ов с HMAC-подписанием без привязки к фреймворку: исходящая подпись,
входящая верификация, защита от replay и политика retry доставки. Подписывает
ровно те байты payload-а, которые вы отправляете или получаете; жёсткой
зависимости от HTTP-клиента нет — подключайте собственный dispatcher.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник.
> Проекты с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) дополнительно получают agent-скилл этого пакета в `.agents/skills/` автоматически при установке.

## Требования

- PHP 8.3 – 8.6
- `psr/clock` ^1.0

## Установка

```bash
composer require rasuvaeff/webhooks
```

## Использование

### Подписание исходящего webhook-а

```php
use Rasuvaeff\Webhooks\HmacSha256Signer;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookEvent;

$signer = new HmacSha256Signer();
$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: 'whsec_...',
);

$event = WebhookEvent::create(
    type: 'order.created',
    payload: json_encode(['orderId' => 42]),
);

$headers = $signer->sign(event: $event, endpoint: $endpoint, at: $clock->now());
// [
//     'X-Webhook-Id' => '<event id>',
//     'X-Webhook-Signature' => 't=1717228800,v1=<hmac hex>',
// ]

foreach ($headers as $name => $value) {
    $request = $request->withHeader($name, $value);
}
// the body is exactly $event->getPayload(): the signature covers those bytes
```

Формат на проводе — включая имена заголовков — принадлежит подписчику, а
dispatcher переносит на запрос то, что тот вернул. Сменить формат значит
заменить подписчик на одной стороне и проверяющий на другой; больше о формате
не знает никто. Имена заголовков `HmacSha256Signer` задаются аргументами
конструктора (`signatureHeader`, `idHeader`), значения по умолчанию показаны
выше.

Повторная отправка подписывается заново, временем этой попытки.

### Идентификаторы событий

Id события уезжает получателю в `X-Webhook-Id` — именно по нему он
дедуплицирует. Если webhook отражает доменное событие, у которого
идентификатор уже есть, передайте его: иначе повторная публикация того же
доменного события приедет под новым id, и обработка ретраев на стороне
получателя перестанет работать:

```php
$event = WebhookEvent::create(
    type: 'order.created',
    payload: $json,
    id: $domainEvent->getId(),
);
```

Без `id` это 32 случайных hex-символа.

Id — от 1 до 255 печатных символов ASCII без пробела в начале и в конце; всё
остальное даёт `InvalidArgumentException`. Id уходит в HTTP-заголовке, входит в
подписываемую строку и служит получателю nonce против повторов: перевод строки
оборвал бы заголовок, а пробел с края отправитель подпишет, но по дороге он
будет обрезан, и такая доставка не пройдёт проверку никогда. UUID, ULID и
`order.created:42` подходят.

В отличие от [rasuvaeff/outbox](https://github.com/rasuvaeff/outbox),
этот пакет не биндит генератор id: `WebhookDispatcher` — интерфейс, и объект,
который держал бы генератор, принадлежит приложению. Если нужна единая схема
id по всему проекту, оберните фабрику:

```php
final readonly class EventFactory
{
    public function __construct(private ClockInterface $clock) {}

    public function create(string $type, string $payload): WebhookEvent
    {
        return WebhookEvent::create(
            type: $type,
            payload: $payload,
            occurredAt: $this->clock->now(),
            id: Uuid::v7()->toRfc4122(), // symfony/uid или ramsey/uuid — на ваш выбор
        );
    }
}
```

`WebhookDelivery::create()` тоже принимает `id` — для приложений, которые сами
генерируют идентификаторы записей о доставке. Ядро его не ограничивает,
ограничивает хранилище: `rasuvaeff/webhooks-pdo` и `rasuvaeff/yii3-webhooks-db`
вмещают 32 символа.

### Верификация входящего webhook-а

```php
use Rasuvaeff\Webhooks\HmacSha256Verifier;
use Rasuvaeff\Webhooks\WebhookSecrets;

$verifier = new HmacSha256Verifier(clock: $clock, toleranceSeconds: 300);

$verified = $verifier->verify(
    payload: (string) $request->getBody(),   // the raw body, not re-encoded JSON
    headers: $request->getHeaders(),         // PSR-7, or a plain name => value map
    secrets: new WebhookSecrets('whsec_...'),
);

if ($verified === null) {
    // 401: a header is missing, repeated or malformed, the timestamp is outside
    // the tolerance, or no signature matches
}

$verified->eventId;  // covered by the signature
$verified->signedAt; // DateTimeImmutable
```

Проверяющий сам находит свои заголовки, имена сравниваются без учёта регистра.
Заголовок, присланный дважды, отклоняется: два id или две подписи в одном
запросе — не тот выбор, который получатель должен делать за отправителя.
Причины отказа намеренно не различаются: получатель отвечает на них одинаково,
а разница полезна только тому, кто подделывает запрос.

### Standard Webhooks

Если другая сторона работает с библиотекой [Standard Webhooks](https://www.standardwebhooks.com)
на любом языке, замените пару классов. Больше ничего не меняется: диспетчер,
хранилища и `ReplayGuard` о формате не знают.

```php
use Rasuvaeff\Webhooks\StandardWebhooksSigner;
use Rasuvaeff\Webhooks\StandardWebhooksVerifier;
use Rasuvaeff\Webhooks\WebhookEndpoint;
use Rasuvaeff\Webhooks\WebhookSecrets;

$endpoint = new WebhookEndpoint(
    url: 'https://partner.example.com/webhook',
    secret: StandardWebhooksSigner::generateSecret(), // 'whsec_<base64>'; store it, share it with the receiver
);

$headers = (new StandardWebhooksSigner())->sign(event: $event, endpoint: $endpoint, at: $clock->now());
// [
//     'webhook-id' => '<event id>',
//     'webhook-timestamp' => '1614265330',
//     'webhook-signature' => 'v1,<hmac base64>',
// ]

$verified = (new StandardWebhooksVerifier(clock: $clock))->verify(
    payload: (string) $request->getBody(),
    headers: $request->getHeaders(),
    secrets: new WebhookSecrets('whsec_...'),
);
```

Чем формат отличается от собственного формата пакета:

- **Секрет записан в base64**, с необязательным префиксом `whsec_`, а ключом
  служат декодированные байты. Так секрет читают эталонные библиотеки, поэтому
  одна и та же строка работает на обеих сторонах. Секрет не в base64 — это
  `InvalidArgumentException` и у подписчика, и у проверяющего: ошибка в
  настройке, а не свойство запроса.
- **В id события не должно быть `.`** Подписывается строка
  `id.timestamp.payload` без префиксов длины, поэтому с точкой в id одна
  подпись подходит к двум разным сообщениям. Подписчик бросает исключение,
  проверяющий возвращает `null`. `WebhookEvent::create()` без `id` даёт 32
  шестнадцатеричных символа и подходит.
- **Во время смены секрета** заголовок несёт по одной `v1,<base64>` на каждый
  секрет, через пробел. Подписи других версий (асимметричные) пропускаются:
  пакет их не создаёт и не проверяет.
- **Префикс заголовков — аргумент конструктора** обоих классов:
  `headerPrefix: 'svix'` даёт `svix-id`, `svix-timestamp`, `svix-signature`.

Тесты сверяют оба класса с контрольным вектором спецификации и с
`standard-webhooks/standard-webhooks` в обе стороны.

### Смена секрета

У эндпоинта может быть несколько секретов сразу: сначала текущий, затем те,
что ещё принимаются:

```php
use Rasuvaeff\Webhooks\WebhookSecrets;

// sender: sign with the new secret and the old one
$endpoint = new WebhookEndpoint(url: $url, secret: new WebhookSecrets('whsec_new', 'whsec_old'));
// X-Webhook-Signature: t=1717228800,v1=<made with whsec_new>,v1=<made with whsec_old>

// receiver: accept either
$verified = $verifier->verify($body, $headers, new WebhookSecrets('whsec_new', 'whsec_old'));
```

Отправитель кладёт в заголовок по одному `v1` на секрет, а
`HmacSha256Verifier` сравнивает каждый `v1` с каждым переданным ему секретом,
поэтому стороны переходят на новый секрет каждая в своё время:

1. отправитель ставит новый секрет перед старым;
2. получатель переходит на новый секрет (или принимает оба);
3. отправитель убирает старый секрет.

Получатель, читающий один `v1` и берущий последний, на шаге 1 проверяет
только по старому секрету и перестаёт
работать, как только перейдёт на новый. С таким получателем меняйте секрет на
обеих сторонах одновременно.

### Защита от replay

Проверенный webhook всё ещё может быть повтором настоящего внутри окна допуска.
Id события покрыт подписью, поэтому используйте его как nonce:

```php
use Rasuvaeff\Webhooks\InMemoryNonceStorage;
use Rasuvaeff\Webhooks\ReplayGuard;

$guard = new ReplayGuard(new InMemoryNonceStorage());

if ($verified !== null) {
    $guard->accept($verified->eventId); // throws RuntimeException if already seen
    // process the webhook...
}
```

Nonce нужен, пока его подпись ещё проходит проверку, — это допуск проверяющего,
по умолчанию 300 секунд в обе стороны. Чистите хранилище nonce по расписанию,
но не удаляйте nonce моложе **двух допусков**: удалите раньше, и тот же запрос
пройдёт снова. Решение принимайте одним вызовом `accept()`; проверка через
`isReplayed()` с последующим принятием пропустит две копии одного запроса между
двумя вызовами.

### Отслеживание доставок

```php
use Rasuvaeff\Webhooks\InMemoryDeliveryStorage;
use Rasuvaeff\Webhooks\WebhookDelivery;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;

$storage = new InMemoryDeliveryStorage();
$policy = WebhookRetryPolicy::fixed(maxAttempts: 3, delaySeconds: 60);
// or: WebhookRetryPolicy::exponential(maxAttempts: 5, baseSeconds: 10, capSeconds: 3600)

$delivery = WebhookDelivery::create(event: $event, endpoint: $endpoint);
$storage->save($delivery);

// After attempt:
$delivery = $delivery->withAttempt($clock->now(), error: 'Connection refused');
$storage->save($delivery);

if ($policy->isReadyForRetry($delivery, $clock->now())) {
    // retry...
}
```

### Доставка несколькими worker-ами

`findPending()` отдаёт одни и те же доставки каждому worker-у и ничего не знает о backoff: два worker-а доставят одно событие дважды, а очередь доставок, пережидающих backoff, заполнит каждый батч, пока готовые ждут за ней. Worker-ы берут доставки через `claimReady()`:

```php
$now = $clock->now();

$batch = $storage->claimReady(
    now: $now,
    readyThresholds: $policy->readyThresholds($now),
    maxAttempts: $policy->getMaxAttempts(),
    leaseSeconds: 300,
    limit: 100,
);

foreach ($batch as $claimed) {
    // $event and $endpoint: looked up by $claimed->getEventId() / getEndpointUrl()
    $delivery = $dispatcher->dispatch($event, $endpoint, $claimed);

    if ($delivery->getStatus() === WebhookDeliveryStatus::Delivered) {
        $landed = $storage->markDelivered($delivery);
    } elseif (!$policy->shouldRetry($delivery)) {
        $landed = $storage->markFailed($delivery);
    } else {
        $landed = $storage->save($delivery);   // the attempt and its error
        $storage->releaseClaim($delivery);     // claimable again once the backoff allows
    }

    if (!$landed) {
        // the lease was taken over while this worker was delivering: another
        // worker holds the delivery now, and the receiver may get it twice
        $logger->warning('Webhook delivery lease was lost', ['delivery' => $delivery->getId()]);
    }
}
```

Каждая запись отвечает, состоялась ли она. `false` значит, что хранилище её
отбросило: копия несёт токен захвата, который уже не текущий, или — для
`markDelivered()` / `markFailed()` — доставка уже не в `Pending`. С хранилищем
при этом всё в порядке; это сигнал, что `leaseSeconds` меньше самой долгой
попытки.

Диспетчер может вернуть доставку и со статусом `Failed` — для ответа, который
повтор не изменит, например `410 Gone`. Цикл выше это обрабатывает:
`shouldRetry()` ложен для доставки не в `Pending`, и она уходит в
`markFailed()`.

`dispatch()` записывает попытку на той доставке, которую получил, — захваченной, — поэтому повтор становится второй попыткой той же записи, а не второй записью. Токен захвата переходит с ней через `withAttempt()` и `withStatus()`.

`leaseSeconds` — насколько старым должен быть захват, чтобы его можно было перехватить. Хранилище помнит, когда захват взят, а не когда он кончается, поэтому решает значение того worker-а, который захватывает: задавайте всем worker-ам одной очереди одно и то же. Оно должно быть больше самой долгой попытки доставки: если захват истечёт, пока worker ещё доставляет, второй worker возьмёт ту же доставку и получатель увидит её дважды. Этим дубликатом цена и ограничивается: каждая захваченная копия несёт токен своего захвата, и когда доставку взял другой worker, `save()`, `markDelivered()`, `markFailed()` и `releaseClaim()` опоздавшего отбрасываются — он не может ни снять чужой захват, ни откатить счётчик попыток. Сохраняйте перед освобождением, и каждую захваченную доставку нужно пометить или освободить, иначе она будет ждать весь срок захвата.

`WebhookDelivery` несёт id события, его тип и адрес — но не payload и не секрет эндпоинта. Это сделано намеренно: payload-ы большие, а секретам не место рядом с таблицей, которую читают ради статуса доставки. Поэтому worker-у нужны две собственные выборки, и обе лучше делать на батч, а не на доставку:

- **payload-ы** — из вашего хранилища событий, по списку значений `getEventId()`;
- **эндпоинты** — оттуда, где вы храните регистрации, по `getEndpointUrl()`: там лежат секреты и дополнительные заголовки.

`examples/delivery_tracking.php` повторяет объекты, ещё живые в памяти, на что настоящий worker рассчитывать не может; форму батча показывает `examples/claiming_worker.php`.

## API-справочник

### WebhookEvent

| Метод | Описание |
|---|---|
| `create(type, payload, occurredAt?, id?)` | Фабрика; `id` — идентификатор доменного события, без него → 32-символьный hex. От 1 до 255 печатных символов ASCII, без пробела с краёв |
| `getId()` | Переданный id или сгенерированный 32-символьный hex |
| `getType()` | Строковый тип события |
| `getPayload()` | Сырые байты payload-а для подписания и доставки |
| `getOccurredAt()` | `DateTimeImmutable` |

### WebhookEndpoint

| Метод | Описание |
|---|---|
| `__construct(url, secret, headers?, allowPrivateNetwork?)` | Схема http/https, непустой host, без credentials в URL. `secret` — непустая строка или `WebhookSecrets` |
| `getUrl()` | URL эндпоинта |
| `getSecrets()` | `WebhookSecrets` (не сохраняется в delivery) |
| `getHeaders()` | Дополнительные заголовки запроса |
| `allowsPrivateNetwork()` | Разрешено ли этому эндпоинту смотреть внутрь периметра |

URL, host которого — loopback, приватный, link-local или иной зарезервированный
IP-литерал (`127.0.0.1`, `10.0.0.5`, `169.254.169.254`, `[::1]`, `localhost`),
отклоняется — см. [Безопасность](#безопасность). Для эндпоинтов внутри периметра
передайте `allowPrivateNetwork: true`. Credentials в URL
(`https://user:pass@host/`) отклоняются: это секрет, а запись о доставке хранит
URL дословно. Для аутентификации используйте `headers`.

Host сравнивается так, как его видит резолвер: одна завершающая точка — это
корневая метка DNS, поэтому `localhost.` и `127.0.0.1.` отклоняются ровно так же,
как `localhost` и `127.0.0.1`, а `https://./hook` отклоняется как URL без host-а.
Публичные host-ы с корневой меткой (`https://partner.example.com./hook`)
принимаются, а `getUrl()` возвращает ровно то, что передали: нормализация нужна
только проверкам и никогда не трогает сохранённый URL.

### WebhookSecrets

Секреты, которыми подписывает эндпоинт: сначала текущий, затем те, что ещё принимаются во время смены. Повторы отбрасываются; `var_dump()` показывает количество, а не значения.

| Метод | Описание |
|---|---|
| `__construct(current, ...previous)` | Каждый секрет должен быть непустым |
| `current()` | Секрет, которым делаются новые подписи |
| `all()` | Все секреты, текущий первым |

### WebhookSigner

Интерфейс реализаций исходящей подписи. Подписчик подписывает ровно байты payload-а и возвращает заголовки запроса, которые несут результат.

| Метод | Описание |
|---|---|
| `sign(event, endpoint, at)` | Возвращает `array<имя заголовка, значение>` |

### HmacSha256Signer

Подписывает `"{len(eventId)}.{eventId}.{timestamp}.{len(payload)}.{payload}"` через HMAC-SHA256 и возвращает `X-Webhook-Id: <id события>` и `X-Webhook-Signature: t=<unix-время>,v1=<hex>`, по одному `v1` на каждый секрет эндпоинта. `payload` — точная строка тела HTTP, а не перекодированный JSON.

Префиксы длины делают сообщение каноническим: `.` допустима внутри id события, и без них одна подписанная строка разбиралась бы в несколько разных троек (eventId, timestamp, payload), а перехваченную доставку можно было бы пересобрать под той же подписью.

С одним секретом заголовок — `t=<unix time>,v1=<hex>` и больше ничего; этот вид заморожен, и уже работающим получателям (в том числе на `rasuvaeff/yii3-webhooks` 2.x и 3.x) ничего менять не нужно.

| Метод | Описание |
|---|---|
| `__construct(signatureHeader?, idHeader?)` | По умолчанию `X-Webhook-Signature`, `X-Webhook-Id`. Имя, не являющееся именем поля HTTP, или одно имя дважды отклоняются |
| `sign(event, endpoint, at)` | Возвращает два заголовка; `at` должен быть позже начала Unix-эпохи |

### WebhookVerifier

Интерфейс проверки входящих webhook-ов — принимающая половина `WebhookSigner`.

| Метод | Описание |
|---|---|
| `verify(payload, headers, secrets)` | Возвращает `?VerifiedWebhook`; `null`, если webhook-у нельзя доверять |

### HmacSha256Verifier

Проверяет формат, который создаёт `HmacSha256Signer`.

| Метод | Описание |
|---|---|
| `__construct(clock, toleranceSeconds?, signatureHeader?, idHeader?)` | Допуск по умолчанию 300 с, в обе стороны, включительно |
| `verify(payload, headers, secrets)` | Сравнивает каждый `v1` с каждым секретом через `hash_equals` |

### StandardWebhooksSigner

Подписывает `"{eventId}.{timestamp}.{payload}"` через HMAC-SHA256 и возвращает `webhook-id`, `webhook-timestamp` и `webhook-signature: v1,<base64>`, по одной подписи на каждый секрет эндпоинта через пробел — формат [Standard Webhooks](https://www.standardwebhooks.com).

| Метод | Описание |
|---|---|
| `__construct(headerPrefix?)` | По умолчанию `webhook`. Префикс, не являющийся именем поля HTTP, отклоняется |
| `sign(event, endpoint, at)` | Возвращает три заголовка. Бросает `InvalidArgumentException`, если в id события есть `.`, время не позже начала Unix-эпохи или секрет не в base64 |
| `generateSecret()` | Статический. `whsec_` и 32 случайных байта в base64 |

### StandardWebhooksVerifier

Проверяет формат Standard Webhooks, кто бы его ни отправил.

| Метод | Описание |
|---|---|
| `__construct(clock, toleranceSeconds?, headerPrefix?)` | Допуск по умолчанию 300 секунд, в обе стороны, включительно |
| `verify(payload, headers, secrets)` | Сравнивает каждую подпись `v1` с каждым секретом через `hash_equals`; для id события с `.` возвращает `null`. Бросает `InvalidArgumentException`, если секрет не в base64 |

### VerifiedWebhook

| Свойство | Описание |
|---|---|
| `$eventId` | Подписанный id события — nonce для `ReplayGuard` |
| `$signedAt` | `DateTimeImmutable`: подписанное время |

### WebhookRetryPolicy

| Метод | Описание |
|---|---|
| `fixed(maxAttempts?, delaySeconds?)` | Постоянная задержка; по умолчанию: 3 попытки, 60 с |
| `exponential(maxAttempts?, baseSeconds?, capSeconds?, multiplier?)` | Удваивающаяся задержка; по умолчанию: 5 попыток, base 10 с, cap 3600 с |
| `getMaxAttempts()` | Всего попыток, включая первую |
| `nextDelaySeconds(attempts)` | Задержка перед следующей попыткой; `attempts` = текущее количество попыток |
| `shouldRetry(delivery)` | Возвращает `true`, если статус `Pending` и `attempts < maxAttempts` |
| `isReadyForRetry(delivery, now)` | Возвращает `true`, когда задержка истекла |
| `readyThresholds(now)` | То же правило в виде данных для запроса backend-а: количество попыток => последний `lastAttemptAt`, который уже готов |

### WebhookDelivery

| Метод | Описание |
|---|---|
| `create(event, endpoint, createdAt?, id?)` | Фабрика; хранит только URL (без секрета). Без `id` → 32-символьный hex; готовые хранилища вмещают 32 символа |
| `getId()` | Переданный id или сгенерированный 32-символьный hex |
| `getEventId()` | ID исходного события |
| `getEventType()` | Тип исходного события |
| `getEndpointUrl()` | URL эндпоинта |
| `getStatus()` | enum `WebhookDeliveryStatus` |
| `getCreatedAt()` | `DateTimeImmutable` времени создания |
| `getAttempts()` | Количество попыток |
| `getLastAttemptAt()` | `?DateTimeImmutable` |
| `getLastError()` | `?string` |
| `withAttempt(at, error?)` | Возвращает новый экземпляр с инкрементированным счётчиком попыток |
| `withStatus(status)` | Возвращает новый экземпляр с обновлённым статусом |
| `getClaimToken()` | `?string` — lease, под которым выдана захваченная копия; `null` для незахваченной |
| `withClaimToken(token)` | Для реализаций storage: ставит (или снимает, при `null`) токен захвата |

### WebhookDeliveryStorage

Интерфейс бэкендов хранения. В ядре есть `InMemoryDeliveryStorage` для тестов; постоянные хранилища — `rasuvaeff/webhooks-pdo` (чистый PDO) и `rasuvaeff/yii3-webhooks-db` (Yii DB), а `rasuvaeff/webhooks-testing` проверяет хранилище на соответствие контракту.

| Метод | Описание |
|---|---|
| `save(delivery)` | Сохраняет новую доставку или обновляет состояние попыток уже сохранённой — но не её статус. `false`, если захват копии уже не текущий и ничего не записано |
| `findPending(limit)` | Возвращает доставки в `Pending`, готовые или нет, захваченные или нет. Для дашбордов, не для worker-ов |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Захватывает доставки, готовые к следующей попытке, пропуская те, что ещё ждут backoff. `limit` меньше 1 не захватывает ничего |
| `releaseClaim(delivery)` | Досрочно возвращает захват; `true`, если захват был снят |
| `markDelivered(delivery)` | Помечает доставку доставленной, если она ещё `Pending`; `true`, если пометил |
| `markFailed(delivery)` | Помечает доставку неудачной, если она ещё `Pending`; `true`, если пометил |
| `getById(id)` | Загружает доставку по ID |

Статус уже существующей доставки `save()` намеренно не пишет: иначе worker с устаревшей копией вернул бы завершённую доставку в `Pending` и доставил тот же webhook снова. Статус пишут только `markDelivered()` и `markFailed()` — захват к ним не относится.

Владение — это захват на время, а не статус: захваченная доставка остаётся `Pending`, и погибший worker её не теряет — захват просто истекает. Исчерпавшие попытки доставки (`attempts >= maxAttempts`) тоже выдаются, потому что пометить их `Failed` может только вызывающий.

Если вы реализуете этот интерфейс, `claimReady()` пишет захват и больше ничего. Перевод статуса в «claimed»/«in-flight» вывел бы каждую захваченную доставку из `Pending`, с которым сравнивают `markDelivered()`/`markFailed()`, и их compare-and-set молча перестал бы записывать исходы.

Каждый захват защищён токеном. `claimReady()` возвращает копии с токеном записанного захвата (`withClaimToken()`), а `save()`, `markDelivered()`, `markFailed()` и `releaseClaim()` применяют копию с токеном, только пока этот токен — текущий захват доставки; в самой сохранённой доставке токена нет. Копия без токена не проверяется. Истёкший захват, который никто не перехватил, всё ещё принадлежит своему worker-у.

### ReplayGuard

| Метод | Описание |
|---|---|
| `__construct(NonceStorage)` | Хранилище обязано атомарно отклонять дубликаты nonce |
| `isReplayed(nonce)` | Возвращает `bool` |
| `accept(nonce)` | Помечает nonce как замеченный; бросает `RuntimeException` при дубликате |

### WebhookDeliveryStatus

Backed string enum с тремя случаями:

| Case | Value |
|---|---|
| `Pending` | `'pending'` |
| `Delivered` | `'delivered'` |
| `Failed` | `'failed'` |

### WebhookDispatcher

Интерфейс реализаций HTTP-транспорта. Готового dispatcher-а в пакете нет — принесите свой (Guzzle, PSR-18 и т. д.); `examples/HttpWebhookDispatcher.php` — пример поверх любого клиента PSR-18.

| Метод | Описание |
|---|---|
| `dispatch(event, endpoint, delivery)` | Делает одну попытку и возвращает `delivery` с записанной попыткой — `Delivered` при успехе. В хранилище ничего не пишет |

Запись о доставке принадлежит вызывающему: `WebhookDelivery::create()` для первой попытки, захваченная копия для повтора.

### NonceStorage

Интерфейс backend-ов хранения nonce для защиты от replay. Реализации обязаны
атомарно отклонять дубликаты nonce.

| Метод | Описание |
|---|---|
| `has(nonce)` | Возвращает `true`, если nonce уже встречался |
| `add(nonce)` | Сохраняет nonce; возвращает `false` при дубликате |

### InMemoryNonceStorage

Реализация `NonceStorage` только для тестов. Не подходит для production.

| Метод | Описание |
|---|---|
| `has(nonce)` | Возвращает `bool` |
| `add(nonce)` | Возвращает `false` при дубликате |
| `clear()` | Удаляет все сохранённые nonce |

### InMemoryDeliveryStorage

Реализация `WebhookDeliveryStorage` только для тестов, с тем же контрактом
захвата и токенов, что у хранилища в базе. Реализует
`IteratorAggregate` и `Countable` для удобной инспекции.

| Метод | Описание |
|---|---|
| `save(delivery)` | Сохраняет запись о доставке; статус уже сохранённой не меняет |
| `findPending(limit)` | Возвращает доставки в статусе `Pending` |
| `claimReady(now, readyThresholds, maxAttempts, leaseSeconds?, limit?)` | Захватывает готовые доставки — контракт тот же, что у DB-backend-а |
| `releaseClaim(delivery)` | Досрочно возвращает захват |
| `markDelivered(delivery)` | Устанавливает статус `Delivered`, если сохранённая доставка ещё `Pending` |
| `markFailed(delivery)` | Устанавливает статус `Failed`, если сохранённая доставка ещё `Pending` |
| `getById(id)` | Загружает доставку по ID |
| `clear()` | Удаляет все записи и захваты |

## Безопасность

- Сравнение подписей использует `hash_equals()` — защита от timing-атак.
- Каноническое сообщение длина-префиксовано, поэтому разбирается ровно в одну
  тройку (eventId, timestamp, payload). Собственный `WebhookSigner` обязан
  сохранять это свойство: конкатенация компонентов переменной длины через
  разделитель, который может встретиться внутри них, позволяет пересобрать
  перехваченную доставку под той же подписью — с другим payload-ом и другим
  nonce для replay guard.
- В сообщении Standard Webhooks префиксов длины нет. `StandardWebhooksSigner` и `StandardWebhooksVerifier` возвращают однозначность разбора тем, что отказывают id события с `.`.
- `WebhookDelivery` хранит только URL эндпоинта, но не секрет. Именно поэтому
  credentials в URL отклоняются: URL дословно сохраняется в каждой записи о
  доставке; для аутентификации есть `headers`.
- **Сам URL эндпоинта чувствителен — логировать его как есть нельзя.** Query
  принимается (`https://host/hook?token=…` — то, чем получатель без другого
  канала себя аутентифицирует) и сохраняется дословно, поэтому запись о доставке
  может нести credential получателя открытым текстом. Вырезайте query и fragment
  до того, как URL попадёт в лог, в метку метрики, в отчёт об ошибке или на
  экран поддержки:

  ```php
  $parts = parse_url($delivery->getEndpointUrl());
  $safe = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
  ```
- Все параметры-секреты помечены `#[\SensitiveParameter]` — они не появятся в stack trace, — а `WebhookSecrets` скрывает значения от `var_dump()`.
- Запрос, в котором заголовок с id или с подписью пришёл дважды, отклоняется; так же и заголовок подписи с двумя timestamp.
- Всегда валидируйте timestamp (допуск), чтобы предотвратить replay старых подписей.
- Используйте `ReplayGuard` с персистентным `NonceStorage` в production; реализации
  хранилища обязаны атомарно отклонять дубликаты.

### SSRF: URL эндпоинта — недоверенный вход

Везде, где пользователи регистрируют свои webhook-эндпоинты, URL назначения
контролируется атакующим, а worker доставки работает внутри доверенной сети.
Поэтому `WebhookEndpoint` отклоняет credentials в URL и host-ы, являющиеся
loopback-, приватными, link-local или иными зарезервированными IP-литералами —
включая `169.254.169.254`, адрес cloud metadata. `allowPrivateNetwork: true`
возвращает отдельному эндпоинту это право.

Сама по себе эта проверка не является anti-SSRF политикой, и конструктор
намеренно не резолвит доменные имена. Остальное — на стороне dispatcher-а:

- **Резолвить и фильтровать в момент доставки.** Имя, резолвящееся в приватный
  диапазон, — это SSRF-цель, как бы ни выглядел URL, а DNS меняется между
  регистрацией и доставкой.
- **Закрепить соединение за проверенными адресами.** Разрешить имя, проверить
  его, а потом дать HTTP-клиенту резолвить заново — это и есть окно DNS
  rebinding: второй ответ может оказаться внутренним адресом.
- **Запретить редиректы или перепроверять каждый хоп.** URL, прошедший все
  проверки, может средиректить во внутреннюю сеть. Guzzle по умолчанию идёт до
  5 редиректов.
- **Ставить таймауты.** У Guzzle `timeout` по умолчанию `0` — получатель,
  принявший соединение и не отвечающий, вешает worker навсегда.
- **Не отдавать тела ответов регистранту.** `lastError` возвращается API
  статуса доставки; внутренний ответ, попавший туда, — и есть добыча атакующего.

[`rasuvaeff/pinned-http-client`](https://github.com/rasuvaeff/pinned-http-client)
— PSR-18 клиент, который делает первые три пункта: резолвит имя в момент
доставки, проверяет **каждый** адрес (приватные, loopback, link-local, включая
адрес metadata, CGNAT, зарезервированные, multicast; IPv4 внутри IPv6 судится
как вложенный IPv4), закрепляет соединение за проверенными адресами и никогда
не идёт по редиректам. Отказ — `RequestRefused` (PSR-18
`RequestExceptionInterface`), который dispatcher записывает как неудачную
попытку:

```php
use Rasuvaeff\PinnedHttpClient\PinnedClient;

$dispatcher = new HttpWebhookDispatcher(
    httpClient: new PinnedClient(timeoutSeconds: 5.0, connectTimeoutSeconds: 3.0),
    // фабрики запроса и потока, signer, часы
);
```

Таймауты выше — ответ на последний пункт. Запись — часть dispatcher-а: пример
[`HttpWebhookDispatcher`](examples/HttpWebhookDispatcher.php) пишет в `lastError`
только фиксированный текст (код статуса или «запрос не отправлен»), но не тело
ответа, не сообщение исключения и не разрешённый адрес. Подключение — в
[examples/dispatcher.php](examples/dispatcher.php): он запускается без сети и
показывает, как доставка на приватный хост отклоняется как неудачная попытка.

## Примеры

Полные примеры использования — см. [examples/](examples/).

## Разработка

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` и `make mutation` поднимают `pcov` внутри контейнера
`composer:2`, потому что в базовом образе нет драйвера покрытия.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
