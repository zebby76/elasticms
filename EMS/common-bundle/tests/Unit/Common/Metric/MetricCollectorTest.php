<?php

declare(strict_types=1);

namespace EMS\CommonBundle\Tests\Unit\Common\Metric;

use EMS\CommonBundle\Command\MetricCollectCommand;
use EMS\CommonBundle\Common\Cache\Cache;
use EMS\CommonBundle\Common\Metric\MetricCollector;
use EMS\CommonBundle\Common\Metric\MetricCollectorInterface;
use PHPUnit\Framework\TestCase;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Two versions of an application on one storage and one cache, as two pods on the same Redis are
 * during a rolling update.
 */
final class MetricCollectorTest extends TestCase
{
    private Cache $cache;
    private InMemory $storage;

    #[\Override]
    protected function setUp(): void
    {
        $pool = new ArrayAdapter();
        $this->storage = new InMemory();
        $this->cache = $this->createStub(Cache::class);
        $this->cache->method('getItem')->willReturnCallback($pool->getItem(...));
        $this->cache->method('save')->willReturnCallback(static function (CacheItemInterface $item) use ($pool): void {
            $pool->save($item);
        });
    }

    public function testClearCommandKeepsThePreviousVersionOut(): void
    {
        $previous = $this->createCollector('1.0.0');
        $current = $this->createCollector('2.0.0');

        $previous->collectWithValidity();
        $this->assertSame(['1.0.0'], $this->getVersions());

        $this->runCommand($current, ['--clear' => true]);
        $previous->collectWithValidity();

        $this->assertSame(['2.0.0'], $this->getVersions());
    }

    public function testThePreviousVersionCannotWriteDuringARefresh(): void
    {
        $previous = $this->createCollector('1.0.0');
        $current = $this->createCollector('2.0.0', static fn () => $previous->collectWithValidity());

        $current->refresh();

        $this->assertSame(['2.0.0'], $this->getVersions());
    }

    public function testAFailedRefreshIsCollectedAgain(): void
    {
        $failing = $this->createCollector('2.0.0', static fn () => throw new \RuntimeException('database not ready'));

        try {
            $failing->refresh();
            $this->fail('The error has to reach the command');
        } catch (\RuntimeException $e) {
            $this->assertSame('database not ready', $e->getMessage());
        }

        $current = $this->createCollector('2.0.0');
        $current->collectWithValidity();

        $this->assertSame(['2.0.0'], $this->getVersions());
    }

    public function testCommandWithoutClearKeepsTheOtherValues(): void
    {
        $this->createCollector('1.0.0')->collect();
        $current = $this->createCollector('2.0.0');

        $this->runCommand($current);

        $this->assertSame(['1.0.0', '2.0.0'], $this->getVersions());
    }

    private function createCollector(string $version, ?\Closure $onCollect = null): MetricCollector
    {
        $info = new readonly class($version, $onCollect) implements MetricCollectorInterface {
            public function __construct(private string $version, private ?\Closure $onCollect)
            {
            }

            #[\Override]
            public function getName(): string
            {
                return 'info';
            }

            #[\Override]
            public function validUntil(): int
            {
                return \time() + 3600;
            }

            #[\Override]
            public function collect(CollectorRegistry $collectorRegistry): void
            {
                if (null !== $this->onCollect) {
                    ($this->onCollect)();
                }

                $collectorRegistry->getOrRegisterGauge('test', 'info', 'Info', ['version'])->set(1, [$this->version]);
            }
        };

        $collector = new MetricCollector($this->cache, [$info]);
        new \ReflectionProperty(MetricCollector::class, 'storageAdapter')->setValue($collector, $this->storage);

        return $collector;
    }

    /**
     * @param array<string, bool> $options
     */
    private function runCommand(MetricCollector $collector, array $options = []): void
    {
        $command = new MetricCollectCommand($collector);
        $command->setApplication(new Application());

        $this->assertSame(Command::SUCCESS, new CommandTester($command)->execute($options));
    }

    /**
     * @return string[]
     */
    private function getVersions(): array
    {
        $registry = new CollectorRegistry($this->storage, false);
        $versions = [];

        foreach ($registry->getMetricFamilySamples() as $family) {
            // The library adds a php_info of its own.
            foreach ('test_info' === $family->getName() ? $family->getSamples() : [] as $sample) {
                $versions[] = $sample->getLabelValues()[0];
            }
        }
        \sort($versions);

        return $versions;
    }
}
