Redis Driver
============

This driver uses Redis to store queue data.

You have to add the `yiisoft/yii2-redis` extension to your application in order to use it.

Configuration example:

```php
return [
    'bootstrap' => [
        'queue', // The component registers its own console commands
    ],
    'components' => [
        'redis' => [
            'class' => \yii\redis\Connection::class,
            // ...

            // Check client retry behavior before enabling retries.
            // Requires yiisoft/yii2-redis ~2.1.0.
            'retries' => 1,
        ],
        'queue' => [
            'class' => \yii\queue\redis\Queue::class,
            'redis' => 'redis', // Redis connection component or its config
            'channel' => 'queue', // Queue channel key
        ],
    ],
];
```

Long-running jobs and idle connections
--------------------------------------

If a worker reports `Failed to read from socket` on `ZREM <channel>.reserved` after a long job,
the job may already have finished. The worker uses this command to remove the reservation after
handling the message. Check the job's effects before submitting it again.

Compare the job duration with the idle connection limits on Redis and any proxy between Redis
and the worker. The worker can go that long without sending a Redis command. If the connection
expires, check whether the idle limits can be extended to cover the job.

A socket error alone does not tell you whether Redis executed the command. Check which failures
your version of `yiisoft/yii2-redis` retries before enabling `retries`. Reconnecting cannot recover
a lost reply. Repeating `ZREM` for the same reservation may remove nothing if the first call succeeded.
Replaying `BRPOP` can remove a second message while the first is never recorded as reserved.
Check for missing jobs as well as duplicate execution, and make jobs safe to repeat if a reservation
expires before the worker acknowledges completion.

The `queue/listen` timeout controls how long the worker waits for the next message.
Set the job's [time to reserve](retryable.md) separately to cover its expected execution time.
Neither setting keeps an idle Redis connection open.


Console
-------

Console commands are used to execute and manage queued jobs.

```sh
yii queue/listen [timeout]
```

The `listen` command launches a daemon which infinitely queries the queue. If there are new tasks
they're immediately obtained and executed. The `timeout` parameter specifies the number of seconds to sleep between
querying the queue. This method is most efficient when the command is properly daemonized via
[supervisor](worker.md#supervisor) or [systemd](worker.md#systemd).

```sh
yii queue/run
```

The `run` command obtains and executes tasks in a loop until the queue is empty. This works well with
[cron](worker.md#cron).

The `run` and `listen` commands have options:

- `--verbose`, `-v`: print execution statuses to console.
- `--isolate`: each task is executed in a separate child process.
- `--color`: enable highlighting for verbose mode.

```sh
yii queue/info
```

The `info` command prints out information about the queue status.

```sh
yii queue/clear
```

The `clear` command clears the queue.

```sh
yii queue/remove [id]
```

The `remove` command removes a job from the queue.
