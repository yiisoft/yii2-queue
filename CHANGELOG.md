Yii2 Queue Extension Change Log
===============================

3.1.0 under development
---

- Bug #601: Report a message whose job cannot be created because of an `\Error`, such as a `TypeError`, as an `InvalidJobException` instead of stopping the worker (@shaurya703)
- Bug #603: Process remaining delayed jobs after removing the first one in the file driver (@s1lver)
- Bug #603: Resolve DB connections and mutexes reconfigured after queue initialization (@s1lver)
- Bug #603: Clear the worker PID when a start handler stops the worker (@s1lver)
- Bug #608: Report reserved file queue jobs separately from waiting and completed jobs and preserve the index when a job file cannot be read (@s1lver)
- Enh #603: Improve type declarations and pass PHPStan level 8 without a baseline (@s1lver)
- Enh #603: Raise the minimum required Yii version from 2.0.54 to 2.0.56 (@s1lver)


3.0.2 December 07, 2026
---

- Bug #593: Fix "Started" message missing from `--verbose` output (@tonitomystery)


3.0.1 November 26, 2026
---

- Bug #591: File driver `clear()` resets `index.data` along with job files (@s1lver)


3.0.0 November 24, 2026
---

- Bug #563: Fix `@property` annotations in `InfoAction` and `Queue` drivers (@mspirkov)
- Bug #578: Beanstalk driver retries a failed job after the remaining part of its TTR instead of immediately (@s1lver)
- Bug #579: Beanstalk driver worker no longer reserves jobs from the `default` tube (@s1lver)
- Bug #552: Move signal handling from AMQP Interop queue component to controller (@snewer, @s1lver)
- Enh #542: The minimum supported PHP version is 8.3 (@s1lver)
- Enh #503, #546: Added PHPStan for static code analysis. Error level set to 8 (@s1lver)
- Enh #503: Added strict typing (@s1lver)
- Enh #542, #556: The `pda/pheanstalk` package of the Beanstalk driver has been updated to version 8.* (@s1lver)
- Enh #503: Removed deprecated interfaces `RetryableJob`, `Job`, `Serializer` (@s1lver)
- Enh #503: Removed deprecated classes `Signal`, `Verbose` (@s1lver)
- Enh #503: Deprecated driver amqp has been removed (@s1lver)
- Enh #542: Returned tests for the SQS driver (@s1lver)
- Enh #503: All dependent packages for supported drivers have been updated to the latest versions (@s1lver)
- Enh #503: The `opis/closure` package did not support PHP 8.1 and was replaced by the `laravel/serializable-closure` package (@s1lver)
- Enh #544: Applying Yii2 coding standards (@s1lver)
- Enh #578: Bump the composer-dependencies `mspirkov/yii2-rector` (@s1lver)
- Enh #564: Allow `symfony/process` `^8.0` (@lukascernydis)
- Enh #565: Add the missing `@property` tags (@mspirkov)
- Enh #586: Removed deprecated classes `yii\queue\db\InfoAction`, `yii\queue\file\InfoAction` and `yii\queue\redis\InfoAction` (@s1lver)


2.3.9 November 15, 2026
-----------------------

- Bug #551: Revert "Prevent multiple execution of aborted jobs" (terabytesoftw)
- Enh #564: Allow `symfony/process` `^8.0` (lukascernydis)


2.3.8 January 08, 2026
----------------------

- Bug #522: Fix SQS driver type error with custom value passed to `queue/listen` (flaviovs)
- Bug #528: Prevent multiple execution of aborted jobs (luke-)
- Bug #538: Fix type hint for previous parameter in `InvalidJobException` class constructor in PHP `8.4` (implicitly marking parameter nullable) (terabytesoftw)
- Enh #493: Pass environment variables to sub-processes (mgrechanik)
- Enh #516: Ensure Redis driver messages are consumed at least once (soul11201)


2.3.7 April 29, 2024
--------------------

- Enh #509: Add StatisticsProviderInterface to get statistics from queue (kalmer)


2.3.6 October 03, 2023
----------------------

- Bug #373: Fixed error if payload in Redis is null (sanwv, magarzon)
- Enh #372: Add ability to configure keepalive and heartbeat for AMQP and AMQP interop (vyachin)
- Enh #464: Delete property `maxPriority` (skolkin-worker)
- Enh #486: `SignalLoop::$exitSignals` now includes `SIGQUIT` (rhertogh)
- Enh #487: Add ability to push message with headers for AMQP interop driver (s1lver)


2.3.5 November 18, 2022
-----------------------

- Enh #457: Upgraded `jeremeamia/superclosure` library to `opis/closure`, adding the possibility to have closures as properties of the jobs (mp1509)
- Enh #459: Added the ability to sets of flags for the AMQP queue and exchange (s1lver)


2.3.4 March 31, 2022
--------------------

- Enh #449: Force db to use the index on the `reserved_at` column to unlock unfinished tasks in DB driver (erickskrauch)


2.3.3 December 30, 2021
-----------------------

- Enh #257: Increase MySQL db job size to more than 65KB (lourdas)
- Enh #394: Added stack trace on error in verbose mode (germanow)
- Enh #405: Change access modifier of `moveExpired` in DB drivers (matiosfree)
- Enh #427: Added configurable AMQP `routingKey` options (alisin, s1lver)
- Enh #430: Added configurable AMQP Exchange type (s1lver)
- Enh #435: Added the ability to set optional arguments for the AMQP queue (s1lver)
- Enh #445: Display memory peak usage when verbose output is enabled (nadar)


2.3.2 May 05, 2021
------------------

- Bug #414: Fixed PHP errors when PCNTL functions were disallowed (brandonkelly)


2.3.1 December 23, 2020
-----------------------

- Bug #380: Fixed amqp-interop queue/listen signal handling (tarinu)
- Enh #388: `symfony/process 5.0` compatibility (leandrogehlen)


2.3.0 June 04, 2019
-------------------

- Enh #260: Added STOMP driver (versh23)


2.2.1 May 21, 2019
------------------

- Bug #220: Updated to the latest amqp-lib (alexkart)
- Enh #293: Add `handle` method to `\yii\queue\sqs\Queue` that provides public access for `handleMessage` which can be
useful for handling jobs by webhooks (alexkart)
- Enh #332: Add AWS SQS FIFO support (kringkaste, alexkart)


2.2.0 Mar 20, 2019
------------------

- Bug #220: Fixed deadlock problem of DB driver (zhuravljov)
- Bug #258: Worker in isolated mode fails if PHP_BINARY contains spaces (luke-)
- Bug #267: Fixed symfony/process incompatibility (rob006)
- Bug #269: Handling of broken messages that are not unserialized correctly (zhuravljov)
- Bug #299: Queue config param validation (zhuravljov)
- Enh #248: Reduce roundtrips to beanstalk server when removing job (SamMousa)
- Enh #318: Added check result call function flock (evaldemar)
- Enh: Job execution result is now forwarded to the event handler (zhuravljov)
- Enh: `ErrorEvent` was marked as deprecated (zhuravljov)

2.1.0 May 24, 2018
------------------

- Bug #126: Handles a fatal error of the job execution in isolate mode (zhuravljov)
- Bug #207: Console params validation (zhuravljov)
- Bug #210: Worker option to define php bin path to run child process (zhuravljov)
- Bug #224: Invalid identifier "DELAY" (lar-dragon)
- Enh #192: AWS SQS implementation (elitemaks, manoj-girnar)
- Enh: Worker loop event (zhuravljov)

2.0.2 December 26, 2017
-----------------------

- Bug #92: Resolve issue in debug panel (farmani-eigital)
- Bug #99: Retry connecting after connection has timed out for redis driver (cebe)
- Bug #180: Fixed info command of file driver (victorruan)
- Enh #158: Add Amqp Interop driver (makasim)
- Enh #185: Loop object instead of Signal helper (zhuravljov)
- Enh #188: Configurable verbose mode (zhuravljov)
- Enh: Start and stop events of a worker (zhuravljov)

2.0.1 November 13, 2017
-----------------------

- Bug #98: Fixed timeout error handler (zhuravljov)
- Bug #112: Queue command inside module (tsingsun)
- Bug #118: Synchronized moving of delayed and reserved jobs to waiting list (zhuravljov)
- Bug #155: Slave DB breaks listener (zhuravljov)
- Enh #97: `Queue::status` is public method (zhuravljov)
- Enh #116: Add Chinese Guide (kids-return)
- Enh #122: Rename `Job` to `JobInterface` (zhuravljov)
- Enh #137: All throwable errors caused by jobs are now caught (brandonkelly)
- Enh #141: Clear and remove commands for File, DB, Beanstalk and Redis drivers (zhuravljov)
- Enh #147: Igbinary job serializer (xutl)
- Enh #148: Allow to change vhost setting for RabbitMQ (ischenko)
- Enh #151: Compatibility with Yii 2.0.13 and PHP 7.2 (zhuravljov)
- Enh #160: Benchmark of job wait time (zhuravljov)
- Enh: Rename `cli\Verbose` behavior to `cli\VerboseBehavior` (zhuravljov)
- Enh: Rename `serializers\Serializer` interface to `serializers\SerializerInterface` (zhuravljov)
- Enh: Added `Signal::setExitFlag()` to stop `Queue::run()` loop manually (silverfire)

2.0.0 July 15, 2017
-------------------

- Enh: The package is moved to yiisoft/yii2-queue (zhuravljov)

1.1.0 July 12, 2017
-------------------

- Enh #50 Documentation about worker starting control (zhuravljov)
- Enh #70: Durability for rabbitmq queues (mkubenka)
- Enh: Detailed error about job type in message handling (zhuravljov)
- Enh #60: Enhanced event handling (zhuravljov)
- Enh: Job priority for DB driver (zhuravljov)
- Enh: File mode options of file driver (zhuravljov)
- Enh #47: Redis queue listen timeout (zhuravljov)
- Enh #23: Retryable jobs (zhuravljov)

1.0.1 June 7, 2017
------------------

- Enh #58: Deleting failed jobs from queue (zhuravljov)
- Enh #55: Job priority (zhuravljov)

1.0.0 May 4, 2017
-----------------

- Enh: Improvements of log behavior (zhuravljov)
- Enh: File driver stat info (zhuravljov)
- Enh: Beanstalk stat info (zhuravljov)
- Enh: Colorized driver info actions (zhuravljov)
- Enh: Colorized verbose mode (zhuravljov)
- Enh: Improvements of debug panel (zhuravljov)
- Enh: Queue job message statuses (zhuravljov)
- Enh: Gii job generator (zhuravljov)
- Enh: Enhanced gearman driver (zhuravljov)
- Enh: Queue message identifiers (zhuravljov)
- Enh: File queue (zhuravljov)

0.12.2 April 29, 2017
---------------------

- Enh #10: Separate option that turn off isolate mode of job execute (zhuravljov)

0.12.1 April 20, 2017
---------------------

- Bug #37: Fixed opening of a child process (zhuravljov)
- Enh: Ability to push a closure (zhuravljov)
- Enh: Before push event (zhuravljov)

0.12.0 April 14, 2017
---------------------

- Enh #18: Executes a job in a child process (zhuravljov)
- Bug #25: Enabled output buffer breaks output streams (luke-)
- Enh: After push event (zhuravljov)

0.11.0 April 2, 2017
--------------------

- Enh #21: Delayed jobs for redis queue (zhuravljov)
- Enh: Info action for db and redis queue command (zhuravljov)

0.10.1 March 29, 2017
---------------------

- Bug: Fixed db driver for pgsql (zhuravljov)
- Bug #16: Timeout of  queue reading lock for db driver (zhuravljov)
- Enh: Minor code style enhancements (SilverFire)

0.10.0 March 22, 2017
---------------------

- Enh #14: Json job serializer (zhuravljov)
- Enh: Delayed running of a job (zhuravljov)

0.9.1 March 6, 2017
-------------------

- Bug #13: Fixed reading of DB queue (zhuravljov)

0.9.0 March 6, 2017
-------------------

- Enh: Signal handlers (zhuravljov)
- Enh: Add exchange for AMQP driver (airani)
- Enh: Beanstalk driver (zhuravljov)
- Enh: Added English docs (samdark)
