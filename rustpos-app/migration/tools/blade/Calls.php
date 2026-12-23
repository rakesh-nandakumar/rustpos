<?php

use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;

/**
 * Calls of PHP and Laravel functions. The ones that only work on data become filters with PHP's
 * results; every other call is a model's or a service's, so its value must come with the data.
 */
final class Calls
{
    /** PHP function => [filter, type]: the first argument is what's filtered. */
    private const FILTERS = [
        'number_format' => ['number_format', 'string'], 'rtrim' => ['rtrim', 'string'], 'ltrim' => ['ltrim', 'string'],
        'trim' => ['trim', 'string'], 'round' => ['round', 'float'], 'floor' => ['floor', 'float'], 'ceil' => ['ceil', 'float'],
        'abs' => ['abs', 'num'], 'strtoupper' => ['strtoupper', 'string'], 'strtolower' => ['strtolower', 'string'],
        'mb_strtoupper' => ['upper', 'string'], 'mb_strtolower' => ['lower', 'string'], 'ucfirst' => ['ucfirst', 'string'],
        'substr' => ['substr', 'string'], 'mb_substr' => ['substr', 'string'], 'str_pad' => ['str_pad', 'string'],
        'str_repeat' => ['str_repeat', 'string'], 'strlen' => ['strlen', 'int'], 'md5' => ['md5', 'string'],
        'base64_encode' => ['base64_encode', 'string'], 'json_encode' => ['json_encode', 'string'], 'count' => ['count', 'int'],
        'array_sum' => ['sum', 'num'], 'array_slice' => ['array_slice', 'any'], 'array_values' => ['values', 'list'],
        'array_filter' => ['array_filter', 'any'], 'array_flip' => ['array_flip', 'map'], 'array_column' => ['pluck', 'list'],
        'array_key_last' => ['array_key_last', 'any'], 'array_keys' => ['array_keys', 'list'], 'array_reverse' => ['array_reverse', 'any'],
        'e' => ['e', 'html'], 'intval' => ['int', 'int'], 'floatval' => ['float', 'float'], 'strval' => ['string', 'string'],
    ];

    /** PHP function => test. */
    private const TESTS = [
        'filled' => 'filled', 'blank' => 'blank', 'is_array' => 'array', 'is_string' => 'string', 'is_numeric' => 'numeric',
        'is_null' => 'null', 'str_contains' => 'containing', 'str_starts_with' => 'starting_with', 'str_ends_with' => 'ending_with',
    ];

    /** A method of a collection, a date or a text => [filter, type], for a value that the view has. */
    private const METHODS = [
        'format' => ['date_format', 'string'], 'translatedFormat' => ['date_format', 'string'], 'count' => ['count', 'int'],
        'sum' => ['sum', 'num'], 'pluck' => ['pluck', 'list'], 'implode' => ['implode', 'string'], 'join' => ['implode', 'string'],
        'first' => ['first', 'any'], 'last' => ['last', 'any'], 'unique' => ['unique', 'list'], 'values' => ['values', 'list'],
        'keys' => ['array_keys', 'list'], 'filter' => ['array_filter', 'any'], 'max' => ['max', 'any'], 'min' => ['min', 'any'],
        'take' => ['take', 'any'], 'skip' => ['skip', 'any'], 'keyBy' => ['key_by', 'map'], 'where' => ['where', 'any'],
        'search' => ['search', 'any'], 'diffForHumans' => ['diff_for_humans', 'string'], 'toDateString' => ['date_format("Y-m-d")', 'string'],
        'flatten' => ['flatten', 'list'], 'sortBy' => ['sort_by', 'any'], 'get' => ['at', 'any'], 'timezone' => ['timezone', 'any'],
    ];

    private const SAME = ['all', 'toArray', 'toBase', 'toHtml', 'toString', 'copy', 'collect'];

    /** Methods that end in data: what they're called on may be a query, which the view doesn't have. */
    public function __construct(private Expressions $to) {}

    public function code(Expr $e): Code
    {
        try {
            $code = match (true) {
                $e instanceof Expr\FuncCall => $this->function($e),
                $e instanceof Expr\StaticCall => $this->static($e),
                default => $this->method($e),
            };
        } catch (Untranslatable) {
            $code = null;
        }

        return $code ?? $this->to->need($e);
    }

    private function arguments(array $args): string
    {
        $codes = array_map(fn (Node\Arg $arg) => $this->to->code($this->plain($arg))->text, $args);

        return $codes === [] ? '' : '('.implode(', ', $codes).')';
    }

    private function plain(Node\Arg $arg): Expr
    {
        if ($arg->unpack || $arg->value instanceof Expr\Closure || $arg->value instanceof Expr\ArrowFunction) {
            throw new Untranslatable('a function as an argument');
        }

        return $arg->value;
    }

    private function function(Expr\FuncCall $e): ?Code
    {
        if (! $e->name instanceof Node\Name) {
            return null;
        }
        $name = $e->name->getLast();
        $args = $e->args;
        $first = isset($args[0]) && ! $args[0]->unpack ? $args[0]->value : null;
        if ($name === 'round' && count($args) === 1) {
            $args[] = new Node\Arg(new Scalar\Int_(0));
        }
        if (isset(self::FILTERS[$name]) && $first && ! $first instanceof Expr\Closure) {
            [$filter, $type] = self::FILTERS[$name];

            return $this->to->code($first)->filter($filter.$this->arguments(array_slice($args, 1)), $type);
        }
        if (isset(self::TESTS[$name]) && $first) {
            $lenient = in_array($name, ['filled', 'blank'], true);

            return ($lenient ? $this->to->lenient($first) : $this->to->code($first))->test(self::TESTS[$name].$this->arguments(array_slice($args, 1)));
        }

        return match ($name) {
            'collect' => $first ? $this->to->code($first) : new Code('[]', 'list'),
            'optional' => $this->to->lenient($first)->filter('opt'),
            'implode' => $this->to->code($args[1]->value)->filter('implode'.$this->arguments([$args[0]]), 'string'),
            'str_replace' => $this->to->code($args[2]->value)->filter('str_replace'.$this->arguments([$args[0], $args[1]]), 'string'),
            'preg_replace' => $this->to->code($args[2]->value)->filter('preg_replace'.$this->arguments([$args[0], $args[1], ...array_slice($args, 3)]), 'string'),
            'preg_match' => count($args) === 2 ? $this->to->code($args[1]->value)->test('matching'.$this->arguments([$args[0]])) : null,
            'in_array' => $this->to->code($first)->test(isset($args[2]) ? 'in'.$this->arguments([$args[1]]) : 'loosely_in'.$this->arguments([$args[1]])),
            'array_key_exists' => $this->to->code($args[1]->value)->filter('at'.$this->arguments([$args[0]]))->test('defined'),
            'min', 'max' => new Code($name.$this->arguments($args), $this->numeric($args) ? 'num' : 'any'),
            'array_merge' => new Code('merge'.$this->arguments($args)),
            'array_map' => $this->mapped($this->to->code($args[1]->value), $first),
            'data_get' => $this->dataGet($args),
            'now' => new Code('now()', 'any'),
            'config' => $first instanceof Scalar\String_ && $first->value === 'app.name' ? new Code('app_name', 'any') : null,
            '__', 'trans' => count($args) === 1 && $first instanceof Scalar\String_ && is_string(__($first->value)) ? Code::string(__($first->value)) : null,
            'csrf_field', 'csrf_token' => new Code($name.'()', $name === 'csrf_field' ? 'html' : 'string'),
            'asset', 'url' => $first ? new Code($name.$this->arguments($args), 'string') : null,
            'session' => $first ? new Code('session'.$this->arguments([$args[0]])) : null,
            'file_get_contents' => $this->resource($first),
            default => null,
        };
    }

    private function numeric(array $args): bool
    {
        return array_filter($args, fn ($arg) => ! $this->to->code($this->plain($arg))->isNumber()) === [];
    }

    private function dataGet(array $args): ?Code
    {
        $code = $this->to->lenient($args[0]->value)->filter('dig'.$this->arguments([$args[1]]));

        return $code->filter('coalesce('.(isset($args[2]) ? $this->to->code($args[2]->value)->text : 'none').')');
    }

    /** `file_get_contents(resource_path('js/x.js'))`. */
    private function resource(?Expr $e): ?Code
    {
        $path = $e instanceof Expr\FuncCall && $e->name instanceof Node\Name && $e->name->getLast() === 'resource_path' ? $e->args[0]->value : null;

        return $path instanceof Scalar\String_ ? new Code('resource('.Code::string($path->value)->text.')', 'string') : null;
    }

    private function static(Expr\StaticCall $e): ?Code
    {
        if (! $e->class instanceof Node\Name || ! $e->name instanceof Node\Identifier) {
            return null;
        }
        $class = $e->class->getLast();
        $first = $e->args[0]->value ?? null;
        $rest = array_slice($e->args, 1);

        return match ($class.'::'.$e->name) {
            'Js::from' => $this->to->code($first)->filter('js', 'html'),
            'Arr::toCssClasses', 'Arr::toCssStyles' => $this->conditional($e->name->toString(), $first),
            'Str::plural' => $this->to->code($first)->filter('plural'.$this->arguments($rest), 'string'),
            'Str::limit' => $this->to->code($first)->filter('limit'.$this->arguments($rest), 'string'),
            'Str::headline' => $this->to->code($first)->filter('headline', 'string'),
            'Str::upper' => $this->to->code($first)->filter('upper', 'string'),
            'Str::lower' => $this->to->code($first)->filter('lower', 'string'),
            'Str::title' => $this->to->code($first)->filter('title', 'string'),
            'Str::substr' => $this->to->code($first)->filter('substr'.$this->arguments($rest), 'string'),
            'Str::of' => $this->to->code($first),
            'Carbon::parse' => count($e->args) === 1 ? $this->to->code($first) : null,
            'Quantity::format' => $this->to->code($first)->filter('quantity'.$this->arguments($rest), 'string'),
            'ProfitPresentation::amount' => $this->to->code($first)->filter('profit_amount'.$this->arguments($rest), 'string'),
            'ProfitPresentation::measure' => $this->to->code($first)->filter('profit_measure'.$this->arguments($rest), 'string'),
            'ProfitPresentation::ratio' => $this->to->code($first)->filter('profit_ratio'.$this->arguments($rest), 'any'),
            default => null,
        };
    }

    /** `['a', 'b' => $on]` as `css_classes("a", {"b": on})`. */
    private function conditional(string $method, Expr $list): ?Code
    {
        if (! $list instanceof Expr\Array_) {
            return null;
        }
        $entries = array_map(function (Node\ArrayItem $item) {
            $value = $this->to->code($item->value)->text;

            return $item->key === null ? $value : '{'.$this->to->code($item->key)->text.': '.$value.'}';
        }, $list->items);

        return new Code(($method === 'toCssClasses' ? 'css_classes' : 'css_styles').$this->to->layOut($entries, ['(', ')']), 'html');
    }

    private function method(Expr\MethodCall|Expr\NullsafeMethodCall $e): ?Code
    {
        if (! $e->name instanceof Node\Identifier || $this->isNeed($e)) {
            return null;
        }
        $name = $e->name->toString();
        $on = $e instanceof Expr\NullsafeMethodCall ? $this->to->lenient($e->var) : $this->to->code($e->var);
        if ($e instanceof Expr\NullsafeMethodCall && ! $e->var instanceof Expr\Variable) {
            $on = $on->filter('opt');
        }
        if (in_array($name, self::SAME, true)) {
            return $on;
        }

        return match ($name) {
            'isEmpty' => new Code($on->filter('count')->text.' == 0', 'bool', Code::COMPARE),
            'isNotEmpty' => new Code($on->filter('count')->text.' > 0', 'bool', Code::COMPARE),
            'contains' => $on->filter('values')->text !== '' && count($e->args) === 1 ? $this->to->code($this->plain($e->args[0]))->test("loosely_in({$on->text})") : null,
            'has' => $on->filter('at'.$this->arguments($e->args))->test('defined'),
            'money' => $this->to->code($e->args[0]->value)->filter("money({$on->text}.currencySymbol)", 'string'),
            'getKey' => new Code($on->at(Code::ATOM).'.id'),
            'map' => $this->mapped($on, $e->args[0]->value),
            default => $on->filter(self::METHODS[$name][0].$this->arguments($e->args), self::METHODS[$name][1]),
        };
    }

    /** `->map(fn ($v) => (float) $v)` as `|map("float")`, and `->map(fn ($v) => $v->name)` as `|pluck("name")`. */
    private function mapped(Code $on, Expr $function): ?Code
    {
        if (! $function instanceof Expr\ArrowFunction || count($function->params) !== 1) {
            throw new Untranslatable('a function as an argument');
        }
        $param = $function->params[0]->var->name;
        $own = $this->variables($function->expr);
        if ($own !== [$param]) {
            throw new Untranslatable('a function that uses other values');
        }
        $text = $this->to->code(Rewrite::nodes($function->expr, fn (Node $n) => $n instanceof Expr\Variable ? new Expr\ConstFetch(new Node\Name('PHP_INT_MAX')) : null))->text;
        if (! preg_match('/^'.PHP_INT_MAX.'(?:\|(\w+)(?:\(([^()]*)\))?)$/', $text, $match)) {
            throw new Untranslatable('a function of more than one step');
        }

        return $on->filter('map("'.$match[1].'"'.(($match[2] ?? '') !== '' ? ', '.$match[2] : '').')', 'list');
    }

    /** Whether a call's value must come with the data. */
    public function isNeed(Expr $e): bool
    {
        if ($e instanceof Expr\StaticCall) {
            return ! in_array($e->class instanceof Node\Name ? $e->class->getLast() : '', ['Str', 'Carbon', 'Js', 'Arr', 'Quantity', 'ProfitPresentation'], true);
        }
        if ($e instanceof Expr\FuncCall) {
            return ! $e->name instanceof Node\Name || in_array($e->name->getLast(), ['app', 'auth', 'filament', 'resolve', 'route', 'request', 'config'], true);
        }
        if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) {
            $name = $e->name instanceof Node\Identifier ? $e->name->toString() : '';
            $known = isset(self::METHODS[$name]) || in_array($name, [...self::SAME, 'isEmpty', 'isNotEmpty', 'contains', 'has', 'getKey', 'map'], true)
                || ($name === 'money' && $e->var instanceof Expr\Variable && str_starts_with((string) $e->var->name, 'doc'));
            if (! $known || ($e->var instanceof Expr\Variable && $e->var->name === 'this')) {
                return true;
            }
            foreach ($e->args as $arg) {
                $function = $arg->value instanceof Expr\Closure || $arg->value instanceof Expr\ArrowFunction;
                if ($function && ($name !== 'map' || ! $this->canMap($arg->value))) {
                    return true;
                }
            }

            return $this->isQuery($e->var);
        }

        return $e instanceof Expr\New_;
    }

    private function canMap(Expr $function): bool
    {
        try {
            return $this->mapped(new Code('x'), $function) !== null;
        } catch (Untranslatable) {
            return false;
        }
    }

    /** What a chain starts from: `$invoice->items()->count()` counts with a query. */
    private function isQuery(Expr $e): bool
    {
        return ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || $e instanceof Expr\StaticCall || $e instanceof Expr\New_
            || $e instanceof Expr\FuncCall) && $this->isNeed($e);
    }

    /**
     * What a needed value is called: the model it's asked of, if any, and the names of the calls.
     *
     * @return array{Expr|null, string}
     */
    public function nameOf(Expr $e): array
    {
        if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) {
            $method = $e->name instanceof Node\Identifier ? Code::snake($e->name->toString()) : 'call';
            $name = $this->withWords($method, $e->args);
            if ($e->var instanceof Expr\Variable && $e->var->name === 'this') {
                return [null, $name];
            }
            if ($this->isQuery($e->var)) {
                [$owner, $before] = $this->nameOf($e->var);

                return [$owner, $before === '' ? $name : $before.'_'.$name];
            }

            return [$e->var, $name];
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            [$owner, $before] = $this->nameOf($e->var);

            return [$owner, trim($before.'_'.($e->name instanceof Node\Identifier ? Code::snake($e->name->toString()) : ''), '_')];
        }

        return [null, $this->freeName($e)];
    }

    private function freeName(Expr $e): string
    {
        $class = fn ($node) => $node instanceof Node\Name ? Code::snake($node->getLast()) : '';

        return match (true) {
            $e instanceof Expr\Variable => is_string($e->name) ? Code::snake($e->name) : '',
            $e instanceof Expr\StaticCall, $e instanceof Expr\StaticPropertyFetch => $this->withWords($class($e->class).'_'.Code::snake($e->name->toString()), $e->args ?? []),
            $e instanceof Expr\New_ => $class($e->class),
            $e instanceof Expr\Instanceof_ => $this->nameOf($e->expr)[1].'_is_'.$class($e->class),
            $e instanceof Expr\Cast, $e instanceof Expr\Clone_ => $this->nameOf($e->expr)[1],
            $e instanceof Expr\FuncCall && $e->name instanceof Node\Name => $this->functionName($e),
            $e instanceof Expr\FuncCall && $e->name instanceof Expr\Variable => $this->withWords(Code::snake((string) $e->name->name), $e->args),
            default => '',
        };
    }

    private function functionName(Expr\FuncCall $e): string
    {
        $name = $e->name->getLast();
        $first = $e->args[0]->value ?? null;

        return match (true) {
            $name === 'app' && $first instanceof Expr\ClassConstFetch => Code::snake($first->class->getLast()),
            $name === 'route' && $first instanceof Scalar\String_ => Code::snake($first->value).'_url',
            default => $this->withWords(Code::snake($name), $e->args),
        };
    }

    /** The name with the texts among the arguments: `can('products', 'edit')` is `can_products_edit`. */
    private function withWords(string $name, array $args): string
    {
        foreach ($args as $arg) {
            if ($arg instanceof Node\Arg && $arg->value instanceof Scalar\String_ && preg_match('/^[\w .-]{1,30}$/', $arg->value->value)) {
                $name .= '_'.Code::snake($arg->value->value);
            } elseif ($arg instanceof Node\Arg && $arg->value instanceof Expr\PropertyFetch && $arg->value->name instanceof Node\Identifier) {
                $name .= '_'.Code::snake($arg->value->name->toString());
            }
        }

        return $name;
    }

    /** @return list<string> the PHP variables an expression uses, without its functions' own */
    public function variables(Node $e): array
    {
        $finder = new NodeFinder;
        $names = array_map(fn (Expr\Variable $v) => is_string($v->name) ? $v->name : '', $finder->findInstanceOf([$e], Expr\Variable::class));
        $own = array_map(fn (Node\Param $p) => $p->var->name, $finder->findInstanceOf([$e], Node\Param::class));

        return array_values(array_unique(array_diff($names, $own, ['this', ''])));
    }
}
