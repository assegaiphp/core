<?php

namespace Mocks;

use Assegai\Core\Attributes\Controller;
use Assegai\Core\Attributes\HostParam;
use Assegai\Core\Attributes\Injectable;
use Assegai\Core\Attributes\Http\All;
use Assegai\Core\Attributes\Http\Delete;
use Assegai\Core\Attributes\Http\Get;
use Assegai\Core\Attributes\Http\Header;
use Assegai\Core\Attributes\Http\HttpCode;
use Assegai\Core\Attributes\Http\Patch;
use Assegai\Core\Attributes\Http\Post;
use Assegai\Core\Attributes\Http\Redirect;
use Assegai\Core\Attributes\Modules\Module;
use Assegai\Core\Attributes\Param;
use Assegai\Core\Attributes\Res;
use Assegai\Core\Attributes\ResponseStatus;
use Assegai\Core\Attributes\UseGuards;
use Assegai\Core\Attributes\UseInterceptors;
use Assegai\Core\ExecutionContext;
use Assegai\Core\Http\Requests\Request;
use Assegai\Core\Http\Responses\Response;
use Assegai\Core\Interfaces\IAssegaiInterceptor;
use Assegai\Core\Interfaces\ICanActivate;
use Assegai\Core\Interfaces\IExecutionContext;

#[Controller('test')]
class MockController
{
  #[Post]
  public function create()
  {
    return 'create';
  }

  #[Get]
  public function findAll()
  {
    return 'This action returns all users';
  }

  #[Get(':id')]
  public function findOne(int $id)
  {
    return "This action returns a #$id users";
  }

  #[Get('legacy/:tenant-id')]
  public function findLegacyTenant(#[Param('tenant-id')] string $tenantId): string
  {
    return "legacy-tenant-$tenantId";
  }

  #[Patch(':id')]
  public function update(int $id)
  {
    return "This action updates a #$id user";
  }

  #[Delete(':id')]
  public function remove(int $id)
  {
    return "This action removes a #$id user";
  }
}

#[Controller('handler-wildcards')]
class WildcardHandlerController
{
  #[Get]
  public function index(): string
  {
    return 'exact-handler';
  }

  #[Get('*')]
  public function catchAll(#[Param('*')] string $wildcard): string
  {
    return "wildcard-handler:$wildcard";
  }
}

#[Controller('controller-wildcards')]
class ExactWildcardController
{
  #[Get]
  public function index(): string
  {
    return 'exact-controller';
  }
}

#[Controller('controller-wildcards/*')]
class CatchAllWildcardController
{
  #[Get('*')]
  public function index(): string
  {
    return 'wildcard-controller';
  }
}

#[Controller('/')]
class NestedRootController
{
  #[Get]
  public function index(): string
  {
    return 'root';
  }
}

#[Controller('api')]
class NestedApiController
{
  #[Get]
  public function index(): string
  {
    return 'api';
  }
}

#[Controller('features')]
class NestedFeaturesController
{
  #[Get(':id')]
  public function findOne(int $id): string
  {
    return "feature-$id";
  }
}

#[Controller('posts')]
class NestedPostsController
{
  #[Get(':id')]
  public function findOne(int $id): string
  {
    return "post-$id";
  }
}

#[Module(
  controllers: [NestedFeaturesController::class],
)]
class NestedFeaturesModule
{
}

#[Module(
  controllers: [NestedPostsController::class],
)]
class NestedPostsModule
{
}

#[Module(
  controllers: [NestedApiController::class],
  imports: [NestedFeaturesModule::class, NestedPostsModule::class],
)]
class NestedApiModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [NestedApiModule::class],
)]
class NestedAppModule
{
}

#[Controller('shared')]
class SharedMountedController
{
  #[Get(':id')]
  public function findOne(int $id): string
  {
    return "shared-$id";
  }
}

#[Controller('api')]
class SharedApiParentController
{
}

#[Controller('control')]
class SharedControlParentController
{
}

#[Module(
  controllers: [SharedMountedController::class],
)]
class SharedMountedModule
{
}

#[Module(
  controllers: [SharedApiParentController::class],
  imports: [SharedMountedModule::class],
)]
class SharedApiParentModule
{
}

#[Module(
  controllers: [SharedControlParentController::class],
  imports: [SharedMountedModule::class],
)]
class SharedControlParentModule
{
}

#[Module(
  imports: [SharedApiParentModule::class, SharedControlParentModule::class],
)]
class SharedMountedAppModule
{
}

#[Module(
  imports: [SharedControlParentModule::class, SharedApiParentModule::class],
)]
class ReverseSharedMountedAppModule
{
}

#[Controller(path: '', host: 'console.example.com')]
class SharedConsoleHostParentController
{
}

#[Controller(path: '', host: 'control.example.com')]
class SharedControlHostParentController
{
}

#[Controller('host-shared')]
class SharedHostMountedController
{
  #[Get]
  public function index(): string
  {
    return 'host-shared';
  }
}

#[Module(
  controllers: [SharedHostMountedController::class],
)]
class SharedHostMountedModule
{
}

#[Module(
  controllers: [SharedConsoleHostParentController::class],
  imports: [SharedHostMountedModule::class],
)]
class SharedConsoleHostParentModule
{
}

#[Module(
  controllers: [SharedControlHostParentController::class],
  imports: [SharedHostMountedModule::class],
)]
class SharedControlHostParentModule
{
}

#[Module(
  imports: [SharedConsoleHostParentModule::class, SharedControlHostParentModule::class],
)]
class SharedHostMountedAppModule
{
}

#[Module(
  imports: [SharedMountedModule::class],
)]
class SharedIdentityParentOneModule
{
}

#[Module(
  imports: [SharedMountedModule::class],
)]
class SharedIdentityParentTwoModule
{
}

#[Module(
  imports: [SharedIdentityParentOneModule::class, SharedIdentityParentTwoModule::class],
)]
class IdenticalDiamondMountedAppModule
{
}

#[Controller('cycle-parent')]
class SharedCycleParentController
{
}

#[Controller('cycle-shared')]
class SharedCycleController
{
  #[Get]
  public function index(): string
  {
    return 'cycle-shared';
  }
}

#[Controller('cycle-peer')]
class SharedCyclePeerController
{
}

#[Module(
  controllers: [SharedCycleParentController::class],
  imports: [SharedCycleModule::class],
)]
class SharedCycleParentModule
{
}

#[Module(
  controllers: [SharedCycleController::class],
  imports: [SharedCyclePeerModule::class],
)]
class SharedCycleModule
{
}

#[Module(
  controllers: [SharedCyclePeerController::class],
  imports: [SharedCycleModule::class],
)]
class SharedCyclePeerModule
{
}

#[Module(
  imports: [SharedCycleParentModule::class, SharedCyclePeerModule::class],
)]
class SharedCyclicMountedAppModule
{
}


#[Controller('api/v1/workspaces')]
class DeepWorkspaceController
{
  #[Get(':workspace_id')]
  public function findOne(int $workspace_id): string
  {
    return "workspace-$workspace_id";
  }
}

#[Controller(':workspace_id/vendors')]
class DeepVendorController
{
  #[Get(':vendor_id')]
  public function findOne(int $workspace_id, int $vendor_id): string
  {
    return "vendor-$workspace_id-$vendor_id";
  }
}

#[Controller(':vendor_id/endpoints')]
class DeepEndpointController
{
  #[Get(':endpoint_id')]
  public function findOne(int $workspace_id, int $vendor_id, int $endpoint_id): string
  {
    return "endpoint-$workspace_id-$vendor_id-$endpoint_id";
  }
}

#[Controller(':endpoint_id/versions')]
class DeepVersionController
{
  #[Get(':version_id')]
  public function findOne(int $workspace_id, int $vendor_id, int $endpoint_id, int $version_id): string
  {
    return "version-$workspace_id-$vendor_id-$endpoint_id-$version_id";
  }
}

#[Controller(':version_id')]
class DeepVersionDetailController
{
  #[Get('responses')]
  public function responses(int $workspace_id, int $vendor_id, int $endpoint_id, int $version_id): string
  {
    return "version-responses-$workspace_id-$vendor_id-$endpoint_id-$version_id";
  }
}

#[Module(
  controllers: [DeepVersionDetailController::class],
)]
class DeepVersionDetailsModule
{
}

#[Module(
  controllers: [DeepVersionController::class],
  imports: [DeepVersionDetailsModule::class],
)]
class DeepVersionsModule
{
}

#[Module(
  controllers: [DeepEndpointController::class],
  imports: [DeepVersionsModule::class],
)]
class DeepEndpointsModule
{
}

#[Module(
  controllers: [DeepVendorController::class],
  imports: [DeepEndpointsModule::class],
)]
class DeepVendorsModule
{
}

#[Module(
  controllers: [DeepWorkspaceController::class],
  imports: [DeepVendorsModule::class],
)]
class DeepWorkspacesModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [DeepWorkspacesModule::class],
)]
class DeepRoutingAppModule
{
}

#[Controller('v1/workspaces')]
class CyclicWorkspaceController
{
  #[Get(':workspace_id')]
  public function findById(#[Param('workspace_id')] int $workspaceId): string
  {
    return "workspace-$workspaceId";
  }
}

#[Controller(':workspace_id/vendors')]
class CyclicVendorController
{
  #[Get(':vendor_id')]
  public function findById(
    #[Param('workspace_id')] int $workspaceId,
    #[Param('vendor_id')] int $vendorId,
  ): string
  {
    return "vendor-$workspaceId-$vendorId";
  }
}

#[Module(
  controllers: [CyclicWorkspaceController::class],
  imports: [CyclicVendorModule::class],
)]
class CyclicWorkspaceModule
{
}

#[Module(
  controllers: [CyclicVendorController::class],
  imports: [CyclicWorkspaceModule::class],
)]
class CyclicVendorModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [CyclicWorkspaceModule::class],
)]
class CyclicRoutingAppModule
{
}

#[Controller('users')]
class ConstrainedUsersController
{
  #[Get('me')]
  public function me(): string
  {
    return 'me';
  }

  #[Get(':id<int>')]
  public function findById(#[Param('id')] int $id): string
  {
    return "id-$id";
  }

  #[Get(':username<slug>')]
  public function findByUsername(#[Param('username')] string $username): string
  {
    return "username-$username";
  }

  #[Get(':token<uuid>')]
  public function findByToken(#[Param('token')] string $token): string
  {
    return "uuid-$token";
  }

  #[Get(':legacy')]
  public function legacy(#[Param('legacy')] string $legacy): string
  {
    return "legacy-$legacy";
  }
}

#[Controller('tokens')]
class UuidOnlyController
{
  #[Get(':token<uuid>')]
  public function findOne(#[Param('token')] string $token): string
  {
    return "token-$token";
  }
}

#[Controller('constraints')]
class BuiltinConstraintController
{
  #[Get('alpha/:value<alpha>')]
  public function alpha(#[Param('value')] string $value): string
  {
    return "alpha-$value";
  }

  #[Get('alnum/:value<alnum>')]
  public function alnum(#[Param('value')] string $value): string
  {
    return "alnum-$value";
  }

  #[Get('hex/:value<hex>')]
  public function hex(#[Param('value')] string $value): string
  {
    return "hex-$value";
  }

  #[Get('ulid/:value<ulid>')]
  public function ulid(#[Param('value')] string $value): string
  {
    return "ulid-$value";
  }
}

#[Controller('constraints/flexible')]
class FlexibleConstraintController
{
  #[Get('int/:value<int>')]
  public function intValue(#[Param('value')] mixed $value): string
  {
    return get_debug_type($value) . "-$value";
  }

  #[Get('slug/:value<slug>')]
  public function slugValue(#[Param('value')] mixed $value): string
  {
    return get_debug_type($value) . "-$value";
  }
}

#[Controller('broken')]
class InvalidConstraintController
{
  #[Get(':id<int')]
  public function broken(#[Param('id')] string $id): string
  {
    return $id;
  }
}

#[Controller('unknown-constraint')]
class UnknownConstraintController
{
  #[Get(':id<money>')]
  public function broken(#[Param('id')] string $id): string
  {
    return $id;
  }
}

#[Controller('strict')]
class MismatchedConstraintController
{
  #[Get(':id<int>')]
  public function broken(#[Param('id')] string $id): string
  {
    return $id;
  }
}

#[Controller(path: 'dashboard')]
class PublicDashboardController
{
  #[Get]
  public function index(): string
  {
    return 'public-dashboard';
  }
}

#[Controller(path: 'dashboard', host: ':account.example.com')]
class TenantDashboardController
{
  #[Get]
  public function index(#[HostParam('account')] string $account): string
  {
    return "tenant-$account";
  }
}

#[Controller(path: 'legacy-dashboard', host: ':tenant-id.example.com')]
class LegacyTenantDashboardController
{
  #[Get]
  public function index(#[HostParam('tenant-id')] string $tenantId): string
  {
    return "legacy-tenant-$tenantId";
  }
}

#[Controller(path: 'dashboard', host: 'admin.example.com')]
class AdminDashboardController
{
  #[Get]
  public function index(): string
  {
    return 'admin-dashboard';
  }
}

#[Controller(path: 'reports', host: ['ops.example.com', 'support.example.com'])]
class MultiHostReportsController
{
  #[Get]
  public function index(): string
  {
    return 'reports-dashboard';
  }
}

#[Controller(host: ':vendor_runtime_slug<slug>.runtime.localhost')]
class RuntimeHostController
{
  #[Get('*')]
  public function handle(
    #[HostParam('vendor_runtime_slug')] string $vendorRuntimeSlug,
    #[Param('*')] string $vendorPath,
  ): string
  {
    return "runtime-$vendorRuntimeSlug:$vendorPath";
  }
}

#[Controller(path: '/', host: ['console.localhost', 'admin.localhost'])]
class HostScopedConsoleController
{
  #[Get]
  public function index(): string
  {
    return 'host-scoped-console';
  }
}

#[Controller(path: 'dashboard')]
class HostScopedDashboardController
{
  #[Get]
  public function index(): string
  {
    return 'host-scoped-dashboard';
  }
}

#[Controller(path: 'help')]
class HostScopedHelpController
{
  #[Get]
  public function index(): string
  {
    return 'host-scoped-help';
  }
}

#[Module(
  controllers: [HostScopedHelpController::class],
)]
class HostScopedHelpModule
{
}

#[Module(
  controllers: [HostScopedDashboardController::class],
)]
class HostScopedDashboardModule
{
}

#[Module(
  controllers: [HostScopedConsoleController::class],
  imports: [HostScopedDashboardModule::class, HostScopedHelpModule::class],
)]
class HostScopedConsoleModule
{
}

#[Controller(path: '')]
class HostScopedAppController
{
  #[Get]
  public function index(): string
  {
    return 'host-scoped-app';
  }
}

#[Module(
  controllers: [HostScopedAppController::class],
  imports: [HostScopedConsoleModule::class],
)]
class HostScopedAppModule
{
}

#[Controller(path: 'admin', host: 'admin.example.com')]
class HostScopedSiblingAdminController
{
  #[Get]
  public function index(): string
  {
    return 'sibling-admin';
  }
}

#[Controller(path: 'health')]
class HostScopedSiblingHealthController
{
  #[Get]
  public function index(): string
  {
    return 'sibling-health';
  }
}

#[Module(
  controllers: [HostScopedSiblingAdminController::class, HostScopedSiblingHealthController::class],
)]
class HostScopedSiblingModule
{
}

#[Controller(path: '', host: 'admin.example.com')]
class ImportedHostScopedSiblingAdminController
{
  #[Get]
  public function index(): string
  {
    return 'imported-sibling-admin';
  }
}

#[Controller(path: 'health')]
class ImportedHostScopedSiblingHealthController
{
  #[Get]
  public function index(): string
  {
    return 'imported-sibling-health';
  }
}

#[Module(
  controllers: [ImportedHostScopedSiblingAdminController::class, ImportedHostScopedSiblingHealthController::class],
)]
class ImportedHostScopedSiblingModule
{
}

#[Module(
  imports: [ImportedHostScopedSiblingModule::class],
)]
class ImportedHostScopedSiblingAppModule
{
}

#[Controller(path: 'response-metadata')]
class ResponseMetadataController
{
  #[HttpCode(202)]
  #[Get('accepted-before')]
  public function acceptedBefore(): string
  {
    return 'accepted-before';
  }

  #[Get('accepted-after')]
  #[HttpCode(202)]
  public function acceptedAfter(): string
  {
    return 'accepted-after';
  }

  #[Get('no-content')]
  #[ResponseStatus(204)]
  public function noContent(): array
  {
    return [];
  }

  #[Header('X-Export-Version', '1')]
  #[Get('headers')]
  public function headers(): string
  {
    return 'headers';
  }

  #[Header('X-First', 'yes')]
  #[Get('header-first')]
  public function headerFirst(): string
  {
    return 'header-first';
  }

  #[Get('redirect')]
  #[Redirect('/sign-in')]
  public function redirect(): string
  {
    return 'redirect';
  }

  #[Get('manual-status')]
  #[HttpCode(202)]
  public function manualStatus(#[Res] Response $response): string
  {
    $response->setStatus(418);

    return 'manual-status';
  }

  #[Get('manual-header')]
  #[Header('X-Route', 'controller')]
  public function manualHeader(#[Res] Response $response): string
  {
    $response->setHeader('X-Route', 'handler');

    return 'manual-header';
  }

  #[Get('manual-redirect')]
  #[Redirect('/route-default')]
  public function manualRedirect(#[Res] Response $response): Response
  {
    return $response->redirect('/manual-target', 303);
  }
}

#[Injectable]
class RequestAwareGuard implements ICanActivate
{
  public function __construct(private readonly Request $request)
  {
  }

  public function canActivate(IExecutionContext $context): bool
  {
    return trim($this->request->getPath(), '/') === 'pipeline/request-aware';
  }
}

#[Injectable]
class RequestAwareInterceptor implements IAssegaiInterceptor
{
  public function __construct(private readonly Request $request)
  {
  }

  public function intercept(ExecutionContext $context): ?callable
  {
    $path = trim($this->request->getPath(), '/');

    return function (ExecutionContext $context) use ($path) {
      $context->switchToHttp()->getResponse()->setHeader('X-Request-Path', $path);

      return $context;
    };
  }
}

#[Injectable]
class RequestAwareService
{
  public function __construct(private readonly Request $request)
  {
  }

  public function getCurrentPath(): string
  {
    return trim($this->request->getPath(), '/');
  }
}

#[Controller(path: 'pipeline')]
class RequestAwarePipelineController
{
  #[Get('request-aware')]
  #[UseGuards(RequestAwareGuard::class)]
  #[UseInterceptors(RequestAwareInterceptor::class)]
  public function requestAware(): string
  {
    return 'request-aware';
  }
}

#[Controller(path: 'provider-pipeline')]
class RequestAwareProviderController
{
  public function __construct(private readonly RequestAwareService $service)
  {
  }

  #[Get(':slug<slug>')]
  public function requestAware(): string
  {
    return $this->service->getCurrentPath();
  }
}

#[Controller(path: 'exported-provider-pipeline')]
class ExportedRequestAwareProviderController
{
  public function __construct(private readonly RequestAwareService $service)
  {
  }

  #[Get(':slug<slug>')]
  public function requestAware(): string
  {
    return $this->service->getCurrentPath();
  }
}

#[Controller(path: 'all-routes')]
class AllRoutesController
{
  #[All]
  public function index(): string
  {
    return 'all-routes';
  }
}

#[Module(
  controllers: [ConstrainedUsersController::class, UuidOnlyController::class],
)]
class ConstrainedUsersModule
{
}

#[Module(
  controllers: [BuiltinConstraintController::class, FlexibleConstraintController::class],
)]
class AdditionalBuiltinConstraintsModule
{
}

#[Module(
  controllers: [InvalidConstraintController::class],
)]
class InvalidConstraintModule
{
}

#[Module(
  controllers: [UnknownConstraintController::class],
)]
class UnknownConstraintModule
{
}

#[Module(
  controllers: [MismatchedConstraintController::class],
)]
class MismatchedConstraintModule
{
}

#[Module(
  controllers: [
    PublicDashboardController::class,
    TenantDashboardController::class,
    LegacyTenantDashboardController::class,
    AdminDashboardController::class,
    MultiHostReportsController::class,
  ],
)]
class HostRoutingAppModule
{
}

#[Module(
  controllers: [RuntimeHostController::class],
)]
class RuntimeHostRoutingAppModule
{
}

#[Module(
  controllers: [ResponseMetadataController::class],
)]
class ResponseMetadataAppModule
{
}

#[Module(
  controllers: [RequestAwarePipelineController::class],
)]
class RequestAwarePipelineAppModule
{
}

#[Module(
  controllers: [RequestAwareProviderController::class],
  providers: [RequestAwareService::class],
)]
class RequestAwareProviderAppModule
{
}

#[Module(
  providers: [RequestAwareService::class],
  exports: [RequestAwareService::class],
)]
class ExportedRequestAwareProviderModule
{
}

#[Module(
  imports: [ExportedRequestAwareProviderModule::class],
  controllers: [ExportedRequestAwareProviderController::class],
)]
class RequestAwareExportedProviderAppModule
{
}

#[Controller(path: 'private-provider-pipeline')]
class PrivateRequestAwareProviderController
{
  public function __construct(private readonly RequestAwareService $service)
  {
  }

  #[Get(':slug<slug>')]
  public function requestAware(): string
  {
    return $this->service->getCurrentPath();
  }
}

#[Module(
  providers: [RequestAwareService::class],
)]
class PrivateRequestAwareProviderModule
{
}

#[Module(
  imports: [PrivateRequestAwareProviderModule::class],
  controllers: [PrivateRequestAwareProviderController::class],
)]
class RequestAwarePrivateProviderAppModule
{
}

#[Module(
  controllers: [AllRoutesController::class],
)]
class AllRoutesAppModule
{
}

#[Module(
  imports: [ResponseMetadataAppModule::class],
)]
class ImportOnlyRootAppModule
{
}

#[Module(
  controllers: [MockController::class],
)]
class LegacyAppModule
{
}

#[Module(
  controllers: [WildcardHandlerController::class],
)]
class WildcardHandlerAppModule
{
}

#[Module(
  controllers: [ExactWildcardController::class, CatchAllWildcardController::class],
)]
class WildcardControllerAppModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [ConstrainedUsersModule::class, AdditionalBuiltinConstraintsModule::class],
)]
class ConstrainedRoutingAppModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [InvalidConstraintModule::class],
)]
class InvalidConstraintAppModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [UnknownConstraintModule::class],
)]
class UnknownConstraintAppModule
{
}

#[Module(
  controllers: [NestedRootController::class],
  imports: [MismatchedConstraintModule::class],
)]
class MismatchedConstraintAppModule
{
}
