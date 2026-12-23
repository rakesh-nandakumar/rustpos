<?php

/** A piece of a Jinja expression, with what's known of its type and how tightly it holds together. */
final class Code
{
    public const COND = 0;

    public const OR = 1;

    public const AND = 2;

    public const NOT = 3;

    public const COMPARE = 4;

    public const ADD = 5;

    public const CONCAT = 6;

    public const MULTIPLY = 7;

    public const UNARY = 8;

    public const TEST = 9;

    public const FILTER = 10;

    public const ATOM = 11;

    /** @var array{string, string, bool}|null the parts of `x is not test` */
    private ?array $tested = null;

    private ?self $denied = null;

    /** @param  string  $type  bool, int, float, num, string, html, list, map, null or any */
    public function __construct(public string $text, public string $type = 'any', public int $level = self::ATOM) {}

    /** The text for a place that needs at least `$level`. */
    public function at(int $level): string
    {
        return $this->level >= $level ? $this->text : "({$this->text})";
    }

    public function filter(string $filter, string $type = 'any'): self
    {
        return new self($this->at(self::FILTER).'|'.$filter, $type, self::FILTER);
    }

    public function test(string $test): self
    {
        $code = new self($this->at(self::FILTER).' is '.$test, 'bool', self::TEST);
        $code->tested = [$this->at(self::FILTER), $test, false];

        return $code;
    }

    public function negated(): self
    {
        if ($this->tested !== null) {
            [$subject, $test, $negative] = $this->tested;
            $code = new self($subject.($negative ? ' is ' : ' is not ').$test, 'bool', self::TEST);
            $code->tested = [$subject, $test, ! $negative];

            return $code;
        }
        if ($this->denied !== null) {
            return $this->denied;
        }
        $code = new self('not '.$this->at(self::NOT), 'bool', self::NOT);
        $code->denied = $this;

        return $code;
    }

    public function isNumber(): bool
    {
        return in_array($this->type, ['int', 'float', 'num'], true);
    }

    /** A Jinja string. */
    public static function string(string $text): self
    {
        $escaped = strtr($text, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);

        return new self('"'.$escaped.'"', 'string');
    }

    /** A constant PHP value, which may be a list or a map. */
    public static function value(mixed $value): self
    {
        return match (true) {
            is_string($value) => self::string($value),
            is_bool($value) => new self($value ? 'true' : 'false', 'bool'),
            $value === null => new self('none', 'null'),
            is_int($value) => new self((string) $value, 'int', $value < 0 ? self::UNARY : self::ATOM),
            is_float($value) => new self(json_encode($value, JSON_PRESERVE_ZERO_FRACTION), 'float', $value < 0 ? self::UNARY : self::ATOM),
            $value instanceof BackedEnum => self::value($value->value),
            $value instanceof UnitEnum => self::string($value->name),
            is_array($value) && array_is_list($value) => new self('['.implode(', ', array_map(fn ($v) => self::value($v)->text, $value)).']', 'list'),
            is_array($value) => new self('{'.implode(', ', array_map(fn ($k, $v) => self::string((string) $k)->text.': '.self::value($v)->text, array_keys($value), $value)).'}', 'map'),
            default => throw new Untranslatable('a constant of type '.get_debug_type($value)),
        };
    }

    public static function snake(string $name): string
    {
        $name = preg_replace('/([a-z0-9])([A-Z])|([A-Z])([A-Z][a-z])/', '$1$3_$2$4', $name);

        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
    }
}

/** This PHP can't be written in Jinja: its value must come with the view's data. */
final class Untranslatable extends RuntimeException {}
