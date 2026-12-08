<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\serializers;

use Yii;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\helpers\Json;

/**
 * Json Serializer.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
class JsonSerializer extends BaseObject implements SerializerInterface
{
    /**
     * @var string
     */
    public string $classKey = 'class';
    /**
     * @var int
     */
    public int $options = 0;

    /**
     * @inheritdoc
     */
    public function serialize($job): string
    {
        return Json::encode($this->toArray($job), $this->options);
    }

    /**
     * @inheritdoc
     */
    public function unserialize(string $serialized): mixed
    {
        return $this->fromArray(Json::decode($serialized));
    }

    /**
     * @param mixed $data
     * @return array|mixed
     * @throws InvalidConfigException
     */
    protected function toArray(mixed $data)
    {
        if (is_object($data)) {
            $result = [$this->classKey => get_class($data)];
            foreach (get_object_vars($data) as $property => $value) {
                if ($property === $this->classKey) {
                    throw new InvalidConfigException("Object cannot contain $this->classKey property.");
                }
                $result[$property] = $this->toArray($value);
            }

            return $result;
        }

        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                if ($key === $this->classKey) {
                    throw new InvalidConfigException("Array cannot contain $this->classKey key.");
                }
                $result[$key] = $this->toArray($value);
            }

            return $result;
        }

        return $data;
    }

    /**
     * @param mixed $data
     * @return mixed
     */
    protected function fromArray(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        if (!isset($data[$this->classKey])) {
            return array_map(function ($value) {
                return $this->fromArray($value);
            }, $data);
        }

        $class = $data[$this->classKey];
        if (!is_string($class) || $class === '') {
            throw new InvalidConfigException('Serialized objects require a class name or container alias.');
        }
        unset($data[$this->classKey]);

        $config = array_map(function ($value) {
            return $this->fromArray($value);
        }, $data);

        return Yii::$container->get($class, [], $config);
    }
}
