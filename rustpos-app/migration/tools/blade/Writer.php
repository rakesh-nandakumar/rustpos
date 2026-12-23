<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/** Writes a view's blocks as a Jinja template. */
final class Writer
{
    private Output $out;

    private Expressions $to;

    public Needs $needs;

    /** @var list<string> the PHP that a person has to translate */
    public array $todo = [];

    private int $depth = 0;

    /** @param  Closure(string): bool  $setsVariables  whether an included view assigns any */
    public function __construct(private View $view, private Closure $setsVariables) {}

    public function write(): string
    {
        $text = $this->attempt(true);

        return $this->out->unsure
            ? "{% filter ltrim %}\n".$this->attempt(false).'{% endfilter %}'
            : $text;
    }

    private function attempt(bool $trims): string
    {
        $this->out = new Output($trims);
        $this->needs = new Needs;
        $this->todo = [];
        $this->to = new Expressions($this->view->source, $this->needs);
        $this->to->lasting = $this->view->lasting();
        $this->to->own = $this->view->own();
        $this->to->types = $this->view->numbers();
        if ($this->to->lasting !== []) {
            $this->out->tag('set ns = namespace()');
        }
        $this->blocks($this->view->blocks);

        return $this->out->finished();
    }

    /** @param  list<Block>  $blocks */
    private function blocks(array $blocks): void
    {
        foreach ($blocks as $block) {
            try {
                $this->{$block->kind}($block);
            } catch (Untranslatable) {
                $this->leave($block->node);
            }
        }
    }

    private function leave(Node $node): void
    {
        $php = preg_replace('/\s*\n\s*/', ' ', $this->view->source->text($node));
        $this->todo[] = $php;
        $this->out->note('TODO(port): '.$php, false, $this->depth);
    }

    private function todo(Block $block): void
    {
        $this->leave($block->node);
    }

    private function line(Block $block): int
    {
        return $block->node?->getStartLine() ?? 0;
    }

    private function tag(string $code, ?Block $block = null): void
    {
        $this->out->tag($code, $block ? $this->line($block) : 0, $this->depth);
    }

    private function text(Block $block): void
    {
        $newline = $block->is['newline'];
        $pieces = preg_split('/\x{E000}(\d+)\x{E001}/u', $block->is['text'], -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($pieces as $index => $piece) {
            if ($index % 2 === 0) {
                $this->out->text($piece, $index === 0 && $newline);
            } else {
                $next = $pieces[$index + 1];
                $this->out->note($this->view->source->comments[(int) $piece], str_starts_with($next, "\n") && ! $this->out->atStart);
            }
        }
    }

    private function note(Block $block): void
    {
        $this->out->note($block->is['text'], false, $this->depth);
    }

    /** `{{ $a.' '.$b }}` prints as `{{ a }} {{ b }}`: escaping the pieces gives the same text. */
    private function out(Block $block): void
    {
        $prints = [];
        foreach ($this->to->parts($block->is['expr']) as $part) {
            if (is_string($part)) {
                $prints[] = ['text', $block->is['raw'] ? $part : htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];

                continue;
            }
            $code = $this->to->code($part);
            $prints[] = ['code', $block->is['raw'] && $code->type !== 'html' ? $code->filter('safe') : $code];
        }
        foreach ($prints as [$kind, $value]) {
            $kind === 'text' ? $this->out->text($value) : $this->out->print($value->text);
        }
    }

    private function if(Block $block): void
    {
        $started = $this->out->atStart;
        $ends = [];
        $conditions = [];
        foreach ($block->is['branches'] as [$condition]) {
            $conditions[] = $condition ? $this->to->truth($condition)->text : null;
        }
        foreach ($block->is['branches'] as $i => [$condition, $body]) {
            $tag = $conditions[$i] === null ? 'else' : ($i === 0 ? 'if ' : 'elif ').$conditions[$i];
            $this->out->atStart = $started;
            $i === 0 ? $this->tag($tag, $block) : $this->tag($tag);
            $this->inside(fn () => $this->blocks($body));
            $ends[] = $this->out->atStart;
        }
        if (end($conditions) !== null) {
            $ends[] = $started;
        }
        $this->tag('endif');
        $this->settle($started, $ends);
    }

    /** After a condition or a loop, only running it tells whether something was printed. */
    private function settle(bool $started, array $ends): void
    {
        $this->out->atStart = $started && ! in_array(false, $ends, true);
        if ($started && in_array(true, $ends, true) && in_array(false, $ends, true)) {
            $this->out->unsure = true;
        }
    }

    private function inside(Closure $write): void
    {
        $this->depth++;
        $write();
        $this->depth--;
    }

    private function loop(Block $block): void
    {
        ['key' => $key, 'value' => $value, 'over' => $over, 'body' => $body, 'else' => $else] = $block->is;
        $list = $this->to->code($over);
        $path = $this->to->path($over);
        $row = $value instanceof Expr\Variable ? $value->name : 'row';
        $names = $key ? Expressions::name($key->name).', '.Expressions::name($row) : Expressions::name($row);
        $list = $key ? $list->filter('pairs') : ($list->type === 'list' ? $list : $list->filter('values'));
        if ($path !== null) {
            $this->to->paths[$row] = $path.'[]';
        }
        $started = $this->out->atStart;
        $this->tag("for {$names} in {$list->text}", $block);
        $this->to->loops[] = ['name' => $row, 'scalar' => $value instanceof Expr\Variable && $this->view->isScalar($row, $body), 'depends' => array_fill_keys([$row, ...$this->view->loopNames($block)], true)];
        $this->inside(function () use ($block, $value, $body) {
            foreach ($this->view->loopNames($block) as $name) {
                if (isset($this->to->lasting[$name])) {
                    $this->tag('set '.$this->to->variable($name).' = '.Expressions::name($name));
                }
            }
            if (! $value instanceof Expr\Variable) {
                $this->unpack($value, 'row');
            }
            $this->blocks($body);
        });
        array_pop($this->to->loops);
        $ends = [$started, $this->out->atStart];
        if ($else !== []) {
            $this->out->atStart = $started;
            $this->tag('else');
            $this->inside(fn () => $this->blocks($else));
            $ends[] = $this->out->atStart;
        }
        $this->tag('endfor');
        $this->settle($started, $ends);
    }

    /** `foreach ($rows as [$label, $icon])`. */
    private function unpack(Expr $value, string $row): void
    {
        foreach ($value->items ?? [] as $index => $item) {
            if ($item === null) {
                continue;
            }
            if (! $item->value instanceof Expr\Variable) {
                throw new Untranslatable('a nested list of variables');
            }
            $key = $item->key instanceof Scalar\String_ ? '.'.$item->key->value : "[{$index}]";
            $this->tag('set '.$this->to->variable($item->value->name)." = {$row}{$key}");
        }
    }

    private function range(Block $block): void
    {
        $name = $block->is['name'];
        $to = $block->is['to'];
        $end = $to instanceof Expr\BinaryOp\Plus && $to->left instanceof Scalar\Int_ && $to->right instanceof Scalar\Int_
            ? (string) ($to->left->value + $to->right->value)
            : $this->to->code($to)->filter('int')->text;
        $from = $this->to->code($block->is['from']);
        $from = $from->type === 'int' ? $from->text : $from->filter('int')->text;
        $this->to->types[$name] = 'int';
        $started = $this->out->atStart;
        $this->tag('for '.Expressions::name($name)." in range({$from}, {$end})", $block);
        $this->to->loops[] = ['name' => $name, 'scalar' => true, 'depends' => [$name => true]];
        $this->inside(fn () => $this->blocks($block->is['body']));
        array_pop($this->to->loops);
        $this->tag('endfor');
        $this->settle($started, [$started, $this->out->atStart]);
    }

    private function set(Block $block): void
    {
        ['name' => $name, 'value' => $value] = $block->is;
        if (! $this->view->isRead($name)) {
            return;
        }
        $variable = $this->to->variable($name);
        if ($this->to->loops === [] && $this->view->isAssignedOnce($name) && $this->isPlainNeed($value)) {
            $this->needs->add($variable, $this->view->source->text($value), $this->view->source->line($value), true);
            $this->to->paths[$name] = $variable;
            unset($this->to->own[$name]);

            return;
        }
        $code = $this->to->code($value);
        if ($this->view->isAssignedOnce($name)) {
            $this->to->types[$name] = $code->type;
        }
        $this->dependOn($name, $value);
        $path = $this->to->path($value);
        if ($path !== null) {
            $this->to->paths[$name] = $path;
        }
        if ($code->text === $variable) {
            return;
        }
        $this->tag("set {$variable} = {$code->text}", $block);
    }

    /** A whole value from the data needs no `set`: the data has it under the variable's name. */
    private function isPlainNeed(Expr $value): bool
    {
        while ($value instanceof Expr\Cast) {
            $value = $value->expr;
        }
        $calls = new Calls($this->to);

        return ($value instanceof Expr\MethodCall || $value instanceof Expr\StaticCall || $value instanceof Expr\FuncCall || $value instanceof Expr\New_)
            && $calls->isNeed($value);
    }

    /** Inside a loop, what's made from the loop's item belongs to that item too. */
    private function dependOn(string $name, Expr $value): void
    {
        $used = (new Calls($this->to))->variables($value);
        foreach (array_reverse(array_keys($this->to->loops)) as $i) {
            if (array_intersect($used, array_map(strval(...), array_keys($this->to->loops[$i]['depends']))) !== []) {
                $this->to->loops[$i]['depends'][$name] = true;

                return;
            }
        }
    }

    private function put(Block $block): void
    {
        ['name' => $name, 'path' => $path, 'value' => $value] = $block->is;
        $variable = $this->to->variable($name);
        $value = $this->to->code($value)->text;
        $keys = array_map(fn ($key) => $key ? $this->to->code($key)->text : 'none', $path);
        $change = match (true) {
            $path === [null] => "{$variable}|push({$value})",
            count($path) === 1 => "{$variable}|put({$keys[0]}, {$value})",
            default => "{$variable}|put([".implode(', ', $keys)."], {$value})",
        };
        $this->tag("set {$variable} = {$change}", $block);
    }

    private function include(Block $block): void
    {
        $view = $block->is['view'];
        $included = $view instanceof Scalar\String_ ? ($this->setsVariables)($view->value) : ['given' => [], 'sets' => true];
        $given = [];
        foreach ($block->is['data']->items ?? [] as $item) {
            $value = $this->to->code($item->value)->text;
            $variable = Expressions::name($item->key->value);
            if ($value !== $variable) {
                $given[] = "{$variable} = {$value}";
            }
        }
        foreach ($included['given'] as $variable) {
            if (isset($this->to->lasting[$variable])) {
                $given[] = Expressions::name($variable).' = '.$this->to->variable($variable);
            }
        }
        $condition = $block->is['when'] ? $this->to->truth($block->is['when'])->text : null;
        $scoped = $given !== [] || $included['sets'];
        $condition !== null && $this->tag("if {$condition}", $block);
        $scoped && $this->tag(rtrim('with '.$this->layOut($given)), $block);
        $this->tag('include '.$this->to->code($view)->text, $block);
        $scoped && $this->tag('endwith', $block);
        $condition !== null && $this->tag('endif', $block);
        $this->out->atStart = false;
    }

    private function layOut(array $given): string
    {
        $line = implode(', ', $given);

        return strlen($line) > 100 ? implode(",\n    ", $given) : $line;
    }

    private function component(Block $block): void
    {
        $attributes = [];
        $raw = [];
        foreach ($block->is['props']->items as $item) {
            if ($item->key instanceof Scalar\String_) {
                $raw[$item->key->value] = $item->value;
            }
        }
        foreach ($block->is['attributes']->items as $item) {
            $key = $item->key->value;
            $attributes[] = Code::string($key)->text.': '.$this->attribute($item->value, $raw[$key] ?? null);
        }
        if (($block->is['view'] ?? false) === false && str_starts_with($block->is['name'], 'heroicon-')) {
            array_unshift($attributes, '"icon": '.Code::string($block->is['name'])->text);
        }
        if ($block->is['name'] === 'dynamic-component') {
            array_unshift($attributes, '"component": '.$this->to->code($raw['component'] ?? $block->is['props']->items[0]->value)->text);
        }
        $body = array_values(array_filter($block->is['body'], fn (Block $inner) => $inner->kind !== 'slot'));
        foreach (array_filter($block->is['body'], fn (Block $inner) => $inner->kind === 'slot') as $slot) {
            $name = Expressions::name($slot->is['name']);
            $this->tag("set {$name}", $slot);
            $this->captured($slot->is['body']);
            $this->tag('endset');
            $attributes[] = Code::string($slot->is['name'])->text.": {$name}|trim";
        }
        $call = $this->function($block).'('.($attributes === [] ? '' : $this->to->layOut($attributes, ['{', '}'])).')';
        if ($this->isBlank($body)) {
            $this->out->print($call);

            return;
        }
        $this->tag("call {$call}", $block);
        $this->captured($body);
        $this->tag('endcall');
        $this->out->atStart = false;
    }

    private function captured(array $body): void
    {
        $started = $this->out->atStart;
        $this->out->atStart = false;
        $this->inside(fn () => $this->blocks($body));
        $this->out->atStart = $started;
    }

    private function function(Block $block): string
    {
        $name = $block->is['name'];
        if ($block->is['view'] ?? false) {
            return 'component';
        }

        return match (true) {
            str_starts_with($name, 'heroicon-') => 'filament.svg',
            $name === 'dynamic-component' => 'filament.dynamic',
            str_starts_with($name, 'filament-panels::') => 'filament.panel_'.Code::snake(substr($name, 17)),
            str_starts_with($name, 'filament-widgets::') => 'filament.'.Code::snake(substr($name, 18)),
            str_starts_with($name, 'filament-actions::') => 'filament.actions_'.Code::snake(substr($name, 18)),
            str_starts_with($name, 'mail::') => 'mail.'.Code::snake(substr($name, 6)),
            default => 'filament.'.Code::snake(preg_replace('/^.*::/', '', $name)),
        };
    }

    /** A bound value (`:icon="$icon"`, `title="{{ $x }}"`) is escaped where it's given; written text isn't. */
    private function attribute(Expr $value, ?Expr $raw): string
    {
        if ($value instanceof Expr\StaticCall && $value->name instanceof Node\Identifier && $value->name->toString() === 'sanitizeComponentAttribute') {
            $code = $this->to->code($raw ?? $value->args[0]->value);

            return in_array($code->type, ['bool', 'int', 'float', 'null', 'html', 'list', 'map'], true) ? $code->text : $code->filter('e')->text;
        }

        return $this->to->code($value)->text;
    }

    /** @param  list<Block>  $body */
    private function isBlank(array $body): bool
    {
        return array_filter($body, fn (Block $block) => $block->kind !== 'text' || trim($block->is['text']) !== '') === [];
    }

    private function slot(Block $block): void
    {
        throw new Untranslatable('a slot outside its component');
    }

    private function error(Block $block): void
    {
        $field = $block->is['field']->items[0]->value;
        $call = 'error('.$this->to->code($field)->text.')';
        $this->tag("if {$call} is truthy", $block);
        $this->tag("set message = {$call}", $block);
        $this->inside(fn () => $this->blocks($block->is['body']));
        $this->tag('endif');
    }

    private function flow(Block $block): void
    {
        $this->tag($block->is['word'], $block);
    }

    /** `@livewire('low-stock-table')`: the page gives that component's HTML. */
    private function livewire(Block $block): void
    {
        $name = $block->is['name'] instanceof Scalar\String_ ? Expressions::name(preg_replace('/^.*\\\\/', '', $block->is['name']->value)) : $this->to->code($block->is['name'])->text;
        $params = $block->is['params'] ? $this->view->source->text($block->is['params']) : '[]';
        $full = $this->needs->add($name, "@livewire({$this->view->source->text($block->is['name'])}, {$params})", $this->view->source->line($block->is['name']), true);
        $this->out->print("{$full}|safe");
    }
}
