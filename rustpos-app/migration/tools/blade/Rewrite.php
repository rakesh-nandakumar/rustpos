<?php

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;

/** Changes to PHP expressions before they're translated. */
final class Rewrite
{
    /** A copy of `$node` in which each node that `$change` answers for is replaced. */
    public static function nodes(Node $node, callable $change): Node
    {
        $visitor = new class($change) extends NodeVisitorAbstract
        {
            public function __construct(private $change) {}

            public function leaveNode(Node $node)
            {
                return ($this->change)($node);
            }
        };

        return (new NodeTraverser(new CloningVisitor, $visitor))->traverse([$node])[0];
    }

    /** `$money($x)` becomes the body of `$money` with `$x` in it. Null when the body is more than an expression. */
    public static function call(Expr\ArrowFunction|Expr\Closure $function, array $args): ?Expr
    {
        $values = [];
        foreach ($function->params as $position => $param) {
            $name = $param->var->name;
            $values[$name] = $param->default;
            foreach ($args as $index => $arg) {
                if ($arg->name?->toString() === $name || ($arg->name === null && $index === $position)) {
                    $values[$name] = $arg->value;
                }
            }
            if ($values[$name] === null) {
                return null;
            }
        }

        return $function instanceof Expr\ArrowFunction
            ? self::fill($function->expr, $values)
            : self::returned($function->stmts, $values);
    }

    /** @param  array<string,Expr>  $values */
    private static function fill(Expr $expr, array $values): Expr
    {
        return self::nodes($expr, fn (Node $n) => $n instanceof Expr\Variable && is_string($n->name) && isset($values[$n->name])
            ? self::nodes($values[$n->name], fn () => null)
            : null);
    }

    /** What a function of `if`s, assignments and `return`s gives, as one expression. */
    private static function returned(array $stmts, array $values): ?Expr
    {
        foreach ($stmts as $i => $stmt) {
            $rest = array_slice($stmts, $i + 1);
            if ($stmt instanceof Stmt\Return_) {
                return $stmt->expr ? self::fill($stmt->expr, $values) : null;
            }
            if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign && $stmt->expr->var instanceof Expr\Variable) {
                $values[$stmt->expr->var->name] = self::fill($stmt->expr->expr, $values);
            } elseif ($stmt instanceof Stmt\If_ && $stmt->elseifs === []) {
                $then = self::returned([...$stmt->stmts, ...$rest], $values);
                $else = self::returned([...($stmt->else->stmts ?? []), ...$rest], $values);

                return $then && $else ? new Expr\Ternary(self::fill($stmt->cond, $values), $then, $else) : null;
            } else {
                return null;
            }
        }

        return null;
    }
}
