<?php

namespace Assegai\Core\Interfaces;

use Assegai\Core\Common\DynamicModuleOptions;

interface IDynamicModule
{
  /** @deprecated Use DynamicModule::createForRoot() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function forRoot(?DynamicModuleOptions $options = null): IDynamicModule;
  /** @deprecated Use DynamicModule::createForFeature() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public static function forFeature(?DynamicModuleOptions $options = null): IDynamicModule;
}