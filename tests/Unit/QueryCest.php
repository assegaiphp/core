<?php

namespace Unit;

use Assegai\Core\Attributes\Http\Query;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Requests\RuntimeRequestContext;
use Assegai\Core\Runtimes\RuntimeContext;
use Tests\Support\UnitTester;

class QueryCest
{
  public function testTheQueryConstructor(UnitTester $I): void
  {
    $previous = RuntimeContext::get(Request::class);
    $request = Request::createFromRuntimeContext(new RuntimeRequestContext(
      server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'localhost'],
      query: ['raw' => 'client', 'props' => 'field', '0' => 'zero', 'tags' => ['php']],
    ));
    RuntimeContext::set(Request::class, $request);
    try {
      $I->assertSame($request->getQuery(), (new Query())->value);
      $I->assertSame('client', (new Query('raw'))->value);
      $I->assertSame('field', (new Query('props'))->value);
      $I->assertSame('zero', (new Query('0'))->value);
      $I->assertSame(['php'], (new Query('tags'))->value);
      $I->assertSame('', (new Query('missing'))->value);
    } finally {
      if ($previous === null) {
        RuntimeContext::forget(Request::class);
      } else {
        RuntimeContext::set(Request::class, $previous);
      }
    }
  }
}
