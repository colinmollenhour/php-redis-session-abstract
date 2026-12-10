<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

class ZstdCompressionTest extends TestCase
{
    private $logger;
    private $redis;
    private $sessionId;
    private $key;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->redis = new \Credis_Client();
        $this->redis->select(15);
        $this->sessionId = 'zstd-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
    }

    protected function tearDown(): void
    {
        $this->redis->unlink($this->key);
        $this->redis->close();
    }

    private function handler($library, $threshold = 64)
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getDatabase')->willReturn(15);
        $config->method('getCompressionLibrary')->willReturn($library);
        $config->method('getCompressionThreshold')->willReturn($threshold);
        return new Handler($config, $this->logger);
    }

    private function sessionData()
    {
        return str_repeat('user|a:2:{s:4:"name";s:5:"Alice";s:5:"items";a:0:{}}', 40);
    }

    public function testZstdRoundTripThroughRedis()
    {
        if ( ! function_exists('zstd_compress')) {
            $this->markTestSkipped('The zstd extension is not available.');
        }
        $data = $this->sessionData();
        $handler = $this->handler('zstd');
        $handler->read($this->sessionId);
        $this->assertTrue($handler->write($this->sessionId, $data));

        $stored = $this->redis->hGet($this->key, 'data');
        $this->assertSame(':zs:', substr($stored, 0, 4));
        $this->assertLessThan(strlen($data), strlen($stored));
        $this->assertSame($data, zstd_uncompress(substr($stored, 4)));

        $reader = $this->handler('zstd');
        $this->assertSame($data, $reader->read($this->sessionId));
        $reader->close();
        $handler->close();
    }

    public function testDataBelowTheThresholdIsNotCompressed()
    {
        if ( ! function_exists('zstd_compress')) {
            $this->markTestSkipped('The zstd extension is not available.');
        }
        $handler = $this->handler('zstd', 100000);
        $handler->read($this->sessionId);
        $handler->write($this->sessionId, $this->sessionData());

        $this->assertSame($this->sessionData(), $this->redis->hGet($this->key, 'data'));
        $handler->close();
    }

    public function testSwitchingLibrariesKeepsExistingSessionsReadable()
    {
        if ( ! function_exists('zstd_compress')) {
            $this->markTestSkipped('The zstd extension is not available.');
        }
        $data = $this->sessionData();

        $gzip = $this->handler('gzip');
        $gzip->read($this->sessionId);
        $gzip->write($this->sessionId, $data);
        $gzip->close();
        $this->assertSame(':gz:', substr($this->redis->hGet($this->key, 'data'), 0, 4));

        $zstd = $this->handler('zstd');
        $this->assertSame($data, $zstd->read($this->sessionId));
        $zstd->write($this->sessionId, $data);
        $zstd->close();
        $this->assertSame(':zs:', substr($this->redis->hGet($this->key, 'data'), 0, 4));

        $gzip = $this->handler('gzip');
        $this->assertSame($data, $gzip->read($this->sessionId));
        $gzip->close();
    }
}
