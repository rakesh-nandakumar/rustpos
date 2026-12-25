<?php

use App\Services\CurrentContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/**
 * A scenario's `screen` step: opens a page of a panel and presses its buttons.
 *
 * @param  list<array<string,mixed>>  $press  each one a request of the browser, with any of
 *         `set` (fields by path), `call` (a method, with `args`), `mount` (an action's modal: its
 *         name, with `arguments` and `context`) and `submit` (fields of the open modal, which is then confirmed).
 *         With `returns`, the answer also has what the method returned.
 *         In a path, `#0` stands for the first row of a repeater, whatever its key.
 * @param  ?string  $relation  presses in this relation manager instead of in the page
 * @return list<array<string,mixed>> what the page said after each press
 */
function press_screen(string $url, array $press = [], ?string $relation = null): array
{
    // As IdentifyTenant does for a request, and so the times that a screen writes are the tenant's.
    $before = date_default_timezone_get();
    $now = Illuminate\Support\Carbon::now();
    $context = app(CurrentContext::class);
    try {
        if ($context->hasTenant()) {
            date_default_timezone_set($context->timezone());
            config(['app.timezone' => $context->timezone()]);
            Illuminate\Support\Carbon::setTestNow($now->clone()->setTimezone($context->timezone()));
            Carbon\CarbonImmutable::setTestNow(Illuminate\Support\Carbon::getTestNow()->toImmutable());
        }

        return press_buttons($url, $press, $relation);
    } finally {
        date_default_timezone_set($before);
        config(['app.timezone' => $before]);
        Illuminate\Support\Carbon::setTestNow($now);
        Carbon\CarbonImmutable::setTestNow($now->toImmutable());
    }
}

function press_buttons(string $url, array $press, ?string $relation): array
{
    config(['app.url' => 'http://localhost']);
    URL::forceRootUrl('http://localhost');
    Illuminate\Support\Facades\View::share('errors', new Illuminate\Support\ViewErrorBag);
    $context = app(CurrentContext::class);
    $panel = $context->hasTenant() ? 'app' : 'central';
    if ($panel === 'app') {
        URL::defaults(['workspace' => $context->tenant()->slug]);
        $context->hasExplicitBranch() || $context->setAllBranches();
    }
    Filament::setCurrentPanel(Filament::getPanel($panel));
    Filament::bootCurrentPanel();

    $request = Illuminate\Http\Request::create("http://localhost{$url}");
    $route = Illuminate\Support\Facades\Route::getRoutes()->match($request);
    $class = Illuminate\Support\Str::before($route->getAction('uses'), '@');
    $parameters = Illuminate\Support\Arr::except($route->parameters(), ['workspace']);
    $status = fn ($test): int => (fn () => $this->lastState->getResponse()->getStatusCode())->call($test);
    try {
        $test = Livewire::withQueryParams($request->query())->test($class, $parameters);
        if ($relation !== null) {
            $page = $test->instance();
            foreach ($page->getRelationManagers() as $manager) {
                $manager = $manager instanceof Filament\Resources\RelationManagers\RelationManagerConfiguration ? $manager->relationManager : $manager;
                if ($manager::getRelationshipName() === $relation) {
                    $test = Livewire::test($manager, ['ownerRecord' => $page->getRecord(), 'pageClass' => $class]);
                }
            }
        }
        if ($test->instance() === null) {
            return [['refused' => $status($test)]];
        }
    } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $refusal) {
        return [['refused' => $refusal->getStatusCode()]];
    } catch (Illuminate\Auth\Access\AuthorizationException) {
        return [['refused' => 403]];
    }
    $answers = [];
    $state = screen_fields($test->instance());
    session()->forget(['filament.notifications', 'filament.claimed_notifications']);
    foreach ($press as $one) {
        $updates = $calls = [];
        foreach ($one['set'] ?? [] as $path => $value) {
            $updates[row_path($path, $test->instance(), toKeys: true)] = $value;
        }
        if (isset($one['mount'])) {
            $calls[] = ['method' => 'mountAction', 'params' => [$one['mount'], $one['arguments'] ?? [], $one['context'] ?? []], 'path' => ''];
        }
        if (isset($one['submit'])) {
            $last = array_key_last($test->instance()->mountedActions ?? []) ?? 0;
            foreach ($one['submit'] as $name => $value) {
                $updates[row_path("mountedActions.{$last}.data.{$name}", $test->instance(), toKeys: true)] = $value;
            }
            $calls[] = ['method' => 'callMountedAction', 'params' => [], 'path' => ''];
        }
        if (isset($one['call'])) {
            $calls[] = ['method' => $one['call'], 'params' => $one['args'] ?? [], 'path' => ''];
        }
        try {
            $test->update(calls: $calls, updates: $updates);
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $refusal) {
            $answers[] = ['refused' => $refusal->getStatusCode()];
            break;
        }
        if ($status($test) !== 200) {
            $answers[] = ['refused' => $status($test)];
            break;
        }
        $before = $state;
        $state = screen_fields($test->instance());
        $answers[] = screen_answer($test) + [
            // What the press changed; a field that's gone is null.
            'state' => array_filter($state, fn ($value, $path) => ($before[$path] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)
                + array_map(fn () => null, array_diff_key($before, $state)),
        ] + (empty($one['returns']) ? [] : ['returned' => $test->effects['returns'][0] ?? null]);
    }

    return $answers;
}

function screen_answer(\Livewire\Features\SupportTesting\Testable $test): array
{
    $page = $test->instance();
    $text = fn ($value): ?string => $value === null || $value === '' ? null
        : trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5)));
    $errors = [];
    foreach ($test->errors()->toArray() as $path => $messages) {
        $errors[row_path($path, $page, toKeys: false)] = $messages[0];
    }
    $redirect = $test->effects['redirect'] ?? null;

    return [
        'errors' => $errors,
        'notifications' => array_map(fn (array $one): array => [
            'title' => $text($one['title'] ?? null),
            'body' => $text($one['body'] ?? null),
            'status' => $one['status'] ?? null,
        ], array_values(array_merge(session()->pull('filament.claimed_notifications', []), session()->pull('filament.notifications', [])))),
        'redirect' => $redirect === null ? null : str_replace('http://localhost', '', $redirect),
        'download' => $test->effects['download']['name'] ?? null,
        'modals' => array_column($page->mountedActions ?? [], 'name'),
    ];
}

/** @return array<string,mixed> the fields of the page and of its open modals */
function screen_fields(object $page): array
{
    $state = [];
    screen_state($page->data ?? [], 'data', $state);
    foreach ($page->mountedActions ?? [] as $index => $action) {
        screen_state($action['data'] ?? [], "modal.{$index}", $state);
    }

    return $state;
}

/** `data.items.#0.quantity` with the row's own key, or the other way around. */
function row_path(string $path, object $page, bool $toKeys): string
{
    $data = (array) $page;
    $parts = [];
    foreach (explode('.', $path) as $part) {
        $data = is_array($data) ? $data : [];
        $rows = array_values(array_filter(array_keys($data), is_row_key(...)));
        $key = $toKeys && preg_match('/^#(\d+)$/', $part, $row) ? $rows[(int) $row[1]] : $part;
        $parts[] = $toKeys || ! is_row_key($part) ? $key : '#'.array_search($part, $rows, true);
        $data = $data[$key] ?? [];
    }

    return implode('.', $parts);
}

function is_row_key(int|string $key): bool
{
    return is_string($key) && preg_match('/^(record-\d+|[0-9a-f]{8}-[0-9a-f-]{27})$/', $key) === 1;
}

/** Every field with its value, by path. Rows with a random key are numbered. */
function screen_state(array $data, string $path, array &$state): void
{
    $row = 0;
    foreach ($data as $key => $value) {
        if (in_array($key, ['created_at', 'updated_at'], true)) {
            continue;
        }
        if (is_row_key($key)) {
            $key = '#'.$row++;
        }
        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_float($value) && floor($value) === $value => (int) $value,
            is_string($value) && preg_match('/^(\d{4}-\d\d-\d\d)T(\d\d:\d\d:\d\d)\.\d+Z$/', $value, $date) === 1 => "{$date[1]} {$date[2]}",
            $value instanceof Illuminate\Contracts\Support\Arrayable => $value->toArray(),
            default => $value,
        };
        if (is_array($value) && $value !== []) {
            screen_state($value, "{$path}.{$key}", $state);
        } elseif ($value !== null && $value !== []) {
            // An empty field is the same as one that isn't there.
            $state["{$path}.{$key}"] = $value;
        }
    }
}
