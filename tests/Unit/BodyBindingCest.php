<?php

namespace Tests\Unit;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\Http\Body;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\ControllerManager;
use Assegai\Core\Exceptions\Http\BadRequestException;
use Assegai\Core\Exceptions\Http\HttpException;
use Assegai\Core\Http\Requests\Request;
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

  private function createRequest(string $path, array $body): Request
  {
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(
      server: [
        'REQUEST_URI' => $path,
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'localhost',
        'CONTENT_TYPE' => 'application/json',
      ],
      query: ['path' => $path],
      rawBody: json_encode($body, JSON_THROW_ON_ERROR),
    ));
    RuntimeContext::set(Request::class, $request);
    return $request;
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
}
