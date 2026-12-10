<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\db\migrations;

use yii\db\Migration;

/**
 * Example of migration for queue message storage.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
class M211218163000JobQueueSize extends Migration
{
    public string $tableName = '{{%queue}}';

    public function up(): bool
    {
        if ($this->getDb()->driverName === 'mysql') {
            $this->alterColumn($this->tableName, 'job', 'LONGBLOB NOT NULL');
        }

        return true;
    }

    public function down(): bool
    {
        if ($this->getDb()->driverName === 'mysql') {
            $this->alterColumn($this->tableName, 'job', $this->binary()->notNull());
        }

        return true;
    }
}
