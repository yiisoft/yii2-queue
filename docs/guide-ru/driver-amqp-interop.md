AMQP Interop драйвер
====================

Драйвер работает с очередью RabbitMQ.

Чтобы он работал в проект нужно добавить [amqp interop] транспорт, например пакет [enqueue/amqp-lib].

Возможности:

* Транспорты совместимые с [amqp interop]:
  * [enqueue/amqp-ext] на основе [PHP amqp extension]
  * [enqueue/amqp-lib] на основе [php-amqplib/php-amqplib]
  * [enqueue/amqp-bunny] на основе [bunny]
* Приоритеты заданий
* Отложенное выполнение
* Поддерживается TTR
* Повторное выполнение после неудачных попыток
* Опции: `vhost`, `connection_timeout`, `qos_prefetch_count` и т.д.
* Защищенное подключение к брокеру (SSL)
* DSN: `amqp:`, `amqps:` или `amqp://user:pass@localhost:1000/vhost`

[amqp interop]: https://github.com/queue-interop/queue-interop#amqp-interop
[enqueue/amqp-ext]: https://github.com/php-enqueue/amqp-ext
[PHP amqp extension]: https://github.com/pdezwart/php-amqp
[enqueue/amqp-lib]: https://github.com/php-enqueue/amqp-lib
[php-amqplib/php-amqplib]: https://github.com/php-amqplib/php-amqplib
[enqueue/amqp-bunny]: https://github.com/php-enqueue/amqp-bunny
[bunny]: https://github.com/jakubkulhan/bunny

Пример конфига:

```php
return [
    'bootstrap' => [
        'queue', // Компонент регистрирует свои консольные команды
    ],
    'components' => [
        'queue' => [
            'class' => \yii\queue\amqp_interop\Queue::class,
            'port' => 5672,
            'user' => 'guest',
            'password' => 'guest',
            'queueName' => 'queue',
            'driver' => yii\queue\amqp_interop\Queue::ENQUEUE_AMQP_LIB,
            // или
            'dsn' => 'amqp://guest:guest@localhost:5672/%2F',
            // или
            'dsn' => 'amqp:',
        ],
    ],
];
```

Консоль
-------

Для обработки очереди используются консольные команды.

```sh
yii queue/listen
```

Команда `listen` запускает обработку очереди в режиме демона. Очередь опрашивается непрерывно.
Если добавляются новые задания, то они сразу же извлекаются и выполняются. Способ наиболее эфективен
если запускать команду через [supervisor](worker.md#supervisor) или [systemd](worker.md#systemd).

Для команды `listen` доступны следующие опции:

- `--verbose`, `-v`: состояние обработки заданий выводится в консоль.
- `--isolate`: каждое задание выполняется в отдельном дочернем процессе.
- `--color`: подсветка вывода в режиме `--verbose`.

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

## Работа с заголовками в сообщениях

Для отправки произвольных заголовков в очередь, вместе с сообщением, можно использовать атрибут `setMessageHeaders`.
 
Например:

```php
$queue = Yii::$app->queueTest;
$queue->setMessageHeaders = [
    'header1' => 'header-value1',
    'header2' => 'header-value2',
];
$queue->push(new TestJob());
```

> Обратите внимание! Существующие заголовки не будут перезаписаны по умолчанию.
