<?php

namespace Tests\Feature\Arch;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;
use SensitiveParameter;
use Symfony\Component\Finder\Finder;

/**
 * Reads the application's code for the architecture tests.
 */
class SourceCode
{
    private const WRITE_METHODS = [
        'save', 'saveQuietly', 'saveOrFail', 'saveMany', 'create', 'createQuietly', 'createMany', 'forceCreate',
        'firstOrCreate', 'updateOrCreate', 'update', 'updateQuietly', 'updateOrFail', 'fill', 'forceFill', 'insert',
        'upsert', 'delete', 'deleteQuietly', 'deleteOrFail', 'forceDelete', 'restore', 'increment', 'decrement',
        'attach', 'detach', 'sync', 'syncWithoutDetaching', 'toggle', 'updateExistingPivot', 'associate', 'dissociate',
    ];

    private const QUERY_METHODS = [
        'query', 'newQuery', 'whereHas', 'whereKey', 'whereRaw', 'orderBy', 'orderByDesc', 'latest', 'oldest',
        'paginate', 'simplePaginate', 'cursorPaginate', 'load', 'loadMissing', 'loadCount', 'loadSum', 'loadAvg',
        'loadMin', 'loadMax', 'loadExists', 'loadMorph', 'refresh', 'fresh', 'doesntExist', 'chunkById', 'lazyById',
    ];

    /** Collections and requests have these methods too, so they only count when called on a model class. */
    private const STATIC_QUERY_METHODS = [
        'all', 'find', 'findMany', 'first', 'firstWhere', 'firstOrFail', 'get', 'count', 'with', 'destroy',
        'where', 'whereIn', 'whereNot', 'whereNull', 'whereNotNull', 'whereKeyNot', 'pluck', 'exists',
        'sum', 'avg', 'min', 'max', 'value', 'sole', 'select', 'has', 'withCount',
    ];

    private const DATABASE_CLASSES = [
        DB::class,
        'DB', // The global alias, written as \DB.
        Builder::class,
        \Illuminate\Database\Query\Builder::class,
    ];

    /** Helpers that build a URL. A model in their parameters becomes its key, and is never sent to the page. */
    private const URL_HELPERS = [
        'route', 'to_route', 'signedRoute', 'temporarySignedRoute', 'action',
    ];

    /**
     * Get every class declared under a directory of app/, without traits, interfaces and enums.
     *
     * @return list<ReflectionClass<object>>
     */
    public static function classes(string $directory): array
    {
        $classes = [];

        foreach (self::files($directory) as $file) {
            $name = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(app_path()) + 1));

            if (class_exists($name) && ! enum_exists($name)) {
                $classes[] = new ReflectionClass($name);
            }
        }

        return $classes;
    }

    /**
     * Get the path of every PHP file under a directory of app/.
     *
     * @return list<string>
     */
    public static function files(string $directory = ''): array
    {
        $path = rtrim(app_path($directory), '/');

        if (! is_dir($path)) {
            return [];
        }

        return array_values(array_map(
            fn ($file): string => $file->getPathname(),
            iterator_to_array(Finder::create()->files()->name('*.php')->in($path)->sortByName()),
        ));
    }

    /**
     * Find the nodes of the given type in a file, with every class name fully resolved.
     *
     * @template TNode of Node
     *
     * @param  class-string<TNode>  $type
     * @return list<TNode>
     */
    public static function nodes(string $file, string $type): array
    {
        return array_values((new NodeFinder)->findInstanceOf(self::parse($file), $type));
    }

    /**
     * List the places in a file that read or write the database, as "File.php:12 ->save()".
     *
     * Resolving one model with findOrFail() is allowed in controllers only.
     *
     * @param  list<Node>|null  $within
     * @return list<string>
     */
    public static function databaseAccess(string $file, ?array $within = null): array
    {
        $nodes = $within ?? self::parse($file);
        $finder = new NodeFinder;
        $found = [];
        $staticMethods = [...self::WRITE_METHODS, ...self::QUERY_METHODS, ...self::STATIC_QUERY_METHODS];

        if (! str_starts_with($file, app_path('Http/Controllers').'/')) {
            $staticMethods[] = 'findOrFail';
        }

        foreach ($finder->find($nodes, fn (Node $node): bool => $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) as $call) {
            /** @var Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $call */
            $isOwnMethod = $call->var instanceof Node\Expr\Variable && $call->var->name === 'this';

            if (! $isOwnMethod
                && $call->name instanceof Node\Identifier
                && in_array($call->name->name, [...self::WRITE_METHODS, ...self::QUERY_METHODS], true)) {
                $found[] = self::describe($file, $call, "->{$call->name->name}()");
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\Expr\StaticCall::class) as $call) {
            if ($call->class instanceof Node\Name
                && $call->name instanceof Node\Identifier
                && is_subclass_of($call->class->toString(), Model::class)
                && in_array($call->name->name, $staticMethods, true)) {
                $found[] = self::describe($file, $call, class_basename($call->class->toString())."::{$call->name->name}()");
            }
        }

        foreach ($finder->findInstanceOf($nodes, Node\Name::class) as $name) {
            if (in_array($name->toString(), self::DATABASE_CLASSES, true)) {
                $found[] = self::describe($file, $name, $name->toString());
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * List the array items whose value is a model that the method received, as "File.php:12 $store".
     *
     * @return list<string>
     */
    public static function rawModels(string $file): array
    {
        $finder = new NodeFinder;
        $found = [];

        foreach (self::nodes($file, Node\Stmt\ClassMethod::class) as $method) {
            $models = self::modelParameters($method);
            $routeParameters = self::routeParameters($method);

            foreach ($finder->findInstanceOf([$method], Node\ArrayItem::class) as $item) {
                if ($item->value instanceof Node\Expr\Variable
                    && in_array($item->value->name, $models, true)
                    && ! in_array($item, $routeParameters, true)) {
                    $found[] = self::describe($file, $item, "\${$item->value->name}");
                }
            }
        }

        return $found;
    }

    /**
     * List the cursor paginations that don't order by id in the same chain of calls, as "File.php:12 cursorPaginate()".
     *
     * @return list<string>
     */
    public static function cursorPaginationWithoutId(string $file): array
    {
        $found = [];

        foreach (self::nodes($file, Node\Expr\CallLike::class) as $call) {
            if (self::calledName($call) === 'cursorPaginate' && ! self::ordersById($call)) {
                $found[] = self::describe($file, $call->name, 'cursorPaginate()');
            }
        }

        return $found;
    }

    /**
     * List the parameters of a class that hold a secret and aren't marked as sensitive, as "Class::method($password)".
     *
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    public static function unmarkedSecrets(ReflectionClass $class): array
    {
        $found = [];

        foreach ($class->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                if (preg_match('/password|secret|token/i', $parameter->getName()) === 1
                    && $parameter->getAttributes(SensitiveParameter::class) === []) {
                    $found[] = "{$class->getName()}::{$method->getName()}(\${$parameter->getName()})";
                }
            }
        }

        return $found;
    }

    /**
     * Describe where a node is, relative to app/, or to the project for a file outside it.
     */
    public static function describe(string $file, Node $node, string $what): string
    {
        $root = str_starts_with($file, app_path().'/') ? app_path() : base_path();

        return substr($file, strlen($root) + 1).":{$node->getStartLine()} {$what}";
    }

    /**
     * Get the names of the parameters of a method that are models.
     *
     * @return list<string>
     */
    private static function modelParameters(Node\Stmt\ClassMethod $method): array
    {
        $names = [];

        foreach ($method->params as $param) {
            $model = (new NodeFinder)->findFirst(
                $param->type ?? [],
                fn (Node $node): bool => $node instanceof Node\Name && is_subclass_of($node->toString(), Model::class),
            );

            if ($model !== null) {
                $names[] = $param->var->name;
            }
        }

        return $names;
    }

    /**
     * Get the items of the arrays that a method passes directly to a helper that builds a URL.
     *
     * @return list<Node\ArrayItem>
     */
    private static function routeParameters(Node\Stmt\ClassMethod $method): array
    {
        $items = [];

        foreach ((new NodeFinder)->findInstanceOf([$method], Node\Expr\CallLike::class) as $call) {
            if (! in_array(self::calledName($call), self::URL_HELPERS, true) || $call->isFirstClassCallable()) {
                continue;
            }

            foreach ($call->getArgs() as $argument) {
                if ($argument->value instanceof Node\Expr\Array_) {
                    $items = [...$items, ...$argument->value->items];
                }
            }
        }

        return $items;
    }

    /**
     * Determine if one of the calls before this one, in the same chain, orders by id.
     */
    private static function ordersById(Node\Expr\CallLike $lastCall): bool
    {
        // Only a call on an object has a "var", so the chain ends at the class, function or variable it starts from.
        for ($call = $lastCall; $call instanceof Node\Expr\CallLike; $call = $call->var ?? null) {
            if (in_array(self::calledName($call), ['orderBy', 'orderByDesc', 'latest', 'oldest'], true)
                && ! $call->isFirstClassCallable()) {
                $column = ($call->getArgs()[0] ?? null)?->value;

                if ($column instanceof Node\Scalar\String_ && preg_match('/^(\w+\.)?id$/', $column->value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the name of the function or method that a call names, or null for "new" and names decided at runtime.
     */
    private static function calledName(Node\Expr\CallLike $call): ?string
    {
        return match (true) {
            $call instanceof Node\Expr\New_ => null,
            $call->name instanceof Node\Identifier => $call->name->name,
            $call->name instanceof Node\Name => $call->name->getLast(),
            default => null,
        };
    }

    /**
     * @return array<Node>
     */
    private static function parse(string $file): array
    {
        static $parsed = [];

        return $parsed[$file] ??= (new NodeTraverser(new NameResolver))->traverse(
            (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($file)) ?? [],
        );
    }
}
