# Laravel backend architecture

These rules apply to everything in `app/`. The tests in `tests/Feature/Arch` enforce most of them. When one of those tests fails, fix the code. Never weaken a test or add an exemption without the user's approval.

## Build every feature on single actions

A Form Request validates, the controller builds a DTO, the action does the work, and a Resource shapes the output.

```php
public function store(StoreTagRequest $request, CreateTag $createTag): RedirectResponse
{
    $createTag->handle(CreateTagData::fromValidated($request->validated()));

    return back();
}
```

## Actions

- All business logic lives in `app/Actions/<Domain>/`, one `final readonly` class per use case, named after what it does: `CreateTag`. Look for an existing action before you write one.
- `handle()` is the only public method. It takes only the matching DTO, or nothing when there is no input. Do not create empty DTOs.
- Actions know nothing about HTTP: no requests, responses, redirects, sessions, `abort()` or `ValidationException`.
- Actions can call other actions, injected through the constructor.
- Read actions are named by what they return: `Paginate*` returns a paginator, `List*` a cursor paginator or a collection, and `Get*` one value or model.
- Every list has a limit. Cursor pagination also orders by `id`, in the same chain of calls.

## DTOs

- They are `final readonly` classes in `app/DTOs/`, mirroring the action's folder: `App\Actions\Tags\CreateTag` takes `App\DTOs\Tags\CreateTagData`.
- Controllers build them with `fromValidated(array $validated)`, which can take route-bound models before the array. Other callers use the constructor with named arguments.
- They only carry data, and never run queries.
- A value object that an action returns also lives there, without the `Data` suffix.
- Mark every password, secret or token parameter with `#[SensitiveParameter]`, in actions and DTOs.

## Controllers

- They only validate, call actions and respond. They do not query, write models or validate inline. `findOrFail()` is allowed when route model binding can't do it.
- Methods have at most 30 lines. A controller with one method uses `__invoke`.

## Form Requests

- Every write endpoint (`POST`, `PUT`, `PATCH`, `DELETE`) has one, even without a body.
- Names start with the verb: `UpdateProfileRequest`, not `ProfileUpdateRequest`.

## Resources

- Model data sent to a page or to JSON always goes through a class in `app/Http/Resources` that extends `JsonResource`, never a raw model, `$request->user()` or `toArray()`. Simple values such as flags and config can be passed directly.
- Use `whenLoaded()` for relationships, and eager-load them in the action before returning.

## Errors

- Actions throw named exceptions from `app/Exceptions/<Domain>/` that extend `DomainException`.
- The caller decides how to show them. For a form, the controller catches the exception and throws a `ValidationException` for the right field.

## Everything else

- Jobs, commands, listeners, observers, events, middleware and model hooks (`boot`, `booted`) only call an action. They never query or write.
- Shared logic goes in stateless helpers in `app/Support`, which don't touch the database either.
- No `dd()`, `dump()`, `ray()`, `var_dump()` or `print_r()` is left in the code.
- Static analysis errors are fixed, not hidden: no `@phpstan-ignore`, no baseline, no `ignoreErrors`.
