<?php

declare(strict_types=1);

namespace App\Support\Scribe;

use App\Support\Scribe\Commands\ValidateOpenApiCommand;
use App\Support\Scribe\OpenApi\Builders\EnumSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\PHPStanTypeResolver;
use App\Support\Scribe\OpenApi\Builders\RequestSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\ResourceSchemaBuilder;
use App\Support\Scribe\OpenApi\Builders\SchemaBuilderContext;
use App\Support\Scribe\OpenApi\ClassMapRegistry;
use App\Support\Scribe\OpenApi\PathItemPipes\ErrorResponsePipe;
use App\Support\Scribe\OpenApi\PathItemPipes\MiddlewareAbortsPipe;
use App\Support\Scribe\OpenApi\PathItemPipes\PathItemPipeline;
use App\Support\Scribe\OpenApi\PathItemPipes\QueryParameterPipe;
use App\Support\Scribe\OpenApi\PathItemPipes\RequestBodyPipe;
use App\Support\Scribe\OpenApi\PathItemPipes\RouteModelBindingPipe;
use App\Support\Scribe\OpenApi\PathItemPipes\ToArrayResponsePipe;
use App\Support\Scribe\OpenApi\PathItemPipes\TrimDescriptionPipe;
use App\Support\Scribe\OpenApi\PathItemPipes\ValidationMessagesPipe;
use App\Support\Scribe\OpenApi\SchemaRefGenerator;
use App\Support\Scribe\OpenApi\SchemaService;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\ServiceProvider;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\DependencyInjection\ContainerFactory;

/**
 * Service provider for Scribe documentation generation.
 *
 * Registers bindings used during OpenAPI spec generation.
 * Uses lazy schema generation - schemas are created on-demand by PathItemPipes.
 */
class ScribeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ClassMapRegistry - shared between builders and SchemaService
        $this->app->singleton(ClassMapRegistry::class);

        // PHPStan type resolver - singleton (caches parsed files)
        $this->app->singleton(function (): PHPStanTypeResolver {
            // Load Larastan bootstrap which defines LARAVEL_VERSION constant
            require_once base_path('vendor/larastan/larastan/bootstrap.php');

            $factory = new ContainerFactory(base_path());

            $analysedPaths = [base_path('app')];
            if ($this->app->runningUnitTests()) {
                $analysedPaths[] = base_path('tests');
            }

            $phpstanContainer = $factory->create(
                sys_get_temp_dir() . '/phpstan-scribe',
                [base_path('phpstan.neon')],
                $analysedPaths,
            );

            return new PHPStanTypeResolver(
                $phpstanContainer->getByType(NodeScopeResolver::class),
                $phpstanContainer->getByType(ScopeFactory::class),
            );
        });

        // Schema builders - concrete strategies (stateless)
        $this->app->bind(ResourceSchemaBuilder::class);
        $this->app->bind(RequestSchemaBuilder::class);
        $this->app->bind(EnumSchemaBuilder::class);

        // SchemaBuilderContext - Strategy pattern context
        $this->app->bind(SchemaBuilderContext::class);

        // SchemaService - singleton (Client in Strategy pattern)
        $this->app->singleton(SchemaService::class);

        // PathItemPipeline - processes OpenAPI spec through PathItemPipes
        $this->app->bind(PathItemPipeline::class, fn() => new PathItemPipeline(
            $this->app->make(Pipeline::class),
            [
                $this->app->make(TrimDescriptionPipe::class),
                $this->app->make(MiddlewareAbortsPipe::class),
                $this->app->make(RouteModelBindingPipe::class),
                $this->app->make(ErrorResponsePipe::class),
                $this->app->make(ValidationMessagesPipe::class),
                $this->app->make(ToArrayResponsePipe::class),
                $this->app->make(RequestBodyPipe::class),
                $this->app->make(QueryParameterPipe::class),
            ],
        ));

        // SchemaRefGenerator is singleton (maintains state via SchemaService)
        $this->app->singleton(SchemaRefGenerator::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ValidateOpenApiCommand::class,
            ]);
        }
    }
}
