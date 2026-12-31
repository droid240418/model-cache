<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\ModelCache\Stub;

use Carbon\Carbon;
use Hyperf\Database\Model\Relations\MorphOne;
use Hyperf\DbConnection\Model\Model;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\CacheableInterface;

/**
 * 作为上游主键缓存和图片关联用例的用户模型。
 * @phpstan-consistent-constructor
 * @property int $id
 * @property string $name
 * @property int $gender
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @prompt 保留用户表的字段和多态关联映射。
 */
class UserModel extends Model implements CacheableInterface
{
    use Cacheable;

    /**
     * The table associated with the model.
     */
    protected ?string $table = 'user';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = ['id', 'name', 'gender', 'created_at', 'updated_at'];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'gender' => 'integer', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /**
     * 绑定模型的多态图片关联。
     * @return MorphOne 当前模型的一张图片
     * @prompt 保留用户表的字段和多态关联映射。
     */
    public function image()
    {
        return $this->morphOne(ImageModel::class, 'imageable');
    }
}
