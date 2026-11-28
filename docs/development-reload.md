# Native development reload

Development launchers can enable reload to tell the browser when a verified build is ready. Create the application through its factory, then enable reload before running it.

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

## Choose the application paths

Pass an `ApplicationPaths` instance to the app factory. For a project that runs directly from its source, set `applicationRoot` to the project directory. Core uses that root for public and language files. It resolves views and component templates from the project's `sourceRoot`, which defaults to `src`.

When a launcher serves a compiled build, set `applicationRoot` to the authored project, `runtimeRoot` to the selected build directory, and `sourceDirectory` to the emitted source directory. Use existing absolute local paths. Load the autoloader for the selected build's classes and dependencies before invoking the factory.

Core reads configuration from the authored project or the explicitly selected configuration paths. It finds views and component templates in the selected source tree. Public files, managed bundles and language files come from the runtime tree.

Reload requires an explicit `stateDirectory` outside both roots and an `ENV` value of `DEV`, `LOCAL` or `TEST`. State files stay in that private directory. Core rejects attempts to enable reload in production.

Each session and server instance uses a separate random token of 16–128 letters, digits, underscores or hyphens. Application and selection identifiers accept 1–128 letters, digits, dots, underscores, colons or hyphens, beginning with a letter or digit. The relative state filename cannot contain dot segments, empty segments, backslashes or symlinks. State ancestors are created only when the supervisor writes state.

## Successful selections

The supervisor owns build, asset verification, server replacement and publication. It verifies the entire selected application and its managed assets, starts the replacement, then checks the readiness endpoint against its expected instance and selection. Only then may it call `ReloadState::publishSuccess()`. Build failures leave the last successful publication unchanged.

The same `ReloadState($paths, $options)` offers `heartbeat()` and `deactivate()`. Both return false when no current live success belongs to that instance and initial selection. An older instance cannot refresh or deactivate its replacement. Writers use a bounded nonblocking lock and atomic file replacement. State is at most 16 KiB, expires after 30 seconds by default, and permits a configured lifetime of 1–60 seconds. A busy lock raises an exception; the supervisor decides when to retry. Sessions use separate state filenames; a foreign application/session marker is never overwritten.

For a state operation that runs outside the app, pass `ReloadStatePaths` to `ReloadState`. Supply the same `applicationRoot`, `runtimeRoot` and `stateDirectory` as existing canonical absolute paths. This lets the supervisor refresh or deactivate an existing selection while the project setup is unavailable. The same ownership and path checks apply, and publication still requires a verified, ready application.

The default endpoint is `/_assegai/development/reload/<sessionId>`. On a successful GET, the JSON response identifies the initialized instance and includes its `selectionIdentity`, `bundleSetId` and `applicationRootId`. The last field is the SHA-256 of the canonical runtime root path. `published` remains null until a valid live marker matches that instance and selection. HEAD returns the corresponding status and headers without a body. Initialization failures retain the application's normal error handling. Other methods receive 405. Readiness responses use `Cache-Control: no-store`.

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
