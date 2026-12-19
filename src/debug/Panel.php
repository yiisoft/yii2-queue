<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\debug;

use Exception;
use Yii;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\base\View;
use yii\base\ViewContextInterface;
use yii\debug\Panel as BasePanel;
use yii\helpers\VarDumper;
use yii\queue\JobInterface;
use yii\queue\PushEvent;
use yii\queue\Queue;

/**
 * Debug Panel.
 *
 * @property-read string $viewPath The view path that may be prefixed to a relative view name.
 *
 * @phpstan-type JobData array{sender?: string, id: int|string|null, ttr: int|null, delay: int, priority: int|string|null, class?: class-string, properties?: array<string, string>, data?: string, status?: string}
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
class Panel extends BasePanel implements ViewContextInterface
{
    /** @var list<JobData> */
    private array $jobs = [];

    /**
     * @inheritdoc
     */
    public function getName(): string
    {
        return 'Queue';
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        PushEvent::on(Queue::class, Queue::EVENT_AFTER_PUSH, function (PushEvent $event) {
            $this->jobs[] = $this->getPushData($event);
        });
    }

    /**
     * @param PushEvent $event
     * @return JobData
     */
    protected function getPushData(PushEvent $event): array
    {
        $data = [];
        foreach (Yii::$app?->getComponents(false) ?? [] as $id => $component) {
            if ($component === $event->sender) {
                $data['sender'] = $id;
                break;
            }
        }
        $data['id'] = $event->id;
        $data['ttr'] = $event->ttr;
        $data['delay'] = $event->delay;
        $data['priority'] = $event->priority;
        if ($event->job instanceof JobInterface) {
            $data['class'] = get_class($event->job);
            $data['properties'] = [];
            foreach (get_object_vars($event->job) as $property => $value) {
                $data['properties'][$property] = VarDumper::dumpAsString($value);
            }
        } else {
            $data['data'] = VarDumper::dumpAsString($event->job);
        }

        return $data;
    }

    /**
     * @inheritdoc
     * @return array{jobs: list<JobData>}
     */
    public function save()
    {
        return ['jobs' => $this->jobs];
    }

    /**
     * @inheritdoc
     */
    public function getViewPath(): string
    {
        return __DIR__ . '/views';
    }

    /**
     * @inheritdoc
     */
    public function getSummary(): string
    {
        $jobs = $this->getJobs();
        return $this->getApplicationView()->render('summary', [
            'url' => $this->getUrl(),
            'count' => count($jobs),
        ], $this);
    }

    /**
     * @inheritdoc
     */
    public function getDetail(): string
    {
        $jobs = $this->getJobs();
        foreach ($jobs as &$job) {
            $job['status'] = 'unknown';
            $queue = isset($job['sender']) ? Yii::$app?->get($job['sender'], false) : null;
            if ($queue instanceof Queue && $job['id'] !== null) {
                try {
                    if ($queue->isWaiting($job['id'])) {
                        $job['status'] = 'waiting';
                    } elseif ($queue->isReserved($job['id'])) {
                        $job['status'] = 'reserved';
                    } elseif ($queue->isDone($job['id'])) {
                        $job['status'] = 'done';
                    }
                } catch (NotSupportedException | Exception $e) {
                    $job['status'] = $e->getMessage();
                }
            }
        }
        unset($job);

        return $this->getApplicationView()->render('detail', compact('jobs'), $this);
    }

    private function getApplicationView(): View
    {
        $app = Yii::$app;
        if ($app === null) {
            throw new InvalidConfigException('The queue debug panel requires a Yii application.');
        }

        return $app->getView();
    }

    /** @return list<JobData> */
    private function getJobs(): array
    {
        /** @var array{jobs?: list<JobData>} $data */
        $data = $this->data;
        return $data['jobs'] ?? [];
    }
}
