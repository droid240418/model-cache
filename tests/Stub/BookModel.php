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
use Hyperf\Database\Model\Relations\BelongsTo;
use Hyperf\Database\Model\Relations\MorphOne;
use Hyperf\DbConnection\Model\Model;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\CacheableInterface;

/**
 * 作为带自定义缓存寿命的书籍模型验证用户和图片关联。
 * @phpstan-consistent-constructor
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @prompt 保留独立 TTL 与多态关联，覆盖模型优先级。
 */
class BookModel extends Model implements CacheableInterface
{
    use Cacheable;

    /**
     * The table associated with the model.
     */
    protected ?string $table = 'book';

    /**
     * The attributes that are mass assignable.
     */
    protected array $fillable = ['id', 'user_id', 'title', 'created_at', 'updated_at'];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = ['id' => 'integer', 'user_id' => 'integer', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /**
     * 关联书籍所属的用户。
     * @return BelongsTo 按 user_id 关联的用户
     * @prompt 保留独立 TTL 与多态关联，覆盖模型优先级。
     */
    public function user()
    {
        return $this->belongsTo(UserModel::class, 'user_id', 'id');
    }

    /**
     * 绑定模型的多态图片关联。
     * @return MorphOne 当前模型的一张图片
     * @prompt 保留独立 TTL 与多态关联，覆盖模型优先级。
     */
    public function image()
    {
        return $this->morphOne(ImageModel::class, 'imageable');
    }

    /**
     * 取得模型指定的主键缓存寿命。
     * @return int|null 秒数，null 表示沿用连接配置
     * @prompt 模型可单独控制正常记录的寿命；只有 null 才回退至连接配置，缺失记录另有期限。
     */
    public function getCacheTTL(): ?int
    {
        return 100;
    }
}
