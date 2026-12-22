<?php

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Splits a PHP file into units (methods, functions, closures) and says which tier may write each one.
 *
 * Tiers: G is declarative code the generators emit, H is Haiku, S is Sonnet, O is Opus.
 */
final class Risk
{
    private const MONEY = [
        'price', 'prices', 'cost', 'costs', 'amount', 'amounts', 'total', 'totals', 'subtotal', 'balance', 'balances',
        'discount', 'discounts', 'tax', 'vat', 'paid', 'payable', 'receivable', 'credit', 'debit', 'refund', 'refunded',
        'cash', 'charge', 'fee', 'commission', 'profit', 'margin', 'markup', 'points', 'tendered', 'change', 'value',
        'qty', 'quantity', 'quantities', 'stock', 'remaining', 'allocated', 'reserved', 'onhand', 'opening', 'closing',
        'valuation', 'settled', 'settlement', 'payment', 'payments', 'revenue', 'sales', 'net', 'gross', 'outstanding',
        'units', 'received', 'returned', 'sold', 'variance', 'float', 'limit', 'rate', 'percentage', 'percent',
    ];

    // Names that count as money in a calculation, but are too common to prove a write is about money.
    private const WEAK = ['change', 'value', 'limit', 'rate', 'percentage', 'percent', 'sales', 'net', 'units', 'closing', 'opening', 'payment', 'payments', 'float', 'received', 'returned', 'sold'];

    private const WRITES = ['create', 'createquietly', 'forcecreate', 'update', 'updatequietly', 'updateorcreate', 'updateorinsert', 'firstorcreate', 'fill', 'forcefill', 'insert', 'insertgetid', 'upsert', 'createmany', 'savemany'];

    private const AGGREGATES = ['sum', 'avg', 'average', 'increment', 'decrement', 'incrementeach', 'decrementeach'];

    private const ROUNDING = ['round', 'floor', 'ceil', 'bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bccomp', 'bcround', 'intdiv', 'fmod', 'array_sum'];

    private const LOCKS = ['lockforupdate', 'sharedlock', 'transaction', 'begintransaction'];

    private const SECURITY_CALLS = ['withoutglobalscope', 'withoutglobalscopes', 'runfortenant', 'runwithouttenant', 'settenant', 'forgettenant', 'markcentral', 'attempt', 'login', 'loginusingid', 'logout', 'regeneratetoken', 'invalidate', 'encrypt', 'decrypt', 'encryptstring', 'decryptstring', 'password_hash', 'password_verify'];

    private const SECURITY_CLASSES = ['Hash', 'Crypt', 'Gate'];

    private const SECURITY_PATHS = '#^app/(Http/Middleware|Policies|Models/Scopes|Services/Tenancy|Filament/Pages/Auth|Filament/Central/Pages/Auth|Http/Controllers/Auth)/#';

    /** @return list<array{name: string, line: int, lines: int, tier: string, reasons: list<string>}> */
    public static function units(string $path, string $code): array
    {
        // Some frozen files have syntax errors, so take what parses.
        $tree = (new ParserFactory)->createForHostVersion()->parse($code, new Collecting) ?? [];
        $finder = new NodeFinder;
        $functions = $finder->find($tree, fn (Node $node): bool => $node instanceof Node\FunctionLike && $node->getStmts() !== null);
        $units = [];

        foreach ($functions as $function) {
            $body = self::own($function);
            $lines = $function->getEndLine() - $function->getStartLine() + 1;
            $inner = 0;
            foreach ($body['nested'] as $nested) {
                $inner += max(0, $nested->getEndLine() - $nested->getStartLine() - 1);
            }
            $units[] = self::unit($path, self::name($function), $function->getStartLine(), $lines - $inner, $body['nodes'], $function instanceof Node\Expr);
        }

        if ($units === []) {
            $nodes = $finder->find($tree, fn (): bool => true);
            $units[] = self::unit($path, '(file)', 1, substr_count($code, "\n") + 1, $nodes, false);
        }

        return $units;
    }

    /**
     * The nodes that belong to a function itself, leaving out the closures inside it, which are units of their own.
     *
     * @return array{nodes: list<Node>, nested: list<Node>}
     */
    private static function own(Node $root): array
    {
        $nodes = $nested = [];
        $queue = [$root];

        while ($queue) {
            $node = array_shift($queue);
            foreach ($node->getSubNodeNames() as $name) {
                $children = $node->$name;
                foreach (is_array($children) ? $children : [$children] as $child) {
                    if (! $child instanceof Node) {
                        continue;
                    }
                    if ($child instanceof Node\FunctionLike) {
                        $nested[] = $child;

                        continue;
                    }
                    $nodes[] = $child;
                    $queue[] = $child;
                }
            }
        }

        return ['nodes' => $nodes, 'nested' => $nested];
    }

    /** @param list<Node> $nodes */
    private static function unit(string $path, string $name, int $line, int $lines, array $nodes, bool $closure): array
    {
        $reasons = array_keys(array_filter([
            'money' => self::touchesMoney($nodes),
            'lock' => self::locks($nodes),
            'security' => preg_match(self::SECURITY_PATHS, $path) === 1 || self::secures($nodes),
            'size' => $lines > 500,
        ]));

        $tier = match (true) {
            $reasons !== [] => 'O',
            ! $closure && self::declarative($path, $nodes) => 'G',
            $lines <= 30 && ($closure || self::simple($nodes)) => 'H',
            default => 'S',
        };

        return compact('name', 'line', 'lines', 'tier', 'reasons');
    }

    private static function name(Node $function): string
    {
        return $function instanceof Node\Stmt\ClassMethod || $function instanceof Node\Stmt\Function_
            ? $function->name->toString()
            : '{closure}';
    }

    /** @param list<Node> $nodes */
    private static function touchesMoney(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::isArithmetic($node) && self::mentionsMoney($node, true)) {
                return true;
            }
            if ($node instanceof Node\Expr\FuncCall && in_array(self::called($node), self::ROUNDING, true) && self::mentionsMoney($node, true)) {
                return true;
            }
            if ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\PropertyFetch && $node->var->name instanceof Node\Identifier
                && self::isMoney($node->var->name->toString(), false)) {
                return true;
            }
            if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\NullsafeMethodCall) {
                $called = self::called($node);
                if (in_array($called, self::AGGREGATES, true) && self::argumentsMentionMoney($node)) {
                    return true;
                }
                if (in_array($called, self::WRITES, true) && self::writesMoney($node)) {
                    return true;
                }
            }
            if ($node instanceof Node\Scalar\String_ && preg_match('/\b(sum|avg)\s*\(|\bround\s*\(/i', $node->value) === 1 && self::isMoneyText($node->value)) {
                return true;
            }
        }

        return false;
    }

    private static function isArithmetic(Node $node): bool
    {
        return $node instanceof Node\Expr\BinaryOp\Plus || $node instanceof Node\Expr\BinaryOp\Minus
            || $node instanceof Node\Expr\BinaryOp\Mul || $node instanceof Node\Expr\BinaryOp\Div
            || $node instanceof Node\Expr\AssignOp\Plus || $node instanceof Node\Expr\AssignOp\Minus
            || $node instanceof Node\Expr\AssignOp\Mul || $node instanceof Node\Expr\AssignOp\Div;
    }

    private static function mentionsMoney(Node $node, bool $weak): bool
    {
        return (new NodeFinder)->findFirst($node, function (Node $child) use ($weak): bool {
            $name = match (true) {
                $child instanceof Node\Expr\Variable && is_string($child->name) => $child->name,
                $child instanceof Node\Identifier => $child->toString(),
                $child instanceof Node\Scalar\String_ && strlen($child->value) < 60 => $child->value,
                default => null,
            };

            return $name !== null && self::isMoney($name, $weak);
        }) !== null;
    }

    private static function argumentsMentionMoney(Node $call): bool
    {
        foreach ($call->args as $argument) {
            if (self::mentionsMoney($argument, true)) {
                return true;
            }
        }

        return $call->args === [];
    }

    private static function writesMoney(Node $call): bool
    {
        foreach ($call->args as $argument) {
            $found = (new NodeFinder)->findFirst($argument, fn (Node $child): bool => $child instanceof Node\ArrayItem
                && $child->key instanceof Node\Scalar\String_ && self::isMoney($child->key->value, false));
            if ($found !== null) {
                return true;
            }
        }

        return false;
    }

    private static function isMoney(string $name, bool $weak): bool
    {
        $words = self::words($name);
        if (array_intersect($words, ['date', 'at', 'label', 'number', 'id', 'type', 'status', 'name', 'by', 'note', 'reason']) !== []) {
            return false;
        }

        return array_intersect($words, $weak ? self::MONEY : array_diff(self::MONEY, self::WEAK)) !== [];
    }

    /** Whether text names a money or stock figure, not counting words that are only sometimes about money. */
    public static function mentions(string $text): bool
    {
        return array_intersect(self::words($text), array_diff(self::MONEY, self::WEAK)) !== [];
    }

    /** Whether a Blade view does arithmetic on money or stock, rather than only showing it. */
    public static function viewCalculates(string $view): bool
    {
        preg_match_all('/@php\b(.*?)@endphp|\{\{(.*?)\}\}|\{!!(.*?)!!\}|@(?:if|foreach|for|elseif)\s*\((.*?)\)\s*$/ms', $view, $matches);

        foreach (preg_split('/[;\n,]/', implode("\n", array_merge(...array_slice($matches, 1)))) as $statement) {
            $calculates = preg_match('/[\w\])]\s+[-+*\/]\s+[\w$(]|[-+*]=|\bround\(|->sum\(|array_sum\(/', $statement) === 1;
            if ($calculates && self::mentions($statement)) {
                return true;
            }
        }

        return false;
    }

    private static function isMoneyText(string $text): bool
    {
        return array_intersect(self::words($text), self::MONEY) !== [];
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name);

        return preg_split('/[^a-z0-9]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** @param list<Node> $nodes */
    private static function locks(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::isCall($node) && in_array(self::called($node), self::LOCKS, true)) {
                return true;
            }
            if ($node instanceof Node\Expr\StaticCall && self::called($node) === 'lock' && self::className($node) === 'Cache') {
                return true;
            }
        }

        return false;
    }

    /** @param list<Node> $nodes */
    private static function secures(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::isCall($node) && in_array(self::called($node), self::SECURITY_CALLS, true)) {
                return true;
            }
            if ($node instanceof Node\Expr\StaticCall && in_array(self::className($node), self::SECURITY_CLASSES, true)) {
                return true;
            }
            if ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\PropertyFetch
                && $node->var->name instanceof Node\Identifier && in_array('password', self::words($node->var->name->toString()), true)) {
                return true;
            }
        }

        return false;
    }

    private static function isCall(Node $node): bool
    {
        return $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall
            || $node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\NullsafeMethodCall;
    }

    private static function called(Node $node): string
    {
        return $node->name instanceof Node\Identifier || $node->name instanceof Node\Name ? strtolower($node->name->toString()) : '';
    }

    private static function className(Node\Expr\StaticCall $node): string
    {
        return $node->class instanceof Node\Name ? $node->class->getLast() : '';
    }

    /**
     * Whether a method only returns a builder chain, which `transpile-filament` and `gen-models` translate without a model.
     *
     * @param list<Node> $nodes
     */
    private static function declarative(string $path, array $nodes): bool
    {
        return preg_match('#^(app/Filament|app/Models|app/Livewire|config|bootstrap)/#', $path) === 1 && self::simple($nodes);
    }

    /** @param list<Node> $nodes */
    private static function simple(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_
                || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\TryCatch || $node instanceof Node\Stmt\Switch_
                || $node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp || self::isArithmetic($node)) {
                return false;
            }
        }

        return true;
    }
}
