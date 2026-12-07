<?php

namespace Riven\Scanner;

use PhpParser\Error as ParseError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionFunctionAbstract;

/**
 * The syntax tree of a reflected action (controller method or closure), for
 * static detectors. Files are parsed once and names resolved to FQCNs.
 */
class ActionAst
{
    private Parser $parser;

    /** @var array<string, Node[]|null> Parsed (name-resolved) files, null if unparseable */
    private array $files = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
    }

    /**
     * The AST node for the reflected method or closure, matched by start line.
     */
    public function find(ReflectionFunctionAbstract $function): ?Node\FunctionLike
    {
        $file = $function->getFileName();
        $ast = $file ? $this->parse($file) : null;

        if ($ast === null) {
            return null;
        }

        return (new NodeFinder)->findFirst($ast, fn (Node $node) => $node instanceof Node\FunctionLike
            && ! $node instanceof Stmt\Function_
            && $node->getStartLine() === $function->getStartLine()
            && ($function->isClosure() xor $node instanceof Stmt\ClassMethod)
            && (! $node instanceof Stmt\ClassMethod || $node->name->toString() === $function->getName()));
    }

    /**
     * Nodes of this function's own body matching $filter, skipping nested
     * closures and classes (their code runs at another time, if at all).
     *
     * @template T of Node
     *
     * @param  callable(Node): bool  $filter
     * @return list<Node>
     */
    public function ownNodes(Node\FunctionLike $function, callable $filter): array
    {
        if ($function instanceof Expr\ArrowFunction) {
            return (new NodeFinder)->find([$function->expr], $filter);
        }

        $visitor = new class($filter) extends NodeVisitorAbstract
        {
            /** @var list<Node> */
            public array $found = [];

            public function __construct(private $filter) {}

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                if (($this->filter)($node)) {
                    $this->found[] = $node;
                }

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse($function->getStmts() ?? []);

        return $visitor->found;
    }

    /**
     * @return Node[]|null
     */
    private function parse(string $file): ?array
    {
        if (! array_key_exists($file, $this->files)) {
            try {
                // NameResolver turns short names into FQCNs using the file's `use` imports.
                $this->files[$file] = (new NodeTraverser(new NameResolver))
                    ->traverse($this->parser->parse((string) file_get_contents($file)) ?? []);
            } catch (ParseError) {
                $this->files[$file] = null;
            }
        }

        return $this->files[$file];
    }
}
