AMQP Interop
============

このドライバは RabbitMQ のキューによって動作します。

[amqp interop](https://github.com/queue-interop/queue-interop#amqp-interop) 互換のトランスポート、
例えば `enqueue/amqp-lib` パッケージを必要とします。

利点:

* amqp interop 互換のトランスポートであれば、何でも動作します。例えば、

    * [PHP amqp extension](https://github.com/pdezwart/php-amqp) に基づく [enqueue/amqp-ext](https://github.com/php-enqueue/amqp-ext)
    * [php-amqplib/php-amqplib](https://github.com/php-amqplib/php-amqplib) に基づく [enqueue/amqp-lib](https://github.com/php-enqueue/amqp-lib)
    * [bunny](https://github.com/jakubkulhan/bunny) に基づく [enqueue/amqp-bunny](https://github.com/php-enqueue/amqp-bunny)

* 優先度をサポート
* 遅延をサポート
* TTR をサポート
* 試行回数をサポート
* 新しいオプション: vhost, connection_timeout, qos_prefetch_count 等々
* Secure (SSL) AMQP 接続をサポート
* DSN を設定できる: 例えば、amqp:, amqps: または amqp://user:pass@localhost:1000/vhost

構成例:

```php
return [
    'bootstrap' => [
        'queue', // コンポーネントが自身のコンソール・コマンドを登録します
    ],
    'components' => [
        'queue' => [
            'class' => \yii\queue\amqp_interop\Queue::class,
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'queueName' => 'queue',
            'driver' => yii\queue\amqp_interop\Queue::ENQUEUE_AMQP_LIB,

            // または
            'dsn' => 'amqp://guest:guest@localhost:5672/%2F',

            // または、上記と同じ
            'dsn' => 'amqp:',
        ],
    ],
];
```

コンソール
----------

キューに入れられたジョブを実行するためにコンソール・コマンドが使用されます。

```sh
yii queue/listen
```

`listen` コマンドが無限にキューを調べ続けるデーモンを起動します。キューに新しいタスクがあると、即座に取得され、実行されます。
このコマンドを [supervisor](worker.md#supervisor) または [systemd](worker.md#systemd) によって適切にデーモン化するのが、
最も効率的な方法です。

## Maximum delay

The delay passed to `delay()` is in seconds and is sent to RabbitMQ in milliseconds, so it is limited by RabbitMQ
and by the transport:

* By default, the driver delays jobs with a dead letter exchange and a queue with `x-message-ttl`
  (`Enqueue\AmqpTools\RabbitMqDlxDelayStrategy`). `open()` always sets this strategy, and the queue component has
  no option to replace it. RabbitMQ rejects a TTL larger than 10 years, so the queue cannot be declared and
  `push()` fails with an exception.
* The [RabbitMQ Delayed Message Plugin](https://github.com/rabbitmq/rabbitmq-delayed-message-exchange)
  (`Enqueue\AmqpTools\RabbitMqDelayPluginDelayStrategy`) is used only when you call `setDelayStrategy()` on the
  context returned by `getContext()`. The `x-delay` header must not exceed `2^32 - 1` milliseconds (about 49.7 days,
  `4294967` seconds). With `enqueue/amqp-lib` and `enqueue/amqp-ext`, a larger delay is **not** rejected: the
  plugin delivers the message immediately. The plugin itself is intended for delays of hours, a day or two at most.
* `enqueue/amqp-bunny` with `bunny/bunny` 0.4 and 0.5 encodes integer header and argument values as signed 32-bit
  integers, so the delay must not exceed `2^31 - 1` milliseconds (about 24.8 days, `2147483` seconds) with either
  strategy. A larger value makes `push()` fail with an exception before the message reaches RabbitMQ.

For longer delays, store the job elsewhere and push it to the queue later, closer to its execution time.

## Working with headers in messages

The `setMessageHeaders` attribute can be used to send random headers to the queue along with the message.

For example:

```php
$queue = Yii::$app->queueTest;
$queue->setMessageHeaders = [
    'header1' => 'header-value1',
    'header2' => 'header-value2',
];
$queue->push(new TestJob());
```

> Note! Existing headers will not be overwritten by default.
