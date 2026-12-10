<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\serializers;

use Yii;
use yii\base\InvalidConfigException;
use yii\queue\serializers\JsonSerializer;
use yii\queue\serializers\SerializerInterface;

/**
 * Json Serializer Test.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
final class JsonSerializerTest extends TestCase
{
    protected function createSerializer(): SerializerInterface
    {
        return new JsonSerializer();
    }

    public function testResolvesContainerAlias(): void
    {
        $alias = 'queue-json-serializer-test-object';
        Yii::$container->set($alias, TestObject::class);
        try {
            $result = $this->createSerializer()->unserialize('{"class":"' . $alias . '","foo":42}');
            $this->assertInstanceOf(TestObject::class, $result);
            $this->assertSame(42, $result->foo);
        } finally {
            Yii::$container->clear($alias);
        }
    }

    public function testRejectsInvalidClassName(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->createSerializer()->unserialize('{"class":42}');
    }

    public function testPreservesDoubleUnderscoreClassProperty(): void
    {
        $object = new TestObject(['__class' => 'ordinary property']);
        $serializer = $this->createSerializer();

        $result = $serializer->unserialize($serializer->serialize($object));

        $this->assertInstanceOf(TestObject::class, $result);
        $this->assertSame('ordinary property', $result->__class);
    }

    public function testInvalidArrayKey(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->createSerializer()->serialize([
            'class' => 'failed param',
        ]);
    }
}
