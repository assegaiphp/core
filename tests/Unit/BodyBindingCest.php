<?php

namespace Tests\Unit;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\HostParam;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\Req;
use Assegai\Core\Attributes\Res;
use Assegai\Core\Attributes\UploadedFile;
use Assegai\Core\ControllerManager;
use Assegai\Core\Exceptions\Container\ContainerException;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RequestQuery;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Injector;
use Assegai\Core\Interfaces\IPipeTransform;
use Assegai\Core\ModuleManager;
use Assegai\Core\Pipes\ParseFloatPipe;
use Assegai\Core\Pipes\ParseIntPipe;
use Assegai\Core\Pipes\ValidationPipe;
use Assegai\Core\Routing\Router;
use Assegai\Core\Runtimes\RuntimeContext;
use ReflectionParameter;
use stdClass;
use Tests\Mocks\InvalidMockDto;
use Tests\Mocks\ValidMockDto;
use Tests\Support\UnitTester;

final class BodyBindingCest
{
  private const string BELOW_MINIMUM = PHP_INT_SIZE === 8 ? '-9223372036854775809' : '-2147483649';

  private Router $router;
  private BodyBindingController $controller;
  private Injector $injector;

  public function _before(): void
  {
    $this->injector = Injector::createFresh();
    $modules = ModuleManager::createFresh($this->injector);
    $this->router = Router::createFresh($this->injector, ControllerManager::createFresh($modules), $modules);
    $this->controller = new BodyBindingController();
  }

  public function _after(): void
  {
    BodyValidationProbe::$values = [];
    Response::resolveCurrent()->reset();
    RuntimeContext::flush();
    http_response_code(200);
  }

  public function testValidationRunsOnceOnTheObjectPassedToTheHandler(UnitTester $I): void
  {
    foreach (['first', 'second'] as $index => $name) {
      $request = $this->createRequest('/contacts/save', ['name' => $name]);
      $this->router->handleRequest($request, $this->controller);
      $I->assertCount($index + 1, BodyValidationProbe::$values);
      $I->assertSame($this->controller->input, BodyValidationProbe::$values[$index]);
      $I->assertSame($name, $this->controller->input->name);
    }
  }

  public function testTransformationUsesTheActiveInjectorBeforeBindingAPlainClass(UnitTester $I): void
  {
    $pipe = new AppendBodySuffix();
    $this->injector->add(AppendBodySuffix::class, $pipe);
    $request = $this->createRequest('/contacts/transform', ['name' => 'sample']);
    $response = $this->router->handleRequest($request, $this->controller);
    $I->assertSame('sample!', $response->getBody());
    $I->assertSame(1, $pipe->calls);
    $I->assertSame([$this->controller->input], BodyValidationProbe::$values);
  }

  public function testKeyedPipesReceiveOnlyTheirOwnField(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/number', ['count' => '15', 'name' => 'ignored']);
    $response = $this->router->handleRequest($request, $this->controller);
    $I->assertSame(['count' => 15], $response->getBody());
    $request = $this->createRequest('/contacts/number', ['count' => 'invalid']);
    $I->expectThrowable(BadRequestException::class, fn() => $this->router->handleRequest($request, $this->controller));
  }

  public function testNumberPipesRejectObjectsAndOverflowWithoutEchoingInput(UnitTester $I): void
  {
    foreach ([new ParseIntPipe(), new ParseFloatPipe()] as $pipe) {
      foreach ([(object)['value' => 1], [], 'private-value', '1e309', INF, NAN] as $input) {
        try {
          $pipe->transform($input);
          $I->fail('Expected an invalid numeric value to be rejected.');
        } catch (BadRequestException $error) {
          $I->assertSame(400, $error->getStatus()->code);
          $I->assertStringNotContainsString('private-value', $error->getResponse());
        }
      }
    }
    $I->assertSame(1.25, (new ParseFloatPipe())->transform('1.25'));
    $I->assertSame(PHP_INT_MAX, (new ParseIntPipe())->transform((string)PHP_INT_MAX));
    $I->assertSame(PHP_INT_MIN, (new ParseIntPipe())->transform((string)PHP_INT_MIN));
    $I->expectThrowable(BadRequestException::class, fn() => (new ParseIntPipe())->transform('1e100'));
    $I->expectThrowable(BadRequestException::class, fn() => (new ParseIntPipe())->transform(self::BELOW_MINIMUM));
  }

  public function testMissingBodyKeyCannotBindTheBodyOrRouteValue(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/label/other', ['private' => 'unused']);
    $I->assertSame('default', $this->router->handleRequest($request, $this->controller)->getBody());
    $request = $this->createRequest('/contacts/label/other', ['name' => null]);
    $I->assertSame('empty', $this->router->handleRequest($request, $this->controller)->getBody());
  }

  public function testBuiltInResolutionUsesTheGivenRequestOnce(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/save', ['name' => 'argument']);
    $this->createRequest('/contacts/save', ['name' => 'ambient']);
    $param = new ReflectionParameter([$this->controller, 'save'], 'input');
    $value = $this->injector->resolveBuiltIn($param, $request);
    $I->assertSame('argument', $value->name);
    $I->assertSame([$value], BodyValidationProbe::$values);
    $I->assertSame('ambient', (new Body(key: 'name'))->value);
  }

  public function testInvalidDtoStopsTheHandlerBeforeInvocation(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/reject', ['notAString' => 1]);
    $I->expectThrowable(BadRequestException::class, fn() => $this->router->handleRequest($request, $this->controller));
    $I->assertNull($this->controller->input);
  }

  public function testParameterValidationChecksSubmittedValuesEvenWhenDefaultsAreValid(UnitTester $I): void
  {
    $this->assertSubmittedEmailIsValidated($I, '/contacts/email');
  }

  public function testGlobalValidationChecksSubmittedValuesEvenWhenDefaultsAreValid(UnitTester $I): void
  {
    $this->router->addGlobalPipes([new ValidationPipe()]);
    $this->assertSubmittedEmailIsValidated($I, '/contacts/global-email');
  }

  private function assertSubmittedEmailIsValidated(UnitTester $I, string $path): void
  {
    $invalid = $this->createRequest($path, ['email' => 'invalid']);
    $I->expectThrowable(BadRequestException::class, fn() => $this->router->handleRequest($invalid, $this->controller));
    $I->assertNull($this->controller->input);

    $valid = $this->createRequest($path, ['email' => 'submitted@example.com']);
    $I->assertSame('submitted@example.com', $this->router->handleRequest($valid, $this->controller)->getBody());
  }

  public function testInvalidNumbersFailBeforeDispatchAndValidNumericStringsStillBind(UnitTester $I): void
  {
    foreach (['/contacts/amount', '/contacts/quantity'] as $path) {
      foreach (['not-a-number', '1e100', null, self::BELOW_MINIMUM, json_decode(self::BELOW_MINIMUM)] as $invalid) {
        $request = $this->createRequest($path, ['quantity' => $invalid]);
        try {
          $this->router->handleRequest($request, $this->controller);
          $I->fail('An invalid number reached the handler.');
        } catch (HttpException $error) {
          $I->assertSame(400, $error->getStatus()->code);
        }
      }

      foreach (['002', '3e2', (string)PHP_INT_MAX, (string)PHP_INT_MIN, PHP_INT_MIN] as $quantity) {
        $request = $this->createRequest($path, ['quantity' => $quantity]);
        $response = $this->router->handleRequest($request, $this->controller);
        $I->assertSame([(int)$quantity], $response->getBody());
      }
    }
  }

  public function testUnmodifiedBodyRepresentations(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/echo', ['foo' => 'value']);
    $response = $this->router->handleRequest($request, $this->controller);
    $I->assertSame(['{"foo":"value"}', ['foo' => 'value'], 'value'], $response->getBody());
  }

  public function testGlobalValidationReceivesTheMappedObjectAndRejectsBeforeDispatch(UnitTester $I): void
  {
    $this->router->addGlobalPipes([BodyValidationProbe::class]);
    $invalid = $this->createRequest('/contacts/global', ['notAString' => 5]);
    $I->expectThrowable(BadRequestException::class, fn() => $this->router->handleRequest($invalid, $this->controller));
    $I->assertNull($this->controller->input);
    $I->assertCount(1, BodyValidationProbe::$values);
    $I->assertInstanceOf(InvalidMockDto::class, BodyValidationProbe::$values[0]);
    $request = $this->createRequest('/contacts/amount', ['quantity' => '10']);
    $I->assertSame([10], $this->router->handleRequest($request, $this->controller)->getBody());
    $I->assertInstanceOf(BodyQuantityDto::class, BodyValidationProbe::$values[1]);
    $I->assertSame(10, BodyValidationProbe::$values[1]->quantity);
  }

  public function testGlobalAndLocalPipesRunOnceInOrderAndLeaveFrameworkObjectsAlone(UnitTester $I): void
  {
    $first = new BindingInputProbe('first');
    $local = new BindingInputProbe('local');
    $this->injector->add(BindingInputProbe::class, $local);
    $this->router->addGlobalPipes([$first]);
    $request = $this->createRequest('/contacts/order/mark', ['name' => 'jane']);
    $response = $this->router->handleRequest($request, $this->controller);
    $I->assertSame(['mark-first-local', 'jane-first-local', true, true], $response->getBody());
    $I->assertSame(['mark', 'jane'], $first->seen);
    $I->assertSame(['mark-first', 'jane-first'], $local->seen);
  }

  public function testExplicitSourcesNeverBorrowAnotherFieldOrTheRoute(UnitTester $I): void
  {
    $probe = new BindingInputProbe();
    $this->router->addGlobalPipes([$probe]);
    $request = $this->createRequest('/contacts/missing/route-value', [], ['0' => 'zero']);
    $I->assertSame(
      ['default', null, 'guest', 'zero'],
      $this->router->handleRequest($request, $this->controller)->getBody(),
    );
    $I->assertSame(['zero'], $probe->seen);
    $missing = $this->createRequest('/contacts/required/other', []);
    $I->expectThrowable(BadRequestException::class, fn() => $this->router->handleRequest($missing, $this->controller));
  }

  public function testWholeInputsAndUploadedFilesPassThroughThePipeline(UnitTester $I): void
  {
    $probe = new BindingInputProbe();
    $this->router->addGlobalPipes([$probe]);
    $request = $this->createRequest('/contacts/whole/123', [], ['q' => 'term']);
    $request->setHostParams(['tenant' => 'acme']);
    $file = (object)['name' => 'profile.jpg'];
    $request->setFile($file);
    $I->assertSame(['123', 'acme', 'term', 'profile.jpg'], $this->router->handleRequest($request, $this->controller)->getBody());
    $I->assertCount(4, $probe->seen);
    $I->assertSame('123', $probe->seen[0]->id);
    $I->assertSame('acme', $probe->seen[1]->tenant);
    $I->assertSame($request->getQuery(), $probe->seen[2]);
    $I->assertSame($file, $probe->seen[3]);
  }

  public function testDirectAttributeResolutionUsesOnlyTheSuppliedRequest(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/order/first', [], ['0' => 'selected']);
    $request->setParams(['id' => 'selected-id']);
    $this->createRequest('/contacts/order/ambient', [], ['0' => 'ambient']);
    $probe = new BindingInputProbe('local');
    $this->injector->add(BindingInputProbe::class, $probe);
    $parameter = new ReflectionParameter([$this->controller, 'readOrder'], 'id');
    $I->assertSame('selected-id-local', $this->injector->resolveBuiltIn($parameter, $request));
    $I->assertSame(['selected-id'], $probe->seen);
    $parameter = new ReflectionParameter([$this->controller, 'readMissing'], 'zero');
    $I->assertSame('selected', $this->injector->resolveBuiltIn($parameter, $request));
  }

  public function testQueryObjectsAndScalarsReachBoundPipesInTheirDeclaredTypes(UnitTester $I): void
  {
    $this->router->addGlobalPipes([new BodyValidationProbe()]);
    $request = $this->createRequest('/contacts/search/42', [], ['quantity' => '5', 'raw' => 'term']);
    $response = $this->router->handleRequest($request, $this->controller);
    $I->assertSame([5, 42, 5, 'term'], $response->getBody());
    $I->assertSame($this->controller->input, BodyValidationProbe::$values[0]);
    $I->assertSame([42, 5, 'term'], array_slice(BodyValidationProbe::$values, 1));
    $I->assertSame('term', $request->getQuery()->get('raw'));
    $I->assertSame('quantity=5&raw=term', $request->getQuery()->raw);
  }

  public function testOnlyWholeInputsSupportJsonSerializationToString(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/label/other', ['name' => ['nested' => 'value']]);
    $I->expectThrowable(HttpException::class, fn() => $this->router->handleRequest($request, $this->controller));
  }

  public function testBoundPipesSeeTheSameUnionValuesAsTheHandler(UnitTester $I): void
  {
    $this->router->addGlobalPipes([new BodyValidationProbe()]);
    foreach (['12' => 12, '3.5' => 3.5] as $text => $number) {
      BodyValidationProbe::$values = [];
      $request = $this->createRequest('/contacts/union', ['id' => 5], ['value' => (string)$text]);
      $body = $this->router->handleRequest($request, $this->controller)->getBody();
      $I->assertSame([$number, (string)$text, 5], $body);
      $I->assertSame($body, BodyValidationProbe::$values);
    }
  }

  public function testImplicitRouteValuesAreCheckedBeforeBoundPipesRun(UnitTester $I): void
  {
    $this->router->addGlobalPipes([new BodyValidationProbe()]);
    foreach (['not-numeric', self::BELOW_MINIMUM, '1e100'] as $id) {
      $request = $this->createRequest("/contacts/implicit/$id/false", []);
      try {
        $this->router->handleRequest($request, $this->controller);
        $I->fail('An invalid route value reached the handler.');
      } catch (HttpException $error) {
        $I->assertSame(400, $error->getStatus()->code);
      }
    }
    $I->assertSame([], BodyValidationProbe::$values);

    $request = $this->createRequest('/contacts/implicit/42/false', []);
    $I->assertSame([42, false], $this->router->handleRequest($request, $this->controller)->getBody());
    $I->assertSame([42, false], BodyValidationProbe::$values);
  }

  public function testGlobalPipesDoNotProcessDefaultArgumentsOrConflictingSources(UnitTester $I): void
  {
    $probe = new BindingInputProbe();
    $this->router->addGlobalPipes([$probe]);
    $request = $this->createRequest('/contacts/defaults', []);
    $I->assertSame(['fallback', null, 12], $this->router->handleRequest($request, $this->controller)->getBody());
    $request = $this->createRequest('/contacts/conflict', ['label' => 'body'], ['label' => 'query']);
    $I->expectThrowable(ContainerException::class, fn() => $this->router->handleRequest($request, $this->controller));
    $I->assertSame([], $probe->seen);
  }

  public function testDirectAttributesRetainWholeMapsAndAcceptTheZeroKey(UnitTester $I): void
  {
    $request = $this->createRequest('/contacts/zero', [], ['0' => 'a']);
    $request->setParams([0 => '14', 'id' => '14']);
    $I->assertSame('a', (new Query('0'))->value);
    $I->assertSame('14', (new Param('0', [ParseIntPipe::class]))->value);
    $I->assertSame($request->getParams(), (array)(new Param())->value);
  }

  private function createRequest(string $path, array $body, array $query = []): Request
  {
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(
      server: [
        'REQUEST_URI' => $path,
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'localhost',
        'CONTENT_TYPE' => 'application/json',
      ],
      query: ['path' => $path] + $query,
      rawBody: json_encode($body, JSON_THROW_ON_ERROR),
    ));
    RuntimeContext::set(Request::class, $request);
    return $request;
  }
}

final class BindingInputProbe implements IPipeTransform
{
  public array $seen = [];

  public function __construct(private readonly string $label = '')
  {
  }

  public function transform(mixed $value, array|stdClass|null $metaData = null): mixed
  {
    $this->seen[] = $value;
    return $this->label === '' ? $value : $value . '-' . $this->label;
  }
}

final class BodyContactDto extends stdClass
{
  public string $name;
}

final class BodyQuantityDto
{
  public int $quantity;
}

final class PlainBodyContactDto
{
  public string $name;
}

final class BodyValidationProbe extends ValidationPipe
{
  public static array $values = [];

  public function transform(mixed $value, array|stdClass|null $metaData = null): mixed
  {
    self::$values[] = $value;
    return parent::transform($value, $metaData);
  }
}

#[Injectable]
final class AppendBodySuffix implements IPipeTransform
{
  public int $calls = 0;

  public function transform(mixed $value, array|stdClass|null $metaData = null): mixed
  {
    $this->calls++;
    return (object)['name' => $value->name . '!'];
  }
}

#[Controller('contacts')]
final class BodyBindingController
{
  public ?object $input = null;

  #[Post('save')]
  public function save(#[Body(pipes: new BodyValidationProbe())] BodyContactDto $input): void
  {
    $this->input = $input;
  }

  #[Post('transform')]
  public function transform(#[Body(pipes: [AppendBodySuffix::class, new BodyValidationProbe()])] PlainBodyContactDto $input): string
  {
    $this->input = $input;
    return $input->name;
  }

  #[Post('number')]
  public function readNumber(#[Body('count', ParseIntPipe::class)] int $count): array
  {
    return ['count' => $count];
  }

  #[Post('label/:name')]
  public function readLabel(#[Body('name')] ?string $name = 'default'): string
  {
    return $name ?? 'empty';
  }

  #[Post('reject')]
  public function reject(#[Body(pipes: ValidationPipe::class)] InvalidMockDto $input): void
  {
    $this->input = $input;
  }

  #[Post('email')]
  public function submitEmail(#[Body(pipes: new ValidationPipe())] ValidMockDto $input): string
  {
    $this->input = $input;
    return $input->email;
  }

  #[Post('global-email')]
  public function submitGloballyValidatedEmail(#[Body] ValidMockDto $input): string
  {
    $this->input = $input;
    return $input->email;
  }

  #[Post('amount')]
  public function readAmount(#[Body] BodyQuantityDto $body): array
  {
    return [$body->quantity];
  }

  #[Post('quantity')]
  public function readQuantity(#[Body('quantity')] int $quantity): array
  {
    return [$quantity];
  }

  #[Post('echo')]
  public function echoBody(#[Body] string $text, #[Body] array $map, #[Body] stdClass $object): array
  {
    return [$text, $map, $object->foo];
  }

  #[Post('global')]
  public function receiveInput(#[Body] InvalidMockDto $input): void
  {
    $this->input = $input;
  }

  #[Post('order/:id')]
  public function readOrder(
    #[Param('id', [BindingInputProbe::class])] string $id,
    #[Body('name', BindingInputProbe::class)] string $name,
    #[Req] Request $request,
    #[Res] Response $response,
    AppendBodySuffix $service,
  ): array {
    return [$id, $name, $request === Request::resolveCurrent(), $response === Response::resolveCurrent() && $service->calls === 0];
  }

  #[Post('missing/:name')]
  public function readMissing(
    #[Query('name')] ?string $name = 'default',
    #[Param('other')] ?string $other = null,
    #[HostParam('tenant')] string $tenant = 'guest',
    #[Query('0')] ?string $zero = null,
  ): array {
    return [$name, $other, $tenant, $zero];
  }

  #[Post('required/:id')]
  public function readRequired(#[Query('id')] string $id): string
  {
    return $id;
  }

  #[Post('whole/:id')]
  public function readWhole(
    #[Param] object $route,
    #[HostParam] object $host,
    #[Query] RequestQuery $query,
    #[UploadedFile] object $file,
  ): array {
    return [$route->id, $host->tenant, $query->get('q'), $file->name];
  }

  #[Post('search/:id')]
  public function search(
    #[Query] BodyQuantityDto $input,
    #[Param('id')] int $item,
    #[Query('quantity')] int $quantity,
    #[Query('raw')] string $term,
  ): array {
    $this->input = $input;
    return [$input->quantity, $item, $quantity, $term];
  }

  #[Post('union')]
  public function readUnion(
    #[Query('value')] int|float $number,
    #[Query('value')] int|string $text,
    #[Body('id')] int|string $id,
  ): array {
    return [$number, $text, $id];
  }

  #[Post('implicit/:id/:enabled')]
  public function readImplicit(int $id, bool $enabled): array
  {
    return [$id, $enabled];
  }

  #[Post('defaults')]
  public function readDefaults(
    #[Body('label')] string $label = 'fallback',
    #[Query('filter')] ?string $filter = null,
    int $limit = 12,
  ): array {
    return [$label, $filter, $limit];
  }

  #[Post('conflict')]
  public function readConflict(#[Body('label'), Query('label')] string $label): string
  {
    return $label;
  }
}
