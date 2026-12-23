<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * A piece of a view. Kinds and what `$is` holds:
 *   text {text, newline}      out {expr, raw}             if {branches: [[condition|null, blocks]]}
 *   loop {key, value, over, body, else}                   range {name, from, to, step, body}
 *   set {name, value}         put {name, path, value}     include {view, data, when}
 *   component {name, attributes, body}                    slot {name, body}
 *   error {field, body}       flow {word}                 livewire {name, params}
 *   note {text}               todo {php}
 */
final class Block
{
    public function __construct(public string $kind, public array $is, public ?Node $node = null) {}
}

/** Turns the PHP that Blade compiled back into the directives that a person wrote. */
final class Tree
{
    /** @var array<string,Expr> bookkeeping values Blade keeps between statements */
    private array $held = [];

    public function __construct(private Source $source) {}

    /** @return list<Block> */
    public function build(): array
    {
        return $this->blocks($this->source->statements);
    }

    /**
     * @param  array<Node\Stmt>  $statements
     * @return list<Block>
     */
    private function blocks(array $statements): array
    {
        $statements = array_values($statements);
        $out = [];
        for ($i = 0; $i < count($statements); $i++) {
            $statement = $statements[$i];
            $comments = array_filter(array_map(fn ($comment) => $this->comment($comment->getReformattedText()), $statement->getComments()));
            if ($comments !== []) {
                $out[] = new Block('note', ['text' => implode("\n", $comments)], $statement);
            }
            if ($skip = $this->propsBlock($statements, $i, $out) ?: $this->livewire($statements, $i, $out) ?: $this->script($statements, $i, $out) ?: $this->directComponent($statements, $i, $out) ?: $this->slot($statements, $i, $out)) {
                $i += $skip - 1;

                continue;
            }
            array_push($out, ...$this->statement($statement, $out));
        }

        return $out;
    }

    private function comment(string $text): string
    {
        $lines = preg_replace('~^\s*(//+|/\*+|\*+/|\*(?!/)|#)\s?|\s*\*+/\s*$~', '', explode("\n", $text));
        $text = trim(implode("\n", $lines));

        return str_starts_with($text, '@var') || str_starts_with($text, 'PATH ') ? '' : $text;
    }

    /**
     * @param  list<Block>  $before
     * @return list<Block>
     */
    private function statement(Stmt $s, array &$before): array
    {
        return match (true) {
            $s instanceof Stmt\InlineHTML => [new Block('text', ['text' => $s->value, 'newline' => (bool) $s->getAttribute('hasLeadingNewline')], $s)],
            $s instanceof Stmt\Echo_ => $this->echoes($s),
            $s instanceof Stmt\If_ => $this->condition($s, $before),
            $s instanceof Stmt\Foreach_ => [$this->loop($s)],
            $s instanceof Stmt\For_ => [$this->counting($s)],
            $s instanceof Stmt\Switch_ => [$this->choice($s)],
            $s instanceof Stmt\Expression => $this->expression($s->expr, $s),
            $s instanceof Stmt\Continue_ && $s->num === null => [new Block('flow', ['word' => 'continue'], $s)],
            $s instanceof Stmt\Break_ && $s->num === null => [new Block('flow', ['word' => 'break'], $s)],
            $s instanceof Stmt\Use_, $s instanceof Stmt\Nop, $s instanceof Stmt\GroupUse => [],
            $s instanceof Stmt\Unset_ && $this->isBookkeeping($s) => [],
            $s instanceof Stmt\Unset_ && array_filter($s->vars, fn ($v) => ! $v instanceof Expr\Variable) === [] => [],
            default => [$this->todo($s)],
        };
    }

    private function todo(Node $node): Block
    {
        return new Block('todo', ['php' => $this->source->text($node)], $node);
    }

    /** Blade's own variables start with two underscores. */
    private function isBookkeeping(Node $node): bool
    {
        $names = array_map(fn (Expr\Variable $v) => $v->name, (new NodeFinder)->findInstanceOf([$node], Expr\Variable::class));

        return $names !== [] && array_filter($names, fn ($name) => is_string($name) && str_starts_with($name, '__')) !== [];
    }

    /** @return list<Block> */
    private function echoes(Stmt\Echo_ $s): array
    {
        $out = [];
        foreach ($s->exprs as $expr) {
            // `{{ ++$n }}`
            if ($expr instanceof Expr\FuncCall && ($expr->args[0]->value ?? null) instanceof Expr\PreInc) {
                array_push($out, ...$this->assignment($expr->args[0]->value, $s));
                $expr = new Expr\FuncCall($expr->name, [new Node\Arg($expr->args[0]->value->var)]);
            }
            $out[] = $this->include($expr, null) ?? $this->output($expr, $s);
        }

        return $out;
    }

    private function output(Expr $expr, Node $s): Block
    {
        if ($expr instanceof Expr\MethodCall && $this->isCall($expr, 'toHtml') && $expr->var instanceof Expr\StaticCall && $this->className($expr->var) === 'Js') {
            $expr = $expr->var;
        }
        $escaped = $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && $expr->name->toString() === 'e';

        return new Block('out', ['expr' => $escaped ? $expr->args[0]->value : $expr, 'raw' => ! $escaped], $s);
    }

    private function className(Expr\StaticCall $call): string
    {
        return $call->class instanceof Node\Name ? $call->class->getLast() : '';
    }

    private function isCall(?Node $node, string $method): bool
    {
        return ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier && $node->name->toString() === $method;
    }

    private function isVar(?Node $node, string $name): bool
    {
        return $node instanceof Expr\Variable && $node->name === $name;
    }

    /** `@include` in all its forms: an echo of `$__env->make(..)->render()`. */
    private function include(Expr $expr, ?Expr $when): ?Block
    {
        if ($this->isCall($expr, 'renderWhen') || $this->isCall($expr, 'renderUnless')) {
            $condition = $expr->args[0]->value;
            if ($this->isCall($expr, 'renderUnless')) {
                $condition = new Expr\BooleanNot($condition);
            }

            return $this->includeOf(array_slice($expr->args, 1), $condition, $expr);
        }
        if ($this->isCall($expr, 'render') && $this->isCall($expr->var, 'make') && $this->isVar($expr->var->var, '__env')) {
            return $this->includeOf($expr->var->args, $when, $expr);
        }

        return null;
    }

    /** @param  array<Node\Arg>  $args */
    private function includeOf(array $args, ?Expr $when, Expr $expr): Block
    {
        $data = $args[1]->value ?? null;
        $given = $data instanceof Expr\Array_ ? $data : null;
        if ($data !== null && ! $given && ! ($data instanceof Expr\FuncCall && $data->name instanceof Node\Name && $data->name->toString() === 'array_diff_key')) {
            return $this->todo($expr);
        }

        return new Block('include', ['view' => $args[0]->value, 'data' => $given, 'when' => $when], $expr);
    }

    /**
     * @param  list<Block>  $before
     * @return list<Block>
     */
    private function condition(Stmt\If_ $s, array &$before): array
    {
        $cond = $s->cond;
        if ($this->isCall($cond, 'shouldRender') && $this->isVar($cond->var, 'component')) {
            return [$this->component($s->stmts, $s)];
        }
        if ($this->isCall($cond, 'has') && $this->isVar($cond->var, '__bag')) {
            return [$this->errorBlock($s)];
        }
        if ($cond instanceof Expr\Variable && is_string($cond->name) && str_starts_with($cond->name, '__empty_')) {
            for ($i = count($before) - 1; $i >= 0; $i--) {
                if ($before[$i]->kind === 'loop') {
                    $before[$i]->is['else'] = $this->blocks($s->stmts);

                    return [];
                }
            }
        }
        if ($this->guardsAttributes($s)) {
            return [];
        }
        if ($this->isCall($cond, 'exists') && $this->isVar($cond->var, '__env')) {
            return $this->blocks($s->stmts);
        }
        $assigned = [];
        if ($cond instanceof Expr\Assign) {
            $cond = $this->hoist($cond, $assigned, $s);
        }
        $branches = [[$cond, $this->blocks($s->stmts)]];
        foreach ($s->elseifs as $elseif) {
            $branches[] = [$elseif->cond, $this->blocks($elseif->stmts)];
        }
        if ($s->else) {
            $branches[] = [null, $this->blocks($s->else->stmts)];
        }

        return [...$assigned, new Block('if', ['branches' => $branches], $s)];
    }

    /** `if (isset($component)) { $__componentOriginal.. = $component; }` and its like. */
    private function guardsAttributes(Stmt\If_ $s): bool
    {
        $inner = $s->stmts[0] ?? null;

        return $inner instanceof Stmt\Expression && $inner->expr instanceof Expr\Assign && $s->elseifs === [] && $s->else === null
            && ($this->isBookkeeping($inner) || $this->isVar($inner->expr->var, 'attributes') || $this->isVar($inner->expr->var, 'component'));
    }

    private function errorBlock(Stmt\If_ $s): Block
    {
        $body = array_filter($s->stmts, fn (Stmt $inner) => ! ($inner instanceof Stmt\Unset_)
            && ! ($inner instanceof Stmt\If_ && $this->isBookkeeping($inner))
            && ! ($inner instanceof Stmt\Expression && $inner->expr instanceof Expr\Assign && $this->isVar($inner->expr->var, 'message')));

        return new Block('error', ['field' => $this->held['__errorArgs'], 'body' => $this->blocks($body)], $s);
    }

    private function loop(Stmt\Foreach_ $s): Block
    {
        $over = $this->isVar($s->expr, '__currentLoopData') ? $this->held['__currentLoopData'] : $s->expr;
        if ($s->byRef) {
            return $this->todo($s);
        }

        return new Block('loop', ['key' => $s->keyVar, 'value' => $s->valueVar, 'over' => $over, 'body' => $this->blocks($s->stmts), 'else' => []], $s);
    }

    /** `for ($i = 1; $i <= 52; $i++)`, the only shape the views use. */
    private function counting(Stmt\For_ $s): Block
    {
        [$init, $cond, $step] = [$s->init[0] ?? null, $s->cond[0] ?? null, $s->loop[0] ?? null];
        if (! $init instanceof Expr\Assign || ! $init->var instanceof Expr\Variable || ! $step instanceof Expr\PostInc
            || ! ($cond instanceof Expr\BinaryOp\Smaller || $cond instanceof Expr\BinaryOp\SmallerOrEqual)) {
            return $this->todo($s);
        }
        $to = $cond instanceof Expr\BinaryOp\Smaller ? $cond->right : new Expr\BinaryOp\Plus($cond->right, new Scalar\Int_(1));

        return new Block('range', ['name' => $init->var->name, 'from' => $init->expr, 'to' => $to, 'body' => $this->blocks($s->stmts)], $s);
    }

    private function choice(Stmt\Switch_ $s): Block
    {
        $branches = [];
        $waiting = [];
        foreach ($s->cases as $case) {
            if ($case->cond) {
                $waiting[] = new Expr\BinaryOp\Equal($s->cond, $case->cond);
            }
            if ($case->stmts === [] && $case->cond) {
                continue;
            }
            $last = $case->stmts === [] ? null : $case->stmts[array_key_last($case->stmts)];
            $stmts = array_filter($case->stmts, fn ($stmt) => ! $stmt instanceof Stmt\Break_);
            if (! $last instanceof Stmt\Break_ && $case->cond && ! $this->endsWithBreak($case->stmts)) {
                return $this->todo($s);
            }
            // Text after the break never runs.
            $stmts = $this->untilBreak($case->stmts);
            $any = array_reduce($waiting, fn ($all, $one) => $all ? new Expr\BinaryOp\BooleanOr($all, $one) : $one);
            $branches[] = [$case->cond ? $any : null, $this->blocks($stmts)];
            $waiting = [];
        }

        return new Block('if', ['branches' => $branches], $s);
    }

    private function endsWithBreak(array $stmts): bool
    {
        return array_filter($stmts, fn ($stmt) => $stmt instanceof Stmt\Break_) !== [];
    }

    private function untilBreak(array $stmts): array
    {
        $kept = [];
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Stmt\Break_) {
                break;
            }
            $kept[] = $stmt;
        }

        return $kept;
    }

    /** @return list<Block> */
    private function expression(Expr $expr, Stmt $s): array
    {
        if ($this->isVar($expr->var ?? null, '__env') || $this->isVar($expr->var ?? null, 'loop')) {
            return [];
        }
        if ($expr instanceof Expr\MethodCall && $this->isVar($expr->var, 'component')) {
            if ($this->isCall($expr, 'withName')) {
                $this->held['name'] = $expr->args[0]->value;
            }

            return [];
        }
        if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
            $name = $expr->var->name;
            if (str_starts_with($name, '__')) {
                $this->held[$name] = $expr->expr;

                return [];
            }
            if ($name === 'component' && $expr->expr instanceof Expr\StaticCall && $this->isCallNamed($expr->expr, 'resolve')) {
                $this->held['component'] = $expr->expr;

                return [];
            }
        }

        return $this->assignment($expr, $s) ?? [$this->todo($s)];
    }

    private function isCallNamed(Expr\StaticCall $call, string $name): bool
    {
        return $call->name instanceof Node\Identifier && $call->name->toString() === $name;
    }

    /** @return list<Block>|null */
    private function assignment(Expr $expr, Stmt $s): ?array
    {
        $one = new Scalar\Int_(1);
        [$target, $value] = match (true) {
            $expr instanceof Expr\Assign => [$expr->var, $expr->expr],
            $expr instanceof Expr\PostInc, $expr instanceof Expr\PreInc => [$expr->var, new Expr\BinaryOp\Plus($expr->var, $one)],
            $expr instanceof Expr\PostDec, $expr instanceof Expr\PreDec => [$expr->var, new Expr\BinaryOp\Minus($expr->var, $one)],
            $expr instanceof Expr\AssignOp => [$expr->var, $this->combined($expr)],
            $this->isCall($expr, 'push') => [new Expr\ArrayDimFetch($expr->var, null), $expr->args[0]->value],
            default => [null, null],
        };
        if ($target === null || $value === null) {
            return null;
        }
        $before = [];
        $value = $this->hoist($value, $before, $s);
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            return [...$before, new Block('set', ['name' => $target->name, 'value' => $value], $s)];
        }
        $path = [];
        while ($target instanceof Expr\ArrayDimFetch) {
            array_unshift($path, $target->dim);
            $target = $target->var;
        }
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            return [...$before, new Block('put', ['name' => $target->name, 'path' => $path, 'value' => $value], $s)];
        }
        if ($target instanceof Expr\Array_ || $target instanceof Expr\List_) {
            return [...$before, ...$this->unpack($target, $value, $s)];
        }

        return null;
    }

    /** @return list<Block> */
    private function unpack(Expr\Array_|Expr\List_ $target, Expr $value, Stmt $s): array
    {
        $out = [];
        if (! $value instanceof Expr\Variable) {
            $row = new Expr\Variable('row_'.$s->getStartLine());
            $out[] = new Block('set', ['name' => $row->name, 'value' => $value], $s);
            $value = $row;
        }
        foreach ($target->items as $index => $item) {
            if ($item !== null) {
                $from = new Expr\ArrayDimFetch($value, $item->key ?? new Scalar\Int_($index));
                array_push($out, ...$this->assignment(new Expr\Assign($item->value, $from), $s) ?? [$this->todo($s)]);
            }
        }

        return $out;
    }

    private function combined(Expr\AssignOp $op): ?Expr
    {
        $class = 'PhpParser\\Node\\Expr\\BinaryOp\\'.substr($op->getType(), strlen('Expr_AssignOp_'));

        return class_exists($class) ? new $class($op->var, $op->expr) : null;
    }

    /** `f($x = g())` becomes `$x = g(); f($x)`. */
    private function hoist(Expr $value, array &$before, Stmt $s): Expr
    {
        $inner = (new NodeFinder)->findFirst([$value], fn (Node $n) => $n instanceof Expr\Assign && $n->var instanceof Expr\Variable);
        if (! $inner || (new NodeFinder)->findFirst([$value], fn (Node $n) => $n instanceof Expr\Closure)) {
            return $value;
        }
        array_push($before, ...$this->assignment($inner, $s));

        return Rewrite::nodes($value, fn (Node $n) => $n instanceof Expr\Assign && $n->var instanceof Expr\Variable && $n->var->name === $inner->var->name ? $n->var : null);
    }

    /** The body of `if ($component->shouldRender())`. */
    private function component(array $stmts, Stmt $s): Block
    {
        $resolve = $this->held['component'];
        $name = $this->held['name']->value ?? '';
        $attributes = new Expr\Array_;
        $body = [];
        $started = false;
        foreach ($stmts as $stmt) {
            $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
            if ($this->isCall($expr, 'withAttributes') && ! $started) {
                $attributes = $expr->args[0]->value;
                $started = true;
            } elseif ($started) {
                $body[] = $stmt;
            }
        }
        array_pop($body);
        $props = $resolve->args[0]->value;
        $props = $props instanceof Expr\BinaryOp\Plus ? $props->left : $props;

        return new Block('component', ['name' => $name, 'attributes' => $attributes, 'props' => $props, 'body' => $this->blocks($body)], $s);
    }

    /** `@component('view') .. @endcomponent`. */
    private function directComponent(array $stmts, int $i, array &$out): int
    {
        $expr = $stmts[$i] instanceof Stmt\Expression ? $stmts[$i]->expr : null;
        if (! $this->isCall($expr, 'startComponent') || ! ($expr->args[0]->value ?? null) instanceof Scalar\String_) {
            return 0;
        }
        for ($end = $i + 1; $end < count($stmts); $end++) {
            if ($stmts[$end] instanceof Stmt\Echo_ && $this->isCall($stmts[$end]->exprs[0], 'renderComponent')) {
                break;
            }
        }
        $body = $this->blocks(array_slice($stmts, $i + 1, $end - $i - 1));
        $out[] = new Block('component', ['name' => $expr->args[0]->value->value, 'view' => true, 'attributes' => new Expr\Array_, 'props' => new Expr\Array_, 'body' => $body], $stmts[$i]);

        return $end - $i + 1;
    }

    private function slot(array $stmts, int $i, array &$out): int
    {
        $expr = $stmts[$i] instanceof Stmt\Expression ? $stmts[$i]->expr : null;
        if (! $this->isCall($expr, 'slot') || ! $this->isVar($expr->var, '__env')) {
            return 0;
        }
        for ($end = $i + 1; $end < count($stmts); $end++) {
            if ($stmts[$end] instanceof Stmt\Expression && $this->isCall($stmts[$end]->expr, 'endSlot')) {
                break;
            }
        }
        $out[] = new Block('slot', ['name' => $expr->args[0]->value->value, 'body' => $this->blocks(array_slice($stmts, $i + 1, $end - $i - 1))], $stmts[$i]);

        return $end - $i + 1;
    }

    /** `@props([...])`: a page of generated PHP, from `$attributes ??= ..` to `unset($__defined_vars, ..)`. */
    private function propsBlock(array $stmts, int $i, array &$out): int
    {
        $expr = $stmts[$i] instanceof Stmt\Expression ? $stmts[$i]->expr : null;
        if (! $expr instanceof Expr\AssignOp\Coalesce || ! $this->isVar($expr->var, 'attributes')) {
            return 0;
        }
        for ($end = $i; $end < count($stmts); $end++) {
            if ($stmts[$end] instanceof Stmt\Unset_ && $this->isVar($stmts[$end]->vars[0], '__defined_vars')) {
                break;
            }
        }
        $names = (new NodeFinder)->findFirst(array_slice($stmts, $i, $end - $i), fn (Node $n) => $n instanceof Expr\StaticCall && $this->isCallNamed($n, 'extractPropNames'));
        foreach ($names->args[0]->value->items as $item) {
            if ($item->key !== null) {
                $name = $item->key->value;
                $out[] = new Block('set', ['name' => $name, 'value' => new Expr\BinaryOp\Coalesce(new Expr\Variable($name), $item->value)], $stmts[$i]);
            }
        }

        return $end - $i + 1;
    }

    /** `@livewire(..)`: from `$__split = ..` to `unset($__split)`. */
    private function livewire(array $stmts, int $i, array &$out): int
    {
        $expr = $stmts[$i] instanceof Stmt\Expression ? $stmts[$i]->expr : null;
        if (! $expr instanceof Expr\Assign || ! $this->isVar($expr->var, '__split')) {
            return 0;
        }
        for ($end = $i; $end < count($stmts); $end++) {
            if ($stmts[$end] instanceof Stmt\Unset_ && $this->isVar($stmts[$end]->vars[0], '__split')) {
                break;
            }
        }
        $call = $stmts[$i + 1]->expr->expr;
        $out[] = new Block('livewire', ['name' => $call->args[0]->value, 'params' => $call->args[1]->value ?? null], $stmts[$i + 1]);

        return $end - $i + 1;
    }

    /** `@script .. @endscript` captures its content for Livewire. It stays in place here. */
    private function script(array $stmts, int $i, array &$out): int
    {
        $expr = $stmts[$i] instanceof Stmt\Expression ? $stmts[$i]->expr : null;
        if (! $expr instanceof Expr\Assign || ! $this->isVar($expr->var, '__scriptKey')) {
            return 0;
        }
        for ($end = $i + 2; $end < count($stmts); $end++) {
            if ($stmts[$end] instanceof Stmt\Expression && $stmts[$end]->expr instanceof Expr\Assign && $this->isVar($stmts[$end]->expr->var, '__output')) {
                break;
            }
        }
        $out[] = new Block('note', ['text' => '@script: Livewire ran this once, after the page was drawn'], $stmts[$i]);
        array_push($out, ...$this->blocks(array_slice($stmts, $i + 2, $end - $i - 2)));

        return $end - $i + 2;
    }
}
