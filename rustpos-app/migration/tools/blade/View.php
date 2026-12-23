<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/** What has to be known of a whole view before any of it is written: its functions, services and variables. */
final class View
{
    /** @var list<Block> */
    public array $blocks;

    /** @var array<string,Expr\ArrowFunction|Expr\Closure> `$money = fn (..) => ..` */
    public array $functions = [];

    /** @var array<string,Expr> `$settings = app(Settings::class)`: nothing to print, only asked for values */
    private array $services = [];

    /** @var array<string,int> how often each variable is assigned */
    private array $assigned = [];

    /** @var list<array{name: string, write: bool, at: int, loops: list<int>, inside: list<int>}> in the order of the text */
    private array $uses = [];

    /** @param  array<string,Expr>  $inherited  functions that the views including this one define */
    public function __construct(public readonly Source $source, array $inherited, private Closure $readsOf)
    {
        $this->blocks = (new Tree($source))->build();
        $this->functions = $inherited;
        $this->countAssignments($this->blocks);
        $this->blocks = $this->inline($this->blocks);
        $this->follow($this->blocks, [], []);
    }

    private function countAssignments(array $blocks): void
    {
        foreach ($blocks as $block) {
            if ($block->kind === 'set') {
                $this->assigned[$block->is['name']] = ($this->assigned[$block->is['name']] ?? 0) + 1;
            }
            array_map($this->countAssignments(...), self::bodies($block));
        }
    }

    /** @return list<list<Block>> */
    public static function bodies(Block $block): array
    {
        return match ($block->kind) {
            'if' => array_column($block->is['branches'], 1),
            'loop' => [$block->is['body'], $block->is['else']],
            'range', 'component', 'slot', 'error' => [$block->is['body']],
            default => [],
        };
    }

    /**
     * Puts the bodies of the view's own functions where they're called.
     *
     * @param  list<Block>  $blocks
     * @return list<Block>
     */
    private function inline(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if ($block->kind === 'set' && $this->assigned[$block->is['name']] === 1 && $this->isDefinition($block)) {
                continue;
            }
            foreach ($block->is as $key => $value) {
                $block->is[$key] = $this->inlineIn($value);
            }
            $out[] = $block;
        }

        return $out;
    }

    private function inlineIn(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Expr => $this->expand($value),
            is_array($value) && ($value[0] ?? null) instanceof Block => $this->inline($value),
            is_array($value) => array_map($this->inlineIn(...), $value),
            default => $value,
        };
    }

    private function isDefinition(Block $block): bool
    {
        $name = $block->is['name'];
        $value = $block->is['value'];
        if ($value instanceof Expr\ArrowFunction || $value instanceof Expr\Closure) {
            $this->functions[$name] = $this->expand($value);

            return true;
        }
        $service = $value instanceof Expr\FuncCall && $value->name instanceof Node\Name && in_array($value->name->getLast(), ['app', 'auth', 'filament', 'resolve'], true);
        if ($service || ($value instanceof Expr\FuncCall && $value->name instanceof Expr\Variable && $value->name->name === 'getLivewire')) {
            $this->services[$name] = $value;

            return true;
        }

        return false;
    }

    private function expand(Expr $e): Expr
    {
        return Rewrite::nodes($e, function (Node $n) {
            if ($n instanceof Expr\FuncCall && $n->name instanceof Expr\Variable && isset($this->functions[$n->name->name])) {
                return Rewrite::call($this->functions[$n->name->name], $n->args);
            }

            return $n instanceof Expr\Variable && is_string($n->name) && isset($this->services[$n->name]) ? $this->services[$n->name] : null;
        });
    }

    /** Lists each reading and writing of a variable with the loops and blocks around it. */
    private function follow(array $blocks, array $loops, array $inside): void
    {
        foreach ($blocks as $block) {
            $id = spl_object_id($block);
            $is = $block->is;
            foreach ($is as $key => $value) {
                if ($value instanceof Expr && ! ($block->kind === 'loop' && in_array($key, ['key', 'value'], true))) {
                    $this->reads($value, $loops, $inside);
                }
            }
            if ($block->kind === 'if') {
                foreach ($is['branches'] as [$condition]) {
                    $condition && $this->reads($condition, $loops, $inside);
                }
            }
            if ($block->kind === 'include') {
                foreach (($this->readsOf)($is['view']) as $name) {
                    $this->use($name, false, $loops, $inside);
                }
            }
            if ($block->kind === 'put') {
                array_map(fn ($dim) => $dim && $this->reads($dim, $loops, $inside), $is['path']);
                $this->use($is['name'], false, $loops, $inside);
            }
            if ($block->kind === 'set' || $block->kind === 'put') {
                $this->use($is['name'], true, $loops, $inside);
            }
            $isLoop = $block->kind === 'loop' || $block->kind === 'range';
            foreach (self::bodies($block) as $number => $body) {
                $within = $isLoop && $number === 0 ? [...$loops, $id] : $loops;
                $around = [...$inside, $id.':'.$number];
                if ($isLoop && $number === 0) {
                    foreach ($this->loopNames($block) as $name) {
                        $this->use($name, true, $within, $around);
                    }
                }
                $this->follow($body, $within, $around);
            }
        }
    }

    /** @return list<string> */
    public function loopNames(Block $block): array
    {
        if ($block->kind === 'range') {
            return [$block->is['name']];
        }
        $names = array_map(fn (Expr\Variable $v) => $v->name, (new NodeFinder)->findInstanceOf(array_filter([$block->is['key'], $block->is['value']]), Expr\Variable::class));

        return array_values(array_filter($names, is_string(...)));
    }

    private function reads(Expr $e, array $loops, array $inside): void
    {
        foreach ((new Calls(new Expressions($this->source, new Needs)))->variables($e) as $name) {
            $this->use($name, false, $loops, $inside);
        }
    }

    private function use(string $name, bool $write, array $loops, array $inside): void
    {
        $this->uses[] = ['name' => $name, 'write' => $write, 'at' => count($this->uses), 'loops' => $loops, 'inside' => $inside];
    }

    /** @return list<string> variables that are read before the view sets them, so they come from outside */
    public function given(): array
    {
        $set = [];
        $given = [];
        foreach ($this->uses as $use) {
            if ($use['write']) {
                $set[$use['name']] = true;
            } elseif (! isset($set[$use['name']])) {
                $given[$use['name']] = true;
            }
        }
        unset($given['loop'], $given['errors'], $given['message'], $given['attributes'], $given['slot']);

        return array_map(strval(...), array_keys($given));
    }

    public function isRead(string $name): bool
    {
        return array_filter($this->uses, fn ($use) => $use['name'] === $name && ! $use['write']) !== [];
    }

    /** @return array<string,true> */
    public function own(): array
    {
        $names = array_column(array_filter($this->uses, fn ($use) => $use['write']), 'name');

        return array_fill_keys(array_diff($names, $this->given()), true);
    }

    /** @return array<string,string> the variables that only ever get a number */
    public function numbers(): array
    {
        $numbers = [];
        $look = function (array $blocks) use (&$look, &$numbers) {
            foreach ($blocks as $block) {
                if ($block->kind === 'set') {
                    $name = $block->is['name'];
                    $numbers[$name] = ($numbers[$name] ?? true) && $this->isNumber($block->is['value']);
                }
                array_map($look, self::bodies($block));
            }
        };
        $look($this->blocks);

        return array_map(fn () => 'num', array_filter(array_diff_key($numbers, array_flip($this->given()))));
    }

    private function isNumber(Expr $e): bool
    {
        return match (true) {
            $e instanceof Node\Scalar\Int_, $e instanceof Node\Scalar\Float_, $e instanceof Expr\Cast\Double, $e instanceof Expr\Cast\Int_ => true,
            $e instanceof Expr\BinaryOp => in_array($e->getOperatorSigil(), ['+', '-', '*', '/', '%'], true),
            $e instanceof Expr\Ternary => $e->if !== null && $this->isNumber($e->if) && $this->isNumber($e->else),
            $e instanceof Expr\FuncCall => $e->name instanceof Node\Name && in_array($e->name->getLast(), ['round', 'count', 'abs', 'floor', 'ceil', 'array_sum'], true),
            default => false,
        };
    }

    public function isAssignedOnce(string $name): bool
    {
        return ($this->assigned[$name] ?? 0) === 1;
    }

    /**
     * Variables set in a loop and read where that loop's own copy is gone: after the loop, or in
     * its next round.
     *
     * @return array<string,true>
     */
    public function lasting(): array
    {
        $lasting = [];
        foreach ($this->uses as $read) {
            if ($read['write'] || isset($lasting[$read['name']])) {
                continue;
            }
            $writes = array_filter($this->uses, fn ($use) => $use['write'] && $use['name'] === $read['name']);
            $before = array_filter($writes, fn ($w) => $w['at'] < $read['at']);
            $sure = array_filter($before, fn ($w) => array_slice($read['inside'], 0, count($w['inside'])) === $w['inside']);
            $since = $sure === [] ? -1 : max(array_column($sure, 'at'));
            foreach ($before as $write) {
                if ($write['at'] >= $since && ! $this->isAround($write['loops'], $read['loops'])) {
                    $lasting[$read['name']] = true;
                }
            }
            $sureLoops = $sure === [] ? [] : $this->uses[$since]['loops'];
            foreach (array_filter($writes, fn ($w) => $w['at'] > $read['at']) as $write) {
                $shared = array_intersect($write['loops'], $read['loops']);
                if (array_diff($shared, $sureLoops) !== []) {
                    $lasting[$read['name']] = true;
                }
            }
        }

        return $lasting;
    }

    private function isAround(array $outer, array $inner): bool
    {
        return array_slice($inner, 0, count($outer)) === $outer;
    }

    /** Whether a loop's item is only used whole: then it's a text or a number, not a row. */
    public function isScalar(string $name, array $body): bool
    {
        $scalar = true;
        $look = function (mixed $value) use (&$look, &$scalar, $name) {
            if ($value instanceof Block) {
                array_map($look, $value->is);
            } elseif (is_array($value)) {
                array_map($look, $value);
            } elseif ($value instanceof Node) {
                $scalar = $scalar && ! (new NodeFinder)->findFirst([$value], fn (Node $n) => isset($n->var) && $n->var instanceof Expr\Variable && $n->var->name === $name && ! $n instanceof Expr\Assign);
            }
        };
        array_map($look, $body);

        return $scalar;
    }
}
