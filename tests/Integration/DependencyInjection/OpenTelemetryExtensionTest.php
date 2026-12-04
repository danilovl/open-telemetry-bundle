<?php declare(strict_types=1);

namespace Danilovl\OpenTelemetryBundle\Tests\Integration\DependencyInjection;

use Danilovl\OpenTelemetryBundle\DependencyInjection\{
    Configuration,
    OpenTelemetryExtension
};
use Danilovl\OpenTelemetryBundle\Instrumentation\Doctrine\SpanNameHandler\DefaultDoctrineSpanNameHandler;
use Danilovl\OpenTelemetryBundle\Instrumentation\Doctrine\TraceIgnore\DefaultDoctrineTraceIgnore;
use Danilovl\OpenTelemetryBundle\Instrumentation\Redis\PredisHookInstrumentation;
use Danilovl\OpenTelemetryBundle\Tests\Mock\DependencyInjection\TestableOpenTelemetryExtension;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\Console\ConsoleTracingSubscriber;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\EventDispatcher\SpanNameHandler\DefaultEventSpanNameHandler;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\EventDispatcher\TraceIgnore\DefaultEventTraceIgnore;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\HttpKernel\HttpRequestTracingSubscriber;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\HttpKernel\TraceIgnore\DefaultHttpRequestTraceIgnore;
use Danilovl\OpenTelemetryBundle\Instrumentation\Symfony\Messenger\LongRunningCommand\DefaultLongRunningCommand;
use Danilovl\OpenTelemetryBundle\OpenTelemetry\Attribute\InstrumentationTags;
use Generator;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class OpenTelemetryExtensionTest extends TestCase
{
    private OpenTelemetryExtension $extension;

    protected function setUp(): void
    {
        $extension = new TestableOpenTelemetryExtension;
        $extension->hookApiOverride = true;
        $this->extension = $extension;
    }

    public function testAlias(): void
    {
        $this->assertSame(Configuration::ALIAS, $this->extension->getAlias());
    }

    public function testCachedInstrumentationDefinition(): void
    {
        $container = $this->buildContainer($this->allDisabledConfig());

        $this->assertTrue($container->hasDefinition('danilovl.open_telemetry.cached_instrumentation'));
    }

    public function testCachedInstrumentationAlias(): void
    {
        $container = $this->buildContainer($this->allDisabledConfig());

        $this->assertTrue($container->hasAlias(CachedInstrumentation::class));
    }

    public function testLoadRegistersResourceInfoDefinition(): void
    {
        $container = $this->buildContainer($this->allDisabledConfig());

        $this->assertTrue($container->hasDefinition('danilovl.open_telemetry.resource_info'));
    }

    #[DataProvider('provideExpectedCoreDefinitionsExistCases')]
    public function testExpectedCoreDefinitionsExist(string $id): void
    {
        $container = $this->buildContainer($this->allDisabledConfig());

        $this->assertTrue($container->hasDefinition($id));
    }

    public function testHttpTraceIgnoreOnByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'http_server' => ['default_trace_ignore_enabled' => true],
            ],
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultHttpRequestTraceIgnore::class));
    }

    public function testHttpTraceIgnoreOff(): void
    {
        $config = [
            'instrumentation' => [
                'http_server' => ['default_trace_ignore_enabled' => false],
            ],
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(DefaultHttpRequestTraceIgnore::class));
    }

    public function testHttpSubscriberOffWithoutTracing(): void
    {
        $config = [
            'instrumentation' => [
                'http_server' => [
                    'enabled' => false,
                    'tracing' => ['enabled' => false],
                    'metering' => ['enabled' => false],
                    'default_trace_ignore_enabled' => false
                ],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(HttpRequestTracingSubscriber::class));
    }

    public function testDoctrineSpanNameHandlerOnByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'doctrine' => ['default_span_name_handler_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultDoctrineSpanNameHandler::class));
    }

    public function testDoctrineSpanNameHandlerOff(): void
    {
        $config = [
            'instrumentation' => [
                'doctrine' => ['default_span_name_handler_enabled' => false],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(DefaultDoctrineSpanNameHandler::class));
    }

    public function testDoctrineTraceIgnoreOnByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'doctrine' => ['default_trace_ignore_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultDoctrineTraceIgnore::class));
    }

    public function testDoctrineTraceIgnoreOff(): void
    {
        $config = [
            'instrumentation' => [
                'doctrine' => ['default_trace_ignore_enabled' => false],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(DefaultDoctrineTraceIgnore::class));
    }

    public function testEventsSpanNameHandlerOnByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'events' => ['default_span_name_handler_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultEventSpanNameHandler::class));
    }

    public function testEventsSpanNameHandlerOff(): void
    {
        $config = [
            'instrumentation' => [
                'events' => ['default_span_name_handler_enabled' => false],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(DefaultEventSpanNameHandler::class));
    }

    public function testEventsTraceIgnoreRegisteredByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'events' => ['default_trace_ignore_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultEventTraceIgnore::class));
    }

    public function testEventsTraceIgnoreRemovedWhenDisabled(): void
    {
        $config = [
            'instrumentation' => [
                'events' => ['default_trace_ignore_enabled' => false],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(DefaultEventTraceIgnore::class));
    }

    public function testConsoleSubscriberRemovedWhenDisabled(): void
    {
        $config = [
            'instrumentation' => [
                'console' => [
                    'enabled' => false,
                    'tracing' => ['enabled' => false],
                    'metering' => ['enabled' => false]
                ],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(ConsoleTracingSubscriber::class));
    }

    public function testLongRunningCommandOnByDefault(): void
    {
        $config = [
            'instrumentation' => [
                'messenger' => ['long_running_command_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(DefaultLongRunningCommand::class));
        $hasTag = $container->getDefinition(DefaultLongRunningCommand::class)->hasTag(InstrumentationTags::MESSENGER_LONG_RUNNING_COMMAND);
        $this->assertTrue($hasTag);
        $this->assertCount(1, $container->findTaggedServiceIds(InstrumentationTags::MESSENGER_LONG_RUNNING_COMMAND));
    }

    public function testLongRunningCommandOff(): void
    {
        $config = [
            'instrumentation' => [
                'messenger' => [
                    'long_running_command_enabled' => false,
                    'enabled' => false,
                    'tracing' => ['enabled' => false],
                    'metering' => ['enabled' => false]
                ],
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse(
            $container->hasDefinition(DefaultLongRunningCommand::class)
            && !$container->getDefinition(DefaultLongRunningCommand::class)->hasTag('container.excluded')
        );
    }

    public function testDefaultLongRunningCommandClass(): void
    {
        $config = [
            'instrumentation' => [
                'messenger' => ['long_running_command_enabled' => true],
            ]
        ];
        $container = $this->buildContainer($config);

        $definition = $container->getDefinition(DefaultLongRunningCommand::class);

        $this->assertSame(DefaultLongRunningCommand::class, $definition->getClass() ?? DefaultLongRunningCommand::class);
        $this->assertFalse($definition->hasTag('container.excluded'));
    }

    public function testRedisInstrumentationOn(): void
    {
        $config = [
            'instrumentation' => [
                'predis' => [
                    'enabled' => true
                ]
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertTrue($container->hasDefinition(PredisHookInstrumentation::class));
    }

    public function testRedisInstrumentationOff(): void
    {
        $config = [
            'instrumentation' => [
                'predis' => [
                    'enabled' => false,
                    'tracing' => ['enabled' => false],
                    'metering' => ['enabled' => false]
                ]
            ]
        ];
        $container = $this->buildContainer($config);

        $this->assertFalse($container->hasDefinition(PredisHookInstrumentation::class));
    }

    public static function provideExpectedCoreDefinitionsExistCases(): Generator
    {
        yield 'cached instrumentation' => ['danilovl.open_telemetry.cached_instrumentation'];
        yield 'resource info' => ['danilovl.open_telemetry.resource_info'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildContainer(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder;
        $this->extension->load([$config], $container);

        return $container;
    }

    /**
     * @return array<string, mixed>
     */
    private function allDisabledConfig(): array
    {
        $off = [
            'enabled' => false,
            'tracing' => ['enabled' => false],
            'metering' => ['enabled' => false]
        ];

        return [
            'instrumentation' => [
                'http_server' => $off + ['default_trace_ignore_enabled' => false],
                'messenger' => $off + ['long_running_command_enabled' => false],
                'console' => $off,
                'traceable' => $off,
                'twig' => $off,
                'cache' => $off,
                'doctrine' => $off + ['default_trace_ignore_enabled' => false, 'default_span_name_handler_enabled' => false],
                'redis' => $off,
                'predis' => $off,
                'mailer' => $off,
                'events' => $off + ['default_trace_ignore_enabled' => false, 'default_span_name_handler_enabled' => false],
                'async' => $off,
                'http_client' => $off
            ],
        ];
    }
}
