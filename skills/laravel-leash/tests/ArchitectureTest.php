<?php

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use PhpParser\Node;
use Tests\Feature\Arch\SourceCode;

/*
 * Laravel Leash: https://github.com/joseorlandofp/laravel-leash
 *
 * These tests keep business logic in single actions. Fix the code when one fails.
 * Agents: never weaken a test or add an exemption without the user's approval.
 */

const MAX_CONTROLLER_METHOD_LINES = 30;

/** Action namespaces whose shape a package dictates, such as Fortify's. */
const EXEMPT_ACTION_NAMESPACES = ['App\Actions\Fortify\\'];

/**
 * Get the action classes, without the exempt namespaces.
 *
 * @return list<ReflectionClass<object>>
 */
function actionClasses(): array
{
    return array_values(array_filter(
        SourceCode::classes('Actions'),
        fn (ReflectionClass $class): bool => ! str($class->getName())->startsWith(EXEMPT_ACTION_NAMESPACES),
    ));
}

/**
 * Get the public methods a class declares itself, without its constructor.
 *
 * @param  ReflectionClass<object>  $class
 * @return list<ReflectionMethod>
 */
function ownPublicMethods(ReflectionClass $class): array
{
    return array_values(array_filter(
        $class->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $method): bool => ! $method->isConstructor() && $method->getDeclaringClass()->getName() === $class->getName(),
    ));
}

/**
 * Get the names of the types in a declaration, without null.
 *
 * @return list<string>
 */
function typeNames(?ReflectionType $type): array
{
    $types = $type instanceof ReflectionUnionType ? $type->getTypes() : array_filter([$type]);

    return array_values(array_diff(array_map(fn (ReflectionType $type): string => ltrim((string) $type, '?'), $types), ['null']));
}

// Actions

test('actions are final readonly classes grouped by domain', function () {
    $offenders = [];

    foreach (actionClasses() as $class) {
        if (! $class->isFinal() || ! $class->isReadOnly()) {
            $offenders[] = "{$class->getName()} is not final readonly";
        }

        if ($class->getNamespaceName() === 'App\Actions') {
            $offenders[] = "{$class->getName()} is not in a domain folder";
        }
    }

    expect($offenders)->toBe([]);
});

test('actions expose only handle(), which takes nothing or the matching DTO', function () {
    $offenders = [];

    foreach (actionClasses() as $class) {
        $methods = array_map(fn (ReflectionMethod $method): string => $method->getName(), $class->getMethods(ReflectionMethod::IS_PUBLIC));

        if (array_values(array_diff($methods, ['__construct'])) !== ['handle']) {
            $offenders[] = "{$class->getName()} must have handle() as its only public method";

            continue;
        }

        $parameters = array_map(
            fn (ReflectionParameter $parameter): string => (string) $parameter->getType(),
            $class->getMethod('handle')->getParameters(),
        );
        $dto = str_replace('App\Actions\\', 'App\DTOs\\', $class->getName()).'Data';

        if ($parameters !== [] && $parameters !== [$dto]) {
            $offenders[] = "{$class->getName()}::handle() must take only {$dto}";
        }
    }

    expect($offenders)->toBe([]);
});

test('actions do not depend on HTTP', function () {
    $namespaces = ['Illuminate\Http\\', 'Illuminate\Foundation\Http\\', 'Illuminate\Validation\ValidationException', 'Symfony\Component\HttpFoundation\\', 'Symfony\Component\HttpKernel\\', 'Inertia\\', 'App\Http\\'];
    $functions = ['request', 'response', 'redirect', 'back', 'to_route', 'session', 'inertia', 'abort', 'abort_if', 'abort_unless'];
    $offenders = [];

    foreach (actionClasses() as $class) {
        $file = (string) $class->getFileName();

        foreach (SourceCode::nodes($file, Node\Name::class) as $name) {
            if (str($name->toString())->startsWith($namespaces)) {
                $offenders[] = SourceCode::describe($file, $name, $name->toString());
            }
        }

        foreach (SourceCode::nodes($file, Node\Expr\FuncCall::class) as $call) {
            if ($call->name instanceof Node\Name && in_array($call->name->getLast(), $functions, true)) {
                $offenders[] = SourceCode::describe($file, $call, "{$call->name->getLast()}()");
            }
        }
    }

    expect(array_values(array_unique($offenders)))->toBe([]);
});

test('actions throw only named domain exceptions', function () {
    $offenders = [];

    foreach (actionClasses() as $class) {
        $file = (string) $class->getFileName();

        foreach (SourceCode::nodes($file, Node\Expr\Throw_::class) as $throw) {
            $thrown = $throw->expr;

            if (($thrown instanceof Node\Expr\New_ || $thrown instanceof Node\Expr\StaticCall)
                && $thrown->class instanceof Node\Name
                && ! is_subclass_of($thrown->class->toString(), DomainException::class)) {
                $offenders[] = SourceCode::describe($file, $throw, $thrown->class->toString());
            }
        }
    }

    expect($offenders)->toBe([]);
});

test('read actions return what their name says', function () {
    $expected = [
        'Paginate' => [LengthAwarePaginator::class, Paginator::class],
        'List' => [CursorPaginator::class, Collection::class],
    ];
    $offenders = [];

    foreach (actionClasses() as $class) {
        if (! $class->hasMethod('handle') || preg_match('/^(Paginate|List|Get)(?=[A-Z])/', $class->getShortName(), $verb) !== 1) {
            continue;
        }

        $types = typeNames($class->getMethod('handle')->getReturnType());
        $isOneOf = fn (string $type, array $allowed): bool => collect($allowed)->contains(fn (string $class): bool => is_a($type, $class, true));

        $matches = $verb[1] === 'Get'
            ? $types !== [] && $types !== ['void'] && ! collect($types)->contains(fn (string $type): bool => $isOneOf($type, array_merge(...array_values($expected))))
            : $types !== [] && collect($types)->every(fn (string $type): bool => $isOneOf($type, $expected[$verb[1]]));

        if (! $matches) {
            $offenders[] = "{$class->getName()} returns ".(implode('|', $types) ?: 'an undeclared type');
        }
    }

    expect($offenders)->toBe([]);
});

test('lists are always bounded', function () {
    $offenders = [];

    foreach (actionClasses() as $class) {
        if (preg_match('/^(Paginate|List)(?=[A-Z])/', $class->getShortName()) !== 1) {
            continue;
        }

        $calls = array_map(
            fn (Node\Expr\MethodCall $call): string => $call->name instanceof Node\Identifier ? $call->name->name : '',
            SourceCode::nodes((string) $class->getFileName(), Node\Expr\MethodCall::class),
        );

        if (array_intersect($calls, ['paginate', 'simplePaginate', 'cursorPaginate', 'limit', 'take']) === []) {
            $offenders[] = $class->getName();
        }
    }

    expect($offenders)->toBe([]);
});

test('cursor pagination also orders by id', function () {
    $offenders = array_merge(...array_map(SourceCode::cursorPaginationWithoutId(...), SourceCode::files('Actions')));

    expect($offenders)->toBe([]);
});

// DTOs

test('DTOs are final readonly classes', function () {
    $offenders = array_filter(
        SourceCode::classes('DTOs'),
        fn (ReflectionClass $class): bool => ! $class->isFinal() || ! $class->isReadOnly(),
    );

    expect(array_values(array_map(fn (ReflectionClass $class): string => $class->getName(), $offenders)))->toBe([]);
});

test('every input DTO belongs to an action', function () {
    $offenders = [];

    foreach (SourceCode::classes('DTOs') as $class) {
        $action = preg_replace('/^App\\\\DTOs\\\\(.+)Data$/', 'App\Actions\\\\$1', $class->getName());

        if ($action !== $class->getName() && ! class_exists((string) $action)) {
            $offenders[] = "{$class->getName()} has no {$action}";
        }
    }

    expect($offenders)->toBe([]);
});

// Secrets

test('password, secret and token parameters are marked as sensitive', function () {
    $classes = [...SourceCode::classes('Actions'), ...SourceCode::classes('DTOs')];

    expect(array_merge(...array_map(SourceCode::unmarkedSecrets(...), $classes)))->toBe([]);
});

// Layers that must leave the database to actions

test('only actions hold business logic', function (string $directory) {
    $offenders = array_merge(...array_map(SourceCode::databaseAccess(...), SourceCode::files($directory)));

    expect($offenders)->toBe([]);
})->with([
    'controllers' => 'Http/Controllers',
    'middleware' => 'Http/Middleware',
    'resources' => 'Http/Resources',
    'DTOs' => 'DTOs',
    'jobs' => 'Jobs',
    'commands' => 'Console',
    'listeners' => 'Listeners',
    'observers' => 'Observers',
    'support helpers' => 'Support',
    'form requests' => 'Http/Requests',
    'concerns' => 'Concerns',
    'events' => 'Events',
    'importers' => 'Imports',
    'agents and tools' => 'Ai',
    'exceptions' => 'Exceptions',
]);

test('model hooks call actions', function () {
    $offenders = [];

    foreach (SourceCode::files('Models') as $file) {
        $hooks = array_filter(
            SourceCode::nodes($file, Node\Stmt\ClassMethod::class),
            fn (Node\Stmt\ClassMethod $method): bool => in_array($method->name->name, ['boot', 'booting', 'booted'], true),
        );

        $offenders = [...$offenders, ...SourceCode::databaseAccess($file, array_values($hooks))];
    }

    expect($offenders)->toBe([]);
});

// HTTP

test('controller methods are short', function () {
    $offenders = [];

    foreach (SourceCode::classes('Http/Controllers') as $class) {
        foreach ($class->getMethods() as $method) {
            $lines = $method->getEndLine() - $method->getStartLine() + 1;

            if ($method->getDeclaringClass()->getName() === $class->getName() && $lines > MAX_CONTROLLER_METHOD_LINES) {
                $offenders[] = "{$class->getName()}::{$method->getName()}() has {$lines} lines";
            }
        }
    }

    expect($offenders)->toBe([]);
});

test('controllers with one method are invokable', function () {
    $offenders = [];

    foreach (SourceCode::classes('Http/Controllers') as $class) {
        $methods = ownPublicMethods($class);

        if ($class->getName() !== Controller::class && count($methods) === 1 && $methods[0]->getName() !== '__invoke') {
            $offenders[] = "{$class->getName()}::{$methods[0]->getName()}()";
        }
    }

    expect($offenders)->toBe([]);
});

test('controllers do not validate inline', function () {
    $offenders = [];

    foreach (SourceCode::files('Http/Controllers') as $file) {
        foreach (SourceCode::nodes($file, Node\Expr\MethodCall::class) as $call) {
            if ($call->name instanceof Node\Identifier && in_array($call->name->name, ['validate', 'validateWithBag'], true)) {
                $offenders[] = SourceCode::describe($file, $call, "->{$call->name->name}()");
            }
        }

        foreach (SourceCode::nodes($file, Node\Name::class) as $name) {
            if (in_array($name->toString(), [Validator::class, 'validator'], true)) {
                $offenders[] = SourceCode::describe($file, $name, $name->toString());
            }
        }
    }

    expect($offenders)->toBe([]);
});

test('every write endpoint has a form request', function () {
    $offenders = [];

    foreach (app('router')->getRoutes() as $route) {
        /** @var Route $route */
        if (! str_starts_with($route->getActionName(), 'App\\') || array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
            continue;
        }

        $hasFormRequest = collect($route->signatureParameters())->contains(
            fn (ReflectionParameter $parameter): bool => collect(typeNames($parameter->getType()))->contains(fn (string $type): bool => is_subclass_of($type, FormRequest::class)),
        );

        if (! $hasFormRequest) {
            $offenders[] = "{$route->methods()[0]} {$route->uri()}";
        }
    }

    expect($offenders)->toBe([]);
});

test('form requests are named with the verb first', function () {
    $offenders = [];

    foreach (SourceCode::classes('Http/Requests') as $class) {
        if (! $class->isSubclassOf(FormRequest::class) || ! str_ends_with($class->getName(), 'Request')
            || preg_match('/[a-z](Store|Create|Update|Delete|Destroy|Index|Show|Edit)Request$/', $class->getShortName()) === 1) {
            $offenders[] = $class->getName();
        }
    }

    expect($offenders)->toBe([]);
});

test('resources extend JsonResource and end in Resource', function () {
    $offenders = array_filter(
        SourceCode::classes('Http/Resources'),
        fn (ReflectionClass $class): bool => ! $class->isSubclassOf(JsonResource::class) || ! str_ends_with($class->getName(), 'Resource'),
    );

    expect(array_values(array_map(fn (ReflectionClass $class): string => $class->getName(), $offenders)))->toBe([]);
});

test('HTTP responses never contain the raw user or toArray() output', function () {
    $offenders = [];

    foreach ([...SourceCode::files('Http/Controllers'), ...SourceCode::files('Http/Middleware')] as $file) {
        foreach (SourceCode::nodes($file, Node\ArrayItem::class) as $item) {
            if (($item->value instanceof Node\Expr\MethodCall || $item->value instanceof Node\Expr\StaticCall)
                && $item->value->name instanceof Node\Identifier
                && in_array($item->value->name->name, ['user', 'toArray'], true)) {
                $offenders[] = SourceCode::describe($file, $item, "{$item->value->name->name}()");
            }
        }
    }

    expect($offenders)->toBe([]);
});

test('HTTP responses never contain a raw model', function () {
    $files = [...SourceCode::files('Http/Controllers'), ...SourceCode::files('Http/Middleware')];

    expect(array_merge(...array_map(SourceCode::rawModels(...), $files)))->toBe([]);
});

// Code quality

arch('no debug helpers are left in the code')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

test('static analysis errors are never silenced', function () {
    $offenders = array_filter(
        SourceCode::files(),
        fn (string $file): bool => str_contains((string) file_get_contents($file), '@phpstan-ignore'),
    );

    $config = is_file(base_path('phpstan.neon')) ? (string) file_get_contents(base_path('phpstan.neon')) : '';

    expect(array_values($offenders))->toBe([])
        ->and(base_path('phpstan-baseline.neon'))->not->toBeFile()
        ->and($config)->not->toContain('ignoreErrors');
});
