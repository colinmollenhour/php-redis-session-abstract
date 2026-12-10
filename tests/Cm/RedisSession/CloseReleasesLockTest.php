<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * close() must release the lock of a session that was read but never written (read_and_close, session_abort()).
 */
class CloseReleasesLockTest extends TestCase
{
    private const TTL = 120000;

    private $config;
    private $logger;
    private $handler;
    private $redis;
    private $sessionId;
    private $key;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ConfigInterface::class);
        $this->config->method('getDatabase')->willReturn(15);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->handler = new Handler($this->config, $this->logger);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'close-release-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
        $this->redis->hMSet($this->key, array('data' => 'stored', 'writes' => 7));
        $this->redis->pExpire($this->key, self::TTL);
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
    }

    public function testCloseWithoutWriteReleasesTheLockAndKeepsTheSession()
    {
        $this->assertSame('stored', $this->handler->read($this->sessionId));
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));

        $this->assertTrue($this->handler->close());

        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));
        $this->assertNotFalse($this->redis->hGet($this->key, 'pid'));
        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
        $this->assertSame('7', $this->redis->hGet($this->key, 'writes'));
        $ttl = $this->redis->pTtl($this->key);
        $this->assertLessThanOrEqual(self::TTL, $ttl);
        $this->assertGreaterThan(self::TTL - 1000, $ttl);
    }

    public function testNextHandlerTakesTheLockImmediatelyAfterReadAndClose()
    {
        $this->handler->read($this->sessionId);
        $this->handler->close();

        $second = new Handler($this->config, $this->logger);
        $start = microtime(true);
        $this->assertSame('stored', $second->read($this->sessionId));
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $second->close();
    }

    public function testCloseAfterWriteDoesNotTouchTheNewLockState()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->write($this->sessionId, 'updated'));
        $this->redis->hSet($this->key, 'lock', 1);
        $before = $this->redis->hGetAll($this->key);

        $this->assertTrue($this->handler->close());

        $this->assertEquals($before, $this->redis->hGetAll($this->key));
    }

    public function testCloseAfterExplicitReleaseDoesNotReleaseAgain()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->releaseLock($this->sessionId));
        $this->redis->hMSet($this->key, array('pid' => 'another-host|123', 'lock' => 1));
        $before = $this->redis->hGetAll($this->key);

        $this->assertTrue($this->handler->close());

        $this->assertEquals($before, $this->redis->hGetAll($this->key));
    }

    public function testCloseDoesNotReleaseALockAnotherOwnerTook()
    {
        $this->handler->read($this->sessionId);
        $this->redis->hSet($this->key, 'pid', 'another-host|123');
        $before = $this->redis->hGetAll($this->key);

        $this->assertTrue($this->handler->close());

        $this->assertEquals($before, $this->redis->hGetAll($this->key));
    }

    public function testCloseWithoutReadingDoesNothing()
    {
        $before = $this->redis->hGetAll($this->key);

        $this->assertTrue($this->handler->close());

        $this->assertEquals($before, $this->redis->hGetAll($this->key));
    }

    public function testCloseDoesNotTouchASessionWhenNoLockWasAcquired()
    {
        $this->redis->hMSet($this->key, array('pid' => 'another-host|123', 'lock' => 1));
        $this->config->method('getDisableLocking')->willReturn(true);
        $handler = new Handler($this->config, $this->logger);
        $handler->read($this->sessionId);
        $before = $this->redis->hGetAll($this->key);

        $this->assertTrue($handler->close());

        $this->assertEquals($before, $this->redis->hGetAll($this->key));
    }

    public function testCloseTwiceIsHarmless()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->close());
        $this->assertTrue($this->handler->close());
        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));
    }

    public function testBrokenOwnerCannotWriteAfterItsSuccessorReadAndCloses()
    {
        $this->assertSame('stored', $this->handler->read($this->sessionId));
        // The lock is broken: another handler takes it, reads without writing and closes
        $this->redis->hSet($this->key, 'lock', 0);
        $successor = new Handler($this->config, $this->logger);
        $this->assertSame('stored', $successor->read($this->sessionId));
        $successor->close();
        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));

        $this->assertTrue($this->handler->write($this->sessionId, 'stale'));

        $this->assertSame('stored', $this->redis->hGet($this->key, 'data'));
        $this->assertSame('7', $this->redis->hGet($this->key, 'writes'));
    }

    public function testReusedHandlerDoesNotReleaseALockItDidNotTakeInTheCurrentRead()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->write($this->sessionId, 'first request'));
        $this->handler->close();

        $otherId = 'close-release-other-'.bin2hex(random_bytes(8));
        $otherKey = Handler::SESSION_PREFIX.$otherId;
        $this->redis->hMSet($otherKey, array('data' => 'other', 'pid' => 'another-host|123', 'lock' => 1));
        try {
            $this->handler->setReadOnly(true);
            $this->handler->read($otherId);
            $before = $this->redis->hGetAll($otherKey);

            $this->assertTrue($this->handler->close());

            $this->assertEquals($before, $this->redis->hGetAll($otherKey));
            $this->assertSame('another-host|123', $this->redis->hGet($otherKey, 'pid'));
        } finally {
            $this->redis->unlink($otherKey);
        }
    }

    public function testDestroyedSessionHasNoLockLeftToRelease()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->destroy($this->sessionId));

        $property = new \ReflectionProperty(Handler::class, '_hasLock');
        $property->setAccessible(true);
        $this->assertFalse($property->getValue($this->handler));
        $this->assertTrue($this->handler->close());
        $this->assertSame(0, $this->redis->exists($this->key));
    }

    public function testDestroyingAnotherSessionKeepsTheLockOfTheOneRead()
    {
        $this->handler->read($this->sessionId);
        $this->assertTrue($this->handler->destroy('some-other-session'));

        $this->assertTrue($this->handler->close());

        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));
    }
}
