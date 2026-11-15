<?php

declare(strict_types=1);

namespace Assegai\Core\Development;

final class ReloadScript
{
  public static function render(ReloadOptions $options): string
  {
    $json = json_encode([
      'applicationId' => $options->applicationId,
      'sessionId' => $options->sessionId,
      'selectionIdentity' => $options->initial->version,
      'bundleSetId' => $options->initial->bundleSetId,
      'endpoint' => $options->endpoint,
      'interval' => $options->pollIntervalMs,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    return <<<HTML
<script>
(() => {
  const initial = $json;
  const tick = async () => {
    try {
      const response = await fetch(initial.endpoint, { cache: 'no-store', credentials: 'same-origin' });
      if (response.ok) {
        const state = await response.json();
        const published = state && state.published;
        if (state && state.schema === 1 && state.applicationId === initial.applicationId
          && state.sessionId === initial.sessionId && published
          && typeof published.selectionIdentity === 'string' && typeof published.bundleSetId === 'string'
          && (published.selectionIdentity !== initial.selectionIdentity || published.bundleSetId !== initial.bundleSetId)) {
          window.location.reload();
          return;
        }
      }
    } catch (error) {
      // A supervised restart can briefly interrupt requests; keep the working page until success is published.
    }
    window.setTimeout(tick, initial.interval);
  };
  window.setTimeout(tick, initial.interval);
})();
</script>
HTML;
  }
}
