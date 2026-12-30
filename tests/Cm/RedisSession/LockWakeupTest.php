<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

function usleep($microseconds)
{
    if (LockWakeupClock::$active) {
        LockWakeupClock::$active->advance($microseconds);
    } else {
        \usleep($microseconds);
    }
}

class LockWakeupClock
{
    public static $active;
    public $microseconds = 0;
    public $sleeps = array();
    public $events = array();
    private $steps = 0;
    private $started;

    public function __construct()
    {
        $this->started = \microtime(true);
    }

    public function now()
    {
        if (++$this->steps > 10000 || \microtime(true) - $this->started > 10) {
            throw new \RuntimeException('Lock-wakeup replay stalled; check the shared-clock usleep override.');
        }
        return $this->microseconds / 1000000;
    }

    public function at($seconds, callable $event)
    {
        $this->events[(int) round($seconds * 1000000)][] = $event;
        ksort($this->events);
    }

    public function advance($microseconds)
    {
        $this->now();
        $this->sleeps[] = $microseconds;
        $end = $this->microseconds + $microseconds;
        while ($this->events && key($this->events) <= $end) {
            $this->microseconds = key($this->events);
            $events = $this->events[$this->microseconds];
            unset($this->events[$this->microseconds]);
            foreach ($events as $event) {
                $event();
            }
        }
        $this->microseconds = $end;
    }
}

class LockWakeupRedis extends \Credis_Client
{
    public $clock;
    public $blpopJitterUs = 95000; // Simulates Redis hz=10 worst-case cron jitter
    public $blpopError = null;
    public $before;
    public $after;
    public $attempts = array();
    public $blpops = array();
    public $pids = array();

    public function __call($name, $args)
    {
        $lower = strtolower($name);
        if ($this->before) {
            ($this->before)($lower, $args);
        }

        if ($lower === 'blpop') {
            $key = $args[0];
            $timeout = (float) $args[1];
            $this->blpops[] = array($this->clock->now(), $key, $timeout);
            if ($this->blpopError) {
                throw $this->blpopError;
            }
            // Check immediately for a pre-pushed token
            $val = parent::__call('lPop', array($key));
            if ($val !== false && $val !== null) {
                return array($key, $val);
            }
            // Advance simulated clock step-by-step across scheduled events up to timeout + cron jitter
            $deadline = $this->clock->microseconds + (int) round($timeout * 1000000) + $this->blpopJitterUs;
            while ($this->clock->events && key($this->clock->events) <= $deadline) {
                $nextEvent = key($this->clock->events);
                $this->clock->advance($nextEvent - $this->clock->microseconds);
                $val = parent::__call('lPop', array($key));
                if ($val !== false && $val !== null) {
                    return array($key, $val);
                }
            }
            if ($deadline > $this->clock->microseconds) {
                $this->clock->advance($deadline - $this->clock->microseconds);
            }
            $val = parent::__call('lPop', array($key));
            return ($val !== false && $val !== null) ? array($key, $val) : false;
        }

        $result = parent::__call($name, $args);
        $now = $this->clock->now();
        if ($lower === 'hincrby' && $args[1] === 'lock') {
            $this->attempts[] = $now;
        }
        if ($lower === 'hget' && $args[1] === 'pid') {
            $this->pids[] = array($now, $result);
        }
        if ($this->after) {
            ($this->after)($lower, $args, $result);
        }
        return $result;
    }
}

class LockWakeupHandler extends Handler
{
    public $clock;
    public $allowBreak = true;
    public $pidExists = true;
    public $forceBlockingPop = null;
    public $breaks = array();
    public $pidChecks = array();

    public function __construct($config, $logger, $clock, $redis)
    {
        parent::__construct($config, $logger);
        $this->clock = $clock;
        $this->_redis = $redis;
    }

    protected function _monotonicTime()
    {
        return $this->clock->now();
    }

    protected function _canUseBlockingPop()
    {
        if ($this->forceBlockingPop !== null) {
            return $this->forceBlockingPop && $this->_useBlockingPop;
        }
        return parent::_canUseBlockingPop();
    }

    protected function _pidExists($pid)
    {
        $this->pidChecks[] = $this->clock->now();
        return $this->pidExists;
    }

    protected function _breakLock($key, $pid)
    {
        $this->breaks[] = array($this->clock->now(), $pid);
        return $this->allowBreak && parent::_breakLock($key, $pid);
    }
}

class LockWakeupTest extends TestCase
{
    private $redis;
    private $logger;
    private $sessionId;
    private $key;
    private $wakeKey;
    private $handler;
    private $messages = array();

    protected function setUp(): void
    {
        $this->messages = array();
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->method('log')->willReturnCallback(function ($m, $level = LoggerInterface::DEBUG) {
            $this->messages[] = array($level, $m);
        });
        $this->redis = new \Credis_Client('127.0.0.1', 6379);
        $this->redis->select(15);
        $this->sessionId = 'lock-wakeup-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
        $this->wakeKey = Handler::WAKE_PREFIX.$this->sessionId;
        $this->redis->hMSet($this->key, array('data' => 'stored', 'lock' => 1, 'pid' => 'holder|1'));
    }

    protected function tearDown(): void
    {
        if ($this->handler) {
            $this->handler->close();
            $this->handler = null;
        }
        LockWakeupClock::$active = null;
        $this->redis->unlink($this->key, $this->wakeKey);
        $this->redis->close();
    }

    private function config($break = 1.0, $fail = 1.0, $maxConcurrency = 6)
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('getDatabase')->willReturn(15);
        $config->method('getBreakAfter')->willReturn($break);
        $config->method('getFailAfter')->willReturn($fail);
        $config->method('getMaxConcurrency')->willReturn($maxConcurrency);
        return $config;
    }

    private function replay($break = 1.0, $fail = 1.0, $maxConcurrency = 6)
    {
        $clock = LockWakeupClock::$active = new LockWakeupClock();
        $redis = new LockWakeupRedis('127.0.0.1', 6379);
        $redis->clock = $clock;
        $this->handler = new LockWakeupHandler($this->config($break, $fail, $maxConcurrency), $this->logger, $clock, $redis);
        $this->handler->forceBlockingPop = true;
        return array($this->handler, $clock, $redis);
    }

    private function zombies()
    {
        return array_filter($this->messages, fn($entry) => strpos($entry[1], 'Detected zombie waiter') !== false);
    }

    private function warnings()
    {
        return array_filter($this->messages, fn($entry) => $entry[0] === LoggerInterface::WARNING);
    }

    private function notices()
    {
        return array_filter($this->messages, fn($entry) => $entry[0] === LoggerInterface::NOTICE);
    }

    private function requireBlockingPopSupport()
    {
        if (extension_loaded('redis') && version_compare((string) phpversion('redis'), '6.0.0', '<')) {
            $this->markTestSkipped('Fast BLPOP wakeup requires phpredis >= 6.0.');
        }
        $info = $this->redis->info('server');
        if (is_array($info) && isset($info['redis_version']) && version_compare((string) $info['redis_version'], '6.0.0', '<')) {
            $this->markTestSkipped('Fast BLPOP wakeup requires Redis >= 6.0.');
        }
    }

    private function peer($clock, $start, $until)
    {
        for ($count = 1, $at = $start; $at <= $until; $count++) {
            $clock->at($at, function () {
                $this->redis->hIncrBy($this->key, 'lock', 1);
            });
            $at += $count % Handler::DETECT_ZOMBIES == 1 ? 0.51 : 0.5;
        }
    }

    private function spawnWaiterProcess($sessionId, $holdMs = 0, $writeValue = null)
    {
        $repoRoot = dirname(__DIR__, 3);
        $script = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$sessionId = $argv[2];
$holdMs = (int) $argv[3];
$writeValue = $argv[4] === '' ? null : $argv[4];
$config = new class implements \Cm\RedisSession\Handler\ConfigInterface {
    public function getLogLevel() { return null; }
    public function getHost() { return '127.0.0.1'; }
    public function getPort() { return 6379; }
    public function getDatabase() { return 15; }
    public function getPassword() { return null; }
    public function getTimeout() { return null; }
    public function getRetries() { return null; }
    public function getPersistentIdentifier() { return null; }
    public function getCompressionThreshold() { return null; }
    public function getCompressionLibrary() { return null; }
    public function getMaxConcurrency() { return 6; }
    public function getLifetime() { return 60; }
    public function getMaxLifetime() { return null; }
    public function getMinLifetime() { return null; }
    public function getDisableLocking() { return false; }
    public function getBotLifetime() { return null; }
    public function getBotFirstLifetime() { return null; }
    public function getFirstLifetime() { return null; }
    public function getBreakAfter() { return 5; }
    public function getFailAfter() { return 2; }
    public function getSentinelServers() { return null; }
    public function getSentinelMaster() { return null; }
    public function getSentinelVerifyMaster() { return null; }
    public function getSentinelConnectRetries() { return null; }
};
$logger = new class implements \Cm\RedisSession\Handler\LoggerInterface {
    public function setLogLevel($level) {}
    public function log($message, $level) {}
    public function logException(\Exception $e) { fwrite(STDERR, $e->getMessage() . "\n"); }
};
$handler = new \Cm\RedisSession\Handler($config, $logger);
echo "READY\n";
flush();
$t0 = microtime(true);
$data = $handler->read($sessionId);
$acquiredAt = microtime(true);
if ($holdMs > 0) {
    usleep($holdMs * 1000);
}
if ($writeValue !== null) {
    $handler->write($sessionId, $writeValue);
}
$handler->close();
echo json_encode(array(
    'data' => $data,
    'startedAt' => $t0,
    'acquiredAt' => $acquiredAt,
    'attempts' => $handler->getFailedLockAttempts(),
)) . "\n";
PHP;
        $cmd = array(PHP_BINARY, '-r', $script, $repoRoot, $sessionId, (string) $holdMs, $writeValue === null ? '' : $writeValue);
        $proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $ready = trim((string) fgets($pipes[1]));
        $this->assertSame('READY', $ready);
        return array($proc, $pipes);
    }

    private function collectWaiterProcess(array $child)
    {
        list($proc, $pipes) = $child;
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame(0, $code, "Child process failed: $stderr");
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded, "Unexpected child output: $stdout (stderr: $stderr)");
        return $decoded;
    }

    private function waitForRedisWaitCount($expected, $timeoutSec = 2.0)
    {
        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            if ((int) $this->redis->hGet($this->key, 'wait') >= $expected) {
                usleep(20000); // Give waiter time to enter BLPOP
                return;
            }
            usleep(5000);
        }
        $this->fail("Timed out waiting for Redis wait counter >= $expected");
    }

    public function testWriteWakesBlockedWaiterImmediately()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $holder = new Handler($this->config(5, 2), $this->logger);
        $holder->read($this->sessionId);

        $child = $this->spawnWaiterProcess($this->sessionId, 0, 'from-waiter');
        $this->waitForRedisWaitCount(1);

        $releasedAt = microtime(true);
        $this->assertTrue($holder->write($this->sessionId, 'from-holder'));
        $holder->close();

        $result = $this->collectWaiterProcess($child);
        $this->assertSame('from-holder', $result['data']);
        $this->assertLessThan(0.15, $result['acquiredAt'] - $releasedAt);
        $this->assertSame('from-waiter', $this->redis->hGet($this->key, 'data'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
    }

    public function testReleaseLockWakesBlockedWaiterImmediately()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $this->redis->hMSet($this->key, array('data' => 'initial', 'writes' => 1));
        $holder = new Handler($this->config(5, 2), $this->logger);
        $this->assertSame('initial', $holder->read($this->sessionId));

        $child = $this->spawnWaiterProcess($this->sessionId);
        $this->waitForRedisWaitCount(1);

        $releasedAt = microtime(true);
        $this->assertTrue($holder->releaseLock($this->sessionId));
        $holder->close();

        $result = $this->collectWaiterProcess($child);
        $this->assertSame('initial', $result['data']);
        $this->assertLessThan(0.15, $result['acquiredAt'] - $releasedAt);
    }

    public function testCloseWithoutWriteWakesBlockedWaiterImmediately()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $this->redis->hMSet($this->key, array('data' => 'readonly-pass', 'writes' => 1));
        $holder = new Handler($this->config(5, 2), $this->logger);
        $this->assertSame('readonly-pass', $holder->read($this->sessionId));

        $child = $this->spawnWaiterProcess($this->sessionId);
        $this->waitForRedisWaitCount(1);

        $releasedAt = microtime(true);
        $this->assertTrue($holder->close());

        $result = $this->collectWaiterProcess($child);
        $this->assertSame('readonly-pass', $result['data']);
        $this->assertLessThan(0.15, $result['acquiredAt'] - $releasedAt);
    }

    public function testDestroyWakesBlockedWaiterImmediately()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $this->redis->hMSet($this->key, array('data' => 'doomed', 'writes' => 1));
        $holder = new Handler($this->config(5, 2), $this->logger);
        $this->assertSame('doomed', $holder->read($this->sessionId));

        $child = $this->spawnWaiterProcess($this->sessionId);
        $this->waitForRedisWaitCount(1);

        $destroyedAt = microtime(true);
        $this->assertTrue($holder->destroy($this->sessionId));
        $holder->close();

        $result = $this->collectWaiterProcess($child);
        $this->assertSame('', $result['data']);
        $this->assertLessThan(0.15, $result['acquiredAt'] - $destroyedAt);
    }

    public function testDestroyWakesAllBlockedWaitersWithoutStrandingRemainingChain()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $this->redis->hMSet($this->key, array('data' => 'doomed', 'writes' => 1));
        $holder = new Handler($this->config(5, 2), $this->logger);
        $this->assertSame('doomed', $holder->read($this->sessionId));

        $children = array();
        for ($i = 1; $i <= 3; $i++) {
            $children[] = $this->spawnWaiterProcess($this->sessionId, 10, "after-destroy-$i");
        }
        $this->waitForRedisWaitCount(3);

        $destroyedAt = microtime(true);
        $this->assertTrue($holder->destroy($this->sessionId));
        $holder->close();

        foreach ($children as $child) {
            $this->collectWaiterProcess($child);
        }
        $totalDrain = microtime(true) - $destroyedAt;

        // Without pushing tokens for all waiting processes, waiters 2 and 3 stall for 500ms+
        $this->assertLessThan(0.4, $totalDrain);
    }

    public function testExpiredTtlReleaseLockUnlinksSessionInsteadOfRevivingOnImmediateWakeup()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $this->redis->hMSet($this->key, array('data' => 'expiring', 'writes' => 1));
        $this->redis->pExpire($this->key, 40);
        $holder = new Handler($this->config(5, 2), $this->logger);
        $this->assertSame('expiring', $holder->read($this->sessionId));

        $child = $this->spawnWaiterProcess($this->sessionId);
        $this->waitForRedisWaitCount(1);
        usleep(60000); // Ensure original 40ms TTL has fully elapsed

        $releasedAt = microtime(true);
        $this->assertTrue($holder->releaseLock($this->sessionId));
        $holder->close();

        $result = $this->collectWaiterProcess($child);
        $this->assertSame('', $result['data']);
        $this->assertLessThan(0.15, $result['acquiredAt'] - $releasedAt);
    }

    public function testMultipleWaitersChainWakeupsWithoutWaiting500msPerRequest()
    {
        $this->requireBlockingPopSupport();
        $this->redis->unlink($this->key);
        $holder = new Handler($this->config(5, 2), $this->logger);
        $holder->read($this->sessionId);

        $children = array();
        for ($i = 1; $i <= 4; $i++) {
            $children[] = $this->spawnWaiterProcess($this->sessionId, 40, "writer-$i");
        }
        $this->waitForRedisWaitCount(4);

        $releasedAt = microtime(true);
        $holder->write($this->sessionId, 'writer-0');
        $holder->close();

        foreach ($children as $child) {
            $this->collectWaiterProcess($child);
        }
        $totalDrain = microtime(true) - $releasedAt;

        // 4 waiters x 40ms hold = 160ms work; without wakeup this takes ~2.0s+
        $this->assertLessThan(0.6, $totalDrain);
        $this->assertSame('5', $this->redis->hGet($this->key, 'writes'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
        $this->assertSame(0, $this->redis->exists($this->wakeKey));
    }

    public function testUncontendedOperationsDoNotCreateWakeKey()
    {
        $this->redis->unlink($this->key, $this->wakeKey);
        $handler = new Handler($this->config(), $this->logger);

        $handler->read($this->sessionId);
        $this->assertTrue($handler->write($this->sessionId, 'v1'));
        $this->assertSame(0, $this->redis->exists($this->wakeKey));

        $handler->read($this->sessionId);
        $this->assertTrue($handler->releaseLock($this->sessionId));
        $this->assertSame(0, $this->redis->exists($this->wakeKey));

        $handler->read($this->sessionId);
        $this->assertTrue($handler->destroy($this->sessionId));
        $this->assertSame(0, $this->redis->exists($this->wakeKey));
        $handler->close();
    }

    public function testContendedWriteBoundsWakeListToOneItemWithTtl()
    {
        $this->redis->unlink($this->key, $this->wakeKey);
        $handler = new Handler($this->config(), $this->logger);
        $handler->read($this->sessionId);
        // Simulate a waiter that incremented lock/wait before entering BLPOP
        $this->redis->hMSet($this->key, array('lock' => 2, 'wait' => 1));

        $this->assertTrue($handler->write($this->sessionId, 'v1'));
        $this->assertSame(1, $this->redis->lLen($this->wakeKey));
        $ttl = $this->redis->ttl($this->wakeKey);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(Handler::WAKE_TTL, $ttl);

        // A second contended release still trims the list to 1 item
        $handler->read($this->sessionId);
        $this->redis->hMSet($this->key, array('lock' => 2, 'wait' => 1));
        $this->assertTrue($handler->write($this->sessionId, 'v2'));
        $this->assertSame(1, $this->redis->lLen($this->wakeKey));
        $handler->close();
    }

    public function testWakeKeyKeepsSessionPrefixAndAvoidsSuffixCollision()
    {
        $handler = new Handler($this->config(), $this->logger);
        $method = new \ReflectionMethod(Handler::class, '_getWakeKey');
        $method->setAccessible(true);

        $wakeKey = $method->invoke($handler, Handler::SESSION_PREFIX.'abc123');
        $this->assertStringStartsWith(Handler::SESSION_PREFIX, $wakeKey);
        $this->assertSame('sess_wake:abc123', $wakeKey);
        // Does not collide with a custom session ID ending in ":wake"
        $this->assertNotSame(Handler::SESSION_PREFIX.'abc123:wake', $wakeKey);
        $handler->close();
    }

    public function testHeartbeatCadencePreservesLegacyWaitSlotsUnderCronJitter()
    {
        $this->redis->hMSet($this->key, array('wait' => 2));
        list($h, $t, $r) = $this->replay(30.0);
        $r->blpopJitterUs = 95000; // Worst-case hz=10 cron jitter stays under 105ms margin
        $this->peer($t, 0.02, 11.0);
        $this->peer($t, 0.04, 11.0);
        $t->at(11.0, function () {
            $this->redis->hSet($this->key, 'lock', 0);
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(0, $this->zombies());
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
        foreach (array(1 => 0.51, 20 => 10.01, 21 => 10.52) as $i => $time) {
            $this->assertEqualsWithDelta($time, $r->attempts[$i], 0.001);
        }
        // Only one BLPOP per heartbeat — no high-frequency polling
        $this->assertSame(count($r->attempts) - 1, count($r->blpops));
        $this->assertCount(1, $h->pidChecks);
        $this->assertEqualsWithDelta(9.51, $h->pidChecks[0], 0.001);
    }

    public function testAdaptiveMarginGrowsWhenBlpopOvershootsAndStaysCapped()
    {
        list($h, $t, $r) = $this->replay(4.0, 2.0);
        // Single huge latency spike (600ms) on first BLPOP must cap margin at BLPOP_MAX_MARGIN (0.25s)
        // so BLPOP remains enabled on subsequent heartbeats instead of being disabled for the rest of read()
        $r->blpopJitterUs = 600000;
        $r->before = function ($cmd) use ($r) {
            if ($cmd === 'blpop' && count($r->blpops) >= 1) {
                $r->blpopJitterUs = 20000;
            }
        };
        $t->at(2.5, function () {
            $this->redis->hSet($this->key, 'lock', 0);
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertGreaterThanOrEqual(3, count($r->blpops));
        $this->assertLessThan($r->blpops[0][2], $r->blpops[1][2]);
        // Second BLPOP requested ~0.50 - 0.25 = 0.25s (margin capped at BLPOP_MAX_MARGIN)
        $this->assertEqualsWithDelta(0.25, $r->blpops[1][2], 0.02);
    }

    public function testStaleWakeTokenDoesNotSuppressZombieSlotReclamationOrCause503()
    {
        // 5 leaked/dead wait slots + max_concurrency=6 + pre-existing stale wake token
        $this->redis->hMSet($this->key, array('wait' => 5));
        $this->redis->lPush($this->wakeKey, '1');
        list($h, $t, $r) = $this->replay(1.0, 1.0, 6);

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(1, $this->zombies());
        $this->assertSame('4', $this->redis->hGet($this->key, 'wait'));
    }

    public function testNonRecipientWaiterDetectsHandoffWithConcealedCounterReset()
    {
        // A woken rival increments lock so counter stays higher than before, masking the reset
        $this->redis->hMSet($this->key, array('lock' => 1, 'wait' => 2, 'pid' => 'holder|1'));
        list($h, $t, $r) = $this->replay(1.0, 3.0, 6);
        $t->at(0.3, function () {
            $this->redis->hMSet($this->key, array('lock' => 4, 'pid' => 'successor|2'));
        });
        $this->peer($t, 0.8, 3.0);
        $this->peer($t, 0.82, 3.0);

        $this->assertSame('stored', $h->read($this->sessionId));
        // Must NOT falsely drop a zombie waiter on handoff, and must give successor|2 its full 1.0s break_after
        $this->assertCount(0, $this->zombies());
        $this->assertCount(1, $h->breaks);
        $this->assertSame('successor|2', $h->breaks[0][1]);
        $this->assertGreaterThanOrEqual(1.5, $h->breaks[0][0]);
    }

    public function testDoesNotBreakSuccessorAfterTotalDeadlineExpires()
    {
        list($h, $t, $r) = $this->replay(1.0, 1.5);
        // Successor takes over right as the 1.01s break attempt runs (after pid observation), so
        // _breakLock fails for holder|1 and successor|2 is first observed at 1.51s; successor's own
        // 1.0s break_after would expire at 2.51s, AFTER the 2.5s total budget.
        $r->before = function ($cmd) use ($r) {
            if ($cmd === 'eval') {
                $this->redis->hMSet($this->key, array('lock' => 1, 'pid' => 'successor|2'));
                $r->before = null;
            }
        };

        $this->assertSame('stored', $h->read($this->sessionId));
        // Only the 1.01s attempt on holder|1 runs; must NOT attempt to break successor|2 at/after 2.5s
        $this->assertCount(1, $h->breaks);
        $this->assertSame('holder|1', $h->breaks[0][1]);
        $this->assertSame('successor|2', $this->redis->hGet($this->key, 'pid'));
        $this->assertEqualsWithDelta(2.5, $t->now(), 0.02);
    }

    public function testInitialStallBeforeFirstAttemptDoesNotShortenHolderBreakGracePeriod()
    {
        list($h, $t, $r) = $this->replay(1.0, 2.0);
        $r->before = function ($cmd, $args) use ($t, $r) {
            if ($cmd === 'hincrby' && $args[1] === 'lock' && count($r->attempts) === 0) {
                $t->advance(600000); // 600ms initial stall before first attempt completes
            }
        };

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(1, $h->breaks);
        // Holder must get a full >= 1.0s after the first failed attempt at 0.6s (i.e. >= 1.6s)
        $this->assertGreaterThanOrEqual(1.6, $h->breaks[0][0]);
    }

    public function testProtectedTimeoutPropertiesKeepLegacyAttemptUnitsAndHonorSubclassOverrides()
    {
        $config = $this->config(1.5, 2.5);
        $handler = new Handler($config, $this->logger);
        $breakProp = new \ReflectionProperty(Handler::class, '_breakAfter');
        $breakProp->setAccessible(true);
        $failProp = new \ReflectionProperty(Handler::class, '_failAfter');
        $failProp->setAccessible(true);
        $getBreak = new \ReflectionMethod(Handler::class, '_getBreakAfter');
        $getBreak->setAccessible(true);

        $this->assertSame(3, $getBreak->invoke($handler));
        $this->assertSame(3, $breakProp->getValue($handler));
        $this->assertSame(5, $failProp->getValue($handler));
        $handler->close();

        // Subclass overriding _getBreakAfter() with legacy attempt counts (4 attempts = 2.0s)
        $clock = LockWakeupClock::$active = new LockWakeupClock();
        $redis = new LockWakeupRedis('127.0.0.1', 6379);
        $redis->clock = $clock;
        $sub = new class($this->config(30.0, 5.0), $this->logger, $clock, $redis) extends LockWakeupHandler {
            protected function _getBreakAfter()
            {
                return 4; // 4 x 0.5s = 2.0s
            }
        };
        $this->handler = $sub;
        $this->assertSame('stored', $sub->read($this->sessionId));
        $this->assertCount(1, $sub->breaks);
        $this->assertGreaterThanOrEqual(2.0, $sub->breaks[0][0]);
        $this->assertLessThan(3.0, $sub->breaks[0][0]);
    }

    public function testStaleWakeTokenDoesNotSpinAndInvalidatesOnlyOneZombieWindow()
    {
        $this->redis->hMSet($this->key, array('wait' => 2));
        $this->redis->lPush($this->wakeKey, '1'); // Stale token from an earlier release
        list($h, $t, $r) = $this->replay(30.0);
        $this->peer($t, 0.02, 1.5);
        $this->peer($t, 0.04, 1.5);
        $t->at(1.2, function () {
            $this->redis->hSet($this->key, 'lock', 0);
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(0, $this->zombies());
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
        // Heartbeat 0 + 1 stale-token retry + heartbeat 1 (0.51s) + heartbeat 2 (1.01s) + wakeup win (1.2s)
        $this->assertCount(5, $r->attempts);
    }

    public function testObservedWakeupRestartsWaitForSamePid()
    {
        list($h, $t, $r) = $this->replay(1.0, 2.0);
        $t->at(0.2, function () {
            // Holder released, signalled wake, and immediately re-acquired with the same pid
            $this->redis->hMSet($this->key, array('lock' => 10, 'pid' => 'holder|1'));
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertLessThan(0.51, $r->attempts[1]);
        $this->assertGreaterThanOrEqual(1.2, $h->breaks[0][0]);
        $this->assertSame('holder|1', $h->breaks[0][1]);
    }

    public function testBreakAfterAndFailAfterAreMeasuredInSeconds()
    {
        list($h, $t) = $this->replay(1.2, 1.0);
        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertGreaterThanOrEqual(1.2, $t->now());
        $this->assertLessThan(2.0, $t->now());
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));

        $this->redis->hMSet($this->key, array('data' => 'stored', 'lock' => 1, 'pid' => 'holder|1', 'wait' => 0));
        list($h2, $t2) = $this->replay(1.0, 1.0);
        $h2->allowBreak = false;
        $this->assertSame('stored', $h2->read($this->sessionId));
        $this->assertGreaterThanOrEqual(2.0, $t2->now());
        $this->assertLessThan(2.75, $t2->now());
        $this->assertSame('holder|1', $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
    }

    /**
     * @dataProvider blpopErrors
     */
    public function testFallsBackToSleepWhenBlpopIsRejected($errorMessage)
    {
        list($h, $t, $r) = $this->replay(5.0, 2.0);
        $r->blpopError = new \CredisException($errorMessage);
        $t->at(0.8, function () {
            $this->redis->hSet($this->key, 'lock', 0);
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        // Permanent BLPOP rejection attempted once, logged at NOTICE (not WARNING), then disabled
        $this->assertCount(1, $r->blpops);
        $this->assertCount(0, $this->warnings());
        $this->assertCount(1, $this->notices());
        $this->assertEqualsWithDelta(1.01, $t->now(), 0.001);
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
    }

    public function testTransientBlpopErrorLogsWarningAndDoesNotPermanentlyDisableBlpop()
    {
        list($h, $t, $r) = $this->replay(5.0, 2.0);
        $r->blpopError = new \CredisException('read error on connection', \CredisException::CODE_TIMED_OUT);
        $r->before = function ($cmd) use ($r) {
            if ($cmd === 'blpop' && count($r->blpops) >= 1) {
                $r->blpopError = null;
            }
        };
        $t->at(0.7, function () {
            $this->redis->hSet($this->key, 'lock', 0);
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        // First BLPOP failed transiently (WARNING), second BLPOP still ran and woke promptly at 0.7s
        $this->assertCount(2, $r->blpops);
        $this->assertCount(1, $this->warnings());
        $this->assertEqualsWithDelta(0.7, $t->now(), 0.001);
    }

    public static function blpopErrors()
    {
        return array(
            'redis-5-float-timeout' => array('ERR timeout is not an integer or out of range'),
            'acl-noperm' => array('NOPERM this user has no permissions to run the blpop command'),
            'proxy-unsupported' => array('ERR unknown command `BLPOP`'),
        );
    }

    public function testNotifyFailureDoesNotBreakWriteOrRelease()
    {
        $this->redis->unlink($this->key);
        $handler = new Handler($this->config(), $this->logger);
        $handler->read($this->sessionId);
        $owner = (new \ReflectionMethod($handler, '_getPid'))->invoke($handler);

        // Case 1: pipelined exec() returns false for LPUSH/LTRIM (standalone Credis error reply)
        $redis = $this->getMockBuilder(\Credis_Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('select'))
            ->addMethods(array('pipeline', 'hGet', 'hMSet', 'hIncrBy', 'expire', 'exec', 'lPush', 'lTrim'))
            ->getMock();
        $redis->method('hGet')->willReturn($owner);
        $execCalls = 0;
        $redis->method('exec')->willReturnCallback(function () use (&$execCalls) {
            $execCalls++;
            if ($execCalls === 1) {
                // select, hGet lock, hGet wait, hMSet, hIncrBy writes, expire
                return array(true, '2', '1', true, 1, true);
            }
            return array(false, false, false);
        });
        $prop = new \ReflectionProperty(Handler::class, '_redis');
        $prop->setAccessible(true);
        $orig = $prop->getValue($handler);
        $prop->setValue($handler, $redis);

        try {
            $this->assertTrue($handler->write($this->sessionId, 'saved'));
            $this->assertCount(1, $this->notices());
            $flag = new \ReflectionProperty(Handler::class, '_canNotifyLockRelease');
            $flag->setAccessible(true);
            $this->assertFalse($flag->getValue($handler));
        } finally {
            $prop->setValue($handler, $orig);
            $handler->close();
        }
    }

    public function testFailedPipelineMutationDoesNotSendWakeNotification()
    {
        $this->redis->unlink($this->key);
        $handler = new Handler($this->config(), $this->logger);
        $handler->read($this->sessionId);
        $owner = (new \ReflectionMethod($handler, '_getPid'))->invoke($handler);

        $redis = $this->getMockBuilder(\Credis_Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('select'))
            ->addMethods(array('pipeline', 'hGet', 'hMSet', 'hIncrBy', 'expire', 'exec', 'lPush', 'lTrim'))
            ->getMock();
        $redis->method('hGet')->willReturn($owner);
        $redis->expects($this->never())->method('lPush');
        // hMSet entry (index 3) returned false -> mutation failed, must NOT notify waiters
        $redis->method('exec')->willReturn(array(true, '2', '1', false, 1, true));

        $prop = new \ReflectionProperty(Handler::class, '_redis');
        $prop->setAccessible(true);
        $orig = $prop->getValue($handler);
        $prop->setValue($handler, $redis);
        try {
            $this->assertTrue($handler->write($this->sessionId, 'failed-hmset'));
        } finally {
            $prop->setValue($handler, $orig);
            $handler->close();
        }
    }

    public function testDeadHolderIsTakenOverAtomicallyAtHeartbeat20()
    {
        list($h, $t, $r) = $this->replay(30.0);
        $h->pidExists = false;

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(1, $h->breaks);
        $this->assertEqualsWithDelta(9.51, $h->breaks[0][0], 0.001);
        $this->assertSame('holder|1', $h->breaks[0][1]);
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
    }

    public function testOverloadRejectionAndStaleSlotReclaim()
    {
        $this->redis->hMSet($this->key, array('wait' => 5));
        list($h, $t, $r) = $this->replay(1.0, 1.0, 6);
        for ($i = 0; $i < 5; $i++) {
            $this->peer($t, 0.01 + $i * 0.002, 2.0);
        }

        $this->expectException(ConcurrentConnectionsExceededException::class);
        try {
            $h->read($this->sessionId);
        } finally {
            $this->assertCount(0, $this->zombies());
            $this->assertSame('5', $this->redis->hGet($this->key, 'wait'));
            $this->assertEqualsWithDelta(0.51, $t->now(), 0.001);
        }
    }

    public function testStaleWaitSlotReclaimedBeforeOverload()
    {
        $this->redis->hMSet($this->key, array('wait' => 5));
        list($h, $t, $r) = $this->replay(1.0, 1.0, 6);

        $this->assertSame('stored', $h->read($this->sessionId));
        $this->assertCount(1, $this->zombies());
        $this->assertSame('4', $this->redis->hGet($this->key, 'wait'));
        // Immediate retry after reclaiming stale wait slot
        $this->assertSame($r->attempts[1], $r->attempts[2]);
    }
}
