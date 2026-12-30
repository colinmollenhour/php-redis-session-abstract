<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A session whose data cannot be compressed must be stored uncompressed.
 */
class CompressionFailureTest extends TestCase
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
        $this->sessionId = 'compression-failure-'.bin2hex(random_bytes(8));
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
    public function testSessionIsStoredUncompressedWhenTheLibraryFails()
    {
        // lzf_compress() before lzf 1.6.7 returns false when the output does not fit in the input size plus 128 bytes.
        // A function in the namespace of the handler takes precedence over the one of the extension.
        eval('namespace Cm\RedisSession; function lzf_compress($data) { return false; }');
        $this->config->method('getCompressionLibrary')->willReturn('lzf');
        $this->logger->expects($this->atLeastOnce())->method('log')->willReturnCallback(function ($message, $level) {
            if ($level === LoggerInterface::WARNING) {
                $this->assertStringContainsString('Could not compress session data using lzf', $message);
            }
        });
        $data = random_bytes(5000);
        $handler = new Handler($this->config, $this->logger);
        $handler->read($this->sessionId);

        $this->assertTrue($handler->write($this->sessionId, $data));

        $this->assertSame($data, $this->redis->hGet($this->key, 'data'));
        $this->assertSame($data, $handler->read($this->sessionId));
        $handler->close();
    }
}
