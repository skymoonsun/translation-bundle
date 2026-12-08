# Translation Bundle

A Symfony bundle that turns message keys such as `demo.not_found` into text, using translations that are published outside the application: a JSON file on a CDN, the same JSON in a Redis key, or flat JSON files shipped with the code as a fallback. It can also answer API errors with a translated JSON envelope.

Your code carries keys; the text is looked up when the response is built, in the locale of the request. Texts can then be changed and republished without a deployment.

- PHP 8.1 or newer, Symfony 6.4 or 7.x
- Optional packages: `symfony/http-client` (CDN source), `predis/predis` 3.x (Redis source), `symfony/validator` (validation listener)

## Installation

```bash
composer require skymoonsun/translation-bundle
```

Then register the bundle in `config/bundles.php` (Symfony Flex does not do this for you):

```php
return [
    // ...
    Skymoonsun\TranslationBundle\RemoteTranslationBundle::class => ['all' => true],
];
```

## Configuration

Only `project` is required. Everything below shows the default value.

```yaml
# config/packages/remote_translation.yaml
remote_translation:
    project: 'BACKEND/demo'           # required: "PLATFORM/project", the scope to read from the published file

    default_locale: 'tr'              # used when a request names no supported locale, and as fallback for missing messages
    supported_locales: ['tr', 'en']
    locale_headers: ['lang', 'Accept-Language']   # request headers tried in this order

    api_path_prefix: '/api/'          # the exception listeners only answer paths starting with this ('' = every path)

    cache:
        pool: 'cache.app'             # any PSR-6 pool service
        ttl: 3600                     # seconds a loaded payload is kept
        version_poll_seconds: 10      # minimum seconds between two checks for a republished version

    cdn:
        base_url: ''                  # e.g. 'https://cdn.example.com'; empty disables the CDN source
        namespace: ''                 # optional path prefix, e.g. 'stage'
        timeout: 5                    # seconds

    redis:
        url: ''                       # e.g. 'redis://:password@redis.example.com:6379' (or rediss://); empty disables the Redis source
        key: ''                       # the full key the publisher writes; empty disables the Redis source
        cluster: true                 # treat the URL as the seed node of a Redis Cluster
        persistent: true

    local:
        path: '%kernel.project_dir%/src/Resources/translations/{locale}_messages_flat.json'

    listeners:                        # all off by default, see "Exception listeners"
        validation: false
        http_exception: false
        exception: false
```

### Environment variables

The source settings usually come from the environment:

```yaml
parameters:
    env(TRANSLATION_CDN_BASE_URL): ''
    env(TRANSLATION_REDIS_URL): ''
    env(TRANSLATION_REDIS_KEY): ''

remote_translation:
    project: 'BACKEND/demo'
    cdn:
        base_url: '%env(TRANSLATION_CDN_BASE_URL)%'
    redis:
        url: '%env(TRANSLATION_REDIS_URL)%'
        key: '%env(TRANSLATION_REDIS_KEY)%'
```

Whether a source is switched off is decided when it is used, not when the container is built, so an empty (or null) value at runtime simply disables that source. Give the variables an empty default as above: an environment that does not define them then falls back to the local files instead of failing.

`cache.ttl` can come from the environment too:

```yaml
parameters:
    env(TRANSLATION_CACHE_TTL): '3600'

remote_translation:
    cache:
        ttl: '%env(int:TRANSLATION_CACHE_TTL)%'
```

A literal `ttl` below 1 is rejected when the container is built. A value from the environment is checked when the catalog is created: below 1, or not a number, it throws instead of silently caching nothing.

## Where translations come from

Sources are tried in this order and the first one that has messages wins:

1. **CDN**: `GET <base_url>/<namespace>/translations/<PLATFORM>/<project>/translations.json`
2. **Redis**: `GET <key>`, holding the same JSON
3. **Local files**: one flat JSON file per supported locale

### File format

The CDN file and the Redis key hold the published envelope. Messages are read from `projects.<platform>.<project>`; `platform` and `project` are taken from the envelope itself and fall back to the configured `project`.

```json
{
    "version": 1700000000,
    "platform": "BACKEND",
    "project": "demo",
    "projects": {
        "BACKEND": {
            "demo": {
                "tr": { "demo.not_found": "Kayıt bulunamadı", "demo.max": "En fazla {max} adet" },
                "en": { "demo.not_found": "Record not found", "demo.max": "At most {max} items" }
            }
        }
    }
}
```

A bare map of locales is accepted as well: `{"tr": {...}, "en": {...}}`.

A local file is a flat map of one locale, for example `src/Resources/translations/en_messages_flat.json`:

```json
{
    "demo.not_found": "Record not found",
    "demo.max": "At most {max} items"
}
```

### Caching and republishing

- A loaded payload is kept in the configured cache pool for `cache.ttl` seconds and in memory for the current request.
- While a cached copy is in use, the `version` in Redis is read at most once every `cache.version_poll_seconds`. When it differs from the version in use, the Redis payload is adopted at once, so a republish reaches every instance within seconds. Without Redis, a republish is picked up when the cached copy expires.
- Long-running processes (workers, consumers) compare themselves with the pool at the same interval.
- If only the local files could be loaded, that copy is cached like any other. It is replaced early when the Redis poll finds a published version, otherwise when it expires.

### Failures

A failing source is logged as a `warning` and the next one is tried; a source that is switched off logs nothing. When no source has messages, one `error` is logged, keys are returned as they are, and the sources are left alone for 30 seconds so that an outage does not slow every request down. Nothing in this bundle throws into your code because a source, the cache pool or the logger failed.

## Usage

A message key is lowercase dot notation with at least two segments: `^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$`.

### In services

```php
use Skymoonsun\TranslationBundle\MessageTranslator;

final class ItemService
{
    public function __construct(private readonly MessageTranslator $translator)
    {
    }

    public function limitMessage(): string
    {
        return $this->translator->trans('demo.max', ['{max}' => 50]);   // "At most 50 items"
    }
}
```

| Method | Behaviour |
| --- | --- |
| `trans($key, $parameters = [], $default = null, $locale = null)` | Translates a key. May load the translations first, which can mean network I/O. |
| `transIfKey($text, $parameters = [], $locale = null)` | Translates `$text` when it looks like a key, returns it untouched otherwise. |
| `transAll($messages, $locale = null)` | Passes every string value through `transIfKey`; array keys are kept, other values are left alone. |
| `transCached($key, $parameters = [], $default = null, $locale = null)` | Like `trans`, but never performs network I/O: memory, the cache pool and the local files only. For error paths. |
| `MessageTranslator::isKey($text)` | Whether `$text` has the shape of a key. |
| `locale()` | The locale of the current request. |

A key resolves to the first of: the message in the requested locale, the message in the default locale, `$default`, the key itself. Placeholders are replaced verbatim, so the placeholder syntax is yours to choose (`{max}`, `{{ limit }}`, `%name%`).

Because `transIfKey` leaves plain sentences alone, an application can move to keys one message at a time. Translate before you concatenate: `transIfKey('demo.not_found: 42')` is not a key.

### In controllers

Add the trait to your base controller. The translator is injected through a `#[Required]` setter, so controller constructors stay as they are.

```php
use Skymoonsun\TranslationBundle\Controller\TranslatesMessages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

abstract class BaseController extends AbstractController
{
    use TranslatesMessages;

    protected function success(string $message, array $data = []): JsonResponse
    {
        return $this->json(['success' => true, 'message' => $this->translate($message), 'data' => $data]);
    }
}
```

`translate($message, $parameters = [])` and `translateAll($messages)` never throw: if translating fails for any reason, the input is returned.

### In exceptions

Throw the key and let the HTTP listener translate it:

```php
throw new NotFoundHttpException('demo.not_found');
```

### Locale

The headers in `locale_headers` are tried in order. Each is read like `Accept-Language` (`en-US,en;q=0.9,tr;q=0.8` gives `en`); the first header naming a supported locale wins. Without such a header, or outside a request (console, workers), `default_locale` is used.

## Exception listeners

Three optional `kernel.exception` listeners answer requests under `api_path_prefix` with this envelope:

```json
{ "success": false, "message": "Record not found", "errors": ["Record not found"], "code": "HTTP_ERROR" }
```

| Config | Priority | Handles | Response |
| --- | --- | --- | --- |
| `listeners.validation` | -16 | a 422 `HttpException` whose previous exception is a `ValidationFailedException` (what `#[MapRequestPayload]` throws) | 422, code `VALIDATION_ERROR`, one error per violation |
| `listeners.http_exception` | -32 | every other `HttpExceptionInterface` | status and headers of the exception, code `HTTP_ERROR` |
| `listeners.exception` | -64 | everything else | 500, code `INTERNAL_SERVER_ERROR` |

The priorities are negative on purpose. Error trackers and the framework's own exception logging run at priority 0 or higher, so they have always seen the exception before a response is set. Your own listeners, which default to priority 0, run first and win. Symfony's default error rendering runs at -128 and is only reached when none of these listeners answered.

All texts are resolved with `transCached`, so handling an error never waits for the network.

### HTTP listener

- A message that is a key is translated; a plain sentence is passed through unchanged; an empty message becomes `common.error`.
- A route that does not exist gives `common.route_not_found`, a wrong HTTP method `common.method_not_allowed`.
- Other messages produced by the framework itself (for instance for a malformed JSON body) are passed through in English.

### Validation listener

Use keys as constraint messages:

```php
#[Assert\NotBlank(message: 'validation.not_blank')]
#[Assert\Length(max: 255, maxMessage: 'validation.too_long')]
public string $title;
```

- `message` is `common.validation_failed`.
- Each violation becomes `"<label>: <text>"`, or just the text when it has no property path.
- The label comes from the property path: `items[0].startTime` is looked up as `validation.field.items` and `validation.field.start_time` and joined with ` / `. A segment without a translation stands for itself.
- The text is the translated message key; the violation's parameters are the placeholders, e.g. `"validation.too_long": "At most {{ limit }} characters."`. A message that is not a key is used as Symfony rendered it.
- A value of the wrong type in the request body is reported by Symfony before validation runs, with a fixed message. It is translated through `validation.invalid_type` (placeholder `{{ type }}`).
- `#[MapQueryString]` answers a failed validation with 404 by default, which this listener does not handle. Give it the same treatment with `#[MapQueryString(validationFailedStatusCode: 422)]`.

### Generic listener

Never shows the real exception message to the client. It does nothing while `kernel.debug` is on, so the framework's error page stays available during development.

A request the framework could not read (a body that is not valid JSON, for instance) never gets here: Symfony reports it as a 400 HTTP exception, which the HTTP listener answers.

### Keys the bundle looks up

Publish these to translate them; each has a built-in English default.

| Key | Default |
| --- | --- |
| `common.error` | An error occurred |
| `common.internal_server_error` | Internal server error |
| `common.validation_failed` | Validation failed |
| `common.route_not_found` | Route not found |
| `common.method_not_allowed` | Method not allowed |
| `validation.invalid_type` | This value should be of type {{ type }}. |
| `validation.field.<name>` | the property name |

## Status command

```bash
bin/console remote-translation:status            # state of every source, and what is in use
bin/console remote-translation:status --refresh  # drop the cached copy and load again first
```

It asks each source directly and reports `ok`, `empty`, `disabled` or `error` with a detail, then shows the source, version, load time and key count per locale of the copy in use. The exit code is 1 when no messages could be loaded.

A Redis key that does not exist is not an error for the application, it just falls through to the next source. A wrong key name or a wrong Redis therefore stays silent in the logs; this command is where you see it.

## Development

Docker is the only requirement.

```bash
make install                        # build the dev image and install dependencies
make test                           # run the test suite
make test ARGS='--filter CatalogTest'
make install test PHP_VERSION=8.1   # another PHP version
```

## License

MIT, see [LICENSE](LICENSE).
