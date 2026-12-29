<?php

namespace Tests\Unit;

use Assegai\Core\Http\Requests\RequestQuery;
use Tests\Support\UnitTester;

class RequestQueryCest
{
  protected ?RequestQuery $query = null;
  private ?string $originalQueryString;

  public function _before(): void
  {
    $this->originalQueryString = $_SERVER['QUERY_STRING'] ?? null;
    $_SERVER['QUERY_STRING'] = 'foo=bar&baz=qux';
    $this->query = new RequestQuery();
  }

  public function _after(): void
  {
    if ($this->originalQueryString === null) {
      unset($_SERVER['QUERY_STRING']);
    } else {
      $_SERVER['QUERY_STRING'] = $this->originalQueryString;
    }
  }

  public function testAnEmptyRequestDoesNotReadAnotherQuery(UnitTester $I): void
  {
    $query = new RequestQuery('', []);
    $I->assertSame('', $query->raw);
    $I->assertSame([], $query->toArray());
  }

  public function testParameterNamesCannotReplaceQueryMetadata(UnitTester $I): void
  {
    $raw = 'raw=param&props=second&0=zero';
    $query = new RequestQuery($raw);
    $I->assertSame($raw, $query->raw);
    $I->assertSame('param', $query->get('raw'));
    $I->assertSame('second', $query->get('props'));
    $I->assertSame('zero', $query->get('0'));
    $I->assertSame(['raw' => 'param', 'props' => 'second', 0 => 'zero'], $query->toArray());
  }

  public function testTheGetMethod(UnitTester $I): void
  {
    $I->assertIsArray($this->query->get());
    $I->assertIsString($this->query->get('foo'));
    $I->assertEquals('bar', $this->query->get('foo'));
    $I->assertEquals('default', $this->query->get('not_found', 'default'));
    $I->assertIsString($this->query->get('not_found'));
  }

  public function testTheHasMethod(UnitTester $I): void
  {
    $I->assertTrue($this->query->has('foo'));
    $I->assertFalse($this->query->has('not_found'));
  }

  public function testTheToArrayMethod(UnitTester $I): void
  {
    $I->assertIsArray($this->query->toArray());
    $I->assertNotEquals(['foo' => 'bar'], $this->query->toArray());
    $I->assertEquals(['foo' => 'bar', 'baz' => 'qux'], $this->query->toArray());
  }
}
