# php-redis-session-abstract #

### A Redis-based session handler with optimistic locking. ###

#### Features: ####
- When a session's data size exceeds the compression threshold the session data will be compressed.
- Compression libraries supported are 'gzip', 'lzf', 'lz4', 'snappy', and 'zstd'.
  - Gzip is the slowest but offers the best compression ratios.
  - Lzf can be installed easily via PECL.
  - Lz4 is supported by HHVM.
  - Zstd requires the `zstd` PECL extension and generally compresses better than lzf and snappy at similar speeds.
- Compression can be enabled, disabled, or reconfigured on the fly with no loss of session data.
- Expiration is handled by Redis; no garbage collection needed.
- Logs when sessions are not written due to not having or losing their lock.
- Limits the number of concurrent lock requests.
- Detects inactive waiting processes to prevent false-positives in concurrency throttling.
- Detects crashed processes to prevent session deadlocks (Linux only).
- Gives shorter session lifetimes to bots and crawlers to reduce wasted resources.
- Locking can be disabled entirely

#### Locking Algorithm Properties: ####
- Only one process may get a write lock on a session.
- A process may lose it's lock if another process breaks it, in which case the session will not be written.
- The lock may be broken after `BREAK_AFTER` seconds and the process that gets the lock is indeterminate.
  When Redis scripting is available the takeover is atomic: it only succeeds if the lock is still held by the process
  that was waited for, so a request that has since taken the lock and published itself as holder is not displaced.
  The wait for the break timeout starts over whenever the holder changes or the lock is released and taken again.
- A lock belongs to the handler that took it, so requests served by threads or coroutines of one process
  (FrankenPHP, Apache worker and event MPMs, Swoole) cannot write or release each other's sessions.
- Contended waiters are woken promptly via a transient `sess_wake:<id>` list (`LPUSH`/`BLPOP`) whenever a holder
  writes, releases, closes, or destroys a contended session, while keeping the 500ms heartbeat cadence for zombie
  detection and rolling deploys. Prompt wakeups require Redis 6+ (with default `hz >= 10` assumed for first-window
  rolling-deploy timing) and either `phpredis` 6+ or Credis standalone; older servers, `phpredis < 6.0`, or proxies
  and ACLs that reject `BLPOP` fall back automatically to 500ms sleeps.
- Only `MAX_CONCURRENCY` processes may be waiting for a lock for the same session or else a ConcurrentConnectionsExceededException will be thrown.

### Releasing a lock without writing ###

A session that is read but not written, such as one opened with `read_and_close` or discarded with
`session_abort()`, has its lock released automatically when the handler is closed. The session data, the
`writes` counter and the TTL it had before `read()` are left unchanged, so the next request does not have to
wait for the lock to be broken. A session that was written (including by `session_write_close()`) is
released by the write as usual.

To release the lock earlier, call `releaseLock()` yourself:

```php
$handler->releaseLock(session_id());
session_abort();
```

`releaseLock($sessionId)` atomically checks that this handler still owns the lock, resets `lock` to zero,
and leaves `pid` set to this handler, as a normal write does, so a request whose lock was broken earlier
cannot write over it afterwards. It leaves session data, the `writes` counter and other hash fields unchanged, and puts
back the Redis TTL the session had before `read()` set its temporary six-hour expiration, less the time
elapsed since. A session that had no TTL, such as one this request created, keeps the six-hour expiration.
It returns `true` when the lock was released, or `false` if the handler has no active lock, ownership has
changed, or Redis reports an error (which is logged). It does not create missing sessions. After checking
ownership, the handler skips further writes until the next `read()`.

Use it in place of `session_write_close()` when a request must not change the session, for example when it
fails validation. Without locking (read-only or `disable_locking`), there is no lock to release, and the
session keeps the six-hour expiration from `read()`.

### Compression ##

Session data compresses very well so using compression is a great way to increase your capacity without
dedicating a ton of RAM to Redis and reducing network utilization.
The default `compression threshold` is 2048 bytes so any session data equal to or larger than this size
will be compressed with the chosen `compression_lib` which is `gzip` by default.  Compression can be disabled by setting the `compression_lib` to `none`. However, both `lzf` and
`snappy` offer much faster compression with comparable compression ratios so I definitely recommend using
one of these (or `zstd`, which compresses better still) if you have root. lzf is easy to install via pecl:

    sudo pecl install lzf

_NOTE:_ If using suhosin with session data encryption enabled (default is `suhosin.session.encrypt=on`), two things:

1. You will probably get very poor compression ratios.
2. Lzf fails to compress the encrypted data in my experience. No idea why...

If any compression lib fails to compress the session data an error will be logged in `system.log` and the
session will still be saved without compression. If you have `suhosin.session.encrypt=on` I would either
recommend disabling it (unless you are on a shared host since Magento does it's own session validation already)
or disable compression or at least don't use lzf with encryption enabled.

## Bot Detection ##

Bots and crawlers typically do not use cookies which means you may be storing thousands of sessions that
serve no purpose. Even worse, an attacker could use your limited session storage against you by flooding
your backend, thereby causing your legitimate sessions to get evicted. However, you don't want to misidentify
a user as a bot and kill their session unintentionally. This module uses both a regex as well as a
counter on the number of writes against the session to determine the session lifetime.

## Using with [Cm_Cache_Backend_Redis](https://github.com/colinmollenhour/Cm_Cache_Backend_Redis) ##

Using Cm_RedisSession alongside Cm_Cache_Backend_Redis should be no problem at all. However, it is strongly advised
to run two separate Redis instances even if they are running on the same server. Running two instances will
actually perform better since Redis is single-threaded so on a multi-core server is bound by the performance of
a single core. Also it makes sense to allocate varying amounts of memory to cache and sessions and to enforce different
"maxmemory" policies. If you absolutely must run one Redis instance for both then just don't use the same 'db' number.
But again, just run two Redis instances.


## License ##

    @copyright  Copyright (c) 2013 Colin Mollenhour (http://colin.mollenhour.com)
    This project is licensed under the "New BSD" license (see source).
