<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

class ConcurrencyRedisErrorTest extends TestCase
{
    public function testRedisErrorWhileRejectingAWaiterDoesNotReplaceTheConcurrencyException()
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getMaxConcurrency')->willReturn(1);
        $logger = $this->createMock(LoggerInterface::class);
        $handler = new Handler($config, $logger);
        $redis = $this->getMockBuilder(\Credis_Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('select'))
            ->addMethods(array('hIncrBy', 'hGet', 'blPop'))
            ->getMock();
        $redis->method('hGet')->willReturn('1');
        $locks = 1;
        $redis->method('hIncrBy')->willReturnCallback(function ($key, $field, $by) use (&$locks) {
            if ($field === 'lock') {
                return ++$locks;
            }
            if ($by < 0) {
                throw new \CredisException('Connection lost');
            }
            return 1;
        });
        $property = new \ReflectionProperty(Handler::class, '_redis');
        $property->setAccessible(true);
        $property->setValue($handler, $redis);

        $this->expectException(ConcurrentConnectionsExceededException::class);
        $handler->read('concurrency-redis-error');
    }
}
