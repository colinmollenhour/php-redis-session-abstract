<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A waiter that takes over a lock must not displace a holder that took it after the waiter decided to break it.
 */
class BreakLockTest extends TestCase
{
    private $config;
    private $logger;
    private $redis;
    private $sessionId;
    private $key;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ConfigInterface::class);
        $this->config->method('getDatabase')->willReturn(15);
        $this->config->method('getBreakAfter')->willReturn(1.0);
        // Allow one takeover attempt, but time out before a successor's own break deadline.
        $this->config->method('getFailAfter')->willReturn(0.5);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'break-lock-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
        $this->redis->hMSet($this->key, array('data' => 'stored', 'writes' => 7));
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
    }

    private function breakLock(Handler $handler, $observedPid)
    {
        // read() selects the database before it can reach this point
        $connection = new \ReflectionProperty(Handler::class, '_redis');
        $connection->setAccessible(true);
        $connection->getValue($handler)->select(15);
        $method = new \ReflectionMethod(Handler::class, '_breakLock');
        $method->setAccessible(true);
        return $method->invoke($handler, $this->key, $observedPid);
    }

    private function owner(Handler $handler)
    {
        return (new \ReflectionMethod($handler, '_getPid'))->invoke($handler);
    }

    public function testBreaksALockStillHeldByTheObservedHolder()
    {
        $this->redis->hMSet($this->key, array('pid' => 'holder|1', 'lock' => 3));
        $handler = new Handler($this->config, $this->logger);

        $this->assertTrue($this->breakLock($handler, 'holder|1'));

        $this->assertSame($this->owner($handler), $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
    }

    public function testDoesNotBreakALockAnotherRequestAcquiredSinceTheObservation()
    {
        $this->redis->hMSet($this->key, array('pid' => 'newer-holder|2', 'lock' => 2));
        $handler = new Handler($this->config, $this->logger);

        $this->assertFalse($this->breakLock($handler, 'holder|1'));

        $this->assertSame('newer-holder|2', $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('2', $this->redis->hGet($this->key, 'lock'));
    }

    public function testDoesNotBreakALockThatWasReleasedSinceTheObservation()
    {
        $this->redis->hMSet($this->key, array('pid' => 'holder|1', 'lock' => 0));
        $handler = new Handler($this->config, $this->logger);

        $this->assertFalse($this->breakLock($handler, 'holder|1'));

        $this->assertSame('holder|1', $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));
    }

    public function testDoesNotBreakAFreshLockWhoseHolderHasNotPublishedItsPidYet()
    {
        // The holder took the lock (counter 1) after the observed holder released it, but its pid is not stored yet
        $this->redis->hMSet($this->key, array('pid' => 'holder|1', 'lock' => 1));
        $handler = new Handler($this->config, $this->logger);

        $this->assertFalse($this->breakLock($handler, 'holder|1'));

        $this->assertSame('holder|1', $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
    }

    public function testBreaksALockWithoutARecordedHolder()
    {
        $this->redis->hMSet($this->key, array('lock' => 2));
        $handler = new Handler($this->config, $this->logger);

        $this->assertTrue($this->breakLock($handler, false));

        $this->assertSame($this->owner($handler), $this->redis->hGet($this->key, 'pid'));
    }

    public function testWaiterBreaksAStalledHolderAndTheStalledWriterIsRejected()
    {
        $stalled = new Handler($this->config, $this->logger);
        $this->assertSame('stored', $stalled->read($this->sessionId));
        $waiter = new Handler($this->config, $this->logger);

        $this->assertSame('stored', $waiter->read($this->sessionId));

        $this->assertSame($this->owner($waiter), $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $this->assertTrue($stalled->write($this->sessionId, 'stale'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
        $this->assertTrue($waiter->write($this->sessionId, 'fresh'));
        $this->assertSame('fresh', $this->redis->hGet($this->key, 'data'));
    }

    public function testWaiterDoesNotOverwriteAnOwnerPublishedAfterItDecidedToBreak()
    {
        $stalled = new Handler($this->config, $this->logger);
        $stalled->read($this->sessionId);
        $redis = $this->redis;
        $waiter = new class($this->config, $this->logger) extends Handler {
            public $afterDecision;

            protected function _breakLock($sessionId, $observedPid)
            {
                if ($this->afterDecision) {
                    call_user_func($this->afterDecision);
                    $this->afterDecision = null;
                }
                return parent::_breakLock($sessionId, $observedPid);
            }
        };
        // The stalled holder finishes and another request takes and publishes the lock before the waiter acts
        $waiter->afterDecision = function () use ($redis) {
            $redis->hMSet($this->key, array('lock' => 1, 'pid' => 'newer-holder|2'));
        };

        $waiter->read($this->sessionId);

        $this->assertSame('newer-holder|2', $this->redis->hGet($this->key, 'pid'));
        $this->assertTrue($waiter->write($this->sessionId, 'must not be written'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
    }

    public function testScriptingFallbackPublishesTheNewOwner()
    {
        $handler = new Handler($this->config, $this->logger);
        $this->useFailingEval($handler, new \CredisException('NOPERM this user has no permissions to run the eval command'));
        $this->logger->expects($this->once())->method('log')->with(
            $this->stringContains('Unable to break lock atomically'),
            LoggerInterface::WARNING
        );
        $this->redis->hMSet($this->key, array('pid' => 'holder|1', 'lock' => 3));

        $this->assertTrue($this->callBreakLock($handler, 'holder|1'));

        $this->assertSame($this->owner($handler), $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
    }

    /**
     * @dataProvider transientErrors
     */
    public function testDoesNotTakeTheLockWhenTheOutcomeOfTheScriptIsUnknown($error)
    {
        $handler = new Handler($this->config, $this->logger);
        $this->useFailingEval($handler, $error);
        $this->redis->hMSet($this->key, array('pid' => 'newer-holder|2', 'lock' => 3));

        $this->assertFalse($this->callBreakLock($handler, 'holder|1'));

        $this->assertSame('newer-holder|2', $this->redis->hGet($this->key, 'pid'));
    }

    public static function transientErrors()
    {
        return array(
            'timeout' => array(new \CredisException('read error on connection', \CredisException::CODE_TIMED_OUT)),
            'disconnected' => array(new \CredisException('Connection lost', \CredisException::CODE_DISCONNECTED)),
            'busy' => array(new \CredisException('BUSY Redis is busy running a script')),
        );
    }

    public function testWaiterRestartsItsWaitWhenTheLockWasReleasedAndTakenAgain()
    {
        $stalled = new Handler($this->config, $this->logger);
        $stalled->read($this->sessionId);
        $redis = $this->redis;
        $waiter = $this->waiterWithHook(function () use ($redis) {
            // The holder released and a new request took the lock but has not stored its pid yet
            $redis->hSet($this->key, 'lock', 1);
        });

        $waiter->read($this->sessionId);

        $this->assertNotSame($this->owner($waiter), $this->redis->hGet($this->key, 'pid'));
        $this->assertTrue($waiter->write($this->sessionId, 'must not be written'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
    }

    public function testTakeoverIsNotPublishedAgainAfterTheScriptPublishedIt()
    {
        $stalled = new Handler($this->config, $this->logger);
        $stalled->read($this->sessionId);
        $waiter = new Handler($this->config, $this->logger);
        $redis = $this->redis;
        $key = $this->key;
        $after = new class($this->config, $this->logger) extends Handler {
            public $afterTakeover;

            protected function _breakLock($sessionId, $observedPid)
            {
                $taken = parent::_breakLock($sessionId, $observedPid);
                if ($taken && $this->afterTakeover) {
                    call_user_func($this->afterTakeover);
                }
                return $taken;
            }
        };
        // Right after our takeover another waiter breaks us in turn
        $after->afterTakeover = function () use ($redis, $key) {
            $redis->hMSet($key, array('pid' => 'successor|3', 'lock' => 1));
        };

        $after->read($this->sessionId);

        $this->assertSame('successor|3', $this->redis->hGet($this->key, 'pid'));
        $this->assertTrue($after->write($this->sessionId, 'must not be written'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
    }

    private function waiterWithHook(callable $hook)
    {
        $waiter = new class($this->config, $this->logger) extends Handler {
            public $afterDecision;

            protected function _breakLock($sessionId, $observedPid)
            {
                if ($this->afterDecision) {
                    call_user_func($this->afterDecision);
                    $this->afterDecision = null;
                }
                return parent::_breakLock($sessionId, $observedPid);
            }
        };
        $waiter->afterDecision = $hook;
        return $waiter;
    }

    private function useFailingEval(Handler $handler, \Exception $error)
    {
        $redis = $this->getMockBuilder(\Credis_Client::class)
            ->disableOriginalConstructor()
            ->addMethods(array('eval', 'hMSet'))
            ->getMock();
        $redis->method('eval')->willThrowException($error);
        $redis->method('hMSet')->willReturnCallback(function ($key, $fields) {
            $this->redis->hMSet($key, $fields);
            return true;
        });
        $connection = new \ReflectionProperty(Handler::class, '_redis');
        $connection->setAccessible(true);
        $connection->setValue($handler, $redis);
    }

    private function callBreakLock(Handler $handler, $observedPid)
    {
        $method = new \ReflectionMethod(Handler::class, '_breakLock');
        $method->setAccessible(true);
        return $method->invoke($handler, $this->key, $observedPid);
    }
}
