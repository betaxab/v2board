<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Giftcard extends Model
{
    protected $table = 'v2_giftcard';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'used_user_ids' => 'array'
    ];

    /** 读取模型数组转换后的兑换列表，同时兼容历史重复编码的 JSON。 */
    public function redemptions(): array
    {
        $ids = $this->used_user_ids ?? [];
        return is_string($ids) ? json_decode($ids, true, 512, JSON_THROW_ON_ERROR) : $ids;
    }
}
