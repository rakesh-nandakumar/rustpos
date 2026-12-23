<?php

use Illuminate\View\Compilers\BladeCompiler;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * One Blade view, compiled by Laravel's own compiler and parsed: what PHP runs is what gets
 * converted, so Blade's rules (which newline a directive swallows, what a component compiles to)
 * never have to be written down here.
 */
final class Source
{
    /** @var list<Node\Stmt> */
    public array $statements = [];

    /** @var list<string> the text of each `{{-- comment --}}`, by its marker's number */
    public array $comments = [];

    public string $php = '';

    private int $at = 0;

    public function __construct(public readonly string $view, public readonly string $blade, private BladeCompiler $compiler)
    {
        $this->php = $this->compile();
        $statements = (new ParserFactory)->createForHostVersion()->parse($this->php) ?? [];
        $resolver = new NodeTraverser(new NameResolver);
        $this->statements = $resolver->traverse($statements);
    }

    /** The PHP text of an expression or statement. */
    public function text(Node $node): string
    {
        $from = $node->getStartFilePos();

        return $from < 0 ? '' : substr($this->php, $from, $node->getEndFilePos() - $from + 1);
    }

    /** The Blade line of an expression. Expressions are asked for in order, more or less. */
    public function line(Node $node): int
    {
        $text = strtok($this->text($node), "\n");
        $found = $text === false || $text === '' ? false : (strpos($this->blade, $text, $this->at) ?: strpos($this->blade, $text));
        if ($found !== false) {
            $this->at = $found;
        }

        return substr_count($this->blade, "\n", 0, $this->at) + 1;
    }

    /** Comments become markers in the HTML, unless one sits where a marker would change the code. */
    private function compile(): string
    {
        $plain = $this->compiler->compileString($this->blade);
        $marked = $this->compiler->compileString($this->mark(fn () => true));
        if ($this->unmark($marked) === $plain) {
            return $marked;
        }
        $safe = [];
        preg_match_all('/\{\{--.*?--\}\}/s', $this->blade, $all);
        foreach (array_keys($all[0]) as $number) {
            $alone = $this->compiler->compileString($this->mark(fn (int $n) => $n === $number));
            $safe[$number] = $this->unmark($alone) === $plain;
        }

        return $this->compiler->compileString($this->mark(fn (int $n) => $safe[$n]));
    }

    private function mark(callable $keep): string
    {
        $this->comments = [];
        $number = -1;

        return preg_replace_callback('/\{\{--(.*?)--\}\}/s', function (array $match) use ($keep, &$number) {
            $this->comments[++$number] = trim($match[1]);

            return $keep($number) ? "\u{E000}{$number}\u{E001}" : '';
        }, $this->blade);
    }

    private function unmark(string $php): string
    {
        return preg_replace('/\x{E000}\d+\x{E001}/u', '', $php);
    }
}
