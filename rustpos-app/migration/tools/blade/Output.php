<?php

/**
 * Jinja text, with the newlines that PHP swallows after `?>` in the right places. The views'
 * environment does the same (`trim_blocks`): a newline right after `%}` or `#}` prints nothing.
 */
final class Output
{
    private string $text = '';

    /** What was written last: start, text, print or tag. */
    private string $last = 'start';

    private int $line = 0;

    /** Where the tags of the current run start, and how deep the first one was. */
    private string $margin = '';

    private int $base = 0;

    /** Nothing has been printed yet, so whitespace is dropped: Laravel trims the start of a view. */
    public bool $atStart = true;

    /** Whether only running the view tells if something was printed before some whitespace. */
    public bool $unsure = false;

    public function __construct(private bool $trims = true)
    {
        $this->atStart = $trims;
    }

    public function text(string $text, bool $newline = false): void
    {
        if ($newline && $this->last === 'tag') {
            $this->text .= "\n";
        } elseif ($newline && $this->last === 'print' && ! str_starts_with($text, "\n")) {
            $this->text .= "{##}\n";
        }
        if ($this->atStart) {
            $text = ltrim($text, " \n\r\t\v\0");
            $this->atStart = $text === '';
        }
        if ($text === '') {
            $this->last = $newline ? 'line' : $this->last;

            return;
        }
        // PHP swallowed one newline already; a second one is the view's own.
        if (! $newline && $this->last === 'tag' && $text[0] === "\n") {
            $this->text .= "\n";
        }
        $this->text .= $this->escape($text);
        $this->last = 'text';
    }

    /** Text that has Jinja's own signs in it. */
    private function escape(string $text): string
    {
        $text = preg_replace('/\{(?=[{%#])/', '{{ "{" }}', $text);

        return str_ends_with($text, '{') ? substr($text, 0, -1).'{{ "{" }}' : $text;
    }

    public function print(string $code): void
    {
        $this->atStart = false;
        $this->text .= str_contains($code, "\n") ? '{{ '.$this->indented($code).' }}' : "{{ {$code} }}";
        $this->last = 'print';
    }

    public function tag(string $code, int $line = 0, int $depth = 0): void
    {
        $sameLine = $line !== 0 && $line === $this->line;
        $this->line = $line;
        if ($this->last === 'tag' && ! $sameLine) {
            $this->text .= "\n".$this->margin.str_repeat('    ', max(0, $depth - $this->base));
            $this->text .= '{%- '.$this->indented($code).' %}';
        } else {
            if ($this->last !== 'tag') {
                $this->margin = $this->indentation();
                $this->base = $depth;
            }
            $this->text .= '{% '.$this->indented($code).' %}';
        }
        $this->last = 'tag';
    }

    public function note(string $text, bool $keepsNewline = false, int $depth = 0): void
    {
        if ($this->last !== 'tag') {
            $this->margin = $this->indentation();
            $this->base = $depth;
        }
        $text = str_replace(['#}', '{#'], ['# }', '{ #'], $text);
        $after = $this->last === 'tag';
        $this->text .= ($after ? "\n".$this->margin.str_repeat('    ', max(0, $depth - $this->base)).'{#- ' : '{# ').$text.($keepsNewline ? ' +#}' : ' #}');
        $this->last = $keepsNewline ? 'text' : 'tag';
        $this->line = 0;
    }

    /** The indentation of the line that's being written. */
    private function indentation(): string
    {
        $line = substr($this->text, (int) strrpos("\n".$this->text, "\n"));

        return substr($line, 0, strspn($line, ' '));
    }

    private function indented(string $code): string
    {
        return str_replace("\n", "\n".$this->indentation(), $code);
    }

    public function finished(): string
    {
        return $this->text;
    }
}
