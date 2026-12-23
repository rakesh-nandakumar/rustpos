<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;

/** Translates PHP expressions to Jinja, from their syntax trees. */
final class Expressions
{
    private const RESERVED = ['loop', 'self', 'true', 'false', 'none', 'not', 'and', 'or', 'in', 'is', 'if', 'else', 'ns', 'filament'];

    /** @var array<string,string> PHP variable => type, for the ones the view assigns */
    public array $types = [];

    /** @var array<string,true> variables that must outlive a loop: they're kept on `ns` */
    public array $lasting = [];

    /** @var array<string,string> PHP variable => where its value comes from in the view's data */
    public array $paths = [];

    /** @var array<string,true> variables the view itself assigns */
    public array $own = [];

    /** @var list<array{name: string, scalar: bool, depends: array<string,true>}> the loops around */
    public array $loops = [];

    private Calls $calls;

    public function __construct(private Source $source, public Needs $needs)
    {
        $this->calls = new Calls($this);
    }

    public static function name(string $php): string
    {
        $name = Code::snake($php);

        return in_array($name, self::RESERVED, true) ? $name.'_' : $name;
    }

    public function variable(string $php): string
    {
        return (isset($this->lasting[$php]) ? 'ns.' : '').self::name($php);
    }

    public function code(Expr $e): Code
    {
        return match (true) {
            $e instanceof Scalar\String_ => Code::string($e->value),
            $e instanceof Scalar\Int_, $e instanceof Scalar\Float_ => Code::value($e->value),
            $e instanceof Scalar\InterpolatedString => $this->concat($this->parts($e)),
            $e instanceof Expr\Variable => $this->readVariable($e),
            $e instanceof Expr\PropertyFetch, $e instanceof Expr\ArrayDimFetch => $this->fetch($e, false),
            $e instanceof Expr\NullsafePropertyFetch => $this->fetch($e, true)->filter('opt'),
            $e instanceof Expr\ConstFetch, $e instanceof Expr\ClassConstFetch, $e instanceof Expr\StaticPropertyFetch => $this->constant($e),
            $e instanceof Expr\Array_ => $this->array($e),
            $e instanceof BinaryOp => $this->binary($e),
            $e instanceof Expr\BooleanNot, $e instanceof Expr\Isset_, $e instanceof Expr\Empty_ => $this->truth($e),
            $e instanceof Expr\UnaryMinus => new Code('-'.$this->number($e->expr)->at(Code::UNARY), $this->number($e->expr)->type, Code::UNARY),
            $e instanceof Expr\Ternary => $this->ternary($e),
            $e instanceof Expr\Match_ => $this->matching($e),
            $e instanceof Expr\Cast => $this->cast($e),
            $e instanceof Expr\Clone_ => $this->code($e->expr),
            $e instanceof Expr\FuncCall, $e instanceof Expr\MethodCall, $e instanceof Expr\NullsafeMethodCall, $e instanceof Expr\StaticCall => $this->calls->code($e),
            default => $this->need($e),
        };
    }

    /** A condition with PHP's idea of truth. */
    public function truth(Expr $e): Code
    {
        if ($e instanceof Expr\BooleanNot) {
            return $this->truth($e->expr)->negated();
        }
        if ($e instanceof BinaryOp\BooleanAnd || $e instanceof BinaryOp\LogicalAnd) {
            return new Code($this->truth($e->left)->at(Code::AND).' and '.$this->truth($e->right)->at(Code::AND), 'bool', Code::AND);
        }
        if ($e instanceof BinaryOp\BooleanOr || $e instanceof BinaryOp\LogicalOr) {
            return new Code($this->truth($e->left)->at(Code::OR).' or '.$this->truth($e->right)->at(Code::OR), 'bool', Code::OR);
        }
        if ($e instanceof Expr\Isset_) {
            $all = array_map(fn (Expr $var) => $this->lenient($var)->test('set')->text, $e->vars);

            return new Code(implode(' and ', $all), 'bool', count($all) > 1 ? Code::AND : Code::TEST);
        }
        if ($e instanceof Expr\Empty_) {
            return $this->lenient($e->expr)->test('empty');
        }
        if ($e instanceof Expr\Cast\Bool_) {
            return $this->truth($e->expr);
        }
        $code = $this->code($e);

        return $code->type === 'bool' ? $code : $code->test('truthy');
    }

    /** For `??`, `isset` and `?->`: a missing step gives a missing value, not an error. */
    public function lenient(Expr $e): Code
    {
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch || $e instanceof Expr\ArrayDimFetch) {
            return $this->fetch($e, true);
        }

        return $this->code($e);
    }

    private function readVariable(Expr\Variable $e): Code
    {
        if (! is_string($e->name) || $e->name === 'this') {
            throw new Untranslatable('a variable variable');
        }
        $this->noteRead($e);

        return new Code($this->variable($e->name), $this->types[$e->name] ?? 'any');
    }

    /** `$a->b`, `$a['b']` and `$a[$b]`. */
    private function fetch(Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\ArrayDimFetch $e, bool $lenient): Code
    {
        if ($e->var instanceof Expr\Variable && $e->var->name === 'this' && $e->name instanceof Node\Identifier) {
            $this->needs->add(self::name($e->name->toString()), $this->source->text($e), $this->source->line($e), false);

            return new Code(self::name($e->name->toString()));
        }
        if ($e->var instanceof Expr\Variable && $e->var->name === 'loop') {
            return $this->loopProperty($e);
        }
        $from = $lenient ? $this->lenient($e->var) : $this->code($e->var);
        if ($lenient && $this->mayMiss($e->var) && ! str_ends_with($from->text, '|opt')) {
            $from = $from->filter('opt');
        }
        $this->noteRead($e);
        $key = $e instanceof Expr\ArrayDimFetch ? $e->dim : $e->name;
        if ($key === null) {
            throw new Untranslatable('an append');
        }
        if ($key instanceof Node\Identifier || $key instanceof Scalar\String_) {
            $key = $key instanceof Scalar\String_ ? $key->value : $key->toString();

            return preg_match('/^[A-Za-z_]\w*$/', $key)
                ? new Code($from->at(Code::ATOM).'.'.$key)
                : new Code($from->at(Code::ATOM).'['.Code::string($key)->text.']');
        }
        if ($key instanceof Scalar\Int_) {
            return new Code($from->at(Code::ATOM)."[{$key->value}]");
        }

        return $from->filter('at('.$this->code($key)->text.')');
    }

    /** Whether a step before this one can be missing or null. */
    private function mayMiss(Expr $e): bool
    {
        return $e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch || $e instanceof Expr\ArrayDimFetch
            || $e instanceof Expr\NullsafeMethodCall;
    }

    private function loopProperty(Expr $e): Code
    {
        $name = $e->name instanceof Node\Identifier ? $e->name->toString() : '';
        [$jinja, $type] = match ($name) {
            'iteration' => ['index', 'int'], 'index' => ['index0', 'int'], 'count' => ['length', 'int'],
            'remaining' => ['revindex0', 'int'], 'first', 'last' => [$name, 'bool'],
            default => throw new Untranslatable("\$loop->{$name}"),
        };

        return new Code("loop.{$jinja}", $type);
    }

    private function constant(Expr $e): Code
    {
        try {
            if ($e instanceof Expr\ConstFetch) {
                return Code::value(constant($e->name->getLast()));
            }
            if ($e->class instanceof Node\Name && $e->name instanceof Node\Identifier) {
                return Code::value($e->name->toString() === 'class' ? $e->class->toString() : constant($e->class->toString().'::'.$e->name));
            }
        } catch (Error) {
        }

        return $this->need($e);
    }

    private function array(Expr\Array_ $e): Code
    {
        $keyed = array_filter($e->items, fn ($item) => $item->key !== null) !== [];
        $parts = [[]];
        foreach ($e->items as $item) {
            if ($item->unpack) {
                $parts[] = $this->code($item->value)->at(Code::CONCAT);
                $parts[] = [];

                continue;
            }
            $value = $this->code($item->value)->text;
            $key = $keyed ? $this->arrayKey($item->key).': ' : '';
            $parts[array_key_last($parts)][] = $key.$value;
        }
        $brackets = $keyed ? ['{', '}'] : ['[', ']'];
        $lists = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $lists[] = $part;
            } elseif ($part !== [] || count($parts) === 1) {
                $lists[] = $this->layOut($part, $brackets);
            }
        }
        if ($keyed && count($lists) > 1) {
            return new Code('merge('.implode(', ', $lists).')', 'map');
        }

        return new Code(implode(' + ', $lists), $keyed ? 'map' : 'list', count($lists) > 1 ? Code::ADD : Code::ATOM);
    }

    private function arrayKey(?Expr $key): string
    {
        return $key ? $this->code($key)->text : throw new Untranslatable('an array with and without keys');
    }

    /** On one line, or one entry per line when that gets long. */
    public function layOut(array $entries, array $brackets): string
    {
        $line = $brackets[0].implode(', ', $entries).$brackets[1];
        if (strlen($line) <= 110) {
            return $line;
        }
        $entries = array_map(fn ($entry) => '    '.str_replace("\n", "\n    ", $entry), $entries);

        return $brackets[0]."\n".implode(",\n", $entries)."\n".$brackets[1];
    }

    private function binary(BinaryOp $e): Code
    {
        if ($e instanceof BinaryOp\Coalesce) {
            $left = $this->lenient($e->left);
            $right = $this->code($e->right);

            return $left->filter("coalesce({$right->text})", $left->type === $right->type ? $left->type : 'any');
        }
        if ($e instanceof BinaryOp\Concat) {
            return $this->concat($this->parts($e));
        }
        if ($e instanceof BinaryOp\BooleanAnd || $e instanceof BinaryOp\BooleanOr || $e instanceof BinaryOp\LogicalAnd || $e instanceof BinaryOp\LogicalOr) {
            return $this->truth($e);
        }
        $arithmetic = ['+' => Code::ADD, '-' => Code::ADD, '*' => Code::MULTIPLY, '/' => Code::MULTIPLY, '%' => Code::MULTIPLY];
        $sign = $e->getOperatorSigil();
        if (isset($arithmetic[$sign])) {
            return $this->arithmetic($e, $sign, $arithmetic[$sign]);
        }

        return $this->comparison($e, $sign);
    }

    private function arithmetic(BinaryOp $e, string $sign, int $level): Code
    {
        [$left, $right] = [$this->number($e->left), $this->number($e->right)];
        $type = match (true) {
            $sign === '%' => 'int',
            $left->type === 'float' || $right->type === 'float' => 'float',
            $sign !== '/' && $left->type === 'int' && $right->type === 'int' => 'int',
            default => 'num',
        };

        return new Code($left->at($level)." {$sign} ".$right->at($level + 1), $type, $level);
    }

    public function number(Expr $e): Code
    {
        $code = $this->code($e);

        return $code->isNumber() ? $code : $code->filter('num', 'num');
    }

    private function comparison(BinaryOp $e, string $sign): Code
    {
        foreach ([[$e->left, $e->right], [$e->right, $e->left]] as [$value, $literal]) {
            if (in_array($sign, ['===', '!=='], true) && $literal instanceof Expr\ConstFetch) {
                $test = $this->code($value)->test(['null' => 'null', 'true' => 'true', 'false' => 'false'][strtolower($literal->name->toString())]);

                return $sign === '===' ? $test : $test->negated();
            }
        }
        [$left, $right] = [$this->code($e->left), $this->code($e->right)];
        $words = ['==' => 'eq', '!=' => 'ne', '<' => 'lt', '<=' => 'le', '>' => 'gt', '>=' => 'ge'];
        $plain = ($left->isNumber() && $right->isNumber()) || $this->isWord($e->left) || $this->isWord($e->right);
        if (in_array($sign, ['===', '!=='], true) || $plain) {
            return new Code($left->at(Code::ADD).' '.substr($sign, 0, strlen($sign) === 3 ? 2 : null).' '.$right->at(Code::ADD), 'bool', Code::COMPARE);
        }

        return isset($words[$sign]) ? $left->test("{$words[$sign]}({$right->text})") : $this->need($e);
    }

    /** A text that PHP only compares as text. */
    private function isWord(Expr $e): bool
    {
        return $e instanceof Scalar\String_ && $e->value !== '' && ! is_numeric($e->value);
    }

    private function ternary(Expr\Ternary $e): Code
    {
        if ($e->if === null) {
            return $this->lenient($e->cond)->filter('or_else('.$this->code($e->else)->text.')');
        }
        $condition = $this->truth($e->cond);
        [$then, $else] = [$this->code($e->if), $this->code($e->else)];

        return $this->choose($condition, $then, $else);
    }

    private function choose(Code $condition, Code $then, Code $else): Code
    {
        $type = match (true) {
            $then->type === $else->type => $then->type,
            $then->isNumber() && $else->isNumber() => 'num',
            default => 'any',
        };

        return new Code($then->at(Code::OR).' if '.$condition->at(Code::OR).' else '.$else->at(Code::COND), $type, Code::COND);
    }

    private function matching(Expr\Match_ $e): Code
    {
        $onTrue = $e->cond instanceof Expr\ConstFetch && strtolower($e->cond->name->toString()) === 'true';
        $result = new Code('none', 'null');
        foreach (array_reverse($e->arms) as $arm) {
            $value = $this->code($arm->body);
            if ($arm->conds === null) {
                $result = $value;

                continue;
            }
            $conds = array_map(fn (Expr $cond) => $onTrue ? $this->truth($cond) : $this->code(new BinaryOp\Identical($e->cond, $cond)), $arm->conds);
            $any = count($conds) === 1 ? $conds[0] : new Code(implode(' or ', array_map(fn (Code $c) => $c->at(Code::OR), $conds)), 'bool', Code::OR);
            $result = $this->choose($any, $value, $result);
        }

        return $result;
    }

    private function cast(Expr\Cast $e): Code
    {
        $code = $this->code($e->expr);
        [$filter, $type] = match (true) {
            $e instanceof Expr\Cast\Double => ['float', 'float'],
            $e instanceof Expr\Cast\Int_ => ['int', 'int'],
            $e instanceof Expr\Cast\String_ => ['string', 'string'],
            $e instanceof Expr\Cast\Array_ => ['array', 'any'],
            $e instanceof Expr\Cast\Object_ => ['object', 'any'],
            default => [null, null],
        };
        if ($e instanceof Expr\Cast\Bool_) {
            return $this->truth($e->expr);
        }

        return $filter === null ? $this->need($e) : ($code->type === $type ? $code : $code->filter($filter, $type));
    }

    /** @return list<Expr|string> the pieces of a concatenation or of a text with variables in it */
    public function parts(Expr $e): array
    {
        if ($e instanceof BinaryOp\Concat) {
            return [...$this->parts($e->left), ...$this->parts($e->right)];
        }
        if ($e instanceof Scalar\InterpolatedString) {
            return array_merge(...array_map(fn ($part) => $part instanceof Node\InterpolatedStringPart ? [$part->value] : $this->parts($part), $e->parts));
        }

        return [$e instanceof Scalar\String_ ? $e->value : $e];
    }

    /** @param  list<Expr|string>  $parts */
    private function concat(array $parts): Code
    {
        $codes = [];
        foreach ($parts as $part) {
            $code = is_string($part) ? Code::string($part) : $this->code($part);
            $codes[] = in_array($code->type, ['string', 'int', 'html'], true) ? $code : $code->filter('string', 'string');
        }
        if (count($codes) === 1) {
            return $codes[0]->type === 'int' ? $codes[0]->filter('string', 'string') : $codes[0];
        }

        return new Code(implode(' ~ ', array_map(fn (Code $code) => $code->at(Code::MULTIPLY), $codes)), 'string', Code::CONCAT);
    }

    /**
     * The value must come with the data. It goes on the innermost loop's item when it depends on
     * one, and else on the model it belongs to, or at the top.
     */
    public function need(Expr $e): Code
    {
        [$owner, $name] = $this->calls->nameOf($e);
        $php = $this->source->text($e) ?: (new PhpParser\PrettyPrinter\Standard)->prettyPrintExpr($e);
        $line = $this->source->line($e);
        if ($name === '') {
            throw new Untranslatable($php);
        }
        $item = $this->itemOf($e);
        if ($owner !== null && ($item === null || $this->rootOf($owner) === $item['name'] || $this->dependsOn($owner, $item['name']))) {
            $from = $this->lenient($owner);
            $path = $this->path($owner);
            $full = $this->needs->add(($path ?? $from->text).'.'.$name, $php, $line, true);
            $code = new Code($from->at(Code::ATOM).'.'.substr($full, strrpos($full, '.') + 1));

            return $e instanceof Expr\NullsafeMethodCall ? $code->filter('opt') : $code;
        }
        $prefix = $owner !== null ? implode('_', array_filter([$this->flat($owner), $name])) : $name;
        if ($item !== null && $item['scalar']) {
            $full = $this->needs->add($prefix, $php, $line, true);

            return (new Code($full))->filter('at('.$this->variable($item['name']).')');
        }
        if ($item !== null) {
            $path = $this->paths[$item['name']] ?? self::name($item['name']);
            $full = $this->needs->add("{$path}.{$prefix}", $php, $line, true);

            return new Code($this->variable($item['name']).'.'.substr($full, strrpos($full, '.') + 1));
        }

        return new Code($this->needs->add(self::name($prefix), $php, $line, true));
    }

    private function flat(Expr $owner): string
    {
        return Code::snake(preg_replace('/\W+/', '_', $this->lenient($owner)->text));
    }

    /** The innermost loop that the expression's value changes with. */
    private function itemOf(Expr $e): ?array
    {
        $names = $this->calls->variables($e);
        foreach (array_reverse($this->loops) as $loop) {
            foreach ($names as $name) {
                if (isset($loop['depends'][$name])) {
                    return $loop;
                }
            }
        }

        return null;
    }

    private function dependsOn(Expr $owner, string $item): bool
    {
        foreach ($this->loops as $loop) {
            if ($loop['name'] === $item) {
                return array_filter($this->calls->variables($owner), fn ($name) => isset($loop['depends'][$name])) !== [];
            }
        }

        return false;
    }

    private function rootOf(Expr $e): ?string
    {
        while (isset($e->var)) {
            $e = $e->var;
        }

        return $e instanceof Expr\Variable && is_string($e->name) ? $e->name : null;
    }

    /** `invoice.items[].name`: where a value sits in the view's data, or null if the view made it. */
    public function path(Expr $e): ?string
    {
        if ($e instanceof Expr\Variable && is_string($e->name)) {
            return $this->paths[$e->name] ?? (isset($this->own[$e->name]) || $e->name === 'loop' ? null : self::name($e->name));
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            if ($e->var instanceof Expr\Variable && $e->var->name === 'this') {
                return $e->name instanceof Node\Identifier ? self::name($e->name->toString()) : null;
            }
            $path = $this->path($e->var);

            return $path === null || ! $e->name instanceof Node\Identifier ? null : $path.'.'.$e->name;
        }
        if ($e instanceof Expr\ArrayDimFetch) {
            $path = $this->path($e->var);

            return match (true) {
                $path === null => null,
                $e->dim instanceof Scalar\String_ => $path.'.'.$e->dim->value,
                default => $path.'[]',
            };
        }
        if ($e instanceof BinaryOp\Coalesce) {
            return $this->path($e->left);
        }
        if ($e instanceof Expr\FuncCall && $e->name instanceof Node\Name && in_array($e->name->getLast(), ['collect', 'optional'], true)) {
            return $this->path($e->args[0]->value);
        }
        if ($e instanceof Expr\MethodCall && $this->calls->isNeed($e)) {
            $code = $this->need($e)->text;

            return str_contains($code, '|') ? null : $this->fullPath($e, $code);
        }

        return null;
    }

    private function fullPath(Expr\MethodCall $e, string $code): string
    {
        [$owner] = $this->calls->nameOf($e);
        $path = $owner !== null ? $this->path($owner) : null;

        return $path === null ? $code : $path.'.'.substr($code, strrpos('.'.$code, '.'));
    }

    private function noteRead(Expr $e): void
    {
        $path = $this->path($e);
        if ($path !== null && $path !== '') {
            $this->needs->add($path, $this->source->text($e) ?: '$'.$path, $this->source->line($e), false);
        }
    }

    public function isInLoop(): bool
    {
        return $this->loops !== [];
    }
}
