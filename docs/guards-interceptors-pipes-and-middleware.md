# Guards, Interceptors, Pipes, and Middleware

These tools are for behavior that touches many requests at once.

If that sounds abstract, think authentication checks, trimming input, wrapping responses, or low-level HTTP hooks that should not live inside every controller method.

The main tools are:

- guards for access decisions
- interceptors for behavior around handler execution
- pipes for request transformation and validation
- middleware as a lower-level HTTP concept

The first three are the clearest day-to-day tools for request handling. Middleware has an API surface too, but it is still the more cautious topic, so this guide treats it accordingly.

## Generate the building blocks

The CLI can scaffold three of these concerns directly:

```bash
assegai generate guard auth
assegai generate interceptor empty-result
assegai generate pipe trim-strings
```

That creates feature folders like:

```text
src/Auth/AuthGuard.php
src/EmptyResult/EmptyResultInterceptor.php
src/TrimStrings/TrimStringsPipe.php
```

These generators are useful because they keep the framework-facing interfaces in place from the start.

## Guards

Guards answer one question:

> Should this handler be allowed to run?

They implement `ICanActivate` and receive an execution context.

If you want reusable authentication helpers for those guards, `assegaiphp/auth` currently ships session and JWT strategies. It helps with credential verification and auth state, but your app still owns user lookup, login endpoints, and the guard logic that decides whether a request should proceed.

### Implement a guard

Replace the generated stub before registering it. Here `AuthService` checks
the session for the current request. Register the service and guard as
providers in the module that owns authentication.

```php
<?php

namespace Assegaiphp\BlogApi\Auth;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Interfaces\ICanActivate;
use Assegai\Core\Interfaces\IExecutionContext;

#[Injectable]
final readonly class AuthGuard implements ICanActivate
{
  public function __construct(private AuthService $auth)
  {
  }

  public function canActivate(IExecutionContext $context): bool
  {
    return $this->auth->isAuthenticated();
  }
}
```

### Set an application-wide policy

On Core 0.11.7 and later, register guards before `$app->run()`. Each call
appends a guard or an ordered list of guards to this application.

```php
use Assegai\Core\Exceptions\Http\UnauthorizedException;
use Assegaiphp\BlogApi\Auth\AuthGuard;

$app->useGlobalGuards(AuthGuard::class, UnauthorizedException::class);
```

Use a class name for dependency injection and request-scoped state. A guard
instance passed directly to the application is shared across requests.
Global guards cover controller handlers. Files served directly, built-in API
documentation and responses completed by middleware or CORS preflight never
enter a handler. Configure access to those resources separately.

### Protect one module and its imports

On a site with both public pages and an admin area, put the guard on the
admin module. Keep the public module alongside it under a common root.

```php
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Attributes\UseGuards;
use Assegaiphp\BlogApi\Auth\AuthGuard;

#[Module(controllers: [AdminController::class], imports: [ReportsModule::class])]
#[UseGuards(AuthGuard::class)]
final class AdminModule {}
```

All controllers in this module and its nested imports require the guard,
including imports through a module without controllers. A shared module
mounted separately on a public host keeps that host's policy. Give mounts
with different policies distinct paths or hosts. Core rejects conflicting
policies when it cannot distinguish two mounts of the same controller.

Set `#[UseGuards(AuthGuard::class, cascade: false)]` to keep this check on
the module's own controllers. Guards inherited from ancestors still apply.

### Apply a guard to a controller

```php
<?php

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\UseGuards;
use Assegaiphp\BlogApi\Auth\AuthGuard;

#[UseGuards(AuthGuard::class)]
#[Controller('admin')]
class AdminController
{
  #[Get]
  public function index(): array
  {
    return ['area' => 'admin'];
  }
}
```

The first controller in a module supplies the path and host for imported
routes. Its guards also apply to those routes by default. Use
`cascade: false` to limit a controller guard to its own handlers.
To cover every sibling controller, put the guard on their module.

### Apply a guard to a single handler

```php
<?php

use Assegai\Core\Attributes\Http\Delete;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\UseGuards;
use Assegaiphp\BlogApi\Auth\AuthGuard;

#[Delete(':id<int>')]
#[UseGuards(AuthGuard::class)]
public function deleteById(#[Param('id')] int $id): array
{
  return ['deleted' => $id];
}
```

Guards are the right place for:

- authentication
- role checks
- tenant checks
- feature flags

### Exempt an individual handler

```php
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\SkipGuards;
use Assegaiphp\BlogApi\Auth\AuthGuard;

#[Get('login')]
#[SkipGuards(AuthGuard::class)]
public function login(): array
{
  return ['page' => 'login'];
}
```

Name each outer guard to skip, individually or in an array. A handler can
skip matching global, inherited, module and controller checks. A controller
exemption affects only that controller's handlers. It never flows to
imports. Checks declared on the same target as the exemption still run.
Keep any role or other checks that the route needs.

### Order and denial

After middleware allows a request through, Core runs global guards, the
selected branch's guards from the root down, then controller and handler
guards. All must allow the request before interceptors, pipes or the
handler run.

The first denial stops processing. Core raises `ForbiddenException` (403)
by default. You can supply a throwable class with a zero-argument
constructor. An `IOnGuard::onGuard()` callback for a controller's own
guard may observe a denial. Returning from that callback still raises
the denial exception. Use a matching exception filter to send a custom
response.

For session-authenticated browser pages, configure the guard to raise `UnauthorizedException` and use `LoginRedirectFilter` to translate that exception into a login redirect. The redirect remains an exception-filter concern because a denied guard prevents interceptors from running. See [Session Authentication End to End](./session-authentication.md).

## Interceptors

Interceptors wrap handler execution. They are useful when the concern is not "who is allowed in?" but rather "what should happen around this call?"

That makes them a good fit for:

- transforming results
- normalizing empty responses
- timing or logging work
- response decoration

### A generated interceptor

```php
<?php

namespace Assegaiphp\BlogApi\EmptyResult;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\ExecutionContext;
use Assegai\Core\Interfaces\IAssegaiInterceptor;

#[Injectable]
class EmptyResultInterceptor implements IAssegaiInterceptor
{
  public function intercept(ExecutionContext $context): ?callable
  {
    return function () use ($context) {
      return $context;
    };
  }
}
```

### Use a built-in interceptor

Core ships with `EmptyResultInterceptor`, which is useful when an empty result should become a `404`.

```php
<?php

use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\UseInterceptors;
use Assegai\Core\Interceptors\EmptyResultInterceptor;

#[Get(':id<int>')]
#[UseInterceptors(EmptyResultInterceptor::class)]
public function findById(#[Param('id')] int $id): array
{
  return [];
}
```

### Register a global interceptor

Interceptors can also be added at app level:

```php
<?php

use Assegai\Core\AssegaiFactory;
use Assegai\Core\Interceptors\EmptyResultInterceptor;
use Assegaiphp\BlogApi\AppModule;

require __DIR__ . '/vendor/autoload.php';

function bootstrap(): void
{
  $app = AssegaiFactory::createFromProject(AppModule::class, __DIR__);
  $app->useGlobalInterceptors(EmptyResultInterceptor::class);
  $app->run();
}

bootstrap();
```

That gives you a clean way to apply one behavior consistently across many handlers.

## Pipes

Pipes transform or validate request data before it reaches the service layer.

The built-in pipe surface includes:

- `ValidationPipe`
- `ParseIntPipe`
- `ParseBoolPipe`
- `ParseFloatPipe`
- `ParseArrayPipe`
- `ParseFilePipe`
- `MapProperties`

The most practical walkthrough is in [Request Data and Validation](./request-data-and-validation.md), but the short version is:

```php
<?php

use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegaiphp\BlogApi\Posts\DTOs\CreatePostDTO;
use Assegaiphp\BlogApi\TrimStrings\TrimStringsPipe;

#[Post]
public function create(
  #[Body(pipes: TrimStringsPipe::class)] CreatePostDTO $dto,
): mixed {
  return $this->postsService->create($dto);
}
```

Use `$app->useGlobalPipes(new ValidationPipe())` to validate DTOs across handlers.
The trimming pipe above runs before the DTO is created. The global validation
pipe then checks the trimmed values. See [Register a global pipe](./request-data-and-validation.md#register-a-global-pipe).

## Middleware

Middleware exists in the current core surface through:

- `MiddlewareInterface`
- `MiddlewareConsumer`
- `Route`
- `AssegaiModuleInterface::configure(...)`

That tells us the intended model:

- a module can configure middleware
- middleware can be applied to routes
- middleware runs at the HTTP layer

At the same time, middleware is still the least settled part of this group compared with guards, interceptors, and pipes.

So the practical guidance today is:

- reach for guards when the concern is authorization
- reach for interceptors when the concern wraps handler execution
- reach for pipes when the concern is request transformation or validation
- treat middleware as a lower-level, still-evolving surface unless your app version already depends on it

## Which tool to choose

Use a guard when:

- the handler should be blocked unless a condition is true

Use an interceptor when:

- the handler should still run, but the framework should do something around it

Use a pipe when:

- the request data should be validated or transformed before the handler uses it

Use middleware when:

- you truly need lower-level HTTP request/response behavior and you have verified the middleware path in your target app version
