<?php
/*
==New BSD License==

Copyright (c) 2013, Colin Mollenhour
All rights reserved.

Redistribution and use in source and binary forms, with or without
modification, are permitted provided that the following conditions are met:

    * Redistributions of source code must retain the above copyright
      notice, this list of conditions and the following disclaimer.
    * Redistributions in binary form must reproduce the above copyright
      notice, this list of conditions and the following disclaimer in the
      documentation and/or other materials provided with the distribution.
    * The name of Colin Mollenhour may not be used to endorse or promote products
      derived from this software without specific prior written permission.
    * Redistributions in any form must not change the Cm_RedisSession namespace.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER BE LIABLE FOR ANY
DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
(INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES;
LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND
ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT
(INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS
SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 */
namespace Cm\RedisSession;

/**
 * Redis session handler with optimistic locking.
 *
 * Features:
 *  - When a session's data exceeds the compression threshold the session data will be compressed.
 *  - Compression libraries supported are 'gzip', 'lzf', 'lz4', 'snappy' and 'zstd'.
 *  - Compression can be enabled, disabled, or reconfigured on the fly with no loss of session data.
 *  - Expiration is handled by Redis. No garbage collection needed.
 *  - Logs when sessions are not written due to not having or losing their lock.
 *  - Limits the number of concurrent lock requests.
 *
 * Locking Algorithm Properties:
 *  - Only one process may get a write lock on a session.
 *  - A process may lose it's lock if another process breaks it, in which case the session will not be written.
 *  - The lock may be broken after BREAK_AFTER seconds and the process that gets the lock is indeterminate.
 *  - Only MAX_CONCURRENCY processes may be waiting for a lock for the same session or else a ConcurrentConnectionsExceededException will be thrown.
 *  - Detects crashed processes to prevent session deadlocks (Linux only).
 *  - Detects inactive waiting processes to prevent false-positives in concurrency throttling.
 */

use Cm\RedisSession\Handler\ClusterConfigInterface;
use Cm\RedisSession\Handler\ConfigInterface;
use Cm\RedisSession\Handler\ConfigSentinelPasswordInterface;
use Cm\RedisSession\Handler\LoggerInterface;
use Cm\RedisSession\Handler\TlsOptionsConfigInterface;
use Cm\RedisSession\Handler\UsernameConfigInterface;

class Handler implements \SessionHandlerInterface
{
    /**
     * Heartbeat interval in microseconds (1,000,000 == 1 second)
     */
    const SLEEP_TIME            = 500000;

    /**
     * Try to detect zombies every this many heartbeats
     */
    const DETECT_ZOMBIES        = 20;

    /**
     * Prefix used for lock-release wakeup list keys ("sess_wake:<id>").
     * Keeps the "sess_" prefix so ACLs restricted to "sess_*" allow it, while avoiding
     * collisions with custom session IDs ending in ":wake".
     */
    const WAKE_PREFIX           = 'sess_wake:';

    /**
     * Margin in seconds subtracted from BLPOP timeout so Redis serverCron jitter
     * (up to 100ms at default hz=10) cannot push a heartbeat past the 500ms/510ms window.
     * Assumes Redis default hz >= 10 for first-window rolling-deploy zombie timing.
     */
    const BLPOP_TIMEOUT_MARGIN  = 0.105;

    /**
     * Upper bound on adaptive BLPOP cron-jitter margin in seconds so a single transient
     * Redis stall cannot permanently disable BLPOP for the remainder of read().
     */
    const BLPOP_MAX_MARGIN      = 0.25;

    /**
     * Minimum BLPOP timeout in seconds; shorter remaining waits finish with usleep().
     */
    const BLPOP_MIN_TIMEOUT     = 0.01;

    /**
     * TTL in seconds for the transient wakeup list key when no waiter is blocked yet.
     */
    const WAKE_TTL              = 5;

    /**
     * Session prefix
     */
    const SESSION_PREFIX     = 'sess_';

    /**
     * Bots get shorter session lifetimes
     */
    const BOT_REGEX          = '/^alexa|^blitz\.io|bot|^browsermob|crawl|^curl|^facebookexternalhit|feed|google web preview|^ia_archiver|indexer|^java|jakarta|^libwww-perl|^load impact|^magespeedtest|monitor|^Mozilla$|nagios |^\.net|^pinterest|postrank|slurp|spider|uptime|^wget|yandex|^elb-healthchecker|binglocalsearch/i';

    /**
     * Default connection timeout
     */
    const DEFAULT_TIMEOUT               = 2.5;

    /**
     * Default connection retries
     */
    const DEFAULT_RETRIES               = 0;

    /**
     * Default compression threshold
     */
    const DEFAULT_COMPRESSION_THRESHOLD = 2048;

    /**
     * Default compression library
     */
    const DEFAULT_COMPRESSION_LIBRARY   = 'gzip';

    /**
     * Default log level
     */
    const DEFAULT_LOG_LEVEL             = LoggerInterface::ALERT;

    /**
     * Maximum number of processes that can wait for a lock on one session
     */
    const DEFAULT_MAX_CONCURRENCY       = 6;

    /**
     * Try to break the lock after this many seconds
     */
    const DEFAULT_BREAK_AFTER           = 30;

    /**
     * Try to break lock for at most this many seconds
     */
    const DEFAULT_FAIL_AFTER            = 15;

    /**
     * The session lifetime for non-bots on the first write
     */
    const DEFAULT_FIRST_LIFETIME        = 600;

    /**
     * The session lifetime for bots on the first write
     */
    const DEFAULT_BOT_FIRST_LIFETIME    = 60;

    /**
     * The session lifetime for bots - shorter to prevent bots from wasting backend storage
     */
    const DEFAULT_BOT_LIFETIME          = 7200;

    /**
     * Redis backend limit
     */
    const DEFAULT_MAX_LIFETIME          = 2592000;

    /**
     * Default min lifetime
     */
    const DEFAULT_MIN_LIFETIME          = 60;

    /**
     * Default host
     */
    const DEFAULT_HOST                  = '127.0.0.1';

    /**
     * Default port
     */
    const DEFAULT_PORT                  = 6379;

    /**
     * Default database
     */
    const DEFAULT_DATABASE              = 0;

    /**
     * Default lifetime
     */
    const DEFAULT_LIFETIME              = 60;

    /**
     * @var \Credis_Client|\Credis_Cluster
     */
    protected $_redis;

    /**
     * @var bool
     */
    protected readonly bool $_usePipeline;

    /**
     * @var bool
     */
    protected readonly bool $_useCluster;

    /**
     * @var int
     */
    protected $_dbNum;

    /**
     * @var string
     */
    protected $_compressionThreshold;

    /**
     * @var string
     */
    protected $_compressionLibrary;

    /**
     * @var int
     */
    protected $_maxConcurrency;

    /**
     * Break timeout in SLEEP_TIME attempt units (preserved for subclass compatibility).
     *
     * @var int
     */
    protected $_breakAfter;

    /**
     * Fail timeout in SLEEP_TIME attempt units (preserved for subclass compatibility).
     *
     * @var int
     */
    protected $_failAfter;

    /**
     * Unrounded break timeout in seconds.
     *
     * @var float|null
     */
    protected $_breakAfterSeconds;

    /**
     * Unrounded fail timeout in seconds.
     *
     * @var float
     */
    protected $_failAfterSeconds;

    /**
     * Whether BLPOP lock-release waiting is enabled for this handler.
     * Disabled automatically if Redis/proxy permanently rejects fractional BLPOP.
     *
     * @var bool
     */
    protected $_useBlockingPop = true;

    /**
     * Whether LPUSH lock-release notifications are enabled for this handler.
     * Disabled automatically if Redis/ACL rejects LPUSH/LTRIM.
     *
     * @var bool
     */
    protected $_canNotifyLockRelease = true;

    /**
     * @var boolean
     */
    protected $_useLocking;

    /**
     * @var boolean
     */
    protected $_hasLock;

    /**
     * The (unprefixed) ID of the session last passed to read(), so close() can release its lock
     *
     * @var string|null
     */
    protected $_readSessionId;

    /**
     * Avoid infinite loops
     *
     * @var boolean
     */
    protected $_sessionWritten;

    /**
     * Set expire time based on activity
     *
     * @var int
     */
    protected $_sessionWrites;

    /**
     * TTL in milliseconds the session had before read() set its temporary expiration, and when it was measured
     * (hrtime nanoseconds), so releaseLock() can restore it. NULL when the session had no TTL.
     *
     * @var array{int, int|float}|null
     */
    protected $_ttlBeforeRead;

    /**
     * Random part of this handler's lock owner ID
     *
     * @var string|null
     */
    private $_ownerToken;

    /**
     * @var int
     */
    protected $_maxLifetime;

    /**
     * @var int
     */
    protected $_minLifetime;

    /**
     * For debug or informational purposes
     *
     * @var int
     */
    protected $failedLockAttempts = 0;

    /**
     * @var ConfigInterface
     */
    protected $config;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var int
     */
    protected $_lifeTime;

    /** @var null|array Callback method to call. It will receive 2 parameters: $userAgent, $isBot */
    static public $_botCheckCallback = null;

    /**
     * @var boolean
     */
    private $_readOnly;

    /**
     * @param ConfigInterface $config
     * @param LoggerInterface $logger
     * @param boolean $readOnly
     * @throws ConnectionFailedException
     */
    public function __construct(ConfigInterface $config, LoggerInterface $logger, $readOnly = false)
    {
        $this->config = $config;
        $this->logger = $logger;

        $this->logger->setLogLevel($this->config->getLogLevel() ?: self::DEFAULT_LOG_LEVEL);
        $timeStart = microtime(true);

        // Database config
        $host =             $this->config->getHost() ?: self::DEFAULT_HOST;
        $port =             $this->config->getPort() ?: self::DEFAULT_PORT;
        $pass =             $this->config->getPassword() ?: null;
        $username = $this->config instanceof UsernameConfigInterface ? $this->config->getUsername() : null;
        $timeout =          $this->config->getTimeout() ?: self::DEFAULT_TIMEOUT;
        $retries =          $this->config->getRetries() ?: self::DEFAULT_RETRIES;
        $persistent =       $this->config->getPersistentIdentifier() ?: '';
        $this->_dbNum =     $this->config->getDatabase() ?: self::DEFAULT_DATABASE;
        $tlsOptions = $this->config instanceof TlsOptionsConfigInterface ? $this->config->getTlsOptions() : null;

        // General config
        $this->_readOnly =              $readOnly;
        $this->_compressionThreshold =  $this->config->getCompressionThreshold() ?: self::DEFAULT_COMPRESSION_THRESHOLD;
        $this->_compressionLibrary =    $this->config->getCompressionLibrary() ?: self::DEFAULT_COMPRESSION_LIBRARY;
        $this->_maxConcurrency =        $this->config->getMaxConcurrency() ?: self::DEFAULT_MAX_CONCURRENCY;
        $this->_failAfterSeconds =      (float)($this->config->getFailAfter() ?: self::DEFAULT_FAIL_AFTER);
        $this->_maxLifetime =           $this->config->getMaxLifetime() ?: self::DEFAULT_MAX_LIFETIME;
        $this->_minLifetime =           $this->config->getMinLifetime() ?: self::DEFAULT_MIN_LIFETIME;
        $this->_useLocking =            ! $this->config->getDisableLocking();

        // An optional codec that is not installed must not take the site down: fall back to the default
        if ($this->_compressionLibrary === 'zstd' && ! function_exists('zstd_compress')) {
            $this->_log(
                sprintf("Compression library zstd is not available, using %s instead", self::DEFAULT_COMPRESSION_LIBRARY),
                LoggerInterface::WARNING
            );
            $this->_compressionLibrary = self::DEFAULT_COMPRESSION_LIBRARY;
        }

        // Keep legacy attempt-count unit on $_failAfter for subclass compatibility
        $this->_failAfter = (int) round((1000000 / self::SLEEP_TIME) * $this->_failAfterSeconds);

        // Sentinel config
        $sentinelServers =         $this->config->getSentinelServers();
        $sentinelMaster =          $this->config->getSentinelMaster();
        $sentinelVerifyMaster =    $this->config->getSentinelVerifyMaster();
        $sentinelConnectRetries =  $this->config->getSentinelConnectRetries();
        $sentinelPassword =        $this->config instanceof ConfigSentinelPasswordInterface
            ? $this->config->getSentinelPassword()
            : $pass;

        // Connect and authenticate
        if ($sentinelServers && $sentinelMaster) {
            $this->_usePipeline = true;
            $this->_useCluster = false;
            $servers = preg_split('/\s*,\s*/', trim($sentinelServers), -1, PREG_SPLIT_NO_EMPTY);
            $sentinel = NULL;
            $exception = NULL;
            for ($i = 0; $i <= $sentinelConnectRetries; $i++) // Try to connect to sentinels in round-robin fashion
            foreach ($servers as $server) {
                try {
                    $sentinelClient = new \Credis_Client($server, NULL, $timeout, $persistent);
                    $sentinelClient->forceStandalone();
                    $sentinelClient->setMaxConnectRetries(0);
                    if ($sentinelPassword) {
                        try {
                            $sentinelClient->auth($sentinelPassword);
                        } catch (\CredisException $e) {
                            // Prevent throwing exception if Sentinel has no password set (error messages are different between redis 5 and redis 6)
                            if ($e->getCode() !== 0 || (
                                strpos($e->getMessage(), 'ERR Client sent AUTH, but no password is set') === false &&
                                strpos($e->getMessage(), 'ERR AUTH <password> called without any password configured for the default user. Are you sure your configuration is correct?') === false)
                            ) {
                                throw $e;
                            }
                        }
                    }

                    $sentinel = new \Credis_Sentinel($sentinelClient);
                    $sentinel
                        ->setClientTimeout($timeout)
                        ->setClientPersistent($persistent);
                    $redisMaster = $sentinel->getMasterClient($sentinelMaster);
                    if ($pass) $redisMaster->auth($pass, $username);

                    // Verify connected server is actually master as per Sentinel client spec
                    if ($sentinelVerifyMaster) {
                        $roleData = $redisMaster->role();
                        if ( ! $roleData || $roleData[0] != 'master') {
                            usleep(100000); // Sleep 100ms and try again
                            $redisMaster = $sentinel->getMasterClient($sentinelMaster);
                            if ($pass) $redisMaster->auth($pass, $username);
                            $roleData = $redisMaster->role();
                            if ( ! $roleData || $roleData[0] != 'master') {
                                throw new \Exception('Unable to determine master redis server.');
                            }
                        }
                    }
                    if (($this->_dbNum || $persistent) && !$this->_useCluster) $redisMaster->select(0);

                    $this->_redis = $redisMaster;
                    break 2;
                } catch (\Exception $e) {
                    unset($sentinelClient);
                    $exception = $e;
                }
            }
            unset($sentinel);

            if ( ! $this->_redis) {
                throw new ConnectionFailedException('Unable to connect to a Redis: '.$exception->getMessage(), 0, $exception);
            }
        }
        else {
            if (($config instanceof ClusterConfigInterface) && ($config->isCluster())) {
                $this->_redis = new \Credis_Cluster(
                    $config->getClusterName(),
                    $config->getClusterSeeds(),
                    $timeout,
                    0,
                    $config->getClusterUsePersistentConnection(),
                    $pass,
                    $username,
                    $tlsOptions,
                );
                $this->_usePipeline = false;
                $this->_useCluster = true;
            } else {
                $this->_redis = new \Credis_Client(
                    $host,
                    $port,
                    $timeout,
                    $persistent,
                    0,
                    $pass,
                    $username,
                    $tlsOptions
                );
                $this->_usePipeline = true;
                $this->_useCluster = false;
            }
            $this->_redis->setMaxConnectRetries($retries);
            if ($this->hasConnection() == false) {
                throw new ConnectionFailedException('Unable to connect to Redis');
            }
        }
        // Destructor order cannot be predicted
        $this->_redis->setCloseOnDestruct(false);
        if ($this->_useCluster) {
            $this->_log(
                sprintf(
                    "%s initialized for connection to %s after %.5f seconds",
                    get_class($this),
                    (!empty($this->_redis->getClusterSeeds())) ?
                        var_export($this->_redis->getClusterSeeds(), true) : $this->_redis->getClusterName(),
                    (microtime(true) - $timeStart)
                )
            );
        } else {
            $this->_log(
                sprintf(
                    "%s initialized for connection to %s:%s after %.5f seconds",
                    get_class($this),
                    $this->_redis->getHost(),
                    $this->_redis->getPort(),
                    (microtime(true) - $timeStart)
                )
            );
        }
    }

    /**
     * Open session
     *
     * @param string $savePath ignored
     * @param string $sessionName ignored
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    #[\ReturnTypeWillChange]
    public function open($savePath, $sessionName)
    {
        return true;
    }

    /**
     * @param $msg
     * @param $level
     */
    protected function _log($msg, $level = LoggerInterface::DEBUG)
    {
        $this->logger->log("{$this->_getPid()}: $msg", $level);
    }

    /**
     * Check Redis connection
     *
     * @return bool
     */
    protected function hasConnection()
    {
        try {
            $this->_redis->connect();
            $this->_log("Connected to Redis");
            return true;
        } catch (\Exception $e) {
            $this->logger->logException($e);
            $this->_log('Unable to connect to Redis');
            return false;
        }
    }

    /**
     * Set/unset read only flag
     *
     * @param boolean $readOnly
     * @return self
     */
    public function setReadOnly($readOnly)
    {
        $this->_readOnly = $readOnly;

        return $this;
    }

    /**
     * Get elapsed-time clock in seconds.
     *
     * @return float
     */
    protected function _monotonicTime()
    {
        $time = hrtime(true);
        return $time === false ? microtime(true) : (float) ($time / 1000000000);
    }

    /**
     * Key used for LPUSH/BLPOP lock-release wakeups for a prefixed session key.
     *
     * @param string $sessionId Prefixed session ID
     * @return string
     */
    protected function _getWakeKey($sessionId)
    {
        if (strpos($sessionId, self::SESSION_PREFIX) === 0) {
            $sessionId = substr($sessionId, strlen(self::SESSION_PREFIX));
        }
        return self::WAKE_PREFIX . $sessionId;
    }

    /**
     * Whether fractional-timeout BLPOP can be used safely on this client.
     * phpredis < 6.0 truncates float timeouts to int 0 (infinite block), so we skip BLPOP there.
     *
     * @return bool
     */
    protected function _canUseBlockingPop()
    {
        if (!$this->_useBlockingPop) {
            return false;
        }
        if (extension_loaded('redis') && version_compare((string) phpversion('redis'), '6.0.0', '<')) {
            return false;
        }
        return true;
    }

    /**
     * Clear any sticky phpredis lastError after a failed non-critical command (such as pipelined
     * LPUSH or BLPOP) so Credis_Client does not re-throw it on the next unrelated Redis call.
     */
    protected function _clearPhpRedisLastError()
    {
        if (!extension_loaded('redis') || !($this->_redis instanceof \Credis_Client)) {
            return;
        }
        try {
            $prop = new \ReflectionProperty(\Credis_Client::class, 'redis');
            $prop->setAccessible(true);
            $inner = $prop->getValue($this->_redis);
            if (($inner instanceof \Redis || $inner instanceof \RedisCluster) && method_exists($inner, 'clearLastError')) {
                $inner->clearLastError();
            }
        } catch (\Throwable $ignored) {
            // Never let error-state cleanup interfere with session operations
        }
    }

    /**
     * Check whether lock/wait counts indicate any waiting process.
     *
     * @param mixed $lock
     * @param mixed $wait
     * @return bool
     */
    protected function _hasWaiters($lock, $wait)
    {
        return (int) $lock > 1 || (int) $wait > 0;
    }

    /**
     * Signal one waiting process that the lock on $sessionId has been released.
     * Bounded to a single token with a short TTL so an unconsumed signal never accumulates.
     * Sets EXPIRE before LTRIM so a failed LTRIM in non-pipelined Cluster mode cannot leak a TTL-less key.
     *
     * @param string $sessionId Prefixed session ID
     */
    protected function _notifyLockReleased($sessionId)
    {
        if (!$this->_canNotifyLockRelease) {
            return;
        }
        $wakeKey = $this->_getWakeKey($sessionId);
        try {
            if ($this->_usePipeline) {
                $this->_redis->pipeline();
            }
            $this->_redis->lPush($wakeKey, '1');
            $this->_redis->expire($wakeKey, self::WAKE_TTL);
            $this->_redis->lTrim($wakeKey, 0, 0);
            if ($this->_usePipeline) {
                $result = $this->_redis->exec();
                // Skip $result[1] (EXPIRE), which returns 0/false if a waiter already popped and deleted the list
                $failed = !is_array($result)
                    || !array_key_exists(0, $result) || $result[0] === false
                    || (array_key_exists(2, $result) && $result[2] === false);
                if ($failed) {
                    $this->_clearPhpRedisLastError();
                    $this->_canNotifyLockRelease = false;
                    $this->_log(
                        sprintf("Unable to notify lock waiters for ID %s; disabling wake notifications for this handler", $sessionId),
                        LoggerInterface::NOTICE
                    );
                }
            }
        } catch (\Exception $e) {
            $this->_clearPhpRedisLastError();
            $isPermanent = $e->getCode() === 0
                && preg_match('/^(ERR unknown command|NOPERM|ERR .*not supported)/i', $e->getMessage());
            if ($isPermanent) {
                $this->_canNotifyLockRelease = false;
            }
            $this->_log(
                sprintf("Unable to notify lock waiters for ID %s: %s", $sessionId, $e->getMessage()),
                $isPermanent ? LoggerInterface::NOTICE : LoggerInterface::WARNING
            );
        }
    }

    /**
     * Wait until a lock-release notification arrives via BLPOP or $nextHeartbeat is reached.
     *
     * Shortens the BLPOP timeout by $blpopMargin so Redis serverCron jitter (up to 100ms at
     * default hz=10) cannot push a heartbeat past the 500ms/510ms zombie-waiter window, then
     * finishes any remaining tail with usleep(). Falls back transparently to usleep() when
     * phpredis < 6.0 or when Redis/proxy rejects BLPOP.
     *
     * @param string $sessionId Prefixed session ID
     * @param float $nextHeartbeat Monotonic deadline for the next heartbeat attempt
     * @param float $blpopMargin Adaptive cron-jitter margin in seconds
     * @return bool True if woken early by a release signal, false if $nextHeartbeat was reached
     */
    protected function _waitForLockRelease($sessionId, $nextHeartbeat, &$blpopMargin)
    {
        $now = $this->_monotonicTime();
        $remaining = $nextHeartbeat - $now;
        if ($remaining <= 0) {
            return false;
        }

        if ($this->_canUseBlockingPop() && $remaining > $blpopMargin + self::BLPOP_MIN_TIMEOUT) {
            $blpopTimeout = round($remaining - $blpopMargin, 3);
            try {
                $woke = $this->_redis->blPop($this->_getWakeKey($sessionId), $blpopTimeout);
                if (!empty($woke)) {
                    return true;
                }
                $overshoot = ($this->_monotonicTime() - $now) - $blpopTimeout;
                if ($overshoot > $blpopMargin) {
                    $blpopMargin = min(self::BLPOP_MAX_MARGIN, $overshoot + 0.01);
                }
            } catch (\Exception $e) {
                $this->_clearPhpRedisLastError();
                $isPermanent = $e->getCode() === 0
                    && preg_match('/^(ERR unknown command|ERR timeout is not an integer|NOPERM|ERR .*not supported)/i', $e->getMessage());
                if ($isPermanent) {
                    $this->_useBlockingPop = false;
                }
                $this->_log(
                    sprintf("Unable to wait for lock with BLPOP, falling back to sleep: %s", $e->getMessage()),
                    $isPermanent ? LoggerInterface::NOTICE : LoggerInterface::WARNING
                );
            }
        }

        $remaining = $nextHeartbeat - $this->_monotonicTime();
        if ($remaining > 0) {
            usleep((int) ceil($remaining * 1000000));
        }

        return false;
    }

    /**
     * Fetch session data
     *
     * @param string $sessionId
     * @return string
     * @throws ConcurrentConnectionsExceededException
     */
    #[\ReturnTypeWillChange]
    public function read($sessionId)
    {
        // Get lock on session. Increment the "lock" field and if the new value is 1, we have the lock.
        // close() may only act on the lock this read takes, not on one left over from an earlier request
        $this->_readSessionId = $sessionId;
        $this->_hasLock = false;
        $this->_ttlBeforeRead = null;
        $sessionId = self::SESSION_PREFIX.$sessionId;
        $tries = $waiting = $lock = 0;
        $lockPid = $oldLockPid = null;
        $breakAfter = $this->_getBreakAfterSeconds();
        $failAfter = $this->_getFailAfterSeconds();
        $this->_log(sprintf("Attempting to take lock on ID %s", $sessionId));

        if (!$this->_useCluster) $this->_redis->select($this->_dbNum);

        $timeStart = $this->_monotonicTime();
        $deadline = $timeStart + $breakAfter + $failAfter;
        $holderSince = $timeStart; // Updated to the first failed lock attempt below
        $heartbeats = $heartbeatLock = 0;
        $heartbeatWindowValid = false;
        $nextHeartbeat = $timeStart;
        $blpopMargin = self::BLPOP_TIMEOUT_MARGIN;
        while ($this->_useLocking && !$this->_readOnly)
        {
            $released = false;
            while ($this->_monotonicTime() < $nextHeartbeat) {
                $released = $this->_waitForLockRelease($sessionId, $nextHeartbeat, $blpopMargin);
                if ($released) {
                    break;
                }
            }
            $isHeartbeat = $this->_monotonicTime() >= $nextHeartbeat;

            // Increment lock value for this session and retrieve the new value
            $oldLock = $lock;
            $lock = $this->_redis->hIncrBy($sessionId, 'lock', 1);

            // Sample holder pid on every failed heartbeat so non-recipient waiters detect handoffs
            // even when an early retry masks a counter reset.
            if ($isHeartbeat && $lock != 1) {
                $lockPid = $this->_redis->hGet($sessionId, 'pid');
            }

            $now = $this->_monotonicTime();
            $pidChanged = $isHeartbeat && $oldLockPid !== null && $lockPid != $oldLockPid;

            if ($released) {
                if ($lock <= $oldLock) {
                    // Counter actually reset on release/handoff: invalidate the current zombie window.
                    $heartbeatWindowValid = false;
                } elseif (!$isHeartbeat) {
                    // Stale wake token (counter did not reset): account for our extra increment so
                    // heartbeat 1 can still reclaim leaked wait slots before overload enforcement.
                    $heartbeatLock++;
                }
            }

            if ($isHeartbeat) {
                $oldHeartbeatLock = $heartbeatLock;
                $checkZombies = $heartbeatWindowValid && !$pidChanged && $heartbeats % self::DETECT_ZOMBIES == 1;
                $heartbeatLock = $lock;
                $heartbeatWindowValid = true;
            }

            // Start waiting for the current holder on the first failed attempt, and restart whenever
            // the holder changes or a release/counter reset is observed.
            if ($tries === 0 || $released || $lock <= $oldLock || $pidChanged) {
                $holderSince = $now;
            }

            // If we got the lock, update with our pid and reset lock and expiration
            $gotLock = $lock == 1; // We actually do have the lock
            if ( ! $gotLock && $isHeartbeat
                && $now < $deadline                     // Do not break a lock after the total break_after + fail_after budget expired
                && $now - $holderSince >= $breakAfter   // We are done waiting and want to start trying to break it
                && $oldLockPid !== null                 // Require a previous heartbeat's observation
                && $oldLockPid == $lockPid              // Nobody else got the lock while we were waiting
            ) {
                // Take the lock over only if it is still held by the process we waited for
                $gotLock = $this->_breakLock($sessionId, $lockPid);
            }
            if ($gotLock) {
                $this->_hasLock = true;
                break;
            }

            $tries++;
            if (!$isHeartbeat) {
                continue;
            }

            // Otherwise, add to "wait" counter and continue
            if ( ! $waiting) {
                $i = 0;
                do {
                    $waiting = $this->_redis->hIncrBy($sessionId, 'wait', 1);
                } while (++$i < $this->_maxConcurrency && $waiting < 1);
            }

            // Handle overloaded sessions
            else {
                // Detect broken sessions (e.g. caused by fatal errors)
                if ($checkZombies) {
                    // Lock shouldn't be less than old lock (another process broke the lock)
                    if ($lock > $oldHeartbeatLock
                        // Only consecutive heartbeats without a reset or holder change define this window.
                        && $lock + 1 < $oldHeartbeatLock + $waiting
                    ) {
                        // Reset session to fresh state
                        $this->_log(
                            sprintf(
                                "Detected zombie waiter after %.5f seconds for ID %s (%d waiting)",
                                ($this->_monotonicTime() - $timeStart),
                                $sessionId, $waiting
                            ),
                            LoggerInterface::INFO
                        );
                        $waiting = $this->_redis->hIncrBy($sessionId, 'wait', -1);
                        $heartbeatWindowValid = false; // Do not repeat this check on the immediate retry.
                        continue;
                    }
                }

                // Limit concurrent lock waiters to prevent server resource hogging
                if ($waiting >= $this->_maxConcurrency) {
                    // Overloaded sessions get 503 errors
                    $this->_sessionWritten = true; // Prevent session from getting written
                    try {
                        $this->_redis->hIncrBy($sessionId, 'wait', -1);
                        $sessionInfo = $this->_redis->hMGet($sessionId, ['writes','req']);
                    } catch (\Exception $e) {
                        $this->_log("$e", LoggerInterface::WARNING);
                    }
                    $this->_log(
                        sprintf(
                            'Session concurrency exceeded for ID %s; displaying HTTP 503 (%s waiting, %s total '
                            . 'requests) - Locked URL: %s',
                            $sessionId,
                            $waiting,
                            isset($sessionInfo['writes']) ? $sessionInfo['writes'] : '-',
                            isset($sessionInfo['req']) ? $sessionInfo['req'] : '-'
                        ),
                        LoggerInterface::WARNING
                    );
                    throw new ConcurrentConnectionsExceededException();
                }
            }

            $heartbeats++;
            $oldLockPid = $lockPid;
            $sleepTime = self::SLEEP_TIME;

            // Detect dead lock waiters
            if ($heartbeats % self::DETECT_ZOMBIES == 1) {
                $sleepTime += 10000; // sleep + 0.01 seconds before the zombie-waiter check
            }
            // Detect dead lock holder every 20 heartbeats (only works on same node as lock holder)
            if ($heartbeats % self::DETECT_ZOMBIES == 0 && $this->_monotonicTime() < $deadline) {
                $this->_log(
                    sprintf(
                        "Checking for zombies after %.5f seconds of waiting...", ($this->_monotonicTime() - $timeStart)
                    )
                );

                $pid = $this->_redis->hGet($sessionId, 'pid');
                if ($pid && ! $this->_pidExists($pid)) {
                    $this->_log(
                        sprintf(
                            "Detected zombie process (%s) for %s (%s waiting)",
                            $pid, $sessionId, $waiting
                        ),
                        LoggerInterface::INFO
                    );
                    // Take the lock over from the dead process, unless another waiter or a new request got it first
                    if ($this->_breakLock($sessionId, $pid)) {
                        $this->_hasLock = true;
                        break;
                    }
                }
            }
            // Timeout
            if ($this->_monotonicTime() >= $deadline) {
                $this->_hasLock = false;
                $this->_log(
                    sprintf(
                        'Giving up on read lock for ID %s after %.5f seconds (%d attempts)',
                        $sessionId,
                        ($this->_monotonicTime() - $timeStart),
                        $tries
                    ),
                    LoggerInterface::NOTICE
                );
                break;
            }
            else {
                $this->_log(
                    sprintf(
                        "Waiting %.2f seconds for lock on ID %s (%d tries, lock pid is %s, %.5f seconds elapsed)",
                        $sleepTime / 1000000,
                        $sessionId,
                        $tries,
                        $lockPid,
                        ($this->_monotonicTime() - $timeStart)
                    )
                );
                $nextHeartbeat = $this->_monotonicTime() + $sleepTime / 1000000;
                if ($nextHeartbeat > $deadline) {
                    $nextHeartbeat = $deadline;
                    $heartbeatWindowValid = false; // Shortened final window must not evict live wait slots.
                }
            }
        }
        $this->failedLockAttempts = $tries;

        // Session can be read even if it was not locked by this pid!
        $timeStart2 = microtime(true);
        list($sessionData, $sessionWrites) = array_values($this->_redis->hMGet($sessionId, array('data','writes')));
        $this->_log(sprintf("Data read for ID %s in %.5f seconds", $sessionId, (microtime(true) - $timeStart2)));
        $this->_sessionWrites = (int) $sessionWrites;

        // This process is no longer waiting for a lock
        if ($tries > 0) {
            $this->_redis->hIncrBy($sessionId, 'wait', -1);
        }

        // This process has the lock, save the pid
        if ($this->_hasLock) {
            // A lock that was taken over has already been published atomically by _breakLock()
            $setData = $lock == 1 ? array('pid' => $this->_getPid(), 'lock' => 1) : array();

            // Save request data in session so if a lock is broken we can know which page it was for debugging
            if (empty($_SERVER['REQUEST_METHOD'])) {
                $setData['req'] = @$_SERVER['SCRIPT_NAME'];
            } else {
                $setData['req'] = $_SERVER['REQUEST_METHOD']." ".@$_SERVER['SERVER_NAME'].@$_SERVER['REQUEST_URI'];
            }
            if ($lock != 1) {
                $this->_log(
                    sprintf(
                        "Successfully broke lock for ID %s after %.5f seconds (%d attempts). Lock: %d\nLast request of "
                            . "broken lock: %s",
                        $sessionId,
                        ($this->_monotonicTime() - $timeStart),
                        $tries,
                        $lock,
                        $this->_redis->hGet($sessionId, 'req')
                    ),
                    LoggerInterface::INFO
                );
            }
        }
        if ($this->_usePipeline) {
            // Set session data and expiration
            $this->_redis->pipeline();
        }
        $replies = 0;
        if ( ! empty($setData)) {
            $this->_redis->hMSet($sessionId, $setData);
            $replies++;
        }
        // Remember the TTL so releaseLock() can restore it
        $ttl = $this->_hasLock ? $this->_redis->pTtl($sessionId) : null;
        $this->_redis->expire($sessionId, 3600*6); // Expiration will be set to correct value when session is written
        if ($this->_usePipeline) {
            $result = $this->_redis->exec();
            if ($this->_hasLock) {
                $ttl = $result[$replies];
            }
        }
        $this->_ttlBeforeRead = $ttl > 0 ? array((int) $ttl, hrtime(true)) : null;
        // Reset flag in case of multiple session read/write operations
        $this->_sessionWritten = false;
        return $sessionData ? (string) $this->_decodeData($sessionData) : '';
    }

    /**
     * Update session
     *
     * @param string $sessionId
     * @param string $sessionData
     * @return boolean
     */
    #[\ReturnTypeWillChange]
    public function write($sessionId, $sessionData)
    {
        if ($this->_sessionWritten || $this->_readOnly) {
            $this->_log(sprintf(($this->_sessionWritten ? "Repeated" : "Read-only") . " session write detected; skipping for ID %s", $sessionId));
            return true;
        }
        $this->_sessionWritten = true;
        $timeStart = microtime(true);

        // Do not overwrite the session if it is locked by another pid
        try {
            if ($this->_dbNum && !$this->_useCluster) $this->_redis->select($this->_dbNum);  // Prevent conflicts with other connections?

            if ( ! $this->_useLocking
                || ( ! ($pid = $this->_redis->hGet('sess_'.$sessionId, 'pid')) || $pid == $this->_getPid())
            ) {
                $this->_writeRawSession($sessionId, $sessionData, $this->getLifeTime());
                $this->_log(sprintf("Data written to ID %s in %.5f seconds", $sessionId, (microtime(true) - $timeStart)));

            }
            else {
                if ($this->_hasLock) {
                    $this->_log(sprintf("Did not write session for ID %s: another process took the lock.",
                        $sessionId
                    ), LoggerInterface::WARNING);
                } else {
                    $this->_log(sprintf("Did not write session for ID %s: unable to acquire lock.",
                        $sessionId
                    ), LoggerInterface::WARNING);
                }
            }
        }
        catch(\Exception $e) {
            $this->logger->logException($e);
            return false;
        }
        return true;
    }

    /**
     * Take over a lock whose holder we waited for, atomically. When Redis scripting is available the lock is only
     * taken if its recorded holder is still the observed one and the lock is still held, so a holder that finished
     * in the meantime, or a request that has since taken the lock and published itself as holder, is not displaced.
     * Without scripting (an unknown or forbidden EVAL) the lock is taken over unconditionally, as before. Any other
     * error leaves the outcome unknown, so the lock is not taken and the caller keeps waiting.
     *
     * @param string $sessionId Prefixed session ID
     * @param string|false|null $observedPid The pid recorded as the lock holder when we decided to break it
     * @return boolean Whether this handler now owns the lock
     */
    protected function _breakLock($sessionId, $observedPid)
    {
        $script = <<<'LUA'
if (redis.call('HGET', KEYS[1], 'pid') or '') == ARGV[1]
    and tonumber(redis.call('HGET', KEYS[1], 'lock') or '0') > 1 then
    redis.call('HSET', KEYS[1], 'pid', ARGV[2])
    redis.call('HSET', KEYS[1], 'lock', 1)
    return 1
end
return 0
LUA;
        try {
            return (bool) $this->_redis->eval(
                $script,
                array($sessionId),
                array((string) $observedPid, $this->_getPid())
            );
        } catch (\Exception $e) {
            $this->_log("Unable to break lock atomically: $e", LoggerInterface::WARNING);
            // Only a server that refuses scripting justifies the unconditional takeover; a timeout or a lost reply
            // does not say whether the script ran
            if ($e->getCode() === 0 && preg_match('/^(ERR unknown command|NOPERM)/', $e->getMessage())) {
                $this->_redis->hMSet($sessionId, array('pid' => $this->_getPid(), 'lock' => 1));
                return true;
            }
            return false;
        }
    }

    /**
     * Release an owned lock without writing data or changing the session lifetime: the TTL the session had
     * before read() is restored, less the time elapsed since. Further writes are skipped until the next read.
     *
     * @param string $sessionId
     * @return boolean Whether this process released the lock
     */
    public function releaseLock($sessionId)
    {
        if ( ! $this->_hasLock || $this->_sessionWritten) {
            return false;
        }

        // 0 keeps read()'s temporary expiration (session had no TTL before read());
        // -1 unlinks a session whose original TTL already elapsed so immediate wakeups cannot revive it.
        $ttl = 0;
        if ($this->_ttlBeforeRead) {
            list($ttlBeforeRead, $readAt) = $this->_ttlBeforeRead;
            $remaining = $ttlBeforeRead - (int) ((hrtime(true) - $readAt) / 1000000);
            $ttl = $remaining > 0 ? $remaining : -1;
        }

        try {
            if ( ! $this->_useCluster) $this->_redis->select($this->_dbNum);
            $script = <<<'LUA'
if redis.call('HGET', KEYS[1], 'pid') == ARGV[1] then
    local lock = tonumber(redis.call('HGET', KEYS[1], 'lock') or '0')
    local wait = tonumber(redis.call('HGET', KEYS[1], 'wait') or '0')
    local ttl = tonumber(ARGV[2])
    if ttl < 0 then
        if wait > 0 then
            redis.call('HDEL', KEYS[1], 'data', 'writes', 'pid', 'req')
            redis.call('HSET', KEYS[1], 'lock', 0)
            redis.call('EXPIRE', KEYS[1], 60)
            return 2
        end
        redis.call('UNLINK', KEYS[1])
        if lock > 1 then
            return 2
        end
        return 1
    end
    redis.call('HSET', KEYS[1], 'lock', 0)
    if ttl > 0 then
        redis.call('PEXPIRE', KEYS[1], ttl)
    end
    if lock > 1 or wait > 0 then
        return 2
    end
    return 1
end
return 0
LUA;
            $prefixedId = self::SESSION_PREFIX.$sessionId;
            $result = (int) $this->_redis->eval(
                $script,
                array($prefixedId),
                array($this->_getPid(), $ttl)
            );
            $this->_hasLock = false;
            $this->_sessionWritten = true;
            if ($result === 2) {
                $this->_notifyLockReleased($prefixedId);
            }
            return $result > 0;
        } catch (\Exception $e) {
            $this->logger->logException($e);
            return false;
        }
    }

    /**
     * Destroy session
     *
     * @param string $sessionId
     * @return boolean
     */
    #[\ReturnTypeWillChange]
    public function destroy($sessionId)
    {
        $this->_log(sprintf("Destroying ID %s", $sessionId));
        if ($sessionId === $this->_readSessionId) {
            $this->_hasLock = false; // Nothing left to release at close()
        }
        $prefixedId = self::SESSION_PREFIX.$sessionId;
        if (!$this->_useLocking) {
            if ($this->_usePipeline) {
                $this->_redis->pipeline();
            }
            if ($this->_dbNum && !$this->_useCluster) {
                $this->_redis->select($this->_dbNum);
            }
            $this->_redis->unlink($prefixedId);
            if ($this->_usePipeline) {
                $this->_redis->exec();
            }
            return true;
        }

        if ($this->_dbNum && !$this->_useCluster) {
            $this->_redis->select($this->_dbNum);
        }
        // When waiters are queued, clear session fields and reset lock=0 while preserving the wait counter
        // so every blocked waiter drains in FIFO order instead of driving wait negative and stalling.
        $script = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 0 then
    return 0
end
local lock = tonumber(redis.call('HGET', KEYS[1], 'lock') or '0')
local wait = tonumber(redis.call('HGET', KEYS[1], 'wait') or '0')
if wait > 0 then
    redis.call('HDEL', KEYS[1], 'data', 'writes', 'pid', 'req')
    redis.call('HSET', KEYS[1], 'lock', 0)
    redis.call('EXPIRE', KEYS[1], 60)
    return 2
end
redis.call('UNLINK', KEYS[1])
if lock > 1 then
    return 2
end
return 1
LUA;
        $shouldNotify = false;
        try {
            $shouldNotify = (int) $this->_redis->eval($script, array($prefixedId), array()) === 2;
        } catch (\Exception $e) {
            if ($e->getCode() === 0 && preg_match('/^(ERR unknown command|NOPERM)/', $e->getMessage())) {
                $this->_clearPhpRedisLastError();
                $lockVal = $waitVal = 0;
                $unlinked = false;
                if ($this->_usePipeline) {
                    $this->_redis->pipeline();
                    // Separate HGET commands avoid standalone Credis TypeError on failed pipelined HMGET
                    $this->_redis->hGet($prefixedId, 'lock');
                    $this->_redis->hGet($prefixedId, 'wait');
                    $this->_redis->unlink($prefixedId);
                    $result = $this->_redis->exec();
                    if (is_array($result)) {
                        $lockVal = array_key_exists(0, $result) ? $result[0] : 0;
                        $waitVal = array_key_exists(1, $result) ? $result[1] : 0;
                        $unlinked = array_key_exists(2, $result) ? $result[2] : false;
                    }
                } else {
                    $lockVal = $this->_redis->hGet($prefixedId, 'lock');
                    $waitVal = $this->_redis->hGet($prefixedId, 'wait');
                    $unlinked = $this->_redis->unlink($prefixedId);
                }
                $shouldNotify = $unlinked !== false && (int) $unlinked > 0 && $this->_hasWaiters($lockVal, $waitVal);
            } else {
                throw $e;
            }
        }
        if ($shouldNotify) {
            $this->_notifyLockReleased($prefixedId);
        }
        return true;
    }

    /**
     * Release the lock if the session was read but never written (e.g. read_and_close, session_abort()),
     * then close the connection. Overridden to prevent calling getLifeTime at shutdown.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function close()
    {
        if ($this->_redis && $this->_hasLock && ! $this->_sessionWritten && $this->_readSessionId !== null) {
            $this->releaseLock($this->_readSessionId);
        }
        $this->_log("Closing connection");
        if ($this->_redis) $this->_redis->close();
        return true;
    }

    /**
     * Garbage collection
     *
     * @param int $maxLifeTime ignored
     * @return boolean
     */
    #[\ReturnTypeWillChange]
    public function gc($maxLifeTime)
    {
        return true;
    }

    /**
     * Get the number of failed lock attempts
     *
     * @return int
     */
    public function getFailedLockAttempts()
    {
        return $this->failedLockAttempts;
    }

    static public function isBotAgent($userAgent)
    {
        $isBot = !$userAgent || preg_match(self::BOT_REGEX, $userAgent);

        if (is_array(self::$_botCheckCallback) && isset(self::$_botCheckCallback[0]) && self::$_botCheckCallback[1] && method_exists(self::$_botCheckCallback[0], self::$_botCheckCallback[1])) {
            $isBot = (bool) call_user_func_array(self::$_botCheckCallback, [$userAgent, $isBot]);
        }

        return $isBot;
    }

    /**
     * Get lock lifetime
     *
     * @return int|mixed
     */
    protected function getLifeTime()
    {
        if (is_null($this->_lifeTime)) {
            $lifeTime = null;

            // Detect bots by user agent
            $botLifetime = is_null($this->config->getBotLifetime()) ? self::DEFAULT_BOT_LIFETIME : $this->config->getBotLifetime();
            if ($botLifetime) {
                $userAgent = empty($_SERVER['HTTP_USER_AGENT']) ? false : $_SERVER['HTTP_USER_AGENT'];
                if (self::isBotAgent($userAgent)) {
                    $this->_log(sprintf("Bot detected for user agent: %s", $userAgent));
                    $botFirstLifetime = is_null($this->config->getBotFirstLifetime()) ? self::DEFAULT_BOT_FIRST_LIFETIME : $this->config->getBotFirstLifetime();
                    if ($this->_sessionWrites <= 1 && $botFirstLifetime) {
                        $lifeTime = $botFirstLifetime * (1+$this->_sessionWrites);
                    } else {
                        $lifeTime = $botLifetime;
                    }
                }
            }

            // Use different lifetime for first write
            if ($lifeTime === null && $this->_sessionWrites <= 1) {
                $firstLifetime = is_null($this->config->getFirstLifetime()) ? self::DEFAULT_FIRST_LIFETIME : $this->config->getFirstLifetime();
                if ($firstLifetime) {
                    $lifeTime = $firstLifetime * (1+$this->_sessionWrites);
                }
            }

            // Neither bot nor first write
            if ($lifeTime === null) {
                $lifeTime = $this->config->getLifetime();
            }

            $this->_lifeTime = $lifeTime;
            if ($this->_lifeTime < $this->_minLifetime) {
                $this->_lifeTime = $this->_minLifetime;
            }
            if ($this->_lifeTime > $this->_maxLifetime) {
                $this->_lifeTime = $this->_maxLifetime;
            }
        }
        return $this->_lifeTime;
    }

    /**
     * Encode data
     *
     * @param string $data
     * @return string
     */
    protected function _encodeData($data)
    {
        $originalDataSize = strlen($data);
        if ($this->_compressionThreshold > 0 && $this->_compressionLibrary != 'none' && $originalDataSize >= $this->_compressionThreshold) {
            $this->_log(sprintf("Compressing %s bytes with %s", $originalDataSize,$this->_compressionLibrary));
            $timeStart = microtime(true);
            $prefix = ':'.substr($this->_compressionLibrary,0,2).':';
            $compressedData = false;
            switch($this->_compressionLibrary) {
                case 'snappy': $compressedData = snappy_compress($data); break;
                case 'lzf':    $compressedData = lzf_compress($data); break;
                case 'lz4':    $compressedData = lz4_compress($data); $prefix = ':l4:'; break;
                case 'zstd':   $compressedData = zstd_compress($data); break;
                case 'gzip':   $compressedData = gzcompress($data, 1); break;
            }
            if ($compressedData) {
                $data = $prefix.$compressedData;
                $this->_log(
                    sprintf(
                        "Data compressed by %.1f percent in %.5f seconds",
                        ($originalDataSize == 0 ? 0 : (100 - (strlen($data) / $originalDataSize * 100))),
                        (microtime(true) - $timeStart)
                    )
                );
            } else {
                $this->_log(
                    sprintf("Could not compress session data using %s", $this->_compressionLibrary),
                    LoggerInterface::WARNING
                );
            }
        }
        return $data;
    }

    /**
     * Decode data
     *
     * @param string $data
     * @return string
     */
    protected function _decodeData($data)
    {
        switch (substr($data,0,4)) {
            // asking the data which library it uses allows for transparent changes of libraries
            case ':sn:': $data = snappy_uncompress(substr($data,4)); break;
            case ':lz:': $data = lzf_decompress(substr($data,4)); break;
            case ':l4:': $data = lz4_uncompress(substr($data,4)); break;
            case ':zs:': $data = $this->_decodeZstd($data); break;
            case ':gz:': $data = gzuncompress(substr($data,4)); break;
        }
        return $data;
    }

    /**
     * Decode a ':zs:' record. Before zstd was supported a site that configured it stored the prefix in front of
     * uncompressed data, so only a payload that starts with a zstd frame is decompressed.
     *
     * @param string $data Stored data including the 4 byte prefix
     * @return string
     */
    protected function _decodeZstd($data)
    {
        $payload = substr($data, 4);
        if (strncmp($payload, "\x28\xB5\x2F\xFD", 4) !== 0) {
            return $payload;
        }
        if ( ! function_exists('zstd_uncompress')) {
            $this->_log(
                'Session data is compressed with zstd but the zstd extension is not loaded; starting an empty session',
                LoggerInterface::ERROR
            );
            return '';
        }
        return zstd_uncompress($payload);
    }

    /**
     * Write session data to Redis
     *
     * @param $id
     * @param $data
     * @param $lifetime
     * @throws \Exception
     */
    protected function _writeRawSession($id, $data, $lifetime)
    {
        $sessionId = self::SESSION_PREFIX . $id;
        $encodedData = $this->_encodeData($data);
        $ttl = min((int)$lifetime, (int)$this->_maxLifetime);
        $shouldNotify = false;

        if ($this->_usePipeline) {
            $this->_redis->pipeline();
            $replies = 0;
            if (!$this->_useCluster) {
                $this->_redis->select($this->_dbNum);
                $replies++;
            }
            if ($this->_useLocking) {
                // Use separate HGET commands in pipelines (standalone Credis throws TypeError on failed pipelined HMGET)
                $this->_redis->hGet($sessionId, 'lock');
                $this->_redis->hGet($sessionId, 'wait');
                $lockIdx = $replies++;
                $waitIdx = $replies++;
            }
            $this->_redis->hMSet($sessionId, array(
                'data' => $encodedData,
                'lock' => 0, // 0 so that next lock attempt will get 1
            ));
            $hMSetIdx = $replies;
            $this->_redis->hIncrBy($sessionId, 'writes', 1);
            $this->_redis->expire($sessionId, $ttl);
            $result = $this->_redis->exec();
            if ($this->_useLocking && is_array($result)) {
                $mutated = array_key_exists($hMSetIdx, $result) && $result[$hMSetIdx] !== false;
                $lockVal = array_key_exists($lockIdx, $result) ? $result[$lockIdx] : 0;
                $waitVal = array_key_exists($waitIdx, $result) ? $result[$waitIdx] : 0;
                $shouldNotify = $mutated && $this->_hasWaiters($lockVal, $waitVal);
            }
        } else {
            if (!$this->_useCluster) {
                $this->_redis->select($this->_dbNum);
            }
            if ($this->_useLocking) {
                $script = <<<'LUA'
local lock = tonumber(redis.call('HGET', KEYS[1], 'lock') or '0')
local wait = tonumber(redis.call('HGET', KEYS[1], 'wait') or '0')
redis.call('HMSET', KEYS[1], 'data', ARGV[1], 'lock', 0)
redis.call('HINCRBY', KEYS[1], 'writes', 1)
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
if lock > 1 or wait > 0 then
    return 2
end
return 1
LUA;
                try {
                    $res = (int) $this->_redis->eval($script, array($sessionId), array($encodedData, $ttl));
                    $shouldNotify = $res === 2;
                } catch (\Exception $e) {
                    if ($e->getCode() === 0 && preg_match('/^(ERR unknown command|NOPERM)/', $e->getMessage())) {
                        $this->_clearPhpRedisLastError();
                        $lockVal = $this->_redis->hGet($sessionId, 'lock');
                        $waitVal = $this->_redis->hGet($sessionId, 'wait');
                        $mutated = $this->_redis->hMSet($sessionId, array(
                            'data' => $encodedData,
                            'lock' => 0,
                        ));
                        $this->_redis->hIncrBy($sessionId, 'writes', 1);
                        $this->_redis->expire($sessionId, $ttl);
                        $shouldNotify = $mutated !== false && $this->_hasWaiters($lockVal, $waitVal);
                    } else {
                        throw $e;
                    }
                }
            } else {
                $this->_redis->hMSet($sessionId, array(
                    'data' => $encodedData,
                    'lock' => 0,
                ));
                $this->_redis->hIncrBy($sessionId, 'writes', 1);
                $this->_redis->expire($sessionId, $ttl);
            }
        }

        if ($shouldNotify) {
            $this->_notifyLockReleased($sessionId);
        }
    }

    /**
     * Get the lock owner ID of this handler: "host|pid|token".
     *
     * Host and process ID let a waiter on the same host detect a dead lock holder. They do not identify a
     * lock owner, because one process serves concurrent requests when PHP runs in threads (FrankenPHP,
     * Apache worker and event MPMs) or coroutines (Swoole), so the token tells its handlers apart.
     *
     * @return string
     */
    protected function _getPid()
    {
        if ($this->_ownerToken === null) {
            $this->_ownerToken = bin2hex(random_bytes(6));
        }
        return gethostname().'|'.getmypid().'|'.$this->_ownerToken;
    }

    /**
     * Check if pid exists
     *
     * @param $pid
     * @return bool
     */
    protected function _pidExists($pid)
    {
        list($host,$pid) = explode('|', $pid);  // Any owner token after the process ID is not needed here
        if (PHP_OS != 'Linux' || $host != gethostname()) {
            return true;
        }
        // open_basedir can hide /proc: file_exists() then reports every live lock holder as a zombie,
        // the waiter takes the lock and the holder's session write is dropped.
        if (function_exists('posix_kill')) {
            $pid = (int)$pid;
            // Signal 0 only checks the process; EPERM (1) means it exists under another user.
            return $pid > 0 && (posix_kill($pid, 0) || posix_get_last_error() === 1);
        }
        if (!@is_dir('/proc')) {
            return true;
        }
        return @file_exists('/proc/'.$pid);
    }

    /**
     * Get break time in SLEEP_TIME attempt units, calculated later than other config settings due to
     * requiring session name to be set. Kept in attempt units for subclass compatibility.
     *
     * @return int
     */
    protected function _getBreakAfter()
    {
        // Has break after already been calculated? Only fetch from config once, then reuse variable.
        if (!$this->_breakAfter) {
            // Fetch relevant setting from config using session name
            $this->_breakAfterSeconds = (float)($this->config->getBreakAfter() ?: self::DEFAULT_BREAK_AFTER);
            // Use sleep time multiplier so break time is in seconds
            $this->_breakAfter = (int)round((1000000 / self::SLEEP_TIME) * $this->_breakAfterSeconds);
        }

        return $this->_breakAfter;
    }

    /**
     * Get break time in seconds, honoring any subclass override of _getBreakAfter() or $_breakAfter.
     *
     * @return float
     */
    protected function _getBreakAfterSeconds()
    {
        $attempts = $this->_getBreakAfter();
        if ($this->_breakAfterSeconds !== null
            && $attempts === (int) round((1000000 / self::SLEEP_TIME) * $this->_breakAfterSeconds)
        ) {
            return $this->_breakAfterSeconds;
        }
        return (float) ($attempts * (self::SLEEP_TIME / 1000000));
    }

    /**
     * Get fail time in seconds, honoring any subclass modification of $_failAfter.
     *
     * @return float
     */
    protected function _getFailAfterSeconds()
    {
        if ($this->_failAfter === (int) round((1000000 / self::SLEEP_TIME) * $this->_failAfterSeconds)) {
            return $this->_failAfterSeconds;
        }
        return (float) ($this->_failAfter * (self::SLEEP_TIME / 1000000));
    }
}
