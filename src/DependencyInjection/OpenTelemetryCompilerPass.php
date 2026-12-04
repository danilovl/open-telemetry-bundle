<?php declare(strict_types=1);

namespace Danilovl\OpenTelemetryBundle\DependencyInjection;

use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\HttpKernel\Interfaces\HttpServerMetricsInterface;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\HttpClient\HttpTracingMiddleware;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\EventDispatcher\TracingEventDispatcher;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\Cache\TracingCachePool;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\Messenger\MessageBusTracingMiddleware;
use Danilovl\OpenTelemetryBundle\OpenTelemetry\Attribute\InstrumentationTags;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use LogicException;
use Symfony\Component\DependencyInjection\{
    Reference,
    Definition,
    ContainerBuilder
};
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;

class OpenTelemetryCompilerPass implements CompilerPassInterface
{
    private const string MESSAGE_BUS_MIDDLEWARE = MessageBusTracingMiddleware::class;
    private const string DEFAULT_MESSENGER_BUS_MIDDLEWARE_PARAMETER = 'messenger.bus.default.middleware';

    public function process(ContainerBuilder $container): void
    {
        $this->registerMessengerMiddleware($container);
        $this->registerHttpClientDecorator($container);
        $this->registerEventDispatcherDecorator($container);
        $this->registerCacheDecorator($container);
        $this->overrideInterfaceAliasesByUserImplementations($container);
        $this->registerTracerProviderProcessors($container);
        $this->registerLoggerProviderProcessors($container);
        $this->registerMeterProviderReaders($container);
    }

    /**
     * Injects tagged span processors and exporters into the TracerProvider service.
     *
     * The TracerProviderInterface service is backed by a factory (DefaultTracerProviderFactory).
     * Calling setArgument() on a factory-backed service definition passes named arguments
     * directly to the factory method — DefaultTracerProviderFactory::create($processors, $exporters) —
     * not to the SDK TracerProvider constructor.
     */
    private function registerTracerProviderProcessors(ContainerBuilder $container): void
    {
        $hasDefinition = $container->hasDefinition(TracerProviderInterface::class);
        if (!$hasDefinition) {
            return;
        }

        $definition = $container->getDefinition(TracerProviderInterface::class);

        $processors = $this->collectSortedReferences($container, InstrumentationTags::SPAN_PROCESSOR);
        if (count($processors) > 0) {
            $definition->setArgument('$processors', $processors);
        }

        $exporters = $this->collectSortedReferences($container, InstrumentationTags::SPAN_EXPORTER);
        if (count($exporters) > 0) {
            $definition->setArgument('$exporters', $exporters);
        }
    }

    /**
     * Injects tagged log processors and exporters into the LoggerProvider service.
     *
     * The LoggerProviderInterface service is backed by a factory (DefaultLoggerProviderFactory).
     * Calling setArgument() on a factory-backed service definition passes named arguments
     * directly to the factory method — DefaultLoggerProviderFactory::create($processors, $exporters) —
     * not to the SDK LoggerProvider constructor.
     */
    private function registerLoggerProviderProcessors(ContainerBuilder $container): void
    {
        $hasDefinition = $container->hasDefinition(LoggerProviderInterface::class);
        if (!$hasDefinition) {
            return;
        }

        $definition = $container->getDefinition(LoggerProviderInterface::class);

        $processors = $this->collectSortedReferences($container, InstrumentationTags::LOG_PROCESSOR);
        if (count($processors) > 0) {
            $definition->setArgument('$processors', $processors);
        }

        $exporters = $this->collectSortedReferences($container, InstrumentationTags::LOG_EXPORTER);
        if (count($exporters) > 0) {
            $definition->setArgument('$exporters', $exporters);
        }
    }

    /**
     * Injects tagged metric exporters and readers into the MeterProvider service.
     *
     * The MeterProviderInterface service is backed by a factory (DefaultMeterProviderFactory).
     * Calling setArgument() on a factory-backed service definition passes named arguments
     * directly to the factory method — DefaultMeterProviderFactory::create($exporters, $readers) —
     * not to the SDK MeterProvider constructor.
     */
    private function registerMeterProviderReaders(ContainerBuilder $container): void
    {
        $hasDefinition = $container->hasDefinition(MeterProviderInterface::class);
        if (!$hasDefinition) {
            return;
        }

        $definition = $container->getDefinition(MeterProviderInterface::class);

        $exporters = $this->collectSortedReferences($container, InstrumentationTags::METRIC_EXPORTER);
        if (count($exporters) > 0) {
            $definition->setArgument('$exporters', $exporters);
        }

        $readers = $this->collectSortedReferences($container, InstrumentationTags::METRIC_READER);
        if (count($readers) > 0) {
            $definition->setArgument('$readers', $readers);
        }
    }

    /**
     * @return Reference[]
     */
    private function collectSortedReferences(ContainerBuilder $container, string $tag): array
    {
        $items = [];
        $tagAttributesList = $container->findTaggedServiceIds($tag);

        foreach ($tagAttributesList as $id => $tagAttributes) {
            $priority = (int) ($tagAttributes[0]['priority'] ?? 0);
            $items[] = ['priority' => $priority, 'reference' => new Reference($id)];
        }

        usort($items, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return array_column($items, 'reference');
    }

    private function registerMessengerMiddleware(ContainerBuilder $container): void
    {
        $middlewareIds = [
            self::MESSAGE_BUS_MIDDLEWARE
        ];
        $hasParameter = $container->hasParameter(self::DEFAULT_MESSENGER_BUS_MIDDLEWARE_PARAMETER);

        // Inject middleware into the default bus declared via the framework.messenger.default_bus config parameter.
        // This parameter holds a plain array of ['id' => 'service_id'] entries (not References),
        // so appendMiddleware() prepends an ['id' => ...] entry instead of a Reference object.
        if ($hasParameter) {
            $middleware = $container->getParameter(self::DEFAULT_MESSENGER_BUS_MIDDLEWARE_PARAMETER);

            if (is_array($middleware)) {
                foreach ($middlewareIds as $middlewareId) {
                    $middleware = $this->appendMiddleware(
                        container: $container,
                        middleware: $middleware,
                        middlewareId: $middlewareId
                    );
                }

                $container->setParameter(self::DEFAULT_MESSENGER_BUS_MIDDLEWARE_PARAMETER, $middleware);
            }
        }
        $tagsList = $container->findTaggedServiceIds('messenger.bus');

        // Inject middleware into every service tagged as messenger.bus.
        // Symfony may represent the middleware list either as an IteratorArgument (lazy iterator)
        // or as a plain array depending on how the bus was defined.
        // In both cases we prepend our tracing middleware to ensure it wraps all subsequent handlers.
        foreach ($tagsList as $id => $tags) {
            $definition = $container->getDefinition($id);
            $middleware = $definition->getArgument(0);

            if ($middleware instanceof IteratorArgument) {
                $values = $middleware->getValues();

                foreach ($middlewareIds as $middlewareId) {
                    $values = $this->appendMiddlewareToBus($container, $values, $middlewareId);
                }

                $middleware->setValues($values);
            } elseif (is_array($middleware)) {
                foreach ($middlewareIds as $middlewareId) {
                    $middleware = $this->appendMiddlewareToBus($container, $middleware, $middlewareId);
                }
                $definition->setArgument(0, $middleware);
            }
        }
    }

    private function registerHttpClientDecorator(ContainerBuilder $container): void
    {
        $templateId = HttpTracingMiddleware::class;
        $hasDefinition = $container->hasDefinition($templateId);
        if (!$hasDefinition) {
            return;
        }

        // HttpTracingMiddleware is registered as a template definition during extension load.
        // Here we clone it for every tagged HTTP client so each client gets its own
        // independent decorator instance pointing to the correct inner service.
        // Priority 1_000 ensures our decorator wraps any other existing decorators.
        $templateDefinition = $container->getDefinition($templateId);
        $tagsList = $container->findTaggedServiceIds('http_client.client');

        foreach ($tagsList as $id => $tags) {
            if ($id === $templateId) {
                continue;
            }

            $newId = $id . '.otel_tracing';
            $definition = clone $templateDefinition;
            $innerId = $id . '.inner';
            $definition->setDecoratedService($id, $innerId, 1_000);
            $definition->setArgument('$client', new Reference($innerId));
            $definition->setPublic(false);

            $container->setDefinition($newId, $definition);
        }
    }

    private function registerEventDispatcherDecorator(ContainerBuilder $container): void
    {
        $id = TracingEventDispatcher::class;
        $hasDefinition = $container->hasDefinition($id);
        $hasEventDispatcher = $container->hasDefinition('event_dispatcher');
        if (!$hasDefinition || !$hasEventDispatcher) {
            return;
        }

        $container
            ->getDefinition($id)
            ->setDecoratedService('event_dispatcher');
    }

    private function registerCacheDecorator(ContainerBuilder $container): void
    {
        $id = TracingCachePool::class;
        $hasDefinition = $container->hasDefinition($id);
        $hasCacheApp = $container->hasDefinition('cache.app');
        if (!$hasDefinition || !$hasCacheApp) {
            return;
        }

        $innerId = $id . '.inner';

        $container
            ->getDefinition($id)
            ->setDecoratedService('cache.app')
            ->setArgument('$inner', new Reference($innerId));
    }

    /**
     * @param array<int, mixed> $middleware
     */
    private function hasMiddlewareReference(array $middleware, string $middlewareId): bool
    {
        foreach ($middleware as $middlewareItem) {
            $id = null;

            if ($middlewareItem instanceof Reference) {
                $id = (string) $middlewareItem;
            } elseif ($middlewareItem instanceof Definition) {
                $id = $middlewareItem->getClass();
            } elseif (is_array($middlewareItem)) {
                $id = $middlewareItem['id'] ?? null;
            }

            if (in_array($id, [$middlewareId, self::MESSAGE_BUS_MIDDLEWARE], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $middleware
     *
     * @return array<int, mixed>
     */
    private function appendMiddlewareToBus(ContainerBuilder $container, array $middleware, string $middlewareId): array
    {
        $hasDefinition = $container->hasDefinition($middlewareId);
        $hasMiddlewareReference = $this->hasMiddlewareReference($middleware, $middlewareId);
        if (!$hasDefinition || $hasMiddlewareReference) {
            return $middleware;
        }

        array_unshift($middleware, new Reference($middlewareId));

        return $middleware;
    }

    /**
     * @param array<int, mixed> $middleware
     *
     * @return array<int, mixed>
     */
    private function appendMiddleware(ContainerBuilder $container, array $middleware, string $middlewareId): array
    {
        $hasDefinition = $container->hasDefinition($middlewareId);
        $hasMiddleware = $this->hasMiddleware($middleware, $middlewareId);
        if (!$hasDefinition || $hasMiddleware) {
            return $middleware;
        }

        array_unshift($middleware, ['id' => $middlewareId]);

        return $middleware;
    }

    /**
     * @param array<int, mixed> $middleware
     */
    private function hasMiddleware(array $middleware, string $middlewareId): bool
    {
        foreach ($middleware as $middlewareItem) {
            if (!is_array($middlewareItem)) {
                continue;
            }

            if (($middlewareItem['id'] ?? null) === $middlewareId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Automatically replaces the default bundle metrics service alias with a user-provided custom implementation.
     *
     * During extension load each metrics interface (e.g. HttpServerMetricsInterface) gets aliased to the
     * corresponding default service (e.g. 'danilovl.open_telemetry.metrics.http_server.default').
     * If the developer registers their own service that implements the same interface, this method detects it
     * and re-points the alias to the custom service — without requiring any explicit alias configuration.
     * If more than one custom implementation is found, a LogicException is thrown to force an explicit choice.
     */
    private function overrideInterfaceAliasesByUserImplementations(ContainerBuilder $container): void
    {
        foreach ($this->getInterfaceDefaultServiceMap() as $interface => $defaultServiceIds) {
            $filtered = array_filter(
                $defaultServiceIds,
                static fn (string $id): bool => $container->hasDefinition($id)
            );
            $defaultServiceIds = array_values($filtered);
            $hasAlias = $container->hasAlias($interface);

            if ($defaultServiceIds === [] || !$hasAlias) {
                continue;
            }

            $currentAlias = (string) $container->getAlias($interface);

            if (in_array($currentAlias, $defaultServiceIds, true)) {
                $mapped = array_map(
                    fn (string $id): ?string => $this->resolveDefinitionClass($container, $id),
                    $defaultServiceIds
                );
                $filtered = array_filter($mapped);
                $defaultClasses = array_values($filtered);

                $serviceIds = $this->findCustomImplementations(
                    container: $container,
                    interface: $interface,
                    defaultServiceIds: $defaultServiceIds,
                    defaultClasses: $defaultClasses,
                );

                if ($serviceIds === []) {
                    continue;
                }

                if (count($serviceIds) > 1) {
                    $message = sprintf(
                        'Multiple services implement "%s" (%s). Please configure explicit alias for the interface.',
                        $interface,
                        implode(', ', $serviceIds)
                    );

                    throw new LogicException($message);
                }

                $container->setAlias($interface, $serviceIds[0])->setPublic(false);
            }

            // services referencing a default directly (predis) must use the custom implementation too
            $this->replaceDefaultMetricsReferences($container, $interface, $defaultServiceIds);
        }
    }

    /**
     * @param list<string> $defaultServiceIds
     */
    private function replaceDefaultMetricsReferences(
        ContainerBuilder $container,
        string $interface,
        array $defaultServiceIds,
    ): void {
        foreach (OpenTelemetryExtension::getInstrumentationMetricsConfigurations() as $metricsConfiguration) {
            if ($metricsConfiguration['metricsInterface'] !== $interface) {
                continue;
            }

            $serviceId = $metricsConfiguration['serviceId'];
            $hasDefinition = $container->hasDefinition($serviceId);
            if (!$hasDefinition) {
                continue;
            }

            $definition = $container->getDefinition($serviceId);
            $arguments = $definition->getArguments();
            $argumentName = $metricsConfiguration['argumentName'];
            $argument = $arguments[$argumentName] ?? null;

            if ($argument instanceof Reference && in_array((string) $argument, $defaultServiceIds, true)) {
                $definition->setArgument($argumentName, new Reference($interface));
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function getInterfaceDefaultServiceMap(): array
    {
        $map = [];

        foreach (OpenTelemetryExtension::getInstrumentationMetricsConfigurations() as $metricsConfiguration) {
            $metricsInterface = $metricsConfiguration['metricsInterface'];
            $map[$metricsInterface][] = OpenTelemetryExtension::defaultMetricsServiceId(
                $metricsConfiguration['instrumentationKey']
            );
        }

        return array_map(static function (array $ids): array {
            $uniqueIds = array_unique($ids);

            return array_values($uniqueIds);
        }, $map);
    }

    /**
     * @param list<string> $defaultServiceIds
     * @param list<string> $defaultClasses
     * @return array<int, string>
     */
    private function findCustomImplementations(
        ContainerBuilder $container,
        string $interface,
        array $defaultServiceIds,
        array $defaultClasses,
    ): array {
        $serviceIds = [];

        foreach ($container->getDefinitions() as $serviceId => $definition) {
            if (in_array($serviceId, $defaultServiceIds, true) || $definition->isAbstract()) {
                continue;
            }

            $class = $definition->getClass();

            if (!is_string($class) || $class === '') {
                continue;
            }

            $resolvedClass = $container->getParameterBag()->resolveValue($class);

            if (!is_string($resolvedClass) || $resolvedClass === '' || !class_exists($resolvedClass)) {
                continue;
            }

            if (in_array($resolvedClass, $defaultClasses, true)) {
                continue;
            }

            if (is_a($resolvedClass, $interface, true)) {
                $serviceIds[] = $serviceId;
            }
        }

        return $serviceIds;
    }

    /**
     * Resolves the concrete class name for a container service definition.
     *
     * A definition may not have an explicit class when it is created via a factory method
     * (e.g. TracerProviderInterface::class is produced by DefaultTracerProviderFactory::create()).
     * In that case we use Reflection to inspect the factory method's return type declaration
     * and derive the actual class from it — allowing the Redis/Predis decorator logic
     * to correctly identify factory-produced services.
     */
    private function resolveDefinitionClass(ContainerBuilder $container, string $serviceId): ?string
    {
        $hasDefinition = $container->hasDefinition($serviceId);
        if (!$hasDefinition) {
            return null;
        }

        $definition = $container->getDefinition($serviceId);
        $class = $definition->getClass();

        if ($class !== null) {
            $class = $container->getParameterBag()->resolveValue($class);
        }

        // If no explicit class is set on the definition, attempt to derive it
        // from the return type of the factory method via Reflection.
        if ($class === null || $class === '') {
            $factory = $definition->getFactory();
            if (is_array($factory) && isset($factory[0])) {
                $factoryClass = null;

                if ($factory[0] instanceof Reference) {
                    // Factory is another container service — resolve it recursively.
                    $factoryClass = $this->resolveDefinitionClass($container, (string) $factory[0]);
                } elseif (is_string($factory[0])) {
                    $factoryClass = $container->getParameterBag()->resolveValue($factory[0]);
                }

                if (is_string($factoryClass) && class_exists($factoryClass)) {
                    $method = $factory[1];

                    try {
                        $reflectionMethod = new ReflectionMethod($factoryClass, $method);
                        $returnType = $reflectionMethod->getReturnType();
                        if ($returnType instanceof ReflectionNamedType) {
                            $class = $returnType->getName();
                        }
                    } catch (ReflectionException) {
                        // ignore
                    }
                }
            }
        }

        if (!is_string($class) || $class === '' || !class_exists($class)) {
            return null;
        }

        return $class;
    }
}
