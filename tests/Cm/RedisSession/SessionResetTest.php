<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * session_reset() calls read() again without closing the session. It must not wait for the lock of its own request.
 */
class SessionResetTest extends TestCase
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
        $this->config->method('getBreakAfter')->willReturn(2);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'session-reset-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSessionResetDoesNotWaitForItsOwnLock()
    {
        ini_set('session.use_cookies', '0');
        ini_set('session.serialize_handler', 'php');
        session_cache_limiter('');
        $this->redis->hMSet($this->key, array('data' => 'value|s:6:"stored";', 'writes' => 7));
        $handler = new Handler($this->config, $this->logger);
        session_set_save_handler($handler, true);
        session_id($this->sessionId);
        $this->assertTrue(session_start());
        $_SESSION['value'] = 'discarded';

        $start = microtime(true);
        $this->assertTrue(session_reset());
        $this->assertLessThan(0.5, microtime(true) - $start);

        $this->assertSame('stored', $_SESSION['value']);
        $this->assertSame(0, $handler->getFailedLockAttempts());
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $_SESSION['value'] = 'updated';
        $this->assertTrue(session_write_close());
        $this->assertSame('value|s:7:"updated";', $this->redis->hGet($this->key, 'data'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'lock'));
    }

    public function testReadingAgainDoesNotReleaseTheLockOfAnotherOwner()
    {
        $this->config->method('getFailAfter')->willReturn(0.5);
        $this->redis->hMSet($this->key, array('data' => 'stored', 'writes' => 7));
        $handler = new Handler($this->config, $this->logger);
        $handler->read($this->sessionId);
        $this->redis->hMSet($this->key, array('pid' => 'another-host|123', 'lock' => 1));

        $handler->read($this->sessionId);

        $this->assertGreaterThan(0, $handler->getFailedLockAttempts());
        $handler->close();
    }
}
