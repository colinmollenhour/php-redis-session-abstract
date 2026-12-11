<?php
namespace Cm\RedisSession;

use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use PHPUnit\Framework\TestCase;

// Sleeps and peer events must use the same clock as the reader.
function usleep($microseconds)
{
    if (LockWaitClock::$active) LockWaitClock::$active->advance($microseconds);
    else \usleep($microseconds);
}

class LockWaitClock
{
    public static $active;
    public $microseconds = 0, $sleeps = array(), $events = array();
    private $steps = 0, $started;
    public function __construct() { $this->started = \microtime(true); }
    public function now()
    {
        if (++$this->steps > 10000 || \microtime(true) - $this->started > 10) {
            throw new \RuntimeException('Lock-wait replay stalled; check the shared-clock usleep override.');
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
            foreach ($events as $event) $event();
        }
        $this->microseconds = $end;
    }
}

class LockWaitRedis extends \Credis_Client
{
    public $clock, $before, $after, $race;
    public $attempts = array(), $probes = array(), $pids = array(), $resets = array();
    public function __call($name, $args)
    {
        $name = strtolower($name);
        if ($this->before) ($this->before)($name, $args);
        $result = parent::__call($name, $args);
        $now = $this->clock->now();
        if ($name === 'hincrby' && $args[1] === 'lock') $this->attempts[] = $now;
        if ($name === 'hset' && $args[1] === 'lock' && $args[2] === 0) $this->resets[] = $now;
        if ($name === 'hget' && $args[1] === 'pid') $this->pids[] = array($now, $result);
        if ($name === 'hget' && $args[1] === 'lock') {
            $this->probes[] = $now;
            if (!$result && $this->race) { $race = $this->race; $this->race = null; $race(); }
        }
        if ($this->after) ($this->after)($name, $args, $result);
        return $result;
    }
}

class LockWaitHandler extends Handler
{
    public $clock, $allowBreak = true, $pidExists = true;
    public $breaks = array(), $pidChecks = array();
    public function __construct($config, $logger, $clock, $redis)
    {
        parent::__construct($config, $logger);
        $this->clock = $clock;
        $this->_redis = $redis;
    }
    protected function _monotonicTime() { return $this->clock->now(); }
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

class LockWaitTest extends TestCase
{
    private $redis, $logger, $sessionId, $key, $handler;
    private $messages = array();
    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->method('log')->willReturnCallback(function ($m) { $this->messages[] = $m; });
        $this->redis = new \Credis_Client('127.0.0.1', 6379);
        $this->redis->select(15);
        $this->sessionId = 'lock-wait-'.bin2hex(random_bytes(8));
        $this->key = Handler::SESSION_PREFIX.$this->sessionId;
        $this->seed(array('data' => 'stored', 'lock' => 1, 'pid' => 'holder|1'));
    }
    protected function tearDown(): void
    {
        if ($this->handler) $this->handler->close();
        LockWaitClock::$active = null;
        $this->redis->unlink($this->key);
        $this->redis->close();
    }
    private function config($break = 1.0, $fail = 1.0)
    {
        $config = $this->createMock(ConfigInterface::class);
        foreach (array('getDatabase' => 15, 'getBreakAfter' => $break, 'getFailAfter' => $fail) as $method => $value) {
            $config->method($method)->willReturn($value);
        }
        return $config;
    }
    private function replay($break = 1.0, $fail = 1.0)
    {
        $clock = LockWaitClock::$active = new LockWaitClock();
        $redis = new LockWaitRedis('127.0.0.1', 6379);
        $redis->clock = $clock;
        $this->handler = new LockWaitHandler($this->config($break, $fail), $this->logger, $clock, $redis);
        return array($this->handler, $clock, $redis);
    }
    private function seed($fields) { $this->redis->hMSet($this->key, $fields); }
    private function read() { $this->assertSame('stored', $this->handler->read($this->sessionId)); }
    private function zombies() { return array_filter($this->messages, fn($m) => strpos($m, 'Detected zombie waiter') !== false); }
    private function scheduleSeed($clock, $time, $fields) { $clock->at($time, function () use ($fields) { $this->seed($fields); }); }
    private function peer($clock, $start, $until)
    {
        for ($count = 1, $at = $start; $at <= $until; $count++) {
            $clock->at($at, function () { $this->redis->hIncrBy($this->key, 'lock', 1); });
            $at += $count % Handler::DETECT_ZOMBIES == 1 ? 0.51 : 0.5;
        }
    }

    public function testAcquiresPromptlyAfterTheHolderReleases()
    {
        $released = null;
        $this->logger->method('log')->willReturnCallback(function ($m) use (&$released) {
            if ($released === null && strpos($m, 'Waiting ') !== false) {
                $this->seed(array('lock' => 0));
                $released = microtime(true);
            }
        });
        $this->handler = new Handler($this->config(), $this->logger);
        $this->read();
        $this->assertNotNull($released);
        $this->assertLessThan(0.25, microtime(true) - $released);
    }
    /** @dataProvider releasedLockValues */
    public function testReleaseAtThePollCap($missing)
    {
        list($h, $t) = $this->replay();
        $t->at(0.16, function () use ($missing) {
            if ($missing) $this->redis->hDel($this->key, 'lock');
            else $this->seed(array('lock' => 0));
        });
        $this->read();
        $this->assertLessThan(0.25, $t->now() - 0.16);
        $this->assertLessThanOrEqual(100000, max($t->sleeps));
    }
    public function releasedLockValues(): array { return array('zero' => array(false), 'missing' => array(true)); }
    public function testBreakAfterIsMeasuredInSeconds()
    {
        list($h, $t) = $this->replay(1.2);
        $this->read();
        $this->assertGreaterThanOrEqual(1.2, $t->now());
        $this->assertLessThan(2.0, $t->now());
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
    }
    public function testFailAfterIsMeasuredInSecondsWhenTakeoverCannotSucceed()
    {
        list($h, $t) = $this->replay();
        $h->allowBreak = false;
        $this->read();
        $this->assertGreaterThanOrEqual(2.0, $t->now());
        $this->assertLessThan(2.75, $t->now());
        $this->assertSame('holder|1', $this->redis->hGet($this->key, 'pid'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
    }
    /** @dataProvider queues */
    public function testWaitSlotAccountingAndImmediateRetry($slots, $live, $timeout, $reject)
    {
        $this->seed(array('wait' => $slots));
        list($h, $t, $r) = $this->replay($timeout ? 0.3 : 1.0, $timeout ? 0.2 : 1.0);
        $h->allowBreak = !$timeout;
        for ($i = 0; $i < $live; $i++) $this->peer($t, 0.01 + $i * 0.002, 2.0);
        try { $this->read(); $this->assertFalse($reject, 'Overload must reject before takeover'); }
        catch (ConcurrentConnectionsExceededException $e) { $this->assertTrue($reject); }
        $this->assertCount($live ? 0 : 1, $this->zombies());
        $this->assertSame((string) ($slots - ($live ? 0 : 1)), $this->redis->hGet($this->key, 'wait'));
        if (!$live) $this->assertSame($r->attempts[1], $r->attempts[2]);
        if ($reject || $timeout) $this->assertEqualsWithDelta(0.51, $t->now(), 0.000002);
        if ($timeout) $this->assertSame(3, $h->getFailedLockAttempts());
    }
    public function queues(): array
    {
        return array('stale' => array(5, 0, false, false), 'live' => array(5, 5, false, true),
            'reclaim-overload' => array(6, 0, false, true), 'reclaim-timeout' => array(5, 0, true, false));
    }
    public function testHeartbeatCadencePreservesLegacyWaitSlots()
    {
        $this->seed(array('wait' => 2));
        list($h, $t, $r) = $this->replay(30.0);
        $this->peer($t, 0.02, 11.0); $this->peer($t, 0.04, 11.0);
        $this->scheduleSeed($t, 11.0, array('lock' => 0));
        $this->read();
        $this->assertCount(0, $this->zombies());
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
        foreach (array(1 => 0.51, 20 => 10.01, 21 => 10.52) as $i => $time) {
            $this->assertEqualsWithDelta($time, $r->attempts[$i], 0.00003);
        }
        $this->assertSame(count($r->attempts) - 1, $h->getFailedLockAttempts());
        $this->assertGreaterThan(100, count($r->probes));
        $this->assertSame(array(10000, 20000, 40000, 80000, 100000), array_slice($t->sleeps, 0, 5));
        $this->assertLessThanOrEqual(100000, max($t->sleeps));
        $this->assertCount(1, $h->pidChecks);
        $this->assertEqualsWithDelta(9.51, $h->pidChecks[0], 0.00003);
    }
    /** @dataProvider releaseRaces */
    public function testObservedReleaseStartsANewZombieWindow($initial, $rival, $missing)
    {
        $this->seed(array('lock' => $initial, 'wait' => 2));
        list($h, $t, $r) = $this->replay(30.0);
        $t->at(0.2, function () use ($missing) {
            if ($missing) $this->redis->hDel($this->key, 'lock');
            else $this->seed(array('lock' => 0));
        });
        $r->race = function () use ($rival) { $this->seed(array('lock' => $rival, 'pid' => 'successor|2')); };
        $this->peer($t, 0.74, 0.79); $this->peer($t, 0.76, 0.79);
        $this->scheduleSeed($t, 0.8, array('lock' => 0));
        $this->read();
        $this->assertCount(0, $this->zombies());
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
        $this->assertContains(0.51, $r->attempts);
        $this->assertSame(3, $h->getFailedLockAttempts());
    }
    public function releaseRaces(): array
    {
        return array('equal-zero' => array(3, 3, false), 'equal-missing' => array(3, 3, true),
            'lower-counter' => array(10, 2, false));
    }
    public function testHeartbeatGuardIncludesMaintenanceAndLogging()
    {
        $this->seed(array('lock' => 3, 'wait' => 2));
        list($h, $t, $r) = $this->replay(30.0);
        $r->after = function ($name, $args) use ($t) {
            if ($name === 'hincrby' && $args[1] === 'wait' && $args[2] === 1) $t->advance(20000);
        };
        $this->logger->method('log')->willReturnCallback(function ($m) use ($t) {
            if (strpos($m, 'Waiting ') !== false) $t->advance(20000);
        });
        $this->peer($t, 0.52, 0.79); $this->peer($t, 0.53, 0.79);
        $this->scheduleSeed($t, 0.8, array('lock' => 0));
        $this->read();
        $this->assertCount(0, $this->zombies());
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
        $this->assertEqualsWithDelta(0.55, $r->attempts[1], 0.000002);
    }
    /** @dataProvider observations */
    public function testTakeoverNeedsTwoHeartbeatPidObservations($missing, $delay, $break, $expected)
    {
        if ($missing) $this->redis->hDel($this->key, 'pid');
        list($h, $t, $r) = $this->replay($break);
        $r->after = function ($name, $args) use ($t, $delay) {
            if ($t->microseconds === 0 && $name === 'hincrby' && $args[1] === 'lock') $t->advance($delay);
        };
        $this->read();
        $this->assertCount(2, $r->pids);
        $this->assertSame($missing ? false : 'holder|1', $r->pids[0][1]);
        $this->assertSame($r->pids[0][1], $r->pids[1][1]);
        $this->assertEqualsWithDelta($expected, $t->now(), 0.000002);
        $this->assertCount(1, $h->breaks);
    }
    public function observations(): array { return array('recorded' => array(false, 0, 0.51, 0.51), 'missing' => array(true, 600000, 0.5, 1.11)); }
    public function testHeartbeatRestartsTheShortReadOnlyPollBackoff()
    {
        list($h, $t, $r) = $this->replay(30.0);
        $this->scheduleSeed($t, 0.515, array('lock' => 0));
        $this->read();
        $this->assertEqualsWithDelta(0.52, $t->now(), 0.000002);
        $this->assertCount(3, $r->attempts);
        $this->assertSame(2, $h->getFailedLockAttempts());
    }
    public function testDeadHolderRetriesImmediately()
    {
        list($h, $t, $r) = $this->replay(30.0);
        $h->pidExists = false;
        $this->read();
        $this->assertCount(1, $r->resets);
        $this->assertEqualsWithDelta(9.51, $r->resets[0], 0.00003);
        $this->assertSame($r->resets[0], end($r->attempts));
        $this->assertCount(21, $r->attempts);
        $this->assertSame('1', $this->redis->hGet($this->key, 'lock'));
        $this->assertSame('0', $this->redis->hGet($this->key, 'wait'));
    }
    public function testEarlyPidObservationsProtectASuccessorWithAConcealedCounterReset()
    {
        list($h, $t, $r) = $this->replay(1.2, 5.0);
        $this->scheduleSeed($t, 0.8, array('lock' => 1, 'pid' => 'successor|2'));
        foreach (array(0.82, 0.84) as $at) $t->at($at, function () {
            $this->redis->hIncrBy($this->key, 'lock', 1); $this->redis->hIncrBy($this->key, 'wait', 1);
        });
        $this->peer($t, 1.33, 3.0); $this->peer($t, 1.35, 3.0);
        $this->read();
        $this->assertGreaterThanOrEqual(2.0, $h->breaks[0][0]);
        $this->assertLessThan(0.8, $r->pids[0][0]);
        $this->assertSame('holder|1', $r->pids[0][1]);
        $this->assertSame('successor|2', $h->breaks[0][1]);
    }
    /** @dataProvider commandLatencies */
    public function testDueHeartbeatSkipsTheReleaseProbe($field, $latency, $start, $check, $release)
    {
        $this->seed(array('wait' => 1));
        list($h, $t, $r) = $this->replay(30.0);
        $snapshot = null; $falseZombie = null;
        // A second waiter follows our cadence; a legacy observer checks both after 510ms.
        $r->after = function ($name, $args, $result) use ($t, $field, $latency) {
            if ($name === 'hget' && $args[1] === $field) $t->advance($latency);
            if ($name === 'hincrby' && $args[1] === 'lock' && $result > 1) $this->redis->hIncrBy($this->key, 'lock', 1);
        };
        $t->at($start, function () use (&$snapshot) {
            $snapshot = $this->redis->hIncrBy($this->key, 'lock', 1); $this->redis->hIncrBy($this->key, 'wait', 1);
        });
        $t->at($check, function () use (&$snapshot, &$falseZombie) {
            $lock = $this->redis->hIncrBy($this->key, 'lock', 1);
            $falseZombie = $lock > $snapshot && $lock + 1 < $snapshot + 3;
            if ($falseZombie) $this->redis->hIncrBy($this->key, 'wait', -1);
        });
        $this->scheduleSeed($t, $release, array('lock' => 0));
        $this->read();
        $this->assertFalse($falseZombie);
        $this->assertEqualsWithDelta(0.51, $r->attempts[1], 0.000002);
        $this->assertSame('2', $this->redis->hGet($this->key, 'wait'));
    }
    public function commandLatencies(): array
    {
        return array('probe-20ms' => array('lock', 20000, 0.015, 0.525, 0.9),
            'probe-30ms' => array('lock', 30000, 0.015, 0.525, 0.9),
            'deferred-pid-30ms' => array('pid', 30000, 1.08, 1.59, 2.0));
    }
    public function testHolderWaitStartsAfterTheBlockingPidObservation()
    {
        list($h, $t, $r) = $this->replay(1.0, 5.0);
        $this->scheduleSeed($t, 1.7, array('lock' => 1, 'pid' => 'successor|2'));
        foreach (array(1.71, 1.72, 1.73) as $at) $t->at($at, function () {
            $this->redis->hIncrBy($this->key, 'lock', 1);
        });
        $r->before = function ($name, $args) use ($t) {
            if ($name === 'hget' && $args[1] === 'pid' && abs($t->now() - 1.01) < 0.00001) $t->advance(800000);
        };
        $this->read();
        $this->assertEqualsWithDelta(1.81, $r->pids[2][0], 0.00001);
        $this->assertGreaterThanOrEqual(2.81, $h->breaks[0][0]);
        $this->assertSame('successor|2', $h->breaks[0][1]);
    }
    public function testObservedReleaseRestartsTheWaitForTheSamePid()
    {
        list($h, $t, $r) = $this->replay(1.0, 2.0);
        $this->scheduleSeed($t, 0.2, array('lock' => 0));
        $r->race = function () { $this->seed(array('lock' => 10, 'pid' => 'holder|1')); };
        $this->read();
        $this->assertNull($r->race); // The release was observed, although the counter and PID conceal it.
        $this->assertLessThan(0.51, $r->attempts[1]);
        $this->assertGreaterThanOrEqual(1.2, $h->breaks[0][0]);
        $this->assertSame('holder|1', $h->breaks[0][1]);
    }

}
