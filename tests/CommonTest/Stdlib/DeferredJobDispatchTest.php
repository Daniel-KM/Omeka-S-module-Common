<?php declare(strict_types=1);

namespace CommonTest\Stdlib;

use Common\Stdlib\DeferredJobDispatch;
use Laminas\Log\Logger;
use Laminas\Log\Writer\Mock;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Job\Dispatcher;
use PHPUnit\Framework\TestCase;

/**
 * The errors of the deferred jobs are logged, not swallowed.
 */
class DeferredJobDispatchTest extends TestCase
{
    public function testErrorOfADispatchIsLogged(): void
    {
        $writer = new Mock();
        $logger = new Logger();
        $logger->addWriter($writer);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('No php-cli'));

        $services = new ServiceManager();
        $services->setService(Dispatcher::class, $dispatcher);
        $services->setService('Omeka\Logger', $logger);

        $deferred = new DeferredJobDispatch($services);
        $deferred->defer(\Omeka\Job\IndexFulltextSearch::class, 'test', ['ids' => 1]);
        $deferred->dispatchAll();

        $this->assertCount(1, $writer->events);
        $this->assertSame(Logger::ERR, $writer->events[0]['priority']);
        $this->assertSame('No php-cli', $writer->events[0]['extra']['message']);
        $this->assertSame(\Omeka\Job\IndexFulltextSearch::class, $writer->events[0]['extra']['class']);
    }

    public function testMissingDispatcherIsLogged(): void
    {
        $writer = new Mock();
        $logger = new Logger();
        $logger->addWriter($writer);

        $services = new ServiceManager();
        $services->setService('Omeka\Logger', $logger);

        $deferred = new DeferredJobDispatch($services);
        $deferred->defer(\Omeka\Job\IndexFulltextSearch::class, 'test', ['ids' => 1]);
        $deferred->dispatchAll();

        $this->assertCount(1, $writer->events);
        $this->assertSame(Logger::ERR, $writer->events[0]['priority']);
    }
}
