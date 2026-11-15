# Native development reload

Development launchers can enable reload explicitly after creating the application through its own factory:

```php
use Assegai\Core\Development\ReloadOptions;
use Assegai\Core\Development\ReloadSnapshot;

$app->enableDevelopmentReload(new ReloadOptions(
  applicationId: $applicationId,
  sessionId: $sessionId,
  instanceId: $instanceId,
  stateFile: "development/$sessionId.json",
  initial: new ReloadSnapshot($selectionIdentity, $bundles),
));
$app->run();
```

The launcher supplies the selected application's dependencies, runtime and seven-field `ApplicationPaths`. `ASSEGAI_STARTUP` retains its existing contract. Reload requires an explicit state directory outside application code and an `ENV` value of `DEV`, `LOCAL` or `TEST`. It creates no public marker or application files. Production activation fails.

Each session and server instance uses a separate random token of 16–128 letters, digits, underscores or hyphens. Application and selection identifiers accept 1–128 letters, digits, dots, underscores, colons or hyphens, beginning with a letter or digit. The relative state filename cannot contain dot segments, empty segments, backslashes or symlinks. State ancestors are created only when the supervisor writes state.

## Successful selections

The supervisor owns build, asset verification, server replacement and publication. It verifies the entire selected application and its managed assets, starts the replacement, then checks the readiness endpoint against its expected instance and selection. Only then may it call `ReloadState::publishSuccess()`. Build failures leave the last successful publication unchanged.

The same `ReloadState($paths, $options)` offers `heartbeat()` and `deactivate()`. Both return false when no current live success belongs to that instance and initial selection. An older instance cannot refresh or deactivate its replacement. Writers use a bounded nonblocking lock and atomic file replacement. State is at most 16 KiB, expires after 30 seconds by default, and permits a configured lifetime of 1–60 seconds. A busy lock raises an exception; the supervisor decides when to retry. Sessions use separate state filenames; a foreign application/session marker is never overwritten.

The default endpoint is `/_assegai/development/reload/<sessionId>`. GET and HEAD prove the actual application's initialized instance, including its immutable `selectionIdentity` and `bundleSetId`. `published` remains null until a valid live marker matches that instance and selection. An old server cannot copy a newer marker's identity into its readiness response. Initialization failures retain the application's normal error handling. Other methods receive 405. Responses use `Cache-Control: no-store` and contain no state paths or build errors.

## Managed JavaScript and CSS

`bundles` maps configured source URLs to the ordinary selected public URL and its SHA-256:

```php
$bundles = [
  '/js/components.js' => ['url' => "/js/components.js?v=$jsHash", 'sha256' => $jsHash],
  '/js/components.css' => ['url' => "/js/components.css?v=$cssHash", 'sha256' => $cssHash],
];
```

URLs must be local, contained paths. Content hashes are 64 lowercase hexadecimal characters. The query must be exactly `v=<sha256>`. The supervisor verifies the files in the selected application before publication; Core serves that selected public directory through its existing resource protections. Static responses use `no-store` while reload is enabled. A request for a managed resource with a stale or different query receives 404. Unversioned requests retain the ordinary selected resource URL.

Rendering honors the application's bundle settings and emits adjacent `.css` only when declared in that successful snapshot. Removing CSS from the snapshot suppresses its stylesheet tag, even if an old file still exists. The asset producer must remove obsolete output before reporting success. Custom URLs and disabled bundle/reload settings remain authoritative.

Rendered polling starts with the HTML's initial selection and bundle-set identity. A replacement published before the first poll still triggers reload. Unpublished, expired, foreign or unreadable state and interrupted requests preserve the working page and retry. Polling is bounded to 250–5000 ms, defaulting to 1000 ms. Existing standalone Web Component watch behavior remains available when this API is absent.

## Verification

The Unit suite covers publication, expiry, isolation, path containment, readiness, production rejection, rendering and shared HTTP delivery. Native PHP and OpenSwoole request contexts decode URI paths once while retaining the original URI and keeping query parameters out of routing. The browser polling harness in `tests/Support/reload-client.mjs` accepts the output of `ReloadScript::render()` on standard input and runs with Node's built-in modules.
