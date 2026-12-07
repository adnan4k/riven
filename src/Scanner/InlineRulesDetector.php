<?php

namespace Riven\Scanner;

use Illuminate\Contracts\Validation\Rule as RuleContract;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use Throwable;

/**
 * Reads validation rules written inline in an action (no FormRequest):
 *
 *   $request->validate([...])          request()->validate([...])
 *   $request->validateWithBag('b', [...])
 *   $this->validate($request, [...])   (ValidatesRequests trait)
 *   Validator::make($request->all(), [...])   validator($data, [...])
 *
 * Static, like ResourceDetector: only a literal array is read. Rule objects
 * are rebuilt when every argument is a constant (Rule::in([...]),
 * Rule::enum(Status::class), new Password(8)...), the same objects a
 * FormRequest's rules() would return. Anything else (closures, variables)
 * is left out and reported, never guessed.
 */
class InlineRulesDetector
{
    private ConstExprEvaluator $evaluator;

    /** The action's class, for self::/static:: in rules; null for closures. */
    private ?string $class = null;

    public function __construct(
        private ActionReflector $actions = new ActionReflector,
        private ActionAst $ast = new ActionAst,
    ) {
        $this->evaluator = new ConstExprEvaluator($this->evaluateRuleExpr(...));
    }

    /**
     * Null when the action has no inline validation call.
     *
     * @return ?array{rules: array<string, list<mixed>>, unreadable: list<string>, dynamic: bool}
     *   rules: raw rules as RulesExtractor::raw() returns them (strings split on |, objects kept);
     *   unreadable: fields with a rule that couldn't be read (left out of rules);
     *   dynamic: a validation call whose rules aren't a literal array (nothing read from it)
     */
    public function detect(Route $route): ?array
    {
        $function = $this->actions->reflect($route);
        $node = $function ? $this->ast->find($function) : null;
        if ($node === null) {
            return null;
        }

        $this->class = $function instanceof \ReflectionMethod ? $function->getDeclaringClass()->getName() : null;
        $requestVars = $this->requestParameters($function);
        $calls = $this->ast->ownNodes($node, fn (Node $n) => $this->rulesArgument($n, $requestVars) !== false);
        if ($calls === []) {
            return null;
        }

        $result = ['rules' => [], 'unreadable' => [], 'dynamic' => false];
        foreach ($calls as $call) {
            $rules = $this->rulesArgument($call, $requestVars);
            if (! $rules instanceof Expr\Array_) {
                $result['dynamic'] = true;

                continue;
            }
            $this->readArray($rules, $result);
        }
        $result['unreadable'] = array_values(array_unique($result['unreadable']));

        return $result;
    }

    /**
     * The rules expression of a validation call, null when the call has no
     * rules argument, false when $node isn't a validation call at all.
     */
    private function rulesArgument(Node $node, array $requestVars): Expr|null|false
    {
        $arg = fn (int $i) => isset($node->args[$i]) && $node->args[$i] instanceof Node\Arg && ! $node->args[$i]->unpack
            ? $node->args[$i]->value
            : null;

        if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $method = $node->name->toLowerString();
            $on = $node->var;

            // $this->validate($request, [...]) from the ValidatesRequests trait.
            if ($on instanceof Expr\Variable && $on->name === 'this') {
                return $method === 'validate' ? $arg(1) : false;
            }

            $isRequest = ($on instanceof Expr\Variable && is_string($on->name) && in_array($on->name, $requestVars, true))
                || ($on instanceof Expr\FuncCall && $on->name instanceof Name && $on->name->toLowerString() === 'request' && $on->args === []);
            if ($isRequest) {
                return match ($method) {
                    'validate' => $arg(0),
                    'validatewithbag' => $arg(1),
                    default => false,
                };
            }

            return false;
        }

        // Validator::make($data, [...]) through the facade (imported or the global alias).
        if ($node instanceof Expr\StaticCall && $node->class instanceof Name && $node->name instanceof Node\Identifier
            && in_array(ltrim($node->class->toString(), '\\'), [Validator::class, 'Validator'], true)
            && $node->name->toLowerString() === 'make') {
            return $arg(1);
        }

        // validator($data, [...]); validator() with no arguments returns the factory.
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name && $node->name->getLast() === 'validator' && count($node->args) >= 2) {
            return $arg(1);
        }

        return false;
    }

    /**
     * Names of the action's parameters typed as an HTTP request.
     *
     * @return list<string>
     */
    private function requestParameters(ReflectionFunctionAbstract $function): array
    {
        $names = [];
        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_a($type->getName(), Request::class, true)) {
                $names[] = $parameter->getName();
            }
        }

        return $names;
    }

    /**
     * @param  array{rules: array<string, list<mixed>>, unreadable: list<string>, dynamic: bool}  $result
     */
    private function readArray(Expr\Array_ $array, array &$result): void
    {
        foreach ($array->items as $item) {
            $field = $item?->key === null || $item->unpack ? null : $this->evaluate($item->key);
            if (! is_string($field)) {
                $result['dynamic'] = true; // [...$rules], computed keys

                continue;
            }

            $rules = [];
            foreach ($this->ruleExprs($item->value) as $expr) {
                $value = $this->evaluate($expr);
                if ($value === null) {
                    $result['unreadable'][] = $field;

                    continue;
                }
                // A whole-field string is pipe-delimited; strings inside an array are one rule each.
                $rules = [...$rules, ...(is_string($value) && ! ($expr->getAttribute('inList') ?? false) ? explode('|', $value) : [$value])];
            }
            $result['rules'][$field] = [...($result['rules'][$field] ?? []), ...$rules];
        }
    }

    /**
     * 'required|email' is one expression; ['required', Rule::in([...])] is a list of them.
     *
     * @return list<Expr>
     */
    private function ruleExprs(Expr $value): array
    {
        if (! $value instanceof Expr\Array_) {
            return [$value];
        }

        $exprs = [];
        foreach ($value->items as $item) {
            if ($item !== null && ! $item->unpack) {
                $item->value->setAttribute('inList', true);
                $exprs[] = $item->value;
            }
        }

        return $exprs;
    }

    /**
     * The value of a constant expression, or null when it isn't one.
     */
    private function evaluate(Expr $expr): mixed
    {
        try {
            return $this->evaluator->evaluateDirectly($expr);
        } catch (ConstExprEvaluationException|Throwable) {
            return null;
        }
    }

    /**
     * What ConstExprEvaluator can't do by itself: class constants and enum
     * cases, and building validation rule objects from constant arguments.
     */
    private function evaluateRuleExpr(Expr $expr): mixed
    {
        if ($expr instanceof Expr\ConstFetch) {
            $name = $expr->name->toString();

            return defined($name) ? constant($name) : throw new ConstExprEvaluationException("unknown constant {$name}");
        }

        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Node\Identifier) {
            $class = $this->className($expr->class);
            if ($expr->name->toString() === 'class') {
                return $class;
            }
            $constant = $class.'::'.$expr->name->toString();

            return defined($constant) ? constant($constant) : throw new ConstExprEvaluationException("unknown constant {$constant}");
        }

        // Rule::in([...]), Rule::enum(X::class), Rule::unique('users'): Rule's static factories.
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $expr->name instanceof Node\Identifier
            && is_a($expr->class->toString(), Rule::class, true)) {
            return $expr->class->toString()::{$expr->name->toString()}(...$this->arguments($expr->args));
        }

        // new Password(8), new Enum(Status::class): rule classes only, so no other code runs.
        if ($expr instanceof Expr\New_ && $expr->class instanceof Name && $this->isRuleClass($expr->class->toString())) {
            return new ($expr->class->toString())(...$this->arguments($expr->args));
        }

        // Fluent calls on a rule built above: Rule::unique('users')->ignore(1), Password::min(8)->letters().
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $object = $this->evaluator->evaluateDirectly($expr->var);
            if (is_object($object) && $this->isRuleClass($object::class)) {
                return $object->{$expr->name->toString()}(...$this->arguments($expr->args));
            }
        }

        // Password::min(8), File::image(): static constructors on rule classes.
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $expr->name instanceof Node\Identifier
            && $this->isRuleClass($expr->class->toString())) {
            return $expr->class->toString()::{$expr->name->toString()}(...$this->arguments($expr->args));
        }

        throw new ConstExprEvaluationException('not a constant expression');
    }

    /**
     * @param  array<Node\Arg|Node\VariadicPlaceholder>  $args
     * @return array<int|string, mixed>
     */
    private function arguments(array $args): array
    {
        $values = [];
        foreach ($args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack || $arg->byRef) {
                throw new ConstExprEvaluationException('unsupported argument');
            }
            $value = $this->evaluator->evaluateDirectly($arg->value);
            $arg->name === null ? $values[] = $value : $values[$arg->name->toString()] = $value;
        }

        return $values;
    }

    /**
     * self/static/parent are relative to the action's class.
     */
    private function className(Name $name): string
    {
        $lower = $name->toLowerString();
        if (($lower === 'self' || $lower === 'static') && $this->class !== null) {
            return $this->class;
        }
        if ($lower === 'parent' && $this->class !== null && ($parent = get_parent_class($this->class))) {
            return $parent;
        }

        return $name->toString();
    }

    private function isRuleClass(string $class): bool
    {
        return str_starts_with(ltrim($class, '\\'), 'Illuminate\\Validation\\Rules\\')
            || is_a($class, ValidationRule::class, true)
            || is_a($class, RuleContract::class, true);
    }
}
