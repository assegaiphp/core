<?php

namespace Assegai\Core\Util\Collections\Interfaces;

interface ICollectable
{
  public function add(mixed $item): void;

  public function has(mixed $item): bool;

  public function remove(mixed $item): int|false;

  /** @deprecated Use Set::getSize() instead. Scheduled for removal in Assegai Core 0.13.0. */
  public function size(): int;
}