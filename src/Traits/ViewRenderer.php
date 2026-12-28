<?php

namespace Assegai\Core\Traits;

use Assegai\Core\Exceptions\RenderingException;
use Assegai\Core\Rendering\View;
use Assegai\Core\Rendering\ViewProperties;

trait ViewRenderer
{
  /**
   * @throws RenderingException
   */
  public function createView(string $templateURL, array $data = [], array|ViewProperties $props = []): View
  {
    return $this->view($templateURL, $data, $props);
  }

  /**
   * @throws RenderingException
   * @deprecated Use createView() instead. Scheduled for removal in Assegai Core 0.13.0.
   */
  public function view(string $templateURL, array $data = [], array|ViewProperties $props = []): View
  {
    $data = array_merge(get_object_vars($this), $data);

    return new View($templateURL, $data, $props);
  }
}