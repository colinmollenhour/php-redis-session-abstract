<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Two handlers in one process stand for two requests served by threads or coroutines of the same process.
 */
class LockOwnerTest extends TestCase
{
    private $first;
    private $second;
    private $redis;
    private $sessionId;
    private $key;

    protected function setUp(): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getDatabase')->willReturn(15);
        $logger = $this->createMock(LoggerInterface::class);
        $this->first = new Handler($config, $logger);
        $this->second = new Handler($config, $logger);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'lock-owner-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
        $this->redis->hMSet($this->key, array('data' => 'stored', 'writes' => 1));
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
        $this->first->close();
        $this->second->close();
    }

    public function testHandlerDoesNotWriteAfterAnotherHandlerInTheSameProcessTookTheLock()
    {
        $this->assertSame('stored', $this->first->read($this->sessionId));
        $this->takeOverWithSecondHandler();

        $this->assertTrue($this->first->write($this->sessionId, 'from first'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));

        $this->assertTrue($this->second->write($this->sessionId, 'from second'));
        $this->assertSame('from second', $this->redis->hGet($this->key, 'data'));
    }

    public function testHandlerDoesNotReleaseTheLockOfAnotherHandlerInTheSameProcess()
    {
        $this->assertSame('stored', $this->first->read($this->sessionId));
        $this->takeOverWithSecondHandler();

        $this->assertFalse($this->first->releaseLock($this->sessionId));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $this->assertTrue($this->second->releaseLock($this->sessionId));
    }

    public function testOwnerNamesTheHostAndProcessForDeadHolderDetection()
    {
        $this->first->read($this->sessionId);
        $this->assertStringStartsWith(gethostname().'|'.getmypid().'|', $this->redis->hGet($this->key, 'pid'));
    }

    /** The lock is free again, as after its holder was found dead or the wait for it ran out. */
    private function takeOverWithSecondHandler()
    {
        $this->redis->hSet($this->key, 'lock', 0);
        $this->assertSame('stored', $this->second->read($this->sessionId));
    }
}
