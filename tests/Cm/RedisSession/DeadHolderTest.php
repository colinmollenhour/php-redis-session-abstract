<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A waiter that finds the lock holder dead must not displace a holder that took the lock in the meantime.
 */
class DeadHolderTest extends TestCase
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
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'dead-holder-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
    }

    public function testTakesTheLockOfADeadHolder()
    {
        $this->lockByDeadProcess();
        $waiter = $this->waiter();

        $this->assertSame('stored', $waiter->read($this->sessionId));

        $this->assertSame($this->owner($waiter), $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
        $this->assertTrue($waiter->write($this->sessionId, 'fresh'));
        $this->assertSame('fresh', $this->redis->hGet($this->key, 'data'));
        $waiter->close();
    }

    public function testDoesNotDisplaceAHolderThatTookTheLockAfterTheCheck()
    {
        $this->config->method('getBreakAfter')->willReturn(10);
        $this->config->method('getFailAfter')->willReturn(0.5); // Give up one try after the dead holder check
        $this->lockByDeadProcess();
        $waiter = $this->waiter();
        // Another waiter takes over the lock of the dead process while this one is checking for it
        $waiter->afterCheck = function () {
            $this->redis->hMSet($this->key, array('pid' => 'another-host|123', 'lock' => 1));
        };

        $waiter->read($this->sessionId);

        $this->assertSame('another-host|123', $this->redis->hGet($this->key, 'pid'));
        $this->assertGreaterThanOrEqual(1, (int) $this->redis->hGet($this->key, 'lock'));
        $this->assertTrue($waiter->write($this->sessionId, 'must not be written'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
        $waiter->close();
    }

    private function lockByDeadProcess()
    {
        $this->redis->hMSet($this->key, array(
            'data' => 'stored',
            'writes' => 7,
            'pid' => gethostname().'|0|dead',
            'lock' => 1,
        ));
    }

    private function waiter()
    {
        return new class($this->config, $this->logger) extends Handler {
            public $afterCheck;

            protected function _pidExists($pid)
            {
                if (strpos($pid, '|0|dead') === false) {
                    return true;
                }
                if ($this->afterCheck) {
                    call_user_func($this->afterCheck);
                }
                return false;
            }
        };
    }

    private function owner(Handler $handler)
    {
        return (new \ReflectionMethod($handler, '_getPid'))->invoke($handler);
    }
}
