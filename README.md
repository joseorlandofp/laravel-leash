# Laravel Leash

**Keep your AI coding agent on a leash.** Rules it reads before writing Laravel code, and Pest architecture tests that fail when it ignores them.

Agents are good at writing Laravel that works and bad at writing Laravel that stays maintainable. Left alone, they put queries in controllers, validate inline, write to the database from jobs and send raw models to the page. Telling them not to in a prompt helps until the context gets long. A failing test helps every time.

## What it catches

This is the kind of controller an agent writes by default:

```php
class PostController extends Controller
{
    public function index(): array
    {
        return ['posts' => Post::where('published', true)->latest()->get()->toArray()];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['title' => 'required|max:255', 'body' => 'required']);

        $post = Post::create($data);
        $post->update(['slug' => str($post->title)->slug()]);

        return back();
    }
}
```

Laravel Leash fails four tests on it, and tells the agent where. This is Pest's output, shortened (the line numbers count the `namespace` and `use` lines left out above):

```
  ⨯ only actions hold business logic with dataset "controllers"
  ⨯ controllers do not validate inline
  ⨯ every write endpoint has a form request
  ⨯ HTTP responses never contain the raw user or toArray() output

   FAILED  Tests\Feature\Arch\ArchitectureTest > only actions hold business…
  Failed asserting that two arrays are identical.
  -Array &0 []
  +Array &0 [
  +    0 => 'Http/Controllers/PostController.php:13 ->latest()',
  +    1 => 'Http/Controllers/PostController.php:21 ->update()',
  +    2 => 'Http/Controllers/PostController.php:13 Post::where()',
  +    3 => 'Http/Controllers/PostController.php:20 Post::create()',
  +]

   FAILED  Tests\Feature\Arch\ArchitectureTest > controllers do not validate…
  +    0 => 'Http/Controllers/PostController.php:18 ->validate()',

   FAILED  Tests\Feature\Arch\ArchitectureTest > every write endpoint has a…
  +    0 => 'POST posts',

   FAILED  Tests\Feature\Arch\ArchitectureTest > HTTP responses never contai…
  +    0 => 'Http/Controllers/PostController.php:13 toArray()',

  Tests:    4 failed, 32 passed (38 assertions)
```

The agent reads the failures and rewrites it the way the rules describe:

```php
class PostController extends Controller
{
    public function index(ListPublishedPosts $listPublishedPosts): AnonymousResourceCollection
    {
        return PostResource::collection($listPublishedPosts->handle());
    }

    public function store(StorePostRequest $request, CreatePost $createPost): RedirectResponse
    {
        $createPost->handle(CreatePostData::fromValidated($request->validated()));

        return back();
    }
}
```

## The architecture

A Form Request validates, the controller builds a DTO, one action does the work, and a Resource shapes the output.

```
Request ─▶ Form Request ─▶ Controller ─▶ DTO ─▶ Action ─▶ Resource ─▶ Response
                                                  ▲
                       Jobs, commands, listeners, observers
```

All business logic lives in `app/Actions/<Domain>/`. Everything else only calls an action. The full rules are in [rules.md](skills/laravel-leash/rules.md), about 60 lines.

## Install

### Claude Code

```
/plugin marketplace add joseorlandofp/laravel-leash
/plugin install laravel-leash@laravel-leash
```

Then ask Claude to "install the Laravel Leash tests". From then on it reads the rules before touching `app/` and runs the tests after every PHP change.

### Any other agent (Cursor, Codex, Copilot, ...) or no agent

Copy the two test files, and add the rules to the file your agent reads:

```bash
BASE=https://raw.githubusercontent.com/joseorlandofp/laravel-leash/main/skills/laravel-leash
mkdir -p tests/Feature/Arch
curl -fsSL $BASE/tests/ArchitectureTest.php -o tests/Feature/Arch/ArchitectureTest.php
curl -fsSL $BASE/tests/SourceCode.php -o tests/Feature/Arch/SourceCode.php
curl -fsSL $BASE/rules.md >> AGENTS.md
```

Run them:

```bash
php artisan test tests/Feature/Arch
```

### Requirements

- PHP 8.2 or later, and Laravel with the default `app/` layout. Tested on PHP 8.6 with Laravel 12 and 13; the files use no syntax newer than 8.2, but older versions haven't been run.
- Pest 3 or later, with `tests/Pest.php` binding `Tests\TestCase` to the `Feature` directory, which is what `pest --init` creates. The tests don't run on plain PHPUnit.
- `nikic/php-parser`, which Laravel's dev dependencies already install.

There is no package to require. The tests are two files in your own repository, so you can read them and change them.

## What the tests check

**Actions**

- Actions are `final readonly` classes grouped by domain.
- Actions expose only `handle()`, which takes nothing or the matching DTO.
- Actions do not depend on HTTP: no requests, responses, redirects, sessions or `abort()`.
- Actions throw only named exceptions that extend `DomainException`.
- Read actions return what their name says: `Paginate*`, `List*`, `Get*`.
- Lists are always bounded.
- Cursor pagination also orders by `id`.

**DTOs**

- DTOs are `final readonly` classes.
- Every input DTO belongs to an action.
- Password, secret and token parameters are marked with `#[SensitiveParameter]`.

**Everything that isn't an action**

- Controllers, middleware, resources, form requests, DTOs, jobs, commands, listeners, observers, events, exceptions and helpers never query or write to the database.
- Model hooks call actions.

**HTTP**

- Controller methods have at most 30 lines.
- Controllers with one method are invokable.
- Controllers do not validate inline.
- Every write endpoint has a Form Request.
- Form Requests are named with the verb first.
- Resources extend `JsonResource` and end in `Resource`.
- Responses never contain a raw model, the raw user or `toArray()` output.

**Code quality**

- No `dd()`, `dump()`, `ray()`, `var_dump()` or `print_r()` is left in the code.
- Static analysis errors are never silenced with `@phpstan-ignore`, a baseline or `ignoreErrors`.

A directory your app doesn't have is skipped, so a fresh `laravel/laravel` app passes all of them. The starter kits don't: the React kit fails seven tests out of the box, mostly for auth controllers that validate inline and write to the database.

## Using it on an existing app

Expect red. That is the list of what got past review. You can:

- Ask your agent to fix one test at a time, starting with the shortest list.
- Mark a test with `->todo()` and adopt it later.
- Change the two constants at the top of `ArchitectureTest.php`: `MAX_CONTROLLER_METHOD_LINES`, and `EXEMPT_ACTION_NAMESPACES` for actions whose shape a package dictates (Fortify's are exempt by default).

## Limits

- The checks read the code's syntax tree. They don't run a type checker, so a database call hidden behind an unusual method name or a variable can get through. Use them with Larastan, not instead of it.
- The method-name lists favour catching too much. A non-Eloquent object with a method called `update()` or `save()` in a controller is reported too.
- The architecture is opinionated. If you don't want single actions and DTOs, this isn't for you.

## Why "tests" and not just rules

A rules file is a request. Agents follow it most of the time, and less as the conversation grows. A test that fails with `PostController.php:20 Post::create()` is something the agent can't talk its way around, and it tells it exactly what to move. The rules explain the target, and the tests hold the line.

## Contributing

Issues and pull requests are welcome, especially false positives with a small code sample.

## License

[MIT](LICENSE)
