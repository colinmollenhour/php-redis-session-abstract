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
        $this->wakeKey = $this->key.Handler::WAKE_SUFFIX;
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

    public function testMultipleWaitersChainWakeupsWithoutWaiting500msPerRequest()
    {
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

    public function testWakeKeyKeepsSessionPrefixForAclCompatibility()
    {
        $handler = new Handler($this->config(), $this->logger);
        $method = new \ReflectionMethod(Handler::class, '_getWakeKey');
        $method->setAccessible(true);

        $wakeKey = $method->invoke($handler, Handler::SESSION_PREFIX.'abc123');
        $this->assertStringStartsWith(Handler::SESSION_PREFIX, $wakeKey);
        $this->assertSame('sess_abc123:wake', $wakeKey);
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

    public function testAdaptiveMarginGrowsWhenBlpopOvershoots()
    {
        list($h, $t, $r) = $this->replay(3.0, 2.0);
        // Overshoot exceeds default 105ms margin on first BLPOP
        $r->blpopJitterUs = 160000;
        $t->at(1.8, function () {
            $this->redis->hSet($this->key, 'lock', 0);
            $this->redis->lPush($this->wakeKey, '1');
        });

        $this->assertSame('stored', $h->read($this->sessionId));
        // Second BLPOP must request a shorter timeout than the first because margin grew
        $this->assertGreaterThanOrEqual(2, count($r->blpops));
        $this->assertLessThan($r->blpops[0][2], $r->blpops[1][2]);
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
        // BLPOP attempted once, failed, logged once, then skipped on subsequent heartbeats
        $this->assertCount(1, $r->blpops);
        $this->assertCount(1, $this->warnings());
        $this->assertEqualsWithDelta(1.01, $t->now(), 0.001);
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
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

        $redis = $this->getMockBuilder(\Credis_Client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array('select'))
            ->addMethods(array('pipeline', 'hGet', 'hMGet', 'hMSet', 'hIncrBy', 'expire', 'exec', 'lPush', 'lTrim'))
            ->getMock();
        $redis->method('hGet')->willReturn($owner);
        $execCalls = 0;
        $redis->method('exec')->willReturnCallback(function () use (&$execCalls) {
            $execCalls++;
            if ($execCalls === 1) {
                return array(true, array('lock' => '2', 'wait' => '1'), true, 1, true);
            }
            throw new \CredisException('NOPERM this user has no permissions to run the lpush command');
        });
        $prop = new \ReflectionProperty(Handler::class, '_redis');
        $prop->setAccessible(true);
        $orig = $prop->getValue($handler);
        $prop->setValue($handler, $redis);

        try {
            $this->assertTrue($handler->write($this->sessionId, 'saved'));
            $this->assertCount(1, $this->warnings());
            $flag = new \ReflectionProperty(Handler::class, '_canNotifyLockRelease');
            $flag->setAccessible(true);
            $this->assertFalse($flag->getValue($handler));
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
