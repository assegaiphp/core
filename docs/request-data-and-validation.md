# Request Data and Validation

Request handling becomes much easier when each part has one job:

- route and query parameters identify what the request is targeting
- DTOs describe the input shape you expect
- validation checks whether that input is acceptable
- controllers hand the cleaned data to a service

That is the mindset behind Assegai's request pipeline.

## Generated DTOs are the starting point

A generated resource gives you input classes like:

```php
<?php

namespace Assegaiphp\BlogApi\Posts\DTOs;

use Assegai\Core\Attributes\Injectable;

#[Injectable]
class CreatePostDTO
{
}
```

That is intentionally minimal. The next step is to make the DTO describe the request you actually want to accept.

## Add validation attributes to the DTO

Because Assegai ships with the validation package in the wider ecosystem, a natural next step is:

```php
<?php

namespace Assegaiphp\BlogApi\Posts\DTOs;

use Assegai\Core\Attributes\Injectable;
use Assegai\Validation\Attributes\IsNotEmpty;
use Assegai\Validation\Attributes\IsString;

#[Injectable]
class CreatePostDTO
{
  #[IsString]
  #[IsNotEmpty]
  public string $title = '';

  #[IsString]
  #[IsNotEmpty]
  public string $body = '';
}
```

The same idea works for update DTOs, often with looser requirements depending on the use case.

## Validation and pipes

The core package includes a pipe surface for request transformation and validation.

Built-in pipes currently include:

- `ValidationPipe`
- `ParseIntPipe`
- `ParseBoolPipe`
- `ParseFloatPipe`
- `ParseArrayPipe`
- `ParseFilePipe`
- `MapProperties`

## Validate a request body

Attach `ValidationPipe` to a body parameter to check the values submitted by the client.
For example, the following handler rejects a post with an empty title or body with HTTP 400.
The service receives the validated object only when the checks pass.

If you pin `assegaiphp/validation` directly, allow version 0.11.2 or a later
0.11.x patch. This lets the pipe check the values on the submitted object
even when the DTO has valid defaults.

```php
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Pipes\ValidationPipe;
use Assegaiphp\BlogApi\Posts\DTOs\CreatePostDTO;

#[Post]
public function create(#[Body(pipes: ValidationPipe::class)] CreatePostDTO $dto): mixed
{
  return $this->postsService->create($dto);
}
```

Use `#[Body('title')]` to select a single field. If the field is missing, the
parameter's default applies. A nullable parameter without a default receives `null`.
A required field that is missing produces HTTP 400. An explicit JSON `null`
is checked against the parameter type.

For an integer at either end of PHP's range, send a JSON integer or its decimal
digits as a string. A floating-point value at the limit can also represent a
rounded overflow, so Core rejects it with HTTP 400.

## Register a global pipe

To validate DTOs across the application, register `ValidationPipe` before calling
`run()`. Use `#[Body] CreatePostDTO $dto` in the handler. You can omit the local
validation pipe when you register it globally.

```php
use Assegai\Core\Pipes\ValidationPipe;

$app->useGlobalPipes(new ValidationPipe());
$app->run();
```

Each global pipe runs once per bound request argument. This includes body
fields, route values (including parameters matched by name or position), query
fields, host parameters and uploaded files. Selecting a whole body or query
passes it as one value. Request and response objects, injected services and
defaults for missing fields bypass the pipes.

A named field is read only from its declared source. For example, when a route
contains `:id`, `#[Query('id')] ?int $filter = null` still receives `null` if
the query omits `id`. A missing required field returns HTTP 400.

## Combine global and parameter pipes

Use a parameter pipe for a rule specific to one input, such as
`#[Param('id', ParseIntPipe::class)] int $id`. Pass a pipe instance or a class
name to `#[Body]` or `#[Param]`. For multiple global pipes, pass an array of
instances or class names to `useGlobalPipes()`.

1. Input pipes transform the selected value.
2. Core maps the result to the handler's parameter type.
3. Pipes implementing `BoundValuePipeInterface`, including `ValidationPipe`,
   receive the mapped value. Invalid DTOs return HTTP 400 before the handler runs.

Within each stage, global pipes run first, then parameter pipes. Both groups run
in registration order. Registering the same pipe twice runs it twice.

## Apply a pipe to a bound request body

Start with a generated pipe:

```bash
assegai generate pipe trim-strings
```

Then implement it:

```php
<?php

namespace Assegaiphp\BlogApi\TrimStrings;

use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Interfaces\IPipeTransform;
use stdClass;

#[Injectable]
class TrimStringsPipe implements IPipeTransform
{
  public function transform(mixed $value, array|stdClass|null $metaData = null): mixed
  {
    if (is_object($value)) {
      foreach (get_object_vars($value) as $key => $item) {
        if (is_string($item)) {
          $value->$key = trim($item);
        }
      }
    }

    return $value;
  }
}
```

And use it in the controller:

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

This is a good fit for:

- trimming incoming strings
- renaming or mapping properties
- coercing loose payloads before the service sees them

## Bind request bodies directly into DTOs

Once the DTO exists, the controller stays compact:

```php
<?php

namespace Assegaiphp\BlogApi\Posts;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegaiphp\BlogApi\Posts\DTOs\CreatePostDTO;

#[Controller('posts')]
readonly class PostsController
{
  public function __construct(private PostsService $postsService)
  {
  }

  #[Post]
  public function create(#[Body] CreatePostDTO $dto): mixed
  {
    return $this->postsService->create($dto);
  }
}
```

That is one of the key developer-experience wins of the framework: request data enters the controller already shaped like the thing your service expects.

## Query strings and request metadata

Use `RequestQuery` when you want the whole query object:

```php
<?php

use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Http\Requests\RequestQuery;

#[Get]
public function search(#[Query] RequestQuery $query): array
{
  return [
    'search' => $query->get('search'),
    'limit' => $query->get('limit', '10'),
    'page' => $query->get('page', '1'),
  ];
}
```

Use `Request` when you want request-level details:

```php
<?php

use Assegai\Core\Attributes\Req;
use Assegai\Core\Http\Requests\Request;

#[Get('meta')]
public function meta(#[Req] Request $request): array
{
  return [
    'method' => $request->getMethod()->value,
    'path' => $request->getPath(),
    'limit' => $request->getLimit(),
    'skip' => $request->getSkip(),
  ];
}
```

## Route params should stay typed

Use both route constraints and typed parameters:

```php
#[Get(':id<int>')]
public function findById(#[Param('id')] int $id): mixed
{
  return $this->postsService->findById($id);
}
```

That keeps the contract obvious at a glance:

- the route says what matches
- the method signature says what the handler expects

## A practical DTO flow

```mermaid
flowchart LR
  A["HTTP request body"] --> B["#[Body(...)]"]
  B --> C["Transform input"]
  C --> D["Bind DTO"]
  D --> E["Validate DTO"]
  E --> F["PostsController"]
  F --> G["PostsService"]
  G --> H["Repository or domain logic"]
```

This is one of the reasons Assegai's Nest-like structure works well: transport concerns stay near the controller boundary, while the service still receives a useful object instead of a bag of globals.

## Good defaults

If you want a dependable request-handling style:

- use DTOs for request bodies
- mark DTOs as `#[Injectable]`
- add validation attributes to DTO properties
- use pipe-based validation and transformation at the boundary
- use pipes to normalize request bodies at the boundary
- use constrained route params for identifiers
- inject `RequestQuery` instead of manually parsing `$_GET`

That gives you a clean upgrade path from generated code to production-shaped code without changing the overall architecture halfway through the project.
